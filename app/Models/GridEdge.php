<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Cạnh giữa hai ô kề nhau (ERD grid_edges); distance = khoảng cách tâm ô (km). */
class GridEdge extends Model
{
    public $timestamps = false;

    protected $fillable = ['network_id', 'from_cell_id', 'to_cell_id', 'distance'];

    protected function casts(): array
    {
        return ['distance' => 'float'];
    }
}
