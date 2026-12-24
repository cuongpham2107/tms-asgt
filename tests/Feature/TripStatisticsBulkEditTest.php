<?php

use App\Enums\CargoType;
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
use App\Models\FreightRate;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderDeliveryPoint;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Billing\OrderChargeCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

const REPORT_RANGE = ['startDate' => '2026-12-01', 'endDate' => '2026-12-24'];

beforeEach(function () {
    $this->denied = [];
    Gate::before(fn (User $user, string $ability): bool => ! in_array($ability, $this->denied, true));

    $this->asg = Area::create(['code' => 'ASG', 'name' => 'Hàng GOM', 'is_active' => true, 'sort_order' => 1]);
    $this->nba = Area::create(['code' => 'NBA', 'name' => 'Hàng đến NBA', 'is_active' => true, 'sort_order' => 2]);

    [$this->alsb, $this->clc, $this->unused] = collect(['ALSB', 'CLC', 'SPA'])
        ->map(fn (string $code): Customer => Customer::create(['code' => $code, 'name' => $code, 'is_active' => true]))
        ->all();

    $this->vehicle = Vehicle::create([
        'plate_number' => '20C04357',
        'owner' => 'ASGL',
        'type' => VehicleOwnerType::Company,
        'vehicle_type' => VehicleType::Normal,
        'is_active' => true,
    ]);

    $this->actingAs($this->user = User::factory()->create());

    $this->makeOrder = function (string $code, Customer $customer, Area $area, OrderType $type = OrderType::Hhhk): Order {
        $trip = Trip::create([
            'trip_code' => "TRIP-{$code}",
            'vehicle_id' => $this->vehicle->id,
            'driver_id' => $this->user->id,
            'status' => TripStatus::Completed,
            'started_at' => '2026-12-10 09:00:00',
            'completed_at' => '2026-12-10 10:00:00',
        ]);

        return Order::create([
            'order_code' => $code,
            'type' => $type,
            'area_id' => $area->id,
            'customer_id' => $customer->id,
            'created_by' => $this->user->id,
            'planned_loading_at' => '2026-12-10 08:30:00',
            'trip_id' => $trip->id,
            'status' => OrderStatus::Completed,
        ]);
    };

    $this->customerFilters = fn (array $filters = []): array => collect(
        Livewire::test(TripStatisticsTable::class, [...REPORT_RANGE, 'isReady' => true, ...$filters])
            ->instance()->getRendererConfiguration()['customers']
    )->pluck('count', 'label')->all();
});

test('customer filter only lists customers with trips in the current dates, tab and area', function () {
    ($this->makeOrder)('A1', $this->alsb, $this->asg);
    ($this->makeOrder)('A2', $this->alsb, $this->nba);
    ($this->makeOrder)('C1', $this->clc, $this->nba);
    ($this->makeOrder)('S1', $this->unused, $this->nba, OrderType::External);

    expect(($this->customerFilters)())->toBe(['ALSB' => 2, 'CLC' => 1])
        ->and(($this->customerFilters)(['areaId' => $this->asg->id]))->toBe(['ALSB' => 1])
        ->and(($this->customerFilters)(['activeTab' => 'external']))->toBe(['SPA' => 1])
        ->and(($this->customerFilters)(['startDate' => '2026-12-20']))->toBe([]);
});

test('picking a customer keeps the other customers in the filter while rows are narrowed', function () {
    ($this->makeOrder)('A1', $this->alsb, $this->nba);
    ($this->makeOrder)('C1', $this->clc, $this->nba);

    expect(($this->customerFilters)(['customerId' => $this->alsb->id]))->toBe(['ALSB' => 1, 'CLC' => 1])
        ->and(($this->customerFilters)(['customerId' => $this->unused->id]))->toBe(['ALSB' => 1, 'CLC' => 1, 'SPA' => 0]);

    $page = Livewire::test(TripStatisticsReport::class, REPORT_RANGE)->set('customerId', $this->alsb->id);
    expect($page->instance()->getAllRows()->pluck('code')->all())->toBe(['A1']);
});

