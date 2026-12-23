<?php

namespace App\Support;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * BUG-R1-13: cache cho dữ liệu đọc được lại từ MySQL (bản đồ công khai). Redis lỗi thì tính thẳng từ CSDL thay vì trả 500.
 * Không dùng cho dữ liệu chỉ có ở Redis (nhóm G trong architecture.md).
 */
final class SafeCache
{
    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function remember(string $key, int $ttl, Closure $callback): mixed
    {
        // BUG-R2-21: lỗi xảy ra bên trong hàm tính (kể cả MySQL "Connection refused") thì ném lại, không chạy lần hai.
        $computing = false;
        $computed = false;
        $value = null;
        try {
            return Cache::remember($key, $ttl, function () use ($callback, &$computing, &$computed, &$value) {
                $computing = true;
                $value = $callback();
                $computing = false;
                $computed = true;

                return $value;
            });
        } catch (Throwable $e) {
            if ($computing || ! self::isStoreOutage($e)) {
                throw $e;
            }
            report($e);

            return $computed ? $value : $callback();
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        try {
            return Cache::get($key, $default);
        } catch (Throwable $e) {
            report($e);

            return $default;
        }
    }

    /** Kho cache (Redis) mất kết nối; lỗi CSDL không tính. */
    private static function isStoreOutage(Throwable $e): bool
    {
        return $e instanceof \RedisException
            || (! $e instanceof QueryException && str_contains(strtolower($e->getMessage()), 'connection'));
    }
}
