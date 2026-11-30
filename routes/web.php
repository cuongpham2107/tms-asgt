<?php

use App\Http\Controllers\PublicTripTrackingController;
use App\Http\Controllers\PublicVehicleTrackingController;
use App\Http\Controllers\TripExcelExportDownloadController;
use App\Http\Controllers\TripPhotoDownloadController;
use App\Http\Middleware\ValidateTrackingSignature;
use Illuminate\Support\Facades\Route;

// Trang theo dõi lộ trình công khai cho khách hàng (URL có chữ ký + hạn dùng)
Route::middleware([ValidateTrackingSignature::class, 'throttle:120,1'])->prefix('theo-doi/{trip}')->group(function () {
    Route::get('/', [PublicTripTrackingController::class, 'show'])
        ->name('trips.public-tracking');

    Route::get('/vi-tri', [PublicTripTrackingController::class, 'position'])
        ->name('trips.public-tracking.position');
});

// Trang xem vị trí xe hiện tại công khai theo link ký thời hạn
Route::middleware([ValidateTrackingSignature::class, 'throttle:120,1'])->prefix('vi-tri-xe/{vehicle}')->group(function () {
    Route::get('/', [PublicVehicleTrackingController::class, 'show'])
        ->name('vehicles.public-tracking');

    Route::get('/vi-tri', [PublicVehicleTrackingController::class, 'position'])
        ->name('vehicles.public-tracking.position');
});

// Tải tất cả ảnh của chuyến đi dạng file zip
Route::middleware(['web', 'auth'])->group(function () {
    Route::get('/trips/{trip}/photos/download', [TripPhotoDownloadController::class, 'downloadAll'])
        ->name('trips.photos.download-zip');
});

// Tải file Excel xuất ở nền (URL có chữ ký + thời hạn 24h + kiểm tra đúng người yêu cầu)
Route::middleware(['web', 'auth', 'signed'])->group(function () {
    Route::get('/exports/trip-excel/{exportId}', TripExcelExportDownloadController::class)
        ->whereUuid('exportId')
        ->name('exports.trip-excel.download');
});

// Chính sách quyền riêng tư (Privacy Policy) cho Apple App Store & Google Play Console
Route::get('/privacy-policy', function () {
    return view('privacy-policy');
})->name('privacy.policy');

// Mobile SPA — serve Expo web build
Route::get('/mobile/{any?}', function () {
    return response()->file(public_path('mobile/index.html'));
})->where('any', '.*');