test('bulk area change updates only the ticked orders and logs each change', function () {
    $first = ($this->makeOrder)('A1', $this->alsb, $this->asg);
    $second = ($this->makeOrder)('A2', $this->alsb, $this->nba);
    $untouched = ($this->makeOrder)('A3', $this->alsb, $this->asg);
    Activity::query()->delete();

    $page = Livewire::test(TripStatisticsReport::class, REPORT_RANGE);
    expect($page->instance()->getAllRows()->pluck('area', 'code')->all())->toMatchArray(['A1' => 'ASG']);

    $page->callAction('bulkUpdateArea', ['area_id' => $this->nba->id], ['orderIds' => [$first->id, $second->id]])
        ->assertHasNoActionErrors()
        ->assertNotified('Đã đổi khu vực cho 1 đơn sang NBA')
        ->assertDispatched('trip-statistics-selection-saved');

    expect($first->fresh()->area_id)->toBe($this->nba->id)
        ->and($untouched->fresh()->area_id)->toBe($this->asg->id)
        ->and(Activity::query()->where('subject_type', $first->getMorphClass())->pluck('subject_id')->all())->toBe([$first->id])
        ->and($page->instance()->getAllRows()->pluck('area', 'code')->all())->toMatchArray(['A1' => 'NBA', 'A3' => 'ASG']);
});

test('bulk area change can cover every order matching the current filters', function () {
    $matching = [($this->makeOrder)('A1', $this->alsb, $this->asg), ($this->makeOrder)('A2', $this->alsb, $this->asg)];
    $otherCustomer = ($this->makeOrder)('C1', $this->clc, $this->asg);

    Livewire::test(TripStatisticsReport::class, REPORT_RANGE)
        ->set('customerId', $this->alsb->id)
        ->callAction('bulkUpdateArea', ['area_id' => $this->nba->id], ['allFiltered' => true])
        ->assertHasNoActionErrors();

    expect(collect($matching)->map(fn (Order $order): int => $order->fresh()->area_id)->unique()->all())->toBe([$this->nba->id])
        ->and($otherCustomer->fresh()->area_id)->toBe($this->asg->id);
});

test('bulk area change requires a new area', function () {
    $order = ($this->makeOrder)('A1', $this->alsb, $this->asg);

    Livewire::test(TripStatisticsReport::class, REPORT_RANGE)
        ->callAction('bulkUpdateArea', ['area_id' => null], ['orderIds' => [$order->id]])
        ->assertHasActionErrors(['area_id' => 'required']);
});

test('users without order update permission cannot change areas or select rows', function () {
    $order = ($this->makeOrder)('A1', $this->alsb, $this->asg);
    $this->denied = ['Update:Order'];

    Livewire::test(TripStatisticsReport::class, REPORT_RANGE)
        ->assertActionHidden('bulkUpdateArea', ['orderIds' => [$order->id]])
        ->assertActionHidden('bulkUpdateCustomer', ['orderIds' => [$order->id]]);

    expect(Livewire::test(TripStatisticsTable::class, REPORT_RANGE)->instance()->getRendererConfiguration()['canEditOrders'])->toBeFalse();
});

/**
 * Đơn hàng ngoài 5 tấn tuyến Yên Bình → Quế Võ, đã có cước theo khách đang gán.
 */
function makeChargedOrder(object $test, string $code, Customer $customer): Order
{
    $zones = collect(['YEN-BINH', 'QUE-VO'])->map(fn (string $zone): BillingZone => BillingZone::firstOrCreate(['code' => $zone], ['name' => $zone]));
    $locations = $zones->map(fn (BillingZone $zone): Location => Location::firstOrCreate(
        ['code' => $zone->code],
        ['name' => $zone->code, 'billing_zone_id' => $zone->id, 'loc_type' => 'pickup', 'is_active' => true],
    ));

    $order = ($test->makeOrder)($code, $customer, $test->nba, OrderType::External);
    $order->update(['pickup_location_id' => $locations[0]->id, 'chargeable_weight' => 5]);
    OrderDeliveryPoint::create(['order_id' => $order->id, 'location_id' => $locations[1]->id, 'sequence' => 1]);
    app(OrderChargeCalculator::class)->calculate($order->fresh());

    return $order;
}

function setRoutePrice(Customer $customer, int $price): void
{
    $zones = collect(['YEN-BINH', 'QUE-VO'])->map(fn (string $zone): int => BillingZone::firstOrCreate(['code' => $zone], ['name' => $zone])->id);

    FreightRate::create([
        'customer_id' => $customer->id,
        'origin_zone_id' => $zones[0],
        'destination_zone_id' => $zones[1],
        'cargo_type' => CargoType::Gcr,
        'effective_from' => '2026-01-01',
        'prices' => ['5' => $price],
    ]);
}

