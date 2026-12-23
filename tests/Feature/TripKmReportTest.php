<?php

use App\Enums\CheckpointType;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ShiftType;
use App\Enums\TripKmReportStatus;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Filament\Resources\Trips\Actions\ResolveKmReportAction;
use App\Filament\Resources\Trips\Pages\ListTrips;
use App\Filament\Resources\Trips\TripResource;
use App\Models\Area;
use App\Models\Customer;
use App\Models\DriverShift;
use App\Models\Order;
use App\Models\Trip;
use App\Models\TripCheckpoint;
use App\Models\TripKmReport;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleKmCycle;
use App\Observers\TripObserver;
use App\Services\Km\TripKmAdjustmentService;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Cancel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->role = Role::create(['name' => 'driver', 'guard_name' => 'web']);
    $this->driver = User::factory()->create();
    $this->driver->assignRole($this->role);

    $this->admin = User::factory()->create();
    $this->admin->givePermissionTo(Permission::findOrCreate(TripObserver::RECEIVE_KM_REPORT, 'web'));

    $this->vehicle = Vehicle::create([
        'plate_number' => '29C-12345',
        'vehicle_type' => VehicleType::Normal,
        'owner' => 'ASGT',
        'is_active' => true,
        'status' => VehicleStatus::On,
        'type' => VehicleOwnerType::Company,
        'current_mileage' => 108000,
    ]);

    $this->shift = DriverShift::create([
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'shift_type' => ShiftType::Full,
        'start_time' => now(),
        'start_km' => 100000,
    ]);

    $this->trip = Trip::create([
        'trip_code' => 'CD-2026-08-17-999',
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => $this->driver->id,
        'shift_id' => $this->shift->id,
        'status' => TripStatus::Started,
        'start_km' => 108000,
        'started_at' => now(),
    ]);

    TripCheckpoint::create([
        'trip_id' => $this->trip->id,
        'driver_id' => $this->driver->id,
        'shift_id' => $this->shift->id,
        'checkpoint_type' => CheckpointType::Started,
        'km_reading' => 108000,
        'occurred_at' => now(),
    ]);
});

