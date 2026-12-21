<?php

namespace App\Services\Reports;

use Illuminate\Support\Facades\Cache;

/**
 * Báo cáo F5.5 không có bảng trong ERD (G11): thông tin báo cáo ở Redis report:{id} + danh sách reports:user:{id};
 * tệp ở MinIO reports/{user}/{id}.{ext}. Không hết hạn (Redis AOF), tệp xóa khi xóa báo cáo.
 */
class ReportStore
{
    /** @return array<string, mixed> */
    public static function create(int $userId, array $fields): array
    {
        $id = (int) Cache::increment('report:seq');
        $report = [...$fields, 'id' => $id, 'user_id' => $userId, 'status' => 'queued', 'path' => null, 'created_at' => now()->toIso8601String()];
        Cache::forever(self::key($id), $report);
        $list = Cache::get(self::listKey($userId), []);
        array_unshift($list, $id);
        Cache::forever(self::listKey($userId), $list);

        return $report;
    }

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        return Cache::get(self::key($id));
    }

    public static function update(int $id, array $fields): void
    {
        if ($r = self::find($id)) {
            Cache::forever(self::key($id), [...$r, ...$fields]);
        }
    }

    /** N12: bỏ thông tin báo cáo và gỡ khỏi danh sách của người tạo (tệp MinIO do controller xóa). */
    public static function delete(int $id): void
    {
        if ($r = self::find($id)) {
            Cache::forget(self::key($id));
            Cache::forever(self::listKey((int) $r['user_id']), array_values(array_filter(Cache::get(self::listKey((int) $r['user_id']), []), fn ($x) => (int) $x !== $id)));
        }
    }

    /** @return list<array<string, mixed>> */
    public static function forUser(int $userId): array
    {
        return array_values(array_filter(array_map(fn ($id) => self::find((int) $id), Cache::get(self::listKey($userId), []))));
    }

    public static function key(int $id): string
    {
        return "report:{$id}";
    }

    public static function listKey(int $userId): string
    {
        return "reports:user:{$userId}";
    }
}
