<?php

use App\Enums\CargoType;
use App\Enums\CheckpointType;
use App\Enums\DriverWorkShift;
use App\Enums\GeoCheckStatus;
use App\Enums\OnDutyLocation;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ShiftType;
use App\Enums\TripKmReportStatus;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Enums\VehicleStatus;
use App\Filament\Pages\DriverDutyReport;
use App\Filament\Pages\VehicleDispatchBoard;
use App\Filament\Widgets\VehicleDispatchTable;
use App\Filament\Widgets\VehicleStatusChartWidget;
use App\Models\Area;
use App\Models\Customer;
use App\Models\DriverShift;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderDeliveryPoint;
use App\Models\Trip;
use App\Models\TripCheckpoint;
use App\Models\TripKmReport;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Gps\EupGpsService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function dispatchWidgetConfiguration(array $props = []): array
{
    return Livewire::test(VehicleDispatchTable::class, ['isReady' => true, ...$props])
        ->instance()
        ->getRendererConfiguration();
}

function dispatchWidgetRowFor(string $plate, array $props = []): ?array
{
    foreach (dispatchWidgetConfiguration($props)['groups'] as $group) {
        foreach ($group['rows'] as $row) {
            if (str_contains($row['bsx'], $plate)) {
                return $row;
            }
        }
    }

    return null;
}

