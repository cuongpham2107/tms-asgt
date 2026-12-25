<?php

use App\Enums\CheckpointType;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Filament\Pages\VehicleDispatchBoard;
use App\Filament\Widgets\BillingOverviewStatsWidget;
use App\Filament\Widgets\DispatchActionRequiredWidget;
use App\Filament\Widgets\ExternalRevenueChartWidget;
use App\Filament\Widgets\FleetComplianceAlertWidget;
use App\Filament\Widgets\HhhkVolumeTrendChartWidget;
use App\Filament\Widgets\OperationsKpiTrendChartWidget;
use App\Filament\Widgets\OperationsStatsWidget;
use App\Filament\Widgets\OrderAreaChartWidget;
use App\Filament\Widgets\OrderStatusChartWidget;
use App\Filament\Widgets\OrderTypeChartWidget;
use App\Filament\Widgets\RentedVehicleTrendChartWidget;
use App\Filament\Widgets\TopCustomerBillingWidget;
use App\Filament\Widgets\TripKmTrendChartWidget;
use App\Filament\Widgets\TripOperatingTimeChartWidget;
use App\Filament\Widgets\TripTrendChartWidget;
use App\Filament\Widgets\VehicleKmOverChartWidget;
use App\Filament\Widgets\VehicleKmOverCostTrendChartWidget;
use App\Filament\Widgets\VehicleStatusChartWidget;
use App\Models\Area;
use App\Models\Customer;
use App\Models\DriverShift;
use App\Models\Order;
use App\Models\OrderCharge;
use App\Models\Trip;
use App\Models\TripCheckpoint;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleKmCycle;
use Carbon\Carbon;
use Database\Seeders\RolePermissionMatrixSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Role::firstOrCreate(['name' => 'driver', 'guard_name' => 'web']);
    RolePermissionMatrixSeeder::syncRolesAndPermissions();
    $admin = User::factory()->create(['is_active' => true]);
    $admin->assignRole('super_admin');
    $this->actingAs($admin);
});

test('dashboard page renders successfully without map and calendar', function () {
    $this->get('/app')
        ->assertSuccessful()
        ->assertDontSee('vehicle-map')
        ->assertDontSee('DriverShiftCalendarWidget')
        ->assertSee('Bảng điều hành Vận tải');
});

test('operations stats widget renders successfully with company and rented vehicle stats', function () {
    Vehicle::factory()->create([
        'type' => VehicleOwnerType::Company,
        'status' => VehicleStatus::On,
        'is_active' => true,
    ]);
    Vehicle::factory()->create([
        'type' => VehicleOwnerType::Company,
        'status' => VehicleStatus::Off,
        'is_active' => true,
    ]);
    // Xe ON nhưng đang đi BDSC: không tính là sẵn sàng.
    $bdscVehicle = Vehicle::factory()->create([
        'type' => VehicleOwnerType::Company,
        'status' => VehicleStatus::On,
        'is_active' => true,
    ]);
    Trip::factory()->create([
        'vehicle_id' => $bdscVehicle->id,
        'driver_id' => User::factory()->create()->id,
        'is_bdsc' => true,
        'status' => TripStatus::Started,
        'started_at' => now(),
    ]);

    $driver = User::factory()->create();
    $driver->assignRole('driver');
    DriverShift::create([
        'driver_id' => $driver->id,
        'shift_type' => 'full',
        'start_time' => now(),
    ]);

    Vehicle::factory()->create([
        'type' => VehicleOwnerType::Rent,
        'status' => VehicleStatus::On,
        'is_active' => true,
        'current_driver_id' => $driver->id,
    ]);

    Livewire::test(OperationsStatsWidget::class)
        ->assertStatus(200)
        ->assertSee('Xe công ty sẵn sàng')
        ->assertSee('1 / 3')
        ->assertSee('Xe thuê làm việc')
        ->assertHasNoErrors();
});

test('trip trend chart widget renders successfully and handles filters', function () {
    Livewire::test(TripTrendChartWidget::class)
        ->set('filter', '7days')
        ->assertStatus(200)
        ->assertHasNoErrors()
        ->set('filter', '30days')
        ->assertStatus(200)
        ->assertHasNoErrors()
        ->set('filter', 'month')
        ->assertStatus(200)
        ->assertHasNoErrors()
        ->set('filter', 'weekly')
        ->assertStatus(200)
        ->assertHasNoErrors()
        ->set('filter', 'monthly')
        ->assertStatus(200)
        ->assertHasNoErrors();
});

