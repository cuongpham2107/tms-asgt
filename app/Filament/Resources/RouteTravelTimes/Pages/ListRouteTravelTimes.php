<?php

namespace App\Filament\Resources\RouteTravelTimes\Pages;

use App\Filament\Resources\RouteTravelTimes\RouteTravelTimeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListRouteTravelTimes extends ListRecords
{
    protected static string $resource = RouteTravelTimeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Thêm định mức tuyến'),
        ];
    }
}