beforeEach(function () {
    Gate::before(fn () => true);
    Role::firstOrCreate(['name' => 'driver', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $this->actingAs($admin);
});

test('vehicle dispatch board page renders successfully with company vehicles', function () {
    $companyVehicle = Vehicle::factory()->create([
        'plate_number' => '20C-12345',
        'type' => VehicleOwnerType::Company,
        'status' => VehicleStatus::On,
        'gps_speed' => 45,
        'is_active' => true,
    ]);

    $rentVehicle = Vehicle::factory()->create([
        'plate_number' => '29H-99999',
        'type' => VehicleOwnerType::Rent,
        'status' => VehicleStatus::On,
        'gps_speed' => 0,
        'last_gps_update' => now(),
        'is_active' => true,
    ]);

    expect(dispatchWidgetConfiguration()['title'])->toContain('KIỂM SOÁT TÌNH TRẠNG XE');

    Livewire::test(VehicleDispatchBoard::class)
        ->assertStatus(200)
        ->assertHasNoErrors();

    Livewire::test(VehicleDispatchTable::class, ['isReady' => true])
        ->assertSee('20C-12345')
        ->assertDontSee('29H-99999');
});

test('dispatch board shows owner name for company vehicles and rent prefix for rented', function () {
    $company = Vehicle::factory()->create([
        'plate_number' => '20C-ASGT-01',
        'owner' => 'ASGT',
        'type' => VehicleOwnerType::Company,
        'status' => VehicleStatus::On,
        'is_active' => true,
    ]);

    $otherCompany = Vehicle::factory()->create([
        'plate_number' => '20C-CLS-01',
        'owner' => 'CLS',
        'type' => VehicleOwnerType::Company,
        'status' => VehicleStatus::On,
        'is_active' => true,
    ]);

    $rented = Vehicle::factory()->make([
        'owner' => 'ACE',
        'type' => VehicleOwnerType::Rent,
    ]);

    expect(VehicleDispatchBoard::getOwnerCategory($company))->toBe('ASGT')
        ->and(VehicleDispatchBoard::getOwnerCategory($otherCompany))->toBe('CLS')
        ->and(VehicleDispatchBoard::getOwnerCategory($rented))->toBe('Thuê+ACE');

    expect(dispatchWidgetConfiguration()['columns'])->toContain('Phân loại')
        ->and(dispatchWidgetRowFor('20C-ASGT-01')['ownerCategory'])->toBe('ASGT')
        ->and(dispatchWidgetRowFor('20C-CLS-01')['ownerCategory'])->toBe('CLS');
});

test('vehicle dispatch board only shows company vehicles', function () {
    Vehicle::factory()->create([
        'plate_number' => '20C-COMPANY',
        'type' => VehicleOwnerType::Company,
        'is_active' => true,
    ]);

    Vehicle::factory()->create([
        'plate_number' => '29H-RENT',
        'type' => VehicleOwnerType::Rent,
        'is_active' => true,
    ]);

    Livewire::test(VehicleDispatchTable::class, ['isReady' => true])
        ->assertSee('20C-COMPANY')
        ->assertDontSee('29H-RENT');
});

test('vehicle helpers format BSX, status and driver information correctly', function () {
    $driver = User::factory()->create([
        'name' => 'Nguyễn Văn Test',
        'station' => OnDutyLocation::Bn,
        'work_shift' => DriverWorkShift::Even,
    ]);

    $vehicle = Vehicle::factory()->create([
        'plate_number' => '99H-00902',
        'load_capacity' => 7.0,
        'door_count' => 3,
        'current_driver_id' => $driver->id,
        'gps_speed' => 56,
        'type' => VehicleOwnerType::Company,
    ]);

    $bsx = VehicleDispatchBoard::renderBsx($vehicle);
    expect($bsx)->toContain('99H-00902')
        ->and($bsx)->toContain('7T')
        ->and($bsx)->not->toContain('3C');

    $vehicleWithNote = Vehicle::factory()->create([
        'plate_number' => '20C-04240',
        'load_capacity' => 5.0,
        'notes' => 'Xe chuyên tuyến SS',
        'type' => VehicleOwnerType::Company,
    ]);
    $bsxWithNote = VehicleDispatchBoard::renderBsx($vehicleWithNote);
    expect($bsxWithNote)->toContain('20C-04240')
        ->and($bsxWithNote)->toContain('5T')
        ->and($bsxWithNote)->toContain('(Xe chuyên tuyến SS)');

    expect(VehicleDispatchBoard::formatShortAddress('ALS Bắc Ninh, KCN Yên Phong, đường YP6, Yên Phong, Bắc Ninh, Việt Nam'))
        ->toBe('Yên Phong, Bắc Ninh');

    // Khi chưa có chuyến trong ca hôm nay -> Tên lái xe là '—' và Điểm trực là '—'
    expect(VehicleDispatchBoard::getDriverName($vehicle))->toBe('—')
        ->and(VehicleDispatchBoard::getDriverStation($vehicle))->toBe('—')
        ->and(VehicleDispatchBoard::getMovementStatus($vehicle))->toBe('Đang chạy')
        ->and(VehicleDispatchBoard::getSpeed($vehicle))->toBe('56 km/h');

    // Test with active trip
    $trip = Trip::factory()->create([
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Delivering,
    ]);

    // Reload vehicle relations
    $vehicle->load('trips.driver');

    expect(VehicleDispatchBoard::getDriverName($vehicle))->toBe('Nguyễn Văn Test')
        ->and(VehicleDispatchBoard::getDriverStation($vehicle))->toBe('BN')
        ->and(VehicleDispatchBoard::getTripStatusLabel($vehicle))->toBe('Đi giao hàng')
        ->and(VehicleDispatchBoard::getStatusBadgeColor($vehicle))->toBe('warning');

    // Test EUP movement statuses:
    $stoppedVehicle = Vehicle::factory()->create([
        'gps_speed' => 0,
        'car_status' => 2,
    ]);
    expect(VehicleDispatchBoard::getMovementStatus($stoppedVehicle))->toBe('Xe dừng');

    $idlingVehicle = Vehicle::factory()->create([
        'gps_speed' => 0,
        'car_status' => 10,
    ]);
    expect(VehicleDispatchBoard::getMovementStatus($idlingVehicle))->toBe('Ko tắt máy');

    // 0 = xe đang hoạt động, kể cả khi tốc độ tức thời bằng 0 (dừng đèn đỏ)
    $activeVehicle = Vehicle::factory()->create([
        'gps_speed' => 0,
        'car_status' => 0,
    ]);
    expect(VehicleDispatchBoard::getMovementStatus($activeVehicle))->toBe('Đang chạy');

    $lostGpsVehicle = Vehicle::factory()->create([
        'gps_speed' => 0,
        'car_status' => 5,
    ]);
    expect(VehicleDispatchBoard::getMovementStatus($lostGpsVehicle))->toBe('Mất GPS');
});

test('vehicle dispatch board allows clicking trip status when driver swap is active', function () {
    $driver = User::factory()->create(['name' => 'Tài xế Cũ']);
    $vehicle = Vehicle::factory()->create([
        'plate_number' => '20C-SWAP1',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driver->id,
        'is_active' => true,
    ]);

    $trip = Trip::factory()->create([
        'trip_code' => 'TRIP-SWAP-001',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::DriverSwap,
    ]);

    TripCheckpoint::create([
        'trip_id' => $trip->id,
        'checkpoint_type' => CheckpointType::DriverSwap,
        'km_reading' => 12500,
        'occurred_at' => now(),
    ]);

    $vehicle->load('trips');

    expect(VehicleDispatchBoard::canClickTripStatus($vehicle))->toBeTrue()
        ->and(VehicleDispatchBoard::getTripStatusLabel($vehicle))->toBe('Đảo lái');

    $row = dispatchWidgetRowFor($vehicle->plate_number);
    expect($row['statusAction']['name'] ?? null)->toBe('reassign_driver')
        ->and($row['statusLabel'])->toBe('Đảo lái');

    Livewire::test(VehicleDispatchBoard::class)
        ->mountTableAction('reassign_driver', $vehicle)
        ->assertHasNoTableActionErrors();
});

test('vehicle dispatch board allows clicking trip status when trip is paused due to km report', function () {
    $driver = User::factory()->create(['name' => 'Tài xế Báo Sai']);
    $vehicle = Vehicle::factory()->create([
        'plate_number' => '99C-PAUSE1',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driver->id,
        'is_active' => true,
    ]);

    $trip = Trip::factory()->create([
        'trip_code' => 'TRIP-PAUSE-001',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Started,
        'is_paused' => true,
    ]);

    $report = TripKmReport::create([
        'trip_id' => $trip->id,
        'driver_id' => $driver->id,
        'reported_km' => 54321,
        'system_km' => 54000,
        'status' => TripKmReportStatus::Pending,
        'note' => 'Taplo hiển thị khác',
    ]);

    $vehicle->load('trips.latestPendingKmReport');

    expect(VehicleDispatchBoard::canClickTripStatus($vehicle))->toBeTrue()
        ->and(VehicleDispatchBoard::getTripStatusLabel($vehicle))->toBe('Tạm dừng (Sửa Km)');

    $row = dispatchWidgetRowFor($vehicle->plate_number);
    expect($row['statusAction']['name'] ?? null)->toBe('resolve_km_report')
        ->and($row['statusLabel'])->toBe('Tạm dừng (Sửa Km)');

    Livewire::test(VehicleDispatchBoard::class)
        ->mountTableAction('resolve_km_report', $vehicle)
        ->assertHasNoTableActionErrors();
});

test('vehicle dispatch board allows editing trip via status for normal trips and keeps vehicles without trip non-clickable', function () {
    $vehicleWithNormalTrip = Vehicle::factory()->create([
        'plate_number' => '20C-NORMAL',
        'type' => VehicleOwnerType::Company,
        'is_active' => true,
    ]);

    Trip::factory()->create([
        'vehicle_id' => $vehicleWithNormalTrip->id,
        'status' => TripStatus::Delivering,
    ]);

    $vehicleWithoutTrip = Vehicle::factory()->create([
        'plate_number' => '20C-NOTRIP',
        'type' => VehicleOwnerType::Company,
        'status' => VehicleStatus::On,
        'is_active' => true,
    ]);

    $vehicleWithNormalTrip->load('trips');
    $vehicleWithoutTrip->load('trips');

    expect(VehicleDispatchBoard::canClickTripStatus($vehicleWithNormalTrip))->toBeTrue()
        ->and(VehicleDispatchBoard::canClickTripStatus($vehicleWithoutTrip))->toBeFalse();

    $row = dispatchWidgetRowFor($vehicleWithNormalTrip->plate_number);
    expect($row['statusAction']['name'] ?? null)->toBe('edit_trip');

    $noTripRow = dispatchWidgetRowFor($vehicleWithoutTrip->plate_number);
    expect($noTripRow['statusAction'] ?? null)->toBeNull();

    Livewire::test(VehicleDispatchBoard::class)
        ->assertStatus(200)
        ->call('openStatusAction', 'edit_trip', $vehicleWithNormalTrip->id)
        ->assertActionMounted('edit_trip')
        ->assertHasNoActionErrors();
});

test('vehicle dispatch board prioritizes resolve_km_report when a driver swap trip is paused', function () {
    $driver = User::factory()->create(['name' => 'Tài xế Đảo Lái']);
    $vehicle = Vehicle::factory()->create([
        'plate_number' => '20C-SWAPPAUSE',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driver->id,
        'is_active' => true,
    ]);

    $trip = Trip::factory()->create([
        'trip_code' => 'TRIP-SP-001',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::DriverSwap,
        'is_paused' => true,
    ]);

    $vehicle->load('trips');

    expect(VehicleDispatchBoard::getTripStatusLabel($vehicle))->toBe('Tạm dừng (Sửa Km)');

    $row = dispatchWidgetRowFor($vehicle->plate_number);
    expect($row['statusAction']['name'] ?? null)->toBe('resolve_km_report');

    Livewire::test(VehicleDispatchBoard::class)
        ->mountTableAction('resolve_km_report', $vehicle)
        ->assertHasNoTableActionErrors();
});

test('vehicle dispatch board shows list of all trips in the day when clicking vehicle plate', function () {
    $driver = User::factory()->create(['name' => 'Lái Xe Ca Sáng']);
    $vehicle = Vehicle::factory()->create([
        'plate_number' => '29H-TRIPS-TODAY',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driver->id,
        'is_active' => true,
    ]);

    // Trip 1: Morning trip, completed
    $trip1 = Trip::factory()->create([
        'trip_code' => 'TRIP-TODAY-001',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Completed,
        'started_at' => now()->startOfDay()->addHours(7),
        'completed_at' => now()->startOfDay()->addHours(10),
        'start_km' => 1000,
        'end_km' => 1050,
        'total_km' => 50,
    ]);

    // Trip 2: Afternoon trip, delivering
    $trip2 = Trip::factory()->create([
        'trip_code' => 'TRIP-TODAY-002',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Delivering,
        'started_at' => now()->startOfDay()->addHours(13),
        'start_km' => 1050,
    ]);

    // Trip 3: Yesterday trip, should NOT be in today's list
    $yesterdayTrip = Trip::factory()->create([
        'trip_code' => 'TRIP-YESTERDAY-999',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Completed,
        'started_at' => now()->subDays(2)->setTime(8, 0),
        'completed_at' => now()->subDays(2)->setTime(11, 0),
        'created_at' => now()->subDays(2),
    ]);

    $page = new VehicleDispatchBoard;
    $todayTrips = $page->getTodayTripsForVehicle($vehicle);

    expect($todayTrips)->toHaveCount(2)
        ->and($todayTrips->first()->trip_code)->toBe('TRIP-TODAY-001')
        ->and($todayTrips->last()->trip_code)->toBe('TRIP-TODAY-002')
        ->and(VehicleDispatchBoard::getTodayTripsCount($vehicle))->toBe(2);

    Livewire::test(VehicleDispatchBoard::class)
        ->call('openTripModal', $vehicle->id)
        ->assertDispatched('open-modal', id: 'vehicle-trip-modal')
        // Mã chuyến đã ẩn khỏi modal; số chuyến kiểm tra qua badge và tổng.
        ->assertSee('Chuyến 1')
        ->assertSee('Chuyến 2')
        ->assertDontSee('Chuyến 3')
        ->assertSee('Tổng: 2 chuyến');
});

test('trip modal and gps modal show the customer code', function () {
    $driver = User::factory()->create();
    $customer = Customer::create(['code' => 'SAFO', 'name' => 'SAFO', 'is_active' => true]);
    $vehicle = Vehicle::factory()->create([
        'plate_number' => '29C-CUSTOMER-CODE',
        'type' => VehicleOwnerType::Company,
        'is_active' => true,
        'gps_lat' => 21.03,
        'gps_lng' => 105.85,
    ]);

    $trip = Trip::factory()->create([
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Started,
        'started_at' => now()->startOfDay()->addHours(9),
    ]);

    Order::create([
        'order_code' => 'ORD-CODE-01',
        'type' => OrderType::Hhhk,
        'area_id' => Area::create(['code' => 'NBA', 'name' => 'Nội Bài', 'is_active' => true, 'sort_order' => 1])->id,
        'customer_id' => $customer->id,
        'created_by' => $driver->id,
        'trip_id' => $trip->id,
        'cargo_type' => CargoType::Gcr,
        'status' => OrderStatus::Completed,
    ]);

    Livewire::test(VehicleDispatchBoard::class)
        ->call('openTripModal', $vehicle->id)
        ->assertSee('SAFO')
        ->call('openGpsModal', $vehicle->id)
        ->assertSee('SAFO')
        ->call('openTimelineModal', $trip->id)
        ->assertSee('Khách hàng')
        ->assertSee('SAFO');
});

test('vehicle dispatch board shows friendly empty state when vehicle has no trips today', function () {
    $vehicle = Vehicle::factory()->create([
        'plate_number' => '29H-NO-TRIP',
        'type' => VehicleOwnerType::Company,
        'is_active' => true,
    ]);

    $page = new VehicleDispatchBoard;
    $todayTrips = $page->getTodayTripsForVehicle($vehicle);

    expect($todayTrips)->toHaveCount(0);

    Livewire::test(VehicleDispatchBoard::class)
        ->call('openTripModal', $vehicle->id)
        ->assertDispatched('open-modal', id: 'vehicle-trip-modal')
        ->assertSee('Không có chuyến xe nào trong ngày hôm nay');
});

test('vehicle dispatch board reacts to echo TripUpdated event by refreshing table without notification', function () {
    $vehicle = Vehicle::factory()->create([
        'plate_number' => '20C-REALTIME',
        'type' => VehicleOwnerType::Company,
        'is_active' => true,
    ]);

    $trip = Trip::create([
        'vehicle_id' => $vehicle->id,
        'status' => TripStatus::Pending,
        'trip_code' => 'TRIP-RT-DISPATCH',
    ]);

    Livewire::test(VehicleDispatchBoard::class)
        ->call('onTripUpdated', [
            'trip_id' => $trip->id,
            'action' => 'updated',
            'vehicle_plate' => '20C-REALTIME',
            'status' => TripStatus::Delivering->value,
        ])
        ->assertSuccessful()
        ->assertHasNoErrors();
});

test('vehicle active_trip and dispatch board prioritizes in-progress trip over next pending trip', function () {
    $vehicle = Vehicle::factory()->create([
        'plate_number' => '29C-PRIORITY',
        'type' => VehicleOwnerType::Company,
        'is_active' => true,
    ]);

    // 1. Chuyến 1: Đang giao (in-progress)
    $runningTrip = Trip::create([
        'vehicle_id' => $vehicle->id,
        'status' => TripStatus::Delivering,
        'trip_code' => 'TRIP-RUNNING-01',
        'started_at' => now(),
    ]);

    // 2. Chuyến 2: Được tạo sau, trạng thái Chờ chạy (pending) có ID lớn hơn
    $pendingTrip = Trip::create([
        'vehicle_id' => $vehicle->id,
        'status' => TripStatus::Pending,
        'trip_code' => 'TRIP-PENDING-02',
    ]);

    expect($pendingTrip->id)->toBeGreaterThan($runningTrip->id);

    // Khi load relation trips (như trên VehicleDispatchBoard)
    $vehicle->load('trips.checkpoints');
    expect($vehicle->active_trip?->id)->toBe($runningTrip->id)
        ->and(VehicleDispatchBoard::getTripStatusLabel($vehicle))->toBe('Đi giao hàng');

    // Chuyển chuyến 1 sang Completed nhưng chưa có checkpoint end (chưa hạ xe/kết ca)
    $runningTrip->update(['status' => TripStatus::Completed]);
    $vehicle->load('trips.checkpoints');
    expect($vehicle->active_trip?->id)->toBe($runningTrip->id)
        ->and(VehicleDispatchBoard::getTripStatusLabel($vehicle))->toBe('Hoàn thành');

    // Khi chuyến 1 chính thức kết thúc (có mốc end)
    $runningTrip->complete(endKm: 15000);
    $vehicle->load('trips.checkpoints');
    expect($vehicle->active_trip?->id)->toBe($pendingTrip->id)
        ->and(VehicleDispatchBoard::getTripStatusLabel($vehicle))->toBe('Chờ chạy');

    // Test nhánh query trực tiếp khi relation trips chưa được eager load
    $freshVehicle = Vehicle::find($vehicle->id);
    expect($freshVehicle->active_trip?->id)->toBe($pendingTrip->id);
});

test('vehicle station resolves from driver station in users table', function () {
    // 1. Xe có tài xế trực tại NBA (Nội Bài) đang chạy chuyến trong ca
    $driverNB = User::factory()->create([
        'name' => 'Tài xế Nội Bài',
        'station' => OnDutyLocation::Nba,
    ]);
    $vNB = Vehicle::factory()->create([
        'plate_number' => '20C-DRIVER-NB',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driverNB->id,
    ]);
    // Khi chưa có chuyến trong ca -> không có tài xế chạy -> '—'
    expect(VehicleDispatchBoard::getDriverStation($vNB))->toBe('—');

    Trip::factory()->create([
        'vehicle_id' => $vNB->id,
        'driver_id' => $driverNB->id,
        'status' => TripStatus::Started,
        'started_at' => now()->subMinutes(15),
    ]);
    $vNB->load('trips.driver');
    expect(VehicleDispatchBoard::getDriverStation($vNB))->toBe('NB');

    // 2. Xe có tài xế trực tại BN (Bắc Ninh) đã hoàn thành chuyến trong ca (Sẵn sàng)
    $driverBN = User::factory()->create([
        'name' => 'Tài xế Bắc Ninh',
        'station' => OnDutyLocation::Bn,
    ]);
    $vBN = Vehicle::factory()->create([
        'plate_number' => '29C-DRIVER-BN',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driverBN->id,
    ]);
    Trip::factory()->create([
        'vehicle_id' => $vBN->id,
        'driver_id' => $driverBN->id,
        'status' => TripStatus::Completed,
        'end_km' => 15000,
        'started_at' => VehicleDispatchBoard::getShiftWindow()[0]->copy()->addMinutes(10),
        'completed_at' => VehicleDispatchBoard::getShiftWindow()[0]->copy()->addMinutes(40),
    ]);
    DriverShift::create([
        'driver_id' => $driverBN->id,
        'shift_type' => ShiftType::Full,
        'start_time' => VehicleDispatchBoard::getShiftWindow()[0],
        'end_time' => null,
    ]);
    $vBN->load('trips.driver');
    expect(VehicleDispatchBoard::getDriverStation($vBN))->toBe('BN');

    // 3. Xe có tài xế đang chạy nhưng cả tài xế và xe đều chưa cấu hình station -> trả về '—'
    $driverNoStation = User::factory()->create([
        'name' => 'Trần Đức Sơn',
        'station' => null,
    ]);
    $vTN = Vehicle::factory()->create([
        'plate_number' => '20H-01836',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driverNoStation->id,
    ]);
    Trip::factory()->create([
        'vehicle_id' => $vTN->id,
        'driver_id' => $driverNoStation->id,
        'status' => TripStatus::Completed,
        'end_km' => 15000,
        'started_at' => VehicleDispatchBoard::getShiftWindow()[0]->copy()->addMinutes(10),
        'completed_at' => VehicleDispatchBoard::getShiftWindow()[0]->copy()->addMinutes(40),
    ]);
    DriverShift::create([
        'driver_id' => $driverNoStation->id,
        'shift_type' => ShiftType::Full,
        'start_time' => VehicleDispatchBoard::getShiftWindow()[0],
        'end_time' => null,
    ]);
    $vTN->load('trips.driver');
    expect(VehicleDispatchBoard::getDriverStation($vTN))->toBe('—');

    // 4. Xe chưa có tài xế chạy trong ca -> Trả về '—'
    $vEmpty = Vehicle::factory()->create([
        'plate_number' => '29C-EMPTY-DRIVER',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => null,
        'even_driver_id' => null,
        'odd_driver_id' => null,
    ]);
    expect(VehicleDispatchBoard::getDriverStation($vEmpty))->toBe('—');
});

test('trip count only counts trips from start to end and excludes pending trips', function () {
    $driver = User::factory()->create(['name' => 'Lái Xe Test Chuyến']);
    $vehicle = Vehicle::factory()->create([
        'plate_number' => '29C-TRIP-TEST',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driver->id,
        'is_active' => true,
    ]);

    // Giả lập thời gian vào 10:00 sáng
    Carbon::setTestNow(Carbon::create(2026, 10, 21, 10, 0, 0));

    // 1. Chuyến đã hoàn thành trong ca (bắt đầu 8:30, xong 9:30) -> PHẢI ĐẾM
    Trip::factory()->create([
        'trip_code' => 'TRIP-COMPLETED-01',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Completed,
        'started_at' => Carbon::create(2026, 10, 21, 8, 30, 0),
        'completed_at' => Carbon::create(2026, 10, 21, 9, 30, 0),
    ]);

    // 2. Chuyến đang giao (bắt đầu 9:45) -> PHẢI ĐẾM
    Trip::factory()->create([
        'trip_code' => 'TRIP-DELIVERING-02',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Delivering,
        'started_at' => Carbon::create(2026, 10, 21, 9, 45, 0),
    ]);

    // 3. Chuyến chờ chạy (Pending) -> KHÔNG ĐƯỢC ĐẾM
    Trip::factory()->create([
        'trip_code' => 'TRIP-PENDING-03',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Pending,
        'created_at' => Carbon::create(2026, 10, 21, 9, 50, 0),
    ]);

    // 4. Chuyến đã huỷ (Cancelled) -> KHÔNG ĐƯỢC ĐẾM
    Trip::factory()->create([
        'trip_code' => 'TRIP-CANCELLED-04',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Cancelled,
        'created_at' => Carbon::create(2026, 10, 21, 9, 0, 0),
    ]);

    // Kiểm tra khi relation chưa load
    expect(VehicleDispatchBoard::getTodayTripsCount($vehicle))->toBe(2);

    // Kiểm tra khi relation đã load (như trên table view)
    $vehicle->load('trips');
    expect(VehicleDispatchBoard::getTodayTripsCount($vehicle))->toBe(2);

    $page = new VehicleDispatchBoard;
    $trips = $page->getTodayTripsForVehicle($vehicle);
    expect($trips)->toHaveCount(3)
        ->and($trips->pluck('trip_code')->all())->toContain('TRIP-COMPLETED-01', 'TRIP-DELIVERING-02', 'TRIP-PENDING-03')
        ->and($trips->pluck('trip_code')->all())->not->toContain('TRIP-CANCELLED-04')
        // Sắp xếp tăng dần theo thời gian (hoàn thành sáng -> đang chạy -> chờ chạy cuối)
        ->and($trips->first()->trip_code)->toBe('TRIP-COMPLETED-01')
        ->and($trips->get(1)->trip_code)->toBe('TRIP-DELIVERING-02')
        ->and($trips->last()->trip_code)->toBe('TRIP-PENDING-03');

    Carbon::setTestNow();
});

test('vehicle dispatch board respects 8am to 8am next day shift window', function () {
    $driver = User::factory()->create(['name' => 'Lái Xe 8h']);
    $vehicle = Vehicle::factory()->create([
        'plate_number' => '29C-SHIFT-8AM',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driver->id,
        'is_active' => true,
    ]);

    // Chuyến A: Hoàn thành lúc 07:30 ngày 21/10 (trước 8h sáng) -> Thuộc ca ngày 20/10
    Trip::factory()->create([
        'trip_code' => 'TRIP-OCT20-NIGHT',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Completed,
        'started_at' => Carbon::create(2026, 10, 21, 5, 0, 0),
        'completed_at' => Carbon::create(2026, 10, 21, 7, 30, 0),
        'end_km' => 1000,
    ]);

    // Chuyến B: Bắt đầu lúc 09:00 ngày 21/10 (sau 8h sáng) -> Thuộc ca ngày 21/10
    Trip::factory()->create([
        'trip_code' => 'TRIP-OCT21-MORNING',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Completed,
        'started_at' => Carbon::create(2026, 10, 21, 9, 0, 0),
        'completed_at' => Carbon::create(2026, 10, 21, 11, 0, 0),
        'end_km' => 1050,
    ]);

    // Chuyến C: Chạy lúc 02:00 rạng sáng ngày 22/10 -> Vẫn thuộc ca ngày 21/10 (vì trước 8h ngày 22)
    Trip::factory()->create([
        'trip_code' => 'TRIP-OCT21-OVERNIGHT',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Completed,
        'started_at' => Carbon::create(2026, 10, 22, 2, 0, 0),
        'completed_at' => Carbon::create(2026, 10, 22, 4, 30, 0),
        'end_km' => 1100,
    ]);

    // Khi test lúc 14:00 ngày 21/10 (ca ngày 21/10 từ 08:00 ngày 21 -> 08:00 ngày 22)
    Carbon::setTestNow(Carbon::create(2026, 10, 21, 14, 0, 0));
    $vehicle->load('trips');
    $page = new VehicleDispatchBoard;
    $tripsAt14h = $page->getTodayTripsForVehicle($vehicle);

    // Không thấy chuyến A (vì kết thúc trước 8h sáng ngày 21/10, thuộc ca 20/10)
    // Thấy chuyến B và C (thuộc ca 21/10)
    expect($tripsAt14h->pluck('trip_code')->all())
        ->not->toContain('TRIP-OCT20-NIGHT')
        ->toContain('TRIP-OCT21-MORNING', 'TRIP-OCT21-OVERNIGHT')
        ->toHaveCount(2);

    expect(VehicleDispatchBoard::getTodayTripsCount($vehicle))->toBe(2);

    // Khi test lúc 06:00 sáng ngày 22/10 (trước 8h sáng -> VẪN là ca ngày 21/10)
    Carbon::setTestNow(Carbon::create(2026, 10, 22, 6, 0, 0));
    $tripsAt6h = $page->getTodayTripsForVehicle($vehicle);
    expect($tripsAt6h->pluck('trip_code')->all())
        ->not->toContain('TRIP-OCT20-NIGHT')
        ->toContain('TRIP-OCT21-MORNING', 'TRIP-OCT21-OVERNIGHT')
        ->toHaveCount(2);

    expect(VehicleDispatchBoard::getTodayTripsCount($vehicle))->toBe(2);

    // Tại 06:00 sáng ngày 22/10 (vẫn trong ca 21/10): Xe chờ tính từ lúc hoàn thành chuyến C (04:30) -> 90 phút (1h 30p)
    $vehicle->load('trips');
    $xeChoAt6h = VehicleDispatchBoard::getXeChoData($vehicle);
    expect($xeChoAt6h['text'])->toBe('1h 30p')
        ->and($xeChoAt6h['minutes'])->toBe(90);

    // Sang 09:00 sáng ngày 22/10 (bước sang ca mới 08:00 22/10 -> 08:00 23/10):
    // Chuyến C (hoàn thành 04:30 sáng) thuộc ca cũ (21/10) nên hiển thị "1 ngày" không chạy và số chuyến = 0
    Carbon::setTestNow(Carbon::create(2026, 10, 22, 9, 0, 0));
    $vehicle->load('trips');
    $xeChoAt9h = VehicleDispatchBoard::getXeChoData($vehicle);
    expect($xeChoAt9h['text'])->toBe('1 ngày')
        ->and(VehicleDispatchBoard::getTodayTripsCount($vehicle))->toBe(0);

    Carbon::setTestNow();
});

test('vehicle dispatch board prioritizes paused trip over pending trip so km report is never hidden', function () {
    $driver = User::factory()->create(['name' => 'Lái Xe Báo Km']);
    $vehicle = Vehicle::factory()->create([
        'plate_number' => '29C-PAUSE-PENDING',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driver->id,
        'is_active' => true,
    ]);

    // 1. Chuyến 1: Đã hoàn thành (có mốc kết thúc), nhưng bị báo sai Km (is_paused = true)
    $completedPausedTrip = Trip::factory()->create([
        'trip_code' => 'TRIP-PAUSED-COMPLETED',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Completed,
        'is_paused' => true,
        'started_at' => now()->subHours(3),
        'completed_at' => now()->subHours(1),
        'end_km' => 12050,
    ]);

    TripKmReport::create([
        'trip_id' => $completedPausedTrip->id,
        'driver_id' => $driver->id,
        'reported_km' => 12000,
        'system_km' => 12050,
        'status' => TripKmReportStatus::Pending,
        'note' => 'Báo sai km sau khi hạ hàng',
    ]);

    // 2. Chuyến 2: Đã được tạo sẵn ở trạng thái Chờ chạy (Pending)
    $nextPendingTrip = Trip::factory()->create([
        'trip_code' => 'TRIP-NEXT-PENDING',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Pending,
    ]);

    $vehicle->load('trips.latestPendingKmReport');

    // Chuyến active_trip PHẢI là chuyến bị pause ($completedPausedTrip), không phải $nextPendingTrip
    expect($vehicle->active_trip?->id)->toBe($completedPausedTrip->id)
        ->and(VehicleDispatchBoard::getTripStatusLabel($vehicle))->toBe('Tạm dừng (Sửa Km)')
        ->and(VehicleDispatchBoard::canClickTripStatus($vehicle))->toBeTrue();

    // Widget phải mở action resolve_km_report cho chuyến bị pause
    $row = dispatchWidgetRowFor($vehicle->plate_number);
    expect($row['statusAction']['name'] ?? null)->toBe('resolve_km_report')
        ->and($row['statusLabel'])->toBe('Tạm dừng (Sửa Km)');
});

test('vehicle dispatch board distinguishes idle vehicle and pending trip with different colors', function () {
    // 1. Xe không có chuyến nào trong ngày (08:00 -> 08:00): trạng thái 'Chờ chạy' (nền xám), tên lái xe '—'
    $idleVehicle = Vehicle::factory()->create([
        'plate_number' => '29C-IDLE-VEHICLE',
        'type' => VehicleOwnerType::Company,
        'status' => VehicleStatus::On,
        'is_active' => true,
    ]);

    expect(VehicleDispatchBoard::getTripStatusLabel($idleVehicle))->toBe('Chờ chạy')
        ->and(VehicleDispatchBoard::getDriverName($idleVehicle))->toBe('—')
        ->and(VehicleDispatchBoard::getXeChoData($idleVehicle)['text'])->toBe('—')
        ->and(VehicleDispatchBoard::getTripStatusBadgeClass($idleVehicle))->toContain('bg-slate-100', 'text-slate-500', 'font-normal');

    // 1b. Xe đã có chuyến hoàn thành trong khung 08:00 -> 08:00 mà chưa có chuyến mới: trạng thái 'Sẵn sàng'
    $readyDriver = User::factory()->create(['name' => 'Lái Xe Sẵn Sàng']);
    $readyVehicle = Vehicle::factory()->create([
        'plate_number' => '29C-READY-VEHICLE',
        'type' => VehicleOwnerType::Company,
        'status' => VehicleStatus::On,
        'is_active' => true,
    ]);
    $completedToday = Trip::factory()->create([
        'trip_code' => 'TRIP-DONE-TODAY',
        'vehicle_id' => $readyVehicle->id,
        'driver_id' => $readyDriver->id,
        'status' => TripStatus::Completed,
        'end_km' => 12000,
        'started_at' => VehicleDispatchBoard::getShiftWindow()[0]->copy()->addMinutes(30),
        'completed_at' => VehicleDispatchBoard::getShiftWindow()[0]->copy()->addHour(),
    ]);
    DriverShift::create([
        'driver_id' => $readyDriver->id,
        'shift_type' => ShiftType::Full,
        'start_time' => VehicleDispatchBoard::getShiftWindow()[0],
        'end_time' => null,
    ]);
    $readyVehicle->load('trips.driver');

    expect(VehicleDispatchBoard::getTripStatusLabel($readyVehicle))->toBe('Sẵn sàng')
        ->and(VehicleDispatchBoard::getDriverName($readyVehicle))->toBe('Lái Xe Sẵn Sàng')
        ->and(VehicleDispatchBoard::getTripStatusBadgeClass($readyVehicle))->toContain('text-emerald-600', 'font-bold')
        ->and(VehicleDispatchBoard::getTripStatusSortPriority($readyVehicle))->toBeGreaterThan(VehicleDispatchBoard::getTripStatusSortPriority($idleVehicle));

    // 2. Xe có chuyến Chờ chạy (Pending)
    $pendingVehicle = Vehicle::factory()->create([
        'plate_number' => '29C-PENDING-VEHICLE',
        'type' => VehicleOwnerType::Company,
        'status' => VehicleStatus::On,
        'is_active' => true,
    ]);

    Trip::factory()->create([
        'trip_code' => 'TRIP-PENDING-ONLY',
        'vehicle_id' => $pendingVehicle->id,
        'status' => TripStatus::Pending,
    ]);

    $pendingVehicle->load('trips');

    expect(VehicleDispatchBoard::getTripStatusLabel($pendingVehicle))->toBe('Chờ chạy')
        ->and(VehicleDispatchBoard::getTripStatusBadgeClass($pendingVehicle))->toContain('bg-indigo-600', 'text-white', 'font-semibold')
        ->and(TripStatus::Pending->getColor())->toBe('purple');
});

test('pending trip keeps Kế hoạch label until its planned loading time passes', function () {
    $this->travelTo(Carbon::parse('2026-12-11 10:00:00'));

    $vehicle = Vehicle::factory()->create(['type' => VehicleOwnerType::Company, 'status' => VehicleStatus::On, 'is_active' => true]);
    $trip = Trip::factory()->create(['vehicle_id' => $vehicle->id, 'status' => TripStatus::Pending]);
    Order::create([
        'order_code' => 'ORD-PLANNED-01',
        'created_by' => User::factory()->create()->id,
        'trip_id' => $trip->id,
        'customer_id' => Customer::create(['code' => 'CUST-PLAN', 'name' => 'Khách kế hoạch', 'is_active' => true])->id,
        'area_id' => Area::create(['code' => 'AREA-PLAN', 'name' => 'Khu vực kế hoạch'])->id,
        'type' => OrderType::Hhhk,
        'status' => OrderStatus::Sent,
        'planned_loading_at' => Carbon::parse('2026-12-11 13:00:00'),
    ]);

    $vehicle->load('trips.orders');

    expect(VehicleDispatchBoard::getTripStatusLabel($vehicle))->toBe('Kế hoạch')
        ->and(VehicleDispatchBoard::getTripStatusBadgeClass($vehicle))->toContain('bg-red-600');

    $this->travelTo(Carbon::parse('2026-12-11 13:05:00'));
    $vehicle->refresh()->load('trips.orders');

    expect(VehicleDispatchBoard::getTripStatusLabel($vehicle))->toBe('Chờ chạy');
});

test('vehicle trip modal displays pending trips and prioritizes in-progress over pending over completed', function () {
    // Ca 08:00 -> 08:00 hôm sau: cố định giờ trong ca để chuyến 08:30-11:00 luôn thuộc ca hiện tại.
    $this->travelTo(Carbon::parse('2026-10-23 14:00:00'));

    $vehicle = Vehicle::factory()->create([
        'plate_number' => '29C-TRIP-ORDER',
        'type' => VehicleOwnerType::Company,
        'is_active' => true,
    ]);

    // 1. Chuyến hoàn thành sáng sớm (08:30)
    $completedTrip = Trip::factory()->create([
        'trip_code' => 'TRIP-COMPLETED-EARLY',
        'vehicle_id' => $vehicle->id,
        'status' => TripStatus::Completed,
        'started_at' => now()->startOfDay()->addHours(8)->addMinutes(30),
        'completed_at' => now()->startOfDay()->addHours(9)->addMinutes(30),
    ]);

    // 2. Chuyến chờ chạy (Pending)
    $pendingTrip = Trip::factory()->create([
        'trip_code' => 'TRIP-PENDING-MIDDAY',
        'vehicle_id' => $vehicle->id,
        'status' => TripStatus::Pending,
        'created_at' => now()->startOfDay()->addHours(10),
    ]);

    // 3. Chuyến đang thực hiện (Delivering)
    $deliveringTrip = Trip::factory()->create([
        'trip_code' => 'TRIP-DELIVERING-NOW',
        'vehicle_id' => $vehicle->id,
        'status' => TripStatus::Delivering,
        'started_at' => now()->startOfDay()->addHours(11),
    ]);

    $page = new VehicleDispatchBoard;
    $trips = $page->getTodayTripsForVehicle($vehicle);

    // Modal phải có đủ 3 chuyến
    expect($trips)->toHaveCount(3)
        // Thứ tự tăng dần theo thời gian: Hoàn thành sớm -> Đang thực hiện -> Chờ chạy cuối
        ->and($trips->get(0)->trip_code)->toBe('TRIP-COMPLETED-EARLY')
        ->and($trips->get(1)->trip_code)->toBe('TRIP-DELIVERING-NOW')
        ->and($trips->get(2)->trip_code)->toBe('TRIP-PENDING-MIDDAY');

    // Số chuyến đếm trên bảng (cột Chuyến) vẫn chỉ đếm các chuyến từ bắt đầu đến kết thúc (loại trừ pending)
    expect(VehicleDispatchBoard::getTodayTripsCount($vehicle))->toBe(2);

    Livewire::test(VehicleDispatchBoard::class)
        ->call('openTripModal', $vehicle->id)
        ->assertDispatched('open-modal', id: 'vehicle-trip-modal')
        ->assertSee('1 đang chạy')
        ->assertSee('1 chờ chạy')
        ->assertSee('1 hoàn thành')
        ->assertSee('Tổng: 3 chuyến');
});

test('vehicle dispatch board counts waiting orders in pending trips correctly and displays column', function () {
    $customer = Customer::create(['code' => 'CUST-WAITING', 'name' => 'Khách Hàng Chờ', 'is_active' => true]);
    $area = Area::create(['code' => 'AREA-WAITING', 'name' => 'Khu Vực Chờ']);
    $vehicle = Vehicle::factory()->create([
        'plate_number' => '29C-WAITING-ORDERS',
        'type' => VehicleOwnerType::Company,
        'is_active' => true,
    ]);

    // 1. Chuyến đã hoàn thành với 2 đơn hàng
    $completedTrip = Trip::factory()->create([
        'vehicle_id' => $vehicle->id,
        'status' => TripStatus::Completed,
        'started_at' => now()->startOfDay()->addHours(8),
        'completed_at' => now()->startOfDay()->addHours(10),
    ]);

    Order::create([
        'order_code' => 'ORD-DONE-01',
        'trip_id' => $completedTrip->id,
        'customer_id' => $customer->id,
        'area_id' => $area->id,
        'status' => OrderStatus::Completed,
        'created_by' => auth()->id(),
    ]);

    // 2. Ba chuyến chờ chạy (Pending), mỗi chuyến 1 đơn: 2 đơn hợp lệ, 1 đơn đã huỷ
    [$pendingTrip, $pendingTrip2, $pendingTrip3] = Trip::factory()->count(3)->create([
        'vehicle_id' => $vehicle->id,
        'status' => TripStatus::Pending,
    ])->all();

    Order::create([
        'order_code' => 'ORD-WAIT-01',
        'trip_id' => $pendingTrip->id,
        'customer_id' => $customer->id,
        'area_id' => $area->id,
        'status' => OrderStatus::Sent,
        'created_by' => auth()->id(),
    ]);

    Order::create([
        'order_code' => 'ORD-WAIT-02',
        'trip_id' => $pendingTrip2->id,
        'customer_id' => $customer->id,
        'area_id' => $area->id,
        'status' => OrderStatus::Assigned,
        'created_by' => auth()->id(),
    ]);

    Order::create([
        'order_code' => 'ORD-CANCELLED-03',
        'trip_id' => $pendingTrip3->id,
        'customer_id' => $customer->id,
        'area_id' => $area->id,
        'status' => OrderStatus::Cancelled,
        'created_by' => auth()->id(),
    ]);

    // Khi relation chưa eager-load
    expect(VehicleDispatchBoard::getWaitingOrdersCount($vehicle))->toBe(2)
        ->and(VehicleDispatchBoard::getTodayTripsCount($vehicle))->toBe(1);

    // Khi relation đã eager-load (như trên bảng điều phối)
    $vehicle->load('trips.orders');
    expect(VehicleDispatchBoard::getWaitingOrdersCount($vehicle))->toBe(2)
        ->and(VehicleDispatchBoard::getTodayTripsCount($vehicle))->toBe(1);

    // Kiểm tra trên giao diện component hiển thị cột Đơn chờ và số lượng 2
    expect(dispatchWidgetConfiguration()['columns'])->toContain('Đơn chờ')
        ->and(dispatchWidgetRowFor('29C-WAITING-ORDERS')['waitingOrders'])->toBe(2);
});

test('vehicle dispatch board only shows shift label when driver has an open active shift from app login', function () {
    $driver = User::factory()->create([
        'name' => 'Lái Xe Ca App',
        'work_shift' => DriverWorkShift::Even, // Hồ sơ ca chẵn
    ]);

    $vehicle = Vehicle::factory()->create([
        'plate_number' => '29C-SHIFT-APP',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driver->id,
        'is_active' => true,
    ]);

    // 1. Khi xe chưa có chuyến nào trong ca hôm nay -> Tên lái xe và Ca đều là '—' kể cả khi tài xế mở ca
    $activeShift = DriverShift::create([
        'driver_id' => $driver->id,
        'shift_type' => ShiftType::MorningHalf,
        'start_time' => now()->subHour(),
        'end_time' => null,
    ]);

    $vehicle->load('driver.driverShifts', 'trips');
    expect(VehicleDispatchBoard::getDriverName($vehicle))->toBe('—')
        ->and(VehicleDispatchBoard::getShiftLabel($vehicle))->toBe('—');

    // 2. Khi tài xế thực tế chạy chuyến trên xe này trong ca hôm nay -> Hiển thị tên tài xế và ca
    Trip::factory()->create([
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Started,
        'started_at' => now()->subMinutes(30),
    ]);

    $vehicle->load('trips.driver.driverShifts');
    expect(VehicleDispatchBoard::getDriverName($vehicle))->toBe('Lái Xe Ca App')
        ->and(VehicleDispatchBoard::getShiftLabel($vehicle))->toBe('X/2');

    // Cập nhật sang ca đêm
    $activeShift->update(['shift_type' => ShiftType::NightHalf]);
    $vehicle->load('trips.driver.driverShifts');
    expect(VehicleDispatchBoard::getShiftLabel($vehicle))->toBe('Y/2');

    // Cập nhật sang ca cả ngày
    $activeShift->update(['shift_type' => ShiftType::Full]);
    $vehicle->load('trips.driver.driverShifts');
    expect(VehicleDispatchBoard::getShiftLabel($vehicle))->toBe('X');
});

test('snapshot monthly vehicle km is scheduled at 12:00 on the 23rd', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains($event->command ?? '', 'vehicles:snapshot-monthly-km'));

    expect($event?->expression)->toBe('0 12 23 * *');
});

