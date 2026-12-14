<?php

namespace Tests\Feature;

use App\Models\Cell;
use App\Models\DatasetVersion;
use App\Models\Observation;
use App\Models\Region;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * F2.2 (phần đọc tệp): nhập NetCDF GLORYS12V1 qua python/to_csv.py rồi đi đúng đường F2.3.
 * Tệp mẫu sinh bởi python/make_netcdf_fixtures.py: lưới 4 × 3, 3 tháng, ô (0,0) đất liền, ô (1,2) thiếu uo/vo tháng 2.
 */
class NetcdfImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->actingAsRole('admin');
    }

    private function upload(Region $r, string $fixture, ?string $name = null)
    {
        $path = base_path("tests/fixtures/netcdf/{$fixture}");
        $file = new UploadedFile($path, $name ?? $fixture, 'application/octet-stream', null, true);

        return $this->post("/api/v1/regions/{$r->id}/dataset-versions/preview", ['file' => $file], ['Accept' => 'application/json']);
    }

    public function test_netcdf4_preview_decodes_packed_values_and_keeps_source_file(): void
    {
        $r = $this->khanhHoa();
        $p = $this->upload($r, 'small.nc', 'cmems_khanh_hoa.nc')->assertOk()
            ->assertJsonPath('source.format', 'netcdf')->assertJsonPath('source.file_name', 'cmems_khanh_hoa.nc')
            ->assertJsonPath('source.rows', 33)->assertJsonPath('source.cells', 11)->assertJsonPath('source.dropped', 3)
            ->assertJsonPath('total_rows', 33)->assertJsonPath('valid_rows', 33)
            ->assertJsonPath('period_from', '2020-01')->assertJsonPath('period_to', '2020-03');
        $first = $p->json('rows.0');
        $this->assertSame(['2020-01', 0, 1], [$first['time'], (int) $first['row'], (int) $first['col']]);
        $this->assertEqualsWithDelta(25.95, (float) $first['thetao'], 0.001, 'int16 × scale_factor + add_offset');
        $this->assertEqualsWithDelta(33.52, (float) $first['so'], 0.001);
        $id = $p->json('upload_id');
        Storage::disk('s3')->assertExists("raw/{$r->id}/{$id}.csv");
        Storage::disk('s3')->assertExists("raw/{$r->id}/{$id}.nc");
    }

    public function test_netcdf3_classic_gives_same_csv_as_netcdf4(): void
    {
        $r = $this->khanhHoa();
        $a = $this->upload($r, 'small.nc')->assertOk()->json('upload_id');
        $b = $this->upload($r, 'small-nc3.nc')->assertOk()->json('upload_id');
        $this->assertSame($a, $b, 'cùng dữ liệu → cùng CSV → cùng sha256');
    }

    public function test_import_end_to_end_then_delete_removes_both_files(): void
    {
        $r = $this->khanhHoa();
        $id = $this->upload($r, 'small.nc')->assertOk()->json('upload_id');
        $vid = $this->postJson("/api/v1/regions/{$r->id}/dataset-versions", ['upload_id' => $id])->assertStatus(202)->json('id');
        $v = DatasetVersion::findOrFail($vid);
        $this->assertSame(11, Cell::where('region_id', $r->id)->count());
        $this->assertSame(33, Observation::where('dataset_version_id', $vid)->count());
        $cellId = Cell::where(['region_id' => $r->id, 'row' => 1, 'col' => 2])->value('id');
        $gap = Observation::where(['dataset_version_id' => $vid, 'time' => '2020-02', 'cell_id' => $cellId])->firstOrFail();
        $this->assertNull($gap->uo);
        $this->assertNotNull($gap->thetao);

        $csvId = $this->post("/api/v1/regions/{$r->id}/dataset-versions/preview", ['file' => UploadedFile::fake()->createWithContent('kh.csv', $this->smallCsv())], ['Accept' => 'application/json'])->json('upload_id');
        $other = $this->postJson("/api/v1/regions/{$r->id}/dataset-versions", ['upload_id' => $csvId])->assertStatus(202)->json('id');
        $this->patchJson("/api/v1/dataset-versions/{$other}", ['is_active' => true])->assertOk();
        $this->deleteJson("/api/v1/dataset-versions/{$v->id}")->assertOk();
        Storage::disk('s3')->assertMissing("raw/{$r->id}/{$id}.csv");
        Storage::disk('s3')->assertMissing("raw/{$r->id}/{$id}.nc");
    }

    public function test_rows_and_cols_follow_existing_cells_of_the_region(): void
    {
        // Vùng đã có ô (row 6, col 14) tại (11.0, 110.0) như vùng thử 37 → tệp mới phải neo theo ô này.
        $r = Region::create(['name' => 'Vùng neo', 'lat_min' => 10.4, 'lat_max' => 11.2, 'lon_min' => 108.7, 'lon_max' => 110.1]);
        Cell::create(['region_id' => $r->id, 'row' => 6, 'col' => 14, 'latitude' => 11.0, 'longitude' => 110.0]);
        $rows = $this->upload($r, 'small.nc')->assertOk()->json('rows');
        $this->assertNotEmpty($rows);
        foreach ($rows as $x) {
            $this->assertSame(6 + (int) round(((float) $x['latitude'] - 11.0) * 12), (int) $x['row']);
            $this->assertSame(14 + (int) round(((float) $x['longitude'] - 110.0) * 12), (int) $x['col']);
        }
        $this->assertSame([0, 1], [(int) $rows[0]['row'], (int) $rows[0]['col']], '(10.5, 108.9167) = ô neo lùi 6 hàng, 13 cột');
    }

    public function test_invalid_netcdf_and_missing_variable_are_rejected(): void
    {
        $r = $this->khanhHoa();
        $this->post("/api/v1/regions/{$r->id}/dataset-versions/preview", ['file' => UploadedFile::fake()->createWithContent('gia.nc', 'không phải netcdf')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('message', 'Tệp .nc không đúng định dạng NetCDF.');
        $this->upload($r, 'missing-vo.nc')->assertStatus(422)
            ->assertJsonPath('message', 'Tệp thiếu biến: vo. Cần thetao, so, uo, vo theo time, latitude, longitude.');
        $this->post("/api/v1/regions/{$r->id}/dataset-versions/preview", ['file' => UploadedFile::fake()->create('a.png', 10, 'image/png')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('errors.file.0', 'Chỉ nhận tệp CSV hoặc NetCDF (.nc).');
    }
}
