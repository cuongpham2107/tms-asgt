<?php

use App\Enums\CargoType;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TripStatus;
use App\Filament\Pages\TripStatisticsReport;
use App\Filament\Widgets\TripStatisticsTable;
use App\Models\Area;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use App\Models\Trip;
use App\Models\TripCheckpoint;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Import\CompletedTripImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

uses(RefreshDatabase::class);

const COMPLETED_TRIP_HEADERS = [
    'Loại hình phục vụ', 'Mã đơn hàng', 'Ngày', 'BSX', 'Hành trình', 'Thời gian đóng hàng', 'Thời gian xe chạy',
    'Thời gian di chuyển trung bình', 'Thời gian vào kho', 'Thời gian hạ hàng', 'Khách hàng', 'Kho đóng trả hàng',
    'Quản lý xe (xe công ty or xe thuê)', 'Loại xe', 'Loại hàng', 'Trọng tải tính cước', 'Khu vực',
];

/**
 * Hai dòng của file mẫu "Đẩy bổ sung các chuyến thiếu lên hệ thống.xlsx".
 *
 * @return array<string, mixed>
 */
function hhhkTripRow(array $overrides = []): array
{
    return [...array_combine(COMPLETED_TRIP_HEADERS, [
        'HHHK', null, '22/12/2026', '29E36355', 'NCTS -> SDV', '22/12/2026 14:30', '22/12/2026 15:20',
        '22/12/2026 16:00', '22/12/2026 16:00', '22/12/2026 16:50', 'ALSB', 'NCTS', 'CLC', 'Xe thường', 'GCR', null, 'BN',
    ]), ...$overrides];
}

function externalTripRow(array $overrides = []): array
{
    return [...array_combine(COMPLETED_TRIP_HEADERS, [
        'Hàng ngoài', null, '01/12/2026', '98H00786', 'ASGL -> ICD', '01/12/2026 14:00', '01/12/2026 14:15',
        '01/12/2026 15:15', '01/12/2026 15:20', '01/12/2026 16:30', 'ASGL', null, 'Tam Bảo', 'Xe thường', 'GCR', 10, 'Điểm khác',
    ]), ...$overrides];
}

/**
 * @param  list<array<string, mixed>>  $rows
 */
function completedTripsFile(array $rows, int $headerRow = 1): string
{
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->fromArray(array_keys($rows[0]), null, "A{$headerRow}");
    foreach ($rows as $index => $row) {
        $sheet->fromArray(array_values($row), null, 'A'.($headerRow + 1 + $index), true);
    }

    $path = tempnam(sys_get_temp_dir(), 'trips').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return $path;
}

beforeEach(function () {
    $this->travelTo('2026-12-23 09:00:00');
    $this->user = User::factory()->create();
    $this->actingAs($this->user);

    $bn = Area::create(['code' => 'BN', 'name' => 'Bắc Ninh', 'is_active' => true, 'sort_order' => 1]);
    $nba = Area::create(['code' => 'NBA', 'name' => 'Nội Bài', 'is_active' => true, 'sort_order' => 2]);
    Area::create(['code' => 'PROVINCE', 'name' => 'Điểm khác', 'is_active' => true, 'sort_order' => 3]);

    foreach (['NCTS' => $nba, 'SDV' => $bn, 'ASGL' => $nba, 'ICD' => $bn] as $code => $area) {
        Location::create(['code' => $code, 'name' => $code, 'area_id' => $area->id, 'is_active' => true]);
    }
    foreach (['ALSB', 'ASGL'] as $code) {
        Customer::create(['code' => $code, 'name' => $code, 'is_active' => true]);
    }
    Vehicle::create(['plate_number' => '29E36355', 'owner' => 'CLC', 'type' => 'rent', 'vehicle_type' => 'normal']);
    Vehicle::create(['plate_number' => '98H00786', 'owner' => 'Tam Bảo', 'type' => 'rent', 'vehicle_type' => 'normal']);
    Vehicle::create(['plate_number' => '20C00001', 'owner' => 'ASGL', 'type' => 'company', 'vehicle_type' => 'normal']);

    $this->import = fn (array $rows, int $headerRow = 1): array => app(CompletedTripImporter::class)
        ->import(completedTripsFile($rows, $headerRow), $this->user->id);
});

