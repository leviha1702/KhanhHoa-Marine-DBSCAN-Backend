<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// D2 Mạng lưới (ERD mục 11.3): grid_networks, grid_edges. F3.1-F3.4.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grid_networks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('region_id')->constrained('regions', 'id', 'fk_grid_networks_regions');
            $table->unsignedTinyInteger('h');
            $table->unsignedTinyInteger('connectivity');
            $table->unsignedInteger('node_count')->default(0);
            $table->unsignedInteger('edge_count')->default(0);
            $table->timestamps();
        });

        Schema::create('grid_edges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('network_id')->constrained('grid_networks', 'id', 'fk_grid_edges_grid_networks')->cascadeOnDelete();
            $table->foreignId('from_cell_id')->constrained('cells', 'id', 'fk_grid_edges_cells_from')->cascadeOnDelete();
            $table->foreignId('to_cell_id')->constrained('cells', 'id', 'fk_grid_edges_cells_to')->cascadeOnDelete();
            $table->double('distance');
            $table->unique(['network_id', 'from_cell_id', 'to_cell_id'], 'uniq_grid_edges_network_id_from_cell_id_to_cell_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grid_edges');
        Schema::dropIfExists('grid_networks');
    }
};
