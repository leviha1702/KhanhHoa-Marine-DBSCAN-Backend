<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\RegionResource;
use App\Models\Region;
use App\Services\Grid\GridService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * API công khai cho trang bản đồ (không cần đăng nhập): F6.1 hiển thị vùng, F6.2 bản đồ nhiệt độ/độ mặn theo tháng.
 * Đợt 1 chưa có bản công bố (F4.8), nên danh sách vùng công khai là vùng đã có phiên bản dữ liệu đang dùng.
 */
class PublicController extends Controller
{
    public function __construct(private readonly GridService $grids) {}

    #[OA\Get(path: '/api/v1/public/regions', summary: 'Vùng đã có dữ liệu đang dùng', tags: ['Công khai'],
        responses: [new OA\Response(response: 200, description: 'OK', content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/Region')))])]
    public function regions(): JsonResponse
    {
        $regions = Region::query()->whereHas('activeVersion')->withExists('activeVersion')->orderBy('id')->get();

        return response()->json(RegionResource::collection($regions))->header('Cache-Control', 'public, max-age=60');
    }

    #[OA\Get(path: '/api/v1/public/regions/{id}/grid', summary: 'Hình học lưới: ô [id,row,col,lat,lon], bước 1/12°, tháng, miền giá trị', tags: ['Công khai'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 404, description: 'Vùng chưa có dữ liệu')])]
    public function grid(Request $request, Region $region): JsonResponse
    {
        $grid = $this->grids->grid($region);
        if (! $grid) {
            return response()->json(['message' => 'Vùng chưa có dữ liệu ô lưới.'], 404);
        }
        $etag = '"grid-'.$grid['dataset_version_id'].'-'.count($grid['cells']).'"';
        if ($request->header('If-None-Match') === $etag) {
            return response()->json(null, 304)->header('ETag', $etag);
        }

        return response()->json($grid)->header('ETag', $etag)->header('Cache-Control', 'public, max-age=300');
    }

    #[OA\Get(path: '/api/v1/public/regions/{id}/months', summary: 'Tháng có dữ liệu; tháng có bản công bố theo thuật toán (rỗng ở Đợt 1)', tags: ['Công khai'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: '{months, published}')])]
    public function months(Region $region): JsonResponse
    {
        $grid = $this->grids->grid($region);

        return response()->json(['months' => $grid['months'] ?? [], 'published' => (object) []]);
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
        $values = $this->grids->values($region, $month);
        if (! $values) {
            return response()->json(['message' => 'Chưa có dữ liệu cho tháng này.'], 404);
        }

        return response()->json($values)->header('Cache-Control', 'public, max-age=300');
    }
}
