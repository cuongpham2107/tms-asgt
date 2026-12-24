<?php

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Enums\VehicleType;
use App\Filament\Pages\TripStatisticsReport;
use App\Filament\Widgets\TripStatisticsTable;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

const REPORT_RANGE = ['startDate' => '2026-12-01', 'endDate' => '2026-12-24'];

beforeEach(function () {
    $this->canUpdateOrder = true;
    Gate::before(fn (User $user, string $ability): bool => $ability !== 'Update:Order' || $this->canUpdateOrder);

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
    $this->canUpdateOrder = false;

    Livewire::test(TripStatisticsReport::class, REPORT_RANGE)
        ->assertActionHidden('bulkUpdateArea', ['orderIds' => [$order->id]]);

    expect(Livewire::test(TripStatisticsTable::class, REPORT_RANGE)->instance()->getRendererConfiguration()['canEditOrders'])->toBeFalse();
});
