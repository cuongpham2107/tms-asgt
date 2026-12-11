<?php

use App\Enums\MaintenanceJobStatus;
use App\Enums\MaintenanceJobType;
use App\Enums\MaintenanceTriggerType;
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
use App\Filament\Resources\VehicleMaintenanceSchedules\Pages\ListVehicleMaintenanceSchedules;
use App\Models\DriverShift;
use App\Models\Location;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceJob;
use App\Models\VehicleMaintenanceSchedule;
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

function maintenanceService(): MaintenanceWorkflowService
{
    return app(MaintenanceWorkflowService::class);
}

test('creating a job spawns one bdsc trip in the bdsc plan', function () {
    $job = maintenanceService()->createJobWithTrip([
        'vehicle_id' => $this->vehicle->id,
        'title' => 'Sửa phanh',
        'job_type' => MaintenanceJobType::Repair->value,
        'planned_date' => today()->addDays(2)->toDateString(),
        'description' => 'Phanh kêu',
    ], [
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
    ], $this->admin->id);

    $trip = $job->trips()->sole();

    expect($job->status)->toBe(MaintenanceJobStatus::Pending)
        ->and($trip->is_bdsc)->toBeTrue()
        ->and($trip->maintenance_types)->toBe([MaintenanceType::Repair->value])
        ->and($trip->planned_at->toDateString())->toBe(today()->addDays(2)->toDateString())
        ->and($trip->end_location_id)->toBe($this->workshop->id)
        ->and(Trip::query()->bdscPlan()->whereKey($trip->id)->exists())->toBeTrue();
});

test('creating a job with a driver dispatches the trip to that driver', function () {
    $this->mock(DriverNotificationService::class)
        ->shouldReceive('sendBdscTripDispatched')->once();

    $job = maintenanceService()->createJobWithTrip([
        'vehicle_id' => $this->vehicle->id,
        'title' => 'Đăng kiểm',
        'job_type' => MaintenanceJobType::Inspection->value,
        'planned_date' => today()->toDateString(),
    ], [
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
        'driver_id' => $this->driver->id,
    ], $this->admin->id);

    $trip = $job->latestTrip;
    expect($trip->driver_id)->toBe($this->driver->id)
        ->and($trip->shift_id)->not->toBeNull();
});

test('paperwork job types are rejected without creating anything', function (MaintenanceJobType $type) {
    expect(fn () => maintenanceService()->createJobWithTrip([
        'vehicle_id' => $this->vehicle->id,
        'title' => 'Giấy tờ',
        'job_type' => $type->value,
        'planned_date' => today()->toDateString(),
    ], [], $this->admin->id))->toThrow(InvalidArgumentException::class);

    expect(VehicleMaintenanceJob::count())->toBe(0)
        ->and(Trip::count())->toBe(0);
})->with([MaintenanceJobType::Registration, MaintenanceJobType::Insurance]);

test('km schedule sets next trigger from current mileage and spawns the first job and trip', function () {
    $schedule = maintenanceService()->createScheduleWithFirstJob([
        'vehicle_id' => $this->vehicle->id,
        'name' => 'Bảo dưỡng 10.000 km',
        'job_type' => MaintenanceJobType::PeriodicMaintenance->value,
        'trigger_type' => MaintenanceTriggerType::ByKm->value,
        'km_interval' => 10000,
    ], [
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
    ], $this->admin->id);

    $job = $schedule->maintenanceJobs()->sole();

    expect((float) $schedule->km_current)->toBe(50000.0)
        ->and((float) $schedule->km_next_trigger)->toBe(60000.0)
        ->and($schedule->date_next_trigger)->toBeNull()
        ->and($schedule->last_triggered_at)->not->toBeNull()
        ->and($job->title)->toBe('Bảo dưỡng 10.000 km')
        ->and($job->trips()->count())->toBe(1);
});

test('date schedule defaults the first planned date to today plus the interval', function () {
    $schedule = maintenanceService()->createScheduleWithFirstJob([
        'vehicle_id' => $this->vehicle->id,
        'name' => 'Đăng kiểm 6 tháng',
        'job_type' => MaintenanceJobType::Inspection->value,
        'trigger_type' => MaintenanceTriggerType::Both->value,
        'km_interval' => 20000,
        'date_interval_days' => 180,
    ], [
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
    ], $this->admin->id);

    $expected = today()->addDays(180)->toDateString();

    expect($schedule->date_next_trigger->toDateString())->toBe($expected)
        ->and((float) $schedule->km_next_trigger)->toBe(70000.0)
        ->and($schedule->maintenanceJobs()->sole()->latestTrip->planned_at->toDateString())->toBe($expected);
});

