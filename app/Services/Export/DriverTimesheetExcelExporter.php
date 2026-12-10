<?php

namespace App\Services\Export;

use App\Enums\ShiftType;
use App\Models\User;
use App\Services\Shift\DriverTimesheetService;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Style;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Xuất bảng công lái xe (DriverTimesheetService::forMonth) ra .xlsx:
 * sheet 1 là bảng công (mã NV, họ tên × ngày, tổng công, các dòng tổng), sheet 2 là dữ liệu chấm vào/ra gốc từng ca.
 */
class DriverTimesheetExcelExporter
{
    /** @var array<string, string> Màu nền theo loại công, khớp màu trên trang. */
    private const FILL_COLORS = [
        'full' => 'E0F2FE',
        'morning_half' => 'FEF3C7',
        'night_half' => 'E0E7FF',
        'day' => 'ECFDF5',
        'night' => 'F5F3FF',
    ];

    private const MISMATCH_COLOR = 'FFE4E6';

    /** @var array<string, string> */
    private const TOTAL_LABELS = [
        'full' => 'Tổng X',
        'morning_half' => 'Tổng X/2',
        'night_half' => 'Tổng Y/2',
        'day' => 'Tổng làm ca ngày (X + X/2)',
        'night' => 'Tổng làm ca đêm (X + Y/2)',
    ];

    /** @var list<string> */
    private const LOG_HEADERS = ['Mã NV', 'Họ và tên', 'Ngày công', 'Giờ vào', 'Giờ ra', 'Giờ ca ngày', 'Giờ ca đêm', 'Ca chọn trên app', 'Công tính ra', 'Ghi chú', 'Xe'];

    public function __construct(private readonly SimpleTableExcelExporter $tableExporter) {}

    /**
     * @param  array{days: list<Carbon>, rows: list<array{driver: User, cells: array<string, ShiftType>, total: float}>, totals: array<string, array{full: int, morning_half: int, night_half: int, day: int, night: int}>, logs: list<array<string, mixed>>}  $sheetData
     */
    public function build(array $sheetData, string $title): Spreadsheet
    {
        $days = $sheetData['days'];
        $headers = ['Mã NV', 'Họ và tên', ...array_map(fn ($day) => $day->format('d'), $days), 'Tổng công'];

        $driverRows = array_map(fn (array $row) => [
            $row['driver']->employee_code,
            $row['driver']->name,
            ...array_map(function ($day) use ($row): ?string {
                $type = $row['cells'][$day->toDateString()] ?? null;

                return $type ? DriverTimesheetService::label($type) : null;
            }, $days),
            $row['total'],
        ], $sheetData['rows']);

        $totalRows = array_map(fn (string $key) => [
            self::TOTAL_LABELS[$key],
            null,
            ...array_map(fn ($day) => $sheetData['totals'][$day->toDateString()][$key], $days),
            array_sum(array_column($sheetData['totals'], $key)),
        ], array_keys(self::TOTAL_LABELS));

        $spreadsheet = $this->tableExporter->build($title, $headers, [...$driverRows, ...$totalRows]);
        $sheet = $spreadsheet->getActiveSheet();

        $lastColumn = Coordinate::stringFromColumnIndex(count($headers));
        $lastDriverRow = 2 + count($driverRows);
        $lastRow = $lastDriverRow + count($totalRows);

        $sheet->setAutoFilter("A2:{$lastColumn}".max(2, $lastDriverRow));
        $sheet->freezePane('C3');
        $sheet->getStyle("C2:{$lastColumn}{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("A2:{$lastColumn}{$lastRow}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle('A'.($lastDriverRow + 1).":{$lastColumn}{$lastRow}")->getFont()->setBold(true);

        foreach ($sheetData['rows'] as $index => $row) {
            foreach ($days as $dayIndex => $day) {
                $type = $row['cells'][$day->toDateString()] ?? null;
                if ($type) {
                    $this->fill($sheet->getStyle(Coordinate::stringFromColumnIndex($dayIndex + 3).($index + 3)), DriverTimesheetService::totalKey($type));
                }
            }
        }

        foreach (array_keys(self::TOTAL_LABELS) as $offset => $key) {
            $totalRow = $lastDriverRow + 1 + $offset;
            $sheet->mergeCells("A{$totalRow}:B{$totalRow}");
            $this->fill($sheet->getStyle("A{$totalRow}"), $key);
        }

        $spreadsheet->addExternalSheet($this->buildLogSheet($sheetData['logs'], $title));
        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * @param  list<array{driver: User, date: string, picked: ?ShiftType, start: Carbon, end: ?Carbon, day_hours: float, night_hours: float, type: ShiftType, mismatch: bool, plate: ?string}>  $logs
     */
    private function buildLogSheet(array $logs, string $title): Worksheet
    {
        $rows = array_map(fn (array $log) => [
            $log['driver']->employee_code,
            $log['driver']->name,
            Carbon::parse($log['date'])->format('d/m/Y'),
            $log['start']->format('d/m/Y H:i'),
            $log['end']?->format('d/m/Y H:i') ?? 'Đang trong ca',
            $log['day_hours'],
            $log['night_hours'],
            $log['picked'] ? DriverTimesheetService::label($log['picked']) : null,
            DriverTimesheetService::label($log['type']),
            $log['mismatch'] ? 'Lệch ca chọn trên app' : null,
            $log['plate'],
        ], $logs);

        $sheet = $this->tableExporter->build('Dữ liệu chấm vào/ra — '.$title, self::LOG_HEADERS, $rows)->getActiveSheet();
        $sheet->setTitle('Dữ liệu chấm vào-ra');

        foreach ($logs as $index => $log) {
            if ($log['mismatch']) {
                $sheet->getStyle('A'.($index + 3).':K'.($index + 3))->getFill()
                    ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::MISMATCH_COLOR);
            }
        }

        return $sheet;
    }

    /**
     * @param  array{days: list<Carbon>, rows: list<array{driver: User, cells: array<string, ShiftType>, total: float}>, totals: array<string, array{full: int, morning_half: int, night_half: int, day: int, night: int}>, logs: list<array<string, mixed>>}  $sheetData
     */
    public function download(array $sheetData, string $title, string $filename): StreamedResponse
    {
        $spreadsheet = $this->build($sheetData, $title);

        return response()->streamDownload(function () use ($spreadsheet): void {
            (new Xlsx($spreadsheet))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'max-age=0',
        ]);
    }

    private function fill(Style $style, string $key): void
    {
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::FILL_COLORS[$key]);
    }
}
