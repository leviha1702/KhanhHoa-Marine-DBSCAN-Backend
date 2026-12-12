<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Mẫu cấu hình của nhà nghiên cứu (ERD config_templates, F4.9): tên, thuật toán, params {eps, min_pts, w_t, w_s, w_x, network_id}.
 * Số lần dùng không có cột (G10) → bộ đếm Redis template:{id}:uses, tăng khi POST /runs gửi kèm template_id.
 */
class ConfigTemplate extends Model
{
    protected $fillable = ['user_id', 'name', 'method', 'params'];

    protected function casts(): array
    {
        return ['params' => 'array'];
    }

    public static function usesKey(int $id): string
    {
        return "template:{$id}:uses";
    }

    public function useCount(): int
    {
        return (int) Cache::get(self::usesKey($this->id), 0);
    }
}
