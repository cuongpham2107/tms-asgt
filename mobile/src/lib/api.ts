import Constants from "expo-constants";
import { Platform } from "react-native";
import type { AppVersionInfo } from "./version";

// ─── Cấu hình API Laravel ───────────────────────────────────────────
// Build production luôn gọi server thật. Khi chạy dev (__DEV__) gọi Laravel trên máy đang chạy Metro:
// - Mặc định lấy IP máy Metro (cùng mạng LAN với điện thoại), cổng 8000 của `php artisan serve --host=0.0.0.0`.
// - Muốn trỏ chỗ khác thì đặt EXPO_PUBLIC_API_URL trong mobile/.env (ví dụ http://192.168.1.10:8000/api/driver).
const PRODUCTION_API = "https://tms.asgl.net.vn/api/driver";

function devApi(): string {
    if (process.env.EXPO_PUBLIC_API_URL) return process.env.EXPO_PUBLIC_API_URL;

    const metroHost = Constants.expoConfig?.hostUri?.split(":")[0];
    if (metroHost) return `http://${metroHost}:8000/api/driver`;

    // Giả lập Android truy cập máy chủ qua 10.0.2.2, giả lập iOS dùng localhost
    return Platform.OS === "android" ? "http://10.0.2.2:8000/api/driver" : "http://localhost:8000/api/driver";
}

const API = process.env.EXPO_PUBLIC_API_URL || (__DEV__ ? devApi() : PRODUCTION_API);

// ─── Helpers ─────────────────────────────────────────────────────────

/** Mốc bị chặn vì sai vị trí (API trả kèm lỗi 422). */
export interface GeofenceError {
    layer: "vehicle" | "location";
    distance_m: number | null;
    radius_m: number;
    target_code: string | null;
}

let unauthorizedHandler: (() => void) | null = null;

export function setUnauthorizedHandler(handler: (() => void) | null) {
    unauthorizedHandler = handler;
}

async function fetchApi<T>(path: string, token?: string, options?: RequestInit): Promise<T> {
    const headers: Record<string, string> = { Accept: "application/json" };
    if (token) headers["Authorization"] = `Bearer ${token}`;
    if (options?.body && !(options.body instanceof FormData)) headers["Content-Type"] = "application/json";

    const res = await fetch(`${API}${path}`, { ...options, headers });
    const json = await res.json().catch(() => null);

    if (!res.ok) {
        if (res.status === 401 && unauthorizedHandler && Boolean(token) && path !== "/login") {
            unauthorizedHandler();
        }
        let msg = json?.message || json?.error || `HTTP ${res.status}`;
        // Laravel validation errors: { field: [msg1, msg2, ...] }
        if (typeof msg === "object" && !Array.isArray(msg)) {
            msg = Object.values(msg).flat().join("\n");
        }
        const err = new Error(typeof msg === "string" ? msg : JSON.stringify(msg)) as any;
        if (json?.active_trip_id) {
            err.active_trip_id = json.active_trip_id;
        }
        if (json?.geofence) {
            err.geofence = json.geofence as GeofenceError;
        }
        throw err;
    }
    return json as T;
}

// ─── Auth ────────────────────────────────────────────────────────────

export function login(account: string, password: string, fcmToken?: string | null) {
    return fetchApi<{ token: string; shift?: any; app_version?: AppVersionInfo }>("/login", undefined, {
        method: "POST",
        body: JSON.stringify({
            email: account,
            login: account,
            phone: account,
            employee_code: account,
            password,
            // Gửi kèm push token để server gắn thông báo vào đúng tài khoản ngay lúc đăng nhập
            ...(fcmToken ? { fcm_token: fcmToken } : {}),
        }),
    });
}

export function changePassword(
    body: { current_password: string; new_password: string; new_password_confirmation: string },
    token: string,
) {
    return fetchApi<{ message: string }>("/change-password", token, {
        method: "POST",
        body: JSON.stringify(body),
    });
}

