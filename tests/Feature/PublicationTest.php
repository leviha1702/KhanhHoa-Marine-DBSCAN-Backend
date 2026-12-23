<?php

namespace Tests\Feature;

use App\Models\ClusteringRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** F4.8 công bố; F6.3 bản đồ cụm, F6.4 chi tiết ô, F6.5 thông tin cụm trên trang công khai; R3 vùng công khai theo bản công bố. */
class PublicationTest extends TestCase
{
    use RefreshDatabase;

    private int $regionId;

    private int $versionId;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->admin = $this->actingAsRole('admin');
        $this->regionId = $this->khanhHoa()->id;
        $upload = $this->post("/api/v1/regions/{$this->regionId}/dataset-versions/preview",
            ['file' => UploadedFile::fake()->createWithContent('kh.csv', $this->smallCsv())], ['Accept' => 'application/json'])->json('upload_id');
        $this->versionId = $this->postJson("/api/v1/regions/{$this->regionId}/dataset-versions", ['upload_id' => $upload])->assertStatus(202)->json('id');
    }

    private function makeRun(array $over = []): int
    {
        $this->actingAsRole('researcher');
        $id = $this->postJson('/api/v1/runs', [...['dataset_version_id' => $this->versionId, 'method' => 'baseline', 'month' => '2023-07', 'eps' => 0.8, 'min_pts' => 2], ...$over])->json('id');
        Sanctum::actingAs($this->admin);

        return $id;
    }

    private function asGuest(): void
    {
        $this->app['auth']->forgetGuards();
    }

    public function test_one_published_run_per_region_method_month_and_replace_needs_confirmation(): void
    {
        $a = $this->makeRun();
        $b = $this->makeRun(['eps' => 0.9]);
        $other = $this->makeRun(['method' => 'spatial', 'w_x' => 0.5]);

        $this->postJson("/api/v1/runs/{$a}/publish")->assertOk()->assertJsonPath('is_published', true);
        $this->postJson("/api/v1/runs/{$other}/publish")->assertOk();
        $this->postJson("/api/v1/runs/{$b}/publish")->assertStatus(409)->assertJsonPath('current_id', $a);
        $this->assertTrue(ClusteringRun::find($a)->is_published);

        $this->postJson("/api/v1/runs/{$b}/publish", ['confirm' => true])->assertOk()->assertJsonPath('replaced_id', $a);

        $this->assertSame(1, ClusteringRun::where(['method' => 'baseline', 'month' => '2023-07', 'is_published' => true])->count());
        $this->assertTrue(ClusteringRun::find($b)->is_published);
        $this->assertTrue(ClusteringRun::find($other)->is_published, 'thuật toán khác không bị ảnh hưởng');
        $this->assertDatabaseHas('audit_logs', ['action' => 'run.publish', 'target_id' => $b]);
    }

    public function test_only_done_runs_and_only_admin(): void
    {
        $id = $this->makeRun();
        ClusteringRun::whereKey($id)->update(['status' => 'failed']);
        $this->postJson("/api/v1/runs/{$id}/publish")->assertStatus(422);
        ClusteringRun::whereKey($id)->update(['status' => 'done']);

        $this->actingAsRole('researcher');
        $this->postJson("/api/v1/runs/{$id}/publish")->assertStatus(403);
        $this->actingAsRole('viewer');
        $this->deleteJson("/api/v1/runs/{$id}/publish")->assertStatus(403);
    }

    public function test_public_region_list_months_clusters_and_unpublish(): void
    {
        $id = $this->makeRun();
        $this->asGuest();
        $this->getJson('/api/v1/public/regions')->assertJsonCount(0);
        $this->getJson("/api/v1/public/regions/{$this->regionId}/clusters?month=2023-07&method=baseline")->assertStatus(404);

        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/runs/{$id}/publish")->assertOk();
        $this->asGuest();

        $this->getJson('/api/v1/public/regions')->assertJsonCount(1)->assertJsonPath('0.has_published', true);
        $this->getJson("/api/v1/public/regions/{$this->regionId}/months")->assertJsonPath('published.baseline', ['2023-07']);
        $res = $this->getJson("/api/v1/public/regions/{$this->regionId}/clusters?month=2023-07&method=baseline")->assertOk()
            ->assertJsonPath('run.id', $id)->assertJsonPath('run.user_name', null)->assertJsonCount(8, 'labels')->json();
        $this->assertSame(count(array_filter($res['labels'], fn ($l) => $l >= 0)), array_sum(array_column($res['clusters'], 'size')));
        $this->getJson("/api/v1/public/regions/{$this->regionId}/clusters?month=2023-07&method=network")->assertStatus(404);

        Sanctum::actingAs($this->admin);
        $this->deleteJson("/api/v1/runs/{$id}/publish")->assertOk()->assertJsonPath('is_published', false);
        $this->asGuest();
        $this->getJson("/api/v1/public/regions/{$this->regionId}/clusters?month=2023-07&method=baseline")->assertStatus(404);
        $this->getJson('/api/v1/public/regions')->assertJsonCount(0);
    }

    public function test_replacing_publication_refreshes_cached_cluster_map(): void
    {
        $a = $this->makeRun();
        $b = $this->makeRun(['eps' => 0.9]);
        $this->postJson("/api/v1/runs/{$a}/publish")->assertOk();
        $url = "/api/v1/public/regions/{$this->regionId}/clusters?month=2023-07&method=baseline";
        $this->getJson($url)->assertJsonPath('run.id', $a);

        $this->postJson("/api/v1/runs/{$b}/publish", ['confirm' => true])->assertOk();

        $this->getJson($url)->assertJsonPath('run.id', $b);
    }

    public function test_cell_detail_with_published_labels(): void
    {
        $id = $this->makeRun();
        $this->postJson("/api/v1/runs/{$id}/publish")->assertOk();
        $cell = (int) DB::table('cells')->where(['region_id' => $this->regionId, 'row' => 0, 'col' => 0])->value('id');
        $this->asGuest();

        $res = $this->getJson("/api/v1/public/regions/{$this->regionId}/cells/{$cell}?month=2023-07")->assertOk()
            ->assertJsonPath('row', 0)->assertJsonPath('col', 0)->assertJsonPath('labels.spatial', null)->json();
        $this->assertSame((int) DB::table('cluster_labels')->where(['run_id' => $id, 'cell_id' => $cell])->value('label'), $res['labels']['baseline']);
        $this->assertEqualsWithDelta(29.0, $res['t'], 1e-9);
        $this->assertEqualsWithDelta(hypot(0.1, -0.1), $res['speed'], 1e-4);
        $this->getJson("/api/v1/public/regions/{$this->regionId}/cells/999999?month=2023-07")->assertStatus(404);
        $this->getJson("/api/v1/public/regions/{$this->regionId}/cells/{$cell}?month=2021-01")->assertStatus(404);
    }

    public function test_published_run_cannot_be_deleted_and_public_comparison_follows_publication(): void
    {
        $id = $this->makeRun();
        $this->postJson("/api/v1/runs/{$id}/publish")->assertOk();
        $owner = ClusteringRun::find($id)->user;
        Sanctum::actingAs($owner);
        $this->deleteJson("/api/v1/runs/{$id}")->assertStatus(409);

        $this->asGuest();
        $url = "/api/v1/public/regions/{$this->regionId}/comparison?from=2023-07&to=2023-07";
        $this->getJson($url)->assertJsonPath('rows.0.method', 'baseline');
        Sanctum::actingAs($this->admin);
        $this->deleteJson("/api/v1/runs/{$id}/publish")->assertOk();
        $this->asGuest();
        $this->getJson($url)->assertNotFound(); // A4-R3-05: không còn bản công bố → 404 như vùng chưa công bố
    }
}
