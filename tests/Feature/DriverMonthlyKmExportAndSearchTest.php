<?php

use App\Enums\CheckpointType;
use App\Enums\OrderDeliveryPointStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ShiftType;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Filament\Widgets\DriverMonthlyKmTable;
use App\Models\Area;
use App\Models\Customer;
use App\Models\DriverShift;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderDeliveryPoint;
use App\Models\Trip;
use App\Models\TripCheckpoint;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;

uses(RefreshDatabase::class);

beforeEach(function () {
    Gate::before(fn () => true);

    $this->area = Area::create(['code' => 'NBA', 'name' => 'Nội Bài', 'is_active' => true]);
    $this->customer = Customer::create(['code' => 'ASGL', 'name' => 'ASGL', 'is_active' => true]);
    $this->pickup = Location::create(['code' => 'ALSB', 'name' => 'ALSB', 'loc_type' => 'pickup', 'is_active' => true]);
    $this->delivery = Location::create(['code' => 'NCTS', 'name' => 'NCTS', 'loc_type' => 'delivery', 'is_active' => true]);

    $this->admin = User::factory()->create(['name' => 'Admin']);
    $this->actingAs($this->admin);
});

function createDriverTripForExportTest(
    object $ctx,
    string $driverName,
    string $employeeCode,
    string $plate,
    string $orderCode,
    string $dateStr,
): array {
    $driver = User::factory()->create(['name' => $driverName, 'employee_code' => $employeeCode]);
    $vehicle = Vehicle::create([
        'plate_number' => $plate,
        'owner' => 'ASGT',
        'type' => VehicleOwnerType::Company,
        'vehicle_type' => VehicleType::Normal,
        'status' => VehicleStatus::On,
        'is_active' => true,
        'current_mileage' => 10000,
    ]);
    $shift = DriverShift::create([
        'driver_id' => $driver->id,
        'shift_type' => ShiftType::Full,
        'start_time' => Carbon::parse("{$dateStr} 08:00:00"),
        'end_time' => Carbon::parse("{$dateStr} 18:00:00"),
    ]);

    $trip = Trip::create([
        'trip_code' => 'CD-'.$orderCode,
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'shift_id' => $shift->id,
        'status' => TripStatus::Completed,
        'started_at' => Carbon::parse("{$dateStr} 09:00:00"),
        'completed_at' => Carbon::parse("{$dateStr} 11:00:00"),
        'start_km' => 1000,
        'end_km' => 1040,
        'total_km' => 40,
        'total_km_loaded' => 35,
        'total_km_empty' => 5,
    ]);

    $order = Order::create([
        'order_code' => $orderCode,
        'type' => OrderType::Hhhk,
        'area_id' => $ctx->area->id,
        'customer_id' => $ctx->customer->id,
        'trip_id' => $trip->id,
        'pickup_location_id' => $ctx->pickup->id,
        'status' => OrderStatus::Completed,
        'sent_at' => Carbon::parse("{$dateStr} 08:45:00"),
        'created_by' => $ctx->admin->id,
    ]);

    $dp = OrderDeliveryPoint::create([
        'order_id' => $order->id,
        'location_id' => $ctx->delivery->id,
        'sequence' => 1,
        'status' => OrderDeliveryPointStatus::Delivered,
    ]);

    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => CheckpointType::Started, 'km_reading' => 1000, 'occurred_at' => Carbon::parse("{$dateStr} 09:00:00")]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => CheckpointType::ArrivedPickup, 'km_reading' => 1005, 'occurred_at' => Carbon::parse("{$dateStr} 09:10:00")]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => CheckpointType::LeftPickup, 'km_reading' => 1005, 'occurred_at' => Carbon::parse("{$dateStr} 09:30:00")]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => CheckpointType::ArrivedDelivery, 'km_reading' => 1040, 'occurred_at' => Carbon::parse("{$dateStr} 10:15:00")]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => CheckpointType::Completed, 'km_reading' => 1040, 'occurred_at' => Carbon::parse("{$dateStr} 10:50:00")]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => CheckpointType::End, 'km_reading' => 1040, 'occurred_at' => Carbon::parse("{$dateStr} 11:00:00")]);

    return [$driver, $trip, $order];
}

test('xuất Excel báo cáo tài xế đầy đủ 3 sheet và lọc chính xác theo biển số xe', function () {
    createDriverTripForExportTest($this, 'Nguyễn Văn Thiệu', 'NV001', '20H01800', 'ASG-228', '2026-11-17');
    createDriverTripForExportTest($this, 'Ngô Quang Thiệu', 'NV002', '29E81529', 'ASG-229', '2026-11-17');

    $widget = Livewire::test(DriverMonthlyKmTable::class)->instance();

    // Lọc theo biển số có dấu gạch ngang/chấm vẫn khớp 20H01800
    $response = $widget->exportExcel('month', '2026-11-01', 'statement', '20h-018.00', null);

    ob_start();
    $response->sendContent();
    $binary = ob_get_clean();

    $tmp = tempnam(sys_get_temp_dir(), 'drv_xlsx_');
    file_put_contents($tmp, $binary);
    $spreadsheet = IOFactory::load($tmp);
    @unlink($tmp);

    expect($spreadsheet->getSheetCount())->toBe(3)
        ->and($spreadsheet->getSheetNames())->toBe(['Tổng hợp km', 'Bảng kê chuyến', 'Đánh giá lái xe'])
        ->and($spreadsheet->getActiveSheetIndex())->toBe(1);

    // Sheet 1: chỉ còn Nguyễn Văn Thiệu (xe 20H01800)
    $summary = $spreadsheet->getSheet(0);
    expect($summary->getCell('B3')->getValue())->toBe('Nguyễn Văn Thiệu')
        ->and((string) $summary->getCell('A4')->getValue())->toContain('TỔNG');

    // Sheet 2: chỉ còn đúng dòng ASG-228 của 20H01800
    $statement = $spreadsheet->getSheet(1);
    expect($statement->getCell('C3')->getValue())->toBe('ASG-228')
        ->and($statement->getCell('E3')->getValue())->toBe('20H01800')
        ->and($statement->getCell('F3')->getValue())->toBe('Nguyễn Văn Thiệu')
        ->and((string) $statement->getCell('A4')->getValue())->toContain('TỔNG · 1 dòng chuyến');
});
