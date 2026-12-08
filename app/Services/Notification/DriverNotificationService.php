<?php

namespace App\Services\Notification;

use App\Models\DriverShift;
use App\Models\Order;
use App\Models\OvertimeRegistration;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\AndroidConfig;
use Kreait\Firebase\Messaging\ApnsConfig;
use Kreait\Firebase\Messaging\CloudMessage;
use Kreait\Firebase\Messaging\Notification as FirebaseNotification;
use Throwable;

class DriverNotificationService
{
    protected ?Messaging $messaging = null;

    public function __construct(mixed $messaging = null)
    {
        if ($messaging instanceof Messaging) {
            $this->messaging = $messaging;
        }
    }

    public function setMessaging(?Messaging $messaging): self
    {
        $this->messaging = $messaging;

        return $this;
    }

    /**
     * Lấy instance Firebase Messaging khi cần thiết (Lazy Loading).
     */
    protected function getMessaging(): ?Messaging
    {
        if ($this->messaging !== null) {
            return $this->messaging;
        }

        try {
            if (app()->bound(Messaging::class)) {
                $this->messaging = app(Messaging::class);
            } elseif (app()->bound('firebase.messaging')) {
                $this->messaging = app('firebase.messaging');
            }
        } catch (Throwable $e) {
            Log::debug('Firebase Messaging not initialized: '.$e->getMessage());
        }

        return $this->messaging;
    }

    /**
     * Gửi push notification khi chuyến đi được phát lệnh (chưa dùng: mỗi chuyến chỉ 1 đơn, phát lệnh theo đơn).
     */
    public function sendTripDispatched(Trip $trip, int $orderCount = 0): bool
    {
        $driver = $this->resolveDriverForTrip($trip);

        if ($driver === null) {
            Log::info("DriverNotification: Chuyến #{$trip->trip_code} chưa có lái xe để gửi thông báo.");

            return false;
        }

        $summary = $this->formatTripSummary($trip);
        $title = "Lệnh vận chuyển mới: {$summary}";
        $body = "Bạn có lệnh vận chuyển mới ({$summary}) cần thực hiện trong ca.";

        $data = [
            'type' => 'trip_dispatched',
            'trip_id' => (string) $trip->id,
            'trip_code' => (string) $trip->trip_code,
            'order_count' => (string) $orderCount,
        ];

        return $this->sendToDriver($driver, $title, $body, $data);
    }

    /**
     * Gửi push notification khi tạo chuyến không hàng (CreateEmptyRunAction).
     */
    public function sendEmptyRunDispatched(Trip $trip): bool
    {
        $driver = $this->resolveDriverForTrip($trip);

        if ($driver === null) {
            Log::info("DriverNotification: Chuyến không hàng #{$trip->trip_code} chưa có lái xe để gửi thông báo.");

            return false;
        }

        $summary = $this->formatTripSummary($trip, emptyRunFallback: true);
        $title = "Chuyến không hàng mới: {$summary}";
        $body = "Bạn được gán chuyến không hàng mới ({$summary}) cần thực hiện trong ca.";

        $data = [
            'type' => 'empty_run_dispatched',
            'trip_id' => (string) $trip->id,
            'trip_code' => (string) $trip->trip_code,
            'is_empty_run' => 'true',
        ];

        return $this->sendToDriver($driver, $title, $body, $data);
    }

    /**
     * Gửi push notification khi phân công chuyến BDSC cho lái xe.
     */
    public function sendBdscTripDispatched(Trip $trip): bool
    {
        $driver = $this->resolveDriverForTrip($trip);

        if ($driver === null) {
            Log::info("DriverNotification: Chuyến BDSC #{$trip->trip_code} chưa có lái xe để gửi thông báo.");

            return false;
        }

        $trip->loadMissing(['startLocation', 'endLocation', 'vehicle']);
        $from = $trip->startLocation?->code;
        $to = $trip->endLocation?->name ?? $trip->endLocation?->code;
        $route = ($from && $to) ? "{$from} → {$to}" : ($to ?? $from ?? $trip->trip_code);
        $types = $trip->maintenanceTypesText();
        $typeLabel = $types !== '' ? " [{$types}]" : '';

        $title = "Chuyến BDSC mới: {$route}";
        $body = "Xe {$trip->vehicle?->plate_number}{$typeLabel} — {$route}".($trip->note ? ". Ghi chú: {$trip->note}" : '');

        $data = [
            'type' => 'bdsc_trip_dispatched',
            'trip_id' => (string) $trip->id,
            'trip_code' => (string) $trip->trip_code,
            'is_bdsc' => 'true',
            'is_empty_run' => 'true',
        ];

        return $this->sendToDriver($driver, $title, $body, $data);
    }

