<?php

namespace Tests\a1;

use App\Models\DatasetVersion;
use App\Support\SafeCache;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/**
 * A1 · Kiểm thử 7 tầng vòng 2 · Tầng 1-2: SafeCache (BUG-R1-13), ThrottleApiFailOpen (BUG-R1-12/13), khdb:prune-raw với .nc (BUG-R1-20).
 */
class A1R2ResilienceFixesTest extends TestCase
{
    use RefreshDatabase;

    private function useStore(A1BrokenStore $store): void
    {
        Cache::extend('a1broken', fn () => new Repository($store));
        config(['cache.stores.a1broken' => ['driver' => 'a1broken']]);
        Cache::setDefaultDriver('a1broken');
    }

    private static function redisDown(): A1BrokenStore
    {
        return new A1BrokenStore(fn () => new \RedisException('Connection refused'));
    }

    /** Thay kho đếm của bộ giới hạn tần suất (singleton đã dựng lúc boot với kho mặc định). */
    private function limiterStore(A1BrokenStore $store): void
    {
        $limiter = $this->app->make(RateLimiter::class);
        $repo = new Repository($store);
        (fn () => $this->cache = $repo)->call($limiter);
    }

    // ---------- SafeCache ----------

    public function test_safe_cache_remember_caches_value_when_store_is_up(): void
    {
        $n = 0;
        $this->assertSame(42, SafeCache::remember('a1:k', 60, function () use (&$n) {
            $n++;

            return 42;
        }));
        $this->assertSame(42, SafeCache::remember('a1:k', 60, function () use (&$n) {
            $n++;

            return 99;
        }));
        $this->assertSame(1, $n);
    }

    public function test_safe_cache_remember_computes_from_source_when_redis_down_and_reports(): void
    {
        Exceptions::fake();
        $this->useStore(self::redisDown());
        $n = 0;

        $this->assertSame(['a' => 1], SafeCache::remember('a1:k', 60, function () use (&$n) {
            $n++;

            return ['a' => 1];
        }));
        $this->assertSame(1, $n, 'Redis lỗi ngay ở bước đọc: chỉ tính một lần');
        Exceptions::assertReported(\RedisException::class);
    }

    public function test_safe_cache_remember_rethrows_callback_error_once_without_report(): void
    {
        Exceptions::fake();
        $n = 0;

        try {
            SafeCache::remember('a1:k', 60, function () use (&$n) {
                $n++;
                throw new LogicException('lỗi trong hàm tính');
            });
            $this->fail('phải ném lại lỗi của hàm tính');
        } catch (LogicException $e) {
            $this->assertSame('lỗi trong hàm tính', $e->getMessage());
        }
        $this->assertSame(1, $n);
        Exceptions::assertNothingReported();
    }

    public function test_safe_cache_get_returns_default_when_redis_down_and_reports(): void
    {
        Exceptions::fake();
        $this->useStore(self::redisDown());

        $this->assertSame(7, SafeCache::get('a1:ver', 7));
        Exceptions::assertReported(\RedisException::class);
    }

    public function test_safe_cache_get_returns_stored_value(): void
    {
        Cache::put('a1:ver', 5, 60);

        $this->assertSame(5, SafeCache::get('a1:ver', 1));
    }

    // ---------- ThrottleApiFailOpen ----------

    /** Lỗi Redis phát sinh SAU khi request đã vào ứng dụng phải ném ra (500), không được chạy handler lần 2. */
    public function test_throttle_rethrows_redis_error_raised_inside_handler_and_runs_it_once(): void
    {
        $calls = 0;
        Route::middleware('api')->get('/api/v1/__a1/boom', function () use (&$calls) {
            $calls++;

            throw new \RedisException('Connection refused');
        });

        // Lỗi ném lại tới bộ xử lý lỗi chung: từ BUG-R2-19, mất kết nối Redis trả 503 (trước đó 500); handler vẫn chỉ chạy 1 lần.
        $this->getJson('/api/v1/__a1/boom')->assertStatus(503);
        $this->assertSame(1, $calls);
    }

    /** Kho đếm (Redis) sập trước khi vào ứng dụng: cho qua (fail-open), handler chạy đúng 1 lần, có report. */
    public function test_throttle_fails_open_when_limiter_store_is_down(): void
    {
        Exceptions::fake();
        $calls = 0;
        Route::middleware('api')->get('/api/v1/__a1/ok', function () use (&$calls) {
            $calls++;

            return ['ok' => true];
        });
        $this->limiterStore(self::redisDown());

        $this->getJson('/api/v1/__a1/ok')->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(1, $calls);
        Exceptions::assertReported(\RedisException::class);
    }

