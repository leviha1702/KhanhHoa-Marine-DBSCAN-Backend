<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ô lưới biển của vùng (ERD cells): chỉ số hàng/cột trên lưới 1/12° và tọa độ tâm. */
class Cell extends Model
{
    protected $fillable = ['region_id', 'row', 'col', 'latitude', 'longitude'];

    protected function casts(): array
    {
        return ['row' => 'integer', 'col' => 'integer', 'latitude' => 'float', 'longitude' => 'float'];
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }
}
