<?php

use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\ThrottleApiFailOpen;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Contracts\Session\Middleware\AuthenticatesSessions;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\TokenMismatchException;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Sanctum SPA: yêu cầu từ giao diện cùng origin (SANCTUM_STATEFUL_DOMAINS) dùng cookie phiên + CSRF.
        $middleware->statefulApi();
        $middleware->alias(['active' => EnsureUserIsActive::class]);
        // A4-R3-01: API thiếu "Accept: application/json" không tìm route('login') (500), để exception trả 401 JSON
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/dang-nhap');
        // BUG-R1-12: giới hạn tần suất chung cho mọi API, Redis lỗi thì cho qua (BUG-R1-13)
        $middleware->api(append: [ThrottleApiFailOpen::class.':api']);
        // KT-BM-03: Nginx (repo INfra) ghi đè X-Forwarded-For bằng IP thật và xóa X-Forwarded-Host/Port/Prefix của client.
        // Chỉ tin hai header cần thiết, để header tự gửi không đổi được host, đường dẫn sinh ra hay IP dùng cho giới hạn đăng nhập.
        $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        // KT-BM-02: kiểm quyền (can:) trước khi tìm bản ghi theo id, sai vai trò luôn 403 kể cả id không tồn tại.
        // Danh sách mặc định của Illuminate\Foundation\Http\Kernel, chỉ đổi chỗ Authorize lên trước SubstituteBindings
        // (prependToPriorityList không có tác dụng với middleware đã nằm trong danh sách).
        $middleware->priority([
            HandlePrecognitiveRequests::class,
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            AuthenticatesRequests::class,
            ThrottleRequests::class,
            ThrottleRequestsWithRedis::class,
            AuthenticatesSessions::class,
            // BUG-R1-15: kiểm tài khoản bị khóa trước Authorize để nhận 401 và hủy phiên, không phải 403
            EnsureUserIsActive::class,
            Authorize::class,
            SubstituteBindings::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
        $json = fn (string $m, int $s) => response()->json(['message' => $m], $s);
        $exceptions->render(fn (AuthenticationException $e, Request $r) => $r->is('api/*') ? $json('Phiên đăng nhập đã hết. Vui lòng đăng nhập lại.', 401) : null);
        $exceptions->render(fn (AccessDeniedHttpException|AuthorizationException $e, Request $r) => $r->is('api/*') ? $json('Bạn không có quyền thực hiện thao tác này.', 403) : null);
        $exceptions->render(function (NotFoundHttpException $e, Request $r) use ($json) {
            if (! $r->is('api/*')) {
                return null;
            }

            return $json($e->getPrevious() instanceof ModelNotFoundException ? 'Không tìm thấy dữ liệu yêu cầu.' : 'Không có API này.', 404);
        });
        // BUG-R2-16: giữ Retry-After, X-RateLimit-* để client biết khi nào thử lại
        $exceptions->render(fn (ThrottleRequestsException $e, Request $r) => $r->is('api/*') ? $json('Gửi yêu cầu quá nhanh. Thử lại sau ít phút.', 429)->withHeaders($e->getHeaders()) : null);
        // BUG-R2-19: mất kết nối Redis (phiên, cờ tài khoản) là lỗi tạm thời của hệ thống: 503, không 500
        $exceptions->render(fn (RedisException $e, Request $r) => $r->is('api/*') ? $json('Hệ thống tạm thời không sẵn sàng. Thử lại sau ít phút.', 503) : null);
        $exceptions->render(function (HttpException $e, Request $r) use ($json) {
            return $r->is('api/*') && $e->getStatusCode() === 419 ? $json('Phiên làm việc hết hạn (CSRF). Tải lại trang rồi thử lại.', 419) : null;
        });
        $exceptions->render(fn (TokenMismatchException $e, Request $r) => $r->is('api/*') ? $json('Phiên làm việc hết hạn (CSRF). Tải lại trang rồi thử lại.', 419) : null);
    })->create();
