<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

/**
 * Mạng lưới ô lưới (ERD grid_networks, F3). Cạnh lưu là cạnh kề 1 bước (4 hoặc 8 hướng);
 * h là bán kính số bước F4.5 dùng khi tìm láng giềng. Trạng thái dựng lưu ở Redis (không có cột).
 */
class GridNetwork extends Model
{
    protected $fillable = ['region_id', 'h', 'connectivity', 'node_count', 'edge_count'];

    protected function casts(): array
    {
        return ['h' => 'integer', 'connectivity' => 'integer', 'node_count' => 'integer', 'edge_count' => 'integer'];
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function edges(): HasMany
    {
        return $this->hasMany(GridEdge::class, 'network_id');
    }

    public static function statusKey(int $id): string
    {
        return "network:{$id}:build";
    }

    /** @return array<string, mixed> */
    public function buildReport(): array
    {
        return Cache::get(self::statusKey($this->id), []);
    }

    public function status(): string
    {
        return $this->buildReport()['status'] ?? ($this->node_count > 0 ? 'ready' : 'failed');
    }
}