test('driver can submit a km discrepancy report without photo', function () {
    Sanctum::actingAs($this->driver);

    $response = $this->postJson("/api/driver/trips/{$this->trip->id}/report-km-issue", [
        'reported_km' => 100085,
        'note' => 'Tài xế trước gõ nhầm 108.000, thực tế taplo là 100.085',
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.reported_km', '100085.0')
        ->assertJsonPath('data.system_km', '108000.0')
        ->assertJsonPath('data.status', 'pending');

    expect(TripKmReport::count())->toBe(1);
    $report = TripKmReport::first();
    expect($report->trip_id)->toBe($this->trip->id)
        ->and((float) $report->reported_km)->toBe(100085.0)
        ->and((float) $report->system_km)->toBe(108000.0)
        ->and($report->status)->toBe(TripKmReportStatus::Pending)
        ->and($report->photo_path)->toBeNull();
});

test('driver can submit a km discrepancy report with photo', function () {
    Storage::fake('public');
    Sanctum::actingAs($this->driver);

    $file = UploadedFile::fake()->image('taplo.jpg');

    $response = $this->postJson("/api/driver/trips/{$this->trip->id}/report-km-issue", [
        'reported_km' => 100085,
        'note' => 'Đính kèm ảnh chụp taplo',
        'photo' => $file,
    ]);

    $response->assertStatus(201);

    $report = TripKmReport::first();
    expect($report)->not->toBeNull()
        ->and($report->photo_path)->not->toBeNull();

    Storage::disk('public')->assertExists($report->photo_path);
});

test('validates negative reported km', function () {
    Sanctum::actingAs($this->driver);

    $response = $this->postJson("/api/driver/trips/{$this->trip->id}/report-km-issue", [
        'reported_km' => -10,
    ]);

    $response->assertStatus(422);
});

test('unassigned driver cannot submit km report', function () {
    $otherDriver = User::factory()->create();
    $otherDriver->assignRole($this->role);

    Sanctum::actingAs($otherDriver);

    $response = $this->postJson("/api/driver/trips/{$this->trip->id}/report-km-issue", [
        'reported_km' => 100085,
    ]);

    $response->assertStatus(403);
});

test('admin can resolve report via TripKmAdjustmentService and recalculate cascade', function () {
    $report = TripKmReport::create([
        'trip_id' => $this->trip->id,
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'reported_km' => 100085,
        'system_km' => 108000,
        'note' => 'Lệch 7915km',
        'status' => 'pending',
    ]);

    app(TripKmAdjustmentService::class)->resolveReport(
        $report,
        100085.0,
        null,
        'Đã đối soát ảnh taplo và chấp nhận sửa về 100.085',
        $this->admin->id
    );

    $report->refresh();
    $this->trip->refresh();
    $this->vehicle->refresh();

    expect($report->status)->toBe(TripKmReportStatus::Resolved)
        ->and($report->resolved_by)->toBe($this->admin->id)
        ->and($report->resolved_at)->not->toBeNull()
        ->and($report->admin_note)->toBe('Đã đối soát ảnh taplo và chấp nhận sửa về 100.085');

    // Checkpoint & trip start_km adjusted
    expect((float) $this->trip->start_km)->toBe(100085.0);
    $firstCp = $this->trip->checkpoints()->first();
    expect((float) $firstCp->km_reading)->toBe(100085.0);

    // Vehicle current_mileage safely updated
    expect((float) $this->vehicle->current_mileage)->toBe(100085.0);
});

test('admin can reject report via TripKmAdjustmentService', function () {
    $report = TripKmReport::create([
        'trip_id' => $this->trip->id,
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'reported_km' => 100085,
        'system_km' => 108000,
        'note' => 'Lệch km',
        'status' => 'pending',
    ]);

    app(TripKmAdjustmentService::class)->rejectReport(
        $report,
        'Ảnh taplo mờ không rõ số, từ chối',
        $this->admin->id
    );

    $report->refresh();
    expect($report->status)->toBe(TripKmReportStatus::Rejected)
        ->and($report->resolved_by)->toBe($this->admin->id)
        ->and($report->admin_note)->toBe('Ảnh taplo mờ không rõ số, từ chối');
});

test('admin can resolve report with specific targetCheckpointId', function () {
    $cp2 = TripCheckpoint::create([
        'trip_id' => $this->trip->id,
        'driver_id' => $this->driver->id,
        'shift_id' => $this->shift->id,
        'checkpoint_type' => CheckpointType::Completed,
        'km_reading' => 108050,
        'occurred_at' => now()->addHour(),
    ]);

    $report = TripKmReport::create([
        'trip_id' => $this->trip->id,
        'checkpoint_id' => $cp2->id,
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'reported_km' => 100150,
        'system_km' => 108050,
        'note' => 'Nhầm ở bước kết thúc',
        'status' => 'pending',
    ]);

    app(TripKmAdjustmentService::class)->resolveReport(
        $report,
        100150.0,
        $cp2->id,
        'Sửa mốc kết thúc',
        $this->admin->id
    );

    $cp2->refresh();
    expect((float) $cp2->km_reading)->toBe(100150.0);
    $firstCp = $this->trip->checkpoints()->first();
    // First checkpoint was NOT touched
    expect((float) $firstCp->km_reading)->toBe(108000.0);
});

test('driver submitting with checkpoint_id records correct checkpoint and system_km', function () {
    Sanctum::actingAs($this->driver);

    $cp = TripCheckpoint::create([
        'trip_id' => $this->trip->id,
        'driver_id' => $this->driver->id,
        'shift_id' => $this->shift->id,
        'checkpoint_type' => CheckpointType::ArrivedPickup,
        'km_reading' => 108020,
        'occurred_at' => now(),
    ]);

    $response = $this->postJson("/api/driver/trips/{$this->trip->id}/report-km-issue", [
        'checkpoint_id' => $cp->id,
        'reported_km' => 100095,
        'note' => 'Gõ nhầm số km',
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.reported_km', '100095.0')
        ->assertJsonPath('data.system_km', '108020.0');

    $report = TripKmReport::latest('id')->first();
    expect($report->checkpoint_id)->toBe($cp->id)
        ->and((float) $report->system_km)->toBe(108020.0);
});

test('driver cannot submit another km report while one is pending', function () {
    $url = "/api/driver/trips/{$this->trip->id}/report-km-issue";
    Sanctum::actingAs($this->driver);

    $this->postJson($url, ['reported_km' => 10500, 'note' => 'lần 1'])->assertCreated();
    $notificationCount = DB::table('notifications')->count();

    $this->postJson($url, ['reported_km' => 10550, 'note' => 'lần 2'])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Bạn đã gửi báo sai km cho chuyến này, vui lòng chờ điều hành xử lý trước khi gửi lại.');

    $report = TripKmReport::where('trip_id', $this->trip->id)->sole();
    expect((float) $report->reported_km)->toBe(10500.0)
        ->and($report->note)->toBe('lần 1')
        ->and(DB::table('notifications')->count())->toBe($notificationCount);
});

test('driver can report again after the previous report was resolved', function () {
    $url = "/api/driver/trips/{$this->trip->id}/report-km-issue";
    Sanctum::actingAs($this->driver);

    $this->postJson($url, ['reported_km' => 10500, 'note' => 'lần 1'])->assertCreated();
    TripKmReport::query()->update(['status' => 'rejected']);

    $this->postJson($url, ['reported_km' => 10550, 'note' => 'lần 2'])->assertCreated();

    expect(TripKmReport::where('trip_id', $this->trip->id)->count())->toBe(2);
});

test('getKmBoundaries calculates correct min and max km between adjacent checkpoints', function () {
    // Current trip has first checkpoint at 108000
    $cp1 = $this->trip->checkpoints()->first(); // 108000

    $cp2 = TripCheckpoint::create([
        'trip_id' => $this->trip->id,
        'driver_id' => $this->driver->id,
        'shift_id' => $this->shift->id,
        'checkpoint_type' => CheckpointType::ArrivedPickup,
        'km_reading' => 108050,
        'occurred_at' => now()->addMinutes(30),
    ]);

    $cp3 = TripCheckpoint::create([
        'trip_id' => $this->trip->id,
        'driver_id' => $this->driver->id,
        'shift_id' => $this->shift->id,
        'checkpoint_type' => CheckpointType::Completed,
        'km_reading' => 108100,
        'occurred_at' => now()->addMinutes(60),
    ]);

    $service = app(TripKmAdjustmentService::class);

    // Boundary for intermediate checkpoint cp2 (108050)
    $b2 = $service->getKmBoundaries($this->trip, $cp2->id);
    expect($b2['min_km'])->toBe(108000.0)
        ->and($b2['max_km'])->toBe(108100.0)
        ->and($b2['min_label'])->toContain('108000')
        ->and($b2['max_label'])->toContain('108100');

    // Boundary for first checkpoint cp1 (108000)
    $b1 = $service->getKmBoundaries($this->trip, $cp1->id);
    expect($b1['min_km'])->toBeNull()
        ->and($b1['max_km'])->toBe(108050.0);

    // Boundary for last checkpoint cp3 (108100)
    $b3 = $service->getKmBoundaries($this->trip, $cp3->id);
    expect($b3['min_km'])->toBe(108050.0)
        ->and($b3['max_km'])->toBeNull();
});

test('driver reporting km issue pauses trip, blocks further checkpoints and completion', function () {
    Sanctum::actingAs($this->driver);

    // 1. Driver reports km discrepancy
    $response = $this->postJson("/api/driver/trips/{$this->trip->id}/report-km-issue", [
        'reported_km' => 100085,
        'note' => 'Nhầm số km, chờ điều chỉnh',
    ]);
    $response->assertStatus(201);

    $this->trip->refresh();
    expect($this->trip->is_paused)->toBeTrue()
        ->and($this->trip->isPaused())->toBeTrue()
        ->and($this->trip->paused_reason)->toContain('Nhầm số km')
        ->and($this->trip->getStatusLabel())->toBe('Tạm dừng (Sửa Km)')
        ->and($this->trip->getStatusColor())->toBe('warning');

    // 2. Driver attempts to record a checkpoint while paused -> BLOCKED (422)
    $checkpointResponse = $this->postJson("/api/driver/trips/{$this->trip->id}/checkpoints", [
        'checkpoint_type' => CheckpointType::ArrivedPickup->value,
        'km_reading' => 108020,
    ]);
    $checkpointResponse->assertStatus(422)
        ->assertJsonPath('is_paused', true)
        ->assertJsonFragment([
            'message' => 'Chuyến xe đang tạm dừng do có báo sai số Km đang chờ Điều hành xử lý. Vui lòng liên hệ Điều hành trước khi cập nhật mốc tiếp theo.',
        ]);

    // 3. Driver attempts to complete the trip while paused -> BLOCKED (422)
    $completeResponse = $this->postJson("/api/driver/trips/{$this->trip->id}/complete", [
        'end_km' => 108050,
    ]);
    $completeResponse->assertStatus(422)
        ->assertJsonPath('is_paused', true)
        ->assertJsonFragment([
            'message' => 'Chuyến xe đang tạm dừng do có báo sai số Km đang chờ Điều hành xử lý. Vui lòng liên hệ Điều hành trước khi kết thúc chuyến.',
        ]);

    // 4. Admin resolves the report -> trip is UNPAUSED
    $report = TripKmReport::where('trip_id', $this->trip->id)->first();
    app(TripKmAdjustmentService::class)->resolveReport(
        $report,
        100085.0,
        null,
        'Đã duyệt sửa km',
        $this->admin->id
    );

    $this->trip->refresh();
    expect($this->trip->is_paused)->toBeFalse()
        ->and($this->trip->isPaused())->toBeFalse()
        ->and($this->trip->paused_reason)->toBeNull();

    // 5. Driver can now submit checkpoint successfully
    $afterUnpauseResponse = $this->postJson("/api/driver/trips/{$this->trip->id}/checkpoints", [
        'checkpoint_type' => CheckpointType::ArrivedPickup->value,
        'km_reading' => 100090,
    ]);
    $afterUnpauseResponse->assertStatus(200);
});

test('admin rejecting km report unpauses trip and allows driver to proceed', function () {
    Sanctum::actingAs($this->driver);

    // Driver reports km discrepancy
    $this->postJson("/api/driver/trips/{$this->trip->id}/report-km-issue", [
        'reported_km' => 100085,
        'note' => 'Nhầm số km',
    ])->assertStatus(201);

    $this->trip->refresh();
    expect($this->trip->is_paused)->toBeTrue();

    // Admin rejects report
    $report = TripKmReport::where('trip_id', $this->trip->id)->first();
    app(TripKmAdjustmentService::class)->rejectReport(
        $report,
        'Không khớp taplo thực tế',
        $this->admin->id
    );

    $this->trip->refresh();
    expect($this->trip->is_paused)->toBeFalse()
        ->and($this->trip->isPaused())->toBeFalse()
        ->and($this->trip->paused_reason)->toBeNull();
});

test('ResolveKmReportAction is configured and TripObserver sends direct resolve action url in notification', function () {
    $action = ResolveKmReportAction::make();
    expect($action->getName())->toBe('resolve_km_report');

    $report = TripKmReport::create([
        'trip_id' => $this->trip->id,
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'reported_km' => 100090,
        'system_km' => 100000,
        'status' => TripKmReportStatus::Pending,
    ]);

    $expectedUrl = TripResource::getUrl('index', [
        'tableAction' => 'resolve_km_report',
        'tableActionRecord' => $this->trip->getKey(),
        'tripSearch' => $this->trip->trip_code,
        'activeStatusFilter' => 'all',
        'orderType' => 'all',
        'activePlaceFilter' => 'all',
        'vehicleOwner' => 'all',
    ]);

    expect($expectedUrl)->toContain('tableAction=resolve_km_report')
        ->and($expectedUrl)->toContain('tableActionRecord='.$this->trip->getKey())
        ->and($expectedUrl)->toContain('activeStatusFilter=all')
        ->and($expectedUrl)->toContain('orderType=all');

    $notification = DB::table('notifications')
        ->where('data', 'like', '%resolve_km_report%')
        ->where('data', 'like', '%tableActionRecord='.$this->trip->id.'%')
        ->first();

    expect($notification)->not->toBeNull();
    $data = json_decode($notification->data, true);
    $resolveAction = collect($data['actions'])->firstWhere('name', 'resolve_km_report');
    expect($resolveAction['shouldClose'])->toBeTrue()
        ->and($resolveAction['shouldMarkAsRead'])->toBeTrue()
        ->and($resolveAction['alpineClickHandler'])->toContain('close-modal')
        ->and($resolveAction['alpineClickHandler'])->toContain('database-notifications');
});

test('notification actions are cleared when km discrepancy report is resolved', function () {
    $report = TripKmReport::create([
        'trip_id' => $this->trip->id,
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'reported_km' => 108050,
        'system_km' => 108000,
        'status' => TripKmReportStatus::Pending,
    ]);

    $notification = DB::table('notifications')
        ->where('data', 'like', '%resolve_km_report%')
        ->where('data', 'like', '%tableActionRecord='.$this->trip->id.'%')
        ->first();

    expect($notification)->not->toBeNull();
    $data = json_decode($notification->data, true);
    expect($data['actions'])->toHaveCount(2);

    app(TripKmAdjustmentService::class)->resolveReport(
        $report,
        108050,
        null,
        'Đã kiểm tra taplo đúng',
        $this->admin->id
    );

    $notificationAfterResolve = DB::table('notifications')->where('id', $notification->id)->first();
    $dataResolved = json_decode($notificationAfterResolve->data, true);

    expect($dataResolved['actions'])->toBeEmpty()
        ->and($dataResolved['status'])->toBe('success')
        ->and($dataResolved['body'])->toContain('[Đã duyệt điều chỉnh]');
});

test('notification actions are cleared when km discrepancy report is rejected', function () {
    $report = TripKmReport::create([
        'trip_id' => $this->trip->id,
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'reported_km' => 108050,
        'system_km' => 108000,
        'status' => TripKmReportStatus::Pending,
    ]);

    $notification = DB::table('notifications')
        ->where('data', 'like', '%resolve_km_report%')
        ->where('data', 'like', '%tableActionRecord='.$this->trip->id.'%')
        ->first();

    expect($notification)->not->toBeNull();

    app(TripKmAdjustmentService::class)->rejectReport(
        $report,
        'Không đúng taplo',
        $this->admin->id
    );

    $notificationAfterReject = DB::table('notifications')->where('id', $notification->id)->first();
    $dataRejected = json_decode($notificationAfterReject->data, true);

    expect($dataRejected['actions'])->toBeEmpty()
        ->and($dataRejected['status'])->toBe('danger')
        ->and($dataRejected['body'])->toContain('[Đã từ chối]');
});

test('ResolveKmReportAction cancels and sends warning notification if report was already resolved before opening modal', function () {
    $report = TripKmReport::create([
        'trip_id' => $this->trip->id,
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'reported_km' => 108050,
        'system_km' => 108000,
        'status' => TripKmReportStatus::Pending,
    ]);

    app(TripKmAdjustmentService::class)->resolveReport(
        $report,
        108050,
        null,
        'Admin 1 đã xử lý',
        $this->admin->id
    );

    $action = ResolveKmReportAction::make();
    $action->record($this->trip);

    expect(fn () => $action->callBeforeFormFilled())->toThrow(Cancel::class);

    Notification::assertNotified('Báo cáo sai Km đã được xử lý');
});

test('ResolveKmReportAction prevents concurrent submission if report was already resolved', function () {
    $report = TripKmReport::create([
        'trip_id' => $this->trip->id,
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'reported_km' => 108050,
        'system_km' => 108000,
        'status' => TripKmReportStatus::Pending,
    ]);

    // Admin 1 resolves report
    app(TripKmAdjustmentService::class)->resolveReport(
        $report,
        108050,
        null,
        'Admin 1 giải quyết',
        $this->admin->id
    );

    // Admin 2 who already had form open tries to submit
    $action = ResolveKmReportAction::make();
    $action->record($this->trip);

    expect(fn () => $action->call([
        'report_id' => $report->id,
        'decision' => 'ok',
        'corrected_km' => 108099,
    ]))->toThrow(Cancel::class);

    Notification::assertNotified('Báo cáo sai Km đã được xử lý');

    // Confirm start_km was NOT overwritten to 108099
    $this->trip->refresh();
    expect((float) $this->trip->start_km)->toBe(108050.0);
});

test('resolve_km_report action visibility reflects pending status', function () {
    $this->admin->givePermissionTo(Permission::firstOrCreate(['name' => 'Update:Trip', 'guard_name' => 'web']));
    $this->actingAs($this->admin);

    $action = ResolveKmReportAction::make();
    expect($action->record($this->trip)->isVisible())->toBeFalse();

    $report = TripKmReport::create([
        'trip_id' => $this->trip->id,
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'reported_km' => 108050,
        'system_km' => 108000,
        'status' => TripKmReportStatus::Pending,
    ]);

    $this->trip->refresh();
    expect($action->record($this->trip)->isVisible())->toBeTrue();

    app(TripKmAdjustmentService::class)->resolveReport(
        $report,
        108050,
        null,
        'Xong bởi admin',
        $this->admin->id
    );

    $this->trip->refresh();
    expect($action->record($this->trip)->isVisible())->toBeFalse();
});

test('km report notifications go only to active users with the receive permission', function () {
    $roleHolder = User::factory()->create();
    Role::create(['name' => 'Điều phối đổi tên', 'guard_name' => 'web'])->givePermissionTo(TripObserver::RECEIVE_KM_REPORT);
    $roleHolder->assignRole('Điều phối đổi tên');
    $withoutPermission = User::factory()->create();
    $inactive = User::factory()->create(['is_active' => false]);
    $inactive->givePermissionTo(TripObserver::RECEIVE_KM_REPORT);

    app(TripObserver::class)->notifyUsersTripKmReported($this->trip);

    expect(DB::table('notifications')->pluck('notifiable_id')->sort()->values()->all())->toBe(collect([$this->admin->id, $roleHolder->id])->sort()->values()->all())
        ->and(DB::table('notifications')->whereIn('notifiable_id', [$withoutPermission->id, $inactive->id, $this->driver->id])->count())->toBe(0);
});

test('resolving a report only clears notifications of that report', function () {
    $newReport = fn (Trip $trip) => TripKmReport::create([
        'trip_id' => $trip->id,
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'reported_km' => 108050,
        'system_km' => 108000,
        'status' => TripKmReportStatus::Pending,
    ]);

    $other = null;
    for ($i = 0; $i < 20; $i++) {
        $candidate = Trip::create([
            'trip_code' => "CD-2026-08-17-{$i}",
            'vehicle_id' => $this->vehicle->id,
            'driver_id' => $this->driver->id,
            'shift_id' => $this->shift->id,
            'status' => TripStatus::Started,
            'start_km' => 108000,
            'started_at' => now(),
        ]);

        if (str_starts_with((string) $candidate->id, (string) $this->trip->id)) {
            $other = $candidate;
            break;
        }
    }
    expect($other)->not->toBeNull();

    $report1 = $newReport($this->trip);
    $newReport($other);

    app(TripKmAdjustmentService::class)->rejectReport($report1, 'x', null);

    $otherNotifications = DB::table('notifications')->where('data', 'like', "%tableActionRecord={$other->id}&%")->get();

    expect($otherNotifications)->not->toBeEmpty();
    foreach ($otherNotifications as $row) {
        $data = json_decode($row->data, true);
        expect($data['actions'])->not->toBeEmpty()
            ->and($row->data)->not->toContain('[Đã');
    }
});

test('resolving km report for pending trip updates start_km, shift start_km, vehicle mileage and allows trip to start with corrected km', function () {
    $shift = DriverShift::create([
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'shift_type' => ShiftType::Full,
        'start_time' => now(),
        'start_km' => 108000,
    ]);

    $pendingTrip = Trip::create([
        'trip_code' => 'CD-PENDING-TEST-01',
        'vehicle_id' => $this->vehicle->id,
        'driver_id' => $this->driver->id,
        'shift_id' => $shift->id,
        'status' => TripStatus::Pending,
        'start_km' => null,
        'started_at' => null,
        'is_paused' => true,
        'paused_reason' => 'Chờ điều chỉnh km',
    ]);

    $report = TripKmReport::create([
        'trip_id' => $pendingTrip->id,
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'reported_km' => 108150,
        'system_km' => 108000,
        'status' => TripKmReportStatus::Pending,
    ]);

    app(TripKmAdjustmentService::class)->resolveReport(
        $report,
        108150.0,
        null,
        'Duyệt km khởi hành trước khi chạy',
        $this->admin->id
    );

    $pendingTrip->refresh();
    $this->vehicle->refresh();
    $shift->refresh();
    $report->refresh();

    expect($report->status)->toBe(TripKmReportStatus::Resolved)
        ->and($pendingTrip->is_paused)->toBeFalse()
        ->and((float) $pendingTrip->start_km)->toBe(108150.0)
        ->and((float) $this->vehicle->current_mileage)->toBe(108150.0);

    // Complete prior trip on the vehicle so driver can start the pending trip
    $this->trip->update([
        'status' => TripStatus::Completed,
        'completed_at' => now(),
        'end_km' => 108000,
    ]);

    // Now driver starts the trip
    Sanctum::actingAs($this->driver);
    $startResponse = $this->postJson("/api/driver/trips/{$pendingTrip->id}/checkpoints", [
        'checkpoint_type' => CheckpointType::Started->value,
        'km_reading' => 108150,
    ]);
    $startResponse->assertStatus(200);

    $pendingTrip->refresh();
    expect((float) $pendingTrip->start_km)->toBe(108150.0);
});

test('ResolveKmReportAction works on ListTrips table even when UI filter tabs mismatch the trip', function () {
    $admin = User::factory()->create();
    $adminRole = Role::firstOrCreate(['name' => 'admin_test', 'guard_name' => 'web']);
    foreach (['ViewAny:Trip', 'View:Trip', 'Update:Trip'] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        $adminRole->givePermissionTo($permission);
    }
    $admin->assignRole($adminRole);

    $areaASG = Area::firstOrCreate(['code' => 'ASG'], ['name' => 'ASG Logistics', 'sort_order' => 1, 'is_active' => true]);
    $customer = Customer::firstOrCreate(['code' => 'CUST_TEST'], ['name' => 'Khách hàng test']);

    $order = Order::create([
        'trip_id' => $this->trip->id,
        'customer_id' => $customer->id,
        'created_by' => $admin->id,
        'area_id' => $areaASG->id,
        'order_code' => 'TEST-ORD-01',
        'status' => OrderStatus::Assigned,
        'type' => OrderType::Hhhk,
    ]);

    $report = TripKmReport::create([
        'trip_id' => $this->trip->id,
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'reported_km' => 108080,
        'system_km' => 108000,
        'status' => TripKmReportStatus::Pending,
    ]);

    $this->trip->update(['is_paused' => true, 'paused_reason' => 'Báo sai km']);

    // When admin is filtered on NBA tab (mismatching ASG area of the order)
    $this->actingAs($admin);

    Livewire::test(ListTrips::class, ['activePlaceFilter' => 'NBA', 'orderType' => 'all', 'activeStatusFilter' => 'all'])->loadTable()
        ->callTableAction('resolve_km_report', $this->trip, data: [
            'decision' => 'ok',
            'corrected_km' => 108080,
        ])
        ->assertHasNoTableActionErrors();

    $report->refresh();
    $this->trip->refresh();

    expect($report->status)->toBe(TripKmReportStatus::Resolved)
        ->and($this->trip->is_paused)->toBeFalse()
        ->and((float) $this->trip->start_km)->toBe(108080.0)
        ->and((float) $this->vehicle->fresh()->current_mileage)->toBe(108080.0);
});

test('resolve_km_report_column action on trip table resolves report directly', function () {
    $admin = User::factory()->create();
    $adminRole = Role::firstOrCreate(['name' => 'admin_test', 'guard_name' => 'web']);
    foreach (['ViewAny:Trip', 'View:Trip', 'Update:Trip'] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        $adminRole->givePermissionTo($permission);
    }
    $admin->assignRole($adminRole);

    $report = TripKmReport::create([
        'trip_id' => $this->trip->id,
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'reported_km' => 108090,
        'system_km' => 108000,
        'status' => TripKmReportStatus::Pending,
    ]);

    $this->trip->update(['is_paused' => true, 'paused_reason' => 'Báo sai km']);

    $this->actingAs($admin);

    Livewire::test(ListTrips::class, ['orderType' => 'all', 'activePlaceFilter' => 'all', 'activeStatusFilter' => 'all'])->loadTable()
        ->callTableAction('resolve_km_report_column', $this->trip, data: [
            'decision' => 'ok',
            'corrected_km' => 108090,
        ])
        ->assertHasNoTableActionErrors();

    $report->refresh();
    expect($report->status)->toBe(TripKmReportStatus::Resolved)
        ->and((float) $this->trip->fresh()->start_km)->toBe(108090.0)
        ->and((float) $this->vehicle->fresh()->current_mileage)->toBe(108090.0);
});

function kmReportBelowPreviousCheckpoint(): array
{
    $started = test()->trip->checkpoints()->first();
    $started->update(['occurred_at' => now()->subHour()]);

    $pickup = TripCheckpoint::create([
        'trip_id' => test()->trip->id,
        'driver_id' => test()->driver->id,
        'shift_id' => test()->shift->id,
        'checkpoint_type' => CheckpointType::ArrivedPickup,
        'km_reading' => 108000,
        'occurred_at' => now()->subMinutes(30),
    ]);

    $report = TripKmReport::create([
        'trip_id' => test()->trip->id,
        'checkpoint_id' => $pickup->id,
        'driver_id' => test()->driver->id,
        'vehicle_id' => test()->vehicle->id,
        'reported_km' => 107990,
        'system_km' => 108000,
        'status' => TripKmReportStatus::Pending,
    ]);

    foreach (['ViewAny:Trip', 'View:Trip', 'Update:Trip'] as $permission) {
        test()->admin->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
    }
    test()->actingAs(test()->admin);

    return [$started, $pickup, $report];
}

function kmReportCheckpointRows(TripCheckpoint ...$checkpoints): array
{
    return collect($checkpoints)->map(fn (TripCheckpoint $checkpoint, int $index): array => [
        'id' => $checkpoint->id,
        'occurred_at' => $checkpoint->occurred_at->format('Y-m-d H:i:s'),
        'label' => (string) $index,
        'km_reading' => $checkpoint->km_reading,
    ])->all();
}

test('báo km nhỏ hơn mốc trước mà chỉ sửa mốc được báo thì bị chặn', function () {
    [$started, $pickup, $report] = kmReportBelowPreviousCheckpoint();

    Livewire::test(ListTrips::class, ['orderType' => 'all', 'activePlaceFilter' => 'all', 'activeStatusFilter' => 'all'])->loadTable()
        ->mountTableAction('resolve_km_report_column', $this->trip)
        ->fillForm(['decision' => 'ok', 'corrected_km' => 107990])
        ->callMountedTableAction()
        ->assertHasTableActionErrors(['checkpoints']);

    expect($report->fresh()->status)->toBe(TripKmReportStatus::Pending)
        ->and((float) $pickup->fresh()->km_reading)->toBe(108000.0);
});

test('báo km nhỏ hơn mốc trước thì sửa được km các mốc trước trong cùng modal', function () {
    [$started, $pickup, $report] = kmReportBelowPreviousCheckpoint();

    $rows = kmReportCheckpointRows($started, $pickup);
    $rows[0]['km_reading'] = 107990;
    $rows[1]['km_reading'] = 107990;

    Livewire::test(ListTrips::class, ['orderType' => 'all', 'activePlaceFilter' => 'all', 'activeStatusFilter' => 'all'])->loadTable()
        ->mountTableAction('resolve_km_report_column', $this->trip)
        ->fillForm(['decision' => 'ok', 'corrected_km' => 107990])
        ->fillForm(['checkpoints' => $rows])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    expect($report->fresh()->status)->toBe(TripKmReportStatus::Resolved)
        ->and((float) $started->fresh()->km_reading)->toBe(107990.0)
        ->and((float) $pickup->fresh()->km_reading)->toBe(107990.0)
        ->and((float) $this->trip->fresh()->start_km)->toBe(107990.0)
        ->and($this->trip->fresh()->is_paused)->toBeFalse();
});

test('km báo nằm trong giới hạn thì không hiện danh sách mốc', function () {
    [$started, $pickup, $report] = kmReportBelowPreviousCheckpoint();

    Livewire::test(ListTrips::class, ['orderType' => 'all', 'activePlaceFilter' => 'all', 'activeStatusFilter' => 'all'])->loadTable()
        ->mountTableAction('resolve_km_report_column', $this->trip)
        ->fillForm(['decision' => 'ok', 'corrected_km' => 108010])
        ->assertFormFieldHidden('checkpoints')
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    expect((float) $pickup->fresh()->km_reading)->toBe(108010.0)
        ->and((float) $started->fresh()->km_reading)->toBe(108000.0);
});

/**
 * @param  list<array{0: CheckpointType, 1: int, 2: int}>  $checkpoints  [loại, km, số phút trước]
 * @return array{0: list<TripCheckpoint>, 1: TripKmReport}
 */
function kmReportScenario(array $checkpoints, int $reportedIndex, int $reportedKm, TripStatus $status, array $tripOverrides = []): array
{
    test()->trip->checkpoints()->delete();
    test()->trip->update(['status' => $status, ...$tripOverrides]);

    $created = collect($checkpoints)->map(fn (array $checkpoint): TripCheckpoint => TripCheckpoint::create([
        'trip_id' => test()->trip->id,
        'driver_id' => test()->driver->id,
        'shift_id' => test()->shift->id,
        'checkpoint_type' => $checkpoint[0],
        'km_reading' => $checkpoint[1],
        'occurred_at' => now()->subMinutes($checkpoint[2]),
    ]))->all();

    $report = TripKmReport::create([
        'trip_id' => test()->trip->id,
        'checkpoint_id' => $created[$reportedIndex]->id,
        'driver_id' => test()->driver->id,
        'vehicle_id' => test()->vehicle->id,
        'reported_km' => $reportedKm,
        'system_km' => $created[$reportedIndex]->km_reading,
        'status' => TripKmReportStatus::Pending,
    ]);

    foreach (['ViewAny:Trip', 'View:Trip', 'Update:Trip'] as $permission) {
        test()->admin->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
    }
    test()->actingAs(test()->admin);

    return [$created, $report];
}

function resolveKmReportOnTable(): mixed
{
    return Livewire::test(ListTrips::class, ['orderType' => 'all', 'activePlaceFilter' => 'all', 'activeStatusFilter' => 'all'])->loadTable()
        ->mountTableAction('resolve_km_report_column', test()->trip);
}

test('km báo lớn hơn mốc sau thì hiện danh sách mốc và sửa được mốc sau', function () {
    [$cps, $report] = kmReportScenario([
        [CheckpointType::Started, 108000, 90],
        [CheckpointType::ArrivedPickup, 108050, 60],
        [CheckpointType::LeftPickup, 108050, 30],
    ], 1, 108080, TripStatus::Delivering);

    $rows = kmReportCheckpointRows(...$cps);
    $rows[1]['km_reading'] = 108080;

    resolveKmReportOnTable()
        ->fillForm(['decision' => 'ok', 'corrected_km' => 108080])
        ->assertFormFieldVisible('checkpoints')
        ->fillForm(['checkpoints' => $rows])
        ->callMountedTableAction()
        ->assertHasTableActionErrors(['checkpoints']);

    $rows[2]['km_reading'] = 108080;

    resolveKmReportOnTable()
        ->fillForm(['decision' => 'ok', 'corrected_km' => 108080])
        ->fillForm(['checkpoints' => $rows])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    expect($report->fresh()->status)->toBe(TripKmReportStatus::Resolved)
        ->and((float) $cps[0]->fresh()->km_reading)->toBe(108000.0)
        ->and((float) $cps[1]->fresh()->km_reading)->toBe(108080.0)
        ->and((float) $cps[2]->fresh()->km_reading)->toBe(108080.0);
});

test('chuyến đang giao: sửa mốc giữa thấp hơn mốc trước, các mốc sau giữ nguyên', function () {
    [$cps, $report] = kmReportScenario([
        [CheckpointType::Started, 108000, 120],
        [CheckpointType::ArrivedPickup, 108040, 90],
        [CheckpointType::LeftPickup, 108040, 60],
        [CheckpointType::ArrivedDelivery, 108100, 30],
    ], 2, 108020, TripStatus::Delivering);

    $rows = kmReportCheckpointRows(...$cps);
    $rows[1]['km_reading'] = 108020;
    $rows[2]['km_reading'] = 108020;

    resolveKmReportOnTable()
        ->fillForm(['decision' => 'ok', 'corrected_km' => 108020])
        ->fillForm(['checkpoints' => $rows])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    expect($report->fresh()->status)->toBe(TripKmReportStatus::Resolved)
        ->and((float) $cps[0]->fresh()->km_reading)->toBe(108000.0)
        ->and((float) $cps[1]->fresh()->km_reading)->toBe(108020.0)
        ->and((float) $cps[2]->fresh()->km_reading)->toBe(108020.0)
        ->and((float) $cps[3]->fresh()->km_reading)->toBe(108100.0)
        ->and((float) $this->trip->fresh()->start_km)->toBe(108000.0)
        ->and($this->trip->fresh()->status)->toBe(TripStatus::Delivering);
});

test('chuyến đã hoàn thành: sửa mốc kết thúc thấp hơn mốc trước thì cập nhật end_km', function () {
    [$cps, $report] = kmReportScenario([
        [CheckpointType::Started, 108000, 120],
        [CheckpointType::Completed, 108100, 60],
        [CheckpointType::End, 108100, 30],
    ], 2, 108090, TripStatus::Completed, ['end_km' => 108100, 'completed_at' => now()->subMinutes(30)]);

    $rows = kmReportCheckpointRows(...$cps);
    $rows[1]['km_reading'] = 108090;
    $rows[2]['km_reading'] = 108090;

    resolveKmReportOnTable()
        ->fillForm(['decision' => 'ok', 'corrected_km' => 108090])
        ->fillForm(['checkpoints' => $rows])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    $trip = $this->trip->fresh();

    expect($report->fresh()->status)->toBe(TripKmReportStatus::Resolved)
        ->and((float) $cps[1]->fresh()->km_reading)->toBe(108090.0)
        ->and((float) $cps[2]->fresh()->km_reading)->toBe(108090.0)
        ->and((float) $trip->end_km)->toBe(108090.0)
        ->and($trip->status)->toBe(TripStatus::Completed);
});

test('từ chối báo cáo vượt giới hạn thì không cần sửa danh sách mốc', function () {
    [$cps, $report] = kmReportScenario([
        [CheckpointType::Started, 108000, 60],
        [CheckpointType::ArrivedPickup, 108000, 30],
    ], 1, 107990, TripStatus::ArrivedPickup);

    resolveKmReportOnTable()
        ->fillForm(['decision' => 'reject', 'admin_note' => 'Ảnh taplo không rõ'])
        ->assertFormFieldHidden('checkpoints')
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    expect($report->fresh()->status)->toBe(TripKmReportStatus::Rejected)
        ->and((float) $cps[0]->fresh()->km_reading)->toBe(108000.0)
        ->and((float) $cps[1]->fresh()->km_reading)->toBe(108000.0)
        ->and($this->trip->fresh()->is_paused)->toBeFalse();
});

test('báo sai ở các loại mốc khác nhau đều sửa được và tính lại km chuyến, đơn, xe', function (int $reportedIndex, int $reportedKm, array $expectedKms) {
    [$cps, $report] = kmReportScenario([
        [CheckpointType::Started, 108000, 180],
        [CheckpointType::ArrivedPickup, 108020, 150],
        [CheckpointType::LeftPickup, 108020, 120],
        [CheckpointType::ArrivedDelivery, 108080, 90],
        [CheckpointType::Completed, 108080, 60],
        [CheckpointType::DriverSwap, 108090, 30],
    ], $reportedIndex, $reportedKm, TripStatus::Delivering);

    $order = Order::create([
        'trip_id' => $this->trip->id,
        'customer_id' => Customer::firstOrCreate(['code' => 'CUST_KM'], ['name' => 'Khách km'])->id,
        'created_by' => $this->admin->id,
        'area_id' => Area::firstOrCreate(['code' => 'ASG'], ['name' => 'ASG Logistics', 'sort_order' => 1, 'is_active' => true])->id,
        'order_code' => 'KM-ORD-01',
        'status' => OrderStatus::InTransit,
        'type' => OrderType::Hhhk,
    ]);
    $cps[1]->update(['order_id' => $order->id]);
    $cps[4]->update(['order_id' => $order->id]);

    // Điều hành sửa các mốc lệch cho km tăng dần (giống thao tác trên bảng).
    $rows = kmReportCheckpointRows(...$cps);
    foreach ($expectedKms as $index => $km) {
        $rows[$index]['km_reading'] = $km;
    }

    resolveKmReportOnTable()
        ->fillForm(['decision' => 'ok', 'corrected_km' => $reportedKm])
        ->assertFormFieldVisible('checkpoints')
        ->fillForm(['checkpoints' => $rows])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    $trip = $this->trip->fresh();

    expect($report->fresh()->status)->toBe(TripKmReportStatus::Resolved)
        ->and(collect($cps)->map(fn (TripCheckpoint $cp): float => (float) $cp->fresh()->km_reading)->all())
        ->toBe(array_map('floatval', $expectedKms))
        ->and((float) $trip->start_km)->toBe((float) $expectedKms[0])
        ->and((float) $trip->total_km)->toBe((float) ($expectedKms[5] - $expectedKms[0]))
        ->and((float) $order->fresh()->loaded_km)->toBe((float) ($expectedKms[4] - $expectedKms[1]))
        ->and((float) $this->vehicle->fresh()->current_mileage)->toBe((float) max($expectedKms))
        ->and($trip->is_paused)->toBeFalse();
})->with([
    'Đến lấy hàng cao hơn mốc sau' => [1, 108030, [108000, 108030, 108030, 108080, 108080, 108090]],
    'Rời lấy hàng thấp hơn mốc trước' => [2, 108010, [108000, 108010, 108010, 108080, 108080, 108090]],
    'Đến giao hàng thấp hơn mốc trước' => [3, 108015, [108000, 108015, 108015, 108015, 108080, 108090]],
    'Hoàn thành thấp hơn mốc trước' => [4, 108075, [108000, 108020, 108020, 108075, 108075, 108090]],
    'Đảo lái thấp hơn mốc trước' => [5, 108070, [108000, 108020, 108020, 108070, 108070, 108070]],
]);

test('resolving a report lowers monthly_start_km when the snapshot took a wrong km after the 23rd 12:00 cutoff', function () {
    $this->travelTo(now()->setDate(2026, 10, 23)->setTime(18, 49));
    $this->vehicle->update(['current_mileage' => 108010, 'monthly_start_km' => 108010]);
    $this->trip->update(['start_km' => 108010, 'started_at' => now()->setTime(13, 6)]);
    $this->trip->checkpoints()->update(['km_reading' => 108010, 'occurred_at' => now()->setTime(13, 6)]);

    $report = TripKmReport::create([
        'trip_id' => $this->trip->id,
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'reported_km' => 108000,
        'system_km' => 108010,
        'status' => TripKmReportStatus::Pending,
    ]);

    app(TripKmAdjustmentService::class)->resolveReport($report, 108000);

    expect((float) $this->vehicle->fresh()->monthly_start_km)->toBe(108000.0);
});

test('resolving a report keeps a monthly_start_km that was confirmed with accounting', function () {
    $this->travelTo(now()->setDate(2026, 10, 23)->setTime(18, 49));
    $this->vehicle->update(['current_mileage' => 108010, 'monthly_start_km' => 108010]);
    $this->trip->update(['start_km' => 108010, 'started_at' => now()->setTime(13, 6)]);
    $this->trip->checkpoints()->update(['km_reading' => 108010, 'occurred_at' => now()->setTime(13, 6)]);
    VehicleKmCycle::factory()->create([
        'vehicle_id' => $this->vehicle->id,
        'cycle_start' => '2026-10-23 12:00:00',
        'cycle_end' => '2026-10-23 12:10:00',
    ])->forceFill(['start_km_confirmed_at' => now()])->save();

    $report = TripKmReport::create([
        'trip_id' => $this->trip->id,
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'reported_km' => 108000,
        'system_km' => 108010,
        'status' => TripKmReportStatus::Pending,
    ]);

    app(TripKmAdjustmentService::class)->resolveReport($report, 108000);

    expect((float) $this->vehicle->fresh()->monthly_start_km)->toBe(108010.0);
});

test('resolving a report keeps monthly_start_km when the corrected checkpoint is before the 23rd 12:00 cutoff', function () {
    $this->travelTo(now()->setDate(2026, 10, 23)->setTime(18, 49));
    $this->vehicle->update(['current_mileage' => 108010, 'monthly_start_km' => 108010]);
    $this->trip->update(['start_km' => 108010, 'started_at' => now()->setTime(10, 0)]);
    $this->trip->checkpoints()->update(['km_reading' => 108010, 'occurred_at' => now()->setTime(10, 0)]);

    $report = TripKmReport::create([
        'trip_id' => $this->trip->id,
        'driver_id' => $this->driver->id,
        'vehicle_id' => $this->vehicle->id,
        'reported_km' => 108000,
        'system_km' => 108010,
        'status' => TripKmReportStatus::Pending,
    ]);

    app(TripKmAdjustmentService::class)->resolveReport($report, 108000);

    expect((float) $this->vehicle->fresh()->monthly_start_km)->toBe(108010.0);
});

test('driver cannot submit a km report equal to the system km', function () {
    Sanctum::actingAs($this->driver);

    $this->postJson("/api/driver/trips/{$this->trip->id}/report-km-issue", ['reported_km' => 108000])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Số km báo cáo trùng với số km hệ thống đang ghi nhận (108.000 km), không cần báo sai.');

    expect(TripKmReport::count())->toBe(0)
        ->and($this->trip->fresh()->is_paused)->toBeFalsy();
});

/**
 * Chuyến trước của xe ghi km cuối sai (108100) nên chuyến mới bắt đầu theo km sai; lái xe báo km taplo 108000 ở mốc bắt đầu.
 *
 * @return array{0: Trip, 1: TripCheckpoint, 2: TripCheckpoint, 3: TripCheckpoint, 4: TripKmReport}
 */
function kmReportOnStartWithWrongPreviousTrip(): array
{
    $previousTrip = Trip::create([
        'trip_code' => 'CD-PREVIOUS-01',
        'vehicle_id' => test()->vehicle->id,
        'driver_id' => test()->driver->id,
        'shift_id' => test()->shift->id,
        'status' => TripStatus::Completed,
        'start_km' => 107800,
        'end_km' => 108100,
        'started_at' => now()->subHours(3),
        'completed_at' => now()->subHours(2),
    ]);

    $previousStart = TripCheckpoint::create([
        'trip_id' => $previousTrip->id,
        'driver_id' => test()->driver->id,
        'shift_id' => test()->shift->id,
        'checkpoint_type' => CheckpointType::Started,
        'km_reading' => 107800,
        'occurred_at' => now()->subHours(3),
    ]);

    $previousEnd = TripCheckpoint::create([
        'trip_id' => $previousTrip->id,
        'driver_id' => test()->driver->id,
        'shift_id' => test()->shift->id,
        'checkpoint_type' => CheckpointType::Completed,
        'km_reading' => 108100,
        'occurred_at' => now()->subHours(2),
    ]);

    $currentStart = test()->trip->checkpoints()->first();
    $currentStart->update(['km_reading' => 108100]);
    test()->trip->update(['start_km' => 108100]);

    $report = TripKmReport::create([
        'trip_id' => test()->trip->id,
        'checkpoint_id' => $currentStart->id,
        'driver_id' => test()->driver->id,
        'vehicle_id' => test()->vehicle->id,
        'reported_km' => 108000,
        'system_km' => 108100,
        'status' => TripKmReportStatus::Pending,
    ]);

    foreach (['ViewAny:Trip', 'View:Trip', 'Update:Trip'] as $permission) {
        test()->admin->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
    }
    test()->actingAs(test()->admin);

    return [$previousTrip, $previousStart, $previousEnd, $currentStart, $report];
}

test('báo sai km ở mốc bắt đầu chuyến thì sửa được km mốc chuyến trước của xe', function () {
    [$previousTrip, $previousStart, $previousEnd, $currentStart, $report] = kmReportOnStartWithWrongPreviousTrip();

    $rows = kmReportCheckpointRows($previousStart, $previousEnd);
    $rows[1]['km_reading'] = 107950;

    resolveKmReportOnTable()
        ->fillForm(['decision' => 'ok', 'corrected_km' => 108000])
        ->assertFormFieldVisible('previous_checkpoints')
        ->fillForm(['previous_checkpoints' => $rows])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    expect($report->fresh()->status)->toBe(TripKmReportStatus::Resolved)
        ->and((float) $currentStart->fresh()->km_reading)->toBe(108000.0)
        ->and((float) $this->trip->fresh()->start_km)->toBe(108000.0)
        ->and((float) $previousEnd->fresh()->km_reading)->toBe(107950.0)
        ->and((float) $previousStart->fresh()->km_reading)->toBe(107800.0)
        ->and((float) $previousTrip->fresh()->end_km)->toBe(107950.0);
});

test('km cuối chuyến trước lớn hơn km bắt đầu chuyến này thì bị chặn', function () {
    [$previousTrip, $previousStart, $previousEnd, $currentStart, $report] = kmReportOnStartWithWrongPreviousTrip();

    resolveKmReportOnTable()
        ->fillForm(['decision' => 'ok', 'corrected_km' => 108000])
        ->fillForm(['previous_checkpoints' => kmReportCheckpointRows($previousStart, $previousEnd)])
        ->callMountedTableAction()
        ->assertHasTableActionErrors(['previous_checkpoints']);

    expect($report->fresh()->status)->toBe(TripKmReportStatus::Pending)
        ->and((float) $previousEnd->fresh()->km_reading)->toBe(108100.0);
});

test('báo sai km ở mốc giữa chuyến thì không hiện mốc chuyến trước', function () {
    kmReportOnStartWithWrongPreviousTrip();
    kmReportScenario([
        [CheckpointType::Started, 108000, 90],
        [CheckpointType::ArrivedPickup, 108050, 60],
    ], 1, 108060, TripStatus::ArrivedPickup);

    resolveKmReportOnTable()
        ->fillForm(['decision' => 'ok', 'corrected_km' => 108060])
        ->assertFormFieldHidden('previous_checkpoints');
});
