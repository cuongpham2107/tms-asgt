<?php

use App\Enums\VehicleOwnerType;
use App\Filament\Pages\VehicleKmCycleReport;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleKmCycle;
use App\Services\Import\CycleStartKmImporter;
use Carbon\Carbon;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Permission;

uses(RefreshDatabase::class);

/**
 * @param  list<list<mixed>>  $rows
 * @param  list<string>  $headers
 */
function startKmFile(array $rows, array $headers = ['Biển số xe', 'Km đầu kỳ']): string
{
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->fromArray([['Km đầu kỳ đã chốt với kế toán'], $headers, ...$rows], null, 'A1', true);
    // PhpSpreadsheet tự đổi chữ "13.300" thành số 13,3: ghi rõ kiểu chữ như ô Text trong Excel.
    foreach ($rows as $index => $row) {
        if (is_string($row[1] ?? null)) {
            $spreadsheet->getActiveSheet()->setCellValueExplicit('B'.($index + 3), $row[1], DataType::TYPE_STRING);
        }
    }
    $path = tempnam(sys_get_temp_dir(), 'start-km').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return $path;
}

function kmCycle(Vehicle $vehicle, string $start): VehicleKmCycle
{
    return VehicleKmCycle::query()->where('vehicle_id', $vehicle->id)->where('cycle_start', $start)->sole();
}

beforeEach(function (): void {
    // Kỳ 23/10 → 23/11: chạy 3.500 km, vượt 500 km. Chốt xong, xe chạy thêm 100 km trong kỳ mới.
    $this->travelTo(Carbon::parse('2026-11-23 12:00:00'));
    $this->vehicle = Vehicle::factory()->create(['plate_number' => '29E12067', 'owner' => 'CLC', 'type' => VehicleOwnerType::Company, 'current_mileage' => 13500, 'monthly_start_km' => 10000]);
    $this->other = Vehicle::factory()->create(['plate_number' => '29E09564', 'owner' => 'CLS', 'type' => VehicleOwnerType::Company, 'current_mileage' => 21000, 'monthly_start_km' => 20000]);
    $this->artisan('vehicles:snapshot-monthly-km')->assertSuccessful();
    $this->vehicle->refresh()->update(['current_mileage' => 13600]);
    $this->travelTo(Carbon::parse('2026-11-23 12:10:00'));
    $this->artisan('vehicles:record-km-cycle')->assertSuccessful();

    $this->importer = app(CycleStartKmImporter::class);
    $this->import = fn (array $rows): array => $this->importer->import(startKmFile($rows), '2026-11-23 12:00:00');
});

it('updates the start km and recalculates both the running and the previous cycle', function (): void {
    $result = ($this->import)([['29E-120.67', 13300]]);

    expect($result)->toBe(['updated' => 1, 'errors' => []])
        ->and($this->vehicle->fresh()->monthly_start_km)->toEqual(13300.0)
        ->and(kmCycle($this->vehicle, '2026-10-23 12:00:00'))
        ->end_km->toEqual(13300.0)
        ->km_run->toEqual(3300.0)
        ->over_km->toEqual(300.0)
        ->over_fee->toBe(3_000_000)
        ->and(kmCycle($this->vehicle, '2026-11-23 12:00:00'))
        ->start_km->toEqual(13300.0)
        ->end_km->toEqual(13600.0)
        ->km_run->toEqual(300.0)
        ->start_km_confirmed_at->not->toBeNull()
        ->and($this->other->fresh()->monthly_start_km)->toEqual(21000.0)
        ->and(kmCycle($this->other, '2026-11-23 12:00:00')->start_km_confirmed_at)->toBeNull();

    // Lần lưu tạm hôm sau vẫn giữ số đã chốt
    $this->travelTo(Carbon::parse('2026-11-24 12:10:00'));
    $this->vehicle->refresh()->update(['current_mileage' => 13900]);
    $this->artisan('vehicles:record-km-cycle')->assertSuccessful();
    expect(kmCycle($this->vehicle, '2026-11-23 12:00:00'))->start_km->toEqual(13300.0)->km_run->toEqual(600.0);
});

it('repairs a previous cycle that was left at zero km', function (): void {
    VehicleKmCycle::query()->where('vehicle_id', $this->vehicle->id)->where('cycle_start', '2026-10-23 12:00:00')
        ->update(['end_km' => 10000, 'km_run' => 0, 'over_km' => 0, 'over_fee' => 0, 'cycle_end' => '2026-10-25 12:10:00']);

    expect(($this->import)([['29E12067', 13500]])['updated'])->toBe(1)
        ->and(kmCycle($this->vehicle, '2026-10-23 12:00:00'))
        ->km_run->toEqual(3500.0)
        ->over_fee->toBe(5_000_000)
        ->cycle_end->toDateTimeString()->toBe('2026-11-23 12:00:00');
});

