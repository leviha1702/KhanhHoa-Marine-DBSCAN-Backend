<?php

namespace Tests\a5;

use App\Jobs\BuildNetworkJob;
use App\Jobs\DownloadCopernicusJob;
use App\Jobs\FinalizeBatchJob;
use App\Jobs\GenerateReportJob;
use App\Jobs\ImportDatasetJob;
use App\Jobs\RunDbscanJob;
use App\Models\ClusteringRun;
use App\Models\DatasetVersion;
use App\Models\Notification;
use App\Models\Region;
use App\Models\RunBatch;
use App\Services\Import\CopernicusDownloader;
use App\Services\Reports\ReportStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Tầng độ tin cậy (A5): job giao lại lần 2 (at-least-once) phải cho kết quả như 1 lần. */
class JobIdempotencyTest extends TestCase
{
    use A5Fixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeS3();
        $this->seedRegion();
    }

    public function test_import_job_twice_keeps_one_row_per_cell_month(): void
    {
        $before = DB::table('observations')->where('dataset_version_id', $this->versionId)->count();

        dispatch(new ImportDatasetJob($this->versionId, 'skip', $this->adminId));

        $this->assertSame(16, $before, '8 ô biển × 2 tháng');
        $this->assertSame(16, DB::table('observations')->where('dataset_version_id', $this->versionId)->count());
        $this->assertSame(0, Cache::get(DatasetVersion::importKey($this->versionId))['inserted_rows']);
        $this->assertSame(8, DB::table('cells')->where('region_id', $this->regionId)->count(), 'không sinh ô trùng (ô đất liền không lưu)');
    }

    public function test_build_network_job_twice_keeps_same_edges(): void
    {
        $edges = DB::table('grid_edges')->where('network_id', $this->networkId)->count();

        dispatch(new BuildNetworkJob($this->networkId, $this->adminId));

        $this->assertGreaterThan(0, $edges);
        $this->assertSame($edges, DB::table('grid_edges')->where('network_id', $this->networkId)->count());
    }

    public function test_run_job_twice_keeps_one_label_per_cell(): void
    {
        $run = $this->queuedRun($this->makeUser()->id);
        dispatch(new RunDbscanJob($run->id));
        $first = $run->fresh()->only(['n_clusters', 'silhouette', 'noise_ratio']);

        dispatch(new RunDbscanJob($run->id));

        $this->assertSame(8, DB::table('cluster_labels')->where('run_id', $run->id)->count());
        $this->assertSame('done', $run->fresh()->status);
        $this->assertSame($first, $run->fresh()->only(['n_clusters', 'silhouette', 'noise_ratio']));
    }

    public function test_finalize_batch_twice_sends_one_notification(): void
    {
        $u = $this->actingAsRole('researcher');
        $id = $this->postJson('/api/v1/batches', ['dataset_version_id' => $this->versionId, 'methods' => ['baseline'],
            'month_from' => '2023-06', 'month_to' => '2023-07', 'eps' => 0.8, 'min_pts' => 2])->assertStatus(202)->json('id');
        $this->assertSame('done', RunBatch::find($id)->status);

        dispatch(new FinalizeBatchJob($id));

        $this->assertSame(1, Notification::where('user_id', $u->id)->where('type', 'batch_done')->count(), 'FinalizeBatchJob giao lại lần 2');
    }

    public function test_report_job_twice_keeps_one_file(): void
    {
        $u = $this->actingAsRole('researcher');
        $this->postJson('/api/v1/batches', ['dataset_version_id' => $this->versionId, 'methods' => ['baseline'],
            'month_from' => '2023-06', 'month_to' => '2023-07', 'eps' => 0.8, 'min_pts' => 2])->assertStatus(202);
        $id = $this->postJson('/api/v1/reports', ['region_id' => $this->regionId, 'name' => 'a5-báo cáo', 'format' => 'csv', 'sections' => ['config', 'metrics']])
            ->assertStatus(202)->json('id');

        dispatch(new GenerateReportJob($id));

        $this->assertSame(['reports/'.$u->id.'/'.$id.'.csv'], Storage::disk('s3')->allFiles('reports/'.$u->id));
        $this->assertSame('done', ReportStore::find($id)['status']);
    }

    public function test_copernicus_download_job_twice_gives_same_upload_and_files(): void
    {
        config(['khdb.copernicus.username' => 'a5-user', 'khdb.copernicus.password' => 'a5-pass']);
        Process::fake(['*download_copernicus.py*' => function (PendingProcess $p) {
            $out = $p->command[array_search('--out', $p->command, true) + 1];
            copy(base_path('tests/fixtures/netcdf/small.nc'), $out);

            return Process::result(json_encode(['file' => $out, 'bytes' => filesize($out), 'dataset' => 'a5-ds']));
        }]);
        $r = Region::find($this->regionId);
        $s = CopernicusDownloader::create($r, '2020-01', '2020-03', $this->adminId);

        dispatch(new DownloadCopernicusJob($s['id'], $r->id, '2020-01', '2020-03', $this->adminId));
        $first = CopernicusDownloader::get($s['id'])['preview']['upload_id'] ?? null;
        $files = Storage::disk('s3')->allFiles("raw/{$r->id}");
        dispatch(new DownloadCopernicusJob($s['id'], $r->id, '2020-01', '2020-03', $this->adminId));

        $this->assertNotNull($first);
        $this->assertSame($first, CopernicusDownloader::get($s['id'])['preview']['upload_id']);
        $this->assertSame($files, Storage::disk('s3')->allFiles("raw/{$r->id}"));
    }
}
