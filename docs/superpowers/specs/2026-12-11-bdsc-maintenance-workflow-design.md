# Nối Lịch bảo dưỡng – Công việc bảo dưỡng – Chuyến BDSC

Ngày: 2026-12-11 · Trạng thái: đã duyệt thiết kế, chờ lập kế hoạch triển khai

## Bối cảnh

Hiện có 3 phân hệ chạy độc lập:

| | Lịch bảo dưỡng (`vehicle_maintenance_schedules`) | Công việc bảo dưỡng (`vehicle_maintenance_jobs`) | Chuyến BDSC (`trips.is_bdsc`) |
|---|---|---|---|
| Vai trò | Định mức km / ngày | Một lần thực hiện: chi phí, garage, km | Đưa xe đi xưởng / đăng kiểm |
| Liên kết | 1 lịch – n job (`schedule_id`) | Không biết chuyến | Không biết job / lịch |

Lỗ hổng:

1. Các trường của Lịch (`km_next_trigger`, `date_next_trigger`, `alert_status`, `last_triggered_at`, `auto_create_job`) chỉ là ô nhập tay, không có code nào tính.
2. `km_current` của Lịch nhập tay, không dùng `vehicles.current_mileage`.
3. `CreateBdscTripAction::createBdscTrip()` chỉ tạo `Trip`; không sinh Job, không cập nhật Lịch; `Vehicle::latestMaintenance()` không bao giờ có dữ liệu từ luồng thực tế.
4. Hai enum cho cùng khái niệm: `MaintenanceType` (chuyến) và `MaintenanceJobType` (job / lịch).

## Mục tiêu

Tại tab **Kế hoạch BDSC** của Bảng kiểm soát (`/app/vehicle-dispatch-board?activeTab=bdsc_plan`):

- Tạo **Công việc bảo dưỡng / sửa chữa** → sinh ngay 1 chuyến BDSC tương ứng.
- Tạo **Lịch bảo dưỡng / sửa chữa** → sinh Job + chuyến cho **lần đến hạn kế tiếp**; luôn chỉ có tối đa 1 Job mở cho mỗi lịch.
- Job hoàn thành theo **hai bước**: chuyến tới xưởng chưa phải xong; nhân viên bấm "Hoàn thành BDSC" nhập chi phí → lịch đặt lại mốc và sinh lần kế tiếp.

Ngoài phạm vi: cảnh báo đến hạn chạy hằng ngày theo km (`alert_status`, `auto_create_job`), sửa form ở menu Công việc / Lịch cũ.

## Quyết định đã chốt

| Câu hỏi | Chọn |
|---|---|
| Lịch sinh chuyến khi nào | Sinh ngay cho lần kế tiếp; hoàn thành thì sinh lần sau |
| Ánh xạ loại | Xem bảng dưới; Đăng ký / Bảo hiểm không sinh chuyến |
| Job hoàn thành | Hai bước, qua action "Hoàn thành BDSC" |

### Ánh xạ loại

| `MaintenanceJobType` | Sinh chuyến | `MaintenanceType` của chuyến |
|---|---|---|
| `PeriodicMaintenance` — Bảo dưỡng định kỳ | Có | `Maintenance` |
| `Repair` — Sửa chữa | Có | `Repair` |
| `Inspection` — đổi nhãn thành **Đăng kiểm** | Có | `Inspection` |
| `Registration` — Đăng ký | Không | — |
| `Insurance` — Bảo hiểm | Không | — |

Ánh xạ đặt trong `MaintenanceJobType::tripMaintenanceType(): ?MaintenanceType` (null = không sinh chuyến).

## Phần 1 — Dữ liệu và luồng trạng thái

### Dữ liệu

- Migration: thêm `trips.maintenance_job_id` (nullable, FK → `vehicle_maintenance_jobs`, `nullOnDelete`, có index).
- `Trip::maintenanceJob(): BelongsTo`; `VehicleMaintenanceJob::trips(): HasMany`; thêm `maintenance_job_id` vào `$fillable` của `Trip`.
- `CreateBdscTripAction::createBdscTrip()` nhận thêm khoá tuỳ chọn `maintenance_job_id` trong `$data` và ghi vào mảng `create`.
- `MaintenanceJobType::Inspection` đổi nhãn thành "Đăng kiểm"; giá trị lưu DB giữ nguyên `inspection`.
- Lịch / Job không thêm cột. `km_current`, `km_next_trigger`, `date_next_trigger`, `last_service_date`, `last_triggered_at` do hệ thống ghi.

### `App\Services\Maintenance\MaintenanceWorkflowService`

| Hàm | Hành vi |
|---|---|
| `createJobWithTrip(array $jobData, array $tripData, ?int $userId): VehicleMaintenanceJob` | Transaction: tạo Job (`Pending`); gọi `CreateBdscTripAction::createBdscTrip()` với `maintenance_job_id`, `maintenance_types = [job_type->tripMaintenanceType()]`, `planned_at = planned_date`. Loại không sinh chuyến → `InvalidArgumentException`, rollback. |
| `createScheduleWithFirstJob(array $scheduleData, array $tripData, ?int $userId): VehicleMaintenanceSchedule` | Transaction: tạo Lịch với `km_current = vehicle.current_mileage`, `km_next_trigger = km_current + km_interval` (nếu theo km), `date_next_trigger` = ngày dự kiến lần đầu (mặc định hôm nay + `date_interval_days`); gọi `createJobWithTrip` với `schedule_id`; ghi `last_triggered_at`. |
| `completeJob(VehicleMaintenanceJob $job, array $data): VehicleMaintenanceJob` | Transaction + `lockForUpdate` trên Job: bỏ qua nếu đã `Completed`. Ghi `status = Completed`, `completed_at`, `actual_cost`, `garage`, `technician`, `km_at_service`, `notes`. Nếu có Lịch đang `is_active`: `last_service_date = completed_at`, `km_current = km_at_service`, tính lại `km_next_trigger` / `date_next_trigger` từ mốc này, ghi `next_service_date` của Job, rồi sinh Job + chuyến lần kế tiếp (chuyến lặp lại điểm đi / điểm đến của chuyến trước, chưa gán lái). |

