<?php

namespace Tests\Feature;

use App\Models\ClusteringRun;
use App\Models\RunBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** F4.6 chạy hàng loạt (job thật, hàng đợi sync trong test), F5.4 ARI trong lô, F1.10 thông báo khi xong. */
class BatchTest extends TestCase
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

    private function body(array $over = []): array
    {
        return [...['dataset_version_id' => $this->versionId, 'methods' => ['baseline', 'network'], 'month_from' => '2023-06', 'month_to' => '2023-07',
            'eps' => 0.8, 'min_pts' => 2, 'w_t' => 1, 'w_s' => 1, 'w_x' => 0], ...$over];
    }

    public function test_batch_runs_every_month_and_method_then_metrics_ari_and_notification(): void
    {
        $me = $this->actingAsRole('researcher');

        $b = $this->postJson('/api/v1/batches', $this->body())->assertStatus(202)->assertJsonPath('total_runs', 4)->json();

        $this->getJson("/api/v1/batches/{$b['id']}")->assertOk()->assertJsonPath('status', 'done')->assertJsonPath('done_runs', 4)
            ->assertJsonPath('failed_runs', 0)->assertJsonPath('methods', ['baseline', 'network'])
            ->assertJsonPath('month_from', '2023-06')->assertJsonPath('network_id', $this->networkId);
        $runs = ClusteringRun::where('batch_id', $b['id'])->get();
        $this->assertCount(4, $runs);
        foreach ($runs as $r) {
            $this->assertSame('done', $r->status);
            $this->assertNotNull($r->n_clusters, "lần chạy {$r->id} phải có chỉ số F5.1");
            $this->assertArrayNotHasKey('labels_ready', $r->meta());
        }
        $this->assertNull($runs->firstWhere('month', '2023-06')->ari_prev_month);
        $this->assertNotNull($runs->where('month', '2023-07')->firstWhere('method', 'baseline')->ari_prev_month, 'ARI 07 so với 06');
        $this->assertDatabaseHas('notifications', ['user_id' => $me->id, 'type' => 'batch_done', 'link' => '/app/so-sanh']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'batch.create', 'target_id' => $b['id']]);
    }

    /** Lô dùng một cấu hình cho nhiều thuật toán: w_x chỉ cho DBSCAN có không gian, F4.5 dùng w_x_network (mặc định 0). */
    public function test_spatial_weight_applies_to_spatial_only_network_uses_its_own(): void
    {
        $this->actingAsRole('researcher');

        $b = $this->postJson('/api/v1/batches', $this->body(['methods' => ['spatial', 'network'], 'month_from' => '2023-07', 'w_x' => 0.5]))->assertStatus(202)->json();
        $runs = ClusteringRun::where('batch_id', $b['id'])->get()->keyBy('method');
        $this->assertSame(0.5, $runs['spatial']->w_x);
        $this->assertSame(0.0, $runs['network']->w_x);

        $b2 = $this->postJson('/api/v1/batches', $this->body(['methods' => ['network'], 'month_from' => '2023-07', 'w_x' => 0.5, 'w_x_network' => 0.2]))->assertStatus(202)->json();
        $this->assertSame(0.2, ClusteringRun::where('batch_id', $b2['id'])->value('w_x'));
        $this->getJson("/api/v1/batches/{$b2['id']}")->assertJsonPath('params.w_x_network', 0.2);
    }

    public function test_existing_runs_with_same_parameters_are_reused(): void
    {
        $this->actingAsRole('researcher');
        $single = $this->postJson('/api/v1/runs', ['dataset_version_id' => $this->versionId, 'method' => 'baseline', 'month' => '2023-06', 'eps' => 0.8, 'min_pts' => 2])->json('id');

        $b = $this->postJson('/api/v1/batches', $this->body(['methods' => ['baseline']]))->assertStatus(202)->json();

        $this->getJson("/api/v1/batches/{$b['id']}")->assertJsonPath('reused_runs', 1)->assertJsonPath('done_runs', 2);
        $this->assertSame(1, ClusteringRun::where('batch_id', $b['id'])->count(), 'chỉ tạo lần chạy cho tháng chưa có');
        $this->assertNull(ClusteringRun::find($single)->batch_id);
    }

    public function test_all_reused_batch_still_finishes_and_notifies(): void
    {
        $this->actingAsRole('researcher');
        $this->postJson('/api/v1/batches', $this->body(['methods' => ['baseline']]))->assertStatus(202);

        $b = $this->postJson('/api/v1/batches', $this->body(['methods' => ['baseline']]))->assertStatus(202)->json();

        $this->getJson("/api/v1/batches/{$b['id']}")->assertJsonPath('status', 'done')->assertJsonPath('reused_runs', 2)->assertJsonPath('done_runs', 2);
    }

    public function test_only_one_active_batch_per_user_and_cancel(): void
    {
        Bus::fake();
        $this->actingAsRole('researcher');
        $b = $this->postJson('/api/v1/batches', $this->body())->assertStatus(202)->json();
        Bus::assertBatched(fn ($batch) => $batch->jobs->count() === 4 && ($batch->options['queue'] ?? null) === 'batch');

        $this->postJson('/api/v1/batches', $this->body())->assertStatus(409);

        $this->actingAsRole('researcher');
        $this->postJson("/api/v1/batches/{$b['id']}/cancel")->assertStatus(403);
        $this->getJson("/api/v1/batches/{$b['id']}")->assertStatus(403);

        \Laravel\Sanctum\Sanctum::actingAs(\App\Models\User::find($b['user_id']));
        $this->postJson("/api/v1/batches/{$b['id']}/cancel")->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertSame(0, ClusteringRun::where('batch_id', $b['id'])->count(), 'lần chạy còn trong hàng đợi bị bỏ');
        $this->postJson("/api/v1/batches/{$b['id']}/cancel")->assertStatus(409);
        $this->postJson('/api/v1/batches', $this->body())->assertStatus(202);
    }

    public function test_eps_by_method_gives_each_algorithm_its_own_eps(): void
    {
        $this->actingAsRole('researcher');
        $b = $this->postJson('/api/v1/batches', $this->body(['methods' => ['baseline', 'spatial', 'network'], 'month_from' => '2023-07',
            'eps' => 0.8, 'eps_by_method' => ['baseline' => 0.5, 'network' => 1.2]]))->assertStatus(202)->json();

        $eps = ClusteringRun::where('batch_id', $b['id'])->pluck('eps', 'method')->map(fn ($e) => (float) $e)->all();
        $this->assertEquals(['baseline' => 0.5, 'spatial' => 0.8, 'network' => 1.2], $eps, 'thuật toán không đặt riêng dùng eps chung');
        $this->getJson("/api/v1/batches/{$b['id']}")->assertJsonPath('params.eps_by_method', ['baseline' => 0.5, 'spatial' => 0.8, 'network' => 1.2]);
        $this->getJson("/api/v1/comparison?dataset_version={$this->versionId}&batch_id={$b['id']}")->assertOk()
            ->assertJsonPath('batch.params.eps_by_method.network', 1.2)->assertJsonCount(3, 'rows');

        // Lô thường không có eps_by_method.
        $b2 = $this->postJson('/api/v1/batches', $this->body(['methods' => ['baseline'], 'month_from' => '2023-07']))->assertStatus(202)->json();
        $this->assertNull($b2['params']['eps_by_method']);
    }

    public function test_validation(): void
    {
        $this->actingAsRole('researcher');

        $this->postJson('/api/v1/batches', $this->body(['methods' => []]))->assertStatus(422)->assertJsonValidationErrors('methods');
        $this->postJson('/api/v1/batches', $this->body(['methods' => ['kmeans']]))->assertStatus(422)->assertJsonValidationErrors('methods.0');
        $this->postJson('/api/v1/batches', $this->body(['month_from' => '2023-07', 'month_to' => '2023-06']))->assertStatus(422)->assertJsonValidationErrors('month_to');
        $this->postJson('/api/v1/batches', $this->body(['month_from' => '2021-01', 'month_to' => '2021-12']))->assertStatus(422)->assertJsonValidationErrors('month_from');
        $this->postJson('/api/v1/batches', $this->body(['network_id' => 999999]))->assertStatus(422)->assertJsonValidationErrors('network_id');
        $this->postJson('/api/v1/batches', $this->body(['eps' => 0]))->assertStatus(422)->assertJsonValidationErrors('eps');
        $this->postJson('/api/v1/batches', $this->body(['eps_by_method' => ['baseline' => 0]]))->assertStatus(422)->assertJsonValidationErrors('eps_by_method.baseline');
        $this->postJson('/api/v1/batches', $this->body(['eps_by_method' => ['spatial' => 0.4]]))->assertStatus(422)->assertJsonValidationErrors('eps_by_method');
        $this->assertSame(0, RunBatch::count());
    }

    public function test_roles_only_researcher(): void
    {
        $this->actingAsRole('admin');
        $this->postJson('/api/v1/batches', $this->body())->assertStatus(403);
        $this->getJson('/api/v1/batches')->assertStatus(403);
        $this->actingAsRole('viewer');
        $this->getJson('/api/v1/batches')->assertStatus(403);
    }

    public function test_list_shows_only_own_batches(): void
    {
        $this->actingAsRole('researcher');
        $this->postJson('/api/v1/batches', $this->body(['methods' => ['baseline']]));
        $this->actingAsRole('researcher');

        $this->getJson('/api/v1/batches')->assertOk()->assertJsonPath('total', 0);
    }
}