test('current km cycle is recorded daily after the closing job', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains($event->command ?? '', 'vehicles:record-km-cycle'));

    expect($event?->expression)->toBe('10 12 * * *');
});

test('snapshot monthly vehicle km command copies current mileage to monthly_start_km and defers active trips to next month', function () {
    $vehicle1 = Vehicle::factory()->create([
        'plate_number' => '29C-SNAP-1',
        'type' => VehicleOwnerType::Company,
        'current_mileage' => 15000,
        'monthly_start_km' => null,
    ]);

    $vehicle2 = Vehicle::factory()->create([
        'plate_number' => '29C-SNAP-2',
        'type' => VehicleOwnerType::Rent,
        'current_mileage' => 45200,
        'monthly_start_km' => 40000,
    ]);

    Trip::factory()->create([
        'vehicle_id' => $vehicle2->id,
        'status' => TripStatus::Started,
        'start_km' => 45000,
        'completed_at' => null,
    ]);

    // Chạy command snapshot
    $this->artisan('vehicles:snapshot-monthly-km')
        ->assertSuccessful();

    // Xe 1 không có chuyến đang chạy -> chốt theo current_mileage
    expect($vehicle1->fresh()->monthly_start_km)->toEqual(15000.00)
        // Xe 2 đang chạy chuyến -> mốc tháng mới lấy start_km = 45000 để toàn bộ chuyến tính sang tháng sau
        ->and($vehicle2->fresh()->monthly_start_km)->toEqual(45000.00);
});

