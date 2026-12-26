<?php

use App\Enums\CheckpointType;
use App\Enums\LocationType;
use App\Enums\MaintenanceType;
use App\Enums\ShiftType;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Filament\Pages\VehicleDispatchBoard;
use App\Filament\Resources\Orders\Actions\Concerns\CreatesOrderTransportCards;
use App\Filament\Resources\Trips\Actions\CreateBdscTripAction;
use App\Filament\Resources\Trips\Actions\ReassignDriverAction;
use App\Filament\Resources\Trips\Schemas\TripForm;
use App\Models\DriverShift;
use App\Models\DriverSwap;
use App\Models\Location;
use App\Models\Trip;
use App\Models\TripCheckpoint;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Km\TripKmSplitService;
use App\Services\Trip\DeliveryProgressSyncService;
use Database\Seeders\BdscLocationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Gate::before(fn () => true);

    $this->driverRole = Role::firstOrCreate(['name' => 'driver', 'guard_name' => 'web']);
    $this->admin = User::factory()->create(['is_active' => true]);
    $this->driverA = User::factory()->create(['name' => 'Lái xe A', 'is_active' => true]);
    $this->driverA->assignRole($this->driverRole);
    $this->driverB = User::factory()->create(['name' => 'Lái xe B', 'is_active' => true]);
    $this->driverB->assignRole($this->driverRole);

    $this->actingAs($this->admin);

    $this->vehicle = Vehicle::create([
        'plate_number' => '29H99999',
        'vehicle_type' => VehicleType::Normal,
        'owner' => 'ASGT',
        'is_active' => true,
        'status' => VehicleStatus::On,
        'type' => VehicleOwnerType::Company,
        'current_mileage' => 10000,
    ]);

    $this->shiftA = DriverShift::create([
        'driver_id' => $this->driverA->id,
        'shift_type' => ShiftType::Full,
        'start_time' => now()->subHours(2),
    ]);

    $this->shiftB = DriverShift::create([
        'driver_id' => $this->driverB->id,
        'shift_type' => ShiftType::Full,
        'start_time' => now()->subHour(),
    ]);

    $this->seed(BdscLocationSeeder::class);
    Cache::flush();

    $this->startLoc = Location::query()->where('code', 'NBA')->firstOrFail();
    $this->workshop = Location::query()->where('code', 'BDSC-ASGL')->firstOrFail();
});

test('bdsc seeder seeds 12 workshops/inspection stations and excludes them from normal order options', function () {
    $bdscLocations = Location::query()->where('loc_type', LocationType::Bdsc->value)->get();
    expect($bdscLocations)->toHaveCount(12);

    $normalOptions = CreatesOrderTransportCards::getLocationOptions();
    expect($normalOptions)->not->toHaveKey($this->workshop->id);

    $bdscOptions = CreatesOrderTransportCards::getBdscLocationOptions();
    expect($bdscOptions)->toHaveCount(12)
        ->and($bdscOptions)->toHaveKey($this->workshop->id);

    $startOptions = CreatesOrderTransportCards::getBdscStartLocationOptions();
    expect(array_key_first($startOptions))->toBe($this->startLoc->id)
        ->and($startOptions)->toHaveKey($this->workshop->id);
});

test('creating bdsc trip without driver goes to bdsc plan and does not hijack vehicle active trip', function () {
    $trip = CreateBdscTripAction::createBdscTrip([
        'maintenance_types' => [MaintenanceType::Maintenance->value, MaintenanceType::Repair->value],
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
        'planned_at' => now()->addHour(),
        'note' => 'Thay dầu máy + kiểm tra phanh',
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => null,
    ], $this->admin->id);

    expect($trip->is_bdsc)->toBeTrue()
        ->and($trip->is_empty_run)->toBeTrue()
        ->and($trip->driver_id)->toBeNull()
        ->and($trip->status)->toBe(TripStatus::Pending)
        ->and(Trip::query()->bdscPlan()->pluck('id')->all())->toContain($trip->id);

    $vehicle = $this->vehicle->fresh();
    expect($vehicle->active_trip)->toBeNull()
        ->and(VehicleDispatchBoard::getTripStatusLabel($vehicle))->toBe('Chờ chạy');
});

