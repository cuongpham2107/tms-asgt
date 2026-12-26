<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>Theo dõi xe {{ $trip->vehicle?->plate_number ?? $trip->trip_code }} — ASG Vận Tải</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
    <style>
        :root {
            --primary: #4F46E5;
            --primary-dark: #4338CA;
            --text: #111827;
            --muted: #6B7280;
            --border: #E5E7EB;
            --bg: #F3F4F6;
            --card: #FFFFFF;
            --green: #10B981;
            --amber: #F59E0B;
            --red: #EF4444;
            --blue: #3B82F6;
            --radius: 16px;
            --shadow: 0 4px 20px rgba(15, 23, 42, .06);
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            background: var(--bg);
            color: var(--text);
            line-height: 1.5;
            padding-bottom: 32px;
            -webkit-font-smoothing: antialiased;
        }

        .shell { width: 100%; max-width: 1100px; margin: 0 auto; padding: 0 16px; }

        /* Thanh thương hiệu */
        .topbar {
            background: #FFFFFF;
            border-bottom: 1px solid var(--border);
            position: sticky;
            top: 0;
            z-index: 500;
        }

        .topbar-inner {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            min-height: 64px;
            padding-top: 10px;
            padding-bottom: 10px;
        }

        .brand { display: flex; align-items: center; gap: 10px; min-width: 0; }
        .brand img { height: 38px; width: auto; display: block; }
        .brand-name { font-size: 16px; font-weight: 800; letter-spacing: -.01em; }
        .brand-sub { font-size: 11px; color: var(--muted); font-weight: 500; }

        /* Badge trạng thái */
        .badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            border-radius: 999px;
            padding: 6px 12px;
            font-size: 12px;
            font-weight: 700;
            white-space: nowrap;
            border: 1px solid transparent;
        }
        .badge-gray { background: #F3F4F6; color: #374151; border-color: #D1D5DB; }
        .badge-purple { background: #F5F3FF; color: #6D28D9; border-color: #DDD6FE; }
        .badge-info { background: #EFF6FF; color: #1D4ED8; border-color: #BFDBFE; }
        .badge-warning { background: #FFFBEB; color: #B45309; border-color: #FDE68A; }
        .badge-success { background: #ECFDF5; color: #047857; border-color: #A7F3D0; }
        .badge-danger { background: #FEF2F2; color: #B91C1C; border-color: #FECACA; }

        main { padding-top: 20px; display: flex; flex-direction: column; gap: 16px; }

        .card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
        }

        /* Khối đầu trang */
        .trip-head {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 16px;
            padding: 18px 20px;
            flex-wrap: wrap;
        }

        .eyebrow {
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .08em;
            text-transform: uppercase;
            color: var(--muted);
        }

        .trip-head h1 {
            font-size: 22px;
            font-weight: 800;
            letter-spacing: -.02em;
            margin: 2px 0 8px;
        }

        .meta { display: flex; flex-wrap: wrap; gap: 8px; }

        .chip {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            background: #F9FAFB;
            border: 1px solid var(--border);
            border-radius: 999px;
            padding: 4px 10px;
            font-size: 12px;
            font-weight: 600;
            color: #374151;
        }

        .head-right { text-align: right; font-size: 13px; font-weight: 600; color: #374151; }
        .head-right .eyebrow { margin-bottom: 2px; }

        /* Hành trình đơn hàng (timeline kiểu Shopee) */
        .timeline-stack { display: flex; flex-direction: column; gap: 16px; }

        .timeline-card { overflow: hidden; }

        .timeline-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px 14px;
            flex-wrap: wrap;
            padding: 16px 20px;
            border-bottom: 1px solid var(--border);
            background: #FAFAFB;
        }

        .timeline-head-left { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; min-width: 0; }
        .timeline-title { font-size: 14px; font-weight: 800; color: var(--text); letter-spacing: -.01em; }

        .order-tag {
            display: inline-flex;
            align-items: center;
            background: #EEF2FF;
            color: #3730A3;
            border: 1px solid #C7D2FE;
            border-radius: 999px;
            padding: 2px 10px;
            font-size: 11px;
            font-weight: 700;
        }

        .stage-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            border-radius: 999px;
            padding: 4px 10px;
            font-size: 12px;
            font-weight: 700;
            border: 1px solid transparent;
        }
        .stage-pill.tone-gray { background: #F3F4F6; color: #374151; border-color: #D1D5DB; }
        .stage-pill.tone-info { background: #EFF6FF; color: #1D4ED8; border-color: #BFDBFE; }
        .stage-pill.tone-warning { background: #FFFBEB; color: #B45309; border-color: #FCD34D; }
        .stage-pill.tone-success { background: #ECFDF5; color: #047857; border-color: #A7F3D0; }
        .stage-pill.tone-danger { background: #FEF2F2; color: #B91C1C; border-color: #FECACA; }

        .wait-banner {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px 16px;
            flex-wrap: wrap;
            padding: 12px 20px;
            background: #FFFBEB;
            border-bottom: 1px solid #FDE68A;
            color: #92400E;
        }
        .wait-banner.is-pickup {
            background: #EFF6FF;
            border-bottom-color: #BFDBFE;
            color: #1E40AF;
        }
        .wait-banner-left { display: flex; align-items: flex-start; gap: 10px; min-width: 0; flex: 1; }
        .wait-dot {
            width: 10px;
            height: 10px;
            margin-top: 5px;
            border-radius: 50%;
            background: #F59E0B;
            box-shadow: 0 0 0 0 rgba(245, 158, 11, .55);
            animation: pulse-amber 2s infinite;
            flex: none;
        }
        .wait-banner.is-pickup .wait-dot {
            background: #3B82F6;
            box-shadow: 0 0 0 0 rgba(59, 130, 246, .55);
            animation: pulse-blue 2s infinite;
        }
        @keyframes pulse-amber {
            0% { box-shadow: 0 0 0 0 rgba(245, 158, 11, .55); }
            70% { box-shadow: 0 0 0 9px rgba(245, 158, 11, 0); }
            100% { box-shadow: 0 0 0 0 rgba(245, 158, 11, 0); }
        }
        @keyframes pulse-blue {
            0% { box-shadow: 0 0 0 0 rgba(59, 130, 246, .55); }
            70% { box-shadow: 0 0 0 9px rgba(59, 130, 246, 0); }
            100% { box-shadow: 0 0 0 0 rgba(59, 130, 246, 0); }
        }
        .wait-title { font-size: 13px; font-weight: 700; line-height: 1.4; }
        .wait-sub { font-size: 12px; opacity: .9; margin-top: 1px; }
        .wait-timer {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            background: #FEF3C7;
            border: 1px solid #F59E0B;
            color: #92400E;
            border-radius: 10px;
            padding: 6px 11px;
            font-size: 13px;
            font-weight: 800;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
        }
        .wait-banner.is-pickup .wait-timer {
            background: #DBEAFE;
            border-color: #60A5FA;
            color: #1E3A8A;
        }

        .timeline-list {
            list-style: none;
            padding: 18px 20px 20px;
        }

        .tl-item {
            position: relative;
            display: flex;
            gap: 14px;
            padding-bottom: 20px;
        }
        .tl-item:last-child { padding-bottom: 0; }

        .tl-rail {
            position: relative;
            display: flex;
            flex-direction: column;
            align-items: center;
            width: 24px;
            flex: none;
        }

        .tl-node {
            width: 22px;
            height: 22px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 11px;
            font-weight: 800;
            z-index: 2;
            flex: none;
            margin-top: 1px;
        }

        .tl-line {
            position: absolute;
            top: 23px;
            bottom: -20px;
            width: 2px;
            background: #E5E7EB;
            z-index: 1;
        }
        .tl-item:last-child .tl-line { display: none; }

        .tl-item.is-done .tl-node {
            background: #10B981;
            color: #FFFFFF;
            box-shadow: 0 0 0 3px #ECFDF5;
        }
        .tl-item.is-done .tl-line { background: #10B981; }

        .tl-item.is-current .tl-node {
            background: #4F46E5;
            color: #FFFFFF;
            box-shadow: 0 0 0 4px rgba(79, 70, 229, .2);
        }
        .tl-item.is-current.is-waiting .tl-node {
            background: #F59E0B;
            box-shadow: 0 0 0 4px rgba(245, 158, 11, .25);
        }
        .tl-item.is-current .tl-line { background: #D1D5DB; }

        .tl-item.is-pending .tl-node {
            background: #FFFFFF;
            border: 2px solid #D1D5DB;
            color: transparent;
        }
        .tl-item.is-pending .tl-line {
            background: transparent;
            border-left: 2px dashed #E5E7EB;
            width: 0;
        }

        .tl-item.is-cancelled .tl-node {
            background: #EF4444;
            color: #FFFFFF;
            box-shadow: 0 0 0 3px #FEF2F2;
        }

        .tl-body { flex: 1; min-width: 0; }

        .tl-row {
            display: flex;
            align-items: baseline;
            justify-content: space-between;
            gap: 8px 12px;
            flex-wrap: wrap;
        }

        .tl-label { font-size: 14px; font-weight: 700; color: var(--text); }
        .tl-item.is-current .tl-label { color: #312E81; }
        .tl-item.is-current.is-waiting .tl-label { color: #92400E; }
        .tl-item.is-pending .tl-label { color: #6B7280; font-weight: 600; }
        .tl-item.is-cancelled .tl-label { color: #B91C1C; }

        .tl-time {
            font-size: 12px;
            font-weight: 700;
            color: #047857;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
        }
        .tl-item.is-current .tl-time { color: #4338CA; }
        .tl-item.is-current.is-waiting .tl-time { color: #B45309; }
        .tl-item.is-pending .tl-time { color: #9CA3AF; font-weight: 500; }
        .tl-item.is-cancelled .tl-time { color: #B91C1C; }

        .tl-loc { font-size: 13px; font-weight: 600; color: #1F2937; margin-top: 3px; }
        .tl-item.is-pending .tl-loc { color: #6B7280; font-weight: 500; }

        .tl-addr { font-size: 12px; color: var(--muted); margin-top: 1px; }
        .tl-detail { font-size: 12px; color: var(--muted); margin-top: 2px; }

        .tl-pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            margin-top: 6px;
            padding: 4px 10px;
            border-radius: 8px;
            font-size: 12px;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
        }
        .tl-pill-wait {
            background: #FFFBEB;
            border: 1px solid #FCD34D;
            color: #92400E;
        }
        .tl-pill-done {
            background: #F3F4F6;
            border: 1px solid #E5E7EB;
            color: #374151;
            font-weight: 600;
        }

        .muted { color: var(--muted); font-size: 12px; }
        .small { font-size: 11px; }

        /* Bản đồ */
        .map-card { position: relative; overflow: hidden; }

        #tracking-map { height: 60vh; min-height: 420px; width: 100%; background: #E5E7EB; }

        .map-toolbar {
            position: absolute;
            top: 12px;
            right: 12px;
            z-index: 450;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #FFFFFF;
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 8px 12px;
            font-family: inherit;
            font-size: 12px;
            font-weight: 700;
            color: #374151;
            cursor: pointer;
            box-shadow: 0 2px 8px rgba(15, 23, 42, .12);
            transition: background .15s ease;
        }
        .btn:hover { background: #F9FAFB; }
        .btn:disabled { opacity: .6; cursor: default; }
        .btn .spin { display: inline-block; }
        .btn.loading .spin { animation: spin .9s linear infinite; }

        @keyframes spin { to { transform: rotate(360deg); } }

        .legend {
            position: absolute;
            left: 12px;
            bottom: 12px;
            z-index: 450;
            background: rgba(255, 255, 255, .95);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 8px 12px;
            font-size: 11px;
            font-weight: 600;
            color: #374151;
            display: flex;
            flex-wrap: wrap;
            gap: 4px 12px;
            max-width: calc(100% - 24px);
            box-shadow: 0 2px 8px rgba(15, 23, 42, .1);
        }

        .legend span { display: inline-flex; align-items: center; gap: 5px; }
        .legend i { width: 9px; height: 9px; border-radius: 50%; display: inline-block; }

        .empty {
            padding: 48px 20px;
            text-align: center;
            color: var(--muted);
            font-size: 14px;
        }

        /* Thẻ trạng thái GPS */
        .live {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            padding: 14px 18px;
            flex-wrap: wrap;
        }

        .live-left { display: flex; align-items: center; gap: 10px; min-width: 0; }
        .live-title { font-size: 13px; font-weight: 700; }

        .pulse {
            width: 10px;
            height: 10px;
            border-radius: 50%;
            background: var(--green);
            box-shadow: 0 0 0 0 rgba(16, 185, 129, .6);
            animation: pulse 2s infinite;
            flex: none;
        }

        @keyframes pulse {
            0% { box-shadow: 0 0 0 0 rgba(16, 185, 129, .55); }
            70% { box-shadow: 0 0 0 10px rgba(16, 185, 129, 0); }
            100% { box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
        }

        .warn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #FFFBEB;
            border: 1px solid #FDE68A;
            color: #B45309;
            border-radius: 999px;
            padding: 4px 10px;
            font-size: 11px;
            font-weight: 700;
        }

        .notice-error { color: #B91C1C; font-weight: 600; }
        .notice-ok { color: #047857; font-weight: 600; }

        .hidden { display: none !important; }

        footer {
            margin-top: 18px;
            color: var(--muted);
            font-size: 11px;
            text-align: center;
            line-height: 1.7;
        }

        /* Marker trên bản đồ */
        .map-pin {
            width: 30px;
            height: 30px;
            border-radius: 50%;
            border: 2px solid #FFFFFF;
            color: #FFFFFF;
            font-size: 12px;
            font-weight: 800;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 2px 8px rgba(15, 23, 42, .35);
        }

        .popup-title { font-size: 13px; font-weight: 700; color: #111827; }
        .popup-desc { font-size: 12px; color: #4B5563; margin-top: 2px; max-width: 220px; }
        .popup-row { font-size: 12px; color: #4B5563; margin-top: 2px; }

        @media (max-width: 720px) {
            .trip-head h1 { font-size: 19px; }
            .timeline-head { padding: 14px 16px; }
            .wait-banner { padding: 12px 16px; }
            .timeline-list { padding: 16px; }
            #tracking-map { height: 55vh; min-height: 360px; }
            .head-right { text-align: left; }
            .legend { font-size: 10px; gap: 3px 10px; padding: 7px 10px; }
        }
    </style>
</head>
<body>
<header class="topbar">
    <div class="shell topbar-inner">
        <div class="brand">
            <img src="{{ asset('images/ASG.png') }}" alt="ASG Vận Tải">
            <div>
                <div class="brand-name">ASG Vận Tải</div>
                <div class="brand-sub">Theo dõi hành trình</div>
            </div>
        </div>
        @php
            $badgeClass = match ($trip->getStatusColor()) {
                'success' => 'badge-success',
                'warning' => 'badge-warning',
                'danger' => 'badge-danger',
                'info' => 'badge-info',
                'purple' => 'badge-purple',
                default => 'badge-gray',
            };
        @endphp
        <span id="status-badge" class="badge {{ $badgeClass }}">{{ $trip->getStatusLabel() }}</span>
    </div>
</header>

<main class="shell">
    <section class="card trip-head">
        <div>
            {{-- Khách theo dõi theo biển số xe; chỉ hiện mã chuyến khi chuyến chưa gán xe --}}
            <div class="eyebrow">{{ $trip->vehicle?->plate_number ? 'Biển số xe' : 'Mã chuyến' }}</div>
            <h1>{{ $trip->vehicle?->plate_number ?? $trip->trip_code }}</h1>
            <div class="meta">
                @if ($trip->driver?->name)
                    <span class="chip">👤 {{ $trip->driver->name }}</span>
                @endif
                @if ($trip->started_at)
                    <span class="chip">Bắt đầu {{ $trip->started_at->format('H:i d/m/Y') }}</span>
                @endif
            </div>
        </div>
        <div class="head-right">
            <div class="eyebrow">Link có hiệu lực đến</div>
            <div>{{ $linkExpiresAt->format('H:i d/m/Y') }}</div>
        </div>
    </section>

    @php($timelineOrders = $initialPosition['timeline'] ?? [])
    <section id="timeline-root" class="timeline-stack {{ empty($timelineOrders) ? 'hidden' : '' }}">
        @foreach ($timelineOrders as $orderTimeline)
            <article class="card timeline-card">
                <div class="timeline-head">
                    <div class="timeline-head-left">
                        <span class="timeline-title">Hành trình đơn hàng</span>
                        @if ($orderTimeline['order_code'])
                            <span class="order-tag">Đơn {{ $orderTimeline['order_code'] }}</span>
                        @endif
                    </div>
                    <span class="stage-pill tone-{{ $orderTimeline['stage_tone'] }}">
                        {{ $orderTimeline['stage_label'] }}
                    </span>
                </div>

                @if ($orderTimeline['active_wait'])
                    @php($wait = $orderTimeline['active_wait'])
                    <div class="wait-banner {{ $wait['label'] === 'Đang chờ lấy hàng' ? 'is-pickup' : '' }}">
                        <div class="wait-banner-left">
                            <span class="wait-dot"></span>
                            <div>
                                <div class="wait-title">{{ $wait['label'] }} tại {{ $wait['location'] }}</div>
                                <div class="wait-sub">Xe đã đến lúc {{ $wait['started_at_display'] }}</div>
                            </div>
                        </div>
                        <div class="wait-timer" data-wait-since="{{ $wait['started_at'] }}" data-wait-prefix="Đã chờ ">
                            Đã chờ {{ $wait['duration_text'] }}
                        </div>
                    </div>
                @endif

                <ol class="timeline-list">
                    @foreach ($orderTimeline['steps'] as $step)
                        @php($isWaitingStep = ! empty($step['waiting_started_at']))
                        <li class="tl-item is-{{ $step['state'] }} {{ $isWaitingStep ? 'is-waiting' : '' }}">
                            <div class="tl-rail">
                                <span class="tl-node">
                                    @if ($step['state'] === 'done')
                                        ✓
                                    @elseif ($step['state'] === 'current')
                                        ●
                                    @elseif ($step['state'] === 'cancelled')
                                        ✕
                                    @endif
                                </span>
                                <span class="tl-line"></span>
                            </div>
                            <div class="tl-body">
                                <div class="tl-row">
                                    <span class="tl-label">{{ $step['label'] }}</span>
                                    <span class="tl-time">{{ $step['occurred_at_display'] ?? 'Chưa cập nhật' }}</span>
                                </div>
                                @if ($step['location'])
                                    <div class="tl-loc">{{ $step['location'] }}</div>
                                @endif
                                @if ($step['address'])
                                    <div class="tl-addr">{{ $step['address'] }}</div>
                                @endif
                                @if ($step['detail'])
                                    <div class="tl-detail">{{ $step['detail'] }}</div>
                                @endif
                                @if ($isWaitingStep)
                                    <div class="tl-pill tl-pill-wait" data-wait-since="{{ $step['waiting_started_at'] }}" data-wait-prefix="{{ $step['waiting_label'] }}: ">
                                        {{ $step['waiting_label'] }}: {{ $orderTimeline['active_wait']['duration_text'] ?? 'dưới 1 phút' }}
                                    </div>
                                @elseif ($step['duration_text'] && $step['duration_label'])
                                    <div class="tl-pill tl-pill-done">
                                        {{ $step['duration_label'] }}: {{ $step['duration_text'] }}
                                    </div>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ol>
            </article>
        @endforeach
    </section>

    <section class="card map-card">
        @if ($map['has_points'])
            <div id="tracking-map"></div>
            <div class="map-toolbar">
                <button id="refresh-btn" type="button" class="btn" aria-label="Cập nhật vị trí xe">
                    <span class="spin">↻</span> Cập nhật
                </button>
            </div>
            <div class="legend">
                <span><i style="background:#10B981"></i> Xuất phát</span>
                <span><i style="background:#F59E0B"></i> Lấy hàng</span>
                <span><i style="background:#EF4444"></i> Giao hàng</span>
                <span><i style="background:#3B82F6"></i> Kết thúc</span>
                @if (count($map['points']) >= 2)
                    <span><i style="background:#4F46E5;border-radius:2px;width:14px;height:4px"></i> Tuyến dự kiến</span>
                @endif
                @if (count($map['traveled']) >= 2)
                    <span><i style="background:#10B981;border-radius:2px;width:14px;height:4px"></i> Xe đã chạy</span>
                @endif
            </div>
        @else
            <div class="empty">Chuyến chưa có lộ trình trên bản đồ. Vui lòng quay lại sau.</div>
        @endif
    </section>

    <section class="card live">
        <div class="live-left">
            <span class="pulse"></span>
            <div>
                <div class="live-title">Vị trí xe</div>
                <div id="gps-updated" class="muted">
                    {{ $initialPosition['position']['updated_at_human'] ?? 'Chưa có tín hiệu GPS' }}
                </div>
            </div>
        </div>
        <div id="gps-stale" class="warn hidden">⚠ Tín hiệu GPS đã cũ</div>
        <div id="poll-note" class="muted small">Tự động cập nhật mỗi 30 giây</div>
    </section>
</main>

<footer class="shell">
    Vị trí xe được cập nhật tự động từ thiết bị GPS của phương tiện.<br>
    Mọi thắc mắc về chuyến hàng, vui lòng liên hệ bộ phận điều vận ASG.
</footer>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
    const mapData = @json($map);
    const initialPosition = @json($initialPosition);
    const positionUrl = @json($positionUrl);
    const truckIconUrl = @json(asset('images/truck.png'));
    const plateNumber = @json($trip->vehicle?->plate_number ?? '');
    const isFinishedInitially = {{ $initialPosition['is_finished'] ? 'true' : 'false' }};

    const STATUS_CLASSES = {
        purple: 'badge-purple',
        info: 'badge-info',
        warning: 'badge-warning',
        success: 'badge-success',
        danger: 'badge-danger',
        gray: 'badge-gray',
    };

    const POINT_COLORS = {
        start: '#10B981',
        pickup: '#F59E0B',
        delivery: '#EF4444',
        end: '#3B82F6',
    };

    let map = null;
    let markersLayer = null;
    let vehicleMarker = null;
    let vehicleHalo = null;
    let pollTimer = null;
    let waitTimer = null;
    let finished = isFinishedInitially;

    const refreshBtn = document.getElementById('refresh-btn');
    const pollNote = document.getElementById('poll-note');
    const gpsUpdated = document.getElementById('gps-updated');
    const gpsStale = document.getElementById('gps-stale');
    const timelineRoot = document.getElementById('timeline-root');

    function pointIcon(type, label) {
        return L.divIcon({
            className: '',
            html: '<div class="map-pin" style="background:' + (POINT_COLORS[type] || '#64748B') + '">' + label + '</div>',
            iconSize: [30, 30],
            iconAnchor: [15, 15],
            popupAnchor: [0, -14],
        });
    }

    function textNode(tag, className, text) {
        const el = document.createElement(tag);
        if (className) el.className = className;
        el.textContent = text;
        return el;
    }

    function pointPopup(marker) {
        const wrap = document.createElement('div');
        wrap.appendChild(textNode('div', 'popup-title', marker.title));
        if (marker.description) {
            wrap.appendChild(textNode('div', 'popup-desc', marker.description));
        }
        return wrap;
    }

    function vehiclePopup(position) {
        const wrap = document.createElement('div');
        wrap.appendChild(textNode('div', 'popup-title', '🚛 ' + (plateNumber || 'Xe vận chuyển')));

        const speed = position.speed_kmh !== null && position.speed_kmh !== undefined
            ? position.speed_kmh.toFixed(0) + ' km/h'
            : '—';
        wrap.appendChild(textNode('div', 'popup-row', 'Tốc độ: ' + speed));

        if (position.address) {
            wrap.appendChild(textNode('div', 'popup-row', 'Vị trí: ' + position.address));
        }
        if (position.updated_at_human) {
            wrap.appendChild(textNode('div', 'popup-row', 'Cập nhật: ' + position.updated_at_human));
        }

        return wrap;
    }

    function setNotice(message, type) {
        if (!pollNote) return;
        pollNote.textContent = message || 'Tự động cập nhật mỗi 30 giây';
        pollNote.className = 'small ' + (type === 'error' ? 'notice-error' : (type === 'ok' ? 'notice-ok' : 'muted'));
    }

    function stopPolling() {
        if (pollTimer !== null) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
        if (waitTimer !== null) {
            clearInterval(waitTimer);
            waitTimer = null;
        }
    }

    function formatDurationVi(minutes) {
        if (minutes < 1) return 'dưới 1 phút';
        const hours = Math.floor(minutes / 60);
        const rem = minutes % 60;
        if (hours === 0) return rem + ' phút';
        return rem > 0 ? (hours + ' giờ ' + rem + ' phút') : (hours + ' giờ');
    }

    function refreshWaitingTimers() {
        document.querySelectorAll('[data-wait-since]').forEach(function (el) {
            const iso = el.getAttribute('data-wait-since');
            if (!iso) return;
            const startedMs = Date.parse(iso);
            if (Number.isNaN(startedMs)) return;
            const minutes = Math.max(0, Math.floor((Date.now() - startedMs) / 60000));
            const prefix = el.getAttribute('data-wait-prefix') || '';
            el.textContent = prefix + formatDurationVi(minutes);
        });
    }

    function buildTimelineCard(orderTimeline) {
        const card = document.createElement('article');
        card.className = 'card timeline-card';

        const head = document.createElement('div');
        head.className = 'timeline-head';

        const headLeft = document.createElement('div');
        headLeft.className = 'timeline-head-left';
        headLeft.appendChild(textNode('span', 'timeline-title', 'Hành trình đơn hàng'));
        if (orderTimeline.order_code) {
            headLeft.appendChild(textNode('span', 'order-tag', 'Đơn ' + orderTimeline.order_code));
        }
        head.appendChild(headLeft);

        const tone = orderTimeline.stage_tone || 'gray';
        head.appendChild(textNode('span', 'stage-pill tone-' + tone, orderTimeline.stage_label || ''));
        card.appendChild(head);

        if (orderTimeline.active_wait) {
            const wait = orderTimeline.active_wait;
            const banner = document.createElement('div');
            banner.className = 'wait-banner' + (wait.label === 'Đang chờ lấy hàng' ? ' is-pickup' : '');

            const left = document.createElement('div');
            left.className = 'wait-banner-left';
            left.appendChild(textNode('span', 'wait-dot', ''));

            const info = document.createElement('div');
            info.appendChild(textNode('div', 'wait-title', wait.label + ' tại ' + wait.location));
            info.appendChild(textNode('div', 'wait-sub', 'Xe đã đến lúc ' + wait.started_at_display));
            left.appendChild(info);
            banner.appendChild(left);

            const timer = textNode('div', 'wait-timer', 'Đã chờ ' + wait.duration_text);
            timer.setAttribute('data-wait-since', wait.started_at);
            timer.setAttribute('data-wait-prefix', 'Đã chờ ');
            banner.appendChild(timer);

            card.appendChild(banner);
        }

        const list = document.createElement('ol');
        list.className = 'timeline-list';

        (orderTimeline.steps || []).forEach(function (step) {
            const isWaiting = Boolean(step.waiting_started_at);
            const li = document.createElement('li');
            li.className = 'tl-item is-' + (step.state || 'pending') + (isWaiting ? ' is-waiting' : '');

            const rail = document.createElement('div');
            rail.className = 'tl-rail';
            const nodeText = step.state === 'done'
                ? '✓'
                : (step.state === 'current' ? '●' : (step.state === 'cancelled' ? '✕' : ''));
            rail.appendChild(textNode('span', 'tl-node', nodeText));
            rail.appendChild(textNode('span', 'tl-line', ''));
            li.appendChild(rail);

            const body = document.createElement('div');
            body.className = 'tl-body';

            const row = document.createElement('div');
            row.className = 'tl-row';
            row.appendChild(textNode('span', 'tl-label', step.label || ''));
            row.appendChild(textNode('span', 'tl-time', step.occurred_at_display || 'Chưa cập nhật'));
            body.appendChild(row);

            if (step.location) {
                body.appendChild(textNode('div', 'tl-loc', step.location));
            }
            if (step.address) {
                body.appendChild(textNode('div', 'tl-addr', step.address));
            }
            if (step.detail) {
                body.appendChild(textNode('div', 'tl-detail', step.detail));
            }

            if (isWaiting) {
                const waitDuration = orderTimeline.active_wait ? orderTimeline.active_wait.duration_text : 'dưới 1 phút';
                const pill = textNode('div', 'tl-pill tl-pill-wait', step.waiting_label + ': ' + waitDuration);
                pill.setAttribute('data-wait-since', step.waiting_started_at);
                pill.setAttribute('data-wait-prefix', step.waiting_label + ': ');
                body.appendChild(pill);
            } else if (step.duration_text && step.duration_label) {
                body.appendChild(textNode('div', 'tl-pill tl-pill-done', step.duration_label + ': ' + step.duration_text));
            }

            li.appendChild(body);
            list.appendChild(li);
        });

        card.appendChild(list);
        return card;
    }

    function applyTimeline(timelineOrders) {
        if (!timelineRoot || !Array.isArray(timelineOrders)) return;

        timelineRoot.replaceChildren();

        if (timelineOrders.length === 0) {
            timelineRoot.classList.add('hidden');
            return;
        }

        timelineRoot.classList.remove('hidden');
        timelineOrders.forEach(function (orderTimeline) {
            timelineRoot.appendChild(buildTimelineCard(orderTimeline));
        });
        refreshWaitingTimers();
    }

    function markExpired() {
        finished = true;
        stopPolling();
        if (refreshBtn) refreshBtn.disabled = true;
        setNotice('Link theo dõi đã hết hạn. Vui lòng liên hệ điều vận để nhận link mới.', 'error');
    }

    function markFinished() {
        finished = true;
        stopPolling();
        if (refreshBtn) refreshBtn.disabled = true;
        setNotice('Chuyến đã kết thúc. Bản đồ giữ vị trí cuối cùng của xe.');
    }

    function applyStatus(data) {
        const badge = document.getElementById('status-badge');
        if (!badge) return;
        badge.textContent = data.status_label;
        badge.className = 'badge ' + (STATUS_CLASSES[data.status_color] || 'badge-gray');
    }

    function updateVehicle(position) {
        if (!position) {
            if (vehicleMarker) {
                vehicleMarker.remove();
                vehicleMarker = null;
            }
            if (vehicleHalo) {
                vehicleHalo.remove();
                vehicleHalo = null;
            }
            if (gpsUpdated) gpsUpdated.textContent = 'Chưa có tín hiệu GPS';
            if (gpsStale) gpsStale.classList.add('hidden');
            return;
        }

        const latlng = [position.latitude, position.longitude];

        if (!map) return;

        if (!vehicleMarker) {
            vehicleHalo = L.circleMarker(latlng, {
                radius: 22,
                color: '#2563EB',
                fillColor: '#60A5FA',
                fillOpacity: 0.28,
                weight: 2,
            }).addTo(map);

            vehicleMarker = L.marker(latlng, {
                icon: L.icon({
                    iconUrl: truckIconUrl,
                    iconSize: [40, 40],
                    iconAnchor: [20, 20],
                    popupAnchor: [0, -18],
                }),
                zIndexOffset: 1000,
            }).addTo(map);
        } else {
            vehicleMarker.setLatLng(latlng);
            vehicleHalo.setLatLng(latlng);
        }

        vehicleMarker.bindPopup(vehiclePopup(position));

        if (gpsUpdated) {
            gpsUpdated.textContent = position.updated_at_human
                ? 'Cập nhật ' + position.updated_at_human
                : 'Đã có vị trí xe';
        }

        if (gpsStale) {
            gpsStale.classList.toggle('hidden', !position.is_stale);
        }
    }

    async function refreshPosition(manual) {
        if (finished) return;

        if (refreshBtn) {
            refreshBtn.disabled = true;
            refreshBtn.classList.add('loading');
        }

        try {
            const response = await fetch(positionUrl, {
                headers: { 'Accept': 'application/json' },
                cache: 'no-store',
            });

            if (response.status === 403) {
                markExpired();
                return;
            }

            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }

            const data = await response.json();

            applyStatus(data);
            applyTimeline(data.timeline);
            updateVehicle(data.position);

            if (data.is_finished) {
                markFinished();
                return;
            }

            if (manual) {
                setNotice('Đã cập nhật trạng thái và vị trí mới nhất.', 'ok');
            }
        } catch (error) {
            if (manual) {
                setNotice('Không thể cập nhật vị trí. Vui lòng kiểm tra kết nối mạng.', 'error');
            }
        } finally {
            if (refreshBtn) {
                refreshBtn.disabled = finished;
                refreshBtn.classList.remove('loading');
            }
        }
    }

    function initMap() {
        if (!mapData.has_points) return;

        map = L.map('tracking-map', {
            zoomControl: true,
            scrollWheelZoom: true,
        }).setView(mapData.center, 12);

        L.tileLayer(@js(\App\Enums\MapTile::Streets->value), {
            maxZoom: 20,
            attribution: @js(\App\Enums\MapTile::Streets->attribution()),
        }).addTo(map);

        markersLayer = L.layerGroup().addTo(map);

        mapData.markers.forEach(function (marker) {
            L.marker([marker.lat, marker.lng], { icon: pointIcon(marker.type, marker.label) })
                .bindPopup(pointPopup(marker))
                .addTo(markersLayer);
        });

        if (mapData.route && mapData.route.length >= 2) {
            L.polyline(mapData.route, {
                color: '#4F46E5',
                weight: 5,
                opacity: 0.85,
                lineJoin: 'round',
            }).addTo(map);
        } else if (mapData.points.length >= 2) {
            L.polyline(mapData.points, {
                color: '#94A3B8',
                weight: 3,
                opacity: 0.8,
                dashArray: '6 6',
            }).addTo(map);
        }

        // Tuyến đường xe đã chạy thực tế (từ GPS các mốc hành trình).
        if (mapData.traveled_route && mapData.traveled_route.length >= 2) {
            L.polyline(mapData.traveled_route, {
                color: '#10B981',
                weight: 4,
                opacity: 0.9,
                lineJoin: 'round',
            }).addTo(map);
        } else if (mapData.traveled && mapData.traveled.length >= 2) {
            L.polyline(mapData.traveled, {
                color: '#10B981',
                weight: 3,
                opacity: 0.85,
                dashArray: '4 6',
            }).addTo(map);
        }

        const bounds = L.latLngBounds([]);
        (mapData.points || []).concat(mapData.traveled || []).forEach(function (point) {
            bounds.extend(L.latLng(point[0], point[1]));
        });

        if (initialPosition.has_position) {
            bounds.extend(L.latLng(initialPosition.position.latitude, initialPosition.position.longitude));
        }

        if (bounds.isValid()) {
            map.fitBounds(bounds, { padding: [32, 32], maxZoom: 15 });
        }

        updateVehicle(initialPosition.position);

        // Leaflet cần biết kích thước thật sau khi layout ổn định (đặc biệt trên mobile).
        setTimeout(function () { map.invalidateSize(); }, 200);
    }

    if (refreshBtn) {
        refreshBtn.addEventListener('click', function () { refreshPosition(true); });
    }

    initMap();

    if (finished) {
        markFinished();
    } else {
        refreshWaitingTimers();
        pollTimer = setInterval(function () { refreshPosition(false); }, 30000);
        waitTimer = setInterval(refreshWaitingTimers, 30000);

        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'visible' && !finished) {
                refreshPosition(false);
            }
        });
    }
</script>
</body>
</html>
