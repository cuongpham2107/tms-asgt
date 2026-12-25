<?php

use App\Enums\CargoType;
use App\Enums\CheckpointType;
use App\Enums\FeeCalcMethod;
use App\Enums\FreightPricingMethod;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\SurchargeType;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Enums\VehicleType;
use App\Models\Area;
use App\Models\BillingZone;
use App\Models\Customer;
use App\Models\FeeType;
use App\Models\FreightRate;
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
use App\Services\Export\BillingStatement\BillingStatementExporter;
use App\Services\Export\TripExcelExportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);

    $this->area = Area::create(['code' => 'NBA', 'name' => 'Nội Bài', 'is_active' => true, 'sort_order' => 1]);
    $this->customer = Customer::create(['code' => 'ASGS (SAFO)', 'name' => 'SAFO', 'is_active' => true]);
    $this->pickup = Location::create(['code' => 'FUKANG', 'billing_zone_id' => BillingZone::firstOrCreate(['code' => 'KCN QUANG CHÂU'], ['name' => 'Kcn Quang Châu'])->id, 'name' => 'Fukang', 'loc_type' => 'pickup', 'is_active' => true]);
    $this->delivery = Location::create(['code' => 'ALSC', 'billing_zone_id' => BillingZone::firstOrCreate(['code' => 'NỘI BÀI'], ['name' => 'Nội Bài'])->id, 'name' => 'Nhà ga ALSC', 'loc_type' => 'delivery', 'is_active' => true]);

    $this->vehicle = Vehicle::create([
        'plate_number' => '20C04368',
        'owner' => 'ASGL',
        'type' => VehicleOwnerType::Company,
        'vehicle_type' => VehicleType::Normal,
        'is_active' => true,
    ]);

    $this->trip = Trip::create([
        'trip_code' => 'TRIP-01',
        'vehicle_id' => $this->vehicle->id,
        'status' => TripStatus::Delivered,
    ]);

    $this->makeOrder = function (array $attributes = []): Order {
        $order = Order::create(array_merge([
            'order_code' => 'ASG-'.fake()->unique()->numberBetween(1, 99999),
            'type' => OrderType::External,
            'area_id' => $this->area->id,
            'customer_id' => $this->customer->id,
            // Mỗi chuyến 1 đơn: đơn đầu dùng $this->trip, đơn sau có chuyến riêng.
            'trip_id' => $this->trip->orders()->exists()
                ? Trip::create(['trip_code' => 'TRIP-'.fake()->unique()->numberBetween(2, 99999), 'vehicle_id' => $this->vehicle->id, 'status' => TripStatus::Delivered])->id
                : $this->trip->id,
            'pickup_location_id' => $this->pickup->id,
            'cargo_type' => CargoType::Gcr,
            'total_weight' => 1200,
            'chargeable_weight' => 5,
            'planned_loading_at' => Carbon::parse('2026-10-21 10:30:00'),
            'status' => OrderStatus::Sent,
            'created_by' => $this->user->id,
        ], $attributes));

        OrderDeliveryPoint::create([
            'order_id' => $order->id,
            'location_id' => $this->delivery->id,
            'sequence' => 1,
        ]);

        return $order;
    };

    $this->rate = FreightRate::create([
        'customer_id' => $this->customer->id,
        'origin_zone_id' => BillingZone::firstOrCreate(['code' => 'KCN QUANG CHÂU'], ['name' => 'Kcn Quang Châu'])->id,
        'destination_zone_id' => BillingZone::firstOrCreate(['code' => 'NỘI BÀI'], ['name' => 'Nội Bài'])->id,
        'cargo_type' => CargoType::Gcr,
        'prices' => ['1.25' => 750_000, '5' => 1_275_000],
    ]);
});

test('completing an external order calculates its charge automatically', function () {
    $order = ($this->makeOrder)();
    $order->update(['status' => OrderStatus::Completed]);

    $charge = OrderCharge::where('order_id', $order->id)->firstOrFail();

    expect($charge->freight_rate_id)->toBe($this->rate->id)
        ->and($charge->trip_id)->toBe($this->trip->id)
        ->and((float) $charge->chargeable_tonnage)->toBe(5.0)
        ->and($charge->delivery_notes)->toEqual([['number' => null, 'actual_weight' => 1200.0, 'chargeable_weight' => 1200.0]])
        ->and((float) $charge->base_price)->toBe(1_275_000.0)
        // % dầu nhập tay sau, mặc định 0
        ->and((float) $charge->fuel_adjustment_percent)->toBe(0.0)
        ->and((float) $charge->adjusted_price)->toBe(1_275_000.0)
        ->and((float) $charge->vat_percent)->toBe(0.0)
        ->and((float) $charge->total)->toBe(1_275_000.0)
        ->and($charge->price_code)->not->toBeEmpty();
});

test('rate type is taken from the order and picks the matching rate', function () {
    $coldRate = FreightRate::create([
        'customer_id' => $this->customer->id,
        'origin_zone_id' => BillingZone::firstOrCreate(['code' => 'KCN QUANG CHÂU'], ['name' => 'Kcn Quang Châu'])->id,
        'destination_zone_id' => BillingZone::firstOrCreate(['code' => 'NỘI BÀI'], ['name' => 'Nội Bài'])->id,
        'cargo_type' => CargoType::Gcr,
        'rate_type' => 'Hàng lạnh',
        'prices' => ['5' => 2_000_000],
    ]);

    $order = ($this->makeOrder)(['rate_type' => 'Hàng lạnh']);
    $order->update(['status' => OrderStatus::Completed]);

    $charge = OrderCharge::where('order_id', $order->id)->firstOrFail();

    expect($charge->rate_type)->toBe('Hàng lạnh')
        ->and($charge->freight_rate_id)->toBe($coldRate->id)
        ->and((float) $charge->base_price)->toBe(2_000_000.0);
});

test('any location in the same billing zone uses the zone rate', function () {
    // SEV, ALSB… cùng khu vực "KCN QUANG CHÂU" dùng chung đơn giá của khu vực
    $otherPickup = Location::create(['code' => 'SEV', 'billing_zone_id' => BillingZone::firstOrCreate(['code' => 'KCN QUANG CHÂU'], ['name' => 'Kcn Quang Châu'])->id, 'name' => 'SEV', 'loc_type' => 'pickup', 'is_active' => true]);
    $order = ($this->makeOrder)(['pickup_location_id' => $otherPickup->id]);
    $order->update(['status' => OrderStatus::Completed]);

    $charge = OrderCharge::where('order_id', $order->id)->firstOrFail();

    expect($charge->freight_rate_id)->toBe($this->rate->id)
        ->and((float) $charge->base_price)->toBe(1_275_000.0)
        ->and($charge->price_code)->toContain('KCN QUANG CHÂUNỘI BÀI');
});

test('location without a billing zone gets no price', function () {
    $this->pickup->update(['billing_zone_id' => null]);
    $order = ($this->makeOrder)();
    $order->update(['status' => OrderStatus::Completed]);
    $charge = OrderCharge::where('order_id', $order->id)->firstOrFail();

    expect($charge->base_price)->toBeNull()
        ->and(app(OrderChargeCalculator::class)->explainPrice($order->fresh(), $charge, null))
        ->toBe('Điểm lấy hàng FUKANG chưa thuộc khu vực tính cước');
});

