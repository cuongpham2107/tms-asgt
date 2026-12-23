<?php

namespace App\Services\Export;

use App\Filament\Pages\DriverMonthlyKmReport;
use App\Filament\Widgets\DriverMonthlyKmTable;
use App\Services\Km\DriverMonthlyKmReportService;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Conditional;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Xuất Excel 3 sheet cho màn hình "Báo cáo chuyến, km & bảng kê tài xế":
 *   1. Tổng hợp km
 *   2. Bảng kê chuyến
 *   3. Đánh giá lái xe
 */
class DriverMonthlyKmExcelExportService
{
    private const NAVY = '1E3A5F';

    private const ZEBRA_BG = 'F8FAFC';

    private const TOTAL_BG = 'E2E8F0';

    private const BORDER_COLOR = 'CBD5E1';

    /**
     * Xây dựng workbook hoàn chỉnh theo kỳ & bộ lọc (dùng chung cho xuất đồng bộ và job hàng đợi).
     *
     * @return array{spreadsheet: Spreadsheet, filename: string, row_count: int}
     */
    public function buildForPeriod(
        string $period,
        string $date,
        string $tab = 'summary',
        string $search = '',
        ?int $driverId = null,
    ): array {
        $normalizedPeriod = DriverMonthlyKmReport::normalizePeriod($period);
        $normalizedDate = DriverMonthlyKmReport::normalizeDate($date);
        $report = DriverMonthlyKmTable::buildReportData($normalizedPeriod, $normalizedDate);

        $service = app(DriverMonthlyKmReportService::class);
        $rawStatementRows = $service->statementRows(...DriverMonthlyKmReport::rangeFor($normalizedPeriod, $normalizedDate));
        $statementRows = DriverMonthlyKmTable::buildStatementPayload($rawStatementRows);
        $evaluation = DriverMonthlyKmTable::buildEvaluationPayload($service->evaluate($rawStatementRows));
        unset($rawStatementRows);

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

        $periodLabel = (string) $report['periodLabel'];
        $rowCount = count($filteredStatement);

        unset($report, $statementRows, $evaluation, $platesByDriverId);

        $filterParts = [];
        if ($driverId !== null && isset($driverNames[$driverId]) && $driverNames[$driverId] !== '') {
            $filterParts[] = 'Lái xe: '.$driverNames[$driverId];
        }
        if (trim($search) !== '') {
            $filterParts[] = 'Tìm: "'.trim($search).'"';
        }
        $filterSummary = $filterParts !== [] ? implode(' · ', $filterParts) : null;

        $spreadsheet = $this->buildSpreadsheet(
            periodLabel: $periodLabel,
            drivers: $filteredDrivers,
            totals: $filteredTotals,
            statementRows: $filteredStatement,
            evaluationDrivers: $filteredEvaluationDrivers,
            driverCodes: $driverCodes,
            activeTab: in_array($tab, ['summary', 'statement', 'evaluation'], true) ? $tab : 'summary',
            filterSummary: $filterSummary,
        );

        $periodSlug = Str::slug($periodLabel);
        $filename = 'Bao-cao-tai-xe-'.($periodSlug !== '' ? $periodSlug : $normalizedDate).'.xlsx';

        return [
            'spreadsheet' => $spreadsheet,
            'filename' => $filename,
            'row_count' => $rowCount,
        ];
    }

    /**
     * Lưu workbook ra file .xlsx và giải phóng bộ nhớ worksheet.
     */
    public function saveSpreadsheetToPath(Spreadsheet $spreadsheet, string $path): void
    {
        $directory = dirname($path);
        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();
    }