test('assigning driver from bdsc plan shows BDSC on dispatch board and returns trip on driver api', function () {
    $trip = CreateBdscTripAction::createBdscTrip([
        'maintenance_types' => [MaintenanceType::Maintenance->value, MaintenanceType::Inspection->value],
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
        'planned_at' => now(),
        'note' => 'Đăng kiểm định kỳ',
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => null,
    ], $this->admin->id);

    Livewire::test(VehicleDispatchBoard::class)
        ->callAction('assign_bdsc_driver', data: ['driver_id' => $this->driverA->id], arguments: ['trip' => $trip->id])
        ->assertHasNoActionErrors();

    $trip->refresh();
    expect($trip->driver_id)->toBe($this->driverA->id)
        // Đã gán lái nhưng chưa bắt đầu: vẫn nằm ở Kế hoạch BDSC.
        ->and(Trip::query()->bdscPlan()->whereKey($trip->id)->exists())->toBeTrue();

    $vehicle = $this->vehicle->fresh();
    expect($vehicle->active_trip?->id)->toBe($trip->id)
        ->and(VehicleDispatchBoard::getTripStatusLabel($vehicle))->toBe('BDSC')
        ->and(VehicleDispatchBoard::getCustomerLabel($vehicle))->toBe('Bảo dưỡng, Đăng kiểm')
        ->and(VehicleDispatchBoard::getPickupPoint($vehicle))->toBe('NBA')
        ->and(VehicleDispatchBoard::getDeliveryPoint($vehicle))->toBe('Xưởng ASGL');

    $this->actingAs($this->driverA, 'sanctum')
        ->getJson('/api/driver/trips/current')
        ->assertOk()
        ->assertJsonPath('data.trip.id', $trip->id)
        ->assertJsonPath('data.trip.is_bdsc', true)
        ->assertJsonPath('data.trip.maintenance_type_labels', ['Bảo dưỡng', 'Đăng kiểm'])
        ->assertJsonPath('data.trip.route', 'NBA → Xưởng ASGL');
});

test('same-day bdsc trip starts and completes into empty km', function () {
    $trip = CreateBdscTripAction::createBdscTrip([
        'maintenance_types' => [MaintenanceType::Repair->value],
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
        'planned_at' => now(),
        'note' => 'Sửa điều hòa',
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => $this->driverA->id,
    ], $this->admin->id);

    $this->actingAs($this->driverA, 'sanctum')
        ->postJson("/api/driver/trips/{$trip->id}/checkpoints", [
            'checkpoint_type' => CheckpointType::Started->value,
            'occurred_at' => now()->subMinutes(10)->toIso8601String(),
            'km_reading' => 10000,
        ])
        ->assertOk();

    $trip->refresh();
    expect($trip->status)->toBe(TripStatus::Started)
        ->and((float) $trip->start_km)->toBe(10000.0);

    $this->actingAs($this->driverA, 'sanctum')
        ->postJson("/api/driver/trips/{$trip->id}/complete", [
            'end_km' => 10035,
            'handover' => false,
        ])
        ->assertOk();

    $trip->refresh();
    expect($trip->status)->toBe(TripStatus::Completed)
        ->and((float) $trip->total_km)->toBe(35.0)
        ->and((float) $trip->total_km_loaded)->toBe(0.0)
        ->and((float) $trip->total_km_empty)->toBe(35.0)
        ->and($this->vehicle->fresh()->status)->toBe(VehicleStatus::On);
});

