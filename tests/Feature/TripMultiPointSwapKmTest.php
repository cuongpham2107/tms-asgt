<?php

use App\Enums\DriverSwapReason;
use App\Enums\OrderDeliveryPointStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ShiftType;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Models\Area;
use App\Models\Customer;
use App\Models\DriverShift;
use App\Models\DriverSwap;
use App\Models\Order;
use App\Models\OrderDeliveryPoint;
use App\Models\Trip;
use App\Models\TripCheckpoint;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Km\TripKmService;
use App\Services\Km\TripKmSplitService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * Mô phỏng ASG-5767: đơn 2 điểm giao. Tài xế A bốc ở 635, giao xong điểm 1 ở 670 (còn hàng điểm 2),
 * chạy tiếp tới 718 rồi đảo lái cho B. B giao xong điểm 2 ở 724.
 */
beforeEach(function () {
    $this->driverA = User::factory()->create();
    $this->driverB = User::factory()->create();

    $vehicle = Vehicle::create([
        'plate_number' => 'MP-SWAP-01',
        'vehicle_type' => VehicleType::Normal,
        'owner' => 'ASGT',
        'is_active' => true,
        'status' => VehicleStatus::On,
        'type' => VehicleOwnerType::Company,
        'current_mileage' => 718,
    ]);

    $this->shiftA = DriverShift::create(['driver_id' => $this->driverA->id, 'vehicle_id' => $vehicle->id, 'shift_type' => ShiftType::Full, 'start_km' => 610, 'start_time' => now()->subHours(20)]);
    $this->shiftB = DriverShift::create(['driver_id' => $this->driverB->id, 'vehicle_id' => $vehicle->id, 'shift_type' => ShiftType::Full, 'start_km' => 718, 'start_time' => now()->subHours(8)]);

    $this->trip = Trip::create([
        'trip_code' => 'MP-SWAP-TRIP',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $this->driverB->id,
        'shift_id' => $this->shiftA->id,
        'status' => TripStatus::DriverSwap,
        'start_km' => 610,
    ]);

    $area = Area::create(['type' => OrderType::Hhhk, 'code' => 'MP-SWAP', 'name' => 'Multi point swap']);
    $customer = Customer::create(['code' => 'MP-SWAP', 'name' => 'Multi point swap', 'is_active' => true]);

    $this->order = Order::create([
        'order_code' => 'MP-SWAP-ORD',
        'type' => OrderType::Hhhk,
        'area_id' => $area->id,
        'customer_id' => $customer->id,
        'trip_id' => $this->trip->id,
        'status' => OrderStatus::DriverSwap,
        'created_by' => $this->driverA->id,
    ]);

    $this->points = collect([1, 2])->map(fn (int $sequence): OrderDeliveryPoint => OrderDeliveryPoint::create([
        'order_id' => $this->order->id,
        'sequence' => $sequence,
        'address' => "Điểm {$sequence}",
        'status' => $sequence === 1 ? OrderDeliveryPointStatus::Delivered : OrderDeliveryPointStatus::Pending,
    ]));

    $this->addCheckpoint = function (string $type, float $km, User $driver, DriverShift $shift, int $minute, ?int $pointId = null): void {
        TripCheckpoint::create([
            'trip_id' => $this->trip->id,
            'order_id' => $this->order->id,
            'delivery_point_id' => $pointId,
            'driver_id' => $driver->id,
            'shift_id' => $shift->id,
            'checkpoint_type' => $type,
            'occurred_at' => now()->subHours(20)->addMinutes($minute),
            'km_reading' => $km,
        ]);
    };

    ($this->addCheckpoint)('started', 610, $this->driverA, $this->shiftA, 0);
    ($this->addCheckpoint)('arrived_pickup', 635, $this->driverA, $this->shiftA, 1);
    ($this->addCheckpoint)('completed', 670, $this->driverA, $this->shiftA, 400, $this->points[0]->id);
    ($this->addCheckpoint)('driver_swap', 718, $this->driverA, $this->shiftA, 900);

    DriverSwap::create([
        'trip_id' => $this->trip->id,
        'from_driver_id' => $this->driverA->id,
        'to_driver_id' => $this->driverB->id,
        'from_shift_id' => $this->shiftA->id,
        'to_shift_id' => $this->shiftB->id,
        'handover_km' => 718,
        'reason' => DriverSwapReason::CargoNotUnloaded,
        'created_by' => $this->driverA->id,
    ]);
});

test('order with an undelivered point stays loaded after its first completed checkpoint', function () {
    app(TripKmService::class)->recalculate($this->trip);

    $this->trip->refresh();
    expect((float) $this->trip->total_km_loaded)->toBe(83.0)
        ->and(TripKmSplitService::driverKm($this->trip, $this->driverA->id)['total_km_loaded'])->toBe(83.0);
});

test('order loaded km spans every shift after the last point is delivered', function () {
    ($this->addCheckpoint)('completed', 724, $this->driverB, $this->shiftB, 1200, $this->points[1]->id);
    $this->order->update(['status' => OrderStatus::Completed]);
    $this->trip->update(['status' => TripStatus::Delivered]);

    app(TripKmService::class)->recalculate($this->trip);

    expect((float) $this->order->fresh()->loaded_km)->toBe(89.0)
        ->and((float) $this->trip->fresh()->total_km_loaded)->toBe(89.0);
});
