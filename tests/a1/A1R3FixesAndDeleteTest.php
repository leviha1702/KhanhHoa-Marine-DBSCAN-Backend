<?php

namespace Tests\a1;

use App\Jobs\BuildNetworkJob;
use App\Jobs\DownloadCopernicusJob;
use App\Jobs\ImportDatasetJob;
use App\Jobs\RunDbscanJob;
use App\Models\ClusteringRun;
use App\Models\DatasetVersion;
use App\Models\GridNetwork;
use App\Models\Region;
use App\Models\RunBatch;
use App\Services\Import\CopernicusDownloader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A1 · Kiểm thử 7 tầng vòng 3 · Tầng 2 (HTTP + CSDL + hàng đợi + Redis giả bằng kho array).
 * - BUG-R2-15: ghi rồi kiểm lại ở RunController/BatchController/NetworkController. Đua được giả lập bằng sự kiện "creating":
 *   ngay trước khi bản ghi của request được chèn, một bản ghi "song sinh" (như của request chạy song song) được chèn trước, id nhỏ hơn.
 * - BUG-R2-14: khóa tải Copernicus đang bị giữ → 409 (không 500).
 * - BUG-R2-17 / R2-18: job nhập, job phân cụm bị giao lại (chạy 2 lần) không làm mất auto_network_id, không đếm tiến độ lô 2 lần.
 * - N11 / N12: ràng buộc khi vùng đã xóa mềm, xóa lô đã hủy còn lần chạy đang chạy.
 * Đĩa s3 trỏ thư mục tạm riêng (không dùng Storage::fake chung storage/framework/testing/disks/s3 với agent khác chạy song song).
 */
class A1R3FixesAndDeleteTest extends TestCase
{
    use RefreshDatabase;

    private int $regionId;

