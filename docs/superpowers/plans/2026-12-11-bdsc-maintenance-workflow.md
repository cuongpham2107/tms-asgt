# Nối Lịch bảo dưỡng – Công việc – Chuyến BDSC: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Tạo Công việc / Lịch bảo dưỡng ngay ở tab Kế hoạch BDSC, mỗi Job sinh 1 chuyến BDSC; Lịch luôn có Job + chuyến cho lần kế tiếp; Job hoàn thành qua bước "Hoàn thành BDSC".

**Architecture:** Một service `MaintenanceWorkflowService` giữ toàn bộ nghiệp vụ (tạo Job + chuyến, tạo Lịch, hoàn thành Job, tính mốc). `trips.maintenance_job_id` nối chuyến với Job; `TripObserver` đồng bộ trạng thái Job theo chuyến. Giao diện là 3 Filament Action mỏng gọi service.

**Tech Stack:** Laravel 12, PHP 8.4, Filament 4, Livewire, Pest, SQLite.

**Spec:** `docs/superpowers/specs/2026-12-11-bdsc-maintenance-workflow-design.md`

## Global Constraints

- Nhánh: `feat/bdsc-maintenance-workflow`. Commit theo `<type>: <mô tả>`, kết thúc bằng `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.
- Chỉ 3 loại sinh chuyến: `periodic_maintenance` → `maintenance`, `repair` → `repair`, `inspection` → `inspection`. `registration`, `insurance` → không sinh chuyến, báo lỗi.
- `MaintenanceJobType::Inspection` nhãn mới "Đăng kiểm"; giá trị DB giữ `inspection`.
- Job "mở" = `pending`, `in_progress`, `overdue`. Mỗi Lịch tối đa 1 Job mở.
- `vehicle_maintenance_jobs.created_by` và `vehicle_maintenance_schedules.created_by` là NOT NULL → service nhận `int $userId`.
- PHP: curly braces luôn có, return type đầy đủ, PHPDoc array shape. Chạy `vendor/bin/pint --dirty --format agent` trước mỗi commit.
- Test: Pest, `uses(RefreshDatabase::class)`, dựng dữ liệu theo `beforeEach` của `tests/Feature/BdscTripWorkflowTest.php` (seed `BdscLocationSeeder`, `Gate::before(fn () => true)`).

## File Structure

| File | Trách nhiệm |
|---|---|
| Create `database/migrations/2026_12_11_100000_add_maintenance_job_id_to_trips_table.php` | Cột nối chuyến → Job |
| Modify `app/Models/Trip.php` | fillable + `maintenanceJob()` |
| Modify `app/Models/VehicleMaintenanceJob.php` | `trips()`, `latestTrip()`, `isOpen()` |
| Modify `app/Enums/MaintenanceJobType.php` | Nhãn "Đăng kiểm", `tripMaintenanceType()`, `tripOptions()` |
| Modify `app/Enums/MaintenanceJobStatus.php` | `openStatuses()` |
| Modify `app/Enums/MaintenanceTriggerType.php` | `usesKm()`, `usesDate()` |
| Modify `app/Filament/Resources/Trips/Actions/CreateBdscTripAction.php` | nhận `maintenance_job_id`; tách field dùng chung |
| Create `app/Services/Maintenance/MaintenanceWorkflowService.php` | Nghiệp vụ |
| Modify `app/Observers/TripObserver.php` | Đồng bộ trạng thái Job |
| Create `app/Filament/Resources/Trips/Actions/CreateMaintenanceJobAction.php` | Modal tạo Job + chuyến |
| Create `app/Filament/Resources/Trips/Actions/CreateMaintenanceScheduleAction.php` | Modal tạo Lịch + chuyến đầu |
| Modify `app/Filament/Pages/VehicleDispatchBoard.php` + `resources/views/filament/pages/vehicle-dispatch-board.blade.php` | 2 nút + nhãn liên kết |
| Create `app/Filament/Resources/VehicleMaintenanceJobs/Actions/CompleteMaintenanceJobAction.php` | Action "Hoàn thành BDSC" |
| Modify `app/Filament/Resources/VehicleMaintenanceJobs/Tables/VehicleMaintenanceJobsTable.php` | Gắn action + cột "Chuyến" |
| Create `tests/Feature/MaintenanceWorkflowTest.php` | Toàn bộ test mới |

---

### Task 1: Nền dữ liệu — cột nối, quan hệ, enum, `createBdscTrip` nhận Job

**Files:**
- Create: `database/migrations/2026_12_11_100000_add_maintenance_job_id_to_trips_table.php`
- Modify: `app/Models/Trip.php` (fillable ~dòng 70–95, thêm quan hệ sau `vehicle()` ~dòng 117)
- Modify: `app/Models/VehicleMaintenanceJob.php`
- Modify: `app/Enums/MaintenanceJobType.php`, `app/Enums/MaintenanceJobStatus.php`, `app/Enums/MaintenanceTriggerType.php`
- Modify: `app/Filament/Resources/Trips/Actions/CreateBdscTripAction.php` (`createBdscTrip`, mảng `Trip::query()->create([...])`)
- Test: `tests/Feature/MaintenanceWorkflowTest.php`

**Interfaces:**
- Produces:
  - `Trip::maintenanceJob(): BelongsTo<VehicleMaintenanceJob>`; cột `trips.maintenance_job_id`.
  - `VehicleMaintenanceJob::trips(): HasMany<Trip>`, `latestTrip(): HasOne<Trip>`, `isOpen(): bool`.
  - `MaintenanceJobType::tripMaintenanceType(): ?MaintenanceType`, `MaintenanceJobType::tripOptions(): array<string, string>` (value → label, 3 loại).
  - `MaintenanceJobStatus::openStatuses(): list<self>`.
  - `MaintenanceTriggerType::usesKm(): bool`, `usesDate(): bool`.
  - `CreateBdscTripAction::createBdscTrip(array $data, ?int $createdBy)` chấp nhận thêm `$data['maintenance_job_id']` (int|null).

- [ ] **Step 1: Tạo file test với `beforeEach` dùng chung và test đầu**

```php
<?php

use App\Enums\MaintenanceJobStatus;
use App\Enums\MaintenanceJobType;
use App\Enums\MaintenanceType;
use App\Enums\Priority;
use App\Enums\ShiftType;
use App\Enums\VehicleOwnerType;
use App\Enums\VehicleStatus;
use App\Enums\VehicleType;
use App\Filament\Resources\Trips\Actions\CreateBdscTripAction;
use App\Models\DriverShift;
use App\Models\Location;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceJob;
use Database\Seeders\BdscLocationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Gate::before(fn () => true);

    $driverRole = Role::firstOrCreate(['name' => 'driver', 'guard_name' => 'web']);
    $this->admin = User::factory()->create(['is_active' => true]);
    $this->driver = User::factory()->create(['name' => 'Lái xe A', 'is_active' => true]);
    $this->driver->assignRole($driverRole);
    $this->actingAs($this->admin);

    $this->vehicle = Vehicle::create([
        'plate_number' => '29H88888',
        'vehicle_type' => VehicleType::Normal,
        'owner' => 'ASGT',
        'is_active' => true,
        'status' => VehicleStatus::On,
        'type' => VehicleOwnerType::Company,
        'current_mileage' => 50000,
    ]);

    DriverShift::create([
        'driver_id' => $this->driver->id,
        'shift_type' => ShiftType::Full,
        'start_time' => now()->subHour(),
    ]);

    $this->seed(BdscLocationSeeder::class);
    Cache::flush();

    $this->startLoc = Location::query()->where('code', 'NBA')->firstOrFail();
    $this->workshop = Location::query()->where('code', 'BDSC-ASGL')->firstOrFail();
});

