<?php

namespace App\Filament\Widgets;

use App\Enums\OnDutyLocation;
use App\Enums\TripStatus;
use App\Filament\Pages\DriverMonthlyKmReport;
use App\Services\Export\DriverMonthlyKmExcelExportService;
use App\Services\Export\TripExcelExportService;
use App\Services\Km\DriverMonthlyKmReportService;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Carbon\Carbon;
use Filament\Widgets\Concerns\HasJsRenderer;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;
use Livewire\Attributes\Renderless;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Thân trang "Báo cáo tài xế" do React vẽ. Lần đầu widget gửi số liệu của kỳ trên URL; sau đó React tự
 * đổi kỳ qua loadReport (không vẽ lại page), tự lo tab, tìm kiếm, chọn lái xe, gập nhóm và phân trang.
 * Bảng kê chuyến và đánh giá nặng hơn nên tải sau, ngầm, trong một lần (loadDetails).
 */
class DriverMonthlyKmTable extends Widget
{
    use HasJsRenderer;
    use HasWidgetShield;

    /** Lần render đầu chỉ gửi thông tin kỳ; React hiện skeleton rồi lấy số liệu qua loadReport(). True thì gửi kèm số liệu. */
    public bool $isReady = false;

    protected int|string|array $columnSpan = 'full';

    public string $period = 'today';

    public string $date = '';

    public function getRenderer(): string
    {
        return Vite::asset('resources/js/filament/widgets/driver-monthly-km-table.tsx');
    }

    /**
     * @return array<string, mixed>
     */
    public function getRendererConfiguration(): array
    {
        $period = DriverMonthlyKmReport::normalizePeriod($this->period);
        $date = DriverMonthlyKmReport::normalizeDate($this->date);

        // Chưa sẵn sàng: chỉ gửi thông tin kỳ; React hiện skeleton và gọi loadReport() để lấy số liệu.
        if (! $this->isReady) {
            return [
                'loaded' => false,
                ...$this->periodMeta($period, $date),
                'drivers' => [],
                'trips' => [],
                'totals' => ['trips' => 0, 'emptyTrips' => 0, 'kmTotal' => 0, 'kmLoaded' => 0, 'kmEmpty' => 0],
            ];
        }

        return [
            'loaded' => true,
            ...$this->report($period, $date),
        ];
    }

    /**
     * Số liệu tổng hợp của một kỳ khác; React giữ bảng cũ (mờ) trong lúc chờ.
     *
     * @return array<string, mixed>
     */
    #[Renderless]
    public function loadReport(string $period, string $date): array
    {
        return $this->report(DriverMonthlyKmReport::normalizePeriod($period), DriverMonthlyKmReport::normalizeDate($date));
    }

    /**
     * @return array<string, mixed>
     */
    private function report(string $period, string $date): array
    {
        [$from, $to] = DriverMonthlyKmReport::rangeFor($period, $date);
        $service = app(DriverMonthlyKmReportService::class);
        $lines = $service->tripLines($from, $to);
        $stationOrder = array_flip(array_map(fn (OnDutyLocation $station): string => $station->value, OnDutyLocation::cases()));

        $drivers = $service->summarize($lines)
            ->sortBy(fn (array $row): int => $stationOrder[$row['station']?->value ?? ''] ?? PHP_INT_MAX)
            ->map(fn (array $row): array => [
                'id' => $row['driver_id'],
                'name' => $row['driver_name'],
                'code' => $row['employee_code'],
                'station' => $row['station']?->value ?? 'none',
                'stationLabel' => $row['station']?->getLabel() ?? 'Chưa gán',
                'trips' => $row['trip_count'],
                'emptyTrips' => $row['empty_trip_count'],
                'kmTotal' => $row['km_total'],
                'kmLoaded' => $row['km_loaded'],
                'kmEmpty' => $row['km_empty'],
            ])
            ->values()
            ->all();

        return [
            ...$this->periodMeta($period, $date),
            'drivers' => $drivers,
            'trips' => $lines
                ->map(fn (array $line): array => [
                    'id' => $line['trip_id'],
                    'driverId' => $line['driver_id'],
                    'code' => $line['trip_code'],
                    'plate' => $line['plate'],
                    'day' => $line['started_at']?->toDateString(),
                    'time' => $line['started_at']?->format('H:i'),
                    'status' => match ($line['status']) {
                        TripStatus::Cancelled => 'cancelled',
                        TripStatus::DriverSwap => 'swap',
                        default => null,
                    },
                    'orderCodes' => $line['order_codes'],
                    'isEmpty' => $line['is_empty'],
                    'kmTotal' => $line['km_total'],
                    'kmLoaded' => $line['km_loaded'],
                    'kmEmpty' => $line['km_empty'],
                ])
                ->values()
                ->all(),
            'totals' => [
                'trips' => $lines->pluck('trip_id')->unique()->count(),
                'emptyTrips' => $lines->where('is_empty', true)->pluck('trip_id')->unique()->count(),
                'kmTotal' => round($lines->sum('km_total'), 1),
                'kmLoaded' => round($lines->sum('km_loaded'), 1),
                'kmEmpty' => round($lines->sum('km_empty'), 1),
            ],
        ];
    }

