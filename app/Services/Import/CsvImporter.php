<?php

namespace App\Services\Import;

use App\Models\Cell;
use App\Models\DatasetVersion;
use App\Models\Region;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * F2.3 nhập CSV vào CSDL, F2.4 tiền xử lý.
 * Tệp gốc lưu MinIO raw/{region}/{sha256}.csv: cùng nội dung → cùng đường dẫn → cùng phiên bản dữ liệu,
 * nên nhập lại không sinh phiên bản hay dòng trùng (khóa UNIQUE (dataset_version_id, cell_id, time) chặn thêm ở CSDL).
 */
class CsvImporter
{
    public const CHUNK = 1000;

    public static function rawPath(int $regionId, string $sha256): string
    {
        return "raw/{$regionId}/{$sha256}.csv";
    }

    /** Giữ thông tin phiên xem trước 1 ngày để bước xác nhận nhập (POST dataset-versions) dùng upload_id. */
    public static function rememberUpload(Region $region, array $preview): void
    {
        Cache::put("upload:{$region->id}:{$preview['upload_id']}", [
            'period_from' => $preview['period_from'], 'period_to' => $preview['period_to'], 'file_name' => $preview['file_name'],
        ], now()->addDay());
    }

    /**
     * Kiểm tra tệp, lưu bản gốc lên MinIO, trả bản xem trước 20 dòng đầu và thống kê.
     *
     * @return array<string, mixed>
     */
    public function preview(UploadedFile $file, Region $region): array
    {
        $sha = hash_file('sha256', $file->getRealPath());
        $fh = fopen($file->getRealPath(), 'r');
        $validator = new CsvRowValidator($region);
        $header = fgetcsv($fh, escape: '');
        if ($header === false) {
            fclose($fh);

            return ['error' => 'Tệp rỗng hoặc không đọc được.'];
        }
        $missing = $validator->setHeader($header);
        if ($missing) {
            fclose($fh);

            return ['error' => 'Thiếu cột bắt buộc: '.implode(', ', $missing).'. Tệp bị từ chối.', 'missing' => $missing];
        }

        $report = new CsvReport;
        $rows = [];
        $line = 1;
        $pos = array_flip(array_map(fn ($h) => mb_strtolower(trim((string) $h, " \t\n\r\0\x0B\u{FEFF}")), $header));
        while (($cols = fgetcsv($fh, escape: '')) !== false) {
            $line++;
            if ($cols === [null]) {
                continue;
            }
            $r = $validator->check($cols);
            $report->add($line, $r);
            if (count($rows) < 20) {
                $rows[] = ['line' => $line, 'status' => $r['ok'] ? 'ok' : CsvRowValidator::REASONS[$r['reason']]]
                    + array_combine(CsvRowValidator::REQUIRED, array_map(fn ($k) => $cols[$pos[$k]] ?? null, CsvRowValidator::REQUIRED));
            }
        }
        fclose($fh);

        $path = self::rawPath($region->id, $sha);
        if (! Storage::disk('s3')->exists($path)) {
            Storage::disk('s3')->putFileAs("raw/{$region->id}", $file, "{$sha}.csv");
        }
        $existing = DatasetVersion::where('region_id', $region->id)->where('file_path', $path)->first();

        return [
            'upload_id' => $sha,
            'file_name' => $file->getClientOriginalName(),
            'size' => $file->getSize(),
            'header' => CsvRowValidator::REQUIRED,
            'rows' => $rows,
            ...$report->toArray(),
            'existing_version' => $existing ? ['id' => $existing->id, 'code' => $existing->code, 'row_count' => $existing->rowCount()] : null,
        ];
    }