test('job types map to bdsc trip types and only three need a trip', function () {
    expect(MaintenanceJobType::PeriodicMaintenance->tripMaintenanceType())->toBe(MaintenanceType::Maintenance)
        ->and(MaintenanceJobType::Repair->tripMaintenanceType())->toBe(MaintenanceType::Repair)
        ->and(MaintenanceJobType::Inspection->tripMaintenanceType())->toBe(MaintenanceType::Inspection)
        ->and(MaintenanceJobType::Registration->tripMaintenanceType())->toBeNull()
        ->and(MaintenanceJobType::Insurance->tripMaintenanceType())->toBeNull()
        ->and(MaintenanceJobType::Inspection->getLabel())->toBe('Đăng kiểm')
        ->and(array_keys(MaintenanceJobType::tripOptions()))->toBe(['periodic_maintenance', 'repair', 'inspection']);
});

test('createBdscTrip stores the maintenance job link', function () {
    $job = VehicleMaintenanceJob::create([
        'vehicle_id' => $this->vehicle->id,
        'title' => 'Thay dầu',
        'job_type' => MaintenanceJobType::PeriodicMaintenance,
        'priority' => Priority::Medium,
        'planned_date' => today(),
        'status' => MaintenanceJobStatus::Pending,
        'created_by' => $this->admin->id,
    ]);

    $trip = CreateBdscTripAction::createBdscTrip([
        'maintenance_types' => [MaintenanceType::Maintenance->value],
        'vehicle_id' => $this->vehicle->id,
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
        'maintenance_job_id' => $job->id,
    ], $this->admin->id);

    expect($trip->maintenanceJob->is($job))->toBeTrue()
        ->and($job->latestTrip->is($trip))->toBeTrue()
        ->and($job->isOpen())->toBeTrue();
});
```

- [ ] **Step 2: Chạy, xác nhận FAIL**

Run: `php artisan test --compact tests/Feature/MaintenanceWorkflowTest.php`
Expected: FAIL — `Call to undefined method ... tripMaintenanceType()`.

- [ ] **Step 3: Migration**

Run: `php artisan make:migration add_maintenance_job_id_to_trips_table --table=trips --no-interaction`, đổi tên file thành `2026_12_11_100000_add_maintenance_job_id_to_trips_table.php`, nội dung:

```php
public function up(): void
{
    Schema::table('trips', function (Blueprint $table) {
        $table->foreignId('maintenance_job_id')
            ->nullable()
            ->after('maintenance_types')
            ->constrained('vehicle_maintenance_jobs')
            ->nullOnDelete();
    });
}

public function down(): void
{
    Schema::table('trips', function (Blueprint $table) {
        $table->dropConstrainedForeignId('maintenance_job_id');
    });
}
```

- [ ] **Step 4: Model + enum**

`app/Models/Trip.php` — thêm `'maintenance_job_id',` ngay sau `'maintenance_types',` trong `$fillable`; thêm sau `vehicle()`:

```php
/**
 * Công việc bảo dưỡng mà chuyến BDSC này phục vụ.
 */
public function maintenanceJob(): BelongsTo
{
    return $this->belongsTo(VehicleMaintenanceJob::class, 'maintenance_job_id');
}
```

`app/Models/VehicleMaintenanceJob.php` — thêm `use Illuminate\Database\Eloquent\Relations\HasMany;`, `use Illuminate\Database\Eloquent\Relations\HasOne;` và:

```php
public function trips(): HasMany
{
    return $this->hasMany(Trip::class, 'maintenance_job_id');
}

public function latestTrip(): HasOne
{
    return $this->hasOne(Trip::class, 'maintenance_job_id')->latestOfMany();
}

public function isOpen(): bool
{
    return in_array($this->status, MaintenanceJobStatus::openStatuses(), true);
}
```

`app/Enums/MaintenanceJobType.php` — đổi `self::Inspection => 'Kiểm tra'` thành `self::Inspection => 'Đăng kiểm'`, thêm:

```php
/**
 * Loại hình chuyến BDSC tương ứng; null = việc giấy tờ, không cần đưa xe đi.
 */
public function tripMaintenanceType(): ?MaintenanceType
{
    return match ($this) {
        self::PeriodicMaintenance => MaintenanceType::Maintenance,
        self::Repair => MaintenanceType::Repair,
        self::Inspection => MaintenanceType::Inspection,
        self::Registration, self::Insurance => null,
    };
}

/**
 * @return array<string, string>
 */
public static function tripOptions(): array
{
    $options = [];
    foreach (self::cases() as $case) {
        if ($case->tripMaintenanceType() !== null) {
            $options[$case->value] = $case->getLabel();
        }
    }

    return $options;
}
```

`app/Enums/MaintenanceJobStatus.php`:

```php
/**
 * @return list<self>
 */
public static function openStatuses(): array
{
    return [self::Pending, self::InProgress, self::Overdue];
}
```

`app/Enums/MaintenanceTriggerType.php`:

```php
public function usesKm(): bool
{
    return $this !== self::ByDate;
}

public function usesDate(): bool
{
    return $this !== self::ByKm;
}
```

`CreateBdscTripAction::createBdscTrip` — trong mảng `Trip::query()->create([...])` thêm sau `'maintenance_types' => $maintenanceTypes,`:

```php
'maintenance_job_id' => filled($data['maintenance_job_id'] ?? null) ? (int) $data['maintenance_job_id'] : null,
```

- [ ] **Step 5: Chạy test, xác nhận PASS**

Run: `php artisan test --compact tests/Feature/MaintenanceWorkflowTest.php tests/Feature/BdscTripWorkflowTest.php`
Expected: PASS toàn bộ.

- [ ] **Step 6: Commit**

```bash
vendor/bin/pint --dirty --format agent
git add database/migrations app/Models/Trip.php app/Models/VehicleMaintenanceJob.php app/Enums app/Filament/Resources/Trips/Actions/CreateBdscTripAction.php tests/Feature/MaintenanceWorkflowTest.php
git commit -m "feat: link bdsc trips to maintenance jobs"
```

---

### Task 2: Service — tạo Job + chuyến, tạo Lịch + lần đầu

**Files:**
- Create: `app/Services/Maintenance/MaintenanceWorkflowService.php`
- Test: `tests/Feature/MaintenanceWorkflowTest.php`

**Interfaces:**
- Consumes: Task 1 (`tripMaintenanceType()`, `openStatuses()`, `usesKm()/usesDate()`, `createBdscTrip` với `maintenance_job_id`).
- Produces:
  - `createJobWithTrip(array $jobData, array $tripData, int $userId): VehicleMaintenanceJob`
    - `$jobData`: `array{vehicle_id:int, title:string, job_type:string|MaintenanceJobType, priority?:string|Priority, planned_date:string|CarbonInterface, estimated_cost?:int|null, garage?:string|null, description?:string|null, schedule_id?:int|null}`
    - `$tripData`: `array{start_location_id?:int|null, end_location_id?:int|null, driver_id?:int|null}`
  - `createScheduleWithFirstJob(array $scheduleData, array $tripData, int $userId): VehicleMaintenanceSchedule`
    - `$scheduleData`: `array{vehicle_id:int, name:string, job_type:string|MaintenanceJobType, priority?:string, trigger_type:string|MaintenanceTriggerType, km_interval?:int|null, date_interval_days?:int|null, is_mandatory?:bool, garage?:string|null, estimated_cost?:int|null, description?:string|null}`
    - `$tripData` như trên + `first_planned_date?:string|null` (trống = hôm nay + `date_interval_days`, hoặc hôm nay).
  - `nextTriggers(VehicleMaintenanceSchedule $schedule, float $km, CarbonInterface $from): array{km_next_trigger: float|null, date_next_trigger: string|null}`
  - `spawnJobForSchedule(VehicleMaintenanceSchedule $schedule, array $tripData, CarbonInterface $plannedDate, int $userId): ?VehicleMaintenanceJob` — null khi Lịch còn Job mở.

- [ ] **Step 1: Viết test (thêm vào cuối file)**

Thêm `use` đầu file: `App\Enums\MaintenanceTriggerType`, `App\Models\Trip`, `App\Models\VehicleMaintenanceSchedule`, `App\Services\Maintenance\MaintenanceWorkflowService`, `App\Services\Notification\DriverNotificationService`.

```php
function maintenanceService(): MaintenanceWorkflowService
{
    return app(MaintenanceWorkflowService::class);
}

