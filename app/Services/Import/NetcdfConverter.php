<?php

namespace App\Services\Import;

use App\Models\Cell;
use App\Models\Region;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/**
 * F2.2: chuyển NetCDF GLORYS12V1 (tải lên hoặc tải trực tiếp từ Copernicus Marine) sang CSV nhập F2.3 bằng python/to_csv.py.
 * Hàng/cột neo theo một ô đã có của vùng để cùng ô biển luôn cùng (row, col); vùng chưa có ô thì neo góc tây nam của tệp.
 */
class NetcdfConverter
{
    /** BUG-R1-19: nhỏ hơn fastcgi_read_timeout 120 s của Nginx để người dùng nhận lỗi rõ ràng thay vì 504. */
    public const TIMEOUT_SECONDS = 100;

    /** Chữ ký NetCDF4 (HDF5) hoặc NetCDF3 cổ điển. */
    public static function isNetcdf(string $path): bool
    {
        $magic = (string) @file_get_contents($path, false, null, 0, 4);

        return $magic === "\x89HDF" || str_starts_with($magic, 'CDF');
    }

    /** @return array{csv: string, summary: array<string, mixed>}|array{error: string} */
    public function convert(string $ncPath, Region $region): array
    {
        $csv = tempnam(sys_get_temp_dir(), 'khdb-nc-');
        $args = [config('khdb.python_bin'), base_path('python/to_csv.py'), $ncPath, $csv];
        $anchor = Cell::where('region_id', $region->id)->orderBy('row')->orderBy('col')->first(['row', 'col', 'latitude', 'longitude']);
        if ($anchor) {
            array_push($args, '--anchor-lat', (string) $anchor->latitude, '--anchor-lon', (string) $anchor->longitude,
                '--anchor-row', (string) $anchor->row, '--anchor-col', (string) $anchor->col);
        }
        try {
            $result = Process::timeout(self::TIMEOUT_SECONDS)->env(['HDF5_DISABLE_VERSION_CHECK' => '2'])->run($args);
        } catch (ProcessTimedOutException $e) {
            // BUG-R1-19: quá thời gian thì báo lỗi nhập (422), không để lỗi không bắt thành 500
            @unlink($csv);
            Log::warning('netcdf.convert_timeout', ['region_id' => $region->id, 'seconds' => self::TIMEOUT_SECONDS]);

            return ['error' => 'Chuyển tệp NetCDF quá '.self::TIMEOUT_SECONDS.' giây. Hãy chia tệp theo khoảng tháng ngắn hơn rồi tải lên lại.'];
        }
        $lines = preg_split('/\R/', trim($result->output()));
        $out = json_decode((string) end($lines), true);
        if (! $result->successful() || ! is_array($out) || isset($out['error'])) {
            @unlink($csv);
            Log::warning('netcdf.convert_failed', ['region_id' => $region->id, 'exit' => $result->exitCode(), 'error' => $out['error'] ?? mb_substr($result->errorOutput(), 0, 500)]);

            return ['error' => $out['error'] ?? 'Không chuyển được tệp NetCDF sang CSV.'];
        }

        return ['csv' => $csv, 'summary' => $out];
    }

    /**
     * NetCDF → CSV → xem trước F2.3 (CsvImporter); tệp .nc gốc lưu cạnh CSV trên MinIO (raw/{region}/{upload_id}.nc).
     *
     * @return array<string, mixed> bản xem trước có thêm source, hoặc ['error' => ...]
     */
    public function preview(string $ncPath, string $fileName, Region $region, CsvImporter $importer, array $sourceExtra = []): array
    {
        $conv = $this->convert($ncPath, $region);
        if (isset($conv['error'])) {
            return $conv;
        }
        try {
            $csv = new UploadedFile($conv['csv'], pathinfo($fileName, PATHINFO_FILENAME).'.csv', 'text/csv', null, true);
            $preview = $importer->preview($csv, $region);
        } finally {
            @unlink($conv['csv']);
        }
        if (isset($preview['error'])) {
            return $preview;
        }
        $nc = "raw/{$region->id}/{$preview['upload_id']}.nc";
        if (! Storage::disk('s3')->exists($nc)) {
            Storage::disk('s3')->putFileAs("raw/{$region->id}", new File($ncPath), "{$preview['upload_id']}.nc");
        }
        $preview['source'] = ['format' => 'netcdf', 'file_name' => $fileName, ...$conv['summary'], ...$sourceExtra];

        return $preview;
    }
}