    /**
     * @param  list<array<string, mixed>>  $drivers
     * @param  array{trips: int, emptyTrips: int, kmTotal: float|int, kmLoaded: float|int, kmEmpty: float|int}  $totals
     * @param  list<array<string, mixed>>  $statementRows
     * @param  list<array<string, mixed>>  $evaluationDrivers
     * @param  array<int, ?string>  $driverCodes
     */
    public function buildSpreadsheet(
        string $periodLabel,
        array $drivers,
        array $totals,
        array $statementRows,
        array $evaluationDrivers,
        array $driverCodes,
        string $activeTab = 'summary',
        ?string $filterSummary = null,
    ): Spreadsheet {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);

        $summarySheet = $spreadsheet->getActiveSheet();
        $summarySheet->setTitle('Tổng hợp km');
        $this->buildSummarySheet($summarySheet, $periodLabel, $drivers, $totals, $filterSummary);

        $statementSheet = $spreadsheet->createSheet();
        $statementSheet->setTitle('Bảng kê chuyến');
        $this->buildStatementSheet($statementSheet, $periodLabel, $statementRows, $filterSummary);

        $evaluationSheet = $spreadsheet->createSheet();
        $evaluationSheet->setTitle('Đánh giá lái xe');
        $this->buildEvaluationSheet($evaluationSheet, $periodLabel, $evaluationDrivers, $driverCodes, $filterSummary);

        $activeIndex = match ($activeTab) {
            'statement' => 1,
            'evaluation' => 2,
            default => 0,
        };
        $spreadsheet->setActiveSheetIndex($activeIndex);

