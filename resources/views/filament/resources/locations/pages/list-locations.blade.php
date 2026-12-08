<x-filament-panels::page>
    <style>
        html.dark .collapsible-filter-bar {
            background-color: rgb(15 23 42 / 0.75) !important;
            border-color: rgb(30 41 59 / 0.8) !important;
        }
    </style>

    {{-- Sheet chuyển đổi Địa điểm đơn hàng / BDSC --}}
    <div class="inline-flex items-center gap-1 rounded-xl bg-gray-100 p-1 ring-1 ring-gray-950/5 dark:bg-gray-800 dark:ring-white/10 w-fit mb-3">
        <button
            type="button"
            wire:click="switchSheet('orders')"
            @class([
                'inline-flex items-center gap-1.5 rounded-lg px-3.5 py-1.5 text-xs font-semibold transition cursor-pointer',
                'bg-primary-600 text-white shadow-xs' => $locationSheet !== 'bdsc',
                'text-gray-600 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white' => $locationSheet === 'bdsc',
            ])
        >
            <x-filament::icon icon="heroicon-m-map-pin" class="h-4 w-4" />
            <span>Địa điểm đơn hàng</span>
        </button>

        <button
            type="button"
            wire:click="switchSheet('bdsc')"
            @class([
                'inline-flex items-center gap-1.5 rounded-lg px-3.5 py-1.5 text-xs font-semibold transition cursor-pointer',
                'bg-amber-600 text-white shadow-xs' => $locationSheet === 'bdsc',
                'text-gray-600 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white' => $locationSheet !== 'bdsc',
            ])
        >
            <x-filament::icon icon="heroicon-m-wrench-screwdriver" class="h-4 w-4" />
            <span>BDSC</span>
        </button>
    </div>

    @if ($locationSheet !== 'bdsc')
        <div class="collapsible-filter-bar rounded-xl flex flex-col divide-y divide-gray-100 dark:divide-gray-800 p-2 shadow-2xs">
            {{ $this->filtersForm }}
        </div>

        @if ($areaFilter !== 'all')
            <div class="flex items-center gap-2 text-xs text-gray-500 dark:text-gray-400 mt-3">
                <span>Đang lọc:</span>
                <span class="inline-flex items-center gap-1 rounded-full bg-amber-100 px-2.5 py-0.5 font-medium text-amber-800 dark:bg-amber-950/60 dark:text-amber-300 dark:border dark:border-amber-800/50">
                    KV: {{ $areaFilter }}
                    <button wire:click="filterArea('all')" class="ml-0.5 hover:text-red-500 cursor-pointer">&times;</button>
                </span>
            </div>
        @endif
    @endif

    {{ $this->table }}
</x-filament-panels::page>
