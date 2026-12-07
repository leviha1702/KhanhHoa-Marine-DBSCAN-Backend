<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\DatasetVersion */
class DatasetVersionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $status = $this->status();

        return [
            'id' => $this->id,
            'region_id' => $this->region_id,
            'code' => $this->code,
            'period_from' => $this->period_from,
            'period_to' => $this->period_to,
            'file_path' => $this->file_path,
            'is_active' => $this->is_active,
            'status' => $status,
            'row_count' => $status === 'importing' ? 0 : $this->rowCount(),
            'import' => $this->importReport() ?: null,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
