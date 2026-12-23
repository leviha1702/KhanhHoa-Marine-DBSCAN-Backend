<?php

namespace Tests\a2;

use App\Models\ClusteringRun;
use App\Models\ConfigTemplate;
use App\Models\DatasetVersion;
use App\Models\Feedback;
use App\Models\GridNetwork;
use App\Models\Notification;
use App\Models\RunBatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Ma trận vai trò × endpoint phần còn thiếu so với tests/Feature/RoleMatrixTest.php (mục 7 tài liệu nghiệp vụ + config/permissions.php).
 * Khách → 401; vai trò không được phép → 403; vai trò được phép → không 401/403 và không lỗi máy chủ (< 500).
 */
class RbacMatrixTest extends A2TestCase
{
    use RefreshDatabase;

    private const V = 'viewer';

    private const R = 'researcher';

    private const A = 'admin';

    public static function endpoints(): array
    {
        $all = [self::V, self::R, self::A];
        $RA = [self::R, self::A];
        $R = [self::R];
        $A = [self::A];

        return [
            'auth.me' => ['GET', '/api/v1/auth/me', $all],
            'auth.change-password' => ['POST', '/api/v1/auth/change-password', $all],
            'auth.logout' => ['POST', '/api/v1/auth/logout', $all],
            'users.show F1.4' => ['GET', '/api/v1/users/{user}', $A],
            'users.reset-password F1.7' => ['POST', '/api/v1/users/{user}/reset-password', $A],
            'audit-logs F1.6' => ['GET', '/api/v1/audit-logs', $A],
            'regions.show F2.1' => ['GET', '/api/v1/regions/{region}', $RA],
            'downloads.index F2.2' => ['GET', '/api/v1/regions/{region}/downloads', $A],
            'downloads.store F2.2' => ['POST', '/api/v1/regions/{region}/downloads', $A],
            'downloads.show F2.2' => ['GET', '/api/v1/regions/{region}/downloads/{uuid}', $A],
            'versions.show F2.6' => ['GET', '/api/v1/dataset-versions/{version}', $RA],
            'runs.index F4.7' => ['GET', '/api/v1/runs', $RA],
            'runs.store F4.3' => ['POST', '/api/v1/runs', $R],
            'runs.show F4.7' => ['GET', '/api/v1/runs/{run}', $RA],
            'runs.labels F6.3' => ['GET', '/api/v1/runs/{run}/labels', $RA],
            'runs.destroy F4.7' => ['DELETE', '/api/v1/runs/{runDel}', $R],
            'k-distance F4.2' => ['GET', '/api/v1/dataset-versions/{version}/k-distance?month=2023-06', $R],
            'templates.index F4.9' => ['GET', '/api/v1/config-templates', $R],
            'templates.store F4.9' => ['POST', '/api/v1/config-templates', $R],
            'templates.update F4.9' => ['PATCH', '/api/v1/config-templates/{template}', $R],
            'templates.destroy F4.9' => ['DELETE', '/api/v1/config-templates/{template}', $R],
            'reports.index F5.5' => ['GET', '/api/v1/reports', $R],
            'reports.store F5.5' => ['POST', '/api/v1/reports', $R],
            'reports.download F5.5' => ['GET', '/api/v1/reports/999999/download', $R],
            'publish F4.8' => ['POST', '/api/v1/runs/{run}/publish', $A],
            'unpublish F4.8' => ['DELETE', '/api/v1/runs/{run}/publish', $A],
            'batches.index F4.6' => ['GET', '/api/v1/batches', $R],
            'batches.store F4.6' => ['POST', '/api/v1/batches', $R],
            'batches.show F4.6' => ['GET', '/api/v1/batches/{batch}', $R],
            'batches.cancel F4.6' => ['POST', '/api/v1/batches/{batch}/cancel', $R],
            'comparison F5.2' => ['GET', '/api/v1/comparison?dataset_version={version}', $RA],
            'comparison.batches F5.2' => ['GET', '/api/v1/comparison/batches?dataset_version={version}', $RA],
            'stability F5.4' => ['GET', '/api/v1/stability?dataset_version={version}&method=baseline', $R],
            'feedbacks.index F1.9' => ['GET', '/api/v1/feedbacks', $A],
            'feedbacks.update F1.9' => ['PATCH', '/api/v1/feedbacks/{feedback}', $A],
            'feedbacks.image F1.9' => ['GET', '/api/v1/feedbacks/{feedback}/images/0', $A],
            'queues N6' => ['GET', '/api/v1/queues', $A],
            'notifications.index F1.10' => ['GET', '/api/v1/notifications', $RA],
            'notifications.unread F1.10' => ['GET', '/api/v1/notifications/unread-count', $RA],
            'notifications.read-all F1.10' => ['POST', '/api/v1/notifications/read-all', $RA],
            'notifications.read F1.10' => ['POST', '/api/v1/notifications/{notif}/read', $RA],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_role_matrix_rest(string $method, string $path, array $allowed): void
    {
        Storage::fake('s3');
        $actors = [self::V => $this->makeUser(self::V), self::R => $this->makeUser(self::R), self::A => $this->makeUser(self::A)];
        $owner = $actors[self::R];
        $region = $this->khanhHoa();
        $v = DatasetVersion::create(['region_id' => $region->id, 'code' => 'T', 'period_from' => '2023-06', 'period_to' => '2023-07', 'file_path' => 'raw/x.csv']);
        $n = GridNetwork::create(['region_id' => $region->id, 'h' => 1, 'connectivity' => 4]);
        Cache::forever(GridNetwork::statusKey($n->id), ['status' => 'ready']);
        $base = ['dataset_version_id' => $v->id, 'method' => 'baseline', 'month' => '2023-06', 'eps' => 0.5, 'min_pts' => 3, 'w_t' => 1, 'w_s' => 1, 'w_x' => 0];
        $run = ClusteringRun::create([...$base, 'user_id' => $owner->id, 'status' => 'done', 'n_clusters' => 2]);
        $runDel = ClusteringRun::create([...$base, 'eps' => 0.6, 'user_id' => $owner->id, 'status' => 'failed']);
        $batch = RunBatch::create(['user_id' => $owner->id, 'total_runs' => 1, 'status' => 'running']);
        $tpl = ConfigTemplate::create(['user_id' => $owner->id, 'name' => 'a2-mau', 'method' => 'baseline', 'params' => ['eps' => 0.5, 'min_pts' => 3]]);
        $notif = Notification::create(['user_id' => $owner->id, 'type' => 'batch_done', 'title' => 'a2', 'link' => '/app']);
        $fb = Feedback::create(['type' => 'bug', 'content' => 'a2-phan-hoi', 'status' => 'new']);
        $target = $this->makeUser(self::R);
        $url = strtr($path, [
            '{user}' => $target->id, '{region}' => $region->id, '{version}' => $v->id, '{network}' => $n->id, '{runDel}' => $runDel->id,
            '{run}' => $run->id, '{batch}' => $batch->id, '{template}' => $tpl->id, '{notif}' => $notif->id, '{feedback}' => $fb->id,
            '{uuid}' => '7f8a2b9c-1d2e-4f30-9a1b-2c3d4e5f6a7b',
        ]);

        $this->json($method, $url)->assertStatus(401);
        foreach ([self::V, self::R, self::A] as $role) {
            Sanctum::actingAs($actors[$role]);
            $res = $this->json($method, $url);
            $status = $res->getStatusCode();
            if (in_array($role, $allowed, true)) {
                $this->assertNotContains($status, [401, 403], "{$role} phải được gọi {$method} {$url}, nhận {$status}: ".$res->getContent());
                $this->assertLessThan(500, $status, "{$role} {$method} {$url} lỗi máy chủ: ".mb_substr($res->getContent(), 0, 300));
            } else {
                $this->assertSame(403, $status, "{$role} không được gọi {$method} {$url}, nhận {$status}");
            }
            $this->app['auth']->forgetGuards();
        }
    }

    /** Khách: mọi route nội bộ trả 401, kể cả id không tồn tại (không dò được tài nguyên). */
    public function test_guest_gets_401_on_internal_routes_even_for_missing_ids(): void
    {
        foreach (['GET /api/v1/runs/999999', 'DELETE /api/v1/runs/999999', 'GET /api/v1/users/999999', 'POST /api/v1/runs/999999/publish',
            'GET /api/v1/batches/999999', 'PATCH /api/v1/config-templates/999999', 'GET /api/v1/dataset-versions/999999/stats'] as $line) {
            [$m, $u] = explode(' ', $line);
            $this->json($m, $u)->assertStatus(401);
        }
    }

    /** KT-BM-02: sai vai trò luôn 403 trước khi tìm bản ghi, kể cả id không tồn tại (không dò được id). */
    public function test_wrong_role_gets_403_before_record_lookup(): void
    {
        $this->actingAsRole(self::R);
        foreach (['GET /api/v1/users/999999', 'PATCH /api/v1/users/999999', 'POST /api/v1/users/999999/reset-password',
            'POST /api/v1/runs/999999/publish', 'DELETE /api/v1/runs/999999/publish', 'DELETE /api/v1/dataset-versions/999999',
            'PATCH /api/v1/regions/999999', 'PATCH /api/v1/feedbacks/999999'] as $line) {
            [$m, $u] = explode(' ', $line);
            $this->assertSame(403, $this->json($m, $u)->getStatusCode(), "researcher {$line}");
        }
        $this->app['auth']->forgetGuards();
        $this->actingAsRole(self::V);
        foreach (['GET /api/v1/runs/999999', 'DELETE /api/v1/runs/999999', 'GET /api/v1/batches/999999', 'GET /api/v1/regions/999999'] as $line) {
            [$m, $u] = explode(' ', $line);
            $this->assertSame(403, $this->json($m, $u)->getStatusCode(), "viewer {$line}");
        }
    }

    /** Tài khoản bị khóa giữa chừng: yêu cầu kế tiếp 401 trên mọi nhóm route, kể cả route chỉ của tài khoản. */
    public function test_deactivated_user_gets_401_everywhere(): void
    {
        $u = $this->makeUser(self::R, ['is_active' => false]);
        foreach (['GET /api/v1/auth/me', 'GET /api/v1/runs', 'GET /api/v1/notifications', 'POST /api/v1/auth/change-password'] as $line) {
            [$m, $p] = explode(' ', $line);
            Sanctum::actingAs($u);
            $this->assertSame(401, $this->json($m, $p)->getStatusCode(), $line);
            $this->app['auth']->forgetGuards();
        }
    }

    /** Vai trò thấp không tự nâng quyền (F1.5): researcher sửa role của chính mình bị 403, vai trò không đổi. */
    public function test_researcher_cannot_promote_self(): void
    {
        $me = $this->actingAsRole(self::R);
        $this->patchJson("/api/v1/users/{$me->id}", ['role' => 'admin'])->assertStatus(403);
        $this->assertSame('researcher', User::find($me->id)->role);
    }
}