    private int $versionId;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = sys_get_temp_dir().'/a1r3-'.bin2hex(random_bytes(6));
        config(['filesystems.disks.s3' => ['driver' => 'local', 'root' => $this->disk, 'throw' => true]]);
        Storage::forgetDisk('s3');
        $this->actingAsRole('admin');
        $this->regionId = $this->khanhHoa()->id;
        $upload = $this->post("/api/v1/regions/{$this->regionId}/dataset-versions/preview",
            ['file' => UploadedFile::fake()->createWithContent('kh.csv', $this->smallCsv())], ['Accept' => 'application/json'])->json('upload_id');
        $this->versionId = $this->postJson("/api/v1/regions/{$this->regionId}/dataset-versions", ['upload_id' => $upload])->assertStatus(202)->json('id');
    }

    protected function tearDown(): void
    {
        if (is_dir($this->disk)) {
            exec('rm -rf '.escapeshellarg($this->disk));
        }
        parent::tearDown();
    }

    private function runBody(array $over = []): array
    {
        return [...['dataset_version_id' => $this->versionId, 'method' => 'baseline', 'month' => '2023-07', 'eps' => 0.8, 'min_pts' => 2, 'w_t' => 1, 'w_s' => 1, 'w_x' => 0], ...$over];
    }

    private function batchBody(array $over = []): array
    {
        return [...['dataset_version_id' => $this->versionId, 'methods' => ['baseline'], 'month_from' => '2023-06', 'month_to' => '2023-07',
            'eps' => 0.8, 'min_pts' => 2, 'w_t' => 1, 'w_s' => 1, 'w_x' => 0], ...$over];
    }

    // ---------- BUG-R2-15 ----------

    public function test_run_create_race_reuses_earlier_twin_and_dispatches_nothing(): void
    {
        $this->actingAsRole('researcher');
        Queue::fake();
        $twin = null;
        ClusteringRun::creating(function (ClusteringRun $m) use (&$twin) {
            if ($twin === null) {
                $twin = DB::table('clustering_runs')->insertGetId([...$m->getAttributes(), 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $res = $this->postJson('/api/v1/runs', $this->runBody())->assertOk();

        $this->assertTrue($res->json('reused'));
        $this->assertSame($twin, $res->json('id'));
        $this->assertSame(1, ClusteringRun::where(['dataset_version_id' => $this->versionId, 'month' => '2023-07', 'method' => 'baseline'])->count());
        Queue::assertNotPushed(RunDbscanJob::class);
    }

    public function test_batch_create_race_later_batch_backs_off_with_409_and_leaves_nothing(): void
    {
        $me = $this->actingAsRole('researcher');
        Bus::fake();
        $twin = null;
        RunBatch::creating(function (RunBatch $b) use (&$twin) {
            if ($twin === null) {
                $twin = DB::table('run_batches')->insertGetId([...$b->getAttributes(), 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $this->postJson('/api/v1/batches', $this->batchBody())->assertStatus(409)
            ->assertJsonPath('message', 'Bạn đang có một lô chạy. Chờ lô xong hoặc hủy lô trước khi tạo lô mới.');

        $this->assertSame([$twin], RunBatch::where('user_id', $me->id)->pluck('id')->all());
        $this->assertSame(0, ClusteringRun::count());
        Bus::assertNothingBatched();
        Bus::assertNotDispatched(RunDbscanJob::class);
    }

    public function test_network_create_race_returns_earlier_building_network(): void
    {
        Queue::fake();
        $before = GridNetwork::count();
        $twin = null;
        GridNetwork::creating(function (GridNetwork $n) use (&$twin) {
            if ($twin === null) {
                $twin = DB::table('grid_networks')->insertGetId([...$n->getAttributes(), 'created_at' => now(), 'updated_at' => now()]);
                Cache::forever(GridNetwork::statusKey($twin), ['status' => 'building', 'queued_at' => now()->toIso8601String()]);
            }
        });

        $res = $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 8, 'h' => 3])->assertOk();

        $this->assertSame($twin, $res->json('id'));
        $this->assertSame($before + 1, GridNetwork::count());
        Queue::assertNotPushed(BuildNetworkJob::class);
    }

    // ---------- BUG-R2-14 ----------

    public function test_copernicus_download_lock_held_returns_409_not_500(): void
    {
        config(['khdb.copernicus.username' => 'u', 'khdb.copernicus.password' => 'p']);
        Queue::fake();
        $region = Region::findOrFail($this->regionId);
        $lock = Cache::lock("copernicus:download:lock:{$region->id}", 30);
        $this->assertTrue($lock->get());

        $t = microtime(true);
        $this->postJson("/api/v1/regions/{$region->id}/downloads", ['month_from' => '2020-01', 'month_to' => '2020-02'])
            ->assertStatus(409)->assertJsonPath('message', 'Vùng này đang có một lần tải chưa xong.');

        $this->assertGreaterThanOrEqual(4.5, microtime(true) - $t, 'phải chờ khóa (block 5 s) rồi mới báo 409');
        $this->assertNull(CopernicusDownloader::activeFor($region));
        Queue::assertNotPushed(DownloadCopernicusJob::class);
        $lock->release();
    }

    // ---------- BUG-R2-17, R2-18 ----------

    public function test_import_job_redelivered_keeps_auto_network_id(): void
    {
        $auto = Cache::get(DatasetVersion::importKey($this->versionId))['auto_network_id'] ?? null;
        $this->assertNotNull($auto, 'lần nhập đầu phải tự dựng mạng lưới (N9)');
        $networks = GridNetwork::count();

        dispatch_sync(new ImportDatasetJob($this->versionId, 'skip', $this->makeUser('admin')->id));

        $meta = Cache::get(DatasetVersion::importKey($this->versionId));
        $this->assertSame('ready', $meta['status']);
        $this->assertSame($auto, $meta['auto_network_id']);
        $this->assertSame($networks, GridNetwork::count(), 'giao lại không dựng thêm mạng lưới');
    }

    public function test_run_job_redelivered_counts_batch_progress_once(): void
    {
        $u = $this->makeUser();
        $batch = RunBatch::create(['user_id' => $u->id, 'total_runs' => 1, 'status' => 'running']);
        $run = ClusteringRun::create([...$this->runBody(), 'user_id' => $u->id, 'status' => 'queued', 'batch_id' => $batch->id]);

        app()->call([new RunDbscanJob($run->id, true), 'handle']);
        app()->call([new RunDbscanJob($run->id, true), 'handle']);

        $this->assertSame(1, (int) Cache::get(RunBatch::counterKey($batch->id, 'done')));
        $this->assertTrue($run->fresh()->meta()['labels_ready']);
    }

    // ---------- N11: vùng đã xóa mềm ----------

    private function softDeleteRegion(): void
    {
        $name = Region::findOrFail($this->regionId)->name;
        $this->deleteJson("/api/v1/regions/{$this->regionId}", ['name' => $name])->assertNoContent();
    }

    public function test_workspace_and_public_routes_404_for_soft_deleted_region(): void
    {
        $this->softDeleteRegion();
        foreach (['grid', 'months', 'values?month=2023-07'] as $p) {
            $this->getJson("/api/v1/regions/{$this->regionId}/{$p}")->assertNotFound();
            $this->getJson("/api/v1/public/regions/{$this->regionId}/{$p}")->assertNotFound();
        }
        $this->getJson("/api/v1/public/regions/{$this->regionId}/comparison")->assertNotFound();
    }

    /** Nghiệp vụ N11: vùng đã xóa bị ẩn khỏi lần chạy; tạo lần chạy mới trên dữ liệu của vùng đó phải bị chặn. */
    public function test_new_run_on_soft_deleted_region_is_rejected(): void
    {
        $this->softDeleteRegion();
        $this->actingAsRole('researcher');
        Queue::fake();

        $status = $this->postJson('/api/v1/runs', $this->runBody())->status();

        $this->assertContains($status, [404, 409, 422], "tạo lần chạy trên vùng đã xóa trả {$status}");
        Queue::assertNotPushed(RunDbscanJob::class);
    }

    /** Lô trên vùng đã xóa: lô bị ẩn khỏi danh sách (N11) nhưng vẫn chặn tạo lô mới (409) cho tới khi chạy xong. */
    public function test_new_batch_on_soft_deleted_region_is_rejected(): void
    {
        $this->softDeleteRegion();
        $me = $this->actingAsRole('researcher');
        Bus::fake();

        $status = $this->postJson('/api/v1/batches', $this->batchBody())->status();

        $this->assertContains($status, [404, 409, 422], "tạo lô trên vùng đã xóa trả {$status}");
        $this->assertSame(0, RunBatch::where('user_id', $me->id)->count());
    }

    // ---------- N12 ----------

    /** RunController::destroy từ chối lần chạy queued/running; xóa lô đã hủy không được lách luật đó. */
    public function test_cancelled_batch_with_running_run_cannot_be_deleted(): void
    {
        $me = $this->actingAsRole('researcher');
        $batch = RunBatch::create(['user_id' => $me->id, 'total_runs' => 2, 'status' => 'cancelled']);
        $running = ClusteringRun::create([...$this->runBody(), 'user_id' => $me->id, 'status' => 'running', 'batch_id' => $batch->id]);

        $this->deleteJson("/api/v1/runs/{$running->id}")->assertStatus(409);
        $status = $this->deleteJson("/api/v1/batches/{$batch->id}")->status();

        $this->assertSame(409, $status, 'lô đã hủy còn lần chạy đang chạy vẫn xóa được');
        $this->assertDatabaseHas('clustering_runs', ['id' => $running->id]);
    }

    public function test_delete_permissions_and_ownership(): void
    {
        $owner = $this->actingAsRole('researcher');
        $batch = RunBatch::create(['user_id' => $owner->id, 'total_runs' => 0, 'status' => 'done']);
        $net = GridNetwork::where('region_id', $this->regionId)->firstOrFail();

        $this->deleteJson("/api/v1/networks/{$net->id}")->assertForbidden(); // networks.write chỉ quản trị viên
        $this->deleteJson('/api/v1/feedbacks/1')->assertForbidden();

        Sanctum::actingAs($this->makeUser('viewer'));
        $this->deleteJson("/api/v1/batches/{$batch->id}")->assertForbidden();

        Sanctum::actingAs($this->makeUser('admin'));
        $this->deleteJson("/api/v1/batches/{$batch->id}")->assertForbidden(); // chỉ chủ lô
        $this->assertDatabaseHas('run_batches', ['id' => $batch->id]);
    }
}