test('multi-day workshop handover shows Đảo lái BDSC, frees driver A, and splits empty km with driver B', function () {
    $trip = CreateBdscTripAction::createBdscTrip([
        'maintenance_types' => [MaintenanceType::Maintenance->value, MaintenanceType::Repair->value],
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
        'planned_at' => now(),
        'note' => 'Đại tu hộp số - nằm xưởng 2 ngày',
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => $this->driverA->id,
    ], $this->admin->id);

    // Driver A starts the BDSC trip
    $this->actingAs($this->driverA, 'sanctum')
        ->postJson("/api/driver/trips/{$trip->id}/checkpoints", [
            'checkpoint_type' => CheckpointType::Started->value,
            'occurred_at' => now()->subMinutes(20)->toIso8601String(),
            'km_reading' => 10000,
        ])
        ->assertOk();

    // Driver A hands over the vehicle at workshop (handover = true)
    $this->actingAs($this->driverA, 'sanctum')
        ->postJson("/api/driver/trips/{$trip->id}/complete", [
            'end_km' => 10020,
            'handover' => true,
        ])
        ->assertOk();

    $trip->refresh();
    expect($trip->status)->toBe(TripStatus::DriverSwap)
        ->and(Trip::query()->unfinishedForDriver($this->driverA->id)->count())->toBe(0)
        ->and(VehicleDispatchBoard::getTripStatusLabel($this->vehicle->fresh()))->toBe('Đảo lái BDSC')
        ->and(TripCheckpoint::where('trip_id', $trip->id)->where('checkpoint_type', CheckpointType::DriverSwap->value)->whereNull('order_id')->exists())->toBeTrue();

    // Coordinator reassigns Driver B to pick up the vehicle from workshop
    $swapped = ReassignDriverAction::executeSwap($trip, [
        'new_driver_id' => $this->driverB->id,
    ]);

    expect($swapped)->toBeTrue();

    $trip->refresh();
    expect($trip->driver_id)->toBe($this->driverB->id)
        ->and($trip->status)->toBe(TripStatus::Started)
        ->and(DriverSwap::where('trip_id', $trip->id)->where('from_driver_id', $this->driverA->id)->where('to_driver_id', $this->driverB->id)->exists())->toBeTrue()
        ->and(VehicleDispatchBoard::getTripStatusLabel($this->vehicle->fresh()))->toBe('BDSC');

    // Driver B drives vehicle back and completes the BDSC trip
    $this->actingAs($this->driverB, 'sanctum')
        ->postJson("/api/driver/trips/{$trip->id}/complete", [
            'end_km' => 10045,
            'handover' => false,
        ])
        ->assertOk();

    $trip->refresh();
    expect($trip->status)->toBe(TripStatus::Completed)
        ->and((float) $trip->total_km)->toBe(45.0)
        ->and((float) $trip->total_km_empty)->toBe(45.0)
        ->and((float) $trip->total_km_loaded)->toBe(0.0);

    $kmA = TripKmSplitService::driverKm($trip, $this->driverA->id);
    $kmB = TripKmSplitService::driverKm($trip, $this->driverB->id);

    expect($kmA['total_km'])->toBe(20.0)
        ->and($kmA['total_km_empty'])->toBe(20.0)
        ->and($kmA['total_km_loaded'])->toBe(0.0)
        ->and($kmB['total_km'])->toBe(25.0)
        ->and($kmB['total_km_empty'])->toBe(25.0)
        ->and($kmB['total_km_loaded'])->toBe(0.0);
});

