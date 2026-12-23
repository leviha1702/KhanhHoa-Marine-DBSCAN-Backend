<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * BUG-R2-26 (N-05, người dùng chốt 2026-12-21): dữ liệu nhiệt độ, độ mặn gốc của vùng chưa công bố không mở công khai.
 * API công khai grid, months, values, cells trả 404 khi vùng chưa có bản công bố; nhà nghiên cứu, quản trị đọc qua /regions/{id}/...
 */
class UnpublishedRegionDataTest extends TestCase
{
    use RefreshDatabase;

    private int $regionId;

    private int $versionId;

    private int $cellId;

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
        $this->cellId = (int) DB::table('cells')->where('region_id', $this->regionId)->value('id');
    }

    /** @return array<string, string> */
    private function paths(string $prefix): array
    {
        return [
            'grid' => "{$prefix}/{$this->regionId}/grid",
            'months' => "{$prefix}/{$this->regionId}/months",
            'values' => "{$prefix}/{$this->regionId}/values?month=2023-07",
            'cell' => "{$prefix}/{$this->regionId}/cells/{$this->cellId}?month=2023-07",
        ];
    }

    private function asGuest(): void
    {
        $this->app['auth']->forgetGuards();
    }

    public function test_public_endpoints_hide_raw_data_of_unpublished_region(): void
    {
        $this->asGuest();
        foreach ($this->paths('/api/v1/public/regions') as $name => $url) {
            $res = $this->getJson($url);
            $this->assertSame(404, $res->status(), "{$name}: {$res->getContent()}");
            $this->assertStringNotContainsString('"t"', $res->getContent(), $name);
        }
    }

    /** A4-R3-05: so sánh công khai của vùng chưa công bố trả 404 như id không tồn tại (không dò được id). */
    public function test_public_comparison_of_unpublished_region_is_404_like_missing_id(): void
    {
        $this->asGuest();
        $this->assertSame(404, $this->getJson('/api/v1/public/regions/999999/comparison')->status());
        $this->assertSame(404, $this->getJson("/api/v1/public/regions/{$this->regionId}/comparison")->status());
    }

    public function test_researcher_and_admin_read_unpublished_region_through_workspace_routes(): void
    {
        foreach (['researcher', 'admin'] as $role) {
            $this->actingAsRole($role);
            $paths = $this->paths('/api/v1/regions');
            $this->getJson($paths['grid'])->assertOk()->assertJsonCount(8, 'cells');
            $this->getJson($paths['months'])->assertOk()->assertJsonPath('months', ['2023-06', '2023-07']);
            $this->getJson($paths['values'])->assertOk()->assertJsonCount(8, 't');
            $this->getJson($paths['cell'])->assertOk()->assertJsonPath('id', $this->cellId);
        }
    }

    public function test_workspace_routes_need_login_and_data_permission(): void
    {
        $this->actingAsRole('viewer');
        foreach ($this->paths('/api/v1/regions') as $url) {
            $this->getJson($url)->assertForbidden();
        }
        $this->asGuest();
        foreach ($this->paths('/api/v1/regions') as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
    }

    public function test_public_endpoints_open_after_first_publication_and_close_after_unpublish(): void
    {
        $this->actingAsRole('researcher');
        $run = $this->postJson('/api/v1/runs', ['dataset_version_id' => $this->versionId, 'method' => 'baseline', 'month' => '2023-07', 'eps' => 0.8, 'min_pts' => 2])->json('id');
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/runs/{$run}/publish")->assertOk();

        $this->asGuest();
        foreach ($this->paths('/api/v1/public/regions') as $name => $url) {
            $this->assertSame(200, $this->getJson($url)->status(), $name);
        }

        Sanctum::actingAs($this->admin);
        $this->deleteJson("/api/v1/runs/{$run}/publish")->assertOk();
        $this->asGuest();
        foreach ($this->paths('/api/v1/public/regions') as $name => $url) {
            $this->assertSame(404, $this->getJson($url)->status(), $name);
        }
    }
}
