<?php

use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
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
        $middleware->trustProxies(at: '*');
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
        $exceptions->render(fn (ThrottleRequestsException $e, Request $r) => $r->is('api/*') ? $json('Gửi yêu cầu quá nhanh. Thử lại sau ít phút.', 429) : null);
        $exceptions->render(function (HttpException $e, Request $r) use ($json) {
            return $r->is('api/*') && $e->getStatusCode() === 419 ? $json('Phiên làm việc hết hạn (CSRF). Tải lại trang rồi thử lại.', 419) : null;
        });
        $exceptions->render(fn (TokenMismatchException $e, Request $r) => $r->is('api/*') ? $json('Phiên làm việc hết hạn (CSRF). Tải lại trang rồi thử lại.', 419) : null);
    })->create();
