@extends('layouts.app')
@section('title', __('home.home'))

@section('content')

<!-- Content Header (Page header) -->
{{-- Collapse the big orange banner: the global skin-yellow rule adds 200px bottom padding
     (with a matching -210px margin on .content-custom). Override locally so the welcome
     line sits tight and the dashboard cards start right below. --}}
<style>
    .skin-yellow .content-wrapper .content-header-custom,
    .skin-yellow-light .content-wrapper .content-header-custom {
        padding: 12px 15px !important;
    }
    .skin-yellow .content-wrapper .content-custom,
    .skin-yellow-light .content-wrapper .content-custom {
        margin-top: 0 !important;
    }
</style>

{{-- ============================================================
     Nivessa brand skin for the dashboard — matches nivessa.com
     (cream #FDF5E7, espresso #3B2E2A, terracotta #D59052, Poppins).
     Scoped to /home since this <style> only renders on this page.
     Reskins the page background, type, and card chrome only;
     semantic data colors (green = money / up, red = down / alerts)
     are intentionally left intact so the numbers stay readable.
     ============================================================ --}}
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700;800&display=swap">
<style>
    .content-wrapper, body { background: #FDF5E7 !important; }
    .content-header-custom h1, .content, .content-custom,
    .pp-card, .niv-card, .content .box, .info-box, .content .box-title {
        font-family: "Poppins", system-ui, -apple-system, sans-serif !important;
        color: #3B2E2A;
    }
    .content-header-custom h1 { color: #3B2E2A !important; font-weight: 700 !important; letter-spacing: -.01em; }

    /* Card chrome -> warm Nivessa card */
    .pp-card, .niv-card, .content .box {
        background: #FFFFFF !important;
        border: 1px solid #E7D9C0 !important;
        border-radius: 16px !important;
        box-shadow: 0 6px 20px rgba(59,46,42,.06) !important;
    }
    .content .box .box-header { border-bottom: 1px solid #F0E6D2 !important; }
    .content .box .box-title { font-weight: 600; color: #3B2E2A; }

    /* Classic AdminLTE info-boxes -> branded cards */
    .info-box.info-box-new-style {
        background: #FFFFFF !important;
        border: 1px solid #E7D9C0 !important;
        border-radius: 14px !important;
        box-shadow: 0 6px 20px rgba(59,46,42,.06) !important;
    }
    /* Cyan icon clashes with the brand — make it espresso. Green / yellow /
       red icons carry meaning (net, dues, returns) so leave them. */
    .info-box-icon.bg-aqua { background: #3B2E2A !important; color: #FDF5E7 !important; }

    /* Section / card headings: cool blue accent -> espresso */
    .niv-card h3 { color: #3B2E2A !important; border-bottom-color: #F0E6D2 !important; }
    .niv-card h3 .niv-sub { color: #8A7A6B !important; }

    /* Warm-tint the cool grey inner panels in the hero / cards */
    .pp-card div[style*="#f8fafc"] { background: #FDF7EC !important; }

    /* Primary actions -> espresso, terracotta on hover */
    .content .btn-primary {
        background: #3B2E2A !important; border-color: #3B2E2A !important;
        color: #FDF5E7 !important; border-radius: 8px !important; font-weight: 600;
    }
    .content .btn-primary:hover { background: #D59052 !important; border-color: #D59052 !important; color: #fff !important; }
    .content a:not(.btn):not(.info-box):not([class*="bg-"]) { color: #B5742F; }
    .content a:not(.btn):hover { color: #8f5a23; }
</style>

{{-- Orange welcome banner removed (Sarah 2026-06-03): it just repeated the
     "What's up, {name}" greeting in the hero card right below it. --}}

{{-- ============================================================
     Nivessa employee dashboard (new) — what's selling, collections
     bought, recent sales, top-dollar items. Lives above the classic
     admin widgets below.
     ============================================================ --}}
@if(auth()->user()->can('dashboard.data'))
<section class="content no-print" style="padding-bottom: 0;">

    {{-- Daily tasks — above everything else on the dashboard (manager ask,
         2026-09-14). Tasks & Projects otherwise has no personal view at
         all, so this is the only place an employee sees what's on their
         plate today without navigating there and scanning the "Assigned
         to" column themselves. Same checklist/status buttons as the
         standalone /tasks/end-shift page and the open/close-register
         prompts — marking a task here updates the same row everywhere. --}}
    @if(!empty($my_due_today_tasks))
        @include('tasks.partials.due_today_bubble', ['dueTodayTasks' => $my_due_today_tasks])
    @endif

    @if(!empty($my_sections))
        @include('home.partials._my_sections', ['my_sections' => $my_sections])
    @endif

    {{-- Morning opening prompt: shows for store staff until today's opening
         checklist is logged for their store. Clears once someone completes it. --}}
    @php $promptStore = \App\Http\Controllers\OpeningChecklistController::promptStore(); @endphp
    @if($promptStore)
        @php $promptStoreLabel = \App\Http\Controllers\OpeningChecklistController::STORE_LABELS[$promptStore] ?? 'The store'; @endphp
        <a href="{{ url('/opening-checklist') }}?store={{ $promptStore }}" style="text-decoration:none;display:block;">
            <div style="background:#FFF9DB;border:1px solid #E8CF68;border-left:6px solid #E8CF68;border-radius:12px;padding:16px 20px;margin-bottom:18px;display:flex;align-items:center;gap:16px;flex-wrap:wrap;font-family:'Inter Tight',system-ui,sans-serif;">
                <i class="fa fas fa-clipboard-check" style="font-size:26px;color:#B26A00;"></i>
                <div style="flex:1 1 280px;min-width:220px;">
                    <div style="font-size:16px;font-weight:800;color:#5A4410;">{{ $promptStoreLabel }} hasn't been opened yet today</div>
                    <div style="font-size:13.5px;color:#7a6a3a;margin-top:2px;">Run the morning opening checklist to set the floor up: lights, music, signs, full bins, and a tidy floor.</div>
                </div>
                <span style="background:#FFF2B3;border:1px solid #E8CF68;color:#5A4410;font-weight:800;font-size:14px;padding:10px 20px;border-radius:10px;white-space:nowrap;">Start checklist</span>
            </div>
        </a>
    @endif

    {{-- Evening closing prompt: shows for store staff from late afternoon until
         today's closing checklist is logged for their store. --}}
    @php $closePromptStore = \App\Http\Controllers\ClosingChecklistController::promptStore(); @endphp
    @if($closePromptStore)
        @php $closePromptStoreLabel = \App\Http\Controllers\ClosingChecklistController::STORE_LABELS[$closePromptStore] ?? 'The store'; @endphp
        <a href="{{ url('/closing-checklist') }}?store={{ $closePromptStore }}" style="text-decoration:none;display:block;">
            <div style="background:#EEF2FB;border:1px solid #B9C6E6;border-left:6px solid #B9C6E6;border-radius:12px;padding:16px 20px;margin-bottom:18px;display:flex;align-items:center;gap:16px;flex-wrap:wrap;font-family:'Inter Tight',system-ui,sans-serif;">
                <i class="fa fas fa-moon" style="font-size:26px;color:#3B5BA9;"></i>
                <div style="flex:1 1 280px;min-width:220px;">
                    <div style="font-size:16px;font-weight:800;color:#23335C;">{{ $closePromptStoreLabel }} hasn't been closed yet today</div>
                    <div style="font-size:13.5px;color:#5a6a8a;margin-top:2px;">Run the closing checklist before you leave: lock up, shut things down, and take out the trash.</div>
                </div>
                <span style="background:#DCE5F7;border:1px solid #B9C6E6;color:#23335C;font-weight:800;font-size:14px;padding:10px 20px;border-radius:10px;white-space:nowrap;">Start checklist</span>
            </div>
        </a>
    @endif

    <div style="background:#E9F5EC;border:1px solid #9FCFA9;border-left:6px solid #4C9A5E;border-radius:12px;padding:16px 20px;margin-bottom:18px;display:flex;align-items:center;gap:16px;flex-wrap:wrap;font-family:'Inter Tight',system-ui,sans-serif;">
        <i class="fa fas fa-phone" style="font-size:26px;color:#2E7D42;"></i>
        <div style="flex:1 1 280px;min-width:220px;">
            <div style="font-size:16px;font-weight:800;color:#1E4A2A;">Please keep <a href="https://my.quo.com" target="_blank" rel="noopener" style="color:#1E4A2A;text-decoration:underline;">Quo</a> open on your screen</div>
            <div style="font-size:13.5px;color:#3d6b48;margin-top:2px;">To answer calls and texts as they come in - especially in the afternoon and evening.</div>
        </div>
    </div>

    <style>
        .niv-card { background:#fff; border:1px solid #e6e8ec; border-radius:10px; padding:14px 16px; margin-bottom:18px; box-shadow:0 1px 3px rgba(0,0,0,.03); }
        .niv-card h3 { margin:0 0 10px 0; font-size:15px; text-transform:uppercase; letter-spacing:.6px; color:#1b6ca8; font-weight:700; border-bottom:1px solid #eef0f3; padding-bottom:8px; }
        .niv-card h3 .niv-sub { font-size:11px; color:#7b8796; text-transform:none; letter-spacing:0; font-weight:500; margin-left:8px; }
        .niv-card table { width:100%; font-size:13px; }
        .niv-card table td, .niv-card table th { padding:6px 8px; vertical-align:top; }
        .niv-card table tr + tr td { border-top:1px solid #f1f2f4; }
        .niv-chip { display:inline-block; padding:2px 8px; border-radius:999px; background:#eef2f7; color:#3c5a73; font-size:11px; font-weight:600; }
        .niv-chip.niv-chip-lp { background:#fde7f1; color:#9d174d; }
        .niv-chip.niv-chip-cd { background:#e0f2fe; color:#075985; }
        .niv-chip.niv-chip-cassette { background:#fff7ed; color:#9a3412; }
        .niv-chip.niv-chip-dvd { background:#ecfeff; color:#155e75; }
        .niv-chip.niv-chip-magazine { background:#f5f3ff; color:#5b21b6; }
        .niv-muted { color:#7b8796; font-size:12px; }
        .niv-money { font-weight:700; color:#1f7a45; }
    </style>

    {{-- ==========================================================
         Nick-style personal progress dashboard
         The first thing employees see when they log in.
         Focus: personal progress vs your own past, not ranking.
         ========================================================== --}}
    <style>
        .pp-card { background:#fff; border:1px solid #e5e7eb; border-radius:14px; padding:18px 22px; margin-bottom:14px; box-shadow:0 1px 3px rgba(0,0,0,0.03); }
        .pp-muted { color:#6b7280; font-size:12px; }
        .pp-micro { font-size:11px; color:#6b7280; }
        .pp-green { color:#3b6d11; }
        .pp-green-bg { background:#c0dd97; color:#173404; }
        .pp-green-bg-dark { background:#639922; color:#fff; }
        .pp-gray-bg { background:#d3d1c7; color:#2c2c2a; }
        .pp-arrow-up { display:inline-block; width:0; height:0; border-left:5px solid transparent; border-right:5px solid transparent; border-bottom:7px solid #3b6d11; margin-right:5px; vertical-align:middle; }
        .pp-arrow-down { display:inline-block; width:0; height:0; border-left:5px solid transparent; border-right:5px solid transparent; border-top:7px solid #991b1b; margin-right:5px; vertical-align:middle; }
        .pp-progress { height:8px; background:#e5e7eb; border-radius:4px; overflow:hidden; }
        .pp-progress > div { height:100%; }
        .pp-bar { height:74px; display:flex; align-items:flex-end; justify-content:center; border-radius:8px; padding-bottom:6px; font-size:11px; font-weight:600; }
        .pp-rank { width:28px; height:28px; border-radius:4px; display:inline-flex; align-items:center; justify-content:center; color:#fff; font-size:13px; font-weight:600; flex:0 0 auto; }
    </style>

    <div class="pp-card" style="padding:22px 26px;">
        <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom:18px;">
            <div>
                <div style="font-size:24px; font-weight:600; margin-bottom:2px;">What's up, {{ $me_first_name }} 🔥</div>
                <div class="pp-muted">Keep crushin' it. {{ \Carbon\Carbon::now()->format('l, F j') }}</div>
            </div>
            <div class="pp-muted" style="text-align:right;">
                <div>{{ $team_location_name ?? 'Store' }} · {{ \Carbon\Carbon::now()->format('g:ia') }}</div>
                <div style="margin-top:2px;">Shift: {{ $my_today_hrs >= 0.01 ? number_format($my_today_hrs, 1) . 'h' : '—' }}</div>
            </div>
        </div>

        <div style="display:grid; grid-template-columns: 1.3fr 1fr; gap:16px;">
            <div style="background:#f8fafc; border-radius:10px; padding:16px 20px;">
                <div class="pp-muted" style="margin-bottom:6px;">Today so far</div>
                <div style="font-size:34px; font-weight:600; line-height:1;">
                    @if(!is_null($my_today_rph))
                        ${{ number_format($my_today_rph, 0) }}<span style="font-size:16px; color:#6b7280; font-weight:400;">/hr</span>
                    @else
                        <span style="color:#9ca3af; font-size:18px; font-weight:500;">No shift yet — open your register to start</span>
                    @endif
                </div>
                @if(!is_null($my_vs_30d_pct))
                    <div style="margin-top:10px;">
                        @if($my_vs_30d_pct >= 0)
                            <span class="pp-arrow-up"></span>
                            <span style="font-size:12px; font-weight:500; color:#3b6d11;">+{{ number_format($my_vs_30d_pct, 0) }}% vs your 30-day avg</span>
                        @else
                            <span class="pp-arrow-down"></span>
                            <span style="font-size:12px; font-weight:500; color:#991b1b;">{{ number_format($my_vs_30d_pct, 0) }}% vs your 30-day avg</span>
                        @endif
                    </div>
                @elseif(!is_null($my_30d_rph_avg))
                    <div style="margin-top:10px;" class="pp-micro">30-day avg: ${{ number_format($my_30d_rph_avg, 0) }}/hr</div>
                @endif
            </div>

            <div style="background:#f8fafc; border-radius:10px; padding:16px 20px;">
                <div class="pp-muted" style="margin-bottom:6px;">Your best this week</div>
                <div style="font-size:22px; font-weight:600; line-height:1.2;">${{ number_format($my_7day_best_rph, 0) }}/hr</div>
                @if($my_7day_best_day)
                    <div class="pp-micro" style="margin:4px 0 0 0;">{{ $my_7day_best_day }} · ${{ number_format($my_beat_gap, 0) }} to beat it today</div>
                @endif
                <div class="pp-progress" style="margin-top:10px;">
                    @php
                        $beat_pct = $my_7day_best_rph > 0 && !is_null($my_today_rph) ? min(100, ($my_today_rph / $my_7day_best_rph) * 100) : 0;
                    @endphp
                    <div style="width:{{ $beat_pct }}%; background:#ba7517;"></div>
                </div>
            </div>
        </div>
    </div>

    @if($my_today_whatnot_count > 0)
        <div style="margin: 10px 4px 0 4px;" class="pp-micro">
            Whatnot orders rung up today: {{ $my_today_whatnot_count }} · ${{ number_format($my_today_whatnot_total, 0) }}
        </div>
    @endif

    {{-- Your earnings (commission on USED items sold from products you barcoded).
         Sealed vinyl/CD/cassettes and new equipment are excluded. Counts forward
         from 2026-05-15 — legacy inventory is not eligible. --}}
    <div class="pp-card">
        <div style="display:flex; justify-content:space-between; align-items:baseline; margin-bottom:14px;">
            <div style="font-size:16px; font-weight:700;">Your Earnings — Bonus Pay from Listings &amp; Sales</div>
            <div class="pp-muted">listing pay + sales bonus</div>
        </div>
        <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px;">
            <div style="background:#f0fdf4; border:1px solid #bbf7d0; border-radius:10px; padding:14px 18px;">
                <div class="pp-muted" style="margin-bottom:8px; font-size:16px; font-weight:800; color:#166534; letter-spacing:0.2px;">Today</div>
                <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:12px;">
                    <div>
                        <div style="font-size:24px; font-weight:600; color:#15803d; line-height:1;">
                            ${{ number_format($my_earnings_today, 2) }}
                        </div>
                        <div class="pp-micro" style="margin-top:6px;">listing pay</div>
                    </div>
                    <div>
                        <div style="font-size:24px; font-weight:600; color:#15803d; line-height:1;">
                            ${{ number_format($my_sales_bonus_today, 2) }}
                        </div>
                        <div class="pp-micro" style="margin-top:6px;">sales bonus{{ $sales_bonus_live ? '' : '*' }}</div>
                    </div>
                    <div>
                        <div style="font-size:24px; font-weight:600; color:#15803d; line-height:1;">
                            {{ number_format($my_used_barcoded_today) }}
                        </div>
                        <div class="pp-micro" style="margin-top:6px;">item{{ $my_used_barcoded_today == 1 ? '' : 's' }} barcoded</div>
                    </div>
                </div>
            </div>
            <div style="background:#f0fdf4; border:1px solid #bbf7d0; border-radius:10px; padding:14px 18px;">
                <div class="pp-muted" style="margin-bottom:8px; font-size:16px; font-weight:800; color:#166534; letter-spacing:0.2px;">Last 2 weeks</div>
                <div style="display:grid; grid-template-columns:1fr 1fr 1fr; gap:12px;">
                    <div>
                        <div style="font-size:24px; font-weight:600; color:#15803d; line-height:1;">
                            ${{ number_format($my_earnings_2wk, 2) }}
                        </div>
                        <div class="pp-micro" style="margin-top:6px;">listing pay</div>
                    </div>
                    <div>
                        <div style="font-size:24px; font-weight:600; color:#15803d; line-height:1;">
                            ${{ number_format($my_sales_bonus_2wk, 2) }}
                        </div>
                        <div class="pp-micro" style="margin-top:6px;">sales bonus{{ $sales_bonus_live ? '' : '*' }}</div>
                    </div>
                    <div>
                        <div style="font-size:24px; font-weight:600; color:#15803d; line-height:1;">
                            {{ number_format($my_used_barcoded_2wk) }}
                        </div>
                        <div class="pp-micro" style="margin-top:6px;">item{{ $my_used_barcoded_2wk == 1 ? '' : 's' }} barcoded</div>
                    </div>
                </div>
            </div>
        </div>
        <div class="pp-micro" style="margin-top:10px;">
            <strong>Listing pay</strong> = 3% of used items sold from products you barcoded (2% if sold before Jan 1, 2027; excludes sealed/new stock; since 2026-05-15).
            <strong>Sales bonus</strong> = 2.5% of what you ring over your daily sales target. Before Jan 1, 2027 it was 2%, 4% on the peak-hour share.
            @unless($sales_bonus_live) *Sales bonus isn't live yet — that figure is a projection. @endunless
            See <a href="{{ url('/my-earnings') }}">My Earnings</a> for the day-by-day breakdown.
        </div>
    </div>

    {{-- Program-to-date per-employee leaderboard.
         All columns share the same rollout gate (p.created_at >= 2026-05-15)
         so "Items barcoded" and "Items sold" cover the same set of products.
         OWNER-ONLY: cross-employee data, gated to Jon. --}}
    @if(auth()->user()->first_name === 'Jon')
    <div class="pp-card">
        <div style="display:flex; justify-content:space-between; align-items:baseline; margin-bottom:14px;">
            <div style="font-size:14px; font-weight:600;">Barcoding & earnings — {{ $last_month_label }}</div>
            <div class="pp-muted">3% commission on used items sold (2% before Jan 1, 2027)</div>
        </div>
        @if($used_barcoded_last_month->isEmpty())
            <div class="pp-micro" style="padding:6px 0;">Nobody's barcoded a used item since the {{ $last_month_label }} rollout yet. This populates as items get tagged from today on.</div>
        @else
            <table style="width:100%; font-size:13px;">
                <thead>
                    <tr style="text-align:left; color:#6b7280; font-size:12px;">
                        <th style="padding:6px 8px;">#</th>
                        <th style="padding:6px 8px;">Employee</th>
                        <th style="padding:6px 8px; text-align:right;">Items barcoded</th>
                        <th style="padding:6px 8px; text-align:right;">Items sold</th>
                        <th style="padding:6px 8px; text-align:right;">Sale value</th>
                        <th style="padding:6px 8px; text-align:right;">Earnings</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($used_barcoded_last_month as $i => $row)
                        <tr style="border-top:1px solid #f1f2f4;">
                            <td style="padding:6px 8px; color:#6b7280;">{{ $i + 1 }}</td>
                            <td style="padding:6px 8px;">{{ trim($row->employee) ?: 'Unknown (#'.$row->created_by.')' }}</td>
                            <td style="padding:6px 8px; text-align:right;">{{ number_format($row->cnt) }}</td>
                            <td style="padding:6px 8px; text-align:right;">{{ number_format($row->items_sold) }}</td>
                            <td style="padding:6px 8px; text-align:right; color:#6b7280;">${{ number_format($row->gross, 2) }}</td>
                            <td style="padding:6px 8px; text-align:right; font-weight:600; color:#15803d;">${{ number_format($row->earnings, 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <div class="pp-micro" style="margin-top:8px;">
                Counts items barcoded on/after the rollout. "Items sold" = items from that same set that have already sold. Excludes sealed and new-equipment categories.
            </div>
        @endif
    </div>
    @endif

    {{-- 7-day streak --}}
    <div class="pp-card">
        <div style="display:flex; justify-content:space-between; align-items:baseline; margin-bottom:14px;">
            <div style="font-size:14px; font-weight:600;">Your 7-day streak</div>
            <div class="pp-muted">{{ $my_streak_above }} of 7 above your average</div>
        </div>
        <div style="display:grid; grid-template-columns:repeat(7, 1fr); gap:8px;">
            @foreach($my_7day as $e)
                @php
                    if ($e->is_today) { $cls = 'pp-green-bg-dark'; }
                    elseif (!is_null($e->rph) && $e->above_avg) { $cls = 'pp-green-bg'; }
                    else { $cls = 'pp-gray-bg'; }
                    $is_best = $my_7day_best_day === $e->day && !$e->is_today;
                @endphp
                <div style="text-align:center;">
                    <div class="pp-bar {{ $cls }}" style="height: {{ max(36, $e->bar_pct * 0.74) }}px;">
                        {{ is_null($e->rph) ? '—' : number_format($e->rph, 0) }}
                    </div>
                    <div class="pp-micro" style="margin-top:4px;">
                        {{ $e->day }}{{ $is_best ? ' ★' : '' }}{{ $e->is_today ? ' · today' : '' }}
                    </div>
                </div>
            @endforeach
        </div>
    </div>

    {{-- Daily goals --}}
    <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:14px;">
        <div class="pp-card" style="margin-bottom:0;">
            <div style="display:flex; justify-content:space-between; align-items:baseline; margin-bottom:8px;">
                <div class="pp-muted">Price {{ $goal_priced_today }} items today</div>
                <div style="font-size:13px; font-weight:600;">{{ $my_priced_today }} / {{ $goal_priced_today }}</div>
            </div>
            <div class="pp-progress">
                @php $priced_pct = min(100, ($my_priced_today / max(1, $goal_priced_today)) * 100); @endphp
                <div style="width:{{ $priced_pct }}%; background:#534ab7;"></div>
            </div>
            <div class="pp-micro" style="margin-top:8px;">
                @if($my_priced_today >= $goal_priced_today)
                    Goal hit — keep going!
                @else
                    {{ $goal_priced_today - $my_priced_today }} more to hit your daily goal
                @endif
            </div>
        </div>
        <div class="pp-card" style="margin-bottom:0;">
            <div style="display:flex; justify-content:space-between; align-items:baseline; margin-bottom:8px;">
                <div class="pp-muted">Rewards signups</div>
                <div style="font-size:13px; font-weight:600;">{{ $rewards_me_today }} / {{ $goal_rewards_today }}</div>
            </div>
            <div class="pp-progress">
                @php $rew_pct = min(100, ($rewards_me_today / max(1, $goal_rewards_today)) * 100); @endphp
                <div style="width:{{ $rew_pct }}%; background:#1d9e75;"></div>
            </div>
            <div class="pp-micro" style="margin-top:8px;">
                @if($rewards_me_today >= $goal_rewards_today)
                    Daily streak locked in
                @else
                    {{ $goal_rewards_today - $rewards_me_today }} more for the daily streak
                @endif
            </div>
        </div>
    </div>

    {{-- Nice sales today (your top rings) --}}
    <div class="pp-card">
        <div style="display:flex; justify-content:space-between; align-items:baseline; margin-bottom:14px;">
            <div style="font-size:14px; font-weight:600;">Nice sales today</div>
            <div class="pp-micro">Your top rings{{ $my_today_items_total ? ', '.$my_top_today->count().' of '.$my_today_items_total : '' }}</div>
        </div>
        <div style="display:flex; flex-direction:column; gap:8px;">
            @forelse($my_top_today as $i => $s)
                @php $rank_bg = $i === 0 ? '#ba7517' : '#888780'; @endphp
                <div style="display:flex; justify-content:space-between; align-items:center; padding:8px 12px; background:#f8fafc; border-radius:8px;">
                    <div style="display:flex; align-items:center; gap:10px; min-width:0;">
                        <div class="pp-rank" style="background:{{ $rank_bg }};">{{ $i + 1 }}</div>
                        <span style="font-size:13px;">{{ $s->artist ? $s->artist . ' — ' : '' }}{{ $s->name }}@if($s->format) <span class="pp-micro">[{{ $s->format }}]</span>@endif</span>
                    </div>
                    <span style="font-size:14px; font-weight:600; color:#3b6d11;">${{ number_format($s->price, 0) }}</span>
                </div>
            @empty
                <div class="pp-micro" style="padding:8px 0;">Ring something up and your top sales will land here.</div>
            @endforelse
        </div>
    </div>

    {{-- Team goal today --}}
    <div class="pp-card">
        <div style="font-size:14px; font-weight:600; margin-bottom:4px;">{{ $team_location_name ?? 'Store' }} today — team</div>
        <div class="pp-muted" style="margin-bottom:14px;">Everyone's in on this one</div>
        <div style="display:flex; justify-content:space-between; align-items:baseline; margin-bottom:8px;">
            <span style="font-size:13px;">${{ number_format($team_today_rev, 0) }} / ${{ number_format($team_goal, 0) }} daily goal</span>
            <span style="font-size:13px; font-weight:600; color:{{ $team_pct >= 100 ? '#16a34a' : '#534ab7' }};">
                {{ number_format($team_pct, 0) }}% of pace
            </span>
        </div>
        <div class="pp-progress" style="height:12px; border-radius:6px;">
            <div style="width:{{ $team_bar_width }}%; background:{{ $team_pct >= 100 ? '#16a34a' : '#534ab7' }};"></div>
        </div>
        <div class="pp-micro" style="margin-top:10px;">
            @php
                $rem_pace = max(0, $team_goal_so_far - $team_today_rev);
                $rem_day  = max(0, $team_goal - $team_today_rev);
            @endphp
            @if($team_today_rev >= $team_goal)
                Daily goal smashed — nice work
            @elseif($rem_pace > 0)
                ${{ number_format($rem_pace, 0) }} behind pace · pace target by now ${{ number_format($team_goal_so_far, 0) }} · ${{ number_format($rem_day, 0) }} to full goal
            @else
                Ahead of pace · ${{ number_format($rem_day, 0) }} to full daily goal
            @endif
        </div>
    </div>

    {{-- ==========================================================
         Top Sellers by Store — what's hot, what's moving, what to push
         Store tabs (Hollywood / Pico / Online) × dimension tabs (Genres / Artists / Records)
         ========================================================== --}}
    @if(!empty($ts_stores))
    <style>
        .ts-module { background:#fff; border:1px solid #e5e7eb; border-radius:14px; padding:20px 24px; margin-bottom:14px; box-shadow:0 1px 3px rgba(0,0,0,0.03); }
        .ts-title { font-size:16px; font-weight:600; margin:0; }
        .ts-sub { font-size:12px; color:#6b7280; margin:0 0 14px 0; }
        .ts-tab-row { display:flex; gap:4px; margin-bottom:14px; border-bottom:1px solid #e5e7eb; align-items:center; justify-content:space-between; }
        .ts-tab-group { display:flex; gap:4px; }
        .ts-tab { padding:8px 14px; font-size:13px; color:#6b7280; cursor:pointer; border-bottom:2px solid transparent; margin-bottom:-1px; }
        .ts-tab.active { font-weight:600; color:#0f172a; border-bottom-color:#534ab7; }
        .ts-range-select { font-size:12px; color:#374151; border:1px solid #e5e7eb; border-radius:6px; padding:5px 8px; background:#fff; margin-bottom:6px; }
        .ts-body.loading { opacity:0.5; }
        .ts-pill-row { display:flex; gap:6px; margin-bottom:16px; flex-wrap:wrap; }
        .ts-pill { padding:6px 12px; font-size:12px; color:#6b7280; border:1px solid #e5e7eb; border-radius:16px; cursor:pointer; background:#fff; }
        .ts-pill.active { background:#eeedfe; color:#3c3489; border-color:transparent; font-weight:600; }
        .ts-row { display:grid; grid-template-columns:24px 1fr 140px 80px 80px; gap:12px; align-items:center; padding:12px; background:#f8fafc; border-radius:8px; margin-bottom:8px; }
        .ts-rank { font-size:13px; font-weight:600; color:#6b7280; text-align:center; }
        .ts-label { font-size:14px; font-weight:500; margin:0; }
        .ts-sub-num { font-size:11px; color:#6b7280; margin:2px 0 0 0; }
        .ts-bar { height:8px; background:#e5e7eb; border-radius:4px; overflow:hidden; }
        .ts-bar > div { height:100%; background:#534ab7; }
        .ts-trend { display:flex; align-items:center; gap:4px; font-size:11px; font-weight:500; }
        .ts-trend-up { color:#3b6d11; }
        .ts-trend-up .arrow { width:0; height:0; border-left:4px solid transparent; border-right:4px solid transparent; border-bottom:6px solid #3b6d11; }
        .ts-trend-down { color:#991b1b; }
        .ts-trend-down .arrow { width:0; height:0; border-left:4px solid transparent; border-right:4px solid transparent; border-top:6px solid #991b1b; }
        .ts-trend-flat { color:#6b7280; }
        .ts-trend-flat .arrow { width:6px; height:2px; background:#6b7280; }
        .ts-tag { font-size:11px; color:#6b7280; }
        .ts-tag.hot { color:#9a3412; font-weight:600; }
        .ts-tag.rising { color:#065f46; font-weight:600; }
        .ts-tag.cooling { color:#991b1b; }
        .ts-insight-row { display:flex; justify-content:space-between; align-items:center; margin-top:18px; padding-top:14px; border-top:1px solid #e5e7eb; }
        .ts-insight { font-size:12px; color:#6b7280; margin:0; }
        .ts-breakdown-link { font-size:12px; color:#185fa5; text-decoration:none; }
    </style>

    <div class="ts-module">
        <div style="display:flex; justify-content:space-between; align-items:baseline; margin-bottom:2px;">
            <div class="ts-title">What's hot right now</div>
            <div class="ts-sub" style="margin-bottom:0;" data-ts-range-label>Last {{ $ts_ranges[array_search($ts_default_range, array_column($ts_ranges, 'key'))]['label'] }}</div>
        </div>
        <div class="ts-sub">Know what's moving, know what to push</div>

        <div class="ts-tab-row" id="ts-store-tabs">
            {{-- Store tabs --}}
            <div class="ts-tab-group">
                @foreach($ts_stores as $i => $s)
                    <div class="ts-tab {{ $i === 0 ? 'active' : '' }}" data-store="{{ $s['key'] }}">{{ $s['label'] }}</div>
                @endforeach
            </div>
            {{-- Time range — the other 5 options are fetched on demand (see tsRefresh JS below). --}}
            <select class="ts-range-select">
                @foreach($ts_ranges as $range)
                    <option value="{{ $range['key'] }}" {{ $range['key'] === $ts_default_range ? 'selected' : '' }}>{{ $range['label'] }}</option>
                @endforeach
            </select>
        </div>

        {{-- Dimension pills --}}
        <div class="ts-pill-row" id="ts-dim-pills">
            <div class="ts-pill active" data-dim="genres">Genres</div>
            <div class="ts-pill" data-dim="artists">Artists</div>
            <div class="ts-pill" data-dim="records">Individual records</div>
        </div>

        {{-- Rollup tables per [store × dim] at the default range — only one
             visible at a time. Other ranges are fetched into new .ts-body
             blocks on demand (see JS below) and cached client-side. --}}
        @foreach($ts_stores as $i => $s)
            @foreach(['genres', 'artists', 'records'] as $dim)
                @php $rows = $ts_data[$s['key']][$dim] ?? collect(); @endphp
                <div class="ts-body" data-store="{{ $s['key'] }}" data-dim="{{ $dim }}" data-range="{{ $ts_default_range }}" style="display: {{ ($i === 0 && $dim === 'genres') ? 'block' : 'none' }};">
                    @include('home.partials._ts-rows', ['rows' => $rows, 'store' => $s])
                </div>
            @endforeach
        @endforeach

        @if($ts_insight)
        <div class="ts-insight-row">
            <p class="ts-insight">{{ $ts_insight }}</p>
            <a href="{{ action('ReportController@categorySalesReport') }}" class="ts-breakdown-link">See full breakdown →</a>
        </div>
        @endif
    </div>

    {{-- Tab/pill click handler lives in @section('javascript') at the bottom of the
         file, because jQuery is loaded AFTER @yield('content') by the layout. Running
         inline here caused "$ is not defined" and broke every tab + pill click. --}}
    @endif

    {{-- ==========================================================
         Fastest Selling Genres — turnover speed (avg days from
         intake to sale). Complements "What's hot" which ranks by
         revenue: a genre can be hot AND slow (high $ per record,
         long shelf life) or fast but lower revenue. Both signals
         together drive what to face out + what to keep stocking.
         Store tabs reuse the same scope keys as the MTD/YTD cards
         (all / hollywood / pico) so behavior stays consistent.
         ========================================================== --}}
    @if(isset($fsg_rows))
    <style>
        .fsg-module { background:#fff; border:1px solid #e5e7eb; border-radius:14px; padding:20px 24px; margin-bottom:14px; box-shadow:0 1px 3px rgba(0,0,0,0.03); }
        .fsg-title { font-size:16px; font-weight:600; margin:0; }
        .fsg-sub { font-size:12px; color:#6b7280; margin:0 0 14px 0; }
        .fsg-tab-row { display:flex; gap:4px; margin-bottom:14px; border-bottom:1px solid #e5e7eb; align-items:flex-end; justify-content:space-between; flex-wrap:wrap; }
        .fsg-tab-group { display:flex; gap:4px; }
        .fsg-tab { padding:8px 14px; font-size:13px; color:#6b7280; cursor:pointer; border-bottom:2px solid transparent; margin-bottom:-1px; }
        .fsg-tab.active { font-weight:600; color:#0f172a; border-bottom-color:#3b6d11; }
        .fsg-controls { display:flex; gap:6px; align-items:center; flex-wrap:wrap; justify-content:flex-end; margin-bottom:6px; }
        .fsg-custom { display:inline-flex; gap:6px; align-items:center; }
        .fsg-select { font-size:12px; color:#374151; border:1px solid #e5e7eb; border-radius:6px; padding:5px 8px; background:#fff; height:30px; }
        .fsg-body.loading { opacity:0.5; }
        .fsg-row { display:grid; grid-template-columns:24px 1fr 120px 64px 76px 110px 70px 72px 90px; gap:12px; align-items:center; padding:4px 10px; border-bottom:1px solid #f1f5f9; }
        .fsg-row.fsg-with-buy { grid-template-columns:24px 1fr 100px 64px 76px 110px 70px 72px 80px 130px; }
        .fsg-turn { font-size:13px; font-weight:600; color:#0f172a; text-align:right; }
        .fsg-turn.up { color:#065f46; }
        .fsg-turn.down { color:#991b1b; }
        .fsg-turn.none { color:#9ca3af; font-weight:400; }
        .fsg-buy { font-size:11px; font-weight:600; color:#6b7280; white-space:nowrap; }
        .fsg-buy.hot, .fsg-buy.warm { color:#065f46; }
        .fsg-buy.cool, .fsg-buy.cold { color:#991b1b; }
        .fsg-row:nth-child(odd) { background:#f8fafc; }
        .fsg-row > div { min-width:0; }
        .fsg-rank { font-size:13px; font-weight:600; color:#6b7280; text-align:center; }
        .fsg-label { font-size:13px; font-weight:500; margin:0; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .fsg-sub-num { font-size:11px; font-weight:400; color:#6b7280; margin-left:6px; }
        .fsg-cat { display:inline-block; font-size:11px; font-weight:500; color:#374151; background:#eef2f7; border-radius:4px; padding:0 6px; margin-left:6px; }
        .fsg-bar { height:6px; background:#e5e7eb; border-radius:4px; overflow:hidden; }
        .fsg-bar > div { height:100%; background:#3b6d11; }
        .fsg-days { font-size:13px; font-weight:600; color:#0f172a; text-align:right; }
        .fsg-days-num { font-size:14px; }
        .fsg-days-unit { font-size:11px; color:#6b7280; margin-left:2px; }
        .fsg-tag { font-size:11px; color:#6b7280; }
        .fsg-price { font-size:13px; font-weight:600; color:#0f172a; text-align:right; }
        .fsg-stock { font-size:13px; font-weight:600; color:#0f172a; text-align:right; }
        .fsg-stock.zero { color:#991b1b; }
        .fsg-ppd { font-size:13px; font-weight:600; color:#065f46; text-align:right; }
        .fsg-ppd.neg { color:#991b1b; }
        .fsg-ppd.none { color:#9ca3af; font-weight:400; }
        .fsg-clickable { cursor:pointer; }
        .fsg-clickable:hover { background:#eef6e8 !important; }
        .fsg-stock-link { text-decoration:underline dotted; text-underline-offset:3px; }
        .fsg-stock-link:hover { color:#3b6d11; }
        .fsg-head { background:none !important; border-bottom:1px solid #e5e7eb; font-size:11px; color:#6b7280; text-transform:uppercase; letter-spacing:.03em; }
        .fsg-sort { cursor:pointer; user-select:none; white-space:nowrap; }
        .fsg-sort:hover { color:#0f172a; }
        .fsg-sort.asc::after { content:' ▲'; font-size:9px; }
        .fsg-sort.desc::after { content:' ▼'; font-size:9px; }
        .fsg-tag.blazing { color:#9a3412; font-weight:600; }
        .fsg-tag.fast { color:#065f46; font-weight:600; }
        .fsg-tag.slow { color:#991b1b; }
        .fsg-empty { padding:16px; text-align:center; font-size:12px; color:#6b7280; }
    </style>

    <div class="fsg-module">
        <div style="display:flex; justify-content:space-between; align-items:baseline; margin-bottom:2px;">
            <div class="fsg-title">Fastest selling genres</div>
            <div class="fsg-sub" style="margin-bottom:0;" data-fsg-range-label>Last {{ $fsg_ranges[$fsg_default_range]['label'] }}</div>
        </div>
        <div class="fsg-sub">Avg days from intake to sale — lower is faster (genres with ≥5 sales)</div>

        <div class="fsg-tab-row" id="fsg-store-tabs">
            {{-- Store tabs — Both / Hollywood / Pico (mirrors MTD/YTD scope keys). --}}
            <div class="fsg-tab-group">
                @foreach($fsg_scope_defs as $i => $def)
                    <div class="fsg-tab {{ $i === 0 ? 'active' : '' }}" data-scope="{{ $def['key'] }}">{{ $def['label'] }}</div>
                @endforeach
            </div>
            <div class="fsg-controls">
                <select class="fsg-select fsg-category-select">
                    <option value="">All categories</option>
                    @foreach($fsg_categories as $cat_id => $cat_name)
                        <option value="{{ $cat_id }}">{{ $cat_name }}</option>
                    @endforeach
                </select>
                {{-- Time range — how far back the turnover average looks. --}}
                <select class="fsg-select fsg-range-select">
                    @foreach($fsg_ranges as $range)
                        <option value="{{ $range['key'] }}" {{ $range['key'] === $fsg_default_range ? 'selected' : '' }}>{{ $range['label'] }}</option>
                    @endforeach
                    <option value="custom">Custom dates…</option>
                </select>
                <span class="fsg-custom" style="display:none;">
                    <input type="date" class="fsg-select fsg-start" max="{{ date('Y-m-d') }}">
                    <span class="fsg-sub-num">to</span>
                    <input type="date" class="fsg-select fsg-end" max="{{ date('Y-m-d') }}" value="{{ date('Y-m-d') }}">
                </span>
            </div>
        </div>

        <div class="fsg-body">
            @include('home.partials._fsg-rows', ['rows' => $fsg_rows])
        </div>
    </div>
    @endif

    {{-- OLD metrics kept below as secondary "business-wide" dashboard.
         Can be collapsed/removed once the personal dashboard proves out. --}}

    {{-- Progress: MoM, YoY, and personal month-over-month --}}
    {{-- Store scope toggle for the two All-Stores cards below. Flipping this
         swaps the visible scope block inside each card — no page reload.
         Sarah 2026-04-22: wanted to see Hollywood vs Pico vs combined.
         Admin-only: the two store-revenue cards (MTD + YTD) and their
         scope toggle are hidden from non-admin employees. --}}
    @if($is_admin)
    <style>
        .sales-scope { display:flex; align-items:center; gap:6px; margin-bottom:10px; flex-wrap:wrap; }
        .sales-scope-label { font-size:12px; color:#6b7280; margin-right:4px; }
        .sales-scope-btn { padding:5px 12px; font-size:12px; color:#6b7280; border:1px solid #e5e7eb; border-radius:16px; cursor:pointer; background:#fff; }
        .sales-scope-btn.active { background:#ffedd5; color:#9a3412; border-color:#fdba74; font-weight:600; }
        .sales-scope-body { display:none; }
        .sales-scope-body.active { display:block; }
    </style>
    <div class="row sales-scope-row">
        <div class="col-md-6">
            <div class="sales-scope" id="sales-scope-toggle">
                <span class="sales-scope-label"><i class="fa fa-store"></i> Store:</span>
                @foreach($sales_scope_keys as $i => $key)
                    <button type="button" class="sales-scope-btn {{ $i === 0 ? 'active' : '' }}" data-scope="{{ $key }}">{{ $sales_scope[$key]['label'] }}</button>
                @endforeach
            </div>
        </div>
    </div>
    @endif
    <div class="row">
        {{-- All-Stores sales: MTD + YTD shown side-by-side. Each card embeds
             one body per scope (all / hollywood / pico) and the toggle above
             flips which one is visible. Admin-only. --}}
        @if($is_admin)
        <div class="col-md-3">
            <div class="niv-card" style="background:linear-gradient(135deg,#fff7ed,#ffedd5);">
                <h3 style="color:#9a3412; margin:0;">
                    <i class="fa fa-chart-line"></i> All Stores — MTD
                    <span class="niv-sub sales-scope-sub" data-scope-sub></span>
                </h3>
                @foreach($sales_scope_keys as $i => $key)
                    @php $s = $sales_scope[$key]; @endphp
                    <div class="sales-scope-body {{ $i === 0 ? 'active' : '' }}" data-scope="{{ $key }}">
                        <div style="font-size:26px; font-weight:800; color:#9a3412; margin-top:6px;">${{ number_format($s['mtd'], 0) }}</div>
                        <div class="niv-muted" style="margin-top:4px;">
                            @if(is_null($s['mom_pct']))
                                vs last month same range: ${{ number_format($s['lm'], 0) }}
                            @else
                                <strong style="color:{{ $s['mom_pct'] >= 0 ? '#065f46' : '#991b1b' }};">{{ $s['mom_pct'] >= 0 ? '▲' : '▼' }} {{ number_format(abs($s['mom_pct']), 1) }}%</strong>
                                vs last month (${{ number_format($s['lm'], 0) }})
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
        <div class="col-md-3">
            <div class="niv-card" style="background:linear-gradient(135deg,#fff7ed,#ffedd5);">
                <h3 style="color:#9a3412; margin:0;">
                    <i class="fa fa-chart-line"></i> All Stores — YTD
                    <span class="niv-sub sales-scope-sub" data-scope-sub></span>
                </h3>
                @foreach($sales_scope_keys as $i => $key)
                    @php $s = $sales_scope[$key]; @endphp
                    <div class="sales-scope-body {{ $i === 0 ? 'active' : '' }}" data-scope="{{ $key }}">
                        <div style="font-size:26px; font-weight:800; color:#9a3412; margin-top:6px;">${{ number_format($s['ytd'], 0) }}</div>
                        <div class="niv-muted" style="margin-top:4px;">
                            @if(is_null($s['yoy_pct']))
                                vs same range last year: ${{ number_format($s['ly'], 0) }}
                            @else
                                <strong style="color:{{ $s['yoy_pct'] >= 0 ? '#065f46' : '#991b1b' }};">{{ $s['yoy_pct'] >= 0 ? '▲' : '▼' }} {{ number_format(abs($s['yoy_pct']), 1) }}%</strong>
                                vs last year (${{ number_format($s['ly'], 0) }})
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
        @endif
        <div class="col-md-3">
            <div class="niv-card" style="background:linear-gradient(135deg,#fef3c7,#fde68a);">
                <h3 style="color:#78350f;"><i class="fa fa-trophy"></i> You — Priced MTD</h3>
                <div style="font-size:26px; font-weight:800; color:#78350f;">{{ number_format($my_mtd_priced) }}</div>
                <div class="niv-muted" style="margin-top:4px;">
                    @if(is_null($my_priced_pct))
                        last month: {{ number_format($my_lm_priced) }}
                    @else
                        <strong style="color:{{ $my_priced_pct >= 0 ? '#065f46' : '#991b1b' }};">{{ $my_priced_pct >= 0 ? '▲' : '▼' }} {{ number_format(abs($my_priced_pct), 1) }}%</strong>
                        vs last month ({{ number_format($my_lm_priced) }})
                    @endif
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="niv-card" style="background:linear-gradient(135deg,#faf5ff,#f3e8ff);">
                <h3 style="color:#6b21a8;"><i class="fa fa-medal"></i> You — Rung Up MTD</h3>
                <div style="font-size:26px; font-weight:800; color:#6b21a8;">{{ number_format($my_mtd_rung) }}</div>
                <div class="niv-muted" style="margin-top:4px;">
                    @if(is_null($my_rung_pct))
                        last month: {{ number_format($my_lm_rung) }}
                    @else
                        <strong style="color:{{ $my_rung_pct >= 0 ? '#065f46' : '#991b1b' }};">{{ $my_rung_pct >= 0 ? '▲' : '▼' }} {{ number_format(abs($my_rung_pct), 1) }}%</strong>
                        vs last month ({{ number_format($my_lm_rung) }})
                    @endif
                </div>
            </div>
        </div>
    </div>

    {{-- Top 3 leaderboard this week --}}
    <div class="row">
        <div class="col-md-12">
            <div class="niv-card">
                <h3><i class="fa fa-trophy" style="color:#f59e0b;"></i> This Week's Top 3 <span class="niv-sub">by sales revenue — race you to #1</span>
                    <a href="{{ action('ReportController@employeeLeaderboard') }}" class="btn btn-xs btn-default pull-right" style="margin-top:-3px;">Full leaderboard</a>
                </h3>
                <div class="row">
                    @php $medals = ['🥇', '🥈', '🥉']; $bgs = ['#fef9c3', '#e5e7eb', '#fed7aa']; $fgs = ['#78350f','#1f2937','#7c2d12']; @endphp
                    @forelse($leaderboard_top3 as $i => $r)
                        <div class="col-md-4">
                            <div style="background:{{ $bgs[$i] }}; border-radius:10px; padding:14px 16px; display:flex; align-items:center; gap:12px;">
                                <div style="font-size:36px;">{{ $medals[$i] }}</div>
                                <div style="flex:1; min-width:0;">
                                    <div style="font-weight:700; color:{{ $fgs[$i] }}; font-size:15px;">{{ $r->employee }}</div>
                                    <div style="font-size:22px; font-weight:800; color:{{ $fgs[$i] }};">
                                        @if(!is_null($r->revenue_per_hour))
                                            ${{ number_format($r->revenue_per_hour, 0) }}<span style="font-size:14px; font-weight:700; opacity:.8;"> / hr</span>
                                        @else
                                            ${{ number_format($r->revenue, 0) }}
                                        @endif
                                    </div>
                                    <div class="niv-muted" style="font-size:11px;">
                                        ${{ number_format($r->revenue, 0) }} total
                                        @if($r->hours_worked > 0) · {{ number_format($r->hours_worked, 1) }}h @endif
                                        · {{ number_format($r->items_rung) }} items
                                    </div>
                                </div>
                            </div>
                        </div>
                    @empty
                        <div class="col-md-12"><div class="niv-muted">No sales yet this week — be the first on the board.</div></div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>

    {{-- Personal "today" stats + rewards accounts created today --}}
    <div class="row">
        <div class="col-md-3">
            <div class="niv-card" style="background:linear-gradient(135deg,#eef2ff,#e0e7ff);">
                <h3 style="color:#3730a3;"><i class="fa fa-tag"></i> You — Items Priced Today</h3>
                <div style="font-size:36px; font-weight:800; color:#3730a3; line-height:1;">{{ number_format($my_priced_today) }}</div>
                <div class="niv-muted" style="margin-top:4px;">Products you created today</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="niv-card" style="background:linear-gradient(135deg,#ecfdf5,#d1fae5);">
                <h3 style="color:#065f46;"><i class="fa fa-cash-register"></i> You — Rung Up Today</h3>
                <div style="font-size:36px; font-weight:800; color:#065f46; line-height:1;">{{ number_format($my_pos_items_today) }}</div>
                <div class="niv-muted" style="margin-top:4px;">{{ $my_pos_tx_today }} transaction{{ $my_pos_tx_today == 1 ? '' : 's' }}, {{ $my_pos_items_today }} line items</div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="niv-card">
                <h3><i class="fa fa-id-card"></i> Rewards Accounts Created Today <span class="niv-sub">{{ $rewards_today_total }} today — by employee</span></h3>
                <table>
                    <tbody>
                    @forelse($rewards_today as $r)
                        <tr>
                            <td>{{ trim($r->employee) ?: '(unknown)' }}</td>
                            <td class="text-right niv-money">{{ (int) $r->cnt }}</td>
                        </tr>
                    @empty
                        <tr><td class="niv-muted">No new rewards accounts created yet today.</td></tr>
                    @endforelse
                    </tbody>
                </table>
                <div class="niv-muted" style="margin-top:6px; font-size:11px;">Note: attribution is by the employee who created the account; the system doesn't currently record which store it was created at (would need a small schema change).</div>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-md-6">
            <div class="niv-card">
                <h3><i class="fa fa-star"></i> Top Selling Categories — by store <span class="niv-sub">last 30 days, by revenue</span></h3>
                @forelse($top_categories_by_location as $loc => $cats)
                    <div style="margin-bottom:12px;">
                        <strong>{{ $loc }}</strong>
                        <table>
                            <tbody>
                            @foreach($cats as $c)
                                <tr>
                                    <td>{{ $c->category }}</td>
                                    <td class="text-right niv-muted">{{ number_format($c->qty, 0) }} sold</td>
                                    <td class="text-right niv-money">${{ number_format($c->revenue, 0) }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                @empty
                    <div class="niv-muted">No sales yet in the last 30 days.</div>
                @endforelse
            </div>
        </div>

        <div class="col-md-6">
            <div class="niv-card">
                <h3><i class="fa fa-compact-disc"></i> What's Selling — by format <span class="niv-sub">last 30 days (LP / CD / Cassette / DVD / Magazine / …)</span></h3>
                <table>
                    <thead>
                        <tr style="color:#7b8796; text-transform:uppercase; font-size:11px; letter-spacing:.5px;">
                            <th>Format</th>
                            <th class="text-right">Units sold</th>
                            <th class="text-right">Revenue</th>
                        </tr>
                    </thead>
                    <tbody>
                    @forelse($top_formats as $f)
                        @php
                            $cls = strtolower(preg_replace('/[^a-z0-9]/i','-', $f->format));
                        @endphp
                        <tr>
                            <td><span class="niv-chip niv-chip-{{ $cls }}">{{ $f->format }}</span></td>
                            <td class="text-right">{{ number_format($f->qty, 0) }}</td>
                            <td class="text-right niv-money">${{ number_format($f->revenue, 0) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="niv-muted">No format-tagged sales yet. Once products have a format set, this populates.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-md-6">
            <div class="niv-card">
                <h3><i class="fa fa-boxes"></i> Collections Bought <span class="niv-sub">what we bought — last 30 days</span></h3>
                <table>
                    <thead>
                        <tr style="color:#7b8796; text-transform:uppercase; font-size:11px; letter-spacing:.5px;">
                            <th>Date</th>
                            <th>Seller</th>
                            <th>Store</th>
                            <th>Employee</th>
                            <th class="text-right">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                    @forelse($recent_purchases as $p)
                        <tr>
                            <td>{{ \Carbon\Carbon::parse($p->transaction_date)->format('M j') }}</td>
                            <td>{{ $p->supplier }}</td>
                            <td>{{ $p->location_name }}</td>
                            <td class="niv-muted">{{ trim($p->employee) ?: '—' }}</td>
                            <td class="text-right niv-money">${{ number_format($p->final_total, 0) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="niv-muted">No purchases yet in the last 30 days.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="col-md-6">
            <div class="niv-card">
                <h3><i class="fa fa-gem"></i> Most Expensive Items Sold <span class="niv-sub">last 7 days, top 10 by unit price</span></h3>
                <table>
                    <thead>
                        <tr style="color:#7b8796; text-transform:uppercase; font-size:11px; letter-spacing:.5px;">
                            <th>Item</th>
                            <th>Format</th>
                            <th>Store</th>
                            <th class="text-right">Unit price</th>
                        </tr>
                    </thead>
                    <tbody>
                    @forelse($top_expensive_items as $t)
                        <tr>
                            <td>
                                <strong>{{ $t->artist ? $t->artist . ' — ' : '' }}{{ $t->name }}</strong>
                                <div class="niv-muted">{{ \Carbon\Carbon::parse($t->transaction_date)->format('M j, h:i A') }}</div>
                            </td>
                            <td>@if($t->format)<span class="niv-chip niv-chip-{{ strtolower(preg_replace('/[^a-z0-9]/i','-', $t->format)) }}">{{ $t->format }}</span>@endif</td>
                            <td>{{ $t->location_name }}</td>
                            <td class="text-right niv-money">${{ number_format($t->unit_price_inc_tax, 0) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="niv-muted">No sales in the last 7 days.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-md-12">
            <div class="niv-card">
                <h3><i class="fa fa-balance-scale"></i> Avg $ per Transaction — by Employee <span class="niv-sub">month-to-date, 3+ transactions only</span></h3>
                <table>
                    <thead>
                        <tr style="color:#7b8796; text-transform:uppercase; font-size:11px; letter-spacing:.5px;">
                            <th>Employee</th>
                            <th class="text-right"># transactions</th>
                            <th class="text-right">Total $</th>
                            <th class="text-right">Avg $ / tx</th>
                        </tr>
                    </thead>
                    <tbody>
                    @forelse($avg_per_employee as $a)
                        <tr>
                            <td><strong>{{ trim($a->employee) ?: '(unknown)' }}</strong></td>
                            <td class="text-right">{{ number_format($a->tx_count) }}</td>
                            <td class="text-right">${{ number_format($a->total, 0) }}</td>
                            <td class="text-right niv-money">${{ number_format($a->avg_tx, 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="niv-muted">No sales in this window yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-md-12">
            <div class="niv-card" style="border-color:#ef4444;">
                <h3 style="color:#991b1b;"><i class="fa fa-heart"></i> Active Customer Wants <span class="niv-sub">{{ $active_wants_count ?? 0 }} open — flag high priority</span>
                    <a href="{{ action('CustomerWantController@index') }}" class="btn btn-xs btn-default pull-right" style="margin-top:-3px;"><i class="fa fa-list"></i> See all</a>
                    <a href="{{ action('CustomerWantController@create') }}" class="btn btn-xs btn-primary pull-right" style="margin-top:-3px; margin-right:6px;"><i class="fa fa-plus"></i> Add want</a>
                </h3>
                <table>
                    <thead>
                        <tr style="color:#7b8796; text-transform:uppercase; font-size:11px; letter-spacing:.5px;">
                            <th>Priority</th>
                            <th>Artist</th>
                            <th>Title</th>
                            <th>Format</th>
                            <th>Customer</th>
                            <th>Phone</th>
                            <th>Store</th>
                        </tr>
                    </thead>
                    <tbody>
                    @forelse($active_wants as $w)
                        <tr @if($w->priority==='high') style="background:#fef2f2;" @endif>
                            <td>
                                @if($w->priority==='high')<span class="label label-danger">HIGH</span>
                                @elseif($w->priority==='low')<span class="label label-default">low</span>
                                @else<span class="label label-info">normal</span>@endif
                            </td>
                            <td>{{ $w->artist }}</td>
                            <td><strong>{{ $w->title }}</strong>@if($w->notes)<div class="niv-muted"><small>{{ $w->notes }}</small></div>@endif</td>
                            <td>{{ $w->format }}</td>
                            <td>{{ trim($w->customer) ?: '—' }}</td>
                            <td>{{ $w->phone }}</td>
                            <td>{{ $w->location_name }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="niv-muted">No active wants. When a customer asks you to call them when something comes in, add it here.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-md-12">
            <div class="niv-card">
                <h3><i class="fa fa-history"></i> Last 15 Items Sold <span class="niv-sub">live, across all stores</span></h3>
                <table>
                    <thead>
                        <tr style="color:#7b8796; text-transform:uppercase; font-size:11px; letter-spacing:.5px;">
                            <th>Time</th>
                            <th>Item</th>
                            <th>Format</th>
                            <th>Store</th>
                            <th>Cashier</th>
                            <th class="text-right">Qty</th>
                            <th class="text-right">Price</th>
                        </tr>
                    </thead>
                    <tbody>
                    @forelse($last_sold_items as $l)
                        <tr>
                            <td class="niv-muted">{{ \Carbon\Carbon::parse($l->transaction_date)->format('M j, h:i A') }}</td>
                            <td><strong>{{ $l->artist ? $l->artist . ' — ' : '' }}{{ $l->name }}</strong></td>
                            <td>@if($l->format)<span class="niv-chip niv-chip-{{ strtolower(preg_replace('/[^a-z0-9]/i','-', $l->format)) }}">{{ $l->format }}</span>@endif</td>
                            <td>{{ $l->location_name }}</td>
                            <td class="niv-muted">{{ trim($l->employee) ?: '—' }}</td>
                            <td class="text-right">{{ number_format($l->quantity, 0) }}</td>
                            <td class="text-right niv-money">${{ number_format($l->unit_price_inc_tax, 2) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="niv-muted">No sales yet.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</section>
@endif
<!-- Main content -->
<section class="content content-custom no-print">
    <br>
    @if(auth()->user()->can('dashboard.data'))
        @if($is_admin)
        	<div class="row">
                <div class="col-md-4 col-xs-12">
                    @if(count($all_locations) > 1)
                        {!! Form::select('dashboard_location', $all_locations, null, ['class' => 'form-control select2', 'placeholder' => __('lang_v1.select_location'), 'id' => 'dashboard_location']); !!}
                    @endif
                </div>
        		<div class="col-md-8 col-xs-12">
                    <div class="form-group pull-right d-flex justify-content-between">
                        <div class="input-group">
                            <button type="button" class="btn btn-primary" id="dashboard_date_filter">
                                <span>
                                    <i class="fa fa-calendar"></i> {{ __('messages.filter_by_date') }}
                                </span>
                                <i class="fa fa-caret-down"></i>
                            </button>
                        </div>
                        
                    </div>
                    <div class="input-group pull-center">
                        <a href="{{ route('products.create') }}" class="btn btn-success">
                            Add Product
                        </a>
                        <a href="{{ route('product.massCreate') }}" class="btn btn-success">
                            Bulk Add Product
                        </a>
                        <a href="{{ route('labels.show') }}" class="btn btn-success">
                            Print Labels
                        </a>
                    </div>
                </div>

        	</div>
    	   <br>
    	   <div class="row row-custom">
                <!-- /.col -->
                <div class="col-md-3 col-sm-6 col-xs-12 col-custom">
                   <div class="info-box info-box-new-style">
                        <span class="info-box-icon bg-aqua"><i class="ion ion-ios-cart-outline"></i></span>

                        <div class="info-box-content">
                          <span class="info-box-text">{{ __('home.total_sell') }}</span>
                          <span class="info-box-number total_sell"><i class="fas fa-sync fa-spin fa-fw margin-bottom"></i></span>
                        </div>
                        <!-- /.info-box-content -->
                   </div>
                  <!-- /.info-box -->
                </div>
                <div class="col-md-3 col-sm-6 col-xs-12 col-custom">
                    <div class="info-box info-box-new-style">
                       <span class="info-box-icon bg-green">
                            <i class="ion ion-ios-paper-outline"></i>
                            
                       </span>

                        <div class="info-box-content">
                          <span class="info-box-text">{{ __('lang_v1.net') }} @show_tooltip(__('lang_v1.net_home_tooltip'))</span>
                          <span class="info-box-number net"><i class="fas fa-sync fa-spin fa-fw margin-bottom"></i></span>
                        </div>
                        <!-- /.info-box-content -->
                    </div>
                  <!-- /.info-box -->
                </div>
                <div class="col-md-3 col-sm-6 col-xs-12 col-custom">
                    <div class="info-box info-box-new-style">
                       <span class="info-box-icon bg-yellow">
                            <i class="ion ion-ios-paper-outline"></i>
                            <i class="fa fa-exclamation"></i>
                       </span>

                        <div class="info-box-content">
                          <span class="info-box-text">{{ __('home.invoice_due') }}</span>
                          <span class="info-box-number invoice_due"><i class="fas fa-sync fa-spin fa-fw margin-bottom"></i></span>
                        </div>
                        <!-- /.info-box-content -->
                    </div>
                  <!-- /.info-box -->
                </div>

                <div class="col-md-3 col-sm-6 col-xs-12 col-custom">
                    <div class="info-box info-box-new-style">
                       <span class="info-box-icon bg-red text-white">
                            <i class="fas fa-exchange-alt"></i>
                       </span>

                        <div class="info-box-content">
                          <span class="info-box-text">{{ __('lang_v1.total_sell_return') }}</span>
                          <span class="info-box-number total_sell_return"><i class="fas fa-sync fa-spin fa-fw margin-bottom"></i></span>
                        </div>
                        <!-- /.info-box-content -->
                    </div>
                  <!-- /.info-box -->
                </div>
    	    <!-- /.col -->
            </div>
          	<div class="row row-custom">
                <div class="col-md-3 col-sm-6 col-xs-12 col-custom">
                   <div class="info-box info-box-new-style">
                        <span class="info-box-icon bg-aqua"><i class="ion ion-cash"></i></span>

                        <div class="info-box-content">
                          <span class="info-box-text">{{ __('home.total_purchase') }}</span>
                          <span class="info-box-number total_purchase"><i class="fas fa-sync fa-spin fa-fw margin-bottom"></i></span>
                        </div>
                        <!-- /.info-box-content -->
                   </div>
                   <!-- /.info-box -->
                </div>
                <!-- /.col -->

                <div class="col-md-3 col-sm-6 col-xs-12 col-custom">
                   <div class="info-box info-box-new-style">
                        <span class="info-box-icon bg-yellow">
                            <i class="fa fa-dollar"></i>
                            <i class="fa fa-exclamation"></i>
                        </span>

                        <div class="info-box-content">
                          <span class="info-box-text">{{ __('home.purchase_due') }}</span>
                          <span class="info-box-number purchase_due"><i class="fas fa-sync fa-spin fa-fw margin-bottom"></i></span>
                        </div>
                        <!-- /.info-box-content -->
                   </div>
                  <!-- /.info-box -->
                </div>
                <!-- /.col -->
                <div class="col-md-3 col-sm-6 col-xs-12 col-custom">
                    <div class="info-box info-box-new-style">
                       <span class="info-box-icon bg-red text-white">
                            <i class="fas fa-undo-alt"></i>
                       </span>

                        <div class="info-box-content">
                          <span class="info-box-text">{{ __('lang_v1.total_purchase_return') }}</span>
                          <span class="info-box-number total_purchase_return"><i class="fas fa-sync fa-spin fa-fw margin-bottom"></i></span>
                        </div>
                        <!-- /.info-box-content -->
                    </div>
                  <!-- /.info-box -->
                </div>

                <!-- expense -->
                <div class="col-md-3 col-sm-6 col-xs-12 col-custom">
                    <div class="info-box info-box-new-style">
                        <span class="info-box-icon bg-red">
                          <i class="fas fa-minus-circle"></i>
                        </span>

                        <div class="info-box-content">
                          <span class="info-box-text">
                            {{ __('lang_v1.expense') }}
                          </span>
                          <span class="info-box-number total_expense"><i class="fas fa-sync fa-spin fa-fw margin-bottom"></i></span>
                        </div>
                        <!-- /.info-box-content -->
                    </div>
                  <!-- /.info-box -->
                </div>
            </div>
            @if(!empty($widgets['after_sale_purchase_totals']))
                @foreach($widgets['after_sale_purchase_totals'] as $widget)
                    {!! $widget !!}
                @endforeach
            @endif
        @endif 
        <!-- end is_admin check -->
         @if(auth()->user()->can('sell.view') || auth()->user()->can('direct_sell.view'))
            @if(!empty($all_locations))
              	<!-- sales chart start -->
              	<div class="row">
              		<div class="col-sm-12">
                        @component('components.widget', ['class' => 'box-primary', 'title' => __('home.sells_last_30_days')])
                          {!! $sells_chart_1->container() !!}
                        @endcomponent
              		</div>
              	</div>
            @endif
            @if(!empty($widgets['after_sales_last_30_days']))
                @foreach($widgets['after_sales_last_30_days'] as $widget)
                    {!! $widget !!}
                @endforeach
            @endif
        @endif
      	<!-- sales chart end -->
        @if(!empty($widgets['after_sales_current_fy']))
            @foreach($widgets['after_sales_current_fy'] as $widget)
                {!! $widget !!}
            @endforeach
        @endif
        @can('stock_report.view')
            <div class="row">
                <div class="@if((session('business.enable_product_expiry') != 1) && auth()->user()->can('stock_report.view')) col-sm-12 @else col-sm-6 @endif">
                    @component('components.widget', ['class' => 'box-warning'])
                      @slot('icon')
                        <i class="fa fa-exclamation-triangle text-yellow" aria-hidden="true"></i>
                      @endslot
                      @slot('title')
                        {{ __('home.product_stock_alert') }} @show_tooltip(__('tooltip.product_stock_alert'))
                      @endslot
                      <div class="row">
                            @if(count($all_locations) > 1)
                                <div class="col-md-6 col-sm-6 col-md-offset-6 mb-10">
                                    {!! Form::select('stock_alert_location', $all_locations, null, ['class' => 'form-control select2', 'placeholder' => __('lang_v1.select_location'), 'id' => 'stock_alert_location']); !!}
                                </div>
                            @endif
                            <div class="col-md-12">
                                <table class="table table-bordered table-striped" id="stock_alert_table" style="width: 100%;">
                                    <thead>
                                      <tr>
                                        <th>@lang( 'sale.product' )</th>
                                        <th>@lang( 'business.location' )</th>
                                        <th>@lang( 'report.current_stock' )</th>
                                      </tr>
                                    </thead>
                                </table>
                            </div>
                      </div>
                    @endcomponent
                </div>
                @if(session('business.enable_product_expiry') == 1)
                    <div class="col-sm-6">
                        @component('components.widget', ['class' => 'box-warning'])
                          @slot('icon')
                            <i class="fa fa-exclamation-triangle text-yellow" aria-hidden="true"></i>
                          @endslot
                          @slot('title')
                            {{ __('home.stock_expiry_alert') }} @show_tooltip( __('tooltip.stock_expiry_alert', [ 'days' =>session('business.stock_expiry_alert_days', 30) ]) )
                          @endslot
                          <input type="hidden" id="stock_expiry_alert_days" value="{{ \Carbon::now()->addDays(session('business.stock_expiry_alert_days', 30))->format('Y-m-d') }}">
                          <table class="table table-bordered table-striped" id="stock_expiry_alert_table">
                            <thead>
                              <tr>
                                  <th>@lang('business.product')</th>
                                  <th>@lang('business.location')</th>
                                  <th>@lang('report.stock_left')</th>
                                  <th>@lang('product.expires_in')</th>
                              </tr>
                            </thead>
                          </table>
                        @endcomponent
                    </div>
                @endif
      	    </div>
        @endcan
        @if(!empty($common_settings['enable_purchase_order']) && (auth()->user()->can('purchase_order.view_all') || auth()->user()->can('purchase_order.view_own')) )
            <div class="row" @if(!auth()->user()->can('dashboard.data'))style="margin-top: 190px !important;"@endif>
                <div class="col-sm-12">
                    @component('components.widget', ['class' => 'box-warning'])
                      @slot('icon')
                          <i class="fas fa-list-alt text-yellow fa-lg" aria-hidden="true"></i>
                      @endslot
                      @slot('title')
                          @lang('lang_v1.purchase_order')
                      @endslot
                        <div class="row">
                        @if(count($all_locations) > 1)
                            <div class="col-md-4 col-sm-6 col-md-offset-8 mb-10">
                                {!! Form::select('po_location', $all_locations, null, ['class' => 'form-control select2', 'placeholder' => __('lang_v1.select_location'), 'id' => 'po_location']); !!}
                            </div>
                        @endif
                            <div class="col-md-12">
                                <div class="table-responsive">
                                    <table class="table table-bordered table-striped ajax_view" id="purchase_order_table" style="width: 100%;">
                                      <thead>
                                          <tr>
                                              <th>@lang('messages.action')</th>
                                              <th>@lang('messages.date')</th>
                                              <th>@lang('purchase.ref_no')</th>
                                              <th>@lang('purchase.location')</th>
                                              <th>@lang('purchase.supplier')</th>
                                              <th>@lang('sale.status')</th>
                                              <th>@lang('lang_v1.quantity_remaining')</th>
                                              <th>@lang('lang_v1.added_by')</th>
                                          </tr>
                                      </thead>
                                    </table>
                                </div>
                            </div>
                        </div>
                    @endcomponent
                </div>
            </div>
        @endif


        @if(auth()->user()->can('account.access') && config('constants.show_payments_recovered_today') == true)
            @component('components.widget', ['class' => 'box-warning'])
              @slot('icon')
                  <i class="fas fa-money-bill-alt text-yellow fa-lg" aria-hidden="true"></i>
              @endslot
              @slot('title')
                  @lang('lang_v1.payment_recovered_today')
              @endslot
                <div class="table-responsive">
                    <table class="table table-bordered table-striped" id="cash_flow_table">
                        <thead>
                            <tr>
                                <th>@lang( 'messages.date' )</th>
                                <th>@lang( 'account.account' )</th>
                                <th>@lang( 'lang_v1.description' )</th>
                                <th>@lang( 'lang_v1.payment_method' )</th>
                                <th>@lang( 'lang_v1.payment_details' )</th>
                                <th>@lang('account.credit')</th>
                                <th>@lang( 'lang_v1.account_balance' ) @show_tooltip(__('lang_v1.account_balance_tooltip'))</th>
                                <th>@lang( 'lang_v1.total_balance' ) @show_tooltip(__('lang_v1.total_balance_tooltip'))</th>
                            </tr>
                        </thead>
                        <tfoot>
                            <tr class="bg-gray font-17 footer-total text-center">
                                <td colspan="5"><strong>@lang('sale.total'):</strong></td>
                                <td class="footer_total_credit"></td>
                                <td colspan="2"></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endcomponent
        @endif

        @if(!empty($widgets['after_dashboard_reports']))
          @foreach($widgets['after_dashboard_reports'] as $widget)
            {!! $widget !!}
          @endforeach
        @endif

    @endif
   <!-- can('dashboard.data') end -->
</section>
<!-- /.content -->
<div class="modal fade payment_modal" tabindex="-1" role="dialog" 
    aria-labelledby="gridSystemModalLabel">
</div>
<div class="modal fade edit_pso_status_modal" tabindex="-1" role="dialog"></div>
<div class="modal fade edit_payment_modal" tabindex="-1" role="dialog" 
    aria-labelledby="gridSystemModalLabel">
</div>
@if(isset($fsg_rows))
{{-- Fastest selling genres drill-down (items sold / in stock for one row). --}}
<div class="modal fade" id="fsg-detail-modal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                <h4 class="modal-title"></h4>
            </div>
            <div class="modal-body"></div>
        </div>
    </div>
</div>
@endif
@stop
@section('javascript')
    <script src="{{ asset('js/home.js?v=' . $asset_v) }}"></script>
    <script src="{{ asset('js/payment.js?v=' . $asset_v) }}"></script>
    @includeIf('sales_order.common_js')
    @includeIf('purchase_order.common_js')
    @if(!empty($all_locations))
        {!! $sells_chart_1->script() !!}
    @endif
    <script type="text/javascript">
        $(document).ready( function(){
        @if(auth()->user()->can('account.access') && config('constants.show_payments_recovered_today') == true)

            // Cash Flow Table
            cash_flow_table = $('#cash_flow_table').DataTable({
                processing: true,
                serverSide: true,
                "ajax": {
                        "url": "{{action("AccountController@cashFlow")}}",
                        "data": function ( d ) {
                            d.type = 'credit';
                            d.only_payment_recovered = true;
                        }
                    },
                "ordering": false,
                "searching": false,
                columns: [
                    {data: 'operation_date', name: 'operation_date'},
                    {data: 'account_name', name: 'account_name'},
                    {data: 'sub_type', name: 'sub_type'},
                    {data: 'method', name: 'TP.method'},
                    {data: 'payment_details', name: 'payment_details', searchable: false},
                    {data: 'credit', name: 'amount'},
                    {data: 'balance', name: 'balance'},
                    {data: 'total_balance', name: 'total_balance'},
                ],
                "fnDrawCallback": function (oSettings) {
                    __currency_convert_recursively($('#cash_flow_table'));
                },
                "footerCallback": function ( row, data, start, end, display ) {
                    var footer_total_credit = 0;

                    for (var r in data){
                        footer_total_credit += $(data[r].credit).data('orig-value') ? parseFloat($(data[r].credit).data('orig-value')) : 0;
                    }
                    $('.footer_total_credit').html(__currency_trans_from_en(footer_total_credit));
                }
            });
        @endif

        @if(!empty($common_settings['enable_purchase_order']))
          //Purchase table
          purchase_order_table = $('#purchase_order_table').DataTable({
              processing: true,
              serverSide: true,
              aaSorting: [[1, 'desc']],
              scrollY: "75vh",
              scrollX:        true,
              scrollCollapse: true,
              ajax: {
                  url: '{{action("PurchaseOrderController@index")}}',
                  data: function(d) {
                      d.from_dashboard = true;

                        if ($('#po_location').length > 0) {
                            d.location_id = $('#po_location').val();
                        }
                  },
              },
              columns: [
                  { data: 'action', name: 'action', orderable: false, searchable: false },
                  { data: 'transaction_date', name: 'transaction_date' },
                  { data: 'ref_no', name: 'ref_no' },
                  { data: 'location_name', name: 'BS.name' },
                  { data: 'name', name: 'contacts.name' },
                  { data: 'status', name: 'transactions.status' },
                  { data: 'po_qty_remaining', name: 'po_qty_remaining', "searchable": false},
                  { data: 'added_by', name: 'u.first_name' }
              ]
            })

            $('#po_location').change( function(){
                purchase_order_table.ajax.reload();
            });
        @endif

        // Whats-hot-right-now: store tabs + dim pills. This lives in the
        // javascript block rather than inline in the body because jQuery
        // loads at the bottom of the layout; an inline $(...) up in the
        // content block throws ReferenceError. IMPORTANT: never put Blade
        // at-directives (yield / section / include) inside JS comments here
        // — Blade parses them even inside comments and that detonates the
        // whole script block so it leaks to the page as plain text.
        var $tsModule = $('.ts-module');
        if ($tsModule.length) {
            var tsCurrentStore = $tsModule.find('.ts-tab.active').data('store');
            var tsCurrentDim   = $tsModule.find('.ts-pill.active').data('dim');
            var tsCurrentRange = $tsModule.find('.ts-range-select').val();
            var tsFetching = {};

            // Only the default range has every [store x dim] combo
            // pre-rendered (see index()). Switching to another range shows
            // a cached block if we've already fetched this exact combo, or
            // pulls it via AJAX and appends a new .ts-body for next time.
            function tsShowBody() {
                $tsModule.find('.ts-body').hide();
                var $target = $tsModule.find('.ts-body[data-store="' + tsCurrentStore + '"][data-dim="' + tsCurrentDim + '"][data-range="' + tsCurrentRange + '"]');
                if ($target.length) {
                    $target.show();
                    return true;
                }
                return false;
            }
            function tsRefresh() {
                $tsModule.find('[data-ts-range-label]').text('Last ' + $tsModule.find('.ts-range-select option:selected').text());
                if (tsShowBody()) return;

                var key = tsCurrentStore + '|' + tsCurrentDim + '|' + tsCurrentRange;
                if (tsFetching[key]) return;
                tsFetching[key] = true;

                var $placeholder = $('<div class="ts-body loading"></div>')
                    .attr('data-store', tsCurrentStore)
                    .attr('data-dim', tsCurrentDim)
                    .attr('data-range', tsCurrentRange)
                    .html('<div class="ts-sub-num" style="padding:16px; text-align:center;">Loading…</div>');
                $tsModule.find('.ts-body').last().after($placeholder);

                $.get('{{ url("/home/top-sellers-range") }}', { store: tsCurrentStore, dim: tsCurrentDim, range: tsCurrentRange })
                    .done(function (resp) {
                        $placeholder.removeClass('loading').html(resp.html);
                    })
                    .fail(function () {
                        $placeholder.removeClass('loading').html('<div class="ts-sub-num" style="padding:16px; text-align:center;">Couldn\'t load this range — try again.</div>');
                    })
                    .always(function () {
                        delete tsFetching[key];
                    });
            }
            $tsModule.on('click', '.ts-tab', function () {
                tsCurrentStore = $(this).data('store');
                $tsModule.find('.ts-tab').removeClass('active');
                $(this).addClass('active');
                tsRefresh();
            });
            $tsModule.on('click', '.ts-pill', function () {
                tsCurrentDim = $(this).data('dim');
                $tsModule.find('.ts-pill').removeClass('active');
                $(this).addClass('active');
                tsRefresh();
            });
            $tsModule.on('change', '.ts-range-select', function () {
                tsCurrentRange = $(this).val();
                tsRefresh();
            });
        }

        // Fastest selling genres: store tabs + category select + range
        // select (presets or custom dates). Only the default view is
        // server-rendered; every change fetches that one combo from
        // /home/fastest-selling-genres and caches it client-side.
        var $fsgModule = $('.fsg-module');
        if ($fsgModule.length) {
            var $fsgBody = $fsgModule.find('.fsg-body');
            var $fsgRange = $fsgModule.find('.fsg-range-select');
            var $fsgCustom = $fsgModule.find('.fsg-custom');
            var fsgState = {
                scope: $fsgModule.find('.fsg-tab.active').data('scope'),
                range: $fsgRange.val(),
                category_id: ''
            };
            var fsgCache = {};
            var fsgReq = 0;
            fsgCache[$.param(fsgState)] = $fsgBody.html();

            function fsgFmtDate(ymd) {
                var p = ymd.split('-');
                return new Date(+p[0], +p[1] - 1, +p[2]).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
            }
            function fsgRefresh() {
                var params = $.extend({}, fsgState);
                var label;
                if (params.range === 'custom') {
                    params.start = $fsgModule.find('.fsg-start').val();
                    params.end = $fsgModule.find('.fsg-end').val();
                    if (!params.start || !params.end) return;
                    if (params.start > params.end) {
                        $fsgBody.html('<div class="fsg-empty">Start date is after end date.</div>');
                        return;
                    }
                    label = fsgFmtDate(params.start) + ' – ' + fsgFmtDate(params.end);
                } else {
                    label = 'Last ' + $fsgRange.find('option:selected').text();
                }
                $fsgModule.find('[data-fsg-range-label]').text(label);

                var key = $.param(params);
                if (fsgCache[key] !== undefined) {
                    $fsgBody.removeClass('loading').html(fsgCache[key]);
                    fsgSortRows();
                    return;
                }
                var reqId = ++fsgReq;
                $fsgBody.addClass('loading');
                $.get('{{ url("/home/fastest-selling-genres") }}', params)
                    .done(function (resp) {
                        fsgCache[key] = resp.html;
                        if (reqId === fsgReq) { $fsgBody.html(resp.html); fsgSortRows(); }
                    })
                    .fail(function () {
                        if (reqId === fsgReq) $fsgBody.html('<div class="fsg-empty">Couldn\'t load this view — try again.</div>');
                    })
                    .always(function () {
                        if (reqId === fsgReq) $fsgBody.removeClass('loading');
                    });
            }
            $fsgModule.on('click', '.fsg-tab', function () {
                fsgState.scope = $(this).data('scope');
                $fsgModule.find('.fsg-tab').removeClass('active');
                $(this).addClass('active');
                fsgRefresh();
            });
            $fsgModule.on('change', '.fsg-category-select', function () {
                fsgState.category_id = $(this).val();
                fsgRefresh();
            });
            $fsgRange.on('change', function () {
                fsgState.range = $(this).val();
                $fsgCustom.toggle(fsgState.range === 'custom');
                if (fsgState.range === 'custom' && !$fsgModule.find('.fsg-start').val()) {
                    $fsgModule.find('.fsg-start').focus();
                    return;
                }
                fsgRefresh();
            });
            $fsgModule.on('change', '.fsg-start, .fsg-end', fsgRefresh);

            // Drill-down: click a row → what sold (days to sell each);
            // click its in-stock number → what's on hand now.
            var $fsgModal = $('#fsg-detail-modal');
            function fsgOpenItems(type, $row) {
                // attr, not data(): data() would turn a genre like "007" into 7.
                var genre = $row.attr('data-genre') || '';
                var category = $row.attr('data-category') || '';
                var params = $.extend({}, fsgState, { type: type, genre: genre, category: category });
                if (params.range === 'custom') {
                    params.start = $fsgModule.find('.fsg-start').val();
                    params.end = $fsgModule.find('.fsg-end').val();
                }
                var where = $fsgModule.find('.fsg-tab.active').text();
                var title = genre + (category ? ' · ' + category : '') + ' — ' +
                    (type === 'sold' ? 'sold · ' + $fsgModule.find('[data-fsg-range-label]').text() : 'in stock now') +
                    ' (' + where + ')';
                $fsgModal.find('.modal-title').text(title);
                $fsgModal.find('.modal-body').html('<div class="fsg-empty">Loading…</div>');
                $fsgModal.modal('show');
                $.get('{{ url("/home/fastest-selling-genres/items") }}', params)
                    .done(function (resp) { $fsgModal.find('.modal-body').html(resp.html); fsgItemsSort = null; })
                    .fail(function () { $fsgModal.find('.modal-body').html('<div class="fsg-empty">Couldn\'t load items — try again.</div>'); });
            }
            $fsgModule.on('click', '.fsg-stock-link', function (e) {
                e.stopPropagation();
                fsgOpenItems('stock', $(this).closest('.fsg-row'));
            });
            $fsgModule.on('click', '.fsg-clickable', function () {
                fsgOpenItems('sold', $(this));
            });
            // Sorting. Main list: click Genre / Days / Profit per $1 / In
            // stock; the choice sticks across store/range/category changes.
            // Empty values (no cost → no profit/day) always sort last.
            var fsgSort = null; // { key, dir }
            var fsgSortDefaultDir = { genre: 'asc', days: 'asc', price: 'desc', ppd: 'desc', stock: 'desc', turn: 'desc' };
            function fsgCompare(a, b, dir) {
                var aEmpty = a === '' || a === null || (typeof a === 'number' && isNaN(a));
                var bEmpty = b === '' || b === null || (typeof b === 'number' && isNaN(b));
                if (aEmpty || bEmpty) return aEmpty === bEmpty ? 0 : (aEmpty ? 1 : -1);
                var c = (typeof a === 'number' && typeof b === 'number') ? a - b : String(a).localeCompare(String(b));
                return dir === 'asc' ? c : -c;
            }
            function fsgSortRows() {
                if (!fsgSort) return;
                var $rows = $fsgBody.find('.fsg-row.fsg-clickable');
                var key = fsgSort.key, dir = fsgSort.dir;
                var sorted = $rows.get().sort(function (x, y) {
                    var a = x.getAttribute('data-' + key), b = y.getAttribute('data-' + key);
                    if (key === 'genre') {
                        a = (a + ' ' + (x.getAttribute('data-category') || '')).toLowerCase();
                        b = (b + ' ' + (y.getAttribute('data-category') || '')).toLowerCase();
                    } else {
                        a = a === '' ? '' : parseFloat(a);
                        b = b === '' ? '' : parseFloat(b);
                    }
                    return fsgCompare(a, b, dir);
                });
                $fsgBody.append(sorted);
                $(sorted).each(function (i) { $(this).find('.fsg-rank').text(i + 1); });
                $fsgBody.find('.fsg-head .fsg-sort').removeClass('asc desc')
                    .filter('[data-sort="' + key + '"]').addClass(dir);
            }
            $fsgModule.on('click', '.fsg-head .fsg-sort', function () {
                var key = $(this).data('sort');
                fsgSort = {
                    key: key,
                    dir: fsgSort && fsgSort.key === key ? (fsgSort.dir === 'asc' ? 'desc' : 'asc') : fsgSortDefaultDir[key]
                };
                fsgSortRows();
            });

            // Popup table: click any header. Numbers ($, ¢, commas stripped)
            // sort numerically, dates by their data-sort ISO value, text A–Z.
            var fsgItemsSort = null;
            $fsgModal.on('click', '.fsg-items-table th.fsg-sort', function () {
                var $th = $(this), idx = $th.index();
                var dir = fsgItemsSort && fsgItemsSort.idx === idx ? (fsgItemsSort.dir === 'asc' ? 'desc' : 'asc')
                    : ($th.css('text-align') === 'right' ? 'desc' : 'asc');
                fsgItemsSort = { idx: idx, dir: dir };
                var $tbody = $th.closest('table').find('tbody');
                var cellVal = function (tr) {
                    var td = tr.children[idx];
                    var v = td.hasAttribute('data-sort') ? td.getAttribute('data-sort') : $.trim($(td).text());
                    if (v === '—') return '';
                    var n = v.replace(/[$¢,]/g, '');
                    return n !== '' && !isNaN(n) ? parseFloat(n) : v.toLowerCase();
                };
                var sorted = $tbody.children('tr').get().sort(function (x, y) {
                    return fsgCompare(cellVal(x), cellVal(y), dir);
                });
                $tbody.append(sorted);
                $th.siblings().removeClass('asc desc');
                $th.removeClass('asc desc').addClass(dir);
            });

            $fsgModal.on('input', '.fsg-items-filter', function () {
                var q = $(this).val().toLowerCase();
                $fsgModal.find('.fsg-items-table tbody tr').each(function () {
                    $(this).toggle($(this).text().toLowerCase().indexOf(q) !== -1);
                });
            });
        }

        // All-Stores MTD/YTD scope toggle. Swap the visible .sales-scope-body
        // inside each card and update the header sublabel.
        var $scopeToggle = $('#sales-scope-toggle');
        if ($scopeToggle.length) {
            function salesScopeApply(scope) {
                $('.sales-scope-body').removeClass('active');
                $('.sales-scope-body[data-scope="' + scope + '"]').addClass('active');
                var label = $scopeToggle.find('.sales-scope-btn[data-scope="' + scope + '"]').text();
                $('[data-scope-sub]').text(label.toLowerCase());
            }
            salesScopeApply($scopeToggle.find('.sales-scope-btn.active').data('scope'));
            $scopeToggle.on('click', '.sales-scope-btn', function () {
                $scopeToggle.find('.sales-scope-btn').removeClass('active');
                $(this).addClass('active');
                salesScopeApply($(this).data('scope'));
            });
        }

    });
    </script>
@endsection

