<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\RegionResource;
use App\Models\Region;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/** F2.1 quản lý vùng nghiên cứu. Mô tả vùng không có cột trong ERD (G6) nên không lưu. */
class RegionController extends Controller
{
    #[OA\Get(path: '/api/v1/regions', summary: 'Danh sách vùng (researcher, admin)', tags: ['Vùng và dữ liệu'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: 'OK', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/Region')))])]
    public function index(): JsonResponse
    {
        $regions = Region::query()->withExists('activeVersion')->withCount('datasetVersions')->orderBy('id')->get();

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
