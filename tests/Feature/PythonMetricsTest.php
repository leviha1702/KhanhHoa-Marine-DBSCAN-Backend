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
        $this->assertSame(0, $r[2]['n_clusters']);
        $this->assertEqualsWithDelta(1.0, $r[2]['noise_ratio'], 1e-12);
    }

    public function test_python_failure_is_reported(): void
    {
        Process::fake(['*' => Process::result(errorOutput: 'Traceback: boom', exitCode: 1)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('boom');
        (new PythonMetricsClient)->evaluate(self::CELLS, []);
    }
}
