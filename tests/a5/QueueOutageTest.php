<?php

namespace Tests\a5;

use App\Models\ClusteringRun;
use App\Models\RunBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/**
 * Tầng độ tin cậy (A5): ghi CSDL xong rồi mới đẩy job; hàng đợi (Redis) lỗi đúng lúc đẩy → bản ghi không được kẹt "queued"/"running"
 * mãi (chặn xóa lần chạy F4.7, chặn xóa phiên bản F2.6, chặn tạo lô mới F4.6). Giả lập: kết nối hàng đợi ném lỗi khi đẩy job.
 */
class QueueOutageTest extends TestCase
{
    use A5Fixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeS3();
        $this->seedRegion();
    }

    /** Kết nối hàng đợi mặc định đổi sang driver luôn ném lỗi khi đẩy job (như phpredis khi Redis tắt). */
    private function breakQueue(): void
    {
        Queue::extend('a5broken', fn () => new class extends SyncQueue
        {
            public function push($job, $data = '', $queue = null) { throw new RuntimeException('a5: Redis connection refused'); }

            public function pushRaw($payload, $queue = null, array $options = []) { throw new RuntimeException('a5: Redis connection refused'); }

            public function later($delay, $job, $data = '', $queue = null) { throw new RuntimeException('a5: Redis connection refused'); }

            public function bulk($jobs, $data = '', $queue = null) { throw new RuntimeException('a5: Redis connection refused'); }
        });
        config(['queue.connections.a5broken' => ['driver' => 'a5broken'], 'queue.default' => 'a5broken']);
    }

    public function test_run_is_not_left_queued_when_dispatch_fails(): void
    {
        $this->actingAsRole('researcher');
        $this->breakQueue();

        $code = $this->postJson('/api/v1/runs', $this->runParams())->status();

        $stuck = ClusteringRun::where('status', 'queued')->pluck('id')->all();
        $this->assertSame([], $stuck, "POST /runs → {$code}; lần chạy kẹt queued (không job nào xử lý, không xóa được): ".implode(',', $stuck));
    }

    public function test_batch_is_not_left_running_when_dispatch_fails(): void
    {
        $this->actingAsRole('researcher');
        $this->breakQueue();
        $body = ['dataset_version_id' => $this->versionId, 'methods' => ['baseline'], 'month_from' => '2023-06', 'month_to' => '2023-07', 'eps' => 0.8, 'min_pts' => 2];

        $code = $this->postJson('/api/v1/batches', $body)->status();

        $this->assertSame(0, RunBatch::whereIn('status', ['queued', 'running'])->count(), "POST /batches → {$code}; lô kẹt running chặn tạo lô mới (409) tới khi hủy tay");
    }
}