    /** Lỗi kho đếm KHÔNG phải mất kết nối (cấu hình, dữ liệu hỏng) thì không cho qua: 500, handler không chạy. */
    public function test_throttle_does_not_fail_open_on_non_outage_store_error(): void
    {
        $calls = 0;
        Route::middleware('api')->get('/api/v1/__a1/ok2', function () use (&$calls) {
            $calls++;

            return ['ok' => true];
        });
        $this->limiterStore(new A1BrokenStore(fn () => new RuntimeException('ERR wrong kind of value')));

        $this->getJson('/api/v1/__a1/ok2')->assertStatus(500);
        $this->assertSame(0, $calls);
    }

    /** BUG-R1-12: giới hạn đếm theo từng người dùng đăng nhập, người này hết lượt không chặn người khác. */
    public function test_shared_limit_is_per_user(): void
    {
        config(['khdb.api_rate_per_minute' => 2]);
        $a = $this->makeUser('researcher');
        $b = $this->makeUser('researcher');

        $this->actingAs($a, 'sanctum');
        $codes = [];
        for ($i = 0; $i < 3; $i++) {
            $codes[] = $this->getJson('/api/v1/regions')->getStatusCode();
        }
        $this->assertSame([200, 200, 429], $codes);

        $this->app['auth']->forgetGuards();
        $this->actingAs($b, 'sanctum');
        $this->getJson('/api/v1/regions')->assertOk();
    }

    /** BUG-R1-12: vượt giới hạn trả JSON tiếng Việt thống nhất. Header Retry-After: xem A1R2BugReproTest (BUG-R2-A1-3). */
    public function test_shared_limit_429_has_vietnamese_json_message(): void
    {
        config(['khdb.api_rate_per_minute' => 1]);

        $this->getJson('/api/v1/public/regions')->assertOk()->assertHeader('X-RateLimit-Limit', '1')->assertHeader('X-RateLimit-Remaining', '0');
        $this->getJson('/api/v1/public/regions')->assertStatus(429)->assertJsonPath('message', 'Gửi yêu cầu quá nhanh. Thử lại sau ít phút.');
    }

    /** Mặc định 600 lượt/phút (config khdb.api_rate_per_minute, env KHDB_API_RATE_PER_MINUTE). */
    public function test_default_limit_comes_from_config(): void
    {
        $this->getJson('/api/v1/public/regions')->assertOk()->assertHeader('X-RateLimit-Limit', (string) config('khdb.api_rate_per_minute'));
        $this->assertGreaterThan(0, config('khdb.api_rate_per_minute'));
    }

    // ---------- khdb:prune-raw với .nc (BUG-R1-20) ----------

    public function test_prune_raw_handles_nc_twins(): void
    {
        Storage::fake('s3');
        $region = $this->khanhHoa();
        $r = $region->id;
        [$used, $pending, $orphan, $lonely] = [str_repeat('a', 64), str_repeat('b', 64), str_repeat('c', 64), str_repeat('d', 64)];
        $files = [
            "raw/{$r}/{$used}.csv", "raw/{$r}/{$used}.nc",
            "raw/{$r}/{$pending}.csv", "raw/{$r}/{$pending}.nc",
            "raw/{$r}/{$orphan}.csv", "raw/{$r}/{$orphan}.nc",
            "raw/{$r}/{$lonely}.nc",
            "raw/{$r}/ghi-chu.txt",
        ];
        foreach ($files as $p) {
            Storage::disk('s3')->put($p, 'x');
        }
        DatasetVersion::create(['region_id' => $r, 'code' => 'V1', 'period_from' => '2023-06', 'period_to' => '2023-07', 'file_path' => "raw/{$r}/{$used}.csv"]);
        Cache::put("upload:{$r}:{$pending}", ['period_from' => '2023-06'], 3600);

        $this->artisan('khdb:prune-raw', ['--dry-run' => true])->expectsOutputToContain('3 tệp mồ côi')->assertSuccessful();
        foreach ($files as $p) {
            Storage::disk('s3')->assertExists($p);
        }

        $this->artisan('khdb:prune-raw')->expectsOutputToContain('3 tệp mồ côi')->assertSuccessful();

        foreach (["raw/{$r}/{$orphan}.csv", "raw/{$r}/{$orphan}.nc", "raw/{$r}/{$lonely}.nc"] as $p) {
            Storage::disk('s3')->assertMissing($p);
        }
        foreach (["raw/{$r}/{$used}.csv", "raw/{$r}/{$used}.nc", "raw/{$r}/{$pending}.csv", "raw/{$r}/{$pending}.nc", "raw/{$r}/ghi-chu.txt"] as $p) {
            Storage::disk('s3')->assertExists($p);
        }
    }
}
