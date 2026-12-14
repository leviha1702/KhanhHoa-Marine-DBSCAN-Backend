<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/** F1.6 nhật ký hệ thống: lọc theo người dùng, nhóm thao tác (tiền tố action), khoảng thời gian. Chỉ quản trị viên. */
class AuditLogController extends Controller
{
    #[OA\Get(path: '/api/v1/audit-logs', summary: 'Nhật ký thao tác, mới nhất trước', tags: ['Tài khoản'], security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'action', in: 'query', description: 'Tiền tố nhóm: auth, dataset, run, batch, user, network, region, report', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'user_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'from', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: '{data, total, page, per_page}')])]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'action' => ['nullable', 'string', 'max:50', 'regex:/^[a-z_.]+$/'], 'user_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $q = AuditLog::query()->with('user:id,name,email')->orderByDesc('created_at')->orderByDesc('id')
            ->when($f['action'] ?? null, fn ($q, $a) => $q->where('action', 'like', $a.'%'))
            ->when($f['user_id'] ?? null, fn ($q, $u) => $q->where('user_id', $u))
            ->when($f['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d.' 00:00:00'))
            ->when($f['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', $d.' 23:59:59'));

        return Paginated::json($q, $request, fn (AuditLog $l) => [
            'id' => $l->id, 'user_id' => $l->user_id, 'user_name' => $l->user?->name, 'user_email' => $l->user?->email,
            'action' => $l->action, 'target_type' => $l->target_type, 'target_id' => $l->target_id,
            'created_at' => $l->created_at?->toIso8601String(),
        ]);
    }
}
