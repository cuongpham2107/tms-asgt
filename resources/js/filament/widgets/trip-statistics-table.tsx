import { useEffect, useMemo, useRef, useState } from 'react'
import type { ReactNode } from 'react'
import { createRoot } from 'react-dom/client'
import type { JsonValue, JsWidgetProps, JsWidgetRenderer, JsWidgetUtilities, Snapshot } from '@filament/widgets/js-widget'
import { requestDataOnce, SkeletonBar, SkeletonRows } from './table-skeleton'
import { ChipCount, FilterChip, SearchInput, SegmentedTabs, SelectInput } from './filter-controls'

interface Charge {
    priceCode: string | null
    cargoType: string | null
    rateType: string
    basePrice: number | null
    fuelPercent: number
    adjustedPrice: number | null
    waitingFee: number
    waitingDuration: string | null
    otherFees: number
    otherFeesCount: number
    vatPercent: number
    vatAmount: number
    total: number | null
    locked: boolean
    missing: boolean
    isEdited?: boolean
    updatedAt?: string | null
}

interface Row {
    key: string
    stt: number
    variant: 'single'
    orderId: number | null
    code: string | null
    plate: string | null
    date: string | null
    journey: string | null
    area: string | null
    timeA: string | null
    timeB: string | null
    timeC: string | null
    timeD: string | null
    loading: string
    loadingTitle: string
    travel: string
    travelTitle: string
    warehouseEntry: string
    warehouseEntryTitle: string
    unloading: string
    unloadingTitle: string
    waiting22h: string | null
    waiting22hTitle: string
    totalTime: string
    totalTimeTitle: string
    customer: string | null
    warehouse: string | null
    vehicleOwner: string | null
    vehicleType: string | null
    note: string | null
    isReturnTrip: boolean
    driverName: string | null
    kmLoaded: number | null
    kmEmpty: number | null
    pcs: number | null
    gw: number | null
    cargoType: string | null
    chargeableWeight: number | null
    charge: Charge | null
}

interface Configuration {
    /** false ở lần render đầu: chỉ có khung (tab, bộ lọc, cột), chưa có số liệu. */
    loaded: boolean
    canEditCharges?: boolean
    canEditOrders?: boolean
    rows: Row[]
    showCharges: boolean
    showChargeableWeight: boolean
    codeLabel: string
    warehouseLabel: string
    emptyMessage: string
    /** Khoảng ngày đang xem, dùng để bỏ chọn dòng khi đổi ngày. */
    period: string
    filters: {
        activeTab: string
        search: string
        customerId: number | null
        areaId: number | null
        journeys: string[]
        sortBy: string | null
        sortDirection: string
        vehicleOwner: string
        chargeStatus: string | null
    }
    tabs: { key: string; label: string; count: number; tone: 'info' | 'warning' | 'gray' }[]
    chargeFilters: { key: string; label: string; count: number; tone: 'emerald' | 'amber' }[]
    areaFilters: { id: number; label: string; count: number }[]
    customers: { id: number; label: string; count: number }[]
    journeyOptions: { value: string; count: number }[]
    metrics: {
        trips: number
        records: number
        km: number
        kmTitle: string
        avgDuration: string
        avgDurationTitle: string
        waiting22h: number
        payment: number
    }
    pagination: { page: number; lastPage: number; total: number; perPage: number; from: number | null; to: number | null }
}

/** Các hàm của page (state bộ lọc nằm ở page để header actions và xuất Excel dùng chung). */
interface PageApi {
    $set(path: string, value: JsonValue, live?: boolean): Promise<unknown>
    setActiveTab(tab: string): Promise<unknown>
    toggleChargeStatus(status: string): Promise<unknown>
    toggleArea(areaId: number): Promise<unknown>
    setJourneys(journeys: string[]): Promise<unknown>
    sortTable(column: string): Promise<unknown>
    setSort(column: string, direction: string): Promise<unknown>
    resetFilters(): Promise<unknown>
    gotoPage(page: number): Promise<unknown>
    updateOrderMetric(orderId: number, field: string, value: string | null): Promise<unknown>
    mountAction(name: string, args?: Record<string, unknown>): Promise<unknown>
    recalculateCharge(orderId: number): Promise<unknown>
    unlockCharge(orderId: number): Promise<unknown>
    lockCharge(orderId: number): Promise<unknown>
}

interface WidgetMethods {
    readonly $parent: PageApi
}

type Wire = JsWidgetUtilities<WidgetMethods>['$wire']

interface Column {
    key: string
    groupId: number
    label: string
    title?: string
    align?: 'left' | 'center' | 'right'
    width?: number
    minWidth?: number
    sticky?: boolean
    extra?: string
    cellClassName?: (row: Row) => string
    titleClassName?: string
    render: (row: Row, page: PageApi) => ReactNode
}

const money = (value: number | null | undefined): string => (!value ? '0' : value.toLocaleString('vi-VN'))

const count = (value: number): string => value.toLocaleString('vi-VN')

const weight = (value: number | null): string =>
    !value
        ? '0'
        : value.toLocaleString('vi-VN', {
              minimumFractionDigits: Number.isInteger(value) ? 0 : 2,
              maximumFractionDigits: 2,
          })

const percent = (value: number): string => `${(Math.round(value * 100) / 100).toString().replace('.', ',')}%`

const badges: Record<string, string> = {
    info: 'bg-blue-50 text-blue-700 ring-blue-600/20 dark:bg-blue-500/10 dark:text-blue-400 dark:ring-blue-500/30',
    warning: 'bg-amber-50 text-amber-700 ring-amber-600/20 dark:bg-amber-500/10 dark:text-amber-400 dark:ring-amber-500/30',
    success: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20 dark:bg-emerald-500/10 dark:text-emerald-400 dark:ring-emerald-500/30',
    danger: 'bg-red-50 text-red-700 ring-red-600/20 dark:bg-red-500/10 dark:text-red-400 dark:ring-red-500/30',
    gray: 'bg-gray-50 text-gray-700 ring-gray-600/20 dark:bg-white/5 dark:text-gray-300 dark:ring-white/10',
}

const badge = (label: string, tone: keyof typeof badges = 'gray') => (
    <span className={`inline-flex items-center rounded-md px-1.5 py-0.5 text-[10px] font-medium ring-1 whitespace-nowrap ${badges[tone]}`}>
        {label}
    </span>
)

const tabCountTones: Record<string, string> = {
    info: 'bg-blue-100 text-blue-700 dark:bg-blue-500/20 dark:text-blue-300',
    warning: 'bg-amber-100 text-amber-700 dark:bg-amber-500/20 dark:text-amber-300',
    gray: 'bg-gray-200 text-gray-700 dark:bg-white/10 dark:text-gray-300',
}

const chipSwatches: Record<string, string> = {
    emerald: 'bg-emerald-200 ring-emerald-400 dark:bg-emerald-800 dark:ring-emerald-600',
    amber: 'bg-amber-200 ring-amber-400 dark:bg-amber-800 dark:ring-amber-600',
}

const chipActive: Record<string, string> = {
    emerald: 'bg-emerald-100 ring-emerald-500 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200',
    amber: 'bg-amber-100 ring-amber-500 text-amber-900 dark:bg-amber-950 dark:text-amber-200',
}

const Icon = ({ path, className = '' }: { path: string; className?: string }) => (
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.6} strokeLinecap="round" strokeLinejoin="round" className={`h-4 w-4 ${className}`} aria-hidden="true">
        <path d={path} />
    </svg>
)

const ICONS = {
    search: 'm21 21-5.197-5.197m0 0A7.5 7.5 0 1 0 5.196 5.196a7.5 7.5 0 0 0 10.607 10.607z',
    reset: 'M16.023 9.348h4.992V4.356M2.985 19.644v-4.992h4.992M4.532 9.348A8.25 8.25 0 0117.94 5.94l1.71 1.71M2.985 14.652a8.25 8.25 0 0013.408 3.408l1.71-1.71',
    edit: 'M16.862 4.487l1.687-1.688a1.875 1.875 0 112.652 2.652L10.582 16.07a4.5 4.5 0 01-1.897 1.13L6 18l.8-2.685a4.5 4.5 0 011.13-1.897l8.932-8.931zM19.5 7.125L16.875 4.5',
    lock: 'M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75M5.25 10.5h13.5v10.5H5.25V10.5z',
    lockOpen: 'M13.5 10.5V6.75a4.5 4.5 0 119 0v3.75M3.75 21.75h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H3.75A2.25 2.25 0 001.5 12.75v6.75a2.25 2.25 0 002.25 2.25z',
    refresh: 'M16.023 9.348h4.992V4.356M2.985 19.644v-4.992h4.992M4.532 9.348A8.25 8.25 0 0117.94 5.94l1.71 1.71M2.985 14.652a8.25 8.25 0 0013.408 3.408l1.71-1.71',
    chevronLeft: 'M15.75 19.5L8.25 12l7.5-7.5',
    chevronRight: 'M8.25 4.5l7.5 7.5-7.5 7.5',
    viewColumns: 'M9 4.5v15m6-15v15m-10.875 0h15.75c.621 0 1.125-.504 1.125-1.125V5.625c0-.621-.504-1.125-1.125-1.125H4.125C3.504 4.5 3 5.004 3 5.625v12.75c0 .621.504 1.125 1.125 1.125z',
}