test('km schedule without an interval is rejected', function () {
    expect(fn () => maintenanceService()->createScheduleWithFirstJob([
        'vehicle_id' => $this->vehicle->id,
        'name' => 'Thiếu km',
        'job_type' => MaintenanceJobType::Repair->value,
        'trigger_type' => MaintenanceTriggerType::ByKm->value,
    ], [], $this->admin->id))->toThrow(InvalidArgumentException::class);

    expect(VehicleMaintenanceSchedule::count())->toBe(0);
});

test('spawnJobForSchedule does not spawn a second job while the schedule has an open job', function () {
    $schedule = maintenanceService()->createScheduleWithFirstJob([
        'vehicle_id' => $this->vehicle->id,
        'name' => 'Bảo dưỡng 10.000 km',
        'job_type' => MaintenanceJobType::PeriodicMaintenance->value,
        'trigger_type' => MaintenanceTriggerType::ByKm->value,
        'km_interval' => 10000,
    ], [
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
    ], $this->admin->id);

    $result = maintenanceService()->spawnJobForSchedule($schedule, [], today(), $this->admin->id);

    expect($result)->toBeNull()
        ->and($schedule->maintenanceJobs()->count())->toBe(1)
        ->and(Trip::count())->toBe(1);
});

test('nextTriggers advances km and date from the completed service', function () {
    $schedule = maintenanceService()->createScheduleWithFirstJob([
        'vehicle_id' => $this->vehicle->id,
        'name' => 'Bảo dưỡng cả hai',
        'job_type' => MaintenanceJobType::PeriodicMaintenance->value,
        'trigger_type' => MaintenanceTriggerType::Both->value,
        'km_interval' => 10000,
        'date_interval_days' => 90,
    ], [
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
    ], $this->admin->id);

    expect(maintenanceService()->nextTriggers($schedule, 51000, today()))->toBe([
        'km_next_trigger' => 61000.0,
        'date_next_trigger' => today()->addDays(90)->toDateString(),
    ]);

    $byKmSchedule = maintenanceService()->createScheduleWithFirstJob([
        'vehicle_id' => $this->vehicle->id,
        'name' => 'Bảo dưỡng theo km',
        'job_type' => MaintenanceJobType::PeriodicMaintenance->value,
        'trigger_type' => MaintenanceTriggerType::ByKm->value,
        'km_interval' => 10000,
    ], [
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
    ], $this->admin->id);

    expect(maintenanceService()->nextTriggers($byKmSchedule, 51000, today())['date_next_trigger'])->toBeNull();
});

function makeRepairJob(): VehicleMaintenanceJob
{
    return maintenanceService()->createJobWithTrip([
        'vehicle_id' => test()->vehicle->id,
        'title' => 'Sửa điều hòa',
        'job_type' => MaintenanceJobType::Repair->value,
        'planned_date' => today()->toDateString(),
    ], [
        'start_location_id' => test()->startLoc->id,
        'end_location_id' => test()->workshop->id,
    ], test()->admin->id);
}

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

test('completing a standalone job records cost and km without spawning anything', function () {
    $job = makeRepairJob();

    maintenanceService()->completeJob($job, [
        'completed_at' => today()->toDateString(),
        'km_at_service' => 50120,
        'actual_cost' => 3500000,
        'garage' => 'Garage Hà Nội',
        'technician' => 'Anh Tùng',
    ], $this->admin->id);

    $job->refresh();
    expect($job->status)->toBe(MaintenanceJobStatus::Completed)
        ->and($job->completed_at)->not->toBeNull()
        ->and((float) $job->km_at_service)->toBe(50120.0)
        ->and($job->actual_cost)->toBe(3500000)
        ->and(VehicleMaintenanceJob::count())->toBe(1)
        ->and(Trip::count())->toBe(1);
});

