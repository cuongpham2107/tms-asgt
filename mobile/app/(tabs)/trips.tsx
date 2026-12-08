import { useState, useMemo, useCallback } from "react";
import {
    View,
    Text,
    TextInput,
    StyleSheet,
    FlatList,
    TouchableOpacity,
    RefreshControl,
    ScrollView,
    ActivityIndicator,
} from "react-native";
import { useRouter, useFocusEffect } from "expo-router";
import { useAuth } from "../../src/lib/auth";
import { api, getStatsPeriodDates } from "../../src/lib/api";
import { clearNotificationBadge, useRefreshOnNotification } from "../../src/lib/notifications";
import { Ionicons } from "@expo/vector-icons";

const statusConfig: Record<
    string,
    { icon: string; bg: string; text: string; label: string }
> = {
    pending: {
        icon: "time-outline",
        bg: "#F3F4F6",
        text: "#6B7280",
        label: "Chờ",
    },
    started: {
        icon: "play-circle-outline",
        bg: "#FEF3C7",
        text: "#D97706",
        label: "Đang chạy",
    },
    arrived_pickup: {
        icon: "cube-outline",
        bg: "#FEF3C7",
        text: "#D97706",
        label: "Đến lấy",
    },
    delivering: {
        icon: "car-outline",
        bg: "#DBEAFE",
        text: "#2563EB",
        label: "Đang giao",
    },
    arrived_delivery: {
        icon: "location-outline",
        bg: "#FEF3C7",
        text: "#D97706",
        label: "Đến giao",
    },
    delivered: {
        icon: "checkmark-done",
        bg: "#D1FAE5",
        text: "#059669",
        label: "Đã giao",
    },
    completed: {
        icon: "checkmark-circle",
        bg: "#D1FAE5",
        text: "#059669",
        label: "Hoàn thành",
    },
    driver_swap: {
        icon: "swap-horizontal",
        bg: "#E0E7FF",
        text: "#4F46E5",
        label: "Đảo lái",
    },
    return_trip: {
        icon: "arrow-undo",
        bg: "#FEE2E2",
        text: "#DC2626",
        label: "Quay đầu",
    },
    cancelled: {
        icon: "close-circle",
        bg: "#FEE2E2",
        text: "#DC2626",
        label: "Huỷ",
    },
};

const IN_PROGRESS_STATUSES = [
    "started",
    "arrived_pickup",
    "delivering",
    "arrived_delivery",
    "return_trip",
];

const tabs = [
    { key: "all", label: "Tất cả" },
    { key: "started", label: "Đang chạy", color: "#D97706" },
    { key: "pending", label: "Chờ chạy", color: "#6B7280" },
    { key: "delivered", label: "Đã giao", color: "#059669" },
    { key: "completed", label: "Hoàn thành", color: "#059669" },
    { key: "driver_swap", label: "Đảo lái", color: "#4F46E5" },
    { key: "cancelled", label: "Huỷ", color: "#DC2626" },
];

const periods = [
    { key: "today", label: "Hôm nay" },
    { key: "week", label: "Tuần này" },
    { key: "month", label: "Tháng này" },
    { key: "last_month", label: "Tháng trước" },
];

const fmt = (v: any) => (v != null ? parseInt(v).toLocaleString("vi-VN") : "-");
const formatDateTimeHM = (val: string | null | undefined) => {
    if (!val) return "";
    const d = new Date(val);
    if (isNaN(d.getTime())) return "";
    const pad = (n: number) => String(n).padStart(2, "0");
    return `${pad(d.getHours())}:${pad(d.getMinutes())} ${pad(d.getDate())}/${pad(d.getMonth() + 1)}/${d.getFullYear()}`;
};

