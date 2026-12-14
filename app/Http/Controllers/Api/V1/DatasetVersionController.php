<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\DatasetVersionResource;
use App\Jobs\ImportDatasetJob;
use App\Models\ClusteringRun;
use App\Models\DatasetVersion;
use App\Models\Region;
use App\Services\Audit\AuditLogger;
use App\Services\Import\CsvImporter;
use App\Services\Import\NetcdfConverter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

/** F2.3 nhập CSV (2 bước: xem trước → xác nhận), F2.4 tiền xử lý (trong job), F2.6 phiên bản dữ liệu. */
class DatasetVersionController extends Controller
{
    #[OA\Get(path: '/api/v1/regions/{id}/dataset-versions', summary: 'Các phiên bản dữ liệu của vùng', tags: ['Vùng và dữ liệu'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/DatasetVersion')))])]
    public function index(Region $region): JsonResponse
    {
        return response()->json(DatasetVersionResource::collection($region->datasetVersions()->orderByDesc('id')->get()));
    }

    #[OA\Post(path: '/api/v1/regions/{id}/dataset-versions/preview', summary: 'Bước 1: tải CSV hoặc NetCDF (.nc, F2.2) lên, kiểm cột, xem 20 dòng đầu và thống kê', tags: ['Vùng và dữ liệu'], security: [['bearerAuth' => []]],
        description: 'Cột bắt buộc: time,row,col,latitude,longitude,thetao,so,uo,vo. Tệp ≤ 50 MB. Tệp .nc (GLORYS12V1, biến thetao, so, uo, vo) được chuyển sang CSV bằng python/to_csv.py, trả thêm source. CSV lưu MinIO raw/{region}/{sha256}.csv, .nc gốc lưu cạnh với đuôi .nc.',
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(required: ['file'], properties: [
            new OA\Property(property: 'file', type: 'string', format: 'binary'),
        ]))),
        responses: [new OA\Response(response: 200, description: 'Xem trước: upload_id, rows, total_rows, valid_rows, skipped_rows, errors, warnings, existing_version'),
            new OA\Response(response: 422, description: 'Không phải CSV, quá 50 MB hoặc thiếu cột')])]
    public function preview(Request $request, Region $region, CsvImporter $importer, NetcdfConverter $converter): JsonResponse
    {
        $upload = $request->file('file');
        $isNc = $upload instanceof UploadedFile && strtolower($upload->getClientOriginalExtension()) === 'nc';
        if (! $isNc) {
            $request->validate(['file' => ['required', 'file', 'max:51200', 'mimes:csv,txt', 'mimetypes:text/csv,text/plain,application/csv,application/vnd.ms-excel']],
                ['file.max' => 'Tệp vượt quá 50 MB.', 'file.mimes' => 'Chỉ nhận tệp CSV hoặc NetCDF (.nc).', 'file.mimetypes' => 'Chỉ nhận tệp CSV hoặc NetCDF (.nc).']);
            $preview = $importer->preview($upload, $region);
        } else {
            // F2.2: NetCDF → CSV (Python), rồi đi đúng đường xem trước CSV; tệp .nc gốc lưu cạnh CSV trên MinIO.
            $request->validate(['file' => ['required', 'file', 'max:51200']], ['file.max' => 'Tệp vượt quá 50 MB.']);
            if (! NetcdfConverter::isNetcdf($upload->getRealPath())) {
                return response()->json(['message' => 'Tệp .nc không đúng định dạng NetCDF.', 'errors' => ['file' => ['Tệp .nc không đúng định dạng NetCDF.']]], 422);
            }
            $conv = $converter->convert($upload, $region);
            if (isset($conv['error'])) {
                return response()->json(['message' => $conv['error'], 'errors' => ['file' => [$conv['error']]]], 422);
            }
            try {
                $csv = new UploadedFile($conv['csv'], pathinfo($upload->getClientOriginalName(), PATHINFO_FILENAME).'.csv', 'text/csv', null, true);
                $preview = $importer->preview($csv, $region);
            } finally {
                @unlink($conv['csv']);
            }
            if (! isset($preview['error'])) {
                $ncPath = "raw/{$region->id}/{$preview['upload_id']}.nc";
                if (! Storage::disk('s3')->exists($ncPath)) {
                    Storage::disk('s3')->putFileAs("raw/{$region->id}", $upload, "{$preview['upload_id']}.nc");
                }
                $preview['source'] = ['format' => 'netcdf', 'file_name' => $upload->getClientOriginalName(), ...$conv['summary']];
            }
        }
        if (isset($preview['error'])) {
            return response()->json(['message' => $preview['error'], 'errors' => ['file' => [$preview['error']]]], 422);
        }
        Cache::put("upload:{$region->id}:{$preview['upload_id']}", [
            'period_from' => $preview['period_from'], 'period_to' => $preview['period_to'], 'file_name' => $preview['file_name'],
        ], now()->addDay());

        return response()->json($preview);
    }

    #[OA\Post(path: '/api/v1/regions/{id}/dataset-versions', summary: 'Bước 2: xác nhận nhập (job hàng đợi maintenance) → 202', tags: ['Vùng và dữ liệu'], security: [['bearerAuth' => []]],
        description: 'Cùng tệp (cùng sha256) → dùng lại phiên bản cũ, không sinh dòng trùng. on_duplicate: skip (bỏ qua ô-tháng đã có) hoặc overwrite (ghi đè).',
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['upload_id'], properties: [
            new OA\Property(property: 'upload_id', type: 'string', description: 'Từ bước xem trước'),
            new OA\Property(property: 'code', type: 'string', maxLength: 20),
            new OA\Property(property: 'on_duplicate', type: 'string', enum: ['skip', 'overwrite']),
        ])),
        responses: [new OA\Response(response: 202, description: 'Đang nhập', content: new OA\JsonContent(ref: '#/components/schemas/DatasetVersion')),
            new OA\Response(response: 409, description: 'Phiên bản này đang được nhập'), new OA\Response(response: 422, description: 'upload_id hết hạn')])]
    public function store(Request $request, Region $region): JsonResponse
    {
        $data = $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'code' => ['nullable', 'string', 'max:20'],
            'on_duplicate' => ['nullable', Rule::in(['skip', 'overwrite'])],
        ]);
        $upload = Cache::get("upload:{$region->id}:{$data['upload_id']}");
        $path = CsvImporter::rawPath($region->id, $data['upload_id']);
        if (! $upload || ! $upload['period_from'] || ! Storage::disk('s3')->exists($path)) {
            return response()->json(['message' => 'Phiên tải lên đã hết hạn hoặc tệp không có dòng hợp lệ. Tải tệp lên lại.', 'errors' => ['upload_id' => ['Không hợp lệ.']]], 422);
        }

        $version = DB::transaction(function () use ($region, $path, $upload, $data) {
            $v = DatasetVersion::where('region_id', $region->id)->where('file_path', $path)->lockForUpdate()->first();
            if ($v && $v->status() === 'importing') {
                return null;
            }

            return $v ?? DatasetVersion::create([
                'region_id' => $region->id,
                'code' => $data['code'] ?? 'GLO12-'.now()->format('ymd-Hi'),
                'period_from' => $upload['period_from'],
                'period_to' => $upload['period_to'],
                'file_path' => $path,
                'is_active' => false,
            ]);
        });
        if (! $version) {
            return response()->json(['message' => 'Tệp này đang được nhập, chờ xong rồi thử lại.'], 409);
        }
        if (! empty($data['code']) && $version->code !== $data['code']) {
            $version->update(['code' => $data['code']]);
        }

        $mode = $data['on_duplicate'] ?? 'skip';
        Cache::forever(DatasetVersion::importKey($version->id), [
            'status' => 'importing', 'mode' => $mode, 'queued_at' => now()->toIso8601String(), 'file_name' => $upload['file_name'],
        ]);
        ImportDatasetJob::dispatch($version->id, $mode, $request->user()->id);

        return response()->json(new DatasetVersionResource($version), 202);
    }

    #[OA\Get(path: '/api/v1/dataset-versions/{id}', summary: 'Chi tiết phiên bản, kèm báo cáo nhập (import)', tags: ['Vùng và dữ liệu'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/DatasetVersion'))])]
    public function show(DatasetVersion $datasetVersion): JsonResponse
    {
        return response()->json(new DatasetVersionResource($datasetVersion));
    }

    #[OA\Patch(path: '/api/v1/dataset-versions/{id}', summary: 'Kích hoạt phiên bản (phiên bản khác của vùng chuyển sang Lưu trữ), đổi mã', tags: ['Vùng và dữ liệu'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(content: new OA\JsonContent(properties: [
            new OA\Property(property: 'is_active', type: 'boolean', example: true), new OA\Property(property: 'code', type: 'string', maxLength: 20),
        ])),
        responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 409, description: 'Phiên bản chưa nhập xong')])]
    public function update(Request $request, DatasetVersion $datasetVersion): JsonResponse
    {
        $data = $request->validate(['is_active' => ['sometimes', 'accepted'], 'code' => ['sometimes', 'string', 'max:20']]);
        if (! empty($data['is_active'])) {
            if ($datasetVersion->status() !== 'ready') {
                return response()->json(['message' => 'Phiên bản chưa nhập xong hoặc nhập lỗi, chưa kích hoạt được.'], 409);
            }
            DB::transaction(function () use ($datasetVersion) {
                DatasetVersion::where('region_id', $datasetVersion->region_id)->lockForUpdate()->get();
                DatasetVersion::where('region_id', $datasetVersion->region_id)->where('id', '!=', $datasetVersion->id)->update(['is_active' => false]);
                $datasetVersion->forceFill(['is_active' => true])->save();
            });
            Cache::forget(Region::gridCacheKey($datasetVersion->region_id));
            AuditLogger::log($request->user()->id, 'dataset.activate', 'dataset_version', $datasetVersion->id);
        }
        if (isset($data['code'])) {
            $datasetVersion->update(['code' => $data['code']]);
            AuditLogger::log($request->user()->id, 'dataset.update', 'dataset_version', $datasetVersion->id);
        }

        return response()->json(new DatasetVersionResource($datasetVersion->fresh()));
    }

    #[OA\Delete(path: '/api/v1/dataset-versions/{id}', summary: 'Xóa phiên bản (không xóa phiên bản đang dùng; có lần chạy phụ thuộc thì cần confirm=1)', tags: ['Vùng và dữ liệu'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'confirm', in: 'query', schema: new OA\Schema(type: 'integer', enum: [0, 1]), description: 'Xác nhận xóa cả lần chạy phụ thuộc (F2.6)')],
        responses: [new OA\Response(response: 200, description: 'Đã xóa, kèm số số đo và số lần chạy đã xóa'),
            new OA\Response(response: 409, description: 'Đang dùng, đang nhập, có bản công bố, hoặc có lần chạy phụ thuộc chưa xác nhận ({dependent_runs, runs})')])]
    public function destroy(Request $request, DatasetVersion $datasetVersion): JsonResponse
    {
        if ($datasetVersion->is_active) {
            return response()->json(['message' => 'Không xóa được phiên bản đang dùng. Kích hoạt phiên bản khác trước.'], 409);
        }
        if ($datasetVersion->status() === 'importing') {
            return response()->json(['message' => 'Phiên bản đang được nhập, chưa xóa được.'], 409);
        }
        // F2.6: lần chạy phụ thuộc phải được liệt kê và xác nhận (?confirm=1); có bản công bố thì không xóa được.
        $runs = ClusteringRun::where('dataset_version_id', $datasetVersion->id);
        if ((clone $runs)->where('is_published', true)->exists()) {
            return response()->json(['message' => 'Phiên bản có kết quả đã công bố. Hủy công bố trước khi xóa.'], 409);
        }
        if ((clone $runs)->whereIn('status', ['queued', 'running'])->exists()) {
            return response()->json(['message' => 'Có lần chạy đang dùng phiên bản này. Chờ chạy xong rồi xóa.'], 409);
        }
        $runIds = (clone $runs)->orderBy('id')->pluck('id');
        if ($runIds->isNotEmpty() && ! $request->boolean('confirm')) {
            return response()->json([
                'message' => "Phiên bản có {$runIds->count()} lần chạy phụ thuộc. Xác nhận để xóa cả các lần chạy này.",
                'dependent_runs' => $runIds->count(), 'runs' => $runIds->take(50)->values(),
            ], 409);
        }
        ClusteringRun::whereIn('id', $runIds)->delete();
        foreach ($runIds as $id) {
            Cache::forget(ClusteringRun::metaKey($id));
        }
        $rows = $datasetVersion->observations()->count();
        $path = $datasetVersion->file_path;
        $datasetVersion->forgetDerivedCache();
        $datasetVersion->delete();
        Cache::forget(DatasetVersion::importKey($datasetVersion->id));
        if (! DatasetVersion::where('file_path', $path)->exists()) {
            // Xóa cả tệp .nc gốc (F2.2) nằm cạnh CSV nếu có.
            Storage::disk('s3')->delete([$path, preg_replace('/\.csv$/', '.nc', $path)]);
        }
        AuditLogger::log($request->user()->id, 'dataset.delete', 'dataset_version', $datasetVersion->id);

        return response()->json(['ok' => true, 'deleted_observations' => $rows, 'deleted_runs' => $runIds->count()]);
    }
}
