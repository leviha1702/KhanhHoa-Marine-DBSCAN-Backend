<?php

namespace Tests\a5;

use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\PublishesRegion;
use Tests\TestCase;

/**
 * Tầng độ tin cậy (A5), không cần dừng Redis thật: thay kho cache bằng kho luôn ném lỗi kết nối (giống phpredis khi Redis tắt).
 * KT-TC-01: API công khai đọc được từ MySQL thì không nên trả 500 khi chỉ cache hỏng.
 * KT-TH-10: lệnh dọn tệp mồ côi khdb:prune-raw (đang ở cây làm việc, chưa commit).
 */
class CacheOutageTest extends TestCase
{
    use A5Fixture, PublishesRegion, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeS3();
        $this->seedRegion(withNetwork: false);
    }

    private function breakCache(): void
    {
        Cache::extend('a5broken', fn () => new Repository(new class implements Store
        {
            public function __call($m, $a)
            {
                throw new RuntimeException('a5: Connection refused (Redis tắt)');
            }

            public function get($key)
            {
                throw new RuntimeException('a5: Connection refused');
            }

            public function many(array $keys)
            {
                throw new RuntimeException('a5: Connection refused');
            }

            public function put($key, $value, $seconds)
            {
                throw new RuntimeException('a5: Connection refused');
            }

            public function putMany(array $values, $seconds)
            {
                throw new RuntimeException('a5: Connection refused');
            }

            public function increment($key, $value = 1)
            {
                throw new RuntimeException('a5: Connection refused');
            }

            public function decrement($key, $value = 1)
            {
                throw new RuntimeException('a5: Connection refused');
            }

            public function forever($key, $value)
            {
                throw new RuntimeException('a5: Connection refused');
            }

            public function touch($key, $seconds)
            {
                throw new RuntimeException('a5: Connection refused');
            }

            public function forget($key)
            {
                throw new RuntimeException('a5: Connection refused');
            }

            public function flush()
            {
                throw new RuntimeException('a5: Connection refused');
            }

            public function getPrefix()
            {
                return '';
            }
        }));
        config(['cache.stores.a5broken' => ['driver' => 'a5broken']]);
        Cache::setDefaultDriver('a5broken');
    }

    public function test_public_values_survive_cache_outage_kt_tc_01(): void
    {
        $this->publishRegion($this->regionId); // BUG-R2-26: API công khai chỉ mở vùng đã công bố
        $this->breakCache();

        $this->getJson("/api/v1/public/regions/{$this->regionId}/values?month=2023-07")->assertOk();
    }

    public function test_public_regions_survive_cache_outage(): void
    {
        $this->breakCache();

        $this->getJson('/api/v1/public/regions')->assertStatus(200);
    }

    public function test_prune_raw_removes_orphan_csv_and_its_nc_twin_kt_th_10(): void
    {
        $sha = str_repeat('a5', 32);
        Storage::disk('s3')->put("raw/{$this->regionId}/{$sha}.csv", 'a5');
        Storage::disk('s3')->put("raw/{$this->regionId}/{$sha}.nc", 'a5');

        $this->artisan('khdb:prune-raw')->assertSuccessful();

        $left = array_values(array_filter(Storage::disk('s3')->allFiles("raw/{$this->regionId}"), fn ($f) => str_contains($f, $sha)));
        $this->assertSame([], $left, 'tệp mồ côi còn lại sau khdb:prune-raw');
    }
}