test('vehicle dispatch board calculates km over and highlights background based on thresholds', function () {
    // 1. Xe chưa có monthly_start_km (chưa từng chốt ngày 23 và không có mốc)
    $vehicleNoStart = Vehicle::factory()->create([
        'plate_number' => '29C-KM-NONE',
        'owner' => 'HMA',
        'type' => VehicleOwnerType::Company,
        'current_mileage' => 10000,
        'status' => VehicleStatus::On,
        'is_active' => true,
    ]);
    $vehicleNoStart->monthly_start_km = null;
    $vehicleNoStart->saveQuietly();

    $dataNone = VehicleDispatchBoard::getKmOverData($vehicleNoStart);
    expect($dataNone['text'])->toBe('—')
        ->and($dataNone['status'])->toBe('none')
        ->and($dataNone['cellClass'])->toContain('text-gray-400');

    // 2. Xe chạy bình thường (delta = 1500 < 2600)
    $vehicleNormal = Vehicle::factory()->create([
        'plate_number' => '29C-KM-NORMAL',
        'owner' => 'HMA',
        'type' => VehicleOwnerType::Company,
        'current_mileage' => 11500,
        'monthly_start_km' => 10000,
        'status' => VehicleStatus::On,
        'is_active' => true,
    ]);

    $dataNormal = VehicleDispatchBoard::getKmOverData($vehicleNormal);
    expect($dataNormal['text'])->toBe('1.500')
        ->and($dataNormal['status'])->toBe('normal')
        ->and($dataNormal['fillPercent'])->toBe(50)
        ->and($dataNormal['cellClass'])->not->toContain('bg-orange-400')
        ->and($dataNormal['cellClass'])->not->toContain('bg-rose-500');

    // 3. Xe sắp đến hạn mức (delta = 2800: đúng ngưỡng >= 2800 và < 3000) -> Tô cam
    $vehicleWarning = Vehicle::factory()->create([
        'plate_number' => '29C-KM-WARN',
        'owner' => 'HMA',
        'type' => VehicleOwnerType::Company,
        'current_mileage' => 12800,
        'monthly_start_km' => 10000,
        'status' => VehicleStatus::On,
        'is_active' => true,
    ]);

    $dataWarn = VehicleDispatchBoard::getKmOverData($vehicleWarning);
    expect($dataWarn['text'])->toBe('2.800')
        ->and($dataWarn['status'])->toBe('warning')
        ->and($dataWarn['cellClass'])->toContain('bg-orange-400')
        ->and($dataWarn['cellClass'])->toContain('km-over-cell');

    // 4. Xe từ 3000 trở lên (delta = 3120 >= 3000) -> Tô đỏ
    $vehicleDanger = Vehicle::factory()->create([
        'plate_number' => '29C-KM-DANGER',
        'owner' => 'HMA',
        'type' => VehicleOwnerType::Company,
        'current_mileage' => 13120,
        'monthly_start_km' => 10000,
        'status' => VehicleStatus::On,
        'is_active' => true,
    ]);

    $dataDanger = VehicleDispatchBoard::getKmOverData($vehicleDanger);
    expect($dataDanger['text'])->toBe('3.120')
        ->and($dataDanger['status'])->toBe('danger')
        ->and($dataDanger['cellClass'])->toContain('bg-rose-500')
        ->and($dataDanger['cellClass'])->toContain('text-white')
        ->and($dataDanger['cellClass'])->toContain('km-over-cell');

    // Kiểm tra trên widget (đã tải dữ liệu) có render đúng màu vàng và đỏ
    Livewire::test(VehicleDispatchTable::class, ['isReady' => true])
        ->assertStatus(200)
        ->assertSee('29C-KM-WARN')
        ->assertSee('2.800')
        ->assertSee('bg-orange-400')
        ->assertSee('29C-KM-DANGER')
        ->assertSee('3.120')
        ->assertSee('bg-rose-500');

    expect(dispatchWidgetRowFor('29C-KM-NORMAL')['kmOverFill'])->toBe(50)
        ->and(dispatchWidgetRowFor('29C-KM-WARN')['kmOverClass'])->toContain('bg-orange-400');
});

test('vehicle dispatch board renders loading overlay and spam click protection for modals', function () {
    $vehicle = Vehicle::factory()->create([
        'plate_number' => '29C-MODAL-TEST',
        'type' => VehicleOwnerType::Company,
        'is_active' => true,
    ]);

    Livewire::test(VehicleDispatchBoard::class)
        ->assertStatus(200)
        ->assertSee('wire:loading', false)
        ->assertSee('wire:target="openTripModal, openGpsModal, openDriverSwapModal, submitDriverSwap, openStatusAction"', false)
        ->assertSee('Đang tải dữ liệu...')
        ->assertSee('Vui lòng đợi trong giây lát')
        ->call('openGpsModal', $vehicle->id)
        ->assertDispatched('open-modal', id: 'vehicle-gps-modal')
        ->call('openTripModal', $vehicle->id)
        ->assertDispatched('open-modal', id: 'vehicle-trip-modal');
});

test('resolveStationFromGps accurately resolves station from address and coordinates', function () {
    // 1. Theo địa chỉ
    $vTN = Vehicle::factory()->create(['gps_address' => 'KCN Yên Bình, Phổ Yên, Thái Nguyên']);
    expect(VehicleDispatchBoard::resolveStationFromGps($vTN))->toBe('TN');

    $vBN = Vehicle::factory()->create(['gps_address' => 'KCN Yên Phong, Bắc Ninh']);
    expect(VehicleDispatchBoard::resolveStationFromGps($vBN))->toBe('BN');

    $vNB = Vehicle::factory()->create(['gps_address' => 'Sân bay Quốc tế Nội Bài, Sóc Sơn, Hà Nội']);
    expect(VehicleDispatchBoard::resolveStationFromGps($vNB))->toBe('NB');

    $vProv = Vehicle::factory()->create(['gps_address' => 'KCN Tràng Duệ, An Dương, Hải Phòng']);
    expect(VehicleDispatchBoard::resolveStationFromGps($vProv))->toBe('Province');

    // 2. Theo toạ độ GPS khi không có địa chỉ
    $vCoordTN = Vehicle::factory()->create([
        'gps_address' => null,
        'gps_lat' => 21.50,
        'gps_lng' => 105.80,
    ]);
    expect(VehicleDispatchBoard::resolveStationFromGps($vCoordTN))->toBe('TN');

    $vCoordBN = Vehicle::factory()->create([
        'gps_address' => null,
        'gps_lat' => 21.20,
        'gps_lng' => 106.05,
    ]);
    expect(VehicleDispatchBoard::resolveStationFromGps($vCoordBN))->toBe('BN');

    $vCoordNB = Vehicle::factory()->create([
        'gps_address' => null,
        'gps_lat' => 21.22,
        'gps_lng' => 105.80,
    ]);
    expect(VehicleDispatchBoard::resolveStationFromGps($vCoordNB))->toBe('NB');

    $vCoordProv = Vehicle::factory()->create([
        'gps_address' => null,
        'gps_lat' => 20.85,
        'gps_lng' => 106.68,
    ]);
    expect(VehicleDispatchBoard::resolveStationFromGps($vCoordProv))->toBe('Province');

    // 3. Không có dữ liệu GPS
    $vNoGps = Vehicle::factory()->create([
        'gps_address' => null,
        'gps_lat' => null,
        'gps_lng' => null,
    ]);
    expect(VehicleDispatchBoard::resolveStationFromGps($vNoGps))->toBeNull();
});

