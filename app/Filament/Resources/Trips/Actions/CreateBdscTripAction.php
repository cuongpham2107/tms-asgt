<?php

namespace App\Filament\Resources\Trips\Actions;

use App\Enums\LocationType;
use App\Enums\MaintenanceType;
use App\Enums\TripStatus;
use App\Filament\Forms\Components\DriverPicker;
use App\Filament\Forms\Components\VehiclePicker;
use App\Filament\Resources\Locations\Schemas\LocationForm;
use App\Filament\Resources\Orders\Actions\Concerns\CreatesOrderTransportCards;
use App\Models\DriverShift;
use App\Models\Trip;
use App\Models\Vehicle;
use App\Models\VehicleMaintenanceJob;
use App\Services\Maintenance\MaintenanceWorkflowService;
use App\Services\Notification\DriverNotificationService;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CreateBdscTripAction extends CreatesOrderTransportCards
{
    /**
     * @return array<int, Select>
     */
    public static function bdscLocationFields(): array
    {
        return [
            Select::make('start_location_id')
                ->label('Điểm đi')
                ->options(fn (): array => self::getBdscStartLocationOptions())
                ->searchable()
                ->native(false)
                ->required()
                ->createOptionForm(fn (Schema $schema): array => LocationForm::configure($schema)->getComponents())
                ->createOptionUsing(fn (array $data, Schema $schema): int => LocationForm::createFromOptionForm($data, $schema)),
            Select::make('end_location_id')
                ->label('Điểm đến (Xưởng / Đăng kiểm)')
                ->options(fn (): array => self::getBdscLocationOptions())
                ->searchable()
                ->native(false)
                ->required()
                ->createOptionForm(fn (Schema $schema): array => LocationForm::configure(
                    $schema,
                    null,
                    LocationType::Bdsc->value,
                )->getComponents())
                ->createOptionUsing(fn (array $data, Schema $schema): int => LocationForm::createFromOptionForm(
                    $data,
                    $schema,
                    null,
                    LocationType::Bdsc->value,
                )),
        ];
    }

    /**
     * Loại hình, tuyến, giờ dự kiến, ghi chú: dùng chung cho form tạo và form sửa chuyến BDSC.
     *
     * @return array<int, mixed>
     */
    public static function bdscInfoFields(): array
    {
        return [
            ToggleButtons::make('maintenance_types')
                ->label('Loại hình BDSC')
                ->options(MaintenanceType::class)
                ->multiple()
                ->inline()
                ->required()
                ->columnSpanFull(),
            ...self::bdscLocationFields(),
            DateTimePicker::make('planned_at')
                ->label('Thời gian dự kiến')
                ->seconds(false)
                ->native(true)
                ->default(now())
                ->prefixIcon(Heroicon::OutlinedCalendarDays)
                ->columnSpanFull(),
            Textarea::make('note')
                ->label('Ghi chú nội dung BDSC')
                ->placeholder('Dán / nhập nội dung hạng mục bảo dưỡng, sửa chữa, đăng kiểm...')
                ->rows(4)
                ->columnSpanFull(),
        ];
    }

    public static function bdscVehicleField(): VehiclePicker
    {
        return VehiclePicker::make('vehicle_id')
            ->label('Phương tiện')
            ->live()
            ->afterStateUpdated(fn (Set $set, $state) => self::handleVehicleStateUpdated($set, $state))
            ->cards(fn (): array => self::resolveBdscVehicleCards())
            ->searchPlaceholder('Tìm biển số, loại xe...')
            ->required();
    }

    /**
     * @return array<int, VehiclePicker|DriverPicker>
     */
    public static function bdscAssignmentFields(): array
    {
        return [
            self::bdscVehicleField(),
            DriverPicker::make('driver_id')
                ->label('Lái xe (bấm lại để bỏ chọn; chưa biết ai đi thì bấm Lưu kế hoạch)')
                ->live()
                ->afterStateUpdated(fn (Set $set, $state) => self::handleDriverStateUpdated($set, $state))
                ->cards(fn (): array => self::resolveDriverCards())
                ->searchPlaceholder('Tìm tên, email...')
                ->nullable(),
        ];
    }

    /**
     * Một nút tạo duy nhất: luôn tạo Công việc bảo dưỡng kèm chuyến BDSC.
     * "Lưu kế hoạch" lưu chuyến chưa gán lái (bỏ qua lái đã chọn); "Gán và gửi lệnh" bắt buộc chọn lái và gửi xuống app.
     */
    public static function make(string $name = 'create_bdsc_trip_action'): Action
    {
        return Action::make($name)
            ->label('Tạo chuyến đi sửa chữa')
            ->size('lg')
            ->icon('heroicon-o-wrench-screwdriver')
            ->color('warning')
            ->authorize(fn (): bool => (auth()->user()?->can('create', Trip::class) ?? false)
                && (auth()->user()?->can('create', VehicleMaintenanceJob::class) ?? false))
            ->modalSubmitAction(fn (Action $action): Action => $action->label('Gán và gửi lệnh')->icon('heroicon-o-paper-airplane'))
            ->extraModalFooterActions(fn (Action $action): array => [
                $action->makeModalSubmitAction('saveBdscPlan', arguments: ['plan' => true])
                    ->label('Lưu kế hoạch (chưa gán lái)')
                    ->icon('heroicon-o-bookmark')
                    ->color('gray'),
            ])
            ->modal()
            ->modalWidth(Width::MaxContent)
            ->modalHeading('Tạo chuyến đi bảo dưỡng / sửa chữa')
            ->modalDescription('Tạo công việc bảo dưỡng kèm chuyến BDSC. Lưu kế hoạch thì xe nằm ở sheet Kế hoạch BDSC chờ ca trực gán lái.')
            ->stickyModalFooter()
            ->schema([
                Tabs::make('Tabs')
                    ->tabs([
                        Tab::make('Thông tin BDSC')
                            ->icon('heroicon-o-wrench-screwdriver')
                            ->columns(['default' => 1, 'md' => 2])
                            ->schema(self::bdscInfoFields()),
                        Tab::make('Phân xe và lái xe')
                            ->icon('heroicon-o-truck')
                            ->columns(['default' => 1, 'md' => 2])
                            ->schema(self::bdscAssignmentFields()),
                    ]),
            ])
            ->action(function (array $data, array $arguments, Action $action): void {
                $isPlan = (bool) ($arguments['plan'] ?? false);

                if ($isPlan) {
                    $data['driver_id'] = null;
                } elseif (blank($data['driver_id'] ?? null)) {
                    Notification::make()
                        ->title('Chưa chọn lái xe')
                        ->body('Chọn lái xe để gửi lệnh, hoặc bấm "Lưu kế hoạch" nếu chưa biết ai đi.')
                        ->warning()
                        ->send();
                    $action->halt();
                }

                try {
                    $trip = app(MaintenanceWorkflowService::class)->createJobWithTrip($data, (int) auth()->id());

                    Notification::make()
                        ->title($isPlan ? 'Đã lưu Kế hoạch BDSC' : 'Đã tạo và gửi chuyến BDSC')
                        ->body($isPlan
                            ? "Chuyến BDSC #{$trip->trip_code} đã được đưa vào sheet Kế hoạch BDSC để ca trực gán lái."
                            : "Chuyến BDSC #{$trip->trip_code} đã được gửi tới lái xe.")
                        ->success()
                        ->send();
                } catch (Throwable $e) {
                    Notification::make()
                        ->title('Lỗi khi tạo chuyến BDSC')
                        ->body('Đã xảy ra lỗi: '.$e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function createBdscTrip(array $data, ?int $createdBy = null): Trip
    {
        $maintenanceTypes = array_values(array_filter(
            (array) ($data['maintenance_types'] ?? []),
            fn ($v): bool => filled($v),
        ));

        if ($maintenanceTypes === []) {
            throw new \InvalidArgumentException('Vui lòng chọn ít nhất một loại hình BDSC.');
        }

        $vehicleId = (int) ($data['vehicle_id'] ?? 0);
        if ($vehicleId <= 0) {
            throw new \InvalidArgumentException('Vui lòng chọn phương tiện.');
        }

        $driverId = filled($data['driver_id'] ?? null) ? (int) $data['driver_id'] : null;

        /** @var Trip $trip */
        $trip = DB::transaction(function () use ($data, $vehicleId, $driverId, $maintenanceTypes, $createdBy): Trip {
            $vehicle = Vehicle::query()->findOrFail($vehicleId);

            $activeShiftId = null;
            if ($driverId !== null) {
                $activeShiftId = DriverShift::query()
                    ->where('driver_id', $driverId)
                    ->whereNull('end_time')
                    ->value('id');
            }

            return Trip::query()->create([
                'trip_code' => Trip::generateTripCode(),
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driverId,
                'shift_id' => $activeShiftId,
                'created_by' => $createdBy,
                'status' => TripStatus::Pending,
                'is_empty_run' => true,
                'is_bdsc' => true,
                'maintenance_types' => $maintenanceTypes,
                'maintenance_job_id' => filled($data['maintenance_job_id'] ?? null) ? (int) $data['maintenance_job_id'] : null,
                'planned_at' => $data['planned_at'] ?? now(),
                'start_location_id' => filled($data['start_location_id'] ?? null) ? (int) $data['start_location_id'] : null,
                'end_location_id' => filled($data['end_location_id'] ?? null) ? (int) $data['end_location_id'] : null,
                'note' => filled($data['note'] ?? null) ? trim((string) $data['note']) : null,
                'start_km' => $driverId !== null ? $vehicle->current_mileage : null,
            ]);
        });

        self::clearTransportCardsCache();

        if ($trip->driver_id !== null) {
            try {
                app(DriverNotificationService::class)->sendBdscTripDispatched($trip);
            } catch (Throwable $e) {
                Log::warning('Lỗi gửi push notification khi tạo chuyến BDSC: '.$e->getMessage(), ['exception' => $e]);
            }
        }

        return $trip;
    }
}
