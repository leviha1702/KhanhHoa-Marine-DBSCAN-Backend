<?php

namespace Tests\a2;

use App\Models\ClusteringRun;
use App\Models\GridNetwork;
use App\Models\Notification;
use App\Models\Region;
use App\Models\RunBatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/**
 * Vòng 3, tầng 3 (agent A2): BUG-R2-26 (dữ liệu gốc vùng chưa công bố), N11 xóa mềm vùng, N12 xóa lô/mạng lưới/phản hồi/báo cáo/thông báo,
 * (F1.3/F1.7 hủy phiên: xem E2E a2-r3-sessions). Dữ liệu tạo ra mang tiền tố a2-.
 */
class RoundThreeRulesTest extends A2TestCase
{
    use RefreshDatabase;

    private Region $region;

    private int $versionId;

    private int $cellId;

    private User $admin;

    private User $researcher;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->admin = $this->makeUser('admin', ['name' => 'a2 admin r3']);
        $this->researcher = $this->makeUser('researcher', ['name' => 'a2 researcher r3']);
        $this->as($this->admin);
        $this->region = $this->khanhHoa();
        $this->region->update(['name' => 'a2-r3 Vùng thử']);
        $upload = $this->post("/api/v1/regions/{$this->region->id}/dataset-versions/preview",
            ['file' => UploadedFile::fake()->createWithContent('a2-r3.csv', $this->smallCsv())], ['Accept' => 'application/json'])->json('upload_id');
        $this->versionId = $this->postJson("/api/v1/regions/{$this->region->id}/dataset-versions", ['upload_id' => $upload])->assertStatus(202)->json('id');
        $this->cellId = (int) DB::table('cells')->where('region_id', $this->region->id)->value('id');
        $this->guest();
    }

    private function as(User $u): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u->fresh() ?? $u);
    }

    private function guest(): void
    {
        $this->app['auth']->forgetGuards();
    }

    private function runParams(array $over = []): array
    {
        return [...['dataset_version_id' => $this->versionId, 'method' => 'baseline', 'month' => '2023-07', 'eps' => 0.8, 'min_pts' => 2], ...$over];
    }

    /** @return array<string, string> */
    private function rawPaths(string $prefix, ?int $regionId = null): array
    {
        $id = $regionId ?? $this->region->id;

        return [
            'grid' => "{$prefix}/{$id}/grid", 'months' => "{$prefix}/{$id}/months",
            'values' => "{$prefix}/{$id}/values?month=2023-07", 'cell' => "{$prefix}/{$id}/cells/{$this->cellId}?month=2023-07",
        ];
    }

    private function publishedRun(string $month = '2023-07'): int
    {
        $this->as($this->researcher);
        $id = $this->postJson('/api/v1/runs', $this->runParams(['month' => $month]))->assertStatus(202)->json('id');
        $this->as($this->admin);
        $this->postJson("/api/v1/runs/{$id}/publish")->assertOk();
        $this->guest();

        return $id;
    }

    // ---------- BUG-R2-26 ----------

    public function test_r2_26_unpublished_region_is_absent_from_public_list_and_every_public_endpoint_leaks_nothing(): void
    {
        $this->getJson('/api/v1/public/regions')->assertOk()->assertJsonMissing(['id' => $this->region->id]);
        foreach ($this->rawPaths('/api/v1/public/regions') as $name => $url) {
            $res = $this->getJson($url);
            $this->assertSame(404, $res->status(), "{$name}: {$res->getContent()}");
            $this->assertStringNotContainsString('28', $res->getContent(), "{$name} không được lộ giá trị nhiệt độ");
        }
        $this->getJson("/api/v1/public/regions/{$this->region->id}/clusters?month=2023-07&method=baseline")->assertNotFound();
        $cmp = $this->getJson("/api/v1/public/regions/{$this->region->id}/comparison")->assertNotFound(); // A4-R3-05: 404 như id không tồn tại
        $this->assertStringNotContainsString('"run_id"', $cmp->getContent(), 'so sánh công khai không có lần chạy nào khi chưa công bố');
        // Sai định dạng tháng vẫn là 422 (không lộ vùng có tồn tại hay không nhưng không phải lỗi 500)
        $this->getJson("/api/v1/public/regions/{$this->region->id}/values?month=2023-13")->assertStatus(422);
        $this->getJson('/api/v1/public/regions/999999/grid')->assertNotFound();
    }

    public function test_r2_26_workspace_routes_researcher_admin_200_private_cache_viewer_403_guest_401(): void
    {
        foreach ([$this->researcher, $this->admin] as $u) {
            $this->as($u);
            foreach ($this->rawPaths('/api/v1/regions') as $name => $url) {
                $res = $this->getJson($url);
                $this->assertSame(200, $res->status(), "{$u->role} {$name}");
            }
            $grid = $this->getJson($this->rawPaths('/api/v1/regions')['grid']);
            $this->assertStringContainsString('private', (string) $grid->headers->get('Cache-Control'), 'dữ liệu khu làm việc không được để proxy công khai lưu');
            $this->getJson('/api/v1/regions/999999/grid')->assertNotFound();
        }
        $this->as($this->makeUser('viewer'));
        foreach ($this->rawPaths('/api/v1/regions') as $name => $url) {
            $this->assertSame(403, $this->getJson($url)->status(), "viewer {$name}");
        }
        $this->guest();
        foreach ($this->rawPaths('/api/v1/regions') as $name => $url) {
            $this->assertSame(401, $this->getJson($url)->status(), "khách {$name}");
        }
    }

    public function test_r2_26_flow_publish_first_then_unpublish_one_of_two_keeps_public_and_unpublish_last_closes(): void
    {
        $a = $this->publishedRun('2023-07');
        $this->getJson('/api/v1/public/regions')->assertOk()->assertJsonFragment(['id' => $this->region->id]);
        foreach ($this->rawPaths('/api/v1/public/regions') as $name => $url) {
            $this->assertSame(200, $this->getJson($url)->status(), "sau công bố đầu: {$name}");
        }
        $this->getJson("/api/v1/public/regions/{$this->region->id}/clusters?month=2023-07&method=baseline")->assertOk();
        $b = $this->publishedRun('2023-06');

        $this->as($this->admin);
        $this->deleteJson("/api/v1/runs/{$a}/publish")->assertOk();
        $this->guest();
        $this->assertSame(200, $this->getJson($this->rawPaths('/api/v1/public/regions')['grid'])->status(), 'còn bản công bố 2023-06');
        $this->getJson("/api/v1/public/regions/{$this->region->id}/clusters?month=2023-07&method=baseline")->assertNotFound();

        $this->as($this->admin);
        $this->deleteJson("/api/v1/runs/{$b}/publish")->assertOk();
        $this->guest();
        $this->getJson('/api/v1/public/regions')->assertOk()->assertJsonMissing(['id' => $this->region->id]);
        foreach ($this->rawPaths('/api/v1/public/regions') as $name => $url) {
            $this->assertSame(404, $this->getJson($url)->status(), "sau hủy bản cuối: {$name}");
        }
    }

    public function test_r2_26_and_n11_soft_deleted_published_region_is_hidden_everywhere_and_restore_brings_public_back(): void
    {
        $this->publishedRun();
        $this->as($this->admin);
        $this->deleteJson("/api/v1/regions/{$this->region->id}", ['name' => $this->region->name])->assertNoContent();
        $this->guest();
        $this->getJson('/api/v1/public/regions')->assertOk()->assertJsonMissing(['id' => $this->region->id]);
        foreach ($this->rawPaths('/api/v1/public/regions') as $name => $url) {
            $this->assertSame(404, $this->getJson($url)->status(), "công khai, vùng đã xóa: {$name}");
        }
        $this->getJson("/api/v1/public/regions/{$this->region->id}/clusters?month=2023-07&method=baseline")->assertNotFound();
        $this->as($this->researcher);
        foreach ($this->rawPaths('/api/v1/regions') as $name => $url) {
            $this->assertSame(404, $this->getJson($url)->status(), "khu làm việc, vùng đã xóa: {$name}");
        }
        $this->assertSame([], array_column($this->getJson('/api/v1/runs')->assertOk()->json('data'), 'id'), 'N11: ẩn lần chạy của vùng đã xóa');

        $this->as($this->admin);
        $this->postJson("/api/v1/regions/{$this->region->id}/restore")->assertOk();
        $this->guest();
        $this->assertSame(200, $this->getJson($this->rawPaths('/api/v1/public/regions')['grid'])->status(), 'khôi phục: bản công bố hiện lại');
        $this->getJson("/api/v1/public/regions/{$this->region->id}/clusters?month=2023-07&method=baseline")->assertOk();
    }

    // ---------- N11 xóa mềm vùng ----------

    public function test_n11_permissions_and_confirmation_name(): void
    {
        $url = "/api/v1/regions/{$this->region->id}";
        $this->deleteJson($url, ['name' => $this->region->name])->assertUnauthorized();
        $this->as($this->makeUser('viewer'));
        $this->deleteJson($url, ['name' => $this->region->name])->assertForbidden();
        $this->as($this->researcher);
        $this->deleteJson($url, ['name' => $this->region->name])->assertForbidden();
        $this->getJson('/api/v1/regions?status=deleted')->assertForbidden();
        $this->postJson("{$url}/restore")->assertForbidden();

        $this->as($this->admin);
        $this->deleteJson($url, [])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->deleteJson($url, ['name' => 'a2-r3 vùng thử'])->assertStatus(422)->assertJsonPath('message', 'Tên xác nhận không khớp tên vùng.');
        $this->deleteJson($url, ['name' => 'Khánh Hòa'])->assertStatus(422);
        $this->assertNull(Region::find($this->region->id)->deleted_at, 'tên sai thì không xóa');
        $this->postJson("{$url}/restore")->assertStatus(422)->assertJsonPath('message', 'Vùng chưa bị xóa.');
        $this->postJson('/api/v1/regions/999999/restore')->assertNotFound();

        $this->deleteJson($url, ['name' => '  '.$this->region->name.' '])->assertNoContent();
        $this->deleteJson($url, ['name' => $this->region->name])->assertNotFound();
        $this->assertSame([$this->region->id], array_column($this->getJson('/api/v1/regions?status=deleted')->assertOk()->json(), 'id'));
        $this->assertNotContains($this->region->id, array_column($this->getJson('/api/v1/regions')->json(), 'id'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'region.delete', 'target_id' => $this->region->id]);
    }

    public function test_n11_region_with_unfinished_run_or_building_network_cannot_be_deleted(): void
    {
        Queue::fake();
        $this->as($this->researcher);
        $runId = $this->postJson('/api/v1/runs', $this->runParams(['eps' => 0.55]))->assertStatus(202)->json('id');
        $this->as($this->admin);
        $res = $this->deleteJson("/api/v1/regions/{$this->region->id}", ['name' => $this->region->name])->assertStatus(409);
        $this->assertStringContainsString('lần chạy chưa xong', $res->json('message'));
        ClusteringRun::whereKey($runId)->update(['status' => 'failed']);

        $this->postJson("/api/v1/regions/{$this->region->id}/networks", ['connectivity' => 8, 'h' => 3])->assertStatus(202);
        $res = $this->deleteJson("/api/v1/regions/{$this->region->id}", ['name' => $this->region->name])->assertStatus(409);
        $this->assertStringContainsString('đang dựng mạng lưới', $res->json('message'));
        $this->assertNull(Region::find($this->region->id)?->deleted_at);
    }

    /** N11: vùng đã xóa bị ẩn khỏi lần chạy, lô; không được tạo việc mới trên dữ liệu của vùng đó qua API. */
    public function test_n11_no_new_run_batch_or_publication_on_soft_deleted_region(): void
    {
        $this->as($this->researcher);
        $doneRun = $this->postJson('/api/v1/runs', $this->runParams(['eps' => 0.7]))->assertStatus(202)->json('id');
        $this->as($this->admin);
        $this->deleteJson("/api/v1/regions/{$this->region->id}", ['name' => $this->region->name])->assertNoContent();

        $this->as($this->researcher);
        $got = [];
        $got['POST /runs'] = $this->postJson('/api/v1/runs', $this->runParams(['eps' => 0.9]))->status();
        $got['POST /batches'] = $this->postJson('/api/v1/batches', ['dataset_version_id' => $this->versionId, 'methods' => ['baseline'], 'month_from' => '2023-06', 'month_to' => '2023-07', 'eps' => 0.91, 'min_pts' => 2])->status();
        $got['GET /dataset-versions/{id}/k-distance'] = $this->getJson("/api/v1/dataset-versions/{$this->versionId}/k-distance?month=2023-07&min_pts=2")->status();
        $this->as($this->admin);
        $got['POST /runs/{id}/publish'] = $this->postJson("/api/v1/runs/{$doneRun}/publish")->status();
        $got['PATCH /dataset-versions/{id}'] = $this->patchJson("/api/v1/dataset-versions/{$this->versionId}", ['code' => 'a2r3'])->status();
        $created = ClusteringRun::where('dataset_version_id', $this->versionId)->count();
        $bad = array_filter($got, fn ($s) => $s < 400);
        $this->assertSame([], $bad, 'Thao tác ghi/đọc trên dữ liệu vùng đã xóa vẫn thành công: '.json_encode($got).", số lần chạy của phiên bản: {$created}");
    }

    // ---------- N12 xóa ----------

    public function test_n12_delete_permissions_for_network_batch_feedback_report_notification(): void
    {
        $network = GridNetwork::where('region_id', $this->region->id)->firstOrFail();
        $this->as($this->researcher);
        $batchId = $this->postJson('/api/v1/batches', ['dataset_version_id' => $this->versionId, 'methods' => ['baseline'], 'month_from' => '2023-07', 'month_to' => '2023-07', 'eps' => 0.66, 'min_pts' => 2])
            ->assertStatus(202)->json('id');
        $this->assertNotSame('running', RunBatch::find($batchId)->status, 'hàng đợi sync: lô đã xong');
        $fb = DB::table('feedbacks')->insertGetId(['type' => 'bug', 'content' => 'a2-r3 phản hồi', 'status' => 'new', 'created_at' => now(), 'updated_at' => now()]);
        $other = $this->makeUser('researcher');
        $note = Notification::create(['user_id' => $other->id, 'type' => 'run.done', 'title' => 'a2-r3', 'read_at' => now()]);

        // Khách
        $this->guest();
        foreach (["/api/v1/networks/{$network->id}", "/api/v1/batches/{$batchId}", "/api/v1/feedbacks/{$fb}", '/api/v1/notifications', "/api/v1/notifications/{$note->id}", '/api/v1/reports/1'] as $u) {
            $this->assertSame(401, $this->deleteJson($u)->status(), "khách {$u}");
        }
        // Người xem
        $this->as($this->makeUser('viewer'));
        foreach (["/api/v1/networks/{$network->id}", "/api/v1/batches/{$batchId}", "/api/v1/feedbacks/{$fb}", '/api/v1/notifications', "/api/v1/notifications/{$note->id}", '/api/v1/reports/1'] as $u) {
            $this->assertSame(403, $this->deleteJson($u)->status(), "viewer {$u}");
        }
        // Nhà nghiên cứu: không xóa mạng lưới, phản hồi; không xóa lô, thông báo của người khác
        $this->as($this->researcher);
        $this->deleteJson("/api/v1/networks/{$network->id}")->assertForbidden();
        $this->deleteJson("/api/v1/feedbacks/{$fb}")->assertForbidden();
        $this->deleteJson("/api/v1/notifications/{$note->id}")->assertNotFound();
        $this->deleteJson('/api/v1/notifications')->assertOk()->assertJsonPath('deleted', 0);
        $this->assertNotNull(Notification::find($note->id), 'xóa thông báo đã đọc chỉ xóa của chính mình');
        $this->as($other);
        $this->deleteJson("/api/v1/batches/{$batchId}")->assertForbidden();
        // Quản trị viên: không có runs.write nên không xóa lô của nhà nghiên cứu
        $this->as($this->admin);
        $this->deleteJson("/api/v1/batches/{$batchId}")->assertForbidden();
        $this->assertNotNull(RunBatch::find($batchId));
        $this->deleteJson("/api/v1/feedbacks/{$fb}")->assertOk();
        $this->deleteJson("/api/v1/feedbacks/{$fb}")->assertNotFound();
        $this->as($this->researcher);
        $this->deleteJson("/api/v1/batches/{$batchId}")->assertOk();
        $this->deleteJson("/api/v1/batches/{$batchId}")->assertNotFound();
    }

    public function test_n12_network_used_by_run_or_published_batch_run_cannot_be_deleted_and_message_is_clear(): void
    {
        $network = GridNetwork::where('region_id', $this->region->id)->firstOrFail();
        $this->assertSame('ready', $network->status());
        $this->as($this->researcher);
        $runId = $this->postJson('/api/v1/runs', $this->runParams(['method' => 'network', 'network_id' => $network->id, 'eps' => 0.8]))->assertStatus(202)->json('id');
        $batchId = $this->postJson('/api/v1/batches', ['dataset_version_id' => $this->versionId, 'methods' => ['spatial'], 'month_from' => '2023-07', 'month_to' => '2023-07', 'eps' => 0.77, 'min_pts' => 2])
            ->assertStatus(202)->json('id');
        $batchRun = ClusteringRun::where('batch_id', $batchId)->value('id');
        $this->as($this->admin);
        $res = $this->deleteJson("/api/v1/networks/{$network->id}")->assertStatus(409);
        $this->assertStringContainsString('1 lần chạy', $res->json('message'));
        $this->postJson("/api/v1/runs/{$batchRun}/publish")->assertOk();
        $this->as($this->researcher);
        $res = $this->deleteJson("/api/v1/batches/{$batchId}")->assertStatus(409);
        $this->assertStringContainsString('đã công bố', $res->json('message'));
        $this->assertNotNull(ClusteringRun::find($batchRun));

        // Xóa lần chạy dùng mạng lưới → mạng lưới xóa được, lần chạy khác không bị ảnh hưởng
        $this->deleteJson("/api/v1/runs/{$runId}")->assertSuccessful();
        $this->as($this->admin);
        $this->deleteJson("/api/v1/networks/{$network->id}")->assertOk();
        $this->assertSame(0, DB::table('grid_edges')->where('network_id', $network->id)->count());
        $this->getJson("/api/v1/networks/{$network->id}")->assertNotFound();
    }

    // F1.3, F1.7 (hủy phiên khi đổi/đặt lại mật khẩu) kiểm bằng E2E tests/a2/a2-r3-sessions.spec.ts trên Dev: cơ chế là
    // AuthenticateSession của Sanctum (so băm mật khẩu trong phiên), test client của Laravel không tái hiện được.
}