export default function TripsScreen() {
    const { token, shift } = useAuth();
    const router = useRouter();
    const [activeTrips, setActiveTrips] = useState<any[]>([]);
    const [historyTrips, setHistoryTrips] = useState<any[]>([]);
    const [trips, setTrips] = useState<any[]>([]);
    const [loading, setLoading] = useState(true);
    const [refreshing, setRefreshing] = useState(false);
    const [activeTab, setActiveTab] = useState("all");
    const [activePeriod, setActivePeriod] = useState("today");
    const [search, setSearch] = useState("");
    const [page, setPage] = useState(1);
    const [hasMore, setHasMore] = useState(false);
    const [loadingMore, setLoadingMore] = useState(false);
    const userId = shift?.driver?.id;

    const mergeTrips = (active: any[], history: any[]) => {
        const map = new Map<string, any>();
        active.forEach((t) => map.set(String(t.id), t));
        history.forEach((t) => map.set(String(t.id), t));
        return Array.from(map.values());
    };

    const load = async (period = activePeriod) => {
        if (!token) return;
        try {
            const { from, to } = getStatsPeriodDates(period);
            setPage(1);
            const [activeRes, historyRes] = await Promise.all([
                api.trips.active(token).catch(() => ({ data: [] })),
                api.trips
                    .history(
                        {
                            page: 1,
                            per_page: 20,
                            from_date: from,
                            to_date: to,
                        },
                        token,
                    )
                    .catch(() => ({ data: [], meta: {} })),
            ]);
            const act = activeRes.data || [];
            const hist = historyRes.data || [];
            setActiveTrips(act);
            setHistoryTrips(hist);
            setTrips(mergeTrips(act, hist));
            const currentPage = historyRes.meta?.current_page ?? 1;
            const lastPage = historyRes.meta?.last_page ?? 1;
            setHasMore(currentPage < lastPage);
        } finally {
            setLoading(false);
        }
    };

    useFocusEffect(
        useCallback(() => {
            clearNotificationBadge();
            load(activePeriod);
        }, [token, activePeriod]),
    );

    // Tự động tải lại khi có Push Notification hoặc mở lại app
    useRefreshOnNotification(
        useCallback(() => {
            load(activePeriod);
        }, [token, activePeriod]),
    );

    const onRefresh = async () => {
        setRefreshing(true);
        await load(activePeriod);
        setRefreshing(false);
    };

    const loadMore = async () => {
        if (loading || loadingMore || !hasMore || !token) return;
        setLoadingMore(true);
        const nextPage = page + 1;
        const { from, to } = getStatsPeriodDates(activePeriod);
        const historyRes = await api.trips
            .history(
                {
                    page: nextPage,
                    per_page: 20,
                    from_date: from,
                    to_date: to,
                },
                token,
            )
            .catch(() => null);

        if (historyRes?.data && historyRes.data.length > 0) {
            const newHist = historyRes.data;
            setHistoryTrips((prev) => {
                const existingIds = new Set(prev.map((t) => t.id));
                const filteredNew = newHist.filter(
                    (t: any) => !existingIds.has(t.id),
                );
                const updated = [...prev, ...filteredNew];
                setTrips(mergeTrips(activeTrips, updated));
                return updated;
            });
            setPage(nextPage);
            const currentPage = historyRes.meta?.current_page ?? nextPage;
            const lastPage = historyRes.meta?.last_page ?? nextPage;
            setHasMore(currentPage < lastPage);
        } else {
            setHasMore(false);
        }
        setLoadingMore(false);
    };

    const filtered = useMemo(() => {
        let result = trips;
        if (activeTab !== "all") {
            if (activeTab === "started") {
                result = result.filter((t) =>
                    IN_PROGRESS_STATUSES.includes(t.status),
                );
            } else {
                result = result.filter((t) => t.status === activeTab);
            }
        }
        // Period filter
        const { from, to } = getStatsPeriodDates(activePeriod);
        if (from && to) {
            const pad = (n: number) => String(n).padStart(2, "0");
            result = result.filter((t) => {
                const raw = t.started_at || t.completed_at || t.created_at;
                if (!raw) return true;
                const d = new Date(raw);
                if (isNaN(d.getTime())) return true;
                const date = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
                return date >= from && date <= to;
            });
        }
        if (search.trim()) {
            const q = search.toLowerCase();
            result = result.filter(
                (t) =>
                    (t.trip_code || "").toLowerCase().includes(q) ||
                    (t.vehicle?.plate_number || "").toLowerCase().includes(q),
            );
        }
        // Sort:
        // Priority 0: Đang chạy (started, delivering, return_trip, ...)
        // Priority 1: Chờ chạy (pending)
        // Priority 2: Đã kết thúc / huỷ / đổi lái (completed, cancelled, driver_swap)
        const getPriority = (t: any) => {
            if (["completed", "cancelled", "driver_swap"].includes(t.status)) return 2;
            if (t.status === "pending") return 1;
            return 0; // Chuyến đang thực hiện
        };

        return result.sort((a: any, b: any) => {
            const pA = getPriority(a);
            const pB = getPriority(b);
            if (pA !== pB) return pA - pB;

            // Chuyến active (đang chạy hoặc chờ chạy): sắp xếp FIFO theo thời gian gửi lệnh (sent_at || created_at)
            if (pA < 2) {
                const timeA = new Date(a.sent_at || a.created_at || 0).getTime();
                const timeB = new Date(b.sent_at || b.created_at || 0).getTime();
                return timeA - timeB;
            }

            // Chuyến lịch sử (đã kết thúc / huỷ): mới nhất lên trên
            const timeA = new Date(a.completed_at || a.started_at || a.created_at || 0).getTime();
            const timeB = new Date(b.completed_at || b.started_at || b.created_at || 0).getTime();
            return timeB - timeA;
        });
    }, [trips, activeTab, activePeriod, search]);

    const counts = useMemo(() => {
        let periodTrips = trips;
        const { from, to } = getStatsPeriodDates(activePeriod);
        if (from && to) {
            const pad = (n: number) => String(n).padStart(2, "0");
            periodTrips = periodTrips.filter((t) => {
                const raw = t.started_at || t.completed_at || t.created_at;
                if (!raw) return true;
                const d = new Date(raw);
                if (isNaN(d.getTime())) return true;
                const date = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
                return date >= from && date <= to;
            });
        }
        const c: Record<string, number> = { all: periodTrips.length };
        periodTrips.forEach((t) => {
            const s = t.status || "?";
            if (IN_PROGRESS_STATUSES.includes(s)) {
                c["started"] = (c["started"] || 0) + 1;
            }
            c[s] = (c[s] || 0) + 1;
        });
        return c;
    }, [trips, activePeriod]);

    return (
        <View style={s.container}>
            <View style={s.tabsWrap}>
                <ScrollView
                    horizontal
                    showsHorizontalScrollIndicator={false}
                    contentContainerStyle={s.tabsScroll}
                >
                    {tabs.map((t) => {
                        const active = activeTab === t.key;
                        return (
                            <TouchableOpacity
                                key={t.key}
                                style={[
                                    s.tab,
                                    active && {
                                        backgroundColor: t.color || "#4F46E5",
                                    },
                                ]}
                                onPress={() => setActiveTab(t.key)}
                                activeOpacity={0.7}
                            >
                                <Text
                                    style={[
                                        s.tabText,
                                        active && { color: "#fff" },
                                    ]}
                                >
                                    {t.label} ({counts[t.key] || 0})
                                </Text>
                            </TouchableOpacity>
                        );
                    })}
                </ScrollView>
            </View>
            <View style={s.searchWrap}>
                <Ionicons name="search-outline" size={18} color="#9CA3AF" />
                <TextInput
                    style={s.searchInput}
                    placeholder="Tìm mã chuyến, biển số..."
                    placeholderTextColor="#9CA3AF"
                    value={search}
                    onChangeText={setSearch}
                    clearButtonMode="while-editing"
                />
            </View>
            <FlatList
                data={filtered}
                keyExtractor={(t) => String(t.id)}
                keyboardShouldPersistTaps="handled"
                keyboardDismissMode="on-drag"
                onEndReached={loadMore}
                onEndReachedThreshold={0.3}
                ListHeaderComponent={
                    <View style={{ marginBottom: 6 }}>
                        <ScrollView
                            horizontal
                            showsHorizontalScrollIndicator={false}
                            contentContainerStyle={{ gap: 6 }}
                        >
                            {periods.map((p) => {
                                const active = activePeriod === p.key;
                                return (
                                    <TouchableOpacity
                                        key={p.key}
                                        style={[
                                            s.periodTab,
                                            active && {
                                                backgroundColor: "#4F46E5",
                                            },
                                        ]}
                                        onPress={() => setActivePeriod(p.key)}
                                        activeOpacity={0.7}
                                    >
                                        <Text
                                            style={[
                                                s.periodText,
                                                active && { color: "#fff" },
                                            ]}
                                        >
                                            {p.label}
                                        </Text>
                                    </TouchableOpacity>
                                );
                            })}
                        </ScrollView>
                    </View>
                }
                ListFooterComponent={
                    <>
                        {loadingMore && (
                            <View
                                style={{
                                    paddingVertical: 14,
                                    alignItems: "center",
                                }}
                            >
                                <ActivityIndicator
                                    size="small"
                                    color="#4F46E5"
                                />
                                <Text
                                    style={{
                                        color: "#6B7280",
                                        fontSize: 12,
                                        marginTop: 4,
                                    }}
                                >
                                    Đang tải thêm chuyến...
                                </Text>
                            </View>
                        )}
                        {!hasMore && filtered.length > 0 && (
                            <View
                                style={{
                                    paddingVertical: 12,
                                    alignItems: "center",
                                }}
                            >
                                <Text
                                    style={{
                                        color: "#9CA3AF",
                                        fontSize: 12,
                                    }}
                                >
                                    Đã hiển thị tất cả ({filtered.length}) chuyến
                                </Text>
                            </View>
                        )}
                    </>
                }
                refreshControl={
                    <RefreshControl
                        refreshing={refreshing}
                        onRefresh={onRefresh}
                        tintColor="#4F46E5"
                    />
                }
                contentContainerStyle={{ padding: 16, paddingTop: 8 }}
                ListEmptyComponent={
                    <View style={s.empty}>
                        <Ionicons
                            name="car-outline"
                            size={56}
                            color="#E5E7EB"
                        />
                        <Text style={s.emptyText}>
                            {loading ? "Đang tải..." : "Không có chuyến nào"}
                        </Text>
                    </View>
                }
                renderItem={({ item }) => {
                    const st =
                        statusConfig[item.status] || statusConfig["pending"];
                    const isCurrent =
                        item.status !== "pending" &&
                        item.status !== "driver_swap" &&
                        item.status !== "completed";
                    const isSwapped = userId && item.driver_id !== userId;
                    const handoverKm = isSwapped
                        ? (item.driver_swaps || []).find(
                              (s: any) => s.from_driver_id === userId,
                          )?.handover_km
                        : null;
                    return (
                        <TouchableOpacity
                            style={[
                                s.card,
                                {
                                    borderColor: isCurrent
                                        ? st.text + "40"
                                        : "#F3F4F6",
                                },
                            ]}
                            activeOpacity={0.7}
                            onPress={() =>
                                router.push({
                                    pathname: "/trip-detail",
                                    params: {
                                        id: item.id,
                                        trip: JSON.stringify(item),
                                    },
                                })
                            }
                        >
                            <View style={{ flexDirection: "row", justifyContent: "space-between", alignItems: "center", marginBottom: 6 }}>
                                {(() => {
                                    const codes: string[] = [];
                                    (item.orders || []).forEach((o: any) => {
                                        if (o.pickup_location?.code)
                                            codes.push(o.pickup_location.code);
                                        (o.delivery_points || []).forEach(
                                            (dp: any) => {
                                                if (dp.location?.code)
                                                    codes.push(
                                                        dp.location.code,
                                                    );
                                            },
                                        );
                                    });
                                    if (codes.length === 0 && item.route) {
                                        codes.push(...item.route.split(" → "));
                                    }
                                    const deduped = codes.filter(
                                        (c, i) => i === 0 || c !== codes[i - 1],
                                    );
                                    if (deduped.length > 0)
                                        return (
                                            <View style={[s.routeWrap, { flex: 1, marginRight: 8, marginBottom: 0 }]}>
                                                <Ionicons
                                                    name="navigate"
                                                    size={11}
                                                    color="#4F46E5"
                                                />
                                                <Text
                                                    style={s.routeText}
                                                    numberOfLines={1}
                                                >
                                                    {deduped.join("  →  ")}
                                                </Text>
                                            </View>
                                        );
                                    return <View />;
                                })()}
                                {item.sent_at ? (
                                    <Text style={s.sentTimeTop}>
                                        📤 Gửi: {formatDateTimeHM(item.sent_at)}
                                    </Text>
                                ) : null}
                            </View>
                            <View style={s.topRow}>
                                <View
                                    style={[
                                        s.iconBox,
                                        { backgroundColor: st.bg },
                                    ]}
                                >
                                    <Ionicons
                                        name={st.icon as any}
                                        size={24}
                                        color={st.text}
                                    />
                                </View>
                                <View style={{ flex: 1 }}>
                                    <View
                                        style={{
                                            flexDirection: "row",
                                            alignItems: "center",
                                            gap: 6,
                                        }}
                                    >
                                        <Text style={s.code}>
                                            {item.vehicle?.plate_number ||
                                                "Chưa gán xe"}
                                        </Text>
                                        {item.is_bdsc && (
                                            <View
                                                style={{
                                                    backgroundColor: "#FFEDD5",
                                                    paddingHorizontal: 6,
                                                    paddingVertical: 2,
                                                    borderRadius: 5,
                                                    borderWidth: 1,
                                                    borderColor: "#FDBA74",
                                                }}
                                            >
                                                <Text
                                                    style={{
                                                        fontSize: 10,
                                                        fontWeight: "800",
                                                        color: "#C2410C",
                                                    }}
                                                >
                                                    BDSC
                                                </Text>
                                            </View>
                                        )}
                                        {isCurrent && (
                                            <View
                                                style={{
                                                    backgroundColor: "#10B981",
                                                    paddingHorizontal: 5,
                                                    paddingVertical: 1,
                                                    borderRadius: 4,
                                                }}
                                            >
                                                <Text
                                                    style={{
                                                        fontSize: 9,
                                                        fontWeight: "700",
                                                        color: "#fff",
                                                    }}
                                                >
                                                    ● HIỆN TẠI
                                                </Text>
                                            </View>
                                        )}
                                        {isSwapped && (
                                            <View
                                                style={{
                                                    backgroundColor: "#FEF3C7",
                                                    paddingHorizontal: 5,
                                                    paddingVertical: 1,
                                                    borderRadius: 4,
                                                }}
                                            >
                                                <Text
                                                    style={{
                                                        fontSize: 9,
                                                        fontWeight: "700",
                                                        color: "#D97706",
                                                    }}
                                                >
                                                    ⤿ ĐÃ BÀN GIAO
                                                </Text>
                                            </View>
                                        )}
                                    </View>
                                </View>
                                <View
                                    style={[
                                        s.badge,
                                        { backgroundColor: st.bg },
                                    ]}
                                >
                                    <Text
                                        style={[
                                            s.badgeText,
                                            { color: st.text },
                                        ]}
                                    >
                                        {st.label}
                                    </Text>
                                </View>
                            </View>
                            <Text style={s.kmLine}>
                                📏 {fmt(item.total_km)} km ·{" "}
                                {fmt(item.start_km)} →{" "}
                                {isSwapped && handoverKm != null
                                    ? fmt(handoverKm)
                                    : fmt(item.end_km)}
                            </Text>
                            {item.is_bdsc && (
                                <View style={{ marginTop: 6, gap: 2 }}>
                                    {(item.maintenance_type_labels || []).length > 0 && (
                                        <Text style={{ fontSize: 12, fontWeight: "700", color: "#C2410C" }}>
                                            🔧 {item.maintenance_type_labels.join(" · ")}
                                        </Text>
                                    )}
                                    {!!item.note && (
                                        <Text style={{ fontSize: 12, color: "#4B5563" }} numberOfLines={2}>
                                            📝 {item.note}
                                        </Text>
                                    )}
                                </View>
                            )}
                            {(() => {
                                const loadingTimes = (item.orders || [])
                                    .map((o: any) => o.planned_loading_at)
                                    .filter(Boolean);
                                if (loadingTimes.length === 0) return null;
                                return (
                                    <Text style={s.loadingTime}>
                                        🕐 Đóng hàng:{" "}
                                        {formatDateTimeHM(loadingTimes[0])}
                                    </Text>
                                );
                            })()}
                            {item.orders?.length > 0 && (
                                <ScrollView
                                    horizontal
                                    showsHorizontalScrollIndicator={false}
                                    style={{ marginTop: 8 }}
                                    contentContainerStyle={{ gap: 6 }}
                                >
                                    {item.orders.map((o: any) => {
                                        const oColor =
                                            o.status === "completed"
                                                ? "#059669"
                                                : o.status === "in_transit"
                                                  ? "#D97706"
                                                  : o.status === "driver_swap"
                                                    ? "#8B5CF6"
                                                    : "#6B7280";
                                        return (
                                            <View
                                                key={o.id}
                                                style={{
                                                    flexDirection: "row",
                                                    alignItems: "center",
                                                    backgroundColor:
                                                        oColor + "10",
                                                    paddingHorizontal: 8,
                                                    paddingVertical: 4,
                                                    borderRadius: 8,
                                                    gap: 4,
                                                }}
                                            >
                                                <View
                                                    style={{
                                                        width: 5,
                                                        height: 5,
                                                        borderRadius: 3,
                                                        backgroundColor: oColor,
                                                    }}
                                                />
                                                <Text
                                                    style={{
                                                        fontSize: 11,
                                                        fontWeight: "600",
                                                        color: oColor,
                                                    }}
                                                    numberOfLines={1}
                                                >
                                                    {o.order_code}
                                                </Text>
                                                {o.loaded_km != null && (
                                                    <Text
                                                        style={{
                                                            fontSize: 10,
                                                            color: "#9CA3AF",
                                                        }}
                                                    >
                                                        {fmt(o.loaded_km)}km
                                                    </Text>
                                                )}
                                            </View>
                                        );
                                    })}
                                </ScrollView>
                            )}
                            {item.started_at && (
                                <Text style={s.time}>
                                    🕐{" "}
                                    {new Date(item.started_at).toLocaleString(
                                        "vi-VN",
                                    )}
                                </Text>
                            )}
                        </TouchableOpacity>
                    );
                }}
            />
        </View>
    );
}

