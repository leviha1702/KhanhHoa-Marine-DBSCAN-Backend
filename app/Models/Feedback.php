<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Phản hồi (ERD feedbacks, F1.8, F1.9). image_path là thư mục ảnh trên MinIO feedback/{id} (tối đa 3 ảnh).
 * Thông tin ERD không có cột (trang, email, trình duyệt, ghi chú xử lý, cờ "Đưa vào roadmap") ở Redis feedback:{id}:meta (G13).
 */
class Feedback extends Model
{
    public const TYPES = ['bug', 'idea', 'question'];

    public const STATUSES = ['new', 'in_progress', 'done', 'rejected'];

    protected $table = 'feedbacks';

    protected $fillable = ['user_id', 'handled_by', 'type', 'content', 'image_path', 'status'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by')->withTrashed();
    }

    /** @return array{page?: string, email?: string|null, user_agent?: string|null, note?: string|null, in_roadmap?: bool, handled_at?: string|null} */
    public function meta(): array
    {
        return Cache::get("feedback:{$this->id}:meta", []);
    }

    public function putMeta(array $fields): void
    {
        Cache::forever("feedback:{$this->id}:meta", [...$this->meta(), ...$fields]);
    }

    /** @return list<string> đường dẫn ảnh trên MinIO, theo thứ tự gửi */
    public function images(): array
    {
        if (! $this->image_path) {
            return [];
        }
        $files = Storage::disk('s3')->files($this->image_path);
        sort($files);

        return array_values($files);
    }
}
