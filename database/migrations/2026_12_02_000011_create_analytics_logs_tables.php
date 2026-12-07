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
        Schema::create('search_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_version_id')->nullable()->constrained('map_versions')->nullOnDelete();
            $table->foreignId('kiosk_id')->nullable()->constrained('kiosks')->nullOnDelete();
            $table->string('query_text', 150);
            $table->foreignId('matched_room_id')->nullable()->constrained('rooms')->nullOnDelete();
            $table->unsignedInteger('result_count')->default(0);
            $table->boolean('is_test')->default(false);
            $table->dateTime('created_at')->index();
        });

        Schema::create('route_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_version_id')->nullable()->constrained('map_versions')->nullOnDelete();
            $table->foreignId('kiosk_id')->nullable()->constrained('kiosks')->nullOnDelete();
            $table->foreignId('origin_node_id')->nullable()->constrained('nav_nodes')->nullOnDelete();
            $table->foreignId('destination_room_id')->nullable()->constrained('rooms')->nullOnDelete();
            $table->unsignedSmallInteger('destination_count')->default(1);
            $table->string('route_mode', 20)->default('standard');
            $table->boolean('route_found')->default(true);
            $table->boolean('qr_generated')->default(false);
            $table->boolean('is_test')->default(false);
            $table->dateTime('created_at')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('route_logs');
        Schema::dropIfExists('search_logs');
    }
};
