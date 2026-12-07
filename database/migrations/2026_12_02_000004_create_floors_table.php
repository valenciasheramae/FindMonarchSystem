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
        Schema::create('floors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_version_id')->constrained('map_versions')->cascadeOnDelete();
            $table->foreignId('building_id')->constrained('buildings')->cascadeOnDelete();
            $table->string('display_name', 100);
            $table->integer('level_order');
            $table->string('image_disk', 32)->default('campus_maps');
            $table->string('image_path', 255)->nullable();
            $table->unsignedInteger('image_width_px')->nullable();
            $table->unsignedInteger('image_height_px')->nullable();
            $table->decimal('scale_meters_per_px', 10, 6)->nullable();
            $table->string('scale_note', 120)->nullable();
            $table->boolean('scale_verified')->default(false);
            $table->string('source_reference', 255);
            $table->boolean('is_verified')->default(false);
            $table->timestamps();

            $table->unique(['building_id', 'display_name'], 'floors_building_display_name_unique');
            $table->unique(['building_id', 'level_order'], 'floors_building_level_order_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('floors');
    }
};