test('vehicle location group priority: destination first, GPS second, driver station third', function () {
    $driverNB = User::factory()->create([
        'name' => 'Lái xe trực NBA',
        'station' => OnDutyLocation::Nba,
    ]);

    // Case 1: Xe có tài xế trực tại NBA, xe đang đỗ ở Hà Nội (GPS = NB),
    // NHƯNG có chuyến đang chạy đến Bắc Ninh -> Phải gom vào nhóm 'BN' theo Ưu tiên 1 (Điểm đến của chuyến)
    $locBN = Location::create([
        'code' => 'ALSB',
        'name' => 'Kho ALSB Bắc Ninh',
        'address' => 'KCN Yên Phong, Bắc Ninh',
    ]);
    $vWithTrip = Vehicle::factory()->create([
        'plate_number' => '29C-TRIP-DEST-BN',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driverNB->id,
        'gps_address' => 'Sóc Sơn, Hà Nội',
        'is_active' => true,
    ]);

    $trip = Trip::factory()->create([
        'vehicle_id' => $vWithTrip->id,
        'driver_id' => $driverNB->id,
        'status' => TripStatus::Delivering,
        'started_at' => now()->subHour(),
        'end_location_id' => $locBN->id,
    ]);

    $vWithTrip->load('trips.orders.deliveryPoints.location.area', 'trips.endLocation.area');

    // Ưu tiên 1: Điểm đến của chuyến là Bắc Ninh (BN)
    expect(VehicleDispatchBoard::resolveVehicleLocationGroup($vWithTrip))->toBe('BN')
        // Nhưng cột Trực vẫn là NB theo tài xế
        ->and(VehicleDispatchBoard::getDriverStation($vWithTrip))->toBe('NB');

    // Case 2: Xe chưa có điểm đến (xe chờ/không có chuyến), nhưng có GPS ở Thái Nguyên -> Phải gom vào 'TN' theo Ưu tiên 2 (GPS)
    $vWithGps = Vehicle::factory()->create([
        'plate_number' => '29C-WAIT-TN',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driverNB->id,
        'gps_address' => 'KCN Yên Bình, Phổ Yên, Thái Nguyên',
        'is_active' => true,
    ]);

    expect(VehicleDispatchBoard::resolveVehicleLocationGroup($vWithGps))->toBe('TN')
        // Không có lái xe chạy trong ca -> cột Trực hiển thị '—' (commit 23102091 / dc5b1cb7)
        ->and(VehicleDispatchBoard::getDriverStation($vWithGps))->toBe('—');

    // Case 3: Xe không có chuyến, mất GPS -> Fallback theo điểm trực của tài xế (NB)
    $vFallbackStation = Vehicle::factory()->create([
        'plate_number' => '20C-FALLBACK',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driverNB->id,
        'gps_address' => null,
        'gps_lat' => null,
        'gps_lng' => null,
        'is_active' => true,
    ]);

    expect(VehicleDispatchBoard::resolveVehicleLocationGroup($vFallbackStation))->toBe('NB');
});

test('getGroupedVehicles groups vehicles by location destination/GPS while maintaining driver station', function () {
    $driverNB = User::factory()->create(['name' => 'Lái Xe NBA', 'station' => OnDutyLocation::Nba]);
    $driverBN = User::factory()->create(['name' => 'Lái Xe BN', 'station' => OnDutyLocation::Bn]);

    // Xe 1: Tài xế BN, không chạy chuyến trong ca, GPS ở Thái Nguyên -> Group TN, Cột Trực: '—'
    $v1 = Vehicle::factory()->create([
        'plate_number' => '99C-GPS-TN',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driverBN->id,
        'gps_address' => 'Sông Công, Thái Nguyên',
        'is_active' => true,
    ]);

    // Xe 2: Tài xế NB, nhưng có chuyến đến Bắc Ninh -> Group BN, Cột Trực: NB
    $locBN = Location::create([
        'code' => 'SEV',
        'name' => 'SEV Bắc Ninh',
        'address' => 'Yên Phong, Bắc Ninh',
    ]);
    $v2 = Vehicle::factory()->create([
        'plate_number' => '29C-TRIP-BN',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driverNB->id,
        'gps_address' => 'Nội Bài, Hà Nội',
        'is_active' => true,
    ]);
    Trip::factory()->create([
        'vehicle_id' => $v2->id,
        'driver_id' => $driverNB->id,
        'status' => TripStatus::Delivering,
        'started_at' => now()->subMinutes(30),
        'end_location_id' => $locBN->id,
    ]);

    $board = new VehicleDispatchBoard;
    $grouped = $board->getGroupedVehicles();

    expect(isset($grouped['TN']))->toBeTrue()
        ->and($grouped['TN']['vehicles']->pluck('plate_number')->all())->toContain('99C-GPS-TN')
        ->and(isset($grouped['BN']))->toBeTrue()
        ->and($grouped['BN']['vehicles']->pluck('plate_number')->all())->toContain('29C-TRIP-BN')
        ->and(VehicleDispatchBoard::getDriverStation($v1))->toBe('—')
        ->and(VehicleDispatchBoard::getDriverStation($v2))->toBe('NB');
});

test('vehicle with completed past trip is grouped by current GPS location when currently idle', function () {
    $driver = User::factory()->create(['name' => 'Đinh Văn Thanh', 'station' => OnDutyLocation::Bn]);

    // Xe 20C-08846: Chuyến trước đã completed ở Nội Bài, nhưng hiện tại là xe chờ và GPS ở Tam Đa, Bắc Ninh
    $locNB = Location::create([
        'code' => 'ACSV',
        'name' => 'Kho ACSV Nội Bài',
        'address' => 'Sân bay Nội Bài, Sóc Sơn, Hà Nội',
    ]);

    $vehicle = Vehicle::factory()->create([
        'plate_number' => '20C08846',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driver->id,
        'gps_address' => 'Bắc Ninh, Tam Đa, Bắc Ninh, Việt Nam',
        'gps_lat' => 21.194458,
        'gps_lng' => 106.010436,
        'is_active' => true,
    ]);

    // Chuyến đã hoàn thành
    Trip::factory()->create([
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Completed,
        'started_at' => now()->subHours(5),
        'completed_at' => now()->subHours(2),
        'end_location_id' => $locNB->id,
    ]);

    $board = new VehicleDispatchBoard;
    $grouped = $board->getGroupedVehicles();

    // Xe không có chuyến đang chạy -> Phải thuộc nhóm BN theo GPS Tam Đa, Bắc Ninh chứ KHÔNG PHẢI nhóm NB!
    expect(VehicleDispatchBoard::resolveVehicleLocationGroup($vehicle))->toBe('BN')
        ->and(isset($grouped['BN']))->toBeTrue()
        ->and($grouped['BN']['vehicles']->pluck('plate_number')->all())->toContain('20C08846');
});

test('getGroupedVehicles sorts vehicles by status priority within each location group by default', function () {
    $driver = User::factory()->create(['name' => 'Lái Xe BN', 'station' => OnDutyLocation::Bn]);

    $locBN = Location::create([
        'code' => 'SEV-SORT',
        'name' => 'SEV Bắc Ninh Sort',
        'address' => 'Yên Phong, Bắc Ninh',
    ]);

    // Xe 1: Đang giao (Delivering - Priority 6), BSX nhỏ nhất
    $vDelivering = Vehicle::factory()->create([
        'plate_number' => '20C-00001',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driver->id,
        'gps_address' => 'Bắc Ninh',
        'is_active' => true,
    ]);
    Trip::factory()->create([
        'vehicle_id' => $vDelivering->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Delivering,
        'started_at' => now()->subMinutes(30),
        'end_location_id' => $locBN->id,
    ]);

    // Xe 2: Chờ chạy (Pending - Priority 3)
    $vPending = Vehicle::factory()->create([
        'plate_number' => '20C-00002',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driver->id,
        'gps_address' => 'Bắc Ninh',
        'is_active' => true,
    ]);
    Trip::factory()->create([
        'vehicle_id' => $vPending->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Pending,
        'started_at' => null,
        'end_location_id' => $locBN->id,
    ]);

    // Xe 3: Xe chờ (No trip - Priority 2), BSX 20C-00003
    $vWaitingB = Vehicle::factory()->create([
        'plate_number' => '20C-00004',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driver->id,
        'gps_address' => 'Bắc Ninh',
        'is_active' => true,
    ]);

    // Xe 4: Xe chờ (No trip - Priority 2), BSX 20C-00003
    $vWaitingA = Vehicle::factory()->create([
        'plate_number' => '20C-00003',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driver->id,
        'gps_address' => 'Bắc Ninh',
        'is_active' => true,
    ]);

    $board = new VehicleDispatchBoard;
    $grouped = $board->getGroupedVehicles();

    expect(isset($grouped['BN']))->toBeTrue();

    // Mặc định sắp xếp status giảm dần (priority lớn trước), cùng priority thì theo BSX tăng dần
    expect($grouped['BN']['vehicles']->pluck('plate_number')->all())->toBe([
        '20C-00001',
        '20C-00002',
        '20C-00003',
        '20C-00004',
    ]);

    $board->sortDirection = 'asc';

    expect($board->getGroupedVehicles()['BN']['vehicles']->pluck('plate_number')->all())->toBe([
        '20C-00003',
        '20C-00004',
        '20C-00002',
        '20C-00001',
    ]);
});

test('VehicleDispatchBoard sortTable toggles sorting between status and plate_number', function () {
    $component = Livewire::test(VehicleDispatchBoard::class);

    // Mặc định sortBy là status, sortDirection là desc
    expect($component->get('sortBy'))->toBe('status')
        ->and($component->get('sortDirection'))->toBe('desc');

    // Bấm sort BSX
    $component->call('sortTable', 'plate_number');
    expect($component->get('sortBy'))->toBe('plate_number')
        ->and($component->get('sortDirection'))->toBe('asc');

    // Bấm sort BSX lần 2 -> desc
    $component->call('sortTable', 'plate_number');
    expect($component->get('sortBy'))->toBe('plate_number')
        ->and($component->get('sortDirection'))->toBe('desc');

    // Bấm sort status -> status asc
    $component->call('sortTable', 'status');
    expect($component->get('sortBy'))->toBe('status')
        ->and($component->get('sortDirection'))->toBe('asc');
});

test('alert level boundaries for speed and km over', function (float $value, float $light, float $orange, float $red, ?string $expected) {
    expect(VehicleDispatchBoard::getAlertLevel($value, $light, $orange, $red))->toBe($expected);
})->with([
    'speed 54.9' => [54.9, 55, 60, 65, null],
    'speed 55' => [55, 55, 60, 65, 'light'],
    'speed 59.9' => [59.9, 55, 60, 65, 'light'],
    'speed 60' => [60, 55, 60, 65, 'orange'],
    'speed 65' => [65, 55, 60, 65, 'red'],
    'km 2599' => [2599, 2600, 2800, 3000, null],
    'km 2600' => [2600, 2600, 2800, 3000, 'light'],
    'km 2800' => [2800, 2600, 2800, 3000, 'orange'],
    'km 2999' => [2999, 2600, 2800, 3000, 'orange'],
    'km 3000' => [3000, 2600, 2800, 3000, 'red'],
]);

test('km over only applies to company vehicles not owned by ASGT', function () {
    $asgt = Vehicle::factory()->create([
        'plate_number' => '20C-ASGT-KM',
        'owner' => 'ASGT',
        'type' => VehicleOwnerType::Company,
        'current_mileage' => 13500,
        'monthly_start_km' => 10000,
        'status' => VehicleStatus::On,
        'is_active' => true,
    ]);

    $otherCompany = Vehicle::factory()->create([
        'plate_number' => '20C-CLS-KM',
        'owner' => 'CLS',
        'type' => VehicleOwnerType::Company,
        'current_mileage' => 13500,
        'monthly_start_km' => 10000,
        'status' => VehicleStatus::On,
        'is_active' => true,
    ]);

    $rented = Vehicle::factory()->create([
        'plate_number' => '20C-RENT-KM',
        'owner' => 'ACE',
        'type' => VehicleOwnerType::Rent,
        'current_mileage' => 13500,
        'monthly_start_km' => 10000,
        'status' => VehicleStatus::On,
        'is_active' => true,
    ]);

    $asgtData = VehicleDispatchBoard::getKmOverData($asgt);
    expect($asgtData['text'])->toBe('—')
        ->and($asgtData['status'])->toBe('none')
        ->and($asgtData['fillPercent'])->toBe(0)
        ->and($asgtData['cellClass'])->toContain('text-gray-400');

    expect(VehicleDispatchBoard::getKmOverData($otherCompany)['text'])->toBe('3.500')
        ->and(VehicleDispatchBoard::getKmOverData($rented)['text'])->toBe('—');
});

test('speed and km over cells use the alert colors', function () {
    $speeding = Vehicle::factory()->create(['gps_speed' => 64.6]);
    $slow = Vehicle::factory()->create(['gps_speed' => 54.4]);
    $nearLimit = Vehicle::factory()->create(['owner' => 'HMA', 'current_mileage' => 12600, 'monthly_start_km' => 10000]);

    expect(VehicleDispatchBoard::getSpeedAlertClass($speeding))->toContain('bg-rose-500')
        ->and(VehicleDispatchBoard::getSpeedAlertClass($slow))->toBe('')
        ->and(VehicleDispatchBoard::getKmOverData($nearLimit)['status'])->toBe('notice')
        ->and(VehicleDispatchBoard::getKmOverData($nearLimit)['cellClass'])->toContain('bg-yellow-100');
});

test('idle engine turns red only after more than 20 minutes', function () {
    $this->travelTo(Carbon::parse('2026-10-23 10:00:00'));

    expect(VehicleDispatchBoard::isIdleEngineOverdue(null))->toBeFalse()
        ->and(VehicleDispatchBoard::isIdleEngineOverdue(now()->subMinutes(20)))->toBeFalse()
        ->and(VehicleDispatchBoard::isIdleEngineOverdue(now()->subMinutes(20)->subSecond()))->toBeTrue();
});

test('gps sync tracks how long a vehicle idles with engine on', function () {
    config(['services.eup.base_url' => 'http://eup.test']);
    $vehicle = Vehicle::factory()->create(['plate_number' => '29C-IDLE', 'gps_speed' => 0, 'car_status' => 2]);
    $lost = Vehicle::factory()->create(['car_status' => 5]);
    $gpsItem = fn (int $carStatus, int $speed, string $at) => ['result' => [
        ['VehicleNo' => '29C-IDLE', 'Speed' => $speed, 'CarStatus' => $carStatus, 'OperateDate' => $at],
    ]];
    Http::fake(['*' => Http::sequence()
        ->push($gpsItem(10, 0, '2026-10-23 10:00:00'))
        ->push($gpsItem(10, 0, '2026-10-23 10:15:00'))
        ->push($gpsItem(0, 30, '2026-10-23 10:22:00'))]);

    app(EupGpsService::class)->sync();
    app(EupGpsService::class)->sync();

    expect($vehicle->fresh()->idle_engine_since?->format('H:i'))->toBe('10:00');

    // Xoá cache (ví dụ khi deploy) không được làm mất mốc bắt đầu.
    Cache::flush();
    expect($vehicle->fresh()->idle_engine_since?->format('H:i'))->toBe('10:00');

    $this->travelTo(Carbon::parse('2026-10-23 10:21:00'));
    expect(VehicleDispatchBoard::getMovementStatusColor($vehicle->fresh()))->toBe('danger')
        ->and(VehicleDispatchBoard::getMovementStatusColor($lost))->toBe('danger');

    app(EupGpsService::class)->sync();

    expect($vehicle->fresh()->idle_engine_since)->toBeNull();
});

