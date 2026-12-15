<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Tạo quản trị viên đầu tiên khi triển khai (Prod không chạy DevAccountSeeder).
 * Mật khẩu tạm sinh ngẫu nhiên, in ra một lần; lần đăng nhập đầu phải đổi mật khẩu.
 */
class CreateAdmin extends Command
{
    protected $signature = 'khdb:create-admin {email} {--name=Quản trị viên}';

    protected $description = 'Tạo tài khoản quản trị viên, in mật khẩu tạm một lần';

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $v = Validator::make(['email' => $email, 'name' => $this->option('name')], [
            'email' => ['required', 'email', 'max:191', 'unique:users,email'],
            'name' => ['required', 'string', 'max:100'],
        ], ['email.unique' => 'Email đã được dùng.']);
        if ($v->fails()) {
            $this->error($v->errors()->first());

            return self::FAILURE;
        }
        $temporary = 'Tmp-'.Str::password(12, symbols: false).'!';
        $user = User::create(['name' => trim($this->option('name')), 'email' => $email, 'role' => 'admin', 'password' => $temporary, 'is_active' => true]);
        $user->setMustChangePassword(true);
        AuditLogger::log($user->id, 'user.create', 'user', $user->id); // tạo từ dòng lệnh: ghi chính tài khoản là người tạo
        $this->info("Đã tạo quản trị viên #{$user->id} {$email}.");
        $this->line("Mật khẩu tạm (chỉ hiện lần này, đổi ngay khi đăng nhập): {$temporary}");

        return self::SUCCESS;
    }
}