    /**
     * Gửi push notification khi một đơn hàng được gán và gửi ngay (createSingleOrder / send_immediately).
     */
    public function sendOrderAssigned(Order $order, ?Trip $trip = null): bool
    {
        if ($trip === null && $order->trip_id !== null) {
            $trip = $order->trip ?? Trip::query()->find($order->trip_id);
        }

        $driver = null;
        if ($trip !== null) {
            $driver = $this->resolveDriverForTrip($trip);
        }

        if ($driver === null && $order->driver_id !== null) {
            $driver = User::query()->find($order->driver_id);
        }

        if ($driver === null) {
            Log::info("DriverNotification: Đơn hàng {$order->order_code} chưa có lái xe để gửi thông báo.");

            return false;
        }

        $summary = $this->formatOrderSummary($order, $trip);
        $title = "Đơn hàng mới: {$summary}";
        $body = "Bạn vừa nhận lệnh vận chuyển mới ({$summary}).";

        $data = [
            'type' => 'order_sent',
            'order_id' => (string) $order->id,
            'order_code' => (string) $order->order_code,
            'trip_id' => (string) ($trip?->id ?? $order->trip_id ?? ''),
            'trip_code' => (string) ($trip?->trip_code ?? $order->trip?->trip_code ?? ''),
        ];

        return $this->sendToDriver($driver, $title, $body, $data);
    }

    /**
     * Gửi push khi điều hành sửa danh sách điểm giao của đơn đang nằm trong chuyến,
     * để app tài xế tải lại màn hình Chi tiết chuyến.
     */
    public function sendOrderDeliveryPointsUpdated(Order $order): bool
    {
        $trip = $order->trip ?? ($order->trip_id !== null ? Trip::query()->find($order->trip_id) : null);
        $driver = $trip !== null ? $this->resolveDriverForTrip($trip) : null;

        if ($driver === null) {
            Log::info("DriverNotification: Đơn hàng {$order->order_code} chưa có lái xe để gửi thông báo cập nhật điểm giao.");

            return false;
        }

        $summary = $this->formatOrderSummary($order, $trip);
        $title = "Đơn hàng {$order->order_code} vừa cập nhật điểm giao";
        $body = "Điểm giao của đơn ({$summary}) vừa thay đổi. Mở lại chuyến để xem chi tiết.";

        $data = [
            'type' => 'order_updated',
            'order_id' => (string) $order->id,
            'order_code' => (string) $order->order_code,
            'trip_id' => (string) ($trip->id ?? ''),
            'trip_code' => (string) ($trip->trip_code ?? ''),
        ];

        return $this->sendToDriver($driver, $title, $body, $data);
    }

    /**
     * Gửi push khi điều hành sửa chuyến từ web (mốc hành trình, km, điểm giao theo mốc),
     * để app tài xế tải lại màn hình Chi tiết chuyến.
     */
    public function sendTripUpdated(Trip $trip): bool
    {
        $driver = $this->resolveDriverForTrip($trip);

        if ($driver === null) {
            Log::info("DriverNotification: Chuyến #{$trip->trip_code} chưa có lái xe để gửi thông báo cập nhật chuyến.");

            return false;
        }

        $summary = $this->formatTripSummary($trip);
        $title = "Chuyến đi vừa cập nhật: {$summary}";
        $body = "Chuyến ({$summary}) vừa được điều hành cập nhật. Mở lại chuyến để xem chi tiết.";

        $data = [
            'type' => 'trip_updated',
            'trip_id' => (string) $trip->id,
            'trip_code' => (string) $trip->trip_code,
        ];

        return $this->sendToDriver($driver, $title, $body, $data);
    }