test('creating a job spawns one bdsc trip in the bdsc plan', function () {
    $job = maintenanceService()->createJobWithTrip([
        'vehicle_id' => $this->vehicle->id,
        'title' => 'Sửa phanh',
        'job_type' => MaintenanceJobType::Repair->value,
        'planned_date' => today()->addDays(2)->toDateString(),
        'description' => 'Phanh kêu',
    ], [
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
    ], $this->admin->id);

    $trip = $job->trips()->sole();

    expect($job->status)->toBe(MaintenanceJobStatus::Pending)
        ->and($trip->is_bdsc)->toBeTrue()
        ->and($trip->maintenance_types)->toBe([MaintenanceType::Repair->value])
        ->and($trip->planned_at->toDateString())->toBe(today()->addDays(2)->toDateString())
        ->and($trip->end_location_id)->toBe($this->workshop->id)
        ->and(Trip::query()->bdscPlan()->whereKey($trip->id)->exists())->toBeTrue();
});

test('creating a job with a driver dispatches the trip to that driver', function () {
    $this->mock(DriverNotificationService::class)
        ->shouldReceive('sendBdscTripDispatched')->once();

    $job = maintenanceService()->createJobWithTrip([
        'vehicle_id' => $this->vehicle->id,
        'title' => 'Đăng kiểm',
        'job_type' => MaintenanceJobType::Inspection->value,
        'planned_date' => today()->toDateString(),
    ], [
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
        'driver_id' => $this->driver->id,
    ], $this->admin->id);

    $trip = $job->latestTrip;
    expect($trip->driver_id)->toBe($this->driver->id)
        ->and($trip->shift_id)->not->toBeNull();
});

test('paperwork job types are rejected without creating anything', function (MaintenanceJobType $type) {
    expect(fn () => maintenanceService()->createJobWithTrip([
        'vehicle_id' => $this->vehicle->id,
        'title' => 'Giấy tờ',
        'job_type' => $type->value,
        'planned_date' => today()->toDateString(),
    ], [], $this->admin->id))->toThrow(InvalidArgumentException::class);

    expect(VehicleMaintenanceJob::count())->toBe(0)
        ->and(Trip::count())->toBe(0);
})->with([MaintenanceJobType::Registration, MaintenanceJobType::Insurance]);

test('km schedule sets next trigger from current mileage and spawns the first job and trip', function () {
    $schedule = maintenanceService()->createScheduleWithFirstJob([
        'vehicle_id' => $this->vehicle->id,
        'name' => 'Bảo dưỡng 10.000 km',
        'job_type' => MaintenanceJobType::PeriodicMaintenance->value,
        'trigger_type' => MaintenanceTriggerType::ByKm->value,
        'km_interval' => 10000,
    ], [
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
    ], $this->admin->id);

    $job = $schedule->maintenanceJobs()->sole();

    expect((float) $schedule->km_current)->toBe(50000.0)
        ->and((float) $schedule->km_next_trigger)->toBe(60000.0)
        ->and($schedule->date_next_trigger)->toBeNull()
        ->and($schedule->last_triggered_at)->not->toBeNull()
        ->and($job->title)->toBe('Bảo dưỡng 10.000 km')
        ->and($job->trips()->count())->toBe(1);
});

test('date schedule defaults the first planned date to today plus the interval', function () {
    $schedule = maintenanceService()->createScheduleWithFirstJob([
        'vehicle_id' => $this->vehicle->id,
        'name' => 'Đăng kiểm 6 tháng',
        'job_type' => MaintenanceJobType::Inspection->value,
        'trigger_type' => MaintenanceTriggerType::Both->value,
        'km_interval' => 20000,
        'date_interval_days' => 180,
    ], [
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
    ], $this->admin->id);

    $expected = today()->addDays(180)->toDateString();

    expect($schedule->date_next_trigger->toDateString())->toBe($expected)
        ->and((float) $schedule->km_next_trigger)->toBe(70000.0)
        ->and($schedule->maintenanceJobs()->sole()->latestTrip->planned_at->toDateString())->toBe($expected);
});

test('km schedule without an interval is rejected', function () {
    expect(fn () => maintenanceService()->createScheduleWithFirstJob([
        'vehicle_id' => $this->vehicle->id,
        'name' => 'Thiếu km',
        'job_type' => MaintenanceJobType::Repair->value,
        'trigger_type' => MaintenanceTriggerType::ByKm->value,
    ], [], $this->admin->id))->toThrow(InvalidArgumentException::class);

    expect(VehicleMaintenanceSchedule::count())->toBe(0);
});
```

- [ ] **Step 2: Chạy, xác nhận FAIL**

Run: `php artisan test --compact tests/Feature/MaintenanceWorkflowTest.php`
Expected: FAIL — `Class "App\Services\Maintenance\MaintenanceWorkflowService" not found`.

- [ ] **Step 3: Viết service**

Run: `php artisan make:class Services/Maintenance/MaintenanceWorkflowService --no-interaction`, nội dung:

```php
<?php

namespace App\Services\Maintenance;

use App\Enums\MaintenanceJobStatus;
use App\Enums\MaintenanceJobType;
use App\Enums\MaintenanceTriggerType;
use App\Filament\Resources\Trips\Actions\CreateBdscTripAction;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceJob;
use App\Models\VehicleMaintenanceSchedule;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Nối Lịch bảo dưỡng → Công việc bảo dưỡng → Chuyến BDSC.
 */
class MaintenanceWorkflowService
{
    /**
     * @param  array{vehicle_id: int, title: string, job_type: string|MaintenanceJobType, priority?: string|null, planned_date: string|CarbonInterface, estimated_cost?: int|null, garage?: string|null, description?: string|null, schedule_id?: int|null}  $jobData
     * @param  array{start_location_id?: int|null, end_location_id?: int|null, driver_id?: int|null}  $tripData
     */
    public function createJobWithTrip(array $jobData, array $tripData, int $userId): VehicleMaintenanceJob
    {
        $jobType = $jobData['job_type'] instanceof MaintenanceJobType
            ? $jobData['job_type']
            : MaintenanceJobType::from($jobData['job_type']);

        $tripType = $jobType->tripMaintenanceType();
        if ($tripType === null) {
            throw new InvalidArgumentException("Loại \"{$jobType->getLabel()}\" không cần đưa xe đi nên không tạo chuyến BDSC.");
        }

        return DB::transaction(function () use ($jobData, $tripData, $jobType, $tripType, $userId): VehicleMaintenanceJob {
            $job = VehicleMaintenanceJob::query()->create([
                'vehicle_id' => $jobData['vehicle_id'],
                'title' => $jobData['title'],
                'job_type' => $jobType,
                'priority' => filled($jobData['priority'] ?? null) ? $jobData['priority'] : 'medium',
                'planned_date' => $jobData['planned_date'],
                'estimated_cost' => $jobData['estimated_cost'] ?? null,
                'garage' => $jobData['garage'] ?? null,
                'description' => $jobData['description'] ?? null,
                'schedule_id' => $jobData['schedule_id'] ?? null,
                'status' => MaintenanceJobStatus::Pending,
                'created_by' => $userId,
            ]);

            CreateBdscTripAction::createBdscTrip([
                'maintenance_types' => [$tripType->value],
                'vehicle_id' => $job->vehicle_id,
                'driver_id' => $tripData['driver_id'] ?? null,
                'start_location_id' => $tripData['start_location_id'] ?? null,
                'end_location_id' => $tripData['end_location_id'] ?? null,
                'planned_at' => $job->planned_date->copy()->setTimeFrom(now()),
                'note' => trim($job->title."\n".($job->description ?? '')),
                'maintenance_job_id' => $job->id,
            ], $userId);

            return $job;
        });
    }