function MetricCell({
    row,
    field,
    value,
    page,
    canEdit,
}: {
    row: Row
    field: 'total_packages' | 'total_weight'
    value: number | null
    page: PageApi
    canEdit: boolean
}) {
    const [editing, setEditing] = useState(false)
    const [draft, setDraft] = useState('')
    const [saving, setSaving] = useState(false)

    const display = field === 'total_packages' ? money(value) : weight(value)
    const initial = value === null ? '' : String(value)
    const orderId = row.orderId

    if (!orderId || !canEdit) {
        return <span className="px-1">{display}</span>
    }

    const save = () => {
        if (!editing) {
            return
        }

        setEditing(false)

        if (draft === initial) {
            return
        }

        if (draft === '') {
            void page.updateOrderMetric(orderId, field, null)
            return
        }

        setSaving(true)
        void page.updateOrderMetric(orderId, field, draft).finally(() => setSaving(false))
    }

    return (
        <div
            data-no-row-click="true"
            className="cursor-pointer"
            title="Nhấn để sửa nhanh (Enter lưu, Esc huỷ)"
            onClick={(e) => {
                e.stopPropagation()
                if (saving) {
                    return
                }
                setDraft(initial)
                setEditing(true)
            }}
        >
            {editing ? (
                <input
                    type="number"
                    min={0}
                    step={field === 'total_packages' ? 1 : 'any'}
                    className="metric-input"
                    value={draft}
                    autoFocus
                    onFocus={(event) => event.currentTarget.select()}
                    onClick={(event) => event.stopPropagation()}
                    onChange={(event) => setDraft(event.target.value)}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter') {
                            event.preventDefault()
                            save()
                        }
                        if (event.key === 'Escape') {
                            event.preventDefault()
                            setEditing(false)
                        }
                    }}
                    onBlur={save}
                />
            ) : (
                <span className={saving ? 'opacity-40' : ''}>{display}</span>
            )}
        </div>
    )
}

function Actions({ row, page, canEdit }: { row: Row; page: PageApi; canEdit: boolean }) {
    if (!row.orderId) {
        return null
    }

    const orderId = row.orderId
    const locked = row.charge?.locked === true

    return (
        <div className="inline-flex items-center gap-1" data-no-row-click="true" onClick={(e) => e.stopPropagation()}>
            <button
                type="button"
                className="rounded-md p-1 text-primary-600 transition hover:bg-primary-50 dark:text-primary-400 dark:hover:bg-primary-500/10"
                title={!canEdit ? 'Xem chi tiết cước' : locked ? 'Xem cước (đang khoá)' : 'Sửa cước'}
                onClick={() => void page.mountAction('editCharge', { orderId })}
            >
                <Icon path={ICONS.edit} />
            </button>
        </div>
    )
}

