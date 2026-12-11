<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Thông báo trong ứng dụng (ERD notifications, F1.10). type: batch_done, run_failed, feedback_new, feedback_handled. */
class Notification extends Model
{
    public const TYPES = ['batch_done', 'run_failed', 'feedback_new', 'feedback_handled'];

    protected $fillable = ['user_id', 'type', 'title', 'link', 'read_at'];

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }

    public static function send(int $userId, string $type, string $title, ?string $link = null): self
    {
        return self::create(['user_id' => $userId, 'type' => $type, 'title' => mb_substr($title, 0, 255), 'link' => $link]);
    }
}
