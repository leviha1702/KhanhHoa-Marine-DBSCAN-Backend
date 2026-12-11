<?php

namespace Tests\Unit;

use App\Services\Metrics\AriCalculator;
use PHPUnit\Framework\TestCase;

/** F5.4: ARI tính bằng PHP khớp sklearn.metrics.adjusted_rand_score (giá trị tham chiếu sinh bằng sklearn 1.7.2). */
class AriCalculatorTest extends TestCase
{
    public function test_matches_sklearn_reference_values(): void
    {
        $cases = json_decode(file_get_contents(__DIR__.'/../fixtures/ari/sklearn-adjusted-rand-score.json'), true);
        foreach ($cases as $i => [$a, $b, $expected]) {
            $this->assertEqualsWithDelta($expected, AriCalculator::ari($a, $b), 1e-9, "ca {$i}");
        }
    }

    public function test_relabelled_partition_is_identical(): void
    {
        $this->assertSame(1.0, AriCalculator::ari([0, 0, 1, 1, -1], [5, 5, 3, 3, 9]));
    }

    public function test_over_common_cells_ignores_cells_missing_in_one_month(): void
    {
        $a = [10 => 0, 11 => 0, 12 => 1, 13 => 1, 99 => 1];
        $b = [10 => 2, 11 => 2, 12 => 0, 13 => 0, 50 => 0];

        $this->assertSame(1.0, AriCalculator::overCommonCells($a, $b));
        $this->assertNull(AriCalculator::overCommonCells([1 => 0], [1 => 0]));
    }
}
