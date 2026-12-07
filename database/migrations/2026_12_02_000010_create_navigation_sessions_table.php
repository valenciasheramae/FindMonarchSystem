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
        Schema::create('navigation_sessions', function (Blueprint $table) {
            $table->id();
            $table->char('token_hash', 64)->unique();
            $table->foreignId('kiosk_id')->nullable()->constrained('kiosks')->nullOnDelete();
            $table->foreignId('map_version_id')->constrained('map_versions')->restrictOnDelete();
            $table->foreignId('origin_node_id')->constrained('nav_nodes')->restrictOnDelete();
            $table->string('route_mode', 20)->default('standard');
            $table->json('destination_room_ids_json');
            $table->json('route_snapshot_json');
            $table->unsignedInteger('current_step_index')->default(0);
            $table->json('confirmed_steps_json');
            $table->dateTime('created_at');
            $table->dateTime('expires_at')->index();
            $table->dateTime('ended_at')->nullable();
            $table->string('end_reason', 32)->nullable();
            $table->dateTime('updated_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('navigation_sessions');
    }
};