    /**
     * Gửi push notification khi chuyến đi được bàn giao cho tài xế mới sau khi đảo lái (DriverSwapAction / ReassignDriverAction).
     */
    public function sendTripDriverSwapped(Trip $trip, User $newDriver, ?User $oldDriver = null, float $handoverKm = 0): bool
    {
        $orderCount = $trip->orders()->count();
        $summary = $this->formatTripSummary($trip);
        $fromText = $oldDriver ? " từ tài xế {$oldDriver->name}" : '';
        $kmText = $handoverKm > 0 ? ' (Km bàn giao: '.number_format($handoverKm, 0, ',', '.').')' : '';

        $title = "Bàn giao chuyến đi: {$summary}";
        $body = "Bạn nhận bàn giao ({$summary}){$fromText}{$kmText}.";

        $data = [
            'type' => 'trip_driver_swapped',
            'trip_id' => (string) $trip->id,
            'trip_code' => (string) $trip->trip_code,
            'order_count' => (string) $orderCount,
            'handover_km' => (string) $handoverKm,
            'from_driver_id' => (string) ($oldDriver?->id ?? ''),
            'from_driver_name' => (string) ($oldDriver?->name ?? ''),
        ];

        return $this->sendToDriver($newDriver, $title, $body, $data);
    }

    /**
     * Gửi push notification cho tài xế cũ khi chuyến đi đã được chuyển giao cho tài xế mới.
     */
    public function sendTripDriverSwapHandover(Trip $trip, User $oldDriver, ?User $newDriver = null): bool
    {
        $summary = $this->formatTripSummary($trip);
        $toText = $newDriver ? " cho tài xế {$newDriver->name}" : '';
        $title = "Đã chuyển giao chuyến: {$summary}";
        $body = "Chuyến ({$summary}) đã được bàn giao{$toText}.";

        $data = [
            'type' => 'trip_driver_swap_handover',
            'trip_id' => (string) $trip->id,
            'trip_code' => (string) $trip->trip_code,
            'to_driver_id' => (string) ($newDriver?->id ?? ''),
            'to_driver_name' => (string) ($newDriver?->name ?? ''),
        ];

        return $this->sendToDriver($oldDriver, $title, $body, $data);
    }

    /**
     * Gửi push notification khi chuyến đi được điều phối lại cho tài xế mới (ReassignTransportAction / TripsTable edit).
     */
    public function sendTripReassigned(Trip $trip, User $newDriver, ?User $oldDriver = null, int $orderCount = 0): bool
    {
        $count = $orderCount > 0 ? $orderCount : $trip->orders()->count();
        $summary = $this->formatTripSummary($trip);
        $fromText = $oldDriver ? " (điều phối từ tài xế {$oldDriver->name})" : '';
        $title = "Điều phối chuyến đi: {$summary}";
        $body = "Bạn được gán thực hiện ({$summary}){$fromText}.";

        $data = [
            'type' => 'trip_reassigned',
            'trip_id' => (string) $trip->id,
            'trip_code' => (string) $trip->trip_code,
            'order_count' => (string) $count,
        ];

        return $this->sendToDriver($newDriver, $title, $body, $data);
    }

    /**
     * Gửi push notification cho tài xế cũ khi chuyến đi bị huỷ gán / chuyển sang lái xe khác.
     */
    public function sendTripUnassigned(Trip $trip, User $oldDriver): bool
    {
        $summary = $this->formatTripSummary($trip);
        $title = "Hủy gán chuyến đi: {$summary}";
        $body = "Chuyến ({$summary}) đã được điều phối lại cho phương tiện/lái xe khác.";

        $data = [
            'type' => 'trip_unassigned',
            'trip_id' => (string) $trip->id,
            'trip_code' => (string) $trip->trip_code,
        ];

        return $this->sendToDriver($oldDriver, $title, $body, $data);
    }

    /**
     * Gửi push notification khi chuyến đi bị huỷ (CancelTripAction).
     */
    public function sendTripCancelled(Trip $trip, ?string $reason = null): bool
    {
        $driver = $this->resolveDriverForTrip($trip);

        if ($driver === null) {
            Log::info("DriverNotification: Chuyến #{$trip->trip_code} đã huỷ không có lái xe để gửi thông báo.");

            return false;
        }

        $summary = $this->formatTripSummary($trip);
        $reasonText = filled($reason) ? " Lý do: {$reason}" : '';
        $title = "Huỷ chuyến đi: {$summary}";
        $body = "Chuyến ({$summary}) đã bị huỷ.{$reasonText}";

        $data = [
            'type' => 'trip_cancelled',
            'trip_id' => (string) $trip->id,
            'trip_code' => (string) $trip->trip_code,
            'reason' => (string) ($reason ?? ''),
        ];

        return $this->sendToDriver($driver, $title, $body, $data);
    }

