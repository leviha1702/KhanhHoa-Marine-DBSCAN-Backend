<?php

namespace Tests\a1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A1 · Kiểm thử 7 tầng vòng 2 · Tầng 1-2: bản sửa BUG-R1-03 (bắt đổi mật khẩu), BUG-R1-15 (401 trước 403), BUG-R1-14 (khóa ma).
 * Gọi API thật qua kernel HTTP (middleware, route, CSDL khdb_test_a1).
 */
class A1R2AuthFixesTest extends TestCase
{
    use RefreshDatabase;

    private function mustChange(string $role = 'researcher', array $attrs = []): User
    {
        $u = $this->makeUser($role, $attrs);
        $u->setMustChangePassword(true);

        return $u;
    }

    private function bearer(User $u): array
    {
        return ['Authorization' => 'Bearer '.$u->createToken('a1')->plainTextToken, 'Accept' => 'application/json'];
    }

    /** BUG-R1-03: còn cờ bắt đổi mật khẩu thì API nghiệp vụ trả 403 code=must_change_password. */
    public function test_must_change_user_is_blocked_from_business_api_with_code(): void
    {
        Sanctum::actingAs($this->mustChange('researcher'));

        foreach (['/api/v1/regions', '/api/v1/runs', '/api/v1/config-templates', '/api/v1/notifications'] as $url) {
            $this->getJson($url)->assertStatus(403)->assertJsonPath('code', 'must_change_password');
        }
        $this->postJson('/api/v1/runs', [])->assertStatus(403)->assertJsonPath('code', 'must_change_password');
    }

    /** BUG-R1-03: quản trị viên bị bắt đổi mật khẩu cũng bị chặn ở trang quản trị (403 có code, không phải 403 sai vai trò). */
    public function test_must_change_admin_is_blocked_from_admin_api_with_code(): void
    {
        Sanctum::actingAs($this->mustChange('admin'));

        $this->getJson('/api/v1/users')->assertStatus(403)->assertJsonPath('code', 'must_change_password');
        $this->getJson('/api/v1/audit-logs')->assertStatus(403)->assertJsonPath('code', 'must_change_password');
    }

    /** BUG-R1-03: auth/me và auth/logout vẫn dùng được để giao diện chuyển sang trang đổi mật khẩu. */
    public function test_must_change_user_can_still_call_me_and_logout(): void
    {
        $u = $this->mustChange('researcher');
        $h = $this->bearer($u);

        $this->getJson('/api/v1/auth/me', $h)->assertOk()->assertJsonPath('must_change_password', true)->assertJsonPath('id', $u->id);
        $this->postJson('/api/v1/auth/logout', [], $h)->assertOk();
    }

    /** BUG-R1-03: đổi mật khẩu được, sau đó cờ xóa và API nghiệp vụ mở lại. */
    public function test_must_change_user_changes_password_then_api_opens(): void
    {
        $u = $this->mustChange('researcher', ['password' => 'Temp@12345']);
        $h = $this->bearer($u);

        $this->postJson('/api/v1/auth/change-password', ['current_password' => 'Temp@12345', 'password' => 'NewPass@2026', 'password_confirmation' => 'NewPass@2026'], $h)
            ->assertOk();
        $this->assertFalse($u->fresh()->mustChangePassword());
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $u->id)->count(), 'đổi mật khẩu phải thu hồi token cũ');

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/regions', $this->bearer($u->fresh()))->assertOk();
    }

    /** BUG-R1-03: người dùng bình thường không bị ảnh hưởng (không cờ → 200). */
    public function test_user_without_flag_is_not_blocked(): void
    {
        $this->actingAsRole('researcher');

        $this->getJson('/api/v1/regions')->assertOk();
    }

    /** BUG-R1-15: chưa đăng nhập gọi route có can: nhận 401 (không phải 403). */
    public function test_unauthenticated_request_to_protected_route_gets_401(): void
    {
        foreach (['/api/v1/users', '/api/v1/regions', '/api/v1/audit-logs'] as $url) {
            $this->getJson($url)->assertStatus(401);
        }
    }

    /**
     * BUG-R1-15: tài khoản bị khóa (is_active=false) gọi route mà vai trò của họ không có quyền vẫn nhận 401 và token bị hủy
     * (EnsureUserIsActive chạy trước Authorize), không phải 403 rồi giữ token.
     */
    public function test_deactivated_user_on_forbidden_route_gets_401_and_token_revoked(): void
    {
        $u = $this->makeUser('researcher');
        $h = $this->bearer($u);
        $this->getJson('/api/v1/regions', $h)->assertOk();
        $u->forceFill(['is_active' => false])->save();
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/v1/users', $h)->assertStatus(401);
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $u->id)->count());
    }

    /** BUG-R1-15: tài khoản bị khóa mà còn cờ bắt đổi mật khẩu: ưu tiên 401 khóa tài khoản. */
    public function test_deactivated_and_must_change_user_gets_401_not_403(): void
    {
        $u = $this->mustChange('researcher');
        $u->forceFill(['is_active' => false])->save();
        Sanctum::actingAs($u);

        $this->getJson('/api/v1/regions')->assertStatus(401);
    }

    /** BUG-R1-14: email không tồn tại bị "khóa ma" 15 phút ở cache, đúng như email có thật (cùng mã, cùng thông báo). */
    public function test_ghost_lock_for_unknown_email_blocks_and_expires(): void
    {
        $email = 'ma-'.uniqid().'@khdb.test';
        for ($i = 1; $i <= 5; $i++) {
            $last = $this->withHeaders(self::SPA)->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'sai']);
        }
        $last->assertStatus(429);
        $this->assertNotNull(Cache::get('login_lock:'.sha1($email)), 'khóa ma phải nằm ở login_lock:{sha1(email)}');

        $this->withHeaders(self::SPA)->postJson('/api/v1/auth/login', ['email' => strtoupper($email), 'password' => 'sai'])
            ->assertStatus(429)->assertJsonPath('message', 'Tài khoản đang bị khóa tạm. Thử lại sau 15 phút.');

        $this->travel(16)->minutes();
        $this->withHeaders(self::SPA)->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'sai'])->assertStatus(422);
    }

    /** BUG-R1-14: email có thật bị khóa vẫn khóa theo users.locked_until; sau khóa đăng nhập đúng mật khẩu mới được. */
    public function test_real_user_lock_then_unlock_after_15_minutes(): void
    {
        $u = $this->makeUser('researcher', ['password' => 'Secret@123']);
        for ($i = 1; $i <= 5; $i++) {
            $this->withHeaders(self::SPA)->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => 'sai']);
        }
        $this->assertNotNull($u->fresh()->locked_until);
        $this->withHeaders(self::SPA)->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => 'Secret@123'])->assertStatus(429);
        $this->assertNull(Cache::get('login_lock:'.sha1($u->email)), 'email có thật không dùng khóa ma');

        $this->travel(16)->minutes();
        $this->withHeaders(self::SPA)->postJson('/api/v1/auth/login', ['email' => $u->email, 'password' => 'Secret@123'])->assertOk();
        $this->assertNull($u->fresh()->locked_until);
    }
}
