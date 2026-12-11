<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Bỏ Lịch bảo dưỡng: BDSC chỉ còn Công việc bảo dưỡng tạo kèm chuyến, không tự sinh công việc theo lịch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicle_maintenance_jobs', function (Blueprint $table) {
            $table->dropForeign(['schedule_id']);
            $table->dropColumn('schedule_id');
        });

        Schema::dropIfExists('vehicle_maintenance_schedules');

        $permissionIds = DB::table('permissions')->where('name', 'like', '%:VehicleMaintenanceSchedule')->pluck('id');
        DB::table('role_has_permissions')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('model_has_permissions')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::create('vehicle_maintenance_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vehicle_id')->constrained('vehicles');
            $table->enum('job_type', ['periodic_maintenance', 'repair', 'inspection']);
            $table->enum('priority', ['urgent', 'high', 'medium', 'low'])->default('medium');
            $table->string('name');
            $table->text('description')->nullable();
            $table->enum('trigger_type', ['by_km', 'by_date', 'both']);
            $table->unsignedInteger('km_interval')->nullable();
            $table->decimal('km_current', 10, 1)->nullable();
            $table->decimal('km_next_trigger', 10, 1)->nullable();
            $table->unsignedInteger('km_remind_before')->nullable()->default(500);
            $table->unsignedSmallInteger('date_interval_days')->nullable();
            $table->date('last_service_date')->nullable();
            $table->date('date_next_trigger')->nullable();
            $table->unsignedSmallInteger('date_remind_before_days')->nullable()->default(14);
            $table->unsignedBigInteger('estimated_cost')->nullable();
            $table->string('garage')->nullable();
            $table->boolean('is_mandatory')->default(false);
            $table->boolean('auto_create_job')->default(false);
            $table->boolean('is_active')->default(true);
            $table->enum('alert_status', ['ok', 'warning', 'due', 'overdue'])->default('ok');
            $table->timestamp('last_triggered_at')->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps();

            $table->index(['vehicle_id', 'is_active']);
            $table->index('alert_status');
        });

        Schema::table('vehicle_maintenance_jobs', function (Blueprint $table) {
            $table->foreignId('schedule_id')->nullable()->constrained('vehicle_maintenance_schedules')->nullOnDelete();
        });
    }
};
