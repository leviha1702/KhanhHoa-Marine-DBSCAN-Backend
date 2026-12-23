<?php

namespace Tests\Feature;

use App\Models\Cell;
use App\Models\DatasetVersion;
use App\Models\GridEdge;
use App\Models\GridNetwork;
use App\Models\Observation;
use App\Models\Region;
use App\Services\Grid\GridService;
use App\Services\Grid\NetworkBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\PublishesRegion;
use Tests\TestCase;

/** F3.1-F3.4 mạng lưới; F6.1, F6.2 API công khai. */
class NetworkAndPublicTest extends TestCase
{
    use PublishesRegion, RefreshDatabase;

    private int $regionId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('s3');
        $this->actingAsRole('admin');
        $this->regionId = $this->khanhHoa()->id;
        $id = $this->post("/api/v1/regions/{$this->regionId}/dataset-versions/preview",
            ['file' => UploadedFile::fake()->createWithContent('kh.csv', $this->smallCsv())], ['Accept' => 'application/json'])->json('upload_id');
        $this->postJson("/api/v1/regions/{$this->regionId}/dataset-versions", ['upload_id' => $id])->assertStatus(202);
    }

    private function cellAt(int $row, int $col): int
    {
        return (int) DB::table('cells')->where(['region_id' => $this->regionId, 'row' => $row, 'col' => $col])->value('id');
    }

    public function test_four_neighbour_network_skips_land_cell(): void
    {
        $n = $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 4, 'h' => 2])->assertStatus(202)->json();
        $net = GridNetwork::find($n['id']);
        // Lưới 3x3 bỏ ô (1,1): 8 nút, vòng quanh = 8 cạnh
        $this->assertSame(8, $net->node_count);
        $this->assertSame(8, $net->edge_count);
        $this->assertSame(0, GridEdge::where('from_cell_id', $this->cellAt(1, 1))->orWhere('to_cell_id', $this->cellAt(1, 1))->count());
        $this->getJson("/api/v1/networks/{$net->id}")->assertOk()->assertJsonPath('status', 'ready')
            ->assertJsonPath('degree_avg', 2)->assertJsonPath('isolated_count', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'network.build', 'target_id' => $net->id]);
        $d = GridEdge::first()->distance;
        $this->assertEqualsWithDelta(9.1, $d, 0.3, 'cạnh kề 1/12° ở 10,5°N ≈ 9,1 km');
    }

    public function test_eight_neighbour_diagonal_rule(): void
    {
        $id = $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 8, 'h' => 1])->assertStatus(202)->json('id');
        // 8 cạnh thẳng + 4 cạnh chéo ở góc (mỗi cạnh chéo có ít nhất một ô bên cạnh là biển); chéo qua tâm đất liền không có vì tâm không phải nút.
        $this->assertSame(12, GridNetwork::find($id)->edge_count);
        $this->assertSame(1, GridEdge::where('network_id', $id)->where('from_cell_id', $this->cellAt(0, 1))->where('to_cell_id', $this->cellAt(1, 2))->count());
    }

    public function test_diagonal_not_created_when_both_side_cells_are_land(): void
    {
        // Vùng chỉ có 2 ô biển chéo nhau (0,0) và (1,1); (1,0), (0,1) là đất liền → không nối vắt qua mũi đất.
        $r = $this->khanhHoa();
        $v = DatasetVersion::create(['region_id' => $r->id, 'code' => 'D', 'period_from' => '2023-06', 'period_to' => '2023-06', 'file_path' => 'raw/d.csv', 'is_active' => true]);
        foreach ([[0, 0], [1, 1]] as [$row, $col]) {
            $c = Cell::create(['region_id' => $r->id, 'row' => $row, 'col' => $col, 'latitude' => 10.5 + $row / 12, 'longitude' => 108.8333 + $col / 12]);
            Observation::create(['cell_id' => $c->id, 'dataset_version_id' => $v->id, 'time' => '2023-06', 'thetao' => 28, 'so' => 33]);
        }
        $net = GridNetwork::create(['region_id' => $r->id, 'h' => 1, 'connectivity' => 8]);
        $stats = app(NetworkBuilder::class)->build($net->load('region.activeVersion'));
        $this->assertSame(2, $stats['node_count']);
        $this->assertSame(0, $stats['edge_count']);
        $this->assertSame(2, $stats['isolated_count'], 'nút cô lập được báo số lượng');
    }

    public function test_edges_with_weights_and_validation(): void
    {
        $id = $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 4, 'h' => 1])->json('id');
        $this->actingAsRole('researcher');
        $e = $this->getJson("/api/v1/networks/{$id}/edges?month=2023-06&alpha=1&beta=1&gamma=0.5")->assertOk();
        $this->assertCount(8, $e->json('edges'));
        $this->assertCount(8, $e->json('weights'));
        foreach ($e->json('weights') as $w) {
            $this->assertGreaterThan(0, $w);
            $this->assertLessThanOrEqual(1.5, $w);
        }
        $this->getJson("/api/v1/networks/{$id}/edges?month=2099-01")->assertStatus(404);
        $this->getJson("/api/v1/networks/{$id}/edges?gamma=99")->assertStatus(422);
        $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 6, 'h' => 1])->assertStatus(403);
    }

    /** Hồi quy KT-TH-02: trọng số phải tính từ giá trị gốc, không từ mảng đã làm tròn 3 chữ số cho bản đồ. */
    public function test_weights_use_unrounded_values(): void
    {
        DB::table('observations')->where(['cell_id' => $this->cellAt(0, 0), 'time' => '2023-06'])->update(['thetao' => 28.1236]);
        Cache::flush();
        $grids = app(GridService::class);
        $region = Region::findOrFail($this->regionId);
        $exact = $grids->values($region, '2023-06', exact: true);
        $this->assertContains(28.1236, $exact['t']);
        $this->assertContains(28.124, $grids->values($region, '2023-06')['t'], 'bản đồ vẫn nhận giá trị làm tròn');

        $id = $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 4, 'h' => 1])->json('id');
        $e = $this->getJson("/api/v1/networks/{$id}/edges?month=2023-06&alpha=1&beta=1&gamma=0.5")->assertOk();
        $expected = NetworkBuilder::weights($e->json('edges'), $exact, $grids->grid($region)['cells'], 1, 1, 0.5);
        $this->assertEquals($expected, $e->json('weights'));
    }

    public function test_network_requires_data(): void
    {
        $r = $this->khanhHoa();
        $this->postJson("/api/v1/regions/{$r->id}/networks", ['connectivity' => 4, 'h' => 1])->assertStatus(422);
        $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 6, 'h' => 1])->assertStatus(422)->assertJsonValidationErrors('connectivity');
    }

    public function test_weight_formula(): void
    {
        $cells = [[1, 0, 0, 10.5, 108.8], [2, 0, 1, 10.5, 108.88]];
        $same = ['t' => [28.0, 28.0], 's' => [33.0, 33.0], 'u' => [0.0, 0.0], 'v' => [0.0, 0.0]];
        $this->assertSame([1.0], NetworkBuilder::weights([[0, 1]], $same, $cells, 1, 1, 0));
        $along = ['t' => [28.0, 28.0], 's' => [33.0, 33.0], 'u' => [0.5, 0.5], 'v' => [0.0, 0.0]];
        $this->assertSame([1.5], NetworkBuilder::weights([[0, 1]], $along, $cells, 1, 1, 0.5), 'dòng chảy cùng hướng cạnh: 1+γ');
    }

    public function test_public_grid_values_months_and_cache(): void
    {
        $this->app['auth']->forgetGuards();
        // Từ Đ8 (R3): vùng chỉ hiện công khai khi có bản công bố. BUG-R2-26 (N-05, chốt 2026-12-21): lưới, giá trị gốc cũng chỉ công khai từ lúc đó.
        $this->getJson('/api/v1/public/regions')->assertOk()->assertJsonCount(0);
        $this->getJson("/api/v1/public/regions/{$this->regionId}/grid")->assertNotFound();
        $this->publishRegion($this->regionId);
        $g = $this->getJson("/api/v1/public/regions/{$this->regionId}/grid")->assertOk();
        $g->assertJsonPath('grid.rows', 3)->assertJsonPath('grid.cols', 3)->assertJsonCount(8, 'cells')
            ->assertJsonPath('months', ['2023-06', '2023-07'])->assertJsonPath('domain.t', [28, 31]);
        $this->assertSame([0, 0], array_slice($g->json('cells.0'), 1, 2));
        $this->assertTrue(Cache::has("grid:region:{$this->regionId}"));
        $this->getJson("/api/v1/public/regions/{$this->regionId}/grid", ['If-None-Match' => $g->headers->get('ETag')])->assertStatus(304);

        $v = $this->getJson("/api/v1/public/regions/{$this->regionId}/values?month=2023-07")->assertOk();
        $this->assertCount(8, $v->json('t'));
        $this->assertEquals(29, $v->json('t.0'));
        $this->getJson("/api/v1/public/regions/{$this->regionId}/values?month=2024-01")->assertStatus(404);
        $this->getJson("/api/v1/public/regions/{$this->regionId}/values?month=bad")->assertStatus(422);
        $this->getJson("/api/v1/public/regions/{$this->regionId}/months")->assertOk()->assertJsonPath('months.1', '2023-07');
        $this->getJson('/api/v1/public/regions/999/grid')->assertStatus(404);
    }
}
