<?php

namespace Tests\a5;

use App\Jobs\DownloadCopernicusJob;
use App\Models\Region;
use App\Services\Import\CopernicusDownloader;
use App\Services\Import\NetcdfConverter;
use App\Services\Metrics\PythonMetricsClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * Vòng 2, mục (d): đường quá thời gian của Python (PythonMetricsClient, NetcdfConverter).
 * - Tiến trình được gọi với đúng timeout (120 s / 100 s), không null (không chờ vô hạn).
 * - Quá giờ thì tệp tạm được dọn, lỗi rõ ràng (422 trong request web, failed trong job).
 * - Độ trung thực của giả lập: tiến trình chậm THẬT với timeout 1 s ném đúng lớp ngoại lệ mà mã bắt.
 */
class PythonTimeoutTest extends TestCase
{
    use A5Fixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeS3();
        $this->seedRegion(withNetwork: false);
    }

    public function test_real_slow_process_raises_the_exception_class_netcdf_converter_catches(): void
    {
        $t0 = microtime(true);
        try {
            Process::timeout(1)->run(['sleep', '5']);
            $this->fail('tiến trình chậm không bị dừng');
        } catch (\Throwable $e) {
            $this->assertInstanceOf(ProcessTimedOutException::class, $e);
        }
        $this->assertLessThan(3.0, microtime(true) - $t0, 'tiến trình bị dừng gần đúng 1 s');
    }

    public function test_metrics_client_sets_timeout_and_removes_temp_file_on_timeout(): void
    {
        $seen = ['timeout' => null, 'file' => null];
        Process::fake(['*metrics.py*' => function (PendingProcess $p) use (&$seen) {
            $seen = ['timeout' => $p->timeout, 'file' => end($p->command)];
            throw self::timedOut(PythonMetricsClient::TIMEOUT_SECONDS);
        }]);

        try {
            (new PythonMetricsClient)->evaluate([[0, 0], [0, 1]], [['run_id' => 1, 'features' => [[0.0, 0.0], [1.0, 1.0]], 'labels' => [0, 0]]]);
            $this->fail('không ném lỗi khi quá giờ');
        } catch (ProcessTimedOutException) {
        }

        $this->assertSame(120, $seen['timeout']);
        $this->assertNotEmpty($seen['file']);
        $this->assertFileDoesNotExist($seen['file'], 'tệp JSON tạm của metrics.py còn lại sau khi quá giờ');
    }

    public function test_netcdf_converter_sets_timeout_and_removes_temp_csv_on_timeout(): void
    {
        $seen = ['timeout' => null, 'csv' => null];
        Process::fake(['*to_csv.py*' => function (PendingProcess $p) use (&$seen) {
            $seen = ['timeout' => $p->timeout, 'csv' => $p->command[3] ?? null];
            throw self::timedOut(NetcdfConverter::TIMEOUT_SECONDS);
        }]);

        $out = (new NetcdfConverter)->convert(base_path('tests/fixtures/netcdf/small.nc'), Region::find($this->regionId));

        $this->assertSame(100, $seen['timeout']);
        $this->assertLessThan(120, $seen['timeout'], 'nhỏ hơn fastcgi_read_timeout 120 s của Nginx');
        $this->assertStringContainsString('quá 100 giây', $out['error'] ?? '');
        $this->assertFileDoesNotExist((string) $seen['csv'], 'tệp CSV tạm còn lại sau khi quá giờ');
    }

    public function test_netcdf_preview_timeout_returns_422_with_clear_message(): void
    {
        Process::fake(['*to_csv.py*' => fn () => throw self::timedOut(NetcdfConverter::TIMEOUT_SECONDS)]);

        $this->post("/api/v1/regions/{$this->regionId}/dataset-versions/preview",
            ['file' => UploadedFile::fake()->createWithContent('a5.nc', file_get_contents(base_path('tests/fixtures/netcdf/small.nc')))], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains((string) $m, 'quá 100 giây'));
    }

    /** Tải Copernicus xong nhưng to_csv.py quá giờ trong job → lần tải failed, mã lỗi convert, vùng không bị khóa tải mới. */
    public function test_copernicus_download_then_convert_timeout_marks_failed_convert(): void
    {
        config(['khdb.copernicus.username' => 'a5-user', 'khdb.copernicus.password' => 'a5-pass']);
        Process::fake([
            '*download_copernicus.py*' => function (PendingProcess $p) {
                $out = $p->command[array_search('--out', $p->command, true) + 1];
                copy(base_path('tests/fixtures/netcdf/small.nc'), $out);

                return Process::result(json_encode(['file' => $out, 'bytes' => filesize($out), 'dataset' => 'a5-ds']));
            },
            '*to_csv.py*' => fn () => throw self::timedOut(NetcdfConverter::TIMEOUT_SECONDS),
        ]);
        $r = Region::find($this->regionId);
        $s = CopernicusDownloader::create($r, '2020-01', '2020-03', $this->adminId);

        self::dispatchCatching(new DownloadCopernicusJob($s['id'], $r->id, '2020-01', '2020-03', $this->adminId));

        $state = CopernicusDownloader::get($s['id']);
        $this->assertSame('failed', $state['status']);
        $this->assertSame('convert', $state['error_code'] ?? null);
        $this->assertNull(CopernicusDownloader::activeFor($r));
    }
}
