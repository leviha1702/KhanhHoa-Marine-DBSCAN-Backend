<?php

namespace App\Services\Dbscan;

/** Cách tìm vùng lân cận N(p) (regionQuery) của một biến thể DBSCAN. */
interface NeighborStrategy
{
    /** Số điểm (ô). */
    public function count(): int;

    /**
     * Chỉ số các điểm trong vùng lân cận của $i, gồm cả chính $i, tăng dần.
     *
     * @return list<int>
     */
    public function neighbors(int $i): array;
}
