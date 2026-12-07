<?php

namespace Tests\Feature;

use App\Models\DatasetVersion;
use App\Models\GridNetwork;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Ma trận vai trò × endpoint (mục 7, F1.5): khách 401, sai vai trò 403, đúng vai trò không bị chặn. */
class RoleMatrixTest extends TestCase
{
    use RefreshDatabase;

    public static function endpoints(): array
    {
        // [method, path, vai trò được phép]
        $RA = ['researcher', 'admin'];
        $A = ['admin'];

        return [
            'users.index' => ['GET', '/api/v1/users', $A],
            'users.store' => ['POST', '/api/v1/users', $A],
            'users.update' => ['PATCH', '/api/v1/users/{user}', $A],
            'regions.index' => ['GET', '/api/v1/regions', $RA],
            'regions.store' => ['POST', '/api/v1/regions', $A],
            'regions.update' => ['PATCH', '/api/v1/regions/{region}', $A],
            'versions.index' => ['GET', '/api/v1/regions/{region}/dataset-versions', $RA],
            'versions.preview' => ['POST', '/api/v1/regions/{region}/dataset-versions/preview', $A],
            'versions.store' => ['POST', '/api/v1/regions/{region}/dataset-versions', $A],
            'versions.update' => ['PATCH', '/api/v1/dataset-versions/{version}', $A],
            'versions.destroy' => ['DELETE', '/api/v1/dataset-versions/{version}', $A],
            'stats' => ['GET', '/api/v1/dataset-versions/{version}/stats?month=2023-06', $RA],
            'observations' => ['GET', '/api/v1/dataset-versions/{version}/observations?month=2023-06', $RA],
            'networks.index' => ['GET', '/api/v1/regions/{region}/networks', $RA],
            'networks.store' => ['POST', '/api/v1/regions/{region}/networks', $A],
            'networks.show' => ['GET', '/api/v1/networks/{network}', $RA],
            'networks.edges' => ['GET', '/api/v1/networks/{network}/edges', $RA],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_role_matrix(string $method, string $path, array $allowed): void
    {
        $region = $this->khanhHoa();
        $v = DatasetVersion::create(['region_id' => $region->id, 'code' => 'T', 'period_from' => '2023-06', 'period_to' => '2023-07', 'file_path' => 'raw/x.csv']);
        $n = GridNetwork::create(['region_id' => $region->id, 'h' => 1, 'connectivity' => 4]);
        Cache::forever(GridNetwork::statusKey($n->id), ['status' => 'ready']);
        $target = $this->makeUser('researcher');
        $url = str_replace(['{user}', '{region}', '{version}', '{network}'], [$target->id, $region->id, $v->id, $n->id], $path);

        $this->json($method, $url)->assertStatus(401);
        foreach (['viewer', 'researcher', 'admin'] as $role) {
            $this->actingAsRole($role);
            $status = $this->json($method, $url)->getStatusCode();
            if (in_array($role, $allowed, true)) {
                $this->assertNotContains($status, [401, 403], "{$role} phải được gọi {$method} {$path}, nhận {$status}");
            } else {
                $this->assertSame(403, $status, "{$role} không được gọi {$method} {$path}");
            }
        }
    }

    public function test_public_endpoints_need_no_login(): void
    {
        $this->getJson('/api/v1/public/regions')->assertOk()->assertExactJson([]);
    }

    public function test_viewer_can_only_use_own_account_endpoints(): void
    {
        $this->actingAsRole('viewer');
        $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('role', 'viewer');
    }
}
