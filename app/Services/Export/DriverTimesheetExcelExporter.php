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
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Xuất bảng công lái xe (DriverTimesheetService::forMonth) ra .xlsx: lái xe × ngày, cột tổng công, 3 dòng tổng X / X/2 / Y/2.
 */
class DriverTimesheetExcelExporter
{
    /** @var array<string, string> Màu nền theo loại công, khớp màu trên trang. */
    private const FILL_COLORS = [
        'full' => 'E0F2FE',
        'morning_half' => 'FEF3C7',
        'night_half' => 'E0E7FF',
    ];

    /** @var array<string, string> */
    private const TOTAL_LABELS = [
        'full' => 'Tổng X',
        'morning_half' => 'Tổng X/2',
        'night_half' => 'Tổng Y/2',
    ];

    public function __construct(private readonly SimpleTableExcelExporter $tableExporter) {}

    /**
     * @param  array{days: list<Carbon>, rows: list<array{driver: User, cells: array<string, ShiftType>, total: float}>, totals: array<string, array{full: int, morning_half: int, night_half: int}>}  $sheetData
     */
    public function build(array $sheetData, string $title): Spreadsheet
    {
        $days = $sheetData['days'];
        $headers = ['Lái xe', ...array_map(fn ($day) => $day->format('d'), $days), 'Tổng công'];

        $driverRows = array_map(fn (array $row) => [
            $row['driver']->name,
            ...array_map(function ($day) use ($row): ?string {
                $type = $row['cells'][$day->toDateString()] ?? null;

                return $type ? DriverTimesheetService::label($type) : null;
            }, $days),
            $row['total'],
        ], $sheetData['rows']);

        $totalRows = array_map(fn (string $key) => [
            self::TOTAL_LABELS[$key],
            ...array_map(fn ($day) => $sheetData['totals'][$day->toDateString()][$key], $days),
            array_sum(array_column($sheetData['totals'], $key)),
        ], array_keys(self::TOTAL_LABELS));

        $spreadsheet = $this->tableExporter->build($title, $headers, [...$driverRows, ...$totalRows]);
        $sheet = $spreadsheet->getActiveSheet();

        $lastColumn = Coordinate::stringFromColumnIndex(count($headers));
        $lastDriverRow = 2 + count($driverRows);
        $lastRow = $lastDriverRow + count($totalRows);

        $sheet->setAutoFilter("A2:{$lastColumn}".max(2, $lastDriverRow));
        $sheet->freezePane('B3');
        $sheet->getStyle("B2:{$lastColumn}{$lastRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle("A2:{$lastColumn}{$lastRow}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle('A'.($lastDriverRow + 1).":{$lastColumn}{$lastRow}")->getFont()->setBold(true);

        foreach ($sheetData['rows'] as $index => $row) {
            foreach ($days as $dayIndex => $day) {
                $type = $row['cells'][$day->toDateString()] ?? null;
                if ($type) {
                    $this->fill($sheet->getStyle(Coordinate::stringFromColumnIndex($dayIndex + 2).($index + 3)), DriverTimesheetService::totalKey($type));
                }
            }
        }

        foreach (array_keys(self::TOTAL_LABELS) as $offset => $key) {
            $this->fill($sheet->getStyle('A'.($lastDriverRow + 1 + $offset)), $key);
        }

        return $spreadsheet;
    }

    /**
     * @param  array{days: list<Carbon>, rows: list<array{driver: User, cells: array<string, ShiftType>, total: float}>, totals: array<string, array{full: int, morning_half: int, night_half: int}>}  $sheetData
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
