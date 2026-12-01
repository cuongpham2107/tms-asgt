<?php

namespace App\Filament\Resources\RouteTravelTimes\Tables;

use App\Filament\BaseTable;
use App\Models\Location;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class RouteTravelTimesTable extends BaseTable
{
    public static function configure(Table $table): Table
    {
        return parent::applyDefaults($table)
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('fromLocation.code')
                    ->label('Điểm đi')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),
                TextColumn::make('toLocation.code')
                    ->label('Điểm đến')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),
                TextColumn::make('standard_minutes')
                    ->label('TG di chuyển chuẩn')
                    ->numeric()
                    ->suffix(' phút')
                    ->badge()
                    ->color('info')
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label('Áp dụng')
                    ->boolean()
                    ->sortable(),
                TextColumn::make('note')
                    ->label('Ghi chú')
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('updated_at')
                    ->label('Cập nhật')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('from_location_id')
                    ->label('Điểm đi')
                    ->relationship('fromLocation', 'code')
                    ->getOptionLabelFromRecordUsing(fn (Location $record): string => $record->name ? "{$record->code} — {$record->name}" : (string) $record->code)
                    ->searchable()
                    ->preload(),
                SelectFilter::make('to_location_id')
                    ->label('Điểm đến')
                    ->relationship('toLocation', 'code')
                    ->getOptionLabelFromRecordUsing(fn (Location $record): string => $record->name ? "{$record->code} — {$record->name}" : (string) $record->code)
                    ->searchable()
                    ->preload(),
                TernaryFilter::make('is_active')
                    ->label('Trạng thái áp dụng')
                    ->trueLabel('Đang áp dụng')
                    ->falseLabel('Ngừng áp dụng'),
            ]);
    }
}