    /**
     * @param  array{vehicle_id: int, name: string, job_type: string|MaintenanceJobType, priority?: string|null, trigger_type: string|MaintenanceTriggerType, km_interval?: int|null, date_interval_days?: int|null, is_mandatory?: bool, garage?: string|null, estimated_cost?: int|null, description?: string|null}  $scheduleData
     * @param  array{start_location_id?: int|null, end_location_id?: int|null, driver_id?: int|null, first_planned_date?: string|null}  $tripData
     */
    public function createScheduleWithFirstJob(array $scheduleData, array $tripData, int $userId): VehicleMaintenanceSchedule
    {
        $trigger = $scheduleData['trigger_type'] instanceof MaintenanceTriggerType
            ? $scheduleData['trigger_type']
            : MaintenanceTriggerType::from($scheduleData['trigger_type']);

        $kmInterval = (int) ($scheduleData['km_interval'] ?? 0);
        $dayInterval = (int) ($scheduleData['date_interval_days'] ?? 0);

        if ($trigger->usesKm() && $kmInterval <= 0) {
            throw new InvalidArgumentException('Lịch theo km cần nhập số km định kỳ.');
        }
        if ($trigger->usesDate() && $dayInterval <= 0) {
            throw new InvalidArgumentException('Lịch theo ngày cần nhập số ngày định kỳ.');
        }

        $firstDate = filled($tripData['first_planned_date'] ?? null)
            ? Carbon::parse($tripData['first_planned_date'])->startOfDay()
            : today()->addDays($trigger->usesDate() ? $dayInterval : 0);

        return DB::transaction(function () use ($scheduleData, $tripData, $trigger, $kmInterval, $dayInterval, $firstDate, $userId): VehicleMaintenanceSchedule {
            $vehicle = Vehicle::query()->findOrFail($scheduleData['vehicle_id']);
            $currentKm = (float) ($vehicle->current_mileage ?? 0);

            $schedule = VehicleMaintenanceSchedule::query()->create([
                'vehicle_id' => $vehicle->id,
                'name' => $scheduleData['name'],
                'job_type' => $scheduleData['job_type'],
                'priority' => filled($scheduleData['priority'] ?? null) ? $scheduleData['priority'] : 'medium',
                'description' => $scheduleData['description'] ?? null,
                'trigger_type' => $trigger,
                'km_interval' => $trigger->usesKm() ? $kmInterval : null,
                'km_current' => $currentKm,
                'km_next_trigger' => $trigger->usesKm() ? $currentKm + $kmInterval : null,
                'date_interval_days' => $trigger->usesDate() ? $dayInterval : null,
                'date_next_trigger' => $trigger->usesDate() ? $firstDate->toDateString() : null,
                'estimated_cost' => $scheduleData['estimated_cost'] ?? null,
                'garage' => $scheduleData['garage'] ?? null,
                'is_mandatory' => (bool) ($scheduleData['is_mandatory'] ?? false),
                'auto_create_job' => true,
                'is_active' => true,
                'created_by' => $userId,
            ]);

            $this->spawnJobForSchedule($schedule, $tripData, $firstDate, $userId);

            return $schedule->refresh();
        });
    }

    /**
     * Mốc kế tiếp tính từ lần làm (km + ngày).
     *
     * @return array{km_next_trigger: float|null, date_next_trigger: string|null}
     */
    public function nextTriggers(VehicleMaintenanceSchedule $schedule, float $km, CarbonInterface $from): array
    {
        return [
            'km_next_trigger' => $schedule->trigger_type->usesKm() ? $km + (int) $schedule->km_interval : null,
            'date_next_trigger' => $schedule->trigger_type->usesDate()
                ? $from->copy()->addDays((int) $schedule->date_interval_days)->toDateString()
                : null,
        ];
    }

    /**
     * Sinh Job + chuyến cho lần kế tiếp của Lịch; null nếu Lịch còn Job mở (chống sinh trùng).
     *
     * @param  array{start_location_id?: int|null, end_location_id?: int|null, driver_id?: int|null}  $tripData
     */
    public function spawnJobForSchedule(VehicleMaintenanceSchedule $schedule, array $tripData, CarbonInterface $plannedDate, int $userId): ?VehicleMaintenanceJob
    {
        $hasOpenJob = $schedule->maintenanceJobs()
            ->whereIn('status', MaintenanceJobStatus::openStatuses())
            ->exists();

        if ($hasOpenJob) {
            return null;
        }

        $job = $this->createJobWithTrip([
            'vehicle_id' => $schedule->vehicle_id,
            'title' => $schedule->name,
            'job_type' => $schedule->job_type,
            'priority' => $schedule->priority?->value,
            'planned_date' => $plannedDate->toDateString(),
            'estimated_cost' => $schedule->estimated_cost,
            'garage' => $schedule->garage,
            'description' => $schedule->description,
            'schedule_id' => $schedule->id,
        ], $tripData, $userId);

        $schedule->update(['last_triggered_at' => now()]);

        return $job;
    }
}
```

Ghi chú: `whereIn` nhận enum backed — Laravel 12 tự lấy `->value`. Nếu test báo lỗi binding, đổi thành `array_map(fn ($s) => $s->value, MaintenanceJobStatus::openStatuses())`.

- [ ] **Step 4: Chạy, xác nhận PASS**

Run: `php artisan test --compact tests/Feature/MaintenanceWorkflowTest.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
vendor/bin/pint --dirty --format agent
git add app/Services/Maintenance tests/Feature/MaintenanceWorkflowTest.php
git commit -m "feat: create maintenance jobs and schedules together with bdsc trips"
```

---

### Task 3: Đồng bộ trạng thái Job theo chuyến (`TripObserver`)

**Files:**
- Modify: `app/Observers/TripObserver.php` (`updated()`)
- Test: `tests/Feature/MaintenanceWorkflowTest.php`

**Interfaces:**
- Consumes: `Trip::maintenanceJob()`, `VehicleMaintenanceJob::isOpen()`, `MaintenanceWorkflowService::createJobWithTrip()`.
- Produces: hành vi — chuyến rời `pending` (trừ `cancelled`) → Job `in_progress`; chuyến `cancelled` → Job `pending`; Job đã `completed` / `cancelled` không bị đổi.

- [ ] **Step 1: Viết test**

Thêm `use App\Enums\TripStatus;`.

```php
function makeRepairJob(): VehicleMaintenanceJob
{
    return maintenanceService()->createJobWithTrip([
        'vehicle_id' => test()->vehicle->id,
        'title' => 'Sửa điều hòa',
        'job_type' => MaintenanceJobType::Repair->value,
        'planned_date' => today()->toDateString(),
    ], [
        'start_location_id' => test()->startLoc->id,
        'end_location_id' => test()->workshop->id,
    ], test()->admin->id);
}

test('job follows its trip: started → in progress, completed → still in progress', function () {
    $job = makeRepairJob();
    $trip = $job->latestTrip;

    $trip->update(['status' => TripStatus::Started]);
    expect($job->fresh()->status)->toBe(MaintenanceJobStatus::InProgress);

    $trip->update(['status' => TripStatus::Completed]);
    expect($job->fresh()->status)->toBe(MaintenanceJobStatus::InProgress);
});

test('cancelling the trip puts the job back to pending', function () {
    $job = makeRepairJob();
    $trip = $job->latestTrip;
    $trip->update(['status' => TripStatus::Started]);

    $trip->update(['status' => TripStatus::Cancelled, 'cancelled_at' => now()]);

    expect($job->fresh()->status)->toBe(MaintenanceJobStatus::Pending);
});

test('a completed job is not touched by later trip changes', function () {
    $job = makeRepairJob();
    $job->update(['status' => MaintenanceJobStatus::Completed, 'completed_at' => now()]);

    $job->latestTrip->update(['status' => TripStatus::Cancelled, 'cancelled_at' => now()]);

    expect($job->fresh()->status)->toBe(MaintenanceJobStatus::Completed);
});

