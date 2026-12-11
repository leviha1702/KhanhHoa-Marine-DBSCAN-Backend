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
    /** Phiên bản mã thuật toán (G1: không có cột; đổi thuật toán thì tăng số và ghi changelog). */
    public const ALGO_VERSION = '1.0.0';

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