test('bulk customer change updates only the ticked orders', function () {
    $ticked = ($this->makeOrder)('A1', $this->alsb, $this->asg);
    $untouched = ($this->makeOrder)('A2', $this->alsb, $this->asg);

    Livewire::test(TripStatisticsReport::class, REPORT_RANGE)
        ->callAction('bulkUpdateCustomer', ['customer_id' => $this->clc->id], ['orderIds' => [$ticked->id]])
        ->assertHasNoActionErrors()
        ->assertNotified('Đã đổi 1 đơn sang khách hàng CLC')
        ->assertDispatched('trip-statistics-selection-saved');

    expect($ticked->fresh()->customer_id)->toBe($this->clc->id)
        ->and($untouched->fresh()->customer_id)->toBe($this->alsb->id);
});

test('bulk customer change reprices external orders with the new customer rates', function () {
    setRoutePrice($this->alsb, 1_000_000);
    setRoutePrice($this->clc, 1_500_000);
    $this->alsb->update(['fuel_adjustment_percent' => 2]);
    $this->clc->update(['fuel_adjustment_percent' => 5]);
    $standard = makeChargedOrder($this, 'E1', $this->alsb);
    $handEdited = makeChargedOrder($this, 'E2', $this->alsb);
    $handEdited->charge->update(['fuel_adjustment_percent' => 9]);
    expect((float) $standard->charge->base_price)->toBe(1_000_000.0);

    Livewire::test(TripStatisticsReport::class, [...REPORT_RANGE, 'activeTab' => 'external'])
        ->callAction('bulkUpdateCustomer', ['customer_id' => $this->clc->id], ['allFiltered' => true])
        ->assertHasNoActionErrors();

    $charge = $standard->charge()->first();
    expect($charge->customer_id)->toBe($this->clc->id)
        ->and((float) $charge->base_price)->toBe(1_500_000.0)
        ->and((float) $charge->fuel_adjustment_percent)->toBe(5.0)
        ->and((float) $handEdited->charge()->first()->fuel_adjustment_percent)->toBe(9.0);
});

test('bulk customer change clears the old price when the new customer has no rate', function () {
    setRoutePrice($this->alsb, 1_000_000);
    $order = makeChargedOrder($this, 'E1', $this->alsb);
    expect((float) $order->charge->base_price)->toBe(1_000_000.0);

    Livewire::test(TripStatisticsReport::class, [...REPORT_RANGE, 'activeTab' => 'external'])
        ->callAction('bulkUpdateCustomer', ['customer_id' => $this->clc->id], ['orderIds' => [$order->id]]);

    expect($order->fresh()->customer_id)->toBe($this->clc->id)
        ->and($order->charge()->first()->base_price)->toBeNull();
});

test('bulk customer change keeps orders already locked in a billing statement', function () {
    setRoutePrice($this->alsb, 1_000_000);
    $order = makeChargedOrder($this, 'E1', $this->alsb);
    $order->charge()->first()->update(['exported_at' => now()]);

    Livewire::test(TripStatisticsReport::class, [...REPORT_RANGE, 'activeTab' => 'external'])
        ->callAction('bulkUpdateCustomer', ['customer_id' => $this->clc->id], ['orderIds' => [$order->id]]);

    expect($order->fresh()->customer_id)->toBe($this->alsb->id)
        ->and($order->charge()->first()->customer_id)->toBe($this->alsb->id);
});

test('bulk customer change keeps external orders when the user cannot edit charges', function () {
    $external = ($this->makeOrder)('E1', $this->alsb, $this->nba, OrderType::External);
    $hhhk = ($this->makeOrder)('A1', $this->alsb, $this->nba);
    $this->denied = ['Update:TripCharge'];

    Livewire::test(TripStatisticsReport::class, REPORT_RANGE)
        ->callAction('bulkUpdateCustomer', ['customer_id' => $this->clc->id], ['orderIds' => [$external->id, $hhhk->id]]);

    expect($external->fresh()->customer_id)->toBe($this->alsb->id)
        ->and($hhhk->fresh()->customer_id)->toBe($this->clc->id);
});
