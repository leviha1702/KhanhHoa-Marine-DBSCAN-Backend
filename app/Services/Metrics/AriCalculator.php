<?php

namespace App\Services\Metrics;

use InvalidArgumentException;

/**
 * Adjusted Rand Index (F5.4 độ ổn định giữa hai tháng liền nhau), tính bằng PHP (chốt 2026-12-04).
 * Cùng công thức sklearn.metrics.adjusted_rand_score (ma trận nhầm lẫn theo cặp); nhiễu -1 là một nhãn như mọi nhãn khác.
 */
class AriCalculator
{
    /**
     * @param  list<int>  $a
     * @param  list<int>  $b
     */
    public static function ari(array $a, array $b): float
    {
        $n = count($a);
        if ($n !== count($b)) {
            throw new InvalidArgumentException('Hai dãy nhãn phải cùng độ dài.');
        }
        $cells = [];
        $rows = [];
        $cols = [];
        foreach ($a as $i => $x) {
            $y = $b[$i];
            $cells["{$x}|{$y}"] = ($cells["{$x}|{$y}"] ?? 0) + 1;
            $rows[$x] = ($rows[$x] ?? 0) + 1;
            $cols[$y] = ($cols[$y] ?? 0) + 1;
        }
        $sq = fn (array $xs) => array_sum(array_map(fn ($v) => (float) $v * $v, $xs));
        $sumSquares = $sq($cells);
        $tp = $sumSquares - $n;
        $fp = $sq($cols) - $sumSquares;
        $fn = $sq($rows) - $sumSquares;
        $tn = (float) $n * $n - $fp - $fn - $sumSquares;
        if ($fn == 0.0 && $fp == 0.0) {
            return 1.0;
        }

        return 2.0 * ($tp * $tn - $fn * $fp) / (($tp + $fn) * ($fn + $tn) + ($tp + $fp) * ($fp + $tn));
    }

    /**
     * ARI trên các ô chung của hai lần chạy (ô có ở cả hai tháng).
     *
     * @param  array<int, int>  $labelsByCellA  cell_id → nhãn
     * @param  array<int, int>  $labelsByCellB
     */
    public static function overCommonCells(array $labelsByCellA, array $labelsByCellB): ?float
    {
        $common = array_intersect_key($labelsByCellA, $labelsByCellB);
        if (count($common) < 2) {
            return null;
        }
        $a = [];
        $b = [];
        foreach ($common as $cell => $label) {
            $a[] = $label;
            $b[] = $labelsByCellB[$cell];
        }

        return self::ari($a, $b);
    }
}