test('trip km trend chart aggregates total, loaded, and empty km per 8h-8h+ shift bucket', function () {
    $this->travelTo(Carbon::parse('2026-11-28 15:00:00'));

    Trip::factory()->create([
        'status' => TripStatus::Completed,
        'started_at' => Carbon::parse('2026-11-28 09:00:00'),
        'completed_at' => Carbon::parse('2026-11-28 11:30:00'),
        'total_km' => 120.0,
        'total_km_loaded' => 90.0,
        'total_km_empty' => 30.0,
    ]);

    Trip::factory()->create([
        'status' => TripStatus::Completed,
        'started_at' => Carbon::parse('2026-11-27 10:00:00'),
        'completed_at' => Carbon::parse('2026-11-27 14:00:00'),
        'total_km' => 200.0,
        'total_km_loaded' => 150.0,
        'total_km_empty' => 50.0,
    ]);

    $widget = new TripKmTrendChartWidget;
    $widget->filter = '7days';
    $data = (fn (): array => $this->getData())->call($widget);

    expect(end($data['datasets'][0]['data']))->toBe(120.0)
        ->and(prev($data['datasets'][0]['data']))->toBe(200.0)
        ->and(end($data['datasets'][1]['data']))->toBe(90.0)
        ->and(end($data['datasets'][2]['data']))->toBe(30.0);

    Livewire::test(TripKmTrendChartWidget::class)
        ->assertStatus(200)
        ->assertSee('120 km')
        ->set('filter', 'weekly')
        ->assertStatus(200)
        ->set('filter', 'monthly')
        ->assertStatus(200)
        ->assertHasNoErrors();
});

test('trip operating time chart measures from arrived_pickup to final completed delivery point', function () {
    $this->travelTo(Carbon::parse('2026-11-28 15:00:00'));

    $companyVehicle = Vehicle::factory()->create(['type' => VehicleOwnerType::Company]);
    $rentVehicle = Vehicle::factory()->create(['type' => VehicleOwnerType::Rent]);

    $companyTrip = Trip::factory()->create([
        'vehicle_id' => $companyVehicle->id,
        'status' => TripStatus::Completed,
        'is_empty_run' => false,
        'started_at' => Carbon::parse('2026-11-28 08:30:00'),
        'completed_at' => Carbon::parse('2026-11-28 14:00:00'),
    ]);
    // Đến đóng hàng 09:00 -> giao xong điểm 1 lúc 11:00 -> giao xong điểm cuối lúc 12:30 = 3.5h
    TripCheckpoint::create(['trip_id' => $companyTrip->id, 'checkpoint_type' => CheckpointType::ArrivedPickup, 'occurred_at' => Carbon::parse('2026-11-28 09:00:00')]);
    TripCheckpoint::create(['trip_id' => $companyTrip->id, 'checkpoint_type' => CheckpointType::Completed, 'occurred_at' => Carbon::parse('2026-11-28 11:00:00')]);
    TripCheckpoint::create(['trip_id' => $companyTrip->id, 'checkpoint_type' => CheckpointType::Completed, 'occurred_at' => Carbon::parse('2026-11-28 12:30:00')]);

    $rentTrip = Trip::factory()->create([
        'vehicle_id' => $rentVehicle->id,
        'status' => TripStatus::Completed,
        'is_empty_run' => false,
        'started_at' => Carbon::parse('2026-11-28 09:30:00'),
        'completed_at' => Carbon::parse('2026-11-28 13:00:00'),
    ]);
    // Đến đóng hàng 10:00 -> giao xong điểm cuối 11:30 = 1.5h
    TripCheckpoint::create(['trip_id' => $rentTrip->id, 'checkpoint_type' => CheckpointType::ArrivedPickup, 'occurred_at' => Carbon::parse('2026-11-28 10:00:00')]);
    TripCheckpoint::create(['trip_id' => $rentTrip->id, 'checkpoint_type' => CheckpointType::Completed, 'occurred_at' => Carbon::parse('2026-11-28 11:30:00')]);

    $widget = new TripOperatingTimeChartWidget;
    $widget->filter = '7days';
    $data = (fn (): array => $this->getData())->call($widget);

    expect(end($data['datasets'][0]['data']))->toBe(5.0)
        ->and(end($data['datasets'][1]['data']))->toBe(3.5)
        ->and(end($data['datasets'][2]['data']))->toBe(1.5);

    Livewire::test(TripOperatingTimeChartWidget::class)
        ->assertStatus(200)
        ->assertSee('5,0 giờ')
        ->assertSee('2 xe')
        ->set('filter', 'weekly')
        ->assertStatus(200)
        ->set('filter', 'monthly')
        ->assertStatus(200)
        ->assertHasNoErrors();
});

