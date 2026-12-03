import React from "react";
import { View, Text, Modal, StyleSheet, TouchableOpacity } from "react-native";
import { Ionicons } from "@expo/vector-icons";
import { cpInfo } from "./CheckpointTimeline";

/**
 * Định dạng số Km hiển thị theo chuẩn dấu chấm phân cách hàng nghìn (VD: 125450 -> "125.450", 125450.5 -> "125.450,5").
 */
export function formatKmDisplay(value: number): string {
    const rounded = Math.round(value * 10) / 10;
    const isInt = Math.abs(rounded - Math.round(rounded)) < 0.001;
    const absVal = Math.abs(isInt ? Math.round(rounded) : rounded);
    const [intPart, decPart] = String(absVal).split(".");
    const formattedInt = intPart.replace(/\B(?=(\d{3})+(?!\d))/g, ".");
    const sign = rounded < 0 ? "-" : "";
    return decPart ? `${sign}${formattedInt},${decPart}` : `${sign}${formattedInt}`;
}

export interface PreviousKmInfo {
    km: number | null;
    label: string;
}

/**
 * Tìm số Km mốc gần nhất trước đó để tính chênh lệch (khớp logic TripKmLimitService ở backend).
 * Ưu tiên checkpoint gần nhất có km_reading, fallback sang start_km của chuyến và km hiện tại của xe.
 */
export function resolvePreviousKm({
    checkpoints = [],
    startKm = null,
    vehicleKm = null,
}: {
    checkpoints?: any[];
    startKm?: number | string | null;
    vehicleKm?: number | string | null;
}): PreviousKmInfo {
    const parsedVehicleKm =
        vehicleKm != null && vehicleKm !== "" && !Number.isNaN(Number(vehicleKm))
            ? Number(vehicleKm)
            : null;
    const parsedStartKm =
        startKm != null && startKm !== "" && !Number.isNaN(Number(startKm)) && Number(startKm) > 0
            ? Number(startKm)
            : null;

    const validCps = (checkpoints || []).filter(
        (cp) =>
            cp &&
            cp.km_reading != null &&
            cp.km_reading !== "" &&
            !Number.isNaN(Number(cp.km_reading)) &&
            Number(cp.km_reading) > 0,
    );

    if (validCps.length > 0) {
        const sorted = [...validCps].sort((a, b) => {
            const timeA = a.occurred_at ? new Date(a.occurred_at).getTime() : 0;
            const timeB = b.occurred_at ? new Date(b.occurred_at).getTime() : 0;
            if (timeA !== timeB) return timeA - timeB;
            return (Number(a.id) || 0) - (Number(b.id) || 0);
        });
        const latest = sorted[sorted.length - 1];
        const latestKm = Number(latest.km_reading);

        if (parsedVehicleKm != null && parsedVehicleKm > latestKm) {
            return { km: parsedVehicleKm, label: "Km xe hiện tại" };
        }

        const cpLabel = cpInfo[latest.checkpoint_type]?.label;
        return {
            km: latestKm,
            label: cpLabel ? `Mốc trước (${cpLabel})` : "Km mốc trước",
        };
    }

    if (parsedStartKm != null) {
        if (parsedVehicleKm != null && parsedVehicleKm > parsedStartKm) {
            return { km: parsedVehicleKm, label: "Km xe hiện tại" };
        }
        return { km: parsedStartKm, label: "Km bắt đầu chuyến" };
    }

    if (parsedVehicleKm != null && parsedVehicleKm > 0) {
        return { km: parsedVehicleKm, label: "Km xe trước đó" };
    }

    return { km: null, label: "Km mốc trước" };
}

/**
 * Khối nổi bật chữ đỏ đậm hiển thị hiệu số Km (Quãng đường vừa đi = Km vừa nhập - Km mốc trước).
 * Có thể dùng trong KmConfirmModal hoặc gắn trực tiếp trong các modal nhập Km khác.
 */
export function KmDeltaCallout({
    enteredKm,
    previousKm,
    previousLabel = "Km mốc trước",
    compact = false,
}: {
    enteredKm: number;
    previousKm: number;
    previousLabel?: string;
    compact?: boolean;
}) {
    const delta = Math.round((enteredKm - previousKm) * 10) / 10;
    const isNegative = delta < 0;
    const isZero = delta === 0;
    const absFormatted = formatKmDisplay(Math.abs(delta));
    const deltaText = isNegative
        ? `-${absFormatted} km`
        : isZero
          ? "0 km"
          : `+${absFormatted} km`;

    return (
        <View style={[s.deltaBox, compact && s.deltaBoxCompact]}>
            <View style={s.deltaHeaderRow}>
                <Ionicons
                    name={isNegative ? "alert-circle" : "speedometer"}
                    size={compact ? 15 : 17}
                    color="#DC2626"
                />
                <Text style={[s.deltaLabel, compact && s.deltaLabelCompact]}>
                    {isNegative
                        ? "Cảnh báo: Nhỏ hơn mốc trước!"
                        : "Quãng đường vừa đi (hiệu Km)"}
                </Text>
            </View>
            <Text style={[s.deltaValue, compact && s.deltaValueCompact]}>
                {deltaText}
            </Text>
            <Text style={[s.deltaCaption, compact && s.deltaCaptionCompact]}>
                {isNegative
                    ? `Thấp hơn ${previousLabel.toLowerCase()} ${absFormatted} km — hãy kiểm tra lại!`
                    : isZero
                      ? `Không thay đổi so với ${previousLabel.toLowerCase()}`
                      : `Tương đương đi được ${absFormatted} km so với mốc trước`}
            </Text>
        </View>
    );
}

