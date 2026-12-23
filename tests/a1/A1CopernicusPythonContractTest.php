<?php

namespace Tests\a1;

use App\Models\Region;
use App\Services\Import\CopernicusDownloader;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * A1 · Tầng 2 (integration PHP <-> Python) · F2.2: hợp đồng của python/download_copernicus.py
 * (dòng cuối stdout là JSON, lỗi thì mã thoát 2) và cách CopernicusDownloader::download đọc nó.
 * Không gọi mạng: các test chạy script thật đều dừng ở bước kiểm tài khoản trước khi nạp copernicusmarine.
 */
class A1CopernicusPythonContractTest extends TestCase
{
    private function region(): Region
    {
        return new Region(['lat_min' => 10.5, 'lat_max' => 13.5, 'lon_min' => 108.8333, 'lon_max' => 111.5]);
    }

    private function scriptArgs(): array
    {
        return [config('khdb.copernicus.python_bin'), base_path('python/download_copernicus.py'), '--dataset', 'cmems_mod_glo_phy_my_0.083deg_P1M-m',
            '--lon-min', '108.8333', '--lon-max', '111.5', '--lat-min', '10.5', '--lat-max', '13.5',
            '--from', '2020-01', '--to', '2020-03', '--out', sys_get_temp_dir().'/a1-never-written.nc'];
    }

    public function test_script_without_credentials_exits2_and_prints_json_credentials_error(): void
    {
        $result = Process::env(['COPERNICUSMARINE_SERVICE_USERNAME' => '', 'COPERNICUSMARINE_SERVICE_PASSWORD' => ''])->run($this->scriptArgs());

        $this->assertSame(2, $result->exitCode());
        $lines = preg_split('/\R/', trim($result->output()));
        $json = json_decode((string) end($lines), true);
        $this->assertSame('credentials', $json['code'] ?? null, 'stdout: '.$result->output().' stderr: '.$result->errorOutput());
        $this->assertNotEmpty($json['error']);
    }

    public function test_script_missing_required_argument_exits2_with_empty_stdout(): void
    {
        $result = Process::run([config('khdb.copernicus.python_bin'), base_path('python/download_copernicus.py'), '--dataset', 'x']);

        $this->assertSame(2, $result->exitCode());
        $this->assertSame('', trim($result->output()));
    }

    public function test_downloader_real_script_with_empty_account_returns_credentials_code(): void
    {
        config(['khdb.copernicus.username' => '', 'khdb.copernicus.password' => '']);

        $got = (new CopernicusDownloader)->download($this->region(), '2020-01', '2020-03', sys_get_temp_dir().'/a1-never-written.nc');

        $this->assertSame('credentials', $got['code']);
        $this->assertArrayHasKey('error', $got);
    }

    public function test_downloader_non_json_crash_output_returns_generic_unknown_error(): void
    {
        Process::fake(['*download_copernicus.py*' => Process::result("Traceback (most recent call last):\n  ...\n", 'boom', 1)]);

        $got = (new CopernicusDownloader)->download($this->region(), '2020-01', '2020-03', '/tmp/a1.nc');

        $this->assertSame(['error' => 'Tải từ Copernicus Marine thất bại.', 'code' => 'unknown'], $got);
    }

    public function test_downloader_exit0_but_error_json_is_treated_as_failure(): void
    {
        Process::fake(['*download_copernicus.py*' => Process::result(json_encode(['error' => 'a1-lỗi', 'code' => 'request']), '', 0)]);

        $got = (new CopernicusDownloader)->download($this->region(), '2020-01', '2020-03', '/tmp/a1.nc');

        $this->assertSame(['error' => 'a1-lỗi', 'code' => 'request'], $got);
    }

    public function test_downloader_log_lines_before_json_parses_last_line(): void
    {
        $ok = ['file' => '/tmp/a1.nc', 'bytes' => 123, 'dataset' => 'cmems_mod_glo_phy_my_0.083deg_P1M-m'];
        Process::fake(['*download_copernicus.py*' => Process::result("INFO a1 log line\nINFO another\n".json_encode($ok)."\n")]);

        $got = (new CopernicusDownloader)->download($this->region(), '2020-01', '2020-03', '/tmp/a1.nc');

        $this->assertSame($ok, $got);
    }

    public function test_downloader_passes_region_box_and_months_as_args_and_account_only_via_env(): void
    {
        config(['khdb.copernicus.username' => 'a1-user', 'khdb.copernicus.password' => 'a1-secret-pass']);
        Process::fake(['*download_copernicus.py*' => Process::result(json_encode(['file' => '/tmp/a1.nc', 'bytes' => 1, 'dataset' => 'd']))]);

        (new CopernicusDownloader)->download($this->region(), '2020-01', '2020-03', '/tmp/a1.nc');

        Process::assertRan(function ($p) {
            $cmd = $p->command;
            $at = fn (string $flag) => $cmd[array_search($flag, $cmd, true) + 1];

            return $at('--lat-min') === '10.5' && $at('--lat-max') === '13.5' && $at('--lon-max') === '111.5'
                && $at('--from') === '2020-01' && $at('--to') === '2020-03'
                && ! str_contains(implode(' ', $cmd), 'a1-secret-pass')
                && $p->environment['COPERNICUSMARINE_SERVICE_PASSWORD'] === 'a1-secret-pass';
        });
    }
}