    /**
     * @return array{period: string, date: string, periodLabel: string, isCurrent: bool, hasNext: bool}
     */
    private function periodMeta(string $period, string $date): array
    {
        [$from, $to] = DriverMonthlyKmReport::rangeFor($period, $date);

        return [
            'period' => $period,
            'date' => $date,
            'periodLabel' => DriverMonthlyKmReport::labelFor($period, $date),
            'isCurrent' => now()->between($from, $to),
            'hasNext' => ! $to->isFuture(),
        ];
    }

    /**
     * Bảng kê chuyến và đánh giá tài xế của kỳ trong một lần tải (cùng nguồn statementRows, chỉ tính một lần).
     * React tải trước ngầm ngay sau khi có số liệu tổng hợp nên mở tab thường đã có sẵn dữ liệu.
     *
     * @return array{statement: list<array<string, mixed>>, evaluation: array{drivers: list<array<string, mixed>>, trips: list<array<string, mixed>>}}
     */
    #[Renderless]
    public function loadDetails(string $period, string $date): array
    {
        $service = app(DriverMonthlyKmReportService::class);
        $rows = $service->statementRows(...DriverMonthlyKmReport::rangeFor(DriverMonthlyKmReport::normalizePeriod($period), DriverMonthlyKmReport::normalizeDate($date)));

        return [
            'statement' => $this->statementPayload($rows),
            'evaluation' => $this->evaluationPayload($service->evaluate($rows)),
        ];
    }