export function getStatsPeriodDates(period?: string): { from?: string; to?: string } {
    const pad = (n: number) => String(n).padStart(2, "0");
    const fmtDate = (d: Date) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;

    // Áp dụng quy tắc ca 08:00 sáng -> 08:00 sáng hôm sau: trước 08:00 tính vào ngày ca hôm trước
    const now = new Date();
    const shiftNow = new Date(now.getTime() - 8 * 60 * 60 * 1000);
    const today = fmtDate(shiftNow);

    if (!period || period === "today") {
        return { from: today, to: today };
    }

    if (period === "week") {
        const d = new Date(shiftNow);
        const day = d.getDay();
        d.setDate(d.getDate() - day + (day === 0 ? -6 : 1));
        const endOfWeek = new Date(d);
        endOfWeek.setDate(d.getDate() + 6);
        return { from: fmtDate(d), to: fmtDate(endOfWeek) };
    }

    if (period === "month") {
        const lastDay = new Date(shiftNow.getFullYear(), shiftNow.getMonth() + 1, 0);
        return {
            from: `${shiftNow.getFullYear()}-${pad(shiftNow.getMonth() + 1)}-01`,
            to: fmtDate(lastDay),
        };
    }

    if (period === "last_month") {
        const firstDay = new Date(shiftNow.getFullYear(), shiftNow.getMonth() - 1, 1);
        const lastDay = new Date(shiftNow.getFullYear(), shiftNow.getMonth(), 0);
        return {
            from: fmtDate(firstDay),
            to: fmtDate(lastDay),
        };
    }

    return {};
}

// ─── API endpoints ───────────────────────────────────────────────────

