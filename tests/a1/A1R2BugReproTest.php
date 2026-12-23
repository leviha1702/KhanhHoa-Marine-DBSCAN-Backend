<?php

namespace Tests\a1;

use App\Support\SafeCache;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\TestCase;

/**
 * A1 · vòng 2 · Tái hiện lỗi (ĐỎ cho tới khi sửa).
 *
 * BUG-R2-A1-2: SafeCache::remember coi mọi lỗi có chữ "connection" là lỗi Redis. Khi chính hàm tính lỗi vì MySQL mất kết nối
 * (QueryException "SQLSTATE[HY000] [2002] Connection refused"), lỗi bị report rồi hàm tính chạy LẦN HAI, trái với chú thích
 * "Lỗi do chính hàm tính (truy vấn CSDL...) thì ném lại, không gọi lần hai" (app/Support/SafeCache.php:27-32, 47-53).
 */
class A1R2BugReproTest extends TestCase
{
    use RefreshDatabase;

    public function test_safe_cache_does_not_rerun_callback_when_mysql_connection_refused(): void
    {
        Exceptions::fake();
        config(['database.connections.a1dead' => [...config('database.connections.mysql'), 'host' => '127.0.0.1', 'port' => 1]]);
        $n = 0;

        try {
            SafeCache::remember('a1:bug2', 60, function () use (&$n) {
                $n++;

                return DB::connection('a1dead')->select('select 1');
            });
            $this->fail('MySQL tắt thì phải ném QueryException');
        } catch (QueryException $e) {
            $this->assertStringContainsStringIgnoringCase('connection refused', $e->getMessage());
        }

        $this->assertSame(1, $n, 'hàm tính (truy vấn MySQL) bị gọi '.$n.' lần khi Redis vẫn chạy bình thường');
        Exceptions::assertNothingReported();
    }

    /**
     * BUG-R2-A1-3: 429 của bộ giới hạn chung (BUG-R1-12) mất header Retry-After/X-RateLimit-* vì bootstrap/app.php:76 dựng lại
     * JSON mới từ ThrottleRequestsException mà không chép $e->getHeaders(). Client không biết bao lâu thì thử lại (RFC 6585 §4).
     */
    public function test_shared_limit_429_keeps_retry_after_header(): void
    {
        config(['khdb.api_rate_per_minute' => 1]);

        $this->getJson('/api/v1/public/regions')->assertOk();
        $res = $this->getJson('/api/v1/public/regions')->assertStatus(429);

        $this->assertNotNull($res->headers->get('Retry-After'), 'thiếu Retry-After trong phản hồi 429');
    }
}