export interface KmConfirmModalProps {
    visible: boolean;
    title?: string;
    actionLabel: string;
    message?: string;
    enteredKm?: number | null;
    previousKm?: number | null;
    previousKmLabel?: string;
    confirmText?: string;
    cancelText?: string;
    confirmColor?: string;
    loading?: boolean;
    onCancel: () => void;
    onConfirm: () => void;
}

export default function KmConfirmModal({
    visible,
    title = "Xác nhận chốt chặng",
    actionLabel,
    message,
    enteredKm = null,
    previousKm = null,
    previousKmLabel = "Km mốc trước",
    confirmText = "Xác nhận",
    cancelText,
    confirmColor = "#4F46E5",
    loading = false,
    onCancel,
    onConfirm,
}: KmConfirmModalProps) {
    if (!visible) return null;

    const hasEnteredKm = enteredKm != null && !Number.isNaN(enteredKm) && enteredKm > 0;
    const hasPreviousKm = previousKm != null && !Number.isNaN(previousKm) && previousKm > 0;
    const hasDelta = hasEnteredKm && hasPreviousKm;
    const isNegative = hasDelta && enteredKm! < previousKm!;
    const resolvedCancelText = cancelText ?? (hasEnteredKm ? "Hủy / Nhập lại" : "Huỷ");

    return (
        <Modal
            visible={visible}
            transparent
            animationType="fade"
            onRequestClose={onCancel}
        >
            <View style={s.backdrop}>
                <View style={s.card}>
                    <View
                        style={[
                            s.iconCircle,
                            isNegative && { backgroundColor: "#FEF2F2" },
                        ]}
                    >
                        <Ionicons
                            name={isNegative ? "warning" : "checkmark-done-circle"}
                            size={34}
                            color={isNegative ? "#DC2626" : confirmColor}
                        />
                    </View>

                    <Text style={s.title}>{title}</Text>

                    <View style={s.actionPill}>
                        <Text style={s.actionPillText} numberOfLines={2}>
                            {actionLabel}
                        </Text>
                    </View>

                    {message ? <Text style={s.message}>{message}</Text> : null}

                    {hasEnteredKm ? (
                        <View style={s.kmSummary}>
                            {hasPreviousKm && (
                                <View style={s.kmRow}>
                                    <Text style={s.kmRowLabel} numberOfLines={1}>
                                        {previousKmLabel}
                                    </Text>
                                    <Text style={s.kmRowPrevValue}>
                                        {formatKmDisplay(previousKm!)} km
                                    </Text>
                                </View>
                            )}
                            <View
                                style={[
                                    s.kmRow,
                                    hasPreviousKm && s.kmRowDivider,
                                ]}
                            >
                                <Text style={s.kmRowLabel}>Km vừa nhập</Text>
                                <Text style={s.kmRowEnteredValue}>
                                    {formatKmDisplay(enteredKm!)} km
                                </Text>
                            </View>
                        </View>
                    ) : !message ? (
                        <Text style={s.message}>
                            Bạn có chắc chắn muốn cập nhật trạng thái này?
                        </Text>
                    ) : null}

                    {hasDelta && (
                        <KmDeltaCallout
                            enteredKm={enteredKm!}
                            previousKm={previousKm!}
                            previousLabel={previousKmLabel}
                        />
                    )}

                    <View style={s.btnRow}>
                        <TouchableOpacity
                            style={s.secondaryBtn}
                            onPress={onCancel}
                            disabled={loading}
                            activeOpacity={0.75}
                        >
                            <Text style={s.secondaryBtnText}>
                                {resolvedCancelText}
                            </Text>
                        </TouchableOpacity>
                        <TouchableOpacity
                            style={[
                                s.primaryBtn,
                                { backgroundColor: confirmColor },
                                loading && { opacity: 0.65 },
                            ]}
                            onPress={onConfirm}
                            disabled={loading}
                            activeOpacity={0.85}
                        >
                            <Text style={s.primaryBtnText}>
                                {loading ? "Đang gửi..." : confirmText}
                            </Text>
                        </TouchableOpacity>
                    </View>
                </View>
            </View>
        </Modal>
    );
}

