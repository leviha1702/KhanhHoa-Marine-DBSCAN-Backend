<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// D3 Kết quả phân cụm (ERD mục 11.3): run_batches, clustering_runs, cluster_labels. F4.3-F4.7, F5.1.
// run_batches tạo cùng lúc vì clustering_runs.batch_id là khóa ngoại; chạy hàng loạt (F4.6) dùng ở Đ6.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('run_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users', 'id', 'fk_run_batches_users');
            $table->unsignedInteger('total_runs')->default(0);
            $table->unsignedInteger('done_runs')->default(0);
            $table->enum('status', ['queued', 'running', 'done', 'cancelled', 'failed'])->default('queued');
            $table->timestamps();
        });

        Schema::create('clustering_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users', 'id', 'fk_clustering_runs_users');
            $table->foreignId('batch_id')->nullable()->constrained('run_batches', 'id', 'fk_clustering_runs_run_batches')->nullOnDelete();
            // Không CASCADE (ERD): xóa phiên bản phải liệt kê lần chạy phụ thuộc và được xác nhận (F2.6, DatasetVersionController::destroy).
            $table->foreignId('dataset_version_id')->constrained('dataset_versions', 'id', 'fk_clustering_runs_dataset_versions');
            $table->foreignId('network_id')->nullable()->constrained('grid_networks', 'id', 'fk_clustering_runs_grid_networks')->nullOnDelete();
            $table->enum('method', ['baseline', 'spatial', 'network', 'network_adaptive']);
            $table->char('month', 7);
            $table->double('eps');
            $table->unsignedInteger('min_pts');
            $table->double('w_t');
            $table->double('w_s');
            $table->double('w_x');
            $table->enum('status', ['queued', 'running', 'done', 'failed'])->default('queued');
            $table->unsignedInteger('n_clusters')->nullable();
            $table->double('noise_ratio')->nullable();
            $table->double('silhouette')->nullable();
            $table->double('davies_bouldin')->nullable();
            $table->double('spatial_fragments')->nullable();
            $table->double('ari_prev_month')->nullable();
            $table->unsignedInteger('runtime_ms')->nullable();
            $table->boolean('is_published')->default(false);
            $table->timestamps();
            $table->index(['month', 'method', 'is_published'], 'idx_clustering_runs_month_method_is_published');
            $table->index(['dataset_version_id', 'method', 'month'], 'idx_clustering_runs_dataset_version_id_method_month');
        });

        Schema::create('cluster_labels', function (Blueprint $table) {
            $table->foreignId('run_id')->constrained('clustering_runs', 'id', 'fk_cluster_labels_clustering_runs')->cascadeOnDelete();
            $table->foreignId('cell_id')->constrained('cells', 'id', 'fk_cluster_labels_cells')->cascadeOnDelete();
            $table->integer('label');
            $table->primary(['run_id', 'cell_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cluster_labels');
        Schema::dropIfExists('clustering_runs');
        Schema::dropIfExists('run_batches');
    }
};
