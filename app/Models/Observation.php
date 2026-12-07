<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Số đo một tháng của một ô (ERD observations): thetao (°C), so (PSU), uo, vo (m/s). */
class Observation extends Model
{
    public $timestamps = false;

    protected $fillable = ['cell_id', 'dataset_version_id', 'time', 'thetao', 'so', 'uo', 'vo'];

    protected function casts(): array
    {
        return ['thetao' => 'float', 'so' => 'float', 'uo' => 'float', 'vo' => 'float'];
    }
}
