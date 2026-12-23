<?php

namespace Tests\Feature;

use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\PublishesRegion;
use Tests\TestCase;

/**
 * Lỗi kiểm thử 7 tầng vòng 1 (docs/02-ky-thuat/2026-12-18-kiem-thu-7-tang-vong-1.md):
 * BUG-R1-12 giới hạn tần suất chung cho API; BUG-R1-13 Redis tắt thì trang công khai vẫn đọc được từ MySQL.
 * Redis tắt được giả lập bằng một kho cache luôn ném lỗi kết nối như phpredis.
 */
class ResilienceTest extends TestCase
{
    use PublishesRegion, RefreshDatabase;

    private int $regionId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->actingAsRole('admin');
        $this->regionId = $this->khanhHoa()->id;
        $id = $this->post("/api/v1/regions/{$this->regionId}/dataset-versions/preview",
            ['file' => UploadedFile::fake()->createWithContent('kh.csv', $this->smallCsv())], ['Accept' => 'application/json'])->json('upload_id');
        $this->postJson("/api/v1/regions/{$this->regionId}/dataset-versions", ['upload_id' => $id])->assertStatus(202);
        $this->app['auth']->forgetGuards();
    }

    private function redisDown(): void
    {
        Cache::extend('down', fn () => new Repository(new class implements Store
        {
            private function refuse(): never
            {
                throw new RuntimeException('Connection refused (giả lập Redis tắt)');
            }

            public function get($key)
            {
                $this->refuse();
            }

            public function many(array $keys)
            {
                $this->refuse();
            }

            public function put($key, $value, $seconds)
            {
                $this->refuse();
            }

            public function putMany(array $values, $seconds)
            {
                $this->refuse();
            }

            public function increment($key, $value = 1)
            {
                $this->refuse();
            }

            public function decrement($key, $value = 1)
            {
                $this->refuse();
            }

            public function forever($key, $value)
            {
                $this->refuse();
            }

            public function touch($key, $seconds)
            {
                $this->refuse();
            }

            public function forget($key)
            {
                $this->refuse();
            }

            public function flush()
            {
                $this->refuse();
            }

            public function getPrefix()
            {
                return '';
            }
        }));
        config(['cache.stores.down' => ['driver' => 'down'], 'session.driver' => 'cache', 'session.store' => 'down']);
        Cache::setDefaultDriver('down');
    }

    /** BUG-R1-12: vượt giới hạn chung (khdb.api_rate_per_minute) thì nhận 429. */
    public function test_api_requests_over_the_shared_limit_get_429(): void
    {
        config(['khdb.api_rate_per_minute' => 3]);

        $codes = [];
        for ($i = 0; $i < 4; $i++) {
            $codes[] = $this->getJson('/api/v1/public/regions')->getStatusCode();
        }

        $this->assertSame([200, 200, 200, 429], $codes);
    }

    /** BUG-R1-13: /health không bị giới hạn tần suất, để máy giám sát gọi dày vẫn thấy trạng thái thật. */
    public function test_health_is_not_rate_limited(): void
    {
        config(['khdb.api_rate_per_minute' => 1]);

        $this->getJson('/api/v1/health');
        $this->assertNotSame(429, $this->getJson('/api/v1/health')->getStatusCode());
    }

    /** BUG-R2-11: /health công khai có giới hạn riêng 60 lần/phút/IP (không ghi MinIO mỗi lần, không bị gọi dồn vô hạn). */
    public function test_health_has_its_own_limit_and_does_not_write_to_minio(): void
    {
        $disk = \Mockery::mock(Storage::disk('s3'))->makePartial();
        Storage::set('s3', $disk);

        $codes = array_map(fn () => $this->getJson('/api/v1/health')->getStatusCode(), range(1, 61));

        $this->assertNotContains(429, array_slice($codes, 0, 60));
        $this->assertSame(429, $codes[60]);
        $disk->shouldNotHaveReceived('put');
        $disk->shouldNotHaveReceived('delete');
    }

    /** BUG-R1-13: trình duyệt gửi Origin/Referer (Sanctum mở phiên ở Redis); trang công khai không cần phiên nên không được 500. */
    public function test_public_map_endpoints_from_browser_survive_redis_outage(): void
    {
        $this->publishRegion($this->regionId); // BUG-R2-26: API công khai chỉ mở vùng đã công bố
        $this->redisDown();
        $r = $this->regionId;

        foreach (['/api/v1/public/regions', "/api/v1/public/regions/{$r}/grid", "/api/v1/public/regions/{$r}/months",
            "/api/v1/public/regions/{$r}/values?month=2023-07"] as $url) {
            $this->withHeaders(self::SPA)->getJson($url)->assertOk();
        }
    }

    /** BUG-R1-13: /health trả 503 kèm Redis hỏng, kể cả khi gọi từ trình duyệt. */
    public function test_health_reports_503_when_redis_is_down(): void
    {
        $this->redisDown();
        Redis::shouldReceive('connection')->andThrow(new RuntimeException('Connection refused'));

        $this->withHeaders(self::SPA)->getJson('/api/v1/health')->assertStatus(503)->assertJsonPath('checks.mysql.ok', true);
    }
}
