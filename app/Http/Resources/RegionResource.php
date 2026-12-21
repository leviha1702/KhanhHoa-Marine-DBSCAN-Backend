<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\Region */
class RegionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'lat_min' => $this->lat_min,
            'lat_max' => $this->lat_max,
            'lon_min' => $this->lon_min,
            'lon_max' => $this->lon_max,
            'created_at' => $this->created_at?->toIso8601String(),
            'has_data' => (bool) ($this->active_version_exists ?? $this->activeVersion()->exists()),
            'versions_count' => $this->dataset_versions_count ?? $this->datasetVersions()->count(),
            'has_published' => (bool) ($this->published_runs_exists ?? $this->publishedRuns()->exists()),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
        ];
    }
}
