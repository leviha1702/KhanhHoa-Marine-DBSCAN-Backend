<?php

namespace App\Services\Import;

use App\Models\Region;

/**
 * Kiểm tra cấu trúc và từng dòng CSV GLORYS12V1 (F2.3) và tiền xử lý (F2.4):
 * - thiếu cột bắt buộc → từ chối cả tệp;
 * - dòng sai định dạng, ngoài khung vùng, trùng (ô, tháng) → bỏ qua và liệt kê;
 * - thetao/so rỗng hoặc NaN (ô đất liền, thiếu giá trị) → loại;
 * - giá trị ngoài khoảng hợp lý → giữ nhưng cảnh báo.
 */
class CsvRowValidator
{
    public const REQUIRED = ['time', 'row', 'col', 'latitude', 'longitude', 'thetao', 'so', 'uo', 'vo'];

    public const REASONS = [
        'format' => 'Sai định dạng (tháng YYYY-MM, hàng/cột nguyên, tọa độ số)',
        'nan' => 'Thiếu nhiệt độ/độ mặn (NaN, ô đất liền)',
        'outside' => 'Tọa độ nằm ngoài khung vùng',
        'duplicate' => 'Trùng (ô, tháng) trong tệp',
    ];

    /** Khoảng hợp lý mặc định cho biển nhiệt đới tầng mặt; ngoài khoảng thì cảnh báo, không loại. */
    public const RANGES = ['thetao' => [-2.0, 40.0], 'so' => [0.0, 42.0], 'uo' => [-5.0, 5.0], 'vo' => [-5.0, 5.0]];

    /** @var array<string, int> */
    private array $index = [];

    /** @var array<string, true> */
    private array $seen = [];

    private float $tol;

    public function __construct(private readonly Region $region)
    {
        $this->tol = Region::GRID_STEP / 2 + 1e-6;
    }

    /**
     * @param  list<string>  $header
     * @return list<string> Các cột còn thiếu.
     */
    public function setHeader(array $header): array
    {
        $header = array_map(fn ($h) => mb_strtolower(trim((string) $h, " \t\n\r\0\x0B\u{FEFF}")), $header);
        $this->index = array_flip($header);

        return array_values(array_diff(self::REQUIRED, $header));
    }

    /**
     * @param  list<string|null>  $cols
     * @return array{ok: bool, reason?: string, row?: array<string, mixed>, warn?: list<string>}
     */
    public function check(array $cols): array
    {
        $v = fn (string $k) => isset($cols[$this->index[$k]]) ? trim((string) $cols[$this->index[$k]]) : '';
        $time = $v('time');
        $row = $v('row');
        $col = $v('col');
        $lat = $v('latitude');
        $lon = $v('longitude');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $time) || ! ctype_digit($row) || ! ctype_digit($col)
            || ! is_numeric($lat) || ! is_numeric($lon) || (int) $row > 32767 || (int) $col > 32767) {
            return ['ok' => false, 'reason' => 'format'];
        }
        $t = $this->num($v('thetao'));
        $s = $this->num($v('so'));
        if ($t === null || $s === null) {
            return ['ok' => false, 'reason' => 'nan'];
        }
        $lat = (float) $lat;
        $lon = (float) $lon;
        $r = $this->region;
        if ($lat < $r->lat_min - $this->tol || $lat > $r->lat_max + $this->tol || $lon < $r->lon_min - $this->tol || $lon > $r->lon_max + $this->tol) {
            return ['ok' => false, 'reason' => 'outside'];
        }
        $key = $time.'|'.$row.'|'.$col;
        if (isset($this->seen[$key])) {
            return ['ok' => false, 'reason' => 'duplicate'];
        }
        $this->seen[$key] = true;
        $u = $this->num($v('uo'));
        $w = $this->num($v('vo'));

        $warn = [];
        foreach (['thetao' => $t, 'so' => $s, 'uo' => $u, 'vo' => $w] as $k => $x) {
            if ($x !== null && ($x < self::RANGES[$k][0] || $x > self::RANGES[$k][1])) {
                $warn[] = $k;
            }
        }

        return ['ok' => true, 'warn' => $warn, 'row' => [
            'time' => $time, 'row' => (int) $row, 'col' => (int) $col, 'latitude' => round($lat, 6), 'longitude' => round($lon, 6),
            'thetao' => $t, 'so' => $s, 'uo' => $u, 'vo' => $w,
        ]];
    }

    private function num(string $x): ?float
    {
        if ($x === '' || ! is_numeric($x)) {
            return null;
        }
        $f = (float) $x;

        return is_nan($f) || is_infinite($f) ? null : $f;
    }
}
