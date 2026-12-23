<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureUserIsActive;
use App\Models\User;
use App\Services\Auth\LoginService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Lỗi kiểm thử 7 tầng vòng 2 (docs/02-ky-thuat/2026-12-20-kiem-thu-7-tang-vong-2.md). */
class Round2FixesTest extends TestCase
{
    use RefreshDatabase;

    /** BUG-R2-02: với chi phí bcrypt thật (12), email không có tài khoản không băm thêm lần nào (không Hash::make mỗi request). */
    public function test_unknown_email_login_does_not_hash_a_new_password_at_production_cost(): void
    {
        config(['hashing.bcrypt.rounds' => 12]);
        Hash::spy();

        try {
            app(LoginService::class)->attempt('khong-co-r2@khdb.test', 'sai-mat-khau');
            $this->fail('Đăng nhập sai phải ném lỗi 422');
        } catch (HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
        }

        Hash::shouldNotHaveReceived('make');
        Hash::shouldHaveReceived('check')->once();
    }

    private function sessionRequest(User $user, int $authAt): Request
    {
        $session = app('session')->driver();
        $session->start();
        $session->put('auth_at', $authAt);
        $request = Request::create('/api/v1/auth/me');
        $request->setLaravelSession($session);
        Auth::guard('web')->setUser($user);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function runMiddleware(Request $request): int
    {
        return (new EnsureUserIsActive)->handle($request, fn () => response()->json(['ok' => true]))->getStatusCode();
    }

    /** BUG-R2-03: phiên cookie đăng nhập trước khi xóa tài khoản không dùng lại được sau khi khôi phục. */
    public function test_session_from_before_delete_is_revoked_after_restore(): void
    {
        $this->actingAsRole('admin');
        $victim = $this->makeUser();
        $before = now()->subMinute()->getTimestampMs();

        $this->deleteJson("/api/v1/users/{$victim->id}")->assertNoContent();
        $this->postJson("/api/v1/users/{$victim->id}/restore")->assertOk();

        $this->assertSame(401, $this->runMiddleware($this->sessionRequest($victim->fresh(), $before)));
        $this->assertTrue(Auth::guard('web')->guest(), 'phiên bị hủy phải đăng xuất web guard');
    }

    /** BUG-R2-12: khóa rồi mở khóa: phiên mở trước lúc khóa bị hủy, kể cả khi chưa gửi request nào trong lúc bị khóa. */
    public function test_session_from_before_lock_is_revoked_after_unlock(): void
    {
        $this->actingAsRole('admin');
        $victim = $this->makeUser();
        $before = now()->subMinute()->getTimestampMs();

        $this->patchJson("/api/v1/users/{$victim->id}", ['is_active' => false])->assertOk();
        $this->patchJson("/api/v1/users/{$victim->id}", ['is_active' => true])->assertOk();

        $this->assertSame(401, $this->runMiddleware($this->sessionRequest($victim->fresh(), $before)));
    }

    /** Đăng nhập lại sau khi bị hủy phiên thì dùng bình thường; tài khoản chưa từng bị hủy phiên không bị ảnh hưởng. */
    public function test_new_login_after_revoke_and_untouched_accounts_keep_working(): void
    {
        $victim = $this->makeUser();
        $other = $this->makeUser();
        $victim->revokeSessions();
        $this->travel(1)->seconds();

        $this->assertSame(200, $this->runMiddleware($this->sessionRequest($victim, now()->getTimestampMs())));
        $this->assertSame(200, $this->runMiddleware($this->sessionRequest($other, 0)));
    }

    public function test_feedback_limit_defaults_to_five_and_follows_config(): void
    {
        $this->assertSame(5, config('khdb.feedback_per_hour'));

        config(['khdb.feedback_per_hour' => 2]);
        $this->postJson('/api/v1/feedbacks', ['type' => 'question', 'content' => 'Câu hỏi một'])->assertCreated();
        $this->postJson('/api/v1/feedbacks', ['type' => 'question', 'content' => 'Câu hỏi hai'])->assertCreated();
        $this->postJson('/api/v1/feedbacks', ['type' => 'question', 'content' => 'Câu hỏi ba'])->assertStatus(429);
    }
}
