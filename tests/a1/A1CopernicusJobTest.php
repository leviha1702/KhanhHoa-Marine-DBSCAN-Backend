<?php

namespace Tests\a1;

use App\Jobs\DownloadCopernicusJob;
use App\Services\Import\CopernicusDownloader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * A1 · Tầng 2 (integration) · F2.2 tải trực tiếp Copernicus: nhánh lỗi của DownloadCopernicusJob, cách ly theo vùng,
 * danh sách 10 lần gần nhất, hợp đồng JSON với frontend (types.ts CopernicusDownload, CopernicusDownloads, ImportPreview.source).
 * Lần tải Copernicus luôn giả lập; to_csv.py chạy thật trừ khi test ghi rõ giả lập.
 */
class A1CopernicusJobTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        config(['khdb.copernicus.username' => 'a1-user', 'khdb.copernicus.password' => 'a1-pass']);
    }

    /** Giả lập download_copernicus.py: chép $fixture (hoặc ghi $bytes) vào --out rồi in JSON thành công. */
    private function fakeDownloadWrites(?string $fixture, string $bytes = ''): void
    {
        Process::fake(['*download_copernicus.py*' => function (PendingProcess $p) use ($fixture, $bytes) {
            $out = $p->command[array_search('--out', $p->command, true) + 1];
            $fixture ? copy(base_path("tests/fixtures/netcdf/{$fixture}"), $out) : file_put_contents($out, $bytes);

            return Process::result(json_encode(['file' => $out, 'bytes' => filesize($out), 'dataset' => 'cmems_mod_glo_phy_my_0.083deg_P1M-m']));
        }]);
    }

    private function start(int $regionId, string $from = '2020-01', string $to = '2020-03')
    {
        return $this->postJson("/api/v1/regions/{$regionId}/downloads", ['month_from' => $from, 'month_to' => $to]);
    }

    public function test_job_when_downloaded_file_is_not_netcdf_marks_failed_with_convert_code(): void
    {
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        $this->fakeDownloadWrites(null, "a1-not-a-netcdf-file\n");

        $id = $this->start($r->id)->assertStatus(202)->json('id');

        $this->getJson("/api/v1/regions/{$r->id}/downloads/{$id}")->assertOk()
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('error_code', 'convert')
            ->assertJsonPath('preview', null);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'dataset.download']);
        $this->assertSame([], Storage::disk('s3')->allFiles("raw/{$r->id}"));
    }

    public function test_job_when_converted_csv_has_no_rows_marks_failed_with_convert_code(): void
    {
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        $this->fakeDownloadWrites('small.nc');
        // to_csv.py báo thành công nhưng không ghi dòng nào: bước kiểm tra CSV (F2.3) phải chặn, không sinh bản xem trước.
        Process::fake(['*to_csv.py*' => Process::result(json_encode(['rows' => 0, 'months' => 0, 'cells' => 0, 'dropped' => 0, 'outside' => 0, 'step' => 1, 'depth' => null]))]);

        $id = $this->start($r->id)->assertStatus(202)->json('id');

        $this->getJson("/api/v1/regions/{$r->id}/downloads/{$id}")->assertOk()
            ->assertJsonPath('status', 'failed')
            ->assertJsonPath('error_code', 'convert')
            ->assertJsonPath('error', 'Tệp rỗng hoặc không đọc được.');
    }

    public function test_job_when_unexpected_exception_in_handle_failed_hook_marks_failed_unknown_with_truncated_message(): void
    {
        $r = $this->khanhHoa();
        $user = $this->makeUser('admin');
        $state = CopernicusDownloader::create($r, '2020-01', '2020-03', $user->id);
        Process::fake(['*download_copernicus.py*' => fn () => throw new RuntimeException('a1-boom '.str_repeat('x', 400))]);

        try {
            Queue::connection('sync')->push(new DownloadCopernicusJob($state['id'], $r->id, '2020-01', '2020-03', $user->id));
            $this->fail('Job phải ném lại ngoại lệ trên hàng đợi sync.');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('a1-boom', $e->getMessage());
        }

        $s = CopernicusDownloader::get($state['id']);
        $this->assertSame('failed', $s['status']);
        $this->assertSame('unknown', $s['error_code']);
        $this->assertStringStartsWith('Lỗi khi tải hoặc chuyển dữ liệu: a1-boom', $s['error']);
        $this->assertSame(200, mb_strlen($s['error']) - mb_strlen('Lỗi khi tải hoặc chuyển dữ liệu: '));
        $this->assertNull(CopernicusDownloader::activeFor($r), 'lần tải lỗi không được giữ vùng ở trạng thái đang tải');
    }

    public function test_show_download_of_another_region_returns404(): void
    {
        $this->actingAsRole('admin');
        $a = $this->khanhHoa();
        $b = $this->khanhHoa();
        Queue::fake();
        $id = $this->start($a->id)->assertStatus(202)->json('id');

        $this->getJson("/api/v1/regions/{$b->id}/downloads/{$id}")->assertNotFound();
        $this->getJson("/api/v1/regions/{$b->id}/downloads")->assertOk()->assertJsonCount(0, 'items');
    }

    public function test_index_keeps_ten_newest_per_region_newest_first(): void
    {
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        $user = $this->makeUser('admin');
        $ids = [];
        for ($i = 1; $i <= 12; $i++) {
            $ids[] = CopernicusDownloader::create($r, sprintf('2019-%02d', $i), sprintf('2019-%02d', $i), $user->id)['id'];
        }

        $items = $this->getJson("/api/v1/regions/{$r->id}/downloads")->assertOk()->json('items');

        $this->assertCount(10, $items);
        $this->assertSame($ids[11], $items[0]['id']);
        $this->assertSame($ids[2], $items[9]['id']);
    }

    public function test_contract_queued_response_keys_match_frontend_copernicus_download(): void
    {
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        Queue::fake();

        $json = $this->start($r->id)->assertStatus(202)->json();

        $expected = ['id', 'region_id', 'month_from', 'month_to', 'dataset', 'status', 'created_at', 'started_at', 'finished_at', 'error', 'error_code', 'preview'];
        $this->assertEqualsCanonicalizing($expected, array_keys($json));
        $this->assertIsString($json['id']);
        $this->assertIsInt($json['region_id']);
    }

    public function test_contract_index_keys_match_frontend_copernicus_downloads(): void
    {
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();

        $json = $this->getJson("/api/v1/regions/{$r->id}/downloads")->assertOk()->json();

        $this->assertEqualsCanonicalizing(['configured', 'dataset', 'first_month', 'max_months', 'items'], array_keys($json));
        $this->assertSame(true, $json['configured']);
        $this->assertSame('1993-01', $json['first_month']);
        $this->assertSame(120, $json['max_months']);
    }

    public function test_contract_done_download_has_bytes_and_preview_source_fields_used_by_frontend(): void
    {
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        $this->fakeDownloadWrites('small.nc');

        $id = $this->start($r->id)->assertStatus(202)->json('id');
        $s = $this->getJson("/api/v1/regions/{$r->id}/downloads/{$id}")->assertOk()->json();

        $this->assertSame('done', $s['status']);
        $this->assertSame(filesize(base_path('tests/fixtures/netcdf/small.nc')), $s['bytes']);
        $this->assertNotNull($s['finished_at']);
        foreach (['upload_id', 'file_name', 'size', 'header', 'rows', 'errors', 'period_from', 'period_to', 'existing_version', 'valid_rows', 'source'] as $k) {
            $this->assertArrayHasKey($k, $s['preview'], "preview.{$k}");
        }
        foreach (['format', 'file_name', 'rows', 'months', 'cells', 'dropped', 'outside', 'step', 'depth', 'origin', 'dataset', 'bytes'] as $k) {
            $this->assertArrayHasKey($k, $s['preview']['source'], "preview.source.{$k}");
        }
    }

    public function test_done_download_after_upload_session_expired_import_is_rejected_with422(): void
    {
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        $this->fakeDownloadWrites('small.nc');
        $id = $this->start($r->id)->assertStatus(202)->json('id');
        $upload = $this->getJson("/api/v1/regions/{$r->id}/downloads/{$id}")->json('preview.upload_id');

        // Phiên xem trước sống 1 ngày, trạng thái lần tải sống 7 ngày: mô phỏng ngày thứ 2.
        $this->travel(25)->hours();

        $this->getJson("/api/v1/regions/{$r->id}/downloads/{$id}")->assertOk()->assertJsonPath('status', 'done');
        $this->postJson("/api/v1/regions/{$r->id}/dataset-versions", ['upload_id' => $upload])
            ->assertStatus(422)->assertJsonValidationErrors('upload_id');
    }
}