test('creates a completed order and trip per row that shows in the statement with the same times', function () {
    Gate::before(fn () => true);

    Livewire::test(TripStatisticsReport::class)
        ->callAction('importTrips', data: [
            'file' => UploadedFile::fake()->createWithContent('chuyen-thieu.xlsx', file_get_contents(completedTripsFile([hhhkTripRow(), externalTripRow(['Loại hàng' => 'DGR'])]))),
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Đã tạo 2 chuyến');

    [$hhhk, $external] = Order::with('trip', 'charge')->orderBy('id')->get()->all();
    expect($hhhk->type)->toBe(OrderType::Hhhk)
        ->and($hhhk->status)->toBe(OrderStatus::Completed)
        ->and($hhhk->order_code)->toBe('ASG-1')
        ->and($hhhk->trip->status)->toBe(TripStatus::Completed)
        ->and($hhhk->charge)->toBeNull()
        ->and($external->trip_id)->not->toBe($hhhk->trip_id)
        ->and((float) $external->chargeable_weight)->toBe(10.0)
        ->and($external->charge->cargo_type)->toBe(CargoType::Dangerous);

    $rowsOf = fn (string $tab): array => Livewire::test(TripStatisticsTable::class, [
        'isReady' => true, 'startDate' => '2026-12-01', 'endDate' => '2026-12-23', 'activeTab' => $tab,
    ])->instance()->getRendererConfiguration()['rows'];

    expect($rowsOf('HHHK'))->toHaveCount(1)
        ->and($rowsOf('HHHK')[0])->toMatchArray([
            'plate' => '29E36355', 'date' => '22/12/2026', 'journey' => 'NCTS -> SDV', 'area' => 'BN', 'customer' => 'ALSB',
            'warehouse' => 'NCTS', 'vehicleOwner' => 'CLC',
            'timeA' => '14:30 22/12', 'timeB' => '15:20 22/12', 'timeC' => '16:00 22/12', 'timeD' => '16:50 22/12',
        ])
        ->and($rowsOf('external')[0])->toMatchArray(['journey' => 'ASGL -> ICD', 'area' => 'Điểm khác', 'chargeableWeight' => 10.0])
        ->and($rowsOf('external')[0]['charge']['cargoType'])->toBe('DGR');
});

test('shows every row with its status before anything is saved', function () {
    Gate::before(fn () => true);
    ($this->import)([hhhkTripRow()]);
    $file = UploadedFile::fake()->createWithContent('chuyen-thieu.xlsx', file_get_contents(completedTripsFile([
        hhhkTripRow(), externalTripRow(), externalTripRow(['BSX' => '<b>99X</b>']),
    ])));

    $page = Livewire::test(TripStatisticsReport::class)
        ->mountAction('importTrips')
        ->fillForm(['file' => $file])
        ->goToNextWizardStep()
        ->assertHasNoFormErrors()
        ->assertMountedActionModalSee(['trùng đơn ASG-1', 'ASGL -> ICD', '14:00 01/12/2026', 'không tìm thấy xe "<b>99X</b>"'])
        ->assertSet('importableTripCount', 0);

    expect(Order::count())->toBe(1)
        ->and($page->instance()->mountedActions)->not->toBe([]);
});

test('previews the number of trips the import then creates', function () {
    Gate::before(fn () => true);
    $file = UploadedFile::fake()->createWithContent('chuyen-thieu.xlsx', file_get_contents(completedTripsFile([hhhkTripRow(), externalTripRow()])));

    Livewire::test(TripStatisticsReport::class)
        ->mountAction('importTrips')
        ->fillForm(['file' => $file])
        ->goToNextWizardStep()
        ->assertSet('importableTripCount', 2)
        ->callMountedAction()
        ->assertNotified('Đã tạo 2 chuyến');

    expect(Order::count())->toBe(2);
});

test('skips rows already imported and repeated rows so a file can be imported again', function () {
    ($this->import)([hhhkTripRow()]);

    $result = ($this->import)([hhhkTripRow(), hhhkTripRow(['Mã đơn hàng' => 'ASG-1']), externalTripRow(), externalTripRow()]);

    expect($result['created'])->toBe(['ASG-2'])
        ->and($result['skipped'])->toHaveCount(3)
        ->and(Trip::count())->toBe(2);
});

test('writes nothing when any row has an error', function (array $overrides, string $message) {
    $result = ($this->import)([hhhkTripRow(), externalTripRow($overrides)]);

    expect($result['errors'])->toHaveCount(1)
        ->and($result['errors'][0])->toStartWith('Dòng 3: ')->toContain($message)
        ->and([Order::count(), Trip::count(), TripCheckpoint::count()])->toBe([0, 0, 0]);
})->with([
    'unknown vehicle' => [['BSX' => '99X99999'], 'không tìm thấy xe "99X99999"'],
    'unknown customer' => [['Khách hàng' => 'NOPE'], 'không tìm thấy khách hàng "NOPE"'],
    'unknown location' => [['Hành trình' => 'ASGL -> NOPE'], 'không tìm thấy địa điểm "NOPE"'],
    'several drops' => [['Hành trình' => 'ASGL -> ICD -> SDV'], '1 điểm trả'],
    'missing area' => [['Khu vực' => null], 'thiếu khu vực'],
    'unknown service' => [['Loại hình phục vụ' => 'Xe không hàng'], 'Loại hình phục vụ'],
    'unknown cargo type' => [['Loại hàng' => 'XYZ'], 'Loại hàng phải là'],
    'missing tonnage' => [['Trọng tải tính cước' => null], 'hàng ngoài phải có Trọng tải tính cước'],
    'tonnage outside the price list' => [['Trọng tải tính cước' => 9], 'Trọng tải tính cước phải là một trong'],
    'impossible date' => [['Thời gian xe chạy' => '32/12/2026 14:15'], 'Thời gian xe chạy trống hoặc sai định dạng'],
    'two-digit year' => [['Thời gian đóng hàng' => '01/12/26 14:00'], 'Thời gian đóng hàng trống hoặc sai định dạng'],
    'times out of order' => [['Thời gian vào kho' => '01/12/2026 14:10'], 'Thời gian vào kho sớm hơn Thời gian xe chạy'],
    'unfinished trip' => [['Thời gian hạ hàng' => '24/12/2026 08:00'], 'ở tương lai'],
    'date differs from loading time' => [['Ngày' => '12/01/2026'], 'cột Ngày phải trùng'],
    'unknown order code' => [['Mã đơn hàng' => 'ASG-999'], 'không tìm thấy đơn ASG-999'],
]);

test('reads native Excel dates and a header below the title rows like the exported statement', function () {
    $serial = fn (string $time): float => ExcelDate::PHPToExcel(new DateTime($time, new DateTimeZone('UTC')));

    $result = ($this->import)([hhhkTripRow([
        'Ngày' => floor($serial('2026-12-22 00:00')),
        'Thời gian đóng hàng' => $serial('2026-12-22 14:30'),
    ])], headerRow: 4);

    expect($result['errors'])->toBe([])
        ->and(Order::sole()->planned_loading_at->format('Y-m-d H:i:s'))->toBe('2026-12-22 14:30:00');
});

test('skips a trip the driver already recorded at a slightly different time', function () {
    ($this->import)([hhhkTripRow()]);

    $result = ($this->import)([hhhkTripRow(['Thời gian đóng hàng' => '22/12/2026 14:37'])]);

    expect($result['created'])->toBe([])
        ->and($result['skipped'][0])->toContain('trùng đơn ASG-1');
});

test('skips a trip whose order was dispatched but never progressed', function () {
    ($this->import)([hhhkTripRow()]);
    TripCheckpoint::query()->delete();
    Order::sole()->deliveryPoints()->delete();
    Order::sole()->update(['status' => OrderStatus::Sent]);

    $result = ($this->import)([hhhkTripRow(['Thời gian đóng hàng' => '22/12/2026 08:00'])]);

    expect($result['created'])->toBe([])
        ->and($result['skipped'][0])->toContain('đơn ASG-1')->toContain('chưa có mốc đóng hàng');
});

test('creates a second trip on the same route later that day with a warning', function () {
    ($this->import)([hhhkTripRow()]);

    $result = ($this->import)([hhhkTripRow([
        'Thời gian đóng hàng' => '22/12/2026 18:00', 'Thời gian xe chạy' => '22/12/2026 18:30',
        'Thời gian vào kho' => '22/12/2026 19:30', 'Thời gian hạ hàng' => '22/12/2026 20:00',
    ])]);

    expect($result['created'])->toBe(['ASG-2'])
        ->and($result['warnings'][0])->toContain('ASG-1');
});

test('refuses to run while another import is in progress', function () {
    Cache::lock('import-completed-trips', 60)->get();

    $result = ($this->import)([hhhkTripRow()]);

    expect($result['errors'][0])->toContain('Đang có người khác import')
        ->and(Order::count())->toBe(0);
});

test('reports an unreadable file', function () {
    $path = tempnam(sys_get_temp_dir(), 'trips').'.xlsx';
    file_put_contents($path, "PK\x03\x04 broken");

    expect(app(CompletedTripImporter::class)->import($path, $this->user->id)['errors'][0])->toContain('Không đọc được file Excel');
});

test('reports missing columns', function () {
    $row = hhhkTripRow();
    unset($row['Khu vực']);

    expect(($this->import)([$row])['errors'])->toBe(['File thiếu cột: Khu vực.']);
});

test('warns when a company vehicle has no driver or the owner differs from the system', function () {
    $result = ($this->import)([hhhkTripRow(['BSX' => '20C-000.01'])]);

    expect($result['created'])->toHaveCount(1)
        ->and($result['warnings'])->toHaveCount(1)
        ->and($result['warnings'][0])->toContain('file ghi quản lý xe "CLC"')->toContain('chưa có lái xe');
});

test('hides the import from users who cannot create orders', function () {
    Gate::before(fn (User $user, string $ability): bool => ! in_array($ability, ['create', 'Create:Order'], true));

    Livewire::test(TripStatisticsReport::class)->assertActionHidden('importTrips');
});
