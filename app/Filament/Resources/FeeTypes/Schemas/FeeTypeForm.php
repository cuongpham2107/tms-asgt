<?php

namespace App\Filament\Resources\FeeTypes\Schemas;

use App\Enums\FeeCalcMethod;
use App\Models\FeeType;
use App\Models\Location;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class FeeTypeForm
{
    public static function configure(Schema $schema): Schema
    {
        // Ô chọn trả về enum (khi sửa bản ghi) hoặc chuỗi (khi vừa chọn).
        $method = fn (Get $get): ?FeeCalcMethod => ($state = $get('calc_method')) instanceof FeeCalcMethod ? $state : FeeCalcMethod::tryFrom((string) $state);
        $isAuto = fn (Get $get): bool => $method($get)?->isAuto() ?? false;

        return $schema
            ->components([
                Section::make('Loại phí')
                    ->description('Để trống khách hàng để dùng chung cho mọi khách hàng ngoài, hoặc chọn khách cụ thể để cấu hình đơn giá riêng.')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        Select::make('customer_id')
                            ->label('Khách hàng')
                            ->relationship('customer', 'code')
                            ->placeholder('Dùng chung')
                            ->searchable()
                            ->preload()
                            ->live(),
                        TextInput::make('name')
                            ->label('Tên phí')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('code')
                            ->label('Mã (nhóm cột trong bảng kê)')
                            ->helperText('Nhiều mức phí cùng loại dùng chung 1 mã, VD: extra_drop cho mọi mức rớt điểm.')
                            ->datalist(fn (): array => FeeType::query()->distinct()->orderBy('code')->pluck('code')->all())
                            ->required()
                            ->maxLength(50),
                        TextInput::make('sort')
                            ->label('Thứ tự')
                            ->numeric()
                            ->minValue(0)
                            ->default(0)
                            ->required(),
                        Toggle::make('is_active')
                            ->label('Đang dùng')
                            ->default(true)
                            ->inline(false),
                    ]),
                Section::make('Cách tính')
                    ->columns(2)
                    ->columnSpanFull()
                    ->schema([
                        Select::make('calc_method')
                            ->label('Cách tính')
                            ->options(FeeCalcMethod::class)
                            ->default(FeeCalcMethod::Manual->value)
                            ->required()
                            ->live(),
                        TextInput::make('amount')
                            ->label('Đơn giá / tỷ lệ')
                            ->numeric()
                            ->minValue(0)
                            ->suffix(fn (Get $get): string => $method($get)?->unit() ?? 'đ')
                            ->required($isAuto)
                            ->visible($isAuto),
                        Toggle::make('auto_apply')
                            ->label('Tự cộng mặc định')
                            ->helperText('Bật cho phí tự động cộng vào đơn khớp điều kiện tuyến/địa điểm. Tắt thì kế toán chọn tay trong modal cước.')
                            ->visible($isAuto)
                            ->live()
                            ->inline(false),
                        Select::make('match_location_ids')
                            ->label('Chỉ tự cộng khi có địa điểm')
                            ->options(fn (): array => Location::query()
                                ->where('is_active', true)
                                ->orderBy('code')
                                ->get(['id', 'code', 'name'])
                                ->mapWithKeys(fn (Location $loc): array => [
                                    $loc->id => $loc->code.($loc->name && $loc->name !== $loc->code ? " — {$loc->name}" : ''),
                                ])
                                ->all())
                            ->multiple()
                            ->searchable()
                            ->placeholder('Mọi địa điểm')
                            ->helperText('VD: Chọn FUKANG để tự cộng phí thuê chèn khi đóng hoặc hạ hàng tại Fukang.')
                            ->visible(fn (Get $get): bool => $isAuto($get) && (bool) $get('auto_apply'))
                            ->live(),
                        Select::make('location_match_mode')
                            ->label('Chiều áp dụng địa điểm')
                            ->options([
                                'any' => 'Đóng hoặc hạ hàng tại địa điểm',
                                'pickup' => 'Chỉ đóng hàng tại địa điểm',
                                'delivery' => 'Chỉ hạ hàng tại địa điểm',
                            ])
                            ->default('any')
                            ->native(false)
                            ->visible(fn (Get $get): bool => $isAuto($get) && (bool) $get('auto_apply') && filled($get('match_location_ids'))),
                        Select::make('pickup_location_id')
                            ->label('Chỉ tự cộng khi lấy hàng tại')
                            ->relationship('pickupLocation', 'code')
                            ->placeholder('Mọi điểm lấy')
                            ->searchable()
                            ->preload()
                            ->visible(fn (Get $get): bool => $isAuto($get) && (bool) $get('auto_apply')),
                        Select::make('destination_zone_id')
                            ->label('Chỉ tự cộng khi trả hàng ở vùng')
                            ->relationship('destinationZone', 'name')
                            ->placeholder('Mọi vùng trả')
                            ->helperText('Theo điểm trả đầu tiên. VD: CLC lấy AMKOR, trả NỘI BÀI.')
                            ->searchable()
                            ->preload()
                            ->visible(fn (Get $get): bool => $isAuto($get) && (bool) $get('auto_apply')),
                        Textarea::make('description')
                            ->label('Diễn giải')
                            ->placeholder('VD: Đóng hoặc trả hàng tại nhà máy Fukang')
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
