<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// N11 xóa mềm vùng (chốt 2026-12-21): ẩn vùng khỏi danh sách, bản đồ công khai, lần chạy; dữ liệu giữ nguyên, khôi phục được.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('regions', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('regions', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
