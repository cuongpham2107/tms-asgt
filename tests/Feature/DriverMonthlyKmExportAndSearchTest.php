<?php

use App\Enums\CheckpointType;
use App\Enums\OrderDeliveryPointStatus;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ShiftType;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Filament\Widgets\DriverMonthlyKmTable;
use App\Jobs\ExportDriverMonthlyKmExcelJob;
use App\Models\Area;
use App\Models\Customer;
use App\Models\DatabaseNotification;
use App\Models\DriverShift;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderDeliveryPoint;
use App\Models\Trip;
use App\Models\TripCheckpoint;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Export\DriverMonthlyKmExcelExportService;
use App\Services\Export\TripExcelBatchExportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\IOFactory;

uses(RefreshDatabase::class);

beforeEach(function () {
    Gate::before(fn () => true);

    $this->area = Area::create(['code' => 'NBA', 'name' => 'Nội Bài', 'is_active' => true]);
    $this->customer = Customer::create(['code' => 'ASGL', 'name' => 'ASGL', 'is_active' => true]);
    $this->pickup = Location::create(['code' => 'ALSB', 'name' => 'ALSB', 'loc_type' => 'pickup', 'is_active' => true]);
    $this->delivery = Location::create(['code' => 'NCTS', 'name' => 'NCTS', 'loc_type' => 'delivery', 'is_active' => true]);

    $this->admin = User::factory()->create(['name' => 'Admin']);
    $this->actingAs($this->admin);
});

function createDriverTripForExportTest(
    object $ctx,
    string $driverName,
    string $employeeCode,
    string $plate,
    string $orderCode,
    string $dateStr,
): array {
    $driver = User::factory()->create(['name' => $driverName, 'employee_code' => $employeeCode]);
    $vehicle = Vehicle::create([
        'plate_number' => $plate,
        'owner' => 'ASGT',
        'type' => VehicleOwnerType::Company,
        'vehicle_type' => VehicleType::Normal,
        'status' => VehicleStatus::On,
        'is_active' => true,
        'current_mileage' => 10000,
    ]);
    $shift = DriverShift::create([
        'driver_id' => $driver->id,
        'shift_type' => ShiftType::Full,
        'start_time' => Carbon::parse("{$dateStr} 08:00:00"),
        'end_time' => Carbon::parse("{$dateStr} 18:00:00"),
    ]);

    $trip = Trip::create([
        'trip_code' => 'CD-'.$orderCode,
        'vehicle_id' => $vehicle->id,
        'driver_id' => $driver->id,
        'shift_id' => $shift->id,
        'status' => TripStatus::Completed,
        'started_at' => Carbon::parse("{$dateStr} 09:00:00"),
        'completed_at' => Carbon::parse("{$dateStr} 11:00:00"),
        'start_km' => 1000,
        'end_km' => 1040,
        'total_km' => 40,
        'total_km_loaded' => 35,
        'total_km_empty' => 5,
    ]);

    $order = Order::create([
        'order_code' => $orderCode,
        'type' => OrderType::Hhhk,
        'area_id' => $ctx->area->id,
        'customer_id' => $ctx->customer->id,
        'trip_id' => $trip->id,
        'pickup_location_id' => $ctx->pickup->id,
        'status' => OrderStatus::Completed,
        'sent_at' => Carbon::parse("{$dateStr} 08:45:00"),
        'created_by' => $ctx->admin->id,
    ]);

    $dp = OrderDeliveryPoint::create([
        'order_id' => $order->id,
        'location_id' => $ctx->delivery->id,
        'sequence' => 1,
        'status' => OrderDeliveryPointStatus::Delivered,
    ]);

    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => CheckpointType::Started, 'km_reading' => 1000, 'occurred_at' => Carbon::parse("{$dateStr} 09:00:00")]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => CheckpointType::ArrivedPickup, 'km_reading' => 1005, 'occurred_at' => Carbon::parse("{$dateStr} 09:10:00")]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => CheckpointType::LeftPickup, 'km_reading' => 1005, 'occurred_at' => Carbon::parse("{$dateStr} 09:30:00")]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => CheckpointType::ArrivedDelivery, 'km_reading' => 1040, 'occurred_at' => Carbon::parse("{$dateStr} 10:15:00")]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => CheckpointType::Completed, 'km_reading' => 1040, 'occurred_at' => Carbon::parse("{$dateStr} 10:50:00")]);
    TripCheckpoint::create(['trip_id' => $trip->id, 'order_id' => $order->id, 'delivery_point_id' => $dp->id, 'driver_id' => $driver->id, 'shift_id' => $shift->id, 'checkpoint_type' => CheckpointType::End, 'km_reading' => 1040, 'occurred_at' => Carbon::parse("{$dateStr} 11:00:00")]);

    return [$driver, $trip, $order];
}