test('rented vehicle trend chart splits normal, ANHK, and special rented vehicles per 8h-8h+ bucket', function () {
    $this->travelTo(Carbon::parse('2026-11-28 15:00:00'));

    $normalRent = Vehicle::factory()->create(['type' => VehicleOwnerType::Rent, 'vehicle_type' => VehicleType::Normal]);
    $anhkRent = Vehicle::factory()->create(['type' => VehicleOwnerType::Rent, 'vehicle_type' => VehicleType::AviationSecurity]);
    $coldRent = Vehicle::factory()->create(['type' => VehicleOwnerType::Rent, 'vehicle_type' => VehicleType::Cold]);
    $companyVehicle = Vehicle::factory()->create(['type' => VehicleOwnerType::Company, 'vehicle_type' => VehicleType::Normal]);

    // 2 chuyến cùng 1 xe thuê thường -> tính 1 đầu xe thường, 2 lượt chuyến
    Trip::factory()->create(['vehicle_id' => $normalRent->id, 'status' => TripStatus::Completed, 'started_at' => Carbon::parse('2026-11-28 09:00:00'), 'completed_at' => Carbon::parse('2026-11-28 10:00:00')]);
    Trip::factory()->create(['vehicle_id' => $normalRent->id, 'status' => TripStatus::Completed, 'started_at' => Carbon::parse('2026-11-28 11:00:00'), 'completed_at' => Carbon::parse('2026-11-28 12:00:00')]);
    // 1 chuyến xe thuê chứng chỉ ANHK
    Trip::factory()->create(['vehicle_id' => $anhkRent->id, 'status' => TripStatus::Completed, 'started_at' => Carbon::parse('2026-11-28 12:00:00'), 'completed_at' => Carbon::parse('2026-11-28 13:00:00')]);
    // 1 chuyến xe thuê đặc biệt (xe lạnh)
    Trip::factory()->create(['vehicle_id' => $coldRent->id, 'status' => TripStatus::Delivering, 'started_at' => Carbon::parse('2026-11-28 13:00:00')]);
    // Xe công ty không tính vào biểu đồ xe thuê
    Trip::factory()->create(['vehicle_id' => $companyVehicle->id, 'status' => TripStatus::Completed, 'started_at' => Carbon::parse('2026-11-28 09:00:00'), 'completed_at' => Carbon::parse('2026-11-28 10:00:00')]);

    $widget = new RentedVehicleTrendChartWidget;
    $widget->filter = '7days';
    $data = (fn (): array => $this->getData())->call($widget);

    expect(end($data['datasets'][0]['data']))->toBe(3)
        ->and(end($data['datasets'][1]['data']))->toBe(1)
        ->and(end($data['datasets'][2]['data']))->toBe(1)
        ->and(end($data['datasets'][3]['data']))->toBe(1);

    Livewire::test(RentedVehicleTrendChartWidget::class)
        ->assertStatus(200)
        ->assertSee('3 xe')
        ->assertSee('4 lượt chuyến')
        ->set('filter', 'weekly')
        ->assertStatus(200)
        ->set('filter', 'monthly')
        ->assertStatus(200)
        ->assertHasNoErrors();
});

test('order type chart widget renders percentage mix and 2-line trends across shift filters', function () {
    $this->travelTo(Carbon::parse('2026-11-28 15:00:00'));

    $area = Area::create(['code' => 'NBA', 'name' => 'Nội Bài', 'is_active' => true]);
    $customer = Customer::create(['code' => 'CUST-OT', 'name' => 'Khách Loại Hàng', 'is_active' => true]);

    // 3 đơn HHHK (2 hôm nay, 1 hôm qua) + 1 đơn Hàng ngoài hôm nay => 75% HHHK, 25% Hàng ngoài
    foreach (['2026-11-28 09:00:00', '2026-11-28 11:00:00', '2026-11-27 10:00:00'] as $idx => $dt) {
        Order::create([
            'order_code' => 'ORD-HHHK-'.$idx,
            'type' => OrderType::Hhhk,
            'area_id' => $area->id,
            'customer_id' => $customer->id,
            'status' => OrderStatus::Completed,
            'planned_loading_at' => Carbon::parse($dt),
            'created_by' => auth()->id(),
        ]);
    }

    Order::create([
        'order_code' => 'ORD-EXT-1',
        'type' => OrderType::External,
        'area_id' => $area->id,
        'customer_id' => $customer->id,
        'status' => OrderStatus::Assigned,
        'planned_loading_at' => Carbon::parse('2026-11-28 10:00:00'),
        'created_by' => auth()->id(),
    ]);

    // Nháp & Đã huỷ phải bị loại trừ
    Order::create([
        'order_code' => 'ORD-DRAFT-OT',
        'type' => OrderType::External,
        'area_id' => $area->id,
        'customer_id' => $customer->id,
        'status' => OrderStatus::Draft,
        'planned_loading_at' => Carbon::parse('2026-11-28 12:00:00'),
        'created_by' => auth()->id(),
    ]);
    Order::create([
        'order_code' => 'ORD-CANCEL-OT',
        'type' => OrderType::Hhhk,
        'area_id' => $area->id,
        'customer_id' => $customer->id,
        'status' => OrderStatus::Cancelled,
        'planned_loading_at' => Carbon::parse('2026-11-28 12:30:00'),
        'created_by' => auth()->id(),
    ]);

    $widget = new OrderTypeChartWidget;
    $widget->filter = '7days';
    $data = (fn (): array => $this->getData())->call($widget);

    expect($data['datasets'])->toHaveCount(2)
        ->and(end($data['datasets'][0]['data']))->toBe(2)
        ->and(prev($data['datasets'][0]['data']))->toBe(1)
        ->and(end($data['datasets'][1]['data']))->toBe(1);

    Livewire::test(OrderTypeChartWidget::class)
        ->assertStatus(200)
        ->assertSee('75%')
        ->assertSee('25%')
        ->assertSee('3 đơn')
        ->assertSee('1 đơn')
        ->set('filter', '30days')
        ->assertStatus(200)
        ->set('filter', 'month')
        ->assertStatus(200)
        ->set('filter', 'weekly')
        ->assertStatus(200)
        ->set('filter', 'monthly')
        ->assertStatus(200)
        ->assertHasNoErrors();
});

