<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Lịch của service scheduler (Prod, docker-compose.prod.yml): dọn bản ghi hết hạn để bảng không phình.
Schedule::command('queue:prune-failed', ['--hours' => 24 * 30])->dailyAt('02:30');      // N6: giữ job lỗi 30 ngày
Schedule::command('sanctum:prune-expired', ['--hours' => 24])->dailyAt('02:40');      // token Bearer hết hạn