export const api = {
    version: () => fetchApi<AppVersionInfo>("/version"),
    auth: {
        changePassword: (
            body: { current_password: string; new_password: string; new_password_confirmation: string },
            token: string,
        ) => changePassword(body, token),
        logout: (token: string) =>
            fetchApi<{ message: string }>("/logout", token, {
                method: "POST",
            }),
    },
    // Shifts
    shifts: {
        current: (t: string) => fetchApi<{ shift: any }>("/shifts/current", t),
        start: (body: { shift_type: string; vehicle_id?: number | null; start_gps_lat?: number; start_gps_lng?: number }, t: string) =>
            fetchApi<{ shift: any }>("/shifts/start", t, { method: "POST", body: JSON.stringify(body) }),
        end: (t: string) =>
            fetchApi<{ shift: any }>("/shifts/end", t, { method: "POST", body: JSON.stringify({}) }),
        endVehicle: (shiftId: string, kmReading: number, t: string) =>
            fetchApi<{ checkpoint: any; vehicle: any }>(`/shifts/${shiftId}/end-vehicle`, t, {
                method: "POST", body: JSON.stringify({ km_reading: kmReading }),
            }),
        switchVehicle: (body: { new_vehicle_id: number; handover_km: number }, t: string) =>
            fetchApi<{ shift: any }>("/shifts/switch-vehicle", t, { method: "POST", body: JSON.stringify(body) }),
    },

    // Trips
    trips: {
        active: (t: string) => fetchApi<{ data: any[] }>("/trips/active", t),
        history: (params: { page?: number; per_page?: number; from_date?: string; to_date?: string; status?: string; vehicle_id?: number }, t: string) => {
            const qs = new URLSearchParams();
            Object.entries(params).forEach(([k, v]) => { if (v !== undefined) qs.set(k, String(v)); });
            return fetchApi<{ data: any[]; meta: any }>(`/trips/history?${qs}`, t);
        },
        detail: (id: string, t: string) => fetchApi<{ data: any }>(`/trips/${id}`, t),
        complete: (
            tripId: string,
            endKm: number,
            t: string,
            gps?: { gps_lat?: number; gps_lng?: number; gps_accuracy?: number | null },
            handover?: boolean,
        ) =>
            fetchApi<{ data: any }>(`/trips/${tripId}/complete`, t, {
                method: "POST",
                body: JSON.stringify({
                    end_km: endKm,
                    ...gps,
                    ...(handover ? { handover: true } : {}),
                }),
            }),
        checkpoint: async (tripId: string, body: any, t: string) => {
            const hasPhotos = body.photos && Array.isArray(body.photos) && body.photos.length > 0;
            if (hasPhotos) {
                const fd = new FormData();
                if (Platform.OS === "web") {
                    const photoBlobs = await Promise.all(
                        (body.photos as string[]).map(async (uri, i) => {
                            const res = await fetch(uri);
                            const blob = await res.blob();
                            return { blob, i };
                        }),
                    );
                    photoBlobs.forEach(({ blob, i }) =>
                        fd.append(`photos[${i}]`, blob, `photo_${i}.jpg`),
                    );
                } else {
                    (body.photos as string[]).forEach((uri, i) => {
                        fd.append(`photos[${i}]`, {
                            uri,
                            name: `photo_${i}.jpg`,
                            type: "image/jpeg",
                        } as any);
                    });
                }

                Object.entries(body).forEach(([k, v]) => {
                    if (k !== "photos" && v !== undefined && v !== null) {
                        fd.append(k, String(v));
                    }
                });
                return fetchApi<any>(`/trips/${tripId}/checkpoints`, t, { method: "POST", body: fd });
            }
            return fetchApi<any>(`/trips/${tripId}/checkpoints`, t, { method: "POST", body: JSON.stringify(body) });
        },
        reportKmIssue: async (tripId: string, body: { reported_km: number; checkpoint_id?: number; note?: string; photo?: string }, t: string) => {
            if (body.photo) {
                const fd = new FormData();
                if (Platform.OS === "web") {
                    const res = await fetch(body.photo);
                    const blob = await res.blob();
                    fd.append("photo", blob, "km_report.jpg");
                } else {
                    fd.append("photo", {
                        uri: body.photo,
                        name: "km_report.jpg",
                        type: "image/jpeg",
                    } as any);
                }
                fd.append("reported_km", String(body.reported_km));
                if (body.checkpoint_id) {
                    fd.append("checkpoint_id", String(body.checkpoint_id));
                }
                if (body.note) {
                    fd.append("note", body.note);
                }
                return fetchApi<any>(`/trips/${tripId}/report-km-issue`, t, { method: "POST", body: fd });
            }
            return fetchApi<any>(`/trips/${tripId}/report-km-issue`, t, {
                method: "POST",
                body: JSON.stringify(body),
            });
        },
    },

    // Orders
    orders: {
        list: (t: string) => fetchApi<{ data: any[]; meta?: any }>("/orders?per_page=50", t),
        detail: (id: string, t: string) => fetchApi<{ data: any }>(`/orders/${id}`, t),
        history: (params: { per_page?: number; from_date?: string; to_date?: string }, t: string) => {
            const qs = new URLSearchParams();
            Object.entries(params).forEach(([k, v]) => { if (v !== undefined) qs.set(k, String(v)); });
            return fetchApi<{ data: any[]; meta: any }>(`/orders/history?${qs}`, t);
        },
        stats: (t: string) => fetchApi<{ data: any }>("/orders/stats", t),
    },

    // Stats
    stats: (period?: string, t?: string) => {
        const token = t;
        const { from, to } = getStatsPeriodDates(period);
        if (from && to) {
            const qs = new URLSearchParams({ from_date: from, to_date: to });
            return fetchApi<{ data: any }>(`/trips/stats?${qs}`, token);
        }
        return fetchApi<{ data: any }>('/trips/stats', token);
    },

    // Vehicles
    vehicles: {
        search: (query: string, t: string) => fetchApi<{ data: any[] }>(`/vehicles/search?q=${encodeURIComponent(query)}`, t),
        shiftOptions: (t: string, query?: string) => {
            const qs = query ? `?q=${encodeURIComponent(query)}` : "";
            return fetchApi<{ data: ShiftVehicleOption[]; suggested_vehicle_id: number | null }>(`/vehicles/shift-options${qs}`, t);
        },
        available: (t: string) => fetchApi<{ data: any[] }>("/vehicles/available", t),
        detail: (id: string, t: string) => fetchApi<{ data: any }>(`/vehicles/${id}`, t),
    },

    // Locations
    locations: (params: { search?: string; area_id?: number; page?: number }, t: string) => {
        const qs = new URLSearchParams();
        if (params.search) qs.set("search", params.search);
        if (params.area_id) qs.set("area_id", String(params.area_id));
        if (params.page) qs.set("page", String(params.page));
        qs.set("per_page", "30");
        return fetchApi<{ data: any[]; current_page: number; last_page: number }>(`/locations?${qs}`, t);
    },

    // FCM Push Token
    updateFcmToken: (fcmToken: string, t: string) =>
        fetchApi<{ success: boolean; message: string }>("/fcm-token", t, {
            method: "POST",
            body: JSON.stringify({ fcm_token: fcmToken }),
        }),

    // Overtime Registration (Đăng ký tăng cường)
    overtime: {
        list: (params: { month?: string } = {}, t: string) => {
            const qs = new URLSearchParams();
            if (params?.month) qs.set("month", params.month);
            const queryStr = qs.toString() ? `?${qs.toString()}` : "";
            return fetchApi<{ data: OvertimeRegistrationResource[] }>(`/overtime-registrations${queryStr}`, t);
        },
        register: (body: { shift_type: string; overtime_date: string; notes?: string }, t: string) =>
            fetchApi<{ data: any; message: string }>("/overtime-registrations", t, {
                method: "POST",
                body: JSON.stringify(body),
            }),
        cancel: (id: number | string, t: string) =>
            fetchApi<{ message: string }>(`/overtime-registrations/${id}`, t, {
                method: "DELETE",
            }),
    },

    // Account (Yêu cầu xóa tài khoản theo chuẩn Apple Guideline 5.1.1v)
    account: {
        requestDelete: (t: string) =>
            fetchApi<{ message: string }>("/account/delete-request", t, {
                method: "POST",
            }),
    },
};