test('hhhk volume trend chart aggregates HHHK total_weight in kg and excludes non-hhhk, draft, and cancelled orders', function () {
    $this->travelTo(Carbon::parse('2026-11-28 15:00:00'));

    $area = Area::create(['code' => 'NBA', 'name' => 'Nội Bài', 'is_active' => true]);
    $customer = Customer::create(['code' => 'CUST-VOL', 'name' => 'Khách Sản Lượng', 'is_active' => true]);

    // Tuần hiện tại (bắt đầu từ thứ Hai 23/11/2026 08:00)
    Order::create([
        'order_code' => 'ORD-VOL-W0-1',
        'type' => OrderType::Hhhk,
        'area_id' => $area->id,
        'customer_id' => $customer->id,
        'status' => OrderStatus::Completed,
        'total_packages' => 10,
        'total_weight' => 1250.5,
        'planned_loading_at' => Carbon::parse('2026-11-28 10:00:00'),
        'created_by' => auth()->id(),
    ]);
    Order::create([
        'order_code' => 'ORD-VOL-W0-2',
        'type' => OrderType::Hhhk,
        'area_id' => $area->id,
        'customer_id' => $customer->id,
        'status' => OrderStatus::InTransit,
        'total_packages' => 5,
        'total_weight' => 749.5,
        'planned_loading_at' => Carbon::parse('2026-11-25 09:00:00'),
        'created_by' => auth()->id(),
    ]);

    // Tuần trước (16/11 - 23/11)
    Order::create([
        'order_code' => 'ORD-VOL-W1',
        'type' => OrderType::Hhhk,
        'area_id' => $area->id,
        'customer_id' => $customer->id,
        'status' => OrderStatus::Completed,
        'total_packages' => 8,
        'total_weight' => 1500.0,
        'planned_loading_at' => Carbon::parse('2026-11-18 11:00:00'),
        'created_by' => auth()->id(),
    ]);

    // Hàng ngoài, Nháp, Đã huỷ đều phải bị loại
    Order::create([
        'order_code' => 'ORD-VOL-EXT',
        'type' => OrderType::External,
        'area_id' => $area->id,
        'customer_id' => $customer->id,
        'status' => OrderStatus::Completed,
        'total_weight' => 9999.0,
        'planned_loading_at' => Carbon::parse('2026-11-28 10:00:00'),
        'created_by' => auth()->id(),
    ]);
    Order::create([
        'order_code' => 'ORD-VOL-DRAFT',
        'type' => OrderType::Hhhk,
        'area_id' => $area->id,
        'customer_id' => $customer->id,
        'status' => OrderStatus::Draft,
        'total_weight' => 5000.0,
        'planned_loading_at' => Carbon::parse('2026-11-28 10:00:00'),
        'created_by' => auth()->id(),
    ]);
    Order::create([
        'order_code' => 'ORD-VOL-CANCEL',
        'type' => OrderType::Hhhk,
        'area_id' => $area->id,
        'customer_id' => $customer->id,
        'status' => OrderStatus::Cancelled,
        'total_weight' => 4000.0,
        'planned_loading_at' => Carbon::parse('2026-11-28 10:00:00'),
        'created_by' => auth()->id(),
    ]);

    $widget = new HhhkVolumeTrendChartWidget;
    expect($widget->filter)->toBe('weekly');

    $data = (fn (): array => $this->getData())->call($widget);
    expect(end($data['datasets'][0]['data']))->toBe(2000.0)
        ->and(prev($data['datasets'][0]['data']))->toBe(1500.0);

    Livewire::test(HhhkVolumeTrendChartWidget::class)
        ->assertStatus(200)
        ->assertSee('2.000 kg')
        ->assertSee('3.500 kg')
        ->assertSee('2/2 đơn đã cập nhật cân')
        ->set('filter', '7days')
        ->assertStatus(200)
        ->set('filter', '30days')
        ->assertStatus(200)
        ->set('filter', 'month')
        ->assertStatus(200)
        ->set('filter', 'monthly')
        ->assertStatus(200)
        ->assertHasNoErrors();
});

