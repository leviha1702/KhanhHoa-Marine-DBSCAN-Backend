<?php

namespace Tests\a5;

use App\Models\ClusteringRun;
use App\Models\DatasetVersion;
use App\Models\Region;
use App\Services\Dbscan\RunParams;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\PublishesRegion;
use Tests\TestCase;

/**
 * Tầng hiệu năng (A5), đo 1 request đơn lẻ trên khdb_test_a5 (không phải tải): vùng cỡ thật Khánh Hòa
 * (1.076 ô × 60 tháng = 64.560 số đo). In bảng ms + byte ra STDERR; ngưỡng đọc 500 ms (mục 10.2, đề xuất).
 */
class PerfSingleRequestTest extends TestCase
{
    use A5Fixture, PublishesRegion, RefreshDatabase;

    private const ROWS = 36;

    private const COLS = 30;

    private static array $report = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeS3();
        $this->actingAsRole('admin');
        $this->regionId = Region::create(['name' => 'a5-perf', 'lat_min' => 10.5, 'lat_max' => 13.5, 'lon_min' => 108.8333, 'lon_max' => 111.5])->id;
        $now = now();
        $cells = [];
        for ($r = 0; $r < self::ROWS; $r++) {
            for ($c = 0; $c < self::COLS; $c++) {
                if (count($cells) < 1076) {
                    $cells[] = ['region_id' => $this->regionId, 'row' => $r, 'col' => $c, 'latitude' => 10.5 + $r / 12, 'longitude' => 108.8333 + $c / 12, 'created_at' => $now, 'updated_at' => $now];
                }
            }
        }
        foreach (array_chunk($cells, 1000) as $ch) {
            DB::table('cells')->insert($ch);
        }
        $ids = DB::table('cells')->where('region_id', $this->regionId)->orderBy('id')->pluck('id', DB::raw("CONCAT(`row`, ':', `col`)"));
        $this->versionId = DatasetVersion::create(['region_id' => $this->regionId, 'code' => 'a5-perf', 'period_from' => '2020-01', 'period_to' => '2024-12',
            'file_path' => 'raw/a5/perf.csv', 'is_active' => true])->id;
        mt_srand(5);
        $buf = [];
        for ($y = 2020; $y <= 2024; $y++) {
            for ($m = 1; $m <= 12; $m++) {
                $t = sprintf('%04d-%02d', $y, $m);
                foreach ($cells as $c) {
                    $buf[] = ['cell_id' => $ids[$c['row'].':'.$c['col']], 'dataset_version_id' => $this->versionId, 'time' => $t,
                        'thetao' => 26 + $c['row'] / 10 + mt_rand(0, 100) / 100, 'so' => 33 + $c['col'] / 50 + mt_rand(0, 50) / 100, 'uo' => 0.1, 'vo' => -0.1];
                    if (count($buf) === 4000) {
                        DB::table('observations')->insert($buf);
                        $buf = [];
                    }
                }
            }
        }
        DB::table('observations')->insert($buf);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$report) {
            fwrite(STDERR, "\nA5 đo 1 request (1.076 ô × 60 tháng, khdb_test_a5, cache array lạnh):\n");
            foreach (self::$report as [$name, $ms, $bytes, $q]) {
                fwrite(STDERR, sprintf("  %-44s %8.1f ms %9d B %4d truy vấn\n", $name, $ms, $bytes, $q));
            }
        }
        parent::tearDownAfterClass();
    }

    private function measure(string $name, callable $call): mixed
    {
        $q = 0;
        DB::listen(function () use (&$q) {
            $q++;
        });
        $t = hrtime(true);
        $res = $call();
        $ms = (hrtime(true) - $t) / 1e6;
        $bytes = strlen((string) $res->baseResponse->getContent());
        self::$report[] = [$name, $ms, $bytes, $q];

        return [$res, $ms];
    }

    public function test_public_map_reads_under_500ms_cold(): void
    {
        $this->publishRegion($this->regionId); // BUG-R2-26: API công khai chỉ mở vùng đã công bố
        foreach ([
            'GET public grid' => "/api/v1/public/regions/{$this->regionId}/grid",
            'GET public values 2023-07' => "/api/v1/public/regions/{$this->regionId}/values?month=2023-07",
            'GET public months' => "/api/v1/public/regions/{$this->regionId}/months",
            'GET stats 2023-07' => "/api/v1/dataset-versions/{$this->versionId}/stats?month=2023-07",
            'GET observations page 50' => "/api/v1/dataset-versions/{$this->versionId}/observations?month=2023-07&page=50&per_page=20",
        ] as $name => $url) {
            [$res, $ms] = $this->measure($name, fn () => $this->getJson($url));
            $res->assertOk();
            $this->assertLessThan(500, $ms, $name);
        }
    }

    public function test_network_build_run_and_labels_timings(): void
    {
        [$res] = $this->measure('POST networks 8 hướng (job sync)', fn () => $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 8, 'h' => 1]));
        $net = $res->assertStatus(202)->json('id');
        [$res, $ms] = $this->measure('GET network edges có trọng số', fn () => $this->getJson("/api/v1/networks/{$net}/edges?month=2023-07&alpha=1&beta=1&gamma=0.5"));
        $res->assertOk();
        $this->assertLessThan(500, $ms, 'edges');

        $this->actingAsRole('researcher');
        foreach (['baseline', 'spatial', 'network'] as $method) {
            [$res] = $this->measure("POST runs {$method} (job sync + metrics.py)", fn () => $this->postJson('/api/v1/runs', [
                'dataset_version_id' => $this->versionId, 'method' => $method, 'month' => '2023-07', 'eps' => 0.3, 'min_pts' => 5, 'w_x' => 0.5, 'network_id' => $net]));
            $id = $res->assertStatus(202)->json('id');
            $this->assertSame('done', ClusteringRun::find($id)->status, $method);
        }
        [$res, $ms] = $this->measure('GET runs/{id}/labels', fn () => $this->getJson("/api/v1/runs/{$id}/labels"));
        $res->assertOk();
        $this->assertLessThan(500, $ms, 'labels');
    }

    public function test_month_query_cannot_use_index_on_time(): void
    {
        $plan = DB::selectOne('EXPLAIN SELECT cell_id, thetao FROM observations WHERE dataset_version_id = ? AND time = ?', [$this->versionId, '2023-07']);

        fwrite(STDERR, "\nA5 EXPLAIN observations(version, time): key={$plan->key} key_len={$plan->key_len} rows={$plan->rows} filtered={$plan->filtered}\n");
        $this->assertSame('8', (string) $plan->key_len, 'chỉ dùng được cột đầu dataset_version_id (BIGINT 8 byte) của uniq_observations_…');
    }

    public function test_runs_list_db_queries_constant_but_cache_reads_grow_per_row(): void
    {
        $u = $this->actingAsRole('researcher');
        $make = function (int $n) use ($u) {
            for ($i = 0; $i < $n; $i++) {
                ClusteringRun::create([...RunParams::make($this->versionId, 'baseline', '2023-07', 0.1 + $i / 1000, 5, 1, 1, 0, null), 'user_id' => $u->id, 'status' => 'done']);
            }
        };
        $count = function () {
            $q = 0;
            $c = 0;
            DB::listen(function () use (&$q) {
                $q++;
            });
            Event::listen([CacheHit::class, CacheMissed::class], function () use (&$c) {
                $c++;
            });
            $this->getJson('/api/v1/runs?per_page=100')->assertOk();

            return [$q, $c];
        };
        $make(5);
        [$q5, $c5] = $count();
        $make(45);
        [$q50, $c50] = $count();

        fwrite(STDERR, "\nA5 GET /runs: 5 dòng → {$q5} truy vấn, {$c5} lần đọc cache; 50 dòng → {$q50} truy vấn, {$c50} lần đọc cache\n");
        $this->assertLessThanOrEqual($q5 + 2, $q50, 'số truy vấn CSDL không tăng theo số dòng');
    }
}