test('hhhk orders are not charged', function () {
    $order = ($this->makeOrder)(['type' => OrderType::Hhhk]);
    $order->update(['status' => OrderStatus::Completed]);

    expect(OrderCharge::where('order_id', $order->id)->exists())->toBeFalse();
});

test('return trip is charged at 50 percent by default', function () {
    $order = ($this->makeOrder)(['is_return_trip' => true]);
    $order->update(['status' => OrderStatus::Completed]);

    $charge = OrderCharge::where('order_id', $order->id)->firstOrFail();

    expect((float) $charge->return_trip_percent)->toBe(50.0)
        ->and((float) $charge->base_price)->toBe(637_500.0)
        ->and((float) $charge->adjusted_price)->toBe(638_000.0);
});

test('rate is found when the route is stored in the opposite direction', function () {
    $this->rate->update([
        'origin_zone_id' => BillingZone::firstOrCreate(['code' => 'NỘI BÀI'], ['name' => 'Nội Bài'])->id,
        'destination_zone_id' => BillingZone::firstOrCreate(['code' => 'KCN QUANG CHÂU'], ['name' => 'Kcn Quang Châu'])->id,
    ]);

    $order = ($this->makeOrder)();
    $charge = app(OrderChargeCalculator::class)->calculate($order);

    expect($charge->freight_rate_id)->toBe($this->rate->id);
});

test('order without a matching rate still gets a charge row with no price', function () {
    $order = ($this->makeOrder)(['chargeable_weight' => 8]);
    $charge = app(OrderChargeCalculator::class)->calculate($order);

    expect($charge->exists)->toBeTrue()
        ->and($charge->freight_rate_id)->toBeNull()
        ->and($charge->base_price)->toBeNull();
});

test('rate outside its effective period is ignored', function () {
    $this->rate->update(['effective_to' => '2025-12-31']);

    $order = ($this->makeOrder)();
    $charge = app(OrderChargeCalculator::class)->calculate($order);

    expect($charge->freight_rate_id)->toBeNull();
});

test('recalculating keeps manual inputs and skips exported charges', function () {
    $order = ($this->makeOrder)();
    $calculator = app(OrderChargeCalculator::class);

    $charge = $calculator->calculate($order);
    $charge->update(['delivery_notes' => [['number' => 'PGH-01', 'actual_weight' => 1200, 'chargeable_weight' => 1000]], 'vat_percent' => 8]);

    $charge = $calculator->calculate($order);
    expect($charge->delivery_notes[0]['number'])->toBe('PGH-01')
        ->and((float) $charge->vat_amount)->toBe(102_000.0)
        ->and((float) $charge->total)->toBe(1_377_000.0);

    $charge->update(['exported_at' => now()]);
    $this->rate->update(['prices' => ['5' => 2_000_000]]);

    expect((float) $calculator->calculate($order)->base_price)->toBe(1_275_000.0);
});

test('waiting fee charges full blocks plus one more when leftover exceeds grace', function (int $billableMinutes, int $expectedFee) {
    expect(OrderChargeCalculator::waitingFee($billableMinutes, fee: 50_000, blockMinutes: 60, graceMinutes: 29))->toBe($expectedFee);
})->with([
    'không chờ' => [0, 0],
    'lẻ dưới thời gian miễn thêm' => [60 + 29, 50_000],
    'lẻ vượt thời gian miễn thêm' => [60 + 30, 100_000],
]);

test('waiting minutes come from loading and unloading checkpoints', function (array $rateAttributes) {
    WaitingFeeRate::create([
        ...$rateAttributes,
        'customer_id' => $this->customer->id,
        'tiers' => [
            ['tonnage' => 1.25, 'fee' => 30_000, 'free_minutes' => 30],
            ['tonnage' => 5, 'fee' => 50_000, 'free_minutes' => 60],
        ],
        'fee_block_minutes' => 60,
        'grace_minutes' => 19,
    ]);

    $order = ($this->makeOrder)();

    foreach ([
        [CheckpointType::ArrivedPickup, '2026-10-21 10:00'],
        [CheckpointType::LeftPickup, '2026-10-21 12:30'],
        [CheckpointType::ArrivedDelivery, '2026-10-21 14:00'],
        [CheckpointType::Completed, '2026-10-21 14:30'],
    ] as [$type, $at]) {
        TripCheckpoint::create([
            'trip_id' => $this->trip->id,
            'order_id' => $order->id,
            'checkpoint_type' => $type,
            'occurred_at' => Carbon::parse($at),
        ]);
    }

    $charge = app(OrderChargeCalculator::class)->calculate($order);

    // Thời gian chờ tính tiền: đóng 150' − 60' miễn = 90'; hạ 30' < 60' → 0' ⇒ 90' = 1 giờ + 30' (> 19') ⇒ 2 giờ
    expect($charge->waiting_minutes)->toBe(90)
        ->and((float) $charge->waiting_fee)->toBe(100_000.0)
        ->and(app(OrderChargeCalculator::class)->explainWaiting($order, $charge))
        ->toContain("Đóng hàng 150' + hạ hàng 30' · miễn 60'/chặng → tính 90' = 2 × 50.000 đ");
})->with([
    'dòng phí thường' => [[]],
    // Chưa phân biệt kiểu chờ: khách chỉ có dòng "nổ máy" vẫn dùng dòng đó
    'chỉ có dòng nổ máy' => [['waiting_mode' => WaitingFeeRate::MODE_ENGINE_ON]],
]);

test('travel time beyond the route benchmark is billed to the customer as unloading wait', function () {
    WaitingFeeRate::create([
        'customer_id' => $this->customer->id,
        'tiers' => [['tonnage' => 5, 'fee' => 50_000, 'free_minutes' => 60]],
        'fee_block_minutes' => 60,
        'grace_minutes' => 19,
    ]);
    RouteTravelTime::create(['from_location_id' => $this->pickup->id, 'to_location_id' => $this->delivery->id, 'standard_minutes' => 10, 'is_active' => true]);

    $order = ($this->makeOrder)();

    foreach ([
        [CheckpointType::ArrivedPickup, '2026-10-21 10:00'],
        [CheckpointType::LeftPickup, '2026-10-21 12:30'],
        [CheckpointType::ArrivedDelivery, '2026-10-21 14:00'],
        [CheckpointType::Completed, '2026-10-21 14:30'],
    ] as [$type, $at]) {
        TripCheckpoint::create(['trip_id' => $this->trip->id, 'order_id' => $order->id, 'checkpoint_type' => $type, 'occurred_at' => Carbon::parse($at)]);
    }

    $charge = app(OrderChargeCalculator::class)->calculate($order);

    // Di chuyển thực tế 90', định mức 10' → chờ vào kho 80' cộng vào hạ hàng: 80' + 30' = 110'.
    // Tính tiền: đóng 150' − 60' = 90' + hạ 110' − 60' = 50' ⇒ 140' = 2 block + 20' (> 19') ⇒ 3 block.
    expect($charge->waiting_minutes)->toBe(140)
        ->and((float) $charge->waiting_fee)->toBe(150_000.0)
        ->and(app(OrderChargeCalculator::class)->explainWaiting($order, $charge))->toContain("Đóng hàng 150' + hạ hàng 110'");
});