Ràng buộc chống trùng: trước khi sinh Job cho Lịch, kiểm tra Lịch không có Job ở `Pending` / `InProgress` / `Overdue`.

### Luồng trạng thái (`TripObserver::updated`, chỉ khi `maintenance_job_id` khác null và `status` thay đổi)

| Chuyến | Job (nếu chưa `Completed`) |
|---|---|
| `Pending` → trạng thái đang chạy | `InProgress` |
| → `Completed` (tới xưởng) | Giữ nguyên |
| → `Cancelled` | `Pending` (điều độ tạo lại chuyến cho Job được) |

Chuyến không có `maintenance_job_id`: không đổi gì.

## Phần 2 — Giao diện

### Tab Kế hoạch BDSC

Thanh nút: `[Tạo chuyến đi sửa chữa]` (giữ) `[+ Công việc BDSC]` `[+ Lịch BDSC]`. Gắn vào `VehicleDispatchBoard` như nút cũ: `openX()` → `mountAction`, action `->after(fn () => $this->dataVersion++)`. Quyền: `create Trip` và `create VehicleMaintenanceJob` / `VehicleMaintenanceSchedule`.

Hai action mới đặt cạnh `CreateBdscTripAction` (`app/Filament/Resources/Trips/Actions/`), dùng lại các trường chuyến của nó (điểm đi, điểm đến có tạo nhanh địa điểm BDSC, `VehiclePicker`, `DriverPicker`).

**Modal "Tạo công việc bảo dưỡng / sửa chữa"** — 2 tab:
- Công việc: Tiêu đề, Loại (3 loại sinh chuyến), Ưu tiên, Ngày dự kiến, Chi phí dự kiến, Garage, Mô tả.
- Chuyến đi: Điểm đi, Điểm đến, Phương tiện, Lái xe (để trống → vào Kế hoạch BDSC).

Thông báo: "Đã tạo công việc #… và chuyến BDSC #…".

**Modal "Tạo lịch bảo dưỡng / sửa chữa"** — 2 tab:
- Lịch: Tên, Loại, Ưu tiên, Kiểu kích hoạt (km / ngày / cả hai), Km định kỳ và Số ngày định kỳ hiện theo kiểu kích hoạt, Bắt buộc, Garage.
- Chuyến lần đầu: Điểm đi, Điểm đến, Phương tiện, Lái xe, Ngày dự kiến lần đầu (mặc định hôm nay + số ngày định kỳ).

### Action "Hoàn thành BDSC"

Action trên từng dòng của bảng Công việc bảo dưỡng, hiện khi Job ở `Pending` / `InProgress` / `Overdue`. Form: Ngày hoàn thành (mặc định hôm nay), Km lúc làm (mặc định `end_km` chuyến gần nhất, nếu không có thì `vehicle.current_mileage`), Chi phí thực tế, Garage, Kỹ thuật viên, Ghi chú. Job thuộc Lịch: hiện chú thích "Lần kế tiếp: ~xx.xxx km / dd/mm/yyyy — sẽ tự tạo chuyến". Gọi `MaintenanceWorkflowService::completeJob`.

### Hiển thị liên kết

- Thẻ chuyến ở tab Kế hoạch BDSC: nhãn "Công việc #…" hoặc "Lịch: <tên>" khi có `maintenance_job_id`.
- Bảng Công việc bảo dưỡng: cột "Chuyến" (mã chuyến mới nhất, link tới chuyến).

## Phần 3 — Test

File mới `tests/Feature/MaintenanceWorkflowTest.php` (Pest, factory, theo `tests/Feature/BdscTripWorkflowTest.php`).

Tạo:
- Job → đúng 1 chuyến BDSC: `maintenance_job_id`, `maintenance_types`, `planned_at`; không lái → nằm trong `bdscPlan()`.
- Có lái → gán ca và gửi thông báo (fake `DriverNotificationService`).
- Loại Đăng ký / Bảo hiểm → lỗi, không tạo Job lẫn chuyến.
- Lịch theo km → `km_next_trigger = current_mileage + km_interval`, 1 Job (`schedule_id`) + 1 chuyến.
- Lịch theo ngày / cả hai → `date_next_trigger` và `planned_at` đúng.

Luồng trạng thái:
- Chuyến bắt đầu → Job `InProgress`; hoàn thành → vẫn `InProgress`; huỷ → `Pending`.
- Chuyến không có `maintenance_job_id` → không tác động.

Hoàn thành:
- Job lẻ → lưu chi phí, km, `completed_at`; không sinh gì thêm.
- Job thuộc Lịch → Lịch cập nhật mốc từ km / ngày sửa xong, sinh đúng 1 Job + 1 chuyến lần kế tiếp.
- Hoàn thành hai lần / Lịch còn Job mở → không sinh trùng.

Giao diện (Livewire):
- Hai action trên `VehicleDispatchBoard` mount + submit được; thiếu quyền thì không thấy.
- "Hoàn thành BDSC" chỉ hiện ở trạng thái mở.

Chạy: `php artisan test --compact tests/Feature/MaintenanceWorkflowTest.php tests/Feature/BdscTripWorkflowTest.php`, rồi `vendor/bin/pint --dirty --format agent`.
