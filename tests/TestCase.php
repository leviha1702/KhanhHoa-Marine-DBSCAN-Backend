<?php

namespace Tests;

use App\Models\Region;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Sanctum\Sanctum;

abstract class TestCase extends BaseTestCase
{
    /** Chốt chặn chạy TRƯỚC RefreshDatabase: chỉ cho phép CSDL khdb_test, không bao giờ xóa CSDL dev. */
    protected function setUpTraits()
    {
        $db = config('database.connections.'.config('database.default').'.database');
        if (! app()->environment('testing') || $db !== 'khdb_test') {
            fwrite(STDERR, "Dừng test: môi trường '".app()->environment()."', CSDL '{$db}' (chỉ chạy trên khdb_test).\n");
            exit(1);
        }

        return parent::setUpTraits();
    }

    /** Header để Sanctum coi yêu cầu là từ giao diện SPA (cookie phiên). */
    protected const SPA = ['Origin' => 'http://localhost:8888', 'Referer' => 'http://localhost:8888/', 'Accept' => 'application/json'];

    protected function makeUser(string $role = 'researcher', array $attrs = []): User
    {
        static $n = 0;
        $n++;

        return User::create(array_merge([
            'name' => "Người dùng {$n}", 'email' => "u{$n}-".uniqid()."@khdb.test",
            'password' => 'Secret@123', 'role' => $role, 'is_active' => true,
        ], $attrs));
    }

    protected function actingAsRole(string $role): User
    {
        $u = $this->makeUser($role);
        Sanctum::actingAs($u);

        return $u;
    }

    protected function khanhHoa(): Region
    {
        return Region::create(['name' => 'Khánh Hòa', 'lat_min' => 10.5, 'lat_max' => 13.5, 'lon_min' => 108.8333, 'lon_max' => 111.5]);
    }

    /** CSV nhỏ: lưới 3×3 có 1 ô đất liền ở giữa (1,1), 2 tháng. */
    protected function smallCsv(array $extraLines = []): string
    {
        $lines = ['time,row,col,latitude,longitude,thetao,so,uo,vo'];
        foreach (['2023-06', '2023-07'] as $mi => $m) {
            for ($r = 0; $r < 3; $r++) {
                for ($c = 0; $c < 3; $c++) {
                    $lat = 10.5 + $r / 12;
                    $lon = 108.8333 + $c / 12;
                    if ($r === 1 && $c === 1) {
                        $lines[] = sprintf('%s,%d,%d,%.4f,%.4f,,,,', $m, $r, $c, $lat, $lon);

                        continue;
                    }
                    $lines[] = sprintf('%s,%d,%d,%.4f,%.4f,%.2f,%.2f,0.1,-0.1', $m, $r, $c, $lat, $lon, 28 + $r + $mi, 33 + $c / 10);
                }
            }
        }

        return implode("\n", array_merge($lines, $extraLines))."\n";
    }
}
