<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use ZipArchive;

/** F5.5 xuất báo cáo CSV, Excel, PDF của một lô (job thật, hàng đợi sync trong test). */
class ReportTest extends TestCase
{
    use RefreshDatabase;

    private int $regionId;

    private User $researcher;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->actingAsRole('admin');
        $this->regionId = $this->khanhHoa()->id;
        $upload = $this->post("/api/v1/regions/{$this->regionId}/dataset-versions/preview",
            ['file' => UploadedFile::fake()->createWithContent('kh.csv', $this->smallCsv())], ['Accept' => 'application/json'])->json('upload_id');
        $version = $this->postJson("/api/v1/regions/{$this->regionId}/dataset-versions", ['upload_id' => $upload])->assertStatus(202)->json('id');
        $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 4, 'h' => 1])->assertStatus(202);
        $this->researcher = $this->actingAsRole('researcher');
        $this->postJson('/api/v1/batches', ['dataset_version_id' => $version, 'methods' => ['baseline', 'spatial', 'network'],
            'month_from' => '2023-06', 'month_to' => '2023-07', 'eps' => 0.8, 'min_pts' => 2, 'w_x' => 0.5])->assertStatus(202);
    }

    private function make(string $format, array $sections = ['config', 'metrics', 'charts', 'map']): array
    {
        $id = $this->postJson('/api/v1/reports', ['region_id' => $this->regionId, 'name' => 'Báo cáo thử', 'format' => $format, 'sections' => $sections])
            ->assertStatus(202)->json('id');
        $this->getJson('/api/v1/reports')->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.status', 'done');
        $f = $this->getJson("/api/v1/reports/{$id}/download")->assertOk()->assertJsonPath('encoding', 'base64')->json();

        return [$id, $f, base64_decode($f['content'])];
    }

    public function test_pdf_report(): void
    {
        [, $f, $bytes] = $this->make('pdf');

        $this->assertSame('Báo cáo thử.pdf', $f['filename']);
        $this->assertSame('application/pdf', $f['mime']);
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertGreaterThan(5000, strlen($bytes));
    }

    public function test_xlsx_report_has_one_sheet_per_section(): void
    {
        [, $f, $bytes] = $this->make('xlsx', ['metrics', 'map']);

        $file = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($file, $bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($file) === true);
        $wb = $zip->getFromName('xl/workbook.xml');
        // openspout ghi chuỗi ngay trong từng sheet (inline string), không dùng sharedStrings.xml
        $strings = ($zip->getFromName('xl/sharedStrings.xml') ?: '').($zip->getFromName('xl/worksheets/sheet1.xml') ?: '');
        $zip->close();
        @unlink($file);
        $this->assertStringContainsString('name="Chỉ số"', $wb);
        $this->assertStringContainsString('name="Nhãn cụm"', $wb);
        $this->assertStringNotContainsString('name="Cấu hình"', $wb);
        $this->assertStringContainsString('DBSCAN cải tiến', $strings);
        $this->assertStringEndsWith('.xlsx', $f['filename']);
    }

    public function test_csv_report_sections(): void
    {
        [, , $bytes] = $this->make('csv', ['config', 'metrics', 'charts']);

        $this->assertStringStartsWith("\xEF\xBB\xBF", $bytes);
        $this->assertStringContainsString('# Cấu hình', $bytes);
        $this->assertStringContainsString('# Bảng chỉ số trung bình', $bytes);
        $this->assertStringContainsString('# Chỉ số theo tháng', $bytes);
        $this->assertStringNotContainsString('# Nhãn cụm', $bytes);
        $this->assertStringContainsString('2023-07,"DBSCAN nền"', str_replace('2023-07,DBSCAN nền', '2023-07,"DBSCAN nền"', $bytes));
    }

    public function test_validation_ownership_and_roles(): void
    {
        $this->postJson('/api/v1/reports', ['region_id' => $this->regionId, 'format' => 'pdf', 'sections' => []])->assertStatus(422)->assertJsonValidationErrors('sections');
        $this->postJson('/api/v1/reports', ['region_id' => $this->regionId, 'format' => 'docx', 'sections' => ['metrics']])->assertStatus(422)->assertJsonValidationErrors('format');
        $empty = \App\Models\Region::create(['name' => 'Vùng trống', 'lat_min' => 1, 'lat_max' => 2, 'lon_min' => 1, 'lon_max' => 2]);
        $this->postJson('/api/v1/reports', ['region_id' => $empty->id, 'format' => 'pdf', 'sections' => ['metrics']])->assertStatus(422)->assertJsonValidationErrors('batch_id');
        [$id] = $this->make('csv', ['metrics']);

        $this->actingAsRole('researcher');
        $this->getJson("/api/v1/reports/{$id}/download")->assertStatus(404);
        $this->getJson('/api/v1/reports')->assertJsonPath('total', 0);
        $this->actingAsRole('admin');
        $this->getJson('/api/v1/reports')->assertStatus(403);
        Sanctum::actingAs($this->researcher);
        $this->assertDatabaseHas('audit_logs', ['action' => 'report.create', 'target_id' => $id]);
    }
}
