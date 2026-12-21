<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\RegionResource;
use App\Models\ClusteringRun;
use App\Models\DatasetVersion;
use App\Models\GridNetwork;
use App\Models\Region;
use App\Services\Audit\AuditLogger;
use App\Services\Import\CopernicusDownloader;
use App\Services\Publication\PublishService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/** F2.1 quản lý vùng nghiên cứu. Mô tả vùng không có cột trong ERD (G6) nên không lưu. */
class RegionController extends Controller
{
    #[OA\Get(path: '/api/v1/regions', summary: 'Danh sách vùng (researcher, admin)', tags: ['Vùng và dữ liệu'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'status', in: 'query', description: 'deleted: chỉ vùng đã xóa mềm (quản trị viên)', schema: new OA\Schema(type: 'string', enum: ['deleted']))],
        responses: [new OA\Response(response: 200, description: 'OK', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/Region')))])]
    public function index(Request $request): JsonResponse
    {
        $deleted = $request->query('status') === 'deleted';
        if ($deleted && ! $request->user()->can('regions.write')) {
            abort(403);
        }
        $regions = ($deleted ? Region::onlyTrashed() : Region::query())->withExists('activeVersion')->withCount('datasetVersions')->orderBy('id')->get();

        return response()->json(RegionResource::collection($regions));
    }

    #[OA\Get(path: '/api/v1/regions/{id}', summary: 'Chi tiết vùng', tags: ['Vùng và dữ liệu'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/Region')), new OA\Response(response: 404, description: 'Không tìm thấy')])]
    public function show(Region $region): JsonResponse
    {
        return response()->json(new RegionResource($region));
    }

    #[OA\Post(path: '/api/v1/regions', summary: 'Khai báo vùng theo khung tọa độ', tags: ['Vùng và dữ liệu'], security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['name', 'lat_min', 'lat_max', 'lon_min', 'lon_max'], properties: [
            new OA\Property(property: 'name', type: 'string', example: 'Khánh Hòa'),
            new OA\Property(property: 'lat_min', type: 'number', example: 10.5), new OA\Property(property: 'lat_max', type: 'number', example: 13.5),
            new OA\Property(property: 'lon_min', type: 'number', example: 108.8333), new OA\Property(property: 'lon_max', type: 'number', example: 111.5),
        ])),
        responses: [new OA\Response(response: 201, description: 'Đã tạo'), new OA\Response(response: 422, description: 'min ≥ max hoặc ngoài giới hạn')])]
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $region = Region::create($data);
        AuditLogger::log($request->user()->id, 'region.create', 'region', $region->id);

        return response()->json(new RegionResource($region), 201);
    }

    #[OA\Patch(path: '/api/v1/regions/{id}', summary: 'Sửa vùng (đã có dữ liệu thì chỉ sửa tên)', tags: ['Vùng và dữ liệu'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(content: new OA\JsonContent(properties: [
            new OA\Property(property: 'name', type: 'string'), new OA\Property(property: 'lat_min', type: 'number'), new OA\Property(property: 'lat_max', type: 'number'),
            new OA\Property(property: 'lon_min', type: 'number'), new OA\Property(property: 'lon_max', type: 'number'),
        ])),
        responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 422, description: 'Vùng đã có dữ liệu: không sửa tọa độ')])]
    public function update(Request $request, Region $region): JsonResponse
    {
        $data = $this->validated($request, $region);
        $coords = array_intersect_key($data, array_flip(['lat_min', 'lat_max', 'lon_min', 'lon_max']));
        $changed = array_filter($coords, fn ($v, $k) => abs((float) $v - (float) $region->{$k}) > 1e-9, ARRAY_FILTER_USE_BOTH);
        if ($changed && $region->datasetVersions()->exists()) {
            return response()->json(['message' => 'Vùng đã có dữ liệu: chỉ sửa được tên.', 'errors' => array_map(fn () => ['Không sửa tọa độ khi vùng đã có dữ liệu.'], $changed)], 422);
        }
        $region->update($data);
        AuditLogger::log($request->user()->id, 'region.update', 'region', $region->id);

        return response()->json(new RegionResource($region));
    }

    #[OA\Delete(path: '/api/v1/regions/{id}', summary: 'Xóa mềm vùng (N11): ẩn khỏi danh sách, bản đồ công khai, lần chạy; giữ dữ liệu, khôi phục được', tags: ['Vùng và dữ liệu'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['name'], properties: [
            new OA\Property(property: 'name', type: 'string', description: 'Gõ lại đúng tên vùng để xác nhận'),
        ])),
        responses: [new OA\Response(response: 204, description: 'Đã xóa mềm'), new OA\Response(response: 422, description: 'Tên xác nhận sai'),
            new OA\Response(response: 409, description: 'Vùng đang có việc chạy dở (tải, nhập, dựng mạng, phân cụm)')])]
    public function destroy(Request $request, Region $region): JsonResponse
    {
        $name = $request->validate(['name' => ['required', 'string', 'max:100']])['name'];
        if (trim($name) !== $region->name) {
            return response()->json(['message' => 'Tên xác nhận không khớp tên vùng.', 'errors' => ['name' => ['Gõ đúng tên vùng để xác nhận xóa.']]], 422);
        }
        if ($busy = $this->busyWork($region)) {
            return response()->json(['message' => "Vùng đang có việc chạy dở ({$busy}). Chờ xong rồi xóa."], 409);
        }
        $region->delete();
        PublishService::bumpCache($region->id);
        AuditLogger::log($request->user()->id, 'region.delete', 'region', $region->id);

        return response()->json(null, 204);
    }

    #[OA\Post(path: '/api/v1/regions/{id}/restore', summary: 'Khôi phục vùng đã xóa mềm (N11): dữ liệu, mạng lưới, lần chạy, bản công bố hiện lại như trước', tags: ['Vùng và dữ liệu'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK', content: new OA\JsonContent(ref: '#/components/schemas/Region')), new OA\Response(response: 422, description: 'Vùng chưa bị xóa')])]
    public function restore(Request $request, Region $region): JsonResponse
    {
        if (! $region->trashed()) {
            return response()->json(['message' => 'Vùng chưa bị xóa.'], 422);
        }
        $region->restore();
        PublishService::bumpCache($region->id);
        AuditLogger::log($request->user()->id, 'region.restore', 'region', $region->id);

        return response()->json(new RegionResource($region->fresh()));
    }

    /** Việc nền chưa xong của vùng: job của vùng đã xóa không còn đọc được vùng (quan hệ loại vùng xóa mềm) nên phải chờ xong. */
    private function busyWork(Region $region): ?string
    {
        $versions = $region->datasetVersions()->get();
        $runs = ClusteringRun::whereIn('dataset_version_id', $versions->pluck('id'))->whereIn('status', ['queued', 'running'])->count();
        $busy = array_filter([
            CopernicusDownloader::activeFor($region) ? 'đang tải từ Copernicus' : null,
            $versions->contains(fn (DatasetVersion $v) => $v->status() === 'importing') ? 'đang nhập dữ liệu' : null,
            $region->networks()->get()->contains(fn (GridNetwork $n) => $n->status() === 'building') ? 'đang dựng mạng lưới' : null,
            $runs ? "{$runs} lần chạy chưa xong" : null,
        ]);

        return $busy ? implode(', ', $busy) : null;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?Region $region = null): array
    {
        $req = $region ? 'sometimes' : 'required';
        $data = $request->validate([
            'name' => [$req, 'string', 'max:100'],
            'lat_min' => [$req, 'numeric', 'between:-90,90'],
            'lat_max' => [$req, 'numeric', 'between:-90,90'],
            'lon_min' => [$req, 'numeric', 'between:-180,180'],
            'lon_max' => [$req, 'numeric', 'between:-180,180'],
        ]);
        $m = fn ($k) => (float) ($data[$k] ?? $region?->{$k});
        $errors = [];
        if (! ($m('lat_min') < $m('lat_max'))) {
            $errors['lat_max'] = ['Vĩ độ max phải lớn hơn vĩ độ min.'];
        }
        if (! ($m('lon_min') < $m('lon_max'))) {
            $errors['lon_max'] = ['Kinh độ max phải lớn hơn kinh độ min.'];
        }
        if ($errors) {
            abort(response()->json(['message' => 'Dữ liệu chưa hợp lệ.', 'errors' => $errors], 422));
        }
        if (isset($data['name'])) {
            $data['name'] = trim($data['name']);
        }

        return $data;
    }
}
