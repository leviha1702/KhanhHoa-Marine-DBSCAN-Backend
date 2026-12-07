<?php

use Illuminate\Support\Facades\Route;

// Backend chỉ phục vụ API. Giao diện React chạy ở repo Frontend; tài liệu API: /api/documentation.
Route::get('/', fn () => response()->json([
    'name' => config('app.name'),
    'api' => url('/api/v1'),
    'health' => url('/api/v1/health'),
    'docs' => url('/api/documentation'),
]));
