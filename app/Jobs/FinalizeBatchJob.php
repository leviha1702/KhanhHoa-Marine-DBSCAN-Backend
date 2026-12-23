<?php

namespace App\Jobs;

use App\Models\ClusteringRun;
use App\Models\Notification;
use App\Models\RunBatch;
use App\Services\Dbscan\DbscanService;
use App\Services\Dbscan\RunInputLoader;
use App\Services\Metrics\AriCalculator;
use App\Services\Metrics\PythonMetricsClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Kết thúc lô (F4.6, hàng batch): chỉ số F5.1 của mọi lần chạy đã ghi nhãn trong một lần gọi Python (10.2 #7),
 * ARI giữa các tháng liền nhau theo từng thuật toán (F5.4, PHP), cập nhật run_batches và gửi thông báo (F1.10).
 * Chạy một lần sau khi mọi job của lô xử lý xong (Bus batch finally), kể cả khi lô bị hủy.
 */
class FinalizeBatchJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $batchId)
    {
        $this->onQueue('batch');
    }

    public function handle(RunInputLoader $loader, PythonMetricsClient $metrics): void
    {
        $batch = RunBatch::find($this->batchId);
        if (! $batch) {
            return;
        }
        $t0 = hrtime(true);
        $this->computeMetrics($batch, $loader, $metrics);
        $metricsMs = (int) round((hrtime(true) - $t0) / 1e6);
        $this->computeAri($batch);

        $reused = count($batch->meta()['reused_run_ids'] ?? []);
        $done = $batch->runs()->where('status', 'done')->count();
        $failed = $batch->runs()->where('status', 'failed')->count();
        $cancelled = $batch->status === 'cancelled';
        $batch->update(['status' => $cancelled ? 'cancelled' : 'done', 'done_runs' => $done + $reused]);
        Cache::forever(RunBatch::counterKey($batch->id, 'failed'), $failed);

        $title = $cancelled
            ? "Lô #{$batch->id} đã hủy: {$done} lần chạy xong trước khi hủy"
            : "Lô #{$batch->id} đã chạy xong: ".($done + $reused)." thành công, {$failed} lỗi".($reused ? " ({$reused} dùng lại)" : '');
        if (! RunBatch::whereKey($batch->id)->exists()) {
            return; // BUG-R3-A5-3: lô bị xóa trong lúc tính chỉ số → không thông báo về lô không còn
        }
        // BUG-R1-17: job chạy lại (tries, chạy tay) thì chỉ tính lại chỉ số, không gửi thêm thông báo
        if (Cache::add("batch:{$batch->id}:notified", true, now()->addDays(30))) {
            Notification::send($batch->user_id, 'batch_done', $title, '/app/so-sanh');
        }
        Log::info('batch.done', ['batch_id' => $batch->id, 'done' => $done, 'failed' => $failed, 'reused' => $reused, 'metrics_ms' => $metricsMs, 'cancelled' => $cancelled]);
    }

    public function failed(Throwable $e): void
    {
        Log::error('batch.failed', ['batch_id' => $this->batchId, 'error' => $e->getMessage()]);
        $batch = RunBatch::find($this->batchId);
        if (! $batch) {
            return;
        }
        $batch->runs()->where('status', 'running')->update(['status' => 'failed']);
        $batch->update(['status' => 'failed']);
        Notification::send($batch->user_id, 'batch_done', "Lô #{$batch->id} lỗi khi tính chỉ số. Chạy lại lô để tính lại.", '/app/lo');
    }

    /** Lần chạy đã ghi nhãn (status running, labels_ready) → chỉ số F5.1, status done. */
    private function computeMetrics(RunBatch $batch, RunInputLoader $loader, PythonMetricsClient $metrics): void
    {
        $runs = $batch->runs()->where('status', 'running')->get()->filter(fn (ClusteringRun $r) => $r->meta()['labels_ready'] ?? false);
        if ($runs->isEmpty()) {
            return;
        }
        $months = [];
        $payload = [];
        foreach ($runs as $r) {
            $key = "{$r->dataset_version_id}|{$r->month}";
            $months[$key] ??= (function () use ($loader, $r) {
                $in = $loader->month($r->dataset_version_id, $r->month);

                return [
                    'ids' => $in['ids'], 'cells' => array_map(null, $in['rows'], $in['cols']),
                    'features' => array_map(null, DbscanService::zscore($in['t']), DbscanService::zscore($in['s'])),
                ];
            })();
            $m = $months[$key];
            $byCell = DB::table('cluster_labels')->where('run_id', $r->id)->pluck('label', 'cell_id');
            $payload[] = [
                'run_id' => $r->id, 'cells' => $m['cells'], 'features' => $m['features'],
                'labels' => array_map(fn ($id) => (int) ($byCell[$id] ?? -1), $m['ids']),
            ];
        }
        $result = $metrics->evaluate([], $payload);
        foreach ($runs as $r) {
            $m = $result[$r->id];
            $r->update(['status' => 'done', ...array_intersect_key($m, array_flip(ClusteringRun::METRIC_COLUMNS))]);
            $meta = $r->meta();
            unset($meta['labels_ready']);
            Cache::forever(ClusteringRun::metaKey($r->id), [...$meta, 'finished_at' => now()->toIso8601String()]);
        }
    }

    /** ari_prev_month cho mỗi tháng có lần chạy của tháng liền trước (cùng thuật toán) trong lô hoặc lần chạy dùng lại. */
    private function computeAri(RunBatch $batch): void
    {
        $ids = [...$batch->runs()->where('status', 'done')->pluck('id')->all(), ...($batch->meta()['reused_run_ids'] ?? [])];
        $byMethod = [];
        foreach (ClusteringRun::whereIn('id', $ids)->where('status', 'done')->get() as $r) {
            $byMethod[$r->method][$r->month] = $r;
        }
        $labels = fn (int $runId) => DB::table('cluster_labels')->where('run_id', $runId)->pluck('label', 'cell_id')->map(fn ($l) => (int) $l)->all();
        foreach ($byMethod as $runs) {
            ksort($runs);
            $prev = null;
            $prevLabels = null;
            foreach ($runs as $month => $run) {
                $cur = $labels($run->id);
                if ($prev && self::previousMonth($month) === $prev->month) {
                    $run->update(['ari_prev_month' => AriCalculator::overCommonCells($prevLabels, $cur)]);
                }
                $prev = $run;
                $prevLabels = $cur;
            }
        }
    }

    private static function previousMonth(string $month): string
    {
        [$y, $m] = array_map('intval', explode('-', $month));

        return $m === 1 ? sprintf('%04d-12', $y - 1) : sprintf('%04d-%02d', $y, $m - 1);
    }
}
