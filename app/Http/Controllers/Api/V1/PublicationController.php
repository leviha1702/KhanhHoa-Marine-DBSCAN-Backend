<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ClusteringRun;
use App\Services\Publication\PublishService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/** F4.8 công bố/hủy công bố (quản trị viên). */
class PublicationController extends Controller
{
    public function __construct(private PublishService $service, private RunController $runs) {}

    #[OA\Post(path: '/api/v1/runs/{id}/publish', summary: 'Công bố lần chạy; đã có bản công bố cùng (vùng, thuật toán, tháng) → 409, gửi confirm=true để thay', tags: ['Công bố'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(content: new OA\JsonContent(properties: [new OA\Property(property: 'confirm', type: 'boolean', default: false)])),
        responses: [new OA\Response(response: 200, description: 'Đã công bố'), new OA\Response(response: 409, description: 'Đã có bản công bố khác ({current_id})'),
            new OA\Response(response: 422, description: 'Lần chạy chưa hoàn thành')])]
    public function publish(Request $request, ClusteringRun $run): JsonResponse
    {
        if (! $run->datasetVersion?->region) {
            return response()->json(['message' => 'Vùng của phiên bản dữ liệu đã bị xóa.'], 404); // BUG-R3-A2-3: N11 vùng xóa mềm
        }
        $r = $this->service->publish($run, $request->boolean('confirm'), $request->user()->id);
        if ($r['status'] === 'not_done') {
            return response()->json(['message' => 'Chỉ công bố được lần chạy đã hoàn thành.'], 422);
        }
        if ($r['status'] === 'conflict') {
            $c = $r['current'];

            return response()->json([
                'message' => "Đã có bản công bố #{$c->id} cho {$c->method} tháng {$c->month}. Xác nhận để thay thế.",
                'current_id' => $c->id, 'errors' => ['current_id' => [(string) $c->id]],
            ], 409);
        }

        return response()->json([...$this->runs->presentRun($r['run']), 'replaced_id' => $r['current']?->id]);
    }

    #[OA\Delete(path: '/api/v1/runs/{id}/publish', summary: 'Hủy công bố', tags: ['Công bố'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'Đã hủy công bố')])]
    public function unpublish(Request $request, ClusteringRun $run): JsonResponse
    {
        return response()->json($this->runs->presentRun($this->service->unpublish($run, $request->user()->id)));
    }
}
