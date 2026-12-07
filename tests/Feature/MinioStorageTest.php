<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/** Tích hợp MinIO thật (disk s3): ghi luồng, đọc luồng, xóa. Bỏ qua nếu không có cấu hình AWS_ENDPOINT. */
#[Group('integration')]
class MinioStorageTest extends TestCase
{
    public function test_stream_write_read_delete_on_real_minio(): void
    {
        if (! config('filesystems.disks.s3.endpoint')) {
            $this->markTestSkipped('Chưa cấu hình MinIO.');
        }
        $disk = Storage::disk('s3');
        $path = 'tmp/test-'.Str::uuid().'.csv';
        $src = fopen('php://temp', 'w+');
        fwrite($src, str_repeat("2023-07,1,1,10.5,108.8,28,33,0,0\n", 20000));
        rewind($src);
        $this->assertTrue($disk->writeStream($path, $src));
        $this->assertTrue($disk->exists($path));
        $in = $disk->readStream($path);
        $lines = 0;
        while (fgets($in) !== false) {
            $lines++;
        }
        $this->assertSame(20000, $lines);
        $disk->delete($path);
        $this->assertFalse($disk->exists($path));
    }
}
