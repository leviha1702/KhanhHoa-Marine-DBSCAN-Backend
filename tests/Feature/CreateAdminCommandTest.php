<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Triển khai Prod: khdb:create-admin tạo quản trị viên đầu tiên với mật khẩu tạm, bắt đổi mật khẩu. */
class CreateAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_admin_with_temporary_password_that_must_be_changed(): void
    {
        $this->assertSame(0, Artisan::call('khdb:create-admin', ['email' => ' Boss@Example.VN ', '--name' => 'Trưởng nhóm']));
        preg_match('/Mật khẩu tạm.*: (\S+)$/m', Artisan::output(), $m);
        $user = User::where('email', 'boss@example.vn')->firstOrFail();
        $this->assertSame('admin', $user->role);
        $this->assertTrue($user->is_active);
        $this->assertTrue(Hash::check($m[1], $user->password));
        $this->assertTrue($user->mustChangePassword());
        $this->assertDatabaseHas('audit_logs', ['action' => 'user.create', 'target_id' => $user->id]);

        $this->assertSame(1, Artisan::call('khdb:create-admin', ['email' => 'boss@example.vn']));
        $this->assertStringContainsString('Email đã được dùng', Artisan::output());
        $this->assertSame(1, Artisan::call('khdb:create-admin', ['email' => 'khong-phai-email']));
        $this->assertSame(1, User::count());
    }
}
