<?php

namespace App\Services\Dbscan;

use App\Services\Grid\NetworkBuilder;

/**
 * Lân cận trên mạng lưới (F4.5 DBSCAN cải tiến, chốt 2026-12-11):
 *  - ứng viên của p: các ô đi được từ p qua tối đa h cạnh của mạng lưới;
 *  - D(p, q) = √[(w_t·ΔzT)² + (w_s·ΔzS)² + (w_x·d_km(p, q)/d₀)²], d_km haversine, d₀ trung vị độ dài cạnh;
 *  - N(p) = {p} ∪ {q ứng viên : D(p, q) ≤ ε_p}.
 * ε_p = ε, hoặc với ε thích nghi (network_adaptive, G4): ε_p = ε·clamp(k_p / trung vị k, 0,5; 2),
 * k_p là D tới ứng viên gần thứ (MinPts − 1) của p (thiếu ứng viên: hệ số 2).
 * Nút không có cạnh (cô lập) chỉ có chính nó trong N(p) nên luôn là nhiễu.
 */
class NetworkNeighbors implements NeighborStrategy
{
    public const ADAPTIVE_MIN = 0.5;

    public const ADAPTIVE_MAX = 2.0;

    /** @var list<list<int>> */
    private array $candidates = [];

    /** @var list<list<float>> D tới từng ứng viên, cùng thứ tự $candidates */
    private array $dist = [];

    /** @var list<float> */
    private array $epsOf = [];

    /**
     * @param  list<array{0: float, 1: float}>  $ts  [w_t·zT, w_s·zS] mỗi ô
     * @param  list<array{0: float, 1: float}>  $latLon  [vĩ độ, kinh độ] mỗi ô
     * @param  list<list<int>>  $adjacency  ô kề 1 bước theo cạnh mạng lưới
     */
    public function __construct(array $ts, array $latLon, array $adjacency, int $h, float $eps, float $wX, float $d0, bool $adaptive = false, int $minPts = 2)
    {
        $n = count($ts);
        $d0 = $d0 > 0 ? $d0 : 1.0;
        for ($i = 0; $i < $n; $i++) {
            $cand = self::withinHops($adjacency, $i, $h);
            $row = [];
            foreach ($cand as $j) {
                $dt = $ts[$i][0] - $ts[$j][0];
                $ds = $ts[$i][1] - $ts[$j][1];
                $dx = $wX > 0 ? $wX * NetworkBuilder::haversineKm($latLon[$i][0], $latLon[$i][1], $latLon[$j][0], $latLon[$j][1]) / $d0 : 0.0;
                $row[] = sqrt($dt * $dt + $ds * $ds + $dx * $dx);
            }
            $this->candidates[] = $cand;
            $this->dist[] = $row;
        }
        $this->epsOf = $adaptive ? $this->adaptiveEps($eps, max(1, $minPts - 1)) : array_fill(0, $n, $eps);
    }

    public function count(): int
    {
        return count($this->candidates);
    }

    public function neighbors(int $i): array
    {
        $out = [$i];
        foreach ($this->candidates[$i] as $k => $j) {
            if ($this->dist[$i][$k] <= $this->epsOf[$i]) {
                $out[] = $j;
            }
        }
        sort($out);

        return $out;
    }

    /**
     * F4.2: D tới ứng viên gần thứ k của từng ô (bỏ ô có ít hơn k ứng viên trên mạng lưới).
     *
     * @return list<float>
     */
    public function kDistances(int $k): array
    {
        $out = [];
        foreach ($this->dist as $row) {
            if (count($row) >= $k) {
                sort($row);
                $out[] = $row[$k - 1];
            }
        }

        return $out;
    }

    /** @return list<float> ε dùng cho từng ô (bằng ε nếu không thích nghi). */
    public function epsilons(): array
    {
        return $this->epsOf;
    }

    /** @return list<float> */
    private function adaptiveEps(float $eps, int $k): array
    {
        $kd = [];
        foreach ($this->dist as $i => $row) {
            sort($row);
            $kd[$i] = count($row) >= $k ? $row[$k - 1] : INF;
        }
        $finite = array_values(array_filter($kd, 'is_finite'));
        sort($finite);
        $m = count($finite);
        $median = $m === 0 ? 0.0 : ($m % 2 ? $finite[intdiv($m, 2)] : ($finite[$m / 2 - 1] + $finite[$m / 2]) / 2);

        return array_map(function (float $d) use ($eps, $median) {
            $f = ! is_finite($d) || $median <= 0 ? self::ADAPTIVE_MAX : $d / $median;

            return $eps * min(self::ADAPTIVE_MAX, max(self::ADAPTIVE_MIN, $f));
        }, $kd);
    }

    /**
     * Các ô đi được từ $start qua 1..$h cạnh (BFS), không gồm $start, tăng dần.
     *
     * @param  list<list<int>>  $adj
     * @return list<int>
     */
    public static function withinHops(array $adj, int $start, int $h): array
    {
        $seen = [$start => true];
        $frontier = [$start];
        for ($step = 0; $step < $h && $frontier; $step++) {
            $next = [];
            foreach ($frontier as $u) {
                foreach ($adj[$u] ?? [] as $v) {
                    if (! isset($seen[$v])) {
                        $seen[$v] = true;
                        $next[] = $v;
                    }
                }
            }
            $frontier = $next;
        }
        unset($seen[$start]);
        $out = array_keys($seen);
        sort($out);

        return $out;
    }
}
