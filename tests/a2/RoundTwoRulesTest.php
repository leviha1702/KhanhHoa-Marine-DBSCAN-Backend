<?php

namespace Tests\a2;

use App\Jobs\BuildNetworkJob;
use App\Jobs\RunDbscanJob;
use App\Models\ClusteringRun;
use App\Models\GridNetwork;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/** Vòng 2, tầng 3: N10 xóa mềm (F1.4), F1.7 chặn API khi bắt đổi mật khẩu (BUG-R1-03), gửi trùng khi còn chờ (BUG-R1-11, BUG-R1-16). */
class RoundTwoRulesTest extends A2TestCase
{
    use RefreshDatabase;

    private int $regionId;

    private int $versionId;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->admin = $this->actingAsRole('admin');
        $this->regionId = $this->khanhHoa()->id;
        $upload = $this->post("/api/v1/regions/{$this->regionId}/dataset-versions/preview",
            ['file' => UploadedFile::fake()->createWithContent('a2-kh.csv', $this->smallCsv())], ['Accept' => 'application/json'])->json('upload_id');
        $this->versionId = $this->postJson("/api/v1/regions/{$this->regionId}/dataset-versions", ['upload_id' => $upload])->assertStatus(202)->json('id');
        $this->app['auth']->forgetGuards();
    }

    private function params(array $over = []): array
    {
        return [...['dataset_version_id' => $this->versionId, 'method' => 'baseline', 'month' => '2023-07', 'eps' => 0.8, 'min_pts' => 2], ...$over];
    }

    private function as(User $u): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($u->fresh());
    }

    // ---------- N10 / F1.4 xóa mềm ----------

    public function test_n10_deleting_user_revokes_bearer_token_and_token_login_fails_like_unknown_email(): void
    {
        $u = $this->makeUser('researcher', ['email' => 'a2-n10-token@khdb.test', 'password' => 'Secret@123']);
        $token = $u->createToken('a2')->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/runs')->assertOk();
        $this->app['auth']->forgetGuards();

        $this->as($this->admin);
        $this->deleteJson("/api/v1/users/{$u->id}")->assertNoContent();
        $this->app['auth']->forgetGuards();

        $this->assertSame(0, $u->tokens()->count(), 'F1.4 bước 5: hủy mọi phiên');
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->app['auth']->forgetGuards();
        $deleted = $this->postJson('/api/v1/auth/token', ['email' => 'a2-n10-token@khdb.test', 'password' => 'Secret@123']);
        $unknown = $this->postJson('/api/v1/auth/token', ['email' => 'a2-n10-khong-co@khdb.test', 'password' => 'Secret@123']);
        $deleted->assertStatus(422);
        $this->assertSame($unknown->getStatusCode(), $deleted->getStatusCode());
        $this->assertSame($unknown->json('message'), $deleted->json('message'));
    }

    public function test_n10_runs_and_batches_of_deleted_researcher_still_show_with_owner_name(): void
    {
        $owner = $this->makeUser('researcher', ['name' => 'a2 Người bị xóa']);
        $this->as($owner);
        $runId = $this->postJson('/api/v1/runs', $this->params())->assertStatus(202)->json('id');
        $batchId = $this->postJson('/api/v1/batches', ['dataset_version_id' => $this->versionId, 'methods' => ['spatial'], 'month_from' => '2023-06', 'month_to' => '2023-07',
            'eps' => 0.8, 'min_pts' => 2, 'w_t' => 1, 'w_s' => 1, 'w_x' => 0])->assertStatus(202)->json('id');

        $this->as($this->admin);
        $this->postJson("/api/v1/runs/{$runId}/publish")->assertSuccessful();
        $this->deleteJson("/api/v1/users/{$owner->id}")->assertNoContent();

        $this->as($this->makeUser('researcher'));
        $this->getJson('/api/v1/runs')->assertOk()->assertJsonPath('data', fn ($rows) => collect($rows)->contains(fn ($r) => $r['id'] === $runId && $r['user_name'] === 'a2 Người bị xóa'));
        $this->getJson("/api/v1/runs/{$runId}")->assertOk()->assertJsonPath('user_name', 'a2 Người bị xóa');
        $this->getJson("/api/v1/comparison/batches?dataset_version={$this->versionId}")->assertOk()
            ->assertJsonPath('0.id', $batchId)->assertJsonPath('0.user_name', 'a2 Người bị xóa');
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/public/regions/{$this->regionId}/months")->assertOk()->assertSee('2023-07');
    }

    public function test_n10_restore_keeps_role_and_lock_state_and_login_works_only_if_active(): void
    {
        $locked = $this->makeUser('viewer', ['email' => 'a2-n10-locked@khdb.test', 'password' => 'Secret@123', 'is_active' => false]);
        $active = $this->makeUser('researcher', ['email' => 'a2-n10-active@khdb.test', 'password' => 'Secret@123']);
        $this->as($this->admin);
        foreach ([$locked, $active] as $u) {
            $this->deleteJson("/api/v1/users/{$u->id}")->assertNoContent();
        }
        $this->getJson('/api/v1/users?status=deleted')->assertOk()->assertJsonPath('total', 2);
        $this->postJson("/api/v1/users/{$locked->id}/restore")->assertOk()->assertJsonPath('role', 'viewer')->assertJsonPath('is_active', false);
        $this->postJson("/api/v1/users/{$active->id}/restore")->assertOk()->assertJsonPath('role', 'researcher')->assertJsonPath('is_active', true);
        $this->getJson('/api/v1/users?status=deleted')->assertOk()->assertJsonPath('total', 0);
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/auth/token', ['email' => 'a2-n10-locked@khdb.test', 'password' => 'Secret@123'])->assertStatus(403);
        $token = $this->postJson('/api/v1/auth/token', ['email' => 'a2-n10-active@khdb.test', 'password' => 'Secret@123'])->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/runs')->assertOk();
    }

    public function test_n10_admin_cannot_delete_self_and_deleted_user_is_out_of_reach_of_other_actions(): void
    {
        $this->as($this->admin);
        $this->deleteJson("/api/v1/users/{$this->admin->id}")->assertStatus(422);
        $this->assertNotSoftDeleted('users', ['id' => $this->admin->id]);

        $u = $this->makeUser('researcher');
        $this->deleteJson("/api/v1/users/{$u->id}")->assertNoContent();
        $this->getJson("/api/v1/users/{$u->id}")->assertNotFound();
        $this->postJson("/api/v1/users/{$u->id}/reset-password")->assertNotFound();
        $this->patchJson("/api/v1/users/{$u->id}", ['is_active' => false])->assertNotFound();
        $this->postJson('/api/v1/users/999999/restore')->assertNotFound();

        $this->as($this->makeUser('viewer'));
        $this->deleteJson("/api/v1/users/{$this->admin->id}")->assertForbidden();
        $this->postJson("/api/v1/users/{$u->id}/restore")->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->deleteJson("/api/v1/users/{$this->admin->id}")->assertStatus(401);
        $this->postJson("/api/v1/users/{$u->id}/restore")->assertStatus(401);
        $this->assertSoftDeleted('users', ['id' => $u->id]);
    }

    // ---------- F1.7 / BUG-R1-03 ----------

    public function test_r1_03_flagged_user_gets_403_must_change_password_on_internal_routes_but_account_routes_work(): void
    {
        $u = $this->makeUser('researcher', ['password' => 'Secret@123']);
        $u->setMustChangePassword(true);
        $this->as($u);
        foreach (['GET /api/v1/runs', 'POST /api/v1/runs', 'GET /api/v1/regions', 'GET /api/v1/notifications', 'GET /api/v1/batches', 'GET /api/v1/config-templates'] as $line) {
            [$m, $p] = explode(' ', $line);
            $this->json($m, $p, $m === 'POST' ? $this->params() : [])->assertStatus(403)->assertJsonPath('code', 'must_change_password');
        }
        $this->assertSame(0, ClusteringRun::count(), 'không tạo lần chạy khi còn cờ đổi mật khẩu');
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('must_change_password', true);
        $this->getJson('/api/v1/public/regions')->assertOk(); // BUG-R2-26: vùng thử chưa công bố nên kiểm route công khai bằng danh sách vùng

        $this->postJson('/api/v1/auth/change-password', ['current_password' => 'Secret@123', 'password' => 'MoiMoi@123', 'password_confirmation' => 'MoiMoi@123'])->assertOk();
        $this->as($u);
        $this->getJson('/api/v1/runs')->assertOk();
    }

    public function test_r1_03_new_account_logged_in_with_temporary_password_is_blocked_by_bearer_token_too(): void
    {
        $this->as($this->admin);
        $temp = $this->postJson('/api/v1/users', ['name' => 'a2 mới', 'email' => 'a2-r103@khdb.test', 'role' => 'researcher'])->assertCreated()->json('temporary_password');
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/v1/auth/token', ['email' => 'a2-r103@khdb.test', 'password' => $temp])->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/runs')->assertStatus(403)->assertJsonPath('code', 'must_change_password');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();
    }

    // ---------- BUG-R1-11 gửi trùng khi còn chờ ----------

    public function test_r1_11_duplicate_run_while_queued_or_running_returns_same_run_without_new_job(): void
    {
        Queue::fake();
        $this->as($this->makeUser('researcher'));
        $first = $this->postJson('/api/v1/runs', $this->params())->assertStatus(202)->assertJsonPath('reused', false)->json('id');
        $this->postJson('/api/v1/runs', $this->params())->assertOk()->assertJsonPath('id', $first)->assertJsonPath('reused', true);

        ClusteringRun::whereKey($first)->update(['status' => 'running']);
        $this->as($this->makeUser('researcher'));
        $this->postJson('/api/v1/runs', $this->params())->assertOk()->assertJsonPath('id', $first)->assertJsonPath('reused', true);

        $this->assertSame(1, ClusteringRun::count());
        Queue::assertPushed(RunDbscanJob::class, 1);

        // Tham số khác hoặc lần chạy cũ đã lỗi thì vẫn tạo lần chạy mới.
        $this->postJson('/api/v1/runs', $this->params(['min_pts' => 3]))->assertStatus(202);
        ClusteringRun::whereKey($first)->update(['status' => 'failed']);
        $again = $this->postJson('/api/v1/runs', $this->params())->assertStatus(202)->json('id');
        $this->assertNotSame($first, $again);
        Queue::assertPushed(RunDbscanJob::class, 3);
    }

    // ---------- BUG-R1-16 mạng lưới trùng khi đang dựng ----------

    public function test_r1_16_duplicate_network_while_building_returns_same_network_without_new_job(): void
    {
        Queue::fake();
        $this->as($this->admin);
        $before = GridNetwork::count();
        $first = $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 4, 'h' => 2])->assertStatus(202)->json('id');
        $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 4, 'h' => 2])->assertOk()->assertJsonPath('id', $first);
        $this->assertSame($before + 1, GridNetwork::count());
        Queue::assertPushed(BuildNetworkJob::class, 1);

        $other = $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 4, 'h' => 3])->assertStatus(202)->json('id');
        $this->assertNotSame($first, $other);
        Queue::assertPushed(BuildNetworkJob::class, 2);
    }
}
