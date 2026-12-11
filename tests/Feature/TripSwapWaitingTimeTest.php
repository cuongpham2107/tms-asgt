<?php

use App\Enums\CheckpointType;
use App\Enums\DriverSwapReason;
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
use App\Models\DriverSwap;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderCharge;
use App\Models\OrderDeliveryPoint;
use App\Models\RouteTravelTime;
use App\Models\Trip;
use App\Models\TripCheckpoint;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WaitingFeeRate;
use App\Services\Billing\OrderChargeCalculator;
use App\Services\Export\TripExcelExportService;
use App\Services\Km\TripSwapTimelineService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Gate::before(fn () => true);

    $this->area = Area::create(['code' => 'NBA', 'name' => 'Nội Bài', 'is_active' => true]);
    $this->customer = Customer::create(['code' => 'ASGL', 'name' => 'ASGL', 'is_active' => true]);
    $this->pickup = Location::create(['code' => 'ALSB', 'name' => 'ALSB', 'lat' => 21.2, 'lng' => 105.8, 'loc_type' => 'pickup', 'is_active' => true]);
    $this->delivery = Location::create(['code' => 'NBA', 'name' => 'NBA', 'lat' => 21.22, 'lng' => 105.81, 'loc_type' => 'delivery', 'is_active' => true]);
    $this->vehicle = Vehicle::create([
        'plate_number' => '29H19194',
        'owner' => 'ASGT',
        'type' => VehicleOwnerType::Company,
        'vehicle_type' => VehicleType::Normal,
        'status' => VehicleStatus::Running,
        'is_active' => true,
        'current_mileage' => 426990,
    ]);
    $this->admin = User::factory()->create(['name' => 'Admin']);
    $this->actingAs($this->admin);
});

function loadTripForExport(Trip $trip): Trip
{
    return $trip->fresh([
        'vehicle',
        'driver',
        'orders.customer',
        'orders.area',
        'orders.pickupLocation',
        'orders.deliveryPoints.location',
        'orders.tripCheckpoints.deliveryPoint.location',
        'checkpoints.deliveryPoint.location',
        'startLocation.area',
        'endLocation.area',
    ]);
}

