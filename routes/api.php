<?php

use App\Http\Controllers\Api\V1\HealthController;
use Illuminate\Support\Facades\Route;

// Tiền tố /api/v1.
Route::prefix('v1')->group(function () {
    Route::get('health', HealthController::class);
});
