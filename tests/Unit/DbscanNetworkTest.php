<?php

namespace Tests\Unit;

use App\Services\Dbscan\DbscanService;
use App\Services\Dbscan\EuclideanNeighbors;
use App\Services\Dbscan\NetworkNeighbors;
use PHPUnit\Framework\TestCase;

/** F4.5 DBSCAN cải tiến trên mạng lưới và các quy tắc chung của vòng mở rộng cụm. */
class DbscanNetworkTest extends TestCase
{
    /**
     * Hai dải biển 0-1-2 và 3-4-5 cùng nhiệt độ, độ mặn nhưng cách nhau bởi mũi đất (không có cạnh 2-3);
     * ô 6 cô lập (không cạnh nào). Tọa độ cách nhau 1/12°.
     */
    private function twoStrips(): array
    {
        $ts = array_fill(0, 7, [0.0, 0.0]);
        $latLon = [[11.0, 110.0], [11.0, 110.0833], [11.0, 110.1667], [11.0, 110.25], [11.0, 110.3333], [11.0, 110.4167], [11.5, 110.0]];
        $adj = [[1], [0, 2], [1], [4], [3, 5], [4], []];

        return [$ts, $latLon, $adj];
    }

    public function test_network_clusters_do_not_cross_land_and_isolated_node_is_noise(): void
    {
        [$ts, $latLon, $adj] = $this->twoStrips();

        $labels = (new DbscanService)->cluster(new NetworkNeighbors($ts, $latLon, $adj, h: 1, eps: 0.5, wX: 0.0, d0: 9.1), 2);

        $this->assertSame([0, 0, 0, 1, 1, 1, -1], $labels);
    }

    public function test_baseline_on_same_values_merges_everything(): void
    {
        [$ts] = $this->twoStrips();

        $labels = (new DbscanService)->cluster(new EuclideanNeighbors($ts, 0.5), 2);

        $this->assertSame([0, 0, 0, 0, 0, 0, 0], $labels);
    }

    public function test_within_hops_limits_candidates_by_network_steps(): void
    {
        $adj = [[1], [0, 2], [1, 3], [2]];

        $this->assertSame([1], NetworkNeighbors::withinHops($adj, 0, 1));
        $this->assertSame([1, 2], NetworkNeighbors::withinHops($adj, 0, 2));
        $this->assertSame([0, 1, 3], NetworkNeighbors::withinHops($adj, 2, 5));
    }

    public function test_spatial_term_uses_distance_in_units_of_median_edge(): void
    {
        // 0-1 kề nhau (~9,1 km), cùng T, S. w_x = 1, d₀ = 9,1 → D ≈ 1.
        $ts = [[0.0, 0.0], [0.0, 0.0]];
        $latLon = [[11.0, 110.0], [11.0, 110.0833]];
        $adj = [[1], [0]];

        $near = (new DbscanService)->cluster(new NetworkNeighbors($ts, $latLon, $adj, 1, eps: 1.05, wX: 1.0, d0: 9.1), 2);
        $far = (new DbscanService)->cluster(new NetworkNeighbors($ts, $latLon, $adj, 1, eps: 0.9, wX: 1.0, d0: 9.1), 2);

        $this->assertSame([0, 0], $near);
        $this->assertSame([-1, -1], $far);
    }

    public function test_temperature_salinity_difference_splits_connected_cells(): void
    {
        // Chuỗi 0-1-2-3 liên thông, hai ô đầu ấm, hai ô sau lạnh (ΔzT = 2).
        $ts = [[1.0, 0.0], [1.0, 0.0], [-1.0, 0.0], [-1.0, 0.0]];
        $latLon = [[11.0, 110.0], [11.0, 110.0833], [11.0, 110.1667], [11.0, 110.25]];
        $adj = [[1], [0, 2], [1, 3], [2]];

        $labels = (new DbscanService)->cluster(new NetworkNeighbors($ts, $latLon, $adj, 1, eps: 0.5, wX: 0.0, d0: 9.1), 2);

        $this->assertSame([0, 0, 1, 1], $labels);
    }

    public function test_adaptive_eps_is_clamped_between_half_and_double(): void
    {
        // Ô 0 có láng giềng rất gần, ô 3 có láng giềng rất xa so với trung vị; ô 4 cô lập.
        $ts = [[0.0, 0.0], [0.01, 0.0], [0.5, 0.0], [5.0, 0.0], [0.0, 9.0]];
        $latLon = array_fill(0, 5, [11.0, 110.0]);
        $adj = [[1], [0, 2], [1, 3], [2], []];

        $eps = (new NetworkNeighbors($ts, $latLon, $adj, 1, eps: 1.0, wX: 0.0, d0: 9.1, adaptive: true, minPts: 2))->epsilons();

        foreach ($eps as $e) {
            $this->assertGreaterThanOrEqual(0.5, $e);
            $this->assertLessThanOrEqual(2.0, $e);
        }
        $this->assertSame(0.5, $eps[0]);
        $this->assertSame(2.0, $eps[3]);
        $this->assertSame(2.0, $eps[4]);
    }

    public function test_min_pts_counts_the_point_itself_like_sklearn(): void
    {
        // 3 điểm sát nhau: mỗi điểm có 2 láng giềng + chính nó = 3 → lõi khi MinPts = 3, nhiễu khi MinPts = 4.
        $x = [[0.0], [0.1], [0.2]];

        $this->assertSame([0, 0, 0], (new DbscanService)->cluster(new EuclideanNeighbors($x, 0.25), 3));
        $this->assertSame([-1, -1, -1], (new DbscanService)->cluster(new EuclideanNeighbors($x, 0.25), 4));
    }

    public function test_border_point_joins_cluster_but_does_not_expand_it(): void
    {
        // 0-1-2 dày đặc; 3 chỉ chạm 2 nên |N(3)| = 2 < 3 (điểm biên); 4 cách 3 là 0,35 > ε nên là nhiễu.
        $x = [[0.0], [0.1], [0.2], [0.5], [0.85]];

        $labels = (new DbscanService)->cluster(new EuclideanNeighbors($x, 0.31), 3);

        $this->assertSame([0, 0, 0, 0, -1], $labels);
    }
}