test('geo check column summarises wrong-location checkpoints of the current shift trips', function () {
    $driver = User::factory()->create();
    $vehicle = Vehicle::factory()->create();
    $trip = Trip::factory()->create([
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Delivering,
        'started_at' => now(),
    ]);
    TripCheckpoint::create([
        'trip_id' => $trip->id,
        'checkpoint_type' => CheckpointType::ArrivedPickup,
        'occurred_at' => now()->setTime(8, 15),
        'vehicle_geo_status' => GeoCheckStatus::Valid,
        'location_geo_status' => GeoCheckStatus::OutOfRange,
        'location_distance_m' => 1250,
    ]);
    TripCheckpoint::create([
        'trip_id' => $trip->id,
        'checkpoint_type' => CheckpointType::LeftPickup,
        'occurred_at' => now()->setTime(8, 40),
        'vehicle_geo_status' => GeoCheckStatus::Valid,
        'location_geo_status' => GeoCheckStatus::Valid,
    ]);

    $data = VehicleDispatchBoard::getGeoCheckData($vehicle->fresh());

    expect($data['wrong'])->toBe(1)
        ->and($data['checked'])->toBe(2)
        ->and($data['label'])->toBe('1 sai')
        ->and($data['tooltip'])->toContain('Xe cách điểm 1.250 m');
});

test('geo check column shows ok when all checked checkpoints are valid and dash without data', function () {
    $driver = User::factory()->create();
    $checkedVehicle = Vehicle::factory()->create();
    $trip = Trip::factory()->create([
        'vehicle_id' => $checkedVehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Started,
        'started_at' => now(),
    ]);
    TripCheckpoint::create([
        'trip_id' => $trip->id,
        'checkpoint_type' => CheckpointType::Started,
        'occurred_at' => now(),
        'vehicle_geo_status' => GeoCheckStatus::Valid,
        'location_geo_status' => GeoCheckStatus::Skipped,
    ]);

    expect(VehicleDispatchBoard::getGeoCheckData($checkedVehicle->fresh())['label'])->toBe('Đúng')
        ->and(VehicleDispatchBoard::getGeoCheckData(Vehicle::factory()->create())['label'])->toBe('—');
});

test('status cell colours the whole cell like the trip status column', function () {
    $running = Vehicle::factory()->create(['gps_speed' => 40, 'car_status' => 0]);
    $stopped = Vehicle::factory()->create(['gps_speed' => 0, 'car_status' => 2, 'last_gps_update' => now()]);
    $lost = Vehicle::factory()->create(['gps_speed' => 0, 'car_status' => 5]);

    expect(VehicleDispatchBoard::getMovementStatusText($running))->toBe('Đang chạy')
        ->and(VehicleDispatchBoard::getMovementStatusCellClass($running))->toContain('bg-emerald-600')
        ->and(VehicleDispatchBoard::getMovementStatusText($stopped))->toBe('Xe dừng')
        ->and(VehicleDispatchBoard::getMovementStatusCellClass($stopped))->toContain('bg-slate-100')
        ->and(VehicleDispatchBoard::getMovementStatusCellClass($lost))->toContain('bg-rose-600');
});

test('idle engine status shows minutes and turns red after 20 minutes', function () {
    $this->travelTo(Carbon::parse('2026-10-23 10:00:00'));
    $vehicle = Vehicle::factory()->create(['gps_speed' => 0, 'car_status' => 10, 'last_gps_update' => now()]);
    $idleSince = fn (int $minutes) => $vehicle->update(['idle_engine_since' => now()->subMinutes($minutes)]);

    $idleSince(12);
    expect(VehicleDispatchBoard::getMovementStatusText($vehicle))->toBe("Ko tắt máy · 12'")
        ->and(VehicleDispatchBoard::getMovementStatusCellClass($vehicle))->toContain('bg-orange-500')
        ->and(VehicleDispatchBoard::getMovementStatusTooltip($vehicle))->toBe('Dừng không tắt máy từ 09:48');

    $idleSince(35);
    expect(VehicleDispatchBoard::getMovementStatusText($vehicle))->toBe("Ko tắt máy · 35'")
        ->and(VehicleDispatchBoard::getMovementStatusCellClass($vehicle))->toContain('bg-rose-600');

    $idleSince(65);
    expect(VehicleDispatchBoard::getMovementStatusText($vehicle))->toBe("Ko tắt máy · 1h05'");

    $vehicle->update(['idle_engine_since' => null]);
    expect(VehicleDispatchBoard::getMovementStatusText($vehicle))->toBe('Ko tắt máy')
        ->and(VehicleDispatchBoard::getMovementStatusTooltip($vehicle))->toBeNull();
});

test('dispatch board shows a refresh countdown driven by a single timer', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test(VehicleDispatchBoard::class)->assertOk();

    expect(dispatchWidgetConfiguration()['refreshSeconds'])->toBe(VehicleDispatchBoard::REFRESH_SECONDS);
});

test('dispatch board shows the new trip status right after a TripUpdated event', function () {
    $driver = User::factory()->create();
    $vehicle = Vehicle::factory()->create(['plate_number' => '20C-LIVE', 'type' => VehicleOwnerType::Company, 'is_active' => true]);
    $trip = Trip::create([
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Started,
        'started_at' => now(),
        'trip_code' => 'TRIP-LIVE',
    ]);

    expect(dispatchWidgetRowFor('20C-LIVE')['statusLabel'])->toBe(TripStatus::Started->getLabel());

    $trip->update(['status' => TripStatus::ArrivedPickup]);

    Livewire::test(VehicleDispatchBoard::class)
        ->call('onTripUpdated', ['trip_id' => $trip->id, 'action' => 'updated'])
        ->assertOk();

    expect(dispatchWidgetRowFor('20C-LIVE')['statusLabel'])->toBe(TripStatus::ArrivedPickup->getLabel());
});

test('dispatch widget first renders the table frame without vehicles, then loads data once ready', function () {
    Vehicle::factory()->create([
        'plate_number' => '20C-DEFER',
        'type' => VehicleOwnerType::Company,
        'is_active' => true,
    ]);

    $widget = Livewire::test(VehicleDispatchTable::class);

    $pending = $widget->instance()->getRendererConfiguration();
    expect($pending)->toMatchArray(['loaded' => false, 'groups' => [], 'totalVehicles' => 0])
        ->and($pending['columns'])->toContain('BSX');
    $widget->assertDontSee('20C-DEFER');

    $widget->set('isReady', true)->assertSee('20C-DEFER');
    expect($widget->instance()->getRendererConfiguration()['loaded'])->toBeTrue();
});

test('dispatch board renames menu to Kiem soat and embeds Tong hop ca truc lai xe tab', function () {
    Role::firstOrCreate(['name' => 'driver', 'guard_name' => 'web']);

    $driverBN = User::factory()->create([
        'name' => 'Tài xế Ca Trực BN',
        'station' => OnDutyLocation::Bn,
        'is_active' => true,
    ]);
    $driverBN->assignRole('driver');

    $vehicle = Vehicle::factory()->create([
        'plate_number' => '99C-DUTY-01',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driverBN->id,
        'is_active' => true,
    ]);

    // Giả lập ca trực từ hôm qua không tự động thoát (start_time hôm qua, end_time = null, có km cũ của hôm qua)
    $unclosedShift = DriverShift::create([
        'driver_id' => $driverBN->id,
        'shift_type' => ShiftType::Full,
        'start_time' => now()->subDays(2),
        'end_time' => null,
        'total_km' => 999.0,
        'total_km_loaded' => 888.0,
        'total_km_empty' => 111.0,
    ]);

    // Chuyến cũ của hôm qua -> KHÔNG được tính vào Tổng hợp ca trực lái xe hôm nay
    Trip::factory()->create([
        'trip_code' => 'TRIP-DUTY-YESTERDAY',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driverBN->id,
        'shift_id' => $unclosedShift->id,
        'status' => TripStatus::Completed,
        'started_at' => now()->subDays(2)->setTime(10, 0),
        'completed_at' => now()->subDays(2)->setTime(12, 0),
        'total_km' => 500.0,
        'total_km_loaded' => 400.0,
        'total_km_empty' => 100.0,
    ]);

    // Chuyến chạy trong khung 08:00 sáng hôm nay -> 08:00 sáng hôm sau -> ĐƯỢC tính
    Trip::factory()->create([
        'trip_code' => 'TRIP-DUTY-TODAY',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driverBN->id,
        'shift_id' => $unclosedShift->id,
        'status' => TripStatus::Completed,
        'started_at' => VehicleDispatchBoard::getShiftWindow()[0]->copy()->addHour(),
        'completed_at' => VehicleDispatchBoard::getShiftWindow()[0]->copy()->addHours(2),
        'total_km' => 120.5,
        'total_km_loaded' => 100.0,
        'total_km_empty' => 20.5,
    ]);

    expect(VehicleDispatchBoard::getNavigationLabel())->toBe('Kiểm soát')
        ->and(DriverDutyReport::shouldRegisterNavigation())->toBeFalse();

    Livewire::test(VehicleDispatchBoard::class)
        ->assertSee('Kiểm soát tình trạng xe')
        ->assertSee('Tổng hợp ca trực lái xe')
        ->call('switchTab', 'duty')
        ->assertSet('activeTab', 'duty')
        ->assertSee('Tài xế Ca Trực BN')
        ->assertSee('99C-DUTY-01')
        ->assertSee('120.5')
        ->assertSee('Chưa thoát ca cũ')
        ->assertDontSee('999.0')
        ->assertDontSee('500.0')
        ->call('filterDutyStation', 'TN')
        ->assertSet('dutyStationFilter', 'TN')
        ->assertDontSee('Tài xế Ca Trực BN');
});

test('drivers clocking in up to 2 hours early before 08:00 still count as today shift instead of stale shift', function () {
    $this->travelTo(Carbon::parse('2026-11-24 21:25:00'));
    Role::findOrCreate('driver');

    $earlyDriver = User::factory()->create([
        'name' => 'Nguyễn Mai Dậu Test',
        'station' => OnDutyLocation::Nba,
        'is_active' => true,
    ]);
    $earlyDriver->assignRole('driver');

    $tooEarlyDriver = User::factory()->create([
        'name' => 'Tài xế Vào Quá Sớm',
        'station' => OnDutyLocation::Nba,
        'is_active' => true,
    ]);
    $tooEarlyDriver->assignRole('driver');

    DriverShift::create([
        'driver_id' => $earlyDriver->id,
        'shift_type' => ShiftType::Full,
        'start_time' => Carbon::parse('2026-11-24 07:40:00'),
        'end_time' => null,
    ]);

    DriverShift::create([
        'driver_id' => $tooEarlyDriver->id,
        'shift_type' => ShiftType::Full,
        'start_time' => Carbon::parse('2026-11-24 05:30:00'),
        'end_time' => null,
    ]);

    $rows = (new VehicleDispatchBoard)->getDutyDriverRows()->keyBy('id');

    expect($rows[$earlyDriver->id]->is_stale_shift)->toBeFalse()
        ->and($rows[$tooEarlyDriver->id]->is_stale_shift)->toBeTrue();
});

