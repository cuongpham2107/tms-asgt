<?php

namespace App\Services\Trip;

use App\Enums\CheckpointType;
use App\Models\Order;
use App\Models\OrderDeliveryPoint;
use App\Models\Trip;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Collection;

/**
 * Kiểm tra tính hợp lệ của chuỗi mốc hành trình (thứ tự thời gian, thiếu mốc tiền đề, trùng mốc)
 * dùng chung cho form sửa Chuyến (xe công ty & xe thuê ngoài) và modal sửa mốc trên Báo cáo thống kê.
 */
class TripCheckpointSequenceValidator
{
    /**
     * Kiểm tra danh sách dòng repeater mốc hành trình của chuyến.
     *
     * @param  array<array-key, mixed>  $rows
     * @return list<string>
     */
    public function validateRepeaterRows(array $rows, ?Trip $trip = null): array
    {
        $parsed = collect($rows)
            ->filter(fn ($row): bool => is_array($row) && filled($row['occurred_at'] ?? null))
            ->map(function (array $row, mixed $key): ?array {
                $rawType = $row['checkpoint_type'] ?? null;
                $type = $rawType instanceof CheckpointType
                    ? $rawType
                    : (is_string($rawType) ? CheckpointType::tryFrom($rawType) : null);

                if ($type === null) {
                    return null;
                }

                $at = $this->parseDateTime($row['occurred_at']);
                if ($at === null) {
                    return null;
                }

                return [
                    'key' => (string) $key,
                    'type' => $type,
                    'at' => $at,
                    'order_id' => filled($row['order_id'] ?? null) ? (int) $row['order_id'] : null,
                    'delivery_point_id' => filled($row['delivery_point_id'] ?? null) ? (int) $row['delivery_point_id'] : null,
                ];
            })
            ->filter()
            ->values();

        if ($parsed->isEmpty()) {
            return [];
        }

        $errors = [];
        $now = now();

        $dpIds = $parsed->pluck('delivery_point_id')->filter()->unique()->values()->all();
        $orderIds = $parsed->pluck('order_id')->filter()->unique()->values()->all();

        $dpLabels = $this->loadDeliveryPointLabels($dpIds);
        $orderCodes = $orderIds !== []
            ? Order::query()->whereIn('id', $orderIds)->pluck('order_code', 'id')->all()
            : [];

        $labelRow = static function (array $row) use ($dpLabels): string {
            $base = $row['type']->getLabel();
            $dpId = $row['delivery_point_id'];

            if ($dpId !== null && isset($dpLabels[$dpId])) {
                return "{$base} ({$dpLabels[$dpId]})";
            }

            return $base;
        };

        // 1. Không mốc nào vượt quá thời gian hiện tại
        foreach ($parsed as $row) {
            if ($row['at']->gt($now)) {
                $errors[] = sprintf(
                    'Thời gian mốc "%s" (%s) không được lớn hơn thời gian hiện tại (%s).',
                    $labelRow($row),
                    $row['at']->format('H:i d/m/Y'),
                    $now->format('H:i d/m/Y'),
                );
            }
        }

        // 2. Ràng buộc cấp chuyến: Started <= mọi mốc khác, End >= mọi mốc khác (trừ Cancelled)
        $startedRow = $parsed
            ->where('type', CheckpointType::Started)
            ->sortBy(fn (array $row): int => $row['at']->getTimestamp())
            ->first();

        $endRow = $parsed
            ->where('type', CheckpointType::End)
            ->sortByDesc(fn (array $row): int => $row['at']->getTimestamp())
            ->first();

        if ($startedRow !== null) {
            foreach ($parsed as $row) {
                if ($row['key'] === $startedRow['key']) {
                    continue;
                }
                if ($row['at']->lt($startedRow['at'])) {
                    $errors[] = sprintf(
                        'Mốc "%s" (%s) không được sớm hơn "Bắt đầu chuyến" (%s).',
                        $labelRow($row),
                        $row['at']->format('H:i d/m/Y'),
                        $startedRow['at']->format('H:i d/m/Y'),
                    );
                }
            }
        }

        if ($endRow !== null) {
            foreach ($parsed as $row) {
                if ($row['key'] === $endRow['key'] || $row['type'] === CheckpointType::Cancelled) {
                    continue;
                }
                if ($row['at']->gt($endRow['at'])) {
                    $errors[] = sprintf(
                        'Mốc "Kết thúc xe" (%s) không được sớm hơn "%s" (%s).',
                        $endRow['at']->format('H:i d/m/Y'),
                        $labelRow($row),
                        $row['at']->format('H:i d/m/Y'),
                    );
                }
            }
        }

        // Chuyến không hàng hoặc chuyến đã huỷ không áp dụng ràng buộc quy trình lấy/giao hàng
        $isEmptyRun = (bool) ($trip?->is_empty_run ?? false);
        $hasCancelled = $parsed->contains(fn (array $row): bool => $row['type'] === CheckpointType::Cancelled);

        if ($isEmptyRun || $hasCancelled) {
            return array_values(array_unique($errors));
        }

        // 3. Kiểm tra thứ tự thời gian, thiếu mốc tiền đề và trùng mốc theo từng đơn hàng
        $cargoRows = $parsed->filter(fn (array $row): bool => in_array($row['type'], [
            CheckpointType::ArrivedPickup,
            CheckpointType::LeftPickup,
            CheckpointType::ArrivedDelivery,
            CheckpointType::Completed,
        ], true));

        $orderGroups = $cargoRows->groupBy(fn (array $row): int => $row['order_id'] ?? 0);

        // Nếu chuyến đã có End nhưng chưa có bất kỳ mốc cargo nào (chuyến có hàng), báo thiếu mốc
        if ($endRow !== null && $cargoRows->isEmpty() && $trip !== null && $trip->orders()->exists()) {
            $errors[] = 'Chuyến có hàng đã có mốc "Kết thúc xe" nhưng đang thiếu các mốc lấy hàng và giao hàng.';

            return array_values(array_unique($errors));
        }

        $deliveryPointsByOrder = $orderIds !== []
            ? OrderDeliveryPoint::query()
                ->with('location:id,code,name')
                ->whereIn('order_id', $orderIds)
                ->orderBy('sequence')
                ->get()
                ->groupBy('order_id')
            : collect();

        foreach ($orderGroups as $groupOrderId => $groupRows) {
            /** @var Collection<int, array<string, mixed>> $groupRows */
            $orderPrefix = ($groupOrderId > 0 && isset($orderCodes[$groupOrderId]) && $orderGroups->count() > 1)
                ? "Đơn {$orderCodes[$groupOrderId]}: "
                : '';

            $arrivedPickups = $groupRows->where('type', CheckpointType::ArrivedPickup)->values();
            $leftPickups = $groupRows->where('type', CheckpointType::LeftPickup)->values();
            $arrivedDeliveries = $groupRows->where('type', CheckpointType::ArrivedDelivery)->values();
            $completeds = $groupRows->where('type', CheckpointType::Completed)->values();

            // 3a. Trùng mốc lấy hàng
            if ($arrivedPickups->count() > 1) {
                $errors[] = "{$orderPrefix}Bị trùng mốc \"Đến lấy hàng\" ({$arrivedPickups->count()} dòng).";
            }
            if ($leftPickups->count() > 1) {
                $errors[] = "{$orderPrefix}Bị trùng mốc \"Rời lấy hàng\" ({$leftPickups->count()} dòng).";
            }

            $arrivedPickup = $arrivedPickups->sortBy(fn (array $r): int => $r['at']->getTimestamp())->first();
            $leftPickup = $leftPickups->sortBy(fn (array $r): int => $r['at']->getTimestamp())->first();

            // 3b. Thiếu mốc tiền đề & thứ tự thời gian chặng lấy hàng
            if ($leftPickup !== null && $arrivedPickup === null) {
                $errors[] = "{$orderPrefix}Đang thiếu mốc \"Đến lấy hàng\" trước mốc \"Rời lấy hàng\".";
            }
            if ($arrivedPickup !== null && $leftPickup !== null && $leftPickup['at']->lt($arrivedPickup['at'])) {
                $errors[] = sprintf(
                    '%sMốc "Rời lấy hàng" (%s) không được sớm hơn "Đến lấy hàng" (%s).',
                    $orderPrefix,
                    $leftPickup['at']->format('H:i d/m/Y'),
                    $arrivedPickup['at']->format('H:i d/m/Y'),
                );
            }

            // 3c. Đã vào chặng giao hàng thì bắt buộc phải có đủ mốc lấy hàng
            if ($arrivedDeliveries->isNotEmpty() || $completeds->isNotEmpty()) {
                if ($arrivedPickup === null) {
                    $errors[] = "{$orderPrefix}Đang thiếu mốc \"Đến lấy hàng\" trước khi giao hàng.";
                }
                if ($leftPickup === null) {
                    $errors[] = "{$orderPrefix}Đang thiếu mốc \"Rời lấy hàng\" trước khi giao hàng.";
                }
            }

            // 3d. Trùng mốc giao hàng theo từng điểm giao
            foreach ($arrivedDeliveries->groupBy(fn (array $r): int => $r['delivery_point_id'] ?? 0) as $dpId => $dpRows) {
                if ($dpRows->count() > 1) {
                    $dpName = $dpId > 0 ? ($dpLabels[$dpId] ?? "DP#{$dpId}") : 'chưa chọn điểm';
                    $errors[] = "{$orderPrefix}Điểm giao \"{$dpName}\" bị trùng mốc \"Đến giao hàng\" ({$dpRows->count()} dòng).";
                }
            }
            foreach ($completeds->groupBy(fn (array $r): int => $r['delivery_point_id'] ?? 0) as $dpId => $dpRows) {
                if ($dpRows->count() > 1) {
                    $dpName = $dpId > 0 ? ($dpLabels[$dpId] ?? "DP#{$dpId}") : 'chưa chọn điểm';
                    $errors[] = "{$orderPrefix}Điểm giao \"{$dpName}\" bị trùng mốc \"Hoàn thành\" ({$dpRows->count()} dòng).";
                }
            }

            // 3e. Thứ tự thời gian: Đến giao hàng >= Rời lấy hàng (hoặc Đến lấy hàng)
            $pickupAnchor = $leftPickup ?? $arrivedPickup;
            foreach ($arrivedDeliveries as $arrDel) {
                if ($pickupAnchor !== null && $arrDel['at']->lt($pickupAnchor['at'])) {
                    $errors[] = sprintf(
                        '%sMốc "%s" (%s) không được sớm hơn "%s" (%s).',
                        $orderPrefix,
                        $labelRow($arrDel),
                        $arrDel['at']->format('H:i d/m/Y'),
                        $pickupAnchor['type']->getLabel(),
                        $pickupAnchor['at']->format('H:i d/m/Y'),
                    );
                }
            }

            // 3f. Mỗi mốc Hoàn thành phải có mốc Đến giao hàng tương ứng và >= mốc Đến giao hàng đó
            foreach ($completeds as $comp) {
                $compDpId = $comp['delivery_point_id'];
                $matchingArr = $compDpId !== null
                    ? $arrivedDeliveries->first(fn (array $r): bool => $r['delivery_point_id'] === $compDpId)
                    : $arrivedDeliveries->first();

                if ($matchingArr === null) {
                    $dpSuffix = $compDpId !== null && isset($dpLabels[$compDpId])
                        ? " \"{$dpLabels[$compDpId]}\""
                        : '';
                    $errors[] = "{$orderPrefix}Điểm giao{$dpSuffix} đã có mốc \"Hoàn thành\" nhưng đang thiếu mốc \"Đến giao hàng\".";

                    if ($pickupAnchor !== null && $comp['at']->lt($pickupAnchor['at'])) {
                        $errors[] = sprintf(
                            '%sMốc "%s" (%s) không được sớm hơn "%s" (%s).',
                            $orderPrefix,
                            $labelRow($comp),
                            $comp['at']->format('H:i d/m/Y'),
                            $pickupAnchor['type']->getLabel(),
                            $pickupAnchor['at']->format('H:i d/m/Y'),
                        );
                    }

                    continue;
                }

                if ($comp['at']->lt($matchingArr['at'])) {
                    $errors[] = sprintf(
                        '%sMốc "%s" (%s) không được sớm hơn "%s" (%s).',
                        $orderPrefix,
                        $labelRow($comp),
                        $comp['at']->format('H:i d/m/Y'),
                        $labelRow($matchingArr),
                        $matchingArr['at']->format('H:i d/m/Y'),
                    );
                }
            }

            // 3g. Nếu đã có Kết thúc xe (End): không được thiếu Hoàn thành ở điểm đã đến hoặc bỏ sót điểm giao
            if ($endRow !== null) {
                if ($completeds->isEmpty()) {
                    $errors[] = "{$orderPrefix}Chuyến đã có mốc \"Kết thúc xe\" nhưng đang thiếu mốc \"Hoàn thành\".";
                }

                foreach ($arrivedDeliveries as $arrDel) {
                    $arrDpId = $arrDel['delivery_point_id'];
                    $hasComp = $arrDpId !== null
                        ? $completeds->contains(fn (array $r): bool => $r['delivery_point_id'] === $arrDpId)
                        : $completeds->isNotEmpty();

                    if (! $hasComp) {
                        $dpSuffix = $arrDpId !== null && isset($dpLabels[$arrDpId])
                            ? " \"{$dpLabels[$arrDpId]}\""
                            : '';
                        $errors[] = "{$orderPrefix}Điểm giao{$dpSuffix} đã có \"Đến giao hàng\" nhưng thiếu mốc \"Hoàn thành\" trước khi kết thúc xe.";
                    }
                }

                // Với đơn nhiều điểm giao (hoặc có danh sách điểm giao): đảm bảo không bỏ sót điểm nào khi đã End
                $orderDps = $deliveryPointsByOrder->get($groupOrderId, collect());
                if ($orderDps->count() > 1) {
                    foreach ($orderDps as $dp) {
                        /** @var OrderDeliveryPoint $dp */
                        $hasArr = $arrivedDeliveries->contains(fn (array $r): bool => $r['delivery_point_id'] === $dp->id);
                        $hasComp = $completeds->contains(fn (array $r): bool => $r['delivery_point_id'] === $dp->id);
                        $dpName = $dp->location?->code ?? $dp->location?->name ?? "DP#{$dp->id}";

                        if (! $hasArr && ! $hasComp) {
                            $errors[] = "{$orderPrefix}Đơn đã kết thúc xe nhưng điểm giao \"{$dpName}\" đang thiếu mốc \"Đến giao hàng\" và \"Hoàn thành\".";
                        }
                    }
                }
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * Kiểm tra thứ tự thời gian và thiếu mốc tiền đề trong modal "Mốc thời gian đơn" (TripStatisticsReport).
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    public function validateSummaryTimestamps(Order $order, array $data): array
    {
        $errors = [];
        $now = now();

        $timeA = filled($data['summary_loading_at'] ?? null) ? $this->parseDateTime($data['summary_loading_at']) : null;
        $timeB = filled($data['summary_departed_at'] ?? null) ? $this->parseDateTime($data['summary_departed_at']) : null;

        if ($timeA !== null && $timeA->gt($now)) {
            $errors[] = sprintf('Thời gian "Đóng hàng" (%s) không được lớn hơn hiện tại.', $timeA->format('H:i d/m/Y'));
        }
        if ($timeB !== null && $timeB->gt($now)) {
            $errors[] = sprintf('Thời gian "Xe chạy" (%s) không được lớn hơn hiện tại.', $timeB->format('H:i d/m/Y'));
        }
        if ($timeB !== null && $timeA === null) {
            $errors[] = 'Đã nhập mốc "Xe chạy" nhưng đang thiếu mốc "Đóng hàng".';
        }
        if ($timeA !== null && $timeB !== null && $timeB->lt($timeA)) {
            $errors[] = sprintf(
                'Thời gian "Xe chạy" (%s) không được sớm hơn "Đóng hàng" (%s).',
                $timeB->format('H:i d/m/Y'),
                $timeA->format('H:i d/m/Y'),
            );
        }

        $pickupAnchor = $timeB ?? $timeA;
        $pickupAnchorLabel = $timeB !== null ? 'Xe chạy' : 'Đóng hàng';

        $order->loadMissing('deliveryPoints.location');
        $isMultiPoint = $order->deliveryPoints->count() > 1;

        if ($isMultiPoint && ! empty($data['delivery_points']) && is_array($data['delivery_points'])) {
            foreach ($order->deliveryPoints->sortBy('sequence') as $dp) {
                $pointTimes = $data['delivery_points'][$dp->id] ?? null;
                if (! is_array($pointTimes)) {
                    continue;
                }

                $dpName = $dp->location?->code ?? $dp->location?->name ?? "Điểm #{$dp->sequence}";
                $timeC = filled($pointTimes['arrived_at'] ?? null) ? $this->parseDateTime($pointTimes['arrived_at']) : null;
                $timeD = filled($pointTimes['delivered_at'] ?? null) ? $this->parseDateTime($pointTimes['delivered_at']) : null;

                $this->validateDeliveryPair(
                    $errors,
                    $now,
                    $timeA,
                    $timeB,
                    $pickupAnchor,
                    $pickupAnchorLabel,
                    $timeC,
                    $timeD,
                    " ({$dpName})",
                );
            }
        } else {
            $timeC = filled($data['summary_arrived_at'] ?? null) ? $this->parseDateTime($data['summary_arrived_at']) : null;
            $timeD = filled($data['summary_unloaded_at'] ?? null) ? $this->parseDateTime($data['summary_unloaded_at']) : null;

            $this->validateDeliveryPair(
                $errors,
                $now,
                $timeA,
                $timeB,
                $pickupAnchor,
                $pickupAnchorLabel,
                $timeC,
                $timeD,
                '',
            );
        }

        return array_values(array_unique($errors));
    }

    /**
     * @param  list<string>  $errors
     */
    private function validateDeliveryPair(
        array &$errors,
        Carbon $now,
        ?Carbon $timeA,
        ?Carbon $timeB,
        ?Carbon $pickupAnchor,
        string $pickupAnchorLabel,
        ?Carbon $timeC,
        ?Carbon $timeD,
        string $dpSuffix,
    ): void {
        if ($timeC !== null && $timeC->gt($now)) {
            $errors[] = sprintf('Thời gian "Đến nơi%s" (%s) không được lớn hơn hiện tại.', $dpSuffix, $timeC->format('H:i d/m/Y'));
        }
        if ($timeD !== null && $timeD->gt($now)) {
            $errors[] = sprintf('Thời gian "Hạ hàng%s" (%s) không được lớn hơn hiện tại.', $dpSuffix, $timeD->format('H:i d/m/Y'));
        }

        if ($timeC !== null || $timeD !== null) {
            if ($timeA === null) {
                $errors[] = 'Đang thiếu mốc "Đóng hàng" trước khi giao hàng.';
            }
            if ($timeB === null) {
                $errors[] = 'Đang thiếu mốc "Xe chạy" trước khi giao hàng.';
            }
        }

        if ($timeC !== null && $pickupAnchor !== null && $timeC->lt($pickupAnchor)) {
            $errors[] = sprintf(
                'Thời gian "Đến nơi%s" (%s) không được sớm hơn "%s" (%s).',
                $dpSuffix,
                $timeC->format('H:i d/m/Y'),
                $pickupAnchorLabel,
                $pickupAnchor->format('H:i d/m/Y'),
            );
        }

        if ($timeD !== null && $timeC === null) {
            $errors[] = "Đã nhập mốc \"Hạ hàng{$dpSuffix}\" nhưng đang thiếu mốc \"Đến nơi{$dpSuffix}\".";
        }

        if ($timeC !== null && $timeD !== null && $timeD->lt($timeC)) {
            $errors[] = sprintf(
                'Thời gian "Hạ hàng%s" (%s) không được sớm hơn "Đến nơi%s" (%s).',
                $dpSuffix,
                $timeD->format('H:i d/m/Y'),
                $dpSuffix,
                $timeC->format('H:i d/m/Y'),
            );
        } elseif ($timeD !== null && $timeC === null && $pickupAnchor !== null && $timeD->lt($pickupAnchor)) {
            $errors[] = sprintf(
                'Thời gian "Hạ hàng%s" (%s) không được sớm hơn "%s" (%s).',
                $dpSuffix,
                $timeD->format('H:i d/m/Y'),
                $pickupAnchorLabel,
                $pickupAnchor->format('H:i d/m/Y'),
            );
        }
    }

    /**
     * @param  list<int>  $dpIds
     * @return array<int, string>
     */
    private function loadDeliveryPointLabels(array $dpIds): array
    {
        if ($dpIds === []) {
            return [];
        }

        return OrderDeliveryPoint::query()
            ->with('location:id,code,name')
            ->whereIn('id', $dpIds)
            ->get()
            ->mapWithKeys(fn (OrderDeliveryPoint $dp): array => [
                $dp->id => $dp->location?->code ?? $dp->location?->name ?? "DP#{$dp->id}",
            ])
            ->all();
    }

    private function parseDateTime(mixed $value): ?Carbon
    {
        if ($value instanceof DateTimeInterface) {
            return Carbon::instance($value)->second(0);
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->second(0);
        } catch (\Throwable) {
            return null;
        }
    }
}
