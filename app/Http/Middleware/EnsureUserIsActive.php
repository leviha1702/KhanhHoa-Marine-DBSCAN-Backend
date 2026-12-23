<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * F1.4: tài khoản bị khóa thì phiên đang mở bị hủy ngay ở yêu cầu kế tiếp.
 * F1.4 (BUG-R2-03, R2-12): phiên cookie đăng nhập trước lần xóa/khóa tài khoản bị hủy, kể cả khi tài khoản đã được khôi phục/mở khóa.
 * F1.7 bước 4 (BUG-R1-03): tài khoản đang bị bắt đổi mật khẩu chỉ gọi được các API tài khoản cần để đổi mật khẩu.
 */
class EnsureUserIsActive
{
    /** Route vẫn dùng được khi còn cờ bắt đổi mật khẩu. */
    private const ALLOWED_WHILE_MUST_CHANGE = ['api/v1/auth/me', 'api/v1/auth/logout', 'api/v1/auth/change-password'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && ! $user->is_active) {
            $token = $user->currentAccessToken();
            if ($token && method_exists($token, 'delete')) {
                $token->delete();
            }
            if ($request->hasSession()) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return response()->json(['message' => 'Tài khoản đã bị khóa. Liên hệ quản trị viên.'], 401);
        }
        if ($user && self::sessionRevoked($request, $user)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['message' => 'Phiên đăng nhập đã bị hủy. Vui lòng đăng nhập lại.'], 401);
        }
        if ($user && ! $request->is(...self::ALLOWED_WHILE_MUST_CHANGE) && $user->mustChangePassword()) {
            return response()->json(['message' => 'Cần đổi mật khẩu trước khi dùng hệ thống.', 'code' => 'must_change_password'], 403);
        }

        return $next($request);
    }

    /** Chỉ xét phiên cookie (đăng nhập qua web guard); token Bearer bị xóa trực tiếp khi xóa/khóa. */
    public static function sessionRevoked(Request $request, User $user): bool
    {
        if (! $request->hasSession() || Auth::guard('web')->id() !== $user->id) {
            return false;
        }
        $revokedAt = $user->sessionsRevokedAt();

        return $revokedAt !== null && (int) $request->session()->get('auth_at', 0) < $revokedAt;
    }
}
