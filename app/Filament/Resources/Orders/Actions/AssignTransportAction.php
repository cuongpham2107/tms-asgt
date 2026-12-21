<?php

namespace App\Filament\Resources\Orders\Actions;

use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Filament\Forms\Components\DriverPicker;
use App\Filament\Forms\Components\VehiclePicker;
use App\Filament\Resources\Orders\Actions\Concerns\CreatesOrderTransportCards;
use App\Filament\Resources\Orders\Schemas\OrderForm;
use App\Models\FreightRate;
use App\Models\Order;
use App\Services\Notification\DriverNotificationService;
use App\Services\Order\OrderDispatchService;
use Filament\Actions\Action;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Throwable;

class AssignTransportAction extends CreatesOrderTransportCards
{
    public static function make(): Action
    {
        return Action::make('assign_transport')
            ->label('Gán lái, xe')
            ->icon('heroicon-o-truck')
            ->color('primary')
            ->button()
            ->size('xs')
            ->authorize(fn (Order $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->hidden(fn (Order $record): bool => ! $record->status->canAssign())
            ->modal()
            ->modalHeading('Gán lái, xe')
            ->modalDescription('Chọn phương tiện cho đơn hàng này. Lái xe sẽ tự động gán theo xe.')
            ->modalWidth(Width::MaxContent)
            ->stickyModalFooter()
            ->schema([
                Placeholder::make('pickup_location_warning')
                    ->label('')
                    ->content(new HtmlString('<div class="p-3 bg-amber-50 border border-amber-200 text-amber-800 dark:bg-amber-950 dark:border-amber-800 dark:text-amber-300 rounded-lg text-sm flex items-center gap-2 mb-2">⚠️ <strong>Cảnh báo:</strong> Đơn hàng này chưa có điểm nhận hàng. Vui lòng chọn điểm nhận hàng trước khi gán chuyến!</div>'))
                    ->visible(fn (Order $record): bool => self::isMissingPickupLocation($record)),

                Select::make('pickup_location_id')
                    ->label('Điểm nhận hàng')
                    ->options(fn (): array => self::getLocationOptions())
                    ->searchable()
                    ->native(false)
                    ->default(fn (Order $record) => $record->pickup_location_id)
                    ->required(fn (Order $record): bool => self::isMissingPickupLocation($record))
                    ->visible(fn (Order $record): bool => self::isMissingPickupLocation($record)),

                Placeholder::make('chargeable_weight_warning')
                    ->label('')
                    ->content(new HtmlString('<div class="p-3 bg-amber-50 border border-amber-200 text-amber-800 dark:bg-amber-950 dark:border-amber-800 dark:text-amber-300 rounded-lg text-sm flex items-center gap-2 mb-2">⚠️ <strong>Cảnh báo:</strong> Đơn hàng ngoài này chưa có trọng tải tính cước. Vui lòng nhập trước khi gán chuyến!</div>'))
                    ->visible(fn (Order $record): bool => $record->type === OrderType::External && ($record->chargeable_weight === null || $record->chargeable_weight === '')),

                OrderForm::chargeableWeightSelect()
                    ->label('Trọng tải tính cước')
                    ->default(static function (Order $record): ?string {
                        $key = FreightRate::tonnageKey($record->chargeable_weight);

                        return array_key_exists($key, OrderForm::CHARGEABLE_WEIGHT_OPTIONS) ? $key : null;
                    })
                    ->required(fn (Order $record): bool => $record->type === OrderType::External)
                    ->visible(fn (Order $record): bool => $record->type === OrderType::External),

                Grid::make(2)
                    ->schema([
                        VehiclePicker::make('vehicle_id')
                            ->label('Phương tiện')
                            ->live()
                            ->afterStateUpdated(fn (Set $set, $state) => self::handleVehicleStateUpdated($set, $state))
                            ->cards(fn (Order $record): array => self::resolveVehicleCards(
                                self::normalizeDecimal($record->total_weight ?? 0),
                                null,
                                null,
                            ))
                            ->searchPlaceholder('Tìm biển số, loại xe...')
                            ->required(),

                        DriverPicker::make('driver_id')
                            ->label('Lái xe')
                            ->live()
                            ->afterStateUpdated(fn (Set $set, $state) => self::handleDriverStateUpdated($set, $state))
                            ->cards(fn (): array => self::resolveDriverCards())
                            ->searchPlaceholder('Tìm tên, email...')
                            ->required(fn (Get $get): bool => self::isDriverRequiredForVehicle($get('vehicle_id')))
                            ->validationMessages([
                                'required' => 'Vui lòng chọn lái xe cho phương tiện này.',
                            ]),
                    ]),
            ])
            ->modalSubmitAction(fn (Action $action): Action => $action->label('Gán và Gửi')->icon('heroicon-o-paper-airplane'))
            ->action(function (Order $record, array $data): void {
                self::createTripForOrder($record, $data, OrderStatus::Sent);
            });
    }

    private static function isMissingPickupLocation(Order $record): bool
    {
        return $record->pickup_location_id === null && blank($record->pickup_address);
    }

    private static function createTripForOrder(Order $record, array $data, OrderStatus $orderStatus): void
    {
        if (self::isMissingPickupLocation($record) && blank($data['pickup_location_id'] ?? null)) {
            Notification::make()
                ->title('Chưa chọn điểm nhận hàng')
                ->body('Đơn hàng bắt buộc phải có điểm nhận hàng trước khi gán xe.')
                ->danger()
                ->send();

            return;
        }

        if ($record->type === OrderType::External) {
            $weight = $data['chargeable_weight'] ?? $record->chargeable_weight;
            if (blank($weight)) {
                Notification::make()
                    ->title('Chưa nhập trọng tải tính cước')
                    ->body('Đơn hàng ngoài bắt buộc phải có Trọng tải tính cước trước khi gán xe.')
                    ->danger()
                    ->send();

                return;
            }
        }

        try {
            DB::transaction(function () use ($record, $data, $orderStatus) {
                $extraUpdates = [];

                if ($record->type === OrderType::External && filled($data['chargeable_weight'] ?? null)) {
                    $extraUpdates['chargeable_weight'] = $data['chargeable_weight'];
                }

                if (self::isMissingPickupLocation($record) && filled($data['pickup_location_id'] ?? null)) {
                    $extraUpdates['pickup_location_id'] = (int) $data['pickup_location_id'];
                }

                $trip = app(OrderDispatchService::class)->assign(
                    $record,
                    (int) $data['vehicle_id'],
                    filled($data['driver_id'] ?? null) ? (int) $data['driver_id'] : null,
                    $orderStatus,
                    $extraUpdates,
                );
                $record->refresh();

                // Tạm thời ẩn tự tạo checkpoint cho xe thuê ngoài để điều hành tự thêm khi chỉnh sửa chuyến.
                // static::createCheckpointsForExternalVehicle($trip, collect([$record]));

                if ($orderStatus === OrderStatus::Sent) {
                    try {
                        app(DriverNotificationService::class)->sendOrderAssigned($record, $trip);
                    } catch (Throwable) {
                        // Không ngắt luồng nếu push notification gặp lỗi
                    }
                }

            });

            $label = $orderStatus === OrderStatus::Sent ? 'Tạo và gửi chuyến' : 'Tạo chuyến';

            Notification::make()
                ->title("{$label} thành công")
                ->body('Đã tạo chuyến và gán đơn hàng.')
                ->success()
                ->send();
        } catch (Throwable $e) {
            Notification::make()
                ->title('Lỗi')
                ->body('Không thể tạo chuyến: '.$e->getMessage())
                ->danger()
                ->send();
        }
    }
}
