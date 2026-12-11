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
        Schema::table('trips', function (Blueprint $table) {
            $table->foreignId('maintenance_job_id')
                ->nullable()
                ->after('maintenance_types')
                ->constrained('vehicle_maintenance_jobs')
                ->nullOnDelete();
            $table->index('maintenance_job_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('trips', function (Blueprint $table) {
            $table->dropIndex(['maintenance_job_id']);
            $table->dropConstrainedForeignId('maintenance_job_id');
        });
    }
};
