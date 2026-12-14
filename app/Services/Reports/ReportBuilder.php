<?php

namespace App\Services\Reports;

use App\Models\ClusteringRun;
use App\Models\DatasetVersion;
use App\Models\Region;
use App\Models\RunBatch;
use App\Services\Dbscan\DbscanService;
use App\Services\Evaluation\ClusterSummary;
use App\Services\Evaluation\ComparisonService;
use App\Services\Grid\GridService;
use Dompdf\Dompdf;
use Dompdf\Options;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/**
 * F5.5 xuất báo cáo của một lô (tập so sánh F5.2): bảng chỉ số, chuỗi theo tháng, cấu hình, bản đồ cụm.
 * CSV/Excel bằng openspout; PDF bằng dompdf, bản đồ cụm và biểu đồ vẽ SVG ở máy chủ (không cần trình duyệt, chạy trong hàng đợi).
 */
class ReportBuilder
{
    /** Thứ tự xuất trong tệp: cấu hình → bảng chỉ số → chuỗi theo tháng/biểu đồ → bản đồ cụm. */
    public const SECTIONS = ['config', 'metrics', 'charts', 'map'];

    private const METHOD_LABEL = ['baseline' => 'DBSCAN nền', 'spatial' => 'DBSCAN có không gian', 'network' => 'DBSCAN cải tiến', 'network_adaptive' => 'DBSCAN cải tiến (ε thích nghi)'];

    private const METHOD_COLOR = ['baseline' => '#4E79A7', 'spatial' => '#F28E2B', 'network' => '#59A14F', 'network_adaptive' => '#B07AA1'];

    private const CLUSTER_COLORS = ['#4E79A7', '#F28E2B', '#59A14F', '#E15759', '#76B7B2', '#EDC948', '#B07AA1', '#FF9DA7', '#9C755F'];

    private const NOISE_COLOR = '#9AA0AC';

    public function __construct(private ComparisonService $comparison, private GridService $grids) {}