test('single-driver trip keeps classic waiting time formula on excel and monthly statement', function () {
    $driver = User::factory()->create(['name' => 'Nguyễn Văn A']);
    $shift = DriverShift::create([
        'driver_id' => $driver->id,
        'shift_type' => ShiftType::Full,
        'start_time' => Carbon::parse('2026-11-29 07:30:00'),
        'end_time' => Carbon::parse('2026-11-29 18:00:00'),
    ]);

    $trip = Trip::create([
        'trip_code' => 'CD-SINGLE-01',
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => $driver->id,
        'shift_id' => $shift->id,
        'status' => TripStatus::Completed,
        'started_at' => Carbon::parse('2026-11-29 08:00:00'),
        'completed_at' => Carbon::parse('2026-11-29 10:20:00'),
        'start_km' => 1000,
        'end_km' => 1030,
        'total_km' => 30,
        'total_km_loaded' => 25,
        'total_km_empty' => 5,
    ]);

    $order = Order::create([
        'order_code' => 'ASG-SINGLE-01',
        'type' => OrderType::Hhhk,
        'area_id' => $this->area->id,
        'customer_id' => $this->customer->id,
        'trip_id' => $trip->id,
        'pickup_location_id' => $this->pickup->id,
        'status' => OrderStatus::Completed,
        'sent_at' => Carbon::parse('2026-11-29 07:50:00'),
        'created_by' => $this->admin->id,
    ]);

    $dp = OrderDeliveryPoint::create([
        'order_id' => $order->id,
        'location_id' => $this->delivery->id,
        'sequence' => 1,
        'status' => OrderDeliveryPointStatus::Delivered,
    ]);

    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => CheckpointType::Started, 'km_reading' => 1000, 'occurred_at' => Carbon::parse('2026-11-29 08:00:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => CheckpointType::ArrivedPickup, 'km_reading' => 1002, 'occurred_at' => Carbon::parse('2026-11-29 08:00:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => CheckpointType::LeftPickup, 'km_reading' => 1002, 'occurred_at' => Carbon::parse('2026-11-29 08:40:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => CheckpointType::ArrivedDelivery, 'km_reading' => 1027, 'occurred_at' => Carbon::parse('2026-11-29 09:20:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => CheckpointType::Completed, 'km_reading' => 1027, 'occurred_at' => Carbon::parse('2026-11-29 10:10:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => CheckpointType::End, 'km_reading' => 1030, 'occurred_at' => Carbon::parse('2026-11-29 10:20:00')]);

    $sheet = app(TripExcelExportService::class)->buildSpreadsheet(collect([loadTripForExport($trip)]))->getSheet(0);

    expect($sheet->getCell('K5')->getValue())->toBe(40)
        ->and($sheet->getCell('L5')->getValue())->toBe(40)
        ->and($sheet->getCell('M5')->getValue())->toBe(0)
        ->and($sheet->getCell('N5')->getValue())->toBe(50)
        ->and($sheet->getCell('P5')->getValue())->toBe(130)
        ->and($sheet->getCell('AE4')->getValue())->toBe('TG chờ (phút)')
        ->and($sheet->getCell('AE5')->getValue())->toBe(130)
        ->and($sheet->getCell('AF4')->getValue())->toBe('Chi tiết TG chờ')
        ->and($sheet->getCell('AF5')->getValue())->toBe("Đóng 08:00–08:40 (40') + Di chuyển 08:40–09:20 (40') + Hạ 09:20–10:10 (50')")
        ->and($sheet->getCell('AG5')->getValue())->toBe('')
        ->and($sheet->getCell('AH5')->getValue())->toBe('')
        ->and($sheet->getCell('AM5')->getValue())->toBe('');

    $details = Livewire::test(DriverMonthlyKmTable::class)->instance()->loadDetails('today', '2026-11-29');
    $stmt = collect($details['statement'])->firstWhere('code', 'ASG-SINGLE-01');

    expect($stmt)->not->toBeNull()
        ->and($stmt['operatingTime'])->toBe('130')
        ->and($stmt['durations'])->toBe(['40', '40', '50', '130'])
        ->and($stmt['waitingTime'])->toBe('130')
        ->and($stmt['swapGapMinutes'])->toBe(0);
});

test('swap during unloading with overnight shift gap keeps vehicle trip durations raw, splits waiting time per driver excluding unmanned gap, and keeps customer billing raw', function () {
    // Đúng kịch bản thực tế CD-2026-11-28-2436 (ASG-2753):
    // Hà Đình Thảo: đóng 21:29->22:49 (80'), chạy 22:49->23:54 (65'), đến giao 23:54, đảo lái 05:31 (chờ hạ 337')
    // Khoảng trống không người: 05:31 -> 08:26 (175')
    // Nguyễn Văn Nam: vào ca thực tế 08:26, hạ xong 14:10 (chờ hạ 344')
    $thao = User::factory()->create(['name' => 'Hà Đình Thảo']);
    $nam = User::factory()->create(['name' => 'Nguyễn Văn Nam']);

    $shiftThao = DriverShift::create([
        'driver_id' => $thao->id,
        'shift_type' => ShiftType::Full,
        'start_time' => Carbon::parse('2026-11-28 08:18:29'),
        'end_time' => Carbon::parse('2026-11-29 06:18:14'),
    ]);
    $shiftNam = DriverShift::create([
        'driver_id' => $nam->id,
        'shift_type' => ShiftType::MorningHalf,
        'start_time' => Carbon::parse('2026-11-29 08:26:05'),
        'end_time' => Carbon::parse('2026-11-29 18:15:29'),
    ]);

    $trip = Trip::create([
        'trip_code' => 'CD-2026-11-28-2436',
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => $nam->id,
        'shift_id' => $shiftNam->id,
        'status' => TripStatus::Completed,
        'started_at' => Carbon::parse('2026-11-28 21:29:00'),
        'completed_at' => Carbon::parse('2026-11-29 14:10:00'),
        'start_km' => 426865,
        'end_km' => 426899,
        'total_km' => 34,
        'total_km_loaded' => 34,
        'total_km_empty' => 0,
    ]);

    $order = Order::create([
        'order_code' => 'ASG-2753',
        'type' => OrderType::External,
        'area_id' => $this->area->id,
        'customer_id' => $this->customer->id,
        'trip_id' => $trip->id,
        'pickup_location_id' => $this->pickup->id,
        'status' => OrderStatus::Completed,
        'sent_at' => Carbon::parse('2026-11-28 21:00:00'),
        'planned_loading_at' => Carbon::parse('2026-11-28 21:30:00'),
        'created_by' => $this->admin->id,
    ]);

    $dp = OrderDeliveryPoint::create([
        'order_id' => $order->id,
        'location_id' => $this->delivery->id,
        'sequence' => 1,
        'status' => OrderDeliveryPointStatus::Delivered,
    ]);

    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $thao->id, 'shift_id' => $shiftThao->id, 'checkpoint_type' => CheckpointType::Started, 'km_reading' => 426865, 'occurred_at' => Carbon::parse('2026-11-28 21:29:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $thao->id, 'shift_id' => $shiftThao->id, 'checkpoint_type' => CheckpointType::ArrivedPickup, 'km_reading' => 426865, 'occurred_at' => Carbon::parse('2026-11-28 21:29:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $thao->id, 'shift_id' => $shiftThao->id, 'checkpoint_type' => CheckpointType::LeftPickup, 'km_reading' => 426865, 'occurred_at' => Carbon::parse('2026-11-28 22:49:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $thao->id, 'shift_id' => $shiftThao->id, 'checkpoint_type' => CheckpointType::ArrivedDelivery, 'km_reading' => 426895, 'occurred_at' => Carbon::parse('2026-11-28 23:54:00')]);
    $swapCp = TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $thao->id, 'shift_id' => $shiftThao->id, 'checkpoint_type' => CheckpointType::DriverSwap, 'km_reading' => 426895, 'occurred_at' => Carbon::parse('2026-11-29 05:31:00')]);
    DriverSwap::create([
        'trip_id' => $trip->id,
        'from_driver_id' => $thao->id,
        'to_driver_id' => $nam->id,
        'from_shift_id' => $shiftThao->id,
        'to_shift_id' => $shiftNam->id,
        'checkpoint_id' => $swapCp->id,
        'handover_km' => 426895,
        'reason' => DriverSwapReason::CargoNotUnloaded,
        'created_by' => $this->admin->id,
    ]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $nam->id, 'shift_id' => $shiftNam->id, 'checkpoint_type' => CheckpointType::Completed, 'km_reading' => 426899, 'occurred_at' => Carbon::parse('2026-11-29 14:10:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $nam->id, 'shift_id' => $shiftNam->id, 'checkpoint_type' => CheckpointType::End, 'km_reading' => 426899, 'occurred_at' => Carbon::parse('2026-11-29 14:10:00')]);

    // 1. TripSwapTimelineService
    $timeline = app(TripSwapTimelineService::class)->forTrips(collect([loadTripForExport($trip)]))[$trip->id];
    expect($timeline['total_gap_minutes'])->toBe(175)
        ->and($timeline['unmanned_gaps'])->toHaveCount(1);

    // 2. Excel Sheet 1
    $sheet = app(TripExcelExportService::class)->buildSpreadsheet(collect([loadTripForExport($trip)]))->getSheet(0);

    expect($sheet->getCell('K5')->getValue())->toBe(80)
        ->and($sheet->getCell('L5')->getValue())->toBe(65)
        ->and($sheet->getCell('M5')->getValue())->toBe(0)
        ->and($sheet->getCell('N5')->getValue())->toBe(856) // giữ nguyên thực tế xe, không trừ 175' giao ca
        ->and($sheet->getCell('P5')->getValue())->toBe(1001) // 80 + 65 + 856
        ->and($sheet->getCell('AB5')->getValue())->toBe('Hà Đình Thảo')
        ->and($sheet->getCell('AE4')->getValue())->toBe('TG chờ (phút)')
        ->and($sheet->getCell('AE5')->getValue())->toBe(482) // 80 + 65 + 337
        ->and($sheet->getCell('AF4')->getValue())->toBe('Chi tiết TG chờ')
        ->and($sheet->getCell('AF5')->getValue())->toBe("Đóng 21:29–22:49 (80') + Di chuyển 22:49–23:54 (65') + Hạ 28/11 23:54–29/11 05:31 (337')")
        ->and($sheet->getCell('AG4')->getValue())->toBe('Thời gian đảo lái')
        ->and($sheet->getCell('AG5')->getValue())->toBe('29/11/2026 05:31')
        ->and($sheet->getCell('AH4')->getValue())->toBe('Họ tên lái xe đảo lái')
        ->and($sheet->getCell('AH5')->getValue())->toBe('Nguyễn Văn Nam')
        ->and($sheet->getCell('AK4')->getValue())->toBe('Thời gian nhận ca')
        ->and($sheet->getCell('AK5')->getValue())->toBe('29/11/2026 08:26')
        ->and($sheet->getCell('AL4')->getValue())->toBe('Thời gian hoàn thành hoặc đảo lái tiếp')
        ->and($sheet->getCell('AL5')->getValue())->toBe('29/11/2026 14:10')
        ->and($sheet->getCell('AM4')->getValue())->toBe('TG chờ (phút)')
        ->and($sheet->getCell('AM5')->getValue())->toBe(344) // 08:26 -> 14:10
        ->and($sheet->getCell('AN4')->getValue())->toBe('Chi tiết TG chờ')
        ->and($sheet->getCell('AN5')->getValue())->toBe("Hạ 08:26–14:10 (344')");

    // 3. Phí chờ KHÁCH HÀNG giữ nguyên không trừ khoảng trống giao ca (loading=80, unloading=856)
    WaitingFeeRate::create([
        'customer_id' => $this->customer->id,
        'surcharge_type' => 'waiting',
        'waiting_mode' => WaitingFeeRate::MODE_NORMAL,
        'fee_block_minutes' => 60,
        'grace_minutes' => 0,
        'tiers' => [['max_tonnage' => 15, 'free_minutes' => 60, 'fee' => 100000]],
    ]);
    $charge = new OrderCharge([
        'order_id' => $order->id,
        'customer_id' => $this->customer->id,
        'surcharge_type' => 'waiting',
        'chargeable_tonnage' => 5,
    ]);
    $waiting = app(OrderChargeCalculator::class)->previewWaiting($order->fresh(), $charge);
    expect($waiting['loading'])->toBe(80)
        ->and($waiting['unloading'])->toBe(856);

    // 4. Bảng kê chuyến (/app/driver-monthly-km-report?tab=statement)
    $details = Livewire::test(DriverMonthlyKmTable::class)->instance()->loadDetails('today', '2026-11-29');
    $stmt = collect($details['statement'])->firstWhere('code', 'ASG-2753');

    expect($stmt)->not->toBeNull()
        ->and($stmt['driver'])->toBe('Hà Đình Thảo → Nguyễn Văn Nam')
        ->and($stmt['driverIds'])->toBe([$thao->id, $nam->id])
        ->and($stmt['operatingTime'])->toBe('826') // 1001 - 175
        ->and($stmt['waitingTime'])->toBe('826') // 482 + 344 (vẫn trừ 175' giao ca cho tài xế)
        ->and($stmt['durations'])->toBe(['80', '65', '856', '1001'])
        ->and($stmt['swapGapMinutes'])->toBe(175)
        ->and($stmt['driverWaits'])->toHaveCount(2)
        ->and($stmt['driverWaits'][0]['name'])->toBe('Hà Đình Thảo')
        ->and($stmt['driverWaits'][0]['minutes'])->toBe(482)
        ->and($stmt['driverWaits'][1]['name'])->toBe('Nguyễn Văn Nam')
        ->and($stmt['driverWaits'][1]['minutes'])->toBe(344);
});

test('swap during travel (left_pickup -> driver_swap -> arrived_delivery) keeps raw travel on vehicle column K and excludes unmanned gap from per-driver waiting', function () {
    // Kịch bản thực tế Trip #119 (56% các ca đảo lái trong DB):
    // Dự: đóng 21:27->05:53 (506'), đảo lái 06:01
    // Cửu: vào ca 07:52 (gap = 111'), đến trả 08:19 (travel thô 146' -> thực 35'), hạ xong 09:54 (95')
    $du = User::factory()->create(['name' => 'Vũ Minh Dự']);
    $cuu = User::factory()->create(['name' => 'Lê Văn Cửu']);

    $shiftDu = DriverShift::create(['driver_id' => $du->id, 'shift_type' => ShiftType::Full, 'start_time' => Carbon::parse('2026-11-16 09:43:00'), 'end_time' => Carbon::parse('2026-11-17 08:00:00')]);
    $shiftCuu = DriverShift::create(['driver_id' => $cuu->id, 'shift_type' => ShiftType::Full, 'start_time' => Carbon::parse('2026-11-17 07:52:00'), 'end_time' => Carbon::parse('2026-11-18 07:57:00')]);

    $trip = Trip::create([
        'trip_code' => 'CD-2026-11-16-119',
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => $cuu->id,
        'shift_id' => $shiftCuu->id,
        'status' => TripStatus::Completed,
        'started_at' => Carbon::parse('2026-11-16 21:26:00'),
        'completed_at' => Carbon::parse('2026-11-17 10:04:00'),
        'start_km' => 275784,
        'end_km' => 275802,
        'total_km' => 18,
        'total_km_loaded' => 7,
        'total_km_empty' => 11,
    ]);

    $order = Order::create([
        'order_code' => 'ASG-TRAVEL-SWAP',
        'type' => OrderType::Hhhk,
        'area_id' => $this->area->id,
        'customer_id' => $this->customer->id,
        'trip_id' => $trip->id,
        'pickup_location_id' => $this->pickup->id,
        'status' => OrderStatus::Completed,
        'created_by' => $this->admin->id,
    ]);

    $dp = OrderDeliveryPoint::create(['order_id' => $order->id, 'location_id' => $this->delivery->id, 'sequence' => 1, 'status' => OrderDeliveryPointStatus::Delivered]);

    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $du->id, 'shift_id' => $shiftDu->id, 'checkpoint_type' => CheckpointType::Started, 'km_reading' => 275784, 'occurred_at' => Carbon::parse('2026-11-16 21:26:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $du->id, 'shift_id' => $shiftDu->id, 'checkpoint_type' => CheckpointType::ArrivedPickup, 'km_reading' => 275792, 'occurred_at' => Carbon::parse('2026-11-16 21:27:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $du->id, 'shift_id' => $shiftDu->id, 'checkpoint_type' => CheckpointType::LeftPickup, 'km_reading' => 275792, 'occurred_at' => Carbon::parse('2026-11-17 05:53:00')]);
    $swapCp = TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $du->id, 'shift_id' => $shiftDu->id, 'checkpoint_type' => CheckpointType::DriverSwap, 'km_reading' => 275794, 'occurred_at' => Carbon::parse('2026-11-17 06:01:00')]);
    DriverSwap::create([
        'trip_id' => $trip->id,
        'from_driver_id' => $du->id,
        'to_driver_id' => $cuu->id,
        'from_shift_id' => $shiftDu->id,
        'to_shift_id' => $shiftCuu->id,
        'checkpoint_id' => $swapCp->id,
        'handover_km' => 275794,
        'reason' => DriverSwapReason::CargoNotUnloaded,
        'created_by' => $this->admin->id,
    ]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $cuu->id, 'shift_id' => $shiftCuu->id, 'checkpoint_type' => CheckpointType::ArrivedDelivery, 'km_reading' => 275799, 'occurred_at' => Carbon::parse('2026-11-17 08:19:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $cuu->id, 'shift_id' => $shiftCuu->id, 'checkpoint_type' => CheckpointType::Completed, 'km_reading' => 275799, 'occurred_at' => Carbon::parse('2026-11-17 09:54:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $cuu->id, 'shift_id' => $shiftCuu->id, 'checkpoint_type' => CheckpointType::End, 'km_reading' => 275802, 'occurred_at' => Carbon::parse('2026-11-17 10:04:00')]);

    $sheet = app(TripExcelExportService::class)->buildSpreadsheet(collect([loadTripForExport($trip)]))->getSheet(0);

    expect($sheet->getCell('K5')->getValue())->toBe(506)
        ->and($sheet->getCell('L5')->getValue())->toBe(146) // giữ nguyên thực tế xe (05:53 -> 08:19), không trừ 111' giao ca
        ->and($sheet->getCell('M5')->getValue())->toBe(0)
        ->and($sheet->getCell('N5')->getValue())->toBe(95)
        ->and($sheet->getCell('P5')->getValue())->toBe(747) // 506 + 146 + 95
        ->and($sheet->getCell('AE5')->getValue())->toBe(514) // 506 đóng + 8 di chuyển (05:53 -> 06:01)
        ->and($sheet->getCell('AF5')->getValue())->toBe("Đóng 16/11 21:27–17/11 05:53 (506') + Di chuyển 05:53–06:01 (8')")
        ->and($sheet->getCell('AK5')->getValue())->toBe('17/11/2026 07:52')
        ->and($sheet->getCell('AL5')->getValue())->toBe('17/11/2026 09:54')
        ->and($sheet->getCell('AM5')->getValue())->toBe(122) // 27 di chuyển (07:52 -> 08:19) + 95 hạ
        ->and($sheet->getCell('AN5')->getValue())->toBe("Di chuyển 07:52–08:19 (27') + Hạ 08:19–09:54 (95')");
});

test('swap during loading (arrived_pickup -> driver_swap -> left_pickup) keeps raw loading on column J and excludes unmanned gap from per-driver waiting', function () {
    // Kịch bản thực tế Trip #133 (12% các ca đảo lái trong DB):
    // Thích: đến đóng 22:33, đảo lái 06:17 (chờ đóng 464')
    // Thìn: vào ca 08:03 (gap = 106'), rời đóng 08:44 (chờ đóng 41'), đến trả 09:00 (16'), hạ xong 09:06 (6') -> tổng chờ 47'
    $thich = User::factory()->create(['name' => 'Trần Văn Thích']);
    $thin = User::factory()->create(['name' => 'Đỗ Văn Thìn']);

    $shiftThich = DriverShift::create(['driver_id' => $thich->id, 'shift_type' => ShiftType::Full, 'start_time' => Carbon::parse('2026-11-16 10:48:00'), 'end_time' => Carbon::parse('2026-11-17 08:00:00')]);
    $shiftThin = DriverShift::create(['driver_id' => $thin->id, 'shift_type' => ShiftType::Full, 'start_time' => Carbon::parse('2026-11-17 08:03:00'), 'end_time' => Carbon::parse('2026-11-18 08:00:00')]);

    $trip = Trip::create([
        'trip_code' => 'CD-2026-11-16-133',
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => $thin->id,
        'shift_id' => $shiftThin->id,
        'status' => TripStatus::Completed,
        'started_at' => Carbon::parse('2026-11-16 22:33:00'),
        'completed_at' => Carbon::parse('2026-11-17 09:16:00'),
        'start_km' => 153789,
        'end_km' => 153822,
        'total_km' => 33,
        'total_km_loaded' => 7,
        'total_km_empty' => 26,
    ]);

    $order = Order::create([
        'order_code' => 'ASG-LOAD-SWAP',
        'type' => OrderType::Hhhk,
        'area_id' => $this->area->id,
        'customer_id' => $this->customer->id,
        'trip_id' => $trip->id,
        'pickup_location_id' => $this->pickup->id,
        'status' => OrderStatus::Completed,
        'created_by' => $this->admin->id,
    ]);

    $dp = OrderDeliveryPoint::create(['order_id' => $order->id, 'location_id' => $this->delivery->id, 'sequence' => 1, 'status' => OrderDeliveryPointStatus::Delivered]);

    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $thich->id, 'shift_id' => $shiftThich->id, 'checkpoint_type' => CheckpointType::Started, 'km_reading' => 153789, 'occurred_at' => Carbon::parse('2026-11-16 22:33:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $thich->id, 'shift_id' => $shiftThich->id, 'checkpoint_type' => CheckpointType::ArrivedPickup, 'km_reading' => 153811, 'occurred_at' => Carbon::parse('2026-11-16 22:33:00')]);
    $swapCp = TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $thich->id, 'shift_id' => $shiftThich->id, 'checkpoint_type' => CheckpointType::DriverSwap, 'km_reading' => 153812, 'occurred_at' => Carbon::parse('2026-11-17 06:17:00')]);
    DriverSwap::create([
        'trip_id' => $trip->id,
        'from_driver_id' => $thich->id,
        'to_driver_id' => $thin->id,
        'from_shift_id' => $shiftThich->id,
        'to_shift_id' => $shiftThin->id,
        'checkpoint_id' => $swapCp->id,
        'handover_km' => 153812,
        'reason' => DriverSwapReason::CargoNotUnloaded,
        'created_by' => $this->admin->id,
    ]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $thin->id, 'shift_id' => $shiftThin->id, 'checkpoint_type' => CheckpointType::LeftPickup, 'km_reading' => 153812, 'occurred_at' => Carbon::parse('2026-11-17 08:44:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $thin->id, 'shift_id' => $shiftThin->id, 'checkpoint_type' => CheckpointType::ArrivedDelivery, 'km_reading' => 153818, 'occurred_at' => Carbon::parse('2026-11-17 09:00:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $thin->id, 'shift_id' => $shiftThin->id, 'checkpoint_type' => CheckpointType::Completed, 'km_reading' => 153818, 'occurred_at' => Carbon::parse('2026-11-17 09:06:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $thin->id, 'shift_id' => $shiftThin->id, 'checkpoint_type' => CheckpointType::End, 'km_reading' => 153822, 'occurred_at' => Carbon::parse('2026-11-17 09:16:00')]);

    $sheet = app(TripExcelExportService::class)->buildSpreadsheet(collect([loadTripForExport($trip)]))->getSheet(0);

    expect($sheet->getCell('K5')->getValue())->toBe(611) // giữ nguyên thực tế xe (22:33 -> 08:44), không trừ 106' giao ca
        ->and($sheet->getCell('L5')->getValue())->toBe(16)
        ->and($sheet->getCell('M5')->getValue())->toBe(0)
        ->and($sheet->getCell('N5')->getValue())->toBe(6)
        ->and($sheet->getCell('P5')->getValue())->toBe(633)
        ->and($sheet->getCell('AE5')->getValue())->toBe(464) // 22:33 -> 06:17
        ->and($sheet->getCell('AK5')->getValue())->toBe('17/11/2026 08:03')
        ->and($sheet->getCell('AL5')->getValue())->toBe('17/11/2026 09:06')
        ->and($sheet->getCell('AM5')->getValue())->toBe(63) // 41 đóng + 16 di chuyển + 6 hạ
        ->and($sheet->getCell('AN5')->getValue())->toBe("Đóng 08:03–08:44 (41') + Di chuyển 08:44–09:00 (16') + Hạ 09:00–09:06 (6')");
});

test('multi-swap with direct in-shift handover and shift-gap handover splits waiting time accurately across 3 drivers', function () {
    // 3 tài xế:
    // D1: đóng 08:00->08:30 (30'), đảo lái 09:00 (đang di chuyển)
    // D2: vào ca 10:00 (gap = 60'), đến giao 10:30 (travel = 30' + 30' = 60'), đảo lái TRỰC TIẾP 11:00 (D3 đã vào ca từ 08:00 -> gap = 0') -> D2 chờ hạ 30'
    // D3: nhận ngay 11:00, hạ xong 12:15 -> D3 chờ hạ 75'
    $d1 = User::factory()->create(['name' => 'Lái Một']);
    $d2 = User::factory()->create(['name' => 'Lái Hai']);
    $d3 = User::factory()->create(['name' => 'Lái Ba']);

    $s1 = DriverShift::create(['driver_id' => $d1->id, 'shift_type' => ShiftType::Full, 'start_time' => Carbon::parse('2026-11-28 20:00:00'), 'end_time' => Carbon::parse('2026-11-29 09:10:00')]);
    $s2 = DriverShift::create(['driver_id' => $d2->id, 'shift_type' => ShiftType::Full, 'start_time' => Carbon::parse('2026-11-29 10:00:00'), 'end_time' => Carbon::parse('2026-11-29 18:00:00')]);
    $s3 = DriverShift::create(['driver_id' => $d3->id, 'shift_type' => ShiftType::Full, 'start_time' => Carbon::parse('2026-11-29 08:00:00'), 'end_time' => Carbon::parse('2026-11-29 18:00:00')]);

    $trip = Trip::create([
        'trip_code' => 'CD-MULTI-3DRV',
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => $d3->id,
        'shift_id' => $s3->id,
        'status' => TripStatus::Completed,
        'started_at' => Carbon::parse('2026-11-29 08:00:00'),
        'completed_at' => Carbon::parse('2026-11-29 12:25:00'),
        'start_km' => 2000,
        'end_km' => 2050,
        'total_km' => 50,
        'total_km_loaded' => 45,
        'total_km_empty' => 5,
    ]);

    $order = Order::create([
        'order_code' => 'ASG-MULTI-3DRV',
        'type' => OrderType::Hhhk,
        'area_id' => $this->area->id,
        'customer_id' => $this->customer->id,
        'trip_id' => $trip->id,
        'pickup_location_id' => $this->pickup->id,
        'status' => OrderStatus::Completed,
        'created_by' => $this->admin->id,
    ]);

    $dp = OrderDeliveryPoint::create(['order_id' => $order->id, 'location_id' => $this->delivery->id, 'sequence' => 1, 'status' => OrderDeliveryPointStatus::Delivered]);

    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $d1->id, 'shift_id' => $s1->id, 'checkpoint_type' => CheckpointType::Started, 'km_reading' => 2000, 'occurred_at' => Carbon::parse('2026-11-29 08:00:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $d1->id, 'shift_id' => $s1->id, 'checkpoint_type' => CheckpointType::ArrivedPickup, 'km_reading' => 2000, 'occurred_at' => Carbon::parse('2026-11-29 08:00:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $d1->id, 'shift_id' => $s1->id, 'checkpoint_type' => CheckpointType::LeftPickup, 'km_reading' => 2000, 'occurred_at' => Carbon::parse('2026-11-29 08:30:00')]);
    $sw1 = TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $d1->id, 'shift_id' => $s1->id, 'checkpoint_type' => CheckpointType::DriverSwap, 'km_reading' => 2020, 'occurred_at' => Carbon::parse('2026-11-29 09:00:00')]);
    DriverSwap::create(['trip_id' => $trip->id, 'from_driver_id' => $d1->id, 'to_driver_id' => $d2->id, 'from_shift_id' => $s1->id, 'to_shift_id' => $s2->id, 'checkpoint_id' => $sw1->id, 'handover_km' => 2020, 'reason' => DriverSwapReason::CargoNotUnloaded, 'created_by' => $this->admin->id]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $d2->id, 'shift_id' => $s2->id, 'checkpoint_type' => CheckpointType::ArrivedDelivery, 'km_reading' => 2045, 'occurred_at' => Carbon::parse('2026-11-29 10:30:00')]);
    $sw2 = TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $d2->id, 'shift_id' => $s2->id, 'checkpoint_type' => CheckpointType::DriverSwap, 'km_reading' => 2045, 'occurred_at' => Carbon::parse('2026-11-29 11:00:00')]);
    DriverSwap::create(['trip_id' => $trip->id, 'from_driver_id' => $d2->id, 'to_driver_id' => $d3->id, 'from_shift_id' => $s2->id, 'to_shift_id' => $s3->id, 'checkpoint_id' => $sw2->id, 'handover_km' => 2045, 'reason' => DriverSwapReason::CargoNotUnloaded, 'created_by' => $this->admin->id]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $d3->id, 'shift_id' => $s3->id, 'checkpoint_type' => CheckpointType::Completed, 'km_reading' => 2045, 'occurred_at' => Carbon::parse('2026-11-29 12:15:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $d3->id, 'shift_id' => $s3->id, 'checkpoint_type' => CheckpointType::End, 'km_reading' => 2050, 'occurred_at' => Carbon::parse('2026-11-29 12:25:00')]);

    $sheet = app(TripExcelExportService::class)->buildSpreadsheet(collect([loadTripForExport($trip)]))->getSheet(0);

    expect($sheet->getCell('K5')->getValue())->toBe(30)
        ->and($sheet->getCell('L5')->getValue())->toBe(120) // giữ nguyên thực tế xe (08:30 -> 10:30), không trừ 60' giao ca
        ->and($sheet->getCell('M5')->getValue())->toBe(0)
        ->and($sheet->getCell('N5')->getValue())->toBe(105) // 30 + 75 (swap 2 gap = 0)
        ->and($sheet->getCell('P5')->getValue())->toBe(255)
        ->and($sheet->getCell('AB5')->getValue())->toBe('Lái Một')
        ->and($sheet->getCell('AE5')->getValue())->toBe(60) // 30 đóng + 30 di chuyển (08:30 -> 09:00)
        ->and($sheet->getCell('AF5')->getValue())->toBe("Đóng 08:00–08:30 (30') + Di chuyển 08:30–09:00 (30')")
        ->and($sheet->getCell('AH5')->getValue())->toBe('Lái Hai')
        ->and($sheet->getCell('AK5')->getValue())->toBe('29/11/2026 10:00')
        ->and($sheet->getCell('AL4')->getValue())->toBe('Thời gian hoàn thành hoặc đảo lái tiếp')
        ->and($sheet->getCell('AL5')->getValue())->toBe('29/11/2026 11:00')
        ->and($sheet->getCell('AM5')->getValue())->toBe(60) // 30 di chuyển (10:00 -> 10:30) + 30 hạ (10:30 -> 11:00)
        ->and($sheet->getCell('AN5')->getValue())->toBe("Di chuyển 10:00–10:30 (30') + Hạ 10:30–11:00 (30')")
        ->and($sheet->getCell('AO4')->getValue())->toBe('Họ tên lái xe đảo lái 2')
        ->and($sheet->getCell('AO5')->getValue())->toBe('Lái Ba')
        ->and($sheet->getCell('AR4')->getValue())->toBe('Thời gian nhận ca')
        ->and($sheet->getCell('AR5')->getValue())->toBe('29/11/2026 11:00')
        ->and($sheet->getCell('AS4')->getValue())->toBe('Thời gian hoàn thành')
        ->and($sheet->getCell('AS5')->getValue())->toBe('29/11/2026 12:15')
        ->and($sheet->getCell('AT4')->getValue())->toBe('TG chờ (phút)')
        ->and($sheet->getCell('AT5')->getValue())->toBe(75)
        ->and($sheet->getCell('AU4')->getValue())->toBe('Chi tiết TG chờ')
        ->and($sheet->getCell('AU5')->getValue())->toBe("Hạ 11:00–12:15 (75')");
});

