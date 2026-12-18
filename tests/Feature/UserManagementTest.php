<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** F1.4 quản lý tài khoản, F1.5 phân quyền. */
class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_creates_user_with_temporary_password_and_duplicate_email_is_rejected(): void
    {
        $admin = $this->actingAsRole('admin');
        $res = $this->postJson('/api/v1/users', ['name' => 'Nguyễn Văn A', 'email' => 'NVA@khdb.test', 'role' => 'researcher'])->assertCreated();
        $res->assertJsonPath('user.email', 'nva@khdb.test')->assertJsonPath('user.must_change_password', true);
        $this->assertNotEmpty($res->json('temporary_password'));
        $this->assertDatabaseHas('audit_logs', ['user_id' => $admin->id, 'action' => 'user.create']);
        $this->postJson('/api/v1/users', ['name' => 'B', 'email' => 'nva@khdb.test', 'role' => 'viewer'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->postJson('/api/v1/users', ['name' => 'C', 'email' => 'c@khdb.test', 'role' => 'superuser'])->assertStatus(422)->assertJsonValidationErrors('role');
    }

    public function test_search_and_filter(): void
    {
        $this->actingAsRole('admin');
        $this->makeUser('viewer', ['name' => 'Trần Thị Biển', 'email' => 'bien@khdb.test']);
        $this->getJson('/api/v1/users?search=Biển')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.email', 'bien@khdb.test');
        $this->getJson('/api/v1/users?role=viewer')->assertOk()->assertJsonPath('total', 1);
        $this->getJson('/api/v1/users?per_page=1&page=2')->assertOk()->assertJsonPath('page', 2)->assertJsonPath('per_page', 1);
    }

    public function test_admin_changes_role_and_new_role_applies_on_next_request(): void
    {
        $this->actingAsRole('admin');
        $u = $this->makeUser('researcher');
        $this->patchJson("/api/v1/users/{$u->id}", ['role' => 'admin'])->assertOk()->assertJsonPath('role', 'admin');
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.role', 'target_id' => $u->id]);
        $this->app['auth']->forgetGuards();
        \Laravel\Sanctum\Sanctum::actingAs($u->fresh());
        $this->getJson('/api/v1/users')->assertOk();
    }

    public function test_admin_cannot_lock_or_demote_self(): void
    {
        $me = $this->actingAsRole('admin');
        $this->makeUser('admin');
        $this->patchJson("/api/v1/users/{$me->id}", ['is_active' => false])->assertStatus(422);
        $this->patchJson("/api/v1/users/{$me->id}", ['role' => 'researcher'])->assertStatus(422);
    }

    public function test_system_keeps_at_least_one_active_admin(): void
    {
        $this->actingAsRole('admin');
        User::query()->where('role', 'admin')->update(['is_active' => false]);
        $other = $this->makeUser('admin');
        // $other là admin hoạt động duy nhất
        $this->patchJson("/api/v1/users/{$other->id}", ['role' => 'viewer'])->assertStatus(422)
            ->assertJsonPath('message', 'Hệ thống phải còn ít nhất một quản trị viên đang hoạt động.');
    }

    public function test_lock_unlock_and_clear_temporary_lock(): void
    {
        $this->actingAsRole('admin');
        $u = $this->makeUser('researcher', ['locked_until' => now()->addMinutes(10)]);
        $this->patchJson("/api/v1/users/{$u->id}", ['is_active' => false])->assertOk()->assertJsonPath('is_active', false);
        $this->patchJson("/api/v1/users/{$u->id}", ['is_active' => true, 'unlock' => true])->assertOk()
            ->assertJsonPath('is_active', true)->assertJsonPath('locked_until', null);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.lock', 'target_id' => $u->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.unlock', 'target_id' => $u->id]);
    }

    public function test_edit_name_email_and_email_uniqueness(): void
    {
        $this->actingAsRole('admin');
        $a = $this->makeUser('researcher', ['email' => 'a1@khdb.test']);
        $this->makeUser('researcher', ['email' => 'b1@khdb.test']);
        $this->patchJson("/api/v1/users/{$a->id}", ['name' => 'Tên mới', 'email' => 'B1@khdb.test'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->patchJson("/api/v1/users/{$a->id}", ['name' => 'Tên mới', 'email' => 'a2@khdb.test'])->assertOk()->assertJsonPath('name', 'Tên mới');
    }

    public function test_soft_delete_hides_user_blocks_login_keeps_history_and_restores(): void
    {
        $admin = $this->actingAsRole('admin');
        $u = $this->makeUser('researcher', ['name' => 'Người bị xóa', 'email' => 'xoa@khdb.test']);
        \App\Services\Audit\AuditLogger::log($u->id, 'run.create', 'run', 1);

        $this->deleteJson("/api/v1/users/{$u->id}")->assertNoContent();
        $this->assertSoftDeleted('users', ['id' => $u->id]);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $admin->id, 'action' => 'user.delete', 'target_id' => $u->id]);
        $this->getJson('/api/v1/users?search=xoa@')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/v1/users?status=deleted')->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $u->id)->assertJsonPath('data.0.deleted_at', fn ($v) => $v !== null);
        $this->patchJson("/api/v1/users/{$u->id}", ['name' => 'X'])->assertNotFound();
        $this->deleteJson("/api/v1/users/{$u->id}")->assertNotFound();
        // Nhật ký vẫn hiện tên người thực hiện đã xóa.
        $this->getJson('/api/v1/audit-logs?action=run.create')->assertOk()->assertJsonPath('data.0.user_name', 'Người bị xóa');
        // Email của tài khoản đã xóa: không tạo trùng, gợi ý khôi phục.
        $this->postJson('/api/v1/users', ['name' => 'Mới', 'email' => 'xoa@khdb.test', 'role' => 'viewer'])->assertStatus(422)
            ->assertJsonPath('errors.email.0', 'Email thuộc một tài khoản đã xóa. Khôi phục tài khoản đó ở bộ lọc Đã xóa thay vì tạo mới.');

        $this->app['auth']->forgetGuards();
        $this->withHeaders(self::SPA)->postJson('/api/v1/auth/login', ['email' => 'xoa@khdb.test', 'password' => 'Secret@123'])->assertStatus(422);

        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/users/{$u->id}/restore")->assertOk()->assertJsonPath('deleted_at', null)->assertJsonPath('role', 'researcher');
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.restore', 'target_id' => $u->id]);
        $this->postJson("/api/v1/users/{$u->id}/restore")->assertStatus(422);
        $this->getJson('/api/v1/users?search=xoa@')->assertOk()->assertJsonPath('total', 1);
    }

    public function test_soft_delete_guards_self_last_admin_and_role(): void
    {
        $me = $this->actingAsRole('admin');
        $this->deleteJson("/api/v1/users/{$me->id}")->assertStatus(422)->assertJsonPath('message', 'Không tự xóa tài khoản đang đăng nhập.');
        User::query()->where('role', 'admin')->update(['is_active' => false]);
        $other = $this->makeUser('admin');
        $this->deleteJson("/api/v1/users/{$other->id}")->assertStatus(422)
            ->assertJsonPath('message', 'Hệ thống phải còn ít nhất một quản trị viên đang hoạt động.');

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->makeUser('researcher'));
        $target = $this->makeUser('viewer');
        $this->deleteJson("/api/v1/users/{$target->id}")->assertForbidden();
        $this->postJson("/api/v1/users/{$target->id}/restore")->assertForbidden();
    }

    public function test_seeder_creates_one_account_per_role_idempotently(): void
    {
        $this->seed();
        $this->seed();
        $this->assertSame(['admin', 'researcher', 'viewer'], User::pluck('role')->sort()->values()->all());
    }
}
