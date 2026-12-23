<?php

namespace Tests\Concerns;

use App\Models\ClusteringRun;
use App\Models\DatasetVersion;
use App\Models\User;

/**
 * BUG-R2-26 (N-05): API công khai chỉ trả dữ liệu gốc của vùng đã có bản công bố.
 * Test kiểm đường công khai (cache, Redis tắt, giới hạn tần suất, hiệu năng) gọi hàm này trước để vùng thử ở trạng thái đã công bố.
 */
trait PublishesRegion
{
    protected function publishRegion(int $regionId, string $month = '2023-07'): ClusteringRun
    {
        $versionId = DatasetVersion::where('region_id', $regionId)->orderByDesc('id')->value('id');

        return ClusteringRun::create([
            'user_id' => User::query()->value('id') ?? $this->makeUser()->id,
            'dataset_version_id' => $versionId, 'method' => 'baseline', 'month' => $month,
            'eps' => 0.8, 'min_pts' => 2, 'w_t' => 1, 'w_s' => 1, 'w_x' => 0, 'status' => 'done', 'is_published' => true,
        ]);
    }
}
