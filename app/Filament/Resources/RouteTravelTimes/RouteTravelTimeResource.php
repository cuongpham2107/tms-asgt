<?php

namespace App\Filament\Resources\RouteTravelTimes;

use App\Filament\BaseResource;
use App\Filament\Resources\RouteTravelTimes\Pages\ListRouteTravelTimes;
use App\Filament\Resources\RouteTravelTimes\Schemas\RouteTravelTimeForm;
use App\Filament\Resources\RouteTravelTimes\Tables\RouteTravelTimesTable;
use App\Models\RouteTravelTime;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

class RouteTravelTimeResource extends BaseResource
{
    protected static ?string $model = RouteTravelTime::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static ?string $navigationLabel = 'Định mức TG di chuyển';

    protected static ?string $pluralModelLabel = 'Định mức TG di chuyển';

    protected static ?string $modelLabel = 'Định mức TG di chuyển';

    protected static string|UnitEnum|null $navigationGroup = 'Cước vận chuyển';

    protected static ?int $navigationSort = 5;

    public static function form(Schema $schema): Schema
    {
        return RouteTravelTimeForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return RouteTravelTimesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRouteTravelTimes::route('/'),
        ];
    }
}
