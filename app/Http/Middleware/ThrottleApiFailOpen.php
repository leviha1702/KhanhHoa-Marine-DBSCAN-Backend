<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Predis\Connection\ConnectionException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * BUG-R1-12: giới hạn tần suất chung cho mọi API (bộ giới hạn "api", khdb.api_rate_per_minute).
 * BUG-R1-13: bộ đếm nằm ở Redis; Redis lỗi trước khi request vào ứng dụng thì cho qua (fail-open) và ghi log,
 * để trang công khai vẫn đọc được từ MySQL. Lỗi phát sinh sau khi request đã vào ứng dụng thì ném lại như bình thường.
 */
class ThrottleApiFailOpen extends ThrottleRequests
{
    public function handle($request, Closure $next, ...$limits): Response
    {
        $entered = false;
        $inner = function (Request $req) use ($next, &$entered) {
            $entered = true;

            return $next($req);
        };
        try {
            // Giữ đúng số đối số: ThrottleRequests chỉ dùng bộ giới hạn theo tên khi được gọi với đúng 3 đối số
            return parent::handle($request, $inner, ...$limits);
        } catch (Throwable $e) {
            if ($entered || ! self::isStoreOutage($e)) {
                throw $e;
            }
            report($e);

            return $next($request);
        }
    }

    /** Chỉ cho qua khi kho đếm (Redis) mất kết nối; lỗi cấu hình hay 429 vẫn ném như bình thường. */
    private static function isStoreOutage(Throwable $e): bool
    {
        return $e instanceof \RedisException
            || $e instanceof ConnectionException
            || str_contains(strtolower($e->getMessage()), 'connection refused')
            || str_contains(strtolower($e->getMessage()), 'getaddrinfo');
    }
}
