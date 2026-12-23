<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Export\DriverMonthlyKmExcelExportService;
use App\Services\Export\TripExcelBatchExportService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Throwable;

class ExportDriverMonthlyKmExcelJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 85;

    public function __construct(
        public string $exportId,
        public int $userId,
        public string $period,
        public string $date,
        public string $tab = 'summary',
        public string $search = '',
        public ?int $driverId = null,
    ) {}

    public function handle(DriverMonthlyKmExcelExportService $exportService): void
    {
        $result = $exportService->buildForPeriod(
            period: $this->period,
            date: $this->date,
            tab: $this->tab,
            search: $this->search,
            driverId: $this->driverId,
        );

        $filename = TripExcelBatchExportService::sanitizeFilename($result['filename']);
        $rowCount = $result['row_count'];

        $disk = Storage::disk(TripExcelBatchExportService::STORAGE_DISK);
        $xlsxPath = TripExcelBatchExportService::exportFilePath($this->exportId);
        $exportService->saveSpreadsheetToPath($result['spreadsheet'], $disk->path($xlsxPath));

        $disk->put(
            TripExcelBatchExportService::exportMetaPath($this->exportId),
            json_encode([
                'export_id' => $this->exportId,
                'user_id' => $this->userId,
                'filename' => $filename,
                'row_count' => $rowCount,
                'created_at' => now()->toIso8601String(),
            ], JSON_THROW_ON_ERROR),
        );

        $this->notifyCompleted($filename, $rowCount);
    }

    public function failed(Throwable $e): void
    {
        Log::error('Driver monthly km Excel export failed', [
            'export_id' => $this->exportId,
            'user_id' => $this->userId,
            'period' => $this->period,
            'date' => $this->date,
            'message' => $e->getMessage(),
            'exception' => $e::class,
        ]);

        $user = User::find($this->userId);
        if (! $user) {
            return;
        }

        $notification = Notification::make()
            ->title('Xuất Excel báo cáo tài xế thất bại')
            ->body('Không thể tạo file Excel báo cáo tài xế. Vui lòng thử lại hoặc thu hẹp khoảng thời gian lọc.')
            ->icon('heroicon-o-x-circle')
            ->danger();

        $notification->sendToDatabase($user, isEventDispatched: true);

        try {
            $notification->broadcast($user);
        } catch (Throwable) {
            // Reverb không chạy thì thông báo vẫn lưu trong database.
        }
    }

    private function notifyCompleted(string $filename, int $rowCount): void
    {
        $user = User::find($this->userId);
        if (! $user) {
            return;
        }

        $downloadUrl = URL::temporarySignedRoute(
            'exports.trip-excel.download',
            now()->addHours(TripExcelBatchExportService::EXPORT_TTL_HOURS),
            ['exportId' => $this->exportId],
            absolute: false,
        );

        $notification = Notification::make()
            ->title('Xuất Excel hoàn tất')
            ->body("File {$filename} ({$rowCount} dòng) đã sẵn sàng tải về. Link có hiệu lực trong ".TripExcelBatchExportService::EXPORT_TTL_HOURS.' giờ.')
            ->icon('heroicon-o-document-arrow-down')
            ->success()
            ->actions([
                Action::make('download')
                    ->label('Tải file Excel (.xlsx)')
                    ->button()
                    ->url($downloadUrl, shouldOpenInNewTab: true)
                    ->markAsRead(),
            ]);

        $notification->sendToDatabase($user, isEventDispatched: true);

        try {
            $notification->broadcast($user);
        } catch (Throwable) {
            // Reverb không chạy thì thông báo vẫn lưu trong database.
        }
    }
}