test('external revenue chart compares monthly external freight charges across all period filters including 2-year comparison', function () {
    $this->travelTo(Carbon::parse('2026-11-28 15:00:00'));

    $area = Area::create(['code' => 'NBA', 'name' => 'Nội Bài', 'is_active' => true]);
    $customer = Customer::create(['code' => 'CUST-REV', 'name' => 'Khách Cước Ngoài', 'is_active' => true]);

    $makeChargedOrder = function (string $code, OrderType $type, OrderStatus $status, string $dt, float $total) use ($area, $customer): void {
        $order = Order::create([
            'order_code' => $code,
            'type' => $type,
            'area_id' => $area->id,
            'customer_id' => $customer->id,
            'status' => $status,
            'planned_loading_at' => Carbon::parse($dt),
            'created_by' => auth()->id(),
        ]);

        OrderCharge::create([
            'order_id' => $order->id,
            'customer_id' => $customer->id,
            'base_price' => $total,
            'total' => $total,
        ]);
    };

    // Tháng 09/2026, 10/2026, 11/2026 và 11/2025
    $makeChargedOrder('ORD-REV-2609', OrderType::External, OrderStatus::Completed, '2026-09-15 10:00:00', 1_000_000);
    $makeChargedOrder('ORD-REV-2610', OrderType::External, OrderStatus::Completed, '2026-10-12 14:00:00', 2_000_000);
    $makeChargedOrder('ORD-REV-2611A', OrderType::External, OrderStatus::Completed, '2026-11-10 09:00:00', 1_500_000);
    $makeChargedOrder('ORD-REV-2611B', OrderType::External, OrderStatus::Completed, '2026-11-28 10:00:00', 2_000_000);
    $makeChargedOrder('ORD-REV-2511', OrderType::External, OrderStatus::Completed, '2025-11-20 11:00:00', 1_800_000);

    // Đơn Hàng ngoài bị huỷ và đơn HHHK không được tính vào cước Hàng ngoài
    $makeChargedOrder('ORD-REV-CANCEL', OrderType::External, OrderStatus::Cancelled, '2026-11-28 11:00:00', 9_000_000);
    $makeChargedOrder('ORD-REV-HHHK', OrderType::Hhhk, OrderStatus::Completed, '2026-11-28 11:00:00', 8_000_000);

    $widget = new ExternalRevenueChartWidget;
    expect($widget->filter)->toBe('3months');

    $data3m = (fn (): array => $this->getData())->call($widget);
    expect($data3m['labels'])->toBe(['T09/2026', 'T10/2026', 'T11/2026'])
        ->and($data3m['datasets'][0]['data'])->toBe([1_000_000.0, 2_000_000.0, 3_500_000.0]);

    $widget->filter = '1month';
    $data1m = (fn (): array => $this->getData())->call($widget);
    expect($data1m['labels'])->toHaveCount(30)
        ->and(array_sum($data1m['datasets'][0]['data']))->toBe(3_500_000.0);

    $widget->filter = '6months';
    $data6m = (fn (): array => $this->getData())->call($widget);
    expect($data6m['labels'])->toHaveCount(6);

    $widget->filter = '1year';
    $data1y = (fn (): array => $this->getData())->call($widget);
    expect($data1y['labels'])->toHaveCount(12);

    $widget->filter = 'compare_2years';
    $data2y = (fn (): array => $this->getData())->call($widget);
    expect($data2y['labels'])->toBe(['T01', 'T02', 'T03', 'T04', 'T05', 'T06', 'T07', 'T08', 'T09', 'T10', 'T11', 'T12'])
        ->and($data2y['datasets'])->toHaveCount(2)
        ->and($data2y['datasets'][0]['label'])->toBe('Năm 2025')
        ->and($data2y['datasets'][1]['label'])->toBe('Năm 2026')
        ->and($data2y['datasets'][0]['data'][10])->toBe(1_800_000.0)
        ->and($data2y['datasets'][1]['data'][10])->toBe(3_500_000.0);

    Livewire::test(ExternalRevenueChartWidget::class)
        ->assertStatus(200)
        ->assertSee('3.500.000 đ')
        ->assertSee('6.500.000 đ')
        ->set('filter', '1month')
        ->assertStatus(200)
        ->set('filter', '6months')
        ->assertStatus(200)
        ->set('filter', '1year')
        ->assertStatus(200)
        ->set('filter', 'compare_2years')
        ->assertStatus(200)
        ->assertSee('Năm 2026')
        ->assertSee('Năm 2025')
        ->assertHasNoErrors();
});

test('order area chart widget renders successfully and handles filters', function () {
    Livewire::test(OrderAreaChartWidget::class)
        ->set('filter', 'today')
        ->assertStatus(200)
        ->assertHasNoErrors()
        ->set('filter', 'month')
        ->assertStatus(200)
        ->assertHasNoErrors();
});

