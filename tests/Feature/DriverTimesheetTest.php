<?php

use App\Enums\ShiftType;
use App\Filament\Pages\DriverTimesheetReport;
use App\Models\DriverShift;
use App\Models\User;
use App\Services\Export\DriverTimesheetExcelExporter;
use App\Services\Shift\DriverTimesheetService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Gate::before(fn () => true);
    Role::create(['name' => 'driver', 'guard_name' => 'web']);

    $this->driverA = User::factory()->create(['name' => 'Tài xế A']);
    $this->driverB = User::factory()->create(['name' => 'Tài xế B']);
    collect([$this->driverA, $this->driverB])->each->assignRole('driver');
});

function timesheetShift(User $driver, string $start, ?string $end, ShiftType $type = ShiftType::Full): DriverShift
{
    return DriverShift::create([
        'driver_id' => $driver->id,
        'shift_type' => $type,
        'start_time' => Carbon::parse($start),
        'end_time' => $end ? Carbon::parse($end) : null,
    ]);
}

test('classifies a shift from its actual start and end times', function (string $start, string $end, ShiftType $expected) {
    expect(DriverTimesheetService::classify(Carbon::parse($start), Carbon::parse($end))['type'])->toBe($expected);
})->with([
    'day only' => ['2026-10-05 08:00', '2026-10-05 19:30', ShiftType::MorningHalf],
    'night only' => ['2026-10-05 20:00', '2026-10-06 07:50', ShiftType::NightHalf],
    'full 24h' => ['2026-10-05 07:40', '2026-10-06 08:00', ShiftType::Full],
    'day overrun under threshold stays X/2' => ['2026-10-05 08:00', '2026-10-05 22:00', ShiftType::MorningHalf],
    'night starting late evening' => ['2026-10-05 17:00', '2026-10-06 08:00', ShiftType::NightHalf],
    'short shift falls back to larger window' => ['2026-10-05 18:00', '2026-10-05 23:00', ShiftType::NightHalf],
    'early-morning start belongs to previous night' => ['2026-10-06 02:00', '2026-10-06 08:00', ShiftType::NightHalf],
]);

test('assigns a shift to the work day by its start time with early check-in grace', function () {
    expect(DriverTimesheetService::classify(Carbon::parse('2026-10-06 06:30'), Carbon::parse('2026-10-06 19:00'))['date'])
        ->toBe('2026-10-06')
        ->and(DriverTimesheetService::classify(Carbon::parse('2026-10-06 02:00'), Carbon::parse('2026-10-06 08:00'))['date'])
        ->toBe('2026-10-05');
});

test('uses actual times over the shift type the driver picked', function () {
    timesheetShift($this->driverA, '2026-10-05 08:00', '2026-10-06 08:00', ShiftType::MorningHalf);

    $sheet = DriverTimesheetService::forMonth(Carbon::parse('2026-10-01'));
    $row = collect($sheet['rows'])->firstWhere('driver.id', $this->driverA->id);

    expect($row['cells']['2026-10-05'])->toBe(ShiftType::Full);
});

test('merges a day half and a night half on the same work day into X', function () {
    timesheetShift($this->driverA, '2026-10-05 08:00', '2026-10-05 20:00', ShiftType::MorningHalf);
    timesheetShift($this->driverA, '2026-10-05 20:00', '2026-10-06 08:00', ShiftType::NightHalf);

    $sheet = DriverTimesheetService::forMonth(Carbon::parse('2026-10-01'));
    $row = collect($sheet['rows'])->firstWhere('driver.id', $this->driverA->id);

    expect($row['cells']['2026-10-05'])->toBe(ShiftType::Full)
        ->and($row['total'])->toBe(1.0);
});

