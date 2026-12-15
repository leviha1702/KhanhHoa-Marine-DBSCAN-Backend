<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Queue\QueueMonitor;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/** N6 theo dõi hàng đợi: độ dài từng hàng, thời gian chờ, job lỗi. Chỉ quản trị viên. */
class QueueController extends Controller
{
    #[OA\Get(path: '/api/v1/queues', summary: 'Trạng thái hàng đợi default, batch, maintenance và job lỗi', tags: ['Hệ thống'], security: [['bearerAuth' => []]],
        responses: [new OA\Response(response: 200, description: '{queues: [{name, pending, delayed, reserved, oldest_wait_s, recent}], failed: {total, by_queue, latest}, checked_at}')])]
    public function index(QueueMonitor $monitor): JsonResponse
    {
        return response()->json($monitor->snapshot());
    }
}