function buildColumns(showChargeableWeight: boolean, showCharges: boolean, canEditCharges: boolean): Column[] {
    const columns: Column[] = [
        { key: 'stt', groupId: 0, label: 'STT', align: 'center', width: 72, sticky: true, extra: 'px-2.5 text-gray-400 font-mono', render: (row) => row.stt },
        {
            key: 'code',
            groupId: 0,
            label: 'Mã đơn hàng',
            align: 'center',
            width: 140,
            sticky: true,
            extra: 'px-3 font-semibold text-gray-900 dark:text-gray-100 truncate',
            render: (row) => (
                <div className="inline-flex items-center justify-center gap-1.5">
                    <span>{row.code || '—'}</span>
                    {row.charge?.isEdited && (
                        <span
                            className="inline-flex items-center rounded px-1.5 py-0.5 text-[9px] font-semibold bg-sky-100 text-sky-800 dark:bg-sky-500/20 dark:text-sky-300 ring-1 ring-inset ring-sky-600/20"
                            title={`Đã sửa cước${row.charge.updatedAt ? ` lúc ${row.charge.updatedAt}` : ''}`}
                        >
                            Đã sửa
                        </span>
                    )}
                </div>
            ),
        },
        {
            key: 'plate',
            groupId: 0,
            label: 'BSX',
            align: 'center',
            width: 110,
            sticky: true,
            extra: 'px-3 font-mono font-medium text-gray-800 dark:text-gray-200',
            render: (row) => row.plate || '—',
        },
        { key: 'date', groupId: 0, label: 'Ngày', align: 'center', minWidth: 90, extra: 'px-3 text-gray-600 dark:text-gray-400', render: (row) => row.date || '—' },
        { key: 'journey', groupId: 0, label: 'Hành trình', minWidth: 130, extra: 'px-3.5 font-medium text-gray-800 dark:text-gray-200', render: (row) => row.journey || '—' },
        {
            key: 'area',
            groupId: 0,
            label: 'Khu vực',
            align: 'center',
            minWidth: 95,
            extra: 'px-2.5',
            render: (row) => (row.area ? badge(row.area, 'info') : '—'),
        },
        { key: 'timeA', groupId: 1, label: 'TG đóng hàng (A)', align: 'center', minWidth: 115, extra: 'px-3 font-mono text-gray-700 dark:text-gray-300', render: (row) => row.timeA || '—' },
        { key: 'timeB', groupId: 1, label: 'TG xe chạy (B)', align: 'center', minWidth: 115, extra: 'px-3 font-mono text-gray-700 dark:text-gray-300', render: (row) => row.timeB || '—' },
        { key: 'timeC', groupId: 1, label: 'TG đến (C)', align: 'center', minWidth: 115, extra: 'px-3 font-mono text-gray-700 dark:text-gray-300', render: (row) => row.timeC || '—' },
        { key: 'timeD', groupId: 1, label: 'TG hạ hàng (D)', align: 'center', minWidth: 115, extra: 'px-3 font-mono text-gray-700 dark:text-gray-300', render: (row) => row.timeD || '—' },
        { key: 'loading', groupId: 2, label: 'TG đóng', title: 'B - A (phút)', align: 'center', minWidth: 85, extra: 'px-2.5 font-medium text-gray-700 dark:text-gray-300', render: (row) => <span title={row.loadingTitle}>{row.loading}</span> },
        { key: 'travel', groupId: 2, label: 'TG di chuyển', title: 'Thời gian di chuyển chuẩn / thực tế (phút)', align: 'center', minWidth: 95, extra: 'px-2.5 font-medium text-gray-700 dark:text-gray-300', render: (row) => <span title={row.travelTitle}>{row.travel}</span> },
        { key: 'warehouseEntry', groupId: 2, label: 'TG vào kho', title: 'Thời gian chờ vào kho = (C - B) - TG di chuyển (phút)', align: 'center', minWidth: 90, extra: 'px-2.5 font-medium text-gray-700 dark:text-gray-300', render: (row) => <span title={row.warehouseEntryTitle}>{row.warehouseEntry}</span> },
        { key: 'unloading', groupId: 2, label: 'TG hạ', title: 'D - C (phút)', align: 'center', minWidth: 85, extra: 'px-2.5 font-medium text-gray-700 dark:text-gray-300', render: (row) => <span title={row.unloadingTitle}>{row.unloading}</span> },
        {
            key: 'waiting22h',
            groupId: 2,
            label: 'TG chờ 22:00',
            title: 'Chờ hạ hàng sau 22:00 (phút)',
            align: 'center',
            minWidth: 110,
            extra: 'px-3',
            titleClassName: 'text-amber-300',
            render: (row) =>
                row.waiting22h ? <span title={row.waiting22hTitle}>{badge(row.waiting22h, 'warning')}</span> : <span className="text-gray-400">0</span>,
        },
        {
            key: 'totalTime',
            groupId: 2,
            label: 'Tổng TG',
            title: 'Đóng + Di chuyển + Vào kho + Hạ (phút)',
            align: 'center',
            minWidth: 100,
            extra: 'px-3 font-bold text-primary-600 dark:text-primary-400',
            titleClassName: 'font-bold text-sky-300',
            render: (row) => <span title={row.totalTimeTitle}>{row.totalTime}</span>,
        },
        { key: 'customer', groupId: 3, label: 'Khách hàng', minWidth: 100, extra: 'px-3 font-semibold text-gray-800 dark:text-gray-200', render: (row) => row.customer || '—' },
        { key: 'warehouse', groupId: 3, label: 'Kho đóng/trả', minWidth: 100, extra: 'px-3 text-gray-700 dark:text-gray-300', render: (row) => row.warehouse || '' },
        {
            key: 'vehicleOwner',
            groupId: 3,
            label: 'Quản lý xe',
            align: 'center',
            minWidth: 95,
            extra: 'px-3',
            render: (row) =>
                !row.vehicleOwner
                    ? ''
                    : badge(row.vehicleOwner, row.vehicleOwner === 'Xe công ty' ? 'info' : 'warning'),
        },
        { key: 'vehicleType', groupId: 3, label: 'Loại xe', align: 'center', minWidth: 90, extra: 'px-3 text-gray-600 dark:text-gray-400', render: (row) => row.vehicleType ?? '' },
        {
            key: 'note',
            groupId: 3,
            label: 'Ghi chú',
            minWidth: 100,
            extra: 'px-3 max-w-[140px] truncate',
            cellClassName: (row) =>
                row.note && row.note.trim() !== ''
                    ? 'bg-red-100 text-red-800 font-medium group-hover:bg-red-200/80 dark:bg-red-950/75 dark:text-red-200 dark:group-hover:bg-red-900/70'
                    : 'text-gray-500',
            render: (row) => <span title={row.note ?? ''}>{row.note || '—'}</span>,
        },
        {
            key: 'isReturnTrip',
            groupId: 3,
            label: 'Hàng quay đầu',
            align: 'center',
            minWidth: 90,
            extra: 'px-2.5',
            render: (row) => (row.isReturnTrip ? badge('Quay đầu', 'success') : <span className="text-gray-300 dark:text-gray-600">—</span>),
        },
        { key: 'driverName', groupId: 3, label: 'Họ tên lái xe', minWidth: 120, extra: 'px-3 font-medium text-gray-800 dark:text-gray-200', render: (row) => row.driverName || '—' },
        { key: 'kmLoaded', groupId: 4, label: 'Km có hàng', align: 'right', minWidth: 85, extra: 'px-3 font-mono', render: (row) => (row.kmLoaded !== null ? row.kmLoaded.toLocaleString('vi-VN', { maximumFractionDigits: 1 }) : '0') },
        {
            key: 'kmEmpty',
            groupId: 4,
            label: 'Km không hàng',
            align: 'right',
            minWidth: 85,
            extra: 'px-3 font-mono text-gray-500',
            render: (row) => (row.kmEmpty !== null ? row.kmEmpty.toLocaleString('vi-VN', { maximumFractionDigits: 1 }) : '0'),
        },
        { key: 'pcs', groupId: 4, label: 'PCS', align: 'right', minWidth: 110, extra: 'px-1.5 font-mono text-xs', render: (row, page) => <MetricCell row={row} field="total_packages" value={row.pcs} page={page} canEdit={canEditCharges} /> },
        { key: 'gw', groupId: 4, label: 'GW (kg)', align: 'right', minWidth: 125, extra: 'px-1.5 font-mono text-xs', render: (row, page) => <MetricCell row={row} field="total_weight" value={row.gw} page={page} canEdit={canEditCharges} /> },
        { key: 'cargoType', groupId: 4, label: 'Loại hàng', align: 'center', minWidth: 75, extra: 'px-3', render: (row) => <span className="font-mono text-[11px] text-gray-600 dark:text-gray-400">{row.cargoType || '—'}</span> },
    ]

    if (showChargeableWeight) {
        columns.push({
            key: 'chargeableWeight',
            groupId: 4,
            label: 'Trọng tải cước',
            align: 'right',
            minWidth: 95,
            extra: 'px-3 font-mono font-semibold text-gray-900 dark:text-gray-100',
            render: (row) => (row.chargeableWeight !== null ? row.chargeableWeight.toLocaleString('vi-VN', { maximumFractionDigits: 1 }) : '0'),
        })
    }

    if (showCharges) {
        columns.push(
            {
                key: 'chargeCargoType',
                groupId: 5,
                label: 'Loại hàng tính cước',
                title: 'Hàng thường (GCR) / Hàng nguy hiểm (DGR) đang dùng để tra đơn giá',
                align: 'center',
                minWidth: 130,
                extra: 'px-3',
                render: (row) =>
                    row.charge?.cargoType === 'DGR' ? badge('Hàng nguy hiểm', 'danger') : row.charge?.cargoType === 'GCR' ? badge('Hàng thường', 'success') : '—',
            },
            {
                key: 'priceCode',
                groupId: 5,
                label: 'Mã giá',
                minWidth: 160,
                extra: 'px-3 font-mono text-[11px] text-gray-600 dark:text-gray-400 max-w-[200px] truncate',
                render: (row) => <span title={row.charge?.priceCode ?? ''}>{row.charge?.priceCode || '—'}</span>,
            },
            { key: 'rateType', groupId: 5, label: 'Loại hình cước', minWidth: 110, extra: 'px-3 text-gray-700 dark:text-gray-300', render: (row) => row.charge?.rateType ?? '—' },
            {
                key: 'basePrice',
                groupId: 5,
                label: 'Đơn giá gốc',
                align: 'right',
                minWidth: 110,
                extra: 'px-3 font-mono',
                render: (row) =>
                    row.charge === null ? '0' : row.charge.basePrice === null ? <span className="font-sans font-medium text-amber-700 dark:text-amber-400">Chưa có giá</span> : money(row.charge.basePrice),
            },
            { key: 'fuelPercent', groupId: 5, label: '% dầu', align: 'right', minWidth: 70, extra: 'px-3 font-mono', render: (row) => (row.charge ? percent(row.charge.fuelPercent) : '0%') },
            { key: 'adjustedPrice', groupId: 5, label: 'Đơn giá sau ĐC', align: 'right', minWidth: 120, extra: 'px-3 font-mono font-medium text-gray-900 dark:text-gray-100', render: (row) => money(row.charge?.adjustedPrice) },
            {
                key: 'waitingDuration',
                groupId: 5,
                label: 'Giờ chờ',
                title: 'Thời gian chờ tính tiền (đã trừ thời gian miễn phí)',
                align: 'right',
                minWidth: 85,
                extra: 'px-3 font-mono text-gray-700 dark:text-gray-300',
                render: (row) => row.charge?.waitingDuration || '0',
            },
            {
                key: 'waitingFee',
                groupId: 5,
                label: 'Phí chờ',
                title: 'Chi phí giờ chờ',
                align: 'right',
                minWidth: 105,
                extra: 'px-3 font-mono',
                render: (row) => (row.charge && row.charge.waitingFee > 0 ? money(row.charge.waitingFee) : '0'),
            },
            {
                key: 'otherFees',
                groupId: 5,
                label: 'Phí khác',
                align: 'right',
                minWidth: 100,
                extra: 'px-3 font-mono',
                render: (row) => <span title={row.charge?.otherFeesCount ? `${row.charge.otherFeesCount} khoản phí` : ''}>{row.charge && row.charge.otherFees > 0 ? money(row.charge.otherFees) : '0'}</span>,
            },
            {
                key: 'vat',
                groupId: 5,
                label: 'VAT',
                align: 'right',
                minWidth: 90,
                extra: 'px-3 font-mono',
                render: (row) => <span title={row.charge ? `VAT ${row.charge.vatPercent}%` : ''}>{row.charge && row.charge.vatAmount > 0 ? money(row.charge.vatAmount) : '0'}</span>,
            },
            {
                key: 'total',
                groupId: 5,
                label: 'Thanh toán',
                align: 'right',
                minWidth: 120,
                extra: 'px-3 font-mono font-bold text-sky-700 dark:text-sky-300',
                titleClassName: 'font-bold text-sky-300',
                render: (row) => (row.charge && row.charge.total > 0 ? money(row.charge.total) : '0'),
            },
            { key: 'actions', groupId: 5, label: 'Thao tác', align: 'center', minWidth: 60, extra: 'px-2', render: (row, page) => <Actions row={row} page={page} canEdit={canEditCharges} /> },
        )
    }

    return columns
}

