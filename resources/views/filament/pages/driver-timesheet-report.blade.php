<x-filament-panels::page>
    @php
        $sheet = $this->sheet();
        $cellClasses = [
            'full' => 'bg-sky-100 text-sky-800 dark:bg-sky-500/20 dark:text-sky-300',
            'morning_half' => 'bg-amber-100 text-amber-800 dark:bg-amber-500/20 dark:text-amber-300',
            'night_half' => 'bg-indigo-100 text-indigo-800 dark:bg-indigo-500/20 dark:text-indigo-300',
        ];
        $totalRows = ['full' => 'Tổng X', 'morning_half' => 'Tổng X/2', 'night_half' => 'Tổng Y/2'];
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
            Tách công theo giờ vào/ra ca thực tế · Khung ngày 08:00–20:00 (X/2), khung đêm 20:00–08:00 (Y/2), làm đủ cả hai khung là X
        </p>
    </div>

    <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-900">
        <table class="w-full border-collapse text-xs">
            <thead>
                <tr class="bg-gray-50 dark:bg-gray-800">
                    <th class="sticky left-0 z-10 min-w-48 border border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold dark:border-gray-700 dark:bg-gray-800">Lái xe</th>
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
                        <td class="sticky left-0 z-10 border border-gray-200 bg-white px-3 py-1.5 font-medium dark:border-gray-700 dark:bg-gray-900">
                            {{ $row['driver']->name }}
                            <span class="text-gray-400">{{ $row['driver']->station?->value }}</span>
                        </td>
                        @foreach ($sheet['days'] as $day)
                            @php $type = $row['cells'][$day->toDateString()] ?? null; @endphp
                            <td class="border border-gray-200 px-1 py-1.5 text-center font-semibold dark:border-gray-700 {{ $type ? $cellClasses[\App\Services\Shift\DriverTimesheetService::totalKey($type)] : '' }}">{{ $type ? \App\Services\Shift\DriverTimesheetService::label($type) : '' }}</td>
                        @endforeach
                        <td class="border border-gray-200 px-2 py-1.5 text-center font-bold dark:border-gray-700">
                            {{ rtrim(rtrim(number_format($row['total'], 1, ',', ''), '0'), ',') }}
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ count($sheet['days']) + 2 }}" class="px-3 py-6 text-center text-gray-500">Không có lái xe nào.</td>
                    </tr>
                @endforelse
            </tbody>
            <tfoot>
                @foreach ($totalRows as $key => $label)
                    <tr class="bg-gray-50 font-semibold dark:bg-gray-800">
                        <td class="sticky left-0 z-10 border border-gray-200 bg-gray-50 px-3 py-1.5 dark:border-gray-700 dark:bg-gray-800">{{ $label }}</td>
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
</x-filament-panels::page>
