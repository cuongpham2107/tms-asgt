<?php

use App\Http\Middleware\LogDriverApiErrors;
use App\Models\DatabaseNotification;
use App\Models\VehicleGpsLog;
use App\Services\Gps\EupGpsService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Nơi duy nhất gọi API EUP: lưu vị trí hiện tại + lộ trình. Mọi nơi khác đọc từ DB.
Schedule::call(fn () => app(EupGpsService::class)->sync())
    ->name('sync-eup-gps')
    ->everyThirtySeconds()
    ->withoutOverlapping(1);

Schedule::command('vehicles:snapshot-monthly-km')
    ->monthlyOn(23, '12:00')
    ->name('snapshot-monthly-vehicle-km');

// Cập nhật bản tạm tính của kỳ KM over đang chạy mỗi ngày, để trang "Chốt KM over" luôn có kỳ hiện tại
// (job chốt 12:00 ngày 23 chỉ ghi kỳ vừa kết thúc nên kỳ mới sẽ trống). Bản tạm bị job chốt ghi đè khi hết kỳ.
Schedule::command('vehicles:record-km-cycle')
    ->dailyAt('12:10')
    ->name('record-vehicle-km-cycle')
    ->withoutOverlapping();

// Mỗi 30 phút quét ca đang mở: ca đã quá mốc kết thúc và không còn đơn làm dở thì tự động thoát ca.
Schedule::command('shifts:auto-end')
    ->everyThirtyMinutes()
    ->name('auto-end-driver-shifts')
    ->withoutOverlapping();

// Cuối ngày rà km nhập sai, báo Quản lý điều phối và Phó TP Vận Tải (mỗi lỗi một thông báo có nút "Sửa chuyến").
// Tính sẵn Bảng thống kê chuyến cho các nút ngày; cache sống 3 phút nên luôn có sẵn khi bấm.
Schedule::command('trip-stats:warm-cache')
    ->everyTwoMinutes()
    ->name('warm-trip-statistics-cache')
    ->withoutOverlapping()
    ->runInBackground();

Schedule::command('trips:audit-km')
    ->dailyAt('23:30')
    ->name('audit-trip-km')
    ->withoutOverlapping();

Schedule::command('model:prune', ['--model' => [VehicleGpsLog::class]])
    ->daily()
    ->name('prune-vehicle-gps-logs');

Schedule::command('model:prune', ['--model' => [DatabaseNotification::class]])
    ->hourly()
    ->name('prune-database-notifications');

Schedule::command('exports:prune-trip-excel')
    ->dailyAt('03:00')
    ->name('prune-trip-excel-exports')
    ->withoutOverlapping();

Schedule::command('db:backup --keep=3')
    ->dailyAt('01:00')
    ->name('daily-database-backup')
    ->withoutOverlapping();

// Dọn Nhật ký hoạt động hàng tháng cho nhẹ database: giữ ACTIVITYLOG_KEEP_DAYS ngày (mặc định 90),
// riêng log lỗi API của App tài xế chỉ giữ 30 ngày.
Schedule::command('activitylog:clean', ['--force' => true])
    ->monthlyOn(1, '02:00')
    ->name('clean-activity-log')
    ->withoutOverlapping();

Schedule::command('activitylog:clean', [LogDriverApiErrors::LOG_NAME, '--days' => 30, '--force' => true])
    ->monthlyOn(1, '02:10')
    ->name('clean-driver-api-error-log')
    ->withoutOverlapping();
