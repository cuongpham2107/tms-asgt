<?php

namespace App\Services\Export;

use App\Jobs\BuildTripExcelExportChunkJob;
use App\Jobs\FinalizeTripExcelExportJob;
use App\Models\User;
use Carbon\CarbonInterface;
use Filament\Notifications\Notification;
use Illuminate\Bus\Batch;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class TripExcelBatchExportService
{
    public const int SYNC_THRESHOLD = 150;

    public const int CHUNK_SIZE = 200;

    public const int EXPORT_TTL_HOURS = 24;

    public const int TMP_TTL_HOURS = 6;

    public const string STORAGE_DISK = 'local';

    public const string STORAGE_PREFIX = 'exports/trip-excel';

    public const string MODE_TRIPS = 'trips';

    public const string MODE_ORDERS = 'orders';

    public const string MODE_ROW_REFS = 'row_refs';

    /** @var list<string> */
    private const DATE_FIELDS = ['date', 'time_a', 'time_b', 'time_c', 'time_d'];

    public function syncThreshold(): int
    {
        $configured = config('app.excel_export_sync_threshold');

        return is_numeric($configured) ? max(0, (int) $configured) : self::SYNC_THRESHOLD;
    }

    public function chunkSize(): int
    {
        $configured = config('app.excel_export_chunk_size');

        return is_numeric($configured) ? max(1, (int) $configured) : self::CHUNK_SIZE;
    }

    public function shouldQueue(int $count): bool
    {
        return $count > $this->syncThreshold();
    }

    /**
     * @param  list<int>  $tripIds
     */
    public function dispatchForTrips(
        User $user,
        array $tripIds,
        string $filename,
        bool $includeStatusColumn = false,
    ): string {
        $normalizedIds = array_values(array_map('intval', $tripIds));

        return $this->dispatchBatch(
            user: $user,
            mode: self::MODE_TRIPS,
            items: $normalizedIds,
            filename: $filename,
            includeStatusColumn: $includeStatusColumn,
            sourceIds: $normalizedIds,
            externalOrderIds: [],
        );
    }

    /**
     * @param  list<int>  $orderIds
     */
    public function dispatchForOrders(
        User $user,
        array $orderIds,
        string $filename,
    ): string {
        $normalizedIds = array_values(array_map('intval', $orderIds));

        return $this->dispatchBatch(
            user: $user,
            mode: self::MODE_ORDERS,
            items: $normalizedIds,
            filename: $filename,
            includeStatusColumn: false,
            sourceIds: $normalizedIds,
            externalOrderIds: [],
        );
    }

    /**
     * @param  list<array{trip_id: ?int, order_id: ?int}>  $rowRefs
     * @param  list<int>  $externalOrderIds
     */
    public function dispatchForRowRefs(
        User $user,
        array $rowRefs,
        array $externalOrderIds,
        string $filename,
        bool $includeStatusColumn = false,
    ): string {
        $normalizedRefs = array_values(array_map(
            static fn (array $ref): array => [
                'trip_id' => isset($ref['trip_id']) ? (int) $ref['trip_id'] : null,
                'order_id' => isset($ref['order_id']) ? (int) $ref['order_id'] : null,
            ],
            $rowRefs,
        ));

        $normalizedExternalOrderIds = array_values(array_unique(array_map('intval', $externalOrderIds)));

        return $this->dispatchBatch(
            user: $user,
            mode: self::MODE_ROW_REFS,
            items: $normalizedRefs,
            filename: $filename,
            includeStatusColumn: $includeStatusColumn,
            sourceIds: [],
            externalOrderIds: $normalizedExternalOrderIds,
        );
    }

    /**
     * Thông báo toast ngay trên giao diện khi tác vụ xuất Excel được đưa vào hàng đợi nền.
     */
    public function notifyQueued(int $itemCount, string $itemLabel = 'dòng'): void
    {
        Notification::make()
            ->title('Đang xuất Excel ở nền')
            ->body("Hệ thống đang xử lý {$itemCount} {$itemLabel}. Khi hoàn tất, file tải về sẽ xuất hiện ở biểu tượng chuông thông báo (góc trên bên phải).")
            ->icon('heroicon-o-clock')
            ->info()
            ->send();
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function serializeRowForJson(array $row): array
    {
        foreach (self::DATE_FIELDS as $field) {
            if (($row[$field] ?? null) instanceof CarbonInterface) {
                $row[$field] = $row[$field]->toDateTimeString();
            }
        }

        return $row;
    }

    public static function sanitizeFilename(string $filename): string
    {
        $base = basename(str_replace('\\', '/', $filename));
        $sanitized = preg_replace('/[^A-Za-z0-9._-]+/', '-', $base) ?? '';
        $sanitized = trim($sanitized, '.-');

        if ($sanitized === '') {
            $sanitized = 'Tong-hop-chuyen-phuc-vu-'.now()->format('Ymd-His');
        }

        if (! str_ends_with(strtolower($sanitized), '.xlsx')) {
            $sanitized .= '.xlsx';
        }

        return $sanitized;
    }

    public static function tmpDirectory(string $exportId): string
    {
        return self::STORAGE_PREFIX.'/tmp/'.$exportId;
    }

    public static function manifestPath(string $exportId): string
    {
        return self::tmpDirectory($exportId).'/manifest.json';
    }

    public static function chunkPath(string $exportId, int $chunkIndex): string
    {
        return self::tmpDirectory($exportId)."/chunk-{$chunkIndex}.json";
    }

    public static function exportDirectory(string $exportId): string
    {
        return self::STORAGE_PREFIX.'/'.$exportId;
    }

    public static function exportFilePath(string $exportId): string
    {
        return self::exportDirectory($exportId).'/export.xlsx';
    }

    public static function exportMetaPath(string $exportId): string
    {
        return self::exportDirectory($exportId).'/meta.json';
    }

    public static function handleBatchFailure(string $exportId, Throwable $e): void
    {
        Log::error('Trip Excel batch export failed', [
            'export_id' => $exportId,
            'message' => $e->getMessage(),
            'exception' => $e::class,
        ]);

        $disk = Storage::disk(self::STORAGE_DISK);
        $manifestPath = self::manifestPath($exportId);
        $userId = null;
        $filename = null;

        if ($disk->exists($manifestPath)) {
            $decoded = json_decode((string) $disk->get($manifestPath), true);
            if (is_array($decoded)) {
                $userId = isset($decoded['user_id']) ? (int) $decoded['user_id'] : null;
                $filename = isset($decoded['filename']) ? (string) $decoded['filename'] : null;
            }
        }

        $disk->deleteDirectory(self::tmpDirectory($exportId));

        if ($userId === null) {
            return;
        }

        $user = User::find($userId);
        if (! $user) {
            return;
        }

        $body = $filename
            ? "Không thể tạo file {$filename}. Vui lòng thử lại hoặc thu hẹp khoảng thời gian lọc."
            : 'Không thể tạo file Excel. Vui lòng thử lại hoặc thu hẹp khoảng thời gian lọc.';

        $notification = Notification::make()
            ->title('Xuất Excel thất bại')
            ->body($body)
            ->icon('heroicon-o-x-circle')
            ->danger();

        $notification->sendToDatabase($user, isEventDispatched: true);

        try {
            $notification->broadcast($user);
        } catch (Throwable) {
            // Reverb không chạy thì thông báo vẫn lưu trong database.
        }
    }

    /**
     * @param  list<int|array{trip_id: ?int, order_id: ?int}>  $items
     * @param  list<int>  $sourceIds
     * @param  list<int>  $externalOrderIds
     */
    private function dispatchBatch(
        User $user,
        string $mode,
        array $items,
        string $filename,
        bool $includeStatusColumn,
        array $sourceIds,
        array $externalOrderIds,
    ): string {
        $exportId = Str::uuid()->toString();
        $safeFilename = self::sanitizeFilename($filename);
        $chunks = array_chunk($items, $this->chunkSize());

        $manifest = [
            'export_id' => $exportId,
            'user_id' => $user->id,
            'mode' => $mode,
            'filename' => $safeFilename,
            'include_status_column' => $includeStatusColumn,
            'chunk_count' => count($chunks),
            'item_count' => count($items),
            'source_ids' => $sourceIds,
            'external_order_ids' => $externalOrderIds,
            'created_at' => now()->toIso8601String(),
        ];

        Storage::disk(self::STORAGE_DISK)->put(
            self::manifestPath($exportId),
            json_encode($manifest, JSON_THROW_ON_ERROR),
        );

        if ($chunks === []) {
            FinalizeTripExcelExportJob::dispatch($exportId);

            return $exportId;
        }

        $jobs = [];
        foreach ($chunks as $chunkIndex => $chunkItems) {
            $jobs[] = new BuildTripExcelExportChunkJob(
                exportId: $exportId,
                chunkIndex: $chunkIndex,
                mode: $mode,
                items: $chunkItems,
            );
        }

        Bus::batch($jobs)
            ->name('trip-excel-export:'.$exportId)
            ->then(static function () use ($exportId): void {
                FinalizeTripExcelExportJob::dispatch($exportId);
            })
            ->catch(static function (Batch $batch, Throwable $e) use ($exportId): void {
                TripExcelBatchExportService::handleBatchFailure($exportId, $e);
            })
            ->dispatch();

        return $exportId;
    }
}
