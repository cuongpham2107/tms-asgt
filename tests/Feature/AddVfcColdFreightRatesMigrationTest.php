<?php

use App\Enums\CargoType;
use App\Enums\FreightPricingMethod;
use App\Models\BillingZone;
use App\Models\Customer;
use App\Models\FreightRate;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function runAddColdRatesMigration(): void
{
    (require database_path('migrations/2026_12_16_140938_add_vfc_cold_freight_rates_for_more_zones.php'))->up();
}

beforeEach(function () {
    $this->vfc = Customer::create(['code' => 'ASGS (VFC)', 'name' => 'VFC', 'is_active' => true]);
    $this->origin = BillingZone::create(['code' => 'KCN-QUE-VO-1', 'name' => 'KCN Quế Võ 1']);
});

test('it adds cold rates priced by vehicle tonnage for mapped destination zones', function () {
    $haiPhong = BillingZone::create(['code' => 'HAI-PHONG', 'name' => 'Hải Phòng']);

    runAddColdRatesMigration();

    $rate = FreightRate::query()
        ->where('customer_id', $this->vfc->id)
        ->where('origin_zone_id', $this->origin->id)
        ->where('destination_zone_id', $haiPhong->id)
        ->sole();

    expect($rate->rate_type)->toBe('Hàng lạnh')
        ->and($rate->cargo_type)->toBe(CargoType::Gcr)
        ->and($rate->pricing_method)->toBe(FreightPricingMethod::ByVehicle)
        ->and($rate->priceFor(5))->toBe(3_365_900.0)
        ->and($rate->priceFor(10))->toBe(5_138_458.6);
});

test('it skips zones that already have a cold rate and zones that do not exist', function () {
    $hoangMai = BillingZone::create(['code' => 'HOANG-MAI', 'name' => 'Hoàng Mai']);
    FreightRate::create([
        'customer_id' => $this->vfc->id,
        'origin_zone_id' => $this->origin->id,
        'destination_zone_id' => $hoangMai->id,
        'cargo_type' => CargoType::Gcr,
        'rate_type' => 'Hàng lạnh',
        'prices' => ['5' => 1],
    ]);

    runAddColdRatesMigration();
    runAddColdRatesMigration();

    expect(FreightRate::count())->toBe(1)
        ->and(FreightRate::first()->priceFor(5))->toBe(1.0);
});
