<?php

namespace App\Services\Metrics;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Gọi python/metrics.py (F5.1): Silhouette, Davies-Bouldin, số cụm, tỷ lệ nhiễu, số mảnh không gian,
 * độ lệch chuẩn trong cụm, tỷ lệ cụm lớn nhất.
 * Trao đổi qua tệp JSON tạm của worker; nhiều lần chạy gom vào một lần gọi (10.2 #7, dùng cho lô ở Đ6).
 */
class PythonMetricsClient
{
    public const TIMEOUT_SECONDS = 120;

    /**
     * @param  list<array{0: int, 1: int}>  $cells  [row, col] từng ô, cùng thứ tự với features/labels
     * @param  list<array{run_id: int, features: list<array{0: float, 1: float}>, labels: list<int>, cells?: list<array{0: int, 1: int}>}>  $runs  cells riêng từng lần chạy (lô nhiều tháng)
     * @return array<int, array{n_clusters: int, noise_ratio: float, silhouette: ?float, davies_bouldin: ?float, spatial_fragments: float, within_cluster_sd: ?float, largest_cluster_ratio: float}>
     */
    public function evaluate(array $cells, array $runs): array
    {
        $file = tempnam(sys_get_temp_dir(), 'khdb-metrics-');
        try {
            file_put_contents($file, json_encode(['cells' => $cells, 'runs' => $runs], JSON_THROW_ON_ERROR));
            $result = Process::timeout(self::TIMEOUT_SECONDS)
                ->run([config('khdb.python_bin'), base_path('python/metrics.py'), $file]);
            if ($result->failed()) {
                throw new RuntimeException('metrics.py lỗi (mã '.$result->exitCode().'): '.mb_substr(trim($result->errorOutput()), -500));
            }
            $out = [];
            foreach (json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR) as $row) {
                $out[(int) $row['run_id']] = $row;
            }

            return $out;
        } finally {
            @unlink($file);
        }
    }
}
