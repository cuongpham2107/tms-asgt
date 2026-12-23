<?php

use App\Services\Import\CycleStartKmImporter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicle_km_cycles', function (Blueprint $table) {
            $table->timestamp('start_km_confirmed_at')->nullable()->comment('Km đầu kỳ đã chốt với kế toán (import Excel): hệ thống không tự hạ nữa');
        });

        // Cấp quyền ở đây vì chạy lại seeder phân quyền sẽ ghi đè các vai trò đã chỉnh tay.
        $permission = Permission::firstOrCreate(['name' => CycleStartKmImporter::PERMISSION, 'guard_name' => 'web']);
        Role::query()
            ->where('guard_name', 'web')
            ->whereIn('name', ['super_admin', 'Phó TP Vận Tải', 'Trưởng nhóm thanh toán'])
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permission));
    }

    public function down(): void
    {
        Permission::query()->where('name', CycleStartKmImporter::PERMISSION)->get()->each->delete();

        Schema::table('vehicle_km_cycles', function (Blueprint $table) {
            $table->dropColumn('start_km_confirmed_at');
        });
    }
};
