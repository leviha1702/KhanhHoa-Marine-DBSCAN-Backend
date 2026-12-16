<?php

namespace Tests\Feature;

use App\Services\Metrics\PythonMetricsClient;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

/** F5.1: gọi python/metrics.py thật (cần python3 + scikit-learn trong image). */
#[Group('integration')]
class PythonMetricsTest extends TestCase
{
    private const CELLS = [[0, 0], [0, 1], [0, 2], [0, 3], [1, 0], [1, 3]];

    public function test_two_compact_clusters(): void
    {
        $r = (new PythonMetricsClient)->evaluate(self::CELLS, [
            ['run_id' => 7, 'features' => [[0, 0], [0.1, 0], [3, 3], [3.1, 3], [0, 0.1], [3, 3.1]], 'labels' => [0, 0, 1, 1, 0, 1]],
        ])[7];

        $this->assertSame(2, $r['n_clusters']);
        $this->assertEqualsWithDelta(0.0, $r['noise_ratio'], 1e-12);
        $this->assertEqualsWithDelta(0.97318, $r['silhouette'], 1e-4);
        $this->assertEqualsWithDelta(0.03083, $r['davies_bouldin'], 1e-4);
        $this->assertEqualsWithDelta(1.0, $r['spatial_fragments'], 1e-12);
        // mỗi cụm 3 ô lệch tâm (1/30, 1/30): tổng bình phương 2 × 0,04/3 trên 6 ô → sqrt(0,04/9) = 1/15
        $this->assertEqualsWithDelta(1 / 15, $r['within_cluster_sd'], 1e-9);
        $this->assertEqualsWithDelta(0.5, $r['largest_cluster_ratio'], 1e-12);
    }

    public function test_single_cluster_split_in_two_pieces_has_no_silhouette(): void
    {
        $r = (new PythonMetricsClient)->evaluate(self::CELLS, [
            ['run_id' => 1, 'features' => array_fill(0, 6, [0, 0]), 'labels' => [0, -1, 0, -1, -1, -1]],
            ['run_id' => 2, 'features' => array_fill(0, 6, [0, 0]), 'labels' => [-1, -1, -1, -1, -1, -1]],
        ]);

        $this->assertNull($r[1]['silhouette']);
        $this->assertNull($r[1]['davies_bouldin']);
        $this->assertEqualsWithDelta(2.0, $r[1]['spatial_fragments'], 1e-12);
        $this->assertEqualsWithDelta(0.0, $r[1]['within_cluster_sd'], 1e-12);
        $this->assertEqualsWithDelta(2 / 6, $r[1]['largest_cluster_ratio'], 1e-12, 'mẫu số gồm cả ô nhiễu');
        $this->assertSame(0, $r[2]['n_clusters']);
        $this->assertEqualsWithDelta(1.0, $r[2]['noise_ratio'], 1e-12);
        $this->assertNull($r[2]['within_cluster_sd']);
        $this->assertEqualsWithDelta(0.0, $r[2]['largest_cluster_ratio'], 1e-12);
    }

    public function test_fragments_use_8_neighbours_like_network_diagonals(): void
    {
        $r = (new PythonMetricsClient)->evaluate(self::CELLS, [
            // (0,1) và (1,0) chỉ chạm góc; ô bên cạnh (0,0) là biển → 1 mảnh (4 hướng sẽ ra 2)
            ['run_id' => 1, 'features' => array_fill(0, 6, [0, 0]), 'labels' => [-1, 0, -1, -1, 0, -1]],
            // (0,0) và (1,1) chạm góc, cả (0,1) và (1,0) là đất liền → không nối vắt qua mũi đất, 2 mảnh
            ['run_id' => 2, 'cells' => [[0, 0], [1, 1]], 'features' => [[0, 0], [0, 0]], 'labels' => [0, 0]],
        ]);

        $this->assertEqualsWithDelta(1.0, $r[1]['spatial_fragments'], 1e-12);
        $this->assertEqualsWithDelta(2.0, $r[2]['spatial_fragments'], 1e-12);
    }

    public function test_python_failure_is_reported(): void
    {
        Process::fake(['*' => Process::result(errorOutput: 'Traceback: boom', exitCode: 1)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('boom');
        (new PythonMetricsClient)->evaluate(self::CELLS, []);
    }
}