test('route travel time benchmark splits travel column L and warehouse entry column M while swap waiting sums to total trip duration', function () {
    RouteTravelTime::create([
        'from_location_id' => $this->pickup->id,
        'to_location_id' => $this->delivery->id,
        'standard_minutes' => 60,
        'is_active' => true,
    ]);

    $ha = User::factory()->create(['name' => 'Trần Văn Hà']);
    $ket = User::factory()->create(['name' => 'Tạ Văn Kết']);

    $shiftHa = DriverShift::create(['driver_id' => $ha->id, 'shift_type' => ShiftType::Full, 'start_time' => Carbon::parse('2026-11-30 08:00:00'), 'end_time' => Carbon::parse('2026-11-30 18:00:00')]);
    $shiftKet = DriverShift::create(['driver_id' => $ket->id, 'shift_type' => ShiftType::Full, 'start_time' => Carbon::parse('2026-11-30 17:00:00'), 'end_time' => Carbon::parse('2026-12-01 08:00:00')]);

    $trip = Trip::create([
        'trip_code' => 'CD-3047',
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => $ket->id,
        'shift_id' => $shiftKet->id,
        'status' => TripStatus::Completed,
        'started_at' => Carbon::parse('2026-11-30 14:00:00'),
        'completed_at' => Carbon::parse('2026-12-01 00:00:00'),
        'start_km' => 1000,
        'end_km' => 1062,
        'total_km' => 62,
        'total_km_loaded' => 57,
        'total_km_empty' => 5,
    ]);

    $order = Order::create([
        'order_code' => 'ASG-3047-TEST',
        'type' => OrderType::Hhhk,
        'area_id' => $this->area->id,
        'customer_id' => $this->customer->id,
        'trip_id' => $trip->id,
        'pickup_location_id' => $this->pickup->id,
        'status' => OrderStatus::Completed,
        'created_by' => $this->admin->id,
    ]);

    $dp = OrderDeliveryPoint::create(['order_id' => $order->id, 'location_id' => $this->delivery->id, 'sequence' => 1, 'status' => OrderDeliveryPointStatus::Delivered]);

    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $ha->id, 'shift_id' => $shiftHa->id, 'checkpoint_type' => CheckpointType::Started, 'km_reading' => 1000, 'occurred_at' => Carbon::parse('2026-11-30 14:00:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $ha->id, 'shift_id' => $shiftHa->id, 'checkpoint_type' => CheckpointType::ArrivedPickup, 'km_reading' => 1000, 'occurred_at' => Carbon::parse('2026-11-30 14:00:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $ha->id, 'shift_id' => $shiftHa->id, 'checkpoint_type' => CheckpointType::LeftPickup, 'km_reading' => 1000, 'occurred_at' => Carbon::parse('2026-11-30 15:42:00')]);
    $swapCp = TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $ha->id, 'shift_id' => $shiftHa->id, 'checkpoint_type' => CheckpointType::DriverSwap, 'km_reading' => 1053, 'occurred_at' => Carbon::parse('2026-11-30 17:30:00')]);
    DriverSwap::create([
        'trip_id' => $trip->id,
        'from_driver_id' => $ha->id,
        'to_driver_id' => $ket->id,
        'from_shift_id' => $shiftHa->id,
        'to_shift_id' => $shiftKet->id,
        'checkpoint_id' => $swapCp->id,
        'handover_km' => 1053,
        'reason' => DriverSwapReason::CargoNotUnloaded,
        'created_by' => $this->admin->id,
    ]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $ket->id, 'shift_id' => $shiftKet->id, 'checkpoint_type' => CheckpointType::ArrivedDelivery, 'km_reading' => 1057, 'occurred_at' => Carbon::parse('2026-11-30 23:37:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $ket->id, 'shift_id' => $shiftKet->id, 'checkpoint_type' => CheckpointType::Completed, 'km_reading' => 1057, 'occurred_at' => Carbon::parse('2026-12-01 00:00:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $ket->id, 'shift_id' => $shiftKet->id, 'checkpoint_type' => CheckpointType::End, 'km_reading' => 1062, 'occurred_at' => Carbon::parse('2026-12-01 00:00:00')]);

    $sheet = app(TripExcelExportService::class)->buildSpreadsheet(collect([loadTripForExport($trip)]))->getSheet(0);

    // H = xe chạy 15:42 + định mức 60' (thực tế 475' vượt định mức nên lấy định mức)
    expect($sheet->getCell('H4')->getValue())->toBe('Thời gian di chuyển trung bình')
        ->and($sheet->getCell('H5')->getValue())->toBe('30/11/2026 16:42')
        ->and($sheet->getCell('I5')->getValue())->toBe('30/11/2026 23:37')
        ->and($sheet->getCell('K5')->getValue())->toBe(102)
        ->and($sheet->getCell('L5')->getValue())->toBe(60)
        ->and($sheet->getCell('M5')->getValue())->toBe(415)
        ->and($sheet->getCell('N5')->getValue())->toBe(23)
        ->and($sheet->getCell('P5')->getValue())->toBe(600)
        ->and($sheet->getCell('AE5')->getValue())->toBe(210)
        ->and($sheet->getCell('AF5')->getValue())->toBe("Đóng 14:00–15:42 (102') + Di chuyển 15:42–17:30 (108')")
        ->and($sheet->getCell('AM5')->getValue())->toBe(390)
        ->and($sheet->getCell('AN5')->getValue())->toBe("Di chuyển 17:30–23:37 (367') + Hạ 30/11 23:37–01/12 00:00 (23')");
});

