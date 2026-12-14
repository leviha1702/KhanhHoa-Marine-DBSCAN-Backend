<?php

namespace App\Services\Dbscan;

use InvalidArgumentException;

/**
 * DBSCAN tự cài (không gọi thư viện phân cụm), dùng chung cho 3 biến thể F4.3-F4.5; chỉ cách tìm lân cận khác nhau.
 * Vòng mở rộng cụm chép đúng sklearn (`_dbscan_inner`): điểm lõi khi |N(p)| ≥ MinPts (tính cả p),
 * duyệt điểm theo chỉ số tăng dần, mở rộng bằng ngăn xếp, nhãn cụm 0, 1, ... theo thứ tự gặp, nhiễu = -1.
 * Nhờ vậy F4.3, F4.4 cho nhãn giống hệt sklearn.cluster.DBSCAN(algorithm='brute') (test DbscanSklearnTest).
 */
class DbscanService
{
    /**
     * Phiên bản mã thuật toán (G1: không có cột; đổi thuật toán thì tăng số và ghi changelog).
     * 1.1.0 (2026-12-14): F4.5 có Δ tùy chọn (clusterHomogeneous), F5.1 thêm within_cluster_sd, largest_cluster_ratio.
     */
    public const ALGO_VERSION = '1.1.0';

    /** @return list<int> nhãn cụm từng điểm, -1 = nhiễu */
    public function cluster(NeighborStrategy $strategy, int $minPts): array
    {
        if ($minPts < 1) {
            throw new InvalidArgumentException('MinPts phải ≥ 1.');
        }
        $n = $strategy->count();
        $neighbors = [];
        $core = [];
        for ($i = 0; $i < $n; $i++) {
            $neighbors[$i] = $strategy->neighbors($i);
            $core[$i] = count($neighbors[$i]) >= $minPts;
        }

        $labels = array_fill(0, $n, -1);
        $label = 0;
        for ($i = 0; $i < $n; $i++) {
            if ($labels[$i] !== -1 || ! $core[$i]) {
                continue;
            }
            $p = $i;
            $stack = [];
            while (true) {
                if ($labels[$p] === -1) {
                    $labels[$p] = $label;
                    if ($core[$p]) {
                        foreach ($neighbors[$p] as $q) {
                            if ($labels[$q] === -1) {
                                $stack[] = $q;
                            }
                        }
                    }
                }
                if (! $stack) {
                    break;
                }
                $p = array_pop($stack);
            }
            $label++;
        }

        return $labels;
    }

    /**
     * F4.5 có ngưỡng đồng nhất cụm Δ (chốt 2026-12-14, theo ý tưởng ST-DBSCAN của Birant & Kut, 2007).
     * Mở rộng cụm như cluster(), nhưng một ô chỉ được gán vào cụm khi ‖f(q) − trung bình hiện tại của cụm‖ ≤ Δ,
     * f = [w_t·zT, w_s·zS]; ô bị từ chối vẫn có thể vào cụm khác sau. Chống hiệu ứng nối chuỗi: T, S đổi từ từ giữa các ô kề
     * nên không có Δ thì cả vùng biển dễ nối thành 1 cụm. Sau đó gộp các cụm kề nhau có trung bình gần nhau (mergeAdjacent).
     *
     * @param  list<list<float>>  $features  f từng ô, cùng thứ tự với $strategy
     * @param  list<list<int>>  $adjacency  ô kề 1 bước theo cạnh mạng lưới
     * @return list<int>
     */
    public function clusterHomogeneous(NeighborStrategy $strategy, int $minPts, array $features, float $delta, array $adjacency): array
    {
        if ($minPts < 1) {
            throw new InvalidArgumentException('MinPts phải ≥ 1.');
        }
        if ($delta <= 0) {
            throw new InvalidArgumentException('Δ phải lớn hơn 0.');
        }
        $n = $strategy->count();
        $neighbors = [];
        $core = [];
        for ($i = 0; $i < $n; $i++) {
            $neighbors[$i] = $strategy->neighbors($i);
            $core[$i] = count($neighbors[$i]) >= $minPts;
        }
        $dim = $n ? count($features[0]) : 0;

        $labels = array_fill(0, $n, -1);
        $label = 0;
        for ($i = 0; $i < $n; $i++) {
            if ($labels[$i] !== -1 || ! $core[$i]) {
                continue;
            }
            $sum = array_fill(0, $dim, 0.0);
            $count = 0;
            $p = $i;
            $stack = [];
            while (true) {
                if ($labels[$p] === -1 && ($count === 0 || self::distanceToMean($features[$p], $sum, $count) <= $delta)) {
                    $labels[$p] = $label;
                    foreach ($features[$p] as $d => $v) {
                        $sum[$d] += $v;
                    }
                    $count++;
                    if ($core[$p]) {
                        foreach ($neighbors[$p] as $q) {
                            if ($labels[$q] === -1) {
                                $stack[] = $q;
                            }
                        }
                    }
                }
                if (! $stack) {
                    break;
                }
                $p = array_pop($stack);
            }
            $label++;
        }

        return self::mergeAdjacent($labels, $features, $adjacency, $delta);
    }

