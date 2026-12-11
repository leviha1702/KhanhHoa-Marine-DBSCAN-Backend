<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// D5 (ERD mục 11.3): notifications - F1.10 thông báo trong ứng dụng (chuông). Không dùng bảng notifications của Laravel Notifiable.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users', 'id', 'fk_notifications_users')->cascadeOnDelete();
            $table->string('type', 50);
            $table->string('title', 255);
            $table->string('link', 255)->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'read_at'], 'idx_notifications_user_id_read_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