test('bdsc trips without a job are unaffected', function () {
    $trip = CreateBdscTripAction::createBdscTrip([
        'maintenance_types' => [MaintenanceType::Repair->value],
        'vehicle_id' => $this->vehicle->id,
    ], $this->admin->id);

    $trip->update(['status' => TripStatus::Started]);

    expect(VehicleMaintenanceJob::count())->toBe(0);
});
```

- [ ] **Step 2: Chạy, xác nhận FAIL**

Run: `php artisan test --compact tests/Feature/MaintenanceWorkflowTest.php --filter="job follows|cancelling the trip"`
Expected: FAIL — status vẫn `Pending`.

- [ ] **Step 3: Sửa observer**

Thêm `use App\Enums\MaintenanceJobStatus;`. Trong `updated(Trip $trip)` thêm ngay sau `$this->broadcastTripChange($trip, 'updated');`:

```php
$this->syncMaintenanceJobStatus($trip);
```

Thêm method private:

```php
/**
 * Chuyến BDSC gắn Job: chạy → Job đang thực hiện; huỷ → Job chờ thực hiện. Tới xưởng (Completed) chưa phải xong việc.
 */
private function syncMaintenanceJobStatus(Trip $trip): void
{
    if ($trip->maintenance_job_id === null || ! $trip->wasChanged('status')) {
        return;
    }

    $job = $trip->maintenanceJob;
    if ($job === null || ! $job->isOpen()) {
        return;
    }

    $target = match ($trip->status) {
        TripStatus::Pending => null,
        TripStatus::Cancelled => MaintenanceJobStatus::Pending,
        default => MaintenanceJobStatus::InProgress,
    };

    if ($target !== null && $job->status !== $target) {
        $job->update(['status' => $target]);
    }
}
```

- [ ] **Step 4: Chạy, xác nhận PASS (gồm luồng thật qua API)**

Run: `php artisan test --compact tests/Feature/MaintenanceWorkflowTest.php tests/Feature/BdscTripWorkflowTest.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
vendor/bin/pint --dirty --format agent
git add app/Observers/TripObserver.php tests/Feature/MaintenanceWorkflowTest.php
git commit -m "feat: sync maintenance job status with its bdsc trip"
```

---

### Task 4: Hoàn thành Job → Lịch đặt lại mốc và sinh lần kế tiếp

**Files:**
- Modify: `app/Services/Maintenance/MaintenanceWorkflowService.php`
- Test: `tests/Feature/MaintenanceWorkflowTest.php`

**Interfaces:**
- Consumes: `nextTriggers()`, `spawnJobForSchedule()`, `VehicleMaintenanceJob::latestTrip()`.
- Produces: `completeJob(VehicleMaintenanceJob $job, array $data, int $userId): VehicleMaintenanceJob`
  - `$data`: `array{completed_at?: string|null, km_at_service?: float|int|string|null, actual_cost?: int|null, garage?: string|null, technician?: string|null, notes?: string|null}`
  - Gọi hai lần → lần hai không đổi gì, không sinh trùng.

- [ ] **Step 1: Viết test**

```php
test('completing a standalone job records cost and km without spawning anything', function () {
    $job = makeRepairJob();

    maintenanceService()->completeJob($job, [
        'completed_at' => today()->toDateString(),
        'km_at_service' => 50120,
        'actual_cost' => 3500000,
        'garage' => 'Garage Hà Nội',
        'technician' => 'Anh Tùng',
    ], $this->admin->id);

    $job->refresh();
    expect($job->status)->toBe(MaintenanceJobStatus::Completed)
        ->and($job->completed_at)->not->toBeNull()
        ->and((float) $job->km_at_service)->toBe(50120.0)
        ->and($job->actual_cost)->toBe(3500000)
        ->and(VehicleMaintenanceJob::count())->toBe(1)
        ->and(Trip::count())->toBe(1);
});

test('completing a scheduled job resets the schedule and spawns exactly one next job and trip', function () {
    $schedule = maintenanceService()->createScheduleWithFirstJob([
        'vehicle_id' => $this->vehicle->id,
        'name' => 'Bảo dưỡng định kỳ',
        'job_type' => MaintenanceJobType::PeriodicMaintenance->value,
        'trigger_type' => MaintenanceTriggerType::Both->value,
        'km_interval' => 10000,
        'date_interval_days' => 90,
    ], [
        'start_location_id' => $this->startLoc->id,
        'end_location_id' => $this->workshop->id,
        'first_planned_date' => today()->toDateString(),
    ], $this->admin->id);

    $first = $schedule->maintenanceJobs()->sole();
    $completedOn = today()->addDays(3);

    maintenanceService()->completeJob($first, [
        'completed_at' => $completedOn->toDateString(),
        'km_at_service' => 51000,
    ], $this->admin->id);
    maintenanceService()->completeJob($first->fresh(), [
        'completed_at' => $completedOn->toDateString(),
        'km_at_service' => 51000,
    ], $this->admin->id);

    $schedule->refresh();
    $next = $schedule->maintenanceJobs()->whereKeyNot($first->id)->sole();
    $nextDate = $completedOn->copy()->addDays(90)->toDateString();

    expect($schedule->last_service_date->toDateString())->toBe($completedOn->toDateString())
        ->and((float) $schedule->km_current)->toBe(51000.0)
        ->and((float) $schedule->km_next_trigger)->toBe(61000.0)
        ->and($schedule->date_next_trigger->toDateString())->toBe($nextDate)
        ->and($first->fresh()->next_service_date->toDateString())->toBe($nextDate)
        ->and($next->status)->toBe(MaintenanceJobStatus::Pending)
        ->and($next->latestTrip->planned_at->toDateString())->toBe($nextDate)
        ->and($next->latestTrip->end_location_id)->toBe($this->workshop->id)
        ->and($next->latestTrip->driver_id)->toBeNull();
});
```

- [ ] **Step 2: Chạy, xác nhận FAIL**

Run: `php artisan test --compact tests/Feature/MaintenanceWorkflowTest.php --filter=completing`
Expected: FAIL — `Call to undefined method ... completeJob()`.

- [ ] **Step 3: Thêm `completeJob` vào service**

```php
/**
 * Bước 2 của Job: nhập chi phí khi xe sửa xong. Job thuộc Lịch → đặt lại mốc và sinh lần kế tiếp.
 *
 * @param  array{completed_at?: string|null, km_at_service?: float|int|string|null, actual_cost?: int|null, garage?: string|null, technician?: string|null, notes?: string|null}  $data
 */
