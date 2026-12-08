<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private const ALLOWED_TYPES = [
        'pickup',
        'delivery',
        'warehouse',
        'other',
        'bdsc',
    ];

    /** @var list<string> */
    private const PREVIOUS_TYPES = [
        'pickup',
        'delivery',
        'warehouse',
        'other',
    ];

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $values = implode(', ', array_map(fn (string $v): string => "'{$v}'::character varying", self::ALLOWED_TYPES));
            DB::statement('ALTER TABLE locations DROP CONSTRAINT IF EXISTS locations_loc_type_check');
            DB::statement("ALTER TABLE locations ADD CONSTRAINT locations_loc_type_check CHECK ((loc_type::text = ANY ((ARRAY[{$values}])::text[])))");

            return;
        }

        Schema::table('locations', function (Blueprint $table): void {
            $table->enum('loc_type', self::ALLOWED_TYPES)->default('warehouse')->change();
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $values = implode(', ', array_map(fn (string $v): string => "'{$v}'::character varying", self::PREVIOUS_TYPES));
            DB::statement('ALTER TABLE locations DROP CONSTRAINT IF EXISTS locations_loc_type_check');
            DB::statement("ALTER TABLE locations ADD CONSTRAINT locations_loc_type_check CHECK ((loc_type::text = ANY ((ARRAY[{$values}])::text[])))");

            return;
        }

        Schema::table('locations', function (Blueprint $table): void {
            $table->enum('loc_type', self::PREVIOUS_TYPES)->default('warehouse')->change();
        });
    }
};
