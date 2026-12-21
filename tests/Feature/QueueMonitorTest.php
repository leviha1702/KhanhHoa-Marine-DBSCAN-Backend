<?php

namespace Tests\Feature;

use App\Jobs\DownloadCopernicusJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Jobs\RedisJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

/** N6 theo dõi hàng đợi. Dùng hàng riêng khdb-test-n6 trên Redis của Dev để không đụng hàng worker đang nghe. */
class QueueMonitorTest extends TestCase
{
    use RefreshDatabase;

    private const Q = 'khdb-test-n6';

    protected function setUp(): void
    {
        parent::setUp();
        config(['khdb.queues' => [self::Q]]);
        $this->clean();
    }

    protected function tearDown(): void
    {
        $this->clean();
        parent::tearDown();
    }

    private function clean(): void
    {
        Redis::connection()->del('queues:'.self::Q, 'queues:'.self::Q.':delayed', 'queues:'.self::Q.':reserved', 'khdb:v1:queue:wait:'.self::Q);
    }

    private function payload(int $age): string
    {
        return json_encode(['uuid' => 'u'.$age, 'displayName' => 'App\\Jobs\\RunDbscanJob', 'job' => 'x', 'data' => [], 'createdAt' => now()->getTimestamp() - $age]);
    }

    public function test_snapshot_counts_waiting_jobs_records_wait_and_lists_failed_jobs(): void
    {
        $r = Redis::connection();
        $r->rpush('queues:'.self::Q, $this->payload(120), $this->payload(5));
        $r->zadd('queues:'.self::Q.':delayed', now()->getTimestamp() + 60, $this->payload(0));

        // Worker lấy 3 job, chờ 10 s, 20 s, 30 s.
        $queue = app('queue')->connection('redis');
        foreach ([10, 20, 30] as $w) {
            Event::dispatch(new JobProcessing('redis', new RedisJob($this->app, $queue, $this->payload($w), $this->payload($w), 'redis', self::Q)));
        }
        // Job của kết nối khác (sync) không được ghi.
        Event::dispatch(new JobProcessing('sync', new RedisJob($this->app, $queue, $this->payload(999), $this->payload(999), 'sync', self::Q)));

        DB::table('failed_jobs')->insert([
            'uuid' => 'f-1', 'connection' => 'redis', 'queue' => 'batch', 'payload' => $this->payload(0),
            'exception' => "RuntimeException: Python lỗi\n#0 /var/www/html/app/Jobs/RunDbscanJob.php(10)", 'failed_at' => now(),
        ]);

        $this->actingAsRole('admin');
        $res = $this->getJson('/api/v1/queues')->assertOk();
        $res->assertJsonPath('queues.0.name', self::Q)
            ->assertJsonPath('queues.0.pending', 2)
            ->assertJsonPath('queues.0.delayed', 1)
            ->assertJsonPath('queues.0.reserved', 0)
            ->assertJsonPath('queues.0.recent.count', 3)
            ->assertJsonPath('queues.0.recent.max_wait_s', 30)
            ->assertJsonPath('queues.0.recent.p95_wait_s', 30)
            ->assertJsonPath('failed.total', 1)
            ->assertJsonPath('failed.by_queue.batch', 1)
            ->assertJsonPath('failed.latest.0.job', 'App\\Jobs\\RunDbscanJob')
            ->assertJsonPath('failed.latest.0.error', 'RuntimeException: Python lỗi');
        $this->assertEqualsWithDelta(120, $res->json('queues.0.oldest_wait_s'), 2);
        $this->assertEquals(20, $res->json('queues.0.recent.avg_wait_s'));
    }

    public function test_failed_job_is_explained_in_plain_vietnamese(): void
    {
        $region = $this->khanhHoa();
        $job = new DownloadCopernicusJob('9f1c2d3e-0000-4000-8000-000000000001', $region->id, '2020-01', '2020-02', 1);
        DB::table('failed_jobs')->insert([
            'uuid' => 'f-2', 'connection' => 'redis', 'queue' => 'maintenance',
            'payload' => json_encode(['displayName' => DownloadCopernicusJob::class, 'timeout' => 900, 'data' => ['command' => serialize($job)]]),
            'exception' => "Symfony\\Component\\Process\\Exception\\ProcessTimedOutException: The process \"'python' 'download_copernicus.py'\" exceeded the timeout of 900 seconds. in /var/www/html/vendor/symfony/process/Process.php:1215\n#0 ...",
            'failed_at' => now(),
        ]);

        $this->actingAsRole('admin');
        $this->getJson('/api/v1/queues')->assertOk()
            ->assertJsonPath('failed.latest.0.job_label', 'Tải dữ liệu từ Copernicus')
            ->assertJsonPath('failed.latest.0.target', 'Khánh Hòa, tháng 01/2020 đến 02/2020')
            ->assertJsonPath('failed.latest.0.reason', 'Chạy quá thời gian cho phép (900 giây) nên bị dừng.')
            ->assertJsonPath('failed.latest.0.hint', 'Máy chủ Copernicus phản hồi chậm hoặc khoảng tải quá lớn. Thử lại với ít tháng hơn, hoặc thử lại sau.')
            ->assertJsonPath('failed.latest.0.error', "Symfony\\Component\\Process\\Exception\\ProcessTimedOutException: The process \"'python' 'download_copernicus.py'\" exceeded the timeout of 900 seconds.");
    }

    public function test_only_admin_can_read_queues(): void
    {
        $this->getJson('/api/v1/queues')->assertStatus(401);
        foreach (['researcher', 'viewer'] as $role) {
            $this->actingAsRole($role);
            $this->getJson('/api/v1/queues')->assertStatus(403);
        }
    }
}
