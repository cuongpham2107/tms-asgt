<?php

use App\Enums\CargoType;
use App\Enums\FreightPricingMethod;
use App\Models\BillingZone;
use App\Models\Customer;
use App\Models\FreightRate;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function makeVfcRate(string $destinationCode, string $rateType, array $prices): FreightRate
{
    $vfc = Customer::firstOrCreate(['code' => 'ASGS (VFC)'], ['name' => 'VFC', 'is_active' => true]);
    $origin = BillingZone::firstOrCreate(['code' => 'KCN-QUE-VO-1'], ['name' => 'KCN Quế Võ 1']);
    $destination = BillingZone::firstOrCreate(['code' => $destinationCode], ['name' => $destinationCode]);

    return FreightRate::create([
        'customer_id' => $vfc->id,
        'origin_zone_id' => $origin->id,
        'destination_zone_id' => $destination->id,
        'cargo_type' => CargoType::Gcr,
        'rate_type' => $rateType,
        'pricing_method' => FreightPricingMethod::ByWeightRange,
        'prices' => $prices,
        'range_prices' => [
            ['from' => 0, 'to' => 2, 'label' => 'Dưới 2T', 'price' => $prices['2.5']],
            ['from' => 4, 'to' => 7, 'label' => 'Từ 4T đến 7T', 'price' => $prices['8']],
        ],
    ]);
}

function runColdRateMigration(): void
{
    (require database_path('migrations/2026_12_15_203909_restore_vehicle_pricing_on_cold_freight_rates.php'))->up();
}

test('cold vfc rates are priced by vehicle tonnage again', function () {
    $rate = makeVfcRate('KCN-TAM-NONG', 'Hàng lạnh', ['1.25' => 2_295_020, '2.5' => 3_063_260, '5' => 4_357_240, '8' => 5_150_700]);

    expect($rate->priceFor(5))->toBe(5_150_700.0);

    runColdRateMigration();
    $rate->refresh();

    expect($rate->pricing_method)->toBe(FreightPricingMethod::ByVehicle)
        ->and($rate->range_prices)->toBe([])
        ->and($rate->priceFor(5))->toBe(4_357_240.0)
        ->and($rate->priceFor(1.25))->toBe(2_295_020.0)
        ->and($rate->priceCode(5))->toEndWith('Hàng lạnh-5');
});

test('missing 7 ton cold prices are filled from the quote', function () {
    $rate = makeVfcRate('KCN-THANG-LONG-II', 'Hàng lạnh', ['2.5' => 1_634_450, '5' => 2_386_200, '8' => 2_871_200]);

    runColdRateMigration();

    expect($rate->refresh()->priceFor(7))->toBe(2_750_920.0);
});

test('standard vfc weight range rates are left untouched', function () {
    $rate = makeVfcRate('KCN-TAM-NONG', '', ['2.5' => 1_271_768, '5' => 2_062_898, '8' => 2_682_969]);

    runColdRateMigration();
    $rate->refresh();

    expect($rate->pricing_method)->toBe(FreightPricingMethod::ByWeightRange)
        ->and($rate->priceFor(5))->toBe(2_682_969.0);
});