    /**
     * Gửi push notification khi đơn hàng bị huỷ (CancelOrderAction).
     */
    public function sendOrderCancelled(Order $order, ?string $reason = null): bool
    {
        $trip = $order->trip_id ? ($order->trip ?? Trip::query()->find($order->trip_id)) : null;

        $driver = null;
        if ($trip !== null) {
            $driver = $this->resolveDriverForTrip($trip);
        }

        if ($driver === null && $order->driver_id !== null) {
            $driver = User::query()->find($order->driver_id);
        }

        if ($driver === null) {
            Log::info("DriverNotification: Đơn hàng {$order->order_code} đã huỷ không có lái xe để gửi thông báo.");

            return false;
        }

        $summary = $this->formatOrderSummary($order, $trip);
        $reasonText = filled($reason) ? " Lý do: {$reason}" : '';
        $title = "Huỷ đơn hàng: {$summary}";
        $body = "Đơn hàng ({$summary}) đã bị huỷ.{$reasonText}";

        $data = [
            'type' => 'order_cancelled',
            'order_id' => (string) $order->id,
            'order_code' => (string) $order->order_code,
            'trip_id' => (string) ($trip?->id ?? $order->trip_id ?? ''),
            'reason' => (string) ($reason ?? ''),
        ];

        return $this->sendToDriver($driver, $title, $body, $data);
    }

    /**
     * Gửi push notification khi lệnh vận chuyển đơn hàng bị thu hồi (UnsendOrderAction).
     */
    public function sendOrderRecalled(Order $order): bool
    {
        $trip = $order->trip_id ? ($order->trip ?? Trip::query()->find($order->trip_id)) : null;

        $driver = null;
        if ($trip !== null) {
            $driver = $this->resolveDriverForTrip($trip);
        }

        if ($driver === null && $order->driver_id !== null) {
            $driver = User::query()->find($order->driver_id);
        }

        if ($driver === null) {
            Log::info("DriverNotification: Đơn hàng {$order->order_code} đã thu hồi không có lái xe để gửi thông báo.");

            return false;
        }

        $summary = $this->formatOrderSummary($order, $trip);
        $title = "Thu hồi lệnh đơn hàng: {$summary}";
        $body = "Lệnh vận chuyển ({$summary}) đã được thu hồi.";

        $data = [
            'type' => 'order_recalled',
            'order_id' => (string) $order->id,
            'order_code' => (string) $order->order_code,
            'trip_id' => (string) ($trip?->id ?? $order->trip_id ?? ''),
        ];

        return $this->sendToDriver($driver, $title, $body, $data);
    }

    /**
     * Gửi push notification khi điều hành xác nhận cập nhật hoặc từ chối báo cáo sai lệch số Km.
     */
    public function sendTripKmUpdated(Trip $trip, ?float $updatedKm = null, ?string $adminNote = null, bool $rejected = false): bool
    {
        $trip->refresh()->loadMissing(['vehicle', 'driver', 'shift.driver']);
        $driver = $this->resolveDriverForTrip($trip);

        if ($driver === null) {
            Log::info("DriverNotification: Chuyến #{$trip->trip_code} không có lái xe để gửi thông báo cập nhật Km.");

            return false;
        }

        $effectiveKm = $updatedKm ?? ($trip->vehicle?->current_mileage !== null ? (float) $trip->vehicle->current_mileage : null);
        $kmFormatted = $effectiveKm !== null ? number_format($effectiveKm, 0, ',', '.').' km' : '';
        $summary = $this->formatTripSummary($trip);
        $noteText = filled($adminNote) ? ($rejected ? " Lý do: {$adminNote}" : " Ghi chú: {$adminNote}") : '';

        if ($rejected) {
            $title = "Từ chối báo sai Km: {$summary}";
            $kmSuffix = $kmFormatted !== '' ? " Km xe hiện tại: {$kmFormatted}." : '';
            $body = "Báo cáo sai lệch Km ({$summary}) đã bị từ chối.{$kmSuffix}{$noteText}";
        } else {
            $title = "Đã cập nhật số Km: {$summary}";
            $kmSuffix = $kmFormatted !== '' ? " thành {$kmFormatted}" : '';
            $body = "Điều hành đã cập nhật số Km ({$summary}){$kmSuffix}.{$noteText}";
        }

        $data = [
            'type' => $rejected ? 'trip_km_rejected' : 'trip_km_updated',
            'trip_id' => (string) $trip->id,
            'trip_code' => (string) $trip->trip_code,
            'vehicle_km' => (string) ($trip->vehicle?->current_mileage ?? $effectiveKm ?? ''),
            'corrected_km' => (string) ($effectiveKm ?? ''),
        ];

        return $this->sendToDriver($driver, $title, $body, $data);
    }

