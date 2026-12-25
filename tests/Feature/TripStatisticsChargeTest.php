<?php

use App\Enums\CargoType;
use App\Enums\CheckpointType;
use App\Enums\FreightPricingMethod;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Enums\VehicleType;
use App\Filament\Pages\TripStatisticsReport;
use App\Filament\Widgets\TripStatisticsTable;
use App\Models\Area;
use App\Models\BillingZone;
use App\Models\Customer;
use App\Models\FeeType;
use App\Models\FreightRate;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderCharge;
use App\Models\OrderDeliveryPoint;
use App\Models\Trip;
use App\Models\TripCheckpoint;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WaitingFeeRate;
use App\Services\Billing\OrderChargeCalculator;
use App\Services\Export\TripExcelExportService;
use Carbon\Carbon;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Gate::before(fn () => true);

    // Global fee types used to be inserted by the fee_types migration; since 3eb25894 they live in the seed data only.
    $feeTypes = json_decode(file_get_contents(database_path('seeders/data/pricing_and_fees.json')), true)['fee_types'];
    FeeType::insert(collect($feeTypes)->whereNull('customer_id')->values()->all());

    $this->user = User::factory()->create();
    $this->actingAs($this->user);

    $area = Area::create(['code' => 'NBA', 'name' => 'Nội Bài', 'is_active' => true, 'sort_order' => 1]);
    $this->customer = Customer::create(['code' => 'SAFO', 'name' => 'SAFO', 'is_active' => true]);
    $customer = $this->customer;
    $pickup = Location::create(['code' => 'FUKANG', 'billing_zone_id' => BillingZone::firstOrCreate(['code' => 'KCN QUANG CHÂU'], ['name' => 'Kcn Quang Châu'])->id, 'name' => 'Fukang', 'loc_type' => 'pickup', 'is_active' => true]);
    $delivery = Location::create(['code' => 'ALSC', 'billing_zone_id' => BillingZone::firstOrCreate(['code' => 'NỘI BÀI'], ['name' => 'Nội Bài'])->id, 'name' => 'Nhà ga ALSC', 'loc_type' => 'delivery', 'is_active' => true]);
    $vehicle = Vehicle::create([
        'plate_number' => '20C04368',
        'owner' => 'ASGL',
        'type' => VehicleOwnerType::Company,
        'vehicle_type' => VehicleType::Normal,
        'is_active' => true,
    ]);

    $this->trip = Trip::create([
        'trip_code' => 'TRIP-EXT-01',
        'vehicle_id' => $vehicle->id,
        'driver_id' => $this->user->id,
        'status' => TripStatus::Completed,
        'started_at' => Carbon::parse('2026-10-21 10:00:00'),
        'completed_at' => Carbon::parse('2026-10-21 13:00:00'),
    ]);

    $this->rate = FreightRate::create([
        'customer_id' => $customer->id,
        'origin_zone_id' => BillingZone::firstOrCreate(['code' => 'KCN QUANG CHÂU'], ['name' => 'Kcn Quang Châu'])->id,
        'destination_zone_id' => BillingZone::firstOrCreate(['code' => 'NỘI BÀI'], ['name' => 'Nội Bài'])->id,
        'cargo_type' => CargoType::Gcr,
        'prices' => ['5' => 1_300_000],
    ]);

    $this->order = Order::create([
        'order_code' => 'ASG-272',
        'type' => OrderType::External,
        'area_id' => $area->id,
        'customer_id' => $customer->id,
        'trip_id' => $this->trip->id,
        'pickup_location_id' => $pickup->id,
        'cargo_type' => CargoType::Gcr,
        'total_weight' => 900,
        'chargeable_weight' => 5,
        'planned_loading_at' => Carbon::parse('2026-10-21 10:30:00'),
        'status' => OrderStatus::Sent,
        'created_by' => $this->user->id,
    ]);

    OrderDeliveryPoint::create(['order_id' => $this->order->id, 'location_id' => $delivery->id, 'sequence' => 1]);

    $this->order->update(['status' => OrderStatus::Completed]);
    $this->charge = OrderCharge::where('order_id', $this->order->id)->firstOrFail();

    $this->page = fn () => Livewire::test(TripStatisticsReport::class, [
        'startDate' => '2026-10-01',
        'endDate' => '2026-10-31',
        'activeTab' => 'external',
    ]);
});

