<?php

namespace App\Filament\Traits;

use App\Models\Area;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderCharge;
use App\Services\Billing\OrderChargeCalculator;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Đổi khu vực / khách hàng cho nhiều đơn trên Bảng kê: các dòng đang tích (orderIds)
 * hoặc mọi đơn khớp bộ lọc hiện tại (allFiltered).
 */
trait BulkUpdatesTripOrders
{
    public function bulkUpdateAreaAction(): Action
    {
        return $this->bulkOrderAction('bulkUpdateArea')
            ->modalHeading('Đổi khu vực hàng loạt')
            ->modalSubmitActionLabel('Lưu khu vực')
            ->schema([
                Hidden::make('order_ids'),
                TextEntry::make('selected_areas')
                    ->label('Khu vực hiện tại')
                    ->state(fn (Get $get): string => $this->describeOrders(
                        $get('order_ids') ?? [],
                        'area',
                        fn (Order $order): ?string => $order->area === null ? null : self::areaLabel($order->area),
                    )),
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

                $updated = $this->updateEachOrder($orderIds, 'area_id', $area->id, function (Order $order) use ($area): bool {
                    return $order->update(['area_id' => $area->id]);
                });

                $unchanged = count($orderIds) - $updated;
                $this->finishBulkUpdate(
                    "Đã đổi khu vực cho {$updated} đơn sang ".self::areaLabel($area),
                    $unchanged > 0 ? ["{$unchanged} đơn đã ở khu vực này nên giữ nguyên."] : [],
                );
            });
    }

    public function bulkUpdateCustomerAction(): Action
    {
        return $this->bulkOrderAction('bulkUpdateCustomer')
            ->modalHeading('Đổi khách hàng hàng loạt')
            ->modalSubmitActionLabel('Lưu khách hàng')
            ->schema([
                Hidden::make('order_ids'),
                TextEntry::make('selected_customers')
                    ->label('Khách hàng hiện tại')
                    ->state(fn (Get $get): string => $this->describeOrders(
                        $get('order_ids') ?? [],
                        'customer',
                        fn (Order $order): ?string => $order->customer?->code ?: $order->customer?->name,
                    )),
                Select::make('customer_id')
                    ->label('Khách hàng mới')
                    ->options(fn (): array => Customer::query()
                        ->where('is_active', true)
                        ->orderBy('code')
                        ->get(['id', 'code', 'name'])
                        ->mapWithKeys(fn (Customer $customer): array => [$customer->id => "{$customer->code} - {$customer->name}"])
                        ->all())
                    ->helperText('Đơn hàng ngoài được tính lại cước theo bảng giá của khách mới; khách mới chưa có giá cho tuyến đó thì đơn thành "Chưa có giá". Đơn đã khoá bảng kê được giữ nguyên.')
                    ->searchable()
                    ->required(),
            ])
            ->action(function (array $data): void {
                $customer = Customer::query()->where('is_active', true)->findOrFail($data['customer_id']);
                $orderIds = array_map('intval', $data['order_ids'] ?? []);
                $canEditCharges = auth()->user()?->can('Update:TripCharge') ?? false;
                $calculator = app(OrderChargeCalculator::class);
                $locked = $forbidden = $missingPrice = 0;

                $updated = $this->updateEachOrder($orderIds, 'customer_id', $customer->id, function (Order $order) use ($customer, $canEditCharges, $calculator, &$locked, &$forbidden, &$missingPrice): bool {
                    $charge = $order->isExternal() ? $order->charge : null;

                    if ($charge?->isLocked()) {
                        $locked++;

                        return false;
                    }

                    // Đổi khách của hàng ngoài là đổi tiền cước, nên cần thêm quyền sửa cước.
                    if ($order->isExternal() && ! $canEditCharges) {
                        $forbidden++;

                        return false;
                    }

                    $order->update(['customer_id' => $customer->id]);

                    if ($charge !== null) {
                        $missingPrice += $this->moveChargeToCustomer($order, $charge, $customer, $calculator)->base_price === null ? 1 : 0;
                    }

                    return true;
                });

                $unchanged = count($orderIds) - $updated - $locked - $forbidden;
                $this->finishBulkUpdate("Đã đổi {$updated} đơn sang khách hàng {$customer->code}", array_filter([
                    $missingPrice > 0 ? "{$missingPrice} đơn chưa có giá theo khách mới, cần bổ sung bảng giá." : null,
                    $locked > 0 ? "{$locked} đơn đã khoá bảng kê nên giữ nguyên." : null,
                    $forbidden > 0 ? "{$forbidden} đơn hàng ngoài giữ nguyên vì bạn không có quyền sửa cước." : null,
                    $unchanged > 0 ? "{$unchanged} đơn đã là khách này nên giữ nguyên." : null,
                ]), hasWarning: $missingPrice + $locked + $forbidden > 0);
            });
    }

