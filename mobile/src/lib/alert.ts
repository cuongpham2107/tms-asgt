import { Alert, Platform } from "react-native";

/** iOS bỏ qua modal/Alert mở ra khi modal khác (vd. LoadingOverlay) còn đang tắt (fade ~300ms). */
const MODAL_DISMISS_MS = 450;

/** Chạy `show` sau khi modal đang tắt đã đóng hẳn, để popup lỗi không bị iOS nuốt mất. */
export function afterModalDismiss(show: () => void) {
  setTimeout(show, Platform.OS === "ios" ? MODAL_DISMISS_MS : 0);
}

export function showAlert(title: string, message: string, onDismiss?: () => void) {
  if (Platform.OS === "web") {
    window.alert(`${title}\n\n${message}`);
    onDismiss?.();
  } else {
    Alert.alert(title, message, [{ text: "OK", onPress: onDismiss }]);
  }
}

export function showConfirm(
  title: string,
  message: string,
  onConfirm: () => void,
  onCancel?: () => void,
) {
  if (Platform.OS === "web") {
    if (window.confirm(`${title}\n\n${message}`)) {
      onConfirm();
    } else {
      onCancel?.();
    }
  } else {
    Alert.alert(title, message, [
      { text: "Huỷ", style: "cancel", onPress: onCancel },
      { text: "Xác nhận", onPress: onConfirm },
    ]);
  }
}

export function showDestructiveConfirm(
  title: string,
  message: string,
  onConfirm: () => void,
  onCancel?: () => void,
  confirmText: string = "Vẫn kết thúc",
) {
  if (Platform.OS === "web") {
    if (window.confirm(`${title}\n\n${message}`)) {
      onConfirm();
    } else {
      onCancel?.();
    }
  } else {
    Alert.alert(title, message, [
      { text: "Huỷ", style: "cancel", onPress: onCancel },
      { text: confirmText, style: "destructive", onPress: onConfirm },
    ]);
  }
}
