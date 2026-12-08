<?php

namespace App\Filament\Resources\Locations\Schemas;

use App\Enums\LocationType;
use App\Enums\MapTile;
use App\Models\Area;
use App\Models\Location;
use EduardoRibeiroDev\FilamentLeaflet\Fields\MapPicker;
use EduardoRibeiroDev\FilamentLeaflet\Layers\Marker;
use EduardoRibeiroDev\FilamentLeaflet\Services\GeoSearchService;
use EduardoRibeiroDev\FilamentLeaflet\ValueObjects\Coordinate;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class LocationForm
{
    public static function configure(Schema $schema, mixed $defaultAreaId = null, ?string $defaultLocType = null): Schema
    {
        // Embedded createOptionForm modals on non-Location forms (e.g. Order, Customer)
        // pass the parent schema's model unless Location is bound explicitly.
        if ($schema->getModel() !== Location::class) {
            $schema->model(Location::class);
        }

        $initialLocType = $defaultLocType ?? LocationType::Warehouse->value;

        return $schema
            ->components([
                Select::make('areas')
                    ->label('Khu vực áp dụng')
                    ->relationship('areas', 'name')
                    ->getOptionLabelFromRecordUsing(fn (Area $record): string => "{$record->code} - {$record->name}")
                    ->multiple()
                    ->preload()
                    ->searchable()
                    ->native(false)
                    ->required(fn (Get $get): bool => self::extractLocType($get('loc_type')) !== LocationType::Bdsc->value)
                    ->default(function () use ($defaultAreaId): array {
                        $val = value($defaultAreaId);

                        if (blank($val)) {
                            return [];
                        }

                        if (is_array($val)) {
                            return array_values(array_filter(array_map(function ($item) {
                                return is_numeric($item) ? (int) $item : Area::query()->where('code', $item)->value('id');
                            }, $val)));
                        }

                        if (is_numeric($val)) {
                            return [(int) $val];
                        }

                        $id = Area::query()->where('code', $val)->value('id');

                        return $id ? [$id] : [];
                    })
                    ->helperText('Chọn các khu vực được phép sử dụng địa điểm này (ví dụ: kho ALSC thuộc cả NBA và ASG).'),
                TextInput::make('code')
                    ->label('Mã')
                    ->prefixIcon(Heroicon::OutlinedHashtag)
                    ->placeholder('VD: HAN-01')
                    ->required(),
                Select::make('billing_zone_id')
                    ->label('Khu vực tính cước')
                    ->prefixIcon(Heroicon::OutlinedSquares2x2)
                    ->relationship('billingZone', 'name')
                    ->searchable(['code', 'name'])
                    ->preload()
                    ->hiddenJs("(\$get('loc_type') ?? '{$initialLocType}') === '".LocationType::Bdsc->value."'")
                    ->helperText('Các địa điểm cùng khu vực dùng chung đơn giá vận chuyển.'),
                TextInput::make('name')
                    ->label('Tên địa điểm')
                    ->prefixIcon(Heroicon::OutlinedMapPin)
                    ->placeholder('VD: Kho Hà Nội')
                    ->required(),
                Select::make('loc_type')
                    ->label('Loại địa điểm')
                    ->prefixIcon(Heroicon::OutlinedTag)
                    ->options(LocationType::class)
                    ->default($initialLocType)
                    ->live()
                    ->native(false)
                    ->required(),
                Select::make('geofence_type')
                    ->label('Hình dạng vùng kiểm tra GPS')
                    ->options([
                        'circle' => 'Hình tròn (Theo bán kính)',
                        'rectangle' => 'Hình chữ nhật (Theo chiều rộng × chiều dài)',
                        'square' => 'Hình vuông (Theo độ dài cạnh)',
                    ])
                    ->default('circle')
                    ->native(false)
                    ->afterStateUpdatedJs('
                        const root = (typeof $el !== "undefined" && $el) ? ($el.closest(".fi-modal, form") || document) : document;
                        const mapRoot = root.querySelector("[data-geofence-map-root]");
                        if (mapRoot) {
                            const data = Alpine.$data(mapRoot);
                            data?.setGeofenceType?.($state, false);
                        }
                    ')
                    ->helperText('Chọn hình dạng để hiển thị ô nhập kích thước tương ứng và vẽ trên bản đồ.'),
                TextInput::make('geofence_radius_m')
                    ->label('Bán kính kiểm tra GPS (mét)')
                    ->numeric()
                    ->minValue(100)
                    ->maxValue(5000)
                    ->suffix('m')
                    ->visibleJs("(\$get('geofence_type') ?? 'circle') === 'circle'")
                    ->extraInputAttributes(['data-geofence-radius-input' => 'true'])
                    ->placeholder(fn (): string => 'Mặc định: '.config('checkpoint_geofence.radius_m', 3000).'m')
                    ->helperText('Nhập bán kính hoặc nắm kéo trực tiếp 4 chốt tròn trên viền bản đồ.'),
                TextInput::make('geofence_square_side_m')
                    ->label('Độ dài cạnh hình vuông (mét)')
                    ->numeric()
                    ->minValue(100)
                    ->maxValue(20000)
                    ->suffix('m')
                    ->dehydrated(false)
                    ->visibleJs("\$get('geofence_type') === 'square'")
                    ->extraInputAttributes(['data-geofence-square-input' => 'true'])
                    ->placeholder('VD: 1000')
                    ->helperText('Nhập độ dài cạnh hoặc nắm kéo 4 góc hình vuông trên bản đồ.'),
                TextInput::make('geofence_width_m')
                    ->label('Chiều rộng Đông – Tây (mét)')
                    ->numeric()
                    ->minValue(100)
                    ->maxValue(20000)
                    ->suffix('m')
                    ->dehydrated(false)
                    ->visibleJs("\$get('geofence_type') === 'rectangle'")
                    ->extraInputAttributes(['data-geofence-width-input' => 'true'])
                    ->placeholder('VD: 1500')
                    ->helperText('Tự động thay đổi khi kéo 4 góc hoặc nhập số để chỉnh khung.'),
                TextInput::make('geofence_height_m')
                    ->label('Chiều dài Bắc – Nam (mét)')
                    ->numeric()
                    ->minValue(100)
                    ->maxValue(20000)
                    ->suffix('m')
                    ->dehydrated(false)
                    ->visibleJs("\$get('geofence_type') === 'rectangle'")
                    ->extraInputAttributes(['data-geofence-height-input' => 'true'])
                    ->placeholder('VD: 800')
                    ->helperText('Tự động thay đổi khi kéo 4 góc hoặc nhập số để chỉnh khung.'),
                Hidden::make('geofence_bounds'),
                TextInput::make('old_address')
                    ->label('Địa chỉ cũ (trước sáp nhập)')
                    ->maxLength(255)
                    ->columnSpanFull(),
                Textarea::make('address')
                    ->label('Địa chỉ')
                    ->placeholder('Nhập địa chỉ đầy đủ')
                    ->columnSpanFull()
                    ->live(onBlur: true)
                    ->afterStateUpdated(function ($state, Set $set): void {
                        if (blank($state)) {
                            return;
                        }

                        $results = app(GeoSearchService::class)->search($state);

                        if ($results !== []) {
                            $result = array_values($results)[0];
                            $set('coordinates', $result->coordinate->toArray());
                        }
                    }),
                Textarea::make('statement_address')
                    ->label('Địa chỉ dùng cho bảng kê')
                    ->placeholder('Nhập địa chỉ hiển thị khi xuất bảng kê (nếu khác địa chỉ bản đồ)')
                    ->helperText('Ưu tiên hiển thị trên bảng kê đối chiếu cước; để trống sẽ dùng Địa chỉ mặc định.')
                    ->rows(2)
                    ->columnSpanFull(),

                MapPicker::make('coordinates')
                    ->label('Chọn vị trí trên bản đồ')
                    ->view('filament.forms.components.location-map-picker')
                    ->height(350)
                    ->center(21.0285, 105.8542)
                    ->zoom(13)
                    ->tileLayersUrl(MapTile::options())
                    ->geoSearchControl()
                    ->geoSearchProvider('nominatim')
                    ->fullscreenControl()
                    ->columnSpanFull()
                    ->pickMarker(fn (Marker $marker) => $marker->draggable())
                    ->afterStateUpdated(function ($state, Set $set, Get $get): void {
                        if (! $state instanceof Coordinate) {
                            return;
                        }

                        $currentAddress = $get('address');

                        try {
                            $response = Http::withHeaders([
                                'User-Agent' => 'TMS-ASGT/1.0',
                                'Accept' => 'application/json',
                            ])->timeout(5)->get('https://nominatim.openstreetmap.org/reverse', [
                                'lat' => $state->lat,
                                'lon' => $state->lng,
                                'format' => 'json',
                                'addressdetails' => 0,
                                'accept-language' => 'vi',
                            ]);

                            if ($response->successful()) {
                                $data = $response->json();
                                if (! empty($data) && isset($data['display_name']) && $data['display_name'] !== $currentAddress) {
                                    $set('address', $data['display_name']);
                                }
                            }
                        } catch (\Throwable) {
                        }
                    })
                    ->afterStateUpdatedJs('
                        const coords = $state;
                        if (coords?.lat) {
                            const mapEl = (typeof this !== "undefined" && this.$el) ? this.$el.querySelector(".leaflet-container") : document.querySelector(".leaflet-container");
                            if (mapEl) {
                                const el = mapEl.closest("[x-data]");
                                const data = el ? Alpine.$data(el) : null;
                                data?.mapCore?.map?.setView([coords.lat, coords.lng], 15);
                                data?.updateGeofenceCircle?.(undefined, [coords.lat, coords.lng]);
                            }
                        }
                    '),
                Toggle::make('is_active')
                    ->label('Đang hoạt động')
                    ->default(true)
                    ->required(),
            ]);
    }

    /**
     * Persist a Location created from a Select::createOptionForm() modal and sync its relationships.
     *
     * @param  array<string, mixed>  $data
     */
    public static function createFromOptionForm(
        array $data,
        Schema $schema,
        mixed $defaultAreaId = null,
        ?string $defaultLocType = null,
    ): int {
        $legacyAreas = $data['areas'] ?? [];
        unset($data['areas']);

        $areaId = $data['area_id'] ?? value($defaultAreaId);
        if (is_string($areaId) && ! is_numeric($areaId)) {
            $areaId = Area::query()->where('code', $areaId)->value('id');
        }
        $resolvedAreaId = is_numeric($areaId) ? (int) $areaId : null;

        $normalizedLegacyAreas = array_values(array_filter(array_map(function ($item): ?int {
            if (is_numeric($item)) {
                return (int) $item;
            }

            if (is_string($item) && $item !== '') {
                $id = Area::query()->where('code', $item)->value('id');

                return $id ? (int) $id : null;
            }

            return null;
        }, is_array($legacyAreas) ? $legacyAreas : [])));

        $location = Location::create(array_merge($data, [
            'area_id' => $resolvedAreaId ?? ($normalizedLegacyAreas[0] ?? null),
            'loc_type' => $data['loc_type'] ?? $defaultLocType ?? LocationType::Warehouse->value,
            'is_active' => $data['is_active'] ?? true,
        ]));

        $schema->model($location)->saveRelationships();

        $syncedAreaIds = $location->areas()->pluck('areas.id')->map(fn ($id): int => (int) $id)->all();

        if ($syncedAreaIds === []) {
            $fallbackAreas = $normalizedLegacyAreas !== []
                ? $normalizedLegacyAreas
                : ($resolvedAreaId ? [$resolvedAreaId] : []);

            if ($fallbackAreas !== []) {
                $location->areas()->sync($fallbackAreas);
                $syncedAreaIds = $fallbackAreas;
            }
        }

        if (! $location->area_id && $syncedAreaIds !== []) {
            $location->update(['area_id' => $syncedAreaIds[0]]);
        }

        Cache::forget('location-options-all');
        foreach ($syncedAreaIds as $syncedAreaId) {
            Cache::forget('location-options-'.$syncedAreaId);
        }

        return $location->getKey();
    }

    private static function extractLocType(mixed $value): ?string
    {
        if ($value instanceof LocationType) {
            return $value->value;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
