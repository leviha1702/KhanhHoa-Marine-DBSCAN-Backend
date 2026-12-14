<?php

namespace App\Jobs;

use App\Services\Reports\ReportBuilder;
use App\Services\Reports\ReportStore;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** F5.5: tạo tệp báo cáo (CSV, Excel, PDF) trong hàng đợi maintenance, lưu MinIO reports/{user}/{id}.{ext}. */
class GenerateReportJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $reportId)
    {
        $this->onQueue('maintenance');
    }

    public function handle(ReportBuilder $builder): void
    {
        $r = ReportStore::find($this->reportId);
        if (! $r) {
            return;
        }
        $t0 = hrtime(true);
        $file = $builder->build($r);
        $path = "reports/{$r['user_id']}/{$r['id']}.{$file['ext']}";
        Storage::disk('s3')->put($path, $file['bytes']);
        ReportStore::update($r['id'], ['status' => 'done', 'path' => $path, 'mime' => $file['mime'], 'ext' => $file['ext'], 'size' => strlen($file['bytes'])]);
        Log::info('report.done', ['report_id' => $r['id'], 'format' => $r['format'], 'bytes' => strlen($file['bytes']), 'ms' => (int) round((hrtime(true) - $t0) / 1e6)]);
    }

    public function failed(Throwable $e): void
    {
        Log::error('report.failed', ['report_id' => $this->reportId, 'error' => $e->getMessage()]);
        ReportStore::update($this->reportId, ['status' => 'failed']);
    }
}
