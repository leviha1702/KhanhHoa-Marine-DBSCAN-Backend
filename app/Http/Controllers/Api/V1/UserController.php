<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use OpenApi\Attributes as OA;

/** F1.4 quản lý tài khoản, F1.5 phân quyền. Không xóa cứng: xóa mềm (deleted_at) để giữ người thực hiện của lần chạy, nhật ký. */
class UserController extends Controller
{
    #[OA\Get(path: '/api/v1/users', summary: 'Danh sách tài khoản (tìm theo tên, email; lọc vai trò, trạng thái)', tags: ['Tài khoản'], security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'search', in: 'query', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'role', in: 'query', schema: new OA\Schema(type: 'string', enum: ['viewer', 'researcher', 'admin'])),
            new OA\Parameter(name: 'status', in: 'query', description: 'deleted: chỉ tài khoản đã xóa mềm', schema: new OA\Schema(type: 'string', enum: ['active', 'locked', 'deleted'])),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: 'Trang {data,total,page,per_page}'), new OA\Response(response: 403, description: 'Không phải admin')])]
    public function index(Request $request): JsonResponse
    {
        $q = ($request->query('status') === 'deleted' ? User::onlyTrashed() : User::query())->orderBy('id');
        if ($s = trim((string) $request->query('search'))) {
            $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('email', 'like', '%'.mb_strtolower($s).'%'));
        }
        if (in_array($request->query('role'), User::ROLES, true)) {
            $q->where('role', $request->query('role'));
        }
        if ($request->query('status') === 'active') {
            $q->where('is_active', true);
        } elseif ($request->query('status') === 'locked') {
            $q->where('is_active', false);
        }

        return Paginated::json($q, $request, fn (User $u) => new UserResource($u));
    }

    #[OA\Get(path: '/api/v1/users/{id}', summary: 'Chi tiết tài khoản', tags: ['Tài khoản'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/User')), new OA\Response(response: 404, description: 'Không tìm thấy')])]
    public function show(User $user): JsonResponse
    {
        return response()->json(new UserResource($user));
    }

    #[OA\Post(path: '/api/v1/users', summary: 'Thêm tài khoản (mật khẩu tạm, bắt đổi ở lần đăng nhập đầu)', tags: ['Tài khoản'], security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['name', 'email', 'role'], properties: [
            new OA\Property(property: 'name', type: 'string'), new OA\Property(property: 'email', type: 'string'),
            new OA\Property(property: 'role', type: 'string', enum: ['viewer', 'researcher', 'admin']),
            new OA\Property(property: 'password', type: 'string', description: 'Bỏ trống để hệ thống sinh mật khẩu tạm'),
        ])),
        responses: [new OA\Response(response: 201, description: '{user, temporary_password}'), new OA\Response(response: 422, description: 'Email trùng / dữ liệu sai')])]
    public function store(Request $request): JsonResponse
    {
        $data = $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))])->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:191', Rule::unique('users', 'email')],
            'role' => ['required', Rule::in(User::ROLES)],
            'password' => ['nullable', 'string', Password::min(8), 'max:255'],
        ], ['email.unique' => $this->emailTakenMessage($request->input('email'))]);
        $temporary = $data['password'] ?? $this->temporaryPassword();
        $user = User::create(['name' => trim($data['name']), 'email' => $data['email'], 'role' => $data['role'], 'password' => $temporary, 'is_active' => true]);
        $user->setMustChangePassword(true);
        AuditLogger::log($request->user()->id, 'user.create', 'user', $user->id);

        return response()->json(['user' => new UserResource($user), 'temporary_password' => $temporary], 201);
    }

    #[OA\Patch(path: '/api/v1/users/{id}', summary: 'Sửa họ tên, email; khóa/mở khóa; gán vai trò (F1.5); unlock=true gỡ khóa tạm', tags: ['Tài khoản'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(content: new OA\JsonContent(properties: [
            new OA\Property(property: 'name', type: 'string'), new OA\Property(property: 'email', type: 'string'),
            new OA\Property(property: 'role', type: 'string', enum: ['viewer', 'researcher', 'admin']),
            new OA\Property(property: 'is_active', type: 'boolean'), new OA\Property(property: 'unlock', type: 'boolean'),
        ])),
        responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 422, description: 'Vi phạm ràng buộc (tự khóa, hết admin, email trùng)')])]
    public function update(Request $request, User $user): JsonResponse
    {
        if ($request->has('email')) {
            $request->merge(['email' => mb_strtolower(trim((string) $request->input('email')))]);
        }
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'email' => ['sometimes', 'required', 'email', 'max:191', Rule::unique('users', 'email')->ignore($user->id)],
            'role' => ['sometimes', Rule::in(User::ROLES)],
            'is_active' => ['sometimes', 'boolean'],
            'unlock' => ['sometimes', 'boolean'],
        ], ['email.unique' => $this->emailTakenMessage($request->input('email'))]);
        $me = $request->user();

        $deactivate = array_key_exists('is_active', $data) && ! $data['is_active'];
        $demote = isset($data['role']) && $data['role'] !== 'admin';
        if ($user->id === $me->id && ($deactivate || $demote)) {
            return $this->reject('Không tự khóa hoặc tự hạ quyền tài khoản đang đăng nhập.');
        }
        if ($user->role === 'admin' && $user->is_active && ($deactivate || $demote)
            && User::where('role', 'admin')->where('is_active', true)->count() <= 1) {
            return $this->reject('Hệ thống phải còn ít nhất một quản trị viên đang hoạt động.');
        }

        $actions = [];
        if (isset($data['role']) && $data['role'] !== $user->role) {
            $actions[] = 'user.role';
        }
        if (array_key_exists('is_active', $data) && $data['is_active'] !== $user->is_active) {
            $actions[] = $data['is_active'] ? 'user.unlock' : 'user.lock';
        }
        if (! empty($data['unlock'])) {
            $user->locked_until = null;
            $actions[] = 'user.unlock_temp';
        }
        $user->fill(array_intersect_key($data, array_flip(['name', 'email', 'role', 'is_active'])));
        if ($user->isDirty(['name', 'email'])) {
            $actions[] = 'user.update';
        }
        $user->save();
        if ($deactivate) {
            $user->tokens()->delete();
            $user->revokeSessions();
        }
        foreach ($actions ?: ['user.update'] as $a) {
            AuditLogger::log($me->id, $a, 'user', $user->id);
        }

        return response()->json(new UserResource($user));
    }

    #[OA\Post(path: '/api/v1/users/{id}/reset-password', summary: 'F1.7 đặt lại mật khẩu tạm (hiện một lần), hủy mọi phiên, bắt đổi ở lần đăng nhập sau', tags: ['Tài khoản'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: '{temporary_password}'), new OA\Response(response: 422, description: 'Đặt lại mật khẩu của chính mình (dùng F1.3)')])]
    public function resetPassword(Request $request, User $user): JsonResponse
    {
        if ($user->id === $request->user()->id) {
            return $this->reject('Đổi mật khẩu của chính bạn ở trang Đổi mật khẩu (F1.3).');
        }
        $temporary = $this->temporaryPassword();
        // Đổi mật khẩu làm AuthenticateSession (Sanctum) đăng xuất mọi phiên cookie; token Bearer xóa riêng.
        $user->forceFill(['password' => $temporary])->save();
        $user->tokens()->delete();
        $user->setMustChangePassword(true);
        AuditLogger::log($request->user()->id, 'user.reset_password', 'user', $user->id);

        return response()->json(['temporary_password' => $temporary, 'user' => new UserResource($user->fresh())]);
    }

    #[OA\Delete(path: '/api/v1/users/{id}', summary: 'Xóa mềm tài khoản: ẩn khỏi danh sách, hủy mọi phiên, không đăng nhập được; giữ lịch sử, khôi phục được', tags: ['Tài khoản'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 204, description: 'Đã xóa mềm'), new OA\Response(response: 422, description: 'Tự xóa chính mình / xóa quản trị viên hoạt động cuối cùng')])]
    public function destroy(Request $request, User $user): JsonResponse
    {
        if ($user->id === $request->user()->id) {
            return $this->reject('Không tự xóa tài khoản đang đăng nhập.');
        }
        if ($user->role === 'admin' && $user->is_active
            && User::where('role', 'admin')->where('is_active', true)->count() <= 1) {
            return $this->reject('Hệ thống phải còn ít nhất một quản trị viên đang hoạt động.');
        }
        $user->tokens()->delete();
        $user->revokeSessions();
        $user->delete();
        AuditLogger::log($request->user()->id, 'user.delete', 'user', $user->id);

        return response()->json(null, 204);
    }

    #[OA\Post(path: '/api/v1/users/{id}/restore', summary: 'Khôi phục tài khoản đã xóa mềm (giữ vai trò, trạng thái khóa như trước khi xóa)', tags: ['Tài khoản'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/User')), new OA\Response(response: 422, description: 'Tài khoản chưa bị xóa')])]
    public function restore(Request $request, User $user): JsonResponse
    {
        if (! $user->trashed()) {
            return $this->reject('Tài khoản chưa bị xóa.');
        }
        $user->restore();
        AuditLogger::log($request->user()->id, 'user.restore', 'user', $user->id);

        return response()->json(new UserResource($user->fresh()));
    }

    /** Email trùng với tài khoản đã xóa mềm: gợi ý khôi phục thay vì tạo mới (email vẫn là duy nhất trong bảng). */
    private function emailTakenMessage(mixed $email): string
    {
        $email = mb_strtolower(trim((string) $email));

        return User::onlyTrashed()->where('email', $email)->exists()
            ? 'Email thuộc một tài khoản đã xóa. Khôi phục tài khoản đó ở bộ lọc Đã xóa thay vì tạo mới.'
            : 'Email đã được dùng.';
    }

    private function reject(string $message): JsonResponse
    {
        return response()->json(['message' => $message], 422);
    }

    private function temporaryPassword(): string
    {
        return 'Tmp-'.Str::password(10, symbols: false).'!';
    }
}
