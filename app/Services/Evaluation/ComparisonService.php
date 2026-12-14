<?php

namespace App\Services\Evaluation;

use App\Models\ClusteringRun;
use App\Models\RunBatch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * F5.2 bảng, F5.3 biểu đồ, F5.4 ARI: chỉ đọc chỉ số đã lưu (F5.1, FinalizeBatchJob), không chạy lại thuật toán hay Python.
 * Tập so sánh nội bộ = các lần chạy của một lô (một cấu hình cho nhiều tháng × thuật toán), gồm lần chạy dùng lại.
 */
class ComparisonService
{
    public const METHOD_ORDER = ['baseline', 'spatial', 'network', 'network_adaptive'];

    private const METRICS = ['silhouette', 'davies_bouldin', 'noise_ratio', 'n_clusters', 'spatial_fragments', 'within_cluster_sd', 'largest_cluster_ratio', 'runtime_ms'];

    /** @return list<int> */
    public function batchRunIds(RunBatch $batch): array
    {
        return [
            ...$batch->runs()->where('status', 'done')->pluck('id')->all(),
            ...($batch->meta()['reused_run_ids'] ?? []),
        ];
    }

    /** Lô đã kết thúc (done/cancelled) của một phiên bản dữ liệu, mới nhất trước. */
    public function batchesForVersion(int $versionId, int $limit = 30): Collection
    {
        return RunBatch::with('user:id,name')->whereIn('status', ['done', 'cancelled'])->orderByDesc('id')->limit(200)->get()
            ->filter(fn (RunBatch $b) => ($b->meta()['dataset_version_id'] ?? null) === $versionId)
            ->take($limit)->values();
    }

    /**
     * @param  list<int>  $runIds
     * @return array{rows: list<array<string, mixed>>, series: list<array{month: string, values: array<string, array<string, mixed>>}>}
     */
    public function compare(array $runIds, string $from, string $to): array
    {
        if (! $runIds) {
            return ['rows' => [], 'series' => []];
        }
        $base = fn () => DB::table('clustering_runs')->whereIn('id', $runIds)->where('status', 'done')->whereBetween('month', [$from, $to]);
        $avg = implode(', ', array_map(fn ($m) => "AVG({$m}) {$m}", self::METRICS));
        $agg = $base()->groupBy('method')->selectRaw("method, COUNT(DISTINCT month) months, {$avg}")->get()->keyBy('method');
        $rows = [];
        foreach (self::METHOD_ORDER as $method) {
            if (! isset($agg[$method])) {
                continue;
            }
            $r = $agg[$method];
            $row = ['method' => $method, 'months' => (int) $r->months];
            foreach (self::METRICS as $m) {
                $row[$m] = $r->{$m} === null ? null : round((float) $r->{$m}, 4);
            }
            $rows[] = $row;
        }

        $series = [];
        foreach ($base()->orderBy('month')->orderByDesc('id')->get(['id', 'method', 'month', 'ari_prev_month', ...self::METRICS]) as $r) {
            $series[$r->month]['month'] = $r->month;
            $series[$r->month]['values'][$r->method] ??= [
                'id' => (int) $r->id, 'method' => $r->method, 'month' => $r->month,
                'silhouette' => $r->silhouette === null ? null : (float) $r->silhouette,
                'davies_bouldin' => $r->davies_bouldin === null ? null : (float) $r->davies_bouldin,
                'noise_ratio' => $r->noise_ratio === null ? null : (float) $r->noise_ratio,
                'n_clusters' => $r->n_clusters === null ? null : (int) $r->n_clusters,
                'spatial_fragments' => $r->spatial_fragments === null ? null : (float) $r->spatial_fragments,
                'within_cluster_sd' => $r->within_cluster_sd === null ? null : (float) $r->within_cluster_sd,
                'largest_cluster_ratio' => $r->largest_cluster_ratio === null ? null : (float) $r->largest_cluster_ratio,
                'runtime_ms' => $r->runtime_ms === null ? null : (int) $r->runtime_ms,
                'ari_prev_month' => $r->ari_prev_month === null ? null : (float) $r->ari_prev_month,
            ];
        }

        $rank = array_flip(self::METHOD_ORDER);
        foreach ($series as &$point) {
            uksort($point['values'], fn ($a, $b) => $rank[$a] <=> $rank[$b]);
        }
        unset($point);

        return ['rows' => $rows, 'series' => array_values($series)];
    }

    /**
     * F5.4: ARI đã lưu theo tháng của một thuật toán trong tập lần chạy.
     *
     * @param  list<int>  $runIds
     * @return list<array{month: string, ari: ?float, run_id: int}>
     */
    public function stability(array $runIds, string $method, string $from, string $to): array
    {
        return ClusteringRun::whereIn('id', $runIds)->where('status', 'done')->where('method', $method)
            ->whereBetween('month', [$from, $to])->orderBy('month')->orderByDesc('id')->get(['id', 'month', 'ari_prev_month'])
            ->unique('month')->values()
            ->map(fn ($r) => ['month' => $r->month, 'ari' => $r->ari_prev_month, 'run_id' => $r->id])->all();
    }
}
