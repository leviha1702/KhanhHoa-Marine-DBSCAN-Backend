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
            'minio' => function () {
                $disk = Storage::disk('s3');
                $disk->put('health/ping.txt', now()->toIso8601String());
                $disk->delete('health/ping.txt');
            },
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
