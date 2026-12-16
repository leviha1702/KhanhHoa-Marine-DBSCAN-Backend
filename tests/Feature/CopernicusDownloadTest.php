<?php

namespace Tests\Feature;

use App\Jobs\DownloadCopernicusJob;
use App\Models\Observation;
use App\Models\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * F2.2 tải trực tiếp: lần tải Copernicus Marine được giả lập (chép tệp mẫu small.nc), phần chuyển .nc → CSV chạy thật.
 * Lần tải thật cần tài khoản hợp lệ trong .env; kiểm bằng E2E copernicus-download hoặc copernicusmarine login --check-credentials-valid.
 */
class CopernicusDownloadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        config(['khdb.copernicus.username' => 'test-user', 'khdb.copernicus.password' => 'test-pass']);
    }

    private function fakeDownload(?array $error = null, array &$seen = []): void
    {
        Process::fake(['*download_copernicus.py*' => function (PendingProcess $p) use ($error, &$seen) {
            $cmd = $p->command;
            $seen = ['cmd' => $cmd, 'env' => $p->environment];
            if ($error) {
                return Process::result(json_encode($error), '', 2);
            }
            $out = $cmd[array_search('--out', $cmd, true) + 1];
            copy(base_path('tests/fixtures/netcdf/small.nc'), $out);

            return Process::result(json_encode(['file' => $out, 'bytes' => filesize($out), 'dataset' => 'cmems_mod_glo_phy_my_0.083deg_P1M-m']));
        }]);
    }

    private function start(Region $r, string $from = '2020-01', string $to = '2020-03')
    {
        return $this->postJson("/api/v1/regions/{$r->id}/downloads", ['month_from' => $from, 'month_to' => $to]);
    }

    public function test_download_ends_in_preview_then_imports_like_an_upload(): void
    {
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        $seen = [];
        $this->fakeDownload(null, $seen);

        $id = $this->start($r)->assertStatus(202)->json('id');
        $s = $this->getJson("/api/v1/regions/{$r->id}/downloads/{$id}")->assertOk()
            ->assertJsonPath('status', 'done')->assertJsonPath('preview.source.origin', 'copernicus')
            ->assertJsonPath('preview.valid_rows', 33)->assertJsonPath('preview.period_from', '2020-01')
            ->assertJsonMissingPath('user_id');

        $cmd = $seen['cmd'];
        $this->assertSame(['2020-01', '2020-03'], [$cmd[array_search('--from', $cmd, true) + 1], $cmd[array_search('--to', $cmd, true) + 1]]);
        $this->assertSame('108.8333', $cmd[array_search('--lon-min', $cmd, true) + 1], 'khung tải = khung vùng');
        $this->assertSame('test-pass', $seen['env']['COPERNICUSMARINE_SERVICE_PASSWORD'], 'tài khoản đi qua env, không qua tham số dòng lệnh');
        $this->assertStringNotContainsString('test-pass', implode(' ', $cmd));

        $upload = $s->json('preview.upload_id');
        Storage::disk('s3')->assertExists("raw/{$r->id}/{$upload}.nc");
        $vid = $this->postJson("/api/v1/regions/{$r->id}/dataset-versions", ['upload_id' => $upload])->assertStatus(202)->json('id');
        $this->assertSame(33, Observation::where('dataset_version_id', $vid)->count());

        $this->getJson("/api/v1/regions/{$r->id}/downloads")->assertOk()
            ->assertJsonPath('configured', true)->assertJsonPath('items.0.id', $id)->assertJsonPath('items.0.status', 'done');
        $this->assertDatabaseHas('audit_logs', ['action' => 'dataset.download', 'target_id' => $r->id]);
    }

    public function test_bad_credentials_mark_download_failed_with_reason(): void
    {
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        $this->fakeDownload(['error' => 'Tài khoản Copernicus Marine không hợp lệ hoặc chưa cấu hình.', 'code' => 'credentials']);

        $id = $this->start($r)->assertStatus(202)->json('id');
        $this->getJson("/api/v1/regions/{$r->id}/downloads/{$id}")->assertOk()
            ->assertJsonPath('status', 'failed')->assertJsonPath('error_code', 'credentials')->assertJsonPath('preview', null);
        $this->start($r)->assertStatus(202);
    }

    public function test_validation_conflict_and_missing_account(): void
    {
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        Queue::fake();
        $this->start($r, '2020-05', '2020-01')->assertStatus(422)->assertJsonValidationErrors('month_to');
        $this->start($r, '2000-01', '2015-01')->assertStatus(422)->assertJsonValidationErrors('month_to');
        $this->start($r, '1990-01', '1990-02')->assertStatus(422)->assertJsonValidationErrors('month_from');
        $this->start($r, '2020-13', '2021-01')->assertStatus(422)->assertJsonValidationErrors('month_from');
        $this->start($r, now()->format('Y-m'), now()->addMonths(2)->format('Y-m'))->assertStatus(422)->assertJsonValidationErrors('month_to');

        $this->start($r)->assertStatus(202)->assertJsonPath('status', 'queued');
        $this->start($r)->assertStatus(409);
        Queue::assertPushedOn('maintenance', DownloadCopernicusJob::class);

        config(['khdb.copernicus.password' => null]);
        $this->start($this->khanhHoa())->assertStatus(503);
        $this->getJson("/api/v1/regions/{$r->id}/downloads")->assertJsonPath('configured', false);
    }

    public function test_only_admin_and_unknown_id_is_404(): void
    {
        $r = $this->khanhHoa();
        $this->actingAsRole('researcher');
        $this->start($r)->assertForbidden();
        $this->getJson("/api/v1/regions/{$r->id}/downloads")->assertForbidden();
        $this->actingAsRole('admin');
        $this->getJson("/api/v1/regions/{$r->id}/downloads/00000000-0000-4000-8000-000000000000")->assertNotFound();
    }
}
