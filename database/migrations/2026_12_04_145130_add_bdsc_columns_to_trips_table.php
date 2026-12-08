<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trips', function (Blueprint $table): void {
            $table->boolean('is_bdsc')->default(false)->after('is_empty_run')->index();
            $table->json('maintenance_types')->nullable()->after('is_bdsc');
            $table->dateTime('planned_at')->nullable()->after('maintenance_types');
        });
    }

    public function down(): void
    {
        Schema::table('trips', function (Blueprint $table): void {
            $table->dropIndex(['is_bdsc']);
            $table->dropColumn(['is_bdsc', 'maintenance_types', 'planned_at']);
        });
    }
};
