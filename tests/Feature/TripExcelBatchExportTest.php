<?php

use App\Enums\CheckpointType;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Enums\VehicleType;
use App\Jobs\BuildTripExcelExportChunkJob;
use App\Models\Area;
use App\Models\Customer;
use App\Models\DatabaseNotification;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderDeliveryPoint;
use App\Models\Trip;
use App\Models\TripCheckpoint;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Export\TripExcelBatchExportService;
use App\Services\Export\TripExcelExportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use PhpOffice\PhpSpreadsheet\IOFactory;

uses(RefreshDatabase::class);

beforeEach(function () {
    Gate::before(fn () => true);
    Storage::fake(TripExcelBatchExportService::STORAGE_DISK);

    $this->area = Area::create([
        'code' => 'NBA',
        'name' => 'Nội Bài',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $this->customer = Customer::create([
        'code' => 'ASGL',
        'name' => 'CÔNG TY CỔ PHẦN LOGISTICS ASG',
        'is_active' => true,
    ]);

    $this->pickupLocation = Location::create([
        'code' => 'ASG',
        'name' => 'Kho ASG Nội Bài',
        'address' => 'Sân bay Nội Bài, Hà Nội',
        'lat' => 21.2188,
        'lng' => 105.8044,
        'loc_type' => 'pickup',
        'is_active' => true,
    ]);

    $this->deliveryLocation = Location::create([
        'code' => 'ALSC',
        'name' => 'Nhà ga ALSC',
        'address' => 'Nội Bài, Hà Nội',
        'lat' => 21.2200,
        'lng' => 105.8050,
        'loc_type' => 'delivery',
        'is_active' => true,
    ]);

    $this->vehicle = Vehicle::create([
        'plate_number' => '29H-12345',
        'owner' => 'ASGL',
        'vehicle_type' => VehicleType::Normal,
        'type' => VehicleOwnerType::Company,
        'is_active' => true,
    ]);

    $this->driver = User::factory()->create(['name' => 'Nguyễn Văn Lái']);
    $this->requester = User::factory()->create(['name' => 'Điều Phối Viên']);
    $this->otherUser = User::factory()->create(['name' => 'Người Dùng Khác']);
});

function createBatchExportTrip(
    object $ctx,
    string $code,
    OrderType $orderType,
    int $offsetMinutes = 0,
): Trip {
    $start = Carbon::parse('2026-11-30 08:00:00')->addMinutes($offsetMinutes);
    $trip = Trip::create([
        'trip_code' => 'CD-'.$code,
        'vehicle_id' => $ctx->vehicle->id,
        'driver_id' => $ctx->driver->id,
        'status' => TripStatus::Completed,
        'started_at' => $start,
        'completed_at' => $start->copy()->addMinutes(90),
        'total_km' => 25,
        'total_km_loaded' => 20,
        'total_km_empty' => 5,
    ]);

    $order = Order::create([
        'order_code' => $code,
        'type' => $orderType,
        'status' => OrderStatus::Completed,
        'customer_id' => $ctx->customer->id,
        'area_id' => $ctx->area->id,
        'trip_id' => $trip->id,
        'pickup_location_id' => $ctx->pickupLocation->id,
        'planned_loading_at' => $start,
        'total_packages' => 5,
        'total_weight' => 1200,
        'loaded_km' => 20,
        'created_by' => $ctx->requester->id,
    ]);

    $dp = OrderDeliveryPoint::create([
        'order_id' => $order->id,
        'location_id' => $ctx->deliveryLocation->id,
        'sequence' => 1,
        'arrived_at' => $start->copy()->addMinutes(60),
        'delivered_at' => $start->copy()->addMinutes(90),
    ]);

    TripCheckpoint::create([
        'trip_id' => $trip->id,
        'order_id' => $order->id,
        'checkpoint_type' => CheckpointType::ArrivedPickup,
        'occurred_at' => $start,
    ]);
    TripCheckpoint::create([
        'trip_id' => $trip->id,
        'order_id' => $order->id,
        'checkpoint_type' => CheckpointType::LeftPickup,
        'occurred_at' => $start->copy()->addMinutes(20),
    ]);
    TripCheckpoint::create([
        'trip_id' => $trip->id,
        'order_id' => $order->id,
        'delivery_point_id' => $dp->id,
        'checkpoint_type' => CheckpointType::ArrivedDelivery,
        'occurred_at' => $start->copy()->addMinutes(60),
    ]);
    TripCheckpoint::create([
        'trip_id' => $trip->id,
        'order_id' => $order->id,
        'delivery_point_id' => $dp->id,
        'checkpoint_type' => CheckpointType::Completed,
        'occurred_at' => $start->copy()->addMinutes(90),
    ]);

    return $trip;
}

test('shouldQueue respects hybrid sync threshold', function () {
    $service = app(TripExcelBatchExportService::class);

    expect($service->shouldQueue(0))->toBeFalse()
        ->and($service->shouldQueue(TripExcelBatchExportService::SYNC_THRESHOLD))->toBeFalse()
        ->and($service->shouldQueue(TripExcelBatchExportService::SYNC_THRESHOLD + 1))->toBeTrue();

    config()->set('app.excel_export_sync_threshold', 2);

    expect($service->shouldQueue(2))->toBeFalse()
        ->and($service->shouldQueue(3))->toBeTrue();
});

test('dispatchForTrips splits into chunked batch jobs, builds identical 3-sheet xlsx including empty runs, cleans tmp, and notifies user', function () {
    config()->set('app.excel_export_chunk_size', 2);

    $trip1 = createBatchExportTrip($this, 'ASG-B01', OrderType::Hhhk, 0);
    $trip2 = createBatchExportTrip($this, 'EXT-B02', OrderType::External, 30);
    $trip3 = createBatchExportTrip($this, 'ASG-B03', OrderType::Hhhk, 60);
    $emptyTrip = Trip::create([
        'trip_code' => 'CD-EMPTY-B04',
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => $this->driver->id,
        'status' => TripStatus::Completed,
        'started_at' => Carbon::parse('2026-11-30 11:00:00'),
        'completed_at' => Carbon::parse('2026-11-30 11:45:00'),
        'total_km' => 15,
        'total_km_empty' => 15,
    ]);

    $tripIds = [$trip1->id, $trip2->id, $trip3->id, $emptyTrip->id];

    // Verify chunk count with Bus::fake first
    Bus::fake();
    $fakeService = app(TripExcelBatchExportService::class);
    $fakeService->dispatchForTrips($this->requester, $tripIds, 'test-trips.xlsx', includeStatusColumn: true);

    Bus::assertBatched(function ($batch): bool {
        return $batch->jobs->count() === 2
            && $batch->jobs->every(fn ($job): bool => $job instanceof BuildTripExcelExportChunkJob);
    });

    // Now run end-to-end synchronously (QUEUE_CONNECTION=sync in tests)
    Bus::swap(app('Illuminate\Bus\Dispatcher'));
    Storage::fake(TripExcelBatchExportService::STORAGE_DISK);

    $service = app(TripExcelBatchExportService::class);
    $exportId = $service->dispatchForTrips($this->requester, $tripIds, 'test-trips.xlsx', includeStatusColumn: true);

    $disk = Storage::disk(TripExcelBatchExportService::STORAGE_DISK);
    $xlsxPath = TripExcelBatchExportService::exportFilePath($exportId);
    $metaPath = TripExcelBatchExportService::exportMetaPath($exportId);
    $tmpDir = TripExcelBatchExportService::tmpDirectory($exportId);

    expect($disk->exists($xlsxPath))->toBeTrue()
        ->and($disk->exists($metaPath))->toBeTrue()
        ->and($disk->allFiles($tmpDir))->toBeEmpty();

    // Compare generated workbook sheets against synchronous buildSpreadsheet
    $asyncSpreadsheet = IOFactory::load($disk->path($xlsxPath));
    $syncSpreadsheet = app(TripExcelExportService::class)->buildSpreadsheet(
        Trip::query()->whereIn('id', $tripIds)->orderByRaw('CASE id WHEN '.$trip1->id.' THEN 0 WHEN '.$trip2->id.' THEN 1 WHEN '.$trip3->id.' THEN 2 ELSE 3 END'),
        includeStatusColumn: true,
    );

    expect($asyncSpreadsheet->getSheetCount())->toBe(3)
        ->and($asyncSpreadsheet->getSheet(0)->getTitle())->toBe('Bảng tổng hợp chuyến phục vụ')
        ->and($asyncSpreadsheet->getSheet(1)->getTitle())->toBe('Bảng dữ liệu hàng ngoài')
        ->and($asyncSpreadsheet->getSheet(2)->getTitle())->toBe('Xe không hàng');

    // Sheet 1 rows (rows 5..7) must match cargo codes and durations (no empty run on Sheet 1)
    for ($row = 5; $row <= 7; $row++) {
        expect($asyncSpreadsheet->getSheet(0)->getCell("B{$row}")->getValue())
            ->toBe($syncSpreadsheet->getSheet(0)->getCell("B{$row}")->getValue())
            ->and($asyncSpreadsheet->getSheet(0)->getCell("K{$row}")->getValue())
            ->toBe($syncSpreadsheet->getSheet(0)->getCell("K{$row}")->getValue())
            ->and($asyncSpreadsheet->getSheet(0)->getCell("M{$row}")->getValue())
            ->toBe($syncSpreadsheet->getSheet(0)->getCell("M{$row}")->getValue());
    }
    expect($asyncSpreadsheet->getSheet(0)->getCell('B8')->getValue())->toBeNull();

    // Sheet 2 must contain external order EXT-B02
    expect($asyncSpreadsheet->getSheet(1)->getCell('B3')->getValue())->toBe('EXT-B02');

    // Sheet 3 must contain empty run CD-EMPTY-B04
    expect($asyncSpreadsheet->getSheet(2)->getCell('A5')->getValue())->toBe('Xe không hàng')
        ->and($asyncSpreadsheet->getSheet(2)->getCell('B5')->getValue())->toBe('CD-EMPTY-B04')
        ->and($asyncSpreadsheet->getSheet(2)->getCell('B6')->getValue())->toBeNull();

    // User received a Database Notification with a signed download link
    $notification = DatabaseNotification::query()
        ->where('notifiable_id', $this->requester->id)
        ->latest('created_at')
        ->first();

    expect($notification)->not->toBeNull()
        ->and($notification->data['title'] ?? '')->toContain('Xuất Excel hoàn tất')
        ->and($notification->data['actions'][0]['url'] ?? '')->toContain('/exports/trip-excel/'.$exportId);
});

test('dispatchForRowRefs preserves exact row order and filters external cargo sheet', function () {
    config()->set('app.excel_export_chunk_size', 1);

    $trip1 = createBatchExportTrip($this, 'ASG-R01', OrderType::Hhhk, 0);
    $trip2 = createBatchExportTrip($this, 'EXT-R02', OrderType::External, 30);

    $order1 = $trip1->orders()->firstOrFail();
    $order2 = $trip2->orders()->firstOrFail();

    // Reverse order intentionally: EXT-R02 first, then ASG-R01
    $rowRefs = [
        ['trip_id' => $trip2->id, 'order_id' => $order2->id],
        ['trip_id' => $trip1->id, 'order_id' => $order1->id],
    ];

    $service = app(TripExcelBatchExportService::class);
    $exportId = $service->dispatchForRowRefs(
        user: $this->requester,
        rowRefs: $rowRefs,
        externalOrderIds: [$order2->id],
        filename: 'Bao-cao-thong-ke-Tong-hop.xlsx',
    );

    $disk = Storage::disk(TripExcelBatchExportService::STORAGE_DISK);
    $spreadsheet = IOFactory::load($disk->path(TripExcelBatchExportService::exportFilePath($exportId)));

    expect($spreadsheet->getSheet(0)->getCell('B5')->getValue())->toBe('EXT-R02')
        ->and($spreadsheet->getSheet(0)->getCell('B6')->getValue())->toBe('ASG-R01')
        ->and($spreadsheet->getSheet(1)->getCell('B3')->getValue())->toBe('EXT-R02');
});

test('download route enforces auth, signature, ownership, and 404 for missing exports', function () {
    $trip = createBatchExportTrip($this, 'ASG-D01', OrderType::Hhhk);
    $service = app(TripExcelBatchExportService::class);
    $exportId = $service->dispatchForTrips($this->requester, [$trip->id], 'download-test.xlsx');

    $signedUrl = URL::temporarySignedRoute(
        'exports.trip-excel.download',
        now()->addHours(TripExcelBatchExportService::EXPORT_TTL_HOURS),
        ['exportId' => $exportId],
        absolute: false,
    );

    // Guest is redirected to login
    $this->get($signedUrl)->assertStatus(302);

    // Owner gets 200 xlsx download (relative signed URL)
    $response = $this->actingAs($this->requester)->get($signedUrl);
    $response->assertOk();
    expect($response->headers->get('content-disposition'))->toContain('download-test.xlsx');

    // Different authenticated user gets 403
    $this->actingAs($this->otherUser)->get($signedUrl)->assertForbidden();

    // Tampered signature gets 403
    $this->actingAs($this->requester)->get($signedUrl.'tampered')->assertForbidden();

    // Expired signature gets 403
    $expiredUrl = URL::temporarySignedRoute(
        'exports.trip-excel.download',
        now()->subMinute(),
        ['exportId' => $exportId],
        absolute: false,
    );
    $this->actingAs($this->requester)->get($expiredUrl)->assertForbidden();

    // Non-existent export UUID with valid signature gets 404
    $missingUrl = URL::temporarySignedRoute(
        'exports.trip-excel.download',
        now()->addHour(),
        ['exportId' => '00000000-0000-4000-8000-000000000000'],
        absolute: false,
    );
    $this->actingAs($this->requester)->get($missingUrl)->assertNotFound();
});

test('handleBatchFailure cleans up tmp files and sends error notification to requester', function () {
    $exportId = '11111111-1111-4111-8111-111111111111';
    $disk = Storage::disk(TripExcelBatchExportService::STORAGE_DISK);

    $disk->put(
        TripExcelBatchExportService::manifestPath($exportId),
        json_encode([
            'export_id' => $exportId,
            'user_id' => $this->requester->id,
            'filename' => 'failed-export.xlsx',
        ], JSON_THROW_ON_ERROR),
    );
    $disk->put(TripExcelBatchExportService::chunkPath($exportId, 0), '[]');

    TripExcelBatchExportService::handleBatchFailure($exportId, new RuntimeException('Disk full'));

    expect($disk->allFiles(TripExcelBatchExportService::tmpDirectory($exportId)))->toBeEmpty();

    $notification = DatabaseNotification::query()
        ->where('notifiable_id', $this->requester->id)
        ->latest('created_at')
        ->first();

    expect($notification)->not->toBeNull()
        ->and($notification->data['title'] ?? '')->toContain('Xuất Excel thất bại')
        ->and($notification->data['status'] ?? '')->toBe('danger');
});

test('prune command deletes expired exports and stale tmp directories while keeping recent ones', function () {
    $disk = Storage::disk(TripExcelBatchExportService::STORAGE_DISK);

    $oldId = '22222222-2222-4222-8222-222222222222';
    $freshId = '33333333-3333-4333-8333-333333333333';
    $staleTmpId = '44444444-4444-4444-8444-444444444444';

    $disk->put(
        TripExcelBatchExportService::exportMetaPath($oldId),
        json_encode([
            'user_id' => $this->requester->id,
            'filename' => 'old.xlsx',
            'created_at' => now()->subHours(30)->toIso8601String(),
        ], JSON_THROW_ON_ERROR),
    );
    $disk->put(TripExcelBatchExportService::exportFilePath($oldId), 'old-bytes');

    $disk->put(
        TripExcelBatchExportService::exportMetaPath($freshId),
        json_encode([
            'user_id' => $this->requester->id,
            'filename' => 'fresh.xlsx',
            'created_at' => now()->subHours(2)->toIso8601String(),
        ], JSON_THROW_ON_ERROR),
    );
    $disk->put(TripExcelBatchExportService::exportFilePath($freshId), 'fresh-bytes');

    $disk->put(
        TripExcelBatchExportService::manifestPath($staleTmpId),
        json_encode([
            'export_id' => $staleTmpId,
            'user_id' => $this->requester->id,
            'filename' => 'stale.xlsx',
            'created_at' => now()->subHours(8)->toIso8601String(),
        ], JSON_THROW_ON_ERROR),
    );

    Artisan::call('exports:prune-trip-excel');

    expect($disk->exists(TripExcelBatchExportService::exportFilePath($oldId)))->toBeFalse()
        ->and($disk->exists(TripExcelBatchExportService::exportFilePath($freshId)))->toBeTrue()
        ->and($disk->exists(TripExcelBatchExportService::manifestPath($staleTmpId)))->toBeFalse();
});