    /**
     * Chuẩn hoá chuỗi hiển thị thống nhất cho chuyến: Mã đơn • BSX • Điểm đi → Điểm đến.
     */
    protected function formatTripSummary(Trip $trip, bool $emptyRunFallback = false): string
    {
        $trip->loadMissing([
            'vehicle',
            'startLocation',
            'endLocation',
            'orders.pickupLocation',
            'orders.deliveryPoints.location',
        ]);

        $orderCodes = $trip->orders
            ->pluck('order_code')
            ->filter()
            ->values()
            ->implode(', ');

        $primaryLabel = match (true) {
            $orderCodes !== '' => $orderCodes,
            $emptyRunFallback && $trip->trip_code !== null => "#{$trip->trip_code}",
            $trip->is_empty_run => $trip->trip_code ? "#{$trip->trip_code}" : 'Chuyến không hàng',
            $trip->trip_code !== null => "#{$trip->trip_code}",
            default => "#{$trip->id}",
        };

        $plate = $trip->vehicle?->plate_number;
        $route = $this->extractTripRoute($trip);

        return collect([$primaryLabel, $plate, $route])
            ->filter(fn (?string $part): bool => filled($part))
            ->implode(' • ');
    }

    /**
     * Chuẩn hoá chuỗi hiển thị thống nhất cho đơn hàng: Mã đơn • BSX • Điểm đi → Điểm đến.
     */
    protected function formatOrderSummary(Order $order, ?Trip $trip = null): string
    {
        $order->loadMissing(['pickupLocation', 'deliveryPoints.location', 'trip.vehicle']);
        $trip?->loadMissing(['vehicle', 'startLocation', 'endLocation']);

        $plate = $trip?->vehicle?->plate_number ?? $order->trip?->vehicle?->plate_number;
        $route = $this->extractOrderRoute($order) ?? ($trip ? $this->extractTripRoute($trip) : null);

        return collect([$order->order_code, $plate, $route])
            ->filter(fn (?string $part): bool => filled($part))
            ->implode(' • ');
    }

    protected function extractOrderRoute(Order $order): ?string
    {
        $codes = [];

        $pickup = $order->pickupLocation?->code ?? $order->pickup_address;
        if (filled($pickup)) {
            $codes[] = $pickup;
        }

        foreach ($order->deliveryPoints->sortBy('sequence') as $dp) {
            $dest = $dp->location?->code ?? $dp->address;
            if (filled($dest)) {
                $codes[] = $dest;
            }
        }

        return $this->joinDedupedCodes($codes);
    }

    protected function extractTripRoute(Trip $trip): ?string
    {
        if ($trip->orders->isNotEmpty()) {
            $codes = [];
            foreach ($trip->orders->sortBy('planned_loading_at') as $order) {
                $pickup = $order->pickupLocation?->code ?? $order->pickup_address;
                if (filled($pickup)) {
                    $codes[] = $pickup;
                }
                foreach ($order->deliveryPoints->sortBy('sequence') as $dp) {
                    $dest = $dp->location?->code ?? $dp->address;
                    if (filled($dest)) {
                        $codes[] = $dest;
                    }
                }
            }

            $joined = $this->joinDedupedCodes($codes);
            if ($joined !== null) {
                return $joined;
            }
        }

        $from = $trip->startLocation?->code;
        $to = $trip->endLocation?->code;

        if (filled($from) && filled($to)) {
            return "{$from} → {$to}";
        }

        return $from ?? $to;
    }

