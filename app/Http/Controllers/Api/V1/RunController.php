<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\RunDbscanJob;
use App\Models\ClusteringRun;
use App\Models\DatasetVersion;
use App\Models\GridNetwork;
use App\Models\Region;
use App\Services\Audit\AuditLogger;
use App\Services\Dbscan\DbscanService;
use App\Services\Grid\GridService;
use App\Support\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
            'network_id' => ['nullable', 'integer'],
        ], [
            'eps.gt' => 'ε phải lớn hơn 0.', 'min_pts.between' => 'MinPts là số nguyên từ 2.', 'min_pts.integer' => 'MinPts là số nguyên từ 2.',
            'w_t.between' => 'Trọng số không âm.', 'w_s.between' => 'Trọng số không âm.', 'w_x.between' => 'Trọng số không âm.',
        ]);
        $version = DatasetVersion::findOrFail($d['dataset_version_id']);
        $params = [
            'dataset_version_id' => $version->id, 'method' => $d['method'], 'month' => $d['month'],
            'eps' => (float) $d['eps'], 'min_pts' => (int) $d['min_pts'],
            'w_t' => (float) ($d['w_t'] ?? 1), 'w_s' => (float) ($d['w_s'] ?? 1),
            'w_x' => $d['method'] === 'baseline' ? 0.0 : (float) ($d['w_x'] ?? 0), 'network_id' => null,
        ];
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

        $reused = ClusteringRun::where($params)->where('status', 'done')->orderByDesc('id')->get()
            ->first(fn (ClusteringRun $r) => ($r->meta()['algo_version'] ?? null) === DbscanService::ALGO_VERSION);
        if ($reused) {
            return response()->json([...$this->present($reused), 'reused' => true]);
        }

        $run = ClusteringRun::create([...$params, 'user_id' => $request->user()->id, 'status' => 'queued']);
        AuditLogger::log($request->user()->id, 'run.create', 'clustering_run', $run->id);
        RunDbscanJob::dispatch($run->id);

        return response()->json([...$this->present($run->fresh()), 'reused' => false], 202);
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
        $byCell = DB::table('cluster_labels')->where('run_id', $run->id)->pluck('label', 'cell_id');
        $labels = array_map(fn ($c) => (int) ($byCell[$c[0]] ?? -1), $grid['cells'] ?? []);

        return response()->json(['run' => $this->present($run), 'labels' => $labels, 'clusters' => $this->summaries($run)]);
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
        \Illuminate\Support\Facades\Cache::forget(ClusteringRun::metaKey($run->id));
        AuditLogger::log($request->user()->id, 'run.delete', 'clustering_run', $run->id);

        return response()->json(['ok' => true]);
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
            'status' => $r->status, 'n_clusters' => $r->n_clusters, 'noise_ratio' => $r->noise_ratio, 'silhouette' => $r->silhouette,
            'davies_bouldin' => $r->davies_bouldin, 'spatial_fragments' => $r->spatial_fragments, 'ari_prev_month' => $r->ari_prev_month,
            'runtime_ms' => $r->runtime_ms, 'is_published' => $r->is_published,
            'algo_version' => $meta['algo_version'] ?? null, 'peak_memory_bytes' => $meta['peak_memory_bytes'] ?? null,
            'message' => $r->status === 'failed' ? 'Lần chạy bị lỗi. Kiểm tra tham số rồi chạy lại.' : $warning,
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }

    /** @return list<array<string, float|int>> kích thước, diện tích (km²), T, S trung bình/min/max mỗi cụm */
    private function summaries(ClusteringRun $run): array
    {
        $cellKm = Region::GRID_STEP * 111.32;
        $rows = DB::table('cluster_labels as l')->join('cells as c', 'c.id', '=', 'l.cell_id')
            ->join('observations as o', fn ($j) => $j->on('o.cell_id', '=', 'l.cell_id')
                ->where('o.dataset_version_id', $run->dataset_version_id)->where('o.time', $run->month))
            ->where('l.run_id', $run->id)->where('l.label', '>=', 0)
            ->groupBy('l.label')->orderBy('l.label')
            ->selectRaw('l.label, COUNT(*) size, SUM(COS(RADIANS(c.latitude))) cos_sum, AVG(o.thetao) t_mean, MIN(o.thetao) t_min, MAX(o.thetao) t_max, AVG(o.so) s_mean, MIN(o.so) s_min, MAX(o.so) s_max')
            ->get();

        return $rows->map(fn ($r) => [
            'label' => (int) $r->label, 'size' => (int) $r->size, 'area_km2' => round($cellKm * $cellKm * (float) $r->cos_sum, 1),
            't_mean' => round((float) $r->t_mean, 3), 't_min' => round((float) $r->t_min, 3), 't_max' => round((float) $r->t_max, 3),
            's_mean' => round((float) $r->s_mean, 3), 's_min' => round((float) $r->s_min, 3), 's_max' => round((float) $r->s_max, 3),
        ])->all();
    }

    private function invalid(string $field, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }
}