        return $spreadsheet;
    }

    /**
     * @param  list<array<string, mixed>>  $drivers
     * @param  array{trips: int, emptyTrips: int, kmTotal: float|int, kmLoaded: float|int, kmEmpty: float|int}  $totals
     */
    private function buildSummarySheet(
        Worksheet $sheet,
        string $periodLabel,
        array $drivers,
        array $totals,
        ?string $filterSummary,
    ): void {
        $headers = ['Điểm trực', 'Tên lái xe', 'Mã NV', 'Chuyến', 'Chuyến KH', 'Km CH', 'Km KH', 'Tổng km', '% có hàng'];
        $lastCol = Coordinate::stringFromColumnIndex(count($headers));

        $title = "THỐNG KÊ CHUYẾN & KM LÁI XE · {$periodLabel}";
        if (filled($filterSummary)) {
            $title .= " ({$filterSummary})";
        }

        $sheet->getDefaultRowDimension()->setRowHeight(20);
        $this->writeHeaderBanner($sheet, $title, $headers, $lastCol);

        $matrix = [];
        $numericCodes = [];
        foreach ($drivers as $idx => $driver) {
            $kmTotal = (float) ($driver['kmTotal'] ?? 0);
            $kmLoaded = (float) ($driver['kmLoaded'] ?? 0);
            $kmEmpty = (float) ($driver['kmEmpty'] ?? 0);
            $trips = (int) ($driver['trips'] ?? 0);
            $emptyTrips = (int) ($driver['emptyTrips'] ?? 0);
            $loadedRatio = $kmTotal > 0 ? round($kmLoaded / $kmTotal, 4) : 0;
            $code = (string) ($driver['code'] ?? '');

            $matrix[] = [
                (string) ($driver['stationLabel'] ?? 'Chưa gán'),
                (string) ($driver['name'] ?? ''),
                $code,
                $trips,
                $emptyTrips,
                $kmLoaded,
                $kmEmpty,
                $kmTotal,
                $trips > 0 ? $loadedRatio : null,
            ];

            if ($code !== '' && is_numeric($code)) {
                $numericCodes[$idx + 3] = $code;
            }
        }

        $rowCount = count($matrix);
        if ($rowCount > 0) {
            $sheet->fromArray($matrix, null, 'A3', true);
            foreach ($numericCodes as $r => $code) {
                $sheet->setCellValueExplicit("C{$r}", $code, DataType::TYPE_STRING);
            }

            $lastDataRow = 2 + $rowCount;
            $this->styleDataRange($sheet, 3, $lastDataRow, $lastCol);
            $sheet->getStyle("C3:E{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("F3:H{$lastDataRow}")->getNumberFormat()->setFormatCode('#,##0.0');
            $sheet->getStyle("I3:I{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("I3:I{$lastDataRow}")->getNumberFormat()->setFormatCode('0%');
            $sheet->getStyle("H3:H{$lastDataRow}")->getFont()->setBold(true);
        }

        // Dòng tổng cộng
        $rowNum = 3 + $rowCount;
        $activeDrivers = count(array_filter($drivers, fn (array $d): bool => (int) ($d['trips'] ?? 0) > 0));
        $totalKm = (float) ($totals['kmTotal'] ?? 0);
        $totalLoaded = (float) ($totals['kmLoaded'] ?? 0);
        $totalEmpty = (float) ($totals['kmEmpty'] ?? 0);

        $sheet->mergeCells("A{$rowNum}:C{$rowNum}");
        $sheet->setCellValue("A{$rowNum}", sprintf('TỔNG · %d/%d lái xe có chạy', $activeDrivers, count($drivers)));
        $sheet->setCellValue("D{$rowNum}", (int) ($totals['trips'] ?? 0));
        $sheet->setCellValue("E{$rowNum}", (int) ($totals['emptyTrips'] ?? 0));
        $sheet->setCellValue("F{$rowNum}", $totalLoaded);
        $sheet->setCellValue("G{$rowNum}", $totalEmpty);
        $sheet->setCellValue("H{$rowNum}", $totalKm);
        $sheet->setCellValue("I{$rowNum}", $totalKm > 0 ? round($totalLoaded / $totalKm, 4) : 0);

        $this->styleTotalRow($sheet, $rowNum, $lastCol);
        $sheet->getStyle("D{$rowNum}:E{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("F{$rowNum}:H{$rowNum}")->getNumberFormat()->setFormatCode('#,##0.0');
        $sheet->getStyle("I{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("I{$rowNum}")->getNumberFormat()->setFormatCode('0%');

        $widths = [
            'A' => 18,
            'B' => 26,
            'C' => 14,
            'D' => 11,
            'E' => 13,
            'F' => 13,
            'G' => 13,
            'H' => 14,
            'I' => 13,
        ];
        foreach ($widths as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        $sheet->freezePane('A3');
        $sheet->setAutoFilter("A2:{$lastCol}2");
    }

    /**
     * @param  list<array<string, mixed>>  $statementRows
     */
    private function buildStatementSheet(
        Worksheet $sheet,
        string $periodLabel,
        array $statementRows,
        ?string $filterSummary,
    ): void {
        $headers = [
            'STT',
            'Ngày',
            'Mã đơn / chuyến',
            'Loại',
            'BSX',
            'Lái xe',
            'Tổng TG khai thác',
            'Giờ gửi lệnh',
            'Tổng TG phục vụ',
            'Bắt đầu chuyến',
            'Kết thúc chuyến',
            'Hành trình',
            'A: Đến đóng',
            'B: Xe chạy',
            'C: Đến trả',
            'D: Hạ xong',
            'TG đóng',
            'TG chạy',
            'TG hạ',
            'Tổng TG',
            'TG chờ (phút)',
            'Chi tiết TG chờ',
            'Khách hàng',
            'Kho',
            'Xe',
            'Km CH',
            'Km KH',
            'PCS',
            'GW',
            'Loại hàng',
            'Ghi chú',
        ];
        $lastCol = Coordinate::stringFromColumnIndex(count($headers));

        $title = "BẢNG KÊ CHUYẾN · {$periodLabel}";
        if (filled($filterSummary)) {
            $title .= " ({$filterSummary})";
        }

        $sheet->getDefaultRowDimension()->setRowHeight(20);
        $this->writeHeaderBanner($sheet, $title, $headers, $lastCol);

        $matrix = [];
        $numericPlates = [];
        $sumKmLoaded = 0.0;
        $sumKmEmpty = 0.0;
        $sumPcs = 0.0;
        $sumGw = 0.0;

        foreach ($statementRows as $idx => $row) {
            $times = is_array($row['times'] ?? null) ? $row['times'] : [null, null, null, null];
            $durations = is_array($row['durations'] ?? null) ? $row['durations'] : ['', '', '', ''];
            $driverWaits = is_array($row['driverWaits'] ?? null) ? $row['driverWaits'] : [];

            $waitCell = $this->parseNumericOrString($row['waitingTime'] ?? '');
            $waitDetail = (string) ($row['waitingDetail'] ?? '');
            if (count($driverWaits) >= 2) {
                $waitCell = implode(' | ', array_map(
                    fn (array $w): string => sprintf('%s: %d', (string) ($w['name'] ?? ''), (int) ($w['minutes'] ?? 0)),
                    $driverWaits,
                ));
                $detailParts = array_map(
                    fn (array $w): string => sprintf(
                        '%s: %d\'%s',
                        (string) ($w['name'] ?? ''),
                        (int) ($w['minutes'] ?? 0),
                        filled($w['detail'] ?? null) ? " ({$w['detail']})" : '',
                    ),
                    $driverWaits,
                );
                if ((int) ($row['swapGapMinutes'] ?? 0) > 0) {
                    $detailParts[] = "Trừ giao ca: {$row['swapGapMinutes']}'";
                }
                $waitDetail = implode(' | ', $detailParts);
            }

            $kmLoaded = (float) ($row['kmLoaded'] ?? 0);
            $kmEmpty = (float) ($row['kmEmpty'] ?? 0);
            $pcs = (float) ($row['pcs'] ?? 0);
            $gw = (float) ($row['gw'] ?? 0);
            $sumKmLoaded += $kmLoaded;
            $sumKmEmpty += $kmEmpty;
            $sumPcs += $pcs;
            $sumGw += $gw;

            $plate = (string) ($row['plate'] ?? '');
            if ($plate !== '' && is_numeric($plate)) {
                $numericPlates[$idx + 3] = $plate;
            }

            $matrix[] = [
                $idx + 1,
                (string) ($row['date'] ?? ''),
                (string) ($row['code'] ?? ''),
                (string) ($row['type'] ?? ''),
                $plate,
                (string) ($row['driver'] ?? ''),
                $this->parseNumericOrString($row['operatingTime'] ?? ''),
                (string) ($row['sentAt'] ?? ''),
                $this->parseNumericOrString($row['serviceTime'] ?? ''),
                (string) ($row['started'] ?? ''),
                (string) ($row['ended'] ?? ''),
                (string) ($row['journey'] ?? ''),
                (string) ($times[0] ?? ''),
                (string) ($times[1] ?? ''),
                (string) ($times[2] ?? ''),
                (string) ($times[3] ?? ''),
                $this->parseNumericOrString($durations[0] ?? ''),
                $this->parseNumericOrString($durations[1] ?? ''),
                $this->parseNumericOrString($durations[2] ?? ''),
                $this->parseNumericOrString($durations[3] ?? ''),
                $waitCell,
                $waitDetail,
                (string) ($row['customer'] ?? ''),
                (string) ($row['warehouse'] ?? ''),
                (string) ($row['vehicle'] ?? ''),
                $kmLoaded > 0 ? $kmLoaded : null,
                $kmEmpty > 0 ? $kmEmpty : null,
                $pcs > 0 ? $pcs : null,
                $gw > 0 ? $gw : null,
                (string) ($row['cargoType'] ?? ''),
                (string) ($row['note'] ?? ''),
            ];
        }

        $rowCount = count($matrix);
        if ($rowCount > 0) {
            $sheet->fromArray($matrix, null, 'A3', true);
            foreach ($numericPlates as $r => $plate) {
                $sheet->setCellValueExplicit("E{$r}", $plate, DataType::TYPE_STRING);
            }

            $lastDataRow = 2 + $rowCount;
            $this->styleDataRange($sheet, 3, $lastDataRow, $lastCol);
            $sheet->getStyle("A3:B{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E3:E{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("G3:K{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("M3:U{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("Z3:AA{$lastDataRow}")->getNumberFormat()->setFormatCode('#,##0.0');
            $sheet->getStyle("AB3:AB{$lastDataRow}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("AC3:AC{$lastDataRow}")->getNumberFormat()->setFormatCode('#,##0.0');
        }

        // Dòng tổng cộng
        $rowNum = 3 + $rowCount;
        $sheet->mergeCells("A{$rowNum}:F{$rowNum}");
        $sheet->setCellValue("A{$rowNum}", sprintf('TỔNG · %d dòng chuyến', $rowCount));
        $sheet->setCellValue("Z{$rowNum}", round($sumKmLoaded, 1));
        $sheet->setCellValue("AA{$rowNum}", round($sumKmEmpty, 1));
        $sheet->setCellValue("AB{$rowNum}", round($sumPcs, 0));
        $sheet->setCellValue("AC{$rowNum}", round($sumGw, 1));

        $this->styleTotalRow($sheet, $rowNum, $lastCol);
        $sheet->getStyle("Z{$rowNum}:AA{$rowNum}")->getNumberFormat()->setFormatCode('#,##0.0');
        $sheet->getStyle("AB{$rowNum}")->getNumberFormat()->setFormatCode('#,##0');
        $sheet->getStyle("AC{$rowNum}")->getNumberFormat()->setFormatCode('#,##0.0');

        $widths = [
            'A' => 6,
            'B' => 12,
            'C' => 16,
            'D' => 13,
            'E' => 13,
            'F' => 24,
            'G' => 15,
            'H' => 14,
            'I' => 15,
            'J' => 14,
            'K' => 14,
            'L' => 24,
            'M' => 14,
            'N' => 14,
            'O' => 14,
            'P' => 14,
            'Q' => 10,
            'R' => 10,
            'S' => 10,
            'T' => 10,
            'U' => 16,
            'V' => 38,
            'W' => 18,
            'X' => 14,
            'Y' => 20,
            'Z' => 11,
            'AA' => 11,
            'AB' => 10,
            'AC' => 11,
            'AD' => 14,
            'AE' => 24,
        ];
        foreach ($widths as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        $sheet->freezePane('G3');
        $sheet->setAutoFilter("A2:{$lastCol}2");
    }

    /**
     * @param  list<array<string, mixed>>  $evaluationDrivers
     * @param  array<int, ?string>  $driverCodes
     */
    private function buildEvaluationSheet(
        Worksheet $sheet,
        string $periodLabel,
        array $evaluationDrivers,
        array $driverCodes,
        ?string $filterSummary,
    ): void {
        $headers = [
            'Tên lái xe',
            'Mã NV',
            'Chuyến',
            'Cần KT',
            'TG hoàn thành TB (phút)',
            'Lệch chuẩn hoàn thành (phút)',
            'TG chờ TB (phút)',
            'TG đóng TB (phút)',
            'TG hạ TB (phút)',
            'Lệch chuẩn chờ (phút)',
        ];
        $lastCol = Coordinate::stringFromColumnIndex(count($headers));

        $title = "ĐÁNH GIÁ LÁI XE · {$periodLabel}";
        if (filled($filterSummary)) {
            $title .= " ({$filterSummary})";
        }

        $sheet->getDefaultRowDimension()->setRowHeight(20);
        $this->writeHeaderBanner($sheet, $title, $headers, $lastCol);

        $matrix = [];
        $numericCodes = [];
        foreach ($evaluationDrivers as $idx => $driver) {
            $id = (int) ($driver['id'] ?? 0);
            $code = (string) ($driverCodes[$id] ?? '');

            $matrix[] = [
                (string) ($driver['name'] ?? ''),
                $code,
                (int) ($driver['trips'] ?? 0),
                (int) ($driver['flagged'] ?? 0),
                $driver['completion'] !== null ? round((float) $driver['completion']) : null,
                $driver['completionDiff'] !== null ? round((float) $driver['completionDiff']) : null,
                $driver['wait'] !== null ? round((float) $driver['wait']) : null,
                $driver['loading'] !== null ? round((float) $driver['loading']) : null,
                $driver['unloading'] !== null ? round((float) $driver['unloading']) : null,
                $driver['waitDiff'] !== null ? round((float) $driver['waitDiff']) : null,
            ];

            if ($code !== '' && is_numeric($code)) {
                $numericCodes[$idx + 3] = $code;
            }
        }

        $rowCount = count($matrix);
        if ($rowCount > 0) {
            $sheet->fromArray($matrix, null, 'A3', true);
            foreach ($numericCodes as $r => $code) {
                $sheet->setCellValueExplicit("B{$r}", $code, DataType::TYPE_STRING);
            }

            $lastDataRow = 2 + $rowCount;
            $this->styleDataRange($sheet, 3, $lastDataRow, $lastCol);
            $sheet->getStyle("B3:J{$lastDataRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E3:J{$lastDataRow}")->getNumberFormat()->setFormatCode('#,##0');
        }

        $widths = [
            'A' => 26,
            'B' => 14,
            'C' => 11,
            'D' => 11,
            'E' => 22,
            'F' => 24,
            'G' => 18,
            'H' => 18,
            'I' => 18,
            'J' => 22,
        ];
        foreach ($widths as $col => $width) {
            $sheet->getColumnDimension($col)->setWidth($width);
        }

        $sheet->freezePane('A3');
        $sheet->setAutoFilter("A2:{$lastCol}2");
    }

    /**
     * @param  list<string>  $headers
     */
    private function writeHeaderBanner(Worksheet $sheet, string $title, array $headers, string $lastCol): void
    {
        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->setCellValue('A1', $title);
        $sheet->getRowDimension(1)->setRowHeight(28);
        $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
            'font' => ['bold' => true, 'size' => 12, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::NAVY]],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
        ]);

        $sheet->fromArray($headers, null, 'A2', true);
        $sheet->getRowDimension(2)->setRowHeight(26);
        $sheet->getStyle("A2:{$lastCol}2")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::NAVY]],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '335075']],
            ],
        ]);
    }

    /**
     * Áp style một lần cho toàn vùng dữ liệu + tô màu dòng chẵn/lẻ bằng Conditional Formatting
     * thay vì gọi getStyle() từng dòng (tránh nghẽn CPU & RAM khi xuất hàng nghìn dòng).
     */
    private function styleDataRange(Worksheet $sheet, int $startRow, int $endRow, string $lastCol): void
    {
        $range = "A{$startRow}:{$lastCol}{$endRow}";

        $sheet->getStyle($range)->applyFromArray([
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDER_COLOR]],
            ],
        ]);

        $zebra = new Conditional;
        $zebra->setConditionType(Conditional::CONDITION_EXPRESSION);
        $zebra->addCondition('MOD(ROW(),2)=0');
        $zebra->getStyle()->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getEndColor()->setRGB(self::ZEBRA_BG);

        $sheet->getStyle($range)->setConditionalStyles([$zebra]);
    }

    private function styleTotalRow(Worksheet $sheet, int $rowNum, string $lastCol): void
    {
        $sheet->getStyle("A{$rowNum}:{$lastCol}{$rowNum}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::TOTAL_BG]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => '94A3B8']],
                'top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => self::NAVY]],
            ],
        ]);
        $sheet->getRowDimension($rowNum)->setRowHeight(24);
    }

    private function parseNumericOrString(mixed $value): int|float|string|null
    {
        if ($value === null) {
            return null;
        }
        $str = trim((string) $value);
        if ($str === '' || $str === '—') {
            return null;
        }
        if (is_numeric($str)) {
            return str_contains($str, '.') ? (float) $str : (int) $str;
        }

        return $str;
    }
}
