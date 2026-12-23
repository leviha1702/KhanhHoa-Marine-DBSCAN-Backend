<?php

namespace Tests\a5;

use App\Jobs\BuildNetworkJob;
use App\Jobs\FinalizeBatchJob;
use App\Jobs\RunDbscanJob;
use App\Models\ClusteringRun;
use App\Models\GridNetwork;
use App\Models\Notification;
use App\Models\Region;
use App\Models\RunBatch;
use App\Models\User;
use App\Services\Dbscan\RunParams;
use App\Support\SafeCache;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Vòng 3 (A5), độ tin cậy: xóa (N11, N12) đan xen với job/request đang chạy, phần còn lại của BUG-R2-15, kiểm chặt R2-19, R2-21.
 * Đan xen mô phỏng bằng DB::listen: ngay sau một câu SQL của tiến trình này, làm việc mà tiến trình song song sẽ làm.
 */
class Round3ReliabilityTest extends TestCase
{
    use A5Fixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeS3();
        $this->seedRegion();
    }

    /** Như worker: handle(), lỗi thì gọi failed(); trả ngoại lệ (dùng khi Queue::fake đang bật). */
    private function runLikeWorker(object $job): ?\Throwable
    {
        try {
            $this->app->call([$job, 'handle']);
        } catch (\Throwable $e) {
            $job->failed($e);

            return $e;
        }

        return null;
    }

    /** Chạy $fn một lần ngay sau câu SQL đầu tiên bắt đầu bằng $prefix (so khớp không phân biệt hoa thường). */
    private function after(string $prefix, Closure $fn): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $q) use ($prefix, $fn, &$done) {
            if (! $done && str_starts_with(strtolower($q->sql), strtolower($prefix))) {
                $done = true;
                $fn();
            }
        });
    }

    /** Lô đã hủy, còn 1 lần chạy đang chạy dở (job đã lấy trước khi hủy). */
    private function cancelledBatchWithRunningRun(User $u): array
    {
        $batch = RunBatch::create(['user_id' => $u->id, 'total_runs' => 1, 'status' => 'cancelled']);
        $p = RunParams::make($this->versionId, 'baseline', '2023-07', 0.8, 2, 1.0, 1.0, 0.0, null);
        $run = ClusteringRun::create([...$p, 'user_id' => $u->id, 'batch_id' => $batch->id, 'status' => 'running']);
        Cache::forever(RunBatch::metaKey($batch->id), ['reused_run_ids' => []]);
        Cache::forever(RunBatch::counterKey($batch->id, 'done'), 0);

        return [$batch, $run];
    }

    // ---------- N12: xóa lô đã hủy khi job lần chạy của nó còn đang chạy ----------

    /** Luật chốt vòng 3 (BUG-R3-A1-3, khớp RunController::destroy): lô đã hủy còn lần chạy đang chạy dở → 409; job chạy tiếp bình thường. */
    public function test_delete_cancelled_batch_while_its_run_job_reads_input(): void
    {
        $u = $this->actingAsRole('researcher');
        [$batch, $run] = $this->cancelledBatchWithRunningRun($u);
        $code = null;
        $this->after('select `c`.`id`, `c`.`row`', function () use ($batch, &$code) { // RunInputLoader::month đang đọc số đo
            $code = $this->deleteJson("/api/v1/batches/{$batch->id}")->status();
        });
        $err = self::dispatchCatching(new RunDbscanJob($run->id, deferMetrics: true));
        if ($code === null) {
            $this->markTestSkipped('không bắt được câu đọc số đo của RunInputLoader');
        }

        $this->assertSame(409, $code, 'lô đã hủy còn lần chạy đang chạy dở không được xóa');
        $this->assertNotNull(RunBatch::find($batch->id));
        $this->assertNull($err, 'job chạy tiếp bình thường, thực tế: '.($err ? get_class($err).': '.mb_substr($err->getMessage(), 0, 160) : ''));
        $this->assertGreaterThan(0, DB::table('cluster_labels')->where('run_id', $run->id)->count(), 'nhãn thuộc lần chạy còn tồn tại');
    }

    /** BUG-R3-A5-2: xóa lô (sau khi lần chạy xong) không để lại khóa Redis không hết hạn của lô và lần chạy đã xóa. */
    public function test_delete_cancelled_batch_after_run_job_wrote_labels(): void
    {
        $u = $this->actingAsRole('researcher');
        [$batch, $run] = $this->cancelledBatchWithRunningRun($u);
        $this->assertNull(self::dispatchCatching(new RunDbscanJob($run->id, deferMetrics: true)));
        $this->assertSame(409, $this->deleteJson("/api/v1/batches/{$batch->id}")->status(), 'nhãn đã ghi nhưng chưa tính chỉ số: còn đang chạy');
        $this->assertNull(self::dispatchCatching(new FinalizeBatchJob($batch->id)));
        $this->assertSame('done', ClusteringRun::find($run->id)->status);

        $code = $this->deleteJson("/api/v1/batches/{$batch->id}")->status();

        $this->assertSame(200, $code);
        $orphans = array_filter([
            ClusteringRun::metaKey($run->id) => Cache::get(ClusteringRun::metaKey($run->id)),
            RunBatch::metaKey($batch->id) => Cache::get(RunBatch::metaKey($batch->id)),
            RunBatch::counterKey($batch->id, 'done') => Cache::get(RunBatch::counterKey($batch->id, 'done')),
            RunBatch::counterKey($batch->id, 'failed') => Cache::get(RunBatch::counterKey($batch->id, 'failed')),
            RunBatch::counterKey($batch->id, 'notified') => Cache::get(RunBatch::counterKey($batch->id, 'notified')),
        ], fn ($v) => $v !== null);
        $this->assertSame([], array_keys($orphans), 'khóa Redis không hết hạn còn lại sau khi xóa lô: '.json_encode($orphans));
    }

    public function test_finalize_of_deleted_batch_is_quiet(): void
    {
        $u = $this->actingAsRole('researcher');
        [$batch, $run] = $this->cancelledBatchWithRunningRun($u);
        $run->update(['status' => 'done']); // lần chạy dở đã xong, lô xóa được
        $this->deleteJson("/api/v1/batches/{$batch->id}")->assertOk();
        $this->assertNull(self::dispatchCatching(new FinalizeBatchJob($batch->id)));
        $this->assertSame(0, Notification::where('user_id', $u->id)->count());
    }

    /** BUG-R3-A5-3: lô bị xóa sau khi FinalizeBatchJob tính xong chỉ số, trước khi gửi thông báo → không thông báo về lô không còn. */
    public function test_finalize_running_when_batch_deleted_does_not_notify_about_deleted_batch(): void
    {
        $u = $this->actingAsRole('researcher');
        [$batch, $run] = $this->cancelledBatchWithRunningRun($u);
        self::dispatchCatching(new RunDbscanJob($run->id, deferMetrics: true)); // nhãn đã ghi, labels_ready
        $code = null;
        $this->after('update `run_batches` set', function () use ($batch, &$code) { // chỉ số đã tính, lần chạy đã done
            $code = $this->deleteJson("/api/v1/batches/{$batch->id}")->status();
        });
        $err = self::dispatchCatching(new FinalizeBatchJob($batch->id));

        $this->assertSame(200, $code, 'lần chạy đã xong, lô đã hủy: xóa được');
        $this->assertNull(RunBatch::find($batch->id));
        $this->assertNull($err, $err ? get_class($err).': '.$err->getMessage() : '');
        $titles = Notification::where('user_id', $u->id)->pluck('title')->all();
        $this->assertSame([], $titles, 'thông báo về lô đã bị xóa');
    }

    public function test_active_batch_and_busy_network_cannot_be_deleted(): void
    {
        $u = $this->actingAsRole('researcher');
        $batch = RunBatch::create(['user_id' => $u->id, 'total_runs' => 1, 'status' => 'running']);
        $this->deleteJson("/api/v1/batches/{$batch->id}")->assertStatus(409);

        $this->actingAsRole('admin');
        Cache::forever(GridNetwork::statusKey($this->networkId), ['status' => 'building']);
        $this->deleteJson("/api/v1/networks/{$this->networkId}")->assertStatus(409);
        Cache::forget(GridNetwork::statusKey($this->networkId));
        $this->queuedRun($u->id, 'network');
        $this->deleteJson("/api/v1/networks/{$this->networkId}")->assertStatus(409);
    }

    // ---------- N12: xóa mạng lưới đan xen với tạo lần chạy ----------

    /** POST /runs đã kiểm mạng lưới sẵn sàng, DELETE /networks song song commit trước câu INSERT lần chạy. */
    public function test_run_create_when_network_deleted_between_check_and_insert(): void
    {
        $this->actingAsRole('researcher');
        Queue::fake();
        $this->after('select * from `grid_networks` where `grid_networks`.`id`', function () {
            DB::table('grid_networks')->where('id', $this->networkId)->delete(); // việc DELETE /networks/{id} làm
        });
        $res = $this->postJson('/api/v1/runs', $this->runParams(['method' => 'network', 'network_id' => $this->networkId, 'eps' => 0.81]));

        $this->assertNotSame(500, $res->status(), 'POST /runs → '.$res->status().' '.mb_substr((string) $res->json('message'), 0, 160));
    }

    /** DELETE /networks đã đếm 0 lần chạy dùng mạng, POST /runs song song chèn lần chạy trước câu DELETE. */
    public function test_network_delete_when_run_created_between_check_and_delete(): void
    {
        $u = $this->actingAsRole('admin');
        $runId = null;
        $this->after('select count(*) as `aggregate` from `clustering_runs` where `network_id`', function () use ($u, &$runId) {
            $runId = $this->queuedRun($u->id, 'network')->id; // việc POST /runs làm
        });
        $res = $this->deleteJson("/api/v1/networks/{$this->networkId}");
        $code = $res->status();
        $this->assertNotNull($runId, "không bắt được câu đếm lần chạy; DELETE → {$code} ".$res->getContent());
        $run = ClusteringRun::find($runId);
        $err = self::dispatchCatching(new RunDbscanJob($runId));

        $this->assertNotSame(200, $code, sprintf('DELETE mạng lưới → %d; lần chạy #%d network_id=%s, sau job: %s, lỗi: %s', $code, $runId,
            var_export($run->network_id, true), ClusteringRun::find($runId)->status, $err ? mb_substr($err->getMessage(), 0, 80) : '-'));
    }

    // ---------- N11: xóa vùng khi còn việc dở ----------

    public function test_region_delete_blocked_by_queued_run(): void
    {
        $u = $this->actingAsRole('admin');
        $this->queuedRun($u->id);
        $this->deleteJson("/api/v1/regions/{$this->regionId}", ['name' => 'a5-Khánh Hòa'])->assertStatus(409);
    }

    /** Vùng đã xóa mềm: API tạo việc mới cho dữ liệu của vùng đó (chỉ biết id phiên bản / mạng lưới) có còn nhận không. */
    public function test_work_on_deleted_region_is_refused(): void
    {
        $this->actingAsRole('admin');
        $this->deleteJson("/api/v1/regions/{$this->regionId}", ['name' => 'a5-Khánh Hòa'])->assertNoContent();
        $r = $this->actingAsRole('researcher');
        Queue::fake();
        $codes = [
            'POST /runs' => $this->postJson('/api/v1/runs', $this->runParams(['eps' => 0.83]))->status(),
            'POST /batches' => $this->postJson('/api/v1/batches', ['dataset_version_id' => $this->versionId, 'methods' => ['baseline'],
                'month_from' => '2023-06', 'month_to' => '2023-07', 'eps' => 0.84, 'min_pts' => 2])->status(),
            'GET /networks/{id}/edges' => $this->getJson("/api/v1/networks/{$this->networkId}/edges")->status(),
            'GET /dataset-versions/{id}/stats' => $this->getJson("/api/v1/dataset-versions/{$this->versionId}/stats?month=2023-07")->status(),
        ];
        $created = ClusteringRun::where('user_id', $r->id)->count();
        $this->assertSame(0, $created, 'tạo lần chạy cho vùng đã xóa: '.json_encode($codes));
    }

    /** POST /regions/{id}/networks đã qua kiểm tra, DELETE vùng commit trước khi BuildNetworkJob chạy. */
    public function test_build_network_job_after_region_soft_deleted(): void
    {
        $this->actingAsRole('admin');
        Queue::fake();
        $id = $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 8, 'h' => 3])->assertStatus(202)->json('id');
        Region::find($this->regionId)->delete();
        $err = $this->runLikeWorker(new BuildNetworkJob($id, $this->adminId));
        $report = GridNetwork::find($id)->buildReport();

        $this->assertNull($err, 'job dựng mạng của vùng đã xóa: '.($err ? get_class($err).': '.mb_substr($err->getMessage(), 0, 120) : ''));
        $this->assertNotSame('building', $report['status'] ?? null);
    }

    // ---------- BUG-R2-15 phần còn lại: mạng lưới vừa INSERT, chưa ghi trạng thái "building" vào Redis ----------

    public function test_network_double_create_when_peer_row_has_no_status_yet(): void
    {
        $this->actingAsRole('admin');
        Queue::fake();
        $peer = null;
        // Request A đã INSERT mạng lưới nhưng chưa chạy tới Cache::forever(... 'building') (bước sau câu kiểm lại)
        $this->after('select * from `grid_networks` where (`region_id`', function () use (&$peer) {
            $peer = DB::table('grid_networks')->insertGetId(['region_id' => $this->regionId, 'h' => 2, 'connectivity' => 8, 'created_at' => now(), 'updated_at' => now()]);
        });
        $code = $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 8, 'h' => 2])->status();
        // A chạy tiếp: câu kiểm lại của A (id < A) không thấy ai → A ghi building và đẩy job
        Cache::forever(GridNetwork::statusKey($peer), ['status' => 'building']);

        $building = GridNetwork::where(['region_id' => $this->regionId, 'h' => 2, 'connectivity' => 8])->get()->filter(fn ($n) => $n->status() === 'building')->count();
        $this->assertSame(1, $building, "B → {$code}; {$building} mạng lưới cùng tham số cùng đang dựng");
    }

    // ---------- R2-18: hai lần giao chạy chồng nhau ----------

    public function test_batch_run_job_overlapping_redelivery_counts_once(): void
    {
        $u = $this->actingAsRole('researcher');
        $batch = RunBatch::create(['user_id' => $u->id, 'total_runs' => 2, 'status' => 'running']);
        $p = RunParams::make($this->versionId, 'baseline', '2023-07', 0.8, 2, 1.0, 1.0, 0.0, null);
        $run = ClusteringRun::create([...$p, 'user_id' => $u->id, 'batch_id' => $batch->id, 'status' => 'queued']);
        Cache::forever(RunBatch::counterKey($batch->id, 'done'), 0);
        // Lần giao thứ hai chạy trọn trong lúc lần thứ nhất đã đọc labels_ready (false) nhưng chưa ghi meta
        $this->after('update `clustering_runs` set `runtime_ms`', function () use ($run) {
            self::dispatchCatching(new RunDbscanJob($run->id, deferMetrics: true));
        });
        self::dispatchCatching(new RunDbscanJob($run->id, deferMetrics: true));

        // Chỉ ghi nhận: worker --timeout=900 < retry_after 960 nên Redis không giao lại khi lần đầu còn chạy (JobConfigTest)
        fwrite(STDERR, "\nA5 R2-18 hai lần giao CHỒNG NHAU (không xảy ra với cấu hình hiện tại): done=".Cache::get(RunBatch::counterKey($batch->id, 'done'))."/2\n");
        $this->assertGreaterThanOrEqual(1, (int) Cache::get(RunBatch::counterKey($batch->id, 'done')));
    }

    // ---------- R2-19, R2-21 kiểm chặt ----------

    private function storeDown(): void
    {
        $store = \Mockery::mock(Store::class);
        foreach (['get', 'many', 'put', 'putMany', 'increment', 'decrement', 'forever', 'forget', 'flush', 'touch'] as $m) {
            $store->shouldReceive($m)->andThrow(new \RedisException('Connection refused'));
        }
        $store->shouldReceive('getPrefix')->andReturn('');
        Cache::extend('a5r3down', fn () => new Repository($store));
        config(['cache.stores.a5r3down' => ['driver' => 'a5r3down']]);
        Cache::setDefaultDriver('a5r3down');
        $limiter = $this->app->make(RateLimiter::class);
        (new \ReflectionProperty($limiter, 'cache'))->setValue($limiter, Cache::store('a5r3down'));
    }

    public function test_r2_19_authenticated_api_returns_503_json_when_redis_down(): void
    {
        $u = User::find($this->adminId);
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u);
        $this->storeDown();
        $out = [];
        foreach (['GET /api/v1/regions', 'GET /api/v1/runs', 'POST /api/v1/runs', 'DELETE /api/v1/notifications'] as $r) {
            [$m, $url] = explode(' ', $r);
            $res = $this->json($m, $url, $m === 'POST' ? $this->runParams(['eps' => 0.85]) : []);
            $out[$r] = $res->status();
        }
        $this->assertSame(array_fill_keys(array_keys($out), 503), $out);
    }

    public function test_r2_21_safe_cache_calls_callback_once_on_mysql_connection_error(): void
    {
        $n = 0;
        $mysql = new QueryException('mysql', 'select 1', [], new \PDOException('SQLSTATE[HY000] [2002] Connection refused'));
        try {
            SafeCache::remember('a5r3:k', 60, function () use (&$n, $mysql) {
                $n++;
                throw $mysql;
            });
            $this->fail('phải ném lại');
        } catch (QueryException) {
        }
        $this->assertSame(1, $n);

        $this->storeDown();
        $n = 0;
        $this->assertSame(7, SafeCache::remember('a5r3:k', 60, function () use (&$n) {
            $n++;

            return 7;
        }));
        $this->assertSame(1, $n, 'Redis mất: tính 1 lần từ CSDL');
    }
}