public function completeJob(VehicleMaintenanceJob $job, array $data, int $userId): VehicleMaintenanceJob
{
    return DB::transaction(function () use ($job, $data, $userId): VehicleMaintenanceJob {
        $job = VehicleMaintenanceJob::query()->lockForUpdate()->findOrFail($job->id);

        if ($job->status === MaintenanceJobStatus::Completed) {
            return $job;
        }

        $completedAt = filled($data['completed_at'] ?? null)
            ? Carbon::parse($data['completed_at'])->startOfDay()
            : today();
        $km = filled($data['km_at_service'] ?? null) ? (float) $data['km_at_service'] : null;

        $job->update([
            'status' => MaintenanceJobStatus::Completed,
            'completed_at' => $completedAt,
            'km_at_service' => $km,
            'actual_cost' => $data['actual_cost'] ?? $job->actual_cost,
            'garage' => $data['garage'] ?? $job->garage,
            'technician' => $data['technician'] ?? $job->technician,
            'notes' => $data['notes'] ?? $job->notes,
        ]);

        $schedule = $job->schedule;
        if ($schedule === null || ! $schedule->is_active) {
            return $job;
        }

        $baseKm = $km ?? (float) ($schedule->vehicle?->current_mileage ?? 0);
        $next = $this->nextTriggers($schedule, $baseKm, $completedAt);

        $schedule->update([
            'last_service_date' => $completedAt->toDateString(),
            'km_current' => $baseKm,
            ...$next,
        ]);
        $job->update(['next_service_date' => $next['date_next_trigger']]);

        $lastTrip = $job->latestTrip;
        // ponytail: lịch chỉ theo km thì chưa biết ngày đến hạn → chuyến kế tiếp lấy ngày hoàn thành; cảnh báo km hằng ngày làm ở đợt sau.
        $plannedDate = $next['date_next_trigger'] !== null ? Carbon::parse($next['date_next_trigger']) : $completedAt;

        $this->spawnJobForSchedule($schedule->refresh(), [
            'start_location_id' => $lastTrip?->start_location_id,
            'end_location_id' => $lastTrip?->end_location_id,
        ], $plannedDate, $userId);

        return $job->refresh();
    });
}
```

Lưu ý: `VehicleMaintenanceJob::schedule()` suy ra khoá ngoại `schedule_id` từ tên method — đúng cột, không cần sửa.

- [ ] **Step 4: Chạy, xác nhận PASS**

Run: `php artisan test --compact tests/Feature/MaintenanceWorkflowTest.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
vendor/bin/pint --dirty --format agent
git add app/Services/Maintenance tests/Feature/MaintenanceWorkflowTest.php
git commit -m "feat: complete maintenance job and roll schedule to next occurrence"
```

---

### Task 5: Hai action trên tab Kế hoạch BDSC

**Files:**
- Modify: `app/Filament/Resources/Trips/Actions/CreateBdscTripAction.php` (tách field)
- Create: `app/Filament/Resources/Trips/Actions/CreateMaintenanceJobAction.php`
- Create: `app/Filament/Resources/Trips/Actions/CreateMaintenanceScheduleAction.php`
- Modify: `app/Filament/Pages/VehicleDispatchBoard.php` (cạnh `openCreateBdscTrip` ~dòng 292; `getBdscPlanTrips` thêm eager load)
- Modify: `resources/views/filament/pages/vehicle-dispatch-board.blade.php` (nút ~dòng 126–136; ô "Loại hình BDSC" ~dòng 164–170)
- Test: `tests/Feature/MaintenanceWorkflowTest.php`

**Interfaces:**
- Consumes: `MaintenanceWorkflowService::createJobWithTrip()`, `createScheduleWithFirstJob()`, `MaintenanceJobType::tripOptions()`, `MaintenanceTriggerType::usesKm()/usesDate()`.
- Produces:
  - `CreateBdscTripAction::bdscLocationFields(): array` (Select `start_location_id`, `end_location_id`), `CreateBdscTripAction::bdscAssignmentFields(): array` (VehiclePicker `vehicle_id`, DriverPicker `driver_id`) — public static.
  - `CreateMaintenanceJobAction::make(string $name = 'create_maintenance_job'): Action`
  - `CreateMaintenanceScheduleAction::make(string $name = 'create_maintenance_schedule'): Action`
  - Page: `openCreateMaintenanceJob()`, `create_maintenance_jobAction()`, `openCreateMaintenanceSchedule()`, `create_maintenance_scheduleAction()`.

- [ ] **Step 1: Viết test Livewire**

Thêm `use App\Filament\Pages\VehicleDispatchBoard;`, `use Livewire\Livewire;`.

```php
test('dispatch board creates a maintenance job with its bdsc trip', function () {
    Livewire::test(VehicleDispatchBoard::class)
        ->callAction('create_maintenance_job', data: [
            'title' => 'Thay lốp',
            'job_type' => MaintenanceJobType::Repair->value,
            'priority' => Priority::High->value,
            'planned_date' => today()->toDateString(),
            'start_location_id' => $this->startLoc->id,
            'end_location_id' => $this->workshop->id,
            'vehicle_id' => $this->vehicle->id,
        ])
        ->assertHasNoActionErrors();

    $job = VehicleMaintenanceJob::query()->sole();
    expect($job->title)->toBe('Thay lốp')
        ->and($job->latestTrip)->not->toBeNull()
        ->and($job->latestTrip->vehicle_id)->toBe($this->vehicle->id);
});

test('dispatch board creates a maintenance schedule with its first job and trip', function () {
    Livewire::test(VehicleDispatchBoard::class)
        ->callAction('create_maintenance_schedule', data: [
            'name' => 'Bảo dưỡng 10.000 km',
            'job_type' => MaintenanceJobType::PeriodicMaintenance->value,
            'priority' => Priority::Medium->value,
            'trigger_type' => MaintenanceTriggerType::ByKm->value,
            'km_interval' => 10000,
            'start_location_id' => $this->startLoc->id,
            'end_location_id' => $this->workshop->id,
            'vehicle_id' => $this->vehicle->id,
        ])
        ->assertHasNoActionErrors();

    $schedule = VehicleMaintenanceSchedule::query()->sole();
    expect((float) $schedule->km_next_trigger)->toBe(60000.0)
        ->and($schedule->maintenanceJobs()->sole()->latestTrip)->not->toBeNull();
});
```

Kiểm tra quyền dùng `Gate::before` nên không test ẩn nút ở đây; quyền đặt bằng `->authorize()` giống `CreateBdscTripAction`.

- [ ] **Step 2: Chạy, xác nhận FAIL**

Run: `php artisan test --compact tests/Feature/MaintenanceWorkflowTest.php --filter="dispatch board"`
Expected: FAIL — action `create_maintenance_job` không tồn tại.

- [ ] **Step 3: Tách field trong `CreateBdscTripAction`**

Chuyển 2 `Select` (`start_location_id`, `end_location_id`) vào:

```php
/**
 * @return array<int, Select>
 */
public static function bdscLocationFields(): array
{
    return [
        Select::make('start_location_id') /* giữ nguyên chuỗi ->label()->options()->searchable()->native(false)->required() hiện có */,
        Select::make('end_location_id') /* giữ nguyên, kể cả createOptionForm / createOptionUsing */,
    ];
}
```

và `VehiclePicker`/`DriverPicker` vào:

```php
/**
 * @return array<int, VehiclePicker|DriverPicker>
 */
public static function bdscAssignmentFields(): array
{
    return [
        VehiclePicker::make('vehicle_id') /* giữ nguyên chuỗi hiện có */,
        DriverPicker::make('driver_id') /* giữ nguyên chuỗi hiện có */,
    ];
}
```

Là **di chuyển nguyên văn** các khối đang có trong `->schema([...])`, không đổi cấu hình. Trong tab "Thông tin BDSC" thay 2 Select bằng `...self::bdscLocationFields(),`; tab "Phân xe và lái xe" thay bằng `->schema(self::bdscAssignmentFields())`. Chạy `php artisan test --compact tests/Feature/BdscTripWorkflowTest.php` → PASS trước khi đi tiếp.

- [ ] **Step 4: `CreateMaintenanceJobAction`**

```php
<?php

namespace App\Filament\Resources\Trips\Actions;

use App\Enums\MaintenanceJobType;
use App\Enums\Priority;
use App\Models\Trip;
use App\Models\VehicleMaintenanceJob;
use App\Services\Maintenance\MaintenanceWorkflowService;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Enums\Width;
use Filament\Support\RawJs;
use Illuminate\Support\Arr;
use Throwable;

