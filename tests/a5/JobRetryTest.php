<?php

namespace Tests\a5;

use App\Jobs\BuildNetworkJob;
use App\Jobs\ImportDatasetJob;
use App\Jobs\RunDbscanJob;
use App\Models\ClusteringRun;
use App\Models\DatasetVersion;
use App\Models\GridNetwork;
use App\Models\Notification;
use App\Models\RunBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * Vòng 2, mục (c): job giao lại cho cùng bản ghi (worker chết sau khi ghi nhưng trước khi ack, queue:retry, retry_after).
 * Bổ sung JobIdempotencyTest: không sinh dòng trùng, không thông báo trùng, trạng thái hiển thị không lệch.
 */
class JobRetryTest extends TestCase
{
    use A5Fixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeS3();
    }

    /** N9: lần nhập đầu tự dựng mạng 8 hướng; job nhập giao lại không được dựng mạng thứ hai, không nhân đôi cạnh. */
    public function test_import_job_twice_does_not_create_second_auto_network(): void
    {
        $this->seedRegion(withNetwork: false);
        $nets = GridNetwork::where('region_id', $this->regionId)->pluck('id')->all();
        $edges = DB::table('grid_edges')->count();

        dispatch(new ImportDatasetJob($this->versionId, 'skip', $this->adminId));

        $this->assertCount(1, $nets, 'lần nhập đầu tự dựng 1 mạng lưới');
        $this->assertSame($nets, GridNetwork::where('region_id', $this->regionId)->pluck('id')->all());
        $this->assertSame($edges, DB::table('grid_edges')->count());
        $this->assertSame(16, DB::table('observations')->where('dataset_version_id', $this->versionId)->count());
        $this->assertSame(0, Notification::count(), 'job nhập không gửi thông báo');
    }

    /** Trạng thái nhập (G-key) sau lần giao lại vẫn chỉ ra mạng lưới đã tự dựng (giao diện quản trị vùng hiện "tự dựng mạng lưới #N"). */
    public function test_import_job_twice_keeps_auto_network_id_in_status(): void
    {
        $this->seedRegion(withNetwork: false);
        $first = Cache::get(DatasetVersion::importKey($this->versionId))['auto_network_id'] ?? null;

        dispatch(new ImportDatasetJob($this->versionId, 'skip', $this->adminId));

        $this->assertNotNull($first);
        $this->assertSame($first, Cache::get(DatasetVersion::importKey($this->versionId))['auto_network_id'] ?? null,
            'trạng thái nhập sau lần giao lại mất auto_network_id');
    }

    public function test_build_network_job_twice_keeps_counts_and_ready_status(): void
    {
        $this->seedRegion();
        $before = GridNetwork::find($this->networkId)->only(['node_count', 'edge_count']);

        dispatch(new BuildNetworkJob($this->networkId, $this->adminId));
        dispatch(new BuildNetworkJob($this->networkId, $this->adminId));

        $this->assertSame($before, GridNetwork::find($this->networkId)->only(['node_count', 'edge_count']));
        $this->assertSame($before['edge_count'], DB::table('grid_edges')->where('network_id', $this->networkId)->count());
        $this->assertSame('ready', GridNetwork::find($this->networkId)->status());
        $this->assertSame(0, Notification::count());
    }

    /** Lần đầu Python quá giờ (failed() gửi 1 thông báo lỗi), giao lại thành công: nhãn không trùng, trạng thái done, meta không còn lỗi. */
    public function test_run_job_failed_then_retried_succeeds_without_duplicates(): void
    {
        $this->seedRegion();
        $u = $this->makeUser();
        $run = $this->queuedRun($u->id);
        $calls = 0;
        Process::fake(['*metrics.py*' => function () use (&$calls, $run) {
            if (++$calls === 1) {
                throw self::timedOut();
            }

            return Process::result(json_encode([['run_id' => $run->id, 'n_clusters' => 1, 'noise_ratio' => 0.0, 'silhouette' => null, 'davies_bouldin' => null,
                'spatial_fragments' => 1.0, 'within_cluster_sd' => 0.1, 'largest_cluster_ratio' => 1.0]]));
        }]);

        $this->assertNotNull(self::dispatchCatching(new RunDbscanJob($run->id)));
        $this->assertSame('failed', $run->fresh()->status);
        dispatch(new RunDbscanJob($run->id));

        $this->assertSame('done', $run->fresh()->status);
        $this->assertSame(8, DB::table('cluster_labels')->where('run_id', $run->id)->count());
        $this->assertArrayNotHasKey('error', $run->fresh()->meta());
        $this->assertSame(1, Notification::where('user_id', $u->id)->where('type', 'run_failed')->count());
    }

    public function test_run_job_success_twice_sends_no_notification(): void
    {
        $this->seedRegion();
        $u = $this->makeUser();
        $run = $this->queuedRun($u->id);

        dispatch(new RunDbscanJob($run->id));
        dispatch(new RunDbscanJob($run->id));

        $this->assertSame(0, Notification::where('user_id', $u->id)->count());
        $this->assertSame(1, ClusteringRun::where('user_id', $u->id)->count());
    }

    /** Lô 2 lần chạy: job của lần chạy 1 giao lại 2 lần trước khi job lần chạy 2 chạy → tiến độ phải là 1/2, không 2/2. */
    public function test_batch_run_job_delivered_twice_does_not_inflate_progress(): void
    {
        $this->seedRegion();
        $this->actingAsRole('researcher');
        Bus::fake();
        $id = $this->postJson('/api/v1/batches', ['dataset_version_id' => $this->versionId, 'methods' => ['baseline'],
            'month_from' => '2023-06', 'month_to' => '2023-07', 'eps' => 0.8, 'min_pts' => 2])->assertStatus(202)->json('id');
        Bus::swap(app(\Illuminate\Bus\Dispatcher::class));
        $first = ClusteringRun::where('batch_id', $id)->orderBy('id')->firstOrFail();

        dispatch(new RunDbscanJob($first->id, deferMetrics: true));
        dispatch(new RunDbscanJob($first->id, deferMetrics: true));

        $this->assertSame(2, RunBatch::find($id)->total_runs);
        $done = $this->getJson("/api/v1/batches/{$id}")->assertOk()->json('done_runs');
        $this->assertSame(1, $done, "1/2 lần chạy có nhãn nhưng GET /batches/{$id} báo done_runs={$done}");
    }
}
