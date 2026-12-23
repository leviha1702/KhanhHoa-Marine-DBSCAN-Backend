<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\ComparisonController;
use App\Models\ClusteringRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** F5.2, F5.3 so sánh trên lô; F5.4 ARI đã lưu; so sánh công khai trên bản công bố. Chỉ đọc chỉ số đã lưu. */
class ComparisonTest extends TestCase
{
    use RefreshDatabase;

    private int $regionId;

    private int $versionId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->actingAsRole('admin');
        $this->regionId = $this->khanhHoa()->id;
        $upload = $this->post("/api/v1/regions/{$this->regionId}/dataset-versions/preview",
            ['file' => UploadedFile::fake()->createWithContent('kh.csv', $this->smallCsv())], ['Accept' => 'application/json'])->json('upload_id');
        $this->versionId = $this->postJson("/api/v1/regions/{$this->regionId}/dataset-versions", ['upload_id' => $upload])->assertStatus(202)->json('id');
        $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 4, 'h' => 1])->assertStatus(202);
    }

    private function batch(array $over = []): int
    {
        return $this->postJson('/api/v1/batches', [...['dataset_version_id' => $this->versionId, 'methods' => ['baseline', 'spatial', 'network'],
            'month_from' => '2023-06', 'month_to' => '2023-07', 'eps' => 0.8, 'min_pts' => 2, 'w_x' => 0.5], ...$over])->assertStatus(202)->json('id');
    }

    public function test_comparison_of_latest_batch_rows_and_series_from_stored_metrics(): void
    {
        $this->actingAsRole('researcher');
        $old = $this->batch(['eps' => 0.9]);
        $new = $this->batch();

        $res = $this->getJson("/api/v1/comparison?dataset_version={$this->versionId}")->assertOk()->assertJsonPath('batch.id', $new)->json();

        $this->assertSame(['baseline', 'spatial', 'network'], array_column($res['rows'], 'method'));
        $this->assertSame([2, 2, 2], array_column($res['rows'], 'months'));
        $expected = ClusteringRun::where('batch_id', $new)->where('method', 'spatial')->avg('noise_ratio');
        $this->assertEqualsWithDelta($expected, $res['rows'][1]['noise_ratio'], 1e-4);
        $this->assertSame(['2023-06', '2023-07'], array_column($res['series'], 'month'));
        $this->assertSame(['baseline', 'spatial', 'network'], array_keys($res['series'][0]['values']));

        $this->getJson("/api/v1/comparison?dataset_version={$this->versionId}&batch_id={$old}&from=2023-07&to=2023-07")
            ->assertJsonPath('batch.id', $old)->assertJsonPath('rows.0.months', 1)->assertJsonCount(1, 'series');
        $this->getJson("/api/v1/comparison/batches?dataset_version={$this->versionId}")->assertOk()->assertJsonPath('0.id', $new)->assertJsonPath('1.id', $old);
    }

    public function test_comparison_does_not_run_algorithm_or_python(): void
    {
        $this->actingAsRole('researcher');
        $this->batch();
        Process::fake();
        $runs = DB::table('clustering_runs')->count();

        $this->getJson("/api/v1/comparison?dataset_version={$this->versionId}")->assertOk();
        $this->getJson("/api/v1/stability?dataset_version={$this->versionId}&method=network")->assertOk();

        Process::assertNothingRan();
        $this->assertSame($runs, DB::table('clustering_runs')->count());
    }

    public function test_stability_returns_stored_ari_by_month(): void
    {
        $this->actingAsRole('researcher');
        $this->batch();

        $rows = $this->getJson("/api/v1/stability?dataset_version={$this->versionId}&method=baseline")->assertOk()->json();

        $this->assertSame(['2023-06', '2023-07'], array_column($rows, 'month'));
        $this->assertNull($rows[0]['ari']);
        $this->assertNotNull($rows[1]['ari']);
        $this->assertEqualsWithDelta(ClusteringRun::find($rows[1]['run_id'])->ari_prev_month, $rows[1]['ari'], 1e-12);
    }

    public function test_no_batch_gives_empty_and_foreign_batch_is_rejected(): void
    {
        $this->actingAsRole('researcher');
        $this->getJson("/api/v1/comparison?dataset_version={$this->versionId}")->assertOk()->assertJsonPath('rows', [])->assertJsonPath('batch', null);
        $this->getJson("/api/v1/comparison?dataset_version={$this->versionId}&batch_id=999999")->assertStatus(422)->assertJsonValidationErrors('batch_id');
        $this->getJson('/api/v1/stability?dataset_version='.$this->versionId)->assertStatus(422)->assertJsonValidationErrors('method');
    }

    public function test_public_comparison_reads_only_published_runs_and_is_cached(): void
    {
        $this->actingAsRole('researcher');
        $this->batch();
        $this->app['auth']->forgetGuards();
        $url = "/api/v1/public/regions/{$this->regionId}/comparison?from=2023-06&to=2023-07";

        $this->getJson($url)->assertNotFound(); // A4-R3-05: vùng chưa công bố → 404 như id không tồn tại

        ClusteringRun::where('method', 'network')->update(['is_published' => true]);
        $this->getJson($url)->assertJsonPath('rows.0.method', 'network')->assertJsonCount(1, 'rows');
        ClusteringRun::where('method', 'baseline')->update(['is_published' => true]);
        $this->getJson($url)->assertJsonCount(1, 'rows'); // còn trong cache
        cache()->forget(ComparisonController::publicCacheKey($this->regionId, '2023-06', '2023-07'));
        $this->getJson($url)->assertJsonCount(2, 'rows');
    }

    public function test_roles(): void
    {
        $this->actingAsRole('admin');
        $this->getJson("/api/v1/comparison?dataset_version={$this->versionId}")->assertOk();
        $this->getJson("/api/v1/stability?dataset_version={$this->versionId}&method=network")->assertStatus(403);
        $this->actingAsRole('viewer');
        $this->getJson("/api/v1/comparison?dataset_version={$this->versionId}")->assertStatus(403);
    }
}
