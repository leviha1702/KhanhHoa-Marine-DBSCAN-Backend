<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Jobs\DownloadCopernicusJob;
use App\Models\Region;
use App\Services\Import\CopernicusDownloader;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use OpenApi\Attributes as OA;

/** F2.2 tải trực tiếp từ Copernicus Marine theo khung vùng và khoảng tháng; kết quả là bản xem trước để xác nhận nhập. */
class CopernicusDownloadController extends Controller
{
    #[OA\Get(path: '/api/v1/regions/{id}/downloads', summary: 'Các lần tải Copernicus gần đây của vùng (7 ngày, tối đa 10)', tags: ['Vùng và dữ liệu'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        responses: [new OA\Response(response: 200, description: '{configured, dataset, first_month, max_months, items: [{id, status, month_from, month_to, error, error_code, preview}]}')])]
    public function index(Region $region): JsonResponse
    {
        return response()->json([
            'configured' => CopernicusDownloader::configured(),
            'dataset' => CopernicusDownloader::datasetId(),
            'first_month' => config('khdb.copernicus.first_month'),
            'max_months' => (int) config('khdb.copernicus.max_months'),
            'items' => array_map(fn ($s) => $this->public($s), CopernicusDownloader::recent($region)),
        ]);
    }

    #[OA\Post(path: '/api/v1/regions/{id}/downloads', summary: 'Tải GLORYS12V1 (thetao, so, uo, vo, tầng mặt) theo khoảng tháng → 202, job hàng đợi maintenance', tags: ['Vùng và dữ liệu'], security: [['bearerAuth' => []]],
        description: 'Khung tải là khung tọa độ của vùng. Xong job: status=done, preview giống bước xem trước khi tải tệp lên; xác nhận nhập bằng POST /regions/{id}/dataset-versions với preview.upload_id.',
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(required: ['month_from', 'month_to'], properties: [
            new OA\Property(property: 'month_from', type: 'string', example: '2020-01'),
            new OA\Property(property: 'month_to', type: 'string', example: '2020-12'),
        ])),
        responses: [new OA\Response(response: 202, description: 'Đã xếp hàng'), new OA\Response(response: 409, description: 'Vùng đang có lần tải chưa xong'),
            new OA\Response(response: 422, description: 'Khoảng tháng sai'), new OA\Response(response: 503, description: 'Chưa cấu hình tài khoản Copernicus Marine')])]
    public function store(Request $request, Region $region): JsonResponse
    {
        $month = ['required', 'string', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'];
        $d = $request->validate(['month_from' => $month, 'month_to' => $month]);
        $first = (string) config('khdb.copernicus.first_month');
        $max = (int) config('khdb.copernicus.max_months');
        [$fy, $fm] = array_map('intval', explode('-', $d['month_from']));
        [$ty, $tm] = array_map('intval', explode('-', $d['month_to']));
        $count = ($ty - $fy) * 12 + ($tm - $fm) + 1;
        $error = match (true) {
            $count < 1 => ['month_to', 'Tháng kết thúc phải sau hoặc bằng tháng bắt đầu.'],
            $count > $max => ['month_to', "Mỗi lần tải tối đa {$max} tháng."],
            $d['month_from'] < $first => ['month_from', "Dữ liệu GLORYS12V1 bắt đầu từ {$first}."],
            $d['month_to'] > now()->format('Y-m') => ['month_to', 'Không tải được tháng trong tương lai.'],
            default => null,
        };
        if ($error) {
            return response()->json(['message' => $error[1], 'errors' => [$error[0] => [$error[1]]]], 422);
        }
        if (! CopernicusDownloader::configured()) {
            return response()->json(['message' => 'Chưa cấu hình tài khoản Copernicus Marine trên máy chủ (COPERNICUSMARINE_SERVICE_USERNAME/PASSWORD).'], 503);
        }

        try {
            $state = Cache::lock("copernicus:download:lock:{$region->id}", 10)->block(5, function () use ($region, $d, $request) {
                if (CopernicusDownloader::activeFor($region)) {
                    return null;
                }

                return CopernicusDownloader::create($region, $d['month_from'], $d['month_to'], $request->user()->id);
            });
        } catch (LockTimeoutException) {
            $state = null; // BUG-R2-14: request khác đang tạo lần tải cho vùng này → 409 như khi đã có lần tải, không 500
        }
        if (! $state) {
            return response()->json(['message' => 'Vùng này đang có một lần tải chưa xong.'], 409);
        }
        DownloadCopernicusJob::dispatch($state['id'], $region->id, $d['month_from'], $d['month_to'], $request->user()->id);

        return response()->json($this->public(CopernicusDownloader::get($state['id']) ?? $state), 202);
    }

    #[OA\Get(path: '/api/v1/regions/{id}/downloads/{download}', summary: 'Trạng thái một lần tải: queued, downloading, converting, done, failed', tags: ['Vùng và dữ liệu'], security: [['bearerAuth' => []]],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'download', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [new OA\Response(response: 200, description: 'Trạng thái'), new OA\Response(response: 404, description: 'Không có hoặc đã hết hạn')])]
    public function show(Region $region, string $download): JsonResponse
    {
        $state = CopernicusDownloader::get($download);
        abort_if(! $state || ($state['region_id'] ?? null) !== $region->id, 404, 'Không tìm thấy lần tải.');

        return response()->json($this->public($state));
    }

    private function public(array $s): array
    {
        unset($s['user_id']);

        return $s;
    }
}
