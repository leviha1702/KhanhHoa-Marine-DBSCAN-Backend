<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use OpenApi\Attributes as OA;
use Throwable;

/** Kiểm tra sức khỏe MySQL, Redis, MinIO (dùng cho `make health`). */
class HealthController extends Controller
{
    #[OA\Get(path: '/api/v1/health', summary: 'Trạng thái MySQL, Redis, MinIO', tags: ['Hệ thống'],
        responses: [new OA\Response(response: 200, description: 'Mọi dịch vụ OK'), new OA\Response(response: 503, description: 'Có dịch vụ lỗi')])]
    public function __invoke(): JsonResponse
    {
        $checks = [
            'mysql' => fn () => DB::select('select 1'),
            'redis' => fn () => Redis::connection()->ping(),
            // BUG-R2-11: chỉ đọc (HEAD object), không ghi/xóa MinIO mỗi lần gọi; mất kết nối hoặc sai quyền thì ném lỗi
            'minio' => fn () => Storage::disk('s3')->exists('health/ping.txt'),
        ];
        $out = [];
        foreach ($checks as $name => $check) {
            $t = microtime(true);
            try {
                $check();
                $out[$name] = ['ok' => true, 'ms' => round((microtime(true) - $t) * 1000, 1)];
            } catch (Throwable $e) {
                report($e);
                $out[$name] = ['ok' => false, 'error' => class_basename($e)];
            }
        }
        $ok = collect($out)->every(fn ($c) => $c['ok']);

        return response()->json(['status' => $ok ? 'ok' : 'degraded', 'checks' => $out, 'time' => now()->toIso8601String()], $ok ? 200 : 503);
    }
}
