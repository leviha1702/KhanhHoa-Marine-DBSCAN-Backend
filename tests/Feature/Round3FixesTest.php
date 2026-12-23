<?php

namespace Tests\Feature;

use App\Jobs\BuildNetworkJob;
use App\Jobs\RunDbscanJob;
use App\Models\ClusteringRun;
use App\Models\GridNetwork;
use App\Models\RunBatch;
use App\Services\Dbscan\RunParams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Lỗi kiểm thử 7 tầng vòng 3 (docs/02-ky-thuat/2026-12-21-kiem-thu-7-tang-vong-3.md). */
class Round3FixesTest extends TestCase
{
    use RefreshDatabase;

    private int $regionId;

    private int $versionId;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->disk = sys_get_temp_dir().'/r3fix-'.bin2hex(random_bytes(6));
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

    /** A4-R3-01: API cần đăng nhập gọi không kèm "Accept: application/json" trả 401 JSON, không 500 (route login không tồn tại). */
    public function test_api_without_accept_header_returns_401_json(): void
    {
        $this->app['auth']->forgetGuards();
        $res = $this->get('/api/v1/runs');

        $res->assertStatus(401);
        $this->assertNotNull($res->json('message'));
    }

    /** BUG-R3-A2-1: request trùng tham số đang giữ khóa tạo lần chạy → request sau chờ rồi 409, không tạo thêm lần chạy. */
    public function test_run_create_waits_for_twin_request_holding_the_lock(): void
    {
        $this->actingAsRole('researcher');
        Queue::fake();
        $params = RunParams::make($this->versionId, 'baseline', '2023-07', 0.8, 2, 1.0, 1.0, 0.0, null, null);
        $lock = Cache::lock('run:create:'.md5(json_encode($params)), 15);
        $this->assertTrue($lock->get());

        try {
            $res = $this->postJson('/api/v1/runs', ['dataset_version_id' => $this->versionId, 'method' => 'baseline', 'month' => '2023-07', 'eps' => 0.8, 'min_pts' => 2]);
        } finally {
            $lock->release();
        }

        $res->assertStatus(409);
        $this->assertSame(0, ClusteringRun::count());
        Queue::assertNotPushed(RunDbscanJob::class);
    }

    /** BUG-R3-A2-1: hai request trùng lần lượt qua khóa → request sau dùng lại đúng lần chạy của request trước (còn tồn tại). */
    public function test_second_identical_run_request_reuses_existing_run(): void
    {
        $this->actingAsRole('researcher');
        Queue::fake();
        $body = ['dataset_version_id' => $this->versionId, 'method' => 'baseline', 'month' => '2023-07', 'eps' => 0.8, 'min_pts' => 2];
        $first = $this->postJson('/api/v1/runs', $body)->assertStatus(202)->json('id');
        $second = $this->postJson('/api/v1/runs', $body)->assertOk();

        $this->assertSame($first, $second->json('id'));
        $this->assertTrue($second->json('reused'));
        $this->getJson("/api/v1/runs/{$first}")->assertOk();
        Queue::assertPushed(RunDbscanJob::class, 1);
    }

    /** BUG-R3-A2-2: request dựng mạng lưới cùng tham số đang giữ khóa → request sau 409, không dựng thêm mạng lưới. */
    public function test_network_create_waits_for_twin_request_holding_the_lock(): void
    {
        Queue::fake();
        $before = GridNetwork::count();
        $lock = Cache::lock("network:create:{$this->regionId}:8:2", 15);
        $this->assertTrue($lock->get());

        try {
            $res = $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 8, 'h' => 2]);
        } finally {
            $lock->release();
        }

        $res->assertStatus(409);
        $this->assertSame($before, GridNetwork::count());
        Queue::assertNotPushed(BuildNetworkJob::class);
    }

    /** BUG-R2-15 (lô): request tạo lô của cùng người dùng đang giữ khóa → request sau 409, không tạo lô. */
    public function test_batch_create_waits_for_twin_request_holding_the_lock(): void
    {
        $me = $this->actingAsRole('researcher');
        Bus::fake();
        $lock = Cache::lock("batch:create:user:{$me->id}", 30);
        $this->assertTrue($lock->get());

        try {
            $res = $this->postJson('/api/v1/batches', ['dataset_version_id' => $this->versionId, 'methods' => ['baseline'],
                'month_from' => '2023-06', 'month_to' => '2023-07', 'eps' => 0.8, 'min_pts' => 2]);
        } finally {
            $lock->release();
        }

        $res->assertStatus(409);
        $this->assertSame(0, RunBatch::where('user_id', $me->id)->count());
    }
}
