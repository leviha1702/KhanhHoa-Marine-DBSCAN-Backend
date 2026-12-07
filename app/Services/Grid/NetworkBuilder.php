<?php

namespace App\Services\Grid;

use App\Models\GridNetwork;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * F3.1 sinh nút: ô có số đo hợp lệ ở mọi tháng của phiên bản đang dùng (mạng cố định theo thời gian).
 * F3.2 sinh cạnh: nối ô kề 4 hoặc 8 hướng, mỗi cặp một lần; cạnh chéo chỉ tạo khi hai ô bên cạnh không đều là đất liền.
 * F3.3 trọng số: lưu khoảng cách tâm ô (km); phần theo ΔT, ΔS, dòng chảy tính lúc xem/chạy (weights()).
 */
class NetworkBuilder
{
    /** @return array<string, mixed> Thống kê mạng. */
    public function build(GridNetwork $network): array
    {
        $version = $network->region->activeVersion;
        if (! $version) {
            throw new RuntimeException('Vùng chưa có phiên bản dữ liệu đang dùng.');
        }
        $monthCount = count($version->months());
        $nodeIds = DB::table('observations')->where('dataset_version_id', $version->id)
            ->groupBy('cell_id')->havingRaw('COUNT(*) = ?', [$monthCount])->pluck('cell_id');
        $cells = DB::table('cells')->whereIn('id', $nodeIds)->get(['id', 'row', 'col', 'latitude', 'longitude']);
        $at = [];
        foreach ($cells as $c) {
            $at[$c->row.':'.$c->col] = $c;
        }

        $dirs = [[0, 1], [1, 0]];
        if ($network->connectivity === 8) {
            $dirs[] = [1, 1];
            $dirs[] = [1, -1];
        }
        $edges = [];
        $degree = array_fill_keys($nodeIds->all(), 0);
        foreach ($cells as $a) {
            foreach ($dirs as [$dr, $dc]) {
                $b = $at[($a->row + $dr).':'.($a->col + $dc)] ?? null;
                if (! $b) {
                    continue;
                }
                if ($dr !== 0 && $dc !== 0 && ! isset($at[($a->row + $dr).':'.$a->col]) && ! isset($at[$a->row.':'.($a->col + $dc)])) {
                    continue; // cả hai ô bên cạnh là đất liền: không nối vắt qua mũi đất
                }
                $edges[] = ['network_id' => $network->id, 'from_cell_id' => $a->id, 'to_cell_id' => $b->id,
                    'distance' => round(self::haversineKm((float) $a->latitude, (float) $a->longitude, (float) $b->latitude, (float) $b->longitude), 4)];
                $degree[$a->id]++;
                $degree[$b->id]++;
            }
        }

        DB::transaction(function () use ($network, $edges, $cells) {
            $network->edges()->delete();
            foreach (array_chunk($edges, 1000) as $chunk) {
                DB::table('grid_edges')->insert($chunk);
            }
            $network->forceFill(['node_count' => $cells->count(), 'edge_count' => count($edges)])->save();
        });

        $n = max(1, $cells->count());

        return [
            'dataset_version_id' => $version->id,
            'months' => $monthCount,
            'node_count' => $cells->count(),
            'edge_count' => count($edges),
            'degree_avg' => round(2 * count($edges) / $n, 3),
            'degree_max' => $degree ? max($degree) : 0,
            'isolated_count' => count(array_filter($degree, fn ($d) => $d === 0)),
            'excluded_cells' => DB::table('cells')->where('region_id', $network->region_id)->count() - $cells->count(),
        ];
    }

    /**
     * w_ij = exp(-α ΔT² - β ΔS²) · (1 + γ |cos θ|), ΔT, ΔS là chênh lệch z-score trong tháng; θ: góc giữa dòng chảy trung bình và hướng cạnh.
     *
     * @param  list<array{0:int,1:int}>  $pairs  cặp chỉ số ô
     * @param  array{t: list<float|null>, s: list<float|null>, u: list<float|null>, v: list<float|null>}  $values
     * @param  list<array{0:int,1:int,2:int,3:float,4:float}>  $cells
     * @return list<float|null>
     */
    public static function weights(array $pairs, array $values, array $cells, float $alpha, float $beta, float $gamma): array
    {
        $z = function (array $xs) {
            $vals = array_values(array_filter($xs, fn ($x) => $x !== null));
            $n = count($vals);
            if ($n === 0) {
                return $xs;
            }
            $mean = array_sum($vals) / $n;
            $sd = sqrt(array_sum(array_map(fn ($x) => ($x - $mean) ** 2, $vals)) / $n) ?: 1.0;

            return array_map(fn ($x) => $x === null ? null : ($x - $mean) / $sd, $xs);
        };
        $zt = $z($values['t']);
        $zs = $z($values['s']);
        $out = [];
        foreach ($pairs as [$i, $j]) {
            if ($zt[$i] === null || $zt[$j] === null || $zs[$i] === null || $zs[$j] === null) {
                $out[] = null;

                continue;
            }
            $w = exp(-$alpha * ($zt[$i] - $zt[$j]) ** 2 - $beta * ($zs[$i] - $zs[$j]) ** 2);
            if ($gamma > 0) {
                $u = (($values['u'][$i] ?? 0) + ($values['u'][$j] ?? 0)) / 2;
                $v = (($values['v'][$i] ?? 0) + ($values['v'][$j] ?? 0)) / 2;
                $dx = ($cells[$j][4] - $cells[$i][4]) * cos(deg2rad(($cells[$i][3] + $cells[$j][3]) / 2));
                $dy = $cells[$j][3] - $cells[$i][3];
                $norm = hypot($u, $v) * hypot($dx, $dy);
                $cos = $norm > 0 ? ($u * $dx + $v * $dy) / $norm : 0.0;
                $w *= 1 + $gamma * abs($cos);
            }
            $out[] = round($w, 4);
        }

        return $out;
    }

    public static function haversineKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r = 6371.0088;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;

        return 2 * $r * asin(min(1.0, sqrt($a)));
    }
}
