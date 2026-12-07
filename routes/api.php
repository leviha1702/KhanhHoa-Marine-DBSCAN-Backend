<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\UserController;
use Illuminate\Support\Facades\Route;

// Tiền tố /api/v1. Quyền theo config/permissions.php (ma trận mục 7). Đợt 1: F1.1-F1.5, F2.1, F2.3-F2.6, F3.1-F3.4, F6.1-F6.2.
Route::prefix('v1')->group(function () {
    Route::get('health', HealthController::class);

    // F1.1 đăng nhập
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
    if (config('khdb.dev_tokens')) {
        Route::post('auth/token', [AuthController::class, 'token'])->middleware('throttle:login');
    }

    Route::middleware(['auth:sanctum', 'active'])->group(function () {
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::post('auth/change-password', [AuthController::class, 'changePassword']);

        // F1.4, F1.5
        Route::middleware('can:users.manage')->group(function () {
            Route::get('users', [UserController::class, 'index']);
            Route::post('users', [UserController::class, 'store']);
            Route::get('users/{user}', [UserController::class, 'show']);
            Route::patch('users/{user}', [UserController::class, 'update']);
        });

    });
});
