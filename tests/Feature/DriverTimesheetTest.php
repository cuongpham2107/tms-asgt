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

    $this->driverA = User::factory()->create(['name' => 'Tài xế A', 'employee_code' => 'ASGT-60010']);
    $this->driverB = User::factory()->create(['name' => 'Tài xế B', 'employee_code' => 'ASGT 00916']);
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

test('classifies a shift from its actual start and end times', function (string $start, string $end, ?ShiftType $expected) {
    expect(DriverTimesheetService::classify(Carbon::parse($start), Carbon::parse($end))['type'])->toBe($expected);
})->with([
    'day only' => ['2026-10-05 08:00', '2026-10-05 19:30', ShiftType::MorningHalf],
    'night only' => ['2026-10-05 20:00', '2026-10-06 07:50', ShiftType::NightHalf],
    'full 24h' => ['2026-10-05 07:40', '2026-10-06 08:00', ShiftType::Full],
    'day overrun under threshold stays X/2' => ['2026-10-05 08:00', '2026-10-05 22:00', ShiftType::MorningHalf],
    'night starting late evening' => ['2026-10-05 17:00', '2026-10-06 08:00', ShiftType::NightHalf],
    'night 6h is enough for Y/2' => ['2026-10-05 20:00', '2026-10-06 02:00', ShiftType::NightHalf],
    'X needs 6h in both windows' => ['2026-10-05 14:00', '2026-10-06 02:00', ShiftType::Full],
    'short shift earns nothing' => ['2026-10-05 09:00', '2026-10-05 11:00', null],
    '4h + 4h is not enough for any half' => ['2026-10-05 16:00', '2026-10-06 00:00', null],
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
        ->and($sheet['totals']['2026-10-05'])->toBe(['full' => 1, 'morning_half' => 1, 'night_half' => 0, 'day' => 2, 'night' => 1])
        ->and($sheet['totals']['2026-10-06'])->toBe(['full' => 0, 'morning_half' => 1, 'night_half' => 0, 'day' => 1, 'night' => 0])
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

test('exports the timesheet to excel with codes, daily totals and a raw shift sheet', function () {
    timesheetShift($this->driverA, '2026-10-05 08:00', '2026-10-06 08:00');
    timesheetShift($this->driverB, '2026-10-05 08:00', '2026-10-05 20:00', ShiftType::MorningHalf);

    $book = app(DriverTimesheetExcelExporter::class)
        ->build(DriverTimesheetService::forMonth(Carbon::parse('2026-10-01')), 'Bảng công lái xe tháng 10/2026');
    $sheet = $book->getSheet(0);
    $logs = $book->getSheet(1);

    // A: mã NV, B: họ tên, C..AG: ngày 1..31, AH: tổng công. Ngày 05 là cột G. Mã 00916 đứng trước 60010.
    expect($sheet->getCell('A1')->getValue())->toBe('Bảng công lái xe tháng 10/2026')
        ->and($sheet->getCell('G2')->getValue())->toBe('05')
        ->and($sheet->getCell('A3')->getValue())->toBe('ASGT 00916')
        ->and($sheet->getCell('B3')->getValue())->toBe('Tài xế B')
        ->and($sheet->getCell('G3')->getValue())->toBe('X/2')
        ->and($sheet->getCell('G4')->getValue())->toBe('X')
        ->and($sheet->getCell('AH4')->getValue())->toEqual(1.0)
        ->and($sheet->getCell('A5')->getValue())->toBe('Tổng X')
        ->and($sheet->getCell('G5')->getValue())->toBe(1)
        ->and($sheet->getCell('G6')->getValue())->toBe(1)
        ->and($sheet->getCell('G7')->getValue())->toBe(0)
        ->and($sheet->getCell('A8')->getValue())->toBe('Tổng làm ca ngày (X + X/2)')
        ->and($sheet->getCell('G8')->getValue())->toBe(2)
        ->and($sheet->getCell('A9')->getValue())->toBe('Tổng làm ca đêm (X + Y/2)')
        ->and($sheet->getCell('G9')->getValue())->toBe(1)
        ->and($sheet->getStyle('G4')->getFill()->getStartColor()->getRGB())->toBe('E0F2FE')
        ->and($sheet->getAutoFilter()->getRange())->toBe('A2:AH4')
        ->and($logs->getTitle())->toBe('Dữ liệu chấm vào-ra')
        ->and($logs->getCell('A3')->getValue())->toBe('ASGT 00916')
        ->and($logs->getCell('D3')->getValue())->toBe('05/10/2026 08:00')
        ->and($logs->getCell('I3')->getValue())->toBe('X/2')
        ->and($logs->getCell('A4')->getValue())->toBe('ASGT-60010');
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

test('orders drivers by the number in their employee code', function () {
    $noCode = User::factory()->create(['name' => 'Không mã', 'employee_code' => null]);
    $lower = User::factory()->create(['name' => 'Mã thường', 'employee_code' => 'asgt0025']);
    collect([$noCode, $lower])->each->assignRole('driver');

    $codes = collect(DriverTimesheetService::forMonth(Carbon::parse('2026-10-01'))['rows'])->pluck('driver.name')->all();

    expect($codes)->toBe(['Mã thường', 'Tài xế B', 'Tài xế A', 'Không mã']);
});

test('lists raw check-in and check-out per shift and flags a different picked shift', function () {
    Carbon::setTestNow('2026-10-20 10:00');
    timesheetShift($this->driverA, '2026-10-05 08:00', '2026-10-06 08:00', ShiftType::MorningHalf);
    timesheetShift($this->driverA, '2026-10-06 08:00', '2026-10-06 20:00', ShiftType::MorningHalf);
    timesheetShift($this->driverB, '2026-10-20 07:30', null);

    $logs = DriverTimesheetService::forMonth(Carbon::parse('2026-10-01'))['logs'];

    expect($logs)->toHaveCount(3)
        ->and($logs[0]['driver']->is($this->driverB))->toBeTrue()
        ->and($logs[0]['end'])->toBeNull()
        ->and($logs[0]['type'])->toBe(ShiftType::MorningHalf)
        ->and($logs[1]['date'])->toBe('2026-10-05')
        ->and($logs[1]['day_hours'])->toBe(12.0)
        ->and($logs[1]['night_hours'])->toBe(12.0)
        ->and($logs[1]['picked'])->toBe(ShiftType::MorningHalf)
        ->and($logs[1]['type'])->toBe(ShiftType::Full)
        ->and($logs[1]['mismatch'])->toBeTrue()
        ->and($logs[2]['mismatch'])->toBeFalse();
});

test('clicking a timesheet cell filters the raw shift table to that driver and day', function () {
    timesheetShift($this->driverA, '2026-10-05 08:00', '2026-10-05 20:00', ShiftType::MorningHalf);
    timesheetShift($this->driverA, '2026-10-07 08:00', '2026-10-07 20:00', ShiftType::MorningHalf);
    timesheetShift($this->driverB, '2026-10-05 20:00', '2026-10-06 08:00', ShiftType::NightHalf);
    $this->actingAs(User::factory()->create());

    $page = Livewire::test(DriverTimesheetReport::class, ['month' => '2026-10'])
        ->assertSee('Dữ liệu chấm vào/ra')
        ->assertSee('Tổng làm ca ngày');

    expect($page->instance()->filteredLogs())->toHaveCount(3);

    $page->call('focusCell', $this->driverA->id, '2026-10-05');
    expect($page->instance()->filteredLogs())->toHaveCount(1);

    $page->call('clearLogFilter')->set('logSearch', '00916');
    expect($page->instance()->filteredLogs())->toHaveCount(1);
});

test('a closed shift short of 6h in every window is flagged and earns no work unit', function () {
    timesheetShift($this->driverA, '2026-10-05 09:00', '2026-10-05 11:00');
    timesheetShift($this->driverA, '2026-10-06 08:00', '2026-10-06 20:00', ShiftType::MorningHalf);

    $sheet = DriverTimesheetService::forMonth(Carbon::parse('2026-10-01'));
    $row = collect($sheet['rows'])->firstWhere('driver.id', $this->driverA->id);
    $log = collect($sheet['logs'])->firstWhere('date', '2026-10-05');

    expect($row['cells'])->not->toHaveKey('2026-10-05')
        ->and($row['short'])->toBe(['2026-10-05' => true])
        ->and($row['total'])->toBe(0.5)
        ->and($sheet['totals']['2026-10-05'])->toBe(['full' => 0, 'morning_half' => 0, 'night_half' => 0, 'day' => 0, 'night' => 0])
        ->and($log['type'])->toBeNull()
        ->and($log['mismatch'])->toBeTrue();
});

test('flags timesheet cells whose work differs from the shift picked in the app', function () {
    timesheetShift($this->driverA, '2026-10-05 08:00', '2026-10-05 17:00', ShiftType::Full);
    timesheetShift($this->driverA, '2026-10-06 08:00', '2026-10-06 20:00', ShiftType::MorningHalf);

    $row = collect(DriverTimesheetService::forMonth(Carbon::parse('2026-10-01'))['rows'])->firstWhere('driver.id', $this->driverA->id);

    expect($row['cells']['2026-10-05'])->toBe(ShiftType::MorningHalf)
        ->and($row['mismatch'])->toBe(['2026-10-05' => true]);
});

test('marks short and mismatched cells in the excel export', function () {
    timesheetShift($this->driverB, '2026-10-05 09:00', '2026-10-05 11:00');
    timesheetShift($this->driverB, '2026-10-06 08:00', '2026-10-06 17:00', ShiftType::Full);

    $sheet = app(DriverTimesheetExcelExporter::class)
        ->build(DriverTimesheetService::forMonth(Carbon::parse('2026-10-01')), 'Bảng công')
        ->getSheet(0);

    // Dòng 3 là tài xế B (mã 00916); ngày 05 là cột G, ngày 06 là cột H.
    expect($sheet->getCell('G3')->getValue())->toBe('!')
        ->and($sheet->getStyle('G3')->getFill()->getStartColor()->getRGB())->toBe('FFE4E6')
        ->and($sheet->getCell('H3')->getValue())->toBe('X/2')
        ->and($sheet->getStyle('H3')->getFont()->getColor()->getRGB())->toBe('BE123C');
});
