<?php

use App\Enums\CargoType;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\VehicleStatus;
use App\Filament\Resources\Orders\Pages\CreateOrder;
use App\Filament\Resources\Orders\Pages\EditOrder;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('external order without chargeable_weight requires input when assigning transport', function () {
    Gate::before(fn () => true);

    Role::create(['name' => 'driver', 'guard_name' => 'web']);

    $user = User::factory()->create();
    $this->actingAs($user);

    $driver = User::factory()->create();
    $driver->assignRole('driver');

    $vehicle = Vehicle::factory()->create(['status' => VehicleStatus::On]);
    $area = Area::create(['code' => 'HN', 'name' => 'Hà Nội', 'type' => 'external']);
    $customer = Customer::create(['code' => 'CUST01', 'name' => 'Khách A']);

    $externalOrder = Order::create([
        'order_code' => 'EXT001',
        'type' => OrderType::External,
        'status' => OrderStatus::Draft,
        'area_id' => $area->id,
        'customer_id' => $customer->id,
        'cargo_name' => 'Hàng mẫu',
        'cargo_type' => CargoType::Gcr,
        'chargeable_weight' => null,
        'created_by' => $user->id,
    ]);

    Livewire::test(ListOrders::class, [
        'activeOrderTypeFilter' => 'external',
        'activePlaceFilter' => 'HN',
        'showMineOnly' => false,
    ])->loadTable()
        ->callTableAction('assign_transport', $externalOrder, [
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'chargeable_weight' => 3.5,
        ])
        ->assertHasNoTableActionErrors();

    $externalOrder->refresh();
    expect((float) $externalOrder->chargeable_weight)->toEqual(3.5)
        ->and($externalOrder->status)->toBe(OrderStatus::Sent);
});

test('assigning transport rejects invalid chargeable_weight outside tonnage options', function () {
    Gate::before(fn () => true);

    Role::create(['name' => 'driver', 'guard_name' => 'web']);

    $user = User::factory()->create();
    $this->actingAs($user);

    $driver = User::factory()->create();
    $driver->assignRole('driver');

    $vehicle = Vehicle::factory()->create(['status' => VehicleStatus::On]);
    $area = Area::create(['code' => 'HN', 'name' => 'Hà Nội', 'type' => 'external']);
    $customer = Customer::create(['code' => 'CUST02', 'name' => 'Khách B']);

    $externalOrder = Order::create([
        'order_code' => 'EXT002',
        'type' => OrderType::External,
        'status' => OrderStatus::Draft,
        'area_id' => $area->id,
        'customer_id' => $customer->id,
        'cargo_name' => 'Hàng mẫu',
        'cargo_type' => CargoType::Gcr,
        'chargeable_weight' => null,
        'created_by' => $user->id,
    ]);

    Livewire::test(ListOrders::class, [
        'activeOrderTypeFilter' => 'external',
        'activePlaceFilter' => 'HN',
        'showMineOnly' => false,
    ])->loadTable()
        ->callTableAction('assign_transport', $externalOrder, [
            'vehicle_id' => $vehicle->id,
            'driver_id' => $driver->id,
            'chargeable_weight' => '9194',
        ])
        ->assertHasTableActionErrors(['chargeable_weight']);

    expect($externalOrder->fresh()->chargeable_weight)->toBeNull();
});

test('creating and editing an external order validates chargeable_weight against allowed options', function () {
    Gate::before(fn () => true);

    $user = User::factory()->create();
    $this->actingAs($user);

    $area = Area::create(['code' => 'HN', 'name' => 'Hà Nội', 'type' => 'external']);
    $customer = Customer::create(['code' => 'CUST03', 'name' => 'Khách C']);

    Livewire::test(CreateOrder::class)
        ->fillForm([
            'type' => OrderType::External->value,
            'area_id' => $area->id,
            'customer_id' => $customer->id,
            'cargo_type' => CargoType::Gcr->value,
            'chargeable_weight' => '9194',
        ])
        ->call('create')
        ->assertHasFormErrors(['chargeable_weight' => 'in']);

    $order = Order::create([
        'order_code' => 'EXT003',
        'type' => OrderType::External,
        'status' => OrderStatus::Draft,
        'area_id' => $area->id,
        'customer_id' => $customer->id,
        'cargo_type' => CargoType::Gcr,
        'chargeable_weight' => 5,
        'created_by' => $user->id,
    ]);

    Livewire::test(EditOrder::class, ['record' => $order->getRouteKey()])
        ->fillForm([
            'chargeable_weight' => '9194',
        ])
        ->call('save')
        ->assertHasFormErrors(['chargeable_weight' => 'in']);

    expect((float) $order->fresh()->chargeable_weight)->toEqual(5.0);
});