const GROUP_DEFS = [
    { id: 0, title: '1. THÔNG TIN CHUYẾN & HÀNH TRÌNH' },
    { id: 1, title: '2. 4 MỐC THỜI GIAN THỰC TẾ' },
    { id: 2, title: '3. THỜI LƯỢNG TÍNH TOÁN (PHÚT)' },
    { id: 3, title: '4. ĐỐI TÁC, XE & TÀI XẾ' },
    { id: 4, title: '5. SẢN LƯỢNG, KM & CƯỚC' },
    { id: 5, title: '6. CƯỚC VẬN CHUYỂN' },
]

interface StickyInfo {
    left: number
    isLast: boolean
}

function calculateStickyMap(visibleColumns: Column[]): Map<string, StickyInfo> {
    const map = new Map<string, StickyInfo>()
    let accumulatedLeft = 0
    let lastStickyKey: string | null = null

    visibleColumns.forEach((col) => {
        if (col.sticky) {
            lastStickyKey = col.key
        }
    })

    visibleColumns.forEach((col) => {
        if (col.sticky) {
            map.set(col.key, {
                left: accumulatedLeft,
                isLast: col.key === lastStickyKey,
            })
            accumulatedLeft += col.width ?? col.minWidth ?? 100
        }
    })

    return map
}

const STORAGE_KEY = 'tms_trip_statistics_hidden_columns_v1'

function loadHiddenColumns(): Set<string> {
    try {
        const raw = localStorage.getItem(STORAGE_KEY)
        if (raw) {
            const parsed = JSON.parse(raw)
            if (Array.isArray(parsed)) {
                return new Set(parsed)
            }
        }
    } catch {
        // ignore
    }
    return new Set()
}

function saveHiddenColumns(hidden: Set<string>): void {
    try {
        if (hidden.size === 0) {
            localStorage.removeItem(STORAGE_KEY)
        } else {
            localStorage.setItem(STORAGE_KEY, JSON.stringify(Array.from(hidden)))
        }
    } catch {
        // ignore
    }
}

const alignmentClass = (align: Column['align']): string => (align === 'center' ? 'text-center' : align === 'right' ? 'text-right' : '')

const columnStyle = (column: Column, sticky?: StickyInfo) => ({
    width: column.width,
    minWidth: column.width ?? column.minWidth,
    maxWidth: column.width,
    ...(sticky ? { left: sticky.left } : {}),
})

function rowTone(row: Row): 'locked' | 'edited' | 'missing' | null {
    if (row.charge?.locked) {
        return 'locked'
    }

    if (row.charge?.isEdited) {
        return 'edited'
    }

    return row.charge?.missing ? 'missing' : null
}

const BULK_BUTTON_CLASS = 'cursor-pointer rounded-lg bg-primary-600 px-3 py-1.5 font-semibold text-white shadow-xs hover:bg-primary-500'

const CHECKBOX_CLASS = 'fi-checkbox-input rounded border-gray-300 text-primary-600 focus:ring-primary-500 dark:border-white/20 dark:bg-white/5'

function RowView({
    row,
    columns,
    stickyMap,
    page,
    selected,
    onToggle,
}: {
    row: Row
    columns: Column[]
    stickyMap: Map<string, StickyInfo>
    page: PageApi
    selected: boolean
    /** Không có thì người xem không được sửa đơn: cột STT chỉ hiện số. */
    onToggle?: (orderId: number) => void
}) {
    const orderId = row.orderId
    const tone = rowTone(row)
    const isClickable = Boolean(row.orderId)

    const handleRowClick = (e: React.MouseEvent) => {
        const target = e.target as HTMLElement
        if (target.closest('button, input, textarea, select, a, [data-no-row-click]')) {
            return
        }

        if (row.orderId) {
            void page.mountAction('editCharge', { orderId: row.orderId })
        }
    }

    const rowClass = [
        'dispatch-row whitespace-nowrap group transition-colors duration-150',
        isClickable ? 'cursor-pointer' : '',
        tone === 'locked'
            ? 'bg-emerald-100 hover:bg-emerald-200/80 dark:bg-emerald-950/70 dark:hover:bg-emerald-900/60'
            : tone === 'edited'
              ? 'bg-sky-100 hover:bg-sky-200/80 dark:bg-sky-950/70 dark:hover:bg-sky-900/60'
              : tone === 'missing'
                ? 'bg-amber-100 hover:bg-amber-200/80 dark:bg-amber-950/70 dark:hover:bg-amber-900/60'
                : 'hover:bg-gray-50/80 dark:hover:bg-gray-800/50',
    ]
        .filter(Boolean)
        .join(' ')

    const stickyBg =
        tone === 'locked'
            ? 'bg-emerald-100 dark:bg-emerald-950'
            : tone === 'edited'
              ? 'bg-sky-100 dark:bg-sky-950'
              : tone === 'missing'
                ? 'bg-amber-100 dark:bg-amber-950'
                : 'bg-white dark:bg-gray-900'

    const stickyHoverBg =
        tone === 'locked'
            ? 'group-hover:bg-emerald-200/80 dark:group-hover:bg-emerald-900/60'
            : tone === 'edited'
              ? 'group-hover:bg-sky-200/80 dark:group-hover:bg-sky-900/60'
              : tone === 'missing'
                ? 'group-hover:bg-amber-200/80 dark:group-hover:bg-amber-900/60'
                : 'group-hover:bg-gray-50 dark:group-hover:bg-gray-800'

    return (
        <tr className={rowClass} onClick={handleRowClick}>
            {columns.map((column) => {
                const sticky = stickyMap.get(column.key)
                // Nhấn chỗ nào trong ô STT cũng là tích chọn (ô tích chỉ hiển thị trạng thái), không mở form sửa.
                const toggle = column.key === 'stt' && onToggle && orderId ? () => onToggle(orderId) : undefined

                return (
                    <td
                        key={column.key}
                        data-no-row-click={toggle ? 'true' : undefined}
                        onClick={toggle}
                        className={[
                            'py-2 border-r border-gray-100 dark:border-white/5',
                            sticky ? `sticky z-10 ${stickyBg} ${stickyHoverBg}` : '',
                            sticky?.isLast ? 'shadow-[2px_0_4px_-1px_rgba(0,0,0,0.06)] border-gray-200 dark:border-white/10' : '',
                            alignmentClass(column.align),
                            column.extra ?? 'px-3',
                            column.cellClassName?.(row) ?? '',
                            toggle ? 'cursor-pointer select-none' : '',
                        ]
                            .filter(Boolean)
                            .join(' ')}
                        style={columnStyle(column, sticky)}
                    >
                        {toggle ? (
                            <span className="inline-flex items-center gap-1.5">
                                <input
                                    type="checkbox"
                                    className={CHECKBOX_CLASS}
                                    aria-label={`Chọn đơn ${row.code ?? orderId}`}
                                    checked={selected}
                                    readOnly
                                />
                                {column.render(row, page)}
                            </span>
                        ) : (
                            column.render(row, page)
                        )}
                    </td>
                )
            })}
        </tr>
    )
}

function pageNumbers(current: number, last: number): (number | null)[] {
    if (last <= 7) {
        return Array.from({ length: last }, (_, index) => index + 1)
    }

    const pages = [...new Set([1, last, current - 1, current, current + 1].filter((page) => page >= 1 && page <= last))].sort((a, b) => a - b)
    const result: (number | null)[] = []

    pages.forEach((page, index) => {
        if (index > 0 && page - pages[index - 1] > 1) {
            result.push(null)
        }
        result.push(page)
    })

    return result
}

interface JourneyFilterPopoverProps {
    options: { value: string; count: number }[]
    selected: string[]
    sortBy: string | null
    sortDirection: string
    onApply: (journeys: string[]) => void
    onSort: (direction: 'asc' | 'desc') => void
}