test('rented vehicles dispatch sheet shows only rented vehicles with active or pending trips, omits GPS/KM/Duty columns, and sorts HHHK before External', function () {
    $driver = User::factory()->create(['name' => 'Tài xế Xe Thuê']);
    $area = Area::create(['code' => 'NBA', 'name' => 'Nội Bài', 'is_active' => true, 'sort_order' => 1]);
    $customer = Customer::create(['code' => 'CUST-RENT', 'name' => 'Khách Xe Thuê']);

    // 1. Xe thuê rảnh (không có chuyến chờ chạy) -> KHÔNG hiện trên sheet Xe thuê
    Vehicle::factory()->create([
        'plate_number' => '29H-RENT-IDLE',
        'owner' => 'ACE',
        'type' => VehicleOwnerType::Rent,
        'status' => VehicleStatus::On,
        'is_active' => true,
    ]);

    // 2. Xe thuê chạy đơn Hàng ngoài (External)
    $rentExternal = Vehicle::factory()->create([
        'plate_number' => '29H-RENT-EXT',
        'owner' => 'ACE',
        'type' => VehicleOwnerType::Rent,
        'status' => VehicleStatus::Running,
        'is_active' => true,
    ]);
    $tripExt = Trip::factory()->create([
        'trip_code' => 'TRIP-RENT-EXT',
        'vehicle_id' => $rentExternal->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Pending,
        'created_at' => now(),
    ]);
    Order::create([
        'order_code' => 'ORD-RENT-EXT-01',
        'trip_id' => $tripExt->id,
        'customer_id' => $customer->id,
        'area_id' => $area->id,
        'type' => OrderType::External,
        'status' => OrderStatus::Sent,
        'created_by' => $driver->id,
    ]);

    // 3. Xe thuê chạy đơn HHHK (gán tên lái xe ngoài trực tiếp trên xe)
    $rentHhhk = Vehicle::factory()->create([
        'plate_number' => '29H-RENT-HHHK',
        'owner' => 'ACE',
        'type' => VehicleOwnerType::Rent,
        'external_driver_name' => 'Nguyễn Văn Thuê Ngoài',
        'status' => VehicleStatus::Running,
        'is_active' => true,
    ]);
    $tripHhhk = Trip::factory()->create([
        'trip_code' => 'TRIP-RENT-HHHK',
        'vehicle_id' => $rentHhhk->id,
        'driver_id' => null,
        'status' => TripStatus::Pending,
        'created_at' => now(),
    ]);
    $plannedAt = now()->startOfHour();
    Order::create([
        'order_code' => 'ORD-RENT-HHHK-01',
        'trip_id' => $tripHhhk->id,
        'customer_id' => $customer->id,
        'area_id' => $area->id,
        'type' => OrderType::Hhhk,
        'status' => OrderStatus::Sent,
        'planned_loading_at' => $plannedAt,
        'created_by' => $driver->id,
    ]);

    $config = dispatchWidgetConfiguration(['activeOwnerType' => 'rent']);

    expect($config['ownerType'])->toBe('rent')
        ->and($config['columns'])->toHaveCount(13)
        ->and(array_search('Thời gian dự kiến đóng', $config['columns'], true))->toBe(array_search('Điểm đến', $config['columns'], true) + 1)
        ->and(array_search('Ghi chú', $config['columns'], true))->toBe(array_search('Thời gian dự kiến đóng', $config['columns'], true) + 1)
        ->and(array_search('Xe chờ', $config['columns'], true))->toBe(array_search('Ghi chú', $config['columns'], true) + 1)
        ->and($config['columns'])->not->toContain('Chuyến')
        ->and($config['columns'])->not->toContain('Đơn chờ')
        ->and(array_search('Khách hàng', $config['columns'], true))->toBe(array_search('Xe chờ', $config['columns'], true) + 1)
        ->and($config['columns'])->not->toContain('Vị trí thực tế trên GPS')
        ->and($config['columns'])->not->toContain('Tốc độ')
        ->and($config['columns'])->not->toContain('Status')
        ->and($config['columns'])->not->toContain('KM over')
        ->and($config['columns'])->not->toContain('Trực')
        ->and($config['columns'])->not->toContain('Ca');

    $nbRows = collect($config['groups'])->firstWhere('code', 'NB')['rows'] ?? [];
    $plates = array_map(fn (array $r): string => strip_tags($r['bsx']), $nbRows);

    // Không chứa xe thuê rảnh; xe HHHK xếp trước xe Hàng ngoài
    expect(implode(' | ', $plates))->not->toContain('29H-RENT-IDLE')
        ->and($nbRows)->toHaveCount(2)
        ->and($nbRows[0]['bsx'])->toContain('29H-RENT-HHHK')
        ->and($nbRows[0]['orderType'])->toBe('HHHK')
        ->and($nbRows[0]['plannedLoadingAt'])->toBe($plannedAt->format('H:i d/m/Y'))
        ->and($nbRows[0]['plannedLoadingTs'])->toBe($plannedAt->getTimestamp())
        ->and($nbRows[0]['plateNumber'])->toBe('29H-RENT-HHHK')
        ->and($nbRows[0]['customer'])->toBe('CUST-RENT')
        ->and($nbRows[0]['driverName'])->toBe('Nguyễn Văn Thuê Ngoài')
        ->and($nbRows[0]['statusAction']['name'] ?? null)->toBe('edit_trip')
        ->and($nbRows[1]['bsx'])->toContain('29H-RENT-EXT')
        ->and($nbRows[1]['orderType'])->toBe('Hàng ngoài')
        ->and($nbRows[1]['driverName'])->toBe('Tài xế Xe Thuê')
        ->and($nbRows[1]['statusAction']['name'] ?? null)->toBe('edit_trip');

    Livewire::test(VehicleDispatchBoard::class)
        ->assertSee('Xe thuê')
        ->call('switchTab', 'rent')
        ->assertSet('activeTab', 'rent')
        ->assertSet('activeOwnerType', 'rent');
});

test('getDutyDriverRows batches queries without N+1 per driver', function () {
    $this->travelTo(Carbon::parse('2026-10-23 14:00:00'));
    Role::findOrCreate('driver');

    foreach (range(1, 5) as $idx) {
        $driver = User::factory()->create([
            'name' => "Tài xế Batch {$idx}",
            'station' => OnDutyLocation::Nba,
            'is_active' => true,
        ]);
        $driver->assignRole('driver');

        DriverShift::create([
            'driver_id' => $driver->id,
            'shift_type' => ShiftType::Full,
            'start_time' => now()->subHours(2),
            'end_time' => null,
            'start_km' => 1000,
        ]);

        $vehicle = Vehicle::factory()->create([
            'plate_number' => "29H-BATCH-{$idx}",
            'current_driver_id' => $driver->id,
            'is_active' => true,
        ]);

        Trip::factory()->create([
            'trip_code' => "TRIP-BATCH-{$idx}",
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'status' => TripStatus::Completed,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subMinutes(10),
            'total_km_loaded' => 15,
            'total_km_empty' => 5,
            'total_km' => 20,
        ]);
    }

    $page = new VehicleDispatchBoard;
    $queryCount = 0;

    DB::listen(function () use (&$queryCount): void {
        $queryCount++;
    });

    $rows = $page->getDutyDriverRows();

    expect($rows)->toHaveCount(5)
        ->and($queryCount)->toBeLessThanOrEqual(8)
        ->and($rows->first()->trip_count)->toBe(1)
        ->and($rows->first()->total_km)->toBe(20.0);
});

test('getDutyDriverRows exposes selected shift vehicle separately from running vehicle', function () {
    $this->travelTo(Carbon::parse('2026-10-23 14:00:00'));
    Role::findOrCreate('driver');

    $driver = User::factory()->create([
        'name' => 'Tài xế Chọn Xe',
        'station' => OnDutyLocation::Nba,
        'is_active' => true,
    ]);
    $driver->assignRole('driver');

    $shiftVehicle = Vehicle::factory()->create([
        'plate_number' => '29H-SHIFT-01',
        'is_active' => true,
    ]);

    $runningVehicle = Vehicle::factory()->create([
        'plate_number' => '29H-RUN-02',
        'current_driver_id' => $driver->id,
        'is_active' => true,
    ]);

    DriverShift::create([
        'driver_id' => $driver->id,
        'vehicle_id' => $shiftVehicle->id,
        'shift_type' => ShiftType::Full,
        'start_time' => now()->subHours(2),
        'end_time' => null,
    ]);

    $rows = (new VehicleDispatchBoard)->getDutyDriverRows()->keyBy('id');

    expect($rows->get($driver->id)->plate)->toBe('29H-RUN-02')
        ->and($rows->get($driver->id)->shift_vehicle_plate)->toBe('29H-SHIFT-01');
});

test('getDriverName and getDriverStation fall back to open shift vehicle when vehicle has no trips today', function () {
    $this->travelTo(Carbon::parse('2026-10-23 14:00:00'));

    $driver = User::factory()->create([
        'name' => 'Lái Xe Chọn Khi Vào Ca',
        'station' => OnDutyLocation::Nba,
        'is_active' => true,
    ]);

    $vehicle = Vehicle::factory()->create([
        'plate_number' => '20C-04357',
        'type' => VehicleOwnerType::Company,
        'status' => VehicleStatus::On,
        'is_active' => true,
    ]);

    DriverShift::create([
        'driver_id' => $driver->id,
        'vehicle_id' => $vehicle->id,
        'shift_type' => ShiftType::Full,
        'start_time' => now()->subHour(),
        'end_time' => null,
    ]);

    $vehicle->load([
        'selectedShifts' => fn ($q) => $q->whereNull('end_time')->where('start_time', '<=', now())->with('driver.driverShifts'),
        'trips',
    ]);

    expect(VehicleDispatchBoard::getDriverName($vehicle))->toBe('Lái Xe Chọn Khi Vào Ca')
        ->and(VehicleDispatchBoard::getDriverStation($vehicle))->toBe('NB')
        ->and(VehicleDispatchBoard::getShiftLabel($vehicle))->toBe('X')
        ->and(VehicleDispatchBoard::getTripStatusLabel($vehicle))->toBe('Sẵn sàng')
        ->and(VehicleDispatchBoard::getStatusBadgeColor($vehicle))->toBe('success')
        ->and(VehicleDispatchBoard::getTripStatusBadgeClass($vehicle))->toContain('text-emerald-600', 'font-bold')
        ->and(VehicleStatusChartWidget::statusKey($vehicle))->toBe('ready');
});

test('vehicle freezeActiveTrip resets when trips relation is reloaded', function () {
    $vehicle = Vehicle::factory()->create(['is_active' => true]);
    $firstTrip = Trip::factory()->create([
        'vehicle_id' => $vehicle->id,
        'status' => TripStatus::Delivering,
        'started_at' => now()->subMinutes(30),
    ]);

    $vehicle->load('trips.checkpoints', 'trips.latestPendingKmReport');
    $vehicle->freezeActiveTrip();

    expect($vehicle->active_trip?->id)->toBe($firstTrip->id);

    $firstTrip->complete(endKm: 12000);
    $secondTrip = Trip::factory()->create([
        'vehicle_id' => $vehicle->id,
        'status' => TripStatus::Pending,
        'created_at' => now(),
    ]);

    $vehicle->load('trips.checkpoints', 'trips.latestPendingKmReport');

    expect($vehicle->active_trip?->id)->toBe($secondTrip->id);
});

test('VehicleDispatchTable renderer configuration includes sorted shiftTrips payload for inline tree expansion', function () {
    $this->travelTo(Carbon::parse('2026-10-23 14:00:00'));
    $driver = User::factory()->create(['name' => 'Tài xế Tree', 'station' => OnDutyLocation::Nba]);
    $vehicle = Vehicle::factory()->create([
        'plate_number' => '29C-TREE-01',
        'type' => VehicleOwnerType::Company,
        'current_driver_id' => $driver->id,
        'is_active' => true,
    ]);

    $completedTrip = Trip::factory()->create([
        'trip_code' => 'TRIP-TREE-DONE',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Completed,
        'started_at' => now()->subHours(2),
        'completed_at' => now()->subHour(),
        'total_km' => 18.5,
    ]);

    $latestCompletedTrip = Trip::factory()->create([
        'trip_code' => 'TRIP-TREE-DONE-LATEST',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Completed,
        'started_at' => now()->subMinutes(50),
        'completed_at' => now()->subMinutes(25),
        'total_km' => 24.0,
    ]);

    $activeTrip = Trip::factory()->create([
        'trip_code' => 'TRIP-TREE-RUN',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Delivering,
        'started_at' => now()->subMinutes(20),
    ]);

    Trip::factory()->create([
        'trip_code' => 'TRIP-TREE-CANCEL',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Cancelled,
        'started_at' => now()->subMinutes(10),
    ]);

    $customer = Customer::create(['code' => 'CUST-TREE', 'name' => 'Khách Tree']);
    $area = Area::create(['code' => 'NBA', 'name' => 'Nội Bài', 'is_active' => true]);

    Order::create([
        'order_code' => 'ORD-TREE-1',
        'customer_id' => $customer->id,
        'area_id' => $area->id,
        'trip_id' => $activeTrip->id,
        'type' => OrderType::Hhhk,
        'status' => OrderStatus::InTransit,
        'created_by' => $driver->id,
    ]);

    $widget = new VehicleDispatchTable;
    $widget->isReady = true;

    $config = $widget->getRendererConfiguration();
    $row = collect($config['groups'])
        ->flatMap(fn (array $group): array => $group['rows'])
        ->firstWhere('id', $vehicle->id);

    expect($row)->not->toBeNull()
        ->and($config['shiftDate'])->not->toBeEmpty()
        ->and($row['shiftTrips'])->toHaveCount(3)
        ->and($row['shiftTrips'][0]['tripCode'])->toBe('TRIP-TREE-DONE')
        ->and($row['shiftTrips'][0]['isCompleted'])->toBeTrue()
        ->and($row['shiftTrips'][0]['totalKm'])->toBe('18.5 km')
        ->and($row['shiftTrips'][1]['tripCode'])->toBe('TRIP-TREE-DONE-LATEST')
        ->and($row['shiftTrips'][1]['isCompleted'])->toBeTrue()
        ->and($row['shiftTrips'][2]['tripCode'])->toBe('TRIP-TREE-RUN')
        ->and($row['shiftTrips'][2]['isActive'])->toBeTrue()
        ->and($row['shiftTrips'][2]['ordersCount'])->toBe(1)
        ->and($row['shiftTrips'][2]['orders'][0]['orderCode'])->toBe('ORD-TREE-1')
        ->and($row['shiftTrips'][2]['orders'][0]['customerCode'])->toBe('CUST-TREE');
});

test('dispatch board shows a delivered trip awaiting end as a red ready vehicle grouped with ready vehicles', function () {
    $vehicle = Vehicle::factory()->create([
        'plate_number' => '20C-DELIVERED',
        'type' => VehicleOwnerType::Company,
        'status' => VehicleStatus::Running,
        'is_active' => true,
    ]);
    Trip::factory()->create([
        'vehicle_id' => $vehicle->id,
        'status' => TripStatus::Delivered,
        'started_at' => now()->subHours(2),
    ]);

    $row = dispatchWidgetRowFor('20C-DELIVERED');

    expect($row['statusLabel'])->toBe('Sẵn sàng')
        ->and($row['statusClass'])->toContain('bg-rose-100')
        ->and($row['statusPriority'])->toBe(3)
        ->and($row['statusAction']['name'])->toBe('edit_trip');
});

test('dispatch board counts a pending trip wait from the latest of previous drop-off, planned loading and assignment', function () {
    Carbon::setTestNow(Carbon::create(2026, 11, 22, 11, 30));

    $vehicle = Vehicle::factory()->create([
        'plate_number' => '20C-PENDING-WAIT',
        'type' => VehicleOwnerType::Company,
        'status' => VehicleStatus::Running,
        'is_active' => true,
    ]);
    Trip::factory()->create([
        'vehicle_id' => $vehicle->id,
        'status' => TripStatus::Completed,
        'started_at' => Carbon::create(2026, 11, 22, 8, 30),
        'completed_at' => Carbon::create(2026, 11, 22, 9, 0),
        'start_km' => 1000,
        'end_km' => 1040,
    ]);
    // Cấp xe lúc 08:15 khi xe còn đang chạy chuyến trước: trước đây bị tính chờ từ 08:15.
    $pending = Trip::factory()->create([
        'vehicle_id' => $vehicle->id,
        'status' => TripStatus::Pending,
        'started_at' => null,
        'created_at' => Carbon::create(2026, 11, 22, 8, 15),
    ]);
    $order = Order::create([
        'order_code' => 'ORD-PENDING-WAIT',
        'type' => OrderType::Hhhk,
        'area_id' => Area::create(['code' => 'NBW', 'name' => 'Nội Bài', 'is_active' => true, 'sort_order' => 1])->id,
        'customer_id' => Customer::create(['code' => 'CUS-WAIT', 'name' => 'Khách chờ'])->id,
        'created_by' => User::factory()->create()->id,
        'trip_id' => $pending->id,
        'cargo_type' => CargoType::Gcr,
        'status' => OrderStatus::Sent,
        'planned_loading_at' => Carbon::create(2026, 11, 22, 10, 0),
    ]);

    expect(dispatchWidgetRowFor('20C-PENDING-WAIT')['xeCho'])->toBe('1h 30p');

    // Chưa tới giờ dự kiến đóng hàng thì chưa tính chờ.
    $order->update(['planned_loading_at' => Carbon::create(2026, 11, 22, 14, 0)]);

    $row = dispatchWidgetRowFor('20C-PENDING-WAIT');

    expect($row['xeCho'])->toBe('Chờ đến 14:00')
        ->and($row['xeChoMinutes'])->toBe(0);

    Carbon::setTestNow();
});

