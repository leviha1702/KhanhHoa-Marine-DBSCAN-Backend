<?php

namespace Tests\a5;

use App\Jobs\ImportDatasetJob;
use App\Jobs\RunDbscanJob;
use App\Models\ClusteringRun;
use App\Models\DatasetVersion;
use App\Models\GridNetwork;
use App\Models\RunBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Tầng độ tin cậy (A5): người dùng bấm gửi 2 lần liên tiếp (job chưa kịp chạy) không được sinh bản ghi/job trùng. */
class DoubleSubmitTest extends TestCase
{
    use A5Fixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeS3();
        $this->seedRegion();
    }

    public function test_create_run_twice_while_queued_creates_one_run(): void
    {
        $this->actingAsRole('researcher');
        Queue::fake();

        $a = $this->postJson('/api/v1/runs', $this->runParams())->assertStatus(202)->json('id');
        $b = $this->postJson('/api/v1/runs', $this->runParams())->json('id');

        $this->assertSame(1, ClusteringRun::where('dataset_version_id', $this->versionId)->where('month', '2023-07')->count(),
            "2 lần POST /runs cùng tham số → lần chạy #{$a} và #{$b}");
        Queue::assertPushed(RunDbscanJob::class, 1);
    }

    public function test_create_network_twice_creates_one_network(): void
    {
        Queue::fake();

        $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 8, 'h' => 2])->assertStatus(202);
        $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 8, 'h' => 2]);

        $this->assertSame(1, GridNetwork::where('region_id', $this->regionId)->where('connectivity', 8)->where('h', 2)->count());
    }

    public function test_create_batch_twice_while_running_is_rejected(): void
    {
        $this->actingAsRole('researcher');
        Bus::fake();
        $body = ['dataset_version_id' => $this->versionId, 'methods' => ['baseline'], 'month_from' => '2023-06', 'month_to' => '2023-07', 'eps' => 0.8, 'min_pts' => 2];

        $this->postJson('/api/v1/batches', $body)->assertStatus(202);
        $this->postJson('/api/v1/batches', $body)->assertStatus(409);

        $this->assertSame(1, RunBatch::count());
    }

    public function test_confirm_import_twice_while_importing_is_rejected(): void
    {
        $upload = $this->uploadCsv();
        DatasetVersion::whereKey($this->versionId)->delete();
        Queue::fake();

        $this->postJson("/api/v1/regions/{$this->regionId}/dataset-versions", ['upload_id' => $upload])->assertStatus(202);
        $this->postJson("/api/v1/regions/{$this->regionId}/dataset-versions", ['upload_id' => $upload])->assertStatus(409);

        $this->assertSame(1, DatasetVersion::where('region_id', $this->regionId)->count());
        Queue::assertPushed(ImportDatasetJob::class, 1);
    }

    public function test_publish_twice_keeps_one_published_run(): void
    {
        $this->actingAsRole('researcher');
        $id = $this->postJson('/api/v1/runs', $this->runParams())->assertStatus(202)->json('id');
        $this->actingAsRole('admin');

        $this->postJson("/api/v1/runs/{$id}/publish")->assertOk();
        $this->postJson("/api/v1/runs/{$id}/publish")->assertOk();

        $this->assertSame(1, ClusteringRun::where('is_published', true)->count());
    }
}