test('multi-point order splits travel column L and warehouse entry column M leg-by-leg using route benchmarks', function () {
    $drop2 = Location::create(['code' => 'SEV', 'name' => 'SEV', 'lat' => 21.25, 'lng' => 105.9, 'loc_type' => 'delivery', 'is_active' => true]);

    // Chặng 1: ALSB -> NBA chuẩn 30', thực tế 44' -> K1 = 30', L1 = 14'
    // Chặng 2: NBA -> SEV chuẩn 35', thực tế 10' -> K2 = 10', L2 = 0'
    // Tổng: K = 40', L = 14' (thay vì lấy theo cặp ALSB -> SEV)
    RouteTravelTime::create(['from_location_id' => $this->pickup->id, 'to_location_id' => $this->delivery->id, 'standard_minutes' => 30, 'is_active' => true]);
    RouteTravelTime::create(['from_location_id' => $this->delivery->id, 'to_location_id' => $drop2->id, 'standard_minutes' => 35, 'is_active' => true]);

    $driver = User::factory()->create(['name' => 'Nguyễn Văn Multi']);
    $trip = Trip::create([
        'trip_code' => 'CD-MULTI-LEG',
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => $driver->id,
        'status' => TripStatus::Completed,
        'started_at' => Carbon::parse('2026-12-01 11:19:00'),
        'completed_at' => Carbon::parse('2026-12-01 17:21:00'),
    ]);

    $order = Order::create([
        'order_code' => 'ASG-MULTI-LEG',
        'type' => OrderType::Hhhk,
        'area_id' => $this->area->id,
        'customer_id' => $this->customer->id,
        'trip_id' => $trip->id,
        'pickup_location_id' => $this->pickup->id,
        'status' => OrderStatus::Completed,
        'created_by' => $this->admin->id,
    ]);

    $dp1 = OrderDeliveryPoint::create(['order_id' => $order->id, 'location_id' => $this->delivery->id, 'sequence' => 1, 'status' => OrderDeliveryPointStatus::Delivered]);
    $dp2 = OrderDeliveryPoint::create(['order_id' => $order->id, 'location_id' => $drop2->id, 'sequence' => 2, 'status' => OrderDeliveryPointStatus::Delivered]);

    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $driver->id, 'checkpoint_type' => CheckpointType::ArrivedPickup, 'occurred_at' => Carbon::parse('2026-12-01 11:19:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $driver->id, 'checkpoint_type' => CheckpointType::LeftPickup, 'occurred_at' => Carbon::parse('2026-12-01 13:40:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp1->id, 'driver_id' => $driver->id, 'checkpoint_type' => CheckpointType::ArrivedDelivery, 'occurred_at' => Carbon::parse('2026-12-01 14:24:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp1->id, 'driver_id' => $driver->id, 'checkpoint_type' => CheckpointType::Completed, 'occurred_at' => Carbon::parse('2026-12-01 14:35:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp2->id, 'driver_id' => $driver->id, 'checkpoint_type' => CheckpointType::ArrivedDelivery, 'occurred_at' => Carbon::parse('2026-12-01 14:45:00')]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp2->id, 'driver_id' => $driver->id, 'checkpoint_type' => CheckpointType::Completed, 'occurred_at' => Carbon::parse('2026-12-01 17:21:00')]);

    $sheet = app(TripExcelExportService::class)->buildSpreadsheet(collect([loadTripForExport($trip)]))->getSheet(0);

    expect($sheet->getCell('K5')->getValue())->toBe(141)
        ->and($sheet->getCell('L5')->getValue())->toBe(40)
        ->and($sheet->getCell('M5')->getValue())->toBe(14)
        ->and($sheet->getCell('N5')->getValue())->toBe(167)
        ->and($sheet->getCell('P5')->getValue())->toBe(362)
        ->and($sheet->getCell('AE5')->getValue())->toBe(362);
});

