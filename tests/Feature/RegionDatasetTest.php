<?php

namespace Tests\Feature;

use App\Models\Cell;
use App\Models\ClusteringRun;
use App\Models\DatasetVersion;
use App\Models\GridNetwork;
use App\Models\Observation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\PublishesRegion;
use Tests\TestCase;

/** F2.1 vùng, F2.3 nhập CSV, F2.4 tiền xử lý, F2.5 thống kê, F2.6 phiên bản dữ liệu. */
class RegionDatasetTest extends TestCase
{
    use PublishesRegion, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
    }

    private function upload(int $regionId, string $csv, string $name = 'kh.csv')
    {
        return $this->post("/api/v1/regions/{$regionId}/dataset-versions/preview",
            ['file' => UploadedFile::fake()->createWithContent($name, $csv)], ['Accept' => 'application/json']);
    }

    private function import(int $regionId, string $csv, string $mode = 'skip'): DatasetVersion
    {
        $id = $this->upload($regionId, $csv)->assertOk()->json('upload_id');
        $vid = $this->postJson("/api/v1/regions/{$regionId}/dataset-versions", ['upload_id' => $id, 'on_duplicate' => $mode])->assertStatus(202)->json('id');

        return DatasetVersion::findOrFail($vid);
    }

    public function test_region_validation_and_coordinate_lock_after_data(): void
    {
        $this->actingAsRole('admin');
        $this->postJson('/api/v1/regions', ['name' => 'X', 'lat_min' => 13, 'lat_max' => 12, 'lon_min' => 108, 'lon_max' => 109])
            ->assertStatus(422)->assertJsonValidationErrors('lat_max');
        $this->postJson('/api/v1/regions', ['name' => 'X', 'lat_min' => 10, 'lat_max' => 95, 'lon_min' => 108, 'lon_max' => 109])
            ->assertStatus(422)->assertJsonValidationErrors('lat_max');
        $rid = $this->postJson('/api/v1/regions', ['name' => 'Khánh Hòa', 'lat_min' => 10.5, 'lat_max' => 13.5, 'lon_min' => 108.8333, 'lon_max' => 111.5])
            ->assertCreated()->assertJsonPath('has_data', false)->json('id');
        $this->patchJson("/api/v1/regions/{$rid}", ['lat_min' => 10.4])->assertOk();
        $this->import($rid, $this->smallCsv());
        $this->patchJson("/api/v1/regions/{$rid}", ['lat_min' => 10.3])->assertStatus(422);
        $this->patchJson("/api/v1/regions/{$rid}", ['name' => 'Khánh Hòa mới'])->assertOk()->assertJsonPath('name', 'Khánh Hòa mới');
        $this->getJson('/api/v1/regions')->assertOk()->assertJsonPath('0.has_data', true);
    }

    public function test_preview_reports_rows_skipped_by_reason_and_stores_raw_file(): void
    {
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        $csv = $this->smallCsv([
            '2023-06,0,0,10.5,108.8333,28.5,33.1,0.1,0.1',      // trùng (ô, tháng)
            '2023-13,5,5,10.9,109.2,28,33,0,0',                   // sai tháng
            '2023-06,9,9,20.0,109.2,28,33,0,0',                   // ngoài khung
            '2023-06,8,8,10.9,109.4,55,33,0,0',                   // thetao ngoài khoảng hợp lý: cảnh báo
        ]);
        $p = $this->upload($r->id, $csv)->assertOk();
        $p->assertJsonPath('total_rows', 22)->assertJsonPath('valid_rows', 17)->assertJsonPath('skipped_rows', 5)
            ->assertJsonPath('skipped_by_reason.nan', 2)->assertJsonPath('skipped_by_reason.duplicate', 1)
            ->assertJsonPath('skipped_by_reason.format', 1)->assertJsonPath('skipped_by_reason.outside', 1)
            ->assertJsonPath('period_from', '2023-06')->assertJsonPath('period_to', '2023-07')->assertJsonCount(20, 'rows');
        $this->assertStringContainsString('thetao', implode(' ', $p->json('warnings')));
        Storage::disk('s3')->assertExists('raw/'.$r->id.'/'.$p->json('upload_id').'.csv');
    }

    public function test_missing_column_or_non_csv_rejected(): void
    {
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        $this->upload($r->id, "time,row,col,latitude,longitude,thetao\n2023-06,0,0,10.5,108.8,28\n")->assertStatus(422)
            ->assertJsonPath('message', 'Thiếu cột bắt buộc: so, uo, vo. Tệp bị từ chối.');
        $this->post("/api/v1/regions/{$r->id}/dataset-versions/preview", ['file' => UploadedFile::fake()->create('a.png', 10, 'image/png')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('file');
        $this->post("/api/v1/regions/{$r->id}/dataset-versions/preview", ['file' => UploadedFile::fake()->create('big.csv', 52000, 'text/csv')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('file');
    }

    public function test_import_writes_cells_observations_and_reimport_creates_no_duplicates(): void
    {
        $admin = $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        $v = $this->import($r->id, $this->smallCsv());
        $this->assertSame(8, Cell::count(), '3x3 trừ 1 ô đất liền');
        $this->assertSame(16, Observation::count());
        $v->refresh();
        $this->assertTrue($v->is_active, 'phiên bản đầu tiên của vùng tự kích hoạt');
        $this->assertSame('ready', $v->status());
        $this->assertSame(16, $v->importReport()['inserted_rows']);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $admin->id, 'action' => 'dataset.import', 'target_id' => $v->id]);

        // Nhập lại cùng tệp: cùng phiên bản, không sinh dòng/ô trùng
        $v2 = $this->import($r->id, $this->smallCsv());
        $this->assertSame($v->id, $v2->id);
        $this->assertSame(1, DatasetVersion::count());
        $this->assertSame(8, Cell::count());
        $this->assertSame(16, Observation::count());
        $this->assertSame(0, $v2->importReport()['inserted_rows']);
        $this->assertSame(16, $v2->importReport()['unchanged_rows']);
    }

    public function test_first_import_auto_builds_default_network_once(): void
    {
        $admin = $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        $v = $this->import($r->id, $this->smallCsv());

        $this->assertSame(1, GridNetwork::count());
        $n = GridNetwork::firstOrFail();
        $this->assertSame([$r->id, 8, 1], [$n->region_id, $n->connectivity, $n->h]);
        $this->assertSame($n->id, $v->importReport()['auto_network_id']);
        $this->getJson("/api/v1/networks/{$n->id}")->assertOk()->assertJsonPath('status', 'ready')->assertJsonPath('node_count', 8);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $admin->id, 'action' => 'network.build', 'target_id' => $n->id]);

        // Nhập lại: vùng đã có mạng lưới thì không dựng thêm
        $v2 = $this->import($r->id, $this->smallCsv());
        $this->assertSame(1, GridNetwork::count());
        $this->assertNull($v2->importReport()['auto_network_id']);
    }

    public function test_soft_delete_region_hides_it_and_restore_brings_it_back(): void
    {
        $admin = $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        $this->import($r->id, $this->smallCsv());
        $this->publishRegion($r->id); // BUG-R2-26: API công khai chỉ mở vùng đã công bố
        $this->getJson("/api/v1/public/regions/{$r->id}/grid")->assertOk();

        $this->deleteJson("/api/v1/regions/{$r->id}", ['name' => 'Khánh'])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->deleteJson("/api/v1/regions/{$r->id}", ['name' => ' Khánh Hòa '])->assertNoContent();

        $this->assertSoftDeleted('regions', ['id' => $r->id]);
        $this->assertSame(16, Observation::count(), 'dữ liệu giữ nguyên');
        $this->getJson('/api/v1/regions')->assertOk()->assertJsonCount(0);
        $this->getJson("/api/v1/regions/{$r->id}")->assertNotFound();
        $this->getJson("/api/v1/public/regions/{$r->id}/grid")->assertNotFound();
        $this->getJson("/api/v1/networks/{$r->networks()->value('id')}/edges")->assertNotFound();
        $this->getJson('/api/v1/regions?status=deleted')->assertOk()->assertJsonPath('0.id', $r->id)->assertJsonPath('0.has_data', true);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $admin->id, 'action' => 'region.delete', 'target_id' => $r->id]);

        $this->postJson("/api/v1/regions/{$r->id}/restore")->assertOk()->assertJsonPath('deleted_at', null);
        $this->postJson("/api/v1/regions/{$r->id}/restore")->assertStatus(422);
        $this->getJson('/api/v1/regions')->assertOk()->assertJsonPath('0.id', $r->id);
        $this->getJson("/api/v1/public/regions/{$r->id}/grid")->assertOk();
        $this->assertDatabaseHas('audit_logs', ['user_id' => $admin->id, 'action' => 'region.restore', 'target_id' => $r->id]);
    }

    public function test_region_with_unfinished_work_cannot_be_deleted_and_researcher_cannot_delete(): void
    {
        $admin = $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        $v = $this->import($r->id, $this->smallCsv());
        ClusteringRun::create(['user_id' => $admin->id, 'dataset_version_id' => $v->id, 'method' => 'baseline', 'month' => '2023-06',
            'eps' => 0.3, 'min_pts' => 4, 'w_t' => 1, 'w_s' => 1, 'w_x' => 0, 'status' => 'queued']);
        $this->deleteJson("/api/v1/regions/{$r->id}", ['name' => 'Khánh Hòa'])->assertStatus(409)
            ->assertJsonPath('message', 'Vùng đang có việc chạy dở (1 lần chạy chưa xong). Chờ xong rồi xóa.');
        $this->assertNotSoftDeleted('regions', ['id' => $r->id]);

        $this->actingAsRole('researcher');
        $this->deleteJson("/api/v1/regions/{$r->id}", ['name' => 'Khánh Hòa'])->assertForbidden();
        $this->getJson('/api/v1/regions?status=deleted')->assertForbidden();
    }

    public function test_preview_flags_existing_version_and_overwrite_updates_values(): void
    {
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        $v = $this->import($r->id, $this->smallCsv());
        $this->upload($r->id, $this->smallCsv())->assertOk()->assertJsonPath('existing_version.id', $v->id);
        Observation::query()->update(['thetao' => 0]);
        $again = $this->import($r->id, $this->smallCsv(), 'overwrite');
        $this->assertSame(16, $again->importReport()['updated_rows']);
        $this->assertSame(0, Observation::where('thetao', 0)->count());
        $this->assertSame(16, Observation::count());
    }

    public function test_versions_activate_archive_and_delete_rules(): void
    {
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        $v1 = $this->import($r->id, $this->smallCsv());
        $v2 = $this->import($r->id, $this->smallCsv(['2023-08,0,0,10.5,108.8333,29,33,0,0']));
        $this->assertNotSame($v1->id, $v2->id);
        $this->assertFalse($v2->fresh()->is_active, 'phiên bản mới chờ kích hoạt');
        $this->assertSame(16, Cell::count() * 2, 'ô lưới dùng chung giữa các phiên bản');

        $this->patchJson("/api/v1/dataset-versions/{$v2->id}", ['is_active' => true])->assertOk()->assertJsonPath('is_active', true);
        $this->assertFalse($v1->fresh()->is_active, 'phiên bản cũ chuyển Lưu trữ');
        $this->deleteJson("/api/v1/dataset-versions/{$v2->id}")->assertStatus(409);
        $this->deleteJson("/api/v1/dataset-versions/{$v1->id}")->assertOk()->assertJsonPath('deleted_observations', 16);
        $this->assertSame(17, Observation::count());
        Storage::disk('s3')->assertMissing($v1->file_path);
        $this->getJson("/api/v1/regions/{$r->id}/dataset-versions")->assertOk()->assertJsonCount(1);
    }

    public function test_stats_and_observation_table(): void
    {
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        $v = $this->import($r->id, $this->smallCsv());
        $this->actingAsRole('researcher');
        $s = $this->getJson("/api/v1/dataset-versions/{$v->id}/stats?month=2023-06")->assertOk();
        $s->assertJsonPath('valid_cells', 8)->assertJsonPath('t.min', 28)->assertJsonPath('t.max', 30);
        $this->assertEqualsWithDelta(29, $s->json('t.mean'), 0.001);
        $this->getJson("/api/v1/dataset-versions/{$v->id}/stats?month=2030-01")->assertStatus(404);
        $this->getJson("/api/v1/dataset-versions/{$v->id}/stats?month=2030")->assertStatus(422);
        $this->getJson("/api/v1/dataset-versions/{$v->id}/observations?month=2023-07&per_page=5&page=2")->assertOk()
            ->assertJsonPath('total', 8)->assertJsonCount(3, 'data')->assertJsonPath('data.0.row', 2)->assertJsonPath('data.0.col', 0);
    }

    public function test_upload_id_must_come_from_preview(): void
    {
        $this->actingAsRole('admin');
        $r = $this->khanhHoa();
        $this->postJson("/api/v1/regions/{$r->id}/dataset-versions", ['upload_id' => str_repeat('a', 64)])->assertStatus(422);
        $this->postJson("/api/v1/regions/{$r->id}/dataset-versions", ['upload_id' => '../../etc/passwd'])->assertStatus(422);
    }
}
