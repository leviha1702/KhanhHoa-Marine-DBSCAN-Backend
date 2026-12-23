<?php

namespace App\Services\Publication;

use App\Models\ClusteringRun;
use App\Models\DatasetVersion;
use App\Models\Region;
use App\Services\Audit\AuditLogger;
use App\Support\SafeCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * F4.8 công bố: mỗi (vùng, thuật toán, tháng) đúng một bản công bố (G8: không có ràng buộc CSDL → kiểm ở tầng ứng dụng).
 * Khóa dòng regions (SELECT ... FOR UPDATE) trong transaction để hai quản trị viên công bố cùng lúc không tạo hai bản.
 * Cache công khai của vùng (bản đồ cụm, so sánh) gắn số phiên bản public:region:{id}:ver; công bố/hủy công bố tăng số này.
 */
class PublishService
{
    /**
     * @return array{status: 'published'|'conflict'|'not_done', run: ClusteringRun, current?: ClusteringRun}
     */
    public function publish(ClusteringRun $run, bool $confirm, int $adminId): array
    {
        if ($run->status !== 'done') {
            return ['status' => 'not_done', 'run' => $run];
        }
        $regionId = (int) DatasetVersion::whereKey($run->dataset_version_id)->value('region_id');

        $result = DB::transaction(function () use ($run, $confirm, $regionId) {
            Region::whereKey($regionId)->lockForUpdate()->first();
            $current = self::publishedQuery($regionId, $run->method, $run->month)->where('clustering_runs.id', '!=', $run->id)->first();
            if ($current && ! $confirm) {
                return ['status' => 'conflict', 'run' => $run, 'current' => $current];
            }
            if ($current) {
                $current->update(['is_published' => false]);
            }
            $run->update(['is_published' => true]);

            return ['status' => 'published', 'run' => $run->fresh(), 'current' => $current];
        });
        if ($result['status'] === 'published') {
            self::bumpCache($regionId);
            AuditLogger::log($adminId, 'run.publish', 'clustering_run', $run->id);
        }

        return $result;
    }

    public function unpublish(ClusteringRun $run, int $adminId): ClusteringRun
    {
        $run->update(['is_published' => false]);
        self::bumpCache((int) DatasetVersion::whereKey($run->dataset_version_id)->value('region_id'));
        AuditLogger::log($adminId, 'run.unpublish', 'clustering_run', $run->id);

        return $run->fresh();
    }

    /** Bản công bố đang hiệu lực của (vùng, thuật toán, tháng). */
    public static function published(int $regionId, string $method, string $month): ?ClusteringRun
    {
        return self::publishedQuery($regionId, $method, $month)->first();
    }

    /** @return array<string, list<string>> method → các tháng đã công bố */
    public static function publishedMonths(int $regionId): array
    {
        $out = [];
        foreach (ClusteringRun::where('is_published', true)->whereIn('dataset_version_id', DatasetVersion::where('region_id', $regionId)->select('id'))
            ->orderBy('month')->get(['method', 'month']) as $r) {
            $out[$r->method][] = $r->month;
        }

        return $out;
    }

    public static function cacheVersion(int $regionId): int
    {
        return (int) SafeCache::get("public:region:{$regionId}:ver", 1);
    }

    public static function bumpCache(int $regionId): void
    {
        Cache::forever("public:region:{$regionId}:ver", self::cacheVersion($regionId) + 1);
    }

    private static function publishedQuery(int $regionId, string $method, string $month)
    {
        return ClusteringRun::select('clustering_runs.*')
            ->join('dataset_versions as dv', 'dv.id', '=', 'clustering_runs.dataset_version_id')
            ->where('dv.region_id', $regionId)->where('clustering_runs.method', $method)->where('clustering_runs.month', $month)
            ->where('clustering_runs.is_published', true)->orderByDesc('clustering_runs.id');
    }
}
