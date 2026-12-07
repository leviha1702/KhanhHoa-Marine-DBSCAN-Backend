<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// D4 Người dùng (ERD mục 11.3): users, audit_logs. F1.1-F1.6.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('email', 191);
            $table->string('password', 255);
            $table->enum('role', ['viewer', 'researcher', 'admin'])->default('researcher');
            $table->boolean('is_active')->default(true);
            $table->timestamp('locked_until')->nullable();
            $table->timestamps();
            $table->unique('email', 'uniq_users_email');
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users', 'id', 'fk_audit_logs_users');
            $table->string('action', 50);
            $table->string('target_type', 50)->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['action', 'created_at'], 'idx_audit_logs_action_created_at');
        });

        // Bảng hệ thống của Laravel: job lỗi và lô job (hàng đợi chạy trên Redis).
        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });

        Schema::create('job_batches', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->longText('failed_job_ids');
            $table->mediumText('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_batches');
        Schema::dropIfExists('failed_jobs');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('users');
    }
};
