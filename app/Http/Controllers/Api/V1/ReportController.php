<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\GenerateReportJob;
use App\Models\DatasetVersion;
use App\Models\Region;
use App\Models\RunBatch;
use App\Services\Audit\AuditLogger;
use App\Services\Evaluation\ComparisonService;
use App\Services\Reports\ReportBuilder;
use App\Services\Reports\ReportStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/** F5.5 xuất báo cáo (nhà nghiên cứu): tạo trong hàng đợi (202), tải về qua API có kiểm quyền, chỉ báo cáo của mình. */
class ReportController extends Controller
{
    #[OA\Get(path: '/api/v1/reports', summary: 'Báo cáo của tôi', tags: ['Đánh giá'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: '{data, total, page, per_page}')])]
    public function index(Request $request): JsonResponse
    {
        $all = ReportStore::forUser($request->user()->id);
        $per = 20;
        $page = max(1, (int) $request->query('page', 1));

        return response()->json(['data' => array_map(fn ($r) => $this->present($r), array_slice($all, ($page - 1) * $per, $per)), 'total' => count($all), 'page' => $page, 'per_page' => $per]);
    }

    #[OA\Post(path: '/api/v1/reports', summary: 'Tạo báo cáo (hàng đợi) → 202', tags: ['Đánh giá'], security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['region_id', 'format', 'sections'], properties: [
            new OA\Property(property: 'region_id', type: 'integer'), new OA\Property(property: 'name', type: 'string', maxLength: 150),
            new OA\Property(property: 'format', type: 'string', enum: ['pdf', 'xlsx', 'csv']),
            new OA\Property(property: 'sections', type: 'array', items: new OA\Items(type: 'string', enum: ReportBuilder::SECTIONS)),
            new OA\Property(property: 'from', type: 'string'), new OA\Property(property: 'to', type: 'string'),
            new OA\Property(property: 'batch_id', type: 'integer', description: 'Lô làm tập so sánh; bỏ trống = lô xong gần nhất của phiên bản đang dùng'),
        ])),
        responses: [new OA\Response(response: 202, description: 'Đang tạo'), new OA\Response(response: 422, description: 'Thiếu nội dung, chưa có lô')])]
    public function store(Request $request, ComparisonService $comparison): JsonResponse
    {
        $d = $request->validate([
            'region_id' => ['required', 'integer', 'exists:regions,id'], 'name' => ['nullable', 'string', 'max:150'],
            'format' => ['required', Rule::in(['pdf', 'xlsx', 'csv'])],
            'sections' => ['required', 'array', 'min:1'], 'sections.*' => ['distinct', Rule::in(ReportBuilder::SECTIONS)],
            'from' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'], 'to' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'batch_id' => ['nullable', 'integer'],
        ], ['sections.required' => 'Chọn ít nhất một nội dung.', 'sections.min' => 'Chọn ít nhất một nội dung.']);
        $region = Region::with('activeVersion')->findOrFail($d['region_id']);
        $batch = isset($d['batch_id']) ? RunBatch::find($d['batch_id']) : ($region->activeVersion ? $comparison->batchesForVersion($region->activeVersion->id, 1)->first() : null);
        $versionRegion = $batch ? DatasetVersion::whereKey($batch->meta()['dataset_version_id'] ?? 0)->value('region_id') : null;
        if (! $batch || (int) $versionRegion !== $region->id) {
            return response()->json(['message' => 'Chưa có lô chạy hàng loạt nào xong cho vùng này. Báo cáo lấy kết quả của một lô (F4.6).', 'errors' => ['batch_id' => ['Không có lô.']]], 422);
        }
        $report = ReportStore::create($request->user()->id, [
            'name' => trim($d['name'] ?? '') ?: 'Báo cáo phân cụm', 'format' => $d['format'], 'sections' => array_values($d['sections']),
            'from' => $d['from'] ?? '0000-01', 'to' => $d['to'] ?? '9999-12', 'region_id' => $region->id, 'batch_id' => $batch->id,
        ]);
        AuditLogger::log($request->user()->id, 'report.create', 'report', $report['id']);
        GenerateReportJob::dispatch($report['id']);

        return response()->json($this->present(ReportStore::find($report['id'])), 202);
    }

    #[OA\Get(path: '/api/v1/reports/{id}/download', summary: 'Tải tệp báo cáo: {filename, mime, encoding: base64, content}', tags: ['Đánh giá'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 404, description: 'Không có hoặc không phải của bạn'), new OA\Response(response: 409, description: 'Chưa tạo xong')])]
    public function download(Request $request, int $report): JsonResponse
    {
        $r = ReportStore::find($report);
        if (! $r || $r['user_id'] !== $request->user()->id) {
            return response()->json(['message' => 'Không tìm thấy báo cáo.'], 404);
        }
        if ($r['status'] !== 'done') {
            return response()->json(['message' => 'Báo cáo chưa tạo xong.'], 409);
        }
        $safe = preg_replace('/[^\pL\pN \-_]+/u', '', $r['name']) ?: 'bao-cao';

        return response()->json([
            'filename' => trim($safe).'.'.$r['ext'], 'mime' => $r['mime'], 'encoding' => 'base64',
            'content' => base64_encode(Storage::disk('s3')->get($r['path'])),
        ]);
    }

    #[OA\Delete(path: '/api/v1/reports/{id}', summary: 'Xóa báo cáo của mình (N12): bỏ thông tin và tệp trên MinIO', tags: ['Báo cáo'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 404, description: 'Không có hoặc không phải của bạn'), new OA\Response(response: 409, description: 'Đang tạo')])]
    public function destroy(Request $request, int $report): JsonResponse
    {
        $r = ReportStore::find($report);
        if (! $r || $r['user_id'] !== $request->user()->id) {
            return response()->json(['message' => 'Không tìm thấy báo cáo.'], 404);
        }
        if (in_array($r['status'], ['queued', 'running'], true)) {
            return response()->json(['message' => 'Báo cáo đang được tạo, chờ xong rồi xóa.'], 409);
        }
        if (! empty($r['path'])) {
            Storage::disk('s3')->delete($r['path']);
        }
        ReportStore::delete($report);
        AuditLogger::log($request->user()->id, 'report.delete', 'report', $report);

        return response()->json(['ok' => true]);
    }

    /** @return array<string, mixed> */
    private function present(array $r): array
    {
        return [
            'id' => $r['id'], 'name' => $r['name'], 'format' => $r['format'], 'status' => $r['status'], 'sections' => $r['sections'],
            'from' => $r['from'], 'to' => $r['to'], 'batch_id' => $r['batch_id'], 'size' => $r['size'] ?? null, 'created_at' => $r['created_at'],
        ];
    }
}
