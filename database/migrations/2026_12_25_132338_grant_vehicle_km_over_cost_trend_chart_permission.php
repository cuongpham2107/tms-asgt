<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    private const PERMISSION = 'View:VehicleKmOverCostTrendChartWidget';

    /**
     * Vai trò nào đang xem được bảng xếp hạng KM xe thì xem được biểu đồ tiền vượt theo tháng.
     * Cấp ở đây vì chạy lại seeder phân quyền sẽ ghi đè các vai trò đã chỉnh tay.
     */
    public function up(): void
    {
        $permission = Permission::firstOrCreate(['name' => self::PERMISSION, 'guard_name' => 'web']);
        Role::query()
            ->where('guard_name', 'web')
            ->whereHas('permissions', fn ($query) => $query->where('name', 'View:VehicleKmOverChartWidget'))
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permission));
    }

    public function down(): void
    {
        Permission::query()->where('name', self::PERMISSION)->get()->each->delete();
    }
};
