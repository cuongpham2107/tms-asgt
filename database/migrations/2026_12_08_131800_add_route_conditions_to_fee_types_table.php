<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fee_types', function (Blueprint $table) {
            $table->foreignId('pickup_location_id')->nullable()->after('customer_id')->constrained('locations')->nullOnDelete();
            $table->foreignId('destination_zone_id')->nullable()->after('pickup_location_id')->constrained('billing_zones')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('fee_types', function (Blueprint $table) {
            $table->dropConstrainedForeignId('destination_zone_id');
            $table->dropConstrainedForeignId('pickup_location_id');
        });
    }
};