test('loading and unloading deduct their own free minutes when both waiting rows exist', function () {
    // CLC/SDV: miễn phí đóng hàng ở SDV 4 giờ, hạ hàng ở NBA 2 giờ
    foreach ([[WaitingFeeRate::MODE_ENGINE_OFF, 240], [WaitingFeeRate::MODE_ENGINE_ON, 120]] as [$mode, $free]) {
        WaitingFeeRate::create([
            'customer_id' => $this->customer->id,
            'surcharge_type' => '',
            'waiting_mode' => $mode,
            'fee_block_minutes' => 60,
            'grace_minutes' => 19,
            'tiers' => [['tonnage' => 1.25, 'fee' => 50_000, 'free_minutes' => $free], ['tonnage' => 5, 'fee' => 50_000, 'free_minutes' => $free]],
        ]);
    }

    $order = ($this->makeOrder)();

    foreach ([
        [CheckpointType::ArrivedPickup, '2026-10-21 08:00'],
        [CheckpointType::LeftPickup, '2026-10-21 13:00'],
        [CheckpointType::ArrivedDelivery, '2026-10-21 14:00'],
        [CheckpointType::Completed, '2026-10-21 16:30'],
    ] as [$type, $at]) {
        TripCheckpoint::create([
            'trip_id' => $this->trip->id,
            'order_id' => $order->id,
            'checkpoint_type' => $type,
            'occurred_at' => Carbon::parse($at),
        ]);
    }

    $charge = app(OrderChargeCalculator::class)->calculate($order);

    // Đóng 300' − 240' = 60'; hạ 150' − 120' = 30' ⇒ 90' = 1 giờ + 30' (> 19') ⇒ 2 giờ
    expect($charge->waiting_minutes)->toBe(90)
        ->and((float) $charge->waiting_fee)->toBe(100_000.0)
        ->and(app(OrderChargeCalculator::class)->explainWaiting($order, $charge))
        ->toContain("miễn đóng hàng 240', hạ hàng 120'/điểm → tính 90' = 2 × 50.000 đ");

    // Bảng kê theo mẫu khách (cột "Giờ chờ tại điểm đóng hàng SDV / hạ hàng NBA") dùng cùng mức miễn phí từng đầu
    $row = app(TripExcelExportService::class)->getTripSummaryRowsFromOrders(Order::query()->whereKey($order->id))->first();
    $values = (fn (): array => $this->rowValues($order->fresh(['charge.fees', 'deliveryPoints.location']), $row, 1, [], true))
        ->call(app(BillingStatementExporter::class));

    expect($values['wait_loading'])->toBe(60)
        ->and($values['wait_unloading'])->toBe(30)
        ->and($values['wait_total'])->toBe(90);
});

test('fully free unloading side still bills loading time at the shared fee', function () {
    // CLC/SDV NBA: hạ hàng ở NBA miễn hết (9999'), đóng hàng vẫn miễn 120' và tính phí
    foreach ([[WaitingFeeRate::MODE_LOADING, 120], [WaitingFeeRate::MODE_UNLOADING, 9999]] as [$mode, $free]) {
        WaitingFeeRate::create([
            'customer_id' => $this->customer->id,
            'surcharge_type' => SurchargeType::ClcSdvNba->value,
            'waiting_mode' => $mode,
            'fee_block_minutes' => 60,
            'grace_minutes' => 29,
            'tiers' => [['tonnage' => 1.25, 'fee' => 50_000, 'free_minutes' => $free], ['tonnage' => 5, 'fee' => 50_000, 'free_minutes' => $free]],
        ]);
    }

    $order = ($this->makeOrder)();

    foreach ([
        [CheckpointType::ArrivedPickup, '2026-10-21 08:00'],
        [CheckpointType::LeftPickup, '2026-10-21 11:00'],
        [CheckpointType::ArrivedDelivery, '2026-10-21 12:00'],
        [CheckpointType::Completed, '2026-10-21 17:00'],
    ] as [$type, $at]) {
        TripCheckpoint::create([
            'trip_id' => $this->trip->id,
            'order_id' => $order->id,
            'checkpoint_type' => $type,
            'occurred_at' => Carbon::parse($at),
        ]);
    }

    $charge = OrderCharge::firstOrNew(['order_id' => $order->id]);
    $charge->fill(['customer_id' => $this->customer->id, 'surcharge_type' => SurchargeType::ClcSdvNba->value, 'chargeable_tonnage' => 5]);

    $waiting = app(OrderChargeCalculator::class)->previewWaiting($order, $charge);

    // Đóng 180' − 120' = 60' ⇒ 1 block; hạ 300' miễn hết ⇒ 0'
    expect($waiting['free_loading'])->toBe(120)
        ->and($waiting['free_unloading'])->toBe(9999)
        ->and($waiting['billable_loading'])->toBe(60)
        ->and($waiting['billable_unloading'])->toBe(0)
        ->and($waiting['fee'])->toBe(50_000.0);
});

test('explicit loading and unloading waiting modes override legacy engine modes', function () {
    foreach ([
        [WaitingFeeRate::MODE_ENGINE_OFF, 60],
        [WaitingFeeRate::MODE_ENGINE_ON, 60],
        [WaitingFeeRate::MODE_LOADING, 240],
        [WaitingFeeRate::MODE_UNLOADING, 120],
    ] as [$mode, $free]) {
        WaitingFeeRate::create([
            'customer_id' => $this->customer->id,
            'surcharge_type' => '',
            'waiting_mode' => $mode,
            'fee_block_minutes' => 60,
            'grace_minutes' => 19,
            'tiers' => [['tonnage' => 5, 'fee' => 50_000, 'free_minutes' => $free]],
        ]);
    }

    $order = ($this->makeOrder)();
    $charge = OrderCharge::firstOrNew(['order_id' => $order->id]);
    $charge->fill(['customer_id' => $this->customer->id, 'surcharge_type' => '', 'chargeable_tonnage' => 5]);

    $waiting = app(OrderChargeCalculator::class)->previewWaiting($order, $charge, 300, 150);

    expect($waiting['free_loading'])->toBe(240)
        ->and($waiting['free_unloading'])->toBe(120)
        ->and($waiting['billable_loading'])->toBe(60)
        ->and($waiting['billable_unloading'])->toBe(30)
        ->and($waiting['fee'])->toBe(100_000.0);
});

