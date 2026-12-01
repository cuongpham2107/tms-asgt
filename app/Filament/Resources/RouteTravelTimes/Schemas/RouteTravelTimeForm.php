<?php

namespace App\Filament\Resources\RouteTravelTimes\Schemas;

use App\Models\Location;
use App\Models\RouteTravelTime;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rules\Unique;

class RouteTravelTimeForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Định mức thời gian di chuyển theo tuyến')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        Select::make('from_location_id')
                            ->label('Điểm đi')
                            ->relationship('fromLocation', 'code')
                            ->getOptionLabelFromRecordUsing(fn (Location $record): string => $record->name ? "{$record->code} — {$record->name}" : (string) $record->code)
                            ->searchable(['code', 'name'])
                            ->preload()
                            ->required()
                            ->live(),
                        Select::make('to_location_id')
                            ->label('Điểm đến')
                            ->relationship('toLocation', 'code')
                            ->getOptionLabelFromRecordUsing(fn (Location $record): string => $record->name ? "{$record->code} — {$record->name}" : (string) $record->code)
                            ->searchable(['code', 'name'])
                            ->preload()
                            ->required()
                            ->unique(
                                table: RouteTravelTime::class,
                                column: 'to_location_id',
                                ignoreRecord: true,
                                modifyRuleUsing: fn (Unique $rule, Get $get): Unique => $rule->where('from_location_id', $get('from_location_id')),
                            )
                            ->validationMessages([
                                'unique' => 'Tuyến từ điểm đi đến điểm đến này đã có định mức.',
                            ]),
                        TextInput::make('standard_minutes')
                            ->label('Thời gian di chuyển chuẩn')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(1440)
                            ->suffix('phút')
                            ->required(),
                        Toggle::make('is_active')
                            ->label('Đang áp dụng')
                            ->default(true)
                            ->inline(false),
                        TextInput::make('note')
                            ->label('Ghi chú')
                            ->maxLength(255)
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
