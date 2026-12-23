<?php

namespace App\Models;

use App\Support\SafeCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

/**
 * Phiên bản (đợt) dữ liệu của một vùng (ERD dataset_versions, F2.6).
 * Trạng thái nhập và báo cáo nhập không có cột trong ERD (G6) nên lưu ở Redis: khóa import:version:{id}.
 */
class DatasetVersion extends Model
{
    protected $fillable = ['region_id', 'code', 'period_from', 'period_to', 'file_path', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function observations(): HasMany
    {
        return $this->hasMany(Observation::class);
    }

    public static function importKey(int $id): string
    {
        return "import:version:{$id}";
    }

    public static function rowCountKey(int $id): string
    {
        return "dataset:version:{$id}:row_count";
    }

    /** @return array<string, mixed> */
    public function importReport(): array
    {
        return Cache::get(self::importKey($this->id), []);
    }

    public function status(): string
    {
        $report = $this->importReport();
        if (isset($report['status'])) {
            return $report['status'];
        }

        return $this->rowCount() > 0 ? 'ready' : 'failed';
    }

    public function rowCount(): int
    {
        return (int) Cache::remember(self::rowCountKey($this->id), 3600, fn () => $this->observations()->count());
    }

    /** @return list<string> Các tháng có số đo, tăng dần. */
    public function months(): array
    {
        return SafeCache::remember("dataset:version:{$this->id}:months", 86400, fn () => Observation::query()
            ->where('dataset_version_id', $this->id)->distinct()->orderBy('time')->pluck('time')->all());
    }

    public function forgetDerivedCache(): void
    {
        foreach ($this->months() as $m) {
            Cache::forget(self::valuesKey($this->id, $m));
            Cache::forget(self::valuesKey($this->id, $m).':exact');
        }
        Cache::forget(self::rowCountKey($this->id));
        Cache::forget("dataset:version:{$this->id}:months");
        Cache::forget(Region::gridCacheKey($this->region_id));
    }

    public static function valuesKey(int $id, string $month): string
    {
        return "values:version:{$id}:month:{$month}";
    }
}
