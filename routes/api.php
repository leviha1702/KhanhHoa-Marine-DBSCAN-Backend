<?php

use App\Http\Controllers\Api\V1\AuditLogController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BatchController;
use App\Http\Controllers\Api\V1\ComparisonController;
use App\Http\Controllers\Api\V1\CopernicusDownloadController;
use App\Http\Controllers\Api\V1\DatasetVersionController;
use App\Http\Controllers\Api\V1\DataStatsController;
use App\Http\Controllers\Api\V1\FeedbackController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\KDistanceController;
use App\Http\Controllers\Api\V1\NetworkController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PublicationController;
use App\Http\Controllers\Api\V1\PublicController;
use App\Http\Controllers\Api\V1\QueueController;
use App\Http\Controllers\Api\V1\RegionController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\RunController;
use App\Http\Controllers\Api\V1\TemplateController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Middleware\ThrottleApiFailOpen;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

// Tiền tố /api/v1. Quyền theo config/permissions.php (ma trận mục 7). Đợt 1: F1.1-F1.5, F2.1, F2.3-F2.6, F3.1-F3.4, F6.1-F6.2; Đ5: F4.1, F4.3-F4.5, F4.7, F5.1; Đ6: F4.6, F1.10; Đ7: F5.2-F5.4; Đ8: F4.8, F6.3-F6.5; Đ9: F4.2, F4.9; Đ10: F1.6, F1.7, F5.5.
Route::prefix('v1')->group(function () {
    // BUG-R1-13: /health không mở phiên; giới hạn riêng 'health' (BUG-R2-11), Redis mất thì bỏ qua giới hạn nên vẫn báo đúng trạng thái
    Route::get('health', HealthController::class)->withoutMiddleware([ThrottleApiFailOpen::class.':api', EnsureFrontendRequestsAreStateful::class])
        ->middleware(ThrottleApiFailOpen::class.':health');

    // F6.1, F6.2 công khai. BUG-R1-13: không cần phiên (phiên lưu ở Redis), nên không mở phiên dù trình duyệt gửi Origin
    Route::prefix('public/regions')->withoutMiddleware(EnsureFrontendRequestsAreStateful::class)->controller(PublicController::class)->group(function () {
        Route::get('/', 'regions');
        Route::get('{region}/grid', 'grid');
        Route::get('{region}/months', 'months');
        Route::get('{region}/values', 'values');
        Route::get('{region}/clusters', 'clusters');
        Route::get('{region}/cells/{cellId}', 'cell')->whereNumber('cellId');
    });
    Route::get('public/regions/{region}/comparison', [ComparisonController::class, 'publicComparison'])->withoutMiddleware(EnsureFrontendRequestsAreStateful::class);

    // F1.1 đăng nhập
    Route::post('feedbacks', [FeedbackController::class, 'store'])->middleware('throttle:feedback'); // F1.8, không cần đăng nhập

    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::get('auth/session', [AuthController::class, 'session']);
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
            Route::delete('users/{user}', [UserController::class, 'destroy']); // F1.4 xóa mềm
            Route::post('users/{user}/restore', [UserController::class, 'restore'])->withTrashed();
            Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword'])->middleware('throttle:20,1'); // F1.7
            Route::get('audit-logs', [AuditLogController::class, 'index']); // F1.6
        });

        // F2.1
        Route::get('regions', [RegionController::class, 'index'])->middleware('can:regions.read');
        Route::get('regions/{region}', [RegionController::class, 'show'])->middleware('can:regions.read');
        Route::post('regions', [RegionController::class, 'store'])->middleware('can:regions.write');
        Route::patch('regions/{region}', [RegionController::class, 'update'])->middleware('can:regions.write');
        Route::delete('regions/{region}', [RegionController::class, 'destroy'])->middleware('can:regions.write'); // N11
        Route::post('regions/{region}/restore', [RegionController::class, 'restore'])->middleware('can:regions.write')->withTrashed();

        // BUG-R2-26 (N-05, chốt 2026-12-21): dữ liệu gốc của vùng chưa công bố chỉ đọc trong khu làm việc (nhà nghiên cứu, quản trị)
        Route::middleware('can:datasets.read')->controller(PublicController::class)->name('workspace.')->group(function () {
            Route::get('regions/{region}/grid', 'grid')->name('grid');
            Route::get('regions/{region}/months', 'months')->name('months');
            Route::get('regions/{region}/values', 'values')->name('values');
            Route::get('regions/{region}/cells/{cellId}', 'cell')->whereNumber('cellId')->name('cell');
        });

        // F2.3, F2.4, F2.6
        Route::get('regions/{region}/dataset-versions', [DatasetVersionController::class, 'index'])->middleware('can:datasets.read');
        Route::post('regions/{region}/dataset-versions/preview', [DatasetVersionController::class, 'preview'])->middleware(['can:datasets.write', 'throttle:20,1']);
        Route::post('regions/{region}/dataset-versions', [DatasetVersionController::class, 'store'])->middleware('can:datasets.write');
        // F2.2 tải trực tiếp từ Copernicus Marine
        Route::get('regions/{region}/downloads', [CopernicusDownloadController::class, 'index'])->middleware('can:datasets.write');
        Route::post('regions/{region}/downloads', [CopernicusDownloadController::class, 'store'])->middleware(['can:datasets.write', 'throttle:10,1']);
        Route::get('regions/{region}/downloads/{download}', [CopernicusDownloadController::class, 'show'])->middleware('can:datasets.write')->whereUuid('download');
        Route::get('dataset-versions/{datasetVersion}', [DatasetVersionController::class, 'show'])->middleware('can:datasets.read');
        Route::patch('dataset-versions/{datasetVersion}', [DatasetVersionController::class, 'update'])->middleware('can:datasets.write');
        Route::delete('dataset-versions/{datasetVersion}', [DatasetVersionController::class, 'destroy'])->middleware('can:datasets.write');

        // F2.5
        Route::get('dataset-versions/{datasetVersion}/stats', [DataStatsController::class, 'stats'])->middleware('can:datasets.stats');
        Route::get('dataset-versions/{datasetVersion}/observations', [DataStatsController::class, 'observations'])->middleware('can:datasets.stats');

        // F3.1-F3.4
        Route::get('regions/{region}/networks', [NetworkController::class, 'index'])->middleware('can:networks.read');
        Route::post('regions/{region}/networks', [NetworkController::class, 'store'])->middleware('can:networks.write');
        Route::get('networks/{network}', [NetworkController::class, 'show'])->middleware('can:networks.read');
        Route::delete('networks/{network}', [NetworkController::class, 'destroy'])->middleware('can:networks.write'); // N12
        Route::get('networks/{network}/edges', [NetworkController::class, 'edges'])->middleware('can:networks.read');

        // F4.1, F4.3-F4.5, F4.7 (Đ5)
        Route::get('runs', [RunController::class, 'index'])->middleware('can:runs.read');
        Route::post('runs', [RunController::class, 'store'])->middleware(['can:runs.write', 'throttle:30,1']);
        Route::get('runs/{run}', [RunController::class, 'show'])->middleware('can:runs.read');
        Route::get('runs/{run}/labels', [RunController::class, 'labels'])->middleware('can:runs.read');
        Route::delete('runs/{run}', [RunController::class, 'destroy'])->middleware('can:runs.write');

        // F4.2, F4.9 (Đ9)
        Route::middleware('can:runs.write')->group(function () {
            Route::get('dataset-versions/{datasetVersion}/k-distance', KDistanceController::class)->middleware('throttle:60,1');
            Route::get('config-templates', [TemplateController::class, 'index']);
            Route::post('config-templates', [TemplateController::class, 'store']);
            Route::patch('config-templates/{template}', [TemplateController::class, 'update'])->whereNumber('template');
            Route::delete('config-templates/{template}', [TemplateController::class, 'destroy'])->whereNumber('template');
        });

        // F5.5 (Đ10)
        Route::middleware('can:reports.write')->group(function () {
            Route::get('reports', [ReportController::class, 'index']);
            Route::post('reports', [ReportController::class, 'store'])->middleware('throttle:20,1');
            Route::get('reports/{report}/download', [ReportController::class, 'download'])->whereNumber('report');
            Route::delete('reports/{report}', [ReportController::class, 'destroy'])->whereNumber('report'); // N12
        });

        // F4.8 (Đ8)
        Route::post('runs/{run}/publish', [PublicationController::class, 'publish'])->middleware('can:runs.publish');
        Route::delete('runs/{run}/publish', [PublicationController::class, 'unpublish'])->middleware('can:runs.publish');

        // F4.6 (Đ6)
        Route::middleware('can:runs.write')->group(function () {
            Route::get('batches', [BatchController::class, 'index']);
            Route::post('batches', [BatchController::class, 'store'])->middleware('throttle:10,1');
            Route::get('batches/{batch}', [BatchController::class, 'show']);
            Route::post('batches/{batch}/cancel', [BatchController::class, 'cancel']);
            Route::delete('batches/{batch}', [BatchController::class, 'destroy']); // N12
        });

        // F5.2-F5.4 (Đ7)
        Route::get('comparison', [ComparisonController::class, 'index'])->middleware('can:comparison.read');
        Route::get('comparison/batches', [ComparisonController::class, 'batches'])->middleware('can:comparison.read');
        Route::get('stability', [ComparisonController::class, 'stability'])->middleware('can:stability.read');

        // F1.10 (Đ6)
        // F1.9 quản lý phản hồi
        Route::middleware('can:feedbacks.manage')->group(function () {
            Route::get('feedbacks', [FeedbackController::class, 'index']);
            Route::patch('feedbacks/{feedback}', [FeedbackController::class, 'update'])->whereNumber('feedback');
            Route::delete('feedbacks/{feedback}', [FeedbackController::class, 'destroy'])->whereNumber('feedback'); // N12
            Route::get('feedbacks/{feedback}/images/{n}', [FeedbackController::class, 'image'])->whereNumber(['feedback', 'n']);
        });

        // N6 theo dõi hàng đợi
        Route::get('queues', [QueueController::class, 'index'])->middleware('can:queues.read');

        Route::middleware('can:notifications.read')->group(function () {
            Route::get('notifications', [NotificationController::class, 'index']);
            Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
            Route::post('notifications/read-all', [NotificationController::class, 'readAll']);
            Route::post('notifications/{notification}/read', [NotificationController::class, 'read'])->whereNumber('notification');
            Route::delete('notifications', [NotificationController::class, 'destroyRead']); // N12: xóa thông báo đã đọc
            Route::delete('notifications/{notification}', [NotificationController::class, 'destroy'])->whereNumber('notification');
        });
    });
});
