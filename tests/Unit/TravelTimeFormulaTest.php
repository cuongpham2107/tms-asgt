<?php

use App\Services\Billing\TravelTimeFormula;
use Carbon\Carbon;

test('splitTravel caps moving time at the benchmark and puts the rest into warehouse entry', function (int $actual, ?int $standard, array $expected) {
    expect(TravelTimeFormula::splitTravel($actual, $standard))->toBe($expected);
})->with([
    'vượt định mức' => [86, 60, ['moving' => 60, 'warehouse_entry' => 26]],
    'nhanh hơn định mức' => [40, 60, ['moving' => 40, 'warehouse_entry' => 0]],
    'chưa có định mức' => [86, null, ['moving' => 86, 'warehouse_entry' => 0]],
]);

test('standardArrival is departure plus moving time and never later than the actual arrival', function () {
    $departed = Carbon::parse('2026-12-04 06:21');
    $arrived = Carbon::parse('2026-12-04 07:47');

    expect(TravelTimeFormula::standardArrival($departed, 60, $arrived)->format('H:i'))->toBe('07:21')
        ->and(TravelTimeFormula::standardArrival($departed, 120, $arrived)->format('H:i'))->toBe('07:47')
        ->and(TravelTimeFormula::standardArrival(null, 60, $arrived)->format('H:i'))->toBe('07:47');
});

test('deliveryLegs applies each leg benchmark from the previous point and adds warehouse entry to billable unloading', function () {
    // ALSB(1) -> NBA(2) định mức 30', NBA(2) -> SEV(3) định mức 35'
    $benchmarks = ['1:2' => 30, '2:3' => 35];

    $legs = TravelTimeFormula::deliveryLegs(1, Carbon::parse('2026-12-04 08:00'), [
        ['location_id' => 2, 'arrived_at' => Carbon::parse('2026-12-04 08:44'), 'delivered_at' => Carbon::parse('2026-12-04 09:00')],
        ['location_id' => 3, 'arrived_at' => Carbon::parse('2026-12-04 09:10'), 'delivered_at' => Carbon::parse('2026-12-04 09:40')],
        ['location_id' => 4, 'arrived_at' => null, 'delivered_at' => null],
    ], $benchmarks);

    expect($legs[0]['moving'])->toBe(30)
        ->and($legs[0]['warehouse_entry'])->toBe(14)
        ->and($legs[0]['standard_arrived_at']->format('H:i'))->toBe('08:30')
        ->and($legs[0]['billable_unloading'])->toBe(30)
        ->and($legs[1]['moving'])->toBe(10)
        ->and($legs[1]['warehouse_entry'])->toBe(0)
        ->and($legs[1]['billable_unloading'])->toBe(30)
        ->and($legs[2]['moving'])->toBeNull()
        ->and($legs[2]['standard_arrived_at'])->toBeNull()
        ->and($legs[2]['billable_unloading'])->toBe(0);
});