test('multi-point order deducts free minutes per delivery point for waiting time', function () {
    WaitingFeeRate::create([
        'customer_id' => $this->customer->id,
        'surcharge_type' => '',
        'fee_block_minutes' => 60,
        'grace_minutes' => 19,
        'tiers' => [
            ['tonnage' => 1.25, 'fee' => 50_000, 'free_minutes' => 60],
            ['tonnage' => 5, 'fee' => 50_000, 'free_minutes' => 60],
        ],
    ]);

    $order = ($this->makeOrder)(['chargeable_weight' => 5]);

    // Tạo thêm 2 điểm trả (tổng 3 điểm trả)
    $delivery2 = Location::create(['code' => 'DELIV2', 'billing_zone_id' => $this->delivery->billing_zone_id, 'name' => 'Điểm 2', 'loc_type' => 'delivery', 'is_active' => true]);
    $delivery3 = Location::create(['code' => 'DELIV3', 'billing_zone_id' => $this->delivery->billing_zone_id, 'name' => 'Điểm 3', 'loc_type' => 'delivery', 'is_active' => true]);

    $dp1 = $order->deliveryPoints()->first();
    $dp2 = OrderDeliveryPoint::create(['order_id' => $order->id, 'location_id' => $delivery2->id, 'sequence' => 2]);
    $dp3 = OrderDeliveryPoint::create(['order_id' => $order->id, 'location_id' => $delivery3->id, 'sequence' => 3]);

    // Đóng hàng: 185' (10:00 -> 13:05) -> tính 185 - 60 = 125'
    TripCheckpoint::create(['trip_id' => $this->trip->id, 'order_id' => $order->id, 'checkpoint_type' => CheckpointType::ArrivedPickup, 'occurred_at' => Carbon::parse('2026-10-21 10:00')]);
    TripCheckpoint::create(['trip_id' => $this->trip->id, 'order_id' => $order->id, 'checkpoint_type' => CheckpointType::LeftPickup, 'occurred_at' => Carbon::parse('2026-10-21 13:05')]);

    // Điểm 1: 116' (14:00 -> 15:56) -> tính 116 - 60 = 56'
    TripCheckpoint::create(['trip_id' => $this->trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp1->id, 'checkpoint_type' => CheckpointType::ArrivedDelivery, 'occurred_at' => Carbon::parse('2026-10-21 14:00')]);
    TripCheckpoint::create(['trip_id' => $this->trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp1->id, 'checkpoint_type' => CheckpointType::Completed, 'occurred_at' => Carbon::parse('2026-10-21 15:56')]);

    // Điểm 2: 30' (16:30 -> 17:00) -> tính 0'
    TripCheckpoint::create(['trip_id' => $this->trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp2->id, 'checkpoint_type' => CheckpointType::ArrivedDelivery, 'occurred_at' => Carbon::parse('2026-10-21 16:30')]);
    TripCheckpoint::create(['trip_id' => $this->trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp2->id, 'checkpoint_type' => CheckpointType::Completed, 'occurred_at' => Carbon::parse('2026-10-21 17:00')]);

    // Điểm 3: 46' (17:30 -> 18:16) -> tính 0'
    TripCheckpoint::create(['trip_id' => $this->trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp3->id, 'checkpoint_type' => CheckpointType::ArrivedDelivery, 'occurred_at' => Carbon::parse('2026-10-21 17:30')]);
    TripCheckpoint::create(['trip_id' => $this->trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp3->id, 'checkpoint_type' => CheckpointType::Completed, 'occurred_at' => Carbon::parse('2026-10-21 18:16')]);

    $charge = app(OrderChargeCalculator::class)->calculate($order);

    // Tổng thời gian chờ tính tiền: 125' (đóng) + 56' (điểm 1) + 0' (điểm 2) + 0' (điểm 3) = 181'
    // 181' = 3 block 60' lẻ 1' (<= 19') => 3 block * 50.000 = 150.000 đ
    expect($charge->waiting_minutes)->toBe(181)
        ->and((float) $charge->waiting_fee)->toBe(150_000.0)
        ->and(app(OrderChargeCalculator::class)->explainWaiting($order, $charge))
        ->toContain("Đóng hàng 185' (tính 125') + Điểm 1: 116' (tính 56') + Điểm 2: 30' (tính 0') + Điểm 3: 46' (tính 0')")
        ->toContain("miễn 60'/chặng → tính 181' = 3 × 50.000 đ");
});

test('freight rate matches reverse route and handles standard rate type correctly', function () {
    // Chỉ có bảng giá chiều ngược lại: NỘI BÀI -> KCN QUANG CHÂU
    $this->rate->update([
        'origin_zone_id' => $this->delivery->billing_zone_id,
        'destination_zone_id' => $this->pickup->billing_zone_id,
        'rate_type' => '',
        'prices' => ['5' => 1_400_000],
    ]);

    // Đơn có điểm đi KCN QUANG CHÂU -> điểm trả NỘI BÀI (chiều ngược lại của bảng giá)
    $order = ($this->makeOrder)(['chargeable_weight' => 5, 'rate_type' => 'Chuẩn']);
    $charge = app(OrderChargeCalculator::class)->calculate($order);

    expect((float) $charge->base_price)->toBe(1_400_000.0)
        ->and(app(OrderChargeCalculator::class)->explainPrice($order, $charge, $charge->freight_rate_id))
        ->toContain('(chiều đối ứng)');
});

test('backfill command prices completed orders that had no rate yet and leaves the rest alone', function () {
    $prices = $this->rate->prices;
    $this->rate->delete();

    // Đơn hoàn thành lúc chưa có bảng giá → dòng cước không có giá
    $missing = ($this->makeOrder)();
    $missing->update(['status' => OrderStatus::Completed]);
    // Đơn chưa từng có dòng cước (hoàn thành trước khi có tính năng)
    $noCharge = ($this->makeOrder)();
    Order::withoutEvents(fn () => $noCharge->update(['status' => OrderStatus::Completed]));
    // Dòng cước đã sửa tay và dòng đã xuất bảng kê không bị đụng tới
    $manual = ($this->makeOrder)();
    $manual->update(['status' => OrderStatus::Completed]);
    $manual->charge->update(['base_price' => 999_000]);
    $exported = ($this->makeOrder)();
    $exported->update(['status' => OrderStatus::Completed]);
    $exported->charge->update(['exported_at' => now()]);

    FreightRate::create([...$this->rate->only(['customer_id', 'origin_zone_id', 'destination_zone_id', 'cargo_type']), 'prices' => $prices]);

    $this->artisan('order-charges:calculate')->assertSuccessful();

    expect((float) $missing->charge()->first()->base_price)->toBe(1_275_000.0)
        ->and((float) $noCharge->charge()->first()->base_price)->toBe(1_275_000.0)
        ->and((float) $manual->charge()->first()->base_price)->toBe(999_000.0)
        ->and($exported->charge()->first()->base_price)->toBeNull();
});

