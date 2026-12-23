<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\RunDbscanJob;
use App\Models\ClusteringRun;
use App\Models\ConfigTemplate;
use App\Models\DatasetVersion;
use App\Models\GridNetwork;
use App\Models\Region;
use App\Services\Audit\AuditLogger;
use App\Services\Dbscan\RunParams;
use App\Services\Evaluation\ClusterSummary;
use App\Services\Grid\GridService;
use App\Support\Paginated;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/** F4.1 cấu hình, F4.3-F4.5 chạy (job hàng đợi), F4.7 lịch sử: xem, xóa. Quyền: runs.read (researcher, admin), runs.write (researcher). */
class RunController extends Controller
{
    #[OA\Get(path: '/api/v1/runs', summary: 'Lịch sử lần chạy (F4.7), lọc và phân trang', tags: ['Phân cụm'], security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'region_id', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'method', in: 'query', schema: new OA\Schema(type: 'string', enum: ClusteringRun::METHODS)),
            new OA\Parameter(name: 'month', in: 'query', schema: new OA\Schema(type: 'string', example: '2023-07')),
            new OA\Parameter(name: 'status', in: 'query', schema: new OA\Schema(type: 'string', enum: ['queued', 'running', 'done', 'failed'])),
            new OA\Parameter(name: 'mine', in: 'query', schema: new OA\Schema(type: 'integer', enum: [0, 1])),
            new OA\Parameter(name: 'published', in: 'query', schema: new OA\Schema(type: 'integer', enum: [0, 1])),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', maximum: 100)),
        ],
        responses: [new OA\Response(response: 200, description: '{data, total, page, per_page}')])]
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'region_id' => ['nullable', 'integer'], 'method' => ['nullable', Rule::in(ClusteringRun::METHODS)],
            'month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'], 'status' => ['nullable', Rule::in(['queued', 'running', 'done', 'failed'])],
            'mine' => ['nullable', 'boolean'], 'published' => ['nullable', 'boolean'],
        ]);
        $q = ClusteringRun::query()->with(['user:id,name', 'datasetVersion:id,region_id'])->orderByDesc('id')
            // N11: Region::select bỏ vùng đã xóa mềm → ẩn lần chạy của vùng đó
            ->whereIn('dataset_version_id', DatasetVersion::whereIn('region_id', Region::select('id'))->select('id'))
            ->when($f['region_id'] ?? null, fn ($q, $r) => $q->whereIn('dataset_version_id', DatasetVersion::where('region_id', $r)->select('id')))
            ->when($f['method'] ?? null, fn ($q, $m) => $q->where('method', $m))
            ->when($f['month'] ?? null, fn ($q, $m) => $q->where('month', $m))
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($request->boolean('mine'), fn ($q) => $q->where('user_id', $request->user()->id))
            ->when(isset($f['published']), fn ($q) => $q->where('is_published', $request->boolean('published')));

        return Paginated::json($q, $request, fn (ClusteringRun $r) => $this->present($r));
    }

    #[OA\Post(path: '/api/v1/runs', summary: 'Chạy DBSCAN một tháng (F4.3-F4.5) → 202; lần chạy trùng tham số đã xong → 200 dùng lại', tags: ['Phân cụm'], security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['dataset_version_id', 'method', 'month', 'eps', 'min_pts'], properties: [
            new OA\Property(property: 'dataset_version_id', type: 'integer'),
            new OA\Property(property: 'method', type: 'string', enum: ClusteringRun::METHODS),
            new OA\Property(property: 'month', type: 'string', example: '2023-07'),
            new OA\Property(property: 'eps', type: 'number', example: 0.25),
            new OA\Property(property: 'min_pts', type: 'integer', example: 5),
            new OA\Property(property: 'w_t', type: 'number', default: 1), new OA\Property(property: 'w_s', type: 'number', default: 1),
            new OA\Property(property: 'w_x', type: 'number', default: 0, description: 'Bỏ qua với baseline'),
            new OA\Property(property: 'network_id', type: 'integer', description: 'Bắt buộc với network, network_adaptive'),
            new OA\Property(property: 'delta', type: 'number', nullable: true, example: 0.4, description: 'F4.5: ngưỡng đồng nhất cụm Δ (z); bỏ trống = không dùng. Bỏ qua với baseline, spatial'),
        ])),
        responses: [new OA\Response(response: 202, description: 'Đã xếp hàng'), new OA\Response(response: 200, description: 'Dùng lại lần chạy trùng (reused = true)'),
            new OA\Response(response: 422, description: 'Tham số sai, tháng không có dữ liệu, vùng chưa có mạng lưới')])]
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'dataset_version_id' => ['required', 'integer', 'exists:dataset_versions,id'],
            'method' => ['required', Rule::in(ClusteringRun::METHODS)],
            'month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'eps' => ['required', 'numeric', 'gt:0', 'max:100'],
            'min_pts' => ['required', 'integer', 'between:2,1000'],
            'w_t' => ['nullable', 'numeric', 'between:0,100'], 'w_s' => ['nullable', 'numeric', 'between:0,100'], 'w_x' => ['nullable', 'numeric', 'between:0,100'],
            'network_id' => ['nullable', 'integer'], 'template_id' => ['nullable', 'integer'],
            'delta' => ['nullable', 'numeric', 'gt:0', 'max:100'],
        ], [
            'eps.gt' => 'ε phải lớn hơn 0.', 'min_pts.between' => 'MinPts là số nguyên từ 2.', 'min_pts.integer' => 'MinPts là số nguyên từ 2.',
            'w_t.between' => 'Trọng số không âm.', 'w_s.between' => 'Trọng số không âm.', 'w_x.between' => 'Trọng số không âm.',
            'delta.gt' => 'Δ phải lớn hơn 0 (bỏ trống nếu không dùng).',
        ]);
        $version = DatasetVersion::findOrFail($d['dataset_version_id']);
        if (! $version->region) {
            return response()->json(['message' => 'Vùng của phiên bản dữ liệu đã bị xóa.'], 404); // BUG-R3-A1-1: N11 vùng xóa mềm
        }
        $params = RunParams::make($version->id, $d['method'], $d['month'], (float) $d['eps'], (int) $d['min_pts'],
            (float) ($d['w_t'] ?? 1), (float) ($d['w_s'] ?? 1), (float) ($d['w_x'] ?? 0), null,
            isset($d['delta']) ? (float) $d['delta'] : null);
        if ($params['w_t'] + $params['w_s'] <= 0) {
            return $this->invalid('w_t', 'Trọng số nhiệt độ và độ mặn không được cùng bằng 0.');
        }
        if ($version->status() !== 'ready') {
            return $this->invalid('dataset_version_id', 'Phiên bản dữ liệu chưa nhập xong hoặc bị lỗi.');
        }
        if (! in_array($d['month'], $version->months(), true)) {
            return $this->invalid('month', 'Tháng này không có dữ liệu trong phiên bản đã chọn.');
        }
        if (in_array($d['method'], ClusteringRun::NETWORK_METHODS, true)) {
            $network = isset($d['network_id']) ? GridNetwork::find($d['network_id']) : null;
            if (! $network || $network->region_id !== $version->region_id || $network->status() !== 'ready') {
                return $this->invalid('network_id', 'Vùng chưa có mạng lưới sẵn sàng. Dựng mạng lưới (F3) trước khi chạy DBSCAN cải tiến.');
            }
            $params['network_id'] = $network->id;
        }

        // F4.9: lần chạy dùng mẫu của chính mình → tăng số lần dùng (G10, Redis). Lần chạy lưu bản sao tham số, không trỏ tới mẫu.
        if (isset($d['template_id']) && ConfigTemplate::where('user_id', $request->user()->id)->whereKey($d['template_id'])->exists()) {
            Cache::increment(ConfigTemplate::usesKey((int) $d['template_id']));
        }

        // BUG-R3-A2-1: request trùng tham số xếp hàng qua một khóa, request sau thấy lần chạy của request trước và dùng lại
        try {
            $out = Cache::lock('run:create:'.md5(json_encode($params)), 15)
                ->block(5, fn () => $this->createOrReuse($params, $request->user()->id));
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Đang tạo lần chạy cùng tham số. Thử lại sau ít giây.'], 409);
        }
        if ($out instanceof JsonResponse) {
            return $out;
        }
        $run = $out;
        AuditLogger::log($request->user()->id, 'run.create', 'clustering_run', $run->id);

        return response()->json([...$this->present($run->fresh()), 'reused' => false], 202);
    }

    /** BUG-R1-11, BUG-R2-15: dùng lại lần chạy trùng (đã xong, đang chờ, đang chạy) hoặc tạo mới và đẩy job; gọi trong khóa. */
    private function createOrReuse(array $params, int $userId): ClusteringRun|JsonResponse
    {
        $reused = RunParams::reusable($params) ?? RunParams::inProgress($params);
        if ($reused) {
            return response()->json([...$this->present($reused), 'reused' => true]);
        }
        try {
            $run = ClusteringRun::create([...$params, 'user_id' => $userId, 'status' => 'queued']);
        } catch (QueryException $e) {
            // BUG-R3-A5-4: mạng lưới bị xóa giữa bước kiểm và lúc ghi (khóa ngoại) → 422, không 500
            if (($e->errorInfo[1] ?? null) === 1452 && $params['network_id'] !== null) {
                return $this->invalid('network_id', 'Mạng lưới vừa bị xóa. Chọn hoặc dựng mạng lưới khác.');
            }
            throw $e;
        }
        // BUG-R2-15: lần chạy trùng tạo trước mà không qua khóa (Redis vừa mất khóa) → bỏ lần chạy vừa tạo
        if ($earlier = RunParams::inProgress($params, before: $run->id)) {
            $run->delete();

            return response()->json([...$this->present($earlier), 'reused' => true]);
        }
        try {
            RunDbscanJob::dispatch($run->id);
        } catch (\Throwable $e) {
            // BUG-R1-09: không đẩy được job (Redis lỗi) thì bỏ lần chạy vừa tạo, không để kẹt "queued"
            report($e);
            $run->delete();

            return response()->json(['message' => 'Hàng đợi xử lý tạm thời không sẵn sàng. Thử lại sau ít phút.'], 503);
        }

        return $run;
    }

    #[OA\Get(path: '/api/v1/runs/{id}', summary: 'Chi tiết lần chạy: tham số, trạng thái, chỉ số', tags: ['Phân cụm'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK')])]
    public function show(ClusteringRun $run): JsonResponse
    {
        return response()->json($this->present($run));
    }

    #[OA\Get(path: '/api/v1/runs/{id}/labels', summary: 'Nhãn cụm theo thứ tự ô của /public/regions/{id}/grid (-1 = nhiễu hoặc ô không có trong lần chạy) + tóm tắt từng cụm', tags: ['Phân cụm'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: '{run, labels, clusters}'), new OA\Response(response: 409, description: 'Lần chạy chưa xong')])]
    public function labels(ClusteringRun $run, GridService $grids): JsonResponse
    {
        if ($run->status !== 'done') {
            return response()->json(['message' => 'Lần chạy chưa hoàn thành.'], 409);
        }
        $region = Region::findOrFail($run->datasetVersion->region_id);
        $grid = $grids->grid($region);
        $labels = ClusterSummary::labelsOnGrid($run, $grid['cells'] ?? []);

        return response()->json(['run' => $this->present($run), 'labels' => $labels, 'clusters' => ClusterSummary::forRun($run)]);
    }

    #[OA\Delete(path: '/api/v1/runs/{id}', summary: 'Xóa lần chạy của chính mình (không xóa được khi đã công bố hoặc đang chạy)', tags: ['Phân cụm'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 403, description: 'Không phải lần chạy của bạn'), new OA\Response(response: 409, description: 'Đã công bố / đang chạy')])]
    public function destroy(Request $request, ClusteringRun $run): JsonResponse
    {
        if ($run->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Chỉ xóa được lần chạy của chính bạn.'], 403);
        }
        if ($run->is_published) {
            return response()->json(['message' => 'Lần chạy đã công bố, không xóa được. Hủy công bố trước.'], 409);
        }
        if (in_array($run->status, ['queued', 'running'], true)) {
            return response()->json(['message' => 'Lần chạy đang trong hàng đợi hoặc đang chạy, chưa xóa được.'], 409);
        }
        $run->delete();
        Cache::forget(ClusteringRun::metaKey($run->id));
        AuditLogger::log($request->user()->id, 'run.delete', 'clustering_run', $run->id);

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed> Dùng chung cho PublicationController và API công khai. */
    public function presentRun(ClusteringRun $r): array
    {
        return $this->present($r);
    }

    /** @return array<string, mixed> */
    private function present(ClusteringRun $r): array
    {
        $meta = $r->meta();
        $warning = null;
        if ($r->status === 'done' && $r->n_clusters !== null && $r->n_clusters < 2) {
            $warning = $r->n_clusters === 0
                ? 'Mọi ô đều là nhiễu. Thử tăng ε hoặc giảm MinPts, dùng gợi ý k-distance (F4.2).'
                : 'Chỉ có 1 cụm. Thử giảm ε hoặc tăng MinPts, dùng gợi ý k-distance (F4.2).';
        }

        return [
            'id' => $r->id, 'user_id' => $r->user_id, 'user_name' => $r->user?->name, 'batch_id' => $r->batch_id,
            'dataset_version_id' => $r->dataset_version_id, 'region_id' => $r->datasetVersion?->region_id, 'network_id' => $r->network_id,
            'method' => $r->method, 'month' => $r->month, 'eps' => $r->eps, 'min_pts' => $r->min_pts, 'w_t' => $r->w_t, 'w_s' => $r->w_s, 'w_x' => $r->w_x,
            'delta' => $r->delta,
            'status' => $r->status, 'n_clusters' => $r->n_clusters, 'noise_ratio' => $r->noise_ratio, 'silhouette' => $r->silhouette,
            'davies_bouldin' => $r->davies_bouldin, 'spatial_fragments' => $r->spatial_fragments,
            'within_cluster_sd' => $r->within_cluster_sd, 'largest_cluster_ratio' => $r->largest_cluster_ratio, 'ari_prev_month' => $r->ari_prev_month,
            'runtime_ms' => $r->runtime_ms, 'is_published' => $r->is_published,
            'algo_version' => $meta['algo_version'] ?? null, 'peak_memory_bytes' => $meta['peak_memory_bytes'] ?? null,
            'message' => $r->status === 'failed' ? 'Lần chạy bị lỗi. Kiểm tra tham số rồi chạy lại.' : $warning,
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }

    private function invalid(string $field, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }
}
