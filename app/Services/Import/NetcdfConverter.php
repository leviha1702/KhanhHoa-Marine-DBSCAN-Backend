<?php

namespace App\Services\Import;

use App\Models\Cell;
use App\Models\Region;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

/**
 * F2.2 (phần đọc tệp, chưa có tài khoản Copernicus): chuyển NetCDF GLORYS12V1 sang CSV nhập F2.3 bằng python/to_csv.py.
 * Hàng/cột neo theo một ô đã có của vùng để cùng ô biển luôn cùng (row, col); vùng chưa có ô thì neo góc tây nam của tệp.
 */
class NetcdfConverter
{
    public const TIMEOUT_SECONDS = 120;

    /** Chữ ký NetCDF4 (HDF5) hoặc NetCDF3 cổ điển. */
    public static function isNetcdf(string $path): bool
    {
        $magic = (string) @file_get_contents($path, false, null, 0, 4);

        return $magic === "\x89HDF" || str_starts_with($magic, 'CDF');
    }

    /** @return array{csv: string, summary: array<string, mixed>}|array{error: string} */
    public function convert(UploadedFile $nc, Region $region): array
    {
        $csv = tempnam(sys_get_temp_dir(), 'khdb-nc-');
        $args = [config('khdb.python_bin'), base_path('python/to_csv.py'), $nc->getRealPath(), $csv];
        $anchor = Cell::where('region_id', $region->id)->orderBy('row')->orderBy('col')->first(['row', 'col', 'latitude', 'longitude']);
        if ($anchor) {
            array_push($args, '--anchor-lat', (string) $anchor->latitude, '--anchor-lon', (string) $anchor->longitude,
                '--anchor-row', (string) $anchor->row, '--anchor-col', (string) $anchor->col);
        }
        $result = Process::timeout(self::TIMEOUT_SECONDS)->env(['HDF5_DISABLE_VERSION_CHECK' => '2'])->run($args);
        $lines = preg_split('/\R/', trim($result->output()));
        $out = json_decode((string) end($lines), true);
        if (! $result->successful() || ! is_array($out) || isset($out['error'])) {
            @unlink($csv);
            Log::warning('netcdf.convert_failed', ['region_id' => $region->id, 'exit' => $result->exitCode(), 'error' => $out['error'] ?? mb_substr($result->errorOutput(), 0, 500)]);

            return ['error' => $out['error'] ?? 'Không chuyển được tệp NetCDF sang CSV.'];
        }

        return ['csv' => $csv, 'summary' => $out];
    }
}
