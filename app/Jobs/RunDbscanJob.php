<?php

namespace App\Jobs;

use App\Models\ClusteringRun;
use App\Models\Notification;
use App\Models\RunBatch;
use App\Services\Dbscan\DbscanService;
use App\Services\Dbscan\RunInputLoader;
use App\Services\Metrics\PythonMetricsClient;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * F4.3-F4.5 + F5.1: chạy một lần DBSCAN trong hàng đợi default (không chạy trong request web).
 * runtime_ms = thời gian thuật toán (tìm lân cận + mở rộng cụm). Bộ nhớ đỉnh, phiên bản mã, lỗi lưu Redis + log (G1, G5).
 * Trong lô (F4.6, $deferMetrics = true, hàng batch): chỉ ghi nhãn, giữ status running; FinalizeBatchJob gom chỉ số cả lô
 * vào một lần gọi Python (10.2 #7). Lô bị hủy thì job còn trong hàng đợi bỏ qua.
 */
class RunDbscanJob implements ShouldQueue
{
    use Batchable, Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public const LABEL_CHUNK = 1000;

    public function __construct(public int $runId, public bool $deferMetrics = false)
    {
        $this->onQueue($deferMetrics ? 'batch' : 'default');
    }

    public function handle(DbscanService $dbscan, RunInputLoader $loader, PythonMetricsClient $metrics): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }
        $run = ClusteringRun::with('network')->find($this->runId);
        if (! $run) {
            return;
        }
        $run->update(['status' => 'running']);

        $in = $loader->month($run->dataset_version_id, $run->month);
        if (! $in['ids']) {
            throw new RuntimeException("Tháng {$run->month} không có số đo trong phiên bản dữ liệu.");
        }
        if ($run->usesNetwork() && ! $run->network) {
            throw new RuntimeException('Mạng lưới của lần chạy đã bị xóa.');
        }

        memory_reset_peak_usage();
        $t0 = hrtime(true);
        $labels = $loader->labels($dbscan, $run, $in);
        $runtimeMs = (int) round((hrtime(true) - $t0) / 1e6);
        $peak = memory_get_peak_usage(true);

        $t1 = hrtime(true);
        DB::transaction(function () use ($run, $in, $labels) {
            DB::table('cluster_labels')->where('run_id', $run->id)->delete();
            foreach (array_chunk(array_keys($labels), self::LABEL_CHUNK) as $chunk) {
                DB::table('cluster_labels')->insert(array_map(fn ($i) => ['run_id' => $run->id, 'cell_id' => $in['ids'][$i], 'label' => $labels[$i]], $chunk));
            }
        });
        $labelsMs = (int) round((hrtime(true) - $t1) / 1e6);
        if (! ClusteringRun::whereKey($run->id)->exists()) {
            return; // BUG-R3-A5-1/2: lần chạy bị xóa trong lúc chạy → không ghi meta, bộ đếm lô (khóa Redis không hết hạn)
        }

        if ($this->deferMetrics) {
            $counted = (bool) ($run->meta()['labels_ready'] ?? false); // BUG-R2-18: job giao lại không đếm tiến độ lô lần 2
            $run->update(['runtime_ms' => $runtimeMs]);
            Cache::forever(ClusteringRun::metaKey($run->id), [
                'algo_version' => DbscanService::ALGO_VERSION, 'peak_memory_bytes' => $peak, 'cells' => count($labels),
                'labels_ms' => $labelsMs, 'labels_ready' => true,
            ]);
            if (! $counted) {
                Cache::increment(RunBatch::counterKey((int) $run->batch_id, 'done'));
            }

            return;
        }

        $t2 = hrtime(true);
        $features = array_map(null, DbscanService::zscore($in['t']), DbscanService::zscore($in['s']));
        $m = $metrics->evaluate(array_map(null, $in['rows'], $in['cols']), [['run_id' => $run->id, 'features' => $features, 'labels' => $labels]])[$run->id];
        $metricsMs = (int) round((hrtime(true) - $t2) / 1e6);

        $run->update(['status' => 'done', 'runtime_ms' => $runtimeMs, ...array_intersect_key($m, array_flip(ClusteringRun::METRIC_COLUMNS))]);
        $meta = [
            'algo_version' => DbscanService::ALGO_VERSION, 'peak_memory_bytes' => $peak, 'cells' => count($labels),
            'labels_ms' => $labelsMs, 'metrics_ms' => $metricsMs, 'finished_at' => now()->toIso8601String(),
        ];
        Cache::forever(ClusteringRun::metaKey($run->id), $meta);
        Log::info('run.done', ['run_id' => $run->id, 'method' => $run->method, 'month' => $run->month, 'runtime_ms' => $runtimeMs, ...$meta]);
    }

    public function failed(Throwable $e): void
    {
        Log::error('run.failed', ['run_id' => $this->runId, 'error' => $e->getMessage()]);
        ClusteringRun::whereKey($this->runId)->update(['status' => 'failed']);
        Cache::forever(ClusteringRun::metaKey($this->runId), [
            'algo_version' => DbscanService::ALGO_VERSION, 'error' => $e->getMessage(), 'finished_at' => now()->toIso8601String(),
        ]);
        $run = ClusteringRun::find($this->runId);
        if ($run && $run->batch_id !== null) {
            Cache::increment(RunBatch::counterKey($run->batch_id, 'failed'));
        }
        if ($run && $run->batch_id === null) {
            Notification::send($run->user_id, 'run_failed', "Lần chạy #{$run->id} ({$run->method}, {$run->month}) bị lỗi", "/app/lan-chay/{$run->id}");
        }
    }
}
