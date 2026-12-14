<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ClusteringRun;
use App\Models\ConfigTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/** F4.9 mẫu cấu hình: mỗi nhà nghiên cứu chỉ thấy, sửa, xóa mẫu của mình; tham số kiểm như F4.1; tên không trùng. */
class TemplateController extends Controller
{
    #[OA\Get(path: '/api/v1/config-templates', summary: 'Mẫu cấu hình của tôi', tags: ['Phân cụm'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'Danh sách mẫu, mới nhất trước')])]
    public function index(Request $request): JsonResponse
    {
        return response()->json(ConfigTemplate::where('user_id', $request->user()->id)->orderByDesc('id')->get()->map(fn ($t) => $this->present($t)));
    }

    #[OA\Post(path: '/api/v1/config-templates', summary: 'Lưu mẫu cấu hình', tags: ['Phân cụm'], security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['name', 'method', 'params'], properties: [
            new OA\Property(property: 'name', type: 'string', maxLength: 100),
            new OA\Property(property: 'method', type: 'string', enum: ClusteringRun::METHODS),
            new OA\Property(property: 'params', type: 'object', description: '{eps, min_pts, w_t, w_s, w_x, network_id?, delta?}'),
        ])),
        responses: [new OA\Response(response: 201, description: 'Đã tạo'), new OA\Response(response: 422, description: 'Tên trùng hoặc tham số sai')])]
    public function store(Request $request): JsonResponse
    {
        $d = $this->validated($request, null);
        $t = ConfigTemplate::create([...$d, 'user_id' => $request->user()->id]);

        return response()->json($this->present($t), 201);
    }

    #[OA\Patch(path: '/api/v1/config-templates/{id}', summary: 'Đổi tên hoặc sửa tham số mẫu', tags: ['Phân cụm'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 404, description: 'Không có hoặc không phải mẫu của bạn')])]
    public function update(Request $request, int $template): JsonResponse
    {
        $t = ConfigTemplate::where('user_id', $request->user()->id)->findOrFail($template);
        $t->update($this->validated($request, $t));

        return response()->json($this->present($t->fresh()));
    }

    #[OA\Delete(path: '/api/v1/config-templates/{id}', summary: 'Xóa mẫu (lần chạy đã dùng mẫu không bị ảnh hưởng)', tags: ['Phân cụm'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK')])]
    public function destroy(Request $request, int $template): JsonResponse
    {
        $t = ConfigTemplate::where('user_id', $request->user()->id)->findOrFail($template);
        $t->delete();
        Cache::forget(ConfigTemplate::usesKey($t->id));

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?ConfigTemplate $current): array
    {
        $partial = $current !== null;
        $req = $partial ? 'sometimes' : 'required';
        $userId = $request->user()->id;
        if ($request->has('name')) {
            $request->merge(['name' => trim((string) $request->input('name'))]);
        }
        $d = $request->validate([
            'name' => [$req, 'string', 'min:1', 'max:100', Rule::unique('config_templates', 'name')->where('user_id', $userId)->ignore($current?->id)],
            'method' => [$req, Rule::in(ClusteringRun::METHODS)],
            'params' => [$req, 'array'],
            'params.eps' => [$partial && ! $request->has('params') ? 'sometimes' : 'required', 'numeric', 'gt:0', 'max:100'],
            'params.min_pts' => [$partial && ! $request->has('params') ? 'sometimes' : 'required', 'integer', 'between:2,1000'],
            'params.w_t' => ['nullable', 'numeric', 'between:0,100'], 'params.w_s' => ['nullable', 'numeric', 'between:0,100'],
            'params.w_x' => ['nullable', 'numeric', 'between:0,100'], 'params.network_id' => ['nullable', 'integer'],
            'params.delta' => ['nullable', 'numeric', 'gt:0', 'max:100'],
        ], [
            'name.unique' => 'Tên mẫu trùng với một mẫu khác của bạn.', 'name.required' => 'Nhập tên mẫu.',
            'params.eps.gt' => 'ε phải lớn hơn 0.', 'params.min_pts.between' => 'MinPts là số nguyên từ 2.', 'params.min_pts.integer' => 'MinPts là số nguyên từ 2.',
            'params.delta.gt' => 'Δ phải lớn hơn 0 (bỏ trống nếu không dùng).',
        ]);
        if (isset($d['params'])) {
            $p = $d['params'];
            $d['params'] = [
                'eps' => (float) $p['eps'], 'min_pts' => (int) $p['min_pts'], 'w_t' => (float) ($p['w_t'] ?? 1), 'w_s' => (float) ($p['w_s'] ?? 1),
                'w_x' => (float) ($p['w_x'] ?? 0), 'network_id' => isset($p['network_id']) ? (int) $p['network_id'] : null,
                'delta' => isset($p['delta']) ? (float) $p['delta'] : null,
            ];
        }

        return $d;
    }

    /** @return array<string, mixed> */
    private function present(ConfigTemplate $t): array
    {
        return [
            'id' => $t->id, 'user_id' => $t->user_id, 'name' => $t->name, 'method' => $t->method, 'params' => $t->params,
            'use_count' => $t->useCount(), 'created_at' => $t->created_at?->toIso8601String(),
        ];
    }
}
