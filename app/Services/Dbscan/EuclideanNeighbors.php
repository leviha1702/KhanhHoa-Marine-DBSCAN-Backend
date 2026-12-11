<?php

namespace App\Services\Dbscan;

/**
 * Lân cận Euclidean vét cạn trên vector đặc trưng (F4.3 DBSCAN nền, F4.4 DBSCAN có không gian):
 * q ∈ N(p) khi ||x_p - x_q|| ≤ ε. Giống sklearn DBSCAN(algorithm='brute').
 */
class EuclideanNeighbors implements NeighborStrategy
{
    /** @param list<list<float>> $x */
    public function __construct(private array $x, private float $eps) {}

    public function count(): int
    {
        return count($this->x);
    }

    public function neighbors(int $i): array
    {
        $p = $this->x[$i];
        $dim = count($p);
        $out = [];
        foreach ($this->x as $j => $q) {
            $sum = 0.0;
            for ($k = 0; $k < $dim; $k++) {
                $d = $p[$k] - $q[$k];
                $sum += $d * $d;
            }
            if (sqrt($sum) <= $this->eps) {
                $out[] = $j;
            }
        }

        return $out;
    }
}
