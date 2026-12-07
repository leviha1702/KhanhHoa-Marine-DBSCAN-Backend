<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// D1 Dữ liệu ô lưới (ERD mục 11.3): regions, dataset_versions, cells, observations. F2.1, F2.3-F2.6.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('regions', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->decimal('lat_min', 9, 6);
            $table->decimal('lat_max', 9, 6);
            $table->decimal('lon_min', 9, 6);
            $table->decimal('lon_max', 9, 6);
            $table->timestamps();
        });

        Schema::create('dataset_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('region_id')->constrained('regions', 'id', 'fk_dataset_versions_regions');
            $table->string('code', 20);
            $table->char('period_from', 7);
            $table->char('period_to', 7);
            $table->string('file_path', 255);
            $table->boolean('is_active')->default(false);
            $table->timestamps();
        });

        Schema::create('cells', function (Blueprint $table) {
            $table->id();
            $table->foreignId('region_id')->constrained('regions', 'id', 'fk_cells_regions');
            $table->smallInteger('row');
            $table->smallInteger('col');
            $table->decimal('latitude', 9, 6);
            $table->decimal('longitude', 9, 6);
            $table->timestamps();
            $table->unique(['region_id', 'row', 'col'], 'uniq_cells_region_id_row_col');
        });

        Schema::create('observations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cell_id')->constrained('cells', 'id', 'fk_observations_cells')->cascadeOnDelete();
            $table->foreignId('dataset_version_id')->constrained('dataset_versions', 'id', 'fk_observations_dataset_versions')->cascadeOnDelete();
            $table->char('time', 7);
            $table->float('thetao');
            $table->float('so');
            $table->float('uo')->nullable();
            $table->float('vo')->nullable();
            $table->unique(['dataset_version_id', 'cell_id', 'time'], 'uniq_observations_dataset_version_id_cell_id_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('observations');
        Schema::dropIfExists('cells');
        Schema::dropIfExists('dataset_versions');
        Schema::dropIfExists('regions');
    }
};