test('it calculates multi-note freight charges for weight range pricing method', function () {
    $vfc = Customer::create(['code' => 'ASGS(VFC)', 'name' => 'VFC', 'is_active' => true]);
    $ypZone = BillingZone::firstOrCreate(['code' => 'KCN YÊN PHONG'], ['name' => 'KCN Yên Phong, Bắc Ninh']);
    $hpZone = BillingZone::firstOrCreate(['code' => 'HẢI PHÒNG'], ['name' => 'Các KCN Hải Phòng']);

    $locYP = Location::create(['code' => 'YP', 'billing_zone_id' => $ypZone->id, 'name' => 'KCN Yên Phong', 'loc_type' => 'pickup', 'is_active' => true]);
    $locHP = Location::create(['code' => 'HP', 'billing_zone_id' => $hpZone->id, 'name' => 'KCN Hải Phòng', 'loc_type' => 'delivery', 'is_active' => true]);

    $vfcRate = FreightRate::create([
        'customer_id' => $vfc->id,
        'origin_zone_id' => $ypZone->id,
        'destination_zone_id' => $hpZone->id,
        'cargo_type' => CargoType::Gcr,
        'rate_type' => '',
        'pricing_method' => FreightPricingMethod::ByWeightRange,
        'range_prices' => [
            ['from' => 0, 'to' => 2, 'price' => 1_271_768, 'label' => 'Dưới 2T'],
            ['from' => 2, 'to' => 3, 'price' => 1_447_740, 'label' => 'Từ 2T đến 3T'],
            ['from' => 3, 'to' => 4, 'price' => 2_062_898, 'label' => 'Từ 3T đến 4T'],
            ['from' => 4, 'to' => 7, 'price' => 2_682_969, 'label' => 'Từ 4T đến 7T'],
        ],
    ]);

    $order = Order::create([
        'order_code' => 'ORD-VFC-01',
        'type' => OrderType::External,
        'area_id' => $this->area->id,
        'customer_id' => $vfc->id,
        'trip_id' => $this->trip->id,
        'pickup_location_id' => $locYP->id,
        'cargo_type' => CargoType::Gcr,
        'total_weight' => 10_000,
        'chargeable_weight' => 10,
        'status' => OrderStatus::Sent,
        'created_by' => $this->user->id,
    ]);

    OrderDeliveryPoint::create(['order_id' => $order->id, 'location_id' => $locHP->id, 'sequence' => 1]);

    $charge = OrderCharge::create([
        'order_id' => $order->id,
        'customer_id' => $vfc->id,
        'cargo_type' => CargoType::Gcr,
        'chargeable_tonnage' => 10,
        'delivery_notes' => [
            ['number' => 'DN01', 'chargeable_weight' => 7000],
            ['number' => 'DN02', 'chargeable_weight' => '3000'],
        ],
    ]);

    $calculator = app(OrderChargeCalculator::class);
    $calculated = $calculator->calculate($order);

    // 7T rơi vào "Từ 4T đến 7T" (2.682.969) + 3T rơi vào "Từ 3T đến 4T" (2.062.898) = 4.745.867 đ
    expect((float) $calculated->base_price)->toBe(4_745_867.0);

    $explanation = $calculator->explainPrice($order, $calculated, $vfcRate->id);
    expect($explanation)->toContain('Phiếu DN01 (7.000 kg · Từ 4T đến 7T: 2.682.969 đ)')
        ->and($explanation)->toContain('Phiếu DN02 (3.000 kg · Từ 3T đến 4T: 2.062.898 đ)')
        ->and($explanation)->toContain('4.745.867 đ');
});

test('it handles decimal weight strings with comma and dot for weight range tiers', function () {
    $vfc = Customer::firstOrCreate(['code' => 'ASGS(VFC)'], ['name' => 'VFC', 'is_active' => true]);
    $ypZone = BillingZone::firstOrCreate(['code' => 'KCN YÊN PHONG'], ['name' => 'KCN Yên Phong, Bắc Ninh']);
    $hpZone = BillingZone::firstOrCreate(['code' => 'HẢI PHÒNG'], ['name' => 'Các KCN Hải Phòng']);

    $locYP = Location::firstOrCreate(['code' => 'YP'], ['billing_zone_id' => $ypZone->id, 'name' => 'KCN Yên Phong', 'loc_type' => 'pickup', 'is_active' => true]);
    $locHP = Location::firstOrCreate(['code' => 'HP'], ['billing_zone_id' => $hpZone->id, 'name' => 'KCN Hải Phòng', 'loc_type' => 'delivery', 'is_active' => true]);

    $rate = FreightRate::firstOrCreate([
        'customer_id' => $vfc->id,
        'origin_zone_id' => $ypZone->id,
        'destination_zone_id' => $hpZone->id,
    ], [
        'cargo_type' => CargoType::Gcr,
        'rate_type' => '',
        'pricing_method' => FreightPricingMethod::ByWeightRange,
        'range_prices' => [
            ['from' => 0, 'to' => 2, 'price' => 1_271_768, 'label' => 'Dưới 2T'],
            ['from' => 2, 'to' => 3, 'price' => 1_447_740, 'label' => 'Từ 2T đến 3T'],
            ['from' => 3, 'to' => 4, 'price' => 2_062_898, 'label' => 'Từ 3T đến 4T'],
            ['from' => 4, 'to' => 7, 'price' => 2_682_969, 'label' => 'Từ 4T đến 7T'],
        ],
    ]);

    // 4123.232 kg = 4.123232 T -> rơi vào Từ 4T đến 7T (2.682.969)
    expect($rate->priceFor(OrderChargeCalculator::parseKgToTons('4123.232')))->toBe(2_682_969.0);
    expect($rate->priceFor(OrderChargeCalculator::parseKgToTons('4123,232')))->toBe(2_682_969.0);
    // 3000 kg = 3T -> Từ 3T đến 4T
    expect($rate->priceFor(OrderChargeCalculator::parseKgToTons('3000')))->toBe(2_062_898.0);
    // 7000 kg = 7T -> Từ 4T đến 7T
    expect($rate->priceFor(OrderChargeCalculator::parseKgToTons('7000')))->toBe(2_682_969.0);
    // 1999 kg = 1.999T -> Dưới 2T
    expect($rate->priceFor(OrderChargeCalculator::parseKgToTons('1999')))->toBe(1_271_768.0);
    // 2000 kg = 2T -> Từ 2T đến 3T
    expect($rate->priceFor(OrderChargeCalculator::parseKgToTons('2000')))->toBe(1_447_740.0);
});

test('weight range charge converts the billed weight to the vehicle tier of the waiting fee', function (array $weights, float $tonnage, int $expectedFee) {
    $this->rate->update([
        'pricing_method' => FreightPricingMethod::ByWeightRange,
        'range_prices' => [
            ['from' => 0, 'to' => 2, 'price' => 1_000_000],
            ['from' => 2, 'to' => 3, 'price' => 1_200_000],
            ['from' => 3, 'to' => 4, 'price' => 1_478_555],
            ['from' => 4, 'to' => 7, 'price' => 2_000_000],
        ],
    ]);
    // Mỗi bậc một mức phí riêng để biết đúng bậc nào được dùng.
    WaitingFeeRate::create([
        'customer_id' => $this->customer->id,
        'tiers' => [
            ['tonnage' => 2.5, 'fee' => 25_000, 'free_minutes' => 60],
            ['tonnage' => 3.5, 'fee' => 35_000, 'free_minutes' => 60],
            ['tonnage' => 5, 'fee' => 50_000, 'free_minutes' => 60],
            ['tonnage' => 8, 'fee' => 80_000, 'free_minutes' => 60],
        ],
        'fee_block_minutes' => 60,
        'grace_minutes' => 29,
    ]);

    $order = ($this->makeOrder)();
    $charge = new OrderCharge([
        'order_id' => $order->id,
        'customer_id' => $this->customer->id,
        'freight_rate_id' => $this->rate->id,
        'chargeable_tonnage' => $tonnage,
        'delivery_notes' => array_map(fn (mixed $kg): array => ['chargeable_weight' => $kg], $weights),
    ]);

    $waiting = app(OrderChargeCalculator::class)->previewWaiting($order, $charge, 0, 120);

    expect($waiting['fee'])->toBe((float) $expectedFee)
        ->and((float) $charge->chargeable_tonnage)->toBe($tonnage);
})->with([
    'dưới 2 tấn → 2.5T' => [[1999.9], 2.0, 25_000],
    'đúng 2 tấn → 3.5T' => [[2000], 2.0, 35_000],
    'dưới 3 tấn → 3.5T' => [[2999.9], 3.0, 35_000],
    'đúng 3 tấn → 5T' => [[3000], 3.0, 50_000],
    'đơn ASG-8420 → 5T' => [['3273,4'], 3.27, 50_000],
    'đúng 4 tấn → 8T' => [[4000], 4.0, 80_000],
    'đúng 7 tấn → 8T' => [[7000], 7.0, 80_000],
    'nhiều phiếu lấy theo tổng' => [[1500, 1773.4], 3.27, 50_000],
    'chưa nhập kg, trọng tải trùng bậc xe thì giữ bậc đó' => [[], 3.5, 35_000],
    'chưa nhập kg, trọng tải lẻ thì quy đổi' => [[], 3.27, 50_000],
    'trên 7 tấn chưa có quy định' => [[7001], 7.0, 0],
]);

