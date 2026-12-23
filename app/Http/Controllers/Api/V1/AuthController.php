<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Resources\UserResource;
use App\Services\Audit\AuditLogger;
use App\Services\Auth\LoginService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use OpenApi\Attributes as OA;

/** F1.1 đăng nhập, F1.2 đăng xuất, F1.3 đổi mật khẩu. */
class AuthController extends Controller
{
    public function __construct(private readonly LoginService $login) {}

    #[OA\Post(path: '/api/v1/auth/login', summary: 'Đăng nhập bằng cookie phiên (giao diện React)', tags: ['Xác thực'],
        description: 'Chỉ dùng từ giao diện cùng origin (cần GET /sanctum/csrf-cookie trước). Swagger dùng /auth/token.',
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['email', 'password'], properties: [
            new OA\Property(property: 'email', type: 'string', example: 'admin@khdb.test'),
            new OA\Property(property: 'password', type: 'string'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'Thông tin người dùng', content: new OA\JsonContent(ref: '#/components/schemas/User')),
            new OA\Response(response: 422, description: 'Sai email/mật khẩu', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
            new OA\Response(response: 429, description: 'Khóa tạm 15 phút sau 5 lần sai'),
            new OA\Response(response: 403, description: 'Tài khoản đã bị khóa'),
        ])]
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'max:191'], 'password' => ['required', 'string', 'max:255']]);
        if (! $request->hasSession()) {
            return response()->json(['message' => 'Đăng nhập bằng phiên chỉ dùng từ giao diện web. Công cụ API/Swagger dùng POST /api/v1/auth/token.'], 400);
        }
        $user = $this->login->attempt($data['email'], $data['password']);
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put('auth_at', now()->getTimestampMs()); // so với mốc hủy phiên (EnsureUserIsActive)
        AuditLogger::log($user->id, 'auth.login', 'user', $user->id);

        return response()->json(new UserResource($user));
    }

    #[OA\Post(path: '/api/v1/auth/token', summary: 'Cấp token Bearer cho Swagger/công cụ (chỉ bật ở dev)', tags: ['Xác thực'],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['email', 'password'], properties: [
            new OA\Property(property: 'email', type: 'string', example: 'admin@khdb.test'),
            new OA\Property(property: 'password', type: 'string', example: 'Admin@12345'),
        ])),
        responses: [
            new OA\Response(response: 200, description: 'Token', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'token', type: 'string'), new OA\Property(property: 'token_type', type: 'string', example: 'Bearer'),
                new OA\Property(property: 'user', ref: '#/components/schemas/User'),
            ])),
            new OA\Response(response: 422, description: 'Sai email/mật khẩu'),
            new OA\Response(response: 429, description: 'Khóa tạm'),
        ])]
    public function token(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'max:191'], 'password' => ['required', 'string', 'max:255']]);
        $user = $this->login->attempt($data['email'], $data['password']);
        $token = $user->createToken('swagger', ['*'], now()->addHours(8))->plainTextToken;
        AuditLogger::log($user->id, 'auth.token', 'user', $user->id);

        return response()->json(['token' => $token, 'token_type' => 'Bearer', 'user' => new UserResource($user)]);
    }

    #[OA\Post(path: '/api/v1/auth/logout', summary: 'Đăng xuất', tags: ['Xác thực'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 401, description: 'Chưa đăng nhập')])]
    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        AuditLogger::log($user->id, 'auth.logout', 'user', $user->id);
        $token = $user->currentAccessToken();
        if ($token && method_exists($token, 'delete')) {
            $token->delete();
        }
        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['ok' => true]);
    }

    #[OA\Get(path: '/api/v1/auth/session', summary: 'Trạng thái phiên (công khai, luôn 200)', tags: ['Xác thực'],
        description: 'Giao diện gọi khi khởi động để biết đã đăng nhập chưa mà không sinh lỗi 401 trên Console. Tài khoản bị khóa coi như chưa đăng nhập.',
        responses: [new OA\Response(response: 200, description: '{authenticated: bool, user: User|null}')])]
    public function session(Request $request): JsonResponse
    {
        $user = Auth::guard('sanctum')->user();
        // BUG-R3-A2-5: phiên đã bị thu hồi (khóa, xóa, đổi mật khẩu) thì báo chưa đăng nhập, như các API cần đăng nhập
        $active = $user && $user->is_active && ! EnsureUserIsActive::sessionRevoked($request, $user);

        return response()->json(['authenticated' => (bool) $active, 'user' => $active ? new UserResource($user) : null]);
    }

    #[OA\Get(path: '/api/v1/auth/me', summary: 'Người dùng hiện tại', tags: ['Xác thực'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/User')), new OA\Response(response: 401, description: 'Chưa đăng nhập')])]
    public function me(Request $request): JsonResponse
    {
        return response()->json(new UserResource($request->user()));
    }

    #[OA\Post(path: '/api/v1/auth/change-password', summary: 'Đổi mật khẩu của chính mình', tags: ['Xác thực'], security: [['bearerAuth' => []]],
        description: 'Kiểm mật khẩu cũ, mật khẩu mới ≥ 8 ký tự và khớp xác nhận. Thành công thì hủy mọi phiên/token, phải đăng nhập lại.',
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['current_password', 'password', 'password_confirmation'], properties: [
            new OA\Property(property: 'current_password', type: 'string'),
            new OA\Property(property: 'password', type: 'string'),
            new OA\Property(property: 'password_confirmation', type: 'string'),
        ])),
        responses: [new OA\Response(response: 200, description: 'OK, cần đăng nhập lại'), new OA\Response(response: 422, description: 'Sai mật khẩu cũ / mật khẩu mới chưa hợp lệ')])]
    public function changePassword(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', Password::min(8), 'max:255', 'different:current_password'],
        ], [
            'password.confirmed' => 'Xác nhận mật khẩu không khớp.',
            'password.different' => 'Mật khẩu mới phải khác mật khẩu hiện tại.',
        ]);
        if (! Hash::check($data['current_password'], $user->password)) {
            return response()->json(['message' => 'Mật khẩu hiện tại không đúng.', 'errors' => ['current_password' => ['Mật khẩu hiện tại không đúng.']]], 422);
        }

        $user->forceFill(['password' => $data['password']])->save();
        $user->setMustChangePassword(false);
        $user->tokens()->delete();
        AuditLogger::log($user->id, 'auth.change_password', 'user', $user->id);
        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['ok' => true, 'relogin' => true]);
    }
}
