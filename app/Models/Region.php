<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Vùng nghiên cứu (ERD regions, F2.1). Bước lưới 1/12° của GLORYS12V1.
 * N11 xóa mềm: vùng đã xóa bị loại khỏi mọi truy vấn Region (danh sách, route binding, bản đồ công khai); dữ liệu giữ nguyên.
 */
class Region extends Model
{
    use SoftDeletes;

    public const GRID_STEP = 1 / 12;

    protected $fillable = ['name', 'lat_min', 'lat_max', 'lon_min', 'lon_max'];

    protected function casts(): array
    {
        return [
            'lat_min' => 'float', 'lat_max' => 'float', 'lon_min' => 'float', 'lon_max' => 'float',
        ];
    }

    public function datasetVersions(): HasMany
    {
        return $this->hasMany(DatasetVersion::class);
    }

    public function activeVersion(): HasOne
    {
        return $this->hasOne(DatasetVersion::class)->where('is_active', true);
    }

    /** Lần chạy đã công bố của vùng (qua dataset_versions), F4.8. */
    public function publishedRuns(): HasManyThrough
    {
        return $this->hasManyThrough(ClusteringRun::class, DatasetVersion::class)->where('clustering_runs.is_published', true);
    }

    public function cells(): HasMany
    {
        return $this->hasMany(Cell::class);
    }

    public function networks(): HasMany
    {
        return $this->hasMany(GridNetwork::class);
    }

    public static function gridCacheKey(int $id): string
    {
        return "grid:region:{$id}";
    }
}
