<?php

namespace App\Services\Dbscan;

use App\Models\ClusteringRun;
use Illuminate\Support\Facades\DB;

/** Nạp dữ liệu cho một lần chạy: số đo một tháng (thứ tự ô theo row, col) và cạnh mạng lưới (F4.5). */
class RunInputLoader
{
    /**
     * @return array{ids: list<int>, rows: list<int>, cols: list<int>, lat: list<float>, lon: list<float>, t: list<float>, s: list<float>}
     */
    public function month(int $versionId, string $month): array
    {
        $out = ['ids' => [], 'rows' => [], 'cols' => [], 'lat' => [], 'lon' => [], 't' => [], 's' => []];
        $rows = DB::table('observations as o')->join('cells as c', 'c.id', '=', 'o.cell_id')
            ->where('o.dataset_version_id', $versionId)->where('o.time', $month)
            ->orderBy('c.row')->orderBy('c.col')
            ->get(['c.id', 'c.row', 'c.col', 'c.latitude', 'c.longitude', 'o.thetao', 'o.so']);
        foreach ($rows as $r) {
            $out['ids'][] = (int) $r->id;
            $out['rows'][] = (int) $r->row;
            $out['cols'][] = (int) $r->col;
            $out['lat'][] = (float) $r->latitude;
            $out['lon'][] = (float) $r->longitude;
            $out['t'][] = (float) $r->thetao;
            $out['s'][] = (float) $r->so;
        }

        return $out;
    }

    /**
     * Danh sách kề theo chỉ số ô của $ids và d₀ = trung vị độ dài cạnh (km). Ô không thuộc mạng lưới không có cạnh.
     *
     * @param  list<int>  $ids
     * @return array{adjacency: list<list<int>>, d0: float}
     */
    public function network(int $networkId, array $ids): array
    {
        $index = array_flip($ids);
        $adj = array_fill(0, count($ids), []);
        $lengths = [];
        foreach (DB::table('grid_edges')->where('network_id', $networkId)->get(['from_cell_id', 'to_cell_id', 'distance']) as $e) {
            $lengths[] = (float) $e->distance;
            if (isset($index[$e->from_cell_id], $index[$e->to_cell_id])) {
                $a = $index[$e->from_cell_id];
                $b = $index[$e->to_cell_id];
                $adj[$a][] = $b;
                $adj[$b][] = $a;
            }
        }
        sort($lengths);
        $m = count($lengths);
        $d0 = $m === 0 ? 1.0 : ($m % 2 ? $lengths[intdiv($m, 2)] : ($lengths[$m / 2 - 1] + $lengths[$m / 2]) / 2);

        return ['adjacency' => $adj, 'd0' => $d0];
    }

    /** Nhãn cụm của lần chạy: F4.5 có delta dùng clusterHomogeneous, còn lại dùng cluster() (khớp sklearn với F4.3, F4.4). */
    public function labels(DbscanService $dbscan, ClusteringRun $run, array $in): array
    {
        if (! $run->usesNetwork() || $run->delta === null) {
            return $dbscan->cluster($this->strategy($run, $in), $run->min_pts);
        }
        $ts = DbscanService::features('baseline', $in['t'], $in['s'], [], [], $run->w_t, $run->w_s, 0.0);
        $net = $this->network((int) $run->network_id, $in['ids']);

        return $dbscan->clusterHomogeneous($this->networkStrategy($run, $in, $ts, $net), $run->min_pts, $ts, $run->delta, $net['adjacency']);
    }

    /** Cách tìm lân cận theo biến thể của lần chạy. */
    public function strategy(ClusteringRun $run, array $in): NeighborStrategy
    {
        if (! $run->usesNetwork()) {
            $x = DbscanService::features($run->method, $in['t'], $in['s'], $in['lat'], $in['lon'], $run->w_t, $run->w_s, $run->w_x);

            return new EuclideanNeighbors($x, $run->eps);
        }
        $ts = DbscanService::features('baseline', $in['t'], $in['s'], [], [], $run->w_t, $run->w_s, 0.0);

        return $this->networkStrategy($run, $in, $ts, $this->network((int) $run->network_id, $in['ids']));
    }

    /**
     * @param  list<list<float>>  $ts
     * @param  array{adjacency: list<list<int>>, d0: float}  $net
     */
    private function networkStrategy(ClusteringRun $run, array $in, array $ts, array $net): NetworkNeighbors
    {
        return new NetworkNeighbors($ts, array_map(null, $in['lat'], $in['lon']), $net['adjacency'], (int) $run->network->h, $run->eps, $run->w_x, $net['d0'],
            adaptive: $run->method === 'network_adaptive', minPts: $run->min_pts);
    }
}
