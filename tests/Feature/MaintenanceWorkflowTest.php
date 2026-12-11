<?php

use App\Enums\MaintenanceJobStatus;
use App\Enums\MaintenanceJobType;
use App\Enums\MaintenanceType;
use App\Enums\Priority;
use App\Enums\ShiftType;
use App\Enums\VehicleOwnerType;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Filament\Resources\Trips\Actions\CreateBdscTripAction;
use App\Models\DriverShift;
use App\Models\Location;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceJob;
use Database\Seeders\BdscLocationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Gate::before(fn () => true);

    $driverRole = Role::firstOrCreate(['name' => 'driver', 'guard_name' => 'web']);
    $this->admin = User::factory()->create(['is_active' => true]);
    $this->driver = User::factory()->create(['name' => 'Lái xe A', 'is_active' => true]);
    $this->driver->assignRole($driverRole);
    $this->actingAs($this->admin);

    $this->vehicle = Vehicle::create([
        'plate_number' => '29H88888',
        'vehicle_type' => VehicleType::Normal,
        'owner' => 'ASGT',
        'is_active' => true,
        'status' => VehicleStatus::On,
        'type' => VehicleOwnerType::Company,
        'current_mileage' => 50000,
    ]);

    DriverShift::create([
        'driver_id' => $this->driver->id,
        'shift_type' => ShiftType::Full,
        'start_time' => now()->subHour(),
    ]);

    $this->seed(BdscLocationSeeder::class);
    Cache::flush();

    $this->startLoc = Location::query()->where('code', 'NBA')->firstOrFail();
    $this->workshop = Location::query()->where('code', 'BDSC-ASGL')->firstOrFail();
});

test('job types map to bdsc trip types and only three need a trip', function () {
    expect(MaintenanceJobType::PeriodicMaintenance->tripMaintenanceType())->toBe(MaintenanceType::Maintenance)
        ->and(MaintenanceJobType::Repair->tripMaintenanceType())->toBe(MaintenanceType::Repair)
        ->and(MaintenanceJobType::Inspection->tripMaintenanceType())->toBe(MaintenanceType::Inspection)
        ->and(MaintenanceJobType::Registration->tripMaintenanceType())->toBeNull()
        ->and(MaintenanceJobType::Insurance->tripMaintenanceType())->toBeNull()
        ->and(MaintenanceJobType::Inspection->getLabel())->toBe('Đăng kiểm')
        ->and(array_keys(MaintenanceJobType::tripOptions()))->toBe(['periodic_maintenance', 'repair', 'inspection']);
});

test('createBdscTrip stores the maintenance job link', function () {
    $job = VehicleMaintenanceJob::create([
        'vehicle_id' => $this->vehicle->id,
        'title' => 'Thay dầu',
        'job_type' => MaintenanceJobType::PeriodicMaintenance,
        'priority' => Priority::Medium,
        'planned_date' => today(),
        'status' => MaintenanceJobStatus::Pending,
        'created_by' => $this->admin->id,
    ]);

    $trip = CreateBdscTripAction::createBdscTrip([
        'maintenance_types' => [MaintenanceType::Maintenance->value],
        'vehicle_id' => $this->vehicle->id,
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
        'maintenance_job_id' => $job->id,
    ], $this->admin->id);

    expect($trip->maintenanceJob->is($job))->toBeTrue()
        ->and($job->latestTrip->is($trip))->toBeTrue()
        ->and($job->isOpen())->toBeTrue();
});
