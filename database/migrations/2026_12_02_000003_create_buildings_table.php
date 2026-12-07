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
        Schema::create('buildings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_version_id')->constrained('map_versions')->cascadeOnDelete();
            $table->string('code', 32);
            $table->string('name', 120);
            $table->boolean('has_indoor_plans')->default(true);
            $table->decimal('overview_x', 10, 4)->nullable();
            $table->decimal('overview_y', 10, 4)->nullable();
            $table->json('overview_box_json')->nullable();
            $table->string('source_reference', 255);
            $table->boolean('is_verified')->default(false);
            $table->timestamps();

            $table->unique(['map_version_id', 'code'], 'buildings_version_code_unique');
            $table->unique(['map_version_id', 'name'], 'buildings_version_name_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('buildings');
    }
};
