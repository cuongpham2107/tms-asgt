<?php

namespace App\Filament\Resources\RouteTravelTimes\Pages;

use App\Filament\Resources\RouteTravelTimes\RouteTravelTimeResource;
use App\Models\RouteTravelTime;
use App\Services\Import\RouteTravelTimeImporter;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Auth;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class ListRouteTravelTimes extends ListRecords
{
    protected static string $resource = RouteTravelTimeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->importAction(),
            CreateAction::make()
                ->label('Thêm định mức tuyến'),
        ];
    }

    private function importAction(): Action
    {
        return Action::make('importRouteTravelTimes')
            ->label('Import Excel')
            ->icon('heroicon-m-arrow-up-tray')
            ->color('info')
            ->authorize(fn (): bool => Auth::user()?->can('create', RouteTravelTime::class) ?? false)
            ->modalHeading('Import định mức thời gian di chuyển')
            ->modalDescription('Mỗi dòng gồm ô hành trình dạng "ĐIỂM ĐI -> ĐIỂM ĐẾN" và ô số phút ngay bên phải (ví dụ: ALSC -> ASGL | 60). Ưu tiên sheet "Thời gian di chuyển TB" nếu có. Tuyến đã có sẽ được cập nhật số phút.')
            ->modalSubmitActionLabel('Import')
            ->schema([
                FileUpload::make('file')
                    ->label('File Excel')
                    ->acceptedFileTypes([
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'application/vnd.ms-excel',
                    ])
                    ->storeFiles(false)
                    ->required(),
            ])
            ->action(function (array $data): void {
                /** @var TemporaryUploadedFile $file */
                $file = $data['file'];
                $result = app(RouteTravelTimeImporter::class)->import($file->getRealPath());
                $errors = $result['errors'];

                Notification::make()
                    ->title("Đã tạo {$result['created']} và cập nhật {$result['updated']} định mức tuyến")
                    ->body($errors === [] ? null : count($errors).' dòng bị bỏ qua: '.implode(' ', array_slice($errors, 0, 15)).(count($errors) > 15 ? ' …' : ''))
                    ->status($errors === [] ? 'success' : 'warning')
                    ->persistent($errors !== [])
                    ->send();
            });
    }
}
