<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Nhãn cụm của một ô trong một lần chạy (ERD cluster_labels, PK (run_id, cell_id)); -1 = nhiễu. */
class ClusterLabel extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = null;

    protected $fillable = ['run_id', 'cell_id', 'label'];

    protected function casts(): array
    {
        return ['label' => 'integer'];
    }
}
