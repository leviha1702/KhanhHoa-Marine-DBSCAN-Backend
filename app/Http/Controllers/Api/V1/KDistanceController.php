<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ClusteringRun;
use App\Models\DatasetVersion;
use App\Models\GridNetwork;
use App\Services\Dbscan\KDistance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * F4.2 gợi ý tham số. Tính trong request vì chỉ là một lượt tìm k láng giềng (~0,1 s với 1.076 ô), không phải chạy DBSCAN;
 * kết quả cache Redis 24 giờ theo (phiên bản, tháng, thuật toán, k, trọng số, mạng lưới).
 */
class KDistanceController extends Controller
{
    #[OA\Get(path: '/api/v1/dataset-versions/{id}/k-distance', summary: 'Đồ thị k-distance + ε gợi ý tại điểm gãy (F4.2)', tags: ['Phân cụm'], security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'month', in: 'query', required: true, schema: new OA\Schema(type: 'string', example: '2023-07')),
            new OA\Parameter(name: 'k', in: 'query', schema: new OA\Schema(type: 'integer', default: 4, minimum: 2, maximum: 50)),
            new OA\Parameter(name: 'method', in: 'query', schema: new OA\Schema(type: 'string', enum: ClusteringRun::METHODS, default: 'baseline')),
            new OA\Parameter(name: 'w_t', in: 'query', schema: new OA\Schema(type: 'number')), new OA\Parameter(name: 'w_s', in: 'query', schema: new OA\Schema(type: 'number')),
            new OA\Parameter(name: 'w_x', in: 'query', schema: new OA\Schema(type: 'number')), new OA\Parameter(name: 'network_id', in: 'query', schema: new OA\Schema(type: 'integer')),
        ],
        responses: [new OA\Response(response: 200, description: '{distances (mỗi 4 điểm), suggested_eps, suggested_min_pts, points}'), new OA\Response(response: 422, description: 'Tham số sai')])]
    public function __invoke(Request $request, DatasetVersion $datasetVersion, KDistance $kd): JsonResponse
    {
        if (! $datasetVersion->region) {
            return response()->json(['message' => 'Vùng của phiên bản dữ liệu đã bị xóa.'], 404); // BUG-R3-A2-3: N11 vùng xóa mềm
        }
        $q = $request->validate([
            'month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'], 'k' => ['nullable', 'integer', 'between:2,50'],
            'method' => ['nullable', Rule::in(ClusteringRun::METHODS)],
            'w_t' => ['nullable', 'numeric', 'between:0,100'], 'w_s' => ['nullable', 'numeric', 'between:0,100'], 'w_x' => ['nullable', 'numeric', 'between:0,100'],
            'network_id' => ['nullable', 'integer'],
        ]);
        if (! in_array($q['month'], $datasetVersion->months(), true)) {
            return response()->json(['message' => 'Tháng này không có dữ liệu trong phiên bản đã chọn.', 'errors' => ['month' => ['Không có dữ liệu.']]], 422);
        }
        $method = $q['method'] ?? 'baseline';
        $k = (int) ($q['k'] ?? 4);
        $wT = (float) ($q['w_t'] ?? 1);
        $wS = (float) ($q['w_s'] ?? 1);
        $wX = $method === 'baseline' ? 0.0 : (float) ($q['w_x'] ?? 0);
        $network = null;
        if (in_array($method, ClusteringRun::NETWORK_METHODS, true)) {
            $network = isset($q['network_id']) ? GridNetwork::find($q['network_id']) : null;
            if (! $network || $network->region_id !== $datasetVersion->region_id || $network->status() !== 'ready') {
                return response()->json(['message' => 'Vùng chưa có mạng lưới sẵn sàng (F3).', 'errors' => ['network_id' => ['Không hợp lệ.']]], 422);
            }
        }
        $key = "kdist:version:{$datasetVersion->id}:{$q['month']}:{$method}:k{$k}:{$wT}:{$wS}:{$wX}:net".($network?->id ?? 0);
        $data = Cache::remember($key, 86400, fn () => $kd->compute($datasetVersion->id, $q['month'], $method, $k, $wT, $wS, $wX, $network));

        return response()->json($data);
    }
}
