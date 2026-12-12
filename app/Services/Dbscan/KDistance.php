<?php

namespace App\Services\Dbscan;

use App\Models\ClusteringRun;
use App\Models\GridNetwork;

/**
 * F4.2 gợi ý tham số: khoảng cách từ mỗi ô tới láng giềng thứ k (không tính chính nó) theo đúng thước đo của biến thể
 * (F4.3, F4.4: Euclidean trên đặc trưng có trọng số; F4.5: D(p, q) trên ứng viên h bước), sắp tăng dần;
 * ε gợi ý tại điểm gãy = điểm xa nhất tới đường nối hai đầu đường cong. MinPts gợi ý = k.
 */
class KDistance
{
    public function __construct(private RunInputLoader $loader) {}

    /** @return array{distances: list<float>, suggested_eps: float, suggested_min_pts: int, points: int} */
    public function compute(int $versionId, string $month, string $method, int $k, float $wT, float $wS, float $wX, ?GridNetwork $network): array
    {
        $in = $this->loader->month($versionId, $month);
        if (in_array($method, ClusteringRun::NETWORK_METHODS, true) && $network) {
            $ts = DbscanService::features('baseline', $in['t'], $in['s'], [], [], $wT, $wS, 0.0);
            $net = $this->loader->network($network->id, $in['ids']);
            $kd = (new NetworkNeighbors($ts, array_map(null, $in['lat'], $in['lon']), $net['adjacency'], $network->h, INF, $wX, $net['d0']))->kDistances($k);
        } else {
            $kd = self::euclidean(DbscanService::features($method === 'spatial' ? 'spatial' : 'baseline', $in['t'], $in['s'], $in['lat'], $in['lon'], $wT, $wS, $wX), $k);
        }
        sort($kd);
        $n = count($kd);
        if ($n === 0) {
            return ['distances' => [], 'suggested_eps' => 0.0, 'suggested_min_pts' => $k, 'points' => 0];
        }
        $knee = self::knee($kd);
        $sample = [];
        foreach ($kd as $i => $d) {
            if ($i % 4 === 0 || $i === $n - 1) {
                $sample[] = round($d, 3);
            }
        }

        return ['distances' => $sample, 'suggested_eps' => max(0.01, round($kd[$knee], 2)), 'suggested_min_pts' => $k, 'points' => $n];
    }

    /**
     * @param  list<list<float>>  $x
     * @return list<float>
     */
    public static function euclidean(array $x, int $k): array
    {
        $n = count($x);
        $dim = $n ? count($x[0]) : 0;
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $row = [];
            $p = $x[$i];
            for ($j = 0; $j < $n; $j++) {
                if ($j === $i) {
                    continue;
                }
                $sum = 0.0;
                for ($d = 0; $d < $dim; $d++) {
                    $v = $p[$d] - $x[$j][$d];
                    $sum += $v * $v;
                }
                $row[] = $sum;
            }
            if (count($row) >= $k) {
                sort($row);
                $out[] = sqrt($row[$k - 1]);
            }
        }

        return $out;
    }

    /** @param list<float> $sorted */
    public static function knee(array $sorted): int
    {
        $n = count($sorted);
        $x2 = $n - 1;
        $y1 = $sorted[0];
        $y2 = $sorted[$n - 1];
        $best = 0;
        $bestD = -1.0;
        foreach ($sorted as $i => $y) {
            $d = abs(($y2 - $y1) * $i - $x2 * $y + $x2 * $y1);
            if ($d > $bestD) {
                $bestD = $d;
                $best = $i;
            }
        }

        return $best;
    }
}
