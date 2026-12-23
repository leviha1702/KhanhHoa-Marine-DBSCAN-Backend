<?php

use App\Models\DatasetVersion;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

// KT-TH-10: xóa tệp gốc raw/{region}/{sha256}.csv mà không phiên bản dữ liệu nào trỏ tới
// và không còn phiên tải lên đang chờ xác nhận (khóa upload:{region}:{sha256}).
// BUG-R1-20: tệp .nc gốc (F2.2) nằm cạnh CSV cùng tên, mồ côi khi CSV cùng tên mồ côi.
Artisan::command('khdb:prune-raw {--dry-run : Chỉ liệt kê, không xóa}', function () {
    $disk = Storage::disk('s3');
    $used = DatasetVersion::pluck('file_path')->flip();
    $orphans = collect($disk->allFiles('raw'))->filter(function (string $path) use ($used) {
        if (! preg_match('#^raw/(\d+)/([a-f0-9]{64})\.(csv|nc)$#', $path, $m) || isset($used["raw/{$m[1]}/{$m[2]}.csv"])) {
            return false;
        }

        return ! Cache::has("upload:{$m[1]}:{$m[2]}");
    })->values();
    foreach ($orphans as $path) {
        $this->line(($this->option('dry-run') ? 'sẽ xóa ' : 'xóa ').$path);
    }
    if (! $this->option('dry-run')) {
        $disk->delete($orphans->all());
    }
    $this->info($orphans->count().' tệp mồ côi'.($this->option('dry-run') ? ' (chạy thử, chưa xóa)' : ' đã xóa'));
})->purpose('Dọn tệp gốc (CSV, .nc) trong MinIO không thuộc phiên bản dữ liệu nào');

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Lịch của service scheduler (Prod, docker-compose.prod.yml): dọn bản ghi hết hạn để bảng không phình.
Schedule::command('queue:prune-failed', ['--hours' => 24 * 30])->dailyAt('02:30');      // N6: giữ job lỗi 30 ngày
Schedule::command('sanctum:prune-expired', ['--hours' => 24])->dailyAt('02:40');      // token Bearer hết hạn
Schedule::command('khdb:prune-raw')->weeklyOn(0, '03:00');                              // BUG-R1-20: tệp gốc mồ côi trên MinIO
