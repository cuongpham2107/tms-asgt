@php
    $rows = collect($preview['rows'] ?? []);
    $counts = $rows->countBy('status');
    $hasErrors = ($counts['error'] ?? 0) > 0;
    $statuses = [
        'new' => [$newLabel ?? 'Sẽ tạo', 'success'],
        'skipped' => ['Bỏ qua', 'gray'],
        'error' => ['Lỗi', 'danger'],
    ];
    $columns ??= [
        'service' => 'Loại hình',
        'plate' => 'BSX',
        'journey' => 'Hành trình',
        'loading_at' => 'Đóng hàng (A)',
        'departed_at' => 'Xe chạy (B)',
        'arrived_at' => 'Đến (C)',
        'unloaded_at' => 'Hạ hàng (D)',
        'customer' => 'Khách hàng',
        'owner' => 'Quản lý xe',
        'cargo' => 'Loại hàng',
        'tonnage' => 'Trọng tải',
        'area' => 'Khu vực',
    ];
@endphp

@if ($preview === null)
    <p class="text-sm text-gray-500 dark:text-gray-400">Chưa chọn file.</p>
@elseif ($preview['error'] !== null)
    <p role="alert" class="rounded-lg bg-red-50 p-3 text-sm text-red-800 dark:bg-red-950 dark:text-red-200">{{ $preview['error'] }}</p>
@else
    <div class="space-y-3">
        <div class="flex flex-wrap items-center gap-2 text-sm">
            @foreach ($statuses as $status => [$label, $color])
                <x-filament::badge :color="$color">{{ $label }}: {{ $counts[$status] ?? 0 }}</x-filament::badge>
            @endforeach
            <span class="text-gray-600 dark:text-gray-400">
                {{ $hasErrors ? 'File còn dòng lỗi nên chưa lưu được. Sửa file rồi quay lại chọn file mới.' : 'Chưa lưu gì. Kiểm tra bảng dưới rồi bấm Lưu.' }}
            </span>
        </div>

        <div class="max-h-[60vh] overflow-auto rounded-lg ring-1 ring-gray-950/10 dark:ring-white/10">
            <table class="w-full whitespace-nowrap text-left text-xs">
                <thead class="sticky top-0 bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-200">
                    <tr>
                        <th scope="col" class="px-3 py-2">Dòng</th>
                        <th scope="col" class="px-3 py-2">Kết quả</th>
                        <th scope="col" class="px-3 py-2">Ghi chú kiểm tra</th>
                        @foreach ($columns as $label)
                            <th scope="col" class="px-3 py-2">{{ $label }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                    {{-- Dòng lỗi lên trước để thấy ngay --}}
                    @foreach ($rows->sortBy(fn (array $row): int => $row['status'] === 'error' ? 0 : 1) as $row)
                        <tr @class([
                            'bg-red-50 dark:bg-red-950/40' => $row['status'] === 'error',
                            'text-gray-400 dark:text-gray-500' => $row['status'] === 'skipped',
                        ])>
                            <td class="px-3 py-2 font-mono">{{ $row['line'] }}</td>
                            <td class="min-w-24 px-3 py-2">
                                <x-filament::badge size="sm" :color="$statuses[$row['status']][1]">{{ $statuses[$row['status']][0] }}</x-filament::badge>
                            </td>
                            <td @class([
                                'min-w-64 whitespace-normal px-3 py-2',
                                'text-red-700 dark:text-red-300' => $row['status'] === 'error',
                                'text-amber-700 dark:text-amber-400' => $row['status'] === 'new',
                            ])>{{ implode('; ', $row['messages']) ?: '—' }}</td>
                            @foreach ($columns as $field => $label)
                                <td class="px-3 py-2">{{ $row['cells'][$field] !== '' ? $row['cells'][$field] : '—' }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endif
