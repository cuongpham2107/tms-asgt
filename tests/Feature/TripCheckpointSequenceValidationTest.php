<?php

use App\Enums\CheckpointType;
use App\Enums\OrderDeliveryPointStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderDeliveryPoint;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Trip\TripCheckpointSequenceValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create();
    $this->area = Area::create(['code' => 'NBA', 'name' => 'Nội Bài', 'is_active' => true]);
    $this->customer = Customer::create(['code' => 'ASGL', 'name' => 'ASGL', 'is_active' => true]);
    $this->pickup = Location::create(['code' => 'NCTS', 'name' => 'NCTS', 'loc_type' => 'pickup', 'is_active' => true]);
    $this->clc = Location::create(['code' => 'CLC', 'name' => 'CLC', 'loc_type' => 'delivery', 'is_active' => true]);
    $this->sdv = Location::create(['code' => 'SDV', 'name' => 'SDV', 'loc_type' => 'delivery', 'is_active' => true]);

    $this->vehicle = Vehicle::create([
        'plate_number' => '29H76887',
        'owner' => 'RENTAL',
        'type' => VehicleOwnerType::Rent,
        'vehicle_type' => VehicleType::Normal,
        'status' => VehicleStatus::On,
        'is_active' => true,
    ]);

    $this->trip = Trip::create([
        'trip_code' => 'CD-SEQ-01',
        'vehicle_id' => $this->vehicle->id,
        'status' => TripStatus::Completed,
    ]);

    $this->order = Order::create([
        'order_code' => 'ASG-3594-TEST',
        'type' => OrderType::Hhhk,
        'area_id' => $this->area->id,
        'customer_id' => $this->customer->id,
        'trip_id' => $this->trip->id,
        'pickup_location_id' => $this->pickup->id,
        'status' => OrderStatus::Completed,
        'created_by' => $this->admin->id,
    ]);

    $this->dpClc = OrderDeliveryPoint::create([
        'order_id' => $this->order->id,
        'location_id' => $this->clc->id,
        'sequence' => 1,
        'status' => OrderDeliveryPointStatus::Delivered,
    ]);

    $this->dpSdv = OrderDeliveryPoint::create([
        'order_id' => $this->order->id,
        'location_id' => $this->sdv->id,
        'sequence' => 2,
        'status' => OrderDeliveryPointStatus::Delivered,
    ]);
});

test('bắt đồng thời lỗi sai thứ tự ngày giờ và thiếu mốc Đến giao hàng (case ASG-3594)', function () {
    $rows = [
        ['checkpoint_type' => CheckpointType::Completed->value, 'order_id' => $this->order->id, 'delivery_point_id' => $this->dpClc->id, 'occurred_at' => '2026-12-02 01:00'],
        ['checkpoint_type' => CheckpointType::Started->value, 'order_id' => $this->order->id, 'delivery_point_id' => null, 'occurred_at' => '2026-12-02 22:15'],
        ['checkpoint_type' => CheckpointType::ArrivedPickup->value, 'order_id' => $this->order->id, 'delivery_point_id' => null, 'occurred_at' => '2026-12-02 22:30'],
        ['checkpoint_type' => CheckpointType::LeftPickup->value, 'order_id' => $this->order->id, 'delivery_point_id' => null, 'occurred_at' => '2026-12-02 22:55'],
        ['checkpoint_type' => CheckpointType::ArrivedDelivery->value, 'order_id' => $this->order->id, 'delivery_point_id' => $this->dpClc->id, 'occurred_at' => '2026-12-02 23:35'],
        ['checkpoint_type' => CheckpointType::Completed->value, 'order_id' => $this->order->id, 'delivery_point_id' => $this->dpSdv->id, 'occurred_at' => '2026-12-03 03:00'],
        ['checkpoint_type' => CheckpointType::End->value, 'order_id' => $this->order->id, 'delivery_point_id' => $this->dpSdv->id, 'occurred_at' => '2026-12-03 03:01'],
    ];

    $errors = app(TripCheckpointSequenceValidator::class)->validateRepeaterRows($rows, $this->trip);

    expect($errors)->not->toBeEmpty()
        ->and(collect($errors)->contains(fn (string $e): bool => str_contains($e, 'Hoàn thành (CLC)') && str_contains($e, 'Đến giao hàng (CLC)')))->toBeTrue()
        ->and(collect($errors)->contains(fn (string $e): bool => str_contains($e, 'SDV') && str_contains($e, 'thiếu mốc "Đến giao hàng"')))->toBeTrue();
});

