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
        Schema::table('map_versions', function (Blueprint $table) {
            $table->foreignId('cloned_from_version_id')
                ->nullable()
                ->after('validation_summary_json')
                ->constrained('map_versions')
                ->nullOnDelete();

            $table->foreignId('rolled_back_from_version_id')
                ->nullable()
                ->after('cloned_from_version_id')
                ->constrained('map_versions')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('map_versions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('rolled_back_from_version_id');
            $table->dropConstrainedForeignId('cloned_from_version_id');
        });
    }
};
