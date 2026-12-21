<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\BuildNetworkJob;
use App\Models\ClusteringRun;
use App\Models\GridNetwork;
use App\Models\Region;
use App\Services\Audit\AuditLogger;
use App\Services\Grid\GridService;
use App\Services\Grid\NetworkBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use OpenApi\Attributes as OA;

/** F3.1-F3.3 dựng mạng lưới (admin), F3.4 xem mạng lưới (researcher, admin). */
class NetworkController extends Controller
{
    #[OA\Get(path: '/api/v1/regions/{id}/networks', summary: 'Các mạng lưới của vùng', tags: ['Mạng lưới'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/GridNetwork')))])]
    public function index(Region $region): JsonResponse
    {
        return response()->json($region->networks()->orderByDesc('id')->get()->map(fn ($n) => $this->present($n)));
    }

    #[OA\Post(path: '/api/v1/regions/{id}/networks', summary: 'Dựng mạng lưới (job) → 202', tags: ['Mạng lưới'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['connectivity', 'h'], properties: [
            new OA\Property(property: 'connectivity', type: 'integer', enum: [4, 8], example: 4),
            new OA\Property(property: 'h', type: 'integer', minimum: 1, maximum: 5, example: 2, description: 'Bán kính số bước láng giềng dùng ở F4.5'),
        ])),
        responses: [new OA\Response(response: 202, description: 'Đang dựng', content: new OA\JsonContent(ref: '#/components/schemas/GridNetwork')),
            new OA\Response(response: 422, description: 'Vùng chưa có dữ liệu / tham số sai')])]
    public function store(Request $request, Region $region): JsonResponse
    {
        $data = $request->validate(['connectivity' => ['required', 'integer', 'in:4,8'], 'h' => ['required', 'integer', 'between:1,5']]);
        if (! $region->activeVersion()->exists()) {
            return response()->json(['message' => 'Vùng chưa có dữ liệu. Nhập dữ liệu (F2.3) và kích hoạt một phiên bản trước khi dựng mạng lưới.'], 422);
        }
        $network = GridNetwork::create(['region_id' => $region->id, 'h' => $data['h'], 'connectivity' => $data['connectivity']]);
        Cache::forever(GridNetwork::statusKey($network->id), ['status' => 'building', 'queued_at' => now()->toIso8601String()]);
        BuildNetworkJob::dispatch($network->id, $request->user()->id);

        return response()->json($this->present($network), 202);
    }

    #[OA\Get(path: '/api/v1/networks/{id}', summary: 'Mạng lưới kèm thống kê (số nút, cạnh, bậc TB, nút cô lập)', tags: ['Mạng lưới'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/GridNetwork'))])]
    public function show(GridNetwork $network): JsonResponse
    {
        return response()->json($this->present($network));
    }

    #[OA\Get(path: '/api/v1/networks/{id}/edges', summary: 'Cạnh để vẽ (cặp chỉ số ô theo thứ tự /public/regions/{id}/grid); có month thì kèm trọng số F3.3', tags: ['Mạng lưới'], security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'month', in: 'query', schema: new OA\Schema(type: 'string', example: '2023-07')),
            new OA\Parameter(name: 'alpha', in: 'query', schema: new OA\Schema(type: 'number', default: 1)),
            new OA\Parameter(name: 'beta', in: 'query', schema: new OA\Schema(type: 'number', default: 1)),
            new OA\Parameter(name: 'gamma', in: 'query', schema: new OA\Schema(type: 'number', default: 0)),
        ],
        responses: [new OA\Response(response: 200, description: '{network, edges, distances, weights?, degree_avg, isolated_count}'), new OA\Response(response: 409, description: 'Mạng đang dựng')])]
    public function edges(Request $request, GridNetwork $network, GridService $grids): JsonResponse
    {
        $q = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'alpha' => ['nullable', 'numeric', 'between:0,100'], 'beta' => ['nullable', 'numeric', 'between:0,100'], 'gamma' => ['nullable', 'numeric', 'between:0,10'],
        ]);
        if (! $network->region) {
            return response()->json(['message' => 'Vùng của mạng lưới đã bị xóa.'], 404); // N11: vùng xóa mềm
        }
        if ($network->status() !== 'ready') {
            return response()->json(['message' => 'Mạng lưới chưa dựng xong.'], 409);
        }
        $grid = $grids->grid($network->region);
        $index = [];
        foreach ($grid['cells'] ?? [] as $i => $c) {
            $index[$c[0]] = $i;
        }
        $pairs = [];
        $distances = [];
        foreach (DB::table('grid_edges')->where('network_id', $network->id)->orderBy('id')->get(['from_cell_id', 'to_cell_id', 'distance']) as $e) {
            if (isset($index[$e->from_cell_id], $index[$e->to_cell_id])) {
                $pairs[] = [$index[$e->from_cell_id], $index[$e->to_cell_id]];
                $distances[] = round((float) $e->distance, 3);
            }
        }
        $out = [
            'network' => $this->present($network),
            'edges' => $pairs,
            'distances' => $distances,
            'degree_avg' => $network->node_count ? round(2 * $network->edge_count / $network->node_count, 2) : 0,
            'isolated_count' => $network->buildReport()['isolated_count'] ?? null,
        ];
        if (! empty($q['month'])) {
            $values = $grids->values($network->region, $q['month'], exact: true);
            if (! $values) {
                return response()->json(['message' => 'Chưa có dữ liệu cho tháng này.'], 404);
            }
            $params = ['alpha' => (float) ($q['alpha'] ?? 1), 'beta' => (float) ($q['beta'] ?? 1), 'gamma' => (float) ($q['gamma'] ?? 0)];
            $out['weights'] = NetworkBuilder::weights($pairs, $values, $grid['cells'], ...array_values($params));
            $out['weight_params'] = ['month' => $q['month'], ...$params];
        }

        return response()->json($out);
    }

    #[OA\Delete(path: '/api/v1/networks/{id}', summary: 'Xóa mạng lưới (N12) kèm cạnh; không xóa khi đang dựng hoặc còn lần chạy dùng', tags: ['Mạng lưới'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 409, description: 'Đang dựng / còn lần chạy dùng mạng lưới')])]
    public function destroy(Request $request, GridNetwork $network): JsonResponse
    {
        if ($network->status() === 'building') {
            return response()->json(['message' => 'Mạng lưới đang dựng, chờ xong rồi xóa.'], 409);
        }
        // Lần chạy F4.5 lưu network_id để tái lập: còn lần chạy dùng thì không xóa (FK sẽ đặt NULL, mất dấu mạng đã dùng)
        if ($runs = ClusteringRun::where('network_id', $network->id)->count()) {
            return response()->json(['message' => "Mạng lưới đang được {$runs} lần chạy dùng (để tái lập kết quả). Xóa các lần chạy, lô đó trước."], 409);
        }
        $network->delete(); // grid_edges xóa theo (CASCADE)
        Cache::forget(GridNetwork::statusKey($network->id));
        AuditLogger::log($request->user()->id, 'network.delete', 'grid_network', $network->id);

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed> */
    private function present(GridNetwork $n): array
    {
        $report = $n->buildReport();

        return [
            'id' => $n->id, 'region_id' => $n->region_id, 'h' => $n->h, 'connectivity' => $n->connectivity,
            'node_count' => $n->node_count, 'edge_count' => $n->edge_count, 'status' => $n->status(),
            'degree_avg' => $report['degree_avg'] ?? null, 'isolated_count' => $report['isolated_count'] ?? null,
            'dataset_version_id' => $report['dataset_version_id'] ?? null, 'message' => $report['message'] ?? null,
            'created_at' => $n->created_at?->toIso8601String(),
        ];
    }
}
