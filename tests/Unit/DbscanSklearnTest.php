<?php

namespace Tests\Unit;

use App\Services\Dbscan\DbscanService;
use App\Services\Dbscan\EuclideanNeighbors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Mục 10.4: DBSCAN nền (F4.3) và DBSCAN có không gian (F4.4) tự cài phải cho nhãn giống hệt
 * sklearn.cluster.DBSCAN trên cùng dữ liệu, tham số. Fixture sinh bằng python/make_sklearn_fixtures.py
 * từ dữ liệu Khánh Hòa thật (1.076 ô).
 */
class DbscanSklearnTest extends TestCase
{
    public static function fixtures(): array
    {
        $out = [];
        foreach (glob(__DIR__.'/../fixtures/sklearn/*.json') as $file) {
            $out[basename($file, '.json')] = [$file];
        }

        return $out;
    }

    #[DataProvider('fixtures')]
    public function test_labels_match_sklearn(string $file): void
    {
        $f = json_decode(file_get_contents($file), true);
        $col = fn (int $k) => array_column($f['cells'], $k);
        $x = DbscanService::features($f['method'], $col(4), $col(5), $col(2), $col(3), $f['w_t'], $f['w_s'], $f['w_x']);

        $labels = (new DbscanService)->cluster(new EuclideanNeighbors($x, $f['eps']), $f['min_pts']);

        $this->assertCount(count($f['labels']), $labels);
        $diff = array_keys(array_diff_assoc($labels, $f['labels']));
        $this->assertSame([], $diff, sprintf('%d/%d ô lệch nhãn so với sklearn %s, ví dụ ô %s', count($diff), count($labels), $f['sklearn'], implode(',', array_slice($diff, 0, 5))));
    }

    public function test_fixtures_exist(): void
    {
        $this->assertGreaterThanOrEqual(4, count(self::fixtures()), 'Chạy python/make_sklearn_fixtures.py để sinh fixture.');
    }
}
