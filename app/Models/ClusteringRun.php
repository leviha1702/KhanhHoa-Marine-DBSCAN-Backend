<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Một lần chạy DBSCAN (ERD clustering_runs, F4.3-F4.5): tham số + chỉ số F5.1. delta chỉ có nghĩa với F4.5 (NULL = không dùng Δ).
 * Phiên bản mã thuật toán không có cột (G1): xem App\Services\Dbscan\DbscanService::ALGO_VERSION.
 */
class ClusteringRun extends Model
{
    public const METHODS = ['baseline', 'spatial', 'network', 'network_adaptive'];

    public const NETWORK_METHODS = ['network', 'network_adaptive'];

    protected $fillable = [
        'user_id', 'batch_id', 'dataset_version_id', 'network_id', 'method', 'month', 'eps', 'min_pts', 'w_t', 'w_s', 'w_x', 'delta',
        'status', 'n_clusters', 'noise_ratio', 'silhouette', 'davies_bouldin', 'spatial_fragments', 'within_cluster_sd', 'largest_cluster_ratio',
        'ari_prev_month', 'runtime_ms', 'is_published',
    ];

    /** Chỉ số F5.1 do python/metrics.py tính, ghi vào cột cùng tên. */
    public const METRIC_COLUMNS = ['n_clusters', 'noise_ratio', 'silhouette', 'davies_bouldin', 'spatial_fragments', 'within_cluster_sd', 'largest_cluster_ratio'];

    protected function casts(): array
    {
        return [
            'eps' => 'float', 'min_pts' => 'integer', 'w_t' => 'float', 'w_s' => 'float', 'w_x' => 'float', 'delta' => 'float',
            'n_clusters' => 'integer', 'noise_ratio' => 'float', 'silhouette' => 'float', 'davies_bouldin' => 'float',
            'spatial_fragments' => 'float', 'within_cluster_sd' => 'float', 'largest_cluster_ratio' => 'float',
            'ari_prev_month' => 'float', 'runtime_ms' => 'integer', 'is_published' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed(); // vẫn hiện người thực hiện khi tài khoản đã xóa mềm
    }

    public function datasetVersion(): BelongsTo
    {
        return $this->belongsTo(DatasetVersion::class);
    }

    public function network(): BelongsTo
    {
        return $this->belongsTo(GridNetwork::class, 'network_id');
    }

    public function labels(): HasMany
    {
        return $this->hasMany(ClusterLabel::class, 'run_id');
    }

    public function usesNetwork(): bool
    {
        return in_array($this->method, self::NETWORK_METHODS, true);
    }

    /** Thông tin không có cột (G1, G5): algo_version, peak_memory_bytes, labels_ms, metrics_ms, error. Redis, không TTL. */
    public static function metaKey(int $id): string
    {
        return "run:{$id}:meta";
    }

    /** @return array<string, mixed> */
    public function meta(): array
    {
        return \Illuminate\Support\Facades\Cache::get(self::metaKey($this->id), []);
    }
}