test('external tab shows the freight charge of each order', function () {
    $component = ($this->page)()->assertSuccessful();

    $config = Livewire::test(TripStatisticsTable::class, [
        'isReady' => true,
        'startDate' => '2026-10-01',
        'endDate' => '2026-10-31',
        'activeTab' => 'external',
    ])->instance()->getRendererConfiguration();
    $row = $config['rows'][0];

    expect($config['showCharges'])->toBeTrue()
        ->and($config['showChargeableWeight'])->toBeTrue()
        ->and($row['orderId'])->toBe($this->order->id)
        ->and($row['variant'])->toBe('single')
        ->and($row['charge']['total'])->toBe(1_300_000.0)
        ->and($row['charge']['missing'])->toBeFalse()
        ->and($row['charge']['locked'])->toBeFalse();
});

test('edit charge action saves manual fields, other fees and totals', function () {
    $loadingFee = FeeType::where('code', 'loading_unloading')->firstOrFail();

    ($this->page)()
        ->callAction('editCharge', data: [
            'delivery_notes' => [
                ['number' => 'PGH-123', 'actual_weight' => 10_000, 'chargeable_weight' => 7_000],
                ['number' => 'PGH-124', 'actual_weight' => '', 'chargeable_weight' => 3_000],
            ],
            'fuel_adjustment_percent' => 10,
            'vat_percent' => 8,
            'fees' => [
                ['fee_type_id' => $loadingFee->id, 'amount' => 200_000],
            ],
        ], arguments: ['orderId' => $this->order->id])
        ->assertHasNoActionErrors();

    $charge = $this->charge->fresh();

    // 1.300.000 × 1,1 = 1.430.000; + 200.000 phí bốc xếp = 1.630.000; VAT 8% = 130.400
    expect($charge->delivery_notes)->toEqual([
        ['number' => 'PGH-123', 'actual_weight' => 10_000.0, 'chargeable_weight' => 7_000.0],
        ['number' => 'PGH-124', 'actual_weight' => null, 'chargeable_weight' => 3_000.0],
    ])
        ->and((float) $charge->adjusted_price)->toBe(1_430_000.0)
        ->and((float) $charge->other_fees_total)->toBe(200_000.0)
        ->and((float) $charge->vat_amount)->toBe(130_400.0)
        ->and((float) $charge->total)->toBe(1_760_400.0)
        ->and($charge->fees)->toHaveCount(1);
});

test('edit charge modal shows trip milestones and price breakdown', function () {
    ($this->page)()
        ->mountAction('editCharge', arguments: ['orderId' => $this->order->id])
        ->assertMountedActionModalSee(['Mốc thời gian', 'Đóng hàng', 'Hạ hàng', '20C04368', 'Hàng thường (GCR)', '1.300.000 đ', 'Thanh toán'])
        // Diễn giải đơn giá gốc và phí giờ chờ
        ->assertMountedActionModalSee(['KCN QUANG CHÂU → NỘI BÀI · 5T: 1.300.000 đ', 'chưa có phí giờ chờ cho khách SAFO']);
});

test('price breakdown updates while editing the form', function () {
    ($this->page)()
        ->mountAction('editCharge', arguments: ['orderId' => $this->order->id])
        ->fillForm(['base_price' => 2_000_000, 'fuel_adjustment_percent' => 10, 'vat_percent' => 8])
        // 2.000.000 × 1,1 = 2.200.000; VAT 8% = 176.000 → 2.376.000
        ->assertMountedActionModalSee(['2.200.000 đ', '176.000 đ', '2.376.000 đ']);
});

test('changing tonnage or return trip looks up the price again on the form', function () {
    $this->rate->update(['prices' => ['5' => 1_300_000, '8' => 2_000_000]]);

    ($this->page)()
        ->mountAction('editCharge', arguments: ['orderId' => $this->order->id])
        ->fillForm(['chargeable_tonnage' => 8])
        ->assertMountedActionModalSee('2.000.000 đ')
        ->fillForm(['is_return_trip' => true])
        ->assertMountedActionModalSee('1.000.000 đ')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $charge = $this->charge->fresh();

    expect((float) $charge->base_price)->toBe(1_000_000.0)
        ->and((float) $charge->chargeable_tonnage)->toBe(8.0)
        ->and($charge->price_code)->toEndWith('-8');
});

