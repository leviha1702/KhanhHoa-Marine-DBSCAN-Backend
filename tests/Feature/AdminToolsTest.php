<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** F1.6 nhật ký hệ thống, F1.7 đặt lại mật khẩu. */
class AdminToolsTest extends TestCase
{
    use RefreshDatabase;

    public function test_reset_password_gives_temporary_password_revokes_tokens_and_forces_change(): void
    {
        $admin = $this->actingAsRole('admin');
        $target = $this->makeUser('researcher', ['is_active' => false]);
        $target->createToken('cũ');

        $temp = $this->postJson("/api/v1/users/{$target->id}/reset-password")->assertOk()->json('temporary_password');

        $target->refresh();
        $this->assertTrue(Hash::check($temp, $target->password));
        $this->assertFalse(Hash::check('Secret@123', $target->password));
        $this->assertSame(0, $target->tokens()->count());
        $this->assertTrue($target->mustChangePassword());
        $this->assertFalse($target->is_active, 'tài khoản đang khóa vẫn giữ trạng thái khóa');
        $this->assertDatabaseHas('audit_logs', ['user_id' => $admin->id, 'action' => 'user.reset_password', 'target_id' => $target->id]);
    }

    public function test_reset_own_password_is_rejected_and_only_admin(): void
    {
        $admin = $this->actingAsRole('admin');
        $this->postJson("/api/v1/users/{$admin->id}/reset-password")->assertStatus(422);
        $other = $this->makeUser('viewer');

        $this->actingAsRole('researcher');
        $this->postJson("/api/v1/users/{$other->id}/reset-password")->assertStatus(403);
    }

    public function test_audit_log_filters_by_group_user_and_date(): void
    {
        $admin = $this->actingAsRole('admin');
        $r = $this->makeUser('researcher');
        AuditLogger::log($r->id, 'run.create', 'clustering_run', 5);
        AuditLogger::log($r->id, 'run.publish', 'clustering_run', 5);
        AuditLogger::log($admin->id, 'dataset.import', 'dataset_version', 2);
        AuditLogger::log($admin->id, 'auth.login', 'user', $admin->id);
        AuditLog::query()->where('action', 'auth.login')->update(['created_at' => '2026-01-05 10:00:00']);

        $this->getJson('/api/v1/audit-logs')->assertOk()->assertJsonPath('total', 4)->assertJsonPath('data.0.action', 'dataset.import');
        $this->getJson('/api/v1/audit-logs?action=run')->assertJsonPath('total', 2)->assertJsonPath('data.0.user_name', $r->name);
        $this->getJson("/api/v1/audit-logs?user_id={$admin->id}")->assertJsonPath('total', 2);
        $this->getJson('/api/v1/audit-logs?from=2026-01-01&to=2026-01-31')->assertJsonPath('total', 1)->assertJsonPath('data.0.action', 'auth.login');
        $this->getJson('/api/v1/audit-logs?action=run%25')->assertStatus(422);
        $this->getJson('/api/v1/audit-logs?from=2026-02-01&to=2026-01-01')->assertStatus(422);

        $this->actingAsRole('researcher');
        $this->getJson('/api/v1/audit-logs')->assertStatus(403);
    }

    public function test_login_after_reset_requires_password_change(): void
    {
        $this->actingAsRole('admin');
        $target = $this->makeUser('researcher');
        $temp = $this->postJson("/api/v1/users/{$target->id}/reset-password")->json('temporary_password');
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/v1/auth/login', ['email' => $target->email, 'password' => $temp], self::SPA)
            ->assertOk()->assertJsonPath('must_change_password', true);
        $this->assertNotNull(User::find($target->id));
    }
}