test('vehicle tier charge does not convert an unlisted tonnage for the waiting fee', function () {
    WaitingFeeRate::create([
        'customer_id' => $this->customer->id,
        'tiers' => [['tonnage' => 5, 'fee' => 50_000, 'free_minutes' => 0]],
        'fee_block_minutes' => 60,
    ]);
    $order = ($this->makeOrder)();
    $charge = new OrderCharge([
        'customer_id' => $this->customer->id,
        'freight_rate_id' => $this->rate->id,
        'chargeable_tonnage' => 3.27,
        'delivery_notes' => [['chargeable_weight' => 3273.4]],
    ]);

    expect(app(OrderChargeCalculator::class)->previewWaiting($order, $charge, 0, 120)['rate'])->toBeNull();
});

test('calculating asg-8420 bills one waiting block and explains the converted tier', function () {
    $this->rate->update([
        'pricing_method' => FreightPricingMethod::ByWeightRange,
        'range_prices' => [['from' => 3, 'to' => 4, 'price' => 1_478_555]],
    ]);
    WaitingFeeRate::create([
        'customer_id' => $this->customer->id,
        'tiers' => [
            ['tonnage' => 3.5, 'fee' => 80_000, 'free_minutes' => 60],
            ['tonnage' => 5, 'fee' => 80_000, 'free_minutes' => 120],
        ],
        'fee_block_minutes' => 60,
        'grace_minutes' => 29,
    ]);
    $order = ($this->makeOrder)(['total_weight' => 3273.4, 'chargeable_weight' => 3.27]);
    foreach ([
        [CheckpointType::ArrivedPickup, '08:47'],
        [CheckpointType::LeftPickup, '09:19'],
        [CheckpointType::ArrivedDelivery, '10:49'],
        [CheckpointType::Completed, '13:48'],
    ] as [$type, $at]) {
        TripCheckpoint::create([
            'trip_id' => $order->trip_id,
            'order_id' => $order->id,
            'checkpoint_type' => $type,
            'occurred_at' => Carbon::parse("2026-10-21 {$at}"),
        ]);
    }

    $calculator = app(OrderChargeCalculator::class);
    $charge = $calculator->calculate($order);

    // Đóng 32' miễn hết, hạ 179' − 120' = 59' (> 29') ⇒ 1 block
    expect($charge->waiting_minutes)->toBe(59)
        ->and((float) $charge->waiting_fee)->toBe(80_000.0)
        ->and((float) $charge->base_price)->toBe(1_478_555.0)
        ->and((float) $charge->chargeable_tonnage)->toBe(3.27)
        ->and($calculator->explainWaiting($order, $charge))->toContain('bậc 5T', "tính 59' = 1 × 80.000 đ");
});

test('new charge snapshots the customer fuel percent and rounds the adjusted price up to the thousand', function () {
    $this->customer->update(['fuel_adjustment_percent' => 16.14]);
    $order = ($this->makeOrder)();
    $order->update(['status' => OrderStatus::Completed]);

    $charge = OrderCharge::where('order_id', $order->id)->firstOrFail();

    // 1.275.000 × 1,1614 = 1.480.785 → làm tròn lên nghìn = 1.481.000; đổi % của khách sau đó không ảnh hưởng cước đã tính.
    expect((float) $charge->fuel_adjustment_percent)->toBe(16.14)
        ->and((float) $charge->adjusted_price)->toBe(1_481_000.0);

    $this->customer->update(['fuel_adjustment_percent' => 20]);
    app(OrderChargeCalculator::class)->calculate($order->fresh(), $charge->fresh());

    expect((float) $charge->fresh()->fuel_adjustment_percent)->toBe(16.14);
});

test('adjusted price is always rounded up like excel roundup', function (float $base, float $percent, float $expected) {
    expect(OrderCharge::computeTotals($base, $percent, 0, 0, 0)['adjusted_price'])->toBe($expected);
})->with([
    'small remainder still goes up' => [1_000_100, 0, 1_001_000.0],
    'exact thousand stays' => [1_000_000, 0, 1_000_000.0],
    'fuel percent result rounds up' => [1_000_000, 15.26, 1_153_000.0],
    'binary float noise does not add a thousand' => [2_000_000, 0.35, 2_007_000.0],
]);

test('cancelled trip is charged at the customer cancel percent', function () {
    $this->customer->update(['cancel_trip_percent' => 35]);
    $order = ($this->makeOrder)();
    $order->update(['status' => OrderStatus::Completed]);

    $charge = OrderCharge::where('order_id', $order->id)->firstOrFail();
    expect((float) $charge->cancel_trip_percent)->toBe(35.0)
        ->and((float) $charge->base_price)->toBe(1_275_000.0);

    $charge->update(['is_cancelled_trip' => true]);
    $charge = app(OrderChargeCalculator::class)->calculate($order->fresh(), $charge->fresh());

    expect((float) $charge->base_price)->toBe(446_250.0)
        ->and((float) $charge->adjusted_price)->toBe(447_000.0);
});

test('adding a waiting fee rate later fills the waiting fee of unlocked charges left at zero', function () {
    $orderWithWaiting = function (): Order {
        $order = ($this->makeOrder)();
        foreach ([
            [CheckpointType::ArrivedPickup, '2026-10-21 10:00'],
            [CheckpointType::LeftPickup, '2026-10-21 12:30'],
            [CheckpointType::ArrivedDelivery, '2026-10-21 14:00'],
            [CheckpointType::Completed, '2026-10-21 14:30'],
        ] as [$type, $at]) {
            TripCheckpoint::create(['trip_id' => $order->trip_id, 'order_id' => $order->id, 'checkpoint_type' => $type, 'occurred_at' => Carbon::parse($at)]);
        }

        return $order;
    };

    $calculator = app(OrderChargeCalculator::class);
    $open = $calculator->calculate($orderWithWaiting());

    // Kế toán "Lưu cước" sau khi bảng giá đổi: giữ nguyên số đã sửa tay
    $editedLater = $calculator->calculate($orderWithWaiting());
    $editedLater->update(['manually_updated_at' => now()->addHour()]);

    $locked = $calculator->calculate($orderWithWaiting());
    $locked->update(['exported_at' => now()]);

    expect((float) $open->waiting_fee)->toBe(0.0);

    WaitingFeeRate::create([
        'customer_id' => $this->customer->id,
        'tiers' => [['tonnage' => 5, 'fee' => 50_000, 'free_minutes' => 60]],
        'fee_block_minutes' => 60,
        'grace_minutes' => 19,
    ]);

    // Đóng 150' − 60' miễn = 90' ⇒ 2 block × 50.000
    expect((float) $open->fresh()->waiting_fee)->toBe(100_000.0)
        ->and((float) $open->fresh()->total)->toBe(1_275_000.0 + 100_000.0)
        ->and((float) $editedLater->fresh()->waiting_fee)->toBe(0.0)
        ->and((float) $locked->fresh()->waiting_fee)->toBe(0.0);
});