test('other fees only list customer fee types and stores non-zero ones', function () {
    $customerFee = FeeType::create([
        'code' => 'cust_fee_test',
        'name' => 'Phí riêng khách hàng',
        'customer_id' => $this->customer->id,
        'is_active' => true,
    ]);

    $component = ($this->page)()->mountAction('editCharge', arguments: ['orderId' => $this->order->id]);

    $fees = collect($component->instance()->mountedActions[0]['data']['fees']);
    expect($fees)->toHaveCount(1)
        ->and((int) $fees->first()['fee_type_id'])->toBe($customerFee->id)
        ->and((float) $fees->first()['amount'])->toEqual(0.0);

    $forkliftId = FeeType::where('code', 'forklift')->value('id');
    $component
        ->fillForm(['fees' => [
            ['fee_type_id' => $customerFee->id, 'amount' => 0],
            ['fee_type_id' => $forkliftId, 'amount' => 150_000],
        ]])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $charge = $this->charge->fresh();
    expect($charge->fees)->toHaveCount(1)
        ->and($charge->fees->first()->fee_type_id)->toBe($forkliftId)
        ->and((float) $charge->other_fees_total)->toBe(150_000.0);
});

test('money inputs accept thousands separators', function () {
    ($this->page)()
        ->mountAction('editCharge', arguments: ['orderId' => $this->order->id])
        ->fillForm(['base_price' => '2,000,000', 'waiting_fee' => '150,000'])
        ->assertMountedActionModalSee(['2.000.000 đ', '2.150.000 đ'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $charge = $this->charge->fresh();
    expect((float) $charge->base_price)->toBe(2_000_000.0)
        ->and((float) $charge->waiting_fee)->toBe(150_000.0)
        ->and((float) $charge->total)->toBe(2_150_000.0);
});

test('locked charge cannot be edited or recalculated', function () {
    $this->charge->update(['exported_at' => now()]);
    $this->rate->update(['prices' => ['5' => 9_000_000]]);

    ($this->page)()
        ->callAction('editCharge', data: ['delivery_notes' => [['number' => 'PGH-999']]], arguments: ['orderId' => $this->order->id])
        ->call('recalculateCharge', $this->order->id);

    $charge = $this->charge->fresh();

    expect($charge->delivery_notes[0]['number'])->toBeNull()
        ->and((float) $charge->base_price)->toBe(1_300_000.0);

    $row = ($this->page)()->instance()->getReactTableConfiguration()['rows'][0];

    expect($row['charge']['locked'])->toBeTrue()
        ->and($row['charge']['missing'])->toBeFalse();
});

test('recalculate looks up the rate again', function () {
    $this->rate->update(['prices' => ['5' => 1_500_000]]);

    ($this->page)()->call('recalculateCharge', $this->order->id);

    expect((float) $this->charge->fresh()->base_price)->toBe(1_500_000.0);
});

test('exporting excel does not lock charges, lockCharge locks and unlockCharge reopens them', function () {
    $component = ($this->page)();
    $component->instance()->exportExcel();

    expect($this->charge->fresh()->isLocked())->toBeFalse();

    $component->call('lockCharge', $this->order->id);

    expect($this->charge->fresh()->isLocked())->toBeTrue()
        ->and($this->charge->fresh()->exported_by)->toBe($this->user->id);

    $component->call('unlockCharge', $this->order->id);

    expect($this->charge->fresh()->isLocked())->toBeFalse();
});

test('external cargo sheet includes the charge columns', function () {
    $spreadsheet = app(TripExcelExportService::class)->buildSpreadsheet(Trip::whereKey($this->trip->id));
    $sheet = $spreadsheet->getSheet(1);

    $headers = collect($sheet->rangeToArray('A2:AZ2')[0])->filter()->values();
    $values = collect($sheet->rangeToArray('A3:AZ3')[0]);
    $column = fn (string $header) => $values[collect($sheet->rangeToArray('A2:AZ2')[0])->search($header)];

    expect($headers)->toContain('Mã giá', 'Đơn giá', 'Chi phí bốc xếp', 'Thanh toán', 'Số phiếu giao hàng')
        ->and((float) $column('Đơn giá'))->toBe(1_300_000.0)
        ->and((float) $column('Thanh toán'))->toBe(1_300_000.0);
});

test('each split delivery note becomes its own row in the external cargo sheet', function () {
    $this->charge->update(['delivery_notes' => [
        ['number' => 'PGH-1', 'actual_weight' => 10_000, 'chargeable_weight' => 7_000],
        ['number' => 'PGH-2', 'actual_weight' => null, 'chargeable_weight' => 3_000],
    ]]);

    $sheet = app(TripExcelExportService::class)->buildSpreadsheet(Trip::whereKey($this->trip->id))->getSheet(1);
    $headers = $sheet->rangeToArray('A2:AZ2')[0];
    $cell = fn (int $row, string $header) => $sheet->rangeToArray("A{$row}:AZ{$row}")[0][array_search($header, $headers, true)];

    // Dòng tách chép nguyên thông tin đơn, chỉ khác phiếu & trọng lượng; tiền chỉ ở dòng gốc.
    expect($cell(4, 'Mã đơn hàng'))->toBe('ASG-272')
        ->and($cell(3, 'Số phiếu giao hàng'))->toBe('PGH-1')
        ->and($cell(4, 'Số phiếu giao hàng'))->toBe('PGH-2')
        ->and((float) $cell(3, 'Trọng lượng tính tiền'))->toBe(7_000.0)
        ->and((float) $cell(4, 'Trọng lượng tính tiền'))->toBe(3_000.0)
        ->and((float) $cell(3, 'Thanh toán'))->toBe(1_300_000.0)
        ->and($cell(4, 'Thanh toán'))->toBeEmpty();
});

test('missing price can be added to the price table from the charge modal', function () {
    $this->rate->delete();
    $noiBai = BillingZone::where('code', 'NỘI BÀI')->firstOrFail();
    $delivery = $this->order->deliveryPoints()->first()->location;
    $delivery->update(['billing_zone_id' => null]);
    app(OrderChargeCalculator::class)->calculate($this->order->fresh());

    ($this->page)()
        ->callAction([
            TestAction::make('editCharge')->arguments(['orderId' => $this->order->id]),
            TestAction::make('addFreightRate')->schemaComponent('base_price'),
        ], data: [
            // Form giống "Thêm đơn giá vận chuyển": khách hàng, khu vực đi, loại hàng, bậc tải điền sẵn theo đơn
            'destination_zone_id' => $noiBai->id,
            'prices' => ['5' => '1.500.000'],
        ])
        ->assertHasNoActionErrors()
        ->assertMountedActionModalSee('1.500.000 đ')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $rate = FreightRate::where('destination_zone_id', $noiBai->id)->firstOrFail();

    // Địa điểm chưa có khu vực được gán luôn, đơn giá mới áp ngay vào dòng cước
    expect($rate->priceFor(5))->toBe(1_500_000.0)
        ->and($delivery->fresh()->billing_zone_id)->toBe($noiBai->id)
        ->and((float) $this->charge->fresh()->base_price)->toBe(1_500_000.0)
        ->and($this->charge->fresh()->freight_rate_id)->toBe($rate->id);
});

test('changing the destination zone in the price modal loads that route\'s existing prices', function () {
    $vsip = BillingZone::create(['code' => 'KCN VSIP BẮC NINH', 'name' => 'KCN VSIP BẮC NINH']);
    FreightRate::create([
        'customer_id' => $this->rate->customer_id,
        'origin_zone_id' => $this->rate->origin_zone_id,
        'destination_zone_id' => $vsip->id,
        'cargo_type' => CargoType::Gcr,
        'prices' => ['5' => 2_000_000, '8' => 2_500_000],
    ]);
    $empty = BillingZone::create(['code' => 'CHƯA CÓ GIÁ', 'name' => 'Chưa có giá']);

    $page = ($this->page)()->mountAction([
        TestAction::make('editCharge')->arguments(['orderId' => $this->order->id]),
        TestAction::make('addFreightRate')->schemaComponent('base_price'),
    ]);

    // KeyValue giữ state dạng danh sách [key, value].
    $prices = fn (): array => collect($page->get('mountedActions.1.data.prices'))->mapWithKeys(fn (array $row): array => [(string) $row['key'] => $row['value']])->all();

    $page->set('mountedActions.1.data.destination_zone_id', $vsip->id);
    expect($prices())->toBe(['5' => 2_000_000, '8' => 2_500_000]);

    // Tuyến chưa có giá: chỉ còn bậc tải của đơn để kế toán nhập.
    $page->set('mountedActions.1.data.destination_zone_id', $empty->id);
    expect(array_keys($prices()))->toBe([5]);
});

test('legend chips filter the external tab by charge status', function () {
    $page = ($this->page)();

    expect($page->instance()->getChargeStatusCounts())->toBe(['locked' => 0, 'missing' => 0]);

    $page->call('toggleChargeStatus', 'missing')->assertSet('chargeStatus', 'missing');
    expect($page->instance()->getAllRows())->toHaveCount(0);

    $this->charge->update(['base_price' => null]);
    expect($page->instance()->getChargeStatusCounts())->toBe(['locked' => 0, 'missing' => 1])
        ->and($page->instance()->getAllRows()->pluck('order_id')->all())->toBe([$this->order->id])
        ->and($page->instance()->getReactTableConfiguration()['rows'][0]['charge']['missing'])->toBeTrue();

    // Bấm lại thì bỏ lọc; đã xuất bảng kê thì thuộc nhóm khoá
    $this->charge->update(['exported_at' => now()]);
    $page->call('toggleChargeStatus', 'missing')->assertSet('chargeStatus', null)
        ->call('toggleChargeStatus', 'locked');
    expect($page->instance()->getAllRows()->pluck('order_id')->all())->toBe([$this->order->id]);
});

test('edit charge modal pre-fills milestones and allows editing them', function () {
    ($this->page)()
        ->mountAction('editCharge', arguments: ['orderId' => $this->order->id])
        ->fillForm([
            'summary_requested_at' => '2026-10-21 09:00:00',
            'summary_loading_at' => '2026-10-21 09:15:00',
            'summary_departed_at' => '2026-10-21 10:45:00',
            'summary_arrived_at' => '2026-10-21 12:00:00',
            'summary_unloaded_at' => '2026-10-21 12:30:00',
        ])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($this->order->fresh()->planned_loading_at->format('Y-m-d H:i:s'))->toBe('2026-10-21 09:00:00');

    $checkpoints = TripCheckpoint::where('order_id', $this->order->id)->get();
    expect($checkpoints)->toHaveCount(4);

    $tA = $checkpoints->firstWhere('checkpoint_type', CheckpointType::ArrivedPickup);
    $tB = $checkpoints->firstWhere('checkpoint_type', CheckpointType::LeftPickup);
    $tC = $checkpoints->firstWhere('checkpoint_type', CheckpointType::ArrivedDelivery);
    $tD = $checkpoints->firstWhere('checkpoint_type', CheckpointType::Completed);

    expect($tA?->occurred_at->format('Y-m-d H:i:s'))->toBe('2026-10-21 09:15:00')
        ->and($tB?->occurred_at->format('Y-m-d H:i:s'))->toBe('2026-10-21 10:45:00')
        ->and($tC?->occurred_at->format('Y-m-d H:i:s'))->toBe('2026-10-21 12:00:00')
        ->and($tD?->occurred_at->format('Y-m-d H:i:s'))->toBe('2026-10-21 12:30:00');

    $dp = $this->order->deliveryPoints()->first();
    expect($dp->arrived_at->format('Y-m-d H:i:s'))->toBe('2026-10-21 12:00:00')
        ->and($dp->delivered_at->format('Y-m-d H:i:s'))->toBe('2026-10-21 12:30:00');

    // Dữ liệu bảng thống kê phản ánh ngay các mốc mới sau khi lưu
    $summary = app(TripExcelExportService::class)
        ->getTripSummaryRowsFromOrders(Order::query()->whereKey($this->order->id))
        ->firstWhere('order_id', $this->order->id);

    expect($summary['time_a']->format('Y-m-d H:i:s'))->toBe('2026-10-21 09:15:00')
        ->and($summary['time_b']->format('Y-m-d H:i:s'))->toBe('2026-10-21 10:45:00')
        ->and($summary['time_c']->format('Y-m-d H:i:s'))->toBe('2026-10-21 12:00:00')
        ->and($summary['time_d']->format('Y-m-d H:i:s'))->toBe('2026-10-21 12:30:00')
        ->and($summary['time_loading'])->toBe(90)
        ->and($summary['time_travel'])->toBe(75)
        ->and($summary['time_unloading'])->toBe(30);
});

test('changing milestones recalculates waiting duration and waiting fee on the form', function () {
    WaitingFeeRate::create([
        'customer_id' => $this->order->customer_id,
        'surcharge_type' => '',
        'waiting_mode' => 'normal',
        'fee_block_minutes' => 15,
        'grace_minutes' => 5,
        'tiers' => [
            ['tonnage' => 5, 'free_minutes' => 30, 'fee' => 50_000],
        ],
    ]);

    ($this->page)()
        ->mountAction('editCharge', arguments: ['orderId' => $this->order->id])
        ->fillForm([
            'summary_loading_at' => '2026-10-21 09:00:00',
            'summary_departed_at' => '2026-10-21 10:00:00',
            'summary_arrived_at' => '2026-10-21 11:00:00',
            'summary_unloaded_at' => '2026-10-21 11:45:00',
        ])
        // Tổng chờ: 60 + 45 = 105 phút; tính phí: 2 + 1 = 3 blocks × 50.000 = 150.000đ
        ->assertMountedActionModalSee([
            '150.000 đ',
            "Đóng hàng 60' + hạ hàng 45'",
            "miễn 30'/chặng → tính 45'",
        ]);
});

test('saving edit charge sets manually_updated_at and reflects in react table row', function () {
    expect($this->charge->fresh()->manually_updated_at)->toBeNull();

    ($this->page)()
        ->mountAction('editCharge', arguments: ['orderId' => $this->order->id])
        ->fillForm([
            'base_price' => 1_400_000,
        ])
        ->callMountedAction();

    $freshCharge = $this->charge->fresh();
    expect($freshCharge->manually_updated_at)->not->toBeNull()
        ->and((float) $freshCharge->base_price)->toBe(1_400_000.0);

    $page = ($this->page)();
    $rows = $page->instance()->getReactTableConfiguration()['rows'];
    expect($rows[0]['charge']['isEdited'])->toBeTrue()
        ->and($rows[0]['charge']['updatedAt'])->not->toBeNull();
});

test('base_price input is hidden when customer uses weight range pricing', function () {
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

    $vfcTrip = Trip::create([
        'trip_code' => 'TRIP-VFC-99',
        'vehicle_id' => $this->trip->vehicle_id,
        'driver_id' => $this->user->id,
        'status' => TripStatus::Completed,
        'started_at' => Carbon::parse('2026-10-21 08:00:00'),
        'completed_at' => Carbon::parse('2026-10-21 11:00:00'),
    ]);

    $order = Order::create([
        'order_code' => 'ORD-VFC-TEST',
        'type' => OrderType::External,
        'area_id' => Area::first()->id,
        'customer_id' => $vfc->id,
        'trip_id' => $vfcTrip->id,
        'pickup_location_id' => $locYP->id,
        'cargo_type' => CargoType::Gcr,
        'total_weight' => 10_000,
        'chargeable_weight' => 10,
        'planned_loading_at' => Carbon::parse('2026-10-21 08:00:00'),
        'status' => OrderStatus::Completed,
        'created_by' => $this->user->id,
    ]);
    OrderDeliveryPoint::create(['order_id' => $order->id, 'location_id' => $locHP->id, 'sequence' => 1]);

    $charge = app(OrderChargeCalculator::class)->calculate($order);

    // Mở modal cước: ô base_price (Đơn giá vận chuyển gốc) bị ẩn
    ($this->page)()
        ->mountAction('editCharge', arguments: ['orderId' => $order->id])
        ->assertMountedActionModalDontSee(['Đơn giá vận chuyển gốc'])
        ->fillForm([
            'delivery_notes' => [
                ['number' => 'DN01', 'chargeable_weight' => 7000],
                ['number' => 'DN02', 'chargeable_weight' => 3000],
            ],
        ])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect((float) $charge->fresh()->base_price)->toBe(4_745_867.0);
});

test('typing the billed weight on the form looks up the waiting fee by the converted tier', function () {
    $this->rate->update([
        'pricing_method' => FreightPricingMethod::ByWeightRange,
        'range_prices' => [
            ['from' => 0, 'to' => 2, 'price' => 1_000_000],
            ['from' => 3, 'to' => 4, 'price' => 1_478_555],
        ],
    ]);
    WaitingFeeRate::create([
        'customer_id' => $this->customer->id,
        'tiers' => [
            ['tonnage' => 2.5, 'fee' => 25_000, 'free_minutes' => 0],
            ['tonnage' => 5, 'fee' => 80_000, 'free_minutes' => 0],
        ],
        'fee_block_minutes' => 60,
        'grace_minutes' => 0,
    ]);
    app(OrderChargeCalculator::class)->calculate($this->order->fresh(), $this->charge->fresh());

    $page = ($this->page)()
        ->mountAction('editCharge', arguments: ['orderId' => $this->order->id])
        ->set('mountedActions.0.data.summary_loading_at', '2026-10-21T08:00')
        ->set('mountedActions.0.data.summary_departed_at', '2026-10-21T09:00');
    $data = $page->get('mountedActions.0.data');
    $note = array_key_first($data['delivery_notes']);
    $page->set("mountedActions.0.data.delivery_notes.{$note}.chargeable_weight", '3273.4');

    $data = $page->get('mountedActions.0.data');
    expect((float) str_replace(',', '', (string) $data['waiting_fee']))->toBe(80_000.0)
        ->and((float) $data['chargeable_tonnage'])->toBe(3.273);
    $page->assertMountedActionModalSee('bậc 5T');
});

test('edit charge saves fee notes and charges a cancelled trip at the cancel percent', function () {
    $dropFee = FeeType::where('code', 'extra_drop')->firstOrFail();

    ($this->page)()
        ->callAction('editCharge', data: [
            'chargeable_tonnage' => 5,
            'is_cancelled_trip' => true,
            'cancel_trip_percent' => 70,
            'fees' => [
                ['fee_type_id' => $dropFee->id, 'amount' => 100_000, 'note' => '1 điểm rớt'],
            ],
        ], arguments: ['orderId' => $this->order->id])
        ->assertHasNoActionErrors();

    $charge = $this->charge->fresh(['fees']);

    expect($charge->is_cancelled_trip)->toBeTrue()
        ->and((float) $charge->base_price)->toBe(910_000.0)
        ->and($charge->fees->first()->note)->toBe('1 điểm rớt')
        ->and((float) $charge->other_fees_total)->toBe(100_000.0);
});

test('customer info can be edited from inside the charge modal', function () {
    $customer = $this->order->customer;

    ($this->page)()
        ->callAction([
            TestAction::make('editCharge')->arguments(['orderId' => $this->order->id]),
            TestAction::make('editCustomer')->schemaComponent('summary_customer_code'),
        ], data: [
            'name' => $customer->name,
            'code' => $customer->code,
            'tax_code' => '0107372515',
            'fuel_adjustment_percent' => 16.68,
            'cancel_trip_percent' => 70,
        ])
        ->assertHasNoActionErrors();

    $customer->refresh();

    expect($customer->tax_code)->toBe('0107372515')
        ->and((float) $customer->fuel_adjustment_percent)->toBe(16.68)
        ->and((float) $customer->cancel_trip_percent)->toBe(70.0);
});

test('editing summary unloading time on a single-point order updates waiting preview and breakdown', function () {
    WaitingFeeRate::create([
        'customer_id' => $this->customer->id,
        'surcharge_type' => '',
        'waiting_mode' => WaitingFeeRate::MODE_NORMAL,
        'fee_block_minutes' => 60,
        'grace_minutes' => 29,
        'tiers' => [
            ['tonnage' => 5, 'fee' => 50_000, 'free_minutes' => 180],
        ],
    ]);

    foreach ([
        [CheckpointType::ArrivedPickup, '2026-10-21 08:00:00'],
        [CheckpointType::LeftPickup, '2026-10-21 09:00:00'],
        [CheckpointType::ArrivedDelivery, '2026-10-21 10:00:00'],
        [CheckpointType::Completed, '2026-10-21 11:30:00'],
    ] as [$type, $at]) {
        TripCheckpoint::create([
            'trip_id' => $this->trip->id,
            'order_id' => $this->order->id,
            'delivery_point_id' => in_array($type, [CheckpointType::ArrivedDelivery, CheckpointType::Completed], true) ? $this->order->deliveryPoints()->value('id') : null,
            'checkpoint_type' => $type,
            'occurred_at' => Carbon::parse($at),
        ]);
    }

    ($this->page)()
        ->mountAction('editCharge', arguments: ['orderId' => $this->order->id])
        ->fillForm(['summary_unloaded_at' => '2026-10-21 15:30:00'])
        ->assertMountedActionModalSee(['Đóng hàng 60\' + hạ hàng 330\'', 'tính 150\' = 3 × 50.000 đ']);
});

test('charge modal rejects chargeable_tonnage exceeding database precision', function () {
    ($this->page)()
        ->callAction(
            TestAction::make('editCharge')->arguments(['orderId' => $this->order->id]),
            data: [
                'chargeable_tonnage' => 9194,
            ],
        )
        ->assertHasActionErrors(['chargeable_tonnage' => 'max']);
});

test('charge modal opens cleanly when order has an out-of-range chargeable_weight', function () {
    $this->order->charge()->delete();
    $this->order->update(['chargeable_weight' => 9194.00]);

    ($this->page)()
        ->mountAction('editCharge', arguments: ['orderId' => $this->order->id])
        ->assertActionMounted('editCharge');

    $charge = OrderCharge::where('order_id', $this->order->id)->firstOrFail();

    expect($charge->chargeable_tonnage)->toBeNull();
});

test('accountant picks the engine mode of each stop and the fee updates and is saved', function () {
    foreach ([[WaitingFeeRate::MODE_ENGINE_ON, 100_000, 30], [WaitingFeeRate::MODE_ENGINE_OFF, 50_000, 60]] as [$mode, $fee, $free]) {
        WaitingFeeRate::create([
            'customer_id' => $this->customer->id,
            'surcharge_type' => 'Hàng lạnh',
            'waiting_mode' => $mode,
            'fee_block_minutes' => 60,
            'grace_minutes' => 0,
            'tiers' => [['tonnage' => 1.25, 'fee' => $fee, 'free_minutes' => $free]],
        ]);
    }
    $this->charge->update(['surcharge_type' => 'Hàng lạnh', 'chargeable_tonnage' => 1.25, 'waiting_fee' => 77_000]);
    $point = $this->order->deliveryPoints()->value('id');
    foreach ([
        [CheckpointType::ArrivedPickup, '2026-10-21 08:00:00', null],
        [CheckpointType::LeftPickup, '2026-10-21 10:00:00', null],
        [CheckpointType::ArrivedDelivery, '2026-10-21 11:00:00', $point],
        [CheckpointType::Completed, '2026-10-21 12:30:00', $point],
    ] as [$type, $at, $pointId]) {
        TripCheckpoint::create(['trip_id' => $this->trip->id, 'order_id' => $this->order->id, 'delivery_point_id' => $pointId, 'checkpoint_type' => $type, 'occurred_at' => Carbon::parse($at)]);
    }
    $fee = fn ($page): float => (float) str_replace(',', '', (string) $page->get('mountedActions.0.data.waiting_fee'));

    $page = ($this->page)()
        ->mountAction('editCharge', arguments: ['orderId' => $this->order->id])
        ->assertMountedActionModalSee('Chưa chọn, đang tạm tính theo cách cũ');
    // Chỉ mở modal thì phí đã sửa tay còn nguyên.
    expect($fee($page))->toBe(77_000.0);

    $page->set('mountedActions.0.data.waiting_modes.loading', WaitingFeeRate::MODE_ENGINE_OFF)
        ->set("mountedActions.0.data.waiting_modes.unloading.{$point}", WaitingFeeRate::MODE_ENGINE_ON);
    expect($fee($page))->toBe(150_000.0);

    $page->callMountedAction()->assertHasNoFormErrors();
    $charge = $this->charge->fresh();
    expect((float) $charge->waiting_fee)->toBe(150_000.0)
        ->and($charge->waiting_modes)->toBe(['loading' => WaitingFeeRate::MODE_ENGINE_OFF, 'unloading' => [$point => WaitingFeeRate::MODE_ENGINE_ON]]);
});

test('engine mode choice is hidden for customers without engine on and off prices', function () {
    ($this->page)()
        ->mountAction('editCharge', arguments: ['orderId' => $this->order->id])
        ->assertMountedActionModalDontSee('Kiểu chờ');
});
