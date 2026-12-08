<?php

use App\Filament\Resources\RouteTravelTimes\Pages\ListRouteTravelTimes;
use App\Models\Area;
use App\Models\Location;
use App\Models\RouteTravelTime;
use App\Models\User;
use App\Services\Import\RouteTravelTimeImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

uses(RefreshDatabase::class);

/**
 * Tạo file giống file điều vận gửi: sheet "Thời gian di chuyển TB", cột C hành trình, cột D số phút.
 *
 * @param  list<list<mixed>>  $rows
 */
function routeTravelTimeFile(array $rows): string
{
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->setTitle('Bảng tổng hợp chuyến phục vụ')->setCellValue('E5', 'ALSC -> ASGL');
    $sheet = $spreadsheet->createSheet()->setTitle(RouteTravelTimeImporter::SHEET_NAME);
    $sheet->setCellValue('C1', 'F');
    $sheet->fromArray($rows, null, 'C2', true);

    $path = tempnam(sys_get_temp_dir(), 'routes').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return $path;
}

function routeLocation(string $code, ?int $areaId = null): Location
{
    return Location::create(['code' => $code, 'name' => $code, 'loc_type' => 'warehouse', 'is_active' => true, 'area_id' => $areaId]);
}

function routeMinutes(Location $from, Location $to): ?int
{
    return RouteTravelTime::query()
        ->where('from_location_id', $from->id)
        ->where('to_location_id', $to->id)
        ->value('standard_minutes');
}

beforeEach(function (): void {
    Gate::before(fn () => true);
    $this->actingAs(User::factory()->create());

    $this->alsc = routeLocation('ALSC');
    $this->asgl = routeLocation('ASGL');
    $this->sevt = routeLocation('SEVT 3-4');
});

it('imports routes from the dispatch sheet, updates existing ones and reports unknown codes', function (): void {
    RouteTravelTime::create(['from_location_id' => $this->alsc->id, 'to_location_id' => $this->asgl->id, 'standard_minutes' => 30, 'is_active' => false]);

    $path = routeTravelTimeFile([
        ['alsc -> asgl', 60, '01:00'],
        ['SEVT  3-4 -> ASGL', 5, '00:05'],
        ['ASGL -> KHÔNG CÓ', 20, '00:20'],
        ['ASGL -> ALSC', 'abc', null],
    ]);

    $result = app(RouteTravelTimeImporter::class)->import($path);

    expect($result['created'])->toBe(1)
        ->and($result['updated'])->toBe(1)
        ->and($result['errors'])->toHaveCount(2)
        ->and($result['errors'][0])->toContain('KHÔNG CÓ')
        ->and(routeMinutes($this->alsc, $this->asgl))->toBe(60)
        ->and(RouteTravelTime::query()->where('from_location_id', $this->alsc->id)->value('is_active'))->toBeTrue()
        ->and(routeMinutes($this->sevt, $this->asgl))->toBe(5)
        ->and(routeMinutes($this->asgl, $this->alsc))->toBeNull()
        // Sheet tổng hợp có ô "ALSC -> ASGL" nhưng không được đọc vì đã có sheet định mức
        ->and(RouteTravelTime::count())->toBe(2);
});

it('creates a benchmark for every location sharing a code across areas', function (): void {
    $areaA = Area::create(['code' => 'A', 'name' => 'Khu A']);
    $areaB = Area::create(['code' => 'B', 'name' => 'Khu B']);
    $dbgA = routeLocation('DBG', $areaA->id);
    $dbgB = routeLocation('DBG', $areaB->id);

    $result = app(RouteTravelTimeImporter::class)->import(routeTravelTimeFile([['DBG -> ALSC', 90, null]]));

    expect($result['created'])->toBe(2)
        ->and(routeMinutes($dbgA, $this->alsc))->toBe(90)
        ->and(routeMinutes($dbgB, $this->alsc))->toBe(90);
});

it('imports through the list page action', function (): void {
    $file = UploadedFile::fake()->createWithContent('dinh-muc.xlsx', file_get_contents(routeTravelTimeFile([['ALSC -> ASGL', 60, null]])));

    Livewire::test(ListRouteTravelTimes::class)
        ->callAction('importRouteTravelTimes', data: ['file' => $file])
        ->assertHasNoActionErrors()
        ->assertNotified('Đã tạo 1 và cập nhật 0 định mức tuyến');

    expect(routeMinutes($this->alsc, $this->asgl))->toBe(60);
});