test('adding a route travel benchmark later recalculates the waiting fee of unlocked charges', function () {
    WaitingFeeRate::create([
        'customer_id' => $this->customer->id,
        'tiers' => [['tonnage' => 5, 'fee' => 50_000, 'free_minutes' => 60]],
        'fee_block_minutes' => 60,
        'grace_minutes' => 19,
    ]);

    $orderWithWaiting = function (): Order {
        $order = ($this->makeOrder)();
        foreach ([
            [CheckpointType::ArrivedPickup, '2026-10-21 10:00'],
            [CheckpointType::LeftPickup, '2026-10-21 12:30'],
            [CheckpointType::ArrivedDelivery, '2026-10-21 14:00'],
            [CheckpointType::Completed, '2026-10-21 14:30'],
        ] as [$type, $at]) {
            TripCheckpoint::create(['trip_id' => $order->trip_id, 'order_id' => $order->id, 'checkpoint_type' => $type, 'occurred_at' => Carbon::parse($at)]);
        }

        return $order;
    };

    $calculator = app(OrderChargeCalculator::class);
    $open = $calculator->calculate($orderWithWaiting());
    $locked = $calculator->calculate($orderWithWaiting());
    $locked->update(['exported_at' => now()]);
    // Kế toán đã sửa tay từ trước khi đổi định mức: vẫn giữ nguyên
    $editedEarlier = $calculator->calculate($orderWithWaiting());
    $editedEarlier->update(['manually_updated_at' => now()->subDay()]);

    // Chưa có định mức: đóng 150' − 60' = 90' ⇒ 2 block
    expect($open->waiting_minutes)->toBe(90)
        ->and((float) $open->waiting_fee)->toBe(100_000.0);

    RouteTravelTime::create(['from_location_id' => $this->pickup->id, 'to_location_id' => $this->delivery->id, 'standard_minutes' => 10, 'is_active' => true]);

    // Có định mức 10': chờ vào kho 80' + hạ 30' = 110' − 60' = 50' ⇒ 140' = 3 block; cước khoá / sửa tay giữ nguyên
    expect($open->fresh()->waiting_minutes)->toBe(140)
        ->and((float) $open->fresh()->waiting_fee)->toBe(150_000.0)
        ->and((float) $locked->fresh()->waiting_fee)->toBe(100_000.0)
        ->and((float) $editedEarlier->fresh()->waiting_fee)->toBe(100_000.0);
});

test('adding a freight price later prices unlocked charges that had no price', function () {
    $order = ($this->makeOrder)(['chargeable_weight' => 8]);
    $charge = app(OrderChargeCalculator::class)->calculate($order);
    expect($charge->base_price)->toBeNull();

    $this->rate->update(['prices' => ['1.25' => 750_000, '5' => 1_275_000, '8' => 1_600_000]]);

    expect((float) $charge->fresh()->base_price)->toBe(1_600_000.0);
});

test('global auto-apply fee with match_location_ids applies to pickup or delivery at Fukang across all customers without duplicating manual fees', function () {
    $fukang = Location::create(['code' => 'FUKANG', 'name' => 'Fukang Technology', 'loc_type' => 'delivery', 'is_active' => true]);
    $otherLoc = Location::create(['code' => 'OTHER-LOC', 'name' => 'Other Warehouse', 'loc_type' => 'delivery', 'is_active' => true]);
    $otherCustomer = Customer::create(['code' => 'ASGS', 'name' => 'ASGS', 'is_active' => true]);

    $dunnageFee = FeeType::create([
        'customer_id' => null,
        'code' => 'dunnage',
        'name' => 'Chi phí thuê chèn (Fukang)',
        'calc_method' => FeeCalcMethod::Fixed,
        'amount' => 80_000,
        'auto_apply' => true,
        'match_location_ids' => [$fukang->id],
        'location_match_mode' => 'any',
        'sort' => 102,
        'is_active' => true,
    ]);

    $calculator = app(OrderChargeCalculator::class);

    // 1. Đơn trả hàng tại Fukang (khách bất kỳ) -> tự cộng 80k
    $deliverToFukang = ($this->makeOrder)(['customer_id' => $otherCustomer->id]);
    $deliverToFukang->deliveryPoints()->first()->update(['location_id' => $fukang->id]);
    $chargeDeliver = $calculator->calculate($deliverToFukang->fresh());
    expect((float) $chargeDeliver->other_fees_total)->toBe(80_000.0)
        ->and($chargeDeliver->fees()->where('fee_type_id', $dunnageFee->id)->where('is_auto', true)->exists())->toBeTrue();

    // 2. Đơn đóng hàng tại Fukang -> tự cộng 80k
    $pickupAtFukang = ($this->makeOrder)(['pickup_location_id' => $fukang->id]);
    $pickupAtFukang->deliveryPoints()->first()->update(['location_id' => $otherLoc->id]);
    $chargePickup = $calculator->calculate($pickupAtFukang->fresh());
    expect((float) $chargePickup->other_fees_total)->toBe(80_000.0);

    // 3. Đơn không đi/về Fukang -> không cộng
    $unrelated = ($this->makeOrder)();
    $unrelated->deliveryPoints()->first()->update(['location_id' => $otherLoc->id]);
    $chargeUnrelated = $calculator->calculate($unrelated->fresh());
    expect((float) $chargeUnrelated->other_fees_total)->toBe(0.0);

    // 4. Chế độ 'delivery' chỉ áp dụng khi hạ hàng, không áp dụng khi đóng hàng
    $dunnageFee->update(['location_match_mode' => 'delivery']);
    expect($dunnageFee->fresh()->matchesRoute($deliverToFukang->fresh()))->toBeTrue()
        ->and($dunnageFee->fresh()->matchesRoute($pickupAtFukang->fresh()))->toBeFalse();
});

test('out-of-range order chargeable weight is sanitized to null instead of overflowing chargeable_tonnage', function () {
    $overflowOrder = ($this->makeOrder)(['chargeable_weight' => 9194.00]);
    $charge = app(OrderChargeCalculator::class)->calculate($overflowOrder);

    expect($charge->exists)->toBeTrue()
        ->and($charge->chargeable_tonnage)->toBeNull()
        ->and($charge->base_price)->toBeNull();

    $negativeOrder = ($this->makeOrder)(['chargeable_weight' => -5]);
    $negativeCharge = app(OrderChargeCalculator::class)->calculate($negativeOrder);

    expect($negativeCharge->chargeable_tonnage)->toBeNull();
});

/** Giá chờ hàng lạnh VFC: nổ máy 100.000 đ / miễn 30', không nổ máy 50.000 đ / miễn 60', block 60'. */
function createEngineWaitingRates(int $customerId): void
{
    foreach ([[WaitingFeeRate::MODE_ENGINE_ON, 100_000, 30], [WaitingFeeRate::MODE_ENGINE_OFF, 50_000, 60]] as [$mode, $fee, $free]) {
        WaitingFeeRate::create([
            'customer_id' => $customerId,
            'surcharge_type' => 'Hàng lạnh',
            'waiting_mode' => $mode,
            'fee_block_minutes' => 60,
            'grace_minutes' => 0,
            'tiers' => [['tonnage' => 1.25, 'fee' => $fee, 'free_minutes' => $free]],
        ]);
    }
}