test('cargo trip cannot start on a vehicle while its bdsc trip is running', function (string $cargoDriver) {
    $bdscTrip = CreateBdscTripAction::createBdscTrip([
        'maintenance_types' => [MaintenanceType::Repair->value],
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
        'planned_at' => now(),
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => $this->driverA->id,
    ], $this->admin->id);

    $this->actingAs($this->driverA, 'sanctum')
        ->postJson("/api/driver/trips/{$bdscTrip->id}/checkpoints", [
            'checkpoint_type' => CheckpointType::Started->value,
            'km_reading' => 10000,
        ])
        ->assertOk();

    $driver = $this->{$cargoDriver};
    $cargoTrip = Trip::create([
        'trip_code' => Trip::generateTripCode(),
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Pending,
        'is_empty_run' => false,
    ]);

    $this->actingAs($driver, 'sanctum')
        ->postJson("/api/driver/trips/{$cargoTrip->id}/checkpoints", [
            'checkpoint_type' => CheckpointType::Started->value,
            'km_reading' => 10002,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('checkpoint_type');

    expect($cargoTrip->fresh()->status)->toBe(TripStatus::Pending);
})->with(['same driver' => 'driverA', 'other driver' => 'driverB']);

test('re-syncing a started bdsc trip keeps it started so the driver app still offers handover', function () {
    $trip = CreateBdscTripAction::createBdscTrip([
        'maintenance_types' => [MaintenanceType::Repair->value],
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
        'planned_at' => now(),
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => $this->driverA->id,
    ], $this->admin->id);

    $this->actingAs($this->driverA, 'sanctum')
        ->postJson("/api/driver/trips/{$trip->id}/checkpoints", [
            'checkpoint_type' => CheckpointType::Started->value,
            'occurred_at' => now()->subMinutes(10)->toIso8601String(),
            'km_reading' => 10000,
        ])
        ->assertOk();

    app(DeliveryProgressSyncService::class)->syncTripCheckpointsState($trip->fresh());

    expect($trip->fresh()->status)->toBe(TripStatus::Started);
});

test('bdsc and empty-run trip edit form only offers non-cargo checkpoints and defaults next checkpoint to end', function () {
    $bdscTrip = CreateBdscTripAction::createBdscTrip([
        'maintenance_types' => [MaintenanceType::Repair->value],
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
        'planned_at' => now(),
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => $this->driverA->id,
    ], $this->admin->id);

    $cargoTrip = Trip::create([
        'trip_code' => Trip::generateTripCode(),
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => $this->driverA->id,
        'status' => TripStatus::Started,
        'is_empty_run' => false,
    ]);

    expect(array_keys(TripForm::checkpointTypeOptions($bdscTrip)))->toBe([
        CheckpointType::Started->value,
        CheckpointType::End->value,
        CheckpointType::DriverSwap->value,
        CheckpointType::Cancelled->value,
    ]);

    // Legacy row with an accidentally saved cargo checkpoint remains selectable so it can be edited/deleted.
    expect(TripForm::checkpointTypeOptions($bdscTrip, CheckpointType::ArrivedPickup))
        ->toHaveKey(CheckpointType::ArrivedPickup->value);

    // Cargo trips keep all checkpoint types.
    expect(array_keys(TripForm::checkpointTypeOptions($cargoTrip)))
        ->toContain(CheckpointType::ArrivedPickup->value, CheckpointType::LeftPickup->value, CheckpointType::ArrivedDelivery->value, CheckpointType::Completed->value);

    $makeGetter = static fn (array $rows): callable => static fn (string $path) => $path === '../../checkpoints' ? $rows : null;

    expect(TripForm::getNextCheckpointType($makeGetter([]), 'checkpoints', isEmptyRun: true))
        ->toBe(CheckpointType::Started)
        ->and(TripForm::getNextCheckpointType($makeGetter([
            ['checkpoint_type' => CheckpointType::Started->value],
        ]), 'checkpoints', isEmptyRun: true))
        ->toBe(CheckpointType::End)
        ->and(TripForm::getNextCheckpointType($makeGetter([
            ['checkpoint_type' => CheckpointType::Started->value],
            ['checkpoint_type' => CheckpointType::DriverSwap->value],
        ]), 'checkpoints', isEmptyRun: true))
        ->toBe(CheckpointType::End)
        ->and(TripForm::getNextCheckpointType($makeGetter([
            ['checkpoint_type' => CheckpointType::Started->value],
            ['checkpoint_type' => CheckpointType::End->value],
        ]), 'checkpoints', isEmptyRun: true))
        ->toBeNull()
        ->and(TripForm::getNextCheckpointType($makeGetter([
            ['checkpoint_type' => CheckpointType::Started->value],
        ]), 'checkpoints', isEmptyRun: false))
        ->toBe(CheckpointType::ArrivedPickup);
});
