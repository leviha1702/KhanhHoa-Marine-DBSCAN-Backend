<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DatasetVersion;
use App\Support\Paginated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use OpenApi\Attributes as OA;

/** F2.5 xem và thống kê dữ liệu theo tháng (researcher, admin). */
class DataStatsController extends Controller
{
    #[OA\Get(path: '/api/v1/dataset-versions/{id}/stats', summary: 'Số ô hợp lệ, min, max, trung bình, độ lệch chuẩn của T, S, uo, vo trong tháng', tags: ['Vùng và dữ liệu'], security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'month', in: 'query', required: true, schema: new OA\Schema(type: 'string', example: '2023-07')),
        ],
        responses: [new OA\Response(response: 200, description: 'OK'), new OA\Response(response: 404, description: 'Tháng chưa có dữ liệu')])]
    public function stats(Request $request, DatasetVersion $datasetVersion): JsonResponse
    {
        $month = $this->month($request);
        $agg = fn (string $c) => "MIN($c) {$c}_min, MAX($c) {$c}_max, AVG($c) {$c}_mean, STDDEV_POP($c) {$c}_std";
        $r = DB::table('observations')->where('dataset_version_id', $datasetVersion->id)->where('time', $month)
            ->selectRaw('COUNT(*) n, '.implode(', ', array_map($agg, ['thetao', 'so', 'uo', 'vo'])))->first();
        if (! $r || (int) $r->n === 0) {
            return response()->json(['message' => 'Chưa có dữ liệu cho tháng này.'], 404);
        }
        $pack = fn (string $c) => [
            'min' => round((float) $r->{"{$c}_min"}, 4), 'max' => round((float) $r->{"{$c}_max"}, 4),
            'mean' => round((float) $r->{"{$c}_mean"}, 4), 'std' => round((float) $r->{"{$c}_std"}, 4),
        ];

        return response()->json([
            'month' => $month,
            'dataset_version_id' => $datasetVersion->id,
            'valid_cells' => (int) $r->n,
            't' => $pack('thetao'), 's' => $pack('so'), 'u' => $pack('uo'), 'v' => $pack('vo'),
            'months' => $datasetVersion->months(),
        ]);
    }

    #[OA\Get(path: '/api/v1/dataset-versions/{id}/observations', summary: 'Bảng số đo của tháng, phân trang', tags: ['Vùng và dữ liệu'], security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'month', in: 'query', required: true, schema: new OA\Schema(type: 'string', example: '2023-07')),
            new OA\Parameter(name: 'page', in: 'query', schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'per_page', in: 'query', schema: new OA\Schema(type: 'integer', maximum: 200)),
        ],
        responses: [new OA\Response(response: 200, description: '{data, total, page, per_page}')])]
    public function observations(Request $request, DatasetVersion $datasetVersion): JsonResponse
    {
        $month = $this->month($request);
        $q = DB::table('observations as o')->join('cells as c', 'c.id', '=', 'o.cell_id')
            ->where('o.dataset_version_id', $datasetVersion->id)->where('o.time', $month)
            ->orderBy('c.row')->orderBy('c.col')
            ->select(['o.cell_id', 'c.row', 'c.col', 'c.latitude as lat', 'c.longitude as lon', 'o.thetao as t', 'o.so as s', 'o.uo as u', 'o.vo as v']);

        return Paginated::json($q, $request, fn ($o) => [
            'cell_id' => (int) $o->cell_id, 'row' => (int) $o->row, 'col' => (int) $o->col,
            'lat' => (float) $o->lat, 'lon' => (float) $o->lon,
            't' => round((float) $o->t, 4), 's' => round((float) $o->s, 4),
            'u' => $o->u === null ? null : round((float) $o->u, 4), 'v' => $o->v === null ? null : round((float) $o->v, 4),
        ], 200);
    }

    private function month(Request $request): string
    {
        $month = (string) $request->query('month');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            abort(response()->json(['message' => 'Tháng phải có dạng YYYY-MM.', 'errors' => ['month' => ['Định dạng YYYY-MM.']]], 422));
        }

        return $month;
    }
}
