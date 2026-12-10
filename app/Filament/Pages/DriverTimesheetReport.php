<?php

namespace App\Filament\Pages;

use App\Enums\OnDutyLocation;
use App\Enums\ShiftType;
use App\Models\User;
use App\Services\Export\DriverTimesheetExcelExporter;
use App\Services\Shift\DriverTimesheetService;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Carbon\Carbon;
use Filament\Pages\Page;
use Livewire\Attributes\Url;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Bảng công lái xe theo tháng: mỗi ô là X / X/2 / Y/2 tách theo giờ vào - ra ca thực tế,
 * dòng cuối tổng số X, X/2, Y/2 của từng ngày.
 */
class DriverTimesheetReport extends Page
{
    use HasPageShield;

    protected static string|UnitEnum|null $navigationGroup = 'Vận hành';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';

    protected static ?string $navigationLabel = 'Bảng công lái xe';

    protected static ?string $title = 'Bảng công lái xe';

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.pages.driver-timesheet-report';

    #[Url]
    public string $month = '';

    #[Url]
    public string $station = 'all';

    public function mount(): void
    {
        $this->month = self::normalizeMonth($this->month);
    }

    public function selectPeriod(int $monthNumber, int $year): void
    {
        $this->month = self::normalizeMonth(sprintf('%04d-%02d', $year, $monthNumber));
    }

    /**
     * @return list<int>
     */
    public function yearOptions(): array
    {
        $selectedYear = (int) substr($this->month, 0, 4);

        return range(min($selectedYear, now()->year - 2), max($selectedYear, now()->year + 1));
    }

    public function filterStation(string $value): void
    {
        $this->station = $value === 'all' || OnDutyLocation::tryFrom($value) ? $value : 'all';
    }

    /**
     * @return array{days: list<Carbon>, rows: list<array{driver: User, cells: array<string, ShiftType>, total: float}>, totals: array<string, array{full: int, morning_half: int, night_half: int}>}
     */
    public function sheet(): array
    {
        return DriverTimesheetService::forMonth(
            Carbon::createFromFormat('Y-m-d', $this->month.'-01'),
            $this->station === 'all' ? null : $this->station,
        );
    }

    public function exportExcel(DriverTimesheetExcelExporter $exporter): StreamedResponse
    {
        return $exporter->download(
            $this->sheet(),
            'Bảng công lái xe tháng '.Carbon::createFromFormat('Y-m-d', $this->month.'-01')->format('m/Y'),
            "bang-cong-lai-xe-{$this->month}.xlsx",
        );
    }

    public static function normalizeMonth(string $month): string
    {
        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)
            ? $month
            : now()->format('Y-m');
    }
}
