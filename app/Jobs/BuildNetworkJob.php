<?php

namespace App\Jobs;

use App\Models\GridNetwork;
use App\Services\Audit\AuditLogger;
use App\Services\Grid\NetworkBuilder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/** F3.1-F3.3: dựng mạng lưới trong hàng đợi maintenance. */
class BuildNetworkJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $networkId, public int $userId)
    {
        $this->onQueue('maintenance');
    }

    public function handle(NetworkBuilder $builder): void
    {
        $network = GridNetwork::with('region.activeVersion')->find($this->networkId);
        if (! $network) {
            return; // mạng lưới đã bị xóa trước khi job chạy
        }
        if (! $network->region) {
            // BUG-R3-A5-8: vùng bị xóa mềm (N11) sau khi xếp hàng → báo lỗi dễ hiểu, không để lộ lỗi PHP
            Cache::forever(GridNetwork::statusKey($network->id), ['status' => 'failed', 'message' => 'Vùng của mạng lưới đã bị xóa trước khi dựng xong.']);

            return;
        }
        $started = microtime(true);
        $stats = $builder->build($network);
        Cache::forever(GridNetwork::statusKey($network->id), [
            'status' => 'ready', 'finished_at' => now()->toIso8601String(),
            'duration_ms' => (int) round((microtime(true) - $started) * 1000), ...$stats,
        ]);
        AuditLogger::log($this->userId, 'network.build', 'grid_network', $network->id);
        Log::info('network.built', ['network_id' => $network->id, ...$stats]);
    }

    public function failed(Throwable $e): void
    {
        Log::error('network.failed', ['network_id' => $this->networkId, 'error' => $e->getMessage()]);
        Cache::forever(GridNetwork::statusKey($this->networkId), ['status' => 'failed', 'message' => $e->getMessage()]);
    }
}
