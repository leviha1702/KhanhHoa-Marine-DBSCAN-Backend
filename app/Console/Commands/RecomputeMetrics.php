<?php

namespace App\Console\Commands;

use App\Models\ClusteringRun;
use App\Services\Dbscan\DbscanService;
use App\Services\Dbscan\RunInputLoader;
use App\Services\Metrics\PythonMetricsClient;
use App\Services\Publication\PublishService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * F5.1: tính lại chỉ số của các lần chạy đã xong từ nhãn đã lưu (khi đổi cách tính trong python/metrics.py).
 * Không chạy lại thuật toán, không đổi nhãn, ARI giữ nguyên. Lần chạy có bản công bố → làm mới cache công khai của vùng.
 */
class RecomputeMetrics extends Command
{
    protected $signature = 'khdb:recompute-metrics {--batch= : Chỉ các lần chạy của một lô} {--chunk=60 : Số lần chạy mỗi lần gọi Python} {--dry-run : Chỉ đếm, không ghi}';

    protected $description = 'Tính lại chỉ số F5.1 của các lần chạy đã xong từ nhãn đã lưu';

    public function handle(RunInputLoader $loader, PythonMetricsClient $metrics): int
    {
        $query = ClusteringRun::where('status', 'done')->when($this->option('batch'), fn ($q, $b) => $q->where('batch_id', (int) $b))
            ->orderBy('dataset_version_id')->orderBy('month')->orderBy('id');
        $total = $query->count();
        $this->info("Lần chạy cần tính lại: {$total}.");
        if ($this->option('dry-run') || $total === 0) {
            return self::SUCCESS;
        }

        $months = [];
        $regions = [];
        $changed = 0;
        $query->chunk(max(1, (int) $this->option('chunk')), function ($runs) use ($loader, $metrics, &$months, &$regions, &$changed) {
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
                $r->fill(array_intersect_key($result[$r->id], array_flip(ClusteringRun::METRIC_COLUMNS)));
                if ($r->isDirty()) {
                    $r->save();
                    $changed++;
                    if ($r->is_published) {
                        $regions[$r->datasetVersion->region_id] = true;
                    }
                }
            }
            $months = array_slice($months, -4, null, true); // lô xếp theo tháng: giữ vài tháng gần nhất là đủ
        });

        foreach (array_keys($regions) as $regionId) {
            PublishService::bumpCache($regionId);
        }
        $this->info("Đã cập nhật {$changed}/{$total} lần chạy; làm mới cache công khai ".count($regions).' vùng.');

        return self::SUCCESS;
    }
}
