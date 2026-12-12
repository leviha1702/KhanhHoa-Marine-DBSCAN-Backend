<?php

namespace App\Services\Evaluation;

use App\Models\ClusteringRun;
use App\Models\Region;
use Illuminate\Support\Facades\DB;

/** F6.5 thông tin cụm: số ô, diện tích xấp xỉ, nhiệt độ và độ mặn trung bình/min/max mỗi cụm (bỏ nhiễu). */
class ClusterSummary
{
    /** @return list<array<string, float|int>> */
    public static function forRun(ClusteringRun $run): array
    {
        $cellKm = Region::GRID_STEP * 111.32;
        $rows = DB::table('cluster_labels as l')->join('cells as c', 'c.id', '=', 'l.cell_id')
            ->join('observations as o', fn ($j) => $j->on('o.cell_id', '=', 'l.cell_id')
                ->where('o.dataset_version_id', $run->dataset_version_id)->where('o.time', $run->month))
            ->where('l.run_id', $run->id)->where('l.label', '>=', 0)
            ->groupBy('l.label')->orderBy('l.label')
            ->selectRaw('l.label, COUNT(*) size, SUM(COS(RADIANS(c.latitude))) cos_sum, AVG(o.thetao) t_mean, MIN(o.thetao) t_min, MAX(o.thetao) t_max, AVG(o.so) s_mean, MIN(o.so) s_min, MAX(o.so) s_max')
            ->get();

        return $rows->map(fn ($r) => [
            'label' => (int) $r->label, 'size' => (int) $r->size, 'area_km2' => round($cellKm * $cellKm * (float) $r->cos_sum, 1),
            't_mean' => round((float) $r->t_mean, 3), 't_min' => round((float) $r->t_min, 3), 't_max' => round((float) $r->t_max, 3),
            's_mean' => round((float) $r->s_mean, 3), 's_min' => round((float) $r->s_min, 3), 's_max' => round((float) $r->s_max, 3),
        ])->all();
    }

    /**
     * Nhãn theo thứ tự ô của lưới công khai (/public/regions/{id}/grid); ô không có trong lần chạy = -1.
     *
     * @param  list<array{0: int}>  $gridCells
     * @return list<int>
     */
    public static function labelsOnGrid(ClusteringRun $run, array $gridCells): array
    {
        $byCell = DB::table('cluster_labels')->where('run_id', $run->id)->pluck('label', 'cell_id');

        return array_map(fn ($c) => (int) ($byCell[$c[0]] ?? -1), $gridCells);
    }
}
