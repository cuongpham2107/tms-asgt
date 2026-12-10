<x-filament-panels::page>
    @php
        $sheet = $this->sheet;
        $cellClasses = [
            'full' => 'bg-sky-100 text-sky-800 dark:bg-sky-500/20 dark:text-sky-300',
            'morning_half' => 'bg-amber-100 text-amber-800 dark:bg-amber-500/20 dark:text-amber-300',
            'night_half' => 'bg-indigo-100 text-indigo-800 dark:bg-indigo-500/20 dark:text-indigo-300',
            'day' => 'bg-emerald-50 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
            'night' => 'bg-violet-50 text-violet-800 dark:bg-violet-500/15 dark:text-violet-300',
        ];
        $totalRows = [
            'full' => 'Tổng X',
            'morning_half' => 'Tổng X/2',
            'night_half' => 'Tổng Y/2',
            'day' => 'Tổng làm ca ngày (X + X/2)',
            'night' => 'Tổng làm ca đêm (X + Y/2)',
        ];
        $service = \App\Services\Shift\DriverTimesheetService::class;
        $hours = fn (float $value): string => $value > 0 ? rtrim(rtrim(number_format($value, 1, ',', ''), '0'), ',').'h' : '–';
    @endphp

    <div class="flex flex-wrap items-center gap-3">
        @php
            [$selectedYear, $selectedMonth] = array_map('intval', explode('-', $month));
            $selectClass = 'rounded-lg border-gray-300 py-1.5 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-800';
        @endphp
        <div class="flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
            <label for="timesheet-month">Tháng</label>
            <select
                id="timesheet-month"
                wire:change="selectPeriod($event.target.value, {{ $selectedYear }})"
                class="{{ $selectClass }}"
            >
                @foreach (range(1, 12) as $m)
                    <option value="{{ $m }}" @selected($m === $selectedMonth)>Tháng {{ $m }}</option>
                @endforeach
            </select>
            <label for="timesheet-year">Năm</label>
            <select
                id="timesheet-year"
                wire:change="selectPeriod({{ $selectedMonth }}, $event.target.value)"
                class="{{ $selectClass }}"
            >
                @foreach ($this->yearOptions() as $y)
                    <option value="{{ $y }}" @selected($y === $selectedYear)>{{ $y }}</option>
                @endforeach
            </select>
        </div>

        <div class="flex items-center gap-2">
            @foreach (['all' => 'Tất cả'] + collect(\App\Enums\OnDutyLocation::cases())->mapWithKeys(fn ($s) => [$s->value => $s->getLabel()])->all() as $value => $label)
                <button
                    type="button"
                    wire:click="filterStation('{{ $value }}')"
                    @class([
                        'rounded-full border px-3 py-1.5 text-xs font-semibold transition',
                        'border-transparent bg-[#008fd5] text-white shadow-sm' => $station === $value,
                        'border-gray-200 bg-white text-gray-600 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-400' => $station !== $value,
                    ])
                >{{ $label }}</button>
            @endforeach
        </div>

        <x-filament::button
            wire:click="exportExcel"
            icon="heroicon-o-arrow-down-tray"
            color="success"
            size="sm"
        >
            Xuất Excel
        </x-filament::button>

        <p class="ml-auto text-xs text-gray-500 dark:text-gray-400">
            Tách công theo giờ vào/ra thực tế · Đủ {{ \App\Services\Shift\DriverTimesheetService::MIN_HALF_HOURS }} tiếng trong khung 08:00–20:00 là X/2, trong khung 20:00–08:00 là Y/2, cả hai là X ·
            <span class="font-semibold text-rose-600">!</span> thiếu giờ, không tính công ·
            <span class="inline-block h-1.5 w-1.5 rounded-full bg-rose-500 align-middle"></span> khác ca chọn trên app
        </p>
    </div>

    <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-900">
        <table class="w-full border-collapse text-xs">
            <thead>
                <tr class="bg-gray-50 dark:bg-gray-800">
                    <th class="sticky left-0 z-20 w-24 min-w-24 border border-gray-200 bg-gray-50 px-2 py-2 text-left font-semibold dark:border-gray-700 dark:bg-gray-800">Mã NV</th>
                    <th class="sticky left-24 z-20 min-w-44 border border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold dark:border-gray-700 dark:bg-gray-800">Họ và tên</th>
                    @foreach ($sheet['days'] as $day)
                        <th @class([
                            'min-w-9 border border-gray-200 px-1 py-2 text-center font-semibold dark:border-gray-700',
                            'text-rose-600' => $day->isSunday(),
                        ])>
                            {{ $day->format('d') }}
                            <div class="font-normal text-gray-400">{{ ['CN', 'T2', 'T3', 'T4', 'T5', 'T6', 'T7'][$day->dayOfWeek] }}</div>
                        </th>
                    @endforeach
                    <th class="min-w-14 border border-gray-200 px-2 py-2 text-center font-semibold dark:border-gray-700">Tổng công</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($sheet['rows'] as $row)
                    <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/50">
                        <td class="sticky left-0 z-10 w-24 min-w-24 border border-gray-200 bg-white px-2 py-1.5 font-mono text-gray-600 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-400">
                            {{ $row['driver']->employee_code ?: '—' }}
                        </td>
                        <td class="sticky left-24 z-10 border border-gray-200 bg-white px-3 py-1.5 font-medium dark:border-gray-700 dark:bg-gray-900">
                            {{ $row['driver']->name }}
                            <span class="text-gray-400">{{ $row['driver']->station?->value }}</span>
                        </td>
                        @foreach ($sheet['days'] as $day)
                            @php
                                $date = $day->toDateString();
                                $type = $row['cells'][$date] ?? null;
                                $isShort = isset($row['short'][$date]);
                                $isMismatch = isset($row['mismatch'][$date]);
                                $isFocused = $logDriverId === $row['driver']->id && $logDate === $date;
                            @endphp
                            <td
                                @if ($type || $isShort)
                                    wire:click="focusCell({{ $row['driver']->id }}, '{{ $date }}')"
                                    title="{{ $isShort ? 'Thiếu giờ, không tính công. Bấm để xem giờ chấm vào/ra' : ($isMismatch ? 'Khác ca chọn trên app. Bấm để xem giờ chấm vào/ra' : 'Xem giờ chấm vào/ra') }}"
                                @endif
                                @class([
                                    'relative border border-gray-200 px-1 py-1.5 text-center font-semibold dark:border-gray-700',
                                    $type ? $cellClasses[$service::totalKey($type)].' cursor-pointer hover:brightness-95' : '',
                                    'cursor-pointer bg-rose-100 text-rose-700 hover:brightness-95 dark:bg-rose-500/20 dark:text-rose-300' => $isShort,
                                    'ring-2 ring-inset ring-[#008fd5]' => $isFocused,
                                ])
                            >
                                {{ $type ? $service::label($type) : ($isShort ? '!' : '') }}
                                @if ($isMismatch)
                                    <span class="absolute right-0.5 top-0.5 h-1.5 w-1.5 rounded-full bg-rose-500" aria-label="Khác ca chọn trên app"></span>
                                @endif
                            </td>
                        @endforeach
                        <td class="border border-gray-200 px-2 py-1.5 text-center font-bold dark:border-gray-700">
                            {{ rtrim(rtrim(number_format($row['total'], 1, ',', ''), '0'), ',') }}
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ count($sheet['days']) + 3 }}" class="px-3 py-6 text-center text-gray-500">Không có lái xe nào.</td>
                    </tr>
                @endforelse
            </tbody>
            <tfoot>
                @foreach ($totalRows as $key => $label)
                    <tr @class([
                        'bg-gray-50 font-semibold dark:bg-gray-800',
                        'border-t-2 border-gray-300 dark:border-gray-600' => $key === 'day',
                    ])>
                        <td colspan="2" class="sticky left-0 z-10 border border-gray-200 bg-gray-50 px-3 py-1.5 dark:border-gray-700 dark:bg-gray-800">{{ $label }}</td>
                        @foreach ($sheet['days'] as $day)
                            @php $count = $sheet['totals'][$day->toDateString()][$key]; @endphp
                            <td @class([
                                'border border-gray-200 px-1 py-1.5 text-center dark:border-gray-700',
                                $cellClasses[$key] => $count > 0,
                                'text-gray-300 dark:text-gray-600' => $count === 0,
                            ])>{{ $count }}</td>
                        @endforeach
                        <td class="border border-gray-200 px-2 py-1.5 text-center dark:border-gray-700">
                            {{ array_sum(array_column($sheet['totals'], $key)) }}
                        </td>
                    </tr>
                @endforeach
            </tfoot>
        </table>
    </div>

    @php
        $logs = $this->logsPage();
        $focusedDriver = $logDriverId ? collect($sheet['rows'])->firstWhere('driver.id', $logDriverId)['driver'] ?? null : null;
    @endphp
    <section aria-labelledby="timesheet-logs-heading" class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-900">
        <div class="flex flex-wrap items-center gap-3 border-b border-gray-200 px-4 py-3 dark:border-gray-700">
            <h3 id="timesheet-logs-heading" class="text-sm font-semibold text-gray-900 dark:text-white">Dữ liệu chấm vào/ra</h3>
            <span class="text-xs text-gray-500 dark:text-gray-400">
                Giờ lái xe bấm vào/ra ca trên app · {{ $logs->total() }} ca
                @if ($focusedDriver || $logDate)
                    · đang lọc: {{ $focusedDriver?->name }}{{ $logDate ? ' ngày '.\Carbon\Carbon::parse($logDate)->format('d/m') : '' }}
                @endif
            </span>
            <div class="ml-auto flex items-center gap-2">
                <input
                    type="search"
                    wire:model.live.debounce.400ms="logSearch"
                    placeholder="Tìm mã NV hoặc tên…"
                    aria-label="Tìm mã nhân viên hoặc tên"
                    class="rounded-lg border-gray-300 py-1.5 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-800"
                >
                @if ($logDriverId || $logDate || $logSearch !== '')
                    <x-filament::button color="gray" size="sm" wire:click="clearLogFilter">Bỏ lọc</x-filament::button>
                @endif
            </div>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full border-collapse text-xs">
                <thead>
                    <tr class="bg-gray-50 text-left dark:bg-gray-800">
                        @foreach (['Mã NV', 'Họ và tên', 'Ngày công', 'Giờ vào', 'Giờ ra', 'Giờ ca ngày', 'Giờ ca đêm', 'Ca chọn trên app', 'Công tính ra', 'Xe'] as $heading)
                            <th class="border-b border-gray-200 px-3 py-2 font-semibold dark:border-gray-700">{{ $heading }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse ($logs as $log)
                        <tr @class([
                            'border-b border-gray-100 dark:border-gray-800',
                            'bg-rose-50 dark:bg-rose-500/10' => $log['mismatch'],
                        ])>
                            <td class="px-3 py-1.5 font-mono text-gray-600 dark:text-gray-400">{{ $log['driver']->employee_code ?: '—' }}</td>
                            <td class="px-3 py-1.5 font-medium">{{ $log['driver']->name }}</td>
                            <td class="px-3 py-1.5">{{ \Carbon\Carbon::parse($log['date'])->format('d/m/Y') }}</td>
                            <td class="px-3 py-1.5 tabular-nums">{{ $log['start']->format('H:i d/m') }}</td>
                            <td class="px-3 py-1.5 tabular-nums">
                                @if ($log['end'])
                                    {{ $log['end']->format('H:i d/m') }}
                                @else
                                    <x-filament::badge color="success" size="sm">Đang trong ca</x-filament::badge>
                                @endif
                            </td>
                            <td class="px-3 py-1.5 tabular-nums">{{ $hours($log['day_hours']) }}</td>
                            <td class="px-3 py-1.5 tabular-nums">{{ $hours($log['night_hours']) }}</td>
                            <td class="px-3 py-1.5">{{ $log['picked'] ? $service::label($log['picked']) : '—' }}</td>
                            <td @class(['px-3 py-1.5 font-semibold', 'text-rose-700 dark:text-rose-300' => $log['mismatch']])>
                                @if ($log['type'])
                                    {{ $service::label($log['type']) }}
                                    @if ($log['mismatch'])
                                        <span class="font-normal">(lệch ca chọn)</span>
                                    @endif
                                @else
                                    Thiếu giờ, không tính công
                                @endif
                            </td>
                            <td class="px-3 py-1.5">{{ $log['plate'] ?? '—' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="10" class="px-3 py-6 text-center text-gray-500">Không có ca nào.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($logs->hasPages())
            <div class="border-t border-gray-200 px-4 py-3 dark:border-gray-700">
                <x-filament::pagination :paginator="$logs" />
            </div>
        @endif
    </section>
</x-filament-panels::page>