test('order status chart widget renders successfully and handles filters', function () {
    Livewire::test(OrderStatusChartWidget::class)
        ->set('filter', 'today')
        ->assertStatus(200)
        ->assertHasNoErrors()
        ->set('filter', 'month')
        ->assertStatus(200)
        ->assertHasNoErrors();
});

test('new role-focused dashboard widgets render real data cleanly including empty states', function () {
    $area = Area::create(['code' => 'NBA', 'name' => 'Nội Bài', 'is_active' => true]);
    $customer = Customer::create(['code' => 'CUST-D1', 'name' => 'Khách Dashboard', 'is_active' => true]);

    Order::create([
        'order_code' => 'ORD-DRAFT-D1',
        'type' => OrderType::Hhhk,
        'area_id' => $area->id,
        'customer_id' => $customer->id,
        'status' => OrderStatus::Draft,
        'planned_loading_at' => now(),
        'created_by' => auth()->id(),
    ]);

    $extOrder = Order::create([
        'order_code' => 'ORD-EXT-D1',
        'type' => OrderType::External,
        'area_id' => $area->id,
        'customer_id' => $customer->id,
        'status' => OrderStatus::Completed,
        'planned_loading_at' => now(),
        'created_by' => auth()->id(),
    ]);

    OrderCharge::create([
        'order_id' => $extOrder->id,
        'customer_id' => $customer->id,
        'base_price' => 1_500_000,
        'total' => 1_500_000,
    ]);

    $expiringDriver = User::factory()->create([
        'is_active' => true,
        'license_expiry_date' => now()->addDays(10),
    ]);
    $expiringDriver->assignRole('driver');

    Livewire::test(DispatchActionRequiredWidget::class)
        ->assertStatus(200)
        ->assertSee('Đơn Nháp chờ gán xe')
        ->assertSee('1');

    Livewire::test(BillingOverviewStatsWidget::class)
        ->assertStatus(200)
        ->assertSee('1.500.000 đ');

    Livewire::test(FleetComplianceAlertWidget::class)
        ->assertStatus(200)
        ->assertSee('Bằng lái / Chứng chỉ tài xế');

    Livewire::test(TopCustomerBillingWidget::class)
        ->assertStatus(200)
        ->loadTable()
        ->assertCanSeeTableRecords([$customer]);
});

test('vehicle km over chart ranks tracked company vehicles and totals the over-limit cost', function () {
    $tracked = fn (string $plate, int $km, string $owner = 'CLC') => Vehicle::factory()->create([
        'plate_number' => $plate,
        'type' => VehicleOwnerType::Company,
        'owner' => $owner,
        'is_active' => true,
        'monthly_start_km' => 100000,
        'current_mileage' => 100000 + $km,
    ]);
    $tracked('29H-LOW', 1500);
    $tracked('99H-HIGH', 3200, 'TTA');
    $tracked('29C-MID', 2900, 'CLS');
    $tracked('29H-ASGT', 5000, 'ASGT');
    Vehicle::factory()->create(['plate_number' => '29H-RENT', 'type' => VehicleOwnerType::Rent, 'is_active' => true]);

    $data = (fn (): array => $this->getViewData())->call(new VehicleKmOverChartWidget);

    expect(collect($data['rows'])->pluck('plate')->all())->toBe(['99H-HIGH', '29C-MID', '29H-LOW'])
        ->and(collect($data['rows'])->pluck('level')->all())->toBe(['red', 'orange', null])
        ->and($data['totalKm'])->toBe(7600.0)
        ->and($data['overCost'])->toBe(2000000.0)
        ->and(round($data['coefficient'], 4))->toBe(round(7600 / 9000, 4));

    Livewire::test(VehicleKmOverChartWidget::class)
        ->assertSuccessful()
        ->assertSee('99H-HIGH')
        ->assertSee('2.000.000 đ')
        ->assertDontSee('29H-ASGT');
});

test('km over ranking and dispatch board use the limit of each vehicle', function () {
    $vehicle = Vehicle::factory()->create([
        'plate_number' => '29H-4000', 'type' => VehicleOwnerType::Company, 'owner' => 'CLC', 'is_active' => true,
        'monthly_start_km' => 100000, 'current_mileage' => 103700, 'km_limit' => 4000,
    ]);

    $data = (fn (): array => $this->getViewData())->call(new VehicleKmOverChartWidget);
    expect($data['rows'][0])->toMatchArray(['limit' => 4000, 'level' => 'light'])
        ->and($data['overCost'])->toBe(0.0)
        ->and($data['coefficient'])->toBe(3700 / 4000)
        ->and(VehicleDispatchBoard::getKmOverData($vehicle))->toMatchArray(['status' => 'notice', 'fillPercent' => 93]);

    $vehicle->update(['current_mileage' => 104100]);
    expect((fn (): array => $this->getViewData())->call(new VehicleKmOverChartWidget)['overCost'])->toBe(1_000_000.0)
        ->and(VehicleDispatchBoard::getKmOverData($vehicle)['tooltip'])->toContain('≥ 4.000 km');
});

