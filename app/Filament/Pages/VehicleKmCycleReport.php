<?php

namespace App\Filament\Pages;

use App\Models\Vehicle;
use App\Models\VehicleKmCycle;
use App\Services\Export\SimpleTableExcelExporter;
use App\Services\Import\CycleStartKmImporter;
use App\Services\Km\VehicleKmCycleRecorder;
use App\Services\Km\VehicleKmReportService;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Km đã chốt của từng xe theo kỳ KM over (12:00 ngày 23), so với km tính từ mốc chuyến để đối chiếu.
 */
class VehicleKmCycleReport extends Page implements HasTable
{
    use HasPageShield;
    use InteractsWithTable;

    protected static string|UnitEnum|null $navigationGroup = 'Vận hành';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calculator';

    protected static ?string $navigationLabel = 'Chốt KM over';

    protected static ?string $title = 'Chốt KM over theo kỳ';

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.pages.vehicle-km-cycle-report';

    /** Chặn gõ nhầm như "4" hay "4.000" (kiểu số Việt Nam) thành định mức vài km. */
    private const int MIN_KM_LIMIT = 1000;

    private const int MAX_KM_LIMIT = 100000;

    /** Tháng KM over đang xem (Y-m, tháng của mốc chốt cuối kỳ); trống thì lấy kỳ mới nhất đã có số liệu. */
    #[Url]
    public ?string $month = null;

    /** Số xe sẽ lưu ở bước xem lại; 0 khi file còn lỗi hoặc không có gì đổi. */
    public int $importableKmCount = 0;

    /** @var array<string, array{error: ?string, rows: list<array<string, mixed>>}> */
    protected array $startKmPreviews = [];

