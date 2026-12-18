<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

/**
 * Lô chạy hàng loạt (ERD run_batches, F4.6): total_runs, done_runs, status.
 * Thông tin không có cột (G9): thuật toán, khoảng tháng, tham số, lần chạy dùng lại, mã Bus batch → Redis batch:{id}:meta.
 * Tiến độ khi đang chạy: bộ đếm Redis batch:{id}:done / batch:{id}:failed (10.2 #5), trang tiến độ không đọc MySQL cho số đếm.
 */
class RunBatch extends Model
{
    protected $fillable = ['user_id', 'total_runs', 'done_runs', 'status'];

    protected function casts(): array
    {
        return ['total_runs' => 'integer', 'done_runs' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed(); // vẫn hiện người thực hiện khi tài khoản đã xóa mềm
    }

    public function runs(): HasMany
    {
        return $this->hasMany(ClusteringRun::class, 'batch_id');
    }

    public static function metaKey(int $id): string
    {
        return "batch:{$id}:meta";
    }

    public static function counterKey(int $id, string $name): string
    {
        return "batch:{$id}:{$name}";
    }

    /** @return array<string, mixed> */
    public function meta(): array
    {
        return Cache::get(self::metaKey($this->id), []);
    }

    public function isActive(): bool
    {
        return in_array($this->status, ['queued', 'running'], true);
    }

    /** @return array{done: int, failed: int, reused: int} done gồm cả lần chạy dùng lại */
    public function progress(): array
    {
        $reused = count($this->meta()['reused_run_ids'] ?? []);
        $failed = (int) Cache::get(self::counterKey($this->id, 'failed'), 0);
        $done = $this->isActive()
            ? min($this->total_runs, $reused + (int) Cache::get(self::counterKey($this->id, 'done'), 0))
            : $this->done_runs;

        return ['done' => $done, 'failed' => $failed, 'reused' => $reused];
    }
}
