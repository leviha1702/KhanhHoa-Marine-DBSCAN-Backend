<?php

namespace App\Jobs;

use App\Models\DatasetVersion;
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

    public function __construct(public int $versionId, public string $mode, public int $userId)
    {
        $this->onQueue('maintenance');
    }

    public function handle(CsvImporter $importer): void
    {
        $version = DatasetVersion::with('region')->findOrFail($this->versionId);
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
        Cache::forever(DatasetVersion::importKey($version->id), [
            'status' => $result['valid_rows'] > 0 ? 'ready' : 'failed',
            'finished_at' => now()->toIso8601String(),
            ...$result,
            'message' => $result['valid_rows'] > 0 ? null : 'Không có dòng hợp lệ nào.',
        ]);
        AuditLogger::log($this->userId, 'dataset.import', 'dataset_version', $version->id);
        Log::info('import.done', ['dataset_version_id' => $version->id, 'inserted' => $result['inserted_rows'], 'ms' => $result['duration_ms'],
            'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576)]);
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
