<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('nav_nodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_version_id')->constrained('map_versions')->cascadeOnDelete();
            $table->foreignId('building_id')->nullable()->constrained('buildings')->cascadeOnDelete();
            $table->foreignId('floor_id')->nullable()->constrained('floors')->cascadeOnDelete();
            $table->boolean('is_outdoor')->default(false);
            $table->string('node_type', 32)->index();
            $table->string('label', 150)->nullable();
            $table->decimal('x', 10, 4);
            $table->decimal('y', 10, 4);
            $table->string('source_reference', 255);
            $table->boolean('is_verified')->default(false);
            $table->timestamps();

            $table->index(['map_version_id', 'floor_id'], 'nav_nodes_version_floor_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('nav_nodes');
    }
};