test('counts X, X/2 and Y/2 per day and work units per driver', function () {
    timesheetShift($this->driverA, '2026-10-05 08:00', '2026-10-06 08:00');
    timesheetShift($this->driverA, '2026-10-06 08:00', '2026-10-06 20:00', ShiftType::MorningHalf);
    timesheetShift($this->driverB, '2026-10-05 08:00', '2026-10-05 20:00', ShiftType::MorningHalf);
    timesheetShift($this->driverB, '2026-11-01 08:00', '2026-11-01 20:00', ShiftType::MorningHalf);

    $sheet = DriverTimesheetService::forMonth(Carbon::parse('2026-10-15'));
    $rowA = collect($sheet['rows'])->firstWhere('driver.id', $this->driverA->id);
    $rowB = collect($sheet['rows'])->firstWhere('driver.id', $this->driverB->id);

    expect($sheet['days'])->toHaveCount(31)
        ->and($sheet['totals']['2026-10-05'])->toBe(['full' => 1, 'morning_half' => 1, 'night_half' => 0])
        ->and($sheet['totals']['2026-10-06'])->toBe(['full' => 0, 'morning_half' => 1, 'night_half' => 0])
        ->and($rowA['total'])->toBe(1.5)
        ->and($rowB['total'])->toBe(0.5);
});

test('an open shift counts up to now, capped at the end of its work day', function () {
    Carbon::setTestNow('2026-10-05 15:00');
    timesheetShift($this->driverA, '2026-10-05 08:00', null);

    $sheet = DriverTimesheetService::forMonth(Carbon::parse('2026-10-01'));
    $row = collect($sheet['rows'])->firstWhere('driver.id', $this->driverA->id);

    expect($row['cells']['2026-10-05'])->toBe(ShiftType::MorningHalf);
});

test('the timesheet page renders driver rows and the daily totals', function () {
    timesheetShift($this->driverA, '2026-10-05 08:00', '2026-10-06 08:00');
    $this->actingAs(User::factory()->create());

    Livewire::test(DriverTimesheetReport::class, ['month' => '2026-10'])
        ->assertOk()
        ->assertSee('Tài xế A')
        ->assertSee('Tổng X/2');
});

test('exports the timesheet to excel with daily totals and colored cells', function () {
    timesheetShift($this->driverA, '2026-10-05 08:00', '2026-10-06 08:00');
    timesheetShift($this->driverB, '2026-10-05 08:00', '2026-10-05 20:00', ShiftType::MorningHalf);

    $sheet = app(DriverTimesheetExcelExporter::class)
        ->build(DriverTimesheetService::forMonth(Carbon::parse('2026-10-01')), 'Bảng công lái xe tháng 10/2026')
        ->getActiveSheet();

    // Cột A: lái xe, B..AF: ngày 1..31, AG: tổng công. Ngày 05 là cột F.
    expect($sheet->getCell('A1')->getValue())->toBe('Bảng công lái xe tháng 10/2026')
        ->and($sheet->getCell('F2')->getValue())->toBe('05')
        ->and($sheet->getCell('A3')->getValue())->toBe('Tài xế A')
        ->and($sheet->getCell('F3')->getValue())->toBe('X')
        ->and($sheet->getCell('F4')->getValue())->toBe('X/2')
        ->and($sheet->getCell('AG3')->getValue())->toEqual(1.0)
        ->and($sheet->getCell('A5')->getValue())->toBe('Tổng X')
        ->and($sheet->getCell('F5')->getValue())->toBe(1)
        ->and($sheet->getCell('F6')->getValue())->toBe(1)
        ->and($sheet->getCell('F7')->getValue())->toBe(0)
        ->and($sheet->getStyle('F3')->getFill()->getStartColor()->getRGB())->toBe('E0F2FE')
        ->and($sheet->getAutoFilter()->getRange())->toBe('A2:AG4');
});

test('the timesheet page downloads the excel file for the selected month', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test(DriverTimesheetReport::class, ['month' => '2026-10'])
        ->call('exportExcel')
        ->assertFileDownloaded('bang-cong-lai-xe-2026-10.xlsx');
});

test('picking month and year switches the timesheet period', function () {
    $this->actingAs(User::factory()->create());

    Livewire::test(DriverTimesheetReport::class, ['month' => '2026-10'])
        ->call('selectPeriod', 3, 2025)
        ->assertSet('month', '2025-03')
        ->call('selectPeriod', 13, 2025)
        ->assertSet('month', now()->format('Y-m'));
});
