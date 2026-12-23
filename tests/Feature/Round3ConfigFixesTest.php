<?php

namespace Tests\Feature;

use Symfony\Component\Process\Process;
use Tests\TestCase;

/** Lỗi cấu hình vòng 3 (BUG-R3-18, BUG-R3-19). */
class Round3ConfigFixesTest extends TestCase
{
    public function test_r3_18_swagger_routes_not_registered_in_production(): void
    {
        $list = fn (string $env) => (new Process(['php', 'artisan', 'route:list', '--json'], base_path(), ['APP_ENV' => $env, 'APP_DEBUG' => 'false']))->mustRun()->getOutput();

        $uris = array_column(json_decode($list('production'), true), 'uri');
        $this->assertNotContains('api/documentation', $uris);
        $this->assertNotContains('docs', $uris);
        $this->assertContains('api/v1/health', $uris);

        $this->assertContains('api/documentation', array_column(json_decode($list('local'), true), 'uri'));
    }

    public function test_r3_19_cors_only_allows_own_origin(): void
    {
        $preflight = fn (string $origin) => $this->call('OPTIONS', '/api/v1/health', [], [], [], [
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);

        $this->assertNull($this->getJson('/api/v1/health', ['Origin' => 'https://evil.example'])->headers->get('Access-Control-Allow-Origin'));
        $this->assertNull($preflight('https://evil.example')->headers->get('Access-Control-Allow-Origin'));

        $own = rtrim((string) (env('FRONTEND_URL') ?: config('app.url')), '/');
        $this->assertNotSame('', $own);
        $this->assertSame($own, $preflight($own)->headers->get('Access-Control-Allow-Origin'));

        // Prod: FRONTEND_URL = APP_URL nên chỉ còn 1 origin; Laravel gửi cố định origin đó, trình duyệt của origin lạ vẫn chặn.
        config(['cors.allowed_origins' => ['http://localhost:8090']]);
        foreach ([$preflight('https://evil.example'), $this->getJson('/api/v1/health', ['Origin' => 'https://evil.example'])] as $res) {
            $this->assertNotContains($res->headers->get('Access-Control-Allow-Origin'), ['*', 'https://evil.example']);
        }
    }
}
