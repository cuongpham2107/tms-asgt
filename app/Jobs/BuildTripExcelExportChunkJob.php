<?php

namespace App\Jobs;

use App\Models\Order;
use App\Models\Trip;
use App\Services\Export\TripExcelBatchExportService;
use App\Services\Export\TripExcelExportService;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

class BuildTripExcelExportChunkJob implements ShouldQueue
{
    use Batchable;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 80;

    /**
     * @param  list<int|array{trip_id: ?int, order_id: ?int}>  $items
     */
    public function __construct(
        public string $exportId,
        public int $chunkIndex,
        public string $mode,
        public array $items,
    ) {}

    public function handle(TripExcelExportService $exportService): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $rows = match ($this->mode) {
            TripExcelBatchExportService::MODE_TRIPS => $this->buildTripModeRows($exportService),
            TripExcelBatchExportService::MODE_ORDERS => $this->buildOrderModeRows($exportService),
            TripExcelBatchExportService::MODE_ROW_REFS => $this->buildRowRefModeRows($exportService),
            default => collect(),
        };

        $serialized = $rows
            ->map(static fn (array $row): array => TripExcelBatchExportService::serializeRowForJson($row))
            ->values()
            ->all();

        Storage::disk(TripExcelBatchExportService::STORAGE_DISK)->put(
            TripExcelBatchExportService::chunkPath($this->exportId, $this->chunkIndex),
            json_encode($serialized, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function buildTripModeRows(TripExcelExportService $exportService): Collection
    {
        $tripIds = array_values(array_map('intval', $this->items));
        if ($tripIds === []) {
            return collect();
        }

        $tripsById = Trip::query()
            ->whereIn('id', $tripIds)
            ->with(TripExcelExportService::TRIP_EAGER_RELATIONS)
            ->get()
            ->keyBy('id');

        $orderedTrips = collect($tripIds)
            ->map(static fn (int $id): ?Trip => $tripsById->get($id))
            ->filter()
            ->values();

        return $exportService->getTripSummaryRows($orderedTrips, withDriverSplits: true);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function buildOrderModeRows(TripExcelExportService $exportService): Collection
    {
        $orderIds = array_values(array_map('intval', $this->items));
        if ($orderIds === []) {
            return collect();
        }

        $ordersById = Order::query()
            ->whereIn('id', $orderIds)
            ->with(TripExcelExportService::ORDER_EAGER_RELATIONS)
            ->get()
            ->keyBy('id');

        $orderedOrders = collect($orderIds)
            ->map(static fn (int $id): ?Order => $ordersById->get($id))
            ->filter()
            ->values();

        $trips = $exportService->convertOrdersToTripsCollection($orderedOrders);

        return $exportService->getTripSummaryRows($trips, withDriverSplits: true);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function buildRowRefModeRows(TripExcelExportService $exportService): Collection
    {
        $tripIds = [];
        $unassignedOrderIds = [];

        foreach ($this->items as $ref) {
            if (! is_array($ref)) {
                continue;
            }

            if (isset($ref['trip_id']) && $ref['trip_id'] !== null) {
                $tripIds[] = (int) $ref['trip_id'];
            } elseif (isset($ref['order_id']) && $ref['order_id'] !== null) {
                $unassignedOrderIds[] = (int) $ref['order_id'];
            }
        }

        $rowsByKey = collect();

        $uniqueTripIds = array_values(array_unique($tripIds));
        if ($uniqueTripIds !== []) {
            $trips = Trip::query()
                ->whereIn('id', $uniqueTripIds)
                ->with(TripExcelExportService::TRIP_EAGER_RELATIONS)
                ->get();

            foreach ($exportService->getTripSummaryRows($trips, withDriverSplits: true) as $row) {
                $key = ($row['trip_id'] ?? '').':'.($row['order_id'] ?? '');
                $rowsByKey->put($key, $row);
            }
        }

        $uniqueUnassignedOrderIds = array_values(array_unique($unassignedOrderIds));
        if ($uniqueUnassignedOrderIds !== []) {
            $orders = Order::query()
                ->whereIn('id', $uniqueUnassignedOrderIds)
                ->with(TripExcelExportService::ORDER_EAGER_RELATIONS)
                ->get();

            $syntheticTrips = $exportService->convertOrdersToTripsCollection($orders);
            foreach ($exportService->getTripSummaryRows($syntheticTrips, withDriverSplits: true) as $row) {
                $key = ':'.($row['order_id'] ?? '');
                $rowsByKey->put($key, $row);
            }
        }

        $orderedRows = collect();
        foreach ($this->items as $ref) {
            if (! is_array($ref)) {
                continue;
            }

            $key = ($ref['trip_id'] ?? '').':'.($ref['order_id'] ?? '');
            $matched = $rowsByKey->get($key);
            if ($matched !== null) {
                $orderedRows->push($matched);
            }
        }

        return $orderedRows;
    }
}
