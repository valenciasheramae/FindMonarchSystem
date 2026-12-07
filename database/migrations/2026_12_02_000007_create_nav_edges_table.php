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
        Schema::create('nav_edges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('map_version_id')->constrained('map_versions')->cascadeOnDelete();
            $table->foreignId('from_node_id')->constrained('nav_nodes')->cascadeOnDelete();
            $table->foreignId('to_node_id')->constrained('nav_nodes')->cascadeOnDelete();
            $table->string('edge_type', 32)->index();
            $table->boolean('is_accessible')->default(false);
            $table->boolean('is_verified_accessible')->default(false);
            $table->boolean('one_way')->default(false);
            $table->boolean('is_closed')->default(false);
            $table->decimal('distance', 10, 2);
            $table->boolean('distance_is_verified')->default(false);
            $table->string('instruction_text', 255);
            $table->string('reverse_instruction_text', 255)->nullable();
            $table->string('source_reference', 255);
            $table->boolean('is_verified')->default(false);
            $table->timestamps();

            $table->index(['map_version_id', 'from_node_id', 'to_node_id'], 'nav_edges_version_nodes_idx');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('nav_edges');
    }
};
