<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\FinalizeBatchJob;
use App\Jobs\RunDbscanJob;
use App\Models\ClusteringRun;
use App\Models\DatasetVersion;
use App\Models\GridNetwork;
use App\Models\Region;
use App\Models\RunBatch;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Dbscan\RunParams;
use App\Support\Paginated;
use Illuminate\Bus\Batch;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/**
 * F4.6 chạy hàng loạt: một cấu hình cho dải tháng × thuật toán, job trên hàng đợi riêng batch (worker-batch),
 * mỗi người một lô đang chạy, dùng lại lần chạy trùng (10.2 #2, #4), tiến độ đọc bộ đếm Redis (10.2 #5).
 */
class BatchController extends Controller
{
    #[OA\Get(path: '/api/v1/batches', summary: 'Các lô của tôi', tags: ['Phân cụm'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: '{data, total, page, per_page}')])]
    public function index(Request $request): JsonResponse
    {
        $q = RunBatch::where('user_id', $request->user()->id)->orderByDesc('id')
            // N11: ẩn lô của vùng đã xóa mềm
            ->whereDoesntHave('runs', fn ($r) => $r->whereIn('dataset_version_id', DatasetVersion::whereIn('region_id', Region::onlyTrashed()->select('id'))->select('id')));

        return Paginated::json($q, $request, fn (RunBatch $b) => $this->present($b));
    }