    /**
     * Xuất file Excel 3 sheet (Tổng hợp km, Bảng kê chuyến, Đánh giá lái xe) khớp đúng kỳ & bộ lọc đang xem.
     */
    #[Renderless]
    public function exportExcel(
        string $period,
        string $date,
        string $tab = 'summary',
        string $search = '',
        ?int $driverId = null,
    ): StreamedResponse {
        $normalizedPeriod = DriverMonthlyKmReport::normalizePeriod($period);
        $normalizedDate = DriverMonthlyKmReport::normalizeDate($date);
        $report = $this->report($normalizedPeriod, $normalizedDate);

        $service = app(DriverMonthlyKmReportService::class);
        $rawStatementRows = $service->statementRows(...DriverMonthlyKmReport::rangeFor($normalizedPeriod, $normalizedDate));
        $statementRows = $this->statementPayload($rawStatementRows);
        $evaluation = $this->evaluationPayload($service->evaluate($rawStatementRows));

        $needle = mb_strtolower(trim($search));
        $plateNeedle = preg_replace('/[\s.\-]+/u', '', $needle) ?? $needle;

        /** @var array<int, ?string> $driverCodes */
        $driverCodes = [];
        /** @var array<int, string> $driverNames */
        $driverNames = [];
        foreach ($report['drivers'] as $driver) {
            $id = (int) $driver['id'];
            $driverCodes[$id] = $driver['code'] ?? null;
            $driverNames[$id] = (string) ($driver['name'] ?? '');
        }

        /** @var array<int, list<string>> $platesByDriverId */
        $platesByDriverId = [];
        foreach ($report['trips'] as $trip) {
            if (filled($trip['plate'] ?? null)) {
                $platesByDriverId[(int) $trip['driverId']][] = (string) $trip['plate'];
            }
        }
        foreach ($statementRows as $row) {
            if (blank($row['plate'] ?? null)) {
                continue;
            }
            $rowDriverIds = is_array($row['driverIds'] ?? null) && $row['driverIds'] !== []
                ? $row['driverIds']
                : ($row['driverId'] !== null ? [(int) $row['driverId']] : []);
            foreach ($rowDriverIds as $dId) {
                $platesByDriverId[(int) $dId][] = (string) $row['plate'];
            }
        }

        $matchesDriver = static function (int $id, string $name, ?string $code) use ($needle, $plateNeedle, $platesByDriverId): bool {
            if ($needle === '') {
                return true;
            }
            if (str_contains(mb_strtolower(trim("{$name} ".($code ?? ''))), $needle)) {
                return true;
            }
            if ($plateNeedle === '') {
                return false;
            }
            foreach ($platesByDriverId[$id] ?? [] as $plate) {
                $normalizedPlate = preg_replace('/[\s.\-]+/u', '', mb_strtolower($plate)) ?? '';
                if ($normalizedPlate !== '' && str_contains($normalizedPlate, $plateNeedle)) {
                    return true;
                }
            }

            return false;
        };

        $filteredDrivers = array_values(array_filter(
            $report['drivers'],
            fn (array $driver): bool => ($driverId === null || (int) $driver['id'] === $driverId)
                && $matchesDriver((int) $driver['id'], (string) ($driver['name'] ?? ''), $driver['code'] ?? null),
        ));

        $filteredTotals = ($needle === '' && $driverId === null)
            ? $report['totals']
            : [
                'trips' => array_sum(array_column($filteredDrivers, 'trips')),
                'emptyTrips' => array_sum(array_column($filteredDrivers, 'emptyTrips')),
                'kmTotal' => round(array_sum(array_column($filteredDrivers, 'kmTotal')), 1),
                'kmLoaded' => round(array_sum(array_column($filteredDrivers, 'kmLoaded')), 1),
                'kmEmpty' => round(array_sum(array_column($filteredDrivers, 'kmEmpty')), 1),
            ];

        $filteredStatement = array_values(array_filter(
            $statementRows,
            static function (array $row) use ($driverId, $needle, $plateNeedle, $driverCodes): bool {
                $rowDriverIds = is_array($row['driverIds'] ?? null) ? $row['driverIds'] : [];
                if ($driverId !== null) {
                    $matchesSelected = ($row['driverId'] === $driverId) || in_array($driverId, $rowDriverIds, true);
                    if (! $matchesSelected) {
                        return false;
                    }
                }
                if ($needle === '') {
                    return true;
                }

                $codesText = implode(' ', array_filter(array_map(
                    fn (int $id): ?string => $driverCodes[$id] ?? null,
                    $rowDriverIds !== [] ? $rowDriverIds : ($row['driverId'] !== null ? [(int) $row['driverId']] : []),
                )));
                $text = mb_strtolower(trim(($row['driver'] ?? '').' '.($row['code'] ?? '').' '.$codesText));
                if (str_contains($text, $needle)) {
                    return true;
                }

                $plate = (string) ($row['plate'] ?? '');
                if ($plate !== '' && $plateNeedle !== '') {
                    $normalizedPlate = preg_replace('/[\s.\-]+/u', '', mb_strtolower($plate)) ?? '';
                    if ($normalizedPlate !== '' && str_contains($normalizedPlate, $plateNeedle)) {
                        return true;
                    }
                }

                return false;
            },
        ));

        $filteredEvaluationDrivers = array_values(array_filter(
            $evaluation['drivers'],
            fn (array $driver): bool => ($driverId === null || (int) $driver['id'] === $driverId)
                && $matchesDriver((int) $driver['id'], (string) ($driver['name'] ?? ''), $driverCodes[(int) $driver['id']] ?? null),
        ));

        $filterParts = [];
        if ($driverId !== null && isset($driverNames[$driverId]) && $driverNames[$driverId] !== '') {
            $filterParts[] = 'Lái xe: '.$driverNames[$driverId];
        }
        if (trim($search) !== '') {
            $filterParts[] = 'Tìm: "'.trim($search).'"';
        }
        $filterSummary = $filterParts !== [] ? implode(' · ', $filterParts) : null;

        $spreadsheet = app(DriverMonthlyKmExcelExportService::class)->buildSpreadsheet(
            periodLabel: (string) $report['periodLabel'],
            drivers: $filteredDrivers,
            totals: $filteredTotals,
            statementRows: $filteredStatement,
            evaluationDrivers: $filteredEvaluationDrivers,
            driverCodes: $driverCodes,
            activeTab: in_array($tab, ['summary', 'statement', 'evaluation'], true) ? $tab : 'summary',
            filterSummary: $filterSummary,
        );

        $periodSlug = Str::slug((string) $report['periodLabel']);
        $filename = 'Bao-cao-tai-xe-'.($periodSlug !== '' ? $periodSlug : $normalizedDate).'.xlsx';

        return response()->streamDownload(function () use ($spreadsheet): void {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    /**
     * Đánh giá tài xế trong kỳ: thời gian hoàn thành chuyến và thời gian chờ (đóng + hạ), so với chuẩn tuyến.
     *
     * @param  array{trips: list<array<string, mixed>>, drivers: list<array<string, mixed>>}  $evaluation
     * @return array{drivers: list<array<string, mixed>>, trips: list<array<string, mixed>>}
     */
    private function evaluationPayload(array $evaluation): array
    {
        $round = fn (?float $minutes): ?int => $minutes === null ? null : (int) round($minutes);

        return [
            'drivers' => collect($evaluation['drivers'])->map(fn (array $driver): array => [
                'id' => $driver['driver_id'],
                'name' => $driver['driver_name'],
                'trips' => $driver['trip_count'],
                'flagged' => $driver['flagged_count'],
                'completion' => $driver['avg_completion'],
                'completionDiff' => $driver['completion_diff'],
                'completionDiffPercent' => $driver['completion_diff_percent'],
                'completionCompared' => $driver['completion_compared'],
                'wait' => $driver['avg_wait'],
                'loading' => $driver['avg_loading'],
                'unloading' => $driver['avg_unloading'],
                'waitDiff' => $driver['wait_diff'],
                'waitDiffPercent' => $driver['wait_diff_percent'],
                'waitCompared' => $driver['wait_compared'],
            ])->all(),
            'trips' => collect($evaluation['trips'])->map(fn (array $trip): array => [
                'id' => $trip['trip_id'],
                'driverId' => $trip['driver_id'],
                'day' => $trip['started_at']?->toDateString(),
                'time' => $trip['started_at']?->format('H:i'),
                'codes' => $trip['codes'],
                'isEmpty' => $trip['is_empty'],
                'route' => $trip['route'],
                'completion' => $trip['completion'],
                'routeCompletion' => $round($trip['route_completion']),
                'wait' => $trip['wait'],
                'loading' => $trip['loading'],
                'unloading' => $trip['unloading'],
                'routeWait' => $round($trip['route_wait']),
                'gpsLoading' => $trip['gps_loading'] ?? null,
                'gpsUnloading' => $trip['gps_unloading'] ?? null,
                'gpsTimeA' => $trip['gps_time_a'] ?? null,
                'gpsTimeB' => $trip['gps_time_b'] ?? null,
                'gpsTimeC' => $trip['gps_time_c'] ?? null,
                'gpsTimeD' => $trip['gps_time_d'] ?? null,
                'routeSamples' => $trip['route_samples'],
                'flag' => $trip['flag'],
            ])->all(),
        ];
    }

    /**
     * Bảng kê chuyến chỉ xem (không có cước/phí) của cả kỳ; React lọc theo lái xe và phân trang.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function statementPayload(Collection $rows): array
    {
        $export = app(TripExcelExportService::class);
        $time = fn (mixed $value): ?string => $value ? Carbon::parse($value)->format('H:i d/m') : null;
        $duration = fn (?int $minutes): string => $minutes === null ? '—' : $export->formatDuration($minutes);

        return $rows
            ->map(function (array $row) use ($time, $duration): array {
                $isEmptyRun = ($row['service_type'] ?? null) === 'Xe không hàng' || ($row['order_id'] ?? null) === null;
                $start = filled($row['trip_started_at'] ?? null)
                    ? Carbon::parse($row['trip_started_at'])
                    : (filled($row['time_a'] ?? null) ? Carbon::parse($row['time_a']) : null);
                $delivery = filled($row['time_d'] ?? null)
                    ? Carbon::parse($row['time_d'])
                    : (filled($row['trip_ended_at'] ?? null) ? Carbon::parse($row['trip_ended_at']) : null);
                $sentAt = (! $isEmptyRun && filled($row['sent_at'] ?? null))
                    ? Carbon::parse($row['sent_at'])
                    : null;
                $swapGapMinutes = (int) ($row['swap_gap_minutes'] ?? 0);
                $operatingMinutes = (! $isEmptyRun && $start && $delivery && $delivery->gte($start))
                    ? max(0, (int) $start->diffInMinutes($delivery) - $swapGapMinutes)
                    : null;
                $serviceMinutes = (! $isEmptyRun && $sentAt && $delivery && $delivery->gte($sentAt))
                    ? (int) $sentAt->diffInMinutes($delivery)
                    : null;

                $splits = is_array($row['driver_km_splits'] ?? null) ? $row['driver_km_splits'] : [];
                $hasSwap = count($splits) >= 2;
                $driverDisplay = $hasSwap
                    ? collect($splits)->pluck('driver_name')->filter()->implode(' → ')
                    : (string) ($row['driver_name'] ?? '');
                $driverIds = $hasSwap
                    ? collect($splits)->pluck('driver_id')->filter()->map(fn ($id): int => (int) $id)->values()->all()
                    : ($row['driver_id'] !== null ? [(int) $row['driver_id']] : []);
                $driverWaits = $hasSwap
                    ? collect($splits)->map(fn (array $split): array => [
                        'id' => (int) ($split['driver_id'] ?? 0),
                        'name' => (string) ($split['driver_name'] ?? ''),
                        'minutes' => (int) ($split['waiting_minutes'] ?? 0),
                        'detail' => (string) ($split['waiting_detail'] ?? ''),
                        'startedAt' => $time($split['started_at'] ?? null),
                        'endedAt' => $time($split['ended_at'] ?? null),
                    ])->values()->all()
                    : [];

                return [
                    'key' => $row['trip_id'].'-'.($row['order_id'] ?? 'trip'),
                    'tripId' => $row['trip_id'],
                    'driverId' => $row['driver_id'],
                    'driverIds' => $driverIds,
                    'driver' => $driverDisplay,
                    'operatingTime' => $isEmptyRun ? '' : $duration($operatingMinutes),
                    'sentAt' => $isEmptyRun ? null : $time($sentAt),
                    'serviceTime' => $isEmptyRun ? '' : $duration($serviceMinutes),
                    'waitingTime' => $isEmptyRun ? '' : $duration($row['waiting_minutes'] ?? null),
                    'waitingDetail' => $isEmptyRun ? '' : (string) ($row['waiting_detail'] ?? ''),
                    'swapGapMinutes' => $swapGapMinutes,
                    'driverWaits' => $driverWaits,
                    'date' => filled($row['date']) ? Carbon::parse($row['date'])->format('d/m/Y') : null,
                    'code' => $row['code'],
                    'type' => $row['service_type'],
                    'plate' => $row['plate_number'],
                    'started' => $time($row['trip_started_at']),
                    'ended' => $time($row['trip_ended_at']),
                    'journey' => $row['journey'],
                    'times' => [$time($row['time_a']), $time($row['time_b']), $time($row['time_c']), $time($row['time_d'])],
                    'durations' => [$duration($row['time_loading']), $duration($row['time_travel']), $duration($row['time_unloading']), $duration($row['time_total_trip'])],
                    'customer' => $row['customer'],
                    'warehouse' => $row['warehouse'],
                    'vehicle' => trim("{$row['vehicle_owner']} · {$row['vehicle_type']}", ' ·'),
                    'kmLoaded' => (float) $row['km_loaded'],
                    'kmEmpty' => (float) $row['km_empty'],
                    'pcs' => (float) $row['pcs'],
                    'gw' => (float) $row['gw'],
                    'cargoType' => $row['cargo_type'],
                    'note' => $row['note'],
                ];
            })
            ->values()
            ->all();
    }
}
