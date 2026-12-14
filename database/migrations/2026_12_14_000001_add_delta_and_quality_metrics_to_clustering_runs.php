<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Nới quy tắc "không thêm cột" (chốt 2026-12-14, G12): F4.5 có ngưỡng đồng nhất cụm Δ (NULL = không dùng, giữ đúng lần chạy cũ);
// F5.1 thêm 2 chỉ số để so sánh công bằng: độ lệch chuẩn trong cụm (z, thấp hơn tốt hơn) và tỷ lệ ô của cụm lớn nhất.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clustering_runs', function (Blueprint $table) {
            $table->double('delta')->nullable()->after('w_x');
            $table->double('within_cluster_sd')->nullable()->after('spatial_fragments');
            $table->double('largest_cluster_ratio')->nullable()->after('within_cluster_sd');
        });
    }

    public function down(): void
    {
        Schema::table('clustering_runs', function (Blueprint $table) {
            $table->dropColumn(['delta', 'within_cluster_sd', 'largest_cluster_ratio']);
        });
    }
};
