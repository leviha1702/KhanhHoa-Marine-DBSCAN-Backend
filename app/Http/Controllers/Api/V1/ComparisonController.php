<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ClusteringRun;
use App\Models\DatasetVersion;
use App\Models\Region;
use App\Models\RunBatch;
use App\Services\Evaluation\ComparisonService;
use App\Services\Publication\PublishService;
use App\Support\SafeCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/** F5.2, F5.3 so sánh phương pháp; F5.4 độ ổn định. Chỉ đọc chỉ số đã lưu (mục 10.2 #9). */
class ComparisonController extends Controller
{
    public const PUBLIC_CACHE_TTL = 600;

    public function __construct(private ComparisonService $service) {}

    #[OA\Get(path: '/api/v1/comparison/batches', summary: 'Các lô đã xong của phiên bản dữ liệu (tập so sánh)', tags: ['Đánh giá'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'dataset_version', in: 'query', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'Danh sách lô, mới nhất trước')])]
    public function batches(Request $request): JsonResponse
    {
        $v = $request->validate(['dataset_version' => ['required', 'integer', 'exists:dataset_versions,id']]);

        return response()->json($this->service->batchesForVersion((int) $v['dataset_version'])->map(fn ($b) => $this->presentBatch($b))->values());
    }

    #[OA\Get(path: '/api/v1/comparison', summary: 'Bảng + chuỗi chỉ số 3 phương pháp của một lô (mặc định lô xong gần nhất)', tags: ['Đánh giá'], security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'dataset_version', in: 'query', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'batch_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'from', in: 'query', schema: new OA\Schema(type: 'string', example: '2020-01')),
            new OA\Parameter(name: 'to', in: 'query', schema: new OA\Schema(type: 'string', example: '2024-12')),
        ],
        responses: [new OA\Response(response: 200, description: '{rows, series, batch}')])]
    public function index(Request $request): JsonResponse
    {
        [$version, $batch, $from, $to] = $this->resolve($request);
        if ($batch instanceof JsonResponse) {
            return $batch;
        }
        $data = $batch ? $this->service->compare($this->service->batchRunIds($batch), $from, $to) : ['rows' => [], 'series' => []];

        return response()->json([...$data, 'batch' => $batch ? $this->presentBatch($batch) : null, 'dataset_version_id' => $version->id]);
    }

    #[OA\Get(path: '/api/v1/stability', summary: 'F5.4: ARI đã lưu giữa tháng liền nhau của một thuật toán trong lô', tags: ['Đánh giá'], security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'dataset_version', in: 'query', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'method', in: 'query', required: true, schema: new OA\Schema(type: 'string', enum: ClusteringRun::METHODS)),
            new OA\Parameter(name: 'batch_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'from', in: 'query', schema: new OA\Schema(type: 'string')), new OA\Parameter(name: 'to', in: 'query', schema: new OA\Schema(type: 'string')),
        ],
        responses: [new OA\Response(response: 200, description: '[{month, ari, run_id}]')])]
    public function stability(Request $request): JsonResponse
    {
        $request->validate(['method' => ['required', Rule::in(ClusteringRun::METHODS)]]);
        [, $batch, $from, $to] = $this->resolve($request);
        if ($batch instanceof JsonResponse) {
            return $batch;
        }

        return response()->json($batch ? $this->service->stability($this->service->batchRunIds($batch), $request->query('method'), $from, $to) : []);
    }

    #[OA\Get(path: '/api/v1/public/regions/{id}/comparison', summary: 'So sánh trên các kết quả đã công bố của vùng (cache Redis)', tags: ['Công khai'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'from', in: 'query', schema: new OA\Schema(type: 'string')), new OA\Parameter(name: 'to', in: 'query', schema: new OA\Schema(type: 'string')),
        ],
        responses: [new OA\Response(response: 200, description: '{rows, series}')])]
    public function publicComparison(Request $request, Region $region): JsonResponse
    {
        $q = $request->validate(['from' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'], 'to' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/']]);
        if (! $region->publishedRuns()->exists()) {
            // A4-R3-05: vùng chưa công bố trả 404 như id không tồn tại (không dò được id vùng chưa công bố, cùng luật BUG-R2-26)
            return response()->json(['message' => 'Vùng chưa công bố kết quả.'], 404);
        }
        $from = $q['from'] ?? '0000-01';
        $to = $q['to'] ?? '9999-12';
        $data = SafeCache::remember(self::publicCacheKey($region->id, $from, $to), self::PUBLIC_CACHE_TTL, function () use ($region, $from, $to) {
            $ids = ClusteringRun::where('is_published', true)->whereIn('dataset_version_id', DatasetVersion::where('region_id', $region->id)->select('id'))->pluck('id')->all();

            return $this->service->compare($ids, $from, $to);
        });

        return response()->json($data)->header('Cache-Control', 'public, max-age=60');
    }

    /** Khóa cache so sánh công khai, gắn số phiên bản cache của vùng: công bố/hủy công bố (F4.8) làm khóa cũ hết dùng. */
    public static function publicCacheKey(int $regionId, string $from, string $to): string
    {
        return 'public:comparison:region:'.$regionId.':v'.PublishService::cacheVersion($regionId).":{$from}:{$to}";
    }

    /** @return array{0: DatasetVersion, 1: RunBatch|JsonResponse|null, 2: string, 3: string} */
    private function resolve(Request $request): array
    {
        $q = $request->validate([
            'dataset_version' => ['required', 'integer', 'exists:dataset_versions,id'], 'batch_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'], 'to' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ]);
        $version = DatasetVersion::findOrFail($q['dataset_version']);
        if (isset($q['batch_id'])) {
            $batch = RunBatch::find($q['batch_id']);
            if (! $batch || ($batch->meta()['dataset_version_id'] ?? null) !== $version->id) {
                $batch = response()->json(['message' => 'Lô không thuộc phiên bản dữ liệu này.', 'errors' => ['batch_id' => ['Không hợp lệ.']]], 422);
            }
        } else {
            $batch = $this->service->batchesForVersion($version->id, 1)->first();
        }

        return [$version, $batch, $q['from'] ?? '0000-01', $q['to'] ?? '9999-12'];
    }

    /** @return array<string, mixed> */
    private function presentBatch(RunBatch $b): array
    {
        $meta = $b->meta();

        return [
            'id' => $b->id, 'user_name' => $b->user?->name, 'status' => $b->status, 'methods' => $meta['methods'] ?? [],
            'month_from' => $meta['month_from'] ?? null, 'month_to' => $meta['month_to'] ?? null, 'params' => $meta['params'] ?? null,
            'network_id' => $meta['network_id'] ?? null, 'total_runs' => $b->total_runs, 'done_runs' => $b->done_runs,
            'created_at' => $b->created_at?->toIso8601String(),
        ];
    }
}
