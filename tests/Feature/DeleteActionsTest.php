<?php

namespace Tests\Feature;

use App\Models\ClusteringRun;
use App\Models\ClusterLabel;
use App\Models\Feedback;
use App\Models\GridEdge;
use App\Models\GridNetwork;
use App\Models\Notification;
use App\Models\RunBatch;
use App\Services\Reports\ReportStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** N12: xóa ở các bảng trước chỉ có thêm/sửa - lô, mạng lưới, phản hồi, báo cáo, thông báo. */
class DeleteActionsTest extends TestCase
{
    use RefreshDatabase;

    private int $regionId;

    private int $versionId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->actingAsRole('admin');
        $this->regionId = $this->khanhHoa()->id;
        $upload = $this->post("/api/v1/regions/{$this->regionId}/dataset-versions/preview",
            ['file' => UploadedFile::fake()->createWithContent('kh.csv', $this->smallCsv())], ['Accept' => 'application/json'])->json('upload_id');
        $this->versionId = $this->postJson("/api/v1/regions/{$this->regionId}/dataset-versions", ['upload_id' => $upload])->assertStatus(202)->json('id');
    }

    private function batch(array $over = []): array
    {
        return $this->postJson('/api/v1/batches', [...['dataset_version_id' => $this->versionId, 'methods' => ['baseline'], 'month_from' => '2023-06', 'month_to' => '2023-07',
            'eps' => 0.8, 'min_pts' => 2, 'w_t' => 1, 'w_s' => 1, 'w_x' => 0], ...$over])->assertStatus(202)->json();
    }

    public function test_delete_batch_removes_its_runs_but_keeps_runs_reused_by_another_batch(): void
    {
        $me = $this->actingAsRole('researcher');
        $a = $this->batch();
        $b = $this->batch(['month_to' => '2023-06']); // dùng lại lần chạy 06 của lô A
        $runs = ClusteringRun::where('batch_id', $a['id'])->pluck('id', 'month');
        $this->assertSame([$runs['2023-06']], RunBatch::find($b['id'])->meta()['reused_run_ids']);
        $this->assertGreaterThan(0, ClusterLabel::where('run_id', $runs['2023-07'])->count());

        $this->deleteJson("/api/v1/batches/{$a['id']}")->assertOk()->assertJsonPath('deleted_runs', 1)->assertJsonPath('kept_runs', 1);
        $this->assertDatabaseMissing('run_batches', ['id' => $a['id']]);
        $this->assertDatabaseMissing('clustering_runs', ['id' => $runs['2023-07']]);
        $this->assertSame(0, ClusterLabel::where('run_id', $runs['2023-07'])->count());
        $this->assertDatabaseHas('clustering_runs', ['id' => $runs['2023-06'], 'batch_id' => null]);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $me->id, 'action' => 'batch.delete', 'target_id' => $a['id']]);

        // Lô có lần chạy đã công bố / của người khác thì không xóa được
        ClusteringRun::whereKey($runs['2023-06'])->update(['batch_id' => $b['id'], 'is_published' => true]);
        $this->deleteJson("/api/v1/batches/{$b['id']}")->assertStatus(409)->assertJsonPath('message', 'Lô có 1 lần chạy đã công bố. Hủy công bố trước rồi xóa.');
        $this->actingAsRole('researcher');
        $this->deleteJson("/api/v1/batches/{$b['id']}")->assertForbidden();
    }

    public function test_delete_network_only_when_no_run_uses_it(): void
    {
        $auto = GridNetwork::where('region_id', $this->regionId)->firstOrFail(); // N9 tự dựng sau lần nhập đầu
        $id = $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 4, 'h' => 1])->assertStatus(202)->json('id');
        $this->assertGreaterThan(0, GridEdge::where('network_id', $id)->count());

        $this->deleteJson("/api/v1/networks/{$id}")->assertOk();
        $this->assertDatabaseMissing('grid_networks', ['id' => $id]);
        $this->assertSame(0, GridEdge::where('network_id', $id)->count());
        $this->assertNull(Cache::get(GridNetwork::statusKey($id)));
        $this->assertDatabaseHas('audit_logs', ['action' => 'network.delete', 'target_id' => $id]);

        $this->actingAsRole('researcher');
        $this->batch(['methods' => ['network'], 'network_id' => $auto->id, 'month_to' => '2023-06']);
        $this->actingAsRole('admin');
        $this->deleteJson("/api/v1/networks/{$auto->id}")->assertStatus(409)
            ->assertJsonPath('message', 'Mạng lưới đang được 1 lần chạy dùng (để tái lập kết quả). Xóa các lần chạy, lô đó trước.');
        $this->actingAsRole('researcher');
        $this->deleteJson("/api/v1/networks/{$auto->id}")->assertForbidden();
    }

    public function test_delete_feedback_removes_images(): void
    {
        $fb = Feedback::create(['type' => 'bug', 'content' => 'Bản đồ lỗi', 'image_path' => 'feedback/77', 'status' => 'new']);
        Storage::disk('s3')->put('feedback/77/1.png', 'x');
        $fb->putMeta(['note' => 'ghi chú']);

        $this->deleteJson("/api/v1/feedbacks/{$fb->id}")->assertOk();
        $this->assertDatabaseMissing('feedbacks', ['id' => $fb->id]);
        Storage::disk('s3')->assertMissing('feedback/77/1.png');
        $this->assertNull(Cache::get("feedback:{$fb->id}:meta"));
        $other = Feedback::create(['type' => 'bug', 'content' => 'Khác', 'status' => 'new']);
        $this->actingAsRole('researcher');
        $this->deleteJson("/api/v1/feedbacks/{$other->id}")->assertForbidden();
    }

    public function test_delete_own_report_and_its_file(): void
    {
        $me = $this->actingAsRole('researcher');
        $r = ReportStore::create($me->id, ['name' => 'BC', 'format' => 'csv', 'sections' => ['summary'], 'from' => '2023-06', 'to' => '2023-07', 'region_id' => $this->regionId, 'batch_id' => 1]);
        $busy = ReportStore::create($me->id, ['name' => 'BC2', 'format' => 'csv', 'sections' => ['summary'], 'from' => '2023-06', 'to' => '2023-07', 'region_id' => $this->regionId, 'batch_id' => 1]);
        ReportStore::update($r['id'], ['status' => 'done', 'path' => "reports/{$me->id}/{$r['id']}.csv"]);
        Storage::disk('s3')->put("reports/{$me->id}/{$r['id']}.csv", 'a,b');

        $this->deleteJson("/api/v1/reports/{$busy['id']}")->assertStatus(409);
        $this->deleteJson("/api/v1/reports/{$r['id']}")->assertOk();
        Storage::disk('s3')->assertMissing("reports/{$me->id}/{$r['id']}.csv");
        $this->assertNull(ReportStore::find($r['id']));
        $this->getJson('/api/v1/reports')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $busy['id']);

        $this->actingAsRole('researcher');
        $this->deleteJson("/api/v1/reports/{$busy['id']}")->assertNotFound();
    }

    public function test_delete_one_notification_or_all_read_ones(): void
    {
        $me = $this->actingAsRole('researcher');
        $read = Notification::send($me->id, 'batch_done', 'Lô xong');
        $read->update(['read_at' => now()]);
        $read2 = Notification::send($me->id, 'batch_done', 'Lô 2 xong');
        $read2->update(['read_at' => now()]);
        $unread = Notification::send($me->id, 'batch_done', 'Lô 3 xong');
        $other = Notification::send($this->makeUser('researcher')->id, 'batch_done', 'Của người khác');

        $this->deleteJson("/api/v1/notifications/{$other->id}")->assertNotFound();
        $this->deleteJson("/api/v1/notifications/{$read->id}")->assertOk();
        $this->assertDatabaseMissing('notifications', ['id' => $read->id]);
        $this->deleteJson('/api/v1/notifications')->assertOk()->assertJsonPath('deleted', 1);
        $this->assertDatabaseMissing('notifications', ['id' => $read2->id]);
        $this->assertDatabaseHas('notifications', ['id' => $unread->id]);
        $this->assertDatabaseHas('notifications', ['id' => $other->id]);
    }
}
