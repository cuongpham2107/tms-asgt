<?php

namespace App\Filament\Pages;

use App\Enums\CargoType;
use App\Enums\CheckpointType;
use App\Enums\FreightPricingMethod;
use App\Enums\FreightRateType;
use App\Enums\OrderType;
use App\Enums\SurchargeType;
use App\Enums\VehicleType;
use App\Filament\Resources\Customers\Schemas\CustomerForm;
use App\Filament\Resources\FreightRates\Schemas\FreightRateForm;
use App\Filament\Resources\Orders\Schemas\OrderForm;
use App\Filament\Traits\HasTripStatistics;
use App\Models\Area;
use App\Models\Customer;
use App\Models\FeeType;
use App\Models\FreightRate;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderCharge;
use App\Models\OrderDeliveryPoint;
use App\Models\Trip;
use App\Models\TripCheckpoint;
use App\Models\User;
use App\Services\Billing\OrderChargeCalculator;
use App\Services\Billing\TravelTimeFormula;
use App\Services\Export\BillingStatement\BillingStatementExporter;
use App\Services\Export\BillingStatement\BillingStatementTemplates;
use App\Services\Export\TripExcelBatchExportService;
use App\Services\Export\TripExcelExportService;
use App\Services\Import\CompletedTripImporter;
use App\Services\Import\OrderPackagesImporter;
use App\Services\Trip\DeliveryProgressSyncService;
use App\Services\Trip\TripCheckpointSequenceValidator;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Carbon\Carbon;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Support\RawJs;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Url;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

class TripStatisticsReport extends Page
{
    use HasPageShield;
    use HasTripStatistics;

    protected static string|UnitEnum|null $navigationGroup = 'Cước vận chuyển';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-table-cells';

    protected static ?string $navigationLabel = 'Bảng kê';

    protected static ?string $title = 'Bảng thống kê tổng hợp các chuyến đã phục vụ';

    protected static ?int $navigationSort = 0;

    protected string $view = 'filament.pages.trip-statistics-report';

    #[Url]
    public ?string $startDate = null;

    #[Url]
    public ?string $endDate = null;

    #[Url]
    public ?string $datePreset = 'thisMonth';

    #[Url]
    public string $activeTab = 'HHHK';

    #[Url]
    public string $serviceType = 'HHHK';

    #[Url]
    public ?int $customerId = null;

    #[Url]
    public ?int $areaId = null;

    /** @var array<int, string> */
    #[Url]
    public array $journeys = [];

    #[Url]
    public ?string $sortBy = null;

    #[Url]
    public string $sortDirection = 'asc';

    #[Url]
    public string $vehicleOwner = 'all';

    #[Url]
    public ?string $search = null;

    #[Url]
    public int $perPage = 25;

    /** Lọc tab Hàng ngoài theo trạng thái cước: 'locked' (đã xuất bảng kê) | 'missing' (chưa có giá) */
    #[Url]
    public ?string $chargeStatus = null;

    public int $page = 1;

    /** Đổi giá trị này sau mỗi lần ghi dữ liệu để widget React nhận cấu hình mới. */
    public int $dataVersion = 0;

    /** Số chuyến sẽ lưu ở cửa sổ Import chuyến thiếu; 0 thì khoá nút lưu. */
    public int $importableTripCount = 0;

    /** @var array<string, array{error: ?string, rows: list<array<string, mixed>>}> */
    protected array $importTripsPreview = [];

    public function mount(): void
    {
        $now = now();

        if (blank($this->startDate)) {
            $this->startDate = $now->copy()->startOfMonth()->format('Y-m-d');
        }

        if (blank($this->endDate)) {
            $this->endDate = $now->format('Y-m-d');
        }

        $this->syncDatePreset();

        if (filled($this->activeTab) && in_array($this->activeTab, ['HHHK', 'external', 'empty', 'all'])) {
            $this->serviceType = $this->activeTab;
        } elseif (filled($this->serviceType) && in_array($this->serviceType, ['HHHK', 'external', 'empty', 'all'])) {
            $this->activeTab = $this->serviceType;
        } else {
            $this->activeTab = 'HHHK';
            $this->serviceType = 'HHHK';
        }
    }

    public function bumpDataVersion(): void
    {
        $this->dataVersion++;
    }

    public function setActiveTab(string $tab): void
    {
        $this->activeTab = $tab;
        $this->serviceType = $tab;
        $this->journeys = [];
        $this->page = 1;
    }

    public function updatedActiveTab(): void
    {
        $this->serviceType = $this->activeTab;
        $this->journeys = [];
        $this->page = 1;
    }

    public function updatedSearch(): void
    {
        $this->forgetLoadedRows();
        $this->page = 1;
    }

    public function updatedStartDate(): void
    {
        $this->syncDatePreset();
        $this->forgetLoadedRows();
        $this->page = 1;
    }

    public function updatedEndDate(): void
    {
        $this->syncDatePreset();
        $this->forgetLoadedRows();
        $this->page = 1;
    }

    public function updatedServiceType(): void
    {
        $this->activeTab = $this->serviceType;
        $this->journeys = [];
        $this->page = 1;
    }

    public function updatedCustomerId(): void
    {
        $this->forgetLoadedRows();
        $this->page = 1;
    }

    public function updatedAreaId(): void
    {
        $this->journeys = [];
        $this->page = 1;
    }

    /**
     * @param  array<int, string>  $journeys
     */
    public function setJourneys(array $journeys): void
    {
        $this->journeys = array_values(array_unique(array_filter(array_map(
            static fn (mixed $value): string => trim((string) $value),
            $journeys,
        ))));
        $this->page = 1;
    }

    public function updatedJourneys(): void
    {
        $this->journeys = array_values(array_unique(array_filter(array_map(
            static fn (mixed $value): string => trim((string) $value),
            $this->journeys,
        ))));
        $this->page = 1;
    }

    public function setSort(string $column, string $direction = 'asc'): void
    {
        $this->sortBy = $column;
        $this->sortDirection = $direction === 'desc' ? 'desc' : 'asc';
        $this->page = 1;
    }

    public function sortTable(string $column): void
    {
        if ($this->sortBy !== $column) {
            $this->sortBy = $column;
            $this->sortDirection = 'asc';
        } elseif ($this->sortDirection === 'asc') {
            $this->sortDirection = 'desc';
        } else {
            $this->sortBy = null;
            $this->sortDirection = 'asc';
        }

        $this->page = 1;
    }

    public function updatedVehicleOwner(): void
    {
        $this->forgetLoadedRows();
        $this->page = 1;
    }

    public function updatedPerPage(): void
    {
        $this->page = 1;
    }

    /**
     * Các hàm phân trang mà <x-filament::pagination> gọi (cùng chữ ký với WithPagination của Livewire).
     */
    public function gotoPage(int $page, string $pageName = 'page'): void
    {
        $this->page = max(1, $page);
    }

    public function previousPage(string $pageName = 'page'): void
    {
        $this->gotoPage($this->page - 1);
    }

    public function nextPage(string $pageName = 'page'): void
    {
        $this->gotoPage($this->page + 1);
    }

    public function setDatePreset(string $preset): void
    {
        $this->datePreset = $preset;

        if (($dates = self::presetDates($preset)) !== null) {
            [$this->startDate, $this->endDate] = $dates;
        }

        $this->forgetLoadedRows();
        $this->page = 1;
    }

    /**
     * Khoảng ngày (Y-m-d) của nút chọn nhanh; job trip-stats:warm-cache tính sẵn đúng các khoảng này.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function presetDates(string $preset): ?array
    {
        $now = now();

        return match ($preset) {
            'today' => [$now->format('Y-m-d'), $now->format('Y-m-d')],
            'yesterday' => [$now->copy()->subDay()->format('Y-m-d'), $now->copy()->subDay()->format('Y-m-d')],
            'last7days' => [$now->copy()->subDays(6)->format('Y-m-d'), $now->format('Y-m-d')],
            'thisMonth' => [$now->copy()->startOfMonth()->format('Y-m-d'), $now->format('Y-m-d')],
            'lastMonth' => [
                $now->copy()->subMonthNoOverflow()->startOfMonth()->format('Y-m-d'),
                $now->copy()->subMonthNoOverflow()->endOfMonth()->format('Y-m-d'),
            ],
            default => null,
        };
    }

    public function syncDatePreset(): void
    {
        if ($this->datePreset !== null && $this->matchesPresetDates($this->datePreset)) {
            return;
        }

        $now = now();
        $today = $now->format('Y-m-d');
        $yesterday = $now->copy()->subDay()->format('Y-m-d');

        $this->datePreset = match (true) {
            $this->startDate === $now->copy()->startOfMonth()->format('Y-m-d') && $this->endDate === $today => 'thisMonth',
            $this->startDate === $today && $this->endDate === $today => 'today',
            $this->startDate === $yesterday && $this->endDate === $yesterday => 'yesterday',
            $this->startDate === $now->copy()->subDays(6)->format('Y-m-d') && $this->endDate === $today => 'last7days',
            $this->startDate === $now->copy()->subMonthNoOverflow()->startOfMonth()->format('Y-m-d') && $this->endDate === $now->copy()->subMonthNoOverflow()->endOfMonth()->format('Y-m-d') => 'lastMonth',
            default => null,
        };
    }

    private function matchesPresetDates(string $preset): bool
    {
        $now = now();
        $today = $now->format('Y-m-d');
        $yesterday = $now->copy()->subDay()->format('Y-m-d');

        return match ($preset) {
            'today' => $this->startDate === $today && $this->endDate === $today,
            'yesterday' => $this->startDate === $yesterday && $this->endDate === $yesterday,
            'last7days' => $this->startDate === $now->copy()->subDays(6)->format('Y-m-d') && $this->endDate === $today,
            'thisMonth' => $this->startDate === $now->copy()->startOfMonth()->format('Y-m-d') && $this->endDate === $today,
            'lastMonth' => $this->startDate === $now->copy()->subMonthNoOverflow()->startOfMonth()->format('Y-m-d') && $this->endDate === $now->copy()->subMonthNoOverflow()->endOfMonth()->format('Y-m-d'),
            default => false,
        };
    }

    public function isDatePresetActive(string $preset): bool
    {
        return $this->datePreset === $preset;
    }

    public const DATE_PRESETS = [
        'today' => 'Hôm nay',
        'yesterday' => 'Hôm qua',
        'last7days' => '7 ngày qua',
        'thisMonth' => 'Tháng này',
        'lastMonth' => 'Tháng trước',
    ];

    public function getSubheading(): string
    {
        $from = Carbon::parse($this->startDate)->format('d/m/Y');
        $to = Carbon::parse($this->endDate)->format('d/m/Y');

        return $from === $to ? "Ngày {$from}" : "Từ {$from} đến {$to}";
    }

    /**
     * Cùng bố cục với các page Báo cáo tài xế / Kiểm soát xe: khoảng thời gian và công cụ nằm ở header.
     */
    protected function getHeaderActions(): array
    {
        $presetActions = collect(self::DATE_PRESETS)->map(fn (string $label, string $preset): Action => Action::make('preset_'.$preset)
            ->label($label)
            ->color(fn (): string => $this->isDatePresetActive($preset) ? 'primary' : 'gray')
            ->action(fn () => $this->setDatePreset($preset)));

        return [
            ...$presetActions->values()->all(),
            Action::make('pickRange')
                ->label('Chọn ngày')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->color(fn (): string => $this->datePreset === null ? 'primary' : 'gray')
                ->modalWidth(Width::Medium)
                ->modalSubmitActionLabel('Xem')
                ->fillForm(fn (): array => ['startDate' => $this->startDate, 'endDate' => $this->endDate])
                ->schema([
                    DatePicker::make('startDate')->label('Từ ngày')->native(false)->displayFormat('d/m/Y')->required(),
                    DatePicker::make('endDate')->label('Đến ngày')->native(false)->displayFormat('d/m/Y')->afterOrEqual('startDate')->required(),
                ])
                ->action(function (array $data): void {
                    $this->startDate = Carbon::parse($data['startDate'])->format('Y-m-d');
                    $this->endDate = Carbon::parse($data['endDate'])->format('Y-m-d');
                    $this->syncDatePreset();
                    $this->forgetLoadedRows();
                    $this->page = 1;
                }),
            $this->importPackagesAction(),
            $this->importTripsAction(),
            Action::make('export')
                ->label('Xuất Excel (.xlsx)')
                ->icon('heroicon-m-arrow-down-tray')
                ->color('success')
                ->action(fn (): ?StreamedResponse => $this->exportExcel()),
            $this->exportBillingStatementAction(),
        ];
    }

    private function canEditCharges(): bool
    {
        return auth()->user()?->can('Update:TripCharge') ?? false;
    }

