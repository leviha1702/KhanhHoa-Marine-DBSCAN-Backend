<?php

namespace Tests\Feature;

use App\Jobs\RunDbscanJob;
use App\Models\ClusteringRun;
use App\Services\Dbscan\DbscanService;
use App\Services\Publication\PublishService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/** F4.1, F4.3-F4.5 (job chạy thật, hàng đợi sync trong test), F4.7, F5.1 trên lưới 3×3 có 1 ô đất liền. */
class RunTest extends TestCase
{
    use RefreshDatabase;

    private int $versionId;

    private int $networkId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->actingAsRole('admin');
        $region = $this->khanhHoa()->id;
        $upload = $this->post("/api/v1/regions/{$region}/dataset-versions/preview",
            ['file' => UploadedFile::fake()->createWithContent('kh.csv', $this->smallCsv())], ['Accept' => 'application/json'])->json('upload_id');
        $this->versionId = $this->postJson("/api/v1/regions/{$region}/dataset-versions", ['upload_id' => $upload])->assertStatus(202)->json('id');
        $this->networkId = $this->postJson("/api/v1/regions/{$region}/networks", ['connectivity' => 4, 'h' => 1])->assertStatus(202)->json('id');
    }

    private function params(array $over = []): array
    {
        return [...['dataset_version_id' => $this->versionId, 'method' => 'baseline', 'month' => '2023-07', 'eps' => 0.8, 'min_pts' => 2, 'w_t' => 1, 'w_s' => 1, 'w_x' => 0], ...$over];
    }

    public function test_baseline_run_completes_with_labels_metrics_and_audit(): void
    {
        $me = $this->actingAsRole('researcher');

        $id = $this->postJson('/api/v1/runs', $this->params())->assertStatus(202)->assertJsonPath('reused', false)->json('id');

        $run = $this->getJson("/api/v1/runs/{$id}")->assertOk()->assertJsonPath('status', 'done')->assertJsonPath('user_id', $me->id)
            ->assertJsonPath('algo_version', DbscanService::ALGO_VERSION)->json();
        $this->assertNotNull($run['runtime_ms']);
        $this->assertNotNull($run['n_clusters']);
        $this->assertNotNull($run['spatial_fragments']);
        $this->assertSame(8, DB::table('cluster_labels')->where('run_id', $id)->count(), '8 ô biển, ô đất liền (1,1) không có nhãn');
        $this->assertDatabaseHas('audit_logs', ['action' => 'run.create', 'target_id' => $id]);
    }

    public function test_recompute_metrics_command_restores_metrics_from_stored_labels(): void
    {
        $this->actingAsRole('researcher');
        $id = $this->postJson('/api/v1/runs', $this->params())->json('id');
        $run = ClusteringRun::findOrFail($id);
        $original = $run->only(ClusteringRun::METRIC_COLUMNS);
        $labels = DB::table('cluster_labels')->where('run_id', $id)->orderBy('cell_id')->pluck('label')->all();
        $run->update(['spatial_fragments' => 99, 'within_cluster_sd' => null, 'is_published' => true]);
        $region = $run->datasetVersion->region_id;
        $cacheVersion = PublishService::cacheVersion($region);

        $this->artisan('khdb:recompute-metrics', ['--dry-run' => true])->expectsOutputToContain('cần tính lại: 1')->assertSuccessful();
        $this->assertSame(99.0, $run->fresh()->spatial_fragments, '--dry-run không ghi');

        $this->artisan('khdb:recompute-metrics')->expectsOutputToContain('Đã cập nhật 1/1')->assertSuccessful();

        $fresh = $run->fresh();
        foreach ($original as $col => $value) {
            $this->assertEqualsWithDelta($value, $fresh->{$col}, 1e-12, $col);
        }
        $this->assertSame($labels, DB::table('cluster_labels')->where('run_id', $id)->orderBy('cell_id')->pluck('label')->all(), 'không đổi nhãn');
        $this->assertSame($cacheVersion + 1, PublishService::cacheVersion($region), 'lần chạy đang công bố → làm mới cache công khai');
    }

    public function test_labels_follow_public_grid_order_and_summaries_add_up(): void
    {
        $this->actingAsRole('researcher');
        $id = $this->postJson('/api/v1/runs', $this->params())->json('id');

        $res = $this->getJson("/api/v1/runs/{$id}/labels")->assertOk()->json();

        $this->assertCount(8, $res['labels']);
        $clustered = count(array_filter($res['labels'], fn ($l) => $l >= 0));
        $this->assertSame($clustered, array_sum(array_column($res['clusters'], 'size')));
        foreach ($res['clusters'] as $c) {
            $this->assertGreaterThan(0, $c['area_km2']);
            $this->assertLessThanOrEqual($c['t_max'], $c['t_mean']);
        }
    }

    public function test_network_method_requires_a_ready_network_of_the_region(): void
    {
        $this->actingAsRole('researcher');

        $this->postJson('/api/v1/runs', $this->params(['method' => 'network']))->assertStatus(422)->assertJsonValidationErrors('network_id');
        $this->postJson('/api/v1/runs', $this->params(['method' => 'network', 'network_id' => 999999]))->assertStatus(422)->assertJsonValidationErrors('network_id');
    }

    public function test_network_and_adaptive_runs_complete(): void
    {
        $this->actingAsRole('researcher');

        foreach (['network', 'network_adaptive'] as $method) {
            $id = $this->postJson('/api/v1/runs', $this->params(['method' => $method, 'network_id' => $this->networkId, 'w_x' => 0.5]))->assertStatus(202)->json('id');
            $this->getJson("/api/v1/runs/{$id}")->assertJsonPath('status', 'done')->assertJsonPath('network_id', $this->networkId)->assertJsonPath('method', $method);
            $this->assertSame(8, DB::table('cluster_labels')->where('run_id', $id)->count());
        }
    }

    public function test_network_run_with_delta_stores_delta_and_quality_metrics(): void
    {
        $this->actingAsRole('researcher');

        $id = $this->postJson('/api/v1/runs', $this->params(['method' => 'network', 'network_id' => $this->networkId, 'delta' => 0.4]))->assertStatus(202)->json('id');

        $run = $this->getJson("/api/v1/runs/{$id}")->assertJsonPath('status', 'done')->assertJsonPath('delta', 0.4)->json();
        $this->assertNotNull($run['largest_cluster_ratio']);
        $this->assertSame(8, DB::table('cluster_labels')->where('run_id', $id)->count());
        // Δ chỉ có nghĩa với F4.5: gửi kèm baseline thì lưu NULL
        $base = $this->postJson('/api/v1/runs', $this->params(['delta' => 0.4]))->json('id');
        $this->assertNull(ClusteringRun::find($base)->delta);
    }

    public function test_delta_is_part_of_reuse_matching_and_validated(): void
    {
        $this->actingAsRole('researcher');
        $net = $this->params(['method' => 'network', 'network_id' => $this->networkId]);
        $plain = $this->postJson('/api/v1/runs', $net)->json('id');
        $withDelta = $this->postJson('/api/v1/runs', [...$net, 'delta' => 0.4])->assertStatus(202)->json('id');

        $this->assertNotSame($plain, $withDelta);
        $this->postJson('/api/v1/runs', $net)->assertOk()->assertJsonPath('id', $plain);
        $this->postJson('/api/v1/runs', [...$net, 'delta' => 0.4])->assertOk()->assertJsonPath('id', $withDelta);
        $this->postJson('/api/v1/runs', [...$net, 'delta' => 0])->assertStatus(422)->assertJsonValidationErrors('delta');
        $this->postJson('/api/v1/runs', [...$net, 'delta' => -1])->assertStatus(422)->assertJsonValidationErrors('delta');
    }

    public function test_validation_rules_f41(): void
    {
        $this->actingAsRole('researcher');

        $this->postJson('/api/v1/runs', $this->params(['eps' => 0]))->assertStatus(422)->assertJsonValidationErrors('eps');
        $this->postJson('/api/v1/runs', $this->params(['min_pts' => 1]))->assertStatus(422)->assertJsonValidationErrors('min_pts');
        $this->postJson('/api/v1/runs', $this->params(['min_pts' => 2.5]))->assertStatus(422)->assertJsonValidationErrors('min_pts');
        $this->postJson('/api/v1/runs', $this->params(['w_s' => -1]))->assertStatus(422)->assertJsonValidationErrors('w_s');
        $this->postJson('/api/v1/runs', $this->params(['w_t' => 0, 'w_s' => 0]))->assertStatus(422)->assertJsonValidationErrors('w_t');
        $this->postJson('/api/v1/runs', $this->params(['month' => '2021-01']))->assertStatus(422)->assertJsonValidationErrors('month');
        $this->postJson('/api/v1/runs', $this->params(['method' => 'kmeans']))->assertStatus(422)->assertJsonValidationErrors('method');
        $this->assertSame(0, ClusteringRun::count());
    }

    public function test_same_parameters_reuse_the_finished_run(): void
    {
        $this->actingAsRole('researcher');
        $first = $this->postJson('/api/v1/runs', $this->params())->json('id');

        $this->postJson('/api/v1/runs', $this->params())->assertOk()->assertJsonPath('id', $first)->assertJsonPath('reused', true);
        // baseline bỏ qua w_x: gửi w_x khác vẫn là cùng lần chạy
        $this->postJson('/api/v1/runs', $this->params(['w_x' => 3]))->assertOk()->assertJsonPath('id', $first);
        $this->postJson('/api/v1/runs', $this->params(['eps' => 0.9]))->assertStatus(202);
        $this->assertSame(2, ClusteringRun::count());
    }

    public function test_run_from_older_algorithm_version_is_not_reused(): void
    {
        $this->actingAsRole('researcher');
        $first = $this->postJson('/api/v1/runs', $this->params())->json('id');
        cache()->forever(ClusteringRun::metaKey($first), ['algo_version' => '0.9.0']);

        $this->postJson('/api/v1/runs', $this->params())->assertStatus(202)->assertJsonPath('reused', false);
    }

    public function test_list_filters_and_mine(): void
    {
        $this->actingAsRole('researcher');
        $this->postJson('/api/v1/runs', $this->params());
        $this->postJson('/api/v1/runs', $this->params(['method' => 'spatial', 'w_x' => 0.5]));
        $this->actingAsRole('researcher');
        $this->postJson('/api/v1/runs', $this->params(['month' => '2023-06']));

        $this->getJson('/api/v1/runs')->assertOk()->assertJsonPath('total', 3);
        $this->getJson('/api/v1/runs?mine=1')->assertJsonPath('total', 1);
        $this->getJson('/api/v1/runs?method=spatial')->assertJsonPath('total', 1)->assertJsonPath('data.0.method', 'spatial');
        $this->getJson('/api/v1/runs?month=2023-07&status=done')->assertJsonPath('total', 2);
        $this->getJson('/api/v1/runs?region_id=999999')->assertJsonPath('total', 0);
    }

    public function test_delete_only_own_unpublished_run_and_labels_cascade(): void
    {
        $this->actingAsRole('researcher');
        $id = $this->postJson('/api/v1/runs', $this->params())->json('id');
        $this->actingAsRole('researcher');
        $this->deleteJson("/api/v1/runs/{$id}")->assertStatus(403);

        $owner = ClusteringRun::find($id)->user;
        \Laravel\Sanctum\Sanctum::actingAs($owner);
        ClusteringRun::whereKey($id)->update(['is_published' => true]);
        $this->deleteJson("/api/v1/runs/{$id}")->assertStatus(409);
        ClusteringRun::whereKey($id)->update(['is_published' => false]);

        $this->deleteJson("/api/v1/runs/{$id}")->assertOk();
        $this->assertSame(0, DB::table('cluster_labels')->where('run_id', $id)->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'run.delete', 'target_id' => $id]);
    }

    public function test_roles_admin_reads_but_cannot_run_viewer_blocked(): void
    {
        $this->actingAsRole('researcher');
        $id = $this->postJson('/api/v1/runs', $this->params())->json('id');

        $this->actingAsRole('admin');
        $this->getJson('/api/v1/runs')->assertOk();
        $this->getJson("/api/v1/runs/{$id}/labels")->assertOk();
        $this->postJson('/api/v1/runs', $this->params())->assertStatus(403);
        $this->deleteJson("/api/v1/runs/{$id}")->assertStatus(403);

        $this->actingAsRole('viewer');
        $this->getJson('/api/v1/runs')->assertStatus(403);
        $this->getJson("/api/v1/runs/{$id}")->assertStatus(403);
    }

    /** F2.6: xóa phiên bản có lần chạy phụ thuộc thì liệt kê và đòi xác nhận; có bản công bố thì không cho xóa. */
    public function test_deleting_version_with_runs_requires_confirmation(): void
    {
        $region = DB::table('regions')->value('id');
        $upload = $this->post("/api/v1/regions/{$region}/dataset-versions/preview",
            ['file' => UploadedFile::fake()->createWithContent('kh2.csv', $this->smallCsv(['2023-08,0,0,10.5000,108.8333,29.00,33.00,0.1,-0.1']))], ['Accept' => 'application/json'])->json('upload_id');
        $archived = $this->postJson("/api/v1/regions/{$region}/dataset-versions", ['upload_id' => $upload])->assertStatus(202)->json('id');
        $this->actingAsRole('researcher');
        $runId = $this->postJson('/api/v1/runs', $this->params(['dataset_version_id' => $archived]))->assertStatus(202)->json('id');
        $this->actingAsRole('admin');

        $this->deleteJson("/api/v1/dataset-versions/{$archived}")->assertStatus(409)->assertJsonPath('dependent_runs', 1)->assertJsonPath('runs.0', $runId);
        ClusteringRun::whereKey($runId)->update(['is_published' => true]);
        $this->deleteJson("/api/v1/dataset-versions/{$archived}?confirm=1")->assertStatus(409)->assertJsonMissingPath('dependent_runs');
        ClusteringRun::whereKey($runId)->update(['is_published' => false]);

        $this->deleteJson("/api/v1/dataset-versions/{$archived}?confirm=1")->assertOk()->assertJsonPath('deleted_runs', 1);
        $this->assertNull(ClusteringRun::find($runId));
        $this->assertSame(0, DB::table('cluster_labels')->where('run_id', $runId)->count());
    }

    public function test_failed_job_marks_run_failed_and_keeps_message_out_of_api(): void
    {
        $this->actingAsRole('researcher');
        $id = $this->postJson('/api/v1/runs', $this->params())->json('id');

        (new RunDbscanJob($id))->failed(new RuntimeException('metrics.py lỗi (mã 1): chi tiết nội bộ'));

        $this->getJson("/api/v1/runs/{$id}")->assertJsonPath('status', 'failed')
            ->assertJsonPath('message', 'Lần chạy bị lỗi. Kiểm tra tham số rồi chạy lại.');
        $this->assertSame('metrics.py lỗi (mã 1): chi tiết nội bộ', ClusteringRun::find($id)->meta()['error']);
        $this->getJson("/api/v1/runs/{$id}/labels")->assertStatus(409);
        $this->assertDatabaseHas('notifications', ['type' => 'run_failed', 'link' => "/app/lan-chay/{$id}"]);
    }
}
