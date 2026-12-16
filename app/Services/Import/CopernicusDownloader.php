<?php

namespace App\Services\Import;

use App\Models\Region;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * F2.2 (tải trực tiếp): gọi python/download_copernicus.py (Copernicus Marine Toolbox) tải GLORYS12V1 theo khung vùng
 * và khoảng tháng ra .nc. Trạng thái mỗi lần tải giữ trong cache 7 ngày (ERD không có bảng cho việc này).
 */
class CopernicusDownloader
{
    public const ACTIVE = ['queued', 'downloading', 'converting'];

    private const TTL_DAYS = 7;

    private const KEEP_PER_REGION = 10;

    public static function configured(): bool
    {
        return filled(config('khdb.copernicus.username')) && filled(config('khdb.copernicus.password'));
    }

    public static function datasetId(): string
    {
        return (string) config('khdb.copernicus.dataset_id');
    }

    /** @return array{file: string, bytes: int, dataset: string}|array{error: string, code: string} */
    public function download(Region $region, string $from, string $to, string $out): array
    {
        $args = [config('khdb.copernicus.python_bin'), base_path('python/download_copernicus.py'),
            '--dataset', self::datasetId(),
            '--lon-min', (string) $region->lon_min, '--lon-max', (string) $region->lon_max,
            '--lat-min', (string) $region->lat_min, '--lat-max', (string) $region->lat_max,
            '--from', $from, '--to', $to, '--out', $out];
        $result = Process::timeout((int) config('khdb.copernicus.timeout'))
            ->env([
                'COPERNICUSMARINE_SERVICE_USERNAME' => (string) config('khdb.copernicus.username'),
                'COPERNICUSMARINE_SERVICE_PASSWORD' => (string) config('khdb.copernicus.password'),
                'COPERNICUSMARINE_CACHE_DIRECTORY' => sys_get_temp_dir(),
                'HOME' => sys_get_temp_dir(),
                'HDF5_DISABLE_VERSION_CHECK' => '2',
            ])
            ->run($args);
        $lines = preg_split('/\R/', trim($result->output()));
        $out = json_decode((string) end($lines), true);
        if (! $result->successful() || ! is_array($out) || isset($out['error'])) {
            Log::warning('copernicus.download_failed', ['region_id' => $region->id, 'from' => $from, 'to' => $to, 'exit' => $result->exitCode(),
                'code' => $out['code'] ?? null, 'stderr' => mb_substr($result->errorOutput(), -500)]);

            return ['error' => $out['error'] ?? 'Tải từ Copernicus Marine thất bại.', 'code' => $out['code'] ?? 'unknown'];
        }

        return $out;
    }

    public static function key(string $id): string
    {
        return "copernicus:download:{$id}";
    }

    private static function listKey(int $regionId): string
    {
        return "copernicus:downloads:{$regionId}";
    }

    /** Tạo bản ghi trạng thái queued, trả id. */
    public static function create(Region $region, string $from, string $to, int $userId): array
    {
        $state = ['id' => (string) Str::uuid(), 'region_id' => $region->id, 'month_from' => $from, 'month_to' => $to,
            'dataset' => self::datasetId(), 'status' => 'queued', 'user_id' => $userId, 'created_at' => now()->toIso8601String(),
            'started_at' => null, 'finished_at' => null, 'error' => null, 'error_code' => null, 'preview' => null];
        Cache::put(self::key($state['id']), $state, now()->addDays(self::TTL_DAYS));
        $ids = array_slice([$state['id'], ...Cache::get(self::listKey($region->id), [])], 0, self::KEEP_PER_REGION);
        Cache::put(self::listKey($region->id), $ids, now()->addDays(self::TTL_DAYS));

        return $state;
    }

    public static function get(string $id): ?array
    {
        return Cache::get(self::key($id));
    }

    public static function update(string $id, array $changes): array
    {
        $state = [...(self::get($id) ?? ['id' => $id]), ...$changes];
        Cache::put(self::key($id), $state, now()->addDays(self::TTL_DAYS));

        return $state;
    }

    /** @return list<array<string, mixed>> mới nhất trước */
    public static function recent(Region $region): array
    {
        return array_values(array_filter(array_map(fn ($id) => self::get($id), Cache::get(self::listKey($region->id), []))));
    }

    public static function activeFor(Region $region): ?array
    {
        foreach (self::recent($region) as $s) {
            if (in_array($s['status'], self::ACTIVE, true)) {
                return $s;
            }
        }

        return null;
    }
}