test('completing a scheduled job resets the schedule and spawns exactly one next job and trip', function () {
    $schedule = maintenanceService()->createScheduleWithFirstJob([
        'vehicle_id' => $this->vehicle->id,
        'name' => 'Bảo dưỡng định kỳ',
        'job_type' => MaintenanceJobType::PeriodicMaintenance->value,
        'trigger_type' => MaintenanceTriggerType::Both->value,
        'km_interval' => 10000,
        'date_interval_days' => 90,
    ], [
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
        'first_planned_date' => today()->toDateString(),
    ], $this->admin->id);

    $first = $schedule->maintenanceJobs()->sole();
    $completedOn = today()->addDays(3);

    maintenanceService()->completeJob($first, [
        'completed_at' => $completedOn->toDateString(),
        'km_at_service' => 51000,
    ], $this->admin->id);
    maintenanceService()->completeJob($first->fresh(), [
        'completed_at' => $completedOn->toDateString(),
        'km_at_service' => 51000,
    ], $this->admin->id);

    $schedule->refresh();
    $next = $schedule->maintenanceJobs()->whereKeyNot($first->id)->sole();
    $nextDate = $completedOn->copy()->addDays(90)->toDateString();

    expect($schedule->last_service_date->toDateString())->toBe($completedOn->toDateString())
        ->and((float) $schedule->km_current)->toBe(51000.0)
        ->and((float) $schedule->km_next_trigger)->toBe(61000.0)
        ->and($schedule->date_next_trigger->toDateString())->toBe($nextDate)
        ->and($first->fresh()->next_service_date->toDateString())->toBe($nextDate)
        ->and($next->status)->toBe(MaintenanceJobStatus::Pending)
        ->and($next->latestTrip->planned_at->toDateString())->toBe($nextDate)
        ->and($next->latestTrip->end_location_id)->toBe($this->workshop->id)
        ->and($next->latestTrip->driver_id)->toBeNull();
});

test('dispatch board creates a maintenance job with its bdsc trip', function () {
    Livewire::test(VehicleDispatchBoard::class)
        ->callAction('create_maintenance_job', data: [
            'title' => 'Thay lốp',
            'job_type' => MaintenanceJobType::Repair->value,
            'priority' => Priority::High->value,
            'planned_date' => today()->toDateString(),
            'start_location_id' => $this->startLoc->id,
            'end_location_id' => $this->workshop->id,
            'vehicle_id' => $this->vehicle->id,
        ])
        ->assertHasNoActionErrors();

    $job = VehicleMaintenanceJob::query()->sole();
    expect($job->title)->toBe('Thay lốp')
        ->and($job->latestTrip)->not->toBeNull()
        ->and($job->latestTrip->vehicle_id)->toBe($this->vehicle->id);
});

test('dispatch board creates a maintenance schedule with its first job and trip', function () {
    Livewire::test(VehicleDispatchBoard::class)
        ->callAction('create_maintenance_schedule', data: [
            'name' => 'Bảo dưỡng 10.000 km',
            'job_type' => MaintenanceJobType::PeriodicMaintenance->value,
            'priority' => Priority::Medium->value,
            'trigger_type' => MaintenanceTriggerType::ByKm->value,
            'km_interval' => 10000,
            'start_location_id' => $this->startLoc->id,
            'end_location_id' => $this->workshop->id,
            'vehicle_id' => $this->vehicle->id,
        ])
        ->assertHasNoActionErrors();

    $schedule = VehicleMaintenanceSchedule::query()->sole();
    expect((float) $schedule->km_next_trigger)->toBe(60000.0)
        ->and($schedule->maintenanceJobs()->sole()->latestTrip)->not->toBeNull();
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

test('completing a scheduled job modal previews the next occurrence', function () {
    $schedule = maintenanceService()->createScheduleWithFirstJob([
        'vehicle_id' => $this->vehicle->id,
        'name' => 'Bảo dưỡng định kỳ',
        'job_type' => MaintenanceJobType::PeriodicMaintenance->value,
        'trigger_type' => MaintenanceTriggerType::Both->value,
        'km_interval' => 10000,
        'date_interval_days' => 90,
    ], [
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
        'first_planned_date' => today()->toDateString(),
    ], $this->admin->id);

    $job = $schedule->maintenanceJobs()->sole();

    Livewire::test(ListVehicleMaintenanceJobs::class)
        ->mountTableAction('complete_maintenance_job', $job)
        ->assertHasNoTableActionErrors()
        ->tap(function ($test) {
            $schema = (fn () => $this->getMountedActionSchema())->call($test->instance());
            $html = $schema->toHtml();

            expect($html)->toContain('sẽ tự tạo công việc và chuyến BDSC')
                ->toContain('~60.000 km');
        });
});

test('maintenance job and schedule lists have no create button', function () {
    Livewire::test(ListVehicleMaintenanceJobs::class)->assertActionDoesNotExist('create');
    Livewire::test(ListVehicleMaintenanceSchedules::class)->assertActionDoesNotExist('create');
});