const s = StyleSheet.create({
    container: { flex: 1, backgroundColor: "#F9FAFB" },
    tabsWrap: {
        paddingVertical: 8,
        backgroundColor: "#fff",
        borderBottomWidth: 1,
        borderBottomColor: "#F3F4F6",
    },
    tabsScroll: { paddingHorizontal: 12, gap: 6 },
    tab: {
        paddingHorizontal: 14,
        paddingVertical: 7,
        borderRadius: 18,
        backgroundColor: "#F3F4F6",
    },
    tabText: { fontSize: 13, fontWeight: "600", color: "#6B7280" },
    card: {
        backgroundColor: "#fff",
        padding: 16,
        borderRadius: 16,
        borderWidth: 1,
        borderColor: "#F3F4F6",
        marginBottom: 10,
        shadowColor: "#000",
        shadowOpacity: 0.04,
        shadowRadius: 6,
        shadowOffset: { width: 0, height: 1 },
        elevation: 1,
    },
    topRow: {
        flexDirection: "row",
        alignItems: "center",
        gap: 12,
        marginBottom: 14,
    },
    iconBox: {
        width: 44,
        height: 44,
        borderRadius: 14,
        alignItems: "center",
        justifyContent: "center",
    },
    code: { fontSize: 16, fontWeight: "700", color: "#111827" },
    plate: { fontSize: 13, color: "#6B7280", marginTop: 2 },
    badge: { paddingHorizontal: 10, paddingVertical: 3, borderRadius: 8 },
    badgeText: { fontSize: 12, fontWeight: "700" },
    kmLine: { fontSize: 12, color: "#6B7280", marginTop: 8 },
    time: { fontSize: 11, color: "#9CA3AF" },
    routeWrap: {
        flexDirection: "row",
        alignItems: "center",
        gap: 4,
        marginBottom: 10,
    },
    routeText: { fontSize: 11, color: "#4F46E5", fontWeight: "600", flex: 1 },
    loadingTime: { fontSize: 12, color: "#6B7280", marginTop: 4 },
    sentTimeTop: {
        fontSize: 11,
        color: "#4F46E5",
        fontWeight: "600",
    },
    empty: { alignItems: "center", paddingVertical: 48 },
    emptyText: {
        fontSize: 16,
        fontWeight: "600",
        color: "#9CA3AF",
        marginTop: 12,
    },
    searchWrap: {
        flexDirection: "row",
        alignItems: "center",
        marginHorizontal: 16,
        marginTop: 12,
        backgroundColor: "#fff",
        borderRadius: 12,
        paddingHorizontal: 12,
        borderWidth: 1,
        borderColor: "#E5E7EB",
        gap: 8,
    },
    searchInput: {
        flex: 1,
        paddingVertical: 10,
        fontSize: 15,
        color: "#111827",
    },
    periodTab: {
        paddingHorizontal: 14,
        paddingVertical: 6,
        borderRadius: 16,
        backgroundColor: "#F3F4F6",
        height: 28,
        justifyContent: "center",
    },
    periodText: { fontSize: 12, fontWeight: "600", color: "#6B7280" },
});
