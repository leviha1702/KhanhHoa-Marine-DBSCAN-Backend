<?php

namespace App\Services\Queue;

use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/**
 * N6 theo dõi hàng đợi: đọc thẳng các khóa của Laravel trên Redis (queues:{tên}, :delayed, :reserved),
 * ghi thời gian chờ của 200 job gần nhất mỗi hàng khi worker bắt đầu chạy, đọc job lỗi ở failed_jobs.
 */
class QueueMonitor
{
    private const KEEP = 200;

    /** @return list<string> */
    public function queues(): array
    {
        return config('khdb.queues');
    }

    /** Gọi khi worker lấy một job ra (Queue::before). Chỉ ghi cho kết nối redis, không ghi job sync của test. */
    public function recordStart(JobProcessing $event): void
    {
        $queue = $event->job->getQueue();
        if ($event->connectionName !== 'redis' || ! in_array($queue, $this->queues(), true)) {
            return;
        }
        $created = $event->job->payload()['createdAt'] ?? null;
        $now = Carbon::now()->getTimestamp();
        $entry = json_encode(['w' => $created ? max(0, $now - (int) $created) : null, 't' => $now]);
        $key = $this->waitKey($queue);
        $this->redis()->pipeline(function ($pipe) use ($key, $entry) {
            $pipe->lpush($key, $entry);
            $pipe->ltrim($key, 0, self::KEEP - 1);
        });
    }

    public function snapshot(): array
    {
        $redis = $this->redis();
        $now = Carbon::now()->getTimestamp();
        $queues = [];
        foreach ($this->queues() as $q) {
            $oldest = $redis->lindex("queues:{$q}", 0);
            $created = $oldest ? (json_decode($oldest, true)['createdAt'] ?? null) : null;
            $recent = array_map(fn ($e) => json_decode($e, true), $redis->lrange($this->waitKey($q), 0, -1) ?: []);
            $waits = array_values(array_filter(array_column($recent, 'w'), fn ($w) => $w !== null));
            sort($waits);
            $queues[] = [
                'name' => $q,
                'pending' => (int) $redis->llen("queues:{$q}"),
                'delayed' => (int) $redis->zcard("queues:{$q}:delayed"),
                'reserved' => (int) $redis->zcard("queues:{$q}:reserved"),
                'oldest_wait_s' => $created ? max(0, $now - (int) $created) : null,
                'recent' => [
                    'count' => count($waits),
                    'avg_wait_s' => $waits ? round(array_sum($waits) / count($waits), 1) : null,
                    'p95_wait_s' => $waits ? $waits[(int) ceil(0.95 * count($waits)) - 1] : null,
                    'max_wait_s' => $waits ? end($waits) : null,
                    'last_started_at' => isset($recent[0]['t']) ? Carbon::createFromTimestamp($recent[0]['t'])->toIso8601String() : null,
                ],
            ];
        }

        $failed = DB::table('failed_jobs');

        return [
            'queues' => $queues,
            'failed' => [
                'total' => (clone $failed)->count(),
                'by_queue' => (clone $failed)->selectRaw('queue, count(*) as n')->groupBy('queue')->pluck('n', 'queue')->map(fn ($n) => (int) $n),
                'latest' => (clone $failed)->orderByDesc('failed_at')->orderByDesc('id')->limit(20)
                    ->get(['id', 'uuid', 'queue', 'payload', 'exception', 'failed_at'])
                    ->map(fn ($f) => [
                        'id' => $f->id, 'uuid' => $f->uuid, 'queue' => $f->queue,
                        'job' => json_decode($f->payload, true)['displayName'] ?? null,
                        // job_label, target, reason, hint (tiếng Việt) + error (dòng lỗi gốc, bỏ đường dẫn tệp)
                        ...FailedJobExplainer::explain($f->payload, (string) $f->exception),
                        'failed_at' => Carbon::parse($f->failed_at)->toIso8601String(),
                    ]),
            ],
            'checked_at' => Carbon::now()->toIso8601String(),
        ];
    }

    private function waitKey(string $queue): string
    {
        return "khdb:v1:queue:wait:{$queue}";
    }

    private function redis()
    {
        return Redis::connection(config('queue.connections.redis.connection', 'default'));
    }
}