test('xuất Excel báo cáo tài xế đầy đủ 3 sheet và lọc chính xác theo biển số xe', function () {
    createDriverTripForExportTest($this, 'Nguyễn Văn Thiệu', 'NV001', '20H01800', 'ASG-228', '2026-11-17');
    createDriverTripForExportTest($this, 'Ngô Quang Thiệu', 'NV002', '29E81529', 'ASG-229', '2026-11-17');

    $widget = Livewire::test(DriverMonthlyKmTable::class)->instance();

    // Lọc theo biển số có dấu gạch ngang/chấm vẫn khớp 20H01800
    $response = $widget->exportExcel('month', '2026-11-01', 'statement', '20h-018.00', null);

    ob_start();
    $response->sendContent();
    $binary = ob_get_clean();

    $tmp = tempnam(sys_get_temp_dir(), 'drv_xlsx_');
    file_put_contents($tmp, $binary);
    $spreadsheet = IOFactory::load($tmp);
    @unlink($tmp);

    expect($spreadsheet->getSheetCount())->toBe(3)
        ->and($spreadsheet->getSheetNames())->toBe(['Tổng hợp km', 'Bảng kê chuyến', 'Đánh giá lái xe'])
        ->and($spreadsheet->getActiveSheetIndex())->toBe(1);

    // Sheet 1: chỉ còn Nguyễn Văn Thiệu (xe 20H01800)
    $summary = $spreadsheet->getSheet(0);
    expect($summary->getCell('B3')->getValue())->toBe('Nguyễn Văn Thiệu')
        ->and((string) $summary->getCell('A4')->getValue())->toContain('TỔNG');

    // Sheet 2: chỉ còn đúng dòng ASG-228 của 20H01800
    $statement = $spreadsheet->getSheet(1);
    expect($statement->getCell('C3')->getValue())->toBe('ASG-228')
        ->and($statement->getCell('E3')->getValue())->toBe('20H01800')
        ->and($statement->getCell('F3')->getValue())->toBe('Nguyễn Văn Thiệu')
        ->and((string) $statement->getCell('A4')->getValue())->toContain('TỔNG · 1 dòng chuyến');
});

test('xuất Excel báo cáo tài xế tự đẩy vào hàng đợi khi vượt ngưỡng và gửi thông báo kèm link tải hợp lệ', function () {
    Storage::fake(TripExcelBatchExportService::STORAGE_DISK);
    Queue::fake();
    config()->set('app.excel_export_sync_threshold', 1);

    createDriverTripForExportTest($this, 'Nguyễn Văn Thiệu', 'NV001', '20H01800', 'ASG-301', '2026-11-17');
    createDriverTripForExportTest($this, 'Ngô Quang Thiệu', 'NV002', '29E81529', 'ASG-302', '2026-11-17');

    $widget = Livewire::test(DriverMonthlyKmTable::class)->instance();
    $response = $widget->exportExcel('month', '2026-11-01', 'statement', '20H01800', null);

    expect($response)->toBeNull();

    $dispatchedJob = null;
    Queue::assertPushed(ExportDriverMonthlyKmExcelJob::class, function (ExportDriverMonthlyKmExcelJob $job) use (&$dispatchedJob): bool {
        $dispatchedJob = $job;

        return $job->userId === $this->admin->id
            && $job->period === 'month'
            && $job->date === '2026-11-01'
            && $job->tab === 'statement'
            && $job->search === '20H01800'
            && $job->driverId === null;
    });

    expect($dispatchedJob)->not->toBeNull();

    $dispatchedJob->handle(app(DriverMonthlyKmExcelExportService::class));

    $disk = Storage::disk(TripExcelBatchExportService::STORAGE_DISK);
    expect($disk->exists(TripExcelBatchExportService::exportFilePath($dispatchedJob->exportId)))->toBeTrue()
        ->and($disk->exists(TripExcelBatchExportService::exportMetaPath($dispatchedJob->exportId)))->toBeTrue();

    $notification = DatabaseNotification::query()
        ->where('notifiable_id', $this->admin->id)
        ->latest('created_at')
        ->first();

    expect($notification)->not->toBeNull()
        ->and($notification->data['title'] ?? null)->toBe('Xuất Excel hoàn tất');

    $downloadUrl = $notification->data['actions'][0]['url'] ?? null;
    expect($downloadUrl)->toBeString()->toContain($dispatchedJob->exportId);

    $this->get($downloadUrl)
        ->assertOk()
        ->assertHeader('content-type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
});

test('loadStatementPage phân trang và lọc biển số, lái xe trực tiếp trên server', function () {
    [$driverA] = createDriverTripForExportTest($this, 'Nguyễn Văn A', 'NV101', '20H01800', 'ASG-401', '2026-11-17');
    createDriverTripForExportTest($this, 'Trần Văn B', 'NV102', '29E81529', 'ASG-402', '2026-11-18');

    $widget = Livewire::test(DriverMonthlyKmTable::class)->instance();

    $pageAll = $widget->loadStatementPage('month', '2026-11-01', 1, 25, '', null);
    expect($pageAll['total'])->toBe(2)
        ->and($pageAll['page'])->toBe(1)
        ->and($pageAll['lastPage'])->toBe(1)
        ->and($pageAll['rows'])->toHaveCount(2);

    $byPlate = $widget->loadStatementPage('month', '2026-11-01', 1, 25, '20h-018.00', null);
    expect($byPlate['total'])->toBe(1)
        ->and($byPlate['rows'])->toHaveCount(1)
        ->and($byPlate['rows'][0]['code'])->toBe('ASG-401');

    $byDriver = $widget->loadStatementPage('month', '2026-11-01', 1, 25, '', $driverA->id);
    expect($byDriver['total'])->toBe(1)
        ->and($byDriver['rows'][0]['code'])->toBe('ASG-401');

    $eval = $widget->loadEvaluation('month', '2026-11-01');
    expect($eval['drivers'])->toBeArray()
        ->and($eval['trips'])->toHaveCount(2);
});
