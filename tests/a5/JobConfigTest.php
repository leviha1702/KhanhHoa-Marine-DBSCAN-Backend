<?php

namespace Tests\a5;

use App\Jobs\BuildNetworkJob;
use App\Jobs\DownloadCopernicusJob;
use App\Jobs\FinalizeBatchJob;
use App\Jobs\GenerateReportJob;
use App\Jobs\ImportDatasetJob;
use App\Jobs\RunDbscanJob;
use App\Services\Import\NetcdfConverter;
use App\Services\Metrics\PythonMetricsClient;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\TestCase;

/**
 * Tầng độ tin cậy (A5): cấu hình retry/timeout của mọi job so với retry_after của kết nối redis (KT-TC-02).
 * Laravel: $timeout của job THẮNG --timeout của worker; job chạy lâu hơn retry_after bị worker khác lấy lại
 * (lần 2 → MaxAttemptsExceeded vì tries=1 → failed() chạy trong khi lần 1 còn đang chạy).
 */
class JobConfigTest extends TestCase
{
    public static function jobs(): array
    {
        return [
            'ImportDatasetJob F2.3' => [ImportDatasetJob::class],
            'BuildNetworkJob F3' => [BuildNetworkJob::class],
            'RunDbscanJob F4.3-F4.5' => [RunDbscanJob::class],
            'FinalizeBatchJob F4.6' => [FinalizeBatchJob::class],
            'GenerateReportJob F5.5' => [GenerateReportJob::class],
            'DownloadCopernicusJob F2.2' => [DownloadCopernicusJob::class],
        ];
    }

    #[DataProvider('jobs')]
    public function test_job_timeout_is_below_redis_retry_after(string $job): void
    {
        $timeout = (new ReflectionClass($job))->getDefaultProperties()['timeout'];
        $retryAfter = (int) config('queue.connections.redis.retry_after');

        $this->assertLessThan($retryAfter, $timeout, "{$job}::\$timeout={$timeout}s phải < retry_after={$retryAfter}s");
    }

    #[DataProvider('jobs')]
    public function test_job_has_single_try_and_failed_handler(string $job): void
    {
        $r = new ReflectionClass($job);

        $this->assertSame(1, $r->getDefaultProperties()['tries']);
        $this->assertTrue($r->hasMethod('failed'), "{$job} thiếu failed()");
    }

    public function test_python_timeouts_fit_inside_their_job_timeout(): void
    {
        $download = (int) config('khdb.copernicus.timeout');

        $this->assertLessThan(600, PythonMetricsClient::TIMEOUT_SECONDS, 'metrics.py < RunDbscanJob 600 s');
        $this->assertLessThan(1200, $download + NetcdfConverter::TIMEOUT_SECONDS, 'tải + chuyển .nc < DownloadCopernicusJob 1200 s');
    }
}
