<?php

namespace Tests\a2;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\TestCase;

/** Base cho test của agent A2: dùng lại helper của Tests\TestCase, chốt chặn riêng chỉ cho CSDL khdb_test_a2. */
abstract class A2TestCase extends TestCase
{
    protected function setUpTraits()
    {
        $db = config('database.connections.'.config('database.default').'.database');
        if (! app()->environment('testing') || $db !== 'khdb_test_a2') {
            fwrite(STDERR, "Dừng test A2: môi trường '".app()->environment()."', CSDL '{$db}' (chỉ chạy trên khdb_test_a2).\n");
            exit(1);
        }

        return BaseTestCase::setUpTraits();
    }
}
