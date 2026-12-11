<?php

namespace App\Filament\Resources\Trips\Actions;

use App\Enums\MaintenanceJobType;
use App\Enums\MaintenanceTriggerType;
use App\Enums\Priority;
use App\Models\Trip;
use App\Models\VehicleMaintenanceJob;
use App\Models\VehicleMaintenanceSchedule;
use App\Services\Maintenance\MaintenanceWorkflowService;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\RawJs;
use Illuminate\Support\Arr;
use Throwable;

class CreateMaintenanceScheduleAction
{
    public static function make(string $name = 'create_maintenance_schedule'): Action
    {
        return Action::make($name)
            ->label('Lịch BDSC')
            ->icon('heroicon-o-calendar-days')
            ->color('warning')
            ->authorize(fn (): bool => (auth()->user()?->can('create', Trip::class) ?? false)
                && (auth()->user()?->can('create', VehicleMaintenanceJob::class) ?? false)
                && (auth()->user()?->can('create', VehicleMaintenanceSchedule::class) ?? false))
            ->modalHeading('Tạo lịch bảo dưỡng / sửa chữa')
            ->modalDescription('Lịch lặp lại; hệ thống tạo sẵn công việc và chuyến cho lần đến hạn kế tiếp.')
            ->modalWidth(Width::MaxContent)
            ->modalSubmitActionLabel('Lưu lịch')
            ->stickyModalFooter()
            ->schema([
                Tabs::make('Tabs')->tabs([
                    Tab::make('Lịch')
                        ->icon('heroicon-o-calendar-days')
                        ->columns(['default' => 1, 'md' => 2])
                        ->schema([
                            TextInput::make('name')->label('Tên lịch')->required()->maxLength(255)->columnSpanFull(),
                            Select::make('job_type')->label('Loại')->options(MaintenanceJobType::tripOptions())->native(false)->required(),
                            Select::make('priority')->label('Ưu tiên')->options(Priority::class)->default(Priority::Medium->value)->native(false)->required(),
                            Select::make('trigger_type')->label('Kích hoạt theo')->options(MaintenanceTriggerType::class)
                                ->default(MaintenanceTriggerType::ByKm->value)->native(false)->live()->required(),
                            TextInput::make('km_interval')->label('Km định kỳ')->numeric()->minValue(1)
                                ->visible(fn (Get $get): bool => self::trigger($get)?->usesKm() ?? false)
                                ->required(fn (Get $get): bool => self::trigger($get)?->usesKm() ?? false),
                            TextInput::make('date_interval_days')->label('Số ngày định kỳ')->numeric()->minValue(1)
                                ->visible(fn (Get $get): bool => self::trigger($get)?->usesDate() ?? false)
                                ->required(fn (Get $get): bool => self::trigger($get)?->usesDate() ?? false),
                            Toggle::make('is_mandatory')->label('Bắt buộc'),
                            TextInput::make('garage')->label('Garage'),
                            TextInput::make('estimated_cost')->label('Dự toán')->mask(RawJs::make('$money($input)'))->stripCharacters(',')->numeric(),
                            Textarea::make('description')->label('Mô tả')->rows(3)->columnSpanFull(),
                        ]),
                    Tab::make('Chuyến lần đầu')
                        ->icon('heroicon-o-truck')
                        ->columns(['default' => 1, 'md' => 2])
                        ->schema([
                            ...CreateBdscTripAction::bdscLocationFields(),
                            ...CreateBdscTripAction::bdscAssignmentFields(),
                            DatePicker::make('first_planned_date')
                                ->label('Ngày dự kiến lần đầu')
                                ->helperText('Để trống = hôm nay + số ngày định kỳ (hoặc hôm nay nếu chỉ theo km).')
                                ->native(true),
                        ]),
                ]),
            ])
            ->action(function (array $data): void {
                try {
                    $schedule = app(MaintenanceWorkflowService::class)->createScheduleWithFirstJob(
                        Arr::only($data, ['vehicle_id', 'name', 'job_type', 'priority', 'trigger_type', 'km_interval', 'date_interval_days', 'is_mandatory', 'garage', 'estimated_cost', 'description']),
                        Arr::only($data, ['start_location_id', 'end_location_id', 'driver_id', 'first_planned_date']),
                        (int) auth()->id(),
                    );

                    Notification::make()
                        ->success()
                        ->title('Đã tạo lịch bảo dưỡng')
                        ->body("Đã tạo lịch \"{$schedule->name}\" và chuyến BDSC cho lần đầu.")
                        ->send();
                } catch (Throwable $e) {
                    report($e);
                    Notification::make()->danger()->title('Lỗi khi tạo lịch')->body($e->getMessage())->send();
                }
            });
    }

    private static function trigger(Get $get): ?MaintenanceTriggerType
    {
        $value = $get('trigger_type');

        return $value instanceof MaintenanceTriggerType ? $value : MaintenanceTriggerType::tryFrom((string) $value);
    }
}
