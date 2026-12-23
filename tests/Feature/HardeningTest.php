<?php

namespace Tests\Feature;

use App\Jobs\BuildNetworkJob;
use App\Jobs\ImportDatasetJob;
use App\Models\DatasetVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Lỗi tìm thấy ở kiểm thử 7 tầng Đợt 1 (docs/02-ky-thuat/2026-12-11-kiem-thu-7-tang-vong-1.md). */
class HardeningTest extends TestCase
{
    use RefreshDatabase;

    /** KT-BM-02: không dò được id tài khoản - sai vai trò luôn 403, kể cả id không tồn tại. */
    public function test_researcher_gets_403_for_missing_user_id(): void
    {
        $this->actingAsRole('researcher');

        $this->patchJson('/api/v1/users/999999', ['role' => 'admin'])->assertStatus(403);
        $this->getJson('/api/v1/users/999999')->assertStatus(403);
    }

    public function test_admin_still_gets_404_for_missing_user_id(): void
    {
        $this->actingAsRole('admin');

        $this->getJson('/api/v1/users/999999')->assertStatus(404);
    }

    /** KT-BM-03 (phần Laravel), KT-BM-01: X-Forwarded-Host/Prefix từ client không được đổi host, đường dẫn sinh ra. */
    public function test_forwarded_host_and_prefix_headers_are_ignored(): void
    {
        Route::get('/api/v1/__qa-url', fn (Request $r) => response()->json(['host' => $r->getHost(), 'url' => url('/x')]));

        $res = $this->getJson('/api/v1/__qa-url', ['X-Forwarded-Host' => 'evil.example', 'X-Forwarded-Prefix' => '/evil'])->assertOk();

        $this->assertNotSame('evil.example', $res->json('host'));
        $this->assertStringNotContainsString('evil', $res->json('url'));
    }

    /**
     * KT-TC-02: retry_after của hàng đợi Redis phải lớn hơn timeout của mọi job, nếu không job chạy lâu bị lấy ra chạy lần 2
     * (tries=1 → đánh dấu lỗi dù lần 1 thành công). Worker trong compose chạy --timeout=900.
     */
    public function test_queue_retry_after_exceeds_longest_job_timeout(): void
    {
        $retryAfter = config('queue.connections.redis.retry_after');
        foreach ([ImportDatasetJob::class, BuildNetworkJob::class] as $job) {
            $timeout = (new \ReflectionClass($job))->getProperty('timeout')->getDefaultValue();
            $this->assertGreaterThan($timeout, $retryAfter, "retry_after {$retryAfter}s phải > timeout {$timeout}s của {$job}");
        }
        $this->assertGreaterThan(900, $retryAfter, 'retry_after phải > --timeout=900 của worker');
    }

    /** KT-TH-10: dọn tệp gốc MinIO không phiên bản nào trỏ tới và không còn phiên tải lên đang chờ. */
    public function test_prune_raw_deletes_only_orphan_files(): void
    {
        Storage::fake('s3');
        $region = $this->khanhHoa();
        $used = 'raw/'.$region->id.'/'.str_repeat('a', 64).'.csv';
        $pending = 'raw/'.$region->id.'/'.str_repeat('b', 64).'.csv';
        $orphan = 'raw/1/'.str_repeat('c', 64).'.csv';
        foreach ([$used, $pending, $orphan] as $p) {
            Storage::disk('s3')->put($p, 'time,row,col');
        }
        DatasetVersion::create(['region_id' => $region->id, 'code' => 'V1', 'period_from' => '2023-06', 'period_to' => '2023-07', 'file_path' => $used]);
        Cache::put('upload:'.$region->id.':'.str_repeat('b', 64), ['period_from' => '2023-06'], 3600);

        $this->artisan('khdb:prune-raw', ['--dry-run' => true])->expectsOutputToContain($orphan)->assertSuccessful();
        Storage::disk('s3')->assertExists($orphan);

        $this->artisan('khdb:prune-raw')->assertSuccessful();

        Storage::disk('s3')->assertMissing($orphan);
        Storage::disk('s3')->assertExists($used);
        Storage::disk('s3')->assertExists($pending);
    }

    /**
     * BUG-R1-14: đăng nhập sai với email có tài khoản và email không có tài khoản phải cho cùng phản hồi qua 6 lần thử,
     * để không dò được email nào đã đăng ký (trước đây email có thật bị 429 ở lần 5, email không có thì 422 mãi).
     */
    public function test_login_failures_look_the_same_for_existing_and_unknown_email(): void
    {
        $this->makeUser('researcher', ['email' => 'co-that@khdb.test', 'password' => 'Secret@123']);
        $seen = [];
        foreach (['co-that@khdb.test', 'khong-co@khdb.test'] as $email) {
            for ($i = 1; $i <= 6; $i++) {
                $res = $this->withHeaders(self::SPA)->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'sai-mat-khau']);
                $seen[$email][] = $res->getStatusCode().' '.$res->json('message').' '.json_encode($res->json('errors'));
            }
        }

        $this->assertStringStartsWith('422 ', $seen['co-that@khdb.test'][0]);
        $this->assertStringStartsWith('429 ', $seen['co-that@khdb.test'][5]);
        $this->assertSame($seen['co-that@khdb.test'], $seen['khong-co@khdb.test']);
    }

    /** BUG-R1-14 (thời gian): email không có tài khoản vẫn kiểm mật khẩu với một hash giả, tốn cùng công như email có thật. */
    public function test_login_with_unknown_email_still_checks_a_password_hash(): void
    {
        Hash::spy();

        $this->withHeaders(self::SPA)->postJson('/api/v1/auth/login', ['email' => 'khong-co@khdb.test', 'password' => 'sai-mat-khau'])->assertStatus(422);

        Hash::shouldHaveReceived('check')->once();
    }
}
