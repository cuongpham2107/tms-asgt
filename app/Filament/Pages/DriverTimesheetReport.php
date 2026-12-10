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
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Bảng công lái xe theo tháng: mỗi ô là X / X/2 / Y/2 tách theo giờ vào - ra ca thực tế,
 * dòng cuối tổng số X, X/2, Y/2 và tổng làm ca ngày / đêm của từng ngày;
 * bên dưới là dữ liệu chấm vào/ra gốc của từng ca để đối chiếu (bấm một ô để lọc).
 */
class DriverTimesheetReport extends Page
{
    use HasPageShield;
    use WithPagination;

    public const LOGS_PER_PAGE = 50;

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

    public ?int $logDriverId = null;

    public ?string $logDate = null;

    public string $logSearch = '';

    public function mount(): void
    {
        $this->month = self::normalizeMonth($this->month);
    }

    public function selectPeriod(int $monthNumber, int $year): void
    {
        $this->month = self::normalizeMonth(sprintf('%04d-%02d', $year, $monthNumber));
        $this->clearLogFilter();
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
        $this->clearLogFilter();
    }

    /**
     * Bấm một ô của bảng công: lọc bảng chấm vào/ra về đúng lái xe và ngày đó.
     */
    public function focusCell(int $driverId, string $date): void
    {
        $this->logDriverId = $driverId;
        $this->logDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : null;
        $this->logSearch = '';
        $this->resetPage('logPage');
    }

    public function clearLogFilter(): void
    {
        $this->logDriverId = null;
        $this->logDate = null;
        $this->logSearch = '';
        $this->resetPage('logPage');
    }

    public function updatedLogSearch(): void
    {
        $this->resetPage('logPage');
    }

    /**
     * @return list<array{driver: User, date: string, picked: ?ShiftType, start: Carbon, end: ?Carbon, day_hours: float, night_hours: float, type: ShiftType, mismatch: bool, plate: ?string}>
     */
    public function filteredLogs(): array
    {
        $search = mb_strtolower(trim($this->logSearch));

        return array_values(array_filter($this->sheet['logs'], fn (array $log): bool => ($this->logDriverId === null || $log['driver']->id === $this->logDriverId)
            && ($this->logDate === null || $log['date'] === $this->logDate)
            && ($search === '' || str_contains(mb_strtolower($log['driver']->employee_code.' '.$log['driver']->name), $search))));
    }

    public function logsPage(): LengthAwarePaginator
    {
        $logs = $this->filteredLogs();
        $page = $this->getPage('logPage');

        return new LengthAwarePaginator(
            array_slice($logs, ($page - 1) * self::LOGS_PER_PAGE, self::LOGS_PER_PAGE),
            count($logs),
            self::LOGS_PER_PAGE,
            $page,
            ['pageName' => 'logPage'],
        );
    }

    /**
     * @return array{days: list<Carbon>, rows: list<array{driver: User, cells: array<string, ShiftType>, total: float}>, totals: array<string, array{full: int, morning_half: int, night_half: int, day: int, night: int}>, logs: list<array<string, mixed>>}
     */
    #[Computed]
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
            $this->sheet,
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
