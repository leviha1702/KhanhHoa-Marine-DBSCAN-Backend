<?php

namespace Tests\a5;

use App\Models\ClusteringRun;
use App\Models\Region;
use App\Services\Dbscan\RunParams;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\FakeProcessResult;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimeoutException;
use Symfony\Component\Process\Process as SymfonyProcess;

/** Dữ liệu dùng chung của A5: vùng "a5-…" lưới 3×3 (smallCsv), 2 tháng, mạng lưới 4 hướng h=1. Gọi trong test dùng RefreshDatabase + Storage::fake('s3'). */
trait A5Fixture
{
    protected int $regionId;

    protected int $versionId;

    protected int $networkId;

    protected int $adminId;

    /**
     * Như Storage::fake('s3') nhưng thư mục riêng của A5: Storage::fake dùng chung storage/framework/testing/disks/s3
     * và xóa sạch thư mục đó khi bắt đầu mỗi test, nên agent khác chạy song song trong cùng container làm mất tệp của nhau.
     */
    protected function fakeS3(): void
    {
        $root = storage_path('framework/testing/disks/a5-s3-'.getmypid());
        (new Filesystem)->cleanDirectory($root);
        Storage::set('s3', Storage::build(['driver' => 'local', 'root' => $root, 'throw' => false]));
    }

    protected function seedRegion(bool $withNetwork = true): void
    {
        $this->adminId = $this->actingAsRole('admin')->id;
        $this->regionId = Region::create(['name' => 'a5-Khánh Hòa', 'lat_min' => 10.5, 'lat_max' => 13.5, 'lon_min' => 108.8333, 'lon_max' => 111.5])->id;
        $upload = $this->uploadCsv();
        $this->versionId = $this->postJson("/api/v1/regions/{$this->regionId}/dataset-versions", ['upload_id' => $upload])->assertStatus(202)->json('id');
        if ($withNetwork) {
            $this->networkId = $this->postJson("/api/v1/regions/{$this->regionId}/networks", ['connectivity' => 4, 'h' => 1])->assertStatus(202)->json('id');
        }
    }

    protected function uploadCsv(): string
    {
        return $this->post("/api/v1/regions/{$this->regionId}/dataset-versions/preview",
            ['file' => UploadedFile::fake()->createWithContent('a5-kh.csv', $this->smallCsv())], ['Accept' => 'application/json'])
            ->assertOk()->json('upload_id');
    }

    protected function runParams(array $over = []): array
    {
        return [...['dataset_version_id' => $this->versionId, 'method' => 'baseline', 'month' => '2023-07', 'eps' => 0.8, 'min_pts' => 2, 'w_t' => 1, 'w_s' => 1, 'w_x' => 0], ...$over];
    }

    /** Lần chạy queued tạo thẳng trong CSDL (không đi qua hàng đợi). */
    protected function queuedRun(int $userId, string $method = 'baseline', string $month = '2023-07'): ClusteringRun
    {
        $p = RunParams::make($this->versionId, $method, $month, 0.8, 2, 1.0, 1.0, 0.0, $this->networkId ?? null);

        return ClusteringRun::create([...$p, 'user_id' => $userId, 'status' => 'queued']);
    }

    /** Ngoại lệ giống hệt PendingProcess::run() ném khi tiến trình vượt timeout. */
    protected static function timedOut(int $seconds = 120): ProcessTimedOutException
    {
        $p = new SymfonyProcess(['python3', 'a5-sleep.py']);
        $p->setTimeout($seconds);

        return new ProcessTimedOutException(new SymfonyTimeoutException($p, SymfonyTimeoutException::TYPE_GENERAL), new FakeProcessResult(exitCode: 143));
    }

    /** Chạy job qua hàng đợi sync (gọi failed() khi lỗi như worker thật); trả ngoại lệ nếu có. */
    protected static function dispatchCatching(object $job): ?\Throwable
    {
        try {
            dispatch($job);
        } catch (\Throwable $e) {
            return $e;
        }

        return null;
    }
}