    private function bulkOrderAction(string $name): Action
    {
        return Action::make($name)
            // Cùng quyền với menu Đơn hàng (Shield: Update:Order).
            ->authorize(fn (): bool => auth()->user()?->can('Update:Order') ?? false)
            ->modalWidth(Width::Large)
            // Chốt danh sách đơn lúc mở cửa sổ, để số đơn được sửa đúng bằng số đã hiện ra.
            ->fillForm(fn (array $arguments): array => [
                'order_ids' => ($arguments['allFiltered'] ?? false)
                    ? $this->getAllRows()->pluck('order_id')->filter()->unique()->values()->all()
                    : array_values(array_unique(array_map('intval', $arguments['orderIds'] ?? []))),
            ]);
    }

    /**
     * Gọi $update cho từng đơn có $column khác giá trị mới, trả về số đơn đã đổi.
     * Lưu từng đơn (không update một câu SQL) để nhật ký thay đổi ghi lại ai đổi, từ giá trị nào.
     *
     * @param  list<int>  $orderIds
     * @param  Closure(Order): bool  $update
     */
    private function updateEachOrder(array $orderIds, string $column, int $newValue, Closure $update): int
    {
        return DB::transaction(function () use ($orderIds, $column, $newValue, $update): int {
            $updated = 0;

            foreach (array_chunk($orderIds, 500) as $chunk) {
                $orders = Order::query()
                    ->with('charge')
                    ->whereKey($chunk)
                    ->where(fn ($query) => $query->whereNull($column)->orWhere($column, '!=', $newValue))
                    ->get();

                foreach ($orders as $order) {
                    $updated += $update($order) ? 1 : 0;
                }
            }

            return $updated;
        });
    }

    /**
     * Chuyển dòng cước sang khách mới rồi tra lại giá. % dầu / % huỷ chuyến chỉ lấy theo khách mới
     * khi đang bằng mức của khách cũ; đã sửa tay thì giữ.
     */
    private function moveChargeToCustomer(Order $order, OrderCharge $charge, Customer $customer, OrderChargeCalculator $calculator): OrderCharge
    {
        $previous = $charge->customer_id === null ? null : Customer::query()->find($charge->customer_id);
        $charge->customer_id = $customer->id;

        foreach (['fuel_adjustment_percent', 'cancel_trip_percent'] as $percent) {
            if ((float) $charge->{$percent} === (float) $previous?->{$percent}) {
                $charge->{$percent} = (float) $customer->{$percent};
            }
        }

        return $calculator->calculate($order, $charge);
    }

    /**
     * @param  array<int, string>  $notes
     */
    private function finishBulkUpdate(string $title, array $notes, bool $hasWarning = false): void
    {
        $this->clearBaseRowsCache();
        $this->bumpDataVersion();
        $this->dispatch('trip-statistics-selection-saved');

        Notification::make()
            ->title($title)
            ->body($notes === [] ? null : implode(' ', $notes))
            ->status($hasWarning ? 'warning' : 'success')
            ->persistent($hasWarning)
            ->send();
    }

    /**
     * Tóm tắt "1.009 đơn: ASG 992, NBA 17" cho cửa sổ đổi hàng loạt.
     *
     * @param  list<int>  $orderIds
     * @param  Closure(Order): ?string  $label
     */
    private function describeOrders(array $orderIds, string $relation, Closure $label): string
    {
        $counts = collect($orderIds)
            ->chunk(500)
            ->flatMap(fn (Collection $chunk): Collection => Order::query()->with($relation)->whereKey($chunk->all())->get(['id', "{$relation}_id"]))
            ->countBy(fn (Order $order): string => $label($order) ?? 'Chưa có')
            ->sortDesc();

        return number_format($counts->sum(), 0, ',', '.').' đơn: '
            .$counts->map(fn (int $count, string $name): string => "{$name} {$count}")->implode(', ');
    }

    private static function areaLabel(Area $area): string
    {
        return $area->code === 'PROVINCE' ? 'Điểm khác' : (string) ($area->code ?: $area->name);
    }
}
