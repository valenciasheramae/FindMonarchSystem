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
        Schema::create('rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_version_id')->constrained('map_versions')->cascadeOnDelete();
            $table->foreignId('building_id')->constrained('buildings')->cascadeOnDelete();
            $table->foreignId('floor_id')->nullable()->constrained('floors')->cascadeOnDelete();
            $table->foreignId('primary_node_id')->nullable()->constrained('nav_nodes')->nullOnDelete();
            $table->string('name', 150);
            $table->string('room_number', 40)->nullable();
            $table->string('category', 40)->index();
            $table->json('aliases_json')->nullable();
            $table->text('keywords_text')->nullable();
            $table->decimal('area_sqm', 8, 2)->nullable();
            $table->boolean('staff_only')->default(false);
            $table->boolean('is_searchable')->default(true);
            $table->decimal('hotspot_x', 10, 4)->nullable();
            $table->decimal('hotspot_y', 10, 4)->nullable();
            $table->json('hotspot_polygon_json')->nullable();
            $table->string('source_reference', 255);
            $table->boolean('is_verified')->default(false);
            $table->timestamps();

            $table->unique(['building_id', 'floor_id', 'room_number'], 'rooms_building_floor_number_unique');
            $table->index(['map_version_id', 'staff_only', 'is_searchable'], 'rooms_public_search_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('rooms');
    }
};
