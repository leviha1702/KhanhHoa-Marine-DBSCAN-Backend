<?php

namespace Tests\a1;

use Illuminate\Contracts\Cache\Store;
use Throwable;

/** Kho cache giả: mọi thao tác ném lỗi do test chọn (RedisException như phpredis khi Redis sập, hoặc lỗi khác). */
final class A1BrokenStore implements Store
{
    public int $calls = 0;

    /** @param \Closure(): Throwable $make */
    public function __construct(private \Closure $make) {}

    private function fail(): never
    {
        $this->calls++;

        throw ($this->make)();
    }

    public function get($key)
    {
        $this->fail();
    }

    public function many(array $keys)
    {
        $this->fail();
    }

    public function put($key, $value, $seconds)
    {
        $this->fail();
    }

    public function putMany(array $values, $seconds)
    {
        $this->fail();
    }

    public function increment($key, $value = 1)
    {
        $this->fail();
    }

    public function decrement($key, $value = 1)
    {
        $this->fail();
    }

    public function forever($key, $value)
    {
        $this->fail();
    }

    public function touch($key, $seconds)
    {
        $this->fail();
    }

    public function forget($key)
    {
        $this->fail();
    }

    public function flush()
    {
        $this->fail();
    }

    public function getPrefix()
    {
        return '';
    }
}