    /**
     * @param  list<string>  $codes
     */
    protected function joinDedupedCodes(array $codes): ?string
    {
        $deduped = [];
        foreach ($codes as $code) {
            if ($deduped === [] || end($deduped) !== $code) {
                $deduped[] = $code;
            }
        }

        return count($deduped) >= 2
            ? implode(' → ', $deduped)
            : ($deduped[0] ?? null);
    }

    /**
     * Gửi push notification khi đăng ký tăng cường được xác nhận.
     */
    public function sendOvertimeConfirmed(OvertimeRegistration $registration): bool
    {
        $driver = $registration->driver;

        if ($driver === null) {
            return false;
        }

        $shiftLabel = $registration->shift_type?->getLabel() ?? $registration->shift_type;
        $dateFormatted = $registration->overtime_date ? $registration->overtime_date->format('d/m/Y') : '';

        $title = 'Xác nhận tăng cường';
        $body = "Xác nhận {$driver->name} tăng cường {$shiftLabel} ngày {$dateFormatted}";

        $data = [
            'type' => 'overtime_confirmed',
            'overtime_registration_id' => (string) $registration->id,
            'shift_type' => (string) ($registration->shift_type?->value ?? $registration->shift_type),
            'overtime_date' => $registration->overtime_date ? $registration->overtime_date->format('Y-m-d') : '',
        ];

        return $this->sendToDriver($driver, $title, $body, $data);
    }

    /**
     * Gửi push notification khi đăng ký tăng cường bị từ chối.
     */
    public function sendOvertimeRejected(OvertimeRegistration $registration): bool
    {
        $driver = $registration->driver;

        if ($driver === null) {
            return false;
        }

        $title = 'Đăng ký tăng cường';
        $body = 'Đăng ký không thành công, ca tăng cường đã đủ người';

        $data = [
            'type' => 'overtime_rejected',
            'overtime_registration_id' => (string) $registration->id,
        ];

        return $this->sendToDriver($driver, $title, $body, $data);
    }

    /**
     * Gửi notification trực tiếp tới một User (Lái xe).
     *
     * @param  array<string, mixed>  $data
     */
    public function sendToDriver(User $driver, string $title, string $body, array $data = []): bool
    {
        $token = $driver->fcm_token;

        if (blank($token)) {
            Log::info("DriverNotification: Lái xe {$driver->name} (ID: {$driver->id}) chưa đăng ký FCM token.");

            return false;
        }

        // Hỗ trợ Expo Push Token (Simulator + máy thật qua Expo Push Server)
        if (str_starts_with($token, 'ExponentPushToken[') || str_starts_with($token, 'ExpoPushToken[')) {
            return $this->sendViaExpoPush($driver, $token, $title, $body, $data);
        }

        // Phát hiện APNs Device Token (hex 64 ký tự) — không hợp lệ cho FCM, xóa và cảnh báo
        if (ctype_xdigit($token) && strlen($token) === 64) {
            Log::warning("DriverNotification: Lái xe {$driver->name} (ID: {$driver->id}) đang dùng APNs Device Token thay vì FCM/Expo token. Token đã bị xóa, yêu cầu app cập nhật lại.");
            $driver->update([
                'fcm_token' => null,
                'fcm_token_updated_at' => null,
            ]);

            return false;
        }

        return $this->sendViaFcm($driver, $token, $title, $body, $data);
    }

