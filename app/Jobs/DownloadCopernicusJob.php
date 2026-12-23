<?php

namespace App\Jobs;

use App\Models\Region;
use App\Services\Audit\AuditLogger;
use App\Services\Import\CopernicusDownloader;
use App\Services\Import\CsvImporter;
use App\Services\Import\NetcdfConverter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * F2.2 tải trực tiếp: Copernicus Marine → .nc → CSV (to_csv.py) → bản xem trước F2.3, chạy trong hàng đợi maintenance.
 * Kết thúc ở bước xem trước: người quản trị xem rồi mới xác nhận nhập (POST dataset-versions với upload_id), như khi tải tệp lên.
 */
class DownloadCopernicusJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** BUG-R1-18: không vượt --timeout=900 của worker và retry_after=960 của hàng Redis; tiến trình tải có timeout riêng nhỏ hơn. */
    public int $timeout = 900;

    public function __construct(public string $downloadId, public int $regionId, public string $from, public string $to, public int $userId)
    {
        $this->onQueue('maintenance');
    }

    public function handle(CopernicusDownloader $downloader, NetcdfConverter $converter, CsvImporter $importer): void
    {
        $region = Region::findOrFail($this->regionId);
        CopernicusDownloader::update($this->downloadId, ['status' => 'downloading', 'started_at' => now()->toIso8601String()]);
        Log::info('copernicus.download_start', ['download_id' => $this->downloadId, 'region_id' => $region->id, 'from' => $this->from, 'to' => $this->to]);

        $nc = tempnam(sys_get_temp_dir(), 'khdb-cm-').'.nc';
        try {
            $got = $downloader->download($region, $this->from, $this->to, $nc);
            if (isset($got['error'])) {
                $this->fail_($got['error'], $got['code']);

                return;
            }
            CopernicusDownloader::update($this->downloadId, ['status' => 'converting', 'bytes' => $got['bytes']]);
            $name = "copernicus_{$got['dataset']}_region{$region->id}_{$this->from}_{$this->to}.nc";
            $preview = $converter->preview($nc, $name, $region, $importer, ['origin' => 'copernicus', 'dataset' => $got['dataset'], 'bytes' => $got['bytes']]);
            if (isset($preview['error'])) {
                $this->fail_($preview['error'], 'convert');

                return;
            }
            CsvImporter::rememberUpload($region, $preview);
            CopernicusDownloader::update($this->downloadId, ['status' => 'done', 'finished_at' => now()->toIso8601String(), 'preview' => $preview]);
            AuditLogger::log($this->userId, 'dataset.download', 'region', $region->id);
            Log::info('copernicus.download_done', ['download_id' => $this->downloadId, 'bytes' => $got['bytes'], 'valid_rows' => $preview['valid_rows'] ?? null]);
        } finally {
            @unlink($nc);
            @unlink(substr($nc, 0, -3));
        }
    }

    public function failed(?Throwable $e): void
    {
        $this->fail_('Lỗi khi tải hoặc chuyển dữ liệu: '.mb_substr((string) $e?->getMessage(), 0, 200), 'unknown');
    }

    private function fail_(string $message, string $code): void
    {
        CopernicusDownloader::update($this->downloadId, ['status' => 'failed', 'finished_at' => now()->toIso8601String(), 'error' => $message, 'error_code' => $code]);
    }
}