    /**
     * Đọc lại tệp gốc từ MinIO và ghi ô lưới + số đo trong một giao dịch, ghi gộp 1.000 dòng/câu.
     * mode = skip: trùng (ô, tháng) đã có thì bỏ qua; overwrite: ghi đè giá trị.
     *
     * @return array<string, mixed>
     */
    public function import(DatasetVersion $version, string $mode): array
    {
        $region = $version->region;
        $stream = Storage::disk('s3')->readStream($version->file_path);
        if (! $stream) {
            throw new RuntimeException('Không đọc được tệp gốc trên MinIO: '.$version->file_path);
        }
        $validator = new CsvRowValidator($region);
        $header = fgetcsv($stream, escape: '');
        $missing = $header ? $validator->setHeader($header) : CsvRowValidator::REQUIRED;
        if ($missing) {
            throw new RuntimeException('Thiếu cột bắt buộc: '.implode(', ', $missing));
        }

        $report = new CsvReport;
        $before = $version->observations()->count();
        $affected = 0;
        $cellIds = Cell::where('region_id', $region->id)->get(['id', 'row', 'col'])
            ->mapWithKeys(fn ($c) => [$c->row.':'.$c->col => $c->id])->all();
        $started = microtime(true);

        DB::transaction(function () use ($stream, $validator, $report, $version, $region, $mode, &$affected, &$cellIds) {
            $buffer = [];
            $line = 1;
            while (($cols = fgetcsv($stream, escape: '')) !== false) {
                $line++;
                if ($cols === [null]) {
                    continue;
                }
                $r = $validator->check($cols);
                $report->add($line, $r);
                if ($r['ok']) {
                    $buffer[] = $r['row'];
                }
                if (count($buffer) >= self::CHUNK) {
                    $affected += $this->flush($buffer, $version, $region, $mode, $cellIds);
                    $buffer = [];
                    if ($report->total % 10000 < self::CHUNK) {
                        $this->progress($version, ['processed_rows' => $report->total]);
                    }
                }
            }
            if ($buffer) {
                $affected += $this->flush($buffer, $version, $region, $mode, $cellIds);
            }
            $summary = $report->toArray();
            if ($summary['period_from']) {
                $version->forceFill(['period_from' => $summary['period_from'], 'period_to' => $summary['period_to']])->save();
            }
        });
        if (is_resource($stream)) {
            fclose($stream);
        }

        $after = $version->observations()->count();
        $inserted = $after - $before;
        $updated = $mode === 'overwrite' ? intdiv(max(0, $affected - $inserted), 2) : 0;

        return [
            ...$report->toArray(),
            'mode' => $mode,
            'inserted_rows' => $inserted,
            'updated_rows' => $updated,
            'unchanged_rows' => max(0, $report->valid - $inserted - $updated),
            'observations_total' => $after,
            'cells_in_region' => Cell::where('region_id', $region->id)->count(),
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, int>  $cellIds
     */
    private function flush(array $rows, DatasetVersion $version, Region $region, string $mode, array &$cellIds): int
    {
        $newCells = [];
        foreach ($rows as $r) {
            $k = $r['row'].':'.$r['col'];
            if (! isset($cellIds[$k]) && ! isset($newCells[$k])) {
                $newCells[$k] = ['region_id' => $region->id, 'row' => $r['row'], 'col' => $r['col'],
                    'latitude' => $r['latitude'], 'longitude' => $r['longitude'], 'created_at' => now(), 'updated_at' => now()];
            }
        }
        if ($newCells) {
            DB::table('cells')->upsert(array_values($newCells), ['region_id', 'row', 'col'], ['latitude', 'longitude', 'updated_at']);
            Cell::where('region_id', $region->id)->get(['id', 'row', 'col'])
                ->each(function ($c) use (&$cellIds) { $cellIds[$c->row.':'.$c->col] = $c->id; });
        }

        $obs = array_map(fn ($r) => [
            'cell_id' => $cellIds[$r['row'].':'.$r['col']],
            'dataset_version_id' => $version->id,
            'time' => $r['time'],
            'thetao' => $r['thetao'], 'so' => $r['so'], 'uo' => $r['uo'], 'vo' => $r['vo'],
        ], $rows);

        return $mode === 'overwrite'
            ? DB::table('observations')->upsert($obs, ['dataset_version_id', 'cell_id', 'time'], ['thetao', 'so', 'uo', 'vo'])
            : DB::table('observations')->insertOrIgnore($obs);
    }

    /** @param array<string, mixed> $patch */
    public function progress(DatasetVersion $version, array $patch): void
    {
        $key = DatasetVersion::importKey($version->id);
        Cache::forever($key, array_merge(Cache::get($key, []), $patch));
    }
}