    /**
     * Gộp cặp cụm có ít nhất một cạnh mạng lưới nối hai ô của chúng và trung bình f cách nhau ≤ Δ; mỗi vòng gộp cặp gần nhất
     * (hòa thì cặp nhãn nhỏ hơn), lặp tới khi không còn cặp nào. Cuối cùng đánh lại nhãn 0, 1, ... theo ô có chỉ số nhỏ nhất.
     *
     * @param  list<int>  $labels
     * @param  list<list<float>>  $features
     * @param  list<list<int>>  $adjacency
     * @return list<int>
     */
    public static function mergeAdjacent(array $labels, array $features, array $adjacency, float $delta): array
    {
        $dim = $features ? count($features[0]) : 0;
        while (true) {
            $sum = [];
            $count = [];
            foreach ($labels as $i => $k) {
                if ($k < 0) {
                    continue;
                }
                $count[$k] = ($count[$k] ?? 0) + 1;
                for ($d = 0; $d < $dim; $d++) {
                    $sum[$k][$d] = ($sum[$k][$d] ?? 0.0) + $features[$i][$d];
                }
            }
            $best = null;
            foreach ($adjacency as $i => $js) {
                $a = $labels[$i];
                if ($a < 0) {
                    continue;
                }
                foreach ($js as $j) {
                    $b = $labels[$j];
                    if ($b <= $a) {
                        continue;
                    }
                    $dist = 0.0;
                    for ($d = 0; $d < $dim; $d++) {
                        $v = $sum[$a][$d] / $count[$a] - $sum[$b][$d] / $count[$b];
                        $dist += $v * $v;
                    }
                    $dist = sqrt($dist);
                    if ($dist <= $delta && ($best === null || $dist < $best[0] || ($dist === $best[0] && [$a, $b] < [$best[1], $best[2]]))) {
                        $best = [$dist, $a, $b];
                    }
                }
            }
            if ($best === null) {
                break;
            }
            foreach ($labels as $i => $k) {
                if ($k === $best[2]) {
                    $labels[$i] = $best[1];
                }
            }
        }

        $map = [];
        foreach ($labels as $i => $k) {
            if ($k >= 0) {
                $map[$k] ??= count($map);
                $labels[$i] = $map[$k];
            }
        }

        return $labels;
    }

    /**
     * @param  list<float>  $x
     * @param  list<float>  $sum
     */
    private static function distanceToMean(array $x, array $sum, int $count): float
    {
        $s = 0.0;
        foreach ($x as $d => $v) {
            $diff = $v - $sum[$d] / $count;
            $s += $diff * $diff;
        }

        return sqrt($s);
    }

    /**
     * Vector đặc trưng cho F4.3 (baseline: [w_t·zT, w_s·zS]) và F4.4 (spatial: thêm [w_x·zLat, w_x·zLon]).
     * z-score theo tháng trên các ô có số đo, độ lệch chuẩn tổng thể (G7: cố định z-score).
     *
     * @param  list<float>  $t
     * @param  list<float>  $s
     * @param  list<float>  $lat
     * @param  list<float>  $lon
     * @return list<list<float>>
     */
    public static function features(string $method, array $t, array $s, array $lat, array $lon, float $wT, float $wS, float $wX): array
    {
        $zt = self::zscore($t);
        $zs = self::zscore($s);
        $spatial = $method === 'spatial';
        $zlat = $spatial ? self::zscore($lat) : [];
        $zlon = $spatial ? self::zscore($lon) : [];
        $out = [];
        foreach ($zt as $i => $v) {
            $row = [$wT * $v, $wS * $zs[$i]];
            if ($spatial) {
                $row[] = $wX * $zlat[$i];
                $row[] = $wX * $zlon[$i];
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * @param  list<float>  $xs
     * @return list<float>
     */
    public static function zscore(array $xs): array
    {
        $n = count($xs);
        if ($n === 0) {
            return [];
        }
        $mean = array_sum($xs) / $n;
        $var = 0.0;
        foreach ($xs as $x) {
            $var += ($x - $mean) ** 2;
        }
        $sd = sqrt($var / $n) ?: 1.0;

        return array_map(fn ($x) => ($x - $mean) / $sd, $xs);
    }
}