    /**
     * Gửi thông báo qua Expo Push Server (Dành cho iOS Simulator / Expo Go).
     *
     * @param  array<string, mixed>  $data
     */
    protected function sendViaExpoPush(User $driver, string $token, string $title, string $body, array $data = []): bool
    {
        try {
            $response = Http::acceptJson()
                ->timeout(10)
                ->post('https://exp.host/--/api/v2/push/send', [
                    'to' => $token,
                    'title' => $title,
                    'body' => $body,
                    'data' => $data,
                    'sound' => 'default',
                    'channelId' => 'orders',
                    'priority' => 'high',
                ]);

            // Expo trả HTTP 200 kể cả khi từ chối thông báo: kết quả thật nằm ở data.status của ticket
            if ($response->successful() && $response->json('data.status') === 'ok') {
                Log::info("DriverNotification (Expo/Simulator): Đã gửi thông báo tới lái xe {$driver->name} ({$title})");

                return true;
            }

            $error = $response->json('data.details.error') ?? $response->json('errors.0.code');
            Log::warning("DriverNotification (Expo/Simulator): Expo từ chối thông báo tới {$driver->name} [{$error}]: ".$response->body());

            // App đã gỡ hoặc token hết hạn → xóa token để app đăng ký lại
            if ($error === 'DeviceNotRegistered') {
                $driver->update([
                    'fcm_token' => null,
                    'fcm_token_updated_at' => null,
                ]);
            }

            return false;
        } catch (Throwable $e) {
            Log::warning("DriverNotification (Expo/Simulator): Gửi thông báo tới lái xe {$driver->name} thất bại: ".$e->getMessage());

            return false;
        }
    }

    /**
     * Gửi thông báo qua Firebase Cloud Messaging (FCM v1).
     *
     * @param  array<string, mixed>  $data
     */
    protected function sendViaFcm(User $driver, string $token, string $title, string $body, array $data = []): bool
    {
        $messaging = $this->getMessaging();

        if ($messaging === null) {
            Log::warning("DriverNotification: Không thể kết nối Firebase Messaging để gửi cho {$driver->name} (Vui lòng cấu hình FIREBASE_CREDENTIALS).");

            return false;
        }

        try {
            $stringData = [];
            foreach ($data as $key => $val) {
                $stringData[(string) $key] = is_scalar($val) ? (string) $val : json_encode($val);
            }

            $message = CloudMessage::new()
                ->withToken($token)
                ->withNotification(FirebaseNotification::create($title, $body))
                ->withData($stringData)
                ->withAndroidConfig(AndroidConfig::fromArray([
                    'priority' => 'high',
                    'notification' => [
                        'sound' => 'default',
                        'channel_id' => 'orders',
                    ],
                ]))
                ->withApnsConfig(ApnsConfig::fromArray([
                    'payload' => [
                        'aps' => [
                            'sound' => 'default',
                            'badge' => 1,
                        ],
                    ],
                ]));

            $messaging->send($message);

            Log::info("DriverNotification: Đã gửi thông báo tới lái xe {$driver->name} ({$title})");

            return true;
        } catch (Throwable $e) {
            Log::warning("DriverNotification: Gửi thông báo tới lái xe {$driver->name} thất bại: ".$e->getMessage());

            // Nếu token không hợp lệ hoặc đã hết hạn, xóa token cũ
            if (str_contains($e->getMessage(), 'Requested entity was not found') ||
                str_contains($e->getMessage(), 'Unregistered') ||
                str_contains($e->getMessage(), 'InvalidArgumentException') ||
                str_contains($e->getMessage(), 'not a valid FCM registration token')) {
                Log::info("DriverNotification: Đã xóa FCM token không hợp lệ của lái xe {$driver->name} (ID: {$driver->id}).");
                $driver->update([
                    'fcm_token' => null,
                    'fcm_token_updated_at' => null,
                ]);
            }

            return false;
        }
    }

    /**
     * Tìm lái xe tương ứng với chuyến đi.
     */
    protected function resolveDriverForTrip(Trip $trip): ?User
    {
        if ($trip->driver !== null) {
            return $trip->driver;
        }

        if ($trip->driver_id !== null) {
            $driver = User::query()->find($trip->driver_id);
            if ($driver !== null) {
                return $driver;
            }
        }

        if ($trip->shift !== null && $trip->shift->driver !== null) {
            return $trip->shift->driver;
        }

        if ($trip->shift_id !== null) {
            $shift = $trip->shift ?? DriverShift::query()->find($trip->shift_id);
            if ($shift?->driver !== null) {
                return $shift->driver;
            }
        }

        if ($trip->vehicle !== null && $trip->vehicle->current_driver_id !== null) {
            return User::query()->find($trip->vehicle->current_driver_id);
        }

        if ($trip->vehicle_id !== null) {
            $vehicle = Vehicle::query()->find($trip->vehicle_id);
            if ($vehicle?->current_driver_id !== null) {
                return User::query()->find($vehicle->current_driver_id);
            }
        }

        return null;
    }
}