    /** @var array<int, array{start_km: ?float, start_at: ?Carbon, start_in_range: bool, end_km: ?float, end_at: ?Carbon, km_run: ?float, trip_count: int}>|null km tính từ mốc chuyến trong kỳ đang chọn, theo vehicle_id */
    protected ?array $checkpointSummary = null;

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => VehicleKmCycle::query()
                ->with('vehicle')
                ->where('cycle_start', $this->selectedCycleStart()))
            ->defaultSort('km_run', 'desc')
            ->paginated([25, 50, 100, 'all'])
            ->defaultPaginationPageOption(50)
            ->columns([
                TextColumn::make('index')->label('STT')->rowIndex()->alignCenter(),
                TextColumn::make('vehicle.plate_number')->label('Biển số')->searchable()->weight('bold'),
                TextColumn::make('vehicle_owner')->label('Chủ xe')->searchable(),
                TextColumn::make('km_limit')->label('Km định mức')->alignEnd()
                    ->formatStateUsing(fn ($state, VehicleKmCycle $record): string => $record->tracks_km_over ? number_format((int) $state, 0, ',', '.') : '—'),
                TextColumn::make('start_km')->label('Km đầu kỳ')->alignEnd()->formatStateUsing(fn ($state): string => self::km($state)),
                TextColumn::make('end_km')->label('Km cuối kỳ')->alignEnd()->formatStateUsing(fn ($state): string => self::km($state)),
                TextColumn::make('km_run')->label('Km đã chạy')->alignEnd()->sortable()->weight('bold')
                    ->formatStateUsing(fn ($state): string => self::km($state)),
                TextColumn::make('over_km')->label('Km vượt')->alignEnd()->sortable()
                    ->color(fn ($state): string => (float) $state > 0 ? 'danger' : 'gray')
                    ->formatStateUsing(fn ($state, VehicleKmCycle $record): string => $record->tracks_km_over ? self::km($state) : '—'),
                TextColumn::make('over_fee')->label('Tiền vượt (đ)')->alignEnd()->sortable()
                    ->color(fn ($state): string => (int) $state > 0 ? 'danger' : 'gray')
                    ->formatStateUsing(fn ($state, VehicleKmCycle $record): string => $record->tracks_km_over ? number_format((int) $state, 0, ',', '.') : '—'),
                TextColumn::make('checkpoint_km')->label('Km theo mốc chuyến')->alignEnd()
                    ->state(fn (VehicleKmCycle $record): ?float => $this->checkpointKmFor($record))
                    ->formatStateUsing(fn ($state): string => self::km($state))
                    ->tooltip(fn (VehicleKmCycle $record): ?string => $this->checkpointCoverageTooltip($record))
                    ->placeholder('—'),
                TextColumn::make('difference')->label('Chênh lệch')->alignEnd()
                    ->tooltip('Km đã chạy (chốt) trừ km tính từ mốc chuyến trong kỳ')
                    ->state(fn (VehicleKmCycle $record): ?float => $this->differenceFor($record))
                    ->color(fn (?float $state): string => abs($state ?? 0) > 100 ? 'warning' : 'gray')
                    ->formatStateUsing(fn ($state): string => $state === null ? '—' : ($state > 0 ? '+' : '').self::km($state))
                    ->placeholder('—'),
            ])
            ->filters([
                TernaryFilter::make('tracks_km_over')
                    ->label('Xe tính KM over')
                    ->trueLabel('Chỉ xe tính KM over')
                    ->falseLabel('Chỉ xe không tính')
                    ->default(true),
            ])
            ->headerActions([
                $this->importStartKmAction(),
                Action::make('exportExcel')
                    ->label('Xuất Excel')
                    ->icon('heroicon-m-arrow-down-tray')
                    ->color('success')
                    ->action(fn (): StreamedResponse => $this->exportExcel()),
            ])
            ->recordActions([$this->editKmLimitAction()])
            ->emptyStateHeading(fn (): string => 'Chưa có số liệu tháng '.VehicleKmCycleRecorder::monthOf($this->selectedCycleStart()))
            ->emptyStateDescription('Km của mỗi kỳ được lưu lúc job chốt km chạy (12:00 ngày 23 hằng tháng). Tháng cũ chưa có số liệu thì dùng "Import km đầu kỳ".');
    }

    public function selectPeriod(int $monthNumber, int $year): void
    {
        $this->month = sprintf('%04d-%02d', $year, $monthNumber);
        $this->checkpointSummary = null;
        $this->resetPage();
    }

    /**
     * @return list<int>
     */
    public function yearOptions(): array
    {
        $selectedYear = (int) substr($this->selectedMonth(), 0, 4);
        $currentYear = (int) VehicleKmCycleRecorder::monthOf(VehicleKmCycleRecorder::cycleStartFor(now()), 'Y');

        return range(min($selectedYear, $currentYear - 2), max($selectedYear, $currentYear));
    }

    /**
     * Đổi km định mức của xe trong kỳ. Kỳ đang chạy thì lưu cả vào xe để bảng điều xe và các kỳ sau dùng theo.
     */
    private function editKmLimitAction(): Action
    {
        return Action::make('editKmLimit')
            ->label('Sửa định mức')
            ->icon('heroicon-m-pencil-square')
            ->authorize(fn (): bool => self::canUpdateCycle())
            ->visible(fn (VehicleKmCycle $record): bool => $record->tracks_km_over)
            ->modalHeading(fn (VehicleKmCycle $record): string => 'Sửa km định mức xe '.$record->vehicle->plate_number)
            ->modalDescription(fn (VehicleKmCycle $record): string => 'Tháng '.VehicleKmCycleRecorder::monthOf($record->cycle_start).'. '
                .(self::isRunningCycle($record) ? 'Kỳ đang chạy: các kỳ sau cũng dùng định mức mới.' : 'Kỳ đã qua: chỉ đổi định mức của kỳ này.'))
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel('Lưu')
            ->fillForm(fn (VehicleKmCycle $record): array => ['km_limit' => $record->km_limit])
            ->schema([
                TextInput::make('km_limit')
                    ->label('Km định mức')
                    ->helperText('Km vượt và tiền vượt của kỳ được tính lại theo số này.')
                    ->suffix('km')
                    ->integer()
                    ->minValue(self::MIN_KM_LIMIT)
                    ->maxValue(self::MAX_KM_LIMIT)
                    ->required(),
            ])
            ->action(function (VehicleKmCycle $record, array $data): void {
                DB::transaction(function () use ($record, $data): void {
                    $record->applyLimit((int) $data['km_limit'])->save();

                    if (self::isRunningCycle($record)) {
                        $record->vehicle->update(['km_limit' => $record->km_limit]);
                    }
                });

                Notification::make()
                    ->title('Đã lưu km định mức xe '.$record->vehicle->plate_number)
                    ->success()
                    ->send();
            });
    }

    private static function isRunningCycle(VehicleKmCycle $record): bool
    {
        return $record->cycle_start->equalTo(VehicleKmCycleRecorder::cycleStartFor(now()));
    }

    private static function canUpdateCycle(): bool
    {
        return auth()->user()?->can(CycleStartKmImporter::PERMISSION) ?? false;
    }

    /**
     * Cập nhật km đầu kỳ của tháng được chọn theo số đã chốt với kế toán; mặc định là tháng đang xem.
     */
    private function importStartKmAction(): Action
    {
        return Action::make('importStartKm')
            ->label('Import km đầu kỳ')
            ->icon('heroicon-m-arrow-up-tray')
            ->color('info')
            ->authorize(fn (): bool => self::canUpdateCycle())
            ->modalHeading('Import km đầu kỳ')
            ->modalWidth(Width::SevenExtraLarge)
            ->steps([
                Step::make('Chọn file')
                    ->description('Chưa lưu gì ở bước này')
                    ->schema([
                        Select::make('cycle_start')
                            ->label('Tháng')
                            ->options(fn (): array => CycleStartKmImporter::importableCycles())
                            ->default(function (): string {
                                $cycles = CycleStartKmImporter::importableCycles();
                                $selected = $this->selectedCycleStart()->toDateTimeString();

                                return array_key_exists($selected, $cycles) ? $selected : array_key_first($cycles);
                            })
                            ->selectablePlaceholder(false)
                            ->required(),
                        FileUpload::make('file')
                            ->label('File Excel')
                            ->helperText('File cần 2 cột: Biển số xe, Km đầu kỳ. Chỉ điền km cho xe cần sửa, xe để trống giữ nguyên. Km cuối kỳ của tháng cũ lấy theo km đầu kỳ tháng sau (đã import, hoặc hệ thống tự cắt); km cuối và tiền vượt của tháng liền trước được tính lại theo số này.')
                            ->hintAction(Action::make('downloadStartKmTemplate')
                                ->label('Tải file mẫu')
                                ->icon('heroicon-m-arrow-down-tray')
                                ->action(fn (): StreamedResponse => $this->downloadStartKmTemplate()))
                            ->acceptedFileTypes([
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                'application/vnd.ms-excel',
                            ])
                            ->storeFiles(false)
                            ->required(),
                    ])
                    ->afterValidation(function (Get $get): void {
                        $rows = collect($this->previewStartKm($get('file'), (string) $get('cycle_start'))['rows'] ?? []);
                        $this->importableKmCount = $rows->contains('status', 'error') ? 0 : $rows->where('status', 'new')->count();
                    }),
                Step::make('Xem lại dữ liệu')
                    ->description('Kiểm tra rồi mới lưu')
                    ->schema([
                        Placeholder::make('preview')
                            ->hiddenLabel()
                            ->content(fn (Get $get): View => view('filament.pages.partials.import-trips-preview', [
                                'preview' => $this->previewStartKm($get('file'), (string) $get('cycle_start')),
                                'newLabel' => 'Sẽ sửa',
                                'columns' => [
                                    'plate' => 'Biển số',
                                    'owner' => 'Chủ xe',
                                    'old_km' => 'Km đầu kỳ cũ',
                                    'new_km' => 'Km đầu kỳ mới',
                                    'difference' => 'Chênh lệch',
                                    'end_km' => 'Km cuối kỳ / hiện tại',
                                    'fee' => 'Tiền vượt kỳ này (đ)',
                                    'previous_over' => 'Km vượt kỳ trước',
                                    'previous_fee' => 'Tiền vượt kỳ trước (đ)',
                                ],
                            ])),
                    ]),
            ])
            ->modalSubmitAction(fn (Action $action): Action => $action
                ->label(fn (): string => $this->importableKmCount > 0 ? "Lưu {$this->importableKmCount} xe" : 'Không có xe để lưu')
                ->disabled(fn (): bool => $this->importableKmCount === 0))
            ->action(function (array $data): void {
                /** @var TemporaryUploadedFile $file */
                $file = $data['file'];
                $result = app(CycleStartKmImporter::class)->import($file->getRealPath(), $data['cycle_start']);
                $hasErrors = $result['errors'] !== [];
                $monthLabel = VehicleKmCycleRecorder::monthOf(Carbon::parse($data['cycle_start']));

                $this->checkpointSummary = null;
                if (! $hasErrors) {
                    $this->month = VehicleKmCycleRecorder::monthOf(Carbon::parse($data['cycle_start']), 'Y-m');
                    $this->resetPage();
                }

                Notification::make()
                    ->title($hasErrors ? 'Chưa lưu: '.count($result['errors']).' lỗi' : "Đã cập nhật km đầu kỳ tháng {$monthLabel} cho {$result['updated']} xe")
                    // Nội dung có chữ lấy từ file nên phải escape: thông báo hiển thị HTML.
                    ->body(collect($result['errors'])->take(20)->map(fn (string $line): string => e($line))->implode('<br>'))
                    ->status($hasErrors ? 'danger' : 'success')
                    ->send();
            });
    }

    /**
     * @return array{error: ?string, rows: list<array<string, mixed>>}|null null khi chưa chọn file
     */
    private function previewStartKm(mixed $file, string $cycleStart): ?array
    {
        $file = Arr::first(Arr::wrap($file));

        return $file instanceof TemporaryUploadedFile
            ? $this->startKmPreviews[$file->getFilename().$cycleStart] ??= app(CycleStartKmImporter::class)->preview($file->getRealPath(), $cycleStart)
            : null;
    }

    /**
     * File mẫu có sẵn biển số các xe tính KM over; km để trống vì ô nào điền thì được coi là số đã chốt.
     */
    private function downloadStartKmTemplate(): StreamedResponse
    {
        $rows = Vehicle::query()
            ->orderBy('plate_number')
            ->get()
            ->filter(fn (Vehicle $vehicle): bool => $vehicle->tracksKmOver())
            ->map(fn (Vehicle $vehicle): array => [$vehicle->plate_number, null]);

        return app(SimpleTableExcelExporter::class)->download(
            title: 'Km đầu kỳ đã chốt với kế toán',
            headers: ['Biển số xe', 'Km đầu kỳ'],
            rows: $rows,
            filename: 'Mau-import-km-dau-ky.xlsx',
        );
    }

    public function getSubheading(): string
    {
        $cycle = $this->selectedCycle();

        $monthLabel = 'Tháng '.VehicleKmCycleRecorder::monthOf($this->selectedCycleStart());

        if ($cycle === null) {
            return $monthLabel.' · chưa có số liệu';
        }

        $totals = VehicleKmCycle::query()
            ->where('cycle_start', $cycle->cycle_start)
            ->where('tracks_km_over', true)
            ->selectRaw('count(*) as vehicles, sum(case when over_km > 0 then 1 else 0 end) as over_vehicles, coalesce(sum(over_km), 0) as over_km, coalesce(sum(over_fee), 0) as over_fee')
            ->first();

        return $monthLabel.' · kỳ '.$this->periodText($cycle)
            .' · '.(int) $totals->vehicles.' xe tính KM over, '.(int) $totals->over_vehicles.' xe vượt '
            .self::km((float) $totals->over_km).' km · tiền vượt '.number_format((int) $totals->over_fee, 0, ',', '.').' đ';
    }

    public function exportExcel(): StreamedResponse
    {
        $cycle = $this->selectedCycle();
        $records = $this->getFilteredSortedTableQuery()->get();

        $rows = $records->values()->map(fn (VehicleKmCycle $record, int $index): array => [
            $index + 1,
            $record->vehicle?->plate_number,
            $record->vehicle_owner,
            $record->tracks_km_over ? $record->km_limit : null,
            (float) $record->start_km,
            (float) $record->end_km,
            (float) $record->km_run,
            $record->tracks_km_over ? (float) $record->over_km : null,
            $record->tracks_km_over ? (int) $record->over_fee : null,
            $this->checkpointKmFor($record),
            $this->differenceFor($record),
        ]);

        return app(SimpleTableExcelExporter::class)->download(
            title: 'Chốt KM over tháng '.VehicleKmCycleRecorder::monthOf($this->selectedCycleStart()).($cycle ? ' (kỳ '.$this->periodText($cycle).')' : ''),
            headers: ['STT', 'Biển số', 'Chủ xe', 'Km định mức', 'Km đầu kỳ', 'Km cuối kỳ', 'Km đã chạy', 'Km vượt', 'Tiền vượt (đ)', 'Km theo mốc chuyến', 'Chênh lệch'],
            rows: $rows,
            filename: 'Chot-KM-over-thang-'.VehicleKmCycleRecorder::monthOf($this->selectedCycleStart(), 'm-Y').'.xlsx',
        );
    }

    /**
     * Tháng đang xem (Y-m); chưa chọn hoặc không hợp lệ thì lấy kỳ mới nhất đã có số liệu.
     */
    public function selectedMonth(): string
    {
        if (preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/', (string) $this->month)) {
            return $this->month;
        }

        $latest = VehicleKmCycle::query()->max('cycle_start');

        return VehicleKmCycleRecorder::monthOf($latest ? Carbon::parse($latest) : VehicleKmCycleRecorder::cycleStartFor(now()), 'Y-m');
    }

    /**
     * Kỳ của một tháng bắt đầu lúc 12:00 ngày 23 tháng liền trước (tháng 11 là kỳ 23/10 → 23/11).
     */
    private function selectedCycleStart(): Carbon
    {
        return Carbon::parse($this->selectedMonth().'-01')
            ->subMonthNoOverflow()
            ->setDay(VehicleKmCycleRecorder::CYCLE_DAY)
            ->setTime(VehicleKmCycleRecorder::CYCLE_HOUR, 0);
    }

    /**
     * Một dòng đại diện của kỳ đang xem; cycle_end lấy mốc chốt muộn nhất trong kỳ.
     */
    private function selectedCycle(): ?VehicleKmCycle
    {
        return VehicleKmCycle::query()->where('cycle_start', $this->selectedCycleStart())->orderByDesc('cycle_end')->first();
    }

    /**
     * Kỳ đầy đủ 12:00 ngày 23 → 12:00 ngày 23 tháng sau; nếu chưa tới mốc chốt (bản lưu tạm) thì ghi số tạm tính đến lúc nào.
     */
    private function periodText(VehicleKmCycle $cycle): string
    {
        $nominalEnd = $cycle->cycle_start->copy()->addMonthNoOverflow();
        $text = $cycle->cycle_start->format('H:i d/m/Y').' → '.$nominalEnd->format('H:i d/m/Y');

        return $cycle->cycle_end->lt($nominalEnd)
            ? $text.' (số tạm tính đến '.$cycle->cycle_end->format('H:i d/m/Y').', chốt chính thức lúc '.$nominalEnd->format('H:i d/m/Y').')'
            : $text;
    }

    private function checkpointKmFor(VehicleKmCycle $record): ?float
    {
        if ($this->checkpointSummary === null) {
            $cycle = $this->selectedCycle();
            $this->checkpointSummary = $cycle === null ? [] : app(VehicleKmReportService::class)->summarize(
                VehicleKmCycle::query()->where('cycle_start', $cycle->cycle_start)->pluck('vehicle_id')->map(fn ($id): int => (int) $id)->all(),
                Carbon::parse($cycle->cycle_start),
                Carbon::parse($cycle->cycle_end)->subSecond(),
            );
        }

        return $this->checkpointSummary[$record->vehicle_id]['km_run'] ?? null;
    }

    /**
     * Cột "Km theo mốc chuyến" chỉ tính từ mốc km đầu tiên có trong kỳ; nếu mốc đó nằm giữa kỳ
     * (kỳ đầu tiên áp dụng, hoặc xe mới có dữ liệu) thì phải nói rõ để không hiểu là km cả kỳ.
     */
    private function checkpointCoverageTooltip(VehicleKmCycle $record): ?string
    {
        $summary = $this->checkpointSummary[$record->vehicle_id] ?? null;

        if ($summary === null || ! $summary['start_in_range'] || $summary['start_at'] === null) {
            return null;
        }

        $startAt = Carbon::parse($summary['start_at']);
        $missingDays = (int) $startAt->diffInDays($record->cycle_start);
        $text = 'Chỉ có mốc km từ '.$startAt->format('H:i d/m/Y').' nên cột này chỉ tính từ đó';

        return $missingDays > 0
            ? $text.' (thiếu '.$missingDays.' ngày đầu kỳ chưa có mốc)'
            : $text;
    }

    private function differenceFor(VehicleKmCycle $record): ?float
    {
        $checkpointKm = $this->checkpointKmFor($record);

        return $checkpointKm === null ? null : round((float) $record->km_run - $checkpointKm, 1);
    }

    private static function km(mixed $km): string
    {
        return $km === null ? '—' : number_format((float) $km, 1, ',', '.');
    }
}
