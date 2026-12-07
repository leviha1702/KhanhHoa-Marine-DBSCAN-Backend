<?php

namespace App\Services\Import;

/** Gom số liệu khi đọc CSV: tổng dòng, dòng hợp lệ, bỏ qua theo lý do, cảnh báo, tháng, ô. */
class CsvReport
{
    public int $total = 0;

    public int $valid = 0;

    /** @var array<string, int> */
    public array $skipped = ['format' => 0, 'nan' => 0, 'outside' => 0, 'duplicate' => 0];

    /** @var list<array{line: int, reason: string}> */
    public array $errors = [];

    /** @var array<string, int> */
    public array $warnings = ['thetao' => 0, 'so' => 0, 'uo' => 0, 'vo' => 0];

    /** @var array<string, true> */
    public array $months = [];

    /** @var array<string, true> */
    public array $cells = [];

    /** @param array{ok: bool, reason?: string, row?: array<string, mixed>, warn?: list<string>} $r */
    public function add(int $line, array $r): void
    {
        $this->total++;
        if (! $r['ok']) {
            $this->skipped[$r['reason']]++;
            if (count($this->errors) < 50) {
                $this->errors[] = ['line' => $line, 'reason' => CsvRowValidator::REASONS[$r['reason']]];
            }

            return;
        }
        $this->valid++;
        foreach ($r['warn'] as $k) {
            $this->warnings[$k]++;
        }
        $this->months[$r['row']['time']] = true;
        $this->cells[$r['row']['row'].':'.$r['row']['col']] = true;
    }

    public function skippedTotal(): int
    {
        return array_sum($this->skipped);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $months = array_keys($this->months);
        sort($months);
        $warnings = [];
        foreach ($this->warnings as $k => $n) {
            if ($n > 0) {
                $warnings[] = "{$n} giá trị {$k} ngoài khoảng hợp lý [".implode('; ', CsvRowValidator::RANGES[$k]).']';
            }
        }
        if ($this->valid > 0 && count($this->cells) < 50) {
            $warnings[] = 'Số ô hợp lệ quá ít ('.count($this->cells).' ô): nên mở rộng vùng.';
        }

        return [
            'total_rows' => $this->total,
            'valid_rows' => $this->valid,
            'skipped_rows' => $this->skippedTotal(),
            'skipped_by_reason' => array_filter($this->skipped),
            'errors' => $this->errors,
            'warnings' => $warnings,
            'months' => count($months),
            'period_from' => $months[0] ?? null,
            'period_to' => $months ? $months[count($months) - 1] : null,
            'cells' => count($this->cells),
        ];
    }
}