const s = StyleSheet.create({
    backdrop: {
        flex: 1,
        backgroundColor: "rgba(17, 24, 39, 0.58)",
        justifyContent: "center",
        alignItems: "center",
        paddingHorizontal: 20,
    },
    card: {
        width: "100%",
        maxWidth: 380,
        backgroundColor: "#FFFFFF",
        borderRadius: 20,
        padding: 22,
        alignItems: "center",
        shadowColor: "#000",
        shadowOpacity: 0.22,
        shadowRadius: 24,
        shadowOffset: { width: 0, height: 8 },
        elevation: 12,
    },
    iconCircle: {
        width: 60,
        height: 60,
        borderRadius: 30,
        backgroundColor: "#EEF2FF",
        alignItems: "center",
        justifyContent: "center",
        marginBottom: 12,
    },
    title: {
        fontSize: 19,
        fontWeight: "800",
        color: "#111827",
        textAlign: "center",
    },
    actionPill: {
        marginTop: 8,
        paddingHorizontal: 14,
        paddingVertical: 6,
        borderRadius: 999,
        backgroundColor: "#F3F4F6",
        maxWidth: "100%",
    },
    actionPillText: {
        fontSize: 14,
        fontWeight: "700",
        color: "#1F2937",
        textAlign: "center",
    },
    message: {
        fontSize: 14,
        color: "#4B5563",
        textAlign: "center",
        marginTop: 12,
        lineHeight: 20,
    },
    kmSummary: {
        width: "100%",
        marginTop: 14,
        backgroundColor: "#F9FAFB",
        borderRadius: 12,
        borderWidth: 1,
        borderColor: "#E5E7EB",
        paddingHorizontal: 14,
        paddingVertical: 10,
    },
    kmRow: {
        flexDirection: "row",
        alignItems: "center",
        justifyContent: "space-between",
        gap: 8,
        paddingVertical: 4,
    },
    kmRowDivider: {
        borderTopWidth: 1,
        borderTopColor: "#E5E7EB",
        marginTop: 4,
        paddingTop: 8,
    },
    kmRowLabel: {
        fontSize: 13,
        color: "#6B7280",
        fontWeight: "500",
        flex: 1,
    },
    kmRowPrevValue: {
        fontSize: 15,
        fontWeight: "700",
        color: "#374151",
    },
    kmRowEnteredValue: {
        fontSize: 16,
        fontWeight: "800",
        color: "#111827",
    },
    deltaBox: {
        width: "100%",
        marginTop: 12,
        paddingVertical: 14,
        paddingHorizontal: 14,
        borderRadius: 14,
        backgroundColor: "#FEF2F2",
        borderWidth: 1.5,
        borderColor: "#FCA5A5",
        alignItems: "center",
    },
    deltaBoxCompact: {
        marginTop: 10,
        paddingVertical: 10,
        paddingHorizontal: 12,
        borderRadius: 12,
    },
    deltaHeaderRow: {
        flexDirection: "row",
        alignItems: "center",
        justifyContent: "center",
        gap: 5,
    },
    deltaLabel: {
        fontSize: 13,
        fontWeight: "700",
        color: "#991B1B",
        textAlign: "center",
    },
    deltaLabelCompact: {
        fontSize: 12,
    },
    deltaValue: {
        fontSize: 32,
        fontWeight: "900",
        color: "#DC2626",
        marginTop: 4,
        letterSpacing: 0.3,
    },
    deltaValueCompact: {
        fontSize: 24,
        marginTop: 2,
    },
    deltaCaption: {
        fontSize: 13,
        fontWeight: "700",
        color: "#B91C1C",
        textAlign: "center",
        marginTop: 4,
        lineHeight: 18,
    },
    deltaCaptionCompact: {
        fontSize: 12,
        marginTop: 2,
        lineHeight: 16,
    },
    btnRow: {
        flexDirection: "row",
        gap: 10,
        width: "100%",
        marginTop: 18,
    },
    secondaryBtn: {
        flex: 1,
        height: 48,
        borderRadius: 12,
        backgroundColor: "#F3F4F6",
        borderWidth: 1,
        borderColor: "#E5E7EB",
        alignItems: "center",
        justifyContent: "center",
        paddingHorizontal: 8,
    },
    secondaryBtnText: {
        fontSize: 14,
        fontWeight: "700",
        color: "#374151",
        textAlign: "center",
    },
    primaryBtn: {
        flex: 1.15,
        height: 48,
        borderRadius: 12,
        alignItems: "center",
        justifyContent: "center",
        paddingHorizontal: 10,
    },
    primaryBtnText: {
        fontSize: 15,
        fontWeight: "800",
        color: "#FFFFFF",
    },
});