class CreateMaintenanceJobAction
{
    public static function make(string $name = 'create_maintenance_job'): Action
    {
        return Action::make($name)
            ->label('Công việc BDSC')
            ->icon('heroicon-o-clipboard-document-list')
            ->color('warning')
            ->authorize(fn (): bool => (auth()->user()?->can('create', Trip::class) ?? false)
                && (auth()->user()?->can('create', VehicleMaintenanceJob::class) ?? false))
            ->modalHeading('Tạo công việc bảo dưỡng / sửa chữa')
            ->modalDescription('Tạo công việc và chuyến BDSC đi kèm. Chưa gán lái thì chuyến nằm ở Kế hoạch BDSC.')
            ->modalWidth(Width::MaxContent)
            ->modalSubmitActionLabel('Lưu công việc')
            ->stickyModalFooter()
            ->schema([
                Tabs::make('Tabs')->tabs([
                    Tab::make('Công việc')
                        ->icon('heroicon-o-clipboard-document-list')
                        ->columns(['default' => 1, 'md' => 2])
                        ->schema([
                            TextInput::make('title')->label('Tiêu đề')->required()->maxLength(255)->columnSpanFull(),
                            Select::make('job_type')->label('Loại')->options(MaintenanceJobType::tripOptions())->native(false)->required(),
                            Select::make('priority')->label('Ưu tiên')->options(Priority::class)->default(Priority::Medium->value)->native(false)->required(),
                            DatePicker::make('planned_date')->label('Ngày dự kiến')->default(today())->native(true)->required(),
                            TextInput::make('estimated_cost')->label('Dự toán')->mask(RawJs::make('$money($input)'))->stripCharacters(',')->numeric(),
                            TextInput::make('garage')->label('Garage')->columnSpanFull(),
                            Textarea::make('description')->label('Mô tả')->rows(3)->columnSpanFull(),
                        ]),
                    Tab::make('Chuyến đi')
                        ->icon('heroicon-o-truck')
                        ->columns(['default' => 1, 'md' => 2])
                        ->schema([
                            ...CreateBdscTripAction::bdscLocationFields(),
                            ...CreateBdscTripAction::bdscAssignmentFields(),
                        ]),
                ]),
            ])
            ->action(function (array $data): void {
                try {
                    $job = app(MaintenanceWorkflowService::class)->createJobWithTrip(
                        Arr::only($data, ['vehicle_id', 'title', 'job_type', 'priority', 'planned_date', 'estimated_cost', 'garage', 'description']),
                        Arr::only($data, ['start_location_id', 'end_location_id', 'driver_id']),
                        (int) auth()->id(),
                    );

                    Notification::make()
                        ->success()
                        ->title('Đã tạo công việc bảo dưỡng')
                        ->body("Công việc #{$job->id} và chuyến BDSC #{$job->latestTrip?->trip_code}.")
                        ->send();
                } catch (Throwable $e) {
                    report($e);
                    Notification::make()->danger()->title('Lỗi khi tạo công việc')->body($e->getMessage())->send();
                }
            });
    }
}
```

- [ ] **Step 5: `CreateMaintenanceScheduleAction`**

Cùng khung như Step 4 (copy đầy đủ, đổi các điểm sau):
- `Action::make($name)` với `$name = 'create_maintenance_schedule'`, `->label('Lịch BDSC')`, `->icon('heroicon-o-calendar-days')`, `->modalHeading('Tạo lịch bảo dưỡng / sửa chữa')`, `->modalDescription('Lịch lặp lại; hệ thống tạo sẵn công việc và chuyến cho lần đến hạn kế tiếp.')`, `->modalSubmitActionLabel('Lưu lịch')`, authorize thêm `can('create', VehicleMaintenanceSchedule::class)`.
- Tab "Lịch":

```php
TextInput::make('name')->label('Tên lịch')->required()->maxLength(255)->columnSpanFull(),
Select::make('job_type')->label('Loại')->options(MaintenanceJobType::tripOptions())->native(false)->required(),
Select::make('priority')->label('Ưu tiên')->options(Priority::class)->default(Priority::Medium->value)->native(false)->required(),
Select::make('trigger_type')->label('Kích hoạt theo')->options(MaintenanceTriggerType::class)
    ->default(MaintenanceTriggerType::ByKm->value)->native(false)->live()->required(),
TextInput::make('km_interval')->label('Km định kỳ')->numeric()->minValue(1)
    ->visible(fn (Get $get): bool => self::trigger($get)?->usesKm() ?? false)
    ->required(fn (Get $get): bool => self::trigger($get)?->usesKm() ?? false),
TextInput::make('date_interval_days')->label('Số ngày định kỳ')->numeric()->minValue(1)
    ->visible(fn (Get $get): bool => self::trigger($get)?->usesDate() ?? false)
    ->required(fn (Get $get): bool => self::trigger($get)?->usesDate() ?? false),
Toggle::make('is_mandatory')->label('Bắt buộc'),
TextInput::make('garage')->label('Garage'),
TextInput::make('estimated_cost')->label('Dự toán')->mask(RawJs::make('$money($input)'))->stripCharacters(',')->numeric(),
Textarea::make('description')->label('Mô tả')->rows(3)->columnSpanFull(),
```

với helper:

```php
private static function trigger(Get $get): ?MaintenanceTriggerType
{
    $value = $get('trigger_type');

    return $value instanceof MaintenanceTriggerType ? $value : MaintenanceTriggerType::tryFrom((string) $value);
}
```

(`use Filament\Schemas\Components\Utilities\Get; use Filament\Forms\Components\Toggle; use App\Enums\MaintenanceTriggerType; use App\Models\VehicleMaintenanceSchedule;`)
- Tab "Chuyến lần đầu": `...CreateBdscTripAction::bdscLocationFields(), ...CreateBdscTripAction::bdscAssignmentFields(), DatePicker::make('first_planned_date')->label('Ngày dự kiến lần đầu')->helperText('Để trống = hôm nay + số ngày định kỳ (hoặc hôm nay nếu chỉ theo km).')->native(true)`.
- `->action()`:

```php
$schedule = app(MaintenanceWorkflowService::class)->createScheduleWithFirstJob(
    Arr::only($data, ['vehicle_id', 'name', 'job_type', 'priority', 'trigger_type', 'km_interval', 'date_interval_days', 'is_mandatory', 'garage', 'estimated_cost', 'description']),
    Arr::only($data, ['start_location_id', 'end_location_id', 'driver_id', 'first_planned_date']),
    (int) auth()->id(),
);
// Notification success: "Đã tạo lịch \"{$schedule->name}\" và chuyến BDSC cho lần đầu."
```

- [ ] **Step 6: Gắn vào page và view**

`VehicleDispatchBoard.php` — thêm `use` 2 action mới, đặt sau `create_bdsc_tripAction()`:

```php
public function openCreateMaintenanceJob(): void
{
    $this->mountAction('create_maintenance_job');
}

public function create_maintenance_jobAction(): Action
{
    return CreateMaintenanceJobAction::make('create_maintenance_job')
        ->after(fn () => $this->dataVersion++);
}

public function openCreateMaintenanceSchedule(): void
{
    $this->mountAction('create_maintenance_schedule');
}

public function create_maintenance_scheduleAction(): Action
{
    return CreateMaintenanceScheduleAction::make('create_maintenance_schedule')
        ->after(fn () => $this->dataVersion++);
}
```

`getBdscPlanTrips()` — eager load thêm `'maintenanceJob.schedule'`.

Blade — bọc nút cũ trong `<div class="flex flex-wrap gap-2">` và thêm sau nó (cùng class nút amber, đổi `wire:click`, icon, chữ):

```blade
@if (auth()->user()?->can('create', \App\Models\VehicleMaintenanceJob::class))
    <button type="button" wire:click="openCreateMaintenanceJob"
        class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3.5 py-2 text-xs font-bold text-amber-700 ring-1 ring-amber-300 shadow-xs hover:bg-amber-50 transition cursor-pointer dark:bg-gray-900 dark:text-amber-300 dark:ring-amber-700">
        <x-filament::icon icon="heroicon-m-clipboard-document-list" class="h-4 w-4" />
        <span>Công việc BDSC</span>
    </button>
@endif
@if (auth()->user()?->can('create', \App\Models\VehicleMaintenanceSchedule::class))
    <button type="button" wire:click="openCreateMaintenanceSchedule"
        class="inline-flex items-center gap-1.5 rounded-lg bg-white px-3.5 py-2 text-xs font-bold text-amber-700 ring-1 ring-amber-300 shadow-xs hover:bg-amber-50 transition cursor-pointer dark:bg-gray-900 dark:text-amber-300 dark:ring-amber-700">
        <x-filament::icon icon="heroicon-m-calendar-days" class="h-4 w-4" />
        <span>Lịch BDSC</span>
    </button>
@endif
```

Ô "Loại hình BDSC" — ngay sau `@endforeach` trong `<div class="flex flex-wrap gap-1">`:

```blade
@if ($planTrip->maintenanceJob)
    <span class="inline-flex items-center rounded-md bg-sky-100 px-2 py-0.5 text-[11px] font-semibold text-sky-800 dark:bg-sky-900/50 dark:text-sky-200">
        @if ($planTrip->maintenanceJob->schedule)
            Lịch: {{ $planTrip->maintenanceJob->schedule->name }}
            @if ($planTrip->maintenanceJob->schedule->km_next_trigger)
                · ~{{ number_format((float) $planTrip->maintenanceJob->schedule->km_next_trigger, 0, ',', '.') }} km
            @endif
        @else
            Công việc #{{ $planTrip->maintenanceJob->id }}
        @endif
    </span>
