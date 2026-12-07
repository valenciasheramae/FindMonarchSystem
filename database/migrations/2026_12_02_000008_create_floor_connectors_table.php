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
        Schema::create('floor_connectors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_version_id')->constrained('map_versions')->cascadeOnDelete();
            $table->foreignId('building_id')->constrained('buildings')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('connector_type', 24)->index();
            $table->boolean('is_accessible')->default(false);
            $table->boolean('is_verified_accessible')->default(false);
            $table->string('source_reference', 255);
            $table->boolean('is_verified')->default(false);
            $table->timestamps();

            $table->unique(['building_id', 'name'], 'floor_connectors_building_name_unique');
        });

        Schema::create('floor_connector_stops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('floor_connector_id')->constrained('floor_connectors')->cascadeOnDelete();
            $table->foreignId('floor_id')->constrained('floors')->cascadeOnDelete();
            $table->foreignId('nav_node_id')->constrained('nav_nodes')->cascadeOnDelete();
            $table->boolean('can_go_up')->default(true);
            $table->boolean('can_go_down')->default(true);
            $table->boolean('is_verified')->default(false);
            $table->timestamps();

            $table->unique(['floor_connector_id', 'floor_id'], 'connector_stops_connector_floor_unique');
            $table->unique(['floor_connector_id', 'nav_node_id'], 'connector_stops_connector_node_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('floor_connector_stops');
        Schema::dropIfExists('floor_connectors');
    }
};
