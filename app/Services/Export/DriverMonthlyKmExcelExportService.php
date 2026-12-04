<?php

namespace App\Services\Export;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Xuất Excel 3 sheet cho màn hình "Báo cáo chuyến, km & bảng kê tài xế":
 *   1. Tổng hợp km
 *   2. Bảng kê chuyến
 *   3. Đánh giá lái xe
 */
class DriverMonthlyKmExcelExportService
{
    private const NAVY = '1E3A5F';

    private const SUBHEADER_BG = 'EEF2F6';

    private const ZEBRA_BG = 'F8FAFC';

    private const TOTAL_BG = 'E2E8F0';

    private const BORDER_COLOR = 'CBD5E1';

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

        $this->writeHeaderBanner($sheet, $title, $headers, $lastCol);

        $rowNum = 3;
        foreach ($drivers as $idx => $driver) {
            $kmTotal = (float) ($driver['kmTotal'] ?? 0);
            $kmLoaded = (float) ($driver['kmLoaded'] ?? 0);
            $kmEmpty = (float) ($driver['kmEmpty'] ?? 0);
            $trips = (int) ($driver['trips'] ?? 0);
            $emptyTrips = (int) ($driver['emptyTrips'] ?? 0);
            $loadedRatio = $kmTotal > 0 ? round($kmLoaded / $kmTotal, 4) : 0;

            $sheet->setCellValue("A{$rowNum}", (string) ($driver['stationLabel'] ?? 'Chưa gán'));
            $sheet->setCellValue("B{$rowNum}", (string) ($driver['name'] ?? ''));
            $sheet->setCellValueExplicit("C{$rowNum}", (string) ($driver['code'] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValue("D{$rowNum}", $trips);
            $sheet->setCellValue("E{$rowNum}", $emptyTrips);
            $sheet->setCellValue("F{$rowNum}", $kmLoaded);
            $sheet->setCellValue("G{$rowNum}", $kmEmpty);
            $sheet->setCellValue("H{$rowNum}", $kmTotal);
            $sheet->setCellValue("I{$rowNum}", $trips > 0 ? $loadedRatio : null);

            $this->styleDataRow($sheet, $rowNum, $lastCol, $idx % 2 === 1);
            $sheet->getStyle("C{$rowNum}:E{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("F{$rowNum}:H{$rowNum}")->getNumberFormat()->setFormatCode('#,##0.0');
            $sheet->getStyle("I{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("I{$rowNum}")->getNumberFormat()->setFormatCode('0%');
            $sheet->getStyle("H{$rowNum}")->getFont()->setBold(true);

            $rowNum++;
        }

        // Dòng tổng cộng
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

        $this->writeHeaderBanner($sheet, $title, $headers, $lastCol);

        $rowNum = 3;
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

            $values = [
                $idx + 1,
                (string) ($row['date'] ?? ''),
                (string) ($row['code'] ?? ''),
                (string) ($row['type'] ?? ''),
                (string) ($row['plate'] ?? ''),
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

            foreach ($values as $colIdx => $val) {
                $col = Coordinate::stringFromColumnIndex($colIdx + 1);
                if ($colIdx === 4 && is_string($val)) {
                    $sheet->setCellValueExplicit("{$col}{$rowNum}", $val, DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue("{$col}{$rowNum}", $val);
                }
            }

            $this->styleDataRow($sheet, $rowNum, $lastCol, $idx % 2 === 1);
            $sheet->getStyle("A{$rowNum}:B{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("G{$rowNum}:K{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("M{$rowNum}:U{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("Z{$rowNum}:AA{$rowNum}")->getNumberFormat()->setFormatCode('#,##0.0');
            $sheet->getStyle("AB{$rowNum}")->getNumberFormat()->setFormatCode('#,##0');
            $sheet->getStyle("AC{$rowNum}")->getNumberFormat()->setFormatCode('#,##0.0');

            $rowNum++;
        }

        // Dòng tổng cộng
        $sheet->mergeCells("A{$rowNum}:F{$rowNum}");
        $sheet->setCellValue("A{$rowNum}", sprintf('TỔNG · %d dòng chuyến', count($statementRows)));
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

        $this->writeHeaderBanner($sheet, $title, $headers, $lastCol);

        $rowNum = 3;
        foreach ($evaluationDrivers as $idx => $driver) {
            $id = (int) ($driver['id'] ?? 0);

            $sheet->setCellValue("A{$rowNum}", (string) ($driver['name'] ?? ''));
            $sheet->setCellValueExplicit("B{$rowNum}", (string) ($driverCodes[$id] ?? ''), DataType::TYPE_STRING);
            $sheet->setCellValue("C{$rowNum}", (int) ($driver['trips'] ?? 0));
            $sheet->setCellValue("D{$rowNum}", (int) ($driver['flagged'] ?? 0));
            $sheet->setCellValue("E{$rowNum}", $driver['completion'] !== null ? round((float) $driver['completion']) : null);
            $sheet->setCellValue("F{$rowNum}", $driver['completionDiff'] !== null ? round((float) $driver['completionDiff']) : null);
            $sheet->setCellValue("G{$rowNum}", $driver['wait'] !== null ? round((float) $driver['wait']) : null);
            $sheet->setCellValue("H{$rowNum}", $driver['loading'] !== null ? round((float) $driver['loading']) : null);
            $sheet->setCellValue("I{$rowNum}", $driver['unloading'] !== null ? round((float) $driver['unloading']) : null);
            $sheet->setCellValue("J{$rowNum}", $driver['waitDiff'] !== null ? round((float) $driver['waitDiff']) : null);

            $this->styleDataRow($sheet, $rowNum, $lastCol, $idx % 2 === 1);
            $sheet->getStyle("B{$rowNum}:J{$rowNum}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("E{$rowNum}:J{$rowNum}")->getNumberFormat()->setFormatCode('#,##0');

            $rowNum++;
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

        foreach ($headers as $idx => $label) {
            $col = Coordinate::stringFromColumnIndex($idx + 1);
            $sheet->setCellValue("{$col}2", $label);
        }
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

    private function styleDataRow(Worksheet $sheet, int $rowNum, string $lastCol, bool $isStriped): void
    {
        $style = [
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
            'borders' => [
                'allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDER_COLOR]],
            ],
        ];
        if ($isStriped) {
            $style['fill'] = ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::ZEBRA_BG]];
        }
        $sheet->getStyle("A{$rowNum}:{$lastCol}{$rowNum}")->applyFromArray($style);
        $sheet->getRowDimension($rowNum)->setRowHeight(20);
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
