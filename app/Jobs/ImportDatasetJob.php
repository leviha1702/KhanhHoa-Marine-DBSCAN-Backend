<?php

namespace App\Jobs;

use App\Models\DatasetVersion;
use App\Models\GridNetwork;
use App\Models\Region;
use App\Services\Audit\AuditLogger;
use App\Services\Import\CsvImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** F2.3 + F2.4: nhập CSV từ MinIO vào cells/observations, chạy trong hàng đợi maintenance. */
class ImportDatasetJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    /** Tham số mạng lưới tự dựng sau lần nhập đầu (N9). */
    public const AUTO_NETWORK = ['connectivity' => 8, 'h' => 1];

    public function __construct(public int $versionId, public string $mode, public int $userId)
    {
        $this->onQueue('maintenance');
    }

    public function handle(CsvImporter $importer): void
    {
        $version = DatasetVersion::with('region')->findOrFail($this->versionId);
        $previousAutoNetwork = Cache::get(DatasetVersion::importKey($version->id))['auto_network_id'] ?? null;
        Log::info('import.start', ['dataset_version_id' => $version->id, 'mode' => $this->mode]);
        $importer->progress($version, ['status' => 'importing', 'started_at' => now()->toIso8601String(), 'processed_rows' => 0]);

        $result = $importer->import($version, $this->mode);

        DB::transaction(function () use ($version) {
            $hasActive = DatasetVersion::where('region_id', $version->region_id)->where('is_active', true)->lockForUpdate()->exists();
            if (! $hasActive) {
                $version->forceFill(['is_active' => true])->save();
            }
        });
        $version->forgetDerivedCache();
        $network = $result['valid_rows'] > 0 ? $this->autoNetwork($version) : null;
        Cache::forever(DatasetVersion::importKey($version->id), [
            'status' => $result['valid_rows'] > 0 ? 'ready' : 'failed',
            'finished_at' => now()->toIso8601String(),
            ...$result,
            'auto_network_id' => $network?->id ?? $previousAutoNetwork, // BUG-R2-17: job giao lại không xóa mạng lưới đã tự dựng
            'message' => $result['valid_rows'] > 0 ? null : 'Không có dòng hợp lệ nào.',
        ]);
        AuditLogger::log($this->userId, 'dataset.import', 'dataset_version', $version->id);
        if ($network) {
            BuildNetworkJob::dispatch($network->id, $this->userId);
        }
        Log::info('import.done', ['dataset_version_id' => $version->id, 'inserted' => $result['inserted_rows'], 'ms' => $result['duration_ms'],
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576)]);
    }

    /**
     * N9: lần nhập đầu của vùng (vùng đang dùng phiên bản này, chưa có mạng lưới nào) tự tạo mạng lưới mặc định
     * 8 hướng, h=1 như mạng #24 của Khánh Hòa. Khóa dòng vùng để 2 lần nhập song song không tạo 2 mạng.
     */
    private function autoNetwork(DatasetVersion $version): ?GridNetwork
    {
        return DB::transaction(function () use ($version) {
            $region = Region::whereKey($version->region_id)->lockForUpdate()->first();
            if (! $region || $region->networks()->exists() || ! $version->fresh()?->is_active) {
                return null;
            }
            $network = GridNetwork::create(['region_id' => $region->id, ...self::AUTO_NETWORK]);
            Cache::forever(GridNetwork::statusKey($network->id), ['status' => 'building', 'queued_at' => now()->toIso8601String(), 'auto' => true]);

            return $network;
        });
    }

    public function failed(Throwable $e): void
    {
        Log::error('import.failed', ['dataset_version_id' => $this->versionId, 'error' => $e->getMessage()]);
        $key = DatasetVersion::importKey($this->versionId);
        Cache::forever($key, array_merge(Cache::get($key, []), [
            'status' => 'failed', 'finished_at' => now()->toIso8601String(), 'message' => 'Nhập dữ liệu lỗi: '.$e->getMessage(),
        ]));
    }
}
