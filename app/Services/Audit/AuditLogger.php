<?php

namespace App\Services\Audit;

use App\Models\AuditLog;

/** Ghi nhật ký nghiệp vụ (F1.6, mục 10.3): đăng nhập, nhập/xóa dữ liệu, tài khoản, mạng lưới. */
class AuditLogger
{
    public static function log(int $userId, string $action, ?string $targetType = null, ?int $targetId = null): void
    {
        AuditLog::create([
            'user_id' => $userId,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
        ]);
    }
}