test('each stop is billed at the price and free minutes of its chosen engine mode', function (?string $loadingMode, ?string $unloadingMode, float $expectedFee) {
    createEngineWaitingRates($this->customer->id);
    $order = ($this->makeOrder)();
    $charge = new OrderCharge([
        'order_id' => $order->id,
        'customer_id' => $this->customer->id,
        'surcharge_type' => 'Hàng lạnh',
        'chargeable_tonnage' => 1.25,
        'waiting_modes' => ['loading' => $loadingMode, 'unloading' => [$order->deliveryPoints()->value('id') => $unloadingMode]],
    ]);

    $waiting = app(OrderChargeCalculator::class)->previewWaiting($order, $charge, 120, 90);

    expect($waiting['fee'])->toBe($expectedFee);
})->with([
    'lấy không nổ máy, trả nổ máy' => [WaitingFeeRate::MODE_ENGINE_OFF, WaitingFeeRate::MODE_ENGINE_ON, 150_000.0],
    'lấy nổ máy, trả không nổ máy' => [WaitingFeeRate::MODE_ENGINE_ON, WaitingFeeRate::MODE_ENGINE_OFF, 250_000.0],
    'chưa chọn thì giữ cách cũ' => [null, null, 200_000.0],
    'mới chọn điểm lấy, điểm trả giữ cách cũ' => [WaitingFeeRate::MODE_ENGINE_OFF, null, 150_000.0],
]);

test('leftover minutes are rounded up per stop once engine modes are chosen', function () {
    createEngineWaitingRates($this->customer->id);
    $order = ($this->makeOrder)();
    $first = $order->deliveryPoints()->first();
    $second = OrderDeliveryPoint::create(['order_id' => $order->id, 'location_id' => $this->pickup->id, 'sequence' => 2]);
    $charge = new OrderCharge([
        'customer_id' => $this->customer->id,
        'surcharge_type' => 'Hàng lạnh',
        'chargeable_tonnage' => 1.25,
        'waiting_modes' => ['loading' => WaitingFeeRate::MODE_ENGINE_ON, 'unloading' => [
            $first->id => WaitingFeeRate::MODE_ENGINE_ON,
            $second->id => WaitingFeeRate::MODE_ENGINE_OFF,
        ]],
    ]);

    // Thứ tự truyền vào theo thứ tự xe ghé (điểm 2 trước) — kiểu chờ vẫn phải khớp đúng điểm.
    $waiting = app(OrderChargeCalculator::class)->previewWaiting($order->fresh(), $charge, 50, [$second->id => 80, $first->id => 50]);

    // Lấy vượt 20' = 1 × 100.000; điểm 2 vượt 20' = 1 × 50.000; điểm 1 vượt 20' = 1 × 100.000
    expect($waiting['minutes'])->toBe(60)
        ->and($waiting['fee'])->toBe(250_000.0)
        ->and($waiting['free_unloading_by_point'])->toBe([$second->id => 60, $first->id => 30]);
});

test('chosen engine modes are ignored when the customer has no engine on and off prices', function () {
    WaitingFeeRate::create([
        'customer_id' => $this->customer->id,
        'surcharge_type' => '',
        'fee_block_minutes' => 60,
        'grace_minutes' => 0,
        'tiers' => [['tonnage' => 5, 'fee' => 50_000, 'free_minutes' => 60]],
    ]);
    $order = ($this->makeOrder)();
    $charge = new OrderCharge([
        'customer_id' => $this->customer->id,
        'chargeable_tonnage' => 5,
        'waiting_modes' => ['loading' => WaitingFeeRate::MODE_ENGINE_ON],
    ]);

    $calculator = app(OrderChargeCalculator::class);

    expect($calculator->previewWaiting($order, $charge, 80, 80)['fee'])->toBe(50_000.0)
        ->and($calculator->hasEngineWaitingModes($order, $charge))->toBeFalse();
});

test('a locked charge keeps its waiting fee even when engine modes are set', function () {
    createEngineWaitingRates($this->customer->id);
    $order = ($this->makeOrder)();
    $charge = app(OrderChargeCalculator::class)->calculate($order);
    $charge->update(['surcharge_type' => 'Hàng lạnh', 'waiting_fee' => 123_000, 'exported_at' => now(), 'waiting_modes' => ['loading' => WaitingFeeRate::MODE_ENGINE_ON]]);

    app(OrderChargeCalculator::class)->calculate($order, $charge);
    app(OrderChargeCalculator::class)->refreshWaiting($order, $charge);

    expect((float) $charge->fresh()->waiting_fee)->toBe(123_000.0);
});

test('chosen modes use the minutes of the right stop when the truck visits stops out of order', function () {
    createEngineWaitingRates($this->customer->id);
    $order = ($this->makeOrder)();
    $first = $order->deliveryPoints()->first();
    $second = OrderDeliveryPoint::create(['order_id' => $order->id, 'location_id' => Location::create(['code' => 'D2', 'name' => 'Điểm 2', 'loc_type' => 'delivery', 'is_active' => true])->id, 'sequence' => 2]);
    RouteTravelTime::create(['from_location_id' => $this->pickup->id, 'to_location_id' => $second->location_id, 'standard_minutes' => 60, 'is_active' => true]);
    RouteTravelTime::create(['from_location_id' => $second->location_id, 'to_location_id' => $first->location_id, 'standard_minutes' => 60, 'is_active' => true]);
    RouteTravelTime::create(['from_location_id' => $this->pickup->id, 'to_location_id' => $first->location_id, 'standard_minutes' => 60, 'is_active' => true]);

    // Xe ghé điểm 2 trước, mỗi chặng chạy đúng định mức 60' nên không có phút chờ vào kho.
    foreach ([
        [CheckpointType::ArrivedPickup, '2026-10-21 08:00', null],
        [CheckpointType::LeftPickup, '2026-10-21 08:30', null],
        [CheckpointType::ArrivedDelivery, '2026-10-21 09:30', $second->id],
        [CheckpointType::Completed, '2026-10-21 11:30', $second->id],
        [CheckpointType::ArrivedDelivery, '2026-10-21 12:30', $first->id],
        [CheckpointType::Completed, '2026-10-21 14:00', $first->id],
    ] as [$type, $at, $pointId]) {
        TripCheckpoint::create(['trip_id' => $order->trip_id, 'order_id' => $order->id, 'delivery_point_id' => $pointId, 'checkpoint_type' => $type, 'occurred_at' => Carbon::parse($at)]);
    }
    $charge = new OrderCharge([
        'customer_id' => $this->customer->id,
        'surcharge_type' => 'Hàng lạnh',
        'chargeable_tonnage' => 1.25,
        'waiting_modes' => ['loading' => WaitingFeeRate::MODE_ENGINE_ON, 'unloading' => [
            $first->id => WaitingFeeRate::MODE_ENGINE_ON,
            $second->id => WaitingFeeRate::MODE_ENGINE_OFF,
        ]],
    ]);

    // Lấy 30' miễn hết; điểm 2: 120' − 60' = 1 × 50.000; điểm 1: 90' − 30' = 1 × 100.000
    expect(app(OrderChargeCalculator::class)->previewWaiting($order->fresh(), $charge, 30)['fee'])->toBe(150_000.0);
});

test('only engine on and off are kept as waiting modes', function (mixed $input, ?array $expected) {
    expect((new OrderCharge(['waiting_modes' => $input]))->waiting_modes)->toBe($expected);
})->with([
    'chưa chọn điểm nào' => [['loading' => null, 'unloading' => [7 => null]], null],
    'giá trị lạ' => [['loading' => ['x'], 'unloading' => [7 => 'normal', 8 => 'engine_on']], ['unloading' => [8 => 'engine_on']]],
]);