@endif
```

- [ ] **Step 7: Chạy, xác nhận PASS**

Run: `php artisan test --compact tests/Feature/MaintenanceWorkflowTest.php tests/Feature/BdscTripWorkflowTest.php tests/Feature/VehicleDispatchBoardTest.php`
Expected: PASS.

- [ ] **Step 8: Commit**

```bash
vendor/bin/pint --dirty --format agent
git add app/Filament/Resources/Trips/Actions app/Filament/Pages/VehicleDispatchBoard.php resources/views/filament/pages/vehicle-dispatch-board.blade.php tests/Feature/MaintenanceWorkflowTest.php
git commit -m "feat: create maintenance jobs and schedules from the bdsc plan tab"
```

---

### Task 6: Action "Hoàn thành BDSC" và cột "Chuyến" ở bảng Công việc

**Files:**
- Create: `app/Filament/Resources/VehicleMaintenanceJobs/Actions/CompleteMaintenanceJobAction.php`
- Modify: `app/Filament/Resources/VehicleMaintenanceJobs/Tables/VehicleMaintenanceJobsTable.php` (`->columns([...])`, `->recordActions([...])` ~dòng 95)
- Test: `tests/Feature/MaintenanceWorkflowTest.php`

**Interfaces:**
- Consumes: `MaintenanceWorkflowService::completeJob()`, `nextTriggers()`, `VehicleMaintenanceJob::isOpen()`, `latestTrip()`, `TripResource::getEditTripUrl(Trip $trip): string`.
- Produces: `CompleteMaintenanceJobAction::make(string $name = 'complete_maintenance_job'): Action` (record action).

- [ ] **Step 1: Viết test**

Thêm `use App\Filament\Resources\VehicleMaintenanceJobs\Pages\ListVehicleMaintenanceJobs;`.

```php
test('complete action is visible only for open jobs and completes the job', function () {
    $open = makeRepairJob();
    $done = makeRepairJob();
    $done->update(['status' => MaintenanceJobStatus::Completed, 'completed_at' => now()]);

    Livewire::test(ListVehicleMaintenanceJobs::class)
        ->assertTableActionVisible('complete_maintenance_job', $open)
        ->assertTableActionHidden('complete_maintenance_job', $done)
        ->callTableAction('complete_maintenance_job', $open, data: [
            'completed_at' => today()->toDateString(),
            'km_at_service' => 50200,
            'actual_cost' => 1200000,
        ])
        ->assertHasNoTableActionErrors();

    expect($open->fresh()->status)->toBe(MaintenanceJobStatus::Completed)
        ->and($open->fresh()->actual_cost)->toBe(1200000);
});
```

- [ ] **Step 2: Chạy, xác nhận FAIL**

Run: `php artisan test --compact tests/Feature/MaintenanceWorkflowTest.php --filter="complete action"`
Expected: FAIL — action `complete_maintenance_job` không tồn tại.

- [ ] **Step 3: Viết action**

```php
<?php

namespace App\Filament\Resources\VehicleMaintenanceJobs\Actions;

use App\Models\VehicleMaintenanceJob;
use App\Services\Maintenance\MaintenanceWorkflowService;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\RawJs;
use Illuminate\Support\Carbon;
use Throwable;

class CompleteMaintenanceJobAction
{
    public static function make(string $name = 'complete_maintenance_job'): Action
    {
        return Action::make($name)
            ->label('Hoàn thành BDSC')
            ->icon('heroicon-o-check-badge')
            ->color('success')
            ->visible(fn (VehicleMaintenanceJob $record): bool => $record->isOpen())
            ->authorize(fn (VehicleMaintenanceJob $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->modalHeading(fn (VehicleMaintenanceJob $record): string => "Hoàn thành: {$record->title}")
            ->modalSubmitActionLabel('Xác nhận hoàn thành')
            ->fillForm(fn (VehicleMaintenanceJob $record): array => [
                'completed_at' => today()->toDateString(),
                'km_at_service' => $record->latestTrip?->end_km ?? $record->vehicle?->current_mileage,
                'garage' => $record->garage,
            ])
            ->schema([
                DatePicker::make('completed_at')->label('Ngày hoàn thành')->native(true)->required(),
                TextInput::make('km_at_service')->label('Km lúc làm')->numeric()->required(),
                TextInput::make('actual_cost')->label('Chi phí thực tế')->mask(RawJs::make('$money($input)'))->stripCharacters(',')->numeric(),
                TextInput::make('garage')->label('Garage'),
                TextInput::make('technician')->label('Kỹ thuật viên'),
                Textarea::make('notes')->label('Ghi chú')->rows(2),
                Placeholder::make('next_occurrence')
                    ->label('Lần kế tiếp')
                    ->visible(fn (VehicleMaintenanceJob $record): bool => $record->schedule?->is_active ?? false)
                    ->content(function (VehicleMaintenanceJob $record, $get): string {
                        $next = app(MaintenanceWorkflowService::class)->nextTriggers(
                            $record->schedule,
                            (float) ($get('km_at_service') ?: 0),
                            Carbon::parse($get('completed_at') ?: today()),
                        );
                        $parts = array_filter([
                            $next['km_next_trigger'] !== null ? '~'.number_format($next['km_next_trigger'], 0, ',', '.').' km' : null,
                            $next['date_next_trigger'] !== null ? Carbon::parse($next['date_next_trigger'])->format('d/m/Y') : null,
                        ]);

                        return implode(' / ', $parts).' — sẽ tự tạo công việc và chuyến BDSC';
                    }),
            ])
            ->action(function (VehicleMaintenanceJob $record, array $data): void {
                try {
                    app(MaintenanceWorkflowService::class)->completeJob($record, $data, (int) auth()->id());
                    Notification::make()->success()->title('Đã hoàn thành công việc bảo dưỡng')->send();
                } catch (Throwable $e) {
                    report($e);
                    Notification::make()->danger()->title('Lỗi khi hoàn thành')->body($e->getMessage())->send();
                }
            });
    }
}
```

- [ ] **Step 4: Gắn vào bảng**

`VehicleMaintenanceJobsTable.php` — thêm `use` action, `App\Filament\Resources\Trips\TripResource`; cột sau `title`:

```php
TextColumn::make('latestTrip.trip_code')
    ->label('Chuyến')
    ->placeholder('—')
    ->url(fn (VehicleMaintenanceJob $record): ?string => $record->latestTrip
        ? TripResource::getEditTripUrl($record->latestTrip)
        : null),
```

(`use App\Models\VehicleMaintenanceJob;`). `->recordActions([...])`: thêm `CompleteMaintenanceJobAction::make(),` trước `EditAction::make()`.

- [ ] **Step 5: Chạy, xác nhận PASS**

Run: `php artisan test --compact tests/Feature/MaintenanceWorkflowTest.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
vendor/bin/pint --dirty --format agent
git add app/Filament/Resources/VehicleMaintenanceJobs tests/Feature/MaintenanceWorkflowTest.php
git commit -m "feat: add complete bdsc action and trip column to maintenance jobs"
```

---

### Task 7: Kiểm tra cuối

- [ ] **Step 1:** `php artisan test --compact tests/Feature/MaintenanceWorkflowTest.php tests/Feature/BdscTripWorkflowTest.php tests/Feature/VehicleDispatchBoardTest.php tests/Feature/DispatchPlanTableTest.php` → PASS.
- [ ] **Step 2:** Mở `/app/vehicle-dispatch-board?activeTab=bdsc_plan` trên máy local, tạo 1 công việc và 1 lịch, xác nhận 2 dòng mới có nhãn "Công việc #…" / "Lịch: …"; mở `/app/vehicle-maintenance-jobs`, bấm "Hoàn thành BDSC" trên Job của lịch → có Job + chuyến kế tiếp.
- [ ] **Step 3:** Nhờ người dùng chạy full suite `php artisan test --compact`.