test('km over cost chart totals each cycle and leaves unrecorded months empty', function () {
    $this->travelTo(Carbon::parse('2026-12-25 10:00:00'));
    $cycle = fn (string $start, int $fee, bool $tracked = true) => VehicleKmCycle::factory()->create([
        'cycle_start' => $start, 'cycle_end' => Carbon::parse($start)->addMonth(), 'over_fee' => $fee, 'tracks_km_over' => $tracked,
    ]);
    $cycle('2026-10-23 12:00:00', 5_000_000);
    $cycle('2026-10-23 12:00:00', 2_000_000);
    $cycle('2026-10-23 12:00:00', 9_000_000, tracked: false);
    $cycle('2026-11-23 12:00:00', 0);
    $cycle('2026-12-23 12:00:00', 300_000);

    $data = (fn (): array => $this->getData())->call(new VehicleKmOverCostTrendChartWidget);

    expect($data['labels'])->toBe(['T08/2026', 'T09/2026', 'T10/2026', 'T11/2026', 'T12/2026', 'T01/2027 (tạm tính)'])
        ->and($data['datasets'][0]['data'])->toBe([null, null, null, 7_000_000, 0, 300_000]);

    Livewire::test(VehicleKmOverCostTrendChartWidget::class)->assertSuccessful()->assertSee('tạm tính 300.000 đ');
});

test('vehicle status chart counts company vehicles by live trip state', function () {
    $this->travelTo(Carbon::parse('2026-10-23 14:00:00'));
    $vehicle = fn (string $plate, VehicleStatus $status = VehicleStatus::On) => Vehicle::factory()->create([
        'plate_number' => $plate,
        'type' => VehicleOwnerType::Company,
        'status' => $status,
        'is_active' => true,
    ]);
    $trip = fn (Vehicle $v, TripStatus $status, array $attributes = []) => Trip::factory()->create([
        'vehicle_id' => $v->id,
        'status' => $status,
        'started_at' => now()->subHour(),
        ...$attributes,
    ]);

    $trip($vehicle('29H-RUN'), TripStatus::Delivering);
    $trip($vehicle('29H-DELIVERED'), TripStatus::Delivered);
    $trip($vehicle('29H-DONE'), TripStatus::Completed, ['completed_at' => now()->subMinutes(10)]);
    $trip($vehicle('29H-WAIT'), TripStatus::Pending, ['started_at' => null]);
    $vehicle('29H-IDLE');
    $vehicle('29H-OFF', VehicleStatus::Off);

    $data = (fn (): array => $this->getViewData())->call(new VehicleStatusChartWidget);

    expect($data['totals'])->toBe(['running' => 1, 'ready' => 2, 'pending' => 1, 'idle' => 1])
        ->and($data['total'])->toBe(5);

    Livewire::test(VehicleStatusChartWidget::class)
        ->assertSuccessful()
        ->assertSee('Chưa xong')
        ->assertSee('Theo khu vực');
});

