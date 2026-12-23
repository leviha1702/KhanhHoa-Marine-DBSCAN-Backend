<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;

/**
 * F1.1: kiểm tra email + mật khẩu, khóa tạm 15 phút sau 5 lần sai liên tiếp.
 * Bộ đếm lần sai ở Redis (khdb:v1:rate_limit:login:{email}); thời điểm mở khóa ở users.locked_until.
 * BUG-R1-14: email không có tài khoản đi đúng cùng đường (đếm lần sai, "khóa" 15 phút ở Redis login_lock:{email},
 * kiểm một hash giả) để mã trả về, thông báo và thời gian phản hồi không lộ email nào đã đăng ký.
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
        $ghostLock = 'login_lock:'.sha1($email);
        $lockedUntil = $user ? ($user->isLocked() ? $user->locked_until : null) : $this->ghostLockedUntil($ghostLock);

        if ($lockedUntil !== null) {
            $minutes = max(1, (int) ceil(now()->diffInSeconds($lockedUntil) / 60));
            $this->fail(429, "Tài khoản đang bị khóa tạm. Thử lại sau {$minutes} phút.");
        }

        $passwordOk = Hash::check($password, $user ? $user->password : self::dummyHash());
        if (! $user || ! $passwordOk) {
            $fails = (int) Cache::get($key, 0) + 1;
            Cache::put($key, $fails, now()->addMinutes(self::LOCK_MINUTES));
            if ($fails >= self::MAX_ATTEMPTS) {
                $until = now()->addMinutes(self::LOCK_MINUTES);
                if ($user) {
                    $user->forceFill(['locked_until' => $until])->save();
                    AuditLogger::log($user->id, 'auth.locked', 'user', $user->id);
                } else {
                    Cache::put($ghostLock, $until->getTimestamp(), $until);
                }
                Cache::forget($key);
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

    private function ghostLockedUntil(string $key): ?Carbon
    {
        $ts = Cache::get($key);

        return $ts && $ts > now()->getTimestamp() ? Carbon::createFromTimestamp($ts) : null;
    }

    /**
     * Băm bcrypt của một chuỗi ngẫu nhiên đã bỏ (không phải bí mật), chi phí 12 như mật khẩu thật.
     * BUG-R2-02: PHP-FPM không giữ biến static giữa các request nên Hash::make mỗi lần làm email không có tài khoản chậm gấp đôi.
     */
    private const DUMMY_HASH_COST_12 = '$2y$12$DWupI7o3lYmsVO.4S49gCeFF6UIS6RdbsExyBXxAQCpEy4NF1Mzfm';

    /** Cùng chi phí với mật khẩu thật; chi phí khác 12 (môi trường test) thì tạo một lần mỗi tiến trình. */
    private static function dummyHash(): string
    {
        static $hash = null;
        if ((int) config('hashing.bcrypt.rounds', 12) === 12) {
            return self::DUMMY_HASH_COST_12;
        }

        return $hash ??= Hash::make(bin2hex(random_bytes(16)));
    }

    /** @param array<string, list<string>>|null $errors */
    private function fail(int $status, string $message, ?array $errors = null): never
    {
        throw new HttpResponseException(response()->json(array_filter(['message' => $message, 'errors' => $errors]), $status));
    }
}
