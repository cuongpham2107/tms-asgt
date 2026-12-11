<?php

use App\Enums\MaintenanceJobStatus;
use App\Enums\MaintenanceJobType;
use App\Enums\MaintenanceType;
use App\Enums\Priority;
use App\Enums\ShiftType;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Filament\Pages\VehicleDispatchBoard;
use App\Filament\Resources\Trips\Actions\CreateBdscTripAction;
use App\Filament\Resources\VehicleMaintenanceJobs\Pages\ListVehicleMaintenanceJobs;
use App\Models\DriverShift;
use App\Models\Location;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceJob;
use App\Services\Maintenance\MaintenanceWorkflowService;
use App\Services\Notification\DriverNotificationService;
use Database\Seeders\BdscLocationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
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

test('bdsc trip types map to maintenance job types', function () {
    expect(MaintenanceType::Maintenance->jobType())->toBe(MaintenanceJobType::PeriodicMaintenance)
        ->and(MaintenanceType::Repair->jobType())->toBe(MaintenanceJobType::Repair)
        ->and(MaintenanceType::Inspection->jobType())->toBe(MaintenanceJobType::Inspection);
});

function maintenanceService(): MaintenanceWorkflowService
{
    return app(MaintenanceWorkflowService::class);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function bdscFormData(array $overrides = []): array
{
    return [
        'maintenance_types' => [MaintenanceType::Repair->value, MaintenanceType::Inspection->value],
        'vehicle_id' => test()->vehicle->id,
        'start_location_id' => test()->startLoc->id,
        'end_location_id' => test()->workshop->id,
        'planned_at' => today()->addDays(2)->setTime(9, 0)->toDateTimeString(),
        'note' => 'Phanh kêu',
        ...$overrides,
    ];
}

function makeRepairJob(): VehicleMaintenanceJob
{
    return maintenanceService()->createJobWithTrip(bdscFormData(), test()->admin->id)->maintenanceJob;
}

test('creating a bdsc trip always creates its maintenance job and stays in the bdsc plan', function () {
    $trip = maintenanceService()->createJobWithTrip(bdscFormData(), $this->admin->id);
    $job = $trip->maintenanceJob;

    expect($job)->not->toBeNull()
        ->and($job->status)->toBe(MaintenanceJobStatus::Pending)
        ->and($job->job_type)->toBe(MaintenanceJobType::Repair)
        ->and($job->title)->toBe('Sửa chữa, Đăng kiểm')
        ->and($job->description)->toBe('Phanh kêu')
        ->and($job->planned_date->toDateString())->toBe(today()->addDays(2)->toDateString())
        ->and($trip->is_bdsc)->toBeTrue()
        ->and($trip->driver_id)->toBeNull()
        ->and(Trip::query()->bdscPlan()->whereKey($trip->id)->exists())->toBeTrue();
});

test('a bdsc trip without maintenance types creates nothing', function () {
    expect(fn () => maintenanceService()->createJobWithTrip(bdscFormData(['maintenance_types' => []]), $this->admin->id))
        ->toThrow(InvalidArgumentException::class);

    expect(VehicleMaintenanceJob::count())->toBe(0)
        ->and(Trip::count())->toBe(0);
});

test('an assigned bdsc trip stays in the plan until the driver starts it', function () {
    $this->mock(DriverNotificationService::class)->shouldReceive('sendBdscTripDispatched')->once();

    $trip = maintenanceService()->createJobWithTrip(bdscFormData(['driver_id' => $this->driver->id]), $this->admin->id);

    expect($trip->driver_id)->toBe($this->driver->id)
        ->and(Trip::query()->bdscPlan()->whereKey($trip->id)->exists())->toBeTrue();

    $trip->update(['status' => TripStatus::Started]);

    expect(Trip::query()->bdscPlan()->whereKey($trip->id)->exists())->toBeFalse();
});

test('dispatch board saves a bdsc plan without a driver even if one was picked', function () {
    Livewire::test(VehicleDispatchBoard::class)
        ->callAction('create_bdsc_trip', data: bdscFormData(['driver_id' => $this->driver->id]), arguments: ['plan' => true])
        ->assertHasNoActionErrors();

    $trip = Trip::query()->sole();
    expect($trip->driver_id)->toBeNull()
        ->and($trip->maintenanceJob)->not->toBeNull();
});

test('dispatch board send button needs a driver', function () {
    Livewire::test(VehicleDispatchBoard::class)
        ->callAction('create_bdsc_trip', data: bdscFormData());

    expect(Trip::count())->toBe(0)
        ->and(VehicleMaintenanceJob::count())->toBe(0);
});

test('dispatch board send button dispatches to the chosen driver', function () {
    $this->mock(DriverNotificationService::class)->shouldReceive('sendBdscTripDispatched')->once();

    Livewire::test(VehicleDispatchBoard::class)
        ->callAction('create_bdsc_trip', data: bdscFormData(['driver_id' => $this->driver->id]))
        ->assertHasNoActionErrors();

    expect(Trip::query()->sole()->driver_id)->toBe($this->driver->id);
});

test('editing a planned bdsc trip updates the trip and its job', function () {
    $trip = maintenanceService()->createJobWithTrip(bdscFormData(), $this->admin->id);

    Livewire::test(VehicleDispatchBoard::class)
        ->callAction('edit_bdsc_trip', data: [
            'maintenance_types' => [MaintenanceType::Maintenance->value],
            'note' => 'Thay dầu',
            'planned_at' => today()->addDays(5)->setTime(8, 0)->toDateTimeString(),
        ], arguments: ['trip' => $trip->id])
        ->assertHasNoActionErrors();

    $trip->refresh();
    $job = $trip->maintenanceJob;

    expect($trip->maintenance_types)->toBe([MaintenanceType::Maintenance->value])
        ->and($trip->note)->toBe('Thay dầu')
        ->and($job->title)->toBe('Bảo dưỡng')
        ->and($job->job_type)->toBe(MaintenanceJobType::PeriodicMaintenance)
        ->and($job->planned_date->toDateString())->toBe(today()->addDays(5)->toDateString());
});

test('completing a job records cost and km without spawning anything', function () {
    $job = makeRepairJob();

    maintenanceService()->completeJob($job, [
        'completed_at' => today()->toDateString(),
        'km_at_service' => 50120,
        'actual_cost' => 3500000,
    ]);

    $job->refresh();
    expect($job->status)->toBe(MaintenanceJobStatus::Completed)
        ->and((float) $job->km_at_service)->toBe(50120.0)
        ->and($job->actual_cost)->toBe(3500000)
        ->and(VehicleMaintenanceJob::count())->toBe(1)
        ->and(Trip::count())->toBe(1);
});

test('maintenance job list has no create button', function () {
    Livewire::test(ListVehicleMaintenanceJobs::class)->assertActionDoesNotExist('create');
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

test('job follows its trip: started → in progress, completed → still in progress', function () {
    $job = makeRepairJob();
    $trip = $job->latestTrip;

    $trip->update(['status' => TripStatus::Started]);
    expect($job->fresh()->status)->toBe(MaintenanceJobStatus::InProgress);

    $trip->update(['status' => TripStatus::Completed]);
    expect($job->fresh()->status)->toBe(MaintenanceJobStatus::InProgress);
});

test('cancelling the trip puts the job back to pending', function () {
    $job = makeRepairJob();
    $trip = $job->latestTrip;
    $trip->update(['status' => TripStatus::Started]);

    $trip->update(['status' => TripStatus::Cancelled, 'cancelled_at' => now()]);

    expect($job->fresh()->status)->toBe(MaintenanceJobStatus::Pending);
});

test('a completed job is not touched by later trip changes', function () {
    $job = makeRepairJob();
    $job->update(['status' => MaintenanceJobStatus::Completed, 'completed_at' => now()]);

    $job->latestTrip->update(['status' => TripStatus::Cancelled, 'cancelled_at' => now()]);

    expect($job->fresh()->status)->toBe(MaintenanceJobStatus::Completed);
});

test('bdsc trips without a job are unaffected', function () {
    $trip = CreateBdscTripAction::createBdscTrip([
        'maintenance_types' => [MaintenanceType::Repair->value],
        'vehicle_id' => $this->vehicle->id,
    ], $this->admin->id);

    $trip->update(['status' => TripStatus::Started]);

    expect(VehicleMaintenanceJob::count())->toBe(0);
});

test('complete action is visible only for open jobs and completes the job', function () {
    $open = makeRepairJob();
    $done = makeRepairJob();
    $done->update(['status' => MaintenanceJobStatus::Completed, 'completed_at' => now()]);

    Livewire::test(ListVehicleMaintenanceJobs::class)
        ->assertTableActionVisible('complete_maintenance_job', $open)
        ->assertTableActionHidden('complete_maintenance_job', $done)
        ->callTableAction('complete_maintenance_job', $open, data: [
            'completed_at' => today()->toDateString(),
            'km_at_service' => 50200,
            'actual_cost' => 1200000,
        ])
        ->assertHasNoTableActionErrors();

    expect($open->fresh()->status)->toBe(MaintenanceJobStatus::Completed)
        ->and($open->fresh()->actual_cost)->toBe(1200000);
});