    /**
     * @param  array{name: string, format: string, sections: list<string>, from: string, to: string, region_id: int, batch_id: int}  $req
     * @return array{bytes: string, ext: string, mime: string}
     */
    public function build(array $req): array
    {
        $data = $this->collect($req);

        return match ($req['format']) {
            'csv' => ['bytes' => $this->csv($data, $req['sections']), 'ext' => 'csv', 'mime' => 'text/csv; charset=utf-8'],
            'xlsx' => ['bytes' => $this->xlsx($data, $req['sections']), 'ext' => 'xlsx', 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            default => ['bytes' => $this->pdf($data, $req), 'ext' => 'pdf', 'mime' => 'application/pdf'],
        };
    }

    /** @return array<string, mixed> */
    private function collect(array $req): array
    {
        $batch = RunBatch::with('user:id,name')->findOrFail($req['batch_id']);
        $meta = $batch->meta();
        $ids = $this->comparison->batchRunIds($batch);
        $cmp = $this->comparison->compare($ids, $req['from'], $req['to']);
        $region = Region::findOrFail($req['region_id']);
        $version = DatasetVersion::find($meta['dataset_version_id'] ?? 0);
        $lastMonth = $cmp['series'] ? end($cmp['series'])['month'] : null;
        $mapRuns = $lastMonth ? ClusteringRun::whereIn('id', $ids)->where('month', $lastMonth)->where('status', 'done')->get()->keyBy('method') : collect();

        return [
            'batch' => $batch, 'meta' => $meta, 'rows' => $cmp['rows'], 'series' => $cmp['series'], 'region' => $region, 'version' => $version,
            'map_month' => $lastMonth, 'map_runs' => $mapRuns, 'grid' => $this->grids->grid($region),
        ];
    }

    /** @return list<list<string|int|float|null>> */
    private function metricRows(array $d): array
    {
        $out = [['Phương pháp', 'Số tháng', 'Silhouette (cao tốt)', 'Davies-Bouldin (thấp tốt)', 'Tỷ lệ nhiễu', 'Số mảnh/cụm (1 liền khối)',
            'Độ lệch trong cụm (thấp tốt)', 'Tỷ lệ cụm lớn nhất', 'Số cụm TB', 'Thời gian TB (ms)']];
        foreach ($d['rows'] as $r) {
            $out[] = [self::METHOD_LABEL[$r['method']], $r['months'], $r['silhouette'], $r['davies_bouldin'], $r['noise_ratio'], $r['spatial_fragments'],
                $r['within_cluster_sd'], $r['largest_cluster_ratio'], $r['n_clusters'], $r['runtime_ms']];
        }

        return $out;
    }

    /** @return list<list<string|int|float|null>> */
    private function seriesRows(array $d): array
    {
        $out = [['Tháng', 'Phương pháp', 'Lần chạy', 'Silhouette', 'Davies-Bouldin', 'Tỷ lệ nhiễu', 'Số cụm', 'Số mảnh/cụm', 'Độ lệch trong cụm', 'Tỷ lệ cụm lớn nhất', 'ARI với tháng trước']];
        foreach ($d['series'] as $p) {
            foreach ($p['values'] as $m => $r) {
                $out[] = [$p['month'], self::METHOD_LABEL[$m], $r['id'], $r['silhouette'], $r['davies_bouldin'], $r['noise_ratio'], $r['n_clusters'], $r['spatial_fragments'],
                    $r['within_cluster_sd'], $r['largest_cluster_ratio'], $r['ari_prev_month']];
            }
        }

        return $out;
    }

    /** @return list<list<string|int|float|null>> */
    private function configRows(array $d): array
    {
        $p = $d['meta']['params'] ?? [];

        return [
            ['Mục', 'Giá trị'], ['Vùng', $d['region']->name], ['Phiên bản dữ liệu', $d['version']?->code],
            ['Lô', '#'.$d['batch']->id.' ('.($d['batch']->user?->name ?? '').')'], ['Thuật toán', implode(', ', array_map(fn ($m) => self::METHOD_LABEL[$m] ?? $m, $d['meta']['methods'] ?? []))],
            ['Khoảng tháng của lô', ($d['meta']['month_from'] ?? '').' - '.($d['meta']['month_to'] ?? '')], ['ε', $p['eps'] ?? null], ['MinPts', $p['min_pts'] ?? null],
            ['Trọng số nhiệt độ / độ mặn', ($p['w_t'] ?? '').' / '.($p['w_s'] ?? '')], ['Trọng số không gian (F4.4)', $p['w_x'] ?? null],
            ['Trọng số khoảng cách (F4.5)', $p['w_x_network'] ?? 0], ['Ngưỡng đồng nhất cụm Δ (F4.5)', $p['delta'] ?? 'không dùng'], ['Mạng lưới', $d['meta']['network_id'] ?? null], ['Phiên bản mã thuật toán', DbscanService::ALGO_VERSION],
        ];
    }

    /** @return list<list<string|int|float|null>> */
    private function labelRows(array $d): array
    {
        $methods = array_keys($d['map_runs']->all());
        $out = [['Ô', 'Hàng', 'Cột', 'Vĩ độ', 'Kinh độ', ...array_map(fn ($m) => 'Cụm '.self::METHOD_LABEL[$m].' ('.$d['map_month'].')', $methods)]];
        $labels = [];
        foreach ($d['map_runs'] as $m => $run) {
            $labels[$m] = ClusterSummary::labelsOnGrid($run, $d['grid']['cells'] ?? []);
        }
        foreach ($d['grid']['cells'] ?? [] as $i => [$id, $row, $col, $lat, $lon]) {
            $out[] = [$id, $row, $col, $lat, $lon, ...array_map(fn ($m) => $labels[$m][$i] < 0 ? 'nhiễu' : $labels[$m][$i] + 1, $methods)];
        }

        return $out;
    }

    private function csv(array $d, array $sections): string
    {
        $fh = fopen('php://temp', 'w+');
        fwrite($fh, "\xEF\xBB\xBF");
        $blocks = ['config' => ['Cấu hình', $this->configRows($d)], 'metrics' => ['Bảng chỉ số trung bình', $this->metricRows($d)],
            'charts' => ['Chỉ số theo tháng', $this->seriesRows($d)], 'map' => ['Nhãn cụm theo ô', $this->labelRows($d)]];
        foreach (self::SECTIONS as $s) {
            if (! in_array($s, $sections, true)) {
                continue;
            }
            fputcsv($fh, ["# {$blocks[$s][0]}"], escape: '');
            foreach ($blocks[$s][1] as $row) {
                fputcsv($fh, $row, escape: '');
            }
            fwrite($fh, "\n");
        }
        rewind($fh);

        return stream_get_contents($fh);
    }

    private function xlsx(array $d, array $sections): string
    {
        $file = tempnam(sys_get_temp_dir(), 'khdb-report-').'.xlsx';
        $writer = new XlsxWriter;
        $writer->openToFile($file);
        $sheets = ['config' => ['Cấu hình', $this->configRows($d)], 'metrics' => ['Chỉ số', $this->metricRows($d)],
            'charts' => ['Theo tháng', $this->seriesRows($d)], 'map' => ['Nhãn cụm', $this->labelRows($d)]];
        $first = true;
        foreach (self::SECTIONS as $s) {
            if (! in_array($s, $sections, true)) {
                continue;
            }
            $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName($sheets[$s][0]);
            foreach ($sheets[$s][1] as $row) {
                $writer->addRow(Row::fromValues($row));
            }
            $first = false;
        }
        $writer->close();
        $bytes = file_get_contents($file);
        @unlink($file);

        return $bytes;
    }

    private function pdf(array $d, array $req): string
    {
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES);
        $num = fn ($v, $dec = 3) => $v === null ? '-' : number_format((float) $v, $dec, ',', '.');
        $table = function (array $rows) use ($e) {
            $h = '<table><thead><tr>'.implode('', array_map(fn ($c) => '<th>'.$e($c).'</th>', $rows[0])).'</tr></thead><tbody>';
            foreach (array_slice($rows, 1) as $r) {
                $h .= '<tr>'.implode('', array_map(fn ($c) => '<td>'.$e($c ?? '-').'</td>', $r)).'</tr>';
            }

            return $h.'</tbody></table>';
        };
        $html = '<html><head><meta charset="utf-8"><style>
            body{font-family:"DejaVu Sans",sans-serif;font-size:10px;color:#1f2937} h1{font-size:18px;margin:0 0 4px} h2{font-size:13px;margin:16px 0 6px;color:#0e4f66}
            table{border-collapse:collapse;width:100%} th,td{border:1px solid #d1d5db;padding:3px 5px;text-align:left} th{background:#eef2f6}
            .muted{color:#6b7280} .maps td{border:none;vertical-align:top;text-align:center} .keep{page-break-inside:avoid}</style></head><body>';
        $html .= '<h1>'.$e($req['name']).'</h1><p class="muted">'.$e($d['region']->name).' · lô #'.$d['batch']->id.' · tháng '.$e($req['from']).' - '.$e($req['to'])
            .' · tạo lúc '.now()->format('d/m/Y H:i').' · dữ liệu Copernicus GLORYS12V1</p>';
        $sections = $req['sections'];
        if (in_array('config', $sections, true)) {
            $html .= '<h2>Cấu hình</h2>'.$table($this->configRows($d));
        }
        if (in_array('metrics', $sections, true)) {
            $rows = $this->metricRows($d);
            foreach ($rows as $i => &$r) {
                if ($i > 0) {
                    $r = [$r[0], $r[1], $num($r[2]), $num($r[3]), $num($r[4] === null ? null : $r[4] * 100, 1).' %', $num($r[5], 2),
                        $num($r[6], 2), $r[7] === null ? '-' : $num($r[7] * 100, 1).' %', $num($r[8], 1), $num($r[9], 0)];
                }
            }
            unset($r);
            $html .= '<h2>Bảng chỉ số trung bình</h2>'.$table($rows);
        }
        if (in_array('charts', $sections, true) && $d['series']) {
            $html .= '<div class="keep"><h2>Silhouette theo tháng</h2>'.$this->img($this->lineSvg($d['series'], 'silhouette')).'</div>';
            $html .= '<div class="keep"><h2>ARI với tháng trước (độ ổn định)</h2>'.$this->img($this->lineSvg($d['series'], 'ari_prev_month')).'</div>';
        }
        if (in_array('map', $sections, true) && $d['map_runs']->isNotEmpty() && $d['grid']) {
            $html .= '<div class="keep"><h2>Bản đồ cụm tháng '.$e($d['map_month']).' (xám = nhiễu)</h2><table class="maps"><tr>';
            foreach ($d['map_runs'] as $m => $run) {
                $html .= '<td>'.$this->img($this->mapSvg($d['grid'], ClusterSummary::labelsOnGrid($run, $d['grid']['cells'])), 220).'<br>'.$e(self::METHOD_LABEL[$m]).'<br><span class="muted">'.$run->n_clusters.' cụm · nhiễu '.$num(($run->noise_ratio ?? 0) * 100, 1).' %</span></td>';
            }
            $html .= '</tr></table></div>';
        }
        $html .= '</body></html>';
        $opt = new Options;
        $opt->set('isRemoteEnabled', false);
        $opt->set('defaultFont', 'DejaVu Sans');
        $pdf = new Dompdf($opt);
        $pdf->loadHtml($html, 'UTF-8');
        $pdf->setPaper('A4');
        $pdf->render();

        return $pdf->output();
    }

    private function img(string $svg, int $width = 520): string
    {
        return '<img style="width:'.$width.'px" src="data:image/svg+xml;base64,'.base64_encode($svg).'">';
    }

    /** Bản đồ cụm: mỗi ô một hình vuông theo (hàng, cột), hàng 0 ở phía nam (dưới). */
    public function mapSvg(array $grid, array $labels): string
    {
        $size = 6;
        $rows = $grid['grid']['rows'];
        $cols = $grid['grid']['cols'];
        $out = '<svg xmlns="http://www.w3.org/2000/svg" width="'.($cols * $size).'" height="'.($rows * $size).'"><rect width="100%" height="100%" fill="#1f2937"/>';
        foreach ($grid['cells'] as $i => [, $row, $col]) {
            $l = $labels[$i] ?? -1;
            $color = $l < 0 ? self::NOISE_COLOR : self::CLUSTER_COLORS[$l % count(self::CLUSTER_COLORS)];
            $out .= '<rect x="'.($col * $size).'" y="'.(($rows - 1 - $row) * $size).'" width="'.$size.'" height="'.$size.'" fill="'.$color.'"/>';
        }

        return $out.'</svg>';
    }

    /** Biểu đồ đường theo tháng, mỗi phương pháp một đường. */
    public function lineSvg(array $series, string $metric): string
    {
        $w = 760;
        $h = 240;
        $pl = 44;
        $pb = 28;
        $vals = [];
        foreach ($series as $p) {
            foreach ($p['values'] as $r) {
                if ($r[$metric] !== null) {
                    $vals[] = $r[$metric];
                }
            }
        }
        $min = $vals ? min(0.0, min($vals)) : 0.0;
        $max = $vals ? max($vals) : 1.0;
        $max = $max <= $min ? $min + 1 : $max;
        $n = max(1, count($series) - 1);
        $x = fn ($i) => $pl + ($w - $pl - 10) * $i / $n;
        $y = fn ($v) => 10 + ($h - $pb - 10) * (1 - ($v - $min) / ($max - $min));
        $out = '<svg xmlns="http://www.w3.org/2000/svg" width="'.$w.'" height="'.($h + 20).'" font-family="DejaVu Sans" font-size="10">';
        foreach ([0, 0.25, 0.5, 0.75, 1] as $t) {
            $v = $min + ($max - $min) * $t;
            $out .= '<line x1="'.$pl.'" x2="'.($w - 10).'" y1="'.$y($v).'" y2="'.$y($v).'" stroke="#e5e7eb"/><text x="4" y="'.($y($v) + 3).'" fill="#6b7280">'.number_format($v, 2, ',', '').'</text>';
        }
        foreach ($series as $i => $p) {
            if ($i % 12 === 0) {
                $out .= '<text x="'.$x($i).'" y="'.($h - 8).'" fill="#6b7280">'.$p['month'].'</text>';
            }
        }
        $legend = 0;
        foreach (array_keys(self::METHOD_COLOR) as $m) {
            $pts = [];
            foreach ($series as $i => $p) {
                $v = $p['values'][$m][$metric] ?? null;
                if ($v !== null) {
                    $pts[] = round($x($i), 1).','.round($y($v), 1);
                }
            }
            if (! $pts) {
                continue;
            }
            $c = self::METHOD_COLOR[$m];
            $out .= '<polyline fill="none" stroke="'.$c.'" stroke-width="1.6" points="'.implode(' ', $pts).'"/>';
            $out .= '<rect x="'.($pl + $legend * 190).'" y="'.($h + 6).'" width="10" height="10" fill="'.$c.'"/><text x="'.($pl + 14 + $legend * 190).'" y="'.($h + 15).'">'.self::METHOD_LABEL[$m].'</text>';
            $legend++;
        }

        return $out.'</svg>';
    }
}