    #[OA\Post(path: '/api/v1/batches', summary: 'Tạo lô (F4.6) → 202', tags: ['Phân cụm'], security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['dataset_version_id', 'methods', 'month_from', 'month_to', 'eps', 'min_pts'], properties: [
            new OA\Property(property: 'dataset_version_id', type: 'integer'),
            new OA\Property(property: 'methods', type: 'array', items: new OA\Items(type: 'string', enum: ClusteringRun::METHODS)),
            new OA\Property(property: 'month_from', type: 'string', example: '2020-01'), new OA\Property(property: 'month_to', type: 'string', example: '2024-12'),
            new OA\Property(property: 'eps', type: 'number'), new OA\Property(property: 'min_pts', type: 'integer'),
            new OA\Property(property: 'w_t', type: 'number'), new OA\Property(property: 'w_s', type: 'number'),
            new OA\Property(property: 'w_x', type: 'number', description: 'Trọng số tọa độ cho DBSCAN có không gian (F4.4)'),
            new OA\Property(property: 'w_x_network', type: 'number', default: 0, description: 'Trọng số khoảng cách cho DBSCAN cải tiến (F4.5)'),
            new OA\Property(property: 'network_id', type: 'integer', description: 'Cho network, network_adaptive; bỏ trống = mạng lưới mới nhất sẵn sàng của vùng'),
            new OA\Property(property: 'delta', type: 'number', nullable: true, description: 'F4.5: ngưỡng đồng nhất cụm Δ; bỏ trống = không dùng'),
            new OA\Property(property: 'eps_by_method', type: 'object', nullable: true, example: ['baseline' => 0.3, 'spatial' => 0.42, 'network' => 0.59],
                description: 'N8 so sánh công bằng: ε riêng cho từng thuật toán của lô (thường lấy ε gợi ý k-distance của từng thuật toán); thuật toán không có trong đây dùng eps'),
        ])),
        responses: [new OA\Response(response: 202, description: 'Đã tạo lô'), new OA\Response(response: 409, description: 'Đang có lô chạy'), new OA\Response(response: 422, description: 'Tham số sai')])]
    public function store(Request $request): JsonResponse
    {
        $d = $request->validate([
            'dataset_version_id' => ['required', 'integer', 'exists:dataset_versions,id'],
            'methods' => ['required', 'array', 'min:1', 'max:4'], 'methods.*' => ['distinct', Rule::in(ClusteringRun::METHODS)],
            'month_from' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'], 'month_to' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'eps' => ['required', 'numeric', 'gt:0', 'max:100'], 'min_pts' => ['required', 'integer', 'between:2,1000'],
            'w_t' => ['nullable', 'numeric', 'between:0,100'], 'w_s' => ['nullable', 'numeric', 'between:0,100'], 'w_x' => ['nullable', 'numeric', 'between:0,100'],
            'w_x_network' => ['nullable', 'numeric', 'between:0,100'], 'network_id' => ['nullable', 'integer'],
            'delta' => ['nullable', 'numeric', 'gt:0', 'max:100'],
            'eps_by_method' => ['nullable', 'array'], 'eps_by_method.*' => ['numeric', 'gt:0', 'max:100'],
        ], ['methods.required' => 'Chọn ít nhất một thuật toán.', 'methods.min' => 'Chọn ít nhất một thuật toán.', 'eps.gt' => 'ε phải lớn hơn 0.', 'min_pts.between' => 'MinPts là số nguyên từ 2.',
            'delta.gt' => 'Δ phải lớn hơn 0 (bỏ trống nếu không dùng).', 'eps_by_method.*.gt' => 'ε phải lớn hơn 0.']);
        // N8: ε riêng theo thuật toán, chỉ nhận khóa là thuật toán đã chọn.
        $epsBy = array_map('floatval', $d['eps_by_method'] ?? []);
        if ($extra = array_diff(array_keys($epsBy), $d['methods'])) {
            return $this->invalid('eps_by_method', 'ε riêng chỉ đặt cho thuật toán đã chọn (thừa: '.implode(', ', $extra).').');
        }
        $delta = isset($d['delta']) ? (float) $d['delta'] : null;
        $user = $request->user();
        // BUG-R3-A2-1 (lô): request tạo lô của cùng người dùng xếp hàng qua một khóa, request sau thấy lô đang chạy → 409
        try {
            return Cache::lock("batch:create:user:{$user->id}", 30)->block(5, fn () => $this->createBatch($d, $epsBy, $delta, $user));
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Bạn đang có một lô chạy. Chờ lô xong hoặc hủy lô trước khi tạo lô mới.'], 409);
        }
    }

    /** Phần tạo lô của store(), gọi trong khóa theo người dùng. */
    private function createBatch(array $d, array $epsBy, ?float $delta, User $user): JsonResponse
    {
        if (RunBatch::where('user_id', $user->id)->whereIn('status', ['queued', 'running'])->exists()) {
            return response()->json(['message' => 'Bạn đang có một lô chạy. Chờ lô xong hoặc hủy lô trước khi tạo lô mới.'], 409);
        }
        $version = DatasetVersion::findOrFail($d['dataset_version_id']);
        if (! $version->region) {
            return response()->json(['message' => 'Vùng của phiên bản dữ liệu đã bị xóa.'], 404); // BUG-R3-A1-2: N11 vùng xóa mềm
        }
        if ($version->status() !== 'ready') {
            return $this->invalid('dataset_version_id', 'Phiên bản dữ liệu chưa nhập xong hoặc bị lỗi.');
        }
        if ($d['month_from'] > $d['month_to']) {
            return $this->invalid('month_to', 'Tháng kết thúc phải sau tháng bắt đầu.');
        }
        $months = array_values(array_filter($version->months(), fn ($m) => $m >= $d['month_from'] && $m <= $d['month_to']));
        if (! $months) {
            return $this->invalid('month_from', 'Khoảng tháng không có dữ liệu trong phiên bản đã chọn.');
        }
        $wT = (float) ($d['w_t'] ?? 1);
        $wS = (float) ($d['w_s'] ?? 1);
        // Một cấu hình cho nhiều thuật toán: w_x là trọng số tọa độ của F4.4; F4.5 có thành phần khoảng cách riêng w_x_network
        // (mặc định 0) vì cùng một giá trị làm hai ô kề nhau đã cách nhau w_x, dễ biến mọi ô thành nhiễu.
        $wXSpatial = (float) ($d['w_x'] ?? 0);
        $wXNetwork = (float) ($d['w_x_network'] ?? 0);
        if ($wT + $wS <= 0) {
            return $this->invalid('w_t', 'Trọng số nhiệt độ và độ mặn không được cùng bằng 0.');
        }
        $networkId = null;
        if (array_intersect($d['methods'], ClusteringRun::NETWORK_METHODS)) {
            $network = isset($d['network_id'])
                ? GridNetwork::find($d['network_id'])
                : GridNetwork::where('region_id', $version->region_id)->orderByDesc('id')->get()->first(fn ($n) => $n->status() === 'ready');
            if (! $network || $network->region_id !== $version->region_id || $network->status() !== 'ready') {
                return $this->invalid('network_id', 'Vùng chưa có mạng lưới sẵn sàng. Dựng mạng lưới (F3) trước khi chạy DBSCAN cải tiến.');
            }
            $networkId = $network->id;
        }

        $batch = RunBatch::create(['user_id' => $user->id, 'total_runs' => count($months) * count($d['methods']), 'status' => 'running']);
        // BUG-R2-15: hai request cùng qua bước kiểm ở trên thì lô tạo sau tự rút lui (ghi rồi kiểm lại, không cần khóa)
        if (RunBatch::where('user_id', $user->id)->whereIn('status', ['queued', 'running'])->where('id', '<', $batch->id)->exists()) {
            $batch->delete();

            return response()->json(['message' => 'Bạn đang có một lô chạy. Chờ lô xong hoặc hủy lô trước khi tạo lô mới.'], 409);
        }
        $reused = [];
        $jobs = [];
        foreach ($months as $month) {
            foreach ($d['methods'] as $method) {
                $wX = in_array($method, ClusteringRun::NETWORK_METHODS, true) ? $wXNetwork : $wXSpatial;
                $params = RunParams::make($version->id, $method, $month, $epsBy[$method] ?? (float) $d['eps'], (int) $d['min_pts'], $wT, $wS, $wX, $networkId, $delta);
                if ($run = RunParams::reusable($params)) {
                    $reused[] = $run->id;

                    continue;
                }
                $run = ClusteringRun::create([...$params, 'user_id' => $user->id, 'batch_id' => $batch->id, 'status' => 'queued']);
                $jobs[] = new RunDbscanJob($run->id, deferMetrics: true);
            }
        }
        $meta = [
            'dataset_version_id' => $version->id, 'region_id' => $version->region_id, 'methods' => array_values($d['methods']),
            'month_from' => $months[0], 'month_to' => end($months), 'network_id' => $networkId,
            'params' => ['eps' => (float) $d['eps'], 'min_pts' => (int) $d['min_pts'], 'w_t' => $wT, 'w_s' => $wS, 'w_x' => $wXSpatial, 'w_x_network' => $wXNetwork, 'delta' => $delta,
                'eps_by_method' => $epsBy ? array_combine($d['methods'], array_map(fn ($m) => $epsBy[$m] ?? (float) $d['eps'], $d['methods'])) : null],
            'reused_run_ids' => $reused,
        ];
        Cache::forever(RunBatch::metaKey($batch->id), $meta);
        Cache::forever(RunBatch::counterKey($batch->id, 'done'), 0);
        Cache::forever(RunBatch::counterKey($batch->id, 'failed'), 0);
        AuditLogger::log($user->id, 'batch.create', 'run_batch', $batch->id);

        $id = $batch->id;
        try {
            $this->dispatchBatch($id, $jobs);
        } catch (\Throwable $e) {
            // BUG-R1-10: không đẩy được job (Redis lỗi) thì đóng lô và bỏ các lần chạy chưa chạy, không để lô kẹt "running"
            report($e);
            ClusteringRun::where('batch_id', $id)->where('status', 'queued')->delete();
            $batch->update(['status' => 'failed']);

            return response()->json(['message' => 'Hàng đợi xử lý tạm thời không sẵn sàng. Thử lại sau ít phút.'], 503);
        }

        return response()->json($this->present($batch->fresh()), 202);
    }

    /** @param list<RunDbscanJob> $jobs */
    private function dispatchBatch(int $id, array $jobs): void
    {
        if ($jobs) {
            $bus = Bus::batch($jobs)->name("khdb-run-batch-{$id}")->onQueue('batch')->allowFailures()
                ->finally(function (Batch $b) use ($id) {
                    FinalizeBatchJob::dispatch($id);
                })->dispatch();
            if ($fresh = Cache::get(RunBatch::metaKey($id))) {
                Cache::forever(RunBatch::metaKey($id), [...$fresh, 'bus_batch_id' => $bus->id]);
            }
        } else {
            FinalizeBatchJob::dispatch($id);
        }
    }

    #[OA\Get(path: '/api/v1/batches/{id}', summary: 'Tiến độ lô', tags: ['Phân cụm'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 403, description: 'Không phải lô của bạn')])]
    public function show(Request $request, RunBatch $batch): JsonResponse
    {
        if ($batch->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Bạn chỉ xem được lô của chính mình.'], 403);
        }

        return response()->json($this->present($batch));
    }

    #[OA\Post(path: '/api/v1/batches/{id}/cancel', summary: 'Hủy lô: lần chạy đã xong được giữ, lần chạy còn trong hàng đợi bị bỏ', tags: ['Phân cụm'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'Đã hủy'), new OA\Response(response: 409, description: 'Lô đã kết thúc')])]
    public function cancel(Request $request, RunBatch $batch): JsonResponse
    {
        if ($batch->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Bạn chỉ hủy được lô của chính mình.'], 403);
        }
        if (! $batch->isActive()) {
            return response()->json(['message' => 'Lô đã kết thúc, không hủy được.'], 409);
        }
        if ($busId = $batch->meta()['bus_batch_id'] ?? null) {
            Bus::findBatch($busId)?->cancel();
        }
        $batch->runs()->where('status', 'queued')->delete();
        $batch->update(['status' => 'cancelled']);
        AuditLogger::log($request->user()->id, 'batch.cancel', 'run_batch', $batch->id);

        return response()->json($this->present($batch->fresh()));
    }

    #[OA\Delete(path: '/api/v1/batches/{id}', summary: 'Xóa lô của mình (N12): xóa lần chạy của lô, giữ lần chạy lô khác đang dùng lại', tags: ['Phân cụm'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: '{deleted_runs, kept_runs}'), new OA\Response(response: 409, description: 'Lô đang chạy / có lần chạy đã công bố')])]
    public function destroy(Request $request, RunBatch $batch): JsonResponse
    {
        if ($batch->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Bạn chỉ xóa được lô của chính mình.'], 403);
        }
        if ($batch->isActive()) {
            return response()->json(['message' => 'Lô đang chạy. Hủy lô trước rồi xóa.'], 409);
        }
        // BUG-R3-A1-3: lần chạy đang chạy dở (job đã lấy trước khi hủy) thì không xóa, như RunController::destroy
        if ($running = $batch->runs()->where('status', 'running')->count()) {
            return response()->json(['message' => "Lô còn {$running} lần chạy đang chạy dở. Chờ ít giây cho xong rồi xóa."], 409);
        }
        if ($published = $batch->runs()->where('is_published', true)->count()) {
            return response()->json(['message' => "Lô có {$published} lần chạy đã công bố. Hủy công bố trước rồi xóa."], 409);
        }
        // Lần chạy lô khác dùng lại (reused_run_ids trong meta Redis của lô đó) thì giữ, chỉ tách khỏi lô này
        $usedElsewhere = RunBatch::whereKeyNot($batch->id)->get()->flatMap(fn (RunBatch $b) => $b->meta()['reused_run_ids'] ?? [])->map(fn ($id) => (int) $id)->all();
        $ids = $batch->runs()->pluck('id');
        $keep = $ids->intersect($usedElsewhere);
        $drop = $ids->diff($usedElsewhere);
        DB::transaction(function () use ($batch, $keep, $drop) {
            ClusteringRun::whereIn('id', $keep)->update(['batch_id' => null]);
            ClusteringRun::whereIn('id', $drop)->delete(); // cluster_labels xóa theo (CASCADE)
            $batch->delete();
        });
        $drop->each(fn ($id) => Cache::forget(ClusteringRun::metaKey($id)));
        // BUG-R3-A5-2: không để khóa Redis không hết hạn của lô đã xóa
        foreach ([RunBatch::metaKey($batch->id), RunBatch::counterKey($batch->id, 'done'), RunBatch::counterKey($batch->id, 'failed'), RunBatch::counterKey($batch->id, 'notified')] as $key) {
            Cache::forget($key);
        }
        AuditLogger::log($request->user()->id, 'batch.delete', 'run_batch', $batch->id);

        return response()->json(['deleted_runs' => $drop->count(), 'kept_runs' => $keep->count()]);
    }

    /** @return array<string, mixed> */
    private function present(RunBatch $b): array
    {
        $meta = $b->meta();
        $p = $b->progress();

        return [
            'id' => $b->id, 'user_id' => $b->user_id, 'total_runs' => $b->total_runs,
            'done_runs' => $p['done'], 'failed_runs' => $p['failed'], 'reused_runs' => $p['reused'], 'status' => $b->status,
            'methods' => $meta['methods'] ?? [], 'month_from' => $meta['month_from'] ?? null, 'month_to' => $meta['month_to'] ?? null,
            'region_id' => $meta['region_id'] ?? null, 'dataset_version_id' => $meta['dataset_version_id'] ?? null,
            'network_id' => $meta['network_id'] ?? null, 'params' => $meta['params'] ?? null,
            'created_at' => $b->created_at?->toIso8601String(),
        ];
    }

    private function invalid(string $field, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]], 422);
    }
}
