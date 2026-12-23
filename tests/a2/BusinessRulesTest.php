<?php

namespace Tests\a2;

use App\Models\ClusteringRun;
use App\Models\Region;
use App\Models\RunBatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;

/** Tầng 3 (nghiệp vụ): state machine lần chạy/công bố/phiên bản dữ liệu, F1.7 bắt buộc đổi mật khẩu, dữ liệu biên, phân trang, IDOR. */
class BusinessRulesTest extends A2TestCase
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
            ['file' => UploadedFile::fake()->createWithContent('a2-kh.csv', $this->smallCsv())], ['Accept' => 'application/json'])->json('upload_id');
        $this->versionId = $this->postJson("/api/v1/regions/{$this->regionId}/dataset-versions", ['upload_id' => $upload])->assertStatus(202)->json('id');
    }

    private function makeRun(User $owner, string $status, array $over = []): ClusteringRun
    {
        return ClusteringRun::create([...['dataset_version_id' => $this->versionId, 'method' => 'baseline', 'month' => '2023-07', 'eps' => 0.8,
            'min_pts' => 2, 'w_t' => 1, 'w_s' => 1, 'w_x' => 0, 'user_id' => $owner->id, 'status' => $status], ...$over]);
    }

    private function params(array $over = []): array
    {
        return [...['dataset_version_id' => $this->versionId, 'method' => 'baseline', 'month' => '2023-07', 'eps' => 0.8, 'min_pts' => 2], ...$over];
    }

    // ---------- F4.1 dữ liệu biên ----------

    public static function invalidRunInputs(): array
    {
        return [
            'eps âm' => [['eps' => -0.1], 'eps'],
            'eps rất lớn' => [['eps' => 1e9], 'eps'],
            'eps chuỗi' => [['eps' => 'abc'], 'eps'],
            'eps rỗng' => [['eps' => ''], 'eps'],
            'min_pts 0' => [['min_pts' => 0], 'min_pts'],
            'min_pts âm' => [['min_pts' => -5], 'min_pts'],
            'min_pts rất lớn' => [['min_pts' => 100000], 'min_pts'],
            'min_pts unicode' => [['min_pts' => '٣'], 'min_pts'],
            'tháng 13' => [['month' => '2023-13'], 'month'],
            'tháng 00' => [['month' => '2023-00'], 'month'],
            'tháng định dạng sai' => [['month' => '07/2023'], 'month'],
            'tháng ngoài phạm vi dữ liệu' => [['month' => '2030-01'], 'month'],
            'phiên bản không tồn tại' => [['dataset_version_id' => 999999], 'dataset_version_id'],
            'thuật toán rỗng' => [['method' => ''], 'method'],
            'delta 0' => [['delta' => 0], 'delta'],
            'trọng số rất lớn' => [['w_t' => 1e6], 'w_t'],
        ];
    }

    #[DataProvider('invalidRunInputs')]
    public function test_run_store_rejects_boundary_input_with_422_and_creates_nothing(array $over, string $field): void
    {
        $this->actingAsRole('researcher');
        $this->postJson('/api/v1/runs', $this->params($over))->assertStatus(422)->assertJsonValidationErrors($field);
        $this->assertSame(0, ClusteringRun::count());
    }

    public function test_run_store_accepts_upper_bounds_eps_100_min_pts_1000(): void
    {
        $this->actingAsRole('researcher');
        $res = $this->postJson('/api/v1/runs', $this->params(['eps' => 100, 'min_pts' => 1000]))->assertStatus(202);
        $this->assertSame('done', ClusteringRun::find($res->json('id'))->status);
    }

    public function test_run_store_ignores_mass_assigned_owner_status_and_publication(): void
    {
        $me = $this->actingAsRole('researcher');
        $other = $this->makeUser('researcher');
        $id = $this->postJson('/api/v1/runs', $this->params(['user_id' => $other->id, 'status' => 'done', 'is_published' => true, 'n_clusters' => 99]))
            ->assertStatus(202)->json('id');
        $run = ClusteringRun::find($id);
        $this->assertSame($me->id, $run->user_id);
        $this->assertFalse((bool) $run->is_published);
    }

    // ---------- F4.7 state machine xóa ----------

    public static function busyStatuses(): array
    {
        return ['queued' => ['queued'], 'running' => ['running']];
    }

    #[DataProvider('busyStatuses')]
    public function test_owner_cannot_delete_run_that_is_queued_or_running(string $status): void
    {
        $me = $this->actingAsRole('researcher');
        $run = $this->makeRun($me, $status);
        $this->deleteJson("/api/v1/runs/{$run->id}")->assertStatus(409);
        $this->assertNotNull(ClusteringRun::find($run->id));
    }

    public function test_researcher_cannot_delete_other_researchers_failed_run(): void
    {
        $owner = $this->makeUser('researcher');
        $run = $this->makeRun($owner, 'failed');
        $this->actingAsRole('researcher');
        $this->deleteJson("/api/v1/runs/{$run->id}")->assertStatus(403);
        $this->assertNotNull(ClusteringRun::find($run->id));
    }

    // ---------- F4.8 công bố ----------

    public static function notDoneStatuses(): array
    {
        return ['queued' => ['queued'], 'running' => ['running'], 'failed' => ['failed']];
    }

    #[DataProvider('notDoneStatuses')]
    public function test_publish_rejects_run_not_done(string $status): void
    {
        $run = $this->makeRun($this->makeUser('researcher'), $status);
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/runs/{$run->id}/publish", ['confirm' => true])->assertStatus(422);
        $this->assertFalse((bool) $run->fresh()->is_published);
    }

    public function test_publishing_same_run_twice_is_idempotent_without_conflict(): void
    {
        $run = $this->makeRun($this->makeUser('researcher'), 'done', ['n_clusters' => 2]);
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/runs/{$run->id}/publish")->assertOk();
        $this->postJson("/api/v1/runs/{$run->id}/publish")->assertOk()->assertJsonPath('is_published', true);
        $this->assertSame(1, ClusteringRun::where('is_published', true)->count());
    }

    public function test_guest_public_api_only_lists_months_of_published_runs(): void
    {
        $run = $this->makeRun($this->makeUser('researcher'), 'done', ['n_clusters' => 2]);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/public/regions')->assertOk()->assertExactJson([]);
        Sanctum::actingAs($this->admin);
        $this->postJson("/api/v1/runs/{$run->id}/publish")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/public/regions')->assertOk()->assertJsonCount(1);
        Sanctum::actingAs($this->admin);
        $this->deleteJson("/api/v1/runs/{$run->id}/publish")->assertOk()->assertJsonPath('is_published', false);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/public/regions')->assertOk()->assertExactJson([]);
    }

    // ---------- F2.6 xóa phiên bản dữ liệu ----------

    #[DataProvider('busyStatuses')]
    public function test_version_with_queued_or_running_run_cannot_be_deleted_even_with_confirm(string $status): void
    {
        $this->makeRun($this->makeUser('researcher'), $status);
        Sanctum::actingAs($this->admin);
        $this->deleteJson("/api/v1/dataset-versions/{$this->versionId}?confirm=1")->assertStatus(409);
        $this->assertSame(1, ClusteringRun::count());
    }

    public function test_version_with_published_run_cannot_be_deleted_even_with_confirm(): void
    {
        $this->makeRun($this->makeUser('researcher'), 'done', ['is_published' => true]);
        Sanctum::actingAs($this->admin);
        $this->deleteJson("/api/v1/dataset-versions/{$this->versionId}?confirm=1")->assertStatus(409);
        $this->assertSame(1, ClusteringRun::count());
    }

    // ---------- F2.1 vùng: biên tọa độ ----------

    public static function invalidRegions(): array
    {
        return [
            'lat_min = lat_max' => [['lat_min' => 10, 'lat_max' => 10], 'lat_max'],
            'lat_max > 90' => [['lat_max' => 90.0001], 'lat_max'],
            'lat_min < -90' => [['lat_min' => -90.5], 'lat_min'],
            'lon_max > 180' => [['lon_max' => 180.5], 'lon_max'],
            'lon_min > lon_max' => [['lon_min' => 112, 'lon_max' => 111], 'lon_max'],
            'tên chỉ có khoảng trắng' => [['name' => '   '], 'name'],
            'tên 101 ký tự' => [['name' => str_repeat('a', 101)], 'name'],
            'tọa độ chuỗi' => [['lat_min' => 'mười'], 'lat_min'],
        ];
    }

    #[DataProvider('invalidRegions')]
    public function test_region_store_rejects_boundary_input(array $over, string $field): void
    {
        Sanctum::actingAs($this->admin);
        $before = Region::count();
        $this->postJson('/api/v1/regions', [...['name' => 'a2-vung', 'lat_min' => 10, 'lat_max' => 11, 'lon_min' => 109, 'lon_max' => 110], ...$over])
            ->assertStatus(422)->assertJsonValidationErrors($field);
        $this->assertSame($before, Region::count());
    }

    public function test_region_store_accepts_full_globe_and_unicode_name(): void
    {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/regions', ['name' => '  a2-Vùng Trường Sa ε 🌊  ', 'lat_min' => -90, 'lat_max' => 90, 'lon_min' => -180, 'lon_max' => 180])
            ->assertStatus(201)->assertJsonPath('name', 'a2-Vùng Trường Sa ε 🌊');
    }

    // ---------- F4.9 mẫu cấu hình: biên tên ----------

    public function test_template_name_blank_is_rejected_and_trimmed_duplicate_is_rejected(): void
    {
        $this->actingAsRole('researcher');
        $body = ['method' => 'baseline', 'params' => ['eps' => 0.5, 'min_pts' => 3]];
        $this->postJson('/api/v1/config-templates', [...$body, 'name' => '   '])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->postJson('/api/v1/config-templates', [...$body, 'name' => 'a2-Mẫu ε 🌊'])->assertStatus(201)->assertJsonPath('name', 'a2-Mẫu ε 🌊');
        $this->postJson('/api/v1/config-templates', [...$body, 'name' => '  a2-Mẫu ε 🌊 '])->assertStatus(422)->assertJsonValidationErrors('name');
    }

    public function test_template_of_other_researcher_is_invisible_and_cannot_be_changed(): void
    {
        $this->actingAsRole('researcher');
        $id = $this->postJson('/api/v1/config-templates', ['name' => 'a2-cua-A', 'method' => 'baseline', 'params' => ['eps' => 0.5, 'min_pts' => 3]])->json('id');
        $this->app['auth']->forgetGuards();
        $this->actingAsRole('researcher');
        $this->getJson('/api/v1/config-templates')->assertOk()->assertExactJson([]);
        $this->patchJson("/api/v1/config-templates/{$id}", ['name' => 'a2-chiem'])->assertStatus(404);
        $this->deleteJson("/api/v1/config-templates/{$id}")->assertStatus(404);
    }

    // ---------- Phân trang ----------

    public static function pageInputs(): array
    {
        return [
            'page=0' => ['page=0', 1, 20],
            'page=-1' => ['page=-1', 1, 20],
            'page=abc' => ['page=abc', 1, 20],
            'per_page=0' => ['per_page=0', 1, 1],
            'per_page=-5' => ['per_page=-5', 1, 1],
            'per_page=100000' => ['per_page=100000', 1, 100],
        ];
    }

    #[DataProvider('pageInputs')]
    public function test_runs_pagination_clamps_bad_page_values(string $query, int $page, int $perPage): void
    {
        $this->actingAsRole('researcher');
        $this->getJson("/api/v1/runs?{$query}")->assertOk()->assertJsonPath('page', $page)->assertJsonPath('per_page', $perPage);
    }

    public function test_runs_pagination_far_page_returns_empty_data(): void
    {
        $me = $this->actingAsRole('researcher');
        $this->makeRun($me, 'done');
        $this->getJson('/api/v1/runs?page=99999999')->assertOk()->assertJsonPath('data', [])->assertJsonPath('total', 1);
    }

    public function test_reports_pagination_negative_page_is_clamped(): void
    {
        $this->actingAsRole('researcher');
        $this->getJson('/api/v1/reports?page=-3')->assertOk()->assertJsonPath('page', 1);
    }

    // ---------- F4.6 lô: biên ----------

    public function test_batch_with_month_range_outside_data_is_rejected_and_not_created(): void
    {
        $this->actingAsRole('researcher');
        $this->postJson('/api/v1/batches', ['dataset_version_id' => $this->versionId, 'methods' => ['baseline'], 'month_from' => '2030-01', 'month_to' => '2030-12',
            'eps' => 0.8, 'min_pts' => 2])->assertStatus(422)->assertJsonValidationErrors('month_from');
        $this->assertSame(0, RunBatch::count());
    }

    public function test_batch_with_duplicate_methods_is_rejected(): void
    {
        $this->actingAsRole('researcher');
        $this->postJson('/api/v1/batches', ['dataset_version_id' => $this->versionId, 'methods' => ['baseline', 'baseline'], 'month_from' => '2023-06', 'month_to' => '2023-07',
            'eps' => 0.8, 'min_pts' => 2])->assertStatus(422);
        $this->assertSame(0, RunBatch::count());
    }

    public function test_batch_reuses_run_of_another_researcher_with_same_parameters(): void
    {
        $this->actingAsRole('researcher');
        $first = $this->postJson('/api/v1/runs', $this->params())->assertStatus(202)->json('id');
        $this->app['auth']->forgetGuards();
        $this->actingAsRole('researcher');
        $b = $this->postJson('/api/v1/batches', ['dataset_version_id' => $this->versionId, 'methods' => ['baseline'], 'month_from' => '2023-07', 'month_to' => '2023-07',
            'eps' => 0.8, 'min_pts' => 2, 'w_t' => 1, 'w_s' => 1, 'w_x' => 0])->assertStatus(202)->json('id');
        $this->getJson("/api/v1/batches/{$b}")->assertOk()->assertJsonPath('reused_runs', 1)->assertJsonPath('status', 'done');
        $this->assertSame(1, ClusteringRun::count(), "không tạo lần chạy mới, dùng lại #{$first}");
    }

    // ---------- F1.7 / F1.3 bắt buộc đổi mật khẩu ----------

    public function test_user_flagged_must_change_password_cannot_use_internal_api_before_changing(): void
    {
        Sanctum::actingAs($this->admin);
        $target = $this->makeUser('researcher');
        $this->postJson("/api/v1/users/{$target->id}/reset-password")->assertOk();
        $this->app['auth']->forgetGuards();

        Sanctum::actingAs($target->fresh());
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('must_change_password', true);
        $status = $this->getJson('/api/v1/runs')->getStatusCode();
        $this->assertContains($status, [401, 403, 409, 423], "F1.7 bước 4: chỉ dùng được hệ thống sau khi đổi mật khẩu; GET /runs trả {$status}");
    }

    public function test_change_password_rejects_same_short_and_mismatched_and_clears_flag_on_success(): void
    {
        $u = $this->makeUser('researcher', ['password' => 'Secret@123']);
        $u->setMustChangePassword(true);
        Sanctum::actingAs($u);
        $this->postJson('/api/v1/auth/change-password', ['current_password' => 'Secret@123', 'password' => 'Secret@123', 'password_confirmation' => 'Secret@123'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/v1/auth/change-password', ['current_password' => 'Secret@123', 'password' => 'Ngan@1', 'password_confirmation' => 'Ngan@1'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/v1/auth/change-password', ['current_password' => 'Secret@123', 'password' => 'MoiMoi@123', 'password_confirmation' => 'Khac@1234'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/api/v1/auth/change-password', ['current_password' => 'Secret@123', 'password' => 'MoiMoi@123', 'password_confirmation' => 'MoiMoi@123'])
            ->assertOk()->assertJsonPath('relogin', true);
        $this->assertFalse($u->fresh()->mustChangePassword());
    }

    public function test_change_password_ignores_role_in_body(): void
    {
        $u = $this->makeUser('viewer', ['password' => 'Secret@123']);
        Sanctum::actingAs($u);
        $this->postJson('/api/v1/auth/change-password', ['current_password' => 'Secret@123', 'password' => 'MoiMoi@123', 'password_confirmation' => 'MoiMoi@123', 'role' => 'admin', 'is_active' => true])
            ->assertOk();
        $this->assertSame('viewer', $u->fresh()->role);
    }

    // ---------- F1.4 khóa tài khoản ----------

    public function test_locked_user_with_bearer_token_is_rejected_and_token_revoked_on_permission_route(): void
    {
        $u = $this->makeUser('researcher');
        $token = $u->createToken('a2')->plainTextToken;
        $u->forceFill(['is_active' => false])->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/runs')->assertStatus(401);
        $this->assertSame(0, $u->tokens()->count(), 'F1.4: tài khoản bị khóa bị hủy phiên đang mở');
    }

    public function test_admin_cannot_create_user_with_unknown_role(): void
    {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/v1/users', ['name' => 'a2-x', 'email' => 'a2-x@khdb.test', 'role' => 'superadmin'])->assertStatus(422)->assertJsonValidationErrors('role');
        $this->assertNull(User::where('email', 'a2-x@khdb.test')->first());
    }
}
