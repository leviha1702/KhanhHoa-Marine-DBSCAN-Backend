<?php

namespace Tests\Feature;

use App\Models\ConfigTemplate;
use App\Services\Dbscan\KDistance;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** F4.2 gợi ý tham số k-distance; F4.9 mẫu cấu hình. */
class ResearchToolsTest extends TestCase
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

    public function test_k_distance_euclidean_and_knee(): void
    {
        // 4 điểm trên một đường: láng giềng thứ 1 của 0 là 1 (cách 1), của 3 là 2 (cách 5)
        $kd = KDistance::euclidean([[0.0], [1.0], [3.0], [8.0]], 1);
        $this->assertSame([1.0, 1.0, 2.0, 5.0], $kd);
        // đường nối (0; 0,1)-(5; 1,0): điểm xa nhất là chỉ số 3 (0,13), ngay trước đoạn tăng vọt
        $this->assertSame(3, KDistance::knee([0.1, 0.11, 0.12, 0.13, 0.9, 1.0]));
    }

    public function test_k_distance_endpoint_for_each_method(): void
    {
        $this->actingAsRole('researcher');
        $base = "/api/v1/dataset-versions/{$this->versionId}/k-distance?month=2023-07&k=2";

        $r = $this->getJson($base)->assertOk()->assertJsonPath('suggested_min_pts', 2)->assertJsonPath('points', 8)->json();
        $this->assertGreaterThan(0, $r['suggested_eps']);
        $sorted = $r['distances'];
        sort($sorted);
        $this->assertSame($sorted, $r['distances']);

        $this->getJson("{$base}&method=spatial&w_x=0.5")->assertOk()->assertJsonPath('points', 8);
        $this->getJson("{$base}&method=network&network_id={$this->networkId}")->assertOk()->assertJsonPath('points', 8);
        $this->getJson("{$base}&method=network")->assertStatus(422)->assertJsonValidationErrors('network_id');
        $this->getJson("/api/v1/dataset-versions/{$this->versionId}/k-distance?month=2021-01")->assertStatus(422);
        $this->getJson("{$base}&k=1")->assertStatus(422);
    }

    public function test_templates_crud_unique_name_and_own_only(): void
    {
        $me = $this->actingAsRole('researcher');
        $body = ['name' => 'Cấu hình tốt nhất', 'method' => 'network', 'params' => ['eps' => 0.25, 'min_pts' => 5, 'w_t' => 1, 'w_s' => 1, 'w_x' => 0, 'network_id' => $this->networkId]];

        $id = $this->postJson('/api/v1/config-templates', $body)->assertStatus(201)->assertJsonPath('use_count', 0)->assertJsonPath('params.min_pts', 5)->json('id');
        $this->postJson('/api/v1/config-templates', [...$body, 'name' => '  cấu hình TỐT nhất '])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/config-templates', [...$body, 'name' => 'Khác', 'params' => [...$body['params'], 'eps' => 0]])->assertStatus(422)->assertJsonValidationErrors('params.eps');
        $this->patchJson("/api/v1/config-templates/{$id}", ['name' => 'Đổi tên'])->assertOk()->assertJsonPath('name', 'Đổi tên')->assertJsonPath('params.eps', 0.25);
        $this->getJson('/api/v1/config-templates')->assertOk()->assertJsonCount(1);

        $this->postJson('/api/v1/runs', ['dataset_version_id' => $this->versionId, 'method' => 'baseline', 'month' => '2023-07', 'eps' => 0.8, 'min_pts' => 2, 'template_id' => $id])->assertStatus(202);
        $this->getJson('/api/v1/config-templates')->assertJsonPath('0.use_count', 1);

        $this->actingAsRole('researcher');
        $this->getJson('/api/v1/config-templates')->assertJsonCount(0);
        $this->patchJson("/api/v1/config-templates/{$id}", ['name' => 'X'])->assertStatus(404);
        $this->deleteJson("/api/v1/config-templates/{$id}")->assertStatus(404);
        $this->postJson('/api/v1/config-templates', $body)->assertStatus(201);

        \Laravel\Sanctum\Sanctum::actingAs($me);
        $this->deleteJson("/api/v1/config-templates/{$id}")->assertOk();
        $this->assertNull(ConfigTemplate::find($id));
        $this->assertSame(1, \App\Models\ClusteringRun::count(), 'xóa mẫu không ảnh hưởng lần chạy');
    }

    public function test_roles(): void
    {
        $this->actingAsRole('admin');
        $this->getJson('/api/v1/config-templates')->assertStatus(403);
        $this->getJson("/api/v1/dataset-versions/{$this->versionId}/k-distance?month=2023-07")->assertStatus(403);
    }
}