it('writes nothing when any row is invalid', function (array $badRow, string $message): void {
    $result = ($this->import)([['29E12067', 13300], $badRow]);

    expect($result['updated'])->toBe(0)
        ->and($result['errors'])->toHaveCount(1)
        ->and($result['errors'][0])->toStartWith('Dòng 4: ')->toContain($message)
        ->and($this->vehicle->fresh()->monthly_start_km)->toEqual(13500.0);
})->with([
    'unknown plate' => [['99X99999', 100], 'không tìm thấy xe'],
    'missing plate' => [[null, 100], 'thiếu biển số'],
    'duplicate plate' => [['29E 12067', 13400], 'trùng biển số với dòng 3'],
    'above current km' => [['29E09564', 21001], 'lớn hơn km hiện tại'],
    'below previous start' => [['29E09564', 19999], 'nhỏ hơn km đầu kỳ trước'],
    'file of the previous cycle' => [['29E09564', 20000], 'nhầm file của kỳ trước'],
    'not a number' => [['29E09564', 'abc'], 'không phải là số km hợp lệ'],
]);

it('reads km typed as text with thousand separators', function (mixed $typed, float $expected): void {
    ($this->import)([['29E12067', $typed]]);

    expect((float) $this->vehicle->fresh()->monthly_start_km)->toBe($expected);
})->with([
    ['13.300', 13300.0],
    ['13,300', 13300.0],
    ['13.300,5', 13300.5],
    ['13,300.5', 13300.5],
    ['13300', 13300.0],
]);

it('confirms an unchanged km and leaves blank rows alone', function (): void {
    expect(($this->import)([['29E12067', 13500], ['29E09564', null]])['updated'])->toBe(1)
        ->and(kmCycle($this->vehicle, '2026-11-23 12:00:00')->start_km_confirmed_at)->not->toBeNull()
        ->and(kmCycle($this->other, '2026-11-23 12:00:00')->start_km_confirmed_at)->toBeNull();
});

it('keeps the confirmed km when the snapshot runs again that day', function (): void {
    ($this->import)([['29E12067', 13300]]);
    $this->travelTo(Carbon::parse('2026-11-23 15:00:00'));
    $this->artisan('vehicles:snapshot-monthly-km')->assertSuccessful();

    expect($this->vehicle->fresh()->monthly_start_km)->toEqual(13300.0)
        ->and(kmCycle($this->vehicle, '2026-10-23 12:00:00')->end_km)->toEqual(13300.0);
});

it('refuses to save a file previewed in an earlier cycle', function (): void {
    $this->travelTo(Carbon::parse('2026-12-23 12:15:00'));

    expect(($this->import)([['29E12067', 13300]])['errors'][0])->toContain('Đã sang kỳ KM over mới')
        ->and($this->vehicle->fresh()->monthly_start_km)->toEqual(13500.0);
});

it('reports a file without the two required columns', function (): void {
    expect($this->importer->preview(startKmFile([['29E12067', 13300]], ['Biển số xe', 'Số km']))['error'])->toContain('Biển số xe, Km đầu kỳ');
});

describe('page', function (): void {
    beforeEach(function (): void {
        $this->user = User::factory()->create();
        Permission::firstOrCreate(['name' => 'View:VehicleKmCycleReport', 'guard_name' => 'web']);
        $this->user->givePermissionTo('View:VehicleKmCycleReport');
        $this->actingAs($this->user);
    });

    it('previews the change before saving it', function (): void {
        $this->user->givePermissionTo(CycleStartKmImporter::PERMISSION);
        $file = UploadedFile::fake()->createWithContent('km.xlsx', file_get_contents(startKmFile([['29E12067', 13300]])));

        $page = Livewire::test(VehicleKmCycleReport::class)
            ->loadTable()
            ->mountAction(TestAction::make('importStartKm')->table())
            ->fillForm(['file' => $file])
            ->goToNextWizardStep()
            ->assertMountedActionModalSee(['5.000.000 → 3.000.000', 'Lưu 1 xe']);
        expect($this->vehicle->fresh()->monthly_start_km)->toEqual(13500.0);

        $page->callMountedAction()->assertNotified('Đã cập nhật km đầu kỳ cho 1 xe');
        expect($this->vehicle->fresh()->monthly_start_km)->toEqual(13300.0);
    });

    it('hides the import without permission and outside the running cycle', function (): void {
        Livewire::test(VehicleKmCycleReport::class)->assertTableActionHidden('importStartKm');

        $this->user->givePermissionTo(CycleStartKmImporter::PERMISSION);
        Livewire::test(VehicleKmCycleReport::class)
            ->assertTableActionVisible('importStartKm')
            ->callAction('month_2026_11')
            ->assertTableActionHidden('importStartKm');
    });
});
