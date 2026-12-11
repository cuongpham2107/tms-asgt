<?php

namespace App\Services\Export;

use App\Enums\CargoType;
use App\Enums\CheckpointType;
use App\Enums\FreightPricingMethod;
use App\Enums\OrderType;
use App\Enums\TripStatus;
use App\Enums\VehicleOwnerType;
use App\Enums\VehicleType;
use App\Models\Area;
use App\Models\DriverSwap;
use App\Models\FeeType;
use App\Models\FreightRate;
use App\Models\Order;
use App\Models\OrderCharge;
use App\Models\OrderDeliveryPoint;
use App\Models\RouteTravelTime;
use App\Models\Trip;
use App\Models\TripCheckpoint;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Billing\OrderChargeCalculator;
use App\Services\Billing\TravelTimeFormula;
use App\Services\Km\TripKmData;
use App\Services\Km\TripKmSplitService;
use App\Services\Km\TripSwapTimelineService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TripExcelExportService
{
    /** @var array<int, string> */
    private const ALLOWED_SUMMARY_WAREHOUSES = ['ACSV', 'ALSC', 'NCTS'];

    public const string SHEET_SUMMARY = 'Bảng tổng hợp chuyến phục vụ';

    public const string SHEET_EXTERNAL = 'Bảng dữ liệu hàng ngoài';

    public const string SHEET_EMPTY = 'Xe không hàng';

    /** @var list<string> */
    public const TRIP_EAGER_RELATIONS = [
        'vehicle',
        'driver',
        'orders.customer',
        'orders.area',
        'orders.pickupLocation',
        'orders.deliveryPoints.location',
        'orders.tripCheckpoints.deliveryPoint.location',
        'checkpoints.deliveryPoint.location',
        'startLocation.area',
        'endLocation.area',
    ];

    /** @var list<string> */
    public const ORDER_EAGER_RELATIONS = [
        'customer',
        'area',
        'pickupLocation',
        'deliveryPoints.location',
        'trip.vehicle',
        'trip.driver',
        'trip.checkpoints.deliveryPoint.location',
        'tripCheckpoints.deliveryPoint.location',
    ];

    /** Quan hệ của đơn mà buildJourneyString đọc. */
    private const JOURNEY_RELATIONS = [
        'pickupLocation',
        'deliveryPoints.location',
        'tripCheckpoints.deliveryPoint.location',
        'trip.startLocation',
        'trip.endLocation',
        'trip.checkpoints.deliveryPoint.location',
    ];

    /**
     * @param  Builder|Collection<int, Trip|Order>  $queryOrCollection
     */
    public function export(Builder|Collection $queryOrCollection, ?string $filename = null, bool $includeStatusColumn = false): StreamedResponse
    {
        if ($queryOrCollection instanceof Builder) {
            if ($queryOrCollection->getModel() instanceof Order) {
                return $this->exportFromOrders($queryOrCollection, $filename);
            }

            return $this->exportFromTrips($queryOrCollection, $filename, $includeStatusColumn);
        }

        $first = $queryOrCollection->first();
        if ($first instanceof Order) {
            /** @var Collection<int, Order> $orders */
            $orders = $queryOrCollection;

            return $this->exportFromOrders($orders, $filename);
        }

        /** @var Collection<int, Trip> $trips */
        $trips = $queryOrCollection;

        return $this->exportFromTrips($trips, $filename, $includeStatusColumn);
    }

    /**
     * @param  Builder|Collection<int, Trip>  $trips
     */
    public function exportFromTrips(Builder|Collection $trips, ?string $filename = null, bool $includeStatusColumn = false): StreamedResponse
    {
        $spreadsheet = $this->buildSpreadsheet($trips, $includeStatusColumn);

        $defaultFilename = 'Tong-hop-chuyen-phuc-vu-'.now()->format('Ymd-His').'.xlsx';
        $finalFilename = $filename ?: $defaultFilename;

        return response()->streamDownload(function () use ($spreadsheet): void {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $finalFilename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    /**
     * Xuất file Excel chính xác theo các dòng đang lọc và hiển thị
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  Collection<int, Trip>|null  $trips
     * @param  Collection<int, array<string, mixed>>|null  $externalRows
     * @param  Collection<int, array<string, mixed>>|null  $emptyRows
     */
    public function exportFromRows(
        Collection $rows,
        ?Collection $trips = null,
        ?string $filename = null,
        ?Collection $externalRows = null,
        ?Collection $emptyRows = null,
    ): StreamedResponse {
        $spreadsheet = $this->buildSpreadsheetFromRows($rows, $trips, $externalRows, $emptyRows);

        $defaultFilename = 'Tong-hop-chuyen-phuc-vu-'.now()->format('Ymd-His').'.xlsx';
        $finalFilename = $filename ?: $defaultFilename;

        return response()->streamDownload(function () use ($spreadsheet): void {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $finalFilename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  Collection<int, Trip>|null  $trips
     * @param  Collection<int, array<string, mixed>>|null  $externalRows
     * @param  Collection<int, array<string, mixed>>|null  $emptyRows
     */
    public function buildSpreadsheetFromRows(
        Collection $rows,
        ?Collection $trips = null,
        ?Collection $externalRows = null,
        ?Collection $emptyRows = null,
    ): Spreadsheet {
        $resolvedEmptyRows = $emptyRows ?? collect();

        $rowNeedsRefresh = static function (array $row): bool {
            if (
                ! array_key_exists('driver_km_splits', $row)
                || ! array_key_exists('swap_gap_minutes', $row)
                || ! array_key_exists('waiting_detail', $row)
                || ! array_key_exists('time_moving', $row)
                || ! array_key_exists('time_warehouse_entry', $row)
            ) {
                return true;
            }

            $splits = $row['driver_km_splits'];

            return is_array($splits)
                && count($splits) >= 2
                && (! array_key_exists('waiting_detail', $splits[0]) || ! array_key_exists('started_at', $splits[0]));
        };

        $needsRefresh = $trips !== null && ($rows->contains($rowNeedsRefresh) || $resolvedEmptyRows->contains($rowNeedsRefresh));

        if ($needsRefresh) {
            $freshByKey = $this->getTripSummaryRows($trips)
                ->keyBy(fn (array $r): string => ($r['trip_id'] ?? '').':'.($r['order_id'] ?? ''));

            $mergeFresh = static function (array $row) use ($freshByKey): array {
                $key = ($row['trip_id'] ?? '').':'.($row['order_id'] ?? '');
                $fresh = $freshByKey->get($key);
                if ($fresh !== null) {
                    foreach (['time_loading', 'time_travel', 'time_moving', 'time_warehouse_entry', 'time_unloading', 'time_waiting_22h', 'time_total_trip', 'raw_time_loading', 'raw_time_unloading', 'waiting_minutes', 'waiting_detail', 'swap_gap_minutes', 'driver_km_splits'] as $field) {
                        $row[$field] = $fresh[$field] ?? null;
                    }
                }

                return $row;
            };

            $rows = $rows->map($mergeFresh);
            $resolvedEmptyRows = $resolvedEmptyRows->map($mergeFresh);
        }

        $spreadsheet = new Spreadsheet;

        // Sheet 1: Bảng tổng hợp chuyến phục vụ
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle(self::SHEET_SUMMARY);
        $this->buildTripSummarySheetFromRows($sheet1, $rows);

        // Sheet 2: Bảng dữ liệu hàng ngoài (chỉ chứa các đơn tương ứng với các dòng hiển thị)
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle(self::SHEET_EXTERNAL);
        if ($trips) {
            $orderIds = ($externalRows ?? $rows)->pluck('order_id')->filter()->unique()->toArray();
            $filteredTrips = $trips->map(function (Trip $trip) use ($orderIds): Trip {
                $clonedTrip = clone $trip;
                $clonedOrders = $trip->orders->filter(fn (Order $o) => in_array($o->id, $orderIds));
                $clonedTrip->setRelation('orders', $clonedOrders);

                return $clonedTrip;
            })->filter(fn (Trip $t) => $t->orders->isNotEmpty());

            $this->buildExternalCargoSheet($sheet2, $filteredTrips);
        } else {
            $this->buildExternalCargoSheet($sheet2, collect());
        }

        // Sheet 3: Xe không hàng
        $sheet3 = $spreadsheet->createSheet();
        $sheet3->setTitle(self::SHEET_EMPTY);
        $this->buildTripSummarySheetFromRows($sheet3, $resolvedEmptyRows, isEmptySheet: true);

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * Dựng Workbook 3 sheet từ danh sách dòng tổng hợp đã tính sẵn (dùng cho batch export ở nền).
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  Collection<int, Order>  $externalOrders
     * @param  Collection<int, array<string, mixed>>|null  $emptyRows
     */
    public function buildSpreadsheetFromPreparedRows(
        Collection $rows,
        Collection $externalOrders,
        bool $includeStatusColumn = false,
        ?Collection $emptyRows = null,
    ): Spreadsheet {
        if ($emptyRows === null) {
            [$summaryRows, $resolvedEmptyRows] = $this->partitionCargoAndEmptyRows($rows);
        } else {
            $summaryRows = $rows;
            $resolvedEmptyRows = $emptyRows;
        }

        $spreadsheet = new Spreadsheet;

        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle(self::SHEET_SUMMARY);
        $this->buildTripSummarySheetFromRows($sheet1, $summaryRows, $includeStatusColumn);

        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle(self::SHEET_EXTERNAL);
        $this->buildExternalCargoSheetFromOrders($sheet2, $externalOrders);

        $sheet3 = $spreadsheet->createSheet();
        $sheet3->setTitle(self::SHEET_EMPTY);
        $this->buildTripSummarySheetFromRows($sheet3, $resolvedEmptyRows, $includeStatusColumn, isEmptySheet: true);

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * Ghi Spreadsheet ra file `.xlsx` trên đĩa và giải phóng bộ nhớ (an toàn cho queue worker dài hạn).
     */
    public function saveSpreadsheetToPath(Spreadsheet $spreadsheet, string $absolutePath): void
    {
        $directory = dirname($absolutePath);
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        $writer = new Xlsx($spreadsheet);
        $writer->save($absolutePath);
        $spreadsheet->disconnectWorksheets();
    }

    /**
     * @param  Builder|Collection<int, Order>  $orders
     */
    public function exportFromOrders(Builder|Collection $orders, ?string $filename = null): StreamedResponse
    {
        if ($orders instanceof Builder) {
            $orders = $orders->with([
                'customer',
                'area',
                'pickupLocation',
                'deliveryPoints.location',
                'trip.vehicle',
                'trip.driver',
                'trip.checkpoints.deliveryPoint.location',
                'tripCheckpoints.deliveryPoint.location',
            ])->get();
        }

        $trips = $this->convertOrdersToTripsCollection($orders);

        $defaultFilename = 'Tong-hop-don-hang-'.now()->format('Ymd-His').'.xlsx';
        $finalFilename = $filename ?: $defaultFilename;

        return $this->exportFromTrips($trips, $finalFilename);
    }

    /**
     * @param  Collection<int, Order>  $orders
     * @return Collection<int, Trip>
     */
    public function convertOrdersToTripsCollection(Collection $orders): Collection
    {
        [$assignedOrders, $unassignedOrders] = $orders->partition(fn (Order $order): bool => $order->trip !== null);

        $trips = $assignedOrders->map(function (Order $order): Trip {
            $trip = clone $order->trip;
            $trip->setRelation('orders', collect([$order]));

            return $trip;
        });

        // Tạo chuyến ảo cho đơn chưa gán chuyến để vẫn hiển thị trên bảng
        $syntheticTrips = $unassignedOrders->map(function (Order $order): Trip {
            $syntheticTrip = new Trip([
                'trip_code' => $order->order_code,
                'started_at' => $order->planned_loading_at,
            ]);
            $syntheticTrip->setRelation('orders', collect([$order]));
            $syntheticTrip->setRelation('checkpoints', collect());
            $syntheticTrip->setRelation('vehicle', null);
            $syntheticTrip->setRelation('driver', null);

            return $syntheticTrip;
        });

        return $trips->concat($syntheticTrips)->values();
    }

    /**
     * @param  Builder|Collection<int, Trip>  $trips
     */
    public function buildSpreadsheet(Builder|Collection $trips, bool $includeStatusColumn = false): Spreadsheet
    {
        if ($trips instanceof Builder) {
            $trips = $trips
                ->with([
                    'vehicle',
                    'driver',
                    'orders.customer',
                    'orders.area',
                    'orders.pickupLocation',
                    'orders.deliveryPoints.location',
                    'orders.tripCheckpoints.deliveryPoint.location',
                    'checkpoints.deliveryPoint.location',
                    'startLocation.area',
                    'endLocation.area',
                ])
                ->get();
        }

        $allRows = $this->getTripSummaryRows($trips);
        [$cargoRows, $emptyRows] = $this->partitionCargoAndEmptyRows($allRows);

        $spreadsheet = new Spreadsheet;

        // Sheet 1: Bảng tổng hợp chuyến phục vụ (chuyến có hàng: HHHK + Hàng ngoài)
        $sheet1 = $spreadsheet->getActiveSheet();
        $sheet1->setTitle(self::SHEET_SUMMARY);
        $this->buildTripSummarySheetFromRows($sheet1, $cargoRows, $includeStatusColumn);

        // Sheet 2: Bảng dữ liệu hàng ngoài
        $sheet2 = $spreadsheet->createSheet();
        $sheet2->setTitle(self::SHEET_EXTERNAL);
        $this->buildExternalCargoSheet($sheet2, $trips);

        // Sheet 3: Xe không hàng
        $sheet3 = $spreadsheet->createSheet();
        $sheet3->setTitle(self::SHEET_EMPTY);
        $this->buildTripSummarySheetFromRows($sheet3, $emptyRows, $includeStatusColumn, isEmptySheet: true);

        // Trở về sheet 1 làm active sheet mặc định
        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * Tách danh sách dòng thành 2 nhóm: chuyến có hàng (Sheet 1) và xe không hàng (Sheet 3).
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array{0: Collection<int, array<string, mixed>>, 1: Collection<int, array<string, mixed>>}
     */
    private function partitionCargoAndEmptyRows(Collection $rows): array
    {
        [$emptyRows, $cargoRows] = $rows->partition(
            static fn (array $row): bool => ($row['service_type'] ?? '') === 'Xe không hàng',
        );

        return [$cargoRows->values(), $emptyRows->values()];
    }

    /**
     * @param  Collection<int, Trip>  $trips
     */
    protected function buildTripSummarySheet(Worksheet $sheet, Collection $trips, bool $includeStatusColumn = false): void
    {
        $rows = $this->getTripSummaryRows($trips);
        $this->buildTripSummarySheetFromRows($sheet, $rows, $includeStatusColumn);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    public function buildTripSummarySheetFromRows(
        Worksheet $sheet,
        Collection $rows,
        bool $includeStatusColumn = false,
        bool $isEmptySheet = false,
    ): void {
        $maxSwapDrivers = max(
            1,
            (int) $rows->map(fn (array $row): int => max(0, count($row['driver_km_splits'] ?? []) - 1))->max(),
        );
        $lastColIndex = 33 + ($maxSwapDrivers * 7) + ($includeStatusColumn ? 1 : 0);
        $lastCol = Coordinate::stringFromColumnIndex($lastColIndex);

        // 1. Tiêu đề lớn
        $sheet->mergeCells("A1:{$lastCol}2");
        $sheet->setCellValue(
            'A1',
            $isEmptySheet ? 'BẢNG THỐNG KÊ CHUYẾN XE KHÔNG HÀNG' : 'BẢNG THỐNG KÊ TỔNG HỢP CÁC CHUYẾN ĐÃ PHỤC VỤ',
        );
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14)->setColor(new Color('1E3A8A'));
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getStyle("A1:{$lastCol}2")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('DBEAFE');

        // 2. Dòng Headers (Dòng 4)
        $headers = [
            'A4' => 'Loại hình phục vụ',
            'B4' => $isEmptySheet ? 'Mã chuyến' : 'Mã đơn hàng',
            'C4' => 'Ngày',
            'D4' => 'BSX',
            'E4' => 'Hành trình',
            'F4' => 'Thời gian đóng hàng',
            'G4' => 'Thời gian xe chạy',
            'H4' => 'Thời gian di chuyển trung bình',
            'I4' => 'Thời gian vào kho',
            'J4' => 'Thời gian hạ hàng',
            'K4' => 'Thời gian xe đóng hàng (phút)',
            'L4' => 'Thời gian di chuyển (phút)',
            'M4' => 'Thời gian vào kho (phút)',
            'N4' => 'Thời gian xe hạ hàng (phút)',
            'O4' => 'Thời gian của chuyến tính đến thời gian chờ hạ hàng 22:00 (phút)',
            'P4' => 'Thời gian cho 1 chuyến hàng (phút)',
            'Q4' => 'Khách hàng',
            'R4' => $isEmptySheet ? 'Kho đến' : 'Kho đóng trả hàng',
            'S4' => 'Quản lý xe (xe công ty or xe thuê)',
            'T4' => 'Loại xe',
            'U4' => 'Ghi chú',
            'V4' => 'Hàng quay đầu',
            'W4' => 'PCS',
            'X4' => 'GW',
            'Y4' => 'Loại hàng',
            'Z4' => 'Trọng tải tính cước',
            'AA4' => 'Khu vực',
            'AB4' => 'Họ tên lái xe',
            'AC4' => 'Km có hàng',
            'AD4' => 'Km không hàng',
            'AE4' => 'TG chờ (phút)',
            'AF4' => 'Chi tiết TG chờ',
            'AG4' => 'Thời gian đảo lái',
        ];

        $dateTimeColIndices = [6, 7, 8, 9, 10, 33];
        $detailMaxWidths = [32 => 42.0];

        for ($slot = 1; $slot <= $maxSwapDrivers; $slot++) {
            $baseColIdx = 34 + (($slot - 1) * 7);
            $nameCol = Coordinate::stringFromColumnIndex($baseColIdx);
            $loadedCol = Coordinate::stringFromColumnIndex($baseColIdx + 1);
            $emptyCol = Coordinate::stringFromColumnIndex($baseColIdx + 2);
            $takeoverCol = Coordinate::stringFromColumnIndex($baseColIdx + 3);
            $endTimeCol = Coordinate::stringFromColumnIndex($baseColIdx + 4);
            $waitCol = Coordinate::stringFromColumnIndex($baseColIdx + 5);
            $detailCol = Coordinate::stringFromColumnIndex($baseColIdx + 6);

            $headers["{$nameCol}4"] = $slot === 1 ? 'Họ tên lái xe đảo lái' : "Họ tên lái xe đảo lái {$slot}";
            $headers["{$loadedCol}4"] = 'Km có hàng';
            $headers["{$emptyCol}4"] = 'Km không hàng';
            $headers["{$takeoverCol}4"] = 'Thời gian nhận ca';
            $headers["{$endTimeCol}4"] = ($slot === $maxSwapDrivers && $maxSwapDrivers > 1)
                ? 'Thời gian hoàn thành'
                : 'Thời gian hoàn thành hoặc đảo lái tiếp';
            $headers["{$waitCol}4"] = 'TG chờ (phút)';
            $headers["{$detailCol}4"] = 'Chi tiết TG chờ';
            $dateTimeColIndices[] = $baseColIdx + 3;
            $dateTimeColIndices[] = $baseColIdx + 4;
            $detailMaxWidths[$baseColIdx + 6] = 42.0;
        }

        if ($includeStatusColumn) {
            $statusCol = Coordinate::stringFromColumnIndex($lastColIndex);
            $headers["{$statusCol}4"] = 'Trạng thái chuyến';
        }

        foreach ($headers as $cell => $title) {
            $sheet->setCellValue($cell, $title);
        }

        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF'], 'size' => 10],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['argb' => '1E40AF'], // Blue 800
            ],
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => '93C5FD']],
            ],
        ];
        $sheet->getStyle("A4:{$lastCol}4")->applyFromArray($headerStyle);
        $sheet->getStyle('H4')->applyFromArray([
            'font' => ['color' => ['argb' => 'FFDC2626']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFFFFF00']],
        ]);

        // 3. Đổ dữ liệu từ các dòng đã lọc
        $row = 5;
        foreach ($rows as $rowData) {
            $this->writeTripSummaryRowFromData($sheet, $row, $rowData, $maxSwapDrivers, $includeStatusColumn);
            $row++;
        }

        // Định dạng viền và căn chỉnh toàn bộ bảng
        $lastRow = max(5, $row - 1);
        $dataRange = "A5:{$lastCol}{$lastRow}";
        $sheet->getStyle($dataRange)->applyFromArray([
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'E2E8F0']],
            ],
            'font' => ['size' => 9],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);

        // Thu gọn độ rộng cột vừa với nội dung và tự tăng chiều cao header cho tiêu đề dài
        $minWidths = [3 => 12.0];
        foreach ($dateTimeColIndices as $dtColIdx) {
            $minWidths[$dtColIdx] = 17.0;
        }

        $this->fitColumnsAndHeaderHeight(
            sheet: $sheet,
            lastColIndex: $lastColIndex,
            headerRows: [4],
            dataRowRanges: $rows->isNotEmpty() ? [[5, $lastRow]] : [],
            minWidths: $minWidths,
            maxWidths: [5 => 36.0, 17 => 28.0, 21 => 34.0, ...$detailMaxWidths],
        );
    }

    /**
     * @param  Builder|Collection<int, Trip>  $trips
     * @return Collection<int, array<string, mixed>>
     */
    public function getTripSummaryRows(Builder|Collection $trips, bool $withDriverSplits = true): Collection
    {
        if ($trips instanceof Builder) {
            $trips = $trips
                ->with([
                    'vehicle',
                    'driver',
                    'orders.customer',
                    'orders.area',
                    'orders.pickupLocation',
                    'orders.deliveryPoints.location',
                    'orders.tripCheckpoints.deliveryPoint.location',
                    'checkpoints.deliveryPoint.location',
                    'startLocation.area',
                    'endLocation.area',
                ])
                ->get();
        }

        [$driverSplitsByTripId, $swapTimelinesByTripId] = $this->resolveTripDriverSplitsAndTimelines($trips, $withDriverSplits);
        $this->preloadJourneyRelations($trips);
        $routeTravelBenchmarks = RouteTravelTime::activeBenchmarkMap();
        $rows = collect();

        foreach ($trips as $trip) {
            $vehicle = $trip->vehicle;
            $driverName = $trip->resolveDriverName() ?? '';
            $driverSplits = $trip->id !== null ? ($driverSplitsByTripId[$trip->id] ?? []) : [];
            $swapTimeline = $trip->id !== null ? ($swapTimelinesByTripId[$trip->id] ?? null) : null;
            $orders = $trip->orders;

            // Nếu chuyến rỗng không có đơn hàng (Empty Run)
            if ($orders->isEmpty()) {
                $checkpoints = $trip->checkpoints;
                $cpA = $checkpoints->firstWhere('checkpoint_type', CheckpointType::Started);
                $tA = $cpA?->effectiveOccurredAt() ?? $trip->started_at;
                $tB = $tA;
                $cpC = $checkpoints->firstWhere('checkpoint_type', CheckpointType::Completed);
                $tC = $cpC?->effectiveOccurredAt() ?? $trip->completed_at;
                $tD = $tC;

                $startLoc = $trip->startLocation?->code ?? '';
                $endLoc = $trip->endLocation?->code ?? '';
                $journey = ($startLoc && $endLoc)
                    ? "{$startLoc} -> {$endLoc}"
                    : (trim("{$startLoc}{$endLoc}") ?: trim((string) ($trip->note ?? '')));

                $emptyStandardTravelMinutes = ($trip->start_location_id !== null && $trip->end_location_id !== null)
                    ? ($routeTravelBenchmarks["{$trip->start_location_id}:{$trip->end_location_id}"] ?? null)
                    : null;

                $rows->push($this->formatTripSummaryRowData(
                    trip: $trip,
                    order: null,
                    serviceType: 'Xe không hàng',
                    code: $trip->trip_code,
                    date: $tA ?? $trip->started_at ?? $trip->completed_at,
                    plateNumber: $vehicle?->plate_number,
                    journey: $journey,
                    timeA: $tA,
                    timeB: $tB,
                    timeC: $tC,
                    timeD: $tD,
                    customer: '',
                    warehouse: $endLoc,
                    vehicleOwner: $this->resolveVehicleOwnerValue($vehicle),
                    vehicleType: $vehicle?->vehicle_type?->value ?? '',
                    note: $trip->note ?? '',
                    isReturnTrip: true,
                    driverName: $driverName,
                    kmLoaded: 0,
                    kmEmpty: (float) ($trip->total_km_empty ?? $trip->total_km ?? 0),
                    pcs: 0,
                    gw: 0,
                    cargoType: '',
                    chargeableWeight: 0,
                    driverKmSplits: $driverSplits,
                    swapTimeline: $swapTimeline,
                    standardTravelMinutes: $emptyStandardTravelMinutes,
                    routeTravelBenchmarks: $routeTravelBenchmarks,
                    fromLocationId: $trip->start_location_id,
                    toLocationId: $trip->end_location_id,
                ));

                continue;
            }

            // Với các chuyến có đơn hàng
            foreach ($orders as $order) {
                $checkpoints = $order->tripCheckpoints->isNotEmpty() ? $order->tripCheckpoints : $trip->checkpoints;

                // Các mốc thời gian A, B, C, D (ưu tiên adjusted_at nếu đã hiệu chỉnh) — quét 1 vòng thay vì gọi firstWhere/where nhiều lần
                $cpA = null;
                $cpB = null;
                $cpC = null;
                $cpD = null;
                $checkpointDeliveryLocation = null;
                $checkpointDeliveryLocationId = null;

                foreach ($checkpoints as $cp) {
                    $type = $cp->getRawOriginal('checkpoint_type') ?? $cp->checkpoint_type?->value;
                    if ($type === 'arrived_pickup') {
                        $cpA ??= $cp;
                    } elseif ($type === 'left_pickup') {
                        $cpB ??= $cp;
                    } elseif ($type === 'arrived_delivery') {
                        $cpC ??= $cp;
                        if ($checkpointDeliveryLocation === null && $cp->deliveryPoint !== null) {
                            $checkpointDeliveryLocation = $cp->deliveryPoint->location?->code;
                            $checkpointDeliveryLocationId = $cp->deliveryPoint->location_id;
                        }
                    } elseif ($type === 'completed') {
                        $cpD = $cp;
                        if ($checkpointDeliveryLocation === null && $cp->deliveryPoint !== null) {
                            $checkpointDeliveryLocation = $cp->deliveryPoint->location?->code;
                            $checkpointDeliveryLocationId = $cp->deliveryPoint->location_id;
                        }
                    } elseif ($type === 'end') {
                        if ($checkpointDeliveryLocation === null && $cp->deliveryPoint !== null) {
                            $checkpointDeliveryLocation = $cp->deliveryPoint->location?->code;
                            $checkpointDeliveryLocationId = $cp->deliveryPoint->location_id;
                        }
                    }
                }

                $tA = $cpA?->effectiveOccurredAt()
                    ?? $order->planned_loading_at
                    ?? $trip->started_at;

                $tB = $cpB?->effectiveOccurredAt()
                    ?? $trip->started_at
                    ?? $tA;

                $tC = $cpC?->effectiveOccurredAt()
                    ?? $order->deliveryPoints->first()?->arrived_at;

                $tD = $cpD?->effectiveOccurredAt()
                    ?? $order->deliveryPoints->last()?->delivered_at
                    ?? $trip->completed_at;

                // Hành trình viết tắt
                $journey = $this->buildJourneyString($order, $trip, relationsLoaded: true);

                // Kho đóng trả hàng
                $orderedDeliveryPoints = $order->orderedDeliveryPoints();
                $warehouse = $orderedDeliveryPoints->first()?->location?->code
                    ?? $checkpointDeliveryLocation
                    ?? $trip->endLocation?->code
                    ?? $order->pickupLocation?->code
                    ?? '';

                $fromLocationId = $order->pickup_location_id ?? $trip->start_location_id;
                $toLocationId = $orderedDeliveryPoints->last()?->location_id
                    ?? $checkpointDeliveryLocationId
                    ?? $trip->end_location_id;
                $orderStandardTravelMinutes = ($fromLocationId !== null && $toLocationId !== null)
                    ? ($routeTravelBenchmarks["{$fromLocationId}:{$toLocationId}"] ?? null)
                    : null;

                $serviceType = $order->type === OrderType::Hhhk ? 'HHHK' : 'Hàng ngoài';

                $rows->push($this->formatTripSummaryRowData(
                    trip: $trip,
                    order: $order,
                    serviceType: $serviceType,
                    code: $order->order_code ?: $trip->trip_code,
                    date: $tA ?? $order->planned_loading_at ?? $trip->started_at ?? $trip->completed_at,
                    plateNumber: $vehicle?->plate_number,
                    journey: $journey,
                    timeA: $tA,
                    timeB: $tB,
                    timeC: $tC,
                    timeD: $tD,
                    customer: $order->customer?->code ?? $order->customer?->name ?? '',
                    warehouse: $warehouse,
                    vehicleOwner: $this->resolveVehicleOwnerValue($vehicle),
                    vehicleType: $vehicle?->vehicle_type?->value ?? '',
                    note: $order->notes ?? $trip->note ?? '',
                    isReturnTrip: (bool) $order->is_return_trip,
                    driverName: $driverName,
                    kmLoaded: (float) ($order->loaded_km ?? $trip->total_km_loaded ?? 0),
                    kmEmpty: (float) ($trip->total_km_empty ?? 0),
                    pcs: (int) ($order->total_packages ?? 0),
                    gw: (float) ($order->total_weight ?? 0),
                    cargoType: $order->cargo_type?->value ?? ($order->cargo_type instanceof CargoType ? $order->cargo_type->getLabel() : ''),
                    chargeableWeight: (float) ($order->chargeable_weight ?? 0),
                    driverKmSplits: $driverSplits,
                    swapTimeline: $swapTimeline,
                    standardTravelMinutes: $orderStandardTravelMinutes,
                    routeTravelBenchmarks: $routeTravelBenchmarks,
                    fromLocationId: $fromLocationId,
                    toLocationId: $toLocationId,
                ));
            }
        }

        return $rows;
    }

    /**
     * Thời lượng (phút) từ các mốc thời gian: đóng hàng A → xe chạy B → đến C → hạ hàng D.
     * Mặc định `$unmannedGaps = []`: các cột thời gian phục vụ của chuyến xe không trừ khoảng trống giao ca
     * để khớp với form chi tiết chuyến; khoảng trống giao ca chỉ được trừ riêng cho giờ chờ từng tài xế.
     *
     * @param  list<array{start: Carbon, end: Carbon, minutes?: int}>  $unmannedGaps
     * @param  array<string, int>  $routeTravelBenchmarks
     * @return array{
     *     time_loading: ?int,
     *     time_travel: ?int,
     *     time_moving: ?int,
     *     time_warehouse_entry: ?int,
     *     time_unloading: ?int,
     *     time_waiting_22h: int,
     *     time_total_trip: ?int,
     *     raw_time_loading: ?int,
     *     raw_time_unloading: ?int,
     *     loading_intervals: list<array{0: Carbon, 1: Carbon}>,
     *     travel_intervals: list<array{0: Carbon, 1: Carbon}>,
     *     unloading_intervals: list<array{0: Carbon, 1: Carbon}>
     * }
     */
    public function tripDurations(
        ?Carbon $timeA,
        ?Carbon $timeB,
        ?Carbon $timeC,
        ?Carbon $timeD,
        ?Order $order = null,
        ?Trip $trip = null,
        array $unmannedGaps = [],
        array $routeTravelBenchmarks = [],
        ?int $fromLocationId = null,
        ?int $toLocationId = null,
    ): array {
        $minute = fn (?Carbon $t): ?Carbon => $t?->copy()->second(0);
        $mA = $minute($timeA);
        $mB = $minute($timeB);
        $mC = $minute($timeC);
        $mD = $minute($timeD);

        $rawTime1 = ($mA && $mB) ? (int) abs($mB->diffInMinutes($mA)) : null;
        $time1 = ($mA && $mB)
            ? ($mB->gte($mA) ? TripSwapTimelineService::subtractGaps($mA, $mB, $unmannedGaps) : (int) abs($mB->diffInMinutes($mA)))
            : null;
        $loadingIntervals = ($mA && $mB && $mB->gt($mA)) ? [[$mA, $mB]] : [];

        if ($order !== null) {
            if (! $order->relationLoaded('deliveryPoints')) {
                $order->loadMissing(['deliveryPoints.location', 'tripCheckpoints']);
            }

            if ($order->deliveryPoints->count() > 1) {
                $checkpoints = $order->relationLoaded('tripCheckpoints') && $order->tripCheckpoints->isNotEmpty()
                    ? $order->tripCheckpoints
                    : (($trip && $trip->relationLoaded('checkpoints')) ? $trip->checkpoints : collect());

                $timelines = $this->extractChronologicalDeliveryPointTimelines($order, $checkpoints);

                $totalTravel = 0;
                $totalMoving = 0;
                $totalWarehouseEntry = 0;
                $hasTravel = false;
                $travelIntervals = [];
                $totalUnloading = 0;
                $rawTotalUnloading = 0;
                $hasUnloading = false;
                $unloadingIntervals = [];
                $cursor = $mB;
                $prevLocationId = $fromLocationId ?? $order->pickup_location_id ?? $trip?->start_location_id;
                $time4 = 0;

                foreach ($timelines as $entry) {
                    $dpC = $entry['arrived']?->copy()->second(0);
                    $dpD = $entry['delivered']?->copy()->second(0);
                    $dpLocationId = $entry['dp']->location_id;

                    // Chặng di chuyển tới điểm này (tách TG di chuyển & TG vào kho theo từng chặng thực tế)
                    if ($dpC) {
                        if ($cursor) {
                            $legTravel = $dpC->gt($cursor)
                                ? (TripSwapTimelineService::subtractGaps($cursor, $dpC, $unmannedGaps) ?? 0)
                                : 0;
                            if ($dpC->gt($cursor)) {
                                $totalTravel += $legTravel;
                                $travelIntervals[] = [$cursor, $dpC];
                            }

                            $legSplit = TravelTimeFormula::splitTravel(
                                $legTravel,
                                TravelTimeFormula::standardMinutes($routeTravelBenchmarks, $prevLocationId, $dpLocationId),
                            );
                            $totalMoving += $legSplit['moving'];
                            $totalWarehouseEntry += $legSplit['warehouse_entry'];
                            $hasTravel = true;
                        }

                        if ($cursor === null || $dpC->gt($cursor)) {
                            $cursor = $dpC;
                        }
                    }

                    // Chặng hạ hàng tại điểm này (không cộng trùng khoảng thời gian đã tính ở điểm trước)
                    if ($dpC && $dpD) {
                        $unloadStart = ($cursor && $cursor->gt($dpC)) ? $cursor : $dpC;
                        if ($dpD->gt($unloadStart)) {
                            $unloadingHere = TripSwapTimelineService::subtractGaps($unloadStart, $dpD, $unmannedGaps) ?? 0;
                            $rawTotalUnloading += (int) $unloadStart->diffInMinutes($dpD);
                            $unloadingIntervals[] = [$unloadStart, $dpD];
                        } else {
                            $unloadingHere = 0;
                        }
                        $totalUnloading += $unloadingHere;
                        $hasUnloading = true;

                        // Kiểm tra điểm này có bị cắt 22:00 không
                        $cutoff22 = $dpC->copy()->setTime(22, 0, 0);
                        $isArrivalBefore22 = $dpC->lt($cutoff22);
                        $isUnloadingAfter22 = $dpD->gte($cutoff22) || $dpD->isAfter($dpC->copy()->endOfDay());

                        if ($isArrivalBefore22 && $isUnloadingAfter22 && $time4 === 0) {
                            $waitStart = $unloadStart->gt($cutoff22) ? $cutoff22 : $unloadStart;
                            $waitTo22 = TripSwapTimelineService::subtractGaps($waitStart, $cutoff22, $unmannedGaps) ?? 0;
                            $time4 = ($time1 ?? 0) + $totalTravel + ($totalUnloading - $unloadingHere) + $waitTo22;
                        }

                        if ($dpD->gt($unloadStart)) {
                            $cursor = $dpD;
                        }
                    } elseif ($dpD && ($cursor === null || $dpD->gt($cursor))) {
                        $cursor = $dpD;
                    }

                    if ($dpLocationId !== null) {
                        $prevLocationId = $dpLocationId;
                    }
                }

                $time2 = $hasTravel ? $totalTravel : null;
                $time3 = $hasUnloading ? $totalUnloading : null;

                return [
                    'time_loading' => $time1,
                    'time_travel' => $time2,
                    'time_moving' => $hasTravel ? $totalMoving : null,
                    'time_warehouse_entry' => $hasTravel ? $totalWarehouseEntry : null,
                    'time_unloading' => $time3,
                    'time_waiting_22h' => $time4,
                    'time_total_trip' => ($time1 !== null || $time2 !== null || $time3 !== null)
                        ? (($time1 ?? 0) + ($time2 ?? 0) + ($time3 ?? 0))
                        : null,
                    'raw_time_loading' => $rawTime1,
                    'raw_time_unloading' => $hasUnloading ? $rawTotalUnloading : null,
                    'loading_intervals' => $loadingIntervals,
                    'travel_intervals' => $travelIntervals,
                    'unloading_intervals' => $unloadingIntervals,
                ];
            }
        }

        $time2 = ($mB && $mC)
            ? ($mC->gte($mB) ? TripSwapTimelineService::subtractGaps($mB, $mC, $unmannedGaps) : (int) abs($mC->diffInMinutes($mB)))
            : null;
        $travelIntervals = ($mB && $mC && $mC->gt($mB)) ? [[$mB, $mC]] : [];
        $singleSplit = $time2 === null
            ? null
            : TravelTimeFormula::splitTravel($time2, TravelTimeFormula::standardMinutes($routeTravelBenchmarks, $fromLocationId, $toLocationId));
        $timeMoving = $singleSplit['moving'] ?? null;
        $timeWarehouseEntry = $singleSplit['warehouse_entry'] ?? null;
        $rawTime3 = ($mC && $mD) ? (int) abs($mD->diffInMinutes($mC)) : null;
        $time3 = ($mC && $mD)
            ? ($mD->gte($mC) ? TripSwapTimelineService::subtractGaps($mC, $mD, $unmannedGaps) : (int) abs($mD->diffInMinutes($mC)))
            : null;
        $unloadingIntervals = ($mC && $mD && $mD->gt($mC)) ? [[$mC, $mD]] : [];

        // Thời gian cắt 22:00: Nếu thời gian hạ hàng D >= 22:00 và thời gian đến C < 22:00
        // thì lấy: TG đóng (1) + TG chạy (2) + (22:00 - C sau khi trừ khoảng giao ca nếu có)
        $time4 = 0;
        if ($mC && $mD) {
            $cutoff22 = $mC->copy()->setTime(22, 0, 0);
            $isArrivalBefore22 = $mC->lt($cutoff22);
            $isUnloadingAfter22 = $mD->gte($cutoff22) || $mD->isAfter($mC->copy()->endOfDay());

            if ($isArrivalBefore22 && $isUnloadingAfter22) {
                $waitTo22 = TripSwapTimelineService::subtractGaps($mC, $cutoff22, $unmannedGaps) ?? 0;
                $time4 = ($time1 ?? 0) + ($time2 ?? 0) + $waitTo22;
            }
        }

        return [
            'time_loading' => $time1,
            'time_travel' => $time2,
            'time_moving' => $timeMoving,
            'time_warehouse_entry' => $timeWarehouseEntry,
            'time_unloading' => $time3,
            'time_waiting_22h' => $time4,
            'time_total_trip' => ($time1 !== null || $time2 !== null || $time3 !== null)
                ? (($time1 ?? 0) + ($time2 ?? 0) + ($time3 ?? 0))
                : null,
            'raw_time_loading' => $rawTime1,
            'raw_time_unloading' => $rawTime3,
            'loading_intervals' => $loadingIntervals,
            'travel_intervals' => $travelIntervals,
            'unloading_intervals' => $unloadingIntervals,
        ];
    }

    /**
     * Định dạng số phút sang tổng số phút dạng số (ví dụ: 90, 45, 0).
     */
    public function formatDuration(?int $minutes): string
    {
        if ($minutes === null) {
            return '';
        }

        if ($minutes <= 0) {
            return '0';
        }

        return (string) $minutes;
    }

    private function formatDurationCell(?int $minutes): int|string
    {
        return $minutes === null ? '' : max(0, $minutes);
    }

    /**
     * @param  Builder|Collection<int, Order>  $orders
     * @return Collection<int, array<string, mixed>>
     */
    public function getTripSummaryRowsFromOrders(Builder|Collection $orders): Collection
    {
        if ($orders instanceof Builder) {
            $orders = $orders->with([
                'customer',
                'area',
                'pickupLocation',
                'deliveryPoints.location',
                'trip.vehicle',
                'trip.driver',
                'trip.checkpoints.deliveryPoint.location',
                'tripCheckpoints.deliveryPoint.location',
            ])->get();
        }

        $trips = $this->convertOrdersToTripsCollection($orders);

        return $this->getTripSummaryRows($trips);
    }

    /**
     * @return array<string, mixed>
     */
    public function formatTripSummaryRowData(
        Trip $trip,
        ?Order $order,
        string $serviceType,
        string $code,
        ?Carbon $date,
        ?string $plateNumber,
        string $journey,
        ?Carbon $timeA,
        ?Carbon $timeB,
        ?Carbon $timeC,
        ?Carbon $timeD,
        string $customer,
        string $warehouse,
        string $vehicleOwner,
        string $vehicleType,
        string $note,
        bool $isReturnTrip,
        string $driverName,
        float $kmLoaded,
        float $kmEmpty,
        int $pcs,
        float $gw,
        string $cargoType,
        float $chargeableWeight,
        array $driverKmSplits = [],
        ?array $swapTimeline = null,
        ?int $standardTravelMinutes = null,
        array $routeTravelBenchmarks = [],
        ?int $fromLocationId = null,
        ?int $toLocationId = null,
    ): array {
        $ownerLabel = match ($vehicleOwner) {
            'company', VehicleOwnerType::Company->value => 'Xe công ty',
            'rent', VehicleOwnerType::Rent->value => 'Xe thuê',
            default => $vehicleOwner ?: 'Xe công ty',
        };

        $typeLabel = match ($vehicleType) {
            'normal', VehicleType::Normal->value => 'Xe thường',
            'cold', VehicleType::Cold->value => 'Xe lạnh',
            'container', VehicleType::Container->value => 'Container',
            default => VehicleType::tryFrom((string) $vehicleType)?->getLabel() ?? ($vehicleType ?: 'Xe thường'),
        };

        $statusEnum = $trip->status instanceof TripStatus
            ? $trip->status
            : (is_string($trip->status) ? TripStatus::tryFrom($trip->status) : null);

        $tripStatusLabel = match ($statusEnum) {
            TripStatus::Completed => 'Hoàn thành',
            TripStatus::Cancelled => 'Đã huỷ',
            null => '',
            default => 'Chưa hoàn thành ('.$statusEnum->getLabel().')',
        };

        $unmannedGaps = $swapTimeline['unmanned_gaps'] ?? [];
        // Các cột thời gian phục vụ của chuyến xe giữ nguyên thời gian thực tế (không trừ khoảng trống giao ca)
        // để khớp 100% với form chi tiết chuyến; khoảng trống giao ca chỉ trừ ở giờ chờ từng tài xế.
        $durations = $this->tripDurations(
            $timeA,
            $timeB,
            $timeC,
            $timeD,
            $order,
            $trip,
            [],
            $routeTravelBenchmarks,
            $fromLocationId,
            $toLocationId,
        );
        $loadingIntervals = $durations['loading_intervals'];
        $travelIntervals = $durations['travel_intervals'];
        $unloadingIntervals = $durations['unloading_intervals'];
        unset($durations['loading_intervals'], $durations['travel_intervals'], $durations['unloading_intervals']);

        $actualTravel = $durations['time_travel'];
        if ($routeTravelBenchmarks !== []) {
            $timeMoving = $durations['time_moving'];
            $timeWarehouseEntry = $durations['time_warehouse_entry'];
        } else {
            $fallbackSplit = $actualTravel === null ? null : TravelTimeFormula::splitTravel($actualTravel, $standardTravelMinutes);
            $timeMoving = $fallbackSplit['moving'] ?? null;
            $timeWarehouseEntry = $fallbackSplit['warehouse_entry'] ?? null;
        }

        $area = $this->resolveAreaLabel($order?->area ?? $trip->endLocation?->area ?? $trip->startLocation?->area);

        // Khu vực ASG (HHHK, 1 điểm trả): xe đứng chờ trong bãi ASG rồi mới chạy, nên phần vượt định mức
        // tính là chờ lấy hàng (đóng hàng) thay vì vào kho; mốc di chuyển TB = đến − định mức. Tổng chuyến giữ nguyên.
        // (chị Tốt chốt 11/12/2026)
        $averageMovingAt = null;
        if ($area === 'ASG'
            && $order !== null && ! $order->isExternal() && $order->deliveryPoints->count() <= 1
            && $timeC !== null && $timeMoving !== null && ($timeWarehouseEntry ?? 0) > 0
            && $durations['time_loading'] !== null) {
            $durations['time_loading'] += $timeWarehouseEntry;
            $durations['raw_time_loading'] = ($durations['raw_time_loading'] ?? 0) + $timeWarehouseEntry;
            $durations['time_travel'] = $timeMoving;
            $timeWarehouseEntry = 0;
            // Lưu dạng chuỗi giờ app: Carbon trong dòng bị JSON hoá (cache, xuất qua hàng đợi) sẽ thành UTC, lệch 7 giờ.
            $averageMovingAt = $timeC->copy()->second(0)->subMinutes($timeMoving)->toDateTimeString();
        }

        $wholeTripWait = TripSwapTimelineService::driverWaitingMinutes(
            ['start_at' => null, 'end_at' => null],
            $loadingIntervals,
            $unloadingIntervals,
            $unmannedGaps,
            $travelIntervals,
        );
        $waitingMinutes = ($durations['time_loading'] !== null || $durations['time_travel'] !== null || $durations['time_unloading'] !== null)
            ? $wholeTripWait['total']
            : null;
        $waitingDetail = $wholeTripWait['detail'];

        if (count($driverKmSplits) >= 2 && $swapTimeline !== null) {
            $timelineDrivers = $swapTimeline['drivers'] ?? [];
            $finalEnd = $timeD ?? $trip->completed_at;
            $driverCount = count($driverKmSplits);

            foreach ($driverKmSplits as $idx => $split) {
                $window = $timelineDrivers[$idx] ?? ['start_at' => null, 'end_at' => null];
                $wait = TripSwapTimelineService::driverWaitingMinutes(
                    $window,
                    $loadingIntervals,
                    $unloadingIntervals,
                    $unmannedGaps,
                    $travelIntervals,
                );

                $startedAt = $idx === 0 ? $timeA : ($window['start_at'] ?? null);
                $endedAt = $idx < $driverCount - 1 ? ($window['end_at'] ?? null) : $finalEnd;

                $driverKmSplits[$idx]['started_at'] = $startedAt?->toDateTimeString();
                $driverKmSplits[$idx]['ended_at'] = $endedAt?->toDateTimeString();
                $driverKmSplits[$idx]['waiting_loading_minutes'] = $wait['loading'];
                $driverKmSplits[$idx]['waiting_travel_minutes'] = $wait['travel'];
                $driverKmSplits[$idx]['waiting_unloading_minutes'] = $wait['unloading'];
                $driverKmSplits[$idx]['waiting_minutes'] = $wait['total'];
                $driverKmSplits[$idx]['waiting_detail'] = $wait['detail'];
            }
        }

        return [
            'trip_id' => $trip->id,
            'trip_status' => $tripStatusLabel,
            'order_id' => $order?->id,
            'customer_id' => $order?->customer_id,
            'area_id' => $order?->area_id ?? $trip->endLocation?->area_id ?? $trip->startLocation?->area_id,
            'service_type' => $serviceType,
            'code' => $code,
            'date' => $date,
            'plate_number' => $plateNumber,
            'journey' => $journey,
            'area' => $area,
            'time_a' => $timeA,
            'time_b' => $timeB,
            'time_c' => $timeC,
            'time_d' => $timeD,
            ...$durations,
            'time_moving' => $timeMoving,
            'time_warehouse_entry' => $timeWarehouseEntry,
            'time_average_moving' => $averageMovingAt,
            'waiting_minutes' => $waitingMinutes,
            'waiting_detail' => $waitingDetail,
            'swap_gap_minutes' => (int) ($swapTimeline['total_gap_minutes'] ?? 0),
            'customer' => $customer,
            'warehouse' => $this->resolveSummaryCargoWarehouse($warehouse, $journey),
            'vehicle_owner' => $ownerLabel,
            'vehicle_type' => $typeLabel,
            'note' => $note,
            'is_return_trip' => $isReturnTrip,
            'driver_name' => $driverName,
            'driver_km_splits' => $driverKmSplits,
            'km_loaded' => $kmLoaded,
            'km_empty' => $kmEmpty,
            'pcs' => $pcs,
            'gw' => $gw,
            'cargo_type' => $cargoType,
            'chargeable_weight' => $chargeableWeight,
        ];
    }

    private function resolveVehicleOwnerValue(?Vehicle $vehicle): string
    {
        if (! $vehicle) {
            return '';
        }

        if ($vehicle->type === VehicleOwnerType::Rent) {
            $owner = trim((string) ($vehicle->owner ?? ''));

            return $owner !== '' ? $owner : VehicleOwnerType::Rent->value;
        }

        return $vehicle->type?->value ?? '';
    }

    private function resolveAreaLabel(?Area $area): string
    {
        if (! $area) {
            return '';
        }

        if ($area->code === 'PROVINCE') {
            return 'Điểm khác';
        }

        return (string) ($area->code ?: $area->name ?: '');
    }

    /**
     * Tách km có hàng / không hàng và timeline đảo lái (gồm khoảng trống giao ca) theo từng chuyến trong 1 lần nạp batch.
     *
     * @param  Collection<int, Trip>  $trips
     * @return array{
     *     0: array<int, list<array{driver_id: int, driver_name: string, km_loaded: float, km_empty: float, started_at: ?string, ended_at: ?string}>>,
     *     1: array<int, array{unmanned_gaps: list<array{start: Carbon, end: Carbon, minutes: int}>, total_gap_minutes: int, drivers: list<array{driver_id: int, start_at: ?Carbon, end_at: ?Carbon, swap_at: ?Carbon}>}>
     * }
     */
    private function resolveTripDriverSplitsAndTimelines(Collection $trips, bool $withDriverSplits = true): array
    {
        $tripIds = $trips->pluck('id')->filter()->unique()->values()->all();
        if ($tripIds === []) {
            return [[], []];
        }

        $swapTripIds = DriverSwap::whereIn('trip_id', $tripIds)
            ->distinct()
            ->pluck('trip_id')
            ->merge(
                TripCheckpoint::whereIn('trip_id', $tripIds)
                    ->where('checkpoint_type', CheckpointType::DriverSwap)
                    ->distinct()
                    ->pluck('trip_id')
            )
            ->unique()
            ->flip();

        if ($swapTripIds->isEmpty()) {
            return [[], []];
        }

        $swappedTrips = $trips->filter(fn (Trip $trip): bool => $trip->id !== null && $swapTripIds->has($trip->id));
        $kmDataByTrip = TripKmData::forTrips($swappedTrips);
        $timelinesByTripId = app(TripSwapTimelineService::class)->forTrips($swappedTrips, $kmDataByTrip);

        if (! $withDriverSplits || $timelinesByTripId === []) {
            return [[], $timelinesByTripId];
        }

        $allDriverIds = [];
        foreach ($timelinesByTripId as $timeline) {
            foreach ($timeline['drivers'] as $driverInfo) {
                $allDriverIds[$driverInfo['driver_id']] = true;
            }
        }

        $driverNames = User::whereIn('id', array_keys($allDriverIds))->pluck('name', 'id');
        $tripsById = $trips->whereNotNull('id')->keyBy('id');
        $splitsByTripId = [];

        foreach ($timelinesByTripId as $tripId => $timeline) {
            $trip = $tripsById->get($tripId);
            if (! $trip) {
                continue;
            }

            $tripKmData = $kmDataByTrip[$tripId];
            $runs = TripKmSplitService::driverRuns($trip, $tripKmData);
            $splits = [];

            foreach ($timeline['drivers'] as $idx => $driverInfo) {
                $driverId = $driverInfo['driver_id'];
                // Km theo đúng lượt cầm lái (A → B → A: hai lượt của A tách riêng).
                $km = ($runs[$idx]['driver_id'] ?? null) === $driverId
                    ? $runs[$idx]
                    : TripKmSplitService::driverKm($trip, $driverId, $tripKmData);
                $splits[] = [
                    'driver_id' => $driverId,
                    'driver_name' => trim((string) ($driverNames->get($driverId) ?? '')),
                    'km_loaded' => round((float) $km['total_km_loaded'], 1),
                    'km_empty' => round((float) $km['total_km_empty'], 1),
                    'started_at' => $driverInfo['start_at']?->toDateTimeString(),
                    'ended_at' => $driverInfo['end_at']?->toDateTimeString(),
                ];
            }

            $splitsByTripId[$tripId] = $splits;
        }

        return [$splitsByTripId, $timelinesByTripId];
    }

    private function formatSplitDateTime(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $carbon = $value instanceof Carbon ? $value : Carbon::parse((string) $value);

        return $carbon->format('d/m/Y H:i');
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function writeTripSummaryRowFromData(Worksheet $sheet, int $row, array $data, int $maxSwapDrivers = 1, bool $includeStatusColumn = false): void
    {
        $date = $data['date'] instanceof Carbon ? $data['date'] : ($data['date'] ? Carbon::parse($data['date']) : null);
        $timeA = $data['time_a'] instanceof Carbon ? $data['time_a'] : ($data['time_a'] ? Carbon::parse($data['time_a']) : null);
        $timeB = $data['time_b'] instanceof Carbon ? $data['time_b'] : ($data['time_b'] ? Carbon::parse($data['time_b']) : null);
        $timeC = $data['time_c'] instanceof Carbon ? $data['time_c'] : ($data['time_c'] ? Carbon::parse($data['time_c']) : null);
        $timeD = $data['time_d'] instanceof Carbon ? $data['time_d'] : ($data['time_d'] ? Carbon::parse($data['time_d']) : null);

        $sheet->setCellValue("A{$row}", $data['service_type'] ?? '');
        $sheet->setCellValue("B{$row}", $data['code'] ?? '');
        $sheet->setCellValue("C{$row}", $date ? $date->format('d/m/Y') : '');
        $sheet->setCellValue("D{$row}", $data['plate_number'] ?? '');

        // Tab "Bảng tổng hợp chuyến phục vụ": nếu giao nhiều điểm, chỉ hiển thị điểm lấy và điểm trả cuối cùng
        $rawJourney = (string) ($data['journey'] ?? '');
        $journeyParts = $this->splitJourneyParts($rawJourney);
        $journey = count($journeyParts) > 2
            ? $journeyParts[0].' -> '.end($journeyParts)
            : $rawJourney;
        $sheet->setCellValue("E{$row}", $journey);
        $sheet->setCellValue("F{$row}", $timeA ? $timeA->format('d/m/Y H:i') : '');
        $sheet->setCellValue("G{$row}", $timeB ? $timeB->format('d/m/Y H:i') : '');
        $sheet->setCellValue("I{$row}", $timeC ? $timeC->format('d/m/Y H:i') : '');
        $sheet->setCellValue("J{$row}", $timeD ? $timeD->format('d/m/Y H:i') : '');

        $movingMinutes = array_key_exists('time_moving', $data)
            ? ($data['time_moving'] !== null ? (int) $data['time_moving'] : null)
            : ($data['time_travel'] !== null ? (int) $data['time_travel'] : null);

        // Cột H "TG di chuyển trung bình" — công thức ở TravelTimeFormula::standardArrival().
        // ponytail: với đơn nhiều điểm trả dùng tổng TG di chuyển các chặng, chỉ là mốc ước lượng.
        // Khu vực ASG: mốc đã tính sẵn = đến − định mức (xem formatTripSummaryRowData).
        $averageArrival = filled($data['time_average_moving'] ?? null)
            ? Carbon::parse($data['time_average_moving'])
            : ($timeB ? TravelTimeFormula::standardArrival($timeB, $movingMinutes, $timeC) : null);
        $sheet->setCellValue("H{$row}", $averageArrival ? $averageArrival->format('d/m/Y H:i') : '');
        $warehouseEntryMinutes = array_key_exists('time_warehouse_entry', $data)
            ? ($data['time_warehouse_entry'] !== null ? (int) $data['time_warehouse_entry'] : null)
            : ($data['time_travel'] !== null ? 0 : null);

        $sheet->setCellValue("K{$row}", $this->formatDurationCell($data['time_loading'] !== null ? (int) $data['time_loading'] : null));
        $sheet->setCellValue("L{$row}", $this->formatDurationCell($movingMinutes));
        $sheet->setCellValue("M{$row}", $this->formatDurationCell($warehouseEntryMinutes));
        $sheet->setCellValue("N{$row}", $this->formatDurationCell($data['time_unloading'] !== null ? (int) $data['time_unloading'] : null));
        $sheet->setCellValue("O{$row}", ($data['time_waiting_22h'] ?? 0) > 0 ? (int) $data['time_waiting_22h'] : 0);
        $sheet->setCellValue("P{$row}", $this->formatDurationCell($data['time_total_trip'] !== null ? (int) $data['time_total_trip'] : null));

        $sheet->setCellValue("Q{$row}", $data['customer'] ?? '');
        $sheet->setCellValue("R{$row}", $this->resolveSummaryCargoWarehouse((string) ($data['warehouse'] ?? ''), $rawJourney));
        $sheet->setCellValue("S{$row}", $data['vehicle_owner'] ?? '');
        $sheet->setCellValue("T{$row}", $data['vehicle_type'] ?? '');
        $sheet->setCellValue("U{$row}", $data['note'] ?? '');
        $sheet->setCellValue("V{$row}", ($data['is_return_trip'] ?? false) ? 'Hàng quay đầu' : '');

        $splits = is_array($data['driver_km_splits'] ?? null) ? $data['driver_km_splits'] : [];
        $hasSwap = count($splits) >= 2;
        if ($hasSwap) {
            $primarySplit = $splits[0];
            $primaryDriverName = ($primarySplit['driver_name'] ?? '') !== ''
                ? $primarySplit['driver_name']
                : ($data['driver_name'] ?? '');
            $primaryKmLoaded = (float) ($primarySplit['km_loaded'] ?? 0);
            $primaryKmEmpty = (float) ($primarySplit['km_empty'] ?? 0);
            $primaryWaiting = isset($primarySplit['waiting_minutes']) ? (int) $primarySplit['waiting_minutes'] : null;
            $primaryWaitingDetail = (string) ($primarySplit['waiting_detail'] ?? '');
            $firstSwapTime = $this->formatSplitDateTime($primarySplit['ended_at'] ?? null);
            $extraSplits = array_slice($splits, 1);
        } else {
            $primaryDriverName = $data['driver_name'] ?? '';
            $primaryKmLoaded = (float) ($data['km_loaded'] ?? 0);
            $primaryKmEmpty = (float) ($data['km_empty'] ?? 0);
            $fallbackWait = ($data['time_loading'] !== null || $data['time_travel'] !== null || $data['time_unloading'] !== null)
                ? ((int) ($data['time_loading'] ?? 0) + (int) ($data['time_travel'] ?? 0) + (int) ($data['time_unloading'] ?? 0))
                : null;
            $primaryWaiting = array_key_exists('waiting_minutes', $data)
                ? ($data['waiting_minutes'] !== null ? (int) $data['waiting_minutes'] : null)
                : $fallbackWait;
            $primaryWaitingDetail = (string) ($data['waiting_detail'] ?? '');
            $firstSwapTime = '';
            $extraSplits = [];
        }

        $sheet->setCellValue("W{$row}", ($data['pcs'] ?? 0) > 0 ? $data['pcs'] : '');
        $sheet->setCellValue("X{$row}", ($data['gw'] ?? 0) > 0 ? $data['gw'] : '');
        $sheet->setCellValue("Y{$row}", $data['cargo_type'] ?? '');
        $sheet->setCellValue("Z{$row}", ($data['chargeable_weight'] ?? 0) > 0 ? $data['chargeable_weight'] : '');
        $sheet->setCellValue("AA{$row}", $data['area'] ?? '');

        $sheet->setCellValue("AB{$row}", $primaryDriverName);
        $sheet->setCellValue("AC{$row}", $primaryKmLoaded > 0 ? $primaryKmLoaded : 0);
        $sheet->setCellValue("AD{$row}", $primaryKmEmpty > 0 ? $primaryKmEmpty : 0);
        $sheet->setCellValue("AE{$row}", $this->formatDurationCell($primaryWaiting));
        $sheet->setCellValue("AF{$row}", $primaryWaitingDetail);
        $sheet->setCellValue("AG{$row}", $firstSwapTime);

        for ($slot = 0; $slot < $maxSwapDrivers; $slot++) {
            $baseColIdx = 34 + ($slot * 7);
            $nameCol = Coordinate::stringFromColumnIndex($baseColIdx);
            $loadedCol = Coordinate::stringFromColumnIndex($baseColIdx + 1);
            $emptyCol = Coordinate::stringFromColumnIndex($baseColIdx + 2);
            $takeoverCol = Coordinate::stringFromColumnIndex($baseColIdx + 3);
            $endTimeCol = Coordinate::stringFromColumnIndex($baseColIdx + 4);
            $waitCol = Coordinate::stringFromColumnIndex($baseColIdx + 5);
            $detailCol = Coordinate::stringFromColumnIndex($baseColIdx + 6);
            $swapSplit = $extraSplits[$slot] ?? null;

            $sheet->setCellValue("{$nameCol}{$row}", $swapSplit['driver_name'] ?? '');
            $sheet->setCellValue("{$loadedCol}{$row}", $swapSplit !== null ? (($swapSplit['km_loaded'] ?? 0) > 0 ? $swapSplit['km_loaded'] : 0) : '');
            $sheet->setCellValue("{$emptyCol}{$row}", $swapSplit !== null ? (($swapSplit['km_empty'] ?? 0) > 0 ? $swapSplit['km_empty'] : 0) : '');
            $sheet->setCellValue("{$takeoverCol}{$row}", $swapSplit ? $this->formatSplitDateTime($swapSplit['started_at'] ?? null) : '');
            $sheet->setCellValue("{$endTimeCol}{$row}", $swapSplit ? $this->formatSplitDateTime($swapSplit['ended_at'] ?? null) : '');
            $sheet->setCellValue("{$waitCol}{$row}", $swapSplit !== null ? max(0, (int) ($swapSplit['waiting_minutes'] ?? 0)) : '');
            $sheet->setCellValue("{$detailCol}{$row}", $swapSplit !== null ? (string) ($swapSplit['waiting_detail'] ?? '') : '');
            $sheet->getStyle("{$loadedCol}{$row}:{$emptyCol}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            $sheet->getStyle("{$takeoverCol}{$row}:{$waitCol}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        if ($includeStatusColumn) {
            $statusCol = Coordinate::stringFromColumnIndex(34 + ($maxSwapDrivers * 7));
            $sheet->setCellValue("{$statusCol}{$row}", $data['trip_status'] ?? '');
            $sheet->getStyle("{$statusCol}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        // Căn giữa các cột mã, ngày, BSX, thời gian
        $sheet->getStyle("A{$row}:D{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("F{$row}:P{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("S{$row}:T{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("V{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("W{$row}:X{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->getStyle("Y{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("Z{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->getStyle("AA{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("AC{$row}:AD{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        $sheet->getStyle("AE{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("AG{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
    }

    /**
     * Tách chuỗi hành trình thành danh sách các điểm theo thứ tự.
     *
     * @return array<int, string>
     */
    private function splitJourneyParts(string $journey): array
    {
        if (! str_contains($journey, ' -> ')) {
            $trimmed = trim($journey);

            return $trimmed !== '' ? [$trimmed] : [];
        }

        return array_values(array_filter(array_map('trim', explode(' -> ', $journey))));
    }

    /**
     * Cột "Kho đóng/trả" trên bảng và Excel "Bảng tổng hợp chuyến phục vụ":
     * chỉ hiển thị khi điểm lấy hàng hoặc điểm giao hàng thuộc ACSV, ALSC, NCTS; còn lại để trống.
     */
    private function resolveSummaryCargoWarehouse(string $warehouse, string $journey): string
    {
        $warehouseCode = mb_strtoupper(trim($warehouse));
        if (in_array($warehouseCode, self::ALLOWED_SUMMARY_WAREHOUSES, true)) {
            return $warehouseCode;
        }

        $journeyParts = $this->splitJourneyParts($journey);

        // Ưu tiên điểm giao hàng (từ phần tử thứ 2 trong journey) rồi mới đến điểm lấy hàng.
        $orderedCandidates = count($journeyParts) > 1
            ? [...array_slice($journeyParts, 1), $journeyParts[0]]
            : $journeyParts;

        foreach ($orderedCandidates as $part) {
            $code = mb_strtoupper(trim($part));
            if (in_array($code, self::ALLOWED_SUMMARY_WAREHOUSES, true)) {
                return $code;
            }
        }

        return '';
    }

    protected function writeTripSummaryRow(
        Worksheet $sheet,
        int $row,
        string $serviceType,
        string $code,
        ?Carbon $date,
        ?string $plateNumber,
        string $journey,
        ?Carbon $timeA,
        ?Carbon $timeB,
        ?Carbon $timeC,
        ?Carbon $timeD,
        string $customer,
        string $warehouse,
        string $vehicleOwner,
        string $vehicleType,
        string $note,
        bool $isReturnTrip,
        string $driverName,
        float $kmLoaded,
        float $kmEmpty,
        int $pcs,
        float $gw,
        string $cargoType,
        float $chargeableWeight
    ): void {
        $data = $this->formatTripSummaryRowData(
            trip: new Trip,
            order: null,
            serviceType: $serviceType,
            code: $code,
            date: $date,
            plateNumber: $plateNumber,
            journey: $journey,
            timeA: $timeA,
            timeB: $timeB,
            timeC: $timeC,
            timeD: $timeD,
            customer: $customer,
            warehouse: $warehouse,
            vehicleOwner: $vehicleOwner,
            vehicleType: $vehicleType,
            note: $note,
            isReturnTrip: $isReturnTrip,
            driverName: $driverName,
            kmLoaded: $kmLoaded,
            kmEmpty: $kmEmpty,
            pcs: $pcs,
            gw: $gw,
            cargoType: $cargoType,
            chargeableWeight: $chargeableWeight
        );

        $this->writeTripSummaryRowFromData($sheet, $row, $data);
    }

    /**
     * @param  Collection<int, Trip>  $trips
     */
    protected function buildExternalCargoSheet(Worksheet $sheet, Collection $trips): void
    {
        // Lấy tất cả đơn hàng ngoài từ các chuyến
        $externalOrders = $trips->flatMap(fn (Trip $trip) => $trip->orders)
            ->filter(fn (Order $order) => $order->type === OrderType::External || $order->type?->value === 'external');

        $this->buildExternalCargoSheetFromOrders($sheet, $externalOrders);
    }

    /**
     * @param  Collection<int, Order>  $externalOrders
     */
    protected function buildExternalCargoSheetFromOrders(Worksheet $sheet, Collection $externalOrders): void
    {
        $externalOrders = $externalOrders
            ->filter(fn (Order $order) => $order->type === OrderType::External || $order->type?->value === 'external');

        $singlePointOrders = $externalOrders->filter(fn (Order $o) => $o->deliveryPoints->count() <= 1);
        $multiPointOrders = $externalOrders->filter(fn (Order $o) => $o->deliveryPoints->count() > 1);

        $headers = [
            'Tên khách hàng',
            'Mã đơn hàng',
            'Ngày phát sinh',
            'BSX',
            'Điểm đóng hàng',
            'Điểm trả hàng',
            'Số Pallet',
            'Loại hàng',
            'Trọng tải tính cước',
            'Thời gian yêu cầu',
            'Thời gian đóng hàng',
            'Thời gian xe chạy',
            'Thời gian di chuyển trung bình',
            'Thời gian đến',
            'Thời gian hạ hàng',
            'Thời gian xe đóng hàng (phút)',
            'Thời gian xe di chuyển (phút)',
            'Thời gian vào kho (phút)',
            'Thời gian xe hạ hàng (phút)',
            'Ghi chú',
            'Hình ảnh chứng từ',
            'Hàng quay đầu',
        ];

        EloquentCollection::make($externalOrders->all())->load(['charge.fees', 'charge.freightRate']);
        $feeTypes = FeeType::query()->orderBy('sort')->get();
        $headers = [
            ...$headers,
            'Mã giá',
            'Loại hình tính cước',
            'Loại hình tính phụ phí',
            'Tổng thời gian chờ (phút)',
            'Đơn giá',
            'Tỷ lệ tăng/giảm giá dầu (%)',
            'Đơn giá sau khi điều chỉnh tăng/giảm giá dầu',
            'Chi phí giờ chờ',
            ...$feeTypes->pluck('name'),
            'Tổng',
            'VAT (%)',
            'VAT',
            'Thanh toán',
            'Số phiếu giao hàng',
            'Trọng lượng hàng',
            'Trọng lượng tính tiền',
        ];
        $lastCol = Coordinate::stringFromColumnIndex(count($headers));

        // --- KHỐI 1: ĐƠN 1 ĐIỂM ---
        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->setCellValue('A1', 'DỮ LIỆU ĐIỂM ĐÓNG VÀ TRẢ: 1 ĐIỂM');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(11)->setColor(new Color('065F46'));
        $sheet->getStyle("A1:{$lastCol}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('D1FAE5'); // Green 100
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension(1)->setRowHeight(25);

        // Header khối 1 (Dòng 2)
        $colIdx = 1;
        foreach ($headers as $h) {
            $colLetter = Coordinate::stringFromColumnIndex($colIdx);
            $sheet->setCellValue("{$colLetter}2", $h);
            $colIdx++;
        }
        $sheet->getStyle("A2:{$lastCol}2")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF'], 'size' => 9],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => '047857']], // Emerald 700
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'A7F3D0']]],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(30);

        // Định mức tuyến đọc 1 lần cho cả sheet — công thức ở TravelTimeFormula
        $routeTravelBenchmarks = RouteTravelTime::activeBenchmarkMap();

        $row = 3;
        foreach ($singlePointOrders as $order) {
            $this->writeExternalOrderRow($sheet, $row, $order, $routeTravelBenchmarks);
            $row = $this->writeChargeRows($sheet, $row, $row + 1, $order, $feeTypes);
        }

        if ($singlePointOrders->isEmpty()) {
            $sheet->setCellValue("A{$row}", 'Không có dữ liệu');
            $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
            $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $row++;
        }

        $singleEndRow = $row - 1;
        $sheet->getStyle("A3:{$lastCol}{$singleEndRow}")->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'E2E8F0']]],
            'font' => ['size' => 9],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);

        // Dòng cách
        $row++;

        // --- KHỐI 2: ĐƠN NHIỀU ĐIỂM ---
        $bannerRow = $row;
        $sheet->mergeCells("A{$bannerRow}:{$lastCol}{$bannerRow}");
        $sheet->setCellValue("A{$bannerRow}", 'DỮ LIỆU ĐIỂM ĐÓNG VÀ TRẢ:  NHIỀU ĐIỂM');
        $sheet->getStyle("A{$bannerRow}")->getFont()->setBold(true)->setSize(11)->setColor(new Color('92400E'));
        $sheet->getStyle("A{$bannerRow}:{$lastCol}{$bannerRow}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FEF3C7'); // Amber 100
        $sheet->getStyle("A{$bannerRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension($bannerRow)->setRowHeight(25);

        // Header khối 2
        $headerRow2 = $bannerRow + 1;
        $colIdx = 1;
        foreach ($headers as $h) {
            $colLetter = Coordinate::stringFromColumnIndex($colIdx);
            $sheet->setCellValue("{$colLetter}{$headerRow2}", $h);
            $colIdx++;
        }
        $sheet->getStyle("A{$headerRow2}:{$lastCol}{$headerRow2}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF'], 'size' => 9],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'B45309']], // Amber 700
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FDE68A']]],
        ]);
        $sheet->getRowDimension($headerRow2)->setRowHeight(30);

        $row = $headerRow2 + 1;
        foreach ($multiPointOrders as $order) {
            $firstRow = $row;
            $row = $this->writeMultiPointOrderRows($sheet, $row, $order, $routeTravelBenchmarks);
            $row = $this->writeChargeRows($sheet, $firstRow, $row, $order, $feeTypes);
        }

        if ($multiPointOrders->isEmpty()) {
            $sheet->setCellValue("A{$row}", 'Không có dữ liệu');
            $sheet->mergeCells("A{$row}:{$lastCol}{$row}");
            $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $row++;
        }

        $multiEndRow = $row - 1;
        $sheet->getStyle("A{$headerRow2}:{$lastCol}{$multiEndRow}")->applyFromArray([
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'E2E8F0']]],
            'font' => ['size' => 9],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);

        $sheet2DataRanges = [];
        if ($singlePointOrders->isNotEmpty()) {
            $sheet2DataRanges[] = [3, $singleEndRow];
        }
        if ($multiPointOrders->isNotEmpty()) {
            $sheet2DataRanges[] = [$headerRow2 + 1, $multiEndRow];
        }

        $this->fitColumnsAndHeaderHeight(
            sheet: $sheet,
            lastColIndex: count($headers),
            headerRows: [2, $headerRow2],
            dataRowRanges: $sheet2DataRanges,
            minWidths: [3 => 12.0, 10 => 17.0, 11 => 17.0, 12 => 17.0, 13 => 17.0, 14 => 17.0, 15 => 17.0],
            maxWidths: [5 => 34.0, 6 => 34.0, 20 => 34.0],
        );
    }

    /**
     * Thu gọn độ rộng cột theo độ dài nội dung thực tế (thay cho setAutoSize tính luôn header dài),
     * đồng thời tự tăng chiều cao các dòng header khi tiêu đề xuống nhiều dòng.
     *
     * @param  list<int>  $headerRows
     * @param  list<array{0: int, 1: int}>  $dataRowRanges
     * @param  array<int, float>  $minWidths
     * @param  array<int, float>  $maxWidths
     */
    private function fitColumnsAndHeaderHeight(
        Worksheet $sheet,
        int $lastColIndex,
        array $headerRows,
        array $dataRowRanges,
        array $minWidths = [],
        array $maxWidths = [],
    ): void {
        $colWidths = [];
        $primaryHeaderRow = $headerRows[0] ?? null;

        for ($colIdx = 1; $colIdx <= $lastColIndex; $colIdx++) {
            $colLetter = Coordinate::stringFromColumnIndex($colIdx);
            $maxDataLen = 0;

            foreach ($dataRowRanges as [$startRow, $endRow]) {
                for ($r = $startRow; $r <= $endRow; $r++) {
                    $cellValue = (string) $sheet->getCell("{$colLetter}{$r}")->getFormattedValue();
                    if ($cellValue === '') {
                        continue;
                    }

                    foreach (preg_split('/\R/u', $cellValue) ?: [$cellValue] as $line) {
                        $lineLen = mb_strlen(trim($line));
                        if ($lineLen > $maxDataLen) {
                            $maxDataLen = $lineLen;
                        }
                    }
                }
            }

            $headerText = $primaryHeaderRow !== null
                ? trim((string) $sheet->getCell("{$colLetter}{$primaryHeaderRow}")->getValue())
                : '';

            $longestHeaderWord = 0;
            foreach (preg_split('/\s+/u', $headerText) ?: [] as $word) {
                $wordLen = mb_strlen($word);
                if ($wordLen > $longestHeaderWord) {
                    $longestHeaderWord = $wordLen;
                }
            }

            // Đủ gọn theo nội dung nhưng giữ mức tối thiểu hợp lý để tiêu đề dài không wrap quá 4 dòng.
            $headerMinWidth = $headerText !== ''
                ? min(19.0, max(8.5, ceil(mb_strlen($headerText) / 4) + 3.0, min(14.0, $longestHeaderWord + 3.0)))
                : 8.5;
            $floorWidth = max($minWidths[$colIdx] ?? 8.5, $headerMinWidth);
            $ceilWidth = $maxWidths[$colIdx] ?? 32.0;

            $contentWidth = $maxDataLen > 0 ? ($maxDataLen * 1.08) + 3.0 : $floorWidth;
            $finalWidth = round(min($ceilWidth, max($floorWidth, $contentWidth)), 1);

            $colWidths[$colIdx] = $finalWidth;
            $sheet->getColumnDimension($colLetter)
                ->setAutoSize(false)
                ->setWidth($finalWidth);
        }

        foreach ($headerRows as $headerRow) {
            $maxLines = 2;

            for ($colIdx = 1; $colIdx <= $lastColIndex; $colIdx++) {
                $colLetter = Coordinate::stringFromColumnIndex($colIdx);
                $headerText = trim((string) $sheet->getCell("{$colLetter}{$headerRow}")->getValue());
                if ($headerText === '') {
                    continue;
                }

                $lines = $this->estimateWrappedLines($headerText, $colWidths[$colIdx]);
                if ($lines > $maxLines) {
                    $maxLines = $lines;
                }
            }

            $sheet->getRowDimension($headerRow)->setRowHeight(max(34.0, ($maxLines * 14.5) + 10.0));
        }
    }

    /**
     * Ước lượng số dòng hiển thị khi bật wrapText trong Excel cho tiêu đề chữ đậm.
     */
    private function estimateWrappedLines(string $text, float $columnWidth): int
    {
        $text = trim($text);
        if ($text === '') {
            return 1;
        }

        // Trừ ~2 ký tự lề/nút lọc và bù độ rộng ký tự chữ đậm tiếng Việt.
        $charsPerLine = max(4, (int) floor(($columnWidth - 2.0) / 1.15));
        $lines = 0;

        foreach (preg_split('/\R/u', $text) ?: [$text] as $paragraph) {
            $words = preg_split('/\s+/u', trim($paragraph)) ?: [];
            if ($words === [] || $words === ['']) {
                $lines++;

                continue;
            }

            $currentLineLen = 0;
            $lines++;

            foreach ($words as $word) {
                $wordLen = mb_strlen($word);
                if ($currentLineLen === 0) {
                    if ($wordLen > $charsPerLine) {
                        $lines += (int) ceil($wordLen / $charsPerLine) - 1;
                        $currentLineLen = $wordLen % $charsPerLine ?: $charsPerLine;
                    } else {
                        $currentLineLen = $wordLen;
                    }
                } elseif ($currentLineLen + 1 + $wordLen <= $charsPerLine) {
                    $currentLineLen += 1 + $wordLen;
                } else {
                    $lines++;
                    if ($wordLen > $charsPerLine) {
                        $lines += (int) ceil($wordLen / $charsPerLine) - 1;
                        $currentLineLen = $wordLen % $charsPerLine ?: $charsPerLine;
                    } else {
                        $currentLineLen = $wordLen;
                    }
                }
            }
        }

        return max(1, $lines);
    }

    /**
     * Ghi các cột cước (từ cột U) cho 1 đơn hàng ngoài. Phiếu giao hàng đầu tiên nằm ở dòng gốc;
     * mỗi phiếu tách thêm sinh 1 dòng mới chép nguyên cột A–T của dòng gốc, chỉ khác số phiếu và trọng lượng.
     * Tiền cước chỉ ghi ở dòng gốc để cộng tổng bảng kê không bị nhân đôi (với loại tính giá theo xe).
     * Riêng cước theo khoảng trọng tải (VFC): mỗi phiếu có đơn giá riêng theo bậc trọng tải của phiếu đó.
     *
     * @param  Collection<int, FeeType>  $feeTypes
     * @return int dòng trống kế tiếp
     */
    protected function writeChargeRows(Worksheet $sheet, int $firstRow, int $nextRow, Order $order, Collection $feeTypes): int
    {
        $charge = $order->charge;

        if ($charge === null) {
            return $nextRow;
        }

        $rate = $charge->freightRate;
        $isWeightRangeRate = ($rate !== null && $rate->pricing_method === FreightPricingMethod::ByWeightRange);

        $notes = array_values($charge->delivery_notes ?: [[]]);
        $firstNote = $notes[0] ?? [];

        if ($isWeightRangeRate) {
            $firstTon = OrderChargeCalculator::parseKgToTons($firstNote['chargeable_weight'] ?? null);
            if ($firstTon !== null) {
                $sheet->setCellValue("I{$firstRow}", $firstTon);
            }
            $firstBasePrice = $this->calculateNoteBasePrice($rate, $charge, $firstTon, isSingle: count($notes) <= 1);
            $firstPriceCode = $firstTon !== null ? $rate->priceCode($firstTon) : ($charge->price_code ?? '');

            $this->writeChargeColumns(
                sheet: $sheet,
                row: $firstRow,
                order: $order,
                feeTypes: $feeTypes,
                note: $firstNote,
                withMoney: true,
                customBasePrice: $firstBasePrice,
                customPriceCode: $firstPriceCode,
                isFirstNote: true,
            );
        } else {
            $this->writeChargeColumns($sheet, $firstRow, $order, $feeTypes, $firstNote, withMoney: true);
        }

        $orderColumns = $sheet->rangeToArray("A{$firstRow}:V{$firstRow}", null, false, false);
        foreach (array_slice($notes, 1) as $note) {
            $sheet->fromArray($orderColumns, null, "A{$nextRow}", true);

            if ($isWeightRangeRate) {
                $noteTon = OrderChargeCalculator::parseKgToTons($note['chargeable_weight'] ?? null);
                if ($noteTon !== null) {
                    $sheet->setCellValue("I{$nextRow}", $noteTon);
                }
                $noteBasePrice = $this->calculateNoteBasePrice($rate, $charge, $noteTon, isSingle: false);
                $notePriceCode = $noteTon !== null ? $rate->priceCode($noteTon) : ($charge->price_code ?? '');

                $this->writeChargeColumns(
                    sheet: $sheet,
                    row: $nextRow,
                    order: $order,
                    feeTypes: $feeTypes,
                    note: $note,
                    withMoney: true,
                    customBasePrice: $noteBasePrice,
                    customPriceCode: $notePriceCode,
                    isFirstNote: false,
                );
            } else {
                $this->writeChargeColumns($sheet, $nextRow, $order, $feeTypes, $note, withMoney: false);
            }

            $nextRow++;
        }

        return $nextRow;
    }

    protected function calculateNoteBasePrice(FreightRate $rate, OrderCharge $charge, ?float $noteTon, bool $isSingle = false): ?float
    {
        if ($noteTon === null) {
            return $isSingle && $charge->base_price !== null ? (float) $charge->base_price : null;
        }

        $tierPrice = $rate->priceFor($noteTon);
        if ($tierPrice === null) {
            return $isSingle && $charge->base_price !== null ? (float) $charge->base_price : null;
        }

        $multiplier = $charge->is_return_trip ? (float) $charge->return_trip_percent / 100 : 1;

        return round($tierPrice * $multiplier);
    }

    /**
     * @param  Collection<int, FeeType>  $feeTypes
     * @param  array{number?: ?string, actual_weight?: ?float, chargeable_weight?: ?float}  $note
     */
    protected function writeChargeColumns(
        Worksheet $sheet,
        int $row,
        Order $order,
        Collection $feeTypes,
        array $note,
        bool $withMoney,
        ?float $customBasePrice = null,
        ?string $customPriceCode = null,
        bool $isFirstNote = true,
    ): void {
        $charge = $order->charge;
        $feeAmounts = $charge->fees->pluck('amount', 'fee_type_id');
        $money = fn ($value): float|string => (! $withMoney || $value === null) ? '' : (float) $value;
        $weight = function ($value): float|string {
            if ($value === null || $value === '') {
                return '';
            }
            $clean = str_replace(',', '.', trim((string) $value));

            return is_numeric($clean) ? (float) $clean : '';
        };

        $priceCode = $customPriceCode ?? ($charge->price_code ?? '');
        $basePrice = $customBasePrice ?? ($charge->base_price !== null ? (float) $charge->base_price : null);

        if ($customBasePrice !== null) {
            $fuelPercent = (float) $charge->fuel_adjustment_percent;
            $adjustedPrice = round($basePrice * (1 + $fuelPercent / 100), -3);
            $waitingFee = $isFirstNote ? (float) $charge->waiting_fee : 0;
            $otherFees = $isFirstNote ? (float) $charge->other_fees_total : 0;
            $subtotal = (float) $adjustedPrice + $waitingFee + $otherFees;
            $vatPercent = (float) $charge->vat_percent;
            $vatAmount = round($subtotal * $vatPercent / 100);
            $total = $subtotal + $vatAmount;
        } else {
            $adjustedPrice = $charge->adjusted_price;
            $waitingFee = $charge->waiting_fee;
            $subtotal = $charge->subtotal;
            $vatAmount = $charge->vat_amount;
            $total = $charge->total;
        }

        $values = [
            $priceCode,
            $charge->rate_type,
            $charge->surcharge_type,
            ($withMoney && $isFirstNote) ? $charge->waiting_minutes : '',
            $money($basePrice),
            $withMoney ? (float) $charge->fuel_adjustment_percent : '',
            $money($adjustedPrice),
            ($withMoney && $isFirstNote) ? $money($waitingFee) : '',
            ...$feeTypes->map(fn (FeeType $feeType): float|string => ($withMoney && $isFirstNote) ? $money($feeAmounts->get($feeType->id)) : ''),
            $money($subtotal),
            $withMoney ? (float) $charge->vat_percent : '',
            $money($vatAmount),
            $money($total),
            $note['number'] ?? '',
            $weight($note['actual_weight'] ?? null),
            $weight($note['chargeable_weight'] ?? null),
        ];

        $sheet->fromArray([$values], null, "W{$row}", true);
    }

    /**
     * @param  array<string, int>  $routeTravelBenchmarks
     */
    protected function writeExternalOrderRow(Worksheet $sheet, int $row, Order $order, array $routeTravelBenchmarks = []): void
    {
        $trip = $order->trip;
        $vehicle = $trip?->vehicle;
        $checkpoints = $order->tripCheckpoints->isNotEmpty() ? $order->tripCheckpoints : ($trip?->checkpoints ?? collect());

        $deliveryPoint = $order->deliveryPoints->first();

        $tReq = $order->planned_loading_at;
        $cpA = $checkpoints->firstWhere('checkpoint_type', CheckpointType::ArrivedPickup);
        $tA = $cpA?->effectiveOccurredAt() ?? $tReq;
        $cpB = $checkpoints->firstWhere('checkpoint_type', CheckpointType::LeftPickup);
        $tB = $cpB?->effectiveOccurredAt() ?? $trip?->started_at ?? $tA;
        $cpC = $checkpoints->firstWhere('checkpoint_type', CheckpointType::ArrivedDelivery);
        $tC = $cpC?->effectiveOccurredAt() ?? $deliveryPoint?->arrived_at;
        $cpD = $checkpoints->where('checkpoint_type', CheckpointType::Completed)->last();
        $tD = $cpD?->effectiveOccurredAt() ?? $deliveryPoint?->delivered_at ?? $trip?->completed_at;

        $durLoading = ($tA && $tB) ? (int) abs($tB->diffInMinutes($tA)) : null;
        $durUnloading = ($tC && $tD) ? (int) abs($tD->diffInMinutes($tC)) : null;
        // TG di chuyển theo định mức, TG vào kho, mốc đến TB — công thức ở TravelTimeFormula::deliveryLegs()
        $leg = TravelTimeFormula::deliveryLegs(
            $order->pickup_location_id,
            $tB,
            [['location_id' => $deliveryPoint?->location_id, 'arrived_at' => $tC, 'delivered_at' => $tD]],
            $routeTravelBenchmarks,
        )[0];

        $pickupText = $order->pickupLocation?->name ?: ($order->pickup_address ?: ($order->pickupLocation?->code ?? ''));
        $deliveryText = $deliveryPoint?->location?->name ?: ($deliveryPoint?->address ?: ($deliveryPoint?->location?->code ?? ''));

        $sheet->setCellValue("A{$row}", $order->customer?->code ?? $order->customer?->name ?? '');
        $sheet->setCellValue("B{$row}", $order->order_code);
        // Ngày phát sinh = ngày của "Thời gian đóng hàng" (theo yêu cầu điều vận 12/2026)
        $sheet->setCellValue("C{$row}", $tA ? $tA->format('d/m/Y') : '');
        $sheet->setCellValue("D{$row}", $vehicle?->plate_number ?? '');
        $sheet->setCellValue("E{$row}", $pickupText);
        $sheet->setCellValue("F{$row}", $deliveryText);
        $sheet->setCellValue("G{$row}", $order->total_packages ? "{$order->total_packages} Kiện" : '');
        $sheet->setCellValue("H{$row}", $order->cargo_type?->value ?? ($order->cargo_type instanceof CargoType ? $order->cargo_type->getLabel() : ''));
        $sheet->setCellValue("I{$row}", $order->chargeable_weight ? (float) $order->chargeable_weight : '');
        $sheet->setCellValue("J{$row}", $tReq ? $tReq->format('d/m/Y H:i') : '');
        $sheet->setCellValue("K{$row}", $tA ? $tA->format('d/m/Y H:i') : '');
        $sheet->setCellValue("L{$row}", $tB ? $tB->format('d/m/Y H:i') : '');
        $sheet->setCellValue("M{$row}", $leg['standard_arrived_at']?->format('d/m/Y H:i') ?? '');
        $sheet->setCellValue("N{$row}", $tC ? $tC->format('d/m/Y H:i') : '');
        $sheet->setCellValue("O{$row}", $tD ? $tD->format('d/m/Y H:i') : '');
        $sheet->setCellValue("P{$row}", $this->formatDurationCell($durLoading));
        $sheet->setCellValue("Q{$row}", $this->formatDurationCell($leg['moving']));
        $sheet->setCellValue("R{$row}", $this->formatDurationCell($leg['moving'] === null ? null : $leg['warehouse_entry']));
        $sheet->setCellValue("S{$row}", $this->formatDurationCell($durUnloading));
        $sheet->setCellValue("T{$row}", $order->notes ?? '');
        $sheet->setCellValue("U{$row}", '');
        $sheet->setCellValue("V{$row}", $order->is_return_trip ? 'Hàng quay đầu' : '');

        $sheet->getStyle("B{$row}:D{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("J{$row}:S{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("I{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
    }

    /**
     * @param  array<string, int>  $routeTravelBenchmarks
     */
    protected function writeMultiPointOrderRows(Worksheet $sheet, int $startRow, Order $order, array $routeTravelBenchmarks = []): int
    {
        $trip = $order->trip;
        $vehicle = $trip?->vehicle;
        $checkpoints = $order->tripCheckpoints->isNotEmpty() ? $order->tripCheckpoints : ($trip?->checkpoints ?? collect());

        $timelines = $this->extractChronologicalDeliveryPointTimelines($order, $checkpoints);
        $pickupText = $order->pickupLocation?->name ?: ($order->pickup_address ?: ($order->pickupLocation?->code ?? ''));

        // Từng chặng theo định mức (mốc đến TB, TG di chuyển, TG vào kho) — công thức ở TravelTimeFormula::deliveryLegs()
        $cpLeft = $checkpoints->firstWhere('checkpoint_type', CheckpointType::LeftPickup);
        $cpArrivedPickup = $checkpoints->firstWhere('checkpoint_type', CheckpointType::ArrivedPickup);
        $departedAt = $cpLeft?->effectiveOccurredAt() ?? $trip?->started_at ?? $cpArrivedPickup?->effectiveOccurredAt() ?? $order->planned_loading_at;
        $legs = TravelTimeFormula::deliveryLegs(
            $order->pickup_location_id,
            $departedAt,
            array_map(fn (array $entry): array => [
                'location_id' => $entry['dp']->location_id,
                'arrived_at' => $entry['arrived'],
                'delivered_at' => $entry['delivered'],
            ], $timelines),
            $routeTravelBenchmarks,
        );

        $currentRow = $startRow;
        $totalPoints = count($timelines);
        foreach ($timelines as $idx => $entry) {
            $dp = $entry['dp'];
            $isFirst = ($idx === 0);
            $isLast = ($idx === $totalPoints - 1);

            $tReq = $order->planned_loading_at;
            $cpA = $checkpoints->firstWhere('checkpoint_type', CheckpointType::ArrivedPickup);
            $tA = $isFirst
                ? ($cpA?->effectiveOccurredAt() ?? $tReq)
                : null;
            $cpB = $checkpoints->firstWhere('checkpoint_type', CheckpointType::LeftPickup);
            $tB = $isFirst
                ? ($cpB?->effectiveOccurredAt() ?? $trip?->started_at ?? $tA)
                : null;

            $tC = $entry['arrived'];
            $tD = $entry['delivered'];
            $leg = $legs[$idx];

            $durLoading = ($tA && $tB) ? (int) abs($tB->diffInMinutes($tA)) : null;
            $durUnloading = ($tC && $tD)
                ? ($tD->gt($tC) ? (int) $tC->diffInMinutes($tD) : 0)
                : null;

            $deliveryText = $dp->location?->name ?: ($dp->address ?: ($dp->location?->code ?? ''));

            $sheet->setCellValue("A{$currentRow}", $order->customer?->code ?? $order->customer?->name ?? '');
            $sheet->setCellValue("B{$currentRow}", $order->order_code);
            // Ngày phát sinh = ngày của "Thời gian đóng hàng" của đơn, giống nhau cho mọi điểm trả
            $loadingAt = $cpA?->effectiveOccurredAt() ?? $tReq;
            $sheet->setCellValue("C{$currentRow}", $loadingAt ? $loadingAt->format('d/m/Y') : '');
            $sheet->setCellValue("D{$currentRow}", $isFirst ? ($vehicle?->plate_number ?? '') : '');
            $sheet->setCellValue("E{$currentRow}", $isFirst ? $pickupText : '');
            $sheet->setCellValue("F{$currentRow}", $deliveryText);
            $sheet->setCellValue("G{$currentRow}", $dp->total_packages ? "{$dp->total_packages} Kiện" : ($isFirst && $order->total_packages ? "{$order->total_packages} Kiện" : ''));
            $sheet->setCellValue("H{$currentRow}", $order->cargo_type?->value ?? ($order->cargo_type instanceof CargoType ? $order->cargo_type->getLabel() : ''));
            $sheet->setCellValue("I{$currentRow}", $dp->total_weight ?: ($isFirst ? (float) $order->chargeable_weight : ''));
            $sheet->setCellValue("J{$currentRow}", $tReq ? $tReq->format('d/m/Y H:i') : '');
            $sheet->setCellValue("K{$currentRow}", $tA ? $tA->format('d/m/Y H:i') : '');
            $sheet->setCellValue("L{$currentRow}", $tB ? $tB->format('d/m/Y H:i') : '');
            $sheet->setCellValue("M{$currentRow}", $leg['standard_arrived_at']?->format('d/m/Y H:i') ?? '');
            $sheet->setCellValue("N{$currentRow}", $tC ? $tC->format('d/m/Y H:i') : '');
            $sheet->setCellValue("O{$currentRow}", $tD ? $tD->format('d/m/Y H:i') : '');
            $sheet->setCellValue("P{$currentRow}", $this->formatDurationCell($durLoading));
            $sheet->setCellValue("Q{$currentRow}", $this->formatDurationCell($leg['moving']));
            $sheet->setCellValue("R{$currentRow}", $this->formatDurationCell($leg['moving'] === null ? null : $leg['warehouse_entry']));
            $sheet->setCellValue("S{$currentRow}", $this->formatDurationCell($durUnloading));
            $sheet->setCellValue("T{$currentRow}", $isFirst ? ($order->notes ?? '') : '');
            $sheet->setCellValue("U{$currentRow}", '');
            $sheet->setCellValue("V{$currentRow}", ($isLast && $order->is_return_trip) ? 'Hàng quay đầu' : '');

            $sheet->getStyle("B{$currentRow}:D{$currentRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("J{$currentRow}:S{$currentRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("I{$currentRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

            $currentRow++;
        }

        return $currentRow;
    }

    /**
     * Sắp xếp các điểm trả hàng theo thứ tự thời gian đến/hoàn thành thực tế thay vì `sequence`.
     *
     * @param  Collection<int, TripCheckpoint>  $checkpoints
     * @return list<array{dp: OrderDeliveryPoint, arrived: ?Carbon, delivered: ?Carbon}>
     */
    private function extractChronologicalDeliveryPointTimelines(Order $order, Collection $checkpoints): array
    {
        $entries = [];

        foreach ($order->deliveryPoints->sortBy('sequence')->values() as $dp) {
            $dpCheckpoints = $checkpoints->where('delivery_point_id', $dp->id);
            $cpC = $dpCheckpoints->firstWhere('checkpoint_type', CheckpointType::ArrivedDelivery);
            $rawC = $cpC?->effectiveOccurredAt() ?? $dp->arrived_at;

            $cpD = $dpCheckpoints->where('checkpoint_type', CheckpointType::Completed)->last();
            $rawD = $cpD?->effectiveOccurredAt() ?? $dp->delivered_at;

            $arrived = $rawC ? ($rawC instanceof Carbon ? $rawC : Carbon::parse($rawC)) : null;
            $delivered = $rawD ? ($rawD instanceof Carbon ? $rawD : Carbon::parse($rawD)) : null;

            $entries[] = [
                'dp' => $dp,
                'arrived' => $arrived,
                'delivered' => $delivered,
            ];
        }

        usort($entries, function (array $a, array $b): int {
            $aPrimary = ($a['arrived'] ?? $a['delivered'])?->getTimestamp() ?? PHP_INT_MAX;
            $bPrimary = ($b['arrived'] ?? $b['delivered'])?->getTimestamp() ?? PHP_INT_MAX;
            if ($aPrimary !== $bPrimary) {
                return $aPrimary <=> $bPrimary;
            }

            $aSecondary = $a['delivered']?->getTimestamp() ?? PHP_INT_MAX;
            $bSecondary = $b['delivered']?->getTimestamp() ?? PHP_INT_MAX;
            if ($aSecondary !== $bSecondary) {
                return $aSecondary <=> $bSecondary;
            }

            return ((int) ($a['dp']->sequence ?? 0)) <=> ((int) ($b['dp']->sequence ?? 0));
        });

        return $entries;
    }

    /**
     * Gắn chuyến vào đơn và nạp một lần cho mọi đơn các quan hệ mà buildJourneyString cần,
     * thay vì loadMissing riêng từng đơn trong vòng lặp.
     *
     * @param  Collection<int, Trip>  $trips
     */
    private function preloadJourneyRelations(Collection $trips): void
    {
        $orders = new EloquentCollection;
        $allHydrated = true;

        foreach ($trips as $trip) {
            $tripCheckpointsHydrated = $trip->relationLoaded('checkpoints')
                && ($trip->checkpoints->isEmpty() || $trip->checkpoints->first()->relationLoaded('deliveryPoint'));

            if (! $trip->relationLoaded('startLocation') || ! $trip->relationLoaded('endLocation') || ! $tripCheckpointsHydrated) {
                $allHydrated = false;
            }

            foreach ($trip->orders as $order) {
                $order->setRelation('trip', $trip);
                $orders->push($order);

                if (
                    $allHydrated
                    && (
                        ! $order->relationLoaded('pickupLocation')
                        || ! $order->relationLoaded('deliveryPoints')
                        || ! $order->relationLoaded('tripCheckpoints')
                        || ($order->tripCheckpoints->isNotEmpty() && ! $order->tripCheckpoints->first()->relationLoaded('deliveryPoint'))
                    )
                ) {
                    $allHydrated = false;
                }
            }
        }

        if (! $allHydrated && $orders->isNotEmpty()) {
            $orders->loadMissing(self::JOURNEY_RELATIONS);
        }
    }

    /**
     * @param  bool  $relationsLoaded  true khi nơi gọi đã nạp sẵn JOURNEY_RELATIONS cho đơn
     */
    public function buildJourneyString(Order $order, ?Trip $trip = null, bool $relationsLoaded = false): string
    {
        if (! $relationsLoaded) {
            $order->loadMissing(self::JOURNEY_RELATIONS);
        }
        $effectiveTrip = $trip ?? $order->trip;

        $pickupCode = $order->pickupLocation?->code;
        if (! $pickupCode && $order->pickup_address) {
            $pickupCode = $this->extractLocationShortName($order->pickup_address);
        }
        if (! $pickupCode) {
            $pickupCode = $effectiveTrip?->startLocation?->code;
        }

        $points = collect();
        if ($pickupCode) {
            $points->push($pickupCode);
        }

        $deliveryPoints = $order->orderedDeliveryPoints();
        $hasDeliveryPointCode = false;
        foreach ($deliveryPoints as $dp) {
            $code = $dp->location?->code ?: $this->extractLocationShortName($dp->address ?? '');
            if ($code) {
                $points->push($code);
                $hasDeliveryPointCode = true;
            }
        }

        if (! $hasDeliveryPointCode) {
            $checkpoints = $order->tripCheckpoints->isNotEmpty()
                ? $order->tripCheckpoints
                : ($effectiveTrip?->checkpoints ?? collect());

            $checkpointCodes = $checkpoints
                ->filter(fn ($cp): bool => $cp->deliveryPoint !== null
                    && in_array($cp->checkpoint_type, [CheckpointType::ArrivedDelivery, CheckpointType::Completed, CheckpointType::End], true))
                ->map(fn ($cp): string => trim((string) ($cp->deliveryPoint?->location?->code ?: $this->extractLocationShortName($cp->deliveryPoint?->address ?? ''))))
                ->filter()
                ->unique();

            foreach ($checkpointCodes as $code) {
                $points->push($code);
                $hasDeliveryPointCode = true;
            }
        }

        if (! $hasDeliveryPointCode && $effectiveTrip?->endLocation?->code) {
            $points->push($effectiveTrip->endLocation->code);
        }

        if ($points->isNotEmpty()) {
            return $points->implode(' -> ');
        }

        return trim((string) $pickupCode);
    }

    protected function extractLocationShortName(string $address): string
    {
        if (preg_match('/KCN\s+([^,]+)/iu', $address, $m)) {
            return trim($m[1]);
        }

        $parts = array_map('trim', explode(',', $address));
        $count = count($parts);

        if ($count >= 2) {
            return $parts[$count - 2];
        }

        return $parts[0] ?? $address;
    }
}
