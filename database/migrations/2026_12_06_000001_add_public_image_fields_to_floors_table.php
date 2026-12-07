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
        Schema::table('floors', function (Blueprint $table) {
            $table->string('public_image_disk', 50)->nullable()->after('image_height_px');
            $table->string('public_image_path', 255)->nullable()->after('public_image_disk');
            $table->unsignedInteger('public_image_width_px')->nullable()->after('public_image_path');
            $table->unsignedInteger('public_image_height_px')->nullable()->after('public_image_width_px');
            $table->json('public_viewport_transform_json')->nullable()->after('public_image_height_px');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('floors', function (Blueprint $table) {
            $table->dropColumn([
                'public_image_disk',
                'public_image_path',
                'public_image_width_px',
                'public_image_height_px',
                'public_viewport_transform_json',
            ]);
        });
    }
};