test('cho phép lưu khi chuỗi hành trình nhiều điểm giao đủ mốc và đúng thứ tự thời gian', function () {
    $rows = [
        ['checkpoint_type' => CheckpointType::Started->value, 'order_id' => $this->order->id, 'delivery_point_id' => null, 'occurred_at' => '2026-12-02 22:15'],
        ['checkpoint_type' => CheckpointType::ArrivedPickup->value, 'order_id' => $this->order->id, 'delivery_point_id' => null, 'occurred_at' => '2026-12-02 22:30'],
        ['checkpoint_type' => CheckpointType::LeftPickup->value, 'order_id' => $this->order->id, 'delivery_point_id' => null, 'occurred_at' => '2026-12-02 22:55'],
        ['checkpoint_type' => CheckpointType::ArrivedDelivery->value, 'order_id' => $this->order->id, 'delivery_point_id' => $this->dpClc->id, 'occurred_at' => '2026-12-02 23:35'],
        ['checkpoint_type' => CheckpointType::Completed->value, 'order_id' => $this->order->id, 'delivery_point_id' => $this->dpClc->id, 'occurred_at' => '2026-12-03 01:00'],
        ['checkpoint_type' => CheckpointType::ArrivedDelivery->value, 'order_id' => $this->order->id, 'delivery_point_id' => $this->dpSdv->id, 'occurred_at' => '2026-12-03 02:10'],
        ['checkpoint_type' => CheckpointType::Completed->value, 'order_id' => $this->order->id, 'delivery_point_id' => $this->dpSdv->id, 'occurred_at' => '2026-12-03 03:00'],
        ['checkpoint_type' => CheckpointType::End->value, 'order_id' => $this->order->id, 'delivery_point_id' => $this->dpSdv->id, 'occurred_at' => '2026-12-03 03:01'],
    ];

    $errors = app(TripCheckpointSequenceValidator::class)->validateRepeaterRows($rows, $this->trip);

    expect($errors)->toBe([]);
});

test('không báo thiếu mốc các bước chưa diễn ra trên chuyến đang chạy dở', function () {
    $rows = [
        ['checkpoint_type' => CheckpointType::Started->value, 'order_id' => $this->order->id, 'delivery_point_id' => null, 'occurred_at' => '2026-12-02 22:15'],
        ['checkpoint_type' => CheckpointType::ArrivedPickup->value, 'order_id' => $this->order->id, 'delivery_point_id' => null, 'occurred_at' => '2026-12-02 22:30'],
        ['checkpoint_type' => CheckpointType::LeftPickup->value, 'order_id' => $this->order->id, 'delivery_point_id' => null, 'occurred_at' => '2026-12-02 22:55'],
        ['checkpoint_type' => CheckpointType::ArrivedDelivery->value, 'order_id' => $this->order->id, 'delivery_point_id' => $this->dpClc->id, 'occurred_at' => '2026-12-02 23:35'],
    ];

    $errors = app(TripCheckpointSequenceValidator::class)->validateRepeaterRows($rows, $this->trip);

    expect($errors)->toBe([]);
});

test('bắt lỗi thiếu mốc lấy hàng, trùng mốc và bỏ sót điểm giao khi đã kết thúc xe', function () {
    $rows = [
        ['checkpoint_type' => CheckpointType::Started->value, 'order_id' => $this->order->id, 'delivery_point_id' => null, 'occurred_at' => '2026-12-02 22:15'],
        ['checkpoint_type' => CheckpointType::ArrivedPickup->value, 'order_id' => $this->order->id, 'delivery_point_id' => null, 'occurred_at' => '2026-12-02 22:30'],
        ['checkpoint_type' => CheckpointType::ArrivedPickup->value, 'order_id' => $this->order->id, 'delivery_point_id' => null, 'occurred_at' => '2026-12-02 22:35'],
        ['checkpoint_type' => CheckpointType::ArrivedDelivery->value, 'order_id' => $this->order->id, 'delivery_point_id' => $this->dpClc->id, 'occurred_at' => '2026-12-02 23:35'],
        ['checkpoint_type' => CheckpointType::Completed->value, 'order_id' => $this->order->id, 'delivery_point_id' => $this->dpClc->id, 'occurred_at' => '2026-12-03 01:00'],
        ['checkpoint_type' => CheckpointType::End->value, 'order_id' => $this->order->id, 'delivery_point_id' => $this->dpClc->id, 'occurred_at' => '2026-12-03 01:05'],
    ];

    $errors = app(TripCheckpointSequenceValidator::class)->validateRepeaterRows($rows, $this->trip);

    expect(collect($errors)->contains(fn (string $e): bool => str_contains($e, 'trùng mốc "Đến lấy hàng"')))->toBeTrue()
        ->and(collect($errors)->contains(fn (string $e): bool => str_contains($e, 'thiếu mốc "Rời lấy hàng"')))->toBeTrue()
        ->and(collect($errors)->contains(fn (string $e): bool => str_contains($e, 'SDV') && str_contains($e, 'thiếu mốc "Đến giao hàng" và "Hoàn thành"')))->toBeTrue();
});

test('validateSummaryTimestamps bắt lỗi ngược giờ và thiếu Đến nơi trong modal Báo cáo thống kê', function () {
    $errors = app(TripCheckpointSequenceValidator::class)->validateSummaryTimestamps($this->order, [
        'summary_loading_at' => '2026-12-02 22:30',
        'summary_departed_at' => '2026-12-02 22:10',
        'delivery_points' => [
            $this->dpClc->id => [
                'arrived_at' => '2026-12-02 23:35',
                'delivered_at' => '2026-12-02 01:00',
            ],
            $this->dpSdv->id => [
                'arrived_at' => null,
                'delivered_at' => '2026-12-03 03:00',
            ],
        ],
    ]);

    expect($errors)->toHaveCount(3)
        ->and(collect($errors)->contains(fn (string $e): bool => str_contains($e, 'Xe chạy')))->toBeTrue()
        ->and(collect($errors)->contains(fn (string $e): bool => str_contains($e, 'Hạ hàng (CLC)')))->toBeTrue()
        ->and(collect($errors)->contains(fn (string $e): bool => str_contains($e, 'Hạ hàng (SDV)') && str_contains($e, 'Đến nơi (SDV)')))->toBeTrue();
});
