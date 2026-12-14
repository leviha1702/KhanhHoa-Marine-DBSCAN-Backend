<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// D5 (ERD mục 11.3): feedbacks - F1.8 gửi phản hồi, F1.9 quản lý. Đúng cột ERD; trang, email, trình duyệt, ghi chú, cờ roadmap ở Redis (G13).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feedbacks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users', 'id', 'fk_feedbacks_users')->nullOnDelete();
            $table->foreignId('handled_by')->nullable()->constrained('users', 'id', 'fk_feedbacks_users_handled_by')->nullOnDelete();
            $table->enum('type', ['bug', 'idea', 'question']);
            $table->text('content');
            $table->string('image_path', 255)->nullable();
            $table->enum('status', ['new', 'in_progress', 'done', 'rejected'])->default('new');
            $table->timestamps();
            $table->index(['status', 'created_at'], 'idx_feedbacks_status_created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feedbacks');
    }
};
