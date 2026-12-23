<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\RegionResource;
use App\Models\ClusteringRun;
use App\Models\Region;
use App\Services\Evaluation\ClusterSummary;
use App\Services\Grid\GridService;
use App\Services\Publication\PublishService;
use App\Support\SafeCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * API công khai cho trang bản đồ (không cần đăng nhập): F6.1 hiển thị vùng, F6.2 bản đồ nhiệt độ/độ mặn theo tháng.
 * Từ Đ8 (R3): vùng công khai là vùng có ít nhất một bản công bố (F4.8); bản đồ cụm (F6.3), chi tiết ô (F6.4), thông tin cụm (F6.5)
 * chỉ đọc bản công bố, cache Redis theo số phiên bản public:region:{id}:ver (PublishService tăng khi công bố/hủy).
 */
class PublicController extends Controller
{
    public const MAP_CACHE_TTL = 86400;

    public function __construct(private readonly GridService $grids) {}

    #[OA\Get(path: '/api/v1/public/regions', summary: 'Vùng có ít nhất một kết quả đã công bố (F4.8)', tags: ['Công khai'],
        responses: [new OA\Response(response: 200, description: 'OK', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/Region')))])]
    public function regions(): JsonResponse
    {
        $regions = Region::query()->whereHas('activeVersion')->whereHas('publishedRuns')
            ->withExists('activeVersion')->withExists('publishedRuns')->orderBy('id')->get();

        return response()->json(RegionResource::collection($regions))->header('Cache-Control', 'public, max-age=60');
    }

    #[OA\Get(path: '/api/v1/public/regions/{id}/grid', summary: 'Hình học lưới: ô [id,row,col,lat,lon], bước 1/12°, tháng, miền giá trị', tags: ['Công khai'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 404, description: 'Vùng chưa có dữ liệu')])]
    public function grid(Request $request, Region $region): JsonResponse
    {
        if ($hidden = $this->hiddenFromPublic($request, $region)) {
            return $hidden;
        }
        $grid = $this->grids->grid($region);
        if (! $grid) {
            return response()->json(['message' => 'Vùng chưa có dữ liệu ô lưới.'], 404);
        }
        $etag = '"grid-'.$grid['dataset_version_id'].'-'.count($grid['cells']).'"';
        if ($request->header('If-None-Match') === $etag) {
            return response()->json(null, 304)->header('ETag', $etag);
        }

        return response()->json($grid)->header('ETag', $etag)->header('Cache-Control', $this->cacheControl($request, 300));
    }

    #[OA\Get(path: '/api/v1/public/regions/{id}/months', summary: 'Tháng có dữ liệu; tháng có bản công bố theo thuật toán', tags: ['Công khai'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: '{months, published}')])]
    public function months(Request $request, Region $region): JsonResponse
    {
        if ($hidden = $this->hiddenFromPublic($request, $region)) {
            return $hidden;
        }
        $grid = $this->grids->grid($region);

        return response()->json(['months' => $grid['months'] ?? [], 'published' => (object) PublishService::publishedMonths($region->id)]);
    }

    #[OA\Get(path: '/api/v1/public/regions/{id}/values', summary: 'Mảng t (°C), s (PSU), u, v (m/s) theo thứ tự ô của /grid', tags: ['Công khai'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'month', in: 'query', required: true, schema: new OA\Schema(type: 'string', example: '2023-07')),
        ],
        responses: [new OA\Response(response: 200, description: '{t, s, u, v}'), new OA\Response(response: 404, description: 'Tháng chưa có dữ liệu'), new OA\Response(response: 422, description: 'Sai định dạng tháng')])]
    public function values(Request $request, Region $region): JsonResponse
    {
        $month = (string) $request->query('month');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            return response()->json(['message' => 'Tháng phải có dạng YYYY-MM.', 'errors' => ['month' => ['Định dạng YYYY-MM.']]], 422);
        }
        if ($hidden = $this->hiddenFromPublic($request, $region)) {
            return $hidden;
        }
        $values = $this->grids->values($region, $month);
        if (! $values) {
            return response()->json(['message' => 'Chưa có dữ liệu cho tháng này.'], 404);
        }

        return response()->json($values)->header('Cache-Control', $this->cacheControl($request, 300));
    }

    #[OA\Get(path: '/api/v1/public/regions/{id}/clusters', summary: 'F6.3, F6.5: bản đồ cụm của bản công bố (nhãn theo thứ tự ô /grid, -1 = nhiễu) + thông tin cụm', tags: ['Công khai'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'month', in: 'query', required: true, schema: new OA\Schema(type: 'string', example: '2023-07')),
            new OA\Parameter(name: 'method', in: 'query', required: true, schema: new OA\Schema(type: 'string', enum: ClusteringRun::METHODS)),
        ],
        responses: [new OA\Response(response: 200, description: '{run, labels, clusters}'), new OA\Response(response: 404, description: 'Chưa có kết quả công bố')])]
    public function clusters(Request $request, Region $region): JsonResponse
    {
        $q = $request->validate(['month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'], 'method' => ['required', Rule::in(ClusteringRun::METHODS)]]);
        $key = 'public:map:region:'.$region->id.':v'.PublishService::cacheVersion($region->id).":method:{$q['method']}:month:{$q['month']}";
        $data = SafeCache::remember($key, self::MAP_CACHE_TTL, function () use ($region, $q) {
            $run = PublishService::published($region->id, $q['method'], $q['month']);
            if (! $run) {
                return null;
            }
            $grid = $this->grids->grid($region);

            return ['run' => self::publicRun($run), 'labels' => ClusterSummary::labelsOnGrid($run, $grid['cells'] ?? []), 'clusters' => ClusterSummary::forRun($run)];
        });
        if (! $data) {
            rescue(fn () => Cache::forget($key), report: false);

            return response()->json(['message' => 'Chưa có kết quả được công bố cho tháng và phương pháp này.'], 404);
        }

        return response()->json($data)->header('Cache-Control', 'public, max-age=60');
    }

    #[OA\Get(path: '/api/v1/public/regions/{id}/cells/{cellId}', summary: 'F6.4: chi tiết ô - tọa độ, T, S, uo, vo, tốc độ dòng chảy, cụm theo từng bản công bố', tags: ['Công khai'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'cellId', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'month', in: 'query', required: true, schema: new OA\Schema(type: 'string')),
        ],
        responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 404, description: 'Không có ô hoặc tháng')])]
    public function cell(Request $request, Region $region, int $cellId): JsonResponse
    {
        $q = $request->validate(['month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        if ($hidden = $this->hiddenFromPublic($request, $region)) {
            return $hidden;
        }
        $grid = $this->grids->grid($region);
        $values = $this->grids->values($region, $q['month']);
        $i = $grid ? array_search($cellId, array_column($grid['cells'], 0), true) : false;
        if ($i === false || ! $values) {
            return response()->json(['message' => 'Không tìm thấy ô lưới hoặc tháng chưa có dữ liệu.'], 404);
        }
        [$id, $row, $col, $lat, $lon] = $grid['cells'][$i];
        $labels = [];
        foreach (ClusteringRun::METHODS as $m) {
            $run = PublishService::published($region->id, $m, $q['month']);
            $labels[$m] = $run ? (int) (DB::table('cluster_labels')->where(['run_id' => $run->id, 'cell_id' => $id])->value('label') ?? -1) : null;
        }
        $u = $values['u'][$i];
        $v = $values['v'][$i];

        return response()->json([
            'id' => $id, 'row' => $row, 'col' => $col, 'lat' => $lat, 'lon' => $lon, 'month' => $q['month'],
            't' => $values['t'][$i], 's' => $values['s'][$i], 'u' => $u, 'v' => $v,
            'speed' => $u === null || $v === null ? null : round(hypot($u, $v), 4), 'labels' => $labels,
        ]);
    }

    /** Lần chạy cho trang công khai: tham số + chỉ số, không có thông tin người chạy. */
    private static function publicRun(ClusteringRun $r): array
    {
        return [
            'id' => $r->id, 'user_id' => null, 'user_name' => null, 'batch_id' => null, 'dataset_version_id' => $r->dataset_version_id,
            'region_id' => $r->datasetVersion?->region_id, 'network_id' => $r->network_id, 'method' => $r->method, 'month' => $r->month,
            'eps' => $r->eps, 'min_pts' => $r->min_pts, 'w_t' => $r->w_t, 'w_s' => $r->w_s, 'w_x' => $r->w_x, 'delta' => $r->delta, 'status' => $r->status,
            'n_clusters' => $r->n_clusters, 'noise_ratio' => $r->noise_ratio, 'silhouette' => $r->silhouette, 'davies_bouldin' => $r->davies_bouldin,
            'spatial_fragments' => $r->spatial_fragments, 'within_cluster_sd' => $r->within_cluster_sd, 'largest_cluster_ratio' => $r->largest_cluster_ratio,
            'ari_prev_month' => $r->ari_prev_month, 'runtime_ms' => $r->runtime_ms,
            'is_published' => true, 'created_at' => $r->created_at?->toIso8601String(),
        ];
    }

    /**
     * BUG-R2-26 (N-05, chốt 2026-12-21): dữ liệu nhiệt độ, độ mặn gốc chỉ công khai khi vùng đã có bản công bố.
     * Route khu làm việc (tên workspace.*, cần datasets.read) đọc được mọi vùng.
     */
    private function hiddenFromPublic(Request $request, Region $region): ?JsonResponse
    {
        if (self::isWorkspace($request) || $region->publishedRuns()->exists()) {
            return null;
        }

        return response()->json(['message' => 'Vùng chưa công bố kết quả.'], 404);
    }

    private function cacheControl(Request $request, int $seconds): string
    {
        return self::isWorkspace($request) ? 'private, max-age=60' : "public, max-age={$seconds}";
    }

    private static function isWorkspace(Request $request): bool
    {
        return str_starts_with((string) $request->route()?->getName(), 'workspace.');
    }
}
