<?php

namespace App\Filament\Resources\Trips\Actions;

use App\Enums\MaintenanceJobType;
use App\Enums\Priority;
use App\Models\Trip;
use App\Models\VehicleMaintenanceJob;
use App\Services\Maintenance\MaintenanceWorkflowService;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Enums\Width;
use Filament\Support\RawJs;
use Illuminate\Support\Arr;
use Throwable;

class CreateMaintenanceJobAction
{
    public static function make(string $name = 'create_maintenance_job'): Action
    {
        return Action::make($name)
            ->label('Công việc BDSC')
            ->icon('heroicon-o-clipboard-document-list')
            ->color('warning')
            ->authorize(fn (): bool => (auth()->user()?->can('create', Trip::class) ?? false)
                && (auth()->user()?->can('create', VehicleMaintenanceJob::class) ?? false))
            ->modalHeading('Tạo công việc bảo dưỡng / sửa chữa')
            ->modalDescription('Tạo công việc và chuyến BDSC đi kèm. Chưa gán lái thì chuyến nằm ở Kế hoạch BDSC.')
            ->modalWidth(Width::MaxContent)
            ->modalSubmitActionLabel('Lưu công việc')
            ->stickyModalFooter()
            ->schema([
                Tabs::make('Tabs')->tabs([
                    Tab::make('Công việc')
                        ->icon('heroicon-o-clipboard-document-list')
                        ->columns(['default' => 1, 'md' => 2])
                        ->schema([
                            TextInput::make('title')->label('Tiêu đề')->required()->maxLength(255)->columnSpanFull(),
                            Select::make('job_type')->label('Loại')->options(MaintenanceJobType::tripOptions())->native(false)->required(),
                            Select::make('priority')->label('Ưu tiên')->options(Priority::class)->default(Priority::Medium->value)->native(false)->required(),
                            DatePicker::make('planned_date')->label('Ngày dự kiến')->default(today())->native(true)->required(),
                            TextInput::make('estimated_cost')->label('Dự toán')->mask(RawJs::make('$money($input)'))->stripCharacters(',')->numeric(),
                            TextInput::make('garage')->label('Garage')->columnSpanFull(),
                            Textarea::make('description')->label('Mô tả')->rows(3)->columnSpanFull(),
                        ]),
                    Tab::make('Chuyến đi')
                        ->icon('heroicon-o-truck')
                        ->columns(['default' => 1, 'md' => 2])
                        ->schema([
                            ...CreateBdscTripAction::bdscLocationFields(),
                            ...CreateBdscTripAction::bdscAssignmentFields(),
                        ]),
                ]),
            ])
            ->action(function (array $data): void {
                try {
                    $job = app(MaintenanceWorkflowService::class)->createJobWithTrip(
                        Arr::only($data, ['vehicle_id', 'title', 'job_type', 'priority', 'planned_date', 'estimated_cost', 'garage', 'description']),
                        Arr::only($data, ['start_location_id', 'end_location_id', 'driver_id']),
                        (int) auth()->id(),
                    );

                    Notification::make()
                        ->success()
                        ->title('Đã tạo công việc bảo dưỡng')
                        ->body("Công việc #{$job->id} và chuyến BDSC #{$job->latestTrip?->trip_code}.")
                        ->send();
                } catch (Throwable $e) {
                    report($e);
                    Notification::make()->danger()->title('Lỗi khi tạo công việc')->body($e->getMessage())->send();
                }
            });
    }
}
