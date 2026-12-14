<?php

namespace Tests\Unit;

use App\Services\Dbscan\DbscanService;
use App\Services\Dbscan\NetworkNeighbors;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** F4.5 có ngưỡng đồng nhất cụm Δ (chốt 2026-12-14): chống nối chuỗi và gộp cụm kề nhau. */
class DbscanHomogeneousTest extends TestCase
{
    /** Dải 10 ô nối tiếp, nhiệt độ tăng đều 0,1 (z) mỗi ô: hai ô kề luôn gần nhau nhưng hai đầu dải khác hẳn nhau. */
    private function gradient(): array
    {
        $ts = [];
        $latLon = [];
        $adj = [];
        for ($i = 0; $i < 10; $i++) {
            $ts[] = [0.1 * $i, 0.0];
            $latLon[] = [11.0, 110.0 + $i / 12];
            $adj[] = array_values(array_filter([$i - 1, $i + 1], fn ($j) => $j >= 0 && $j < 10));
        }

        return [$ts, $latLon, $adj];
    }

    public function test_without_delta_a_smooth_gradient_chains_into_one_cluster(): void
    {
        [$ts, $latLon, $adj] = $this->gradient();

        $labels = (new DbscanService)->cluster(new NetworkNeighbors($ts, $latLon, $adj, h: 1, eps: 0.15, wX: 0.0, d0: 9.1), 2);

        $this->assertSame(array_fill(0, 10, 0), $labels);
    }

    public function test_delta_stops_the_chain_when_a_cell_drifts_from_the_cluster_mean(): void
    {
        [$ts, $latLon, $adj] = $this->gradient();
        $strategy = new NetworkNeighbors($ts, $latLon, $adj, h: 1, eps: 0.15, wX: 0.0, d0: 9.1);

        // cụm 0 nhận ô 0-4 (ô 4 lệch trung bình 0,25); ô 5 lệch 0,3 > Δ nên mở cụm mới; hai trung bình cách 0,5 nên không gộp
        $labels = (new DbscanService)->clusterHomogeneous($strategy, 2, $ts, 0.26, $adj);

        $this->assertSame([0, 0, 0, 0, 0, 1, 1, 1, 1, 1], $labels);
    }

    public function test_large_delta_keeps_the_plain_result(): void
    {
        [$ts, $latLon, $adj] = $this->gradient();
        $strategy = new NetworkNeighbors($ts, $latLon, $adj, h: 1, eps: 0.15, wX: 0.0, d0: 9.1);

        $this->assertSame((new DbscanService)->cluster($strategy, 2), (new DbscanService)->clusterHomogeneous($strategy, 2, $ts, 10.0, $adj));
    }

    public function test_merge_joins_adjacent_clusters_with_close_means_only(): void
    {
        $adj = [[1], [0, 2], [1, 3], [2, 4], [3, 5], [4]];
        $f = [[0.0], [0.0], [0.1], [0.1], [1.0], [1.0]];

        $this->assertSame([0, 0, 0, 0, 1, 1], DbscanService::mergeAdjacent([0, 0, 1, 1, 2, 2], $f, $adj, 0.2));
        $this->assertSame([0, 0, 1, 1, 2, 2], DbscanService::mergeAdjacent([0, 0, 1, 1, 2, 2], $f, $adj, 0.05));
    }

    public function test_merge_does_not_cross_noise_or_missing_edges(): void
    {
        $f = array_fill(0, 5, [0.0]);

        // ô nhiễu 2 ngăn hai cụm giống hệt nhau: không có cạnh nối trực tiếp hai cụm nên không gộp
        $this->assertSame([0, 0, -1, 1, 1], DbscanService::mergeAdjacent([0, 0, -1, 1, 1], $f, [[1], [0, 2], [1, 3], [2, 4], [3]], 0.5));
        // đánh lại nhãn theo ô nhỏ nhất của cụm
        $this->assertSame([0, 0, 1, 1], DbscanService::mergeAdjacent([3, 3, 1, 1], array_fill(0, 4, [0.0]), [[1], [0], [3], [2]], 0.5));
    }

    public function test_delta_must_be_positive(): void
    {
        [$ts, $latLon, $adj] = $this->gradient();

        $this->expectException(InvalidArgumentException::class);
        (new DbscanService)->clusterHomogeneous(new NetworkNeighbors($ts, $latLon, $adj, 1, 0.15, 0.0, 9.1), 2, $ts, 0.0, $adj);
    }
}
