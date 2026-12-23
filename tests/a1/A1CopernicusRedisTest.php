<?php

namespace Tests\a1;

use App\Services\Import\CopernicusDownloader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * A1 · Tầng 2 (integration Redis thật) · F2.2 (G14): trạng thái lần tải và khóa chống tải trùng chạy trên Redis thật
 * thay cho cache array của phpunit.xml. Cách ly: CSDL Redis số 14 (trống khi kiểm), tiền tố khóa "a1-test:",
 * cuối test chỉ xóa khóa có tiền tố này, không flush.
 */
#[Group('integration')]
class A1CopernicusRedisTest extends TestCase
{
    use RefreshDatabase;

    private const PREFIX = 'a1-test:';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.redis.a1' => array_merge(config('database.redis.default'), ['database' => 14]),
            'cache.stores.a1redis' => ['driver' => 'redis', 'connection' => 'a1', 'lock_connection' => 'a1'],
            'cache.prefix' => self::PREFIX,
            'cache.default' => 'a1redis',
            'khdb.copernicus.username' => 'a1-user', 'khdb.copernicus.password' => 'a1-pass',
        ]);
        $this->app->forgetInstance('redis');
        Redis::clearResolvedInstances();
        $this->app->forgetInstance('cache');
        $this->app->forgetInstance('cache.store');
        Cache::clearResolvedInstances();
        Redis::connection('a1')->ping();
    }

    protected function tearDown(): void
    {
        $r = Redis::connection('a1');
        foreach ($r->keys(self::PREFIX.'*') as $k) {
            $r->del($k);
        }
        parent::tearDown();
    }

    public function test_download_state_round_trips_through_redis_and_show_matches_region(): void
    {
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        Queue::fake();

        $id = $this->postJson("/api/v1/regions/{$r->id}/downloads", ['month_from' => '2020-01', 'month_to' => '2020-02'])->assertStatus(202)->json('id');

        $this->assertNotEmpty(Redis::connection('a1')->keys(self::PREFIX.'copernicus:download:'.$id));
        $this->getJson("/api/v1/regions/{$r->id}/downloads/{$id}")->assertOk()->assertJsonPath('region_id', $r->id)->assertJsonPath('status', 'queued');
        $this->getJson("/api/v1/regions/{$r->id}/downloads")->assertOk()->assertJsonPath('items.0.id', $id);
    }

    public function test_second_download_for_same_region_is_rejected409_on_redis(): void
    {
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        Queue::fake();

        $this->postJson("/api/v1/regions/{$r->id}/downloads", ['month_from' => '2020-01', 'month_to' => '2020-02'])->assertStatus(202);
        $this->postJson("/api/v1/regions/{$r->id}/downloads", ['month_from' => '2021-01', 'month_to' => '2021-02'])->assertStatus(409);

        $this->assertCount(1, CopernicusDownloader::recent($r));
    }

    public function test_download_lock_is_exclusive_on_redis(): void
    {
        $first = Cache::lock('copernicus:download:lock:a1', 10);
        $this->assertTrue($first->get());

        $this->assertFalse(Cache::lock('copernicus:download:lock:a1', 10)->get());

        $first->release();
        $this->assertTrue(Cache::lock('copernicus:download:lock:a1', 10)->get());
    }

    public function test_download_state_has_seven_day_ttl_on_redis(): void
    {
        $r = $this->khanhHoa();
        $s = CopernicusDownloader::create($r, '2020-01', '2020-02', $this->makeUser('admin')->id);

        $ttl = Redis::connection('a1')->ttl(self::PREFIX.CopernicusDownloader::key($s['id']));

        $this->assertGreaterThan(7 * 86400 - 60, $ttl);
        $this->assertLessThanOrEqual(7 * 86400, $ttl);
    }
}