test('operations KPI chart computes the 5 per-trip and per-day indicators and honours customer filter', function () {
    $this->travelTo(Carbon::parse('2026-11-28 15:00:00'));

    $area = Area::create(['code' => 'NBA', 'name' => 'Nội Bài', 'is_active' => true]);
    $customerA = Customer::create(['code' => 'KPI-A', 'name' => 'Khách A', 'is_active' => true]);
    $customerB = Customer::create(['code' => 'KPI-B', 'name' => 'Khách B', 'is_active' => true]);

    $makeOrder = function (string $code, OrderType $type, Customer $customer, ?Trip $trip = null, ?float $weight = null) use ($area): Order {
        return Order::create([
            'order_code' => $code,
            'type' => $type,
            'area_id' => $area->id,
            'customer_id' => $customer->id,
            'status' => OrderStatus::Completed,
            'trip_id' => $trip?->id,
            'planned_loading_at' => Carbon::parse('2026-11-20 10:00:00'),
            'total_weight' => $weight,
            'created_by' => auth()->id(),
        ]);
    };

    // Chuyến được xét theo mốc checkpoint "Bắt đầu chuyến", không theo trips.started_at.
    $makeTrip = function (Vehicle $vehicle, string $start, ?string $done = null, ?float $km = null, array $attributes = []): Trip {
        $trip = Trip::factory()->create([
            'vehicle_id' => $vehicle->id,
            'status' => TripStatus::Completed,
            'started_at' => Carbon::parse($start),
            'total_km' => $km,
            ...$attributes,
        ]);
        TripCheckpoint::create(['trip_id' => $trip->id, 'checkpoint_type' => CheckpointType::Started, 'occurred_at' => Carbon::parse($start)]);
        if ($done !== null) {
            TripCheckpoint::create(['trip_id' => $trip->id, 'checkpoint_type' => CheckpointType::Completed, 'occurred_at' => Carbon::parse($done)]);
        }

        return $trip;
    };

    $makeHhhkTrip = function (Vehicle $vehicle, string $start, ?string $done, float $km, ?float $weight) use ($makeTrip, $makeOrder, $customerA): Trip {
        $trip = $makeTrip($vehicle, $start, $done, $km);
        $makeOrder('HHHK-'.$trip->id, OrderType::Hhhk, $customerA, $trip, $weight);

        return $trip;
    };

    $company = Vehicle::factory()->create(['type' => VehicleOwnerType::Company, 'vehicle_type' => VehicleType::Normal]);
    $rentNormal = Vehicle::factory()->create(['type' => VehicleOwnerType::Rent, 'vehicle_type' => VehicleType::Normal]);
    $rentCold = Vehicle::factory()->create(['type' => VehicleOwnerType::Rent, 'vehicle_type' => VehicleType::Cold]);

    $makeHhhkTrip($company, '2026-11-28 09:00:00', '2026-11-28 11:30:00', 100, 3_000); // 150 phút, 3.000 kg
    $makeHhhkTrip($rentNormal, '2026-11-27 09:00:00', '2026-11-27 10:30:00', 40, null); // 90 phút, chưa có sản lượng
    // Chưa giao xong điểm cuối: không vào mẫu số chỉ số 1, nhưng có sản lượng nên vào chỉ số 3
    $makeHhhkTrip($rentNormal, '2026-11-27 12:00:00', null, 30, 1_000);
    // Chạy rỗng và đi BDSC không tính vào chỉ số nào
    $makeTrip($company, '2026-11-28 12:00:00', null, 20, ['is_empty_run' => true]);
    $makeTrip($company, '2026-11-28 13:00:00', null, 30, ['is_empty_run' => true, 'is_bdsc' => true]);
    // Chuyến không có checkpoint Bắt đầu không được xét dù có started_at
    Trip::factory()->create(['vehicle_id' => $company->id, 'status' => TripStatus::Completed, 'started_at' => Carbon::parse('2026-11-28 09:00:00'), 'total_km' => 500]);
    // Xe thuê đặc biệt không tính vào chỉ số 2; đơn hàng ngoài đếm theo mốc Bắt đầu của chuyến chở nó
    $makeOrder('EXT-1', OrderType::External, $customerB, $makeTrip($rentCold, '2026-11-26 09:00:00'));
    $makeOrder('EXT-2', OrderType::External, $customerB, $makeTrip($rentCold, '2026-11-26 15:00:00'));
    $makeOrder('EXT-3', OrderType::External, $customerB); // chưa có chuyến chạy

    $widget = new OperationsKpiTrendChartWidget;
    $widget->filters = ['period' => 'month'];
    $data = (fn (): array => $this->getData())->call($widget);
    $latest = array_map(fn (array $ds) => end($ds['data']), $data['datasets']);

    // Tháng 11 tính tới 28/11 15:00 kể từ 01/11 08:00 = 28 ngày
    expect($data['labels'])->toHaveCount(12)
        ->and($latest[0])->toBe(2.0)                                 // (150 + 90) / 2 chuyến có mốc giao xong = 2 giờ
        ->and($latest[1])->toBe(round(2 / 28, 2))                    // 2 chuyến thuê thường / 28 ngày
        ->and($latest[2])->toBe(2.0)                                 // 4.000 kg / 2 chuyến có sản lượng / 1.000 = 2 tấn
        ->and($latest[3])->toBe(round(2 / 28, 2))                    // 2 đơn hàng ngoài đã chạy / 28 ngày
        ->and($latest[4])->toBe(100.0)                               // 100 km / 1 chuyến hàng xe nhà
        ->and($latest[5])->toBe(0.04);                               // tổng 4.000 kg / 10^5

    $widget->filters = ['period' => 'month', 'customer_id' => $customerA->id];
    $filtered = (fn (): array => $this->getData())->call($widget);

    expect(end($filtered['datasets'][3]['data']))->toBe(0.0)
        ->and(end($filtered['datasets'][0]['data']))->toBe(2.0);

    foreach (['week', 'quarter', 'year'] as $period) {
        $widget->filters = ['period' => $period];
        expect((fn (): array => $this->getData())->call($widget)['labels'])->not->toBeEmpty();
    }

    Livewire::test(OperationsKpiTrendChartWidget::class)
        ->assertStatus(200)
        ->assertSee('2h 0p/chuyến HHHK')
        ->assertSee('2,00 tấn/chuyến HHHK', false)
        ->assertSee('0,04 trăm tấn HHHK', false)
        ->assertSee('Khách A')
        ->assertDontSeeHtml('wire:poll')
        ->set('filters.customer_id', $customerA->id)
        ->assertStatus(200)
        ->assertSee('0,0 đơn hàng ngoài/ngày', false)
        ->assertHasNoErrors();
});