test('rented sheet lists every trip as its own row and hides completed trips at 9am', function () {
    Carbon::setTestNow('2026-12-09 08:30:00');
    $vehicle = Vehicle::factory()->create(['plate_number' => '29H-RENT-MULTI', 'type' => VehicleOwnerType::Rent, 'status' => VehicleStatus::Running, 'is_active' => true]);
    $trip = fn (string $code, TripStatus $status, ?string $completedAt = null): Trip => Trip::factory()->create([
        'trip_code' => $code, 'vehicle_id' => $vehicle->id, 'status' => $status, 'completed_at' => $completedAt,
    ]);
    $trip('T-PENDING-1', TripStatus::Pending);
    $trip('T-PENDING-2', TripStatus::Pending);
    $trip('T-DONE-AFTER-9H', TripStatus::Completed, '2026-12-08 15:00:00');
    $trip('T-DONE-BEFORE-9H', TripStatus::Completed, '2026-12-08 08:00:00');
    $trip('T-CANCELLED', TripStatus::Cancelled);

    $tripCodes = fn (): array => collect(dispatchWidgetConfiguration(['activeOwnerType' => 'rent'])['groups'])
        ->flatMap(fn (array $group): array => $group['rows'])
        ->map(fn (array $row): string => Trip::find($row['tripId'])->trip_code)
        ->sort()->values()->all();

    expect($tripCodes())->toBe(['T-DONE-AFTER-9H', 'T-PENDING-1', 'T-PENDING-2']);

    Carbon::setTestNow('2026-12-09 09:01:00');
    expect($tripCodes())->toBe(['T-PENDING-1', 'T-PENDING-2']);
});

test('handover note typed on the rented sheet is saved to the trip', function () {
    $vehicle = Vehicle::factory()->create(['plate_number' => '29H-RENT-NOTE', 'type' => VehicleOwnerType::Rent, 'is_active' => true]);
    $trip = Trip::factory()->create(['vehicle_id' => $vehicle->id, 'status' => TripStatus::Pending]);

    Livewire::test(VehicleDispatchTable::class, ['isReady' => true, 'activeOwnerType' => 'rent'])
        ->call('saveTripNote', $trip->id, '  Bàn giao cho ca chiều  ');

    expect($trip->fresh()->note)->toBe('Bàn giao cho ca chiều')
        ->and(dispatchWidgetRowFor('29H-RENT-NOTE', ['activeOwnerType' => 'rent'])['note'])->toBe('Bàn giao cho ca chiều');
});

test('rented sheet sorts rows ascending by planned_loading_at regardless of trip status', function () {
    $customer = Customer::create(['code' => 'CUST-SORT', 'name' => 'Khách Sort']);
    $area = Area::create(['code' => 'BN', 'name' => 'Bắc Ninh', 'is_active' => true]);
    $pickup = Location::create(['code' => 'NCTS', 'name' => 'NCTS', 'loc_type' => 'pickup', 'is_active' => true]);
    $delivery = Location::create(['code' => 'SDV', 'name' => 'SDV', 'area_id' => $area->id, 'loc_type' => 'delivery', 'is_active' => true]);
    $creator = User::factory()->create();

    $makeRentTrip = function (string $plate, TripStatus $status, string $plannedAt) use ($customer, $area, $pickup, $delivery, $creator): Trip {
        $v = Vehicle::factory()->create(['plate_number' => $plate, 'type' => VehicleOwnerType::Rent, 'is_active' => true]);
        $t = Trip::factory()->create([
            'vehicle_id' => $v->id,
            'status' => $status,
            'completed_at' => $status === TripStatus::Completed ? now() : null,
        ]);
        $o = Order::create([
            'order_code' => 'ORD-'.$plate,
            'trip_id' => $t->id,
            'customer_id' => $customer->id,
            'area_id' => $area->id,
            'pickup_location_id' => $pickup->id,
            'type' => OrderType::Hhhk,
            'status' => OrderStatus::Sent,
            'planned_loading_at' => Carbon::parse($plannedAt),
            'created_by' => $creator->id,
        ]);
        OrderDeliveryPoint::create(['order_id' => $o->id, 'location_id' => $delivery->id, 'sequence' => 1]);

        return $t;
    };

    $makeRentTrip('29H-LATE', TripStatus::Delivering, '2026-12-09 13:16:00');
    $makeRentTrip('29H-EARLY', TripStatus::Completed, '2026-12-09 05:30:00');
    $makeRentTrip('29H-MID', TripStatus::Pending, '2026-12-09 10:59:00');

    $bnRows = collect(dispatchWidgetConfiguration(['activeOwnerType' => 'rent'])['groups'])
        ->firstWhere('code', 'BN')['rows'] ?? [];

    expect(array_column($bnRows, 'plateNumber'))->toBe(['29H-EARLY', '29H-MID', '29H-LATE']);
});

test('getDutyDriverRows computes driver wait time from last non-end button press and sorts by it', function () {
    $this->travelTo(Carbon::parse('2026-10-23 14:00:00'));
    Role::findOrCreate('driver');

    $makeDriver = function (string $name): User {
        $driver = User::factory()->create(['name' => $name, 'station' => OnDutyLocation::Nba, 'is_active' => true]);
        $driver->assignRole('driver');
        DriverShift::create([
            'driver_id' => $driver->id,
            'shift_type' => ShiftType::Full,
            'start_time' => now()->subHours(3),
            'end_time' => null,
        ]);

        return $driver;
    };

    $busyDriver = $makeDriver('Tài xế Vừa Bấm');
    $idleDriver = $makeDriver('Tài xế Ngồi Chờ');

    $trip = Trip::factory()->create([
        'driver_id' => $busyDriver->id,
        'status' => TripStatus::Completed,
        'started_at' => now()->subHour(),
        'completed_at' => now()->subMinutes(5),
    ]);
    foreach ([[CheckpointType::Started, 60], [CheckpointType::Completed, 30], [CheckpointType::End, 5]] as [$type, $minutesAgo]) {
        TripCheckpoint::create([
            'trip_id' => $trip->id,
            'driver_id' => $busyDriver->id,
            'checkpoint_type' => $type,
            'occurred_at' => now()->subMinutes($minutesAgo),
        ]);
    }

    $page = new VehicleDispatchBoard;
    $rows = $page->getDutyDriverRows()->keyBy('id');

    // "Kết thúc xe" không tính; lái chưa bấm gì thì tính từ lúc vào ca.
    expect($rows->get($busyDriver->id)->wait_minutes)->toBe(30)
        ->and($rows->get($idleDriver->id)->wait_minutes)->toBe(180);

    $page->sortDutyTable('wait_minutes');

    expect($page->getDutyDriverRows()->pluck('id')->all())->toBe([$idleDriver->id, $busyDriver->id]);
});

test('driver who moved to another vehicle only shows on the latest vehicle and the old one becomes Chờ chạy', function () {
    $this->travelTo(now()->setTime(14, 0));
    $driver = User::factory()->create(['name' => 'Lê Văn Hưng']);

    $oldVehicle = Vehicle::factory()->create(['plate_number' => '20C-OLD-01', 'type' => VehicleOwnerType::Company, 'is_active' => true]);
    Trip::factory()->create([
        'vehicle_id' => $oldVehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Completed,
        'started_at' => now()->subHours(3),
        'completed_at' => now()->subHours(2),
        'end_km' => 1000,
    ]);

    $newVehicle = Vehicle::factory()->create(['plate_number' => '20H-NEW-01', 'type' => VehicleOwnerType::Company, 'is_active' => true]);
    Trip::factory()->create([
        'vehicle_id' => $newVehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::ArrivedPickup,
        'started_at' => now()->subHour(),
    ]);

    $rows = collect((new VehicleDispatchBoard)->getGroupedVehicles())
        ->flatMap(fn (array $group) => $group['vehicles'])
        ->keyBy('plate_number');

    expect(VehicleDispatchBoard::getDriverName($rows['20C-OLD-01']))->toBe('—')
        ->and(VehicleDispatchBoard::getTripStatusLabel($rows['20C-OLD-01']))->toBe('Chờ chạy')
        ->and(VehicleDispatchBoard::getDriverName($rows['20H-NEW-01']))->toBe('Lê Văn Hưng');
});

test('driver whose shift ended is cleared from an idle vehicle, which goes back to Chờ chạy', function () {
    $this->travelTo(now()->setTime(20, 27));
    $driver = User::factory()->create(['name' => 'Chu Văn Toàn']);
    $vehicle = Vehicle::factory()->create(['plate_number' => '20C-HALF-01', 'type' => VehicleOwnerType::Company, 'is_active' => true]);
    $shift = DriverShift::create([
        'driver_id' => $driver->id,
        'shift_type' => ShiftType::MorningHalf,
        'start_time' => now()->setTime(8, 0),
        'end_time' => null,
    ]);
    Trip::factory()->create([
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Completed,
        'started_at' => now()->subHours(3),
        'completed_at' => now()->subHours(2),
        'end_km' => 1000,
    ]);
    $row = fn (): Vehicle => collect((new VehicleDispatchBoard)->getGroupedVehicles())
        ->flatMap(fn (array $group) => $group['vehicles'])
        ->firstWhere('plate_number', '20C-HALF-01');

    // Còn ca: vẫn giữ tên và Sẵn sàng
    expect(VehicleDispatchBoard::getDriverName($row()))->toBe('Chu Văn Toàn')
        ->and(VehicleDispatchBoard::getShiftLabel($row()))->toBe('X/2')
        ->and(VehicleDispatchBoard::getTripStatusLabel($row()))->toBe('Sẵn sàng');

    // Hết ca, xe không còn đơn
    $shift->update(['end_time' => now()->setTime(20, 0)]);

    expect(VehicleDispatchBoard::getDriverName($row()))->toBe('—')
        ->and(VehicleDispatchBoard::getShiftLabel($row()))->toBe('—')
        ->and(VehicleDispatchBoard::getTripStatusLabel($row()))->toBe('Chờ chạy');

    // Hết ca nhưng xe vẫn còn đơn: giữ tên lái xe
    Trip::factory()->create([
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::ArrivedPickup,
        'started_at' => now()->subHour(),
    ]);

    expect(VehicleDispatchBoard::getDriverName($row()))->toBe('Chu Văn Toàn')
        ->and(VehicleDispatchBoard::getTripStatusLabel($row()))->not->toBe('Chờ chạy');
});

test('vehicle dispatch board puts driver columns after plate and merges driver name with duty station', function () {
    expect(dispatchWidgetConfiguration()['columns'])->toBe([
        'Địa điểm', 'HT', 'BSX', 'Lái xe', 'Trực', 'Trạng thái', 'Tổng thời gian', 'Xe chờ', 'Điểm đi', 'Điểm đến',
        'Khách hàng', 'Loại đơn', 'Vị trí GPS', 'Tốc độ', 'Status', 'Chuyến', 'Đơn chờ', 'Phân loại', 'KM over',
    ]);
});

test('total elapsed column counts from arrived_pickup through arrived_delivery and stops at delivered on company tab only', function () {
    $this->travelTo(Carbon::parse('2026-10-21 15:00:00'));

    $vehicle = Vehicle::create([
        'plate_number' => '20C-ELAPSED-01',
        'type' => VehicleOwnerType::Company,
        'status' => VehicleStatus::Running,
        'is_active' => true,
    ]);

    $trip = Trip::create([
        'trip_code' => 'TRIP-ELAPSED-01',
        'vehicle_id' => $vehicle->id,
        'status' => TripStatus::ArrivedDelivery,
        'started_at' => Carbon::parse('2026-10-21 10:00:00'),
    ]);

    TripCheckpoint::create([
        'trip_id' => $trip->id,
        'checkpoint_type' => CheckpointType::ArrivedPickup,
        'occurred_at' => Carbon::parse('2026-10-21 10:30:00'),
    ]);

    TripCheckpoint::create([
        'trip_id' => $trip->id,
        'checkpoint_type' => CheckpointType::ArrivedDelivery,
        'occurred_at' => Carbon::parse('2026-10-21 14:00:00'),
    ]);

    $row = dispatchWidgetRowFor('20C-ELAPSED-01');
    expect($row['totalElapsed'])->toBe('4h 30p')
        ->and($row['totalElapsedMinutes'])->toBe(270)
        ->and($row['totalElapsedTone'])->toBe('warning')
        ->and($row['xeCho'])->toBe('1h');

    // Khi đã giao xong (Delivered) thì dừng đếm tổng thời gian.
    $trip->update(['status' => TripStatus::Delivered]);
    expect(dispatchWidgetRowFor('20C-ELAPSED-01')['totalElapsed'])->toBe('—')
        ->and(dispatchWidgetRowFor('20C-ELAPSED-01')['totalElapsedMinutes'])->toBeNull();

    // Khi mới bắt đầu chuyến (chưa đến nhận hàng) cũng không đếm.
    $trip->update(['status' => TripStatus::Started]);
    expect(dispatchWidgetRowFor('20C-ELAPSED-01')['totalElapsed'])->toBe('—');

    // Tab Xe thuê không hiển thị cột Tổng thời gian.
    expect(dispatchWidgetConfiguration(['activeOwnerType' => 'rent'])['columns'])
        ->not->toContain('Tổng thời gian');
});