function JourneyFilterPopover({ options, selected, sortBy, sortDirection, onApply, onSort }: JourneyFilterPopoverProps) {
    const [open, setOpen] = useState(false)
    const [keyword, setKeyword] = useState('')
    const [draft, setDraft] = useState<Set<string>>(() => new Set())
    const selectAllRef = useRef<HTMLInputElement | null>(null)

    const allValues = useMemo(() => options.map((option) => option.value), [options])

    const visibleOptions = useMemo(() => {
        const needle = keyword.trim().toLowerCase()
        if (!needle) {
            return options
        }

        return options.filter((option) => option.value.toLowerCase().includes(needle))
    }, [options, keyword])

    const visibleSelectedCount = useMemo(
        () => visibleOptions.filter((option) => draft.has(option.value)).length,
        [visibleOptions, draft]
    )

    const allVisibleSelected = visibleOptions.length > 0 && visibleSelectedCount === visibleOptions.length
    const someVisibleSelected = visibleSelectedCount > 0 && visibleSelectedCount < visibleOptions.length

    useEffect(() => {
        if (selectAllRef.current) {
            selectAllRef.current.indeterminate = someVisibleSelected
        }
    }, [someVisibleSelected, open])

    const handleToggleOpen = () => {
        if (!open) {
            setKeyword('')
            setDraft(new Set(selected.length > 0 ? selected : allValues))
        }
        setOpen((prev) => !prev)
    }

    const handleToggleSelectAllVisible = () => {
        setDraft((prev) => {
            const next = new Set(prev)
            if (allVisibleSelected) {
                visibleOptions.forEach((option) => next.delete(option.value))
            } else {
                visibleOptions.forEach((option) => next.add(option.value))
            }

            return next
        })
    }

    const handleToggleItem = (value: string) => {
        setDraft((prev) => {
            const next = new Set(prev)
            if (next.has(value)) {
                next.delete(value)
            } else {
                next.add(value)
            }

            return next
        })
    }

    const handleApply = () => {
        const chosen = allValues.filter((value) => draft.has(value))
        if (chosen.length === 0) {
            return
        }
        onApply(chosen.length === allValues.length ? [] : chosen)
        setOpen(false)
    }

    const handleClearFilter = () => {
        onApply([])
        setOpen(false)
    }

    const isFiltered = selected.length > 0
    const buttonLabel = !isFiltered
        ? 'Tất cả hành trình'
        : selected.length === 1
          ? selected[0]
          : `Hành trình (${selected.length})`

    const isSortedAsc = sortBy === 'journey' && sortDirection === 'asc'
    const isSortedDesc = sortBy === 'journey' && sortDirection === 'desc'

    return (
        <div className="relative">
            <button
                type="button"
                aria-label="Hành trình"
                aria-expanded={open}
                onClick={handleToggleOpen}
                className={`inline-flex h-9 max-w-[220px] items-center justify-between gap-2 rounded-lg border px-3 text-sm shadow-xs transition cursor-pointer ${
                    isFiltered || open
                        ? 'border-primary-500 bg-primary-50/70 font-medium text-primary-700 ring-1 ring-primary-500 dark:border-primary-400 dark:bg-primary-950/40 dark:text-primary-300'
                        : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-white/5'
                }`}
            >
                <span className="flex min-w-0 items-center gap-1.5">
                    <svg className="h-3.5 w-3.5 shrink-0 opacity-75" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                        <path
                            fillRule="evenodd"
                            d="M2.628 1.601C5.028 1.206 7.49 1 10 1s4.973.206 7.372.601a.75.75 0 0 1 .628.74v2.288a2.25 2.25 0 0 1-.659 1.59l-4.682 4.683a2.25 2.25 0 0 0-.659 1.59v3.037c0 .684-.31 1.33-.844 1.757l-1.937 1.55A.75.75 0 0 1 8 18.25v-5.757a2.25 2.25 0 0 0-.659-1.591L2.659 6.22A2.25 2.25 0 0 1 2 4.629V2.34a.75.75 0 0 1 .628-.74Z"
                            clipRule="evenodd"
                        />
                    </svg>
                    <span className="truncate">{buttonLabel}</span>
                </span>
                <svg className="h-4 w-4 shrink-0 opacity-60" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path
                        fillRule="evenodd"
                        d="M5.22 8.22a.75.75 0 0 1 1.06 0L10 11.94l3.72-3.72a.75.75 0 1 1 1.06 1.06l-4.25 4.25a.75.75 0 0 1-1.06 0L5.22 9.28a.75.75 0 0 1 0-1.06Z"
                        clipRule="evenodd"
                    />
                </svg>
            </button>

            {open && (
                <>
                    <div className="fixed inset-0 z-40" onClick={() => setOpen(false)} />
                    <div className="absolute right-0 top-full z-50 mt-2 w-96 rounded-xl bg-white shadow-xl ring-1 ring-gray-950/10 dark:bg-gray-900 dark:ring-white/15">
                        <div className="border-b border-gray-100 p-2 dark:border-white/5">
                            <button
                                type="button"
                                onClick={() => {
                                    onSort('asc')
                                    setOpen(false)
                                }}
                                className={`flex w-full items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-left text-xs transition cursor-pointer ${
                                    isSortedAsc
                                        ? 'bg-primary-50 font-semibold text-primary-700 dark:bg-primary-950/40 dark:text-primary-300'
                                        : 'text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5'
                                }`}
                            >
                                <span className="inline-flex min-w-9 shrink-0 items-center justify-center rounded bg-gray-100 px-1.5 py-0.5 font-mono text-[10px] font-bold text-gray-600 dark:bg-white/10 dark:text-gray-300">
                                    A↓Z
                                </span>
                                <span className="truncate">Sắp xếp A → Z</span>
                            </button>
                            <button
                                type="button"
                                onClick={() => {
                                    onSort('desc')
                                    setOpen(false)
                                }}
                                className={`mt-0.5 flex w-full items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-left text-xs transition cursor-pointer ${
                                    isSortedDesc
                                        ? 'bg-primary-50 font-semibold text-primary-700 dark:bg-primary-950/40 dark:text-primary-300'
                                        : 'text-gray-700 hover:bg-gray-50 dark:text-gray-200 dark:hover:bg-white/5'
                                }`}
                            >
                                <span className="inline-flex min-w-9 shrink-0 items-center justify-center rounded bg-gray-100 px-1.5 py-0.5 font-mono text-[10px] font-bold text-gray-600 dark:bg-white/10 dark:text-gray-300">
                                    Z↓A
                                </span>
                                <span className="truncate">Sắp xếp Z → A</span>
                            </button>
                            <button
                                type="button"
                                disabled={!isFiltered}
                                onClick={handleClearFilter}
                                className="mt-0.5 flex w-full items-center gap-2.5 rounded-lg px-2.5 py-1.5 text-left text-xs text-gray-700 transition hover:bg-gray-50 disabled:cursor-not-allowed disabled:opacity-40 dark:text-gray-200 dark:hover:bg-white/5 cursor-pointer"
                            >
                                <span className="inline-flex min-w-9 shrink-0 items-center justify-center rounded bg-gray-100 px-1.5 py-0.5 text-[10px] font-semibold text-gray-500 dark:bg-white/10 dark:text-gray-400">
                                    ✕
                                </span>
                                <span className="truncate">Xoá lọc "Hành trình"</span>
                            </button>
                        </div>

                        <div className="p-2.5">
                            <div className="relative">
                                <input
                                    type="search"
                                    value={keyword}
                                    onChange={(event) => setKeyword(event.target.value)}
                                    placeholder="Tìm hành trình..."
                                    autoFocus
                                    className="w-full rounded-lg border border-gray-300 bg-white px-2.5 py-1.5 text-xs text-gray-900 placeholder:text-gray-400 focus:border-primary-500 focus:outline-none focus:ring-1 focus:ring-primary-500 dark:border-white/15 dark:bg-gray-800 dark:text-white"
                                />
                            </div>

                            <div className="mt-2 rounded-lg border border-gray-200 bg-gray-50/50 dark:border-white/10 dark:bg-gray-950/30">
                                <label className="flex cursor-pointer items-center gap-2 border-b border-gray-200 px-2.5 py-1.5 text-xs font-semibold text-gray-800 hover:bg-gray-100/70 dark:border-white/10 dark:text-gray-100 dark:hover:bg-white/5">
                                    <input
                                        ref={selectAllRef}
                                        type="checkbox"
                                        className="fi-checkbox-input rounded border-gray-300 text-primary-600 focus:ring-primary-500"
                                        checked={allVisibleSelected}
                                        onChange={handleToggleSelectAllVisible}
                                        disabled={visibleOptions.length === 0}
                                    />
                                    <span>{keyword.trim() ? '(Chọn tất cả kết quả)' : '(Chọn tất cả)'}</span>
                                </label>

                                <div className="max-h-56 overflow-y-auto p-1">
                                    {visibleOptions.length === 0 ? (
                                        <div className="px-2 py-4 text-center text-xs text-gray-400">Không tìm thấy hành trình phù hợp</div>
                                    ) : (
                                        visibleOptions.map((option) => (
                                            <label
                                                key={option.value}
                                                className="flex cursor-pointer items-center justify-between gap-2 rounded px-2 py-1 text-xs text-gray-700 hover:bg-white dark:text-gray-200 dark:hover:bg-white/5"
                                            >
                                                <span className="flex min-w-0 items-center gap-2">
                                                    <input
                                                        type="checkbox"
                                                        className="fi-checkbox-input rounded border-gray-300 text-primary-600 focus:ring-primary-500"
                                                        checked={draft.has(option.value)}
                                                        onChange={() => handleToggleItem(option.value)}
                                                    />
                                                    <span className="truncate">{option.value}</span>
                                                </span>
                                                <span className="shrink-0 text-[10px] tabular-nums text-gray-400">{option.count}</span>
                                            </label>
                                        ))
                                    )}
                                </div>
                            </div>

                            <div className="mt-2.5 flex items-center justify-between gap-2">
                                <span className="text-[11px] text-gray-500 dark:text-gray-400">
                                    Đã chọn {draft.size}/{options.length}
                                </span>
                                <div className="flex items-center gap-1.5">
                                    <button
                                        type="button"
                                        onClick={() => setOpen(false)}
                                        className="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-white/10 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-white/5 cursor-pointer"
                                    >
                                        Huỷ
                                    </button>
                                    <button
                                        type="button"
                                        disabled={draft.size === 0 || options.length === 0}
                                        onClick={handleApply}
                                        className="rounded-lg bg-primary-600 px-3.5 py-1.5 text-xs font-semibold text-white shadow-xs hover:bg-primary-500 disabled:cursor-not-allowed disabled:opacity-40 cursor-pointer"
                                    >
                                        OK
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </>
            )}
        </div>
    )
}