test('swap back to the first driver keeps three driver segments with their own waiting time and km', function () {
    // Chung → Vinh → Chung (như ASG-5051): lần trả lại cho tài xế đầu không được gộp vào đoạn của Vinh.
    $d1 = User::factory()->create(['name' => 'Lái Một']);
    $d2 = User::factory()->create(['name' => 'Lái Hai']);

    $s1 = DriverShift::create(['driver_id' => $d1->id, 'shift_type' => ShiftType::Full, 'start_time' => Carbon::parse('2026-11-28 20:00:00'), 'end_time' => Carbon::parse('2026-11-29 09:10:00')]);
    $s2 = DriverShift::create(['driver_id' => $d2->id, 'shift_type' => ShiftType::Full, 'start_time' => Carbon::parse('2026-11-29 08:00:00'), 'end_time' => Carbon::parse('2026-11-29 18:00:00')]);
    $s3 = DriverShift::create(['driver_id' => $d1->id, 'shift_type' => ShiftType::Full, 'start_time' => Carbon::parse('2026-11-29 10:50:00'), 'end_time' => Carbon::parse('2026-11-29 18:00:00')]);

    $trip = Trip::create([
        'trip_code' => 'CD-ABA',
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => $d1->id,
        'shift_id' => $s3->id,
        'status' => TripStatus::Completed,
        'started_at' => Carbon::parse('2026-11-29 08:00:00'),
        'completed_at' => Carbon::parse('2026-11-29 12:25:00'),
        'start_km' => 2000,
        'end_km' => 2050,
        'total_km' => 50,
        'total_km_loaded' => 45,
        'total_km_empty' => 5,
    ]);

    $order = Order::create([
        'order_code' => 'ASG-ABA',
        'type' => OrderType::Hhhk,
        'area_id' => $this->area->id,
        'customer_id' => $this->customer->id,
        'trip_id' => $trip->id,
        'pickup_location_id' => $this->pickup->id,
        'status' => OrderStatus::Completed,
        'created_by' => $this->admin->id,
    ]);

    $dp = OrderDeliveryPoint::create(['order_id' => $order->id, 'location_id' => $this->delivery->id, 'sequence' => 1, 'status' => OrderDeliveryPointStatus::Delivered]);

    $cp = fn (User $driver, DriverShift $shift, CheckpointType $type, float $km, string $at, bool $atDelivery = false): TripCheckpoint => TripCheckpoint::create([
        'trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $atDelivery ? $dp->id : null,
        'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => $type, 'km_reading' => $km, 'occurred_at' => Carbon::parse($at),
    ]);

    $cp($d1, $s1, CheckpointType::Started, 2000, '2026-11-29 08:00:00');
    $cp($d1, $s1, CheckpointType::ArrivedPickup, 2000, '2026-11-29 08:00:00');
    $cp($d1, $s1, CheckpointType::LeftPickup, 2000, '2026-11-29 08:30:00');
    $sw1 = $cp($d1, $s1, CheckpointType::DriverSwap, 2020, '2026-11-29 09:00:00');
    DriverSwap::create(['trip_id' => $trip->id, 'from_driver_id' => $d1->id, 'to_driver_id' => $d2->id, 'from_shift_id' => $s1->id, 'to_shift_id' => $s2->id, 'checkpoint_id' => $sw1->id, 'handover_km' => 2020, 'reason' => DriverSwapReason::CargoNotUnloaded, 'created_by' => $this->admin->id]);
    $cp($d2, $s2, CheckpointType::ArrivedDelivery, 2045, '2026-11-29 10:30:00', true);
    $sw2 = $cp($d2, $s2, CheckpointType::DriverSwap, 2045, '2026-11-29 11:00:00');
    DriverSwap::create(['trip_id' => $trip->id, 'from_driver_id' => $d2->id, 'to_driver_id' => $d1->id, 'from_shift_id' => $s2->id, 'to_shift_id' => $s3->id, 'checkpoint_id' => $sw2->id, 'handover_km' => 2045, 'reason' => DriverSwapReason::CargoNotUnloaded, 'created_by' => $this->admin->id]);
    $cp($d1, $s3, CheckpointType::Completed, 2045, '2026-11-29 12:15:00', true);
    $cp($d1, $s3, CheckpointType::End, 2050, '2026-11-29 12:25:00', true);

    $sheet = app(TripExcelExportService::class)->buildSpreadsheet(collect([loadTripForExport($trip)]))->getSheet(0);

    expect($sheet->getCell('AB5')->getValue())->toBe('Lái Một')
        ->and($sheet->getCell('AC5')->getValue())->toEqual(20.0)
        ->and($sheet->getCell('AE5')->getValue())->toBe(60)
        ->and($sheet->getCell('AH5')->getValue())->toBe('Lái Hai')
        ->and($sheet->getCell('AI5')->getValue())->toEqual(25.0)
        ->and($sheet->getCell('AL5')->getValue())->toBe('29/11/2026 11:00')
        ->and($sheet->getCell('AM5')->getValue())->toBe(120) // di chuyển 09:00–10:30 + hạ 10:30–11:00
        ->and($sheet->getCell('AO5')->getValue())->toBe('Lái Một')
        ->and($sheet->getCell('AP5')->getValue())->toEqual(0.0)
        ->and($sheet->getCell('AQ5')->getValue())->toEqual(5.0)
        ->and($sheet->getCell('AR5')->getValue())->toBe('29/11/2026 11:00')
        ->and($sheet->getCell('AT5')->getValue())->toBe(75);
});
