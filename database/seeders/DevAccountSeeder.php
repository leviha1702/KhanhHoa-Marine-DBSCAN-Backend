<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/** Tài khoản thử cho môi trường dev, mỗi vai trò một tài khoản. Chạy lại nhiều lần không tạo trùng. */
class DevAccountSeeder extends Seeder
{
    public const ACCOUNTS = [
        'admin' => ['name' => 'Quản trị viên thử', 'email' => 'admin@khdb.test'],
        'researcher' => ['name' => 'Nhà nghiên cứu thử', 'email' => 'researcher@khdb.test'],
        'viewer' => ['name' => 'Người xem thử', 'email' => 'viewer@khdb.test'],
    ];

    public function run(): void
    {
        foreach (self::ACCOUNTS as $role => $a) {
            $password = config("khdb.seed.{$role}");
            if (! $password) {
                throw new RuntimeException("Thiếu SEED_".strtoupper($role).'_PASSWORD trong .env');
            }
            $user = User::firstOrNew(['email' => $a['email']]);
            $user->fill(['name' => $a['name'], 'role' => $role, 'is_active' => true, 'locked_until' => null]);
            if (! $user->exists) {
                $user->password = $password;
            }
            $user->save();
            $user->setMustChangePassword(false);
        }
    }
}