function TripStatistics({ configuration, wire }: { configuration: Snapshot<Configuration>; wire: Wire }) {
    const page = wire.$parent
    const [busy, setBusy] = useState(false)
    const [search, setSearch] = useState(configuration.filters.search)
    const isSearchFocusedRef = useRef(false)
    const searchRef = useRef(search)
    searchRef.current = search

    const run = (action: () => Promise<unknown>) => {
        setBusy(true)
        void action().finally(() => setBusy(false))
    }

    useEffect(() => {
        if (isSearchFocusedRef.current && searchRef.current !== configuration.filters.search) {
            return
        }
        setSearch(configuration.filters.search)
    }, [configuration.filters.search])

    useEffect(() => {
        if (search === configuration.filters.search) {
            return
        }

        const timer = setTimeout(() => run(() => page.$set('search', search, true)), 400)

        return () => clearTimeout(timer)
    }, [search, configuration.filters.search, page])

    const canEditCharges = configuration.canEditCharges === true

    const allColumns = useMemo(
        () => buildColumns(configuration.showChargeableWeight, configuration.showCharges, canEditCharges),
        [configuration.showChargeableWeight, configuration.showCharges, canEditCharges]
    )

    const [hiddenColumns, setHiddenColumns] = useState<Set<string>>(() => loadHiddenColumns())
    const [columnMenuOpen, setColumnMenuOpen] = useState(false)

    const toggleColumn = (key: string) => {
        setHiddenColumns((prev) => {
            const next = new Set(prev)
            if (next.has(key)) {
                next.delete(key)
            } else {
                next.add(key)
            }
            saveHiddenColumns(next)
            return next
        })
    }

    const resetColumns = () => {
        const empty = new Set<string>()
        setHiddenColumns(empty)
        saveHiddenColumns(empty)
    }

    const visibleColumns = useMemo(
        () => allColumns.filter((col) => !hiddenColumns.has(col.key)),
        [allColumns, hiddenColumns]
    )

    const stickyMap = useMemo(() => calculateStickyMap(visibleColumns), [visibleColumns])

    const groups = useMemo(
        () =>
            GROUP_DEFS.filter((g) => g.id !== 5 || configuration.showCharges)
                .map((g) => ({
                    title: g.title,
                    span: visibleColumns.filter((c) => c.groupId === g.id).length,
                }))
                .filter((g) => g.span > 0),
        [visibleColumns, configuration.showCharges]
    )

    const { metrics, pagination, filters } = configuration

    // Đơn đang tích (giữ khi chuyển trang / sắp xếp). Đổi bộ lọc thì bỏ chọn, tránh sửa nhầm đơn không còn thấy trên bảng.
    const canSelect = configuration.canEditOrders === true && filters.activeTab !== 'empty'
    const [selectedIds, setSelectedIds] = useState<Set<number>>(() => new Set())
    // true: chọn mọi đơn khớp bộ lọc (kể cả trang khác), máy chủ tự lấy danh sách.
    const [allFiltered, setAllFiltered] = useState(false)
    const clearSelection = () => {
        setSelectedIds(new Set())
        setAllFiltered(false)
    }
    const filterKey = JSON.stringify([
        configuration.period,
        filters.activeTab,
        filters.search,
        filters.customerId,
        filters.areaId,
        filters.journeys,
        filters.vehicleOwner,
        filters.chargeStatus,
    ])

    useEffect(clearSelection, [filterKey])

    useEffect(() => {
        window.addEventListener('trip-statistics-selection-saved', clearSelection)

        return () => window.removeEventListener('trip-statistics-selection-saved', clearSelection)
    }, [])

    const pageOrderIds = configuration.rows.flatMap((row) => (row.orderId ? [row.orderId] : []))
    const isPageSelected = allFiltered || (pageOrderIds.length > 0 && pageOrderIds.every((id) => selectedIds.has(id)))

    const toggleOrder = (orderId: number) => {
        // Đang chọn tất cả mà bỏ 1 dòng: chỉ còn giữ các dòng khác của trang đang xem.
        const current = allFiltered ? pageOrderIds : [...selectedIds]
        setAllFiltered(false)
        setSelectedIds(new Set(current.includes(orderId) ? current.filter((id) => id !== orderId) : [...current, orderId]))
    }

    const togglePage = () => {
        if (allFiltered) {
            clearSelection()
            return
        }
        setSelectedIds((prev) => (isPageSelected ? new Set([...prev].filter((id) => !pageOrderIds.includes(id))) : new Set([...prev, ...pageOrderIds])))
    }

    const openBulkAction = (name: string) => run(() => page.mountAction(name, allFiltered ? { allFiltered: true } : { orderIds: [...selectedIds] }))

    // Đổi khách của hàng ngoài là đổi tiền cước, nên cần quyền sửa cước.
    const canChangeCustomer = filters.activeTab !== 'external' || canEditCharges

    return (
        <div className={`w-full space-y-3 transition-opacity ${busy ? 'pointer-events-none opacity-60' : ''}`}>
            {/* Hàng 1: Tab theo loại hình + Số liệu tổng hợp */}
            <div className="flex flex-wrap items-center justify-between gap-3">
                <SegmentedTabs
                    label="Loại hình"
                    active={filters.activeTab}
                    onChange={(key) => run(() => page.setActiveTab(key))}
                    items={configuration.tabs.map((tab) => ({
                        key: tab.key,
                        label: tab.label,
                        count: configuration.loaded ? count(tab.count) : <SkeletonBar className="w-4" />,
                        countClassName: tabCountTones[tab.tone],
                    }))}
                />

                {!configuration.loaded ? (
                    <div className="ms-auto flex items-center gap-4" aria-hidden="true">
                        <SkeletonBar className="w-24" />
                        <SkeletonBar className="w-14" />
                        <SkeletonBar className="w-28" />
                    </div>
                ) : (
                <div className="ms-auto flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-gray-500 dark:text-gray-400">
                    <span>
                        <b className="font-semibold text-gray-900 dark:text-white">{count(metrics.trips)}</b> chuyến · {count(metrics.records)} đơn
                    </span>
                    <span title={metrics.kmTitle}>
                        <b className="font-semibold text-gray-900 dark:text-white">{metrics.km.toLocaleString('vi-VN', { maximumFractionDigits: 1 })}</b> km
                    </span>
                    <span title={metrics.avgDurationTitle}>
                        TB <b className="font-semibold text-gray-900 dark:text-white">{metrics.avgDuration}</b>
                        {metrics.avgDuration !== '—' ? ' phút' : ''} / chuyến
                    </span>
                    {metrics.waiting22h > 0 && (
                        <span className="text-amber-600 dark:text-amber-400">
                            <b className="font-semibold">{count(metrics.waiting22h)}</b> chờ sau 22h
                        </span>
                    )}
                    {configuration.showCharges && (
                        <span>
                            Cước <b className="font-semibold text-sky-700 dark:text-sky-300">{count(metrics.payment)} đ</b>
                        </span>
                    )}
                </div>
                )}
            </div>

            {/* Hàng 2: Chip lọc khu vực & trạng thái cước (bên trái) + Bộ lọc tìm kiếm & quản lý cột (cuối dòng bên phải) */}
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap items-center gap-x-4 gap-y-2 text-xs text-gray-500 dark:text-gray-400">
                    {(configuration.areaFilters ?? []).length > 0 && (
                        <div className="flex flex-wrap items-center gap-2">
                            <span>Khu vực:</span>
                            {configuration.areaFilters.map((area) => (
                                <FilterChip
                                    key={area.id}
                                    active={filters.areaId === area.id}
                                    title={filters.areaId === area.id ? 'Bỏ lọc' : `Chỉ hiện các chuyến khu vực ${area.label}`}
                                    onClick={() => run(() => page.toggleArea(area.id))}
                                >
                                    {area.label}
                                    <ChipCount>{configuration.loaded ? count(area.count) : <SkeletonBar className="w-4" />}</ChipCount>
                                </FilterChip>
                            ))}
                        </div>
                    )}

                    {configuration.chargeFilters.length > 0 && (
                        <div className="flex flex-wrap items-center gap-2">
                            <span>Lọc:</span>
                            {configuration.chargeFilters.map((filter) => (
                                <FilterChip
                                    key={filter.key}
                                    active={filters.chargeStatus === filter.key}
                                    activeClassName={chipActive[filter.tone]}
                                    title={filters.chargeStatus === filter.key ? 'Bỏ lọc' : `Chỉ hiện các đơn ${filter.label.toLowerCase()}`}
                                    onClick={() => run(() => page.toggleChargeStatus(filter.key))}
                                >
                                    <span className={`h-3 w-3 rounded-sm ring-1 ${chipSwatches[filter.tone]}`} />
                                    {filter.label}
                                    <ChipCount>{configuration.loaded ? count(filter.count) : <SkeletonBar className="w-4" />}</ChipCount>
                                </FilterChip>
                            ))}
                        </div>
                    )}
                </div>

                <div className="ms-auto flex flex-wrap items-center gap-3">
                    <SearchInput
                        value={search}
                        onChange={setSearch}
                        placeholder="Mã đơn, BSX, lái xe..."
                        onFocus={() => {
                            isSearchFocusedRef.current = true
                        }}
                        onBlur={() => {
                            isSearchFocusedRef.current = false
                        }}
                    />

                    <SelectInput
                        label="Khách hàng"
                        className="w-48"
                        value={filters.customerId ?? ''}
                        onChange={(value) => run(() => page.$set('customerId', value === '' ? null : Number(value), true))}
                    >
                        <option value="">Tất cả khách hàng</option>
                        {configuration.customers.map((customer) => (
                            <option key={customer.id} value={customer.id}>
                                {configuration.loaded ? `${customer.label} (${count(customer.count)})` : customer.label}
                            </option>
                        ))}
                    </SelectInput>

                    <JourneyFilterPopover
                        options={configuration.journeyOptions ?? []}
                        selected={filters.journeys ?? []}
                        sortBy={filters.sortBy}
                        sortDirection={filters.sortDirection}
                        onApply={(journeys) => run(() => page.setJourneys(journeys))}
                        onSort={(direction) => run(() => page.setSort('journey', direction))}
                    />

                    <SelectInput
                        label="Quản lý xe"
                        value={filters.vehicleOwner}
                        onChange={(value) => run(() => page.$set('vehicleOwner', value, true))}
                    >
                        <option value="all">Tất cả xe</option>
                        <option value="company">Xe công ty</option>
                        <option value="rent">Xe thuê</option>
                    </SelectInput>

                    <div className="relative">
                        <button
                            type="button"
                            className={`inline-flex h-9 w-9 items-center justify-center rounded-lg border shadow-xs transition cursor-pointer ${
                                columnMenuOpen
                                    ? 'border-primary-500 bg-gray-100 text-primary-600 ring-1 ring-primary-500 dark:border-primary-400 dark:bg-white/10 dark:text-primary-300'
                                    : 'border-gray-300 bg-white text-gray-700 hover:bg-gray-50 hover:text-gray-900 dark:border-white/10 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-white/5 dark:hover:text-white'
                            }`}
                            title="Quản lý cột"
                            onClick={() => setColumnMenuOpen((prev) => !prev)}
                        >
                            <Icon path={ICONS.viewColumns} className="h-4 w-4" />
                        </button>

                        {columnMenuOpen && (
                            <>
                                <div className="fixed inset-0 z-40" onClick={() => setColumnMenuOpen(false)} />
                                <div className="absolute right-0 top-full z-50 mt-2 w-80 rounded-xl bg-white shadow-xl ring-1 ring-gray-950/10 dark:bg-gray-800 dark:ring-white/10">
                                    <div className="flex items-center justify-between border-b border-gray-100 px-4 py-3 dark:border-white/5">
                                        <span className="text-sm font-semibold text-gray-900 dark:text-white">Cột</span>
                                        <button
                                            type="button"
                                            className="text-xs font-medium text-danger-600 hover:text-danger-500 hover:underline dark:text-danger-400 cursor-pointer"
                                            onClick={resetColumns}
                                        >
                                            Đặt lại
                                        </button>
                                    </div>

                                    <div className="max-h-[30rem] space-y-2 overflow-y-auto p-3">
                                        {GROUP_DEFS.filter((g) => g.id !== 5 || configuration.showCharges).map((g) => {
                                            const groupCols = allColumns.filter((c) => c.groupId === g.id)
                                            if (groupCols.length === 0) {
                                                return null
                                            }

                                            return (
                                                <div key={g.id} className="pt-2.5 first:pt-0">
                                                    <div className="px-2.5 pb-1.5 text-[11px] font-bold uppercase tracking-wider text-gray-400 dark:text-gray-500">
                                                        {g.title}
                                                    </div>
                                                    <div className="space-y-1">
                                                        {groupCols.map((col) => {
                                                            const isVisible = !hiddenColumns.has(col.key)
                                                            const label = col.key === 'code' ? configuration.codeLabel : col.key === 'warehouse' ? configuration.warehouseLabel : col.label
                                                            const isLocked = col.key === 'code'

                                                            return (
                                                                <label
                                                                    key={col.key}
                                                                    className={`flex items-center gap-3 rounded-lg px-2.5 py-2 text-xs font-medium transition select-none ${
                                                                        isLocked ? 'opacity-60 cursor-not-allowed' : 'cursor-pointer hover:bg-gray-50 dark:hover:bg-white/5 text-gray-700 dark:text-gray-200'
                                                                    }`}
                                                                >
                                                                    <input
                                                                        type="checkbox"
                                                                        className="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-500 dark:border-gray-600 dark:bg-gray-700 dark:focus:ring-primary-400"
                                                                        checked={isVisible}
                                                                        disabled={isLocked}
                                                                        onChange={() => toggleColumn(col.key)}
                                                                    />
                                                                    <span className="truncate">{label}</span>
                                                                </label>
                                                            )
                                                        })}
                                                    </div>
                                                </div>
                                            )
                                        })}
                                    </div>

                                    <div className="border-t border-gray-100 p-3 dark:border-white/5">
                                        <button
                                            type="button"
                                            className="w-full rounded-lg bg-primary-600 px-4 py-2 text-center text-xs font-semibold text-white shadow-xs hover:bg-primary-500 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600 transition cursor-pointer"
                                            onClick={() => setColumnMenuOpen(false)}
                                        >
                                            Áp dụng cột
                                        </button>
                                    </div>
                                </div>
                            </>
                        )}
                    </div>
                </div>
            </div>

            {canSelect && (allFiltered || selectedIds.size > 0) && (
                // Nổi ở cuối màn hình: không đẩy bảng xuống, nên tích liên tiếp không bị lệch dòng.
                <div className="fixed bottom-6 left-1/2 z-30 flex w-max max-w-[calc(100vw-2rem)] -translate-x-1/2 flex-wrap items-center gap-3 rounded-xl bg-white px-4 py-2.5 text-xs text-gray-700 shadow-lg ring-1 ring-primary-600/30 dark:bg-gray-800 dark:text-gray-200">
                    <span>
                        Đã chọn{allFiltered ? ' tất cả' : ''} <b className="font-semibold">{count(allFiltered ? pagination.total : selectedIds.size)}</b> đơn
                        {allFiltered ? ' đang lọc' : ''}
                    </span>
                    <button type="button" className={BULK_BUTTON_CLASS} onClick={() => openBulkAction('bulkUpdateArea')}>
                        Đổi khu vực
                    </button>
                    {canChangeCustomer && (
                        <button type="button" className={BULK_BUTTON_CLASS} onClick={() => openBulkAction('bulkUpdateCustomer')}>
                            Đổi khách hàng
                        </button>
                    )}
                    {!allFiltered && pagination.total > selectedIds.size && (
                        <button
                            type="button"
                            className="cursor-pointer font-medium text-primary-600 hover:underline dark:text-primary-400"
                            onClick={() => setAllFiltered(true)}
                        >
                            Chọn tất cả {count(pagination.total)} đơn đang lọc
                        </button>
                    )}
                    <button type="button" className="cursor-pointer text-gray-500 hover:underline dark:text-gray-400" onClick={clearSelection}>
                        Bỏ chọn
                    </button>
                </div>
            )}

            {/* Bảng */}
            <div className="relative overflow-hidden rounded-xl bg-white shadow-xs ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                <div className="dispatch-table-container relative overflow-auto">
                    <table className="dispatch-table w-full border-collapse text-left font-sans text-xs">
                        <thead>
                            <tr className="text-center text-[10px] font-bold uppercase tracking-wider text-white">
                                {groups.map((group) => (
                                    <th key={group.title} colSpan={group.span} className="border-b border-r border-white/25 px-3 py-2">
                                        {group.title}
                                    </th>
                                ))}
                            </tr>
                            <tr className="whitespace-nowrap text-[11px] font-bold uppercase tracking-wide text-white">
                                {visibleColumns.map((column) => {
                                    const sticky = stickyMap.get(column.key)
                                    const label = column.key === 'code' ? configuration.codeLabel : column.key === 'warehouse' ? configuration.warehouseLabel : column.label
                                    const sortable = column.key !== 'stt' && column.key !== 'actions'
                                    const isSorted = filters.sortBy === column.key

                                    return (
                                        <th
                                            key={column.key}
                                            title={sortable ? `${column.title ? `${column.title} · ` : ''}Bấm để sắp xếp theo ${label} (tăng → giảm → mặc định)` : column.title}
                                            style={columnStyle(column, sticky)}
                                            className={[
                                                'border-b border-r border-white/25 px-2.5 py-2.5',
                                                sticky ? 'sticky z-30' : '',
                                                sticky?.isLast ? 'shadow-[2px_0_4px_-1px_rgba(0,0,0,0.06)]' : '',
                                                alignmentClass(column.align),
                                                column.titleClassName ?? '',
                                                column.key === 'code' ? 'truncate' : '',
                                                sortable || (column.key === 'stt' && canSelect) ? 'group/th cursor-pointer select-none transition hover:bg-white/10' : '',
                                            ]
                                                .filter(Boolean)
                                                .join(' ')}
                                            onClick={sortable ? () => run(() => page.sortTable(column.key)) : column.key === 'stt' && canSelect ? togglePage : undefined}
                                        >
                                            {sortable ? (
                                                <span className="inline-flex items-center justify-center gap-1">
                                                    <span>{label}</span>
                                                    {isSorted ? (
                                                        <span className="text-[10px] font-bold text-amber-300">{filters.sortDirection === 'desc' ? '▼' : '▲'}</span>
                                                    ) : (
                                                        <span className="text-[10px] text-white/40 group-hover/th:text-white/80">⇅</span>
                                                    )}
                                                </span>
                                            ) : column.key === 'stt' && canSelect ? (
                                                <span className="inline-flex cursor-pointer select-none items-center gap-1.5">
                                                    <input
                                                        type="checkbox"
                                                        className={CHECKBOX_CLASS}
                                                        aria-label="Chọn tất cả đơn trên trang này"
                                                        checked={isPageSelected}
                                                        readOnly
                                                    />
                                                    {label}
                                                </span>
                                            ) : (
                                                label
                                            )}
                                        </th>
                                    )
                                })}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-gray-100 dark:divide-white/5">
                            {!configuration.loaded ? (
                                <SkeletonRows columns={visibleColumns.length} />
                            ) : configuration.rows.length === 0 ? (
                                <tr>
                                    <td colSpan={visibleColumns.length} className="py-12 text-center text-gray-500 dark:text-gray-400">
                                        <div className="flex flex-col items-center justify-center gap-2">
                                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={1.5} className="h-8 w-8 text-gray-400" aria-hidden="true">
                                                <path d="M2.25 13.5h3.86a2.25 2.25 0 012.012 1.244l.256.512a2.25 2.25 0 002.013 1.244h3.218a2.25 2.25 0 002.013-1.244l.256-.512a2.25 2.25 0 012.013-1.244h3.859m-19.5.338V18a2.25 2.25 0 002.25 2.25h15A2.25 2.25 0 0021.75 18v-4.162c0-.224-.034-.447-.1-.661L19.24 5.338a2.25 2.25 0 00-2.15-1.588H6.911a2.25 2.25 0 00-2.15 1.588L2.35 13.177a2.25 2.25 0 00-.1.661z" />
                                            </svg>
                                            <span className="text-sm font-medium">{configuration.emptyMessage}</span>
                                            <button type="button" className="mt-1 cursor-pointer text-xs text-primary-600 hover:underline dark:text-primary-400" onClick={() => run(() => page.resetFilters())}>
                                                Đặt lại bộ lọc
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            ) : (
                                configuration.rows.map((row) => (
                                    <RowView
                                        key={row.key}
                                        row={row}
                                        columns={visibleColumns}
                                        stickyMap={stickyMap}
                                        page={page}
                                        selected={allFiltered || (row.orderId !== null && selectedIds.has(row.orderId))}
                                        onToggle={canSelect ? toggleOrder : undefined}
                                    />
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                {/* Chân bảng: số dòng + phân trang */}
                {pagination.total > 0 && (
                    <div className="flex flex-wrap items-center justify-between gap-2 border-t border-gray-100 px-4 py-3 text-xs text-gray-500 dark:border-white/5 dark:text-gray-400">
                        <span>
                            Hiển thị {pagination.from ?? 0}–{pagination.to ?? 0} / <b className="font-semibold text-gray-900 dark:text-white">{count(pagination.total)}</b> chuyến
                        </span>
                        <div className="flex items-center gap-2">
                            <div className="fi-input-wrp">
                                <div className="fi-input-wrp-content-ctn">
                                    <select
                                        className="fi-select-input"
                                        aria-label="Số dòng mỗi trang"
                                        value={pagination.perPage}
                                        onChange={(event) => run(() => page.$set('perPage', Number(event.target.value), true))}
                                    >
                                        {[25, 50, 100].map((option) => (
                                            <option key={option} value={option}>
                                                {option} / trang
                                            </option>
                                        ))}
                                    </select>
                                </div>
                            </div>
                            <button
                                type="button"
                                className="rounded-md p-1 transition hover:bg-gray-100 disabled:opacity-40 dark:hover:bg-white/5"
                                disabled={pagination.page <= 1}
                                onClick={() => run(() => page.gotoPage(pagination.page - 1))}
                            >
                                <Icon path={ICONS.chevronLeft} />
                            </button>
                            {pageNumbers(pagination.page, pagination.lastPage).map((number, index) =>
                                number === null ? (
                                    <span key={`gap-${index}`} className="px-1">
                                        …
                                    </span>
                                ) : (
                                    <button
                                        key={number}
                                        type="button"
                                        className={`min-w-7 rounded-md px-1.5 py-1 font-mono transition ${
                                            number === pagination.page
                                                ? 'bg-primary-600 font-semibold text-white'
                                                : 'hover:bg-gray-100 dark:hover:bg-white/5'
                                        }`}
                                        onClick={() => run(() => page.gotoPage(number as number))}
                                    >
                                        {number}
                                    </button>
                                ),
                            )}
                            <button
                                type="button"
                                className="rounded-md p-1 transition hover:bg-gray-100 disabled:opacity-40 dark:hover:bg-white/5"
                                disabled={pagination.page >= pagination.lastPage}
                                onClick={() => run(() => page.gotoPage(pagination.page + 1))}
                            >
                                <Icon path={ICONS.chevronRight} />
                            </button>
                        </div>
                    </div>
                )}
            </div>
        </div>
    )
}

const mountTripStatisticsTable: JsWidgetRenderer<Configuration, WidgetMethods> = ({ host, props: initialProps, utilities }) => {
    const root = createRoot(host)
    const dataRequest = { requested: false }

    const update = ({ configuration }: JsWidgetProps<Configuration>) => {
        if (!configuration.loaded) {
            requestDataOnce(utilities.$wire, dataRequest)
        }

        root.render(<TripStatistics configuration={configuration} wire={utilities.$wire} />)
    }

    update(initialProps)

    return { update, destroy: () => root.unmount() }
}

export default mountTripStatisticsTable
