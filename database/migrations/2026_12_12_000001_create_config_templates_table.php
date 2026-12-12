<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// D6 (ERD mục 11.3): config_templates - F4.9 mẫu cấu hình. Tên mẫu không trùng trong cùng tài khoản
// (chỉ mục UNIQUE, collation utf8mb4_unicode_ci nên không phân biệt hoa thường).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('config_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users', 'id', 'fk_config_templates_users')->cascadeOnDelete();
            $table->string('name', 100);
            $table->enum('method', ['baseline', 'spatial', 'network', 'network_adaptive']);
            $table->json('params');
            $table->timestamps();
            $table->unique(['user_id', 'name'], 'uniq_config_templates_user_id_name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('config_templates');
    }
};
