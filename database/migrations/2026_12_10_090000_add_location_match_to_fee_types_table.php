<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fee_types', function (Blueprint $table): void {
            $table->json('match_location_ids')->nullable()->after('destination_zone_id');
            $table->string('location_match_mode', 20)->default('any')->after('match_location_ids');
        });
    }

    public function down(): void
    {
        Schema::table('fee_types', function (Blueprint $table): void {
            $table->dropColumn(['match_location_ids', 'location_match_mode']);
        });
    }
};