export const PRIVACY_POLICY_URL = "https://tms.asgl.net.vn/privacy-policy";

// ─── Type helpers ────────────────────────────────────────────────────

export interface OvertimeRegistrationResource {
    id: number;
    driver_id: number;
    shift_type: string;
    shift_type_label: string;
    overtime_date: string;
    status: "pending" | "confirmed" | "rejected";
    status_label: string;
    status_color?: string;
    notes: string | null;
    confirmed_at: string | null;
    created_at: string;
}

export interface ShiftVehicleOption {
    id: number;
    plate_number: string;
    vehicle_type: string | null;
    vehicle_type_label: string;
    load_capacity: number | null;
}

export interface ShiftResource {
    id: number;
    shift_type: string;
    selected_vehicle_id?: number | null;
    selected_vehicle?: ShiftVehicleOption | null;
    start_time: string;
    end_time: string | null;
    total_km: string | null;
    total_km_loaded: string | null;
    total_km_empty: string | null;
}

export interface TripResource {
    id: number;
    trip_code: string;
    status: string;
    started_at: string | null;
    completed_at: string | null;
    start_km: string | null;
    end_km: string | null;
    total_km: string | null;
    total_km_loaded: string | null;
    total_km_empty: string | null;
    vehicle?: { plate_number: string; current_mileage: string };
    orders?: OrderResource[];
    checkpoints?: CheckpointResource[];
}

export interface OrderResource {
    id: number;
    order_code: string;
    status: string;
    cargo_name: string | null;
    total_packages: number | null;
    total_weight: string | null;
    pickup_address: string | null;
    loaded_km: string | null;
}

export interface CheckpointResource {
    id: number;
    checkpoint_type: string;
    km_reading: string | null;
    occurred_at: string;
    voice_note: string | null;
    photos?: { url: string }[];
}