    /**
     * Xuất bảng kê đối chiếu theo mẫu Excel của khách — lấy đúng các dòng đang hiển thị (đã lọc 1 khách).
     */
    private function exportBillingStatementAction(): Action
    {
        $customer = fn (): ?Customer => $this->customerId ? Customer::find($this->customerId) : null;
        $templates = fn (): array => BillingStatementTemplates::optionsForCustomerCode($customer()?->code);
        $defaultTitle = function (?string $templateKey): string {
            $template = BillingStatementTemplates::all()[$templateKey] ?? null;
            $period = Carbon::parse($this->endDate ?? now())->format('m/Y');

            return $template === null ? '' : "{$template['title']} THÁNG {$period}";
        };

        return Action::make('exportBillingStatement')
            ->label('Xuất bảng kê')
            ->icon(Heroicon::OutlinedDocumentText)
            ->color('success')
            ->visible(fn (): bool => $this->activeTab === 'external')
            ->disabled(fn (): bool => $templates() === [])
            ->tooltip(fn (): ?string => match (true) {
                $this->customerId === null => 'Lọc 1 khách hàng trước khi xuất bảng kê',
                $templates() === [] => 'Khách này chưa có mẫu bảng kê',
                default => null,
            })
            ->modalHeading('Xuất bảng kê đối chiếu')
            ->modalDescription('Xuất đúng các dòng đang hiển thị trên bảng theo mẫu của khách hàng.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Xuất file')
            ->fillForm(function () use ($templates, $defaultTitle): array {
                $templateKey = array_key_first($templates());

                return [
                    'template' => $templateKey,
                    'title' => $defaultTitle($templateKey),
                    'sign_date' => now()->format('Y-m-d'),
                    'lock_after_export' => false,
                ];
            })
            ->schema([
                Select::make('template')
                    ->label('Mẫu bảng kê')
                    ->options($templates)
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (?string $state, Set $set) => $set('title', $defaultTitle($state))),
                TextInput::make('title')->label('Tiêu đề')->required()->maxLength(255),
                DatePicker::make('sign_date')->label('Ngày ký')->native(false)->displayFormat('d/m/Y')->required(),
                Grid::make(3)->schema([
                    TextInput::make('invoice_symbol')->label('Ký hiệu HĐ GTGT')->maxLength(50),
                    TextInput::make('invoice_number')->label('Số HĐ')->maxLength(50),
                    DatePicker::make('invoice_date')->label('Ngày HĐ')->native(false)->displayFormat('d/m/Y'),
                ]),
                Toggle::make('lock_after_export')
                    ->label('Khoá dòng cước sau khi xuất')
                    ->helperText('Bật nếu đây là bảng kê chính thức chốt công nợ để khoá chỉnh sửa')
                    ->visible(fn (): bool => $this->canEditCharges())
                    ->default(false),
            ])
            ->action(function (array $data) use ($customer): ?StreamedResponse {
                $selectedCustomer = $customer();
                if ($selectedCustomer === null) {
                    Notification::make()->title('Lọc 1 khách hàng trước khi xuất bảng kê')->warning()->send();

                    return null;
                }

                $result = app(BillingStatementExporter::class)->build($this->getAllRows(), $selectedCustomer, $data['template'], $data);

                if ($result['order_ids'] === []) {
                    Notification::make()->title('Không có đơn nào của khách này trong bảng đang hiển thị')->warning()->send();

                    return null;
                }

                // Chỉ khoá dòng đã có giá nếu người dùng có quyền chỉnh sửa cước và chọn khoá sau khi xuất.
                if ($this->canEditCharges() && ($data['lock_after_export'] ?? false)) {
                    OrderCharge::query()
                        ->whereIn('order_id', $result['order_ids'])
                        ->whereNotNull('base_price')
                        ->whereNull('exported_at')
                        ->get()->each->update(['exported_at' => now(), 'exported_by' => Auth::id()]);
                    $this->clearBaseRowsCache();
                    $this->bumpDataVersion();
                }

                if ($result['unmapped_fees'] !== []) {
                    Notification::make()
                        ->title('Có phí không có cột riêng trong mẫu')
                        ->body(implode(', ', $result['unmapped_fees']).' — đã ghi vào cột Ghi chú và vẫn cộng trong Tổng.')
                        ->warning()
                        ->send();
                }

                $spreadsheet = $result['spreadsheet'];
                $filename = 'Bang-ke-'.str($selectedCustomer->code)->slug().'-'.now()->format('Ymd-His').'.xlsx';

                return response()->streamDownload(
                    fn () => (new Xlsx($spreadsheet))->save('php://output'),
                    $filename,
                    ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
                );
            });
    }

    public function resetFilters(): void
    {
        $now = now();
        $this->startDate = $now->copy()->startOfMonth()->format('Y-m-d');
        $this->endDate = $now->format('Y-m-d');
        $this->datePreset = 'thisMonth';
        $this->customerId = null;
        $this->areaId = null;
        $this->journeys = [];
        $this->sortBy = null;
        $this->sortDirection = 'asc';
        $this->vehicleOwner = 'all';
        $this->search = null;
        $this->chargeStatus = null;
        $this->forgetLoadedRows();
        $this->page = 1;
    }

    public function toggleChargeStatus(string $status): void
    {
        $this->chargeStatus = $this->chargeStatus === $status ? null : $status;
        $this->page = 1;
    }

    public function toggleArea(int $areaId): void
    {
        $this->areaId = $this->areaId === $areaId ? null : $areaId;
        $this->page = 1;
    }

    public function updateOrderMetric(int $orderId, string $field, mixed $value): void
    {
        if (! $this->canEditCharges()) {
            Notification::make()
                ->title('Bạn không có quyền chỉnh sửa số liệu bảng kê')
                ->danger()
                ->send();

            return;
        }

        if (! in_array($field, ['total_packages', 'total_weight'], true)) {
            return;
        }

        /** @var Order|null $order */
        $order = Order::find($orderId);
        if (! $order) {
            Notification::make()
                ->title('Không tìm thấy đơn hàng')
                ->danger()
                ->send();

            return;
        }

        if ($field === 'total_packages') {
            $cleanVal = ($value === '' || $value === null) ? null : max(0, (int) $value);
            $order->total_packages = $cleanVal;
            $label = 'PCS';
            $displayVal = $cleanVal !== null ? number_format($cleanVal) : '0';
        } else {
            $cleanVal = ($value === '' || $value === null) ? null : max(0, round((float) $value, 2));
            $order->total_weight = $cleanVal;
            $label = 'GW';
            $displayVal = $cleanVal !== null ? number_format($cleanVal, 2) : '0';
        }

        $order->save();

        $this->clearBaseRowsCache();
        $this->bumpDataVersion();

        Notification::make()
            ->title("Đã cập nhật {$label}: {$displayVal}")
            ->body($order->order_code ? "Đơn hàng: {$order->order_code}" : null)
            ->success()
            ->send();
    }

    public function importPackagesAction(): Action
    {
        return Action::make('importPackages')
            ->label('Import cân kiện')
            ->icon('heroicon-m-arrow-up-tray')
            ->color('info')
            ->authorize(fn (): bool => $this->canEditCharges())
            ->visible(fn (): bool => $this->activeTab === 'HHHK')
            ->modalHeading('Import PCS / GW cho đơn HHHK')
            ->modalDescription('File theo mẫu sheet "1.1 Mẫu Upload dữ liệu cân kiện": cột B Mã đơn hàng, cột F PCS, cột G GW. Ô PCS / GW để trống thì giữ nguyên số cũ.')
            ->modalSubmitActionLabel('Import')
            ->schema([
                FileUpload::make('file')
                    ->label('File Excel')
                    ->acceptedFileTypes([
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'application/vnd.ms-excel',
                    ])
                    ->storeFiles(false)
                    ->required(),
            ])
            ->action(function (array $data): void {
                /** @var TemporaryUploadedFile $file */
                $file = $data['file'];
                $result = app(OrderPackagesImporter::class)->import($file->getRealPath());

                $this->clearBaseRowsCache();
                $this->bumpDataVersion();

                $notFound = $result['not_found'];
                Notification::make()
                    ->title("Đã cập nhật PCS / GW cho {$result['updated']} đơn")
                    ->body(collect([
                        $result['unchanged'] > 0 ? "{$result['unchanged']} đơn không thay đổi." : null,
                        $notFound !== [] ? 'Không tìm thấy mã đơn: '.implode(', ', array_slice($notFound, 0, 20)).(count($notFound) > 20 ? '…' : '') : null,
                    ])->filter()->implode(' '))
                    ->status($notFound === [] ? 'success' : 'warning')
                    ->persistent($notFound !== [])
                    ->send();
            });
    }

    /**
     * Đổi khu vực cho nhiều đơn: các dòng đang tích (orderIds) hoặc mọi đơn khớp bộ lọc hiện tại (allFiltered).
     */
    public function bulkUpdateAreaAction(): Action
    {
        return Action::make('bulkUpdateArea')
            // Cùng quyền với menu Đơn hàng (Shield: Update:Order).
            ->authorize(fn (): bool => auth()->user()?->can('Update:Order') ?? false)
            ->modalHeading('Đổi khu vực hàng loạt')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Lưu khu vực')
            // Chốt danh sách đơn lúc mở cửa sổ, để số đơn được sửa đúng bằng số đã hiện ra.
            ->fillForm(fn (array $arguments): array => [
                'order_ids' => ($arguments['allFiltered'] ?? false)
                    ? $this->getAllRows()->pluck('order_id')->filter()->unique()->values()->all()
                    : array_values(array_unique(array_map('intval', $arguments['orderIds'] ?? []))),
            ])
            ->schema([
                Hidden::make('order_ids'),
                TextEntry::make('selected_areas')
                    ->label('Khu vực hiện tại')
                    ->state(fn (Get $get): string => $this->describeAreasOfOrders($get('order_ids') ?? [])),
                Select::make('area_id')
                    ->label('Khu vực mới')
                    ->options(fn (): array => array_column($this->getAreaOptions(), 'label', 'id'))
                    ->helperText('Đơn HHHK chuyển vào hoặc ra khỏi khu vực ASG sẽ được tính lại các cột thời gian đóng hàng, di chuyển và vào kho.')
                    ->native(false)
                    ->required(),
            ])
            ->action(function (array $data): void {
                $area = Area::query()->where('is_active', true)->findOrFail($data['area_id']);
                $orderIds = array_map('intval', $data['order_ids'] ?? []);
                $updated = 0;

                // Lưu từng đơn (không update một câu SQL) để nhật ký thay đổi ghi lại ai đổi, từ khu vực nào.
                DB::transaction(function () use ($orderIds, $area, &$updated): void {
                    foreach (array_chunk($orderIds, 500) as $chunk) {
                        $orders = Order::query()
                            ->whereKey($chunk)
                            ->where(fn (Builder $query): Builder => $query->whereNull('area_id')->orWhere('area_id', '!=', $area->id))
                            ->get();

                        foreach ($orders as $order) {
                            $order->update(['area_id' => $area->id]);
                            $updated++;
                        }
                    }
                });

                $this->clearBaseRowsCache();
                $this->bumpDataVersion();
                $this->dispatch('trip-statistics-selection-saved');

                $unchanged = count($orderIds) - $updated;
                Notification::make()
                    ->title("Đã đổi khu vực cho {$updated} đơn sang ".self::areaLabel($area))
                    ->body($unchanged > 0 ? "{$unchanged} đơn đã ở khu vực này nên giữ nguyên." : null)
                    ->success()
                    ->send();
            });
    }

    /**
     * Tóm tắt "1.009 đơn: ASG 992, NBA 17" cho cửa sổ đổi khu vực.
     *
     * @param  list<int>  $orderIds
     */
    private function describeAreasOfOrders(array $orderIds): string
    {
        $counts = collect($orderIds)
            ->chunk(500)
            ->flatMap(fn (Collection $chunk): Collection => Order::query()->with('area')->whereKey($chunk->all())->get(['id', 'area_id']))
            ->countBy(fn (Order $order): string => $order->area === null ? 'Chưa có' : self::areaLabel($order->area))
            ->sortDesc();

        return number_format($counts->sum(), 0, ',', '.').' đơn: '
            .$counts->map(fn (int $count, string $label): string => "{$label} {$count}")->implode(', ');
    }

    private static function areaLabel(Area $area): string
    {
        return $area->code === 'PROVINCE' ? 'Điểm khác' : (string) ($area->code ?: $area->name);
    }

    /**
     * Đẩy bổ sung chuyến đã chạy xong từ Excel (cùng tên cột với file xuất Bảng kê).
     */
    public function importTripsAction(): Action
    {
        return Action::make('importTrips')
            ->label('Import chuyến thiếu')
            ->icon('heroicon-m-arrow-up-tray')
            ->color('info')
            ->authorize(fn (): bool => $this->canEditCharges()
                && (auth()->user()?->can('create', Order::class) ?? false)
                && (auth()->user()?->can('create', Trip::class) ?? false))
            ->modalHeading('Import chuyến thiếu')
            ->modalWidth(Width::Full)
            ->steps([
                Step::make('Chọn file')
                    ->description('Chưa lưu gì ở bước này')
                    ->schema([
                        FileUpload::make('file')
                            ->label('File Excel')
                            ->helperText('Mỗi dòng sẽ tạo 1 đơn hàng và 1 chuyến đã hoàn thành. Để trống cột Mã đơn hàng, hệ thống tự sinh mã.')
                            ->acceptedFileTypes([
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                'application/vnd.ms-excel',
                            ])
                            ->storeFiles(false)
                            ->required(),
                    ])
                    ->afterValidation(function (Get $get): void {
                        $rows = collect($this->previewImportTrips($get('file'))['rows'] ?? []);
                        $this->importableTripCount = $rows->contains('status', 'error') ? 0 : $rows->where('status', 'new')->count();
                    }),
                Step::make('Xem lại dữ liệu')
                    ->description('Kiểm tra rồi mới lưu')
                    ->schema([
                        Placeholder::make('preview')
                            ->hiddenLabel()
                            ->content(fn (Get $get): View => view('filament.pages.partials.import-trips-preview', [
                                'preview' => $this->previewImportTrips($get('file')),
                            ])),
                    ]),
            ])
            ->modalSubmitAction(fn (Action $action): Action => $action
                ->label(fn (): string => $this->importableTripCount > 0 ? "Lưu {$this->importableTripCount} chuyến" : 'Không có chuyến để lưu')
                ->disabled(fn (): bool => $this->importableTripCount === 0))
            ->action(function (array $data): void {
                /** @var TemporaryUploadedFile $file */
                $file = $data['file'];
                $result = app(CompletedTripImporter::class)->import($file->getRealPath(), (int) auth()->id());

                if ($result['created'] !== []) {
                    $this->clearBaseRowsCache();
                    $this->bumpDataVersion();
                }

                $hasErrors = $result['errors'] !== [];
                $createdCount = count($result['created']);
                $lines = $hasErrors
                    ? $result['errors']
                    : [
                        ...($createdCount > 0 ? ['Mã đơn: '.$result['created'][0].($createdCount > 1 ? ' … '.end($result['created']) : '')] : []),
                        ...$result['skipped'],
                        ...$result['warnings'],
                    ];
                $hiddenCount = max(0, count($lines) - 20);

                Notification::make()
                    ->title($hasErrors
                        ? 'Chưa import: '.count($result['errors']).' dòng lỗi'
                        : "Đã tạo {$createdCount} chuyến".($result['skipped'] !== [] ? ', bỏ qua '.count($result['skipped']).' dòng' : ''))
                    // Nội dung có chữ lấy từ file nên phải escape: thông báo hiển thị HTML.
                    ->body(collect($lines)->take(20)->map(fn (string $line): string => e($line))->when($hiddenCount > 0, fn (Collection $shown): Collection => $shown->push("… và {$hiddenCount} dòng nữa"))->implode('<br>'))
                    ->status(match (true) {
                        $hasErrors => 'danger',
                        $result['skipped'] !== [] || $result['warnings'] !== [] => 'warning',
                        default => 'success',
                    })
                    ->persistent()
                    ->send();
            });
    }

    /**
     * @return array{error: ?string, rows: list<array<string, mixed>>}|null null khi chưa chọn file
     */
    private function previewImportTrips(mixed $file): ?array
    {
        $file = Arr::first(Arr::wrap($file));
        if (! $file instanceof TemporaryUploadedFile) {
            return null;
        }

        // Một request gọi vài lần (kiểm tra bước 1, vẽ bước 2): chỉ đọc file một lần.
        return $this->importTripsPreview[$file->getFilename()] ??= app(CompletedTripImporter::class)->preview($file->getRealPath());
    }

    public function editChargeAction(): Action
    {
        return Action::make('editCharge')
            ->label('Sửa cước')
            ->icon('heroicon-m-pencil-square')
            ->modalHeading(function (array $arguments): string {
                $order = Order::find($arguments['orderId'] ?? null);
                $prefix = $order?->isExternal() ? 'Cước đơn ' : 'Mốc thời gian đơn ';

                return $prefix.($order?->order_code ?? '');
            })
            ->modalDescription(function (array $arguments): ?string {
                $order = Order::find($arguments['orderId'] ?? null);
                if (! $order?->isExternal()) {
                    return 'Chỉnh sửa các mốc thời gian thực tế của chuyến đi. Hệ thống sẽ tự động cập nhật thời lượng và các chỉ số liên quan.';
                }

                return $this->findCharge($arguments)?->isLocked()
                    ? 'Dòng cước đang ở trạng thái KHOÁ (đã xuất bảng kê). Nhấn "Mở khoá để sửa" bên dưới để tiếp tục chỉnh sửa.'
                    : 'Khi đổi loại hình hoặc trọng tải tính cước, đơn giá và giờ chờ sẽ tự động cập nhật ngay theo bảng giá.';
            })
            ->modalWidth(function (array $arguments): Width|string {
                $order = Order::find($arguments['orderId'] ?? null);

                return $order?->isExternal() ? 'max-w-[96vw]' : Width::ThreeExtraLarge;
            })
            ->extraModalWindowAttributes(function (array $arguments): array {
                $order = Order::find($arguments['orderId'] ?? null);

                return $order?->isExternal()
                    ? ['style' => 'width: 96vw; max-width: 1750px;']
                    : ['style' => 'width: 92vw; max-width: 1100px;'];
            })
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalSubmitActionLabel(function (array $arguments): string {
                $order = Order::find($arguments['orderId'] ?? null);

                return $order?->isExternal() ? 'Lưu cước' : 'Lưu thay đổi';
            })
            ->modalSubmitAction(fn (Action $action, array $arguments): Action => $action
                ->label(fn (): string => Order::find($arguments['orderId'] ?? null)?->isExternal() ? 'Lưu cước' : 'Lưu thay đổi')
                ->icon('heroicon-m-check')
                ->color('primary')
                ->extraAttributes(['wire:key' => 'btn-save-charge-'.($this->findCharge($arguments)?->isLocked() ? 'locked' : 'unlocked')])
                ->visible(fn (): bool => $this->canEditCharges() && ! (bool) $this->findCharge($arguments)?->isLocked())
            )
            ->extraModalFooterActions(fn (Action $action, array $arguments): array => [
                Action::make('recalculateInsideModal')
                    ->label('Tính lại giá')
                    ->icon('heroicon-m-arrow-path')
                    ->color('info')
                    ->visible(fn (): bool => $this->canEditCharges() && (bool) Order::find($arguments['orderId'] ?? null)?->isExternal() && ! (bool) $this->findCharge($arguments)?->isLocked())
                    ->action(function () use ($action, $arguments): void {
                        $orderId = (int) ($arguments['orderId'] ?? 0);
                        $formData = $action->getRawData();
                        if (empty($formData)) {
                            $editAction = collect($this->mountedActions)->firstWhere('name', 'editCharge');
                            $formData = $editAction['data'] ?? [];
                        }

                        $this->recalculateCharge($orderId, $formData);
                        $this->unmountAction(cancelParentActions: true);
                        $this->mountAction('editCharge', ['orderId' => $orderId]);
                    }),
                Action::make('unlockAndEdit')
                    ->label('Mở khoá để sửa')
                    ->icon('heroicon-m-lock-open')
                    ->color('warning')
                    ->visible(fn (): bool => $this->canEditCharges() && (bool) Order::find($arguments['orderId'] ?? null)?->isExternal() && (bool) $this->findCharge($arguments)?->isLocked())
                    ->requiresConfirmation()
                    ->modalHeading('Mở khoá dòng cước')
                    ->modalDescription('Mở khoá dòng cước đã xuất bảng kê để tiếp tục chỉnh sửa?')
                    ->modalSubmitActionLabel('Xác nhận mở khoá')
                    ->action(function () use ($arguments): void {
                        $orderId = (int) ($arguments['orderId'] ?? 0);
                        $this->unlockCharge($orderId);
                        $this->unmountAction(cancelParentActions: true);
                        $this->mountAction('editCharge', ['orderId' => $orderId]);
                    }),
                Action::make('lockChargeModal')
                    ->label('Khoá cước')
                    ->icon('heroicon-m-lock-closed')
                    ->color('gray')
                    ->visible(fn (): bool => $this->canEditCharges() && (bool) Order::find($arguments['orderId'] ?? null)?->isExternal() && ! (bool) $this->findCharge($arguments)?->isLocked())
                    ->requiresConfirmation()
                    ->modalHeading('Khoá dòng cước')
                    ->modalDescription('Đánh dấu dòng cước này là đã xuất bảng kê (khoá chỉnh sửa)?')
                    ->modalSubmitActionLabel('Xác nhận khoá')
                    ->action(function () use ($arguments): void {
                        $orderId = (int) ($arguments['orderId'] ?? 0);
                        $this->lockCharge($orderId);
                        $this->unmountAction(cancelParentActions: true);
                        $this->mountAction('editCharge', ['orderId' => $orderId]);
                    }),
            ])
            ->fillForm(function (array $arguments): array {
                $orderId = (int) ($arguments['orderId'] ?? 0);
                $order = Order::with(['trip', 'deliveryPoints.location', 'tripCheckpoints'])->find($orderId);
                $charge = $order?->isExternal() ? $this->resolveCharge($orderId) : null;
                $row = $order === null
                    ? []
                    : (app(TripExcelExportService::class)->getTripSummaryRowsFromOrders(Order::query()->whereKey($orderId))->firstWhere('order_id', $orderId) ?? []);

                $formatTime = fn (mixed $value): ?string => $value instanceof Carbon ? $value->format('Y-m-d H:i:s') : ($value ? Carbon::parse($value)->format('Y-m-d H:i:s') : null);

                $deliveryPoints = $order?->orderedDeliveryPoints() ?? collect();
                $deliveryPointsData = [];
                if ($deliveryPoints->count() > 1) {
                    $checkpoints = $order->tripCheckpoints->isNotEmpty()
                        ? $order->tripCheckpoints
                        : ($order->trip?->checkpoints ?? collect());

                    foreach ($deliveryPoints as $dp) {
                        $dpCheckpoints = $checkpoints->where('delivery_point_id', $dp->id);
                        $cpC = $dpCheckpoints->firstWhere('checkpoint_type', CheckpointType::ArrivedDelivery);
                        $cpD = $dpCheckpoints->where('checkpoint_type', CheckpointType::Completed)->last();
                        $tC = $cpC?->effectiveOccurredAt() ?? $dp->arrived_at;
                        $tD = $cpD?->effectiveOccurredAt() ?? $dp->delivered_at;

                        $deliveryPointsData[$dp->id] = [
                            'arrived_at' => $formatTime($tC),
                            'delivered_at' => $formatTime($tD),
                        ];
                    }
                }

                $data = [
                    'summary_requested_at' => $formatTime($order?->planned_loading_at),
                    'summary_loading_at' => $formatTime($row['time_a'] ?? null),
                    'summary_departed_at' => $formatTime($row['time_b'] ?? null),
                    'summary_arrived_at' => $formatTime($row['time_c'] ?? null),
                    'summary_unloaded_at' => $formatTime($row['time_d'] ?? null),
                    'delivery_points' => $deliveryPointsData,
                ];

                if (! (bool) $order?->isExternal()) {
                    $data['total_packages'] = $order?->total_packages;
                    $data['total_weight'] = $order?->total_weight !== null ? (float) $order->total_weight : null;
                }

                if ($charge !== null) {
                    $data = [
                        ...$data,
                        ...$charge->only(self::EDITABLE_CHARGE_FIELDS),
                        'cargo_type' => $charge->cargo_type?->value ?? $order?->cargo_type?->value,
                        // Số thuần (bỏ ".00" của cột decimal) để mask tiền hiển thị "1,300,000".
                        'base_price' => $charge->base_price === null ? null : (float) $charge->base_price,
                        'waiting_fee' => (float) $charge->waiting_fee,
                        'fees' => $this->feeRowsForForm($charge),
                    ];
                }

                return $data;
            })
            ->schema(fn (array $arguments): array => $this->chargeFormSchema($this->findCharge($arguments), (int) ($arguments['orderId'] ?? 0)))
            ->action(function (array $data, array $arguments, Action $action): void {
                if (! $this->canEditCharges()) {
                    Notification::make()->title('Bạn không có quyền chỉnh sửa cước')->danger()->send();

                    return;
                }

                $orderId = (int) ($arguments['orderId'] ?? 0);
                $order = Order::with('deliveryPoints.location')->find($orderId);

                if ($order === null) {
                    return;
                }

                $timestampErrors = app(TripCheckpointSequenceValidator::class)->validateSummaryTimestamps($order, $data);
                if ($timestampErrors !== []) {
                    Notification::make()
                        ->title('Mốc thời gian chưa hợp lệ')
                        ->body(implode("\n", array_map(fn (string $err): string => "• {$err}", $timestampErrors)))
                        ->danger()
                        ->persistent()
                        ->send();

                    $action->halt();
                }

                if (! $order->isExternal()) {
                    if (array_key_exists('total_packages', $data)) {
                        $order->total_packages = filled($data['total_packages']) ? max(0, (int) $data['total_packages']) : null;
                    }
                    if (array_key_exists('total_weight', $data)) {
                        $order->total_weight = filled($data['total_weight']) ? max(0, round((float) $data['total_weight'], 2)) : null;
                    }
                    $order->save();

                    if ($order->deliveryPoints->count() === 1) {
                        $dp = $order->deliveryPoints->first();
                        if (array_key_exists('total_packages', $data)) {
                            $dp->total_packages = $order->total_packages;
                        }
                        if (array_key_exists('total_weight', $data)) {
                            $dp->total_weight = $order->total_weight;
                        }
                        $dp->save();
                    }

                    $this->saveTimestamps($orderId, $data);

                    $this->clearBaseRowsCache();
                    $this->bumpDataVersion();

                    Notification::make()->title('Đã lưu thay đổi')->success()->send();

                    return;
                }

                $charge = $this->resolveCharge($orderId);

                if ($charge === null) {
                    return;
                }

                if ($charge->isLocked()) {
                    Notification::make()->title('Dòng cước đã khoá, không thể sửa')->warning()->send();

                    return;
                }

                $charge->fill(Arr::only($data, self::EDITABLE_CHARGE_FIELDS));
                $charge->chargeable_tonnage = OrderChargeCalculator::sanitizeChargeableTonnage($charge->chargeable_tonnage);
                $charge->delivery_notes = collect($data['delivery_notes'] ?? [])
                    ->map(function (array $note): array {
                        $raw = $note['chargeable_weight'] ?? null;
                        $clean = $raw !== null ? str_replace(',', '.', trim((string) $raw)) : null;
                        $act = $note['actual_weight'] ?? null;
                        $actClean = $act !== null ? str_replace(',', '.', trim((string) $act)) : null;

                        return [
                            'number' => filled($note['number'] ?? null) ? trim($note['number']) : null,
                            'actual_weight' => is_numeric($actClean) ? (float) $actClean : null,
                            'chargeable_weight' => is_numeric($clean) ? (float) $clean : null,
                        ];
                    })
                    ->values()
                    ->all();
                foreach (['return_trip_percent', 'cancel_trip_percent', 'fuel_adjustment_percent', 'vat_percent', 'waiting_minutes', 'waiting_fee'] as $field) {
                    $charge->{$field} ??= 0;
                }
                $charge->rate_type ??= '';
                $charge->surcharge_type ??= '';

                $matchedRate = $charge->freight_rate_id ? FreightRate::find($charge->freight_rate_id) : null;
                $matchedRate ??= app(OrderChargeCalculator::class)->findFreightRate($order, $charge, $order->planned_loading_at ?? now());
                if ($matchedRate?->pricing_method === FreightPricingMethod::ByWeightRange) {
                    app(OrderChargeCalculator::class)->applyFreightRate($order, $charge, $order->planned_loading_at ?? now());
                }

                $charge->save();

                $this->saveChargeFees($charge, $data['fees'] ?? []);

                $charge->fill(['manually_updated_at' => now()]);
                $charge->recalculateTotals()->save();

                $this->saveTimestamps($orderId, $data);

                $this->clearBaseRowsCache();
                $this->bumpDataVersion();

                Notification::make()->title('Đã lưu cước')->success()->send();
            });
    }

    public function recalculateCharge(int $orderId, ?array $formData = null): void
    {
        if (! $this->canEditCharges()) {
            Notification::make()->title('Bạn không có quyền tính lại cước')->danger()->send();

            return;
        }

        $order = Order::with('customer')->find($orderId);

        if ($order === null || $order->type !== OrderType::External) {
            return;
        }

        $charge = $this->resolveCharge($orderId);

        if ($charge === null) {
            return;
        }

        if ($charge->isLocked()) {
            Notification::make()->title('Dòng cước đã khoá, không tính lại')->warning()->send();

            return;
        }

        if ($formData !== null && ! empty($formData)) {
            $updates = [];

            if (array_key_exists('cargo_type', $formData)) {
                $updates['cargo_type'] = filled($formData['cargo_type']) ? CargoType::tryFrom((string) $formData['cargo_type']) : $charge->cargo_type;
            }
            if (array_key_exists('chargeable_tonnage', $formData)) {
                $updates['chargeable_tonnage'] = OrderChargeCalculator::sanitizeChargeableTonnage($formData['chargeable_tonnage']);
            }
            if (array_key_exists('rate_type', $formData)) {
                $updates['rate_type'] = (string) ($formData['rate_type'] ?? '');
            }
            if (array_key_exists('surcharge_type', $formData)) {
                $updates['surcharge_type'] = (string) ($formData['surcharge_type'] ?? '');
            }
            if (array_key_exists('is_return_trip', $formData)) {
                $updates['is_return_trip'] = (bool) ($formData['is_return_trip'] ?? false);
            }
            if (array_key_exists('return_trip_percent', $formData)) {
                $updates['return_trip_percent'] = (float) ($formData['return_trip_percent'] ?? 0);
            }
            if (array_key_exists('is_cancelled_trip', $formData)) {
                $updates['is_cancelled_trip'] = (bool) ($formData['is_cancelled_trip'] ?? false);
            }
            if (array_key_exists('cancel_trip_percent', $formData)) {
                $updates['cancel_trip_percent'] = (float) ($formData['cancel_trip_percent'] ?? 0);
            }
            if (array_key_exists('fuel_adjustment_percent', $formData)) {
                $updates['fuel_adjustment_percent'] = (float) ($formData['fuel_adjustment_percent'] ?? 0);
            }
            if (array_key_exists('vat_percent', $formData)) {
                $updates['vat_percent'] = (float) ($formData['vat_percent'] ?? 0);
            }
            if (array_key_exists('note', $formData)) {
                $updates['note'] = $formData['note'];
            }
            if (array_key_exists('delivery_notes', $formData) && is_array($formData['delivery_notes'])) {
                $updates['delivery_notes'] = collect($formData['delivery_notes'])
                    ->map(function (array $note): array {
                        $raw = $note['chargeable_weight'] ?? null;
                        $clean = $raw !== null ? str_replace(',', '.', trim((string) $raw)) : null;
                        $act = $note['actual_weight'] ?? null;
                        $actClean = $act !== null ? str_replace(',', '.', trim((string) $act)) : null;

                        return [
                            'number' => filled($note['number'] ?? null) ? trim($note['number']) : null,
                            'actual_weight' => is_numeric($actClean) ? (float) $actClean : null,
                            'chargeable_weight' => is_numeric($clean) ? (float) $clean : null,
                        ];
                    })
                    ->values()
                    ->all();
            }

            if ($updates !== []) {
                $charge->fill($updates);
            }

            if (array_key_exists('fees', $formData) && is_array($formData['fees'])) {
                $this->saveChargeFees($charge, $formData['fees']);
            }

            $this->saveTimestamps($orderId, $formData);
            $charge->save();
        }

        $charge = app(OrderChargeCalculator::class)->calculate($order, $charge);

        $this->clearBaseRowsCache();
        $this->bumpDataVersion();

        Notification::make()
            ->title($charge->base_price === null ? 'Chưa tìm thấy giá phù hợp' : 'Đã tính lại cước')
            ->body($order->order_code)
            ->status($charge->base_price === null ? 'warning' : 'success')
            ->send();
    }

    public function unlockCharge(int $orderId): void
    {
        if (! $this->canEditCharges()) {
            Notification::make()->title('Bạn không có quyền mở khoá dòng cước')->danger()->send();

            return;
        }

        OrderCharge::where('order_id', $orderId)->get()->each->update(['exported_at' => null, 'exported_by' => null]);

        $this->clearBaseRowsCache();
        $this->bumpDataVersion();

        Notification::make()->title('Đã mở khoá dòng cước')->success()->send();
    }

    public function lockCharge(int $orderId): void
    {
        if (! $this->canEditCharges()) {
            Notification::make()->title('Bạn không có quyền khoá dòng cước')->danger()->send();

            return;
        }

        OrderCharge::where('order_id', $orderId)->get()->each->update([
            'exported_at' => now(),
            'exported_by' => Auth::id(),
        ]);

        $this->clearBaseRowsCache();
        $this->bumpDataVersion();

        Notification::make()->title('Đã khoá dòng cước')->success()->send();
    }

    /**
     * @var list<string>
     */
    private const EDITABLE_CHARGE_FIELDS = [
        'freight_rate_id',
        'price_code',
        'cargo_type',
        'rate_type',
        'surcharge_type',
        'chargeable_tonnage',
        'is_return_trip',
        'return_trip_percent',
        'is_cancelled_trip',
        'cancel_trip_percent',
        'delivery_notes',
        'base_price',
        'fuel_adjustment_percent',
        'waiting_minutes',
        'waiting_fee',
        'vat_percent',
        'note',
    ];

    /**
     * Ô nhập tiền: hiển thị phân cách hàng nghìn, lưu số thuần.
     */
    public static function moneyInput(string $name): TextInput
    {
        return TextInput::make($name)
            ->mask(RawJs::make('$money($input)'))
            ->stripCharacters(',')
            ->numeric()
            ->minValue(0)
            ->suffix('đ');
    }

    /**
     * Loại phí riêng của khách có đơn giá (không phải nhập tay), null nếu là phí nhập tay.
     */
    private static function pricedFeeType(mixed $feeTypeId): ?FeeType
    {
        $feeType = blank($feeTypeId) ? null : FeeType::find($feeTypeId);

        return $feeType !== null && $feeType->customer_id !== null && $feeType->method()->isAuto() && $feeType->amount !== null ? $feeType : null;
    }

    /**
     * Điền số tiền + ghi chú của dòng phí theo số lượng đang nhập và đơn giá gốc trên form.
     */
    private static function fillFeeAmount(Get $get, Set $set, FeeType $feeType, ?float $quantity = null): void
    {
        $quantity ??= (float) $get('quantity');
        $basePrice = str_replace(',', '', (string) $get('../../base_price'));
        $fee = $feeType->calculate($quantity, is_numeric($basePrice) ? (float) $basePrice : null);

        $set('amount', $fee === null || $quantity <= 0 ? 0 : $fee['amount']);
        if ($fee !== null && $quantity > 0 && blank($get('note'))) {
            $set('note', $fee['note'] ?: null);
        }
    }

    /**
     * Hệ số nhân đơn giá theo các ô quay đầu / huỷ chuyến đang nhập trên form.
     */
    private function formPriceMultiplier(Get $get, string $prefix = ''): float
    {
        return (new OrderCharge)->fill([
            'is_return_trip' => (bool) $get($prefix.'is_return_trip'),
            'return_trip_percent' => (float) ($get($prefix.'return_trip_percent') ?? 0),
            'is_cancelled_trip' => (bool) $get($prefix.'is_cancelled_trip'),
            'cancel_trip_percent' => (float) ($get($prefix.'cancel_trip_percent') ?? 0),
        ])->priceMultiplier();
    }

    /**
     * Mọi loại phí đang dùng kèm số tiền đã nhập; nạp sẵn các loại phí riêng của khách hàng.
     * Các loại phí dùng chung (không gán khách hàng) không tự nạp trừ khi đã có dữ liệu lưu.
     *
     * @return list<array{fee_type_id: int, quantity: ?float, amount: float, note: ?string}>
     */
    private function feeRowsForForm(OrderCharge $charge): array
    {
        $amounts = $charge->fees->pluck('amount', 'fee_type_id');
        $notes = $charge->fees->pluck('note', 'fee_type_id');
        $quantities = $charge->fees->pluck('quantity', 'fee_type_id');
        $customerId = $charge->customer_id ?? $charge->order?->customer_id;

        $query = FeeType::query();

        if ($customerId && $amounts->isNotEmpty()) {
            $query->where(function (Builder $q) use ($customerId, $amounts): void {
                $q->where(fn (Builder $sq) => $sq->where('is_active', true)->where('customer_id', $customerId))
                    ->orWhereIn('id', $amounts->keys());
            });
        } elseif ($customerId) {
            $query->where('is_active', true)->where('customer_id', $customerId);
        } elseif ($amounts->isNotEmpty()) {
            $query->whereIn('id', $amounts->keys());
        } else {
            return [];
        }

        /** @var EloquentCollection<int, FeeType> $feeTypes */
        $feeTypes = $query
            ->orderBy('sort')
            ->get();

        return $feeTypes
            ->map(fn (FeeType $feeType): array => [
                'fee_type_id' => $feeType->id,
                'quantity' => $quantities->get($feeType->id) === null ? null : (float) $quantities->get($feeType->id),
                'amount' => (float) ($amounts->get($feeType->id) ?? 0),
                'note' => $notes->get($feeType->id),
            ])
            ->all();
    }

    /**
     * Ghi lại phí khác của dòng cước. Form liệt kê sẵn mọi loại phí với số tiền 0 — chỉ lưu những phí có tiền.
     *
     * @param  array<int|string, array{fee_type_id?: mixed, quantity?: mixed, amount?: mixed, note?: ?string}>  $fees
     */
    private function saveChargeFees(OrderCharge $charge, array $fees): void
    {
        // Phí tự động giữ nguyên số tiền thì vẫn là tự động (tính lại được); sửa số tiền thì thành phí nhập tay.
        $autoAmounts = $charge->fees()->where('is_auto', true)->pluck('amount', 'fee_type_id');

        $charge->fees()->delete();
        $charge->fees()->createMany(collect($fees)
            ->filter(fn (array $fee): bool => filled($fee['fee_type_id'] ?? null) && (float) ($fee['amount'] ?? 0) > 0)
            ->map(fn (array $fee): array => [
                'fee_type_id' => $fee['fee_type_id'],
                'amount' => (float) $fee['amount'],
                'quantity' => is_numeric($fee['quantity'] ?? null) ? (float) $fee['quantity'] : null,
                'note' => filled($fee['note'] ?? null) ? trim((string) $fee['note']) : null,
                'is_auto' => $autoAmounts->has($fee['fee_type_id']) && (float) $autoAmounts[$fee['fee_type_id']] === (float) $fee['amount'],
            ])
            ->values()
            ->all());
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function findCharge(array $arguments): ?OrderCharge
    {
        return OrderCharge::firstWhere('order_id', $arguments['orderId'] ?? null);
    }

    private function resolveCharge(int $orderId): ?OrderCharge
    {
        $order = Order::with('customer')->find($orderId);
        if ($order === null || ! $order->isExternal()) {
            return null;
        }

        return $order->charge ?? app(OrderChargeCalculator::class)->calculate($order);
    }

    private function getAvailableTiersText(?Order $order, ?OrderCharge $charge): ?string
    {
        if ($order === null) {
            return null;
        }

        $order->loadMissing(['pickupLocation', 'deliveryPoints.location']);
        $customerId = $charge?->customer_id ?? $order->customer_id;
        $date = $order->planned_loading_at ?? $order->created_at ?? now();
        $origin = $order->pickupLocation?->billing_zone_id;
        $destination = $order->deliveryPoints->sortBy('sequence')->first()?->location?->billing_zone_id;

        if ($customerId === null || $origin === null || $destination === null) {
            return null;
        }

        $primaryCargoType = $charge?->cargo_type ?? $order->cargo_type ?? CargoType::Gcr;
        $cargoTypes = [$primaryCargoType];
        if ($primaryCargoType !== CargoType::Gcr) {
            $cargoTypes[] = CargoType::Gcr;
        }

        $rates = collect();
        foreach ($cargoTypes as $cargoType) {
            $found = FreightRate::query()
                ->where('customer_id', $customerId)
                ->where(function ($q) use ($origin, $destination) {
                    $q->where(fn ($sub) => $sub->where('origin_zone_id', $origin)->where('destination_zone_id', $destination))
                        ->orWhere(fn ($sub) => $sub->where('origin_zone_id', $destination)->where('destination_zone_id', $origin));
                })
                ->where('cargo_type', $cargoType)
                ->effectiveOn($date)
                ->get();

            if ($found->isNotEmpty()) {
                $rates = $found;
                break;
            }
        }

        $allTiers = [];
        foreach ($rates as $r) {
            $allTiers = array_merge($allTiers, array_keys($r->prices ?? []));
        }
        $allTiers = array_unique(array_filter($allTiers, fn ($t) => is_numeric($t)));
        if (empty($allTiers)) {
            return null;
        }

        sort($allTiers, SORT_NUMERIC);

        return implode(', ', array_map(fn ($t) => $t.' tấn', $allTiers));
    }

    /**
     * @return array<int, mixed>
     */
    /**
     * Form sửa cước: bên trái các trường nhập, bên phải xem chuyến + bảng tính giá (cập nhật theo form).
     *
     * @return array<int, mixed>
     */
    /**
     * Tuyến chưa có đơn giá hoặc chưa có bậc tải tương ứng → mở form "Đơn giá vận chuyển", điền sẵn theo tuyến
     * (khách hàng, khu vực đi/đến, loại hàng, loại hình, các bậc tải đã có và thêm bậc tải hiện tại để nhập).
     * Lưu xong thì gán khu vực cho địa điểm chưa có khu vực và tra lại đơn giá trên form.
     */
    /**
     * Sửa nhanh thông tin khách hàng (MST, % dầu, % huỷ chuyến…) ngay trong modal cước.
     */
    private function editCustomerAction(?Customer $customer, bool $isChargeLocked = false): Action
    {
        return Action::make('editCustomer')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->tooltip('Sửa thông tin khách hàng')
            ->hidden($customer === null)
            ->record($customer)
            // Cùng quyền với menu Khách hàng (Shield: Update:Customer), không có quyền thì ẩn nút.
            ->authorize('update')
            ->modalHeading(fn (): string => 'Sửa khách hàng '.($customer?->name ?? ''))
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalSubmitActionLabel('Lưu khách hàng')
            ->fillForm(fn (): array => $customer?->attributesToArray() ?? [])
            ->schema(fn (Schema $schema): array => CustomerForm::configure($schema)->getComponents())
            ->action(function (array $data, Set $set) use ($customer, $isChargeLocked): void {
                $customer?->update($data);
                $this->clearBaseRowsCache();
                $this->bumpDataVersion();

                // Đang mở cước của đơn này thì đổ luôn % mới vào form; các cước khác đã tính giữ nguyên.
                if (! $isChargeLocked) {
                    $set('fuel_adjustment_percent', (float) $customer?->fuel_adjustment_percent);
                    $set('cancel_trip_percent', (float) $customer?->cancel_trip_percent);
                }

                Notification::make()
                    ->title('Đã lưu khách hàng')
                    ->body($isChargeLocked
                        ? 'Cước đơn này đã khoá nên giữ nguyên. % dầu và % huỷ chuyến mới áp cho cước tính mới.'
                        : 'Đã điền % dầu và % huỷ chuyến mới vào cước đơn này — bấm "Lưu cước" để lưu. Cước các đơn khác đã tính giữ nguyên.')
                    ->success()
                    ->send();
            });
    }

    /**
     * Sửa nhanh thông tin đơn hàng ngay trong modal cước.
     */
    private function editOrderAction(?Order $order): Action
    {
        return Action::make('editOrder')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->tooltip('Sửa thông tin đơn hàng')
            ->hidden($order === null)
            ->record($order)
            // Cùng quyền với menu Đơn hàng (Shield: Update:Order), không có quyền thì ẩn nút.
            ->authorize('update')
            ->modalHeading(fn (): string => 'Sửa đơn hàng '.($order?->order_code ?? ''))
            ->modalWidth(Width::SixExtraLarge)
            ->modalSubmitActionLabel('Lưu đơn hàng')
            ->fillForm(function () use ($order): array {
                if ($order === null) {
                    return [];
                }

                $data = $order->attributesToArray();
                $data['vehicle_id'] = $order->trip?->vehicle_id;
                $data['driver_id'] = $order->trip?->driver_id;

                return $data;
            })
            ->schema(fn (Schema $schema): array => OrderForm::configure($schema)->getComponents())
            ->action(function (array $data, Schema $schema, Set $set) use ($order): void {
                if ($order === null) {
                    return;
                }

                $order->loadMissing('charge');
                $wasExternal = $order->isExternal();

                if ($order->charge?->isLocked()) {
                    $incomingType = $data['type'] ?? null;
                    $incomingTypeValue = $incomingType instanceof OrderType ? $incomingType->value : $incomingType;

                    if (filled($incomingTypeValue) && $incomingTypeValue !== $order->type?->value) {
                        Notification::make()
                            ->title('Không thể đổi loại đơn')
                            ->body('Đơn hàng đã khoá cước (đã xuất bảng kê), không được phép thay đổi loại đơn.')
                            ->danger()
                            ->send();

                        return;
                    }

                    unset($data['type']);
                }

                unset($data['vehicle_id'], $data['driver_id']);

                $order->update(Arr::except($data, ['deliveryPoints']));
                $schema->model($order)->saveRelationships();
                app(DeliveryProgressSyncService::class)->syncOrderProgress($order->refresh());
                $order->refresh()->loadMissing('charge');

                $isNowExternal = $order->isExternal();
                $typeChanged = $wasExternal !== $isNowExternal;

                if ($typeChanged) {
                    if ($isNowExternal) {
                        $this->resolveCharge($order->id);
                    } elseif ($order->charge !== null && ! $order->charge->isLocked()) {
                        $order->charge->fees()->delete();
                        $order->charge->delete();
                    }
                }

                $this->clearBaseRowsCache();
                $this->bumpDataVersion();

                Notification::make()
                    ->title('Đã lưu đơn hàng')
                    ->body('Thông tin đơn hàng '.($order->order_code ?? '').' đã được cập nhật.')
                    ->success()
                    ->send();

                if ($typeChanged) {
                    $this->unmountAction(cancelParentActions: true);
                    $this->mountAction('editCharge', ['orderId' => $order->id]);

                    return;
                }

                // Cập nhật lại các trường hiển thị và tính toán trên form cước
                if (array_key_exists('total_packages', $data)) {
                    $set('total_packages', $data['total_packages']);
                }
                if (array_key_exists('total_weight', $data)) {
                    $set('total_weight', $data['total_weight']);
                }
                if (array_key_exists('chargeable_weight', $data) && filled($data['chargeable_weight'])) {
                    $set('chargeable_weight', $data['chargeable_weight']);
                }
                if (array_key_exists('cargo_type', $data)) {
                    $cargoTypeValue = $data['cargo_type'] instanceof CargoType ? $data['cargo_type']->value : $data['cargo_type'];
                    $set('cargo_type', $cargoTypeValue);
                }
            });
    }

    private function addFreightRateAction(?OrderCharge $charge, ?Closure $refreshPrice = null, string $name = 'addFreightRate'): Action
    {
        $order = $charge?->order?->loadMissing(['pickupLocation', 'deliveryPoints.location']);
        $pickup = $order?->pickupLocation;
        $delivery = $order?->deliveryPoints->sortBy('sequence')->first()?->location;
        $pZone = $pickup?->billing_zone_id;
        $dZone = $delivery?->billing_zone_id;
        $customerId = $charge?->customer_id ?? $order?->customer_id;

        $findExistingRate = function () use ($charge, $customerId, $pZone, $dZone): ?FreightRate {
            if ($charge?->freight_rate_id) {
                $rate = FreightRate::find($charge->freight_rate_id);
                if ($rate) {
                    return $rate;
                }
            }
            if ($customerId && $pZone && $dZone) {
                return FreightRate::query()
                    ->where('customer_id', $customerId)
                    ->where(function ($q) use ($pZone, $dZone) {
                        $q->where(fn ($sub) => $sub->where('origin_zone_id', $pZone)->where('destination_zone_id', $dZone))
                            ->orWhere(fn ($sub) => $sub->where('origin_zone_id', $dZone)->where('destination_zone_id', $pZone));
                    })
                    ->latest('id')
                    ->first();
            }

            return null;
        };

        // Bậc tải + đơn giá đang nhập trên form cước (modal cha), luôn giữ trong bảng giá để kế toán bổ sung.
        $orderTier = function (): array {
            $chargeForm = collect($this->mountedActions)->firstWhere('name', 'editCharge')['data'] ?? [];
            $tonnage = $chargeForm['chargeable_tonnage'] ?? null;
            $basePrice = $chargeForm['base_price'] ?? null;

            return filled($tonnage) ? [FreightRate::tonnageKey($tonnage) => filled($basePrice) ? (float) $basePrice : null] : [];
        };

        // Đổi khách / tuyến / loại hàng / loại hình / loại xe trong modal → nạp giá của đúng bảng giá sẽ được lưu (nếu đã có).
        $loadMatchingRate = function (Get $get, Set $set) use ($orderTier): void {
            $rateType = $get('rate_type');
            $rateType = $rateType instanceof FreightRateType ? $rateType->value : (string) $rateType;
            $cargoType = $get('cargo_type');

            $rate = FreightRate::query()
                ->where('customer_id', $get('customer_id'))
                ->where('origin_zone_id', $get('origin_zone_id'))
                ->where('destination_zone_id', $get('destination_zone_id'))
                ->where('cargo_type', $cargoType instanceof CargoType ? $cargoType->value : $cargoType)
                ->where('rate_type', $rateType === 'Chuẩn' ? '' : $rateType)
                ->where('vehicle_type', $get('vehicle_type') instanceof VehicleType ? $get('vehicle_type')->value : $get('vehicle_type'))
                ->where('effective_from', $get('effective_from'))
                ->where('effective_to', $get('effective_to'))
                ->first();

            $set('prices', ($rate?->prices ?? []) + $orderTier());
            $set('range_prices', $rate?->range_prices ?? []);
            if ($rate !== null) {
                $set('pricing_method', $rate->pricing_method instanceof FreightPricingMethod ? $rate->pricing_method->value : $rate->pricing_method);
                $set('notes', $rate->notes);
            }
        };

        return Action::make($name)
            ->icon(fn (Get $get): Heroicon => blank($get('freight_rate_id')) && $findExistingRate() === null ? Heroicon::OutlinedPlusCircle : Heroicon::OutlinedPencilSquare)
            ->tooltip(fn (Get $get): string => blank($get('freight_rate_id')) && $findExistingRate() === null ? 'Thêm đơn giá vào bảng giá' : 'Thêm / bổ sung bậc tải vào bảng giá')
            ->visible(fn (): bool => $this->canEditCharges() && $charge !== null && ! $charge->isLocked() && (auth()->user()?->can('Create:FreightRate') || auth()->user()?->can('Update:FreightRate')))
            ->model(FreightRate::class)
            ->modalHeading(fn (Get $get): string => blank($get('freight_rate_id')) && $findExistingRate() === null ? 'Thêm đơn giá vận chuyển' : 'Cập nhật đơn giá vận chuyển (bổ sung bậc tải)')
            ->modalDescription(collect([$pickup, $delivery])->filter(fn (?Location $location): bool => $location !== null && $location->billing_zone_id === null)
                ->map(fn (Location $location): string => "Địa điểm {$location->code} chưa thuộc khu vực nào — khu vực chọn bên dưới sẽ được gán luôn.")
                ->implode(' ') ?: null)
            ->modalSubmitActionLabel('Lưu đơn giá')
            ->schema(fn (Schema $schema): Schema => FreightRateForm::configure($schema, $loadMatchingRate))
            ->fillForm(function (Get $get) use ($charge, $order, $customerId, $pZone, $dZone, $findExistingRate): array {
                $existingRate = $findExistingRate();
                $tonnage = $get('chargeable_tonnage');
                $basePrice = $get('base_price');
                $prices = $existingRate?->prices ?? [];
                if (filled($tonnage)) {
                    $tierKey = FreightRate::tonnageKey($tonnage);
                    if (! array_key_exists($tierKey, $prices)) {
                        $prices[$tierKey] = filled($basePrice) ? (float) $basePrice : null;
                    }
                }

                return [
                    'customer_id' => $existingRate?->customer_id ?? $customerId,
                    'origin_zone_id' => $existingRate?->origin_zone_id ?? $pZone,
                    'destination_zone_id' => $existingRate?->destination_zone_id ?? $dZone,
                    'cargo_type' => $existingRate?->cargo_type ?? $charge?->cargo_type ?? CargoType::Gcr,
                    'rate_type' => $existingRate?->rate_type ?? $get('rate_type'),
                    'pricing_method' => $existingRate?->pricing_method instanceof FreightPricingMethod
                        ? $existingRate->pricing_method->value
                        : ($existingRate?->pricing_method ?? FreightPricingMethod::ByVehicle->value),
                    'vehicle_type' => $existingRate?->vehicle_type,
                    'prices' => $prices,
                    'range_prices' => $existingRate?->range_prices ?? [],
                    'notes' => $existingRate?->notes ?? ('Thêm từ modal cước đơn '.($order?->order_code ?? '')),
                ];
            })
            ->action(function (array $data, Get $get, Set $set) use ($charge, $pickup, $delivery, $refreshPrice): void {
                if (blank($data['rate_type'] ?? null) || $data['rate_type'] === 'Chuẩn') {
                    $data['rate_type'] = '';
                }
                $key = Arr::only($data, ['customer_id', 'origin_zone_id', 'destination_zone_id', 'cargo_type', 'rate_type', 'vehicle_type', 'effective_from', 'effective_to']);
                $rate = FreightRate::query()->firstOrNew($key);
                $rate->fill(Arr::except($data, ['prices']));
                $rate->prices = array_replace($rate->prices ?? [], $data['prices'] ?? []);
                $rate->save();

                foreach ([[$pickup, $data['origin_zone_id']], [$delivery, $data['destination_zone_id']]] as [$location, $zoneId]) {
                    if ($location !== null && $location->billing_zone_id === null) {
                        $location->update(['billing_zone_id' => $zoneId]);
                        $location->billing_zone_id = $zoneId;
                    }
                }

                // Nạp lại liên kết của order để previewFreightRate tra được khu vực vừa gán
                $charge?->order?->load(['pickupLocation', 'deliveryPoints.location', 'trip.vehicle']);

                $tonnage = $get('chargeable_tonnage');
                $unitPrice = $rate->priceFor($tonnage);
                $finalPrice = $unitPrice !== null ? $unitPrice * $this->formPriceMultiplier($get) : null;

                $set('rate_type', $rate->rate_type);
                if ($refreshPrice !== null) {
                    $refreshPrice($get, $set);
                }

                if ($finalPrice !== null) {
                    $set('base_price', $finalPrice);
                    $set('freight_rate_id', $rate->id);
                    $set('price_code', $rate->priceCode($tonnage));
                }

                Notification::make()->title('Đã lưu đơn giá vào bảng giá')->success()->send();
            });
    }

    private function chargeFormSchema(?OrderCharge $charge, int $orderId): array
    {
        $order = Order::with('customer')->find($orderId);

        if ($order === null || ! $order->isExternal()) {
            return $this->chargeSummarySchema($charge, $orderId, null, null);
        }

        $charge ??= $this->resolveCharge($orderId);

        $money = fn (string $name, string $label): TextInput => self::moneyInput($name)->label($label);

        // Đổi loại hình / trọng tải / phiếu giao hàng / quay đầu → tra lại đơn giá ngay trên form (chưa lưu).
        $refreshPrice = function (Get $get, Set $set, bool $notify = false) use (&$charge, $order): void {
            $charge ??= $order->charge ?? app(OrderChargeCalculator::class)->calculate($order);
            if ($charge === null || $charge->isLocked() || $order === null) {
                return;
            }

            $rawNotes = $get('delivery_notes') ?? [];
            $validNotes = collect(is_array($rawNotes) ? $rawNotes : [])
                ->filter(fn ($n): bool => filled($n['chargeable_weight'] ?? null))
                ->map(function ($n): array {
                    $raw = $n['chargeable_weight'];
                    $clean = str_replace(',', '.', trim((string) $raw));

                    return [
                        'number' => $n['number'] ?? null,
                        'chargeable_weight' => is_numeric($clean) ? (float) $clean : null,
                    ];
                })
                ->filter(fn ($n): bool => $n['chargeable_weight'] !== null)
                ->values();

            $tonnage = $get('chargeable_tonnage');

            if (blank($tonnage) && $validNotes->isEmpty()) {
                $set('base_price', null);
                $set('freight_rate_id', null);
                $set('price_code', null);

                return;
            }

            $draft = app(OrderChargeCalculator::class)->previewFreightRate($order, $charge, [
                'cargo_type' => $get('cargo_type'),
                'rate_type' => $get('rate_type'),
                'chargeable_tonnage' => $tonnage,
                'delivery_notes' => $validNotes->all(),
                'is_return_trip' => $get('is_return_trip'),
                'return_trip_percent' => $get('return_trip_percent'),
                'is_cancelled_trip' => $get('is_cancelled_trip'),
                'cancel_trip_percent' => $get('cancel_trip_percent'),
            ]);

            $matchedRate = $draft->freight_rate_id ? FreightRate::find($draft->freight_rate_id) : null;
            if ($matchedRate?->pricing_method === FreightPricingMethod::ByWeightRange && $validNotes->isNotEmpty()) {
                $totalKg = $validNotes->sum('chargeable_weight');
                $set('chargeable_tonnage', round($totalKg / 1000, 3));
            }

            $set('base_price', $draft->base_price);
            $set('freight_rate_id', $draft->freight_rate_id);
            $set('price_code', $draft->price_code);

            if ($notify) {
                if ($draft->base_price !== null) {
                    Notification::make()
                        ->title('Đã tự động cập nhật đơn giá theo bảng giá')
                        ->body(($draft->price_code ? "Mã giá: {$draft->price_code} — " : '').number_format((float) $draft->base_price, 0, ',', '.').' đ')
                        ->success()
                        ->send();
                } else {
                    $availableTiers = $this->getAvailableTiersText($order, $charge);
                    Notification::make()
                        ->title("Chưa có đơn giá cho trọng tải {$tonnage} tấn")
                        ->body($availableTiers ? "Bảng giá hiện có các bậc: {$availableTiers}. Nhấn icon '+' để bổ sung vào bảng giá." : 'Chưa có bảng giá cho tuyến này.')
                        ->warning()
                        ->send();
                }
            }
        };

        // Đổi mốc thời gian / loại phụ phí / trọng tải → tính lại giờ chờ ngay trên form (chưa lưu).
        $refreshWaiting = function (Get $get, Set $set) use (&$charge, $order): void {
            $charge ??= $order->charge;
            if ($charge === null || $charge->isLocked() || $order === null) {
                return;
            }

            $tA = $get('summary_loading_at') ? Carbon::parse($get('summary_loading_at')) : null;
            $tB = $get('summary_departed_at') ? Carbon::parse($get('summary_departed_at')) : null;
            $loading = ($tA && $tB) ? (int) abs($tB->diffInMinutes($tA)) : 0;

            $unloading = $this->formBillableUnloading($get, $order, $order->orderedDeliveryPoints());

            $draft = (clone $charge)->fill([
                'surcharge_type' => (string) ($get('surcharge_type') ?? ''),
                'chargeable_tonnage' => is_numeric($get('chargeable_tonnage')) ? $get('chargeable_tonnage') : null,
            ]);

            $preview = app(OrderChargeCalculator::class)->previewWaiting($order, $draft, $loading, $unloading);

            $set('waiting_minutes', $preview['minutes']);
            $set('waiting_fee', $preview['fee']);
        };

        return [
            Grid::make(['default' => 1, 'lg' => 12])->schema([
                Grid::make(1)
                    ->columnSpan(['lg' => 7])
                    ->disabled(fn (): bool => ! $this->canEditCharges() || (bool) $charge?->isLocked())
                    ->schema([
                        Section::make('Cách tính cước')
                            ->description('Đổi các ô này thì đơn giá được tra lại theo bảng giá.')
                            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                            ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                            ->compact()
                            ->schema([
                                Select::make('cargo_type')
                                    ->label('Loại hàng tính cước')
                                    ->options([
                                        CargoType::Gcr->value => 'Hàng thường (GCR)',
                                        CargoType::Dangerous->value => 'Hàng nguy hiểm (DGR)',
                                    ])
                                    ->default(fn () => $charge?->cargo_type?->value ?? $order?->cargo_type?->value ?? CargoType::Gcr->value)
                                    ->live()
                                    ->afterStateUpdated(fn (Get $get, Set $set) => $refreshPrice($get, $set, notify: true)),
                                FreightRateType::select('rate_type')->label('Loại hình tính cước')
                                    ->live()->afterStateUpdated(fn (Get $get, Set $set) => $refreshPrice($get, $set, notify: true)),
                                SurchargeType::select('surcharge_type')->label('Loại hình tính phụ phí')
                                    ->live()->afterStateUpdated($refreshWaiting),
                                TextInput::make('chargeable_tonnage')->label('Trọng tải tính cước')->numeric()->minValue(0)->maxValue(OrderChargeCalculator::MAX_CHARGEABLE_TONNAGE)->suffix('tấn')
                                    ->live(debounce: 500)->afterStateUpdated(function (Get $get, Set $set) use ($refreshPrice, $refreshWaiting): void {
                                        $refreshPrice($get, $set, notify: true);
                                        $refreshWaiting($get, $set);
                                    })
                                    ->helperText(function (Get $get) use ($order, &$charge): ?string {
                                        $tempCharge = $charge ? (clone $charge) : null;
                                        if ($tempCharge && $get('cargo_type')) {
                                            $tempCharge->cargo_type = CargoType::tryFrom((string) $get('cargo_type'));
                                        }
                                        $tiers = $this->getAvailableTiersText($order, $tempCharge);

                                        return $tiers ? "Bậc giá có sẵn: {$tiers}" : null;
                                    }),
                                // Mỗi cặp "bật/tắt + %" nằm chung 1 ô để hàng thứ 2 thẳng cột với hàng loại hình.
                                Grid::make(['default' => 2])
                                    ->schema([
                                        Toggle::make('is_return_trip')->label('Quay đầu')->inline(false)
                                            ->hintIcon(Heroicon::OutlinedInformationCircle, 'Đơn hàng là chiều về, tính theo % đơn giá bên cạnh (mặc định 50%)')
                                            ->live()->afterStateUpdated(fn (Get $get, Set $set) => $refreshPrice($get, $set, notify: true)),
                                        TextInput::make('return_trip_percent')->label('% đơn giá')->numeric()->minValue(0)->suffix('%')
                                            ->default(50)
                                            ->disabled(fn (Get $get): bool => ! (bool) $get('is_return_trip'))
                                            ->dehydrated()
                                            ->live(debounce: 500)->afterStateUpdated(fn (Get $get, Set $set) => $refreshPrice($get, $set, notify: true)),
                                    ]),
                                Grid::make(['default' => 2])
                                    ->schema([
                                        Toggle::make('is_cancelled_trip')->label('Huỷ chuyến')->inline(false)
                                            ->hintIcon(Heroicon::OutlinedInformationCircle, 'Tính theo % huỷ chuyến của khách, sửa được ở ô bên cạnh')
                                            ->live()->afterStateUpdated(function (Get $get, Set $set, ?bool $state) use ($refreshPrice, $order): void {
                                                if ($state && (float) $get('cancel_trip_percent') <= 0) {
                                                    $set('cancel_trip_percent', (float) ($order->customer?->cancel_trip_percent ?? 0));
                                                }
                                                $refreshPrice($get, $set, notify: true);
                                            }),
                                        TextInput::make('cancel_trip_percent')->label('% đơn giá')->numeric()->minValue(0)->maxValue(100)->suffix('%')
                                            ->default(fn (): float => (float) ($order->customer?->cancel_trip_percent ?? 0))
                                            ->disabled(fn (Get $get): bool => ! (bool) $get('is_cancelled_trip'))
                                            ->dehydrated()
                                            ->live(debounce: 500)->afterStateUpdated(fn (Get $get, Set $set) => $refreshPrice($get, $set, notify: true)),
                                    ]),
                                Hidden::make('freight_rate_id'),
                                Hidden::make('price_code'),
                            ]),
                        Section::make('Phiếu giao hàng & trọng lượng')
                            ->description('Trọng lượng vượt mức khách trả thì tách thành nhiều phiếu — mỗi phiếu là 1 dòng trong bảng kê.')
                            ->icon(Heroicon::OutlinedDocumentDuplicate)
                            ->compact()
                            ->schema([
                                Repeater::make('delivery_notes')
                                    ->hiddenLabel()
                                    ->table([
                                        TableColumn::make('Số phiếu giao hàng'),
                                        TableColumn::make('Trọng lượng thực tế (kg)'),
                                        TableColumn::make('Trọng lượng tính tiền (kg)'),
                                        TableColumn::make('Đơn giá tạm tính'),
                                    ])
                                    ->compact()
                                    ->defaultItems(1)
                                    ->addActionLabel('Tách phiếu')
                                    ->live()
                                    ->afterStateUpdated(function (Get $get, Set $set) use ($refreshPrice, $refreshWaiting): void {
                                        $refreshPrice($get, $set, notify: true);
                                        $refreshWaiting($get, $set);
                                    })
                                    ->schema([
                                        TextInput::make('number')
                                            ->placeholder('VD: DN01'),
                                        TextInput::make('actual_weight')
                                            ->placeholder('VD: 4232 hoặc 4123.232')
                                            ->inputMode('decimal')
                                            ->extraInputAttributes([
                                                'x-on:input' => "event.target.value = event.target.value.replace(/[^0-9.,]/g, '')",
                                            ])
                                            ->rules(['nullable', 'regex:/^[0-9]+([.,][0-9]+)?$/'])
                                            ->validationMessages([
                                                'regex' => 'Trọng lượng chỉ được nhập số hoặc số thập phân (VD: 4232 hoặc 4123.232).',
                                            ]),
                                        TextInput::make('chargeable_weight')
                                            ->placeholder('VD: 4232 hoặc 4123.232')
                                            ->inputMode('decimal')
                                            ->extraInputAttributes([
                                                'x-on:input' => "event.target.value = event.target.value.replace(/[^0-9.,]/g, '')",
                                            ])
                                            ->rules(['nullable', 'regex:/^[0-9]+([.,][0-9]+)?$/'])
                                            ->validationMessages([
                                                'regex' => 'Trọng lượng chỉ được nhập số hoặc số thập phân (VD: 4232 hoặc 4123.232).',
                                            ])
                                            ->live(debounce: 500)
                                            ->afterStateUpdated(function (Get $get, Set $set) use ($refreshPrice, $refreshWaiting): void {
                                                $refreshPrice($get, $set, notify: true);
                                                $refreshWaiting($get, $set);
                                            }),
                                        Placeholder::make('estimated_price')
                                            ->hiddenLabel()
                                            ->content(function (Get $get) use ($order, &$charge): string {
                                                $weightRaw = $get('chargeable_weight');
                                                if (blank($weightRaw)) {
                                                    return '—';
                                                }
                                                $ton = OrderChargeCalculator::parseKgToTons($weightRaw);
                                                if ($ton === null) {
                                                    return '—';
                                                }

                                                $rateId = $get('../../freight_rate_id') ?: $charge?->freight_rate_id;
                                                $rate = $rateId ? FreightRate::find($rateId) : null;
                                                if ($rate === null && $order !== null) {
                                                    $tempCharge = $charge ? (clone $charge) : new OrderCharge;
                                                    $tempCharge->customer_id ??= $order->customer_id;
                                                    $tempCharge->cargo_type = CargoType::tryFrom((string) $get('../../cargo_type')) ?? $tempCharge->cargo_type ?? CargoType::Gcr;
                                                    $tempCharge->rate_type = (string) ($get('../../rate_type') ?? $tempCharge->rate_type ?? '');
                                                    $rate = app(OrderChargeCalculator::class)->findFreightRate(
                                                        $order,
                                                        $tempCharge,
                                                        $order->planned_loading_at ?? now()
                                                    );
                                                }

                                                if ($rate === null) {
                                                    return '—';
                                                }

                                                if ($rate->pricing_method === FreightPricingMethod::ByWeightRange) {
                                                    $price = $rate->priceFor($ton);
                                                    if ($price === null) {
                                                        return 'Ngoài khoảng tải';
                                                    }
                                                    $finalPrice = round($price * $this->formPriceMultiplier($get, '../../'));

                                                    $tier = $rate->matchedTier($ton);
                                                    $tierLabel = $tier['label'] ?? '';

                                                    return number_format($finalPrice, 0, ',', '.').' đ'.($tierLabel ? " ({$tierLabel})" : '');
                                                }

                                                return 'Theo chuyến xe';
                                            }),
                                    ]),
                            ]),
                        Section::make('Đơn giá & giờ chờ')
                            ->icon(Heroicon::OutlinedBanknotes)
                            ->columns(['default' => 1, 'sm' => 2, 'lg' => 2])
                            ->compact()
                            ->schema([
                                $money('base_price', 'Đơn giá vận chuyển gốc')->live(debounce: 500)
                                    ->suffixAction($this->addFreightRateAction($charge, $refreshPrice, name: 'addFreightRate'))
                                    ->columnSpanFull()
                                    ->hidden(function (Get $get) use ($charge, $order): bool {
                                        $rateId = $get('freight_rate_id') ?: $charge?->freight_rate_id;
                                        if ($rateId) {
                                            $rate = FreightRate::find($rateId);
                                            if ($rate?->pricing_method === FreightPricingMethod::ByWeightRange) {
                                                return true;
                                            }
                                        }

                                        $customerId = $charge?->customer_id ?? $order?->customer_id;
                                        if ($customerId && FreightRate::where('customer_id', $customerId)->where('pricing_method', FreightPricingMethod::ByWeightRange)->exists()) {
                                            return true;
                                        }

                                        return false;
                                    })
                                    ->dehydrated(),
                                TextInput::make('fuel_adjustment_percent')->label('Tỷ lệ tăng/giảm dầu')->numeric()->suffix('%')->live(debounce: 500),
                                TextInput::make('vat_percent')->label('VAT')->numeric()->minValue(0)->suffix('%')->live(debounce: 500),
                                TextInput::make('waiting_minutes')->label('Thời gian chờ tính tiền')->hint('Đã trừ miễn phí từng chặng')->numeric()->minValue(0)->suffix('phút'),
                                $money('waiting_fee', 'Chi phí giờ chờ')->live(debounce: 500),
                            ]),
                        Section::make('Phí khác & ghi chú')
                            ->icon(Heroicon::OutlinedReceiptPercent)
                            ->compact()
                            ->schema([
                                Repeater::make('fees')
                                    ->hiddenLabel()
                                    ->table([
                                        TableColumn::make('Loại phí')->markAsRequired(),
                                        TableColumn::make('Số lượng')->width('10rem'),
                                        TableColumn::make('Số tiền (đ)')->width('12rem')->markAsRequired(),
                                        // TableColumn::make('Ghi chú'),
                                    ])
                                    ->compact()
                                    ->defaultItems(0)
                                    ->addActionLabel('Thêm phí')
                                    ->live()
                                    ->schema([
                                        Select::make('fee_type_id')
                                            ->options(function () use ($charge, $order): array {
                                                /** @var EloquentCollection<int, FeeType> $feeTypes */
                                                $feeTypes = FeeType::query()
                                                    ->with('customer')
                                                    ->where('is_active', true)
                                                    ->availableFor($charge?->customer_id ?? $order?->customer_id)
                                                    ->orderBy('sort')
                                                    ->get();

                                                return $feeTypes
                                                    ->mapWithKeys(fn (FeeType $feeType): array => [$feeType->id => $feeType->optionLabel()])
                                                    ->all();
                                            })
                                            ->distinct()
                                            ->required()
                                            ->live()
                                            ->afterStateUpdated(function (Get $get, Set $set, ?int $state) use ($order): void {
                                                $feeType = self::pricedFeeType($state);
                                                if ($feeType !== null && $order !== null) {
                                                    $suggested = $feeType->suggestedQuantity($order);
                                                    if ($suggested !== null && (float) $get('quantity') <= 0) {
                                                        $set('quantity', $suggested);
                                                        self::fillFeeAmount($get, $set, $feeType, (float) $suggested);
                                                    }
                                                }
                                            }),
                                        TextInput::make('quantity')
                                            ->hiddenLabel()
                                            ->numeric()
                                            ->minValue(0)
                                            ->suffix(fn (Get $get): ?string => self::pricedFeeType($get('fee_type_id'))?->method()->quantityLabel())
                                            ->visible(fn (Get $get): bool => self::pricedFeeType($get('fee_type_id')) !== null)
                                            ->live(debounce: 500)
                                            ->afterStateUpdated(function (Get $get, Set $set): void {
                                                $feeType = self::pricedFeeType($get('fee_type_id'));
                                                if ($feeType !== null) {
                                                    self::fillFeeAmount($get, $set, $feeType);
                                                }
                                            }),
                                        self::moneyInput('amount')->required()->live(debounce: 500),
                                        // TextInput::make('note')->placeholder('VD: 3 điểm rớt, vé cao tốc…')->maxLength(255),
                                    ]),
                                Textarea::make('note')->label('Ghi chú cước')->rows(2),
                            ]),
                    ]),
                Group::make($this->chargeSummarySchema($charge, $orderId, $refreshWaiting, $refreshPrice))->columnSpan(['lg' => 5]),
            ]),
        ];
    }

    /**
     * Cột phải: thông tin chuyến, các mốc thời gian và bảng tính giá theo số đang nhập.
     *
     * @return array<int, mixed>
     */
    /**
     * Tính từng điểm trả theo các mốc đang nhập trên form "Sửa thời gian đơn" (chưa lưu):
     * mốc đến theo định mức, phút di chuyển, phút chờ vào kho, phút hạ hàng — công thức ở TravelTimeFormula::deliveryLegs().
     *
     * @param  Collection<int, OrderDeliveryPoint>  $deliveryPoints
     * @return list<array{moving: ?int, standard_arrived_at: ?Carbon, warehouse_entry: int, unloading: int, billable_unloading: int}>
     */
    private function formDeliveryLegs(Get $get, ?Order $order, Collection $deliveryPoints): array
    {
        $parse = fn (?string $value): ?Carbon => $value ? Carbon::parse($value) : null;

        $points = $deliveryPoints->count() > 1
            ? $deliveryPoints->map(fn (OrderDeliveryPoint $dp): array => [
                'location_id' => $dp->location_id,
                'arrived_at' => $parse($get("delivery_points.{$dp->id}.arrived_at")),
                'delivered_at' => $parse($get("delivery_points.{$dp->id}.delivered_at")),
            ])->values()->all()
            : [[
                'location_id' => $deliveryPoints->first()?->location_id,
                'arrived_at' => $parse($get('summary_arrived_at')),
                'delivered_at' => $parse($get('summary_unloaded_at')),
            ]];

        return TravelTimeFormula::deliveryLegs($order?->pickup_location_id, $parse($get('summary_departed_at')), $points);
    }

    /**
     * Phút hạ hàng tính phí giờ chờ theo form (= chờ vào kho + hạ hàng). Nhiều điểm trả → mảng theo từng điểm;
     * một điểm thiếu mốc Đến nơi / Hạ hàng → null để máy tính phí tự lấy theo dữ liệu đã lưu.
     *
     * @param  Collection<int, OrderDeliveryPoint>  $deliveryPoints
     * @return int|list<int>|null
     */
    private function formBillableUnloading(Get $get, ?Order $order, Collection $deliveryPoints): int|array|null
    {
        $legs = $this->formDeliveryLegs($get, $order, $deliveryPoints);

        if ($deliveryPoints->count() > 1) {
            return array_column($legs, 'billable_unloading');
        }

        return ($get('summary_arrived_at') && $get('summary_unloaded_at')) ? $legs[0]['billable_unloading'] : null;
    }

    /**
     * Ô "Vào kho" trong modal: phút chờ vào kho vượt định mức + mốc đến theo định mức (tính vào giờ chờ của khách).
     *
     * @param  array{moving: ?int, standard_arrived_at: ?Carbon, warehouse_entry: int}  $leg
     */
    private function warehouseEntryPill(array $leg, Closure $duration): string
    {
        if ($leg['standard_arrived_at'] === null || $leg['moving'] === null) {
            return '';
        }

        $entry = e($duration($leg['warehouse_entry']));
        $arrival = e($leg['standard_arrived_at']->format('H:i'));

        return <<<HTML
            <div class="flex items-center gap-1.5" title="Phần vượt định mức tuyến được tính vào giờ chờ hạ hàng của khách">
                <span class="font-medium text-gray-500 dark:text-gray-400">Vào kho:</span>
                <span class="inline-flex items-center font-bold text-rose-700 dark:text-rose-300 bg-rose-50 dark:bg-rose-950/80 px-2 py-0.5 rounded border border-rose-200 dark:border-rose-800 text-xs">{$entry}</span>
                <span class="text-gray-400 dark:text-gray-500">đến TB {$arrival}</span>
            </div>
        HTML;
    }

    private function chargeSummarySchema(?OrderCharge $charge, int $orderId, ?Closure $refreshWaiting = null, ?Closure $refreshPrice = null): array
    {
        $order = Order::with(['customer', 'pickupLocation', 'deliveryPoints.location', 'tripCheckpoints'])->find($orderId);
        $deliveryPoints = $order?->orderedDeliveryPoints() ?? collect();
        $row = $order === null
            ? []
            : (app(TripExcelExportService::class)->getTripSummaryRowsFromOrders(Order::query()->whereKey($orderId))->firstWhere('order_id', $orderId) ?? []);

        // Diễn giải nguồn gốc đơn giá (theo giá trị đang sửa trên form) và phí giờ chờ tính tự động.
        $calculator = app(OrderChargeCalculator::class);
        $priceNote = fn (Get $get): ?string => $charge === null || $order === null ? null : $calculator->explainPrice($order, (clone $charge)->fill([
            'rate_type' => (string) $get('rate_type'),
            'chargeable_tonnage' => is_numeric($get('chargeable_tonnage')) ? $get('chargeable_tonnage') : null,
            'delivery_notes' => $get('delivery_notes') ?? [],
            'is_return_trip' => (bool) $get('is_return_trip'),
            'return_trip_percent' => (float) $get('return_trip_percent'),
            'is_cancelled_trip' => (bool) $get('is_cancelled_trip'),
            'cancel_trip_percent' => (float) $get('cancel_trip_percent'),
        ]), filled($get('freight_rate_id')) ? (int) $get('freight_rate_id') : null);

        $waitingNote = function (Get $get) use ($charge, $order, $calculator, $deliveryPoints): ?string {
            if ($charge === null || $order === null) {
                return null;
            }

            $tA = $get('summary_loading_at') ? Carbon::parse($get('summary_loading_at')) : null;
            $tB = $get('summary_departed_at') ? Carbon::parse($get('summary_departed_at')) : null;
            $loading = ($tA && $tB) ? (int) abs($tB->diffInMinutes($tA)) : null;

            $unloading = $this->formBillableUnloading($get, $order, $deliveryPoints);

            $draft = (clone $charge)->fill([
                'surcharge_type' => (string) ($get('surcharge_type') ?? ''),
                'chargeable_tonnage' => is_numeric($get('chargeable_tonnage')) ? $get('chargeable_tonnage') : null,
            ]);

            return $calculator->explainWaiting($order, $draft, $loading, $unloading);
        };

        $cargoType = $order?->cargo_type ?? CargoType::tryFrom((string) $charge?->cargo_type);
        $orderNote = filled($order?->notes)
            ? trim((string) $order->notes)
            : (filled($row['note'] ?? null) ? trim((string) $row['note']) : null);
        $duration = fn (?int $minutes): string => $minutes === null ? '—' : $this->formatDuration($minutes);
        $money = fn (?float $value): string => $value === null ? '—' : number_format($value, 0, ',', '.').' đ';
        $entry = fn (string $name, string $label, Heroicon $icon, Closure|string $state, string $iconColor = 'gray'): TextEntry => TextEntry::make($name)
            ->label($label)
            ->inlineLabel()
            ->icon($icon)
            ->iconColor($iconColor)
            ->state($state);
        // Ô tiền có mask "1,300,000" nên state trên form còn dấu phẩy.
        $number = fn (mixed $value): ?float => is_numeric($clean = str_replace(',', '', (string) $value)) ? (float) $clean : null;
        $totals = fn (Get $get): array => OrderCharge::computeTotals(
            basePrice: $number($get('base_price')),
            fuelPercent: (float) $get('fuel_adjustment_percent'),
            waitingFee: (float) $number($get('waiting_fee')),
            otherFees: (float) collect($get('fees') ?? [])->sum(fn (array $fee): float => (float) $number($fee['amount'] ?? 0)),
            vatPercent: (float) $get('vat_percent'),
        );
        $percent = fn (mixed $value): string => rtrim(rtrim(number_format((float) $value, 2, ',', '.'), '0'), ',').'%';

        $sections = [
            Section::make('Chuyến')
                ->icon(Heroicon::OutlinedTruck)
                ->iconColor('primary')
                ->compact()
                ->schema([
                    $entry('summary_order_code', 'Mã đơn', Heroicon::OutlinedDocumentText, $order?->order_code ?? $row['code'] ?? '—')
                        ->badge()
                        ->color('info')
                        ->fontFamily(FontFamily::Mono)
                        ->weight(FontWeight::Bold)
                        ->suffixAction($this->editOrderAction($order)),
                    $entry('summary_customer_code', 'Khách hàng', Heroicon::OutlinedBuildingOffice, $order?->customer?->code ?? $row['customer'] ?? '—')
                        ->badge()
                        ->color('gray')
                        ->fontFamily(FontFamily::Mono)
                        ->weight(FontWeight::Bold)
                        ->suffixAction($this->editCustomerAction($order?->customer, (bool) $charge?->isLocked())),
                    $entry('summary_vehicle', 'Biển số', Heroicon::OutlinedIdentification, $row['plate_number'] ?? '—')
                        ->badge()
                        ->color('gray')
                        ->fontFamily(FontFamily::Mono)
                        ->weight(FontWeight::Bold),
                    $entry('summary_driver', 'Lái xe', Heroicon::OutlinedUser, $row['driver_name'] ?? '—')
                        ->weight(FontWeight::Bold),
                    $entry('summary_journey', 'Hành trình', Heroicon::OutlinedMap, $row['journey'] ?? ($order ? app(TripExcelExportService::class)->buildJourneyString($order) : '—'))
                        ->weight(FontWeight::Medium),
                    $entry('summary_cargo_type', 'Loại hàng', Heroicon::OutlinedCube, $cargoType?->getLabel() ?? '—')
                        ->badge()
                        ->color($cargoType?->getColor() ?? 'gray'),
                    $entry(
                        'summary_order_note',
                        'Ghi chú đơn hàng',
                        Heroicon::OutlinedDocumentText,
                        $orderNote ?? '—',
                        $orderNote !== null ? 'danger' : 'gray',
                    )
                        ->color($orderNote !== null ? 'danger' : 'gray')
                        ->weight($orderNote !== null ? FontWeight::Bold : FontWeight::Medium),
                ]),
        ];

        if (! (bool) $order?->isExternal()) {
            $sections[] = Section::make('Sản lượng hàng hoá')
                ->icon(Heroicon::OutlinedCube)
                ->iconColor('warning')
                ->compact()
                ->columns(2)
                ->schema([
                    TextInput::make('total_packages')
                        ->label('Số kiện (PCS)')
                        ->numeric()
                        ->minValue(0)
                        ->placeholder('0')
                        ->prefixIcon(Heroicon::OutlinedSquare3Stack3d),
                    TextInput::make('total_weight')
                        ->label('Trọng lượng GW')
                        ->numeric()
                        ->minValue(0)
                        ->placeholder('0.00')
                        ->prefixIcon(Heroicon::OutlinedScale)
                        ->suffix('kg'),
                ]);
        }

        $deliveryPointFields = [];

        if ($deliveryPoints->count() <= 1) {
            $dp = $deliveryPoints->first();
            $dpName = $dp ? ($dp->location?->name ?: ($dp->address ?: ($dp->location?->code ?? 'Điểm trả'))) : null;
            $extraParts = [];
            if ($dp?->total_packages) {
                $extraParts[] = "{$dp->total_packages} kiện";
            }
            if ($dp?->total_weight) {
                $extraParts[] = number_format((float) $dp->total_weight, 0, ',', '.').' kg';
            }
            $extraStr = $extraParts !== [] ? ' ('.implode(' · ', $extraParts).')' : '';
            $title = $dpName ? "Điểm trả: {$dpName}{$extraStr}" : null;

            $singleFields = [
                DateTimePicker::make('summary_arrived_at')
                    ->label('Đến nơi')
                    ->prefixIcon(Heroicon::OutlinedMapPin)
                    ->prefixIconColor('info')
                    ->displayFormat('H:i d/m/Y')
                    ->seconds(false)
                    ->native()
                    ->live(onBlur: true)
                    ->afterStateUpdated($refreshWaiting),
                DateTimePicker::make('summary_unloaded_at')
                    ->label('Hạ hàng')
                    ->prefixIcon(Heroicon::OutlinedArrowUpTray)
                    ->prefixIconColor('info')
                    ->displayFormat('H:i d/m/Y')
                    ->seconds(false)
                    ->native()
                    ->live(onBlur: true)
                    ->afterStateUpdated($refreshWaiting),
                Placeholder::make('summary_single_durations')
                    ->hiddenLabel()
                    ->columnSpanFull()
                    ->content(function (Get $get) use ($duration, $order, $deliveryPoints): HtmlString {
                        $tC = $get('summary_arrived_at') ? Carbon::parse($get('summary_arrived_at')) : null;
                        $tD = $get('summary_unloaded_at') ? Carbon::parse($get('summary_unloaded_at')) : null;
                        $leg = $this->formDeliveryLegs($get, $order, $deliveryPoints)[0];

                        $travel = $duration($leg['moving']);
                        $unloading = $duration(($tC && $tD) ? (int) abs($tD->diffInMinutes($tC)) : null);
                        $entryPill = $this->warehouseEntryPill($leg, $duration);

                        return new HtmlString(<<<HTML
                            <div class="flex items-center justify-between gap-4 rounded-lg bg-gray-50/80 dark:bg-gray-800/50 px-3.5 py-1.5 text-xs border border-gray-200/80 dark:border-gray-700/60 -mt-1">
                                <div class="flex items-center gap-1.5">
                                    <span class="inline-flex items-center gap-1 font-medium text-gray-500 dark:text-gray-400">
                                        <svg class="w-3.5 h-3.5 text-sky-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7l5 5m0 0l-5 5m5-5H6" />
                                        </svg>
                                        Di chuyển:
                                    </span>
                                    <span class="inline-flex items-center font-bold text-sky-700 dark:text-sky-300 bg-sky-50 dark:bg-sky-950/80 px-2 py-0.5 rounded border border-sky-200/80 dark:border-sky-800 text-xs">
                                        {$travel}
                                    </span>
                                </div>
                                {$entryPill}
                                <div class="flex items-center gap-1.5">
                                    <span class="inline-flex items-center gap-1 font-medium text-gray-500 dark:text-gray-400">
                                        <svg class="w-3.5 h-3.5 text-amber-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                                        </svg>
                                        Hạ hàng:
                                    </span>
                                    <span class="inline-flex items-center font-bold text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-950/80 px-2 py-0.5 rounded border border-amber-200/80 dark:border-amber-800 text-xs">
                                        {$unloading}
                                    </span>
                                </div>
                            </div>
                        HTML);
                    }),
            ];

            $deliveryPointFields = $title
                ? [Fieldset::make($title)->columns(2)->schema($singleFields)]
                : [Grid::make(2)->schema($singleFields)];
        } else {
            foreach ($deliveryPoints as $idx => $dp) {
                $dpName = $dp->location?->name ?: ($dp->address ?: ($dp->location?->code ?? 'Điểm giao'));
                $extraParts = [];
                if ($dp->total_packages) {
                    $extraParts[] = "{$dp->total_packages} kiện";
                }
                if ($dp->total_weight) {
                    $extraParts[] = number_format((float) $dp->total_weight, 0, ',', '.').' kg';
                }
                $extraStr = $extraParts !== [] ? ' ('.implode(' · ', $extraParts).')' : '';
                $title = 'Điểm trả #'.($idx + 1).": {$dpName}{$extraStr}";

                $deliveryPointFields[] = Fieldset::make($title)->columns(2)->schema([
                    DateTimePicker::make("delivery_points.{$dp->id}.arrived_at")
                        ->label('Đến nơi')
                        ->prefixIcon(Heroicon::OutlinedMapPin)
                        ->prefixIconColor('info')
                        ->displayFormat('H:i d/m/Y')
                        ->seconds(false)
                        ->native()
                        ->live(onBlur: true)
                        ->afterStateUpdated($refreshWaiting),
                    DateTimePicker::make("delivery_points.{$dp->id}.delivered_at")
                        ->label('Hạ hàng')
                        ->prefixIcon(Heroicon::OutlinedArrowUpTray)
                        ->prefixIconColor('info')
                        ->displayFormat('H:i d/m/Y')
                        ->seconds(false)
                        ->native()
                        ->live(onBlur: true)
                        ->afterStateUpdated($refreshWaiting),
                    Placeholder::make("dp_{$dp->id}_durations")
                        ->hiddenLabel()
                        ->columnSpanFull()
                        ->content(function (Get $get) use ($duration, $idx, $deliveryPoints, $order): HtmlString {
                            $leg = $this->formDeliveryLegs($get, $order, $deliveryPoints)[$idx];
                            $dp = $deliveryPoints->values()[$idx];
                            $hasUnloading = $get("delivery_points.{$dp->id}.arrived_at") && $get("delivery_points.{$dp->id}.delivered_at");

                            $travel = $duration($leg['moving']);
                            $unloading = $duration($hasUnloading ? $leg['unloading'] : null);
                            $entryPill = $this->warehouseEntryPill($leg, $duration);

                            return new HtmlString(<<<HTML
                                <div class="flex items-center justify-between gap-4 rounded-lg bg-gray-50/80 dark:bg-gray-800/50 px-3.5 py-1.5 text-xs border border-gray-200/80 dark:border-gray-700/60 -mt-1">
                                    <div class="flex items-center gap-1.5">
                                        <span class="inline-flex items-center gap-1 font-medium text-gray-500 dark:text-gray-400">
                                            <svg class="w-3.5 h-3.5 text-sky-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7l5 5m0 0l-5 5m5-5H6" />
                                            </svg>
                                            Di chuyển:
                                        </span>
                                        <span class="inline-flex items-center font-bold text-sky-700 dark:text-sky-300 bg-sky-50 dark:bg-sky-950/80 px-2 py-0.5 rounded border border-sky-200 dark:border-sky-800 text-xs">
                                            {$travel}
                                        </span>
                                    </div>
                                    {$entryPill}
                                    <div class="flex items-center gap-1.5">
                                        <span class="inline-flex items-center gap-1 font-medium text-gray-500 dark:text-gray-400">
                                            <svg class="w-3.5 h-3.5 text-amber-500 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12" />
                                            </svg>
                                            Hạ hàng:
                                        </span>
                                        <span class="inline-flex items-center font-bold text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-950/80 px-2 py-0.5 rounded border border-amber-200 dark:border-amber-800 text-xs">
                                            {$unloading}
                                        </span>
                                    </div>
                                </div>
                            HTML);
                        }),
                ]);
            }

            if ($deliveryPoints->count() > 1) {
                $deliveryPointFields[] = Placeholder::make('summary_totals')
                    ->hiddenLabel()
                    ->columnSpanFull()
                    ->content(function (Get $get) use ($duration, $deliveryPoints, $order): HtmlString {
                        $legs = $this->formDeliveryLegs($get, $order, $deliveryPoints);
                        $movingLegs = array_filter(array_column($legs, 'moving'), fn (?int $minutes): bool => $minutes !== null);
                        $totalEntry = array_sum(array_column($legs, 'warehouse_entry'));
                        $hasUnload = $deliveryPoints->contains(fn (OrderDeliveryPoint $dp): bool => $get("delivery_points.{$dp->id}.arrived_at") && $get("delivery_points.{$dp->id}.delivered_at"));

                        $travelStr = $movingLegs !== [] ? $duration(array_sum($movingLegs)) : '—';
                        if ($totalEntry > 0) {
                            $travelStr .= ' (+'.$duration($totalEntry).' vào kho)';
                        }
                        $unloadStr = $hasUnload ? $duration(array_sum(array_column($legs, 'unloading'))) : '—';

                        return new HtmlString(<<<HTML
                            <div class="flex items-center justify-between rounded-xl bg-linear-to-r from-sky-50/70 via-gray-50/80 to-amber-50/70 dark:from-sky-950/20 dark:via-gray-800/40 dark:to-amber-950/20 px-4 py-2.5 border border-gray-200 dark:border-gray-700 mt-1">
                                <div class="flex items-center gap-2.5">
                                    <div class="w-2 h-2 rounded-full bg-sky-500"></div>
                                    <span class="text-xs font-semibold text-gray-600 dark:text-gray-300">Tổng di chuyển:</span>
                                    <span class="inline-flex items-center text-xs font-bold text-sky-700 dark:text-sky-300 bg-white dark:bg-gray-900 px-2.5 py-1 rounded-md border border-sky-300 dark:border-sky-800 shadow-xs">
                                        {$travelStr}
                                    </span>
                                </div>
                                <div class="flex items-center gap-2.5">
                                    <div class="w-2 h-2 rounded-full bg-amber-500"></div>
                                    <span class="text-xs font-semibold text-gray-600 dark:text-gray-300">Tổng hạ hàng:</span>
                                    <span class="inline-flex items-center text-xs font-bold text-amber-700 dark:text-amber-300 bg-white dark:bg-gray-900 px-2.5 py-1 rounded-md border border-amber-300 dark:border-amber-800 shadow-xs">
                                        {$unloadStr}
                                    </span>
                                </div>
                            </div>
                        HTML);
                    });
            }
        }

        $sections[] = Section::make('Mốc thời gian')
            ->icon(Heroicon::OutlinedClock)
            ->iconColor('info')
            ->compact()
            ->disabled(fn (): bool => ! $this->canEditCharges() || (bool) $charge?->isLocked())
            ->schema([
                DateTimePicker::make('summary_requested_at')
                    ->label('Yêu cầu')
                    ->prefixIcon(Heroicon::OutlinedCalendarDays)
                    ->displayFormat('H:i d/m/Y')
                    ->seconds(false)
                    ->native(),
                Grid::make(2)->schema([
                    DateTimePicker::make('summary_loading_at')
                        ->label('Đóng hàng')
                        ->prefixIcon(Heroicon::OutlinedArrowDownTray)
                        ->prefixIconColor('info')
                        ->displayFormat('H:i d/m/Y')
                        ->seconds(false)
                        ->native()
                        ->live(onBlur: true)
                        ->afterStateUpdated($refreshWaiting),
                    DateTimePicker::make('summary_departed_at')
                        ->label('Xe chạy')
                        ->prefixIcon(Heroicon::OutlinedTruck)
                        ->prefixIconColor('info')
                        ->displayFormat('H:i d/m/Y')
                        ->seconds(false)
                        ->native()
                        ->live(onBlur: true)
                        ->afterStateUpdated($refreshWaiting),
                ]),
                Placeholder::make('summary_loading_duration')
                    ->hiddenLabel()
                    ->columnSpanFull()
                    ->content(function (Get $get) use ($duration): HtmlString {
                        $tA = $get('summary_loading_at') ? Carbon::parse($get('summary_loading_at')) : null;
                        $tB = $get('summary_departed_at') ? Carbon::parse($get('summary_departed_at')) : null;
                        $val = $duration(($tA && $tB) ? (int) abs($tB->diffInMinutes($tA)) : null);

                        return new HtmlString(<<<HTML
                            <div class="flex items-center justify-between rounded-lg bg-amber-50/70 dark:bg-amber-950/30 px-3.5 py-1.5 text-xs border border-amber-200/80 dark:border-amber-800/50 -mt-1 mb-1">
                                <span class="inline-flex items-center gap-1.5 font-medium text-amber-900 dark:text-amber-200">
                                    <svg class="w-3.5 h-3.5 text-amber-600 dark:text-amber-400 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                    Thời gian đóng hàng:
                                </span>
                                <span class="inline-flex items-center font-bold text-amber-800 dark:text-amber-200 bg-white dark:bg-amber-900/60 px-2.5 py-0.5 rounded border border-amber-300 dark:border-amber-700 shadow-xs text-xs">
                                    {$val}
                                </span>
                            </div>
                        HTML);
                    }),
                ...$deliveryPointFields,
            ]);

        if ($charge !== null && (bool) $order?->isExternal()) {
            $sections[] = Section::make('Tính giá')
                ->icon(Heroicon::OutlinedCalculator)
                ->iconColor('success')
                ->compact()
                ->schema([
                    $entry('summary_price_code', 'Mã giá', Heroicon::OutlinedHashtag, fn (Get $get): string => $get('price_code') ?: 'Chưa có giá')
                        ->badge()
                        ->color(fn (Get $get): string => $get('price_code') ? 'gray' : 'warning')
                        ->copyable(fn (Get $get): bool => (bool) $get('price_code')),
                    $entry('summary_base_price', 'Đơn giá gốc', Heroicon::OutlinedBanknotes, fn (Get $get): string => $money($number($get('base_price'))))
                        ->helperText($priceNote)
                        ->suffixAction($this->addFreightRateAction($charge, $refreshPrice, name: 'addFreightRateSummary')),
                    $entry('summary_adjusted_price', 'Sau dầu', Heroicon::OutlinedBeaker, fn (Get $get): string => $money($totals($get)['adjusted_price']))
                        ->helperText(fn (Get $get): string => 'Tăng/giảm dầu '.$percent($get('fuel_adjustment_percent')).', làm tròn nghìn'),
                    $entry('summary_waiting_fee', 'Giờ chờ', Heroicon::OutlinedClock, fn (Get $get): string => $money((float) $number($get('waiting_fee'))))
                        ->helperText($waitingNote),
                    $entry('summary_other_fees', 'Phí khác', Heroicon::OutlinedReceiptPercent, fn (Get $get): string => $money($totals($get)['other_fees_total'])),
                    $entry('summary_subtotal', 'Tổng', Heroicon::OutlinedRectangleStack, fn (Get $get): string => $money($totals($get)['subtotal']))
                        ->weight(FontWeight::SemiBold),
                    $entry('summary_vat', 'VAT', Heroicon::OutlinedDocumentText, fn (Get $get): string => $money($totals($get)['vat_amount']))
                        ->helperText(fn (Get $get): string => 'Thuế suất '.$percent($get('vat_percent'))),
                ]);

            $sections[] = Section::make('Thanh toán')
                ->icon(Heroicon::OutlinedCheckBadge)
                ->iconColor('primary')
                ->compact()
                ->schema([
                    $entry('summary_total', 'Tổng thanh toán', Heroicon::OutlinedBanknotes, fn (Get $get): string => $money($totals($get)['total']), 'primary')
                        ->weight(FontWeight::Bold)
                        ->color('primary'),
                ]);
        }

        return $sections;
    }

    /**
     * Lưu các mốc thời gian của đơn/chuyến khi sửa cước.
     *
     * @param  array<string, mixed>  $data
     */
    private function saveTimestamps(int $orderId, array $data): void
    {
        $order = Order::with(['trip', 'deliveryPoints'])->find($orderId);
        if ($order === null) {
            return;
        }

        $trip = $order->trip;

        // 1. Mốc Yêu cầu -> Order::planned_loading_at
        if (array_key_exists('summary_requested_at', $data)) {
            $order->planned_loading_at = filled($data['summary_requested_at'])
                ? Carbon::parse($data['summary_requested_at'])
                : null;
            $order->save();
        }

        // 2. Các mốc checkpoint A, B (lấy hàng)
        if (array_key_exists('summary_loading_at', $data)) {
            $timeA = filled($data['summary_loading_at']) ? Carbon::parse($data['summary_loading_at']) : null;
            $this->syncTripCheckpoint($order, $trip, CheckpointType::ArrivedPickup, $timeA);
        }

        if (array_key_exists('summary_departed_at', $data)) {
            $timeB = filled($data['summary_departed_at']) ? Carbon::parse($data['summary_departed_at']) : null;
            $this->syncTripCheckpoint($order, $trip, CheckpointType::LeftPickup, $timeB);
        }

        $isMultiPoint = $order->deliveryPoints->count() > 1;

        // 3. Các mốc checkpoint C, D cho từng điểm trả hàng
        if ($isMultiPoint && ! empty($data['delivery_points']) && is_array($data['delivery_points'])) {
            foreach ($data['delivery_points'] as $dpId => $pointTimes) {
                $dp = $order->deliveryPoints->firstWhere('id', (int) $dpId);
                if ($dp === null) {
                    continue;
                }

                $timeC = filled($pointTimes['arrived_at'] ?? null) ? Carbon::parse($pointTimes['arrived_at']) : null;
                $timeD = filled($pointTimes['delivered_at'] ?? null) ? Carbon::parse($pointTimes['delivered_at']) : null;

                $dp->update([
                    'arrived_at' => $timeC,
                    'delivered_at' => $timeD,
                ]);

                $this->syncTripCheckpoint($order, $trip, CheckpointType::ArrivedDelivery, $timeC, $dp->id);
                $this->syncTripCheckpoint($order, $trip, CheckpointType::Completed, $timeD, $dp->id);
            }
        } else {
            $firstDeliveryPoint = $order->deliveryPoints->sortBy('sequence')->first();
            $lastDeliveryPoint = $order->deliveryPoints->sortBy('sequence')->last();

            if (array_key_exists('summary_arrived_at', $data)) {
                $timeC = filled($data['summary_arrived_at']) ? Carbon::parse($data['summary_arrived_at']) : null;
                if ($firstDeliveryPoint !== null) {
                    $firstDeliveryPoint->update(['arrived_at' => $timeC]);
                }
                $this->syncTripCheckpoint($order, $trip, CheckpointType::ArrivedDelivery, $timeC, $firstDeliveryPoint?->id);
            }

            if (array_key_exists('summary_unloaded_at', $data)) {
                $timeD = filled($data['summary_unloaded_at']) ? Carbon::parse($data['summary_unloaded_at']) : null;
                if ($lastDeliveryPoint !== null) {
                    $lastDeliveryPoint->update(['delivered_at' => $timeD]);
                }
                $this->syncTripCheckpoint($order, $trip, CheckpointType::Completed, $timeD, $lastDeliveryPoint?->id);
            }
        }

        if ($trip !== null && $trip->orders()->count() <= 1) {
            $tripUpdates = [];
            $timeA = filled($data['summary_loading_at'] ?? null) ? Carbon::parse($data['summary_loading_at']) : null;
            $timeB = filled($data['summary_departed_at'] ?? null) ? Carbon::parse($data['summary_departed_at']) : null;

            $lastDeliveryTime = null;
            if ($isMultiPoint && ! empty($data['delivery_points']) && is_array($data['delivery_points'])) {
                $lastDp = $order->deliveryPoints->sortBy('sequence')->last();
                if ($lastDp && filled($data['delivery_points'][$lastDp->id]['delivered_at'] ?? null)) {
                    $lastDeliveryTime = Carbon::parse($data['delivery_points'][$lastDp->id]['delivered_at']);
                }
            } elseif (array_key_exists('summary_unloaded_at', $data)) {
                $lastDeliveryTime = filled($data['summary_unloaded_at']) ? Carbon::parse($data['summary_unloaded_at']) : null;
            }

            if (array_key_exists('summary_departed_at', $data) || array_key_exists('summary_loading_at', $data)) {
                $tripUpdates['started_at'] = $timeB ?? $timeA;
            }
            if ($lastDeliveryTime !== null) {
                $tripUpdates['completed_at'] = $lastDeliveryTime;
            }
            if ($tripUpdates !== []) {
                $trip->update($tripUpdates);
            }
        }
    }

    private function syncTripCheckpoint(
        Order $order,
        ?Trip $trip,
        CheckpointType $type,
        ?Carbon $time,
        ?int $deliveryPointId = null
    ): void {
        $checkpoint = TripCheckpoint::query()
            ->where('order_id', $order->id)
            ->where('checkpoint_type', $type)
            ->when($deliveryPointId !== null, fn ($q) => $q->where(function (Builder $sub) use ($deliveryPointId): void {
                $sub->where('delivery_point_id', $deliveryPointId)
                    ->orWhereNull('delivery_point_id');
            }))
            ->first();

        if ($checkpoint === null && $trip !== null) {
            $tripCheckpoint = TripCheckpoint::query()
                ->where('trip_id', $trip->id)
                ->where('checkpoint_type', $type)
                ->whereNull('order_id')
                ->first();

            if ($tripCheckpoint !== null && $trip->orders()->count() <= 1) {
                $checkpoint = $tripCheckpoint;
                $checkpoint->order_id = $order->id;
                if ($deliveryPointId !== null) {
                    $checkpoint->delivery_point_id = $deliveryPointId;
                }
            }
        }

        if ($time === null) {
            $checkpoint?->delete();

            return;
        }

        if ($checkpoint !== null) {
            $checkpoint->adjusted_at = $time;
            if ($deliveryPointId !== null && $checkpoint->delivery_point_id === null) {
                $checkpoint->delivery_point_id = $deliveryPointId;
            }
            $checkpoint->save();
        } else {
            TripCheckpoint::create([
                'trip_id' => $trip?->id,
                'order_id' => $order->id,
                'delivery_point_id' => $deliveryPointId,
                'checkpoint_type' => $type,
                'occurred_at' => $time,
                'adjusted_at' => $time,
                'driver_id' => $trip?->driver_id,
                'shift_id' => $trip?->shift_id,
                'vehicle_id' => $trip?->vehicle_id,
            ]);
        }
    }

    public function exportExcel(): ?StreamedResponse
    {
        $baseRows = $this->sortRows(
            $this->filterRowsByJourney($this->filterRowsByArea($this->getBaseFilteredRows()))
        );
        $cargoRows = $baseRows
            ->filter(fn (array $row): bool => in_array($row['service_type'] ?? '', ['HHHK', 'Hàng ngoài'], true))
            ->values()
            ->sortBy(fn (array $row, int $index): array => [
                match ($row['service_type'] ?? '') {
                    'HHHK' => 0,
                    'Hàng ngoài' => 1,
                    default => 2,
                },
                $index,
            ])
            ->values();

        $emptyRows = $baseRows
            ->filter(fn (array $row): bool => ($row['service_type'] ?? '') === 'Xe không hàng')
            ->values();

        $filename = 'Bao-cao-thong-ke-Tong-hop-'.now()->format('Ymd-His').'.xlsx';

        /** @var TripExcelBatchExportService $batchExportService */
        $batchExportService = app(TripExcelBatchExportService::class);
        $user = auth()->user();
        $totalRowCount = $cargoRows->count() + $emptyRows->count();

        if ($user instanceof User && $batchExportService->shouldQueue($totalRowCount)) {
            $rowRefs = $cargoRows
                ->concat($emptyRows)
                ->map(static fn (array $row): array => [
                    'trip_id' => isset($row['trip_id']) ? (int) $row['trip_id'] : null,
                    'order_id' => isset($row['order_id']) ? (int) $row['order_id'] : null,
                ])
                ->values()
                ->all();

            $externalOrderIds = $cargoRows
                ->pluck('order_id')
                ->filter()
                ->map(static fn (mixed $id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            $batchExportService->dispatchForRowRefs($user, $rowRefs, $externalOrderIds, $filename);
            $batchExportService->notifyQueued(count($rowRefs), 'dòng');

            return null;
        }

        $trips = $this->getFilteredTrips();

        /** @var TripExcelExportService $exportService */
        $exportService = app(TripExcelExportService::class);

        return $exportService->exportFromRows($cargoRows, $trips, $filename, $cargoRows, $emptyRows);
    }
}
