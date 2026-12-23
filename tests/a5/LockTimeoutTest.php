<?php

namespace Tests\a5;

use App\Models\Region;
use App\Services\Import\CopernicusDownloader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Vòng 2, N-11: CopernicusDownloadController::store dùng Cache::lock(...)->block(5). Khóa đang bị giữ quá 5 s
 * (request khác đang tạo lần tải, hoặc tiến trình chết giữ khóa tới hết TTL 10 s) thì block() ném LockTimeoutException.
 * Mong đợi: phản hồi có kiểm soát (409 hoặc 503), không 500. Test chờ thật 5 s.
 */
class LockTimeoutTest extends TestCase
{
    use A5Fixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeS3();
        $this->seedRegion(withNetwork: false);
        config(['khdb.copernicus.username' => 'a5-user', 'khdb.copernicus.password' => 'a5-pass']);
        Queue::fake();
    }

    public function test_download_store_when_region_lock_is_held_does_not_500(): void
    {
        $held = Cache::lock("copernicus:download:lock:{$this->regionId}", 10);
        $this->assertTrue($held->get(), 'giữ khóa thay cho request song song');

        $t0 = microtime(true);
        $res = $this->postJson("/api/v1/regions/{$this->regionId}/downloads", ['month_from' => '2020-01', 'month_to' => '2020-03']);
        $waited = microtime(true) - $t0;
        $held->release();

        $this->assertNotSame(500, $res->status(), sprintf('khóa bị giữ → %d sau %.1f s: %s', $res->status(), $waited,
            mb_substr((string) ($res->json('message') ?? $res->getContent()), 0, 160)));
        $this->assertContains($res->status(), [409, 423, 429, 503]);
        $this->assertNull(CopernicusDownloader::activeFor(Region::find($this->regionId)), 'không tạo lần tải khi không lấy được khóa');
    }

    public function test_download_store_after_lock_released_is_accepted(): void
    {
        $held = Cache::lock("copernicus:download:lock:{$this->regionId}", 10);
        $held->get();
        $held->release();

        $this->postJson("/api/v1/regions/{$this->regionId}/downloads", ['month_from' => '2020-01', 'month_to' => '2020-03'])->assertStatus(202);
        $this->postJson("/api/v1/regions/{$this->regionId}/downloads", ['month_from' => '2020-01', 'month_to' => '2020-03'])->assertStatus(409);
    }
}
