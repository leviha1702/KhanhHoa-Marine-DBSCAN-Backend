<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\HasApiTokens;

/**
 * Tài khoản (ERD users). Vai trò: viewer (chỉ xem bản công bố), researcher, admin.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $role
 * @property bool $is_active
 * @property Carbon|null $locked_until
 * @property Carbon|null $deleted_at Xóa mềm (F1.4): ẩn khỏi danh sách, không đăng nhập được, khôi phục được.
 */
class User extends Authenticatable
{
    use HasApiTokens, SoftDeletes;

    public const ROLES = ['viewer', 'researcher', 'admin'];

    protected $fillable = ['name', 'email', 'password', 'role', 'is_active', 'locked_until'];

    protected $hidden = ['password'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'locked_until' => 'datetime',
        ];
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(AuditLog::class);
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    /** Cờ "bắt buộc đổi mật khẩu" (F1.7, G2): ERD không có cột nên lưu trong Redis, không hết hạn. */
    public static function mustChangeKey(int $id): string
    {
        return "user:{$id}:must_change_password";
    }

    public function mustChangePassword(): bool
    {
        return (bool) Cache::get(self::mustChangeKey($this->id), false);
    }

    /** BUG-R2-03, R2-12: mốc (ms) hủy mọi phiên cookie của tài khoản (xóa, khóa); phiên đăng nhập trước mốc bị đăng xuất. Redis, không hết hạn. */
    public static function sessionsRevokedKey(int $id): string
    {
        return "user:{$id}:sessions_revoked_at";
    }

    public function revokeSessions(): void
    {
        Cache::forever(self::sessionsRevokedKey($this->id), now()->getTimestampMs());
    }

    public function sessionsRevokedAt(): ?int
    {
        $at = Cache::get(self::sessionsRevokedKey($this->id));

        return $at === null ? null : (int) $at;
    }

    public function setMustChangePassword(bool $value): void
    {
        $value ? Cache::forever(self::mustChangeKey($this->id), true) : Cache::forget(self::mustChangeKey($this->id));
    }
}
