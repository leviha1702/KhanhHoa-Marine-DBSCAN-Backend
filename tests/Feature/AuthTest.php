<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** F1.1 đăng nhập + khóa tạm, F1.2 đăng xuất, F1.3 đổi mật khẩu. */
class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_by_session_returns_user_and_writes_audit_log(): void
    {
        $u = $this->makeUser('admin', ['email' => 'a@khdb.test']);
        $this->withHeaders(self::SPA)->postJson('/api/v1/auth/login', ['email' => 'A@khdb.test ', 'password' => 'Secret@123'])
            ->assertOk()->assertJsonPath('email', 'a@khdb.test')->assertJsonPath('role', 'admin')->assertJsonMissingPath('password');
        $this->withHeaders(self::SPA)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('id', $u->id);
        $this->assertDatabaseHas('audit_logs', ['user_id' => $u->id, 'action' => 'auth.login']);
    }

    public function test_session_endpoint_is_public_and_never_401(): void
    {
        $this->withHeaders(self::SPA)->getJson('/api/v1/auth/session')->assertOk()
            ->assertExactJson(['authenticated' => false, 'user' => null]);
        $u = $this->makeUser('viewer', ['email' => 'v@khdb.test']);
        $this->withHeaders(self::SPA)->postJson('/api/v1/auth/login', ['email' => 'v@khdb.test', 'password' => 'Secret@123'])->assertOk();
        $this->withHeaders(self::SPA)->getJson('/api/v1/auth/session')->assertOk()
            ->assertJsonPath('authenticated', true)->assertJsonPath('user.id', $u->id)->assertJsonPath('user.role', 'viewer');
        $u->update(['is_active' => false]);
        $this->app['auth']->forgetGuards();
        $this->withHeaders(self::SPA)->getJson('/api/v1/auth/session')->assertOk()->assertJsonPath('authenticated', false);
    }

    public function test_wrong_password_gives_generic_message_and_locks_after_five_attempts(): void
    {
        $u = $this->makeUser('researcher', ['email' => 'r@khdb.test']);
        for ($i = 1; $i <= 4; $i++) {
            $this->withHeaders(self::SPA)->postJson('/api/v1/auth/login', ['email' => 'r@khdb.test', 'password' => 'sai'])
                ->assertStatus(422)->assertJsonPath('message', 'Email hoặc mật khẩu không đúng.');
        }
        $this->withHeaders(self::SPA)->postJson('/api/v1/auth/login', ['email' => 'r@khdb.test', 'password' => 'sai'])->assertStatus(429);
        $this->assertTrue($u->fresh()->isLocked());
        $this->assertEqualsWithDelta(15, now()->diffInMinutes($u->fresh()->locked_until), 1);
        // Đúng mật khẩu khi đang khóa vẫn bị từ chối
        $this->withHeaders(self::SPA)->postJson('/api/v1/auth/login', ['email' => 'r@khdb.test', 'password' => 'Secret@123'])->assertStatus(429);
        $this->travel(16)->minutes();
        $this->withHeaders(self::SPA)->postJson('/api/v1/auth/login', ['email' => 'r@khdb.test', 'password' => 'Secret@123'])->assertOk();
        $this->assertNull($u->fresh()->locked_until);
    }

    public function test_unknown_email_gets_same_generic_error(): void
    {
        $this->withHeaders(self::SPA)->postJson('/api/v1/auth/login', ['email' => 'khong-co@khdb.test', 'password' => 'x'])
            ->assertStatus(422)->assertJsonPath('message', 'Email hoặc mật khẩu không đúng.');
    }

    public function test_deactivated_account_cannot_login(): void
    {
        $this->makeUser('researcher', ['email' => 'k@khdb.test', 'is_active' => false]);
        $this->withHeaders(self::SPA)->postJson('/api/v1/auth/login', ['email' => 'k@khdb.test', 'password' => 'Secret@123'])
            ->assertStatus(403)->assertJsonPath('message', 'Tài khoản đã bị khóa. Liên hệ quản trị viên.');
    }

    public function test_logout_ends_session(): void
    {
        $this->makeUser('researcher', ['email' => 'l@khdb.test']);
        $this->withHeaders(self::SPA)->postJson('/api/v1/auth/login', ['email' => 'l@khdb.test', 'password' => 'Secret@123'])->assertOk();
        $this->withHeaders(self::SPA)->postJson('/api/v1/auth/logout')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(self::SPA)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->assertSame(1, AuditLog::where('action', 'auth.logout')->count());
    }

    public function test_bearer_token_flow_for_swagger(): void
    {
        $this->makeUser('admin', ['email' => 't@khdb.test']);
        $token = $this->postJson('/api/v1/auth/token', ['email' => 't@khdb.test', 'password' => 'Secret@123'])->assertOk()->json('token');
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('email', 't@khdb.test');
        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(401);
    }

    public function test_session_login_without_spa_origin_is_rejected_with_hint(): void
    {
        $this->makeUser('admin', ['email' => 's@khdb.test']);
        $this->postJson('/api/v1/auth/login', ['email' => 's@khdb.test', 'password' => 'Secret@123'])->assertStatus(400);
    }

    public function test_change_password_validates_and_requires_relogin(): void
    {
        $u = $this->makeUser('researcher', ['email' => 'c@khdb.test']);
        $token = $u->createToken('t')->plainTextToken;
        $this->actingAs($u, 'sanctum');
        $this->postJson('/api/v1/auth/change-password', ['current_password' => 'sai', 'password' => 'NewPass@1', 'password_confirmation' => 'NewPass@1'])
            ->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->postJson('/api/v1/auth/change-password', ['current_password' => 'Secret@123', 'password' => 'ngan', 'password_confirmation' => 'ngan'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/v1/auth/change-password', ['current_password' => 'Secret@123', 'password' => 'NewPass@1', 'password_confirmation' => 'Khac@1234'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/v1/auth/change-password', ['current_password' => 'Secret@123', 'password' => 'NewPass@1', 'password_confirmation' => 'NewPass@1'])
            ->assertOk()->assertJsonPath('relogin', true);
        $this->assertSame(0, $u->tokens()->count(), 'mọi token cũ bị hủy');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('NewPass@1', User::find($u->id)->password));
    }

    public function test_locked_by_admin_kills_existing_token_on_next_request(): void
    {
        $u = $this->makeUser('researcher');
        $token = $u->createToken('t')->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk();
        $u->update(['is_active' => false]);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertStatus(401);
        $this->assertSame(0, $u->tokens()->count());
    }
}
