<?php

namespace Tests\a5;

use App\Models\ClusteringRun;
use App\Models\GridNetwork;
use App\Models\RunBatch;
use App\Services\Dbscan\RunParams;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Vòng 2, N-12: các chốt "kiểm rồi ghi" không khóa (một lô mỗi người, BUG-R1-11 dùng lại lần chạy đang chờ,
 * BUG-R1-16 mạng lưới đang dựng). Mô phỏng request thứ hai chen vào đúng giữa câu SELECT kiểm tra và câu INSERT:
 * ngay sau khi câu kiểm tra chạy xong (DB::listen), ghi bản ghi mà request song song sẽ ghi. Tiến trình thật
 * cần 2 request FPM song song cùng lúc; ở đây cửa sổ được mở rộng có chủ đích để thấy không có chốt ở tầng CSDL.
 */
class RaceWindowTest extends TestCase
{
    use A5Fixture, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeS3();
        $this->seedRegion();
    }

    /** Chạy $interleave một lần, ngay sau câu SELECT đầu tiên có đủ các mảnh $needles. */
    private function afterCheck(array $needles, Closure $interleave): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $q) use ($needles, $interleave, &$done) {
            if ($done || ! str_starts_with(strtolower($q->sql), 'select')) {
                return;
            }
            foreach ($needles as $n) {
                if (! str_contains($q->sql, $n)) {
                    return;
                }
            }
            $done = true;
            $interleave();
        });
    }

    public function test_one_active_batch_per_user_holds_when_second_request_interleaves(): void
    {
        $u = $this->actingAsRole('researcher');
        Bus::fake();
        $this->afterCheck(['`run_batches`', '`status` in'], fn () => DB::table('run_batches')->insert(
            ['user_id' => $u->id, 'total_runs' => 2, 'done_runs' => 0, 'status' => 'running', 'created_at' => now(), 'updated_at' => now()]));

        $code = $this->postJson('/api/v1/batches', ['dataset_version_id' => $this->versionId, 'methods' => ['baseline'],
            'month_from' => '2023-06', 'month_to' => '2023-07', 'eps' => 0.8, 'min_pts' => 2])->status();

        $active = RunBatch::where('user_id', $u->id)->whereIn('status', ['queued', 'running'])->count();
        $this->assertSame(1, $active, "lô song song ghi giữa kiểm tra và INSERT → POST /batches {$code}, {$active} lô đang chạy cùng người");
    }

    public function test_same_params_run_is_not_created_twice_when_second_request_interleaves(): void
    {
        $u = $this->actingAsRole('researcher');
        Queue::fake();
        $p = RunParams::make($this->versionId, 'baseline', '2023-07', 0.8, 2, 1.0, 1.0, 0.0, null);
        $this->afterCheck(['`clustering_runs`', '`status` in'], fn () => DB::table('clustering_runs')->insert(
            [...$p, 'user_id' => $u->id, 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()]));

        $code = $this->postJson('/api/v1/runs', $this->runParams())->status();

        $n = ClusteringRun::where($p)->count();
        $this->assertSame(1, $n, "lần chạy cùng tham số ghi giữa kiểm tra và INSERT → POST /runs {$code}, {$n} lần chạy trùng");
    }

    public function test_same_params_network_is_not_built_twice_when_second_request_interleaves(): void
    {
        Queue::fake();
        $this->afterCheck(['`grid_networks`', '`h`'], function () {
            $id = DB::table('grid_networks')->insertGetId(['region_id' => $this->regionId, 'h' => 2, 'connectivity' => 8, 'created_at' => now(), 'updated_at' => now()]);
            Cache::forever(GridNetwork::statusKey($id), ['status' => 'building']);
        });

        $code = $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 8, 'h' => 2])->status();

        $n = GridNetwork::where(['region_id' => $this->regionId, 'h' => 2, 'connectivity' => 8])->count();
        $this->assertSame(1, $n, "mạng lưới cùng tham số ghi giữa kiểm tra và INSERT → POST /networks {$code}, {$n} mạng trùng");
    }
}
