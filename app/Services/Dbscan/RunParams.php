<?php

namespace App\Services\Dbscan;

use App\Models\ClusteringRun;

/** Chuẩn hóa tham số lần chạy và tìm lần chạy trùng để dùng lại (10.2 #4, G1) - dùng chung cho lần chạy lẻ và lô. */
class RunParams
{
    /**
     * Δ chỉ giữ lại cho F4.5 (network, network_adaptive); các thuật toán khác luôn NULL để so khớp lần chạy trùng đúng.
     *
     * @return array{dataset_version_id: int, method: string, month: string, eps: float, min_pts: int, w_t: float, w_s: float, w_x: float, delta: ?float, network_id: ?int}
     */
    public static function make(int $versionId, string $method, string $month, float $eps, int $minPts, float $wT, float $wS, float $wX, ?int $networkId, ?float $delta = null): array
    {
        $net = in_array($method, ClusteringRun::NETWORK_METHODS, true);

        return [
            'dataset_version_id' => $versionId, 'method' => $method, 'month' => $month, 'eps' => $eps, 'min_pts' => $minPts,
            'w_t' => $wT, 'w_s' => $wS, 'w_x' => $method === 'baseline' ? 0.0 : $wX, 'delta' => $net ? $delta : null, 'network_id' => $net ? $networkId : null,
        ];
    }

    /** BUG-R1-11: lần chạy cùng tham số đang chờ hoặc đang chạy (chưa có kết quả, sẽ chạy bằng ALGO_VERSION hiện tại); $before: chỉ lần chạy tạo trước id này (BUG-R2-15). */
    public static function inProgress(array $params, ?int $before = null): ?ClusteringRun
    {
        return ClusteringRun::where($params)->whereIn('status', ['queued', 'running'])
            ->when($before, fn ($q) => $q->where('id', '<', $before))->orderBy('id')->first(); // BUG-R3-A2-1: bản cũ nhất, không phải bản trùng sắp rút lui
    }

    /** Lần chạy đã xong, cùng tham số, cùng ALGO_VERSION. */
    public static function reusable(array $params): ?ClusteringRun
    {
        return ClusteringRun::where($params)->where('status', 'done')->orderByDesc('id')->get()
            ->first(fn (ClusteringRun $r) => ($r->meta()['algo_version'] ?? null) === DbscanService::ALGO_VERSION);
    }
}
