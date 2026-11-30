<?php

namespace App\Jobs;

use App\Enums\OrderType;
use App\Models\Order;
use App\Models\User;
use App\Services\Export\TripExcelBatchExportService;
use App\Services\Export\TripExcelExportService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Throwable;

class FinalizeTripExcelExportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $timeout = 80;

    /** @var list<string> */
    private const EXTERNAL_ORDER_RELATIONS = [
        'customer',
        'pickupLocation',
        'deliveryPoints.location',
        'trip.vehicle',
        'trip.checkpoints.deliveryPoint.location',
        'tripCheckpoints.deliveryPoint.location',
        'charge.fees',
        'charge.freightRate',
    ];

    public function __construct(
        public string $exportId,
    ) {}

    public function handle(TripExcelExportService $exportService): void
    {
        $disk = Storage::disk(TripExcelBatchExportService::STORAGE_DISK);
        $manifestPath = TripExcelBatchExportService::manifestPath($this->exportId);

        if (! $disk->exists($manifestPath)) {
            throw new RuntimeException("Export manifest not found for {$this->exportId}.");
        }

        /** @var array<string, mixed> $manifest */
        $manifest = json_decode((string) $disk->get($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        $chunkCount = (int) ($manifest['chunk_count'] ?? 0);
        $includeStatusColumn = (bool) ($manifest['include_status_column'] ?? false);
        $filename = TripExcelBatchExportService::sanitizeFilename((string) ($manifest['filename'] ?? 'export.xlsx'));
        $userId = (int) ($manifest['user_id'] ?? 0);

        $allRows = [];
        for ($index = 0; $index < $chunkCount; $index++) {
            $chunkPath = TripExcelBatchExportService::chunkPath($this->exportId, $index);
            if (! $disk->exists($chunkPath)) {
                continue;
            }

            $chunkRows = json_decode((string) $disk->get($chunkPath), true, 512, JSON_THROW_ON_ERROR);
            if (is_array($chunkRows)) {
                foreach ($chunkRows as $row) {
                    $allRows[] = $row;
                }
            }
        }

        $externalOrders = $this->loadExternalOrders($manifest);

        $spreadsheet = $exportService->buildSpreadsheetFromPreparedRows(
            rows: collect($allRows),
            externalOrders: $externalOrders,
            includeStatusColumn: $includeStatusColumn,
        );

        $xlsxPath = TripExcelBatchExportService::exportFilePath($this->exportId);
        $exportService->saveSpreadsheetToPath($spreadsheet, $disk->path($xlsxPath));

        $disk->put(
            TripExcelBatchExportService::exportMetaPath($this->exportId),
            json_encode([
                'export_id' => $this->exportId,
                'user_id' => $userId,
                'filename' => $filename,
                'row_count' => count($allRows),
                'created_at' => now()->toIso8601String(),
            ], JSON_THROW_ON_ERROR),
        );

        $disk->deleteDirectory(TripExcelBatchExportService::tmpDirectory($this->exportId));

        $this->notifyCompleted($userId, $filename, count($allRows));
    }

    public function failed(Throwable $e): void
    {
        TripExcelBatchExportService::handleBatchFailure($this->exportId, $e);
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return Collection<int, Order>
     */
    private function loadExternalOrders(array $manifest): Collection
    {
        $mode = (string) ($manifest['mode'] ?? '');

        if ($mode === TripExcelBatchExportService::MODE_TRIPS) {
            /** @var list<int> $tripIds */
            $tripIds = array_values(array_map('intval', (array) ($manifest['source_ids'] ?? [])));
            if ($tripIds === []) {
                return collect();
            }

            $positionMap = array_flip($tripIds);
            $orders = collect();
            foreach (array_chunk($tripIds, 500) as $idChunk) {
                $chunkOrders = Order::query()
                    ->where('type', OrderType::External)
                    ->whereIn('trip_id', $idChunk)
                    ->with(self::EXTERNAL_ORDER_RELATIONS)
                    ->get();
                $orders = $orders->concat($chunkOrders);
            }

            return $orders
                ->sortBy(static fn (Order $order): array => [
                    $positionMap[$order->trip_id] ?? PHP_INT_MAX,
                    $order->id,
                ])
                ->values();
        }

        $orderIds = $mode === TripExcelBatchExportService::MODE_ORDERS
            ? array_values(array_map('intval', (array) ($manifest['source_ids'] ?? [])))
            : array_values(array_map('intval', (array) ($manifest['external_order_ids'] ?? [])));

        if ($orderIds === []) {
            return collect();
        }

        $positionMap = array_flip($orderIds);
        $orders = collect();
        foreach (array_chunk($orderIds, 500) as $idChunk) {
            $chunkOrders = Order::query()
                ->where('type', OrderType::External)
                ->whereIn('id', $idChunk)
                ->with(self::EXTERNAL_ORDER_RELATIONS)
                ->get();
            $orders = $orders->concat($chunkOrders);
        }

        return $orders
            ->sortBy(static fn (Order $order): int => $positionMap[$order->id] ?? PHP_INT_MAX)
            ->values();
    }

    private function notifyCompleted(int $userId, string $filename, int $rowCount): void
    {
        $user = User::find($userId);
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
