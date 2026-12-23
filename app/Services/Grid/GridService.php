<?php

namespace App\Services\Grid;

use App\Models\DatasetVersion;
use App\Models\Observation;
use App\Models\Region;
use App\Support\SafeCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Hình học lưới của vùng (tải một lần, mục 10.2 #10) và mảng giá trị theo tháng (cùng thứ tự ô).
 * Cache Redis: khdb:v1:grid:region:{id} (24 giờ, xóa khi nhập/kích hoạt) và khdb:v1:values:version:{id}:month:{m}.
 */
class GridService
{
    /** @return array<string, mixed>|null */
    public function grid(Region $region): ?array
    {
        $version = $region->activeVersion;
        if (! $version) {
            return null;
        }

        return SafeCache::remember(Region::gridCacheKey($region->id), 86400, function () use ($region, $version) {
            $cells = DB::table('cells')
                ->whereIn('id', Observation::query()->select('cell_id')->where('dataset_version_id', $version->id))
                ->orderBy('row')->orderBy('col')
                ->get(['id', 'row', 'col', 'latitude', 'longitude']);
            $dom = DB::table('observations')->where('dataset_version_id', $version->id)
                ->selectRaw('MIN(thetao) t0, MAX(thetao) t1, MIN(so) s0, MAX(so) s1')->first();

            return [
                'region_id' => $region->id,
                'dataset_version_id' => $version->id,
                'step' => round(Region::GRID_STEP, 6),
                'grid' => ['rows' => (int) $cells->max('row') + 1, 'cols' => (int) $cells->max('col') + 1],
                'domain' => ['t' => [round((float) $dom->t0, 2), round((float) $dom->t1, 2)], 's' => [round((float) $dom->s0, 2), round((float) $dom->s1, 2)]],
                'months' => $version->months(),
                'cells' => $cells->map(fn ($c) => [(int) $c->id, (int) $c->row, (int) $c->col, (float) $c->latitude, (float) $c->longitude])->all(),
            ];
        });
    }

    /**
     * $exact = true: giá trị gốc trong CSDL, dùng cho tính toán (trọng số cạnh). Mặc định làm tròn để gửi bản đồ;
     * không dùng bản làm tròn để tính z-score vì vùng có độ lệch chuẩn nhỏ sẽ lệch đáng kể.
     *
     * @return array{t: list<float|null>, s: list<float|null>, u: list<float|null>, v: list<float|null>}|null
     */
    public function values(Region $region, string $month, bool $exact = false): ?array
    {
        $grid = $this->grid($region);
        if (! $grid || ! in_array($month, $grid['months'], true)) {
            return null;
        }
        $vid = $grid['dataset_version_id'];
        $key = DatasetVersion::valuesKey($vid, $month).($exact ? ':exact' : '');
        $r = fn (float $x, int $d) => $exact ? $x : round($x, $d);

        return SafeCache::remember($key, 86400, function () use ($grid, $vid, $month, $r) {
            $rows = DB::table('observations')->where('dataset_version_id', $vid)->where('time', $month)
                ->get(['cell_id', 'thetao', 'so', 'uo', 'vo'])->keyBy('cell_id');
            $out = ['t' => [], 's' => [], 'u' => [], 'v' => []];
            foreach ($grid['cells'] as [$id]) {
                $o = $rows[$id] ?? null;
                $out['t'][] = $o ? $r((float) $o->thetao, 3) : null;
                $out['s'][] = $o ? $r((float) $o->so, 3) : null;
                $out['u'][] = $o && $o->uo !== null ? $r((float) $o->uo, 4) : null;
                $out['v'][] = $o && $o->vo !== null ? $r((float) $o->vo, 4) : null;
            }

            return $out;
        });
    }
}
