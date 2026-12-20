<x-filament-panels::page>
    {{-- Loading overlay khi mở modal xe/GPS/đảo lái (chặn click liên tục) --}}
    <div
        wire:loading
        wire:target="openTripModal, openGpsModal, openDriverSwapModal, submitDriverSwap, openStatusAction"
        class="fixed inset-0 z-50 bg-gray-950/40 dark:bg-black/60 backdrop-blur-[2px] transition-opacity select-none cursor-wait"
        style="display: none;"
    >
        <div class="fixed top-1/2 left-1/2 -translate-x-1/2 -translate-y-1/2 inline-flex items-center gap-3.5 px-6 py-4 rounded-2xl bg-white dark:bg-gray-900 shadow-2xl ring-1 ring-gray-950/10 dark:ring-white/10 text-primary-600 dark:text-primary-400">
            <svg class="animate-spin h-6 w-6 text-primary-600 dark:text-primary-400 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
            </svg>
            <div class="flex flex-col text-left">
                <span class="text-sm font-bold text-gray-900 dark:text-white leading-tight">Đang tải dữ liệu...</span>
                <span class="text-xs text-gray-500 dark:text-gray-400 mt-0.5 leading-tight">Vui lòng đợi trong giây lát</span>
            </div>
        </div>
    </div>

    @vite('resources/js/filament/gps-modal-map.ts')

    @include('filament.pages.partials.dispatch-table-styles')

    {{-- Thanh chuyển đổi giữa Kiểm soát xe nhà, Kiểm soát xe thuê, Tổng hợp ca trực lái xe, Kế hoạch và Kế hoạch BDSC --}}
    @php
        $bdscPlanCount = $this->getBdscPlanCount();
    @endphp
    <div class="inline-flex flex-wrap items-center gap-1 rounded-xl bg-gray-100 p-1 ring-1 ring-gray-950/5 dark:bg-gray-800 dark:ring-white/10 w-fit">
        <button
            type="button"
            wire:click="switchTab('vehicles')"
            @class([
                'inline-flex items-center gap-1.5 rounded-lg px-3.5 py-1.5 text-xs font-semibold transition cursor-pointer',
                'bg-primary-600 text-white shadow-xs' => $activeTab === 'vehicles' || ! in_array($activeTab, ['rent', 'duty', 'plan', 'bdsc_plan'], true),
                'text-gray-600 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white' => in_array($activeTab, ['rent', 'duty', 'plan', 'bdsc_plan'], true),
            ])
        >
            <x-filament::icon icon="heroicon-m-truck" class="h-4 w-4" />
            <span>Kiểm soát tình trạng xe</span>
        </button>

        <button
            type="button"
            wire:click="switchTab('rent')"
            @class([
                'inline-flex items-center gap-1.5 rounded-lg px-3.5 py-1.5 text-xs font-semibold transition cursor-pointer',
                'bg-primary-600 text-white shadow-xs' => $activeTab === 'rent',
                'text-gray-600 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white' => $activeTab !== 'rent',
            ])
        >
            <x-filament::icon icon="heroicon-m-building-storefront" class="h-4 w-4" />
            <span>Xe thuê</span>
        </button>

        <button
            type="button"
            wire:click="switchTab('duty')"
            @class([
                'inline-flex items-center gap-1.5 rounded-lg px-3.5 py-1.5 text-xs font-semibold transition cursor-pointer',
                'bg-primary-600 text-white shadow-xs' => $activeTab === 'duty',
                'text-gray-600 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white' => $activeTab !== 'duty',
            ])
        >
            <x-filament::icon icon="heroicon-m-clipboard-document-list" class="h-4 w-4" />
            <span>Tổng hợp ca trực lái xe</span>
        </button>

        <button
            type="button"
            wire:click="switchTab('plan')"
            @class([
                'inline-flex items-center gap-1.5 rounded-lg px-3.5 py-1.5 text-xs font-semibold transition cursor-pointer',
                'bg-primary-600 text-white shadow-xs' => $activeTab === 'plan',
                'text-gray-600 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white' => $activeTab !== 'plan',
            ])
        >
            <x-filament::icon icon="heroicon-m-calendar-days" class="h-4 w-4" />
            <span>Kế hoạch</span>
        </button>

        <button
            type="button"
            wire:click="switchTab('bdsc_plan')"
            @class([
                'inline-flex items-center gap-1.5 rounded-lg px-3.5 py-1.5 text-xs font-semibold transition cursor-pointer',
                'bg-amber-600 text-white shadow-xs' => $activeTab === 'bdsc_plan',
                'text-gray-600 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white' => $activeTab !== 'bdsc_plan',
            ])
        >
            <x-filament::icon icon="heroicon-m-wrench-screwdriver" class="h-4 w-4" />
            <span>Kế hoạch BDSC</span>
            @if ($bdscPlanCount > 0)
                <span @class([
                    'inline-flex items-center justify-center rounded-full px-1.5 py-0.5 text-[10px] font-bold leading-none',
                    'bg-white text-amber-700' => $activeTab === 'bdsc_plan',
                    'bg-amber-100 text-amber-800 dark:bg-amber-900/60 dark:text-amber-200' => $activeTab !== 'bdsc_plan',
                ])>
                    {{ $bdscPlanCount }}
                </span>
            @endif
        </button>
    </div>

    @if ($activeTab === 'plan')
        {{-- Đơn nháp sắp đóng hàng (React vẽ); nút Gán lái, xe mở action của page --}}
        <div class="fi-js-widget-bare">
            @livewire(\App\Filament\Widgets\DispatchPlanTable::class, ['dataVersion' => $this->dataVersion])
        </div>
    @elseif ($activeTab === 'bdsc_plan')
        @php
            $bdscPlanTrips = $this->getBdscPlanTrips();
        @endphp

        <div class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <h3 class="text-sm font-bold text-gray-900 dark:text-white">
                        Kế hoạch xe đi BDSC ({{ $bdscPlanTrips->count() }})
                    </h3>
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        Các chuyến bảo dưỡng / sửa chữa / đăng kiểm chưa bắt đầu — xe đã gán lái vẫn ở đây đến khi lái bấm bắt đầu trên app. Bấm biển số để sửa.
                    </p>
                </div>

                <div class="flex flex-wrap gap-2">
                    @if (auth()->user()?->can('create', \App\Models\Trip::class) && auth()->user()?->can('create', \App\Models\VehicleMaintenanceJob::class))
                        <button
                            type="button"
                            wire:click="openCreateBdscTrip"
                            class="inline-flex items-center gap-1.5 rounded-lg bg-amber-600 px-3.5 py-2 text-xs font-bold text-white shadow-xs hover:bg-amber-700 transition cursor-pointer"
                        >
                            <x-filament::icon icon="heroicon-m-plus" class="h-4 w-4" />
                            <span>Tạo chuyến đi sửa chữa</span>
                        </button>
                    @endif
                </div>
            </div>

            <div class="dispatch-table-container overflow-auto rounded-xl ring-1 ring-gray-950/5 dark:ring-white/10 bg-white dark:bg-gray-900 shadow-xs">
                <table class="dispatch-table w-full text-xs border-collapse font-sans">
                    <thead class="sticky top-0 z-10 shadow-sm">
                        <tr class="text-white text-[11px] font-bold tracking-wide uppercase dark:bg-slate-950" style="background-color: rgb(30 58 95)">
                            <th class="border-r border-b border-white/10 py-2.5 px-2 text-center whitespace-nowrap">STT</th>
                            <th class="border-r border-b border-white/10 py-2.5 px-3 text-left whitespace-nowrap">Mã chuyến</th>
                            <th class="border-r border-b border-white/10 py-2.5 px-3 text-left whitespace-nowrap">Biển số xe</th>
                            <th class="border-r border-b border-white/10 py-2.5 px-3 text-left whitespace-nowrap">Loại hình BDSC</th>
                            <th class="border-r border-b border-white/10 py-2.5 px-3 text-left whitespace-nowrap">Tuyến (Điểm đi → Xưởng)</th>
                            <th class="border-r border-b border-white/10 py-2.5 px-3 text-center whitespace-nowrap">Thời gian dự kiến</th>
                            <th class="border-r border-b border-white/10 py-2.5 px-3 text-left whitespace-nowrap">Ghi chú BDSC</th>
                            <th class="border-r border-b border-white/10 py-2.5 px-3 text-left whitespace-nowrap">Lái xe</th>
                            <th class="border-r border-b border-white/10 py-2.5 px-3 text-left whitespace-nowrap">Người tạo</th>
                            <th class="border-b border-white/10 py-2.5 px-3 text-center whitespace-nowrap">Thao tác</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @forelse ($bdscPlanTrips as $idx => $planTrip)
                            <tr class="dispatch-row {{ $idx % 2 === 0 ? 'bg-white dark:bg-gray-900' : 'bg-gray-50/40 dark:bg-white/[0.015]' }}">
                                <td class="border-r border-gray-100 dark:border-white/5 px-2 py-2.5 text-center text-gray-500">{{ $idx + 1 }}</td>
                                <td class="border-r border-gray-100 dark:border-white/5 px-3 py-2.5 font-mono font-semibold text-gray-700 dark:text-gray-200 whitespace-nowrap">{{ $planTrip->trip_code }}</td>
                                <td class="border-r border-gray-100 dark:border-white/5 px-3 py-2.5 whitespace-nowrap">
                                    @if (auth()->user()?->can('Update:Trip'))
                                        <button type="button" wire:click="openEditBdscTrip({{ $planTrip->id }})" title="Bấm để sửa chuyến BDSC"
                                            class="font-bold text-primary-600 underline decoration-dotted underline-offset-2 hover:text-primary-700 dark:text-primary-400 cursor-pointer">{{ $planTrip->vehicle?->plate_number ?? '—' }}</button>
                                    @else
                                        <span class="font-bold text-primary-600 dark:text-primary-400">{{ $planTrip->vehicle?->plate_number ?? '—' }}</span>
                                    @endif
                                    @if ($planTrip->vehicle?->load_capacity)
                                        <span class="text-[11px] text-gray-500 ml-1">{{ number_format((float) $planTrip->vehicle->load_capacity, 1, ',', '.') }}T</span>
                                    @endif
                                </td>
                                <td class="border-r border-gray-100 dark:border-white/5 px-3 py-2.5">
                                    <div class="flex flex-wrap gap-1">
                                        @foreach ($planTrip->maintenanceTypeLabels() as $label)
                                            <span class="inline-flex items-center rounded-md bg-amber-100 px-2 py-0.5 text-[11px] font-semibold text-amber-800 dark:bg-amber-900/50 dark:text-amber-200">
                                                {{ $label }}
                                            </span>
                                        @endforeach
                                        @if ($planTrip->maintenanceJob)
                                            <span class="inline-flex items-center rounded-md bg-sky-100 px-2 py-0.5 text-[11px] font-semibold text-sky-800 dark:bg-sky-900/50 dark:text-sky-200">
                                                Công việc #{{ $planTrip->maintenanceJob->id }}
                                            </span>
                                        @endif
                                    </div>
                                </td>
                                <td class="border-r border-gray-100 dark:border-white/5 px-3 py-2.5 font-medium text-gray-900 dark:text-gray-100">
                                    {{ $planTrip->startLocation?->code ?? '—' }} → {{ $planTrip->endLocation?->name ?? $planTrip->endLocation?->code ?? '—' }}
                                </td>
                                <td class="border-r border-gray-100 dark:border-white/5 px-3 py-2.5 text-center whitespace-nowrap text-gray-700 dark:text-gray-300">
                                    {{ $planTrip->planned_at?->format('H:i d/m/Y') ?? '—' }}
                                </td>
                                <td class="border-r border-gray-100 dark:border-white/5 px-3 py-2.5 text-gray-700 dark:text-gray-300 max-w-xs">
                                    <div class="whitespace-pre-wrap break-words">{{ $planTrip->note ?: '—' }}</div>
                                </td>
                                <td class="border-r border-gray-100 dark:border-white/5 px-3 py-2.5 whitespace-nowrap">
                                    @if ($planTrip->driver)
                                        <div class="font-semibold text-gray-900 dark:text-white">{{ $planTrip->driver->name }}</div>
                                        <div class="text-[11px] text-sky-700 dark:text-sky-300">Đã gửi lệnh, chờ bắt đầu</div>
                                    @else
                                        <span class="text-gray-400 italic">Chưa gán</span>
                                    @endif
                                </td>
                                <td class="border-r border-gray-100 dark:border-white/5 px-3 py-2.5 whitespace-nowrap text-gray-600 dark:text-gray-300">
                                    {{ $planTrip->createdBy?->name ?? '—' }}
                                </td>
                                <td class="px-3 py-2.5 text-center whitespace-nowrap">
                                    <div class="inline-flex items-center gap-1.5">
                                        @if (auth()->user()?->can('Update:Trip'))
                                            <button
                                                type="button"
                                                wire:click="openAssignBdscDriver({{ $planTrip->id }})"
                                                class="inline-flex items-center gap-1 rounded-md bg-primary-600 px-2.5 py-1 text-[11px] font-bold text-white hover:bg-primary-700 transition cursor-pointer"
                                            >
                                                <x-filament::icon icon="heroicon-m-user-plus" class="h-3.5 w-3.5" />
                                                <span>{{ $planTrip->driver_id ? 'Đổi lái' : 'Gán lái' }}</span>
                                            </button>
                                            <button
                                                type="button"
                                                wire:click="cancelBdscPlan({{ $planTrip->id }})"
                                                wire:confirm="Bạn có chắc chắn muốn huỷ kế hoạch BDSC {{ $planTrip->trip_code }}?"
                                                class="inline-flex items-center gap-1 rounded-md bg-rose-50 px-2 py-1 text-[11px] font-semibold text-rose-700 ring-1 ring-inset ring-rose-600/20 hover:bg-rose-100 dark:bg-rose-950/40 dark:text-rose-300 transition cursor-pointer"
                                            >
                                                <span>Huỷ</span>
                                            </button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="10" class="py-10 text-center text-gray-500 italic">
                                    Không có kế hoạch BDSC nào chưa bắt đầu.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @elseif ($activeTab === 'duty')
        @php
            $dutyDrivers = $this->getDutyDriverRows();
            $dutySummary = $this->getDutySummaryData();
        @endphp

        {{-- CSS thuần thay vì class Tailwind mới: public/build trên server là volume riêng, không build lại khi git pull --}}
        <style>
            .duty-summary { order: -1; }
            .duty-station-short { display: none; }
            @media (min-width: 1024px) { .duty-summary { max-width: 48rem; } }
            @media (max-width: 1023.98px) { .duty-detail-table { max-height: none !important; } }
            @media (max-width: 639.98px) {
                .duty-station-short { display: inline; }
                .duty-station-full { display: none; }
            }
        </style>

        <div class="space-y-4">
            {{-- Ô tìm kiếm + Bộ lọc Điểm trực --}}
            <div class="flex flex-wrap items-center gap-2">
                <div class="w-full sm:w-64">
                    <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                        <input
                            type="text"
                            wire:model.live.debounce.300ms="dutySearch"
                            class="fi-input block w-full border-none bg-transparent py-1.5 ps-0 text-xs text-gray-950 placeholder-gray-400 focus:outline-none focus:ring-0 dark:text-white dark:placeholder-gray-500"
                            placeholder="Tìm tên lái xe, BSX, SĐT..."
                        />

                        @if (trim($dutySearch) !== '')
                            <x-slot name="suffix">
                                <button
                                    type="button"
                                    wire:click="$set('dutySearch', '')"
                                    class="text-gray-400 hover:text-rose-600 p-0.5 transition cursor-pointer"
                                    title="Xóa tìm kiếm"
                                >
                                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                    </svg>
                                </button>
                            </x-slot>
                        @endif
                    </x-filament::input.wrapper>
                </div>

                <button
                    type="button"
                    wire:click="filterDutyStation('all')"
                    @class([
                        'inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-semibold transition-all duration-150 whitespace-nowrap cursor-pointer',
                        'bg-[#008fd5] border-transparent text-white shadow-sm' => $dutyStationFilter === 'all',
                        'border-gray-200 bg-white text-gray-600 hover:border-gray-300 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-400 dark:hover:border-gray-500 dark:hover:bg-gray-700' => $dutyStationFilter !== 'all',
                    ])
                >
                    <span>Tất cả</span>
                </button>
                @foreach (\App\Enums\OnDutyLocation::cases() as $station)
                    @php
                        $color = match($station->value) {
                            'TN' => 'bg-sky-500',
                            'BN' => 'bg-amber-500',
                            'NBA' => 'bg-emerald-500',
                            default => 'bg-[#008fd5]',
                        };
                    @endphp
                    <button
                        type="button"
                        wire:click="filterDutyStation('{{ $station->value }}')"
                        @class([
                            'inline-flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-xs font-semibold transition-all duration-150 whitespace-nowrap cursor-pointer',
                            $color . ' border-transparent text-white shadow-sm' => $dutyStationFilter === $station->value,
                            'border-gray-200 bg-white text-gray-600 hover:border-gray-300 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-400 dark:hover:border-gray-500 dark:hover:bg-gray-700' => $dutyStationFilter !== $station->value,
                        ])
                    >
                        @if ($dutyStationFilter === $station->value)
                            <span class="h-1.5 w-1.5 rounded-full bg-white shrink-0"></span>
                        @endif
                        <span>{{ $station->getLabel() }}</span>
                    </button>
                @endforeach
            </div>

            {{-- Bảng Tổng hợp ở trên, danh sách ca trực full chiều rộng ở dưới; mobile chỉ cuộn ngang, không cuộn dọc lồng --}}
            <div class="flex flex-col gap-4">
                <div class="dispatch-table-container overflow-auto rounded-xl ring-1 ring-gray-950/5 dark:ring-white/10 bg-white dark:bg-gray-900 shadow-xs max-h-[calc(100vh-11rem)] duty-detail-table">
                    <table class="dispatch-table w-full text-xs border-collapse font-sans">
                        <thead class="sticky top-0 z-20 shadow-sm">
                            <tr class="text-white text-[11px] font-bold tracking-wide uppercase dark:bg-slate-950" style="background-color: rgb(30 58 95)">
                                <th class="border-r border-b border-white/10 py-2 px-2 text-center whitespace-nowrap">STT</th>
                                <th class="border-r border-b border-white/10 py-2 px-2 text-center whitespace-nowrap">Điểm trực</th>
                                @foreach ([
                                    ['label' => 'Lịch lái xe', 'sort' => null],
                                    ['label' => 'Thời gian chờ', 'sort' => 'wait_minutes'],
                                    ['label' => 'Xe chạy', 'sort' => null],
                                    ['label' => 'Xe vào ca', 'sort' => null],
                                    ['label' => 'Ca', 'sort' => null],
                                    ['label' => 'Số chuyến', 'sort' => 'trip_count'],
                                    ['label' => 'Số Km CH', 'sort' => 'km_loaded'],
                                    ['label' => 'Số Km KH', 'sort' => 'km_empty'],
                                    ['label' => 'Tổng KM', 'sort' => 'total_km'],
                                    ['label' => 'Bắt đầu ca', 'sort' => null],
                                    ['label' => 'Kết thúc ca', 'sort' => null],
                                ] as $col)
                                    @if ($col['sort'])
                                        <th
                                            wire:click="sortDutyTable('{{ $col['sort'] }}')"
                                            title="Bấm để sắp xếp theo {{ $col['label'] }}"
                                            class="border-r border-b border-white/10 py-2 px-2 text-center whitespace-nowrap cursor-pointer hover:bg-white/10 select-none transition"
                                        >
                                            <span class="inline-flex items-center justify-center gap-1">
                                                <span>{{ $col['label'] }}</span>
                                                @if ($dutySortBy === $col['sort'])
                                                    <span class="text-amber-300 text-[10px]">{{ $dutySortDirection === 'asc' ? '▲' : '▼' }}</span>
                                                @else
                                                    <span class="text-white/40 text-[10px]">⇅</span>
                                                @endif
                                            </span>
                                        </th>
                                    @else
                                        <th @class([
                                            'border-b border-white/10 py-2 whitespace-nowrap',
                                            'border-r' => ! $loop->last,
                                            'px-3 text-left' => $loop->first,
                                            'px-2 text-center' => ! $loop->first,
                                        ])>{{ $col['label'] }}</th>
                                    @endif
                                @endforeach
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                            @forelse ($dutyDrivers as $idx => $driver)
                                @php
                                    $badgeTone = match ($driver->station_display) {
                                        'TN (Thái Nguyên)' => 'bg-sky-100 text-sky-700 dark:bg-sky-500/20 dark:text-sky-300',
                                        'BN (Bắc Ninh)' => 'bg-amber-100 text-amber-800 dark:bg-amber-500/20 dark:text-amber-300',
                                        'NBA (Nội Bài)' => 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300',
                                        default => 'bg-gray-100 text-gray-700 dark:bg-white/5 dark:text-gray-300',
                                    };
                                @endphp
                                <tr class="dispatch-row {{ $idx % 2 === 0 ? 'bg-white dark:bg-gray-900' : 'bg-gray-50/40 dark:bg-white/[0.015]' }}">
                                    <td class="border-r border-gray-100 dark:border-white/5 px-2 text-center text-gray-500">{{ $idx + 1 }}</td>
                                    <td class="border-r border-gray-100 dark:border-white/5 px-2 text-center">
                                        <span class="inline-flex items-center rounded-md px-1.5 py-0.5 text-[10px] font-semibold ring-1 ring-inset ring-black/5 dark:ring-white/10 {{ $badgeTone }}">
                                            <span class="duty-station-short">{{ \Illuminate\Support\Str::before($driver->station_display, ' (') }}</span>
                                            <span class="duty-station-full">{{ $driver->station_display }}</span>
                                        </span>
                                    </td>
                                    <td class="border-r border-gray-100 dark:border-white/5 px-3 font-semibold text-gray-900 dark:text-white">{{ $driver->name }}</td>
                                    <td
                                        class="border-r border-gray-100 dark:border-white/5 px-2 text-center whitespace-nowrap {{ ($driver->wait_minutes ?? 0) >= 120 ? 'font-bold text-red-600 dark:text-red-400' : (($driver->wait_minutes ?? 0) >= 60 ? 'font-semibold text-amber-600 dark:text-amber-400' : 'text-gray-700 dark:text-gray-300') }}"
                                        title="{{ $driver->last_pressed_at ? 'Bấm nút gần nhất lúc '.$driver->last_pressed_at->format('H:i d/m/Y') : '' }}"
                                    >
                                        {{ $driver->wait_minutes !== null ? \App\Filament\Pages\VehicleDispatchBoard::formatDurationMinutes($driver->wait_minutes) : '—' }}
                                    </td>
                                    <td class="border-r border-gray-100 dark:border-white/5 px-2 text-center font-medium text-primary-600 dark:text-primary-400">{{ $driver->plate }}</td>
                                    <td class="border-r border-gray-100 dark:border-white/5 px-2 text-center font-medium {{ $driver->shift_vehicle_plate !== '—' ? 'text-indigo-600 dark:text-indigo-400' : 'text-gray-400' }}">{{ $driver->shift_vehicle_plate }}</td>
                                    <td class="border-r border-gray-100 dark:border-white/5 px-2 text-center font-bold text-gray-800 dark:text-gray-200">{{ $driver->shift_label }}</td>
                                    <td class="border-r border-gray-100 dark:border-white/5 px-2 text-center font-semibold">{{ $driver->trip_count }}</td>
                                    <td class="border-r border-gray-100 dark:border-white/5 px-2 text-center font-mono">{{ number_format($driver->km_loaded, 1) }}</td>
                                    <td class="border-r border-gray-100 dark:border-white/5 px-2 text-center font-mono">{{ number_format($driver->km_empty, 1) }}</td>
                                    <td class="border-r border-gray-100 dark:border-white/5 px-2 text-center font-mono font-bold text-gray-900 dark:text-white">{{ number_format($driver->total_km, 1) }}</td>
                                    <td class="border-r border-gray-100 dark:border-white/5 px-2 text-center {{ $driver->is_stale_shift ? 'text-amber-600 dark:text-amber-400 font-medium' : 'text-gray-600 dark:text-gray-300' }}">
                                        {{ $driver->start_time ? $driver->start_time->format('H:i d/m/Y') : '—' }}
                                    </td>
                                    <td class="px-2 text-center">
                                        @if ($driver->end_time)
                                            <span class="text-gray-600 dark:text-gray-300">{{ $driver->end_time->format('H:i d/m/Y') }}</span>
                                        @elseif ($driver->is_stale_shift)
                                            <span
                                                title="Ca bắt đầu lúc {{ $driver->start_time?->format('H:i d/m/Y') }} (trước khung ca hôm nay quá {{ \App\Services\Shift\ShiftScheduleService::EARLY_CHECKIN_GRACE_HOURS }} giờ) chưa được thoát"
                                                class="inline-flex items-center rounded-md bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800 ring-1 ring-inset ring-amber-600/20 dark:bg-amber-500/20 dark:text-amber-300"
                                            >
                                                Chưa thoát ca cũ
                                            </span>
                                        @elseif ($driver->has_active_shift)
                                            <span class="inline-flex items-center rounded-md bg-emerald-100 px-1.5 py-0.5 text-[10px] font-semibold text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300">
                                                Đang chạy
                                            </span>
                                        @else
                                            <span class="text-gray-400">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="13" class="py-8 text-center text-gray-500 italic">
                                        {{ trim($dutySearch) !== '' ? 'Không tìm thấy lái xe phù hợp với từ khóa.' : 'Không có lái xe nào đang trong ca trực.' }}
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                {{-- Bảng Tổng hợp ca trực lái xe --}}
                <div class="duty-summary w-full rounded-xl border border-gray-200 dark:border-white/10 bg-white dark:bg-gray-900 shadow-xs overflow-hidden">
                    <div class="border-b border-gray-200 dark:border-white/10 px-4 py-3 text-white font-bold text-xs uppercase tracking-wider" style="background-color: rgb(30 58 95)">
                        Tổng hợp ca trực lái xe
                    </div>
                    <table class="w-full text-xs border-collapse">
                        <thead>
                            <tr class="bg-gray-50 dark:bg-gray-800/70">
                                <th class="border border-gray-200 dark:border-white/10 px-3 py-2 text-left font-semibold text-gray-700 dark:text-gray-200">Điểm trực</th>
                                <th class="border border-gray-200 dark:border-white/10 px-2 py-2 text-center font-semibold text-gray-700 dark:text-gray-200" colspan="4">Đi làm</th>
                                <th class="border border-gray-200 dark:border-white/10 px-2 py-2 text-center font-semibold text-gray-700 dark:text-gray-200">Nghỉ</th>
                                <th class="border border-gray-200 dark:border-white/10 px-2 py-2 text-center font-semibold text-gray-700 dark:text-gray-200">TTL</th>
                            </tr>
                            <tr class="bg-gray-50 dark:bg-gray-800/70 text-[11px] text-gray-500 dark:text-gray-400">
                                <th class="border border-gray-200 dark:border-white/10"></th>
                                <th class="border border-gray-200 dark:border-white/10 px-2 py-1 text-center">TTL</th>
                                <th class="border border-gray-200 dark:border-white/10 px-2 py-1 text-center">X/2</th>
                                <th class="border border-gray-200 dark:border-white/10 px-2 py-1 text-center">Y/2</th>
                                <th class="border border-gray-200 dark:border-white/10 px-2 py-1 text-center">X</th>
                                <th class="border border-gray-200 dark:border-white/10 px-2 py-1 text-center"></th>
                                <th class="border border-gray-200 dark:border-white/10 px-2 py-1 text-center"></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($dutySummary['stations'] as $s)
                                <tr class="hover:bg-gray-50 dark:hover:bg-white/5">
                                    <td class="border border-gray-200 dark:border-white/10 px-3 py-2 font-medium whitespace-nowrap text-gray-900 dark:text-white">{{ $s['label'] }}</td>
                                    <td class="border border-gray-200 dark:border-white/10 px-2 py-2 text-center font-bold text-gray-900 dark:text-white">{{ $s['working_ttl'] }}</td>
                                    <td class="border border-gray-200 dark:border-white/10 px-2 py-2 text-center">{{ $s['morning_half'] }}</td>
                                    <td class="border border-gray-200 dark:border-white/10 px-2 py-2 text-center">{{ $s['night_half'] }}</td>
                                    <td class="border border-gray-200 dark:border-white/10 px-2 py-2 text-center">{{ $s['full'] }}</td>
                                    <td class="border border-gray-200 dark:border-white/10 px-2 py-2 text-center font-semibold text-rose-600 dark:text-rose-400">{{ $s['off'] }}</td>
                                    <td class="border border-gray-200 dark:border-white/10 px-2 py-2 text-center font-bold text-gray-900 dark:text-white">{{ $s['total'] }}</td>
                                </tr>
                            @endforeach
                            <tr class="bg-gray-100 dark:bg-gray-800 font-bold">
                                <td class="border border-gray-200 dark:border-white/10 px-3 py-2 text-gray-900 dark:text-white">Tổng lái xe</td>
                                <td class="border border-gray-200 dark:border-white/10 px-2 py-2 text-center text-gray-900 dark:text-white">{{ $dutySummary['grand']['working_ttl'] }}</td>
                                <td class="border border-gray-200 dark:border-white/10 px-2 py-2 text-center">{{ $dutySummary['grand']['morning_half'] }}</td>
                                <td class="border border-gray-200 dark:border-white/10 px-2 py-2 text-center">{{ $dutySummary['grand']['night_half'] }}</td>
                                <td class="border border-gray-200 dark:border-white/10 px-2 py-2 text-center">{{ $dutySummary['grand']['full'] }}</td>
                                <td class="border border-gray-200 dark:border-white/10 px-2 py-2 text-center text-rose-600 dark:text-rose-400">{{ $dutySummary['grand']['off'] }}</td>
                                <td class="border border-gray-200 dark:border-white/10 px-2 py-2 text-center text-gray-900 dark:text-white">{{ $dutySummary['grand']['total'] }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @else
        {{-- Bảng Kiểm soát tình trạng xe do widget React vẽ; page giữ bộ lọc, modal và action --}}
        <div class="fi-js-widget-bare">
            @livewire(\App\Filament\Widgets\VehicleDispatchTable::class, [
                'searchQuery' => $this->searchQuery,
                'sortBy' => $this->sortBy,
                'sortDirection' => $this->sortDirection,
                'activeOwnerType' => $this->activeTab === 'rent' ? 'rent' : $this->activeOwnerType,
                'activeStation' => $this->activeStation,
                'activeMovementStatus' => $this->activeMovementStatus,
                'dataVersion' => $this->dataVersion,
            ])
        </div>
    @endif

    {{-- Modals khi click vào BSX hoặc Vị trí GPS --}}
    @php
        $tripVehicle = $this->getSelectedVehicleForTrip();
        $gpsVehicle = $this->getSelectedVehicleForGps();
        $timelineTrip = $this->getSelectedTripForTimeline();
    @endphp

    {{-- Modal xem danh sách chuyến xe trong ngày --}}
    <x-filament::modal id="vehicle-trip-modal" width="6xl">
        <x-slot name="heading">
            Danh sách chuyến xe trong ca — {{ $tripVehicle?->plate_number }} ({{ \App\Services\Shift\ShiftScheduleService::getShiftDate()->format('d/m/Y') }})
        </x-slot>

        @if ($tripVehicle)
            <div wire:key="vehicle-trip-modal-content-{{ $tripVehicle->id }}">
                @include('filament.pages.partials.vehicle-trip-modal', [
                    'vehicle' => $tripVehicle,
                    'trips' => $this->getTodayTripsForSelectedVehicle(),
                ])
            </div>
        @else
            <div class="text-sm text-gray-500 italic p-4 text-center">
                Vui lòng chọn xe để xem thông tin chuyến xe.
            </div>
        @endif
    </x-filament::modal>

    {{-- Modal xem GPS --}}
    <x-filament::modal id="vehicle-gps-modal" width="2xl">
        <x-slot name="heading">
            Vị trí xe {{ $gpsVehicle?->plate_number }}
        </x-slot>

        @if ($gpsVehicle)
            <div wire:key="vehicle-gps-modal-content-{{ $gpsVehicle->id }}">
                @include('filament.pages.partials.vehicle-gps-modal', [
                    'vehicle' => $gpsVehicle,
                ])
            </div>
        @endif
    </x-filament::modal>

    {{-- Modal hành trình chuyến hiện tại --}}
    <x-filament::modal id="vehicle-timeline-modal" width="7xl">
        <x-slot name="heading">
            Hành trình — {{ $timelineTrip?->vehicle?->plate_number }}
        </x-slot>

        @if ($timelineTrip)
            <div wire:key="vehicle-timeline-modal-content-{{ $timelineTrip->id }}">
                @include('filament.resources.trips.components.trip-timeline-popup', [
                    'trip' => $timelineTrip,
                ])
            </div>
        @else
            <div class="text-sm text-gray-500 italic p-4 text-center">
                Xe chưa có chuyến đang chạy.
            </div>
        @endif
    </x-filament::modal>

    {{-- Modal gán lại tài xế (Đảo lái) tự tạo, không phụ thuộc Filament table action modals --}}
    @php
        $swapTrip = $this->getSelectedTripForSwap();
        $swapVehicle = $this->getSelectedVehicleForSwap();
        $availableDrivers = $this->getAvailableDriversForSwap();
        $swapHandoverInfo = $this->getSwapHandoverInfo();
    @endphp

    <x-filament::modal id="vehicle-swap-driver-modal" width="xl" icon="heroicon-o-arrow-path" icon-color="warning">
        <x-slot name="heading">
            Gán lại tài xế mới{{ $swapTrip?->trip_code ? ' — '.$swapTrip->trip_code : ($swapVehicle ? ' — '.$swapVehicle->plate_number : '') }}
        </x-slot>

        <x-slot name="description">
            Chuyến đi đang yêu cầu đảo tài xế. Chọn tài xế mới để tiếp tục xử lý chuyến.
        </x-slot>

        @if ($swapTrip)
            <div class="space-y-4 text-sm" wire:key="vehicle-swap-modal-content-{{ $swapTrip->id }}">
                {{-- Thông tin chuyến xe hiện tại --}}
                <div class="rounded-xl bg-gray-50/70 p-3 ring-1 ring-gray-950/5 dark:bg-white/5 dark:ring-white/10 space-y-2 text-xs">
                    <div class="flex items-center justify-between">
                        <div class="flex items-center gap-2">
                            <span class="font-bold text-sm text-gray-900 dark:text-white">{{ $swapVehicle?->plate_number ?? $swapTrip->vehicle?->plate_number }}</span>
                            <x-filament::badge color="danger" size="xs">Đảo lái</x-filament::badge>
                        </div>
                        <span class="text-gray-500 font-mono font-medium">{{ $swapTrip->trip_code }}</span>
                    </div>
                    <div class="grid grid-cols-2 gap-2 pt-1.5 border-t border-gray-200 dark:border-white/10 text-gray-600 dark:text-gray-400">
                        <div>
                            <span>Tài xế hiện tại:</span>
                            <strong class="text-gray-900 dark:text-white block mt-0.5">{{ $swapTrip->driver?->name ?? '—' }}</strong>
                        </div>
                        <div>
                            <span>Mốc Km bàn giao:</span>
                            <strong class="text-amber-600 dark:text-amber-400 block mt-0.5">{{ $swapHandoverInfo }}</strong>
                        </div>
                    </div>
                </div>

                {{-- Cảnh báo nếu chưa có mốc bàn giao --}}
                @if ($swapHandoverInfo === 'Chưa có mốc bàn giao')
                    <div class="rounded-lg border border-amber-300 bg-amber-50 p-2.5 text-xs text-amber-800 dark:border-amber-700 dark:bg-amber-950/60 dark:text-amber-200 flex items-center gap-2">
                        <svg class="w-4 h-4 text-amber-600 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
                        </svg>
                        <span>Tài xế hiện tại cần bấm <strong>"Bàn giao chuyến chưa xong"</strong> trên app để ghi nhận Km bàn giao trước.</span>
                    </div>
                @endif

                {{-- Chọn tài xế mới: Combobox tìm kiếm 1 ô gọn gàng, chuẩn giao diện Filament --}}
                <div
                    class="space-y-1.5"
                    x-data="{
                        open: false,
                        query: '',
                        selectedId: @entangle('swapNewDriverId'),
                        drivers: @js($this->getAvailableDriversListForSwap()),
                        get selectedDriver() {
                            return this.drivers.find(d => d.id == this.selectedId) || null;
                        },
                        get displayQuery() {
                            if (this.open) {
                                return this.query;
                            }
                            if (this.selectedDriver) {
                                return this.selectedDriver.name + (this.selectedDriver.plate ? ' (' + this.selectedDriver.plate + ')' : '') + (this.selectedDriver.phone ? ' · ' + this.selectedDriver.phone : '');
                            }
                            return '';
                        },
                        get filteredDrivers() {
                            if (!this.query || !this.query.trim()) {
                                return this.drivers;
                            }
                            const q = this.query.trim().toLowerCase();
                            return this.drivers.filter(d => 
                                (d.name && d.name.toLowerCase().includes(q)) ||
                                (d.phone && d.phone.toLowerCase().includes(q)) ||
                                (d.plate && d.plate.toLowerCase().includes(q)) ||
                                (d.shift && d.shift.toLowerCase().includes(q))
                            );
                        },
                        onFocus() {
                            this.open = true;
                            this.query = '';
                        },
                        selectDriver(d) {
                            this.selectedId = d.id;
                            this.open = false;
                            this.query = '';
                        },
                        clearSelection() {
                            this.selectedId = null;
                            this.query = '';
                            this.open = false;
                        }
                    }"
                    @click.outside="open = false; query = ''"
                >
                    <label class="block text-xs font-semibold text-gray-700 dark:text-gray-300">
                        Tài xế mới <span class="text-rose-600">*</span>
                    </label>

                    <div class="relative">
                        <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                            <input
                                type="text"
                                class="fi-input block w-full border-none bg-transparent py-1.5 pe-8 ps-0 text-xs text-gray-950 placeholder-gray-400 focus:outline-none focus:ring-0 dark:text-white dark:placeholder-gray-500"
                                :value="displayQuery"
                                @focus="onFocus()"
                                @input="query = $event.target.value; open = true"
                                placeholder="Gõ tên, SĐT hoặc biển số xe để tìm..."
                            />

                            <x-slot name="suffix">
                                <div class="flex items-center gap-1">
                                    <button
                                        type="button"
                                        x-show="selectedId"
                                        @click="clearSelection()"
                                        class="text-gray-400 hover:text-rose-600 p-0.5 transition"
                                        title="Xóa lựa chọn"
                                    >
                                        <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                                        </svg>
                                    </button>
                                    <button
                                        type="button"
                                        @click="open = !open; if(open) onFocus()"
                                        class="text-gray-400 hover:text-gray-600 p-0.5 transition"
                                    >
                                        <svg class="w-3.5 h-3.5 transition-transform duration-200" :class="{ 'rotate-180': open }" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                                        </svg>
                                    </button>
                                </div>
                            </x-slot>
                        </x-filament::input.wrapper>

                        {{-- Dropdown danh sách kết quả tìm kiếm --}}
                        <div
                            x-show="open"
                            x-cloak
                            x-transition:enter="transition ease-out duration-100"
                            x-transition:enter-start="opacity-0 translate-y-1"
                            x-transition:enter-end="opacity-100 translate-y-0"
                            class="absolute left-0 right-0 top-full mt-1 z-50 max-h-56 overflow-y-auto rounded-lg bg-white p-1 shadow-xl ring-1 ring-gray-950/10 dark:bg-gray-900 dark:ring-white/10 text-xs divide-y divide-gray-100 dark:divide-white/5"
                            style="display: none;"
                        >
                            <template x-for="item in filteredDrivers" :key="item.id">
                                <div
                                    @click="selectDriver(item)"
                                    class="flex items-center justify-between px-3 py-2 rounded-md cursor-pointer transition hover:bg-gray-50 dark:hover:bg-white/5"
                                    :class="{ 'bg-primary-50 text-primary-700 font-semibold dark:bg-primary-950/50 dark:text-primary-400': item.id == selectedId }"
                                >
                                    <div class="flex items-center gap-2 truncate">
                                        <span class="font-medium text-gray-900 dark:text-white" x-text="item.name"></span>
                                        <template x-if="item.plate">
                                            <span class="inline-flex items-center rounded px-1.5 py-0.5 text-[10px] font-medium bg-blue-50 text-blue-700 ring-1 ring-inset ring-blue-700/10 dark:bg-blue-900/30 dark:text-blue-300" x-text="item.plate"></span>
                                        </template>
                                        <template x-if="item.phone">
                                            <span class="text-gray-400 font-mono text-[11px]" x-text="item.phone"></span>
                                        </template>
                                        <template x-if="item.shift">
                                            <span class="inline-flex items-center rounded px-1.5 py-0.5 text-[10px] font-medium bg-amber-50 text-amber-700 ring-1 ring-inset ring-amber-700/10 dark:bg-amber-900/30 dark:text-amber-300" x-text="item.shift"></span>
                                        </template>
                                    </div>

                                    <template x-if="item.id == selectedId">
                                        <svg class="w-4 h-4 text-primary-600 shrink-0 ms-2" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7" />
                                        </svg>
                                    </template>
                                </div>
                            </template>

                            <template x-if="filteredDrivers.length === 0">
                                <div class="px-3 py-4 text-center text-gray-400 italic">
                                    Không tìm thấy tài xế nào phù hợp
                                </div>
                            </template>
                        </div>
                    </div>

                    @error('swapNewDriverId')
                        <span class="text-xs text-rose-600 font-medium block">{{ $message }}</span>
                    @enderror
                </div>

                {{-- Lý do đảo lái với viền border chuẩn Filament --}}
                <div class="space-y-1.5">
                    <label for="swapReason" class="block text-xs font-semibold text-gray-700 dark:text-gray-300">
                        Lý do đảo lái <span class="text-rose-600">*</span>
                    </label>
                    <x-filament::input.wrapper prefix-icon="heroicon-m-clipboard-document-list">
                        <x-filament::input.select
                            id="swapReason"
                            wire:model="swapReason"
                        >
                            @foreach (\App\Enums\DriverSwapReason::cases() as $reason)
                                <option value="{{ $reason->value }}">{{ $reason->getLabel() }}</option>
                            @endforeach
                        </x-filament::input.select>
                    </x-filament::input.wrapper>
                </div>
            </div>
        @else
            <div class="text-sm text-gray-500 italic p-4 text-center">
                Không tìm thấy thông tin chuyến xe cần đảo lái.
            </div>
        @endif

        <x-slot name="footer">
            <div class="flex items-center justify-end gap-3 w-full">
                <x-filament::button
                    color="gray"
                    x-on:click="$dispatch('close-modal', { id: 'vehicle-swap-driver-modal' })"
                >
                    Hủy
                </x-filament::button>

                @if ($swapTrip)
                    <x-filament::button
                        color="warning"
                        wire:click="submitDriverSwap"
                        wire:loading.attr="disabled"
                    >
                        <span wire:loading.remove wire:target="submitDriverSwap">Xác nhận gán tài xế</span>
                        <span wire:loading wire:target="submitDriverSwap">Đang xử lý...</span>
                    </x-filament::button>
                @endif
            </div>
        </x-slot>
    </x-filament::modal>

    {{-- Filament Action Modals (cho ReassignDriverAction và ResolveKmReportAction) --}}
    <x-filament-actions::modals />
</x-filament-panels::page>
