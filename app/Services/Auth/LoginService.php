<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

/**
 * F1.1: kiểm tra email + mật khẩu, khóa tạm 15 phút sau 5 lần sai liên tiếp.
 * Bộ đếm lần sai ở Redis (khdb:v1:rate_limit:login:{email}); thời điểm mở khóa ở users.locked_until.
 */
class LoginService
{
    public const MAX_ATTEMPTS = 5;

    public const LOCK_MINUTES = 15;

    public function attempt(string $email, string $password): User
    {
        $email = mb_strtolower(trim($email));
        $key = 'rate_limit:login:'.sha1($email);
        $user = User::where('email', $email)->first();

        if ($user?->isLocked()) {
            $minutes = max(1, (int) ceil(now()->diffInSeconds($user->locked_until) / 60));
            $this->fail(429, "Tài khoản đang bị khóa tạm. Thử lại sau {$minutes} phút.");
        }

        if (! $user || ! Hash::check($password, $user->password)) {
            $fails = (int) Cache::get($key, 0) + 1;
            Cache::put($key, $fails, now()->addMinutes(self::LOCK_MINUTES));
            if ($user && $fails >= self::MAX_ATTEMPTS) {
                $user->forceFill(['locked_until' => now()->addMinutes(self::LOCK_MINUTES)])->save();
                Cache::forget($key);
                AuditLogger::log($user->id, 'auth.locked', 'user', $user->id);
                $this->fail(429, 'Sai mật khẩu '.self::MAX_ATTEMPTS.' lần. Tài khoản bị khóa tạm '.self::LOCK_MINUTES.' phút.');
            }
            if ($user) {
                AuditLogger::log($user->id, 'auth.login_failed', 'user', $user->id);
            }
            $left = max(0, self::MAX_ATTEMPTS - $fails);
            $this->fail(422, 'Email hoặc mật khẩu không đúng.', ['email' => ["Còn {$left} lần thử trước khi bị khóa tạm."]]);
        }

        if (! $user->is_active) {
            $this->fail(403, 'Tài khoản đã bị khóa. Liên hệ quản trị viên.');
        }

        Cache::forget($key);
        if ($user->locked_until !== null) {
            $user->forceFill(['locked_until' => null])->save();
        }

        return $user;
    }

    /** @param array<string, list<string>>|null $errors */
    private function fail(int $status, string $message, ?array $errors = null): never
    {
        throw new HttpResponseException(response()->json(array_filter(['message' => $message, 'errors' => $errors]), $status));
    }
}
