<x-filament-panels::page>
    @php
        [$selectedYear, $selectedMonth] = array_map('intval', explode('-', $this->selectedMonth()));
    @endphp

    <div class="flex flex-wrap items-center gap-3">
        <x-filament::input.wrapper prefix="Tháng" prefix-icon="heroicon-m-calendar-days">
            <x-filament::input.select
                aria-label="Tháng"
                id="km-cycle-month"
                wire:key="km-cycle-month-{{ $selectedYear }}-{{ $selectedMonth }}"
                wire:change="selectPeriod($event.target.value, {{ $selectedYear }})"
            >
                @foreach (range(1, 12) as $m)
                    <option value="{{ $m }}" @selected($m === $selectedMonth)>{{ $m }}</option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>

        <x-filament::input.wrapper prefix="Năm">
            <x-filament::input.select
                aria-label="Năm"
                id="km-cycle-year"
                wire:key="km-cycle-year-{{ $selectedYear }}-{{ $selectedMonth }}"
                wire:change="selectPeriod({{ $selectedMonth }}, $event.target.value)"
            >
                @foreach ($this->yearOptions() as $y)
                    <option value="{{ $y }}" @selected($y === $selectedYear)>{{ $y }}</option>
                @endforeach
            </x-filament::input.select>
        </x-filament::input.wrapper>
    </div>

    <p class="text-sm text-gray-500 dark:text-gray-400">
        Số liệu được lưu cố định lúc job chốt km chạy (12:00 ngày 23), cùng công thức cột KM over trên bảng điều xe:
        km cuối kỳ là km đầu kỳ mới; xe đang chạy chuyến lúc chốt lấy km bắt đầu của chuyến đó, nên cả chuyến được tính sang kỳ sau.
        "Km theo mốc chuyến" tính từ số đồng hồ lái xe nhập trong kỳ, dùng để đối chiếu.
        Sau khi chốt với kế toán, dùng "Import km đầu kỳ" để sửa km đầu kỳ của từng tháng; km cuối kỳ trước được sửa theo.
        Km vượt = km đã chạy trừ "Km định mức" của xe. Sửa định mức ở kỳ đang chạy thì các kỳ sau dùng theo, sửa ở kỳ cũ chỉ đổi kỳ đó.
    </p>

    {{ $this->table }}
</x-filament-panels::page>
