<x-filament-panels::page>
    @php
        [$selectedYear, $selectedMonth] = array_map('intval', explode('-', $this->selectedMonth()));
        $selectClass = 'rounded-lg border-gray-300 py-1.5 text-sm shadow-sm dark:border-gray-600 dark:bg-gray-800';
    @endphp

    <div class="flex items-center gap-2 text-sm font-medium text-gray-700 dark:text-gray-300">
        <label for="km-cycle-month">Tháng</label>
        <select
            id="km-cycle-month"
            wire:key="km-cycle-month-{{ $selectedYear }}-{{ $selectedMonth }}"
            wire:change="selectPeriod($event.target.value, {{ $selectedYear }})"
            class="{{ $selectClass }}"
        >
            @foreach (range(1, 12) as $m)
                <option value="{{ $m }}" @selected($m === $selectedMonth)>Tháng {{ $m }}</option>
            @endforeach
        </select>
        <label for="km-cycle-year">Năm</label>
        <select
            id="km-cycle-year"
            wire:key="km-cycle-year-{{ $selectedYear }}-{{ $selectedMonth }}"
            wire:change="selectPeriod({{ $selectedMonth }}, $event.target.value)"
            class="{{ $selectClass }}"
        >
            @foreach ($this->yearOptions() as $y)
                <option value="{{ $y }}" @selected($y === $selectedYear)>{{ $y }}</option>
            @endforeach
        </select>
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
