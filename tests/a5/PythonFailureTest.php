<?php

namespace Tests\a5;

use App\Jobs\DownloadCopernicusJob;
use App\Jobs\FinalizeBatchJob;
use App\Jobs\RunDbscanJob;
use App\Models\ClusteringRun;
use App\Models\Notification;
use App\Models\Region;
use App\Models\RunBatch;
use App\Services\Import\CopernicusDownloader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Tầng độ tin cậy (A5): tiến trình Python (metrics.py, to_csv.py, download_copernicus.py) lỗi, thoát mã ≠ 0,
 * stdout không phải JSON, thiếu kết quả, hoặc quá timeout → trạng thái failed rõ ràng, không kẹt running, không 500 trên web.
 */
class PythonFailureTest extends TestCase
{
    use A5Fixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeS3();
        $this->seedRegion();
    }

    public static function badMetrics(): array
    {
        return [
            'thoát mã 1' => ['exit'],
            'stdout không phải JSON' => ['garbage'],
            'JSON thiếu lần chạy' => ['missing'],
            'quá timeout' => ['timeout'],
        ];
    }

    private function fakeMetrics(string $mode): void
    {
        Process::fake(['*metrics.py*' => match ($mode) {
            'exit' => Process::result('', 'Traceback: a5-boom', 1),
            'garbage' => Process::result("a5 not json\n"),
            'missing' => Process::result('[]'),
            'timeout' => fn () => throw self::timedOut(),
        }]);
    }

    #[DataProvider('badMetrics')]
    public function test_single_run_marks_failed_and_notifies_when_metrics_fails(string $mode): void
    {
        $u = $this->makeUser();
        $run = $this->queuedRun($u->id);
        $this->fakeMetrics($mode);

        $e = self::dispatchCatching(new RunDbscanJob($run->id));

        $this->assertNotNull($e, 'job phải ném lỗi để worker ghi failed_jobs');
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertNotEmpty($run->fresh()->meta()['error'] ?? null);
        $this->assertSame(1, Notification::where('user_id', $u->id)->where('type', 'run_failed')->count());
    }

    #[DataProvider('badMetrics')]
    public function test_batch_finalize_marks_batch_and_runs_failed_when_metrics_fails(string $mode): void
    {
        $u = $this->actingAsRole('researcher');
        Bus::fake();
        $id = $this->postJson('/api/v1/batches', ['dataset_version_id' => $this->versionId, 'methods' => ['baseline'],
            'month_from' => '2023-06', 'month_to' => '2023-07', 'eps' => 0.8, 'min_pts' => 2])->assertStatus(202)->json('id');
        Bus::swap(app(\Illuminate\Bus\Dispatcher::class));
        foreach (ClusteringRun::where('batch_id', $id)->get() as $r) {
            dispatch(new RunDbscanJob($r->id, deferMetrics: true));
        }
        $this->fakeMetrics($mode);

        $e = self::dispatchCatching(new FinalizeBatchJob($id));

        $this->assertNotNull($e);
        $this->assertSame('failed', RunBatch::find($id)->status);
        $this->assertSame(0, ClusteringRun::where('batch_id', $id)->where('status', 'running')->count(), 'không còn lần chạy kẹt running');
        $this->assertSame(1, Notification::where('user_id', $u->id)->where('type', 'batch_done')->count());
    }

    public function test_netcdf_preview_returns_422_when_converter_exits_nonzero_with_garbage(): void
    {
        Process::fake(['*to_csv.py*' => Process::result("a5 garbage\n", 'Traceback: a5', 1)]);

        $this->post("/api/v1/regions/{$this->regionId}/dataset-versions/preview",
            ['file' => UploadedFile::fake()->createWithContent('a5.nc', file_get_contents(base_path('tests/fixtures/netcdf/small.nc')))], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', 'Không chuyển được tệp NetCDF sang CSV.');
    }

    public function test_netcdf_preview_does_not_500_when_converter_times_out(): void
    {
        Process::fake(['*to_csv.py*' => fn () => throw self::timedOut()]);

        $res = $this->post("/api/v1/regions/{$this->regionId}/dataset-versions/preview",
            ['file' => UploadedFile::fake()->createWithContent('a5.nc', file_get_contents(base_path('tests/fixtures/netcdf/small.nc')))], ['Accept' => 'application/json']);

        $this->assertNotSame(500, $res->status(), 'to_csv.py quá 120 s trong request web → '.$res->status().' '.mb_substr((string) $res->json('message'), 0, 120));
    }

    public function test_copernicus_download_timeout_marks_download_failed(): void
    {
        config(['khdb.copernicus.username' => 'a5-user', 'khdb.copernicus.password' => 'a5-pass']);
        Process::fake(['*download_copernicus.py*' => fn () => throw self::timedOut(900)]);
        $r = Region::find($this->regionId);
        $s = CopernicusDownloader::create($r, '2020-01', '2020-03', $this->adminId);

        $e = self::dispatchCatching(new DownloadCopernicusJob($s['id'], $r->id, '2020-01', '2020-03', $this->adminId));

        $this->assertNotNull($e);
        $this->assertSame('failed', CopernicusDownloader::get($s['id'])['status']);
        $this->assertNull(CopernicusDownloader::activeFor($r), 'vùng không bị khóa tải mới');
    }

    public function test_copernicus_download_with_non_json_stdout_marks_failed_with_code(): void
    {
        config(['khdb.copernicus.username' => 'a5-user', 'khdb.copernicus.password' => 'a5-pass']);
        Process::fake(['*download_copernicus.py*' => Process::result("a5 progress 10%\na5 not json", '', 0)]);
        $r = Region::find($this->regionId);
        $s = CopernicusDownloader::create($r, '2020-01', '2020-03', $this->adminId);

        dispatch(new DownloadCopernicusJob($s['id'], $r->id, '2020-01', '2020-03', $this->adminId));

        $this->assertSame('failed', CopernicusDownloader::get($s['id'])['status']);
        $this->assertSame('unknown', CopernicusDownloader::get($s['id'])['error_code']);
    }
}
