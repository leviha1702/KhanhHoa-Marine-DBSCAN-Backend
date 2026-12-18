<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// F1.4 xóa mềm tài khoản (chốt 2026-12-19): ẩn khỏi danh sách, không đăng nhập được, khôi phục được.
// Không xóa cứng để lần chạy, lô, bản công bố, nhật ký, phản hồi vẫn giữ người thực hiện (tái lập, truy vết).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->softDeletes()->after('locked_until');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
