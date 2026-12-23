<?php

namespace Tests\a1;

use App\Jobs\BuildNetworkJob;
use App\Jobs\DownloadCopernicusJob;
use App\Jobs\RunDbscanJob;
use App\Models\AuditLog;
use App\Models\ClusteringRun;
use App\Models\GridNetwork;
use App\Models\RunBatch;
use App\Services\Import\NetcdfConverter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimedOut;
use Symfony\Component\Process\Process as SymfonyProcess;
use Tests\TestCase;

/**
 * A1 · Kiểm thử 7 tầng vòng 2 · Tầng 2 (tích hợp HTTP + CSDL + hàng đợi):
 * BUG-R1-09 (đẩy job lần chạy lỗi), R1-10 (đẩy lô lỗi), R1-11 (dùng lại lần chạy đang chờ), R1-16 (mạng lưới gửi 2 lần),
 * R1-18 (timeout job tải), R1-19 (timeout chuyển NetCDF).
 * "Redis hàng đợi tắt" là kết nối Redis thật tới cổng không có ai nghe (127.0.0.1:1), phpredis ném RedisException như khi Redis sập.
 */
class A1R2QueueFixesTest extends TestCase
{
    use RefreshDatabase;

    private int $regionId;

    private int $versionId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->actingAsRole('admin');
        $this->regionId = $this->khanhHoa()->id;
        $upload = $this->post("/api/v1/regions/{$this->regionId}/dataset-versions/preview",
            ['file' => UploadedFile::fake()->createWithContent('kh.csv', $this->smallCsv())], ['Accept' => 'application/json'])->json('upload_id');
        $this->versionId = $this->postJson("/api/v1/regions/{$this->regionId}/dataset-versions", ['upload_id' => $upload])->assertStatus(202)->json('id');
    }

    private function breakQueue(): void
    {
        config([
            'database.redis.a1down' => ['host' => '127.0.0.1', 'port' => 1, 'database' => 0, 'timeout' => 1, 'read_timeout' => 1],
            'queue.connections.a1down' => ['driver' => 'redis', 'connection' => 'a1down', 'queue' => 'default', 'retry_after' => 960, 'block_for' => null],
            'queue.default' => 'a1down',
        ]);
        $this->app->forgetInstance('redis');
        Redis::clearResolvedInstances();
    }

    private function restoreQueue(): void
    {
        config(['queue.default' => 'sync']);
    }

    private function runParams(array $over = []): array
    {
        return [...['dataset_version_id' => $this->versionId, 'method' => 'baseline', 'month' => '2023-07', 'eps' => 0.8, 'min_pts' => 2, 'w_t' => 1, 'w_s' => 1, 'w_x' => 0], ...$over];
    }

    /** BUG-R1-09: không đẩy được job thì 503, không để lần chạy kẹt "queued", không ghi nhật ký run.create; lần sau tạo bình thường. */
    public function test_run_dispatch_failure_returns_503_and_leaves_no_run(): void
    {
        $me = $this->actingAsRole('researcher');
        $this->breakQueue();

        $this->postJson('/api/v1/runs', $this->runParams())->assertStatus(503)
            ->assertJsonPath('message', 'Hàng đợi xử lý tạm thời không sẵn sàng. Thử lại sau ít phút.');
        $this->assertSame(0, ClusteringRun::count());
        $this->assertSame(0, AuditLog::where('action', 'run.create')->count());

        $this->restoreQueue();
        $this->postJson('/api/v1/runs', $this->runParams())->assertStatus(202)->assertJsonPath('reused', false)->assertJsonPath('status', 'done');
        $this->assertSame(1, AuditLog::where('action', 'run.create')->where('user_id', $me->id)->count());
    }

    /** BUG-R1-10: không đẩy được lô thì 503, lô "failed", không còn lần chạy queued, người dùng tạo được lô mới (không 409). */
    public function test_batch_dispatch_failure_returns_503_marks_failed_and_unblocks_user(): void
    {
        $me = $this->actingAsRole('researcher');
        $body = ['dataset_version_id' => $this->versionId, 'methods' => ['baseline'], 'month_from' => '2023-06', 'month_to' => '2023-07', 'eps' => 0.8, 'min_pts' => 2, 'w_t' => 1, 'w_s' => 1, 'w_x' => 0];
        $this->breakQueue();

        $this->postJson('/api/v1/batches', $body)->assertStatus(503);
        $batch = RunBatch::where('user_id', $me->id)->sole();
        $this->assertSame('failed', $batch->status);
        $this->assertSame(0, ClusteringRun::where('batch_id', $batch->id)->count());
        $this->assertSame(0, DB::table('job_batches')->count(), 'bản ghi job_batches của lô hỏng phải được Laravel xóa');

        $this->restoreQueue();
        $this->postJson('/api/v1/batches', $body)->assertStatus(202);
    }

    /** BUG-R1-10: lô toàn lần chạy dùng lại (chỉ đẩy FinalizeBatchJob) mà đẩy lỗi cũng 503 + failed. */
    public function test_batch_with_only_reused_runs_dispatch_failure_returns_503(): void
    {
        $me = $this->actingAsRole('researcher');
        $body = ['dataset_version_id' => $this->versionId, 'methods' => ['baseline'], 'month_from' => '2023-07', 'month_to' => '2023-07', 'eps' => 0.8, 'min_pts' => 2, 'w_t' => 1, 'w_s' => 1, 'w_x' => 0];
        $this->postJson('/api/v1/runs', $this->runParams())->assertStatus(202);
        $this->breakQueue();

        $this->postJson('/api/v1/batches', $body)->assertStatus(503);
        $this->assertSame('failed', RunBatch::where('user_id', $me->id)->sole()->status);
        $this->assertSame(1, ClusteringRun::count(), 'lần chạy đã xong được dùng lại không bị xóa');
    }

    /** BUG-R1-11: gửi lại cùng tham số khi lần chạy còn queued/running thì dùng lại, chỉ 1 job; lần chạy failed thì tạo mới. */
    public function test_identical_run_while_in_progress_is_reused_not_queued_twice(): void
    {
        $this->actingAsRole('researcher');
        Queue::fake();

        $id = $this->postJson('/api/v1/runs', $this->runParams())->assertStatus(202)->assertJsonPath('reused', false)->json('id');
        $this->postJson('/api/v1/runs', $this->runParams())->assertOk()->assertJsonPath('reused', true)->assertJsonPath('id', $id);
        Queue::assertPushed(RunDbscanJob::class, 1);

        ClusteringRun::whereKey($id)->update(['status' => 'running']);
        $this->postJson('/api/v1/runs', $this->runParams())->assertOk()->assertJsonPath('id', $id);

        $this->postJson('/api/v1/runs', $this->runParams(['eps' => 0.9]))->assertStatus(202)->assertJsonPath('reused', false);

        ClusteringRun::whereKey($id)->update(['status' => 'failed']);
        $new = $this->postJson('/api/v1/runs', $this->runParams())->assertStatus(202)->assertJsonPath('reused', false)->json('id');
        $this->assertNotSame($id, $new);
        Queue::assertPushed(RunDbscanJob::class, 3);
    }

    /** BUG-R1-16: dựng mạng lưới 2 lần cùng tham số khi lần trước đang dựng thì trả lại mạng lưới đó; tham số khác thì dựng mới. */
    public function test_network_double_submit_while_building_returns_same_network(): void
    {
        Queue::fake();
        $url = "/api/v1/regions/{$this->regionId}/networks";

        $id = $this->postJson($url, ['connectivity' => 8, 'h' => 2])->assertStatus(202)->json('id');
        $this->postJson($url, ['connectivity' => 8, 'h' => 2])->assertOk()->assertJsonPath('id', $id)->assertJsonPath('status', 'building');
        $this->assertSame(1, GridNetwork::where(['region_id' => $this->regionId, 'h' => 2, 'connectivity' => 8])->count());
        Queue::assertPushed(BuildNetworkJob::class, 1);

        $other = $this->postJson($url, ['connectivity' => 4, 'h' => 2])->assertStatus(202)->json('id');
        $this->assertNotSame($id, $other);
    }

    /** BUG-R1-16: mạng lưới cùng tham số đã xong (không còn building) thì gửi lại vẫn dựng mới như trước. */
    public function test_network_resubmit_after_build_done_creates_new(): void
    {
        $url = "/api/v1/regions/{$this->regionId}/networks";
        $first = $this->postJson($url, ['connectivity' => 4, 'h' => 1])->assertStatus(202)->json('id');
        $this->assertSame('ready', GridNetwork::findOrFail($first)->status(), 'hàng đợi sync: job dựng xong ngay');

        $second = $this->postJson($url, ['connectivity' => 4, 'h' => 1])->assertStatus(202)->json('id');
        $this->assertNotSame($first, $second);
    }

    /** BUG-R1-19: chuyển .nc quá thời gian → 422 có thông báo rõ, ghi log netcdf.convert_timeout, không lưu tệp nào lên MinIO. */
    public function test_netcdf_convert_timeout_returns_422_not_500(): void
    {
        Process::fake(function () {
            $p = new SymfonyProcess(['python3', 'to_csv.py']);
            $p->setTimeout(NetcdfConverter::TIMEOUT_SECONDS);

            throw new ProcessTimedOutException(new SymfonyTimedOut($p, SymfonyTimedOut::TYPE_GENERAL), new FakeProcessResult(exitCode: 143));
        });
        Log::spy();

        $nc = UploadedFile::fake()->createWithContent('kh.nc', file_get_contents(base_path('tests/fixtures/netcdf/small.nc')));
        $this->post("/api/v1/regions/{$this->regionId}/dataset-versions/preview", ['file' => $nc], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Chuyển tệp NetCDF quá 100 giây. Hãy chia tệp theo khoảng tháng ngắn hơn rồi tải lên lại.');

        Log::shouldHaveReceived('warning')->with('netcdf.convert_timeout', Mockery::on(fn ($ctx) => $ctx['region_id'] === $this->regionId && $ctx['seconds'] === 100))->once();
        $this->assertSame([], array_values(array_filter(Storage::disk('s3')->allFiles('raw'), fn ($p) => str_ends_with($p, '.nc'))));
    }

    /** BUG-R1-19: giới hạn chuyển NetCDF phải nhỏ hơn fastcgi_read_timeout 120 s của Nginx (repo INfra). */
    public function test_netcdf_timeout_is_below_nginx_fastcgi_read_timeout(): void
    {
        $this->assertLessThan(120, NetcdfConverter::TIMEOUT_SECONDS);
    }

    /** BUG-R1-18: timeout tiến trình tải < timeout job ≤ --timeout=900 của worker < retry_after của hàng Redis. */
    public function test_copernicus_timeouts_are_nested_correctly(): void
    {
        $job = (new \ReflectionClass(DownloadCopernicusJob::class))->getProperty('timeout')->getDefaultValue();
        $process = (int) config('khdb.copernicus.timeout');

        $this->assertLessThanOrEqual(900, $job);
        $this->assertLessThan((int) config('queue.connections.redis.retry_after'), $job);
        $this->assertLessThan($job, $process + NetcdfConverter::TIMEOUT_SECONDS, 'tải + chuyển .nc phải xong trước khi job bị giết');
    }
}
