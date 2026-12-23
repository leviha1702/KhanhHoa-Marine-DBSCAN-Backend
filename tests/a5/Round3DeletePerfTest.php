<?php

namespace Tests\a5;

use App\Models\Feedback;
use App\Models\Region;
use App\Models\RunBatch;
use App\Models\User;
use App\Services\Dbscan\RunParams;
use App\Services\Reports\ReportStore;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Vòng 3 (A5): thời gian 1 request cho route khu làm việc mới (BUG-R2-26) và các DELETE mới (N11, N12) trên vùng cỡ thật
 * Khánh Hòa (1.076 ô × 60 tháng). Không dùng RefreshDatabase: dữ liệu được commit thật để kết nối thứ hai đo được
 * khóa mà DELETE lô giữ trong giao dịch. Xóa sạch bảng của khdb_test_a5 trước và sau mỗi test (chốt chặn CSDL ở bootstrap).
 * In p50/p95/max ra STDERR; ngưỡng 500 ms (mục 10.2, đề xuất).
 */
class Round3DeletePerfTest extends TestCase
{
    use A5Fixture;

    private const CELLS = 1076;

    private static array $report = [];

    private static array $notes = [];

    private array $cellIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $db = config('database.connections.mysql.database');
        if ($db !== 'khdb_test_a5') {
            $this->fail("CSDL {$db}");
        }
        if (! Schema::hasTable('regions')) {
            $this->artisan('migrate', ['--force' => true]);
        }
        $this->wipe();
        $this->fakeS3();
        Cache::store('array')->flush();
    }

    protected function tearDown(): void
    {
        $this->wipe();
        parent::tearDown();
    }

    private function wipe(): void
    {
        Schema::disableForeignKeyConstraints();
        foreach (Schema::getTableListing(schema: 'khdb_test_a5', schemaQualified: false) as $t) {
            if ($t !== 'migrations') {
                DB::table($t)->truncate();
            }
        }
        Schema::enableForeignKeyConstraints();
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$report) {
            fwrite(STDERR, "\nA5 vòng 3, thời gian 1 request (khdb_test_a5, 1.076 ô × 60 tháng):\n");
            fwrite(STDERR, sprintf("  %-52s %4s %8s %8s %8s %s\n", 'route', 'n', 'p50', 'p95', 'max', 'ghi chú'));
            foreach (self::$report as [$name, $n, $p50, $p95, $max, $note]) {
                fwrite(STDERR, sprintf("  %-52s %4d %8.1f %8.1f %8.1f %s\n", $name, $n, $p50, $p95, $max, $note));
            }
        }
        foreach (self::$notes as $n) {
            fwrite(STDERR, "  · {$n}\n");
        }
        parent::tearDownAfterClass();
    }

    private static function record(string $name, array $ms, string $note = ''): array
    {
        sort($ms);
        $n = count($ms);
        $p = fn (float $q) => $ms[max(0, (int) ceil($q * $n) - 1)];
        self::$report[] = [$name, $n, $p(0.5), $p(0.95), $ms[$n - 1], $note];

        return ['p50' => $p(0.5), 'p95' => $p(0.95), 'max' => $ms[$n - 1]];
    }

    private function timed(callable $call): array
    {
        $t = hrtime(true);
        $res = $call();

        return [$res, (hrtime(true) - $t) / 1e6];
    }

    /** Vùng 1.076 ô × 60 tháng (giống PerfSingleRequestTest), chưa công bố. */
    private function seedBigRegion(): void
    {
        $this->adminId = $this->makeUser('admin')->id;
        $this->regionId = Region::create(['name' => 'a5-r3-perf', 'lat_min' => 10.5, 'lat_max' => 13.5, 'lon_min' => 108.8333, 'lon_max' => 111.5])->id;
        $now = now();
        $cells = [];
        for ($r = 0; $r < 36 && count($cells) < self::CELLS; $r++) {
            for ($c = 0; $c < 30 && count($cells) < self::CELLS; $c++) {
                $cells[] = ['region_id' => $this->regionId, 'row' => $r, 'col' => $c, 'latitude' => 10.5 + $r / 12, 'longitude' => 108.8333 + $c / 12, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        DB::table('cells')->insert($cells);
        $this->cellIds = DB::table('cells')->where('region_id', $this->regionId)->orderBy('id')->pluck('id')->all();
        $this->versionId = DB::table('dataset_versions')->insertGetId(['region_id' => $this->regionId, 'code' => 'a5-r3', 'period_from' => '2020-01', 'period_to' => '2024-12',
            'file_path' => 'raw/a5/r3.csv', 'is_active' => true, 'created_at' => $now, 'updated_at' => $now]);
        mt_srand(3);
        $buf = [];
        foreach ($this->months() as $t) {
            foreach ($this->cellIds as $i => $id) {
                $buf[] = ['cell_id' => $id, 'dataset_version_id' => $this->versionId, 'time' => $t, 'thetao' => 26 + intdiv($i, 30) / 10 + mt_rand(0, 100) / 100,
                    'so' => 33 + ($i % 30) / 50 + mt_rand(0, 50) / 100, 'uo' => 0.1, 'vo' => -0.1];
                if (count($buf) === 5000) {
                    DB::table('observations')->insert($buf);
                    $buf = [];
                }
            }
        }
        DB::table('observations')->insert($buf);
    }

    /** @return list<string> */
    private function months(): array
    {
        $out = [];
        for ($y = 2020; $y <= 2024; $y++) {
            for ($m = 1; $m <= 12; $m++) {
                $out[] = sprintf('%04d-%02d', $y, $m);
            }
        }

        return $out;
    }

    /** Mạng lưới 8 hướng tổng hợp thẳng vào grid_edges (cùng quy tắc kề của NetworkBuilder), trả id. */
    private function syntheticNetwork(): int
    {
        $now = now();
        $id = DB::table('grid_networks')->insertGetId(['region_id' => $this->regionId, 'h' => 1, 'connectivity' => 8, 'node_count' => self::CELLS, 'edge_count' => 0, 'created_at' => $now, 'updated_at' => $now]);
        $at = [];
        foreach ($this->cellIds as $i => $c) {
            $at[intdiv($i, 30).':'.($i % 30)] = $c;
        }
        $edges = [];
        foreach ($this->cellIds as $i => $c) {
            [$r, $col] = [intdiv($i, 30), $i % 30];
            foreach ([[0, 1], [1, 0], [1, 1], [1, -1]] as [$dr, $dc]) {
                if ($b = $at[($r + $dr).':'.($col + $dc)] ?? null) {
                    $edges[] = ['network_id' => $id, 'from_cell_id' => $c, 'to_cell_id' => $b, 'distance' => 9.2];
                }
            }
        }
        foreach (array_chunk($edges, 2000) as $ch) {
            DB::table('grid_edges')->insert($ch);
        }
        DB::table('grid_networks')->where('id', $id)->update(['edge_count' => count($edges)]);
        Cache::forever("network:{$id}:build", ['status' => 'ready']);

        return $id;
    }

    /** Lô đã xong: mỗi (tháng, thuật toán) một lần chạy done kèm 1.076 nhãn. Trả [batchId, runIds]. */
    private function doneBatch(int $userId, array $months, array $methods, ?int $networkId): array
    {
        $now = now();
        $batchId = DB::table('run_batches')->insertGetId(['user_id' => $userId, 'total_runs' => count($months) * count($methods), 'done_runs' => count($months) * count($methods),
            'status' => 'done', 'created_at' => $now, 'updated_at' => $now]);
        $runIds = [];
        $labels = [];
        foreach ($months as $m) {
            foreach ($methods as $method) {
                $net = in_array($method, ['network', 'network_adaptive'], true) ? $networkId : null;
                $p = RunParams::make($this->versionId, $method, $m, 0.3 + $batchId / 1000, 5, 1.0, 1.0, 0.0, $net);
                $rid = DB::table('clustering_runs')->insertGetId([...$p, 'user_id' => $userId, 'batch_id' => $batchId, 'status' => 'done', 'created_at' => $now, 'updated_at' => $now]);
                $runIds[] = $rid;
                foreach ($this->cellIds as $i => $c) {
                    $labels[] = ['run_id' => $rid, 'cell_id' => $c, 'label' => $i % 7 - 1];
                    if (count($labels) === 8000) {
                        DB::table('cluster_labels')->insert($labels);
                        $labels = [];
                    }
                }
            }
        }
        if ($labels) {
            DB::table('cluster_labels')->insert($labels);
        }
        Cache::forever(RunBatch::metaKey($batchId), ['methods' => $methods, 'reused_run_ids' => []]);

        return [$batchId, $runIds];
    }

    public function test_workspace_reads_p95_under_500ms(): void
    {
        $this->seedBigRegion();
        Sanctum::actingAs($this->makeUser('researcher'));
        $cell = $this->cellIds[540];
        $routes = [
            'GET /regions/{id}/grid (khu làm việc)' => "/api/v1/regions/{$this->regionId}/grid",
            'GET /regions/{id}/months' => "/api/v1/regions/{$this->regionId}/months",
            'GET /regions/{id}/values?month=2023-07' => "/api/v1/regions/{$this->regionId}/values?month=2023-07",
            'GET /regions/{id}/cells/{cellId}?month=2023-07' => "/api/v1/regions/{$this->regionId}/cells/{$cell}?month=2023-07",
        ];
        $fails = [];
        foreach ($routes as $name => $url) {
            $cold = [];
            for ($i = 0; $i < 5; $i++) {
                Cache::store('array')->flush();
                [$res, $ms] = $this->timed(fn () => $this->getJson($url));
                $res->assertOk();
                $cold[] = $ms;
            }
            $warm = [];
            for ($i = 0; $i < 20; $i++) {
                [$res, $ms] = $this->timed(fn () => $this->getJson($url));
                $res->assertOk();
                $warm[] = $ms;
            }
            $c = self::record("{$name} lạnh", $cold, strlen((string) $res->getContent()).' B, xóa cache array trước mỗi lần');
            $w = self::record("{$name} ấm", $warm);
            if ($c['p95'] >= 500 || $w['p95'] >= 500) {
                $fails[] = $name;
            }
        }
        $this->assertSame([], $fails, 'p95 ≥ 500 ms');
    }

    public function test_workspace_cell_with_three_published_labels_under_500ms(): void
    {
        $this->seedBigRegion();
        $net = $this->syntheticNetwork();
        $u = $this->makeUser('researcher');
        [, $runIds] = $this->doneBatch($u->id, ['2023-07'], ['baseline', 'spatial', 'network'], $net);
        DB::table('clustering_runs')->whereIn('id', $runIds)->update(['is_published' => true]);
        Sanctum::actingAs($u);
        $ms = [];
        foreach (array_slice($this->cellIds, 0, 20) as $cell) {
            [$res, $t] = $this->timed(fn () => $this->getJson("/api/v1/regions/{$this->regionId}/cells/{$cell}?month=2023-07"));
            $res->assertOk()->assertJsonStructure(['labels' => ['baseline', 'spatial', 'network']]);
            $ms[] = $t;
        }
        $r = self::record('GET /regions/{id}/cells/{cellId} (3 bản công bố)', $ms, '20 ô khác nhau, cache ấm sau lần đầu');
        $this->assertLessThan(500, $r['p95']);
    }

    /** Lô tối đa của Khánh Hòa: 60 tháng × 4 thuật toán = 240 lần chạy, 258.240 nhãn; xóa trong 1 giao dịch, CASCADE. */
    private function biggestBatch(): array
    {
        $this->seedBigRegion();
        $net = $this->syntheticNetwork();
        $u = $this->makeUser('researcher');
        [$batchId, $runIds] = $this->doneBatch($u->id, $this->months(), ['baseline', 'spatial', 'network', 'network_adaptive'], $net);

        return [$u, $batchId, $runIds, DB::table('cluster_labels')->whereIn('run_id', $runIds)->count()];
    }

    public function test_delete_biggest_batch_time(): void
    {
        [$u, $batchId, $runIds, $labels] = $this->biggestBatch();
        $q = [];
        DB::listen(function (QueryExecuted $e) use (&$q) {
            $q[] = [$e->time, mb_substr($e->sql, 0, 40)];
        });
        Sanctum::actingAs($u);
        [$res, $ms] = $this->timed(fn () => $this->deleteJson("/api/v1/batches/{$batchId}"));
        $res->assertOk()->assertJson(['deleted_runs' => 240, 'kept_runs' => 0]);
        $del = collect($q)->first(fn ($x) => str_starts_with($x[1], 'delete from `clustering_runs`'));
        self::record('DELETE /batches/{id} 240 lần chạy', [$ms], "{$labels} nhãn; ".count($q).' truy vấn; câu DELETE+CASCADE '.($del[0] ?? '?').' ms (thời gian giữ khóa)');
        $this->assertSame(0, DB::table('cluster_labels')->whereIn('run_id', $runIds)->count());
        $this->assertLessThan(500, $ms, "DELETE lô 240 lần chạy ({$labels} nhãn) mất {$ms} ms");
    }

    /** Trong lúc giao dịch xóa lô lớn chưa commit, kết nối thứ hai (như job/request khác) đọc và ghi được không. Chỉ ghi nhận, không khẳng định. */
    public function test_delete_biggest_batch_lock_probe(): void
    {
        [$u, $batchId] = $this->biggestBatch();
        $other = $this->makeUser('researcher');
        [, $otherRuns] = $this->doneBatch($other->id, ['2024-12'], ['baseline'], null);
        $otherRun = $otherRuns[0];
        DB::table('cluster_labels')->where('run_id', $otherRun)->delete();

        config(['database.connections.a5probe' => config('database.connections.mysql')]);
        $probe = DB::connection('a5probe');
        $probe->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $probeResult = [];
        $fired = false;
        DB::listen(function (QueryExecuted $q) use ($probe, $otherRun, $other, &$probeResult, &$fired) {
            if ($fired || $q->connectionName !== 'mysql' || ! str_starts_with($q->sql, 'delete from `clustering_runs`')) {
                return;
            }
            $fired = true;
            $try = function (string $name, callable $fn) use ($probe, &$probeResult) {
                $t = hrtime(true);
                $probe->beginTransaction();
                try {
                    $fn();
                    $probeResult[$name] = sprintf('được (%.0f ms)', (hrtime(true) - $t) / 1e6);
                } catch (\Throwable $e) {
                    $probeResult[$name] = sprintf('BỊ CHẶN (%.0f ms): %s', (hrtime(true) - $t) / 1e6, mb_substr($e->getMessage(), 0, 50));
                } finally {
                    $probe->rollBack();
                }
            };
            $try('đọc nhãn lần chạy khác', fn () => $probe->table('cluster_labels')->where('run_id', $otherRun)->count());
            $try('ghi nhãn lần chạy khác (id lớn hơn)', fn () => $probe->table('cluster_labels')->insert(['run_id' => $otherRun, 'cell_id' => $this->cellIds[0], 'label' => 0]));
            $try('tạo lần chạy mới cùng phiên bản dữ liệu', fn () => $probe->table('clustering_runs')->insert([...RunParams::make($this->versionId, 'spatial', '2024-11', 0.77, 5, 1.0, 1.0, 0.0, null),
                'user_id' => $other->id, 'status' => 'queued', 'created_at' => now(), 'updated_at' => now()]));
            $try('cập nhật trạng thái lần chạy khác', fn () => $probe->table('clustering_runs')->where('id', $otherRun)->update(['runtime_ms' => 1]));
        });
        Sanctum::actingAs($u);
        $this->deleteJson("/api/v1/batches/{$batchId}")->assertOk();
        DB::purge('a5probe');
        self::$notes[] = 'Trong lúc DELETE lô 240 lần chạy chưa commit (lock_wait_timeout 1 s): '.json_encode($probeResult, JSON_UNESCAPED_UNICODE);
        $this->assertTrue($fired);
    }

    public function test_delete_routes_p95(): void
    {
        $this->seedBigRegion();
        $u = $this->makeUser('researcher');
        $admin = User::find($this->adminId);

        // N12 lô nhỏ (12 lần chạy × 1.076 nhãn) × 10
        $batches = [];
        for ($i = 0; $i < 10; $i++) {
            $batches[] = $this->doneBatch($u->id, array_slice($this->months(), $i * 4, 4), ['baseline', 'spatial', 'network_adaptive'], null)[0];
        }
        Sanctum::actingAs($u);
        $ms = [];
        foreach ($batches as $b) {
            [$res, $t] = $this->timed(fn () => $this->deleteJson("/api/v1/batches/{$b}"));
            $res->assertOk();
            $ms[] = $t;
        }
        $rB = self::record('DELETE /batches/{id} 12 lần chạy', $ms, '12.912 nhãn mỗi lô');

        // N12 mạng lưới 8 hướng (~4.200 cạnh) × 10
        $nets = array_map(fn () => $this->syntheticNetwork(), range(1, 10));
        $edges = DB::table('grid_edges')->where('network_id', $nets[0])->count();
        Sanctum::actingAs($admin);
        $ms = [];
        foreach ($nets as $n) {
            [$res, $t] = $this->timed(fn () => $this->deleteJson("/api/v1/networks/{$n}"));
            $res->assertOk();
            $ms[] = $t;
        }
        $rN = self::record('DELETE /networks/{id}', $ms, "{$edges} cạnh mỗi mạng");

        // N12 phản hồi có ảnh × 20
        $ms = [];
        for ($i = 0; $i < 20; $i++) {
            $fb = Feedback::create(['user_id' => $u->id, 'type' => 'bug', 'content' => "a5 r3 {$i}", 'status' => 'new']);
            $fb->update(['image_path' => "feedback/{$fb->id}"]);
            Storage::disk('s3')->put("feedback/{$fb->id}/1.png", str_repeat('x', 200_000));
            [$res, $t] = $this->timed(fn () => $this->deleteJson("/api/v1/feedbacks/{$fb->id}"));
            $res->assertOk();
            $this->assertFalse(Storage::disk('s3')->exists("feedback/{$fb->id}/1.png"));
            $ms[] = $t;
        }
        $rF = self::record('DELETE /feedbacks/{id}', $ms, 'kèm 1 ảnh 200 KB (MinIO giả lập bằng đĩa cục bộ)');

        // N12 báo cáo × 20
        Sanctum::actingAs($u);
        $ms = [];
        for ($i = 0; $i < 20; $i++) {
            $r = ReportStore::create($u->id, ['name' => "a5 r3 {$i}", 'format' => 'pdf', 'sections' => []]);
            ReportStore::update($r['id'], ['status' => 'done', 'path' => "reports/{$u->id}/{$r['id']}.pdf"]);
            Storage::disk('s3')->put("reports/{$u->id}/{$r['id']}.pdf", str_repeat('x', 500_000));
            [$res, $t] = $this->timed(fn () => $this->deleteJson("/api/v1/reports/{$r['id']}"));
            $res->assertOk();
            $ms[] = $t;
        }
        $rR = self::record('DELETE /reports/{id}', $ms, 'tệp 500 KB');

        // N12 thông báo: 2.000 của người dùng (1.000 đã đọc) + 20.000 của người khác
        $now = now();
        foreach ([[$u->id, 2000], [$admin->id, 20000]] as [$uid, $n]) {
            foreach (array_chunk(range(1, $n), 2000) as $ch) {
                DB::table('notifications')->insert(array_map(fn ($k) => ['user_id' => $uid, 'type' => 'run_failed', 'title' => "a5 {$k}", 'link' => null,
                    'read_at' => $k % 2 ? $now : null, 'created_at' => $now, 'updated_at' => $now], $ch));
            }
        }
        $ids = DB::table('notifications')->where('user_id', $u->id)->whereNull('read_at')->limit(20)->pluck('id');
        $ms = [];
        foreach ($ids as $id) {
            [$res, $t] = $this->timed(fn () => $this->deleteJson("/api/v1/notifications/{$id}"));
            $res->assertOk();
            $ms[] = $t;
        }
        $rO = self::record('DELETE /notifications/{id}', $ms, '22.000 dòng trong bảng');
        [$res, $t] = $this->timed(fn () => $this->deleteJson('/api/v1/notifications'));
        $res->assertOk()->assertJson(['deleted' => 1000]);
        $rA = self::record('DELETE /notifications (đã đọc)', [$t], 'xóa 1.000 dòng');

        // N11 vùng: 5 vùng rỗng + vùng cỡ thật (có phiên bản, mạng lưới, lần chạy)
        Sanctum::actingAs($admin);
        $ms = [];
        for ($i = 0; $i < 5; $i++) {
            $r = Region::create(['name' => "a5-r3-x{$i}", 'lat_min' => 10, 'lat_max' => 11, 'lon_min' => 109, 'lon_max' => 110]);
            [$res, $t] = $this->timed(fn () => $this->deleteJson("/api/v1/regions/{$r->id}", ['name' => $r->name]));
            $res->assertNoContent();
            $ms[] = $t;
        }
        $rV = self::record('DELETE /regions/{id} vùng rỗng', $ms);
        for ($i = 0; $i < 3; $i++) {
            $this->syntheticNetwork();
        }
        Cache::store('array')->flush();
        [$res, $t] = $this->timed(fn () => $this->deleteJson("/api/v1/regions/{$this->regionId}", ['name' => 'a5-r3-perf']));
        $res->assertNoContent();
        $rK = self::record('DELETE /regions/{id} vùng cỡ thật', [$t], '64.560 số đo, 3 mạng lưới, cache lạnh');

        foreach (compact('rB', 'rN', 'rF', 'rR', 'rO', 'rA', 'rV', 'rK') as $k => $r) {
            $this->assertLessThan(500, $r['p95'], $k);
        }
    }
}
