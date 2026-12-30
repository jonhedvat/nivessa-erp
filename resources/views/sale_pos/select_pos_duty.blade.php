@extends('layouts.app')
@section('title', 'What are you doing today?')

@section('content')
{{-- Sarah 2026-05-11: reskin to match /pos/create design language
     (cream surface, pastel yellow accent, Inter Tight, rounded tiles).
     Scoped under .pos-duty-shell so it doesn't bleed into the rest of
     the app. Functionality and form fields unchanged. --}}
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter+Tight:wght@400;500;600;700;800&display=swap" media="print" onload="this.media='all'">
<noscript>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter+Tight:wght@400;500;600;700;800&display=swap">
</noscript>

<style>
.pos-duty-shell {
    --d-bg: #FAF6EE;
    --d-surface: #FFFFFF;
    --d-surface-2: #F7F1E3;
    --d-ink: #1F1B16;
    --d-ink-2: #5A5045;
    --d-ink-3: #8E8273;
    --d-line: #ECE3CF;
    --d-line-2: #DFD2B3;
    --d-accent: #FFF2B3;
    --d-accent-deep: #E8CF68;
    --d-accent-soft: #FFF9DB;
    --d-accent-text: #5A4410;
    --d-radius: 12px;
    --d-radius-sm: 10px;

    font-family: "Inter Tight", system-ui, sans-serif;
    color: var(--d-ink);
    -webkit-font-smoothing: antialiased;
    background: var(--d-bg);
    max-width: 760px;
    margin: 12px auto 40px;
    padding: 0 16px;
}
.pos-duty-shell *,
.pos-duty-shell *::before,
.pos-duty-shell *::after { box-sizing: border-box; }

.pos-duty-shell .duty-header {
    margin: 12px 4px 18px;
}
.pos-duty-shell .duty-header h1 {
    font-size: 26px;
    font-weight: 800;
    letter-spacing: -.01em;
    color: var(--d-ink);
    margin: 0;
    line-height: 1.2;
}
.pos-duty-shell .duty-header .pick-one {
    font-size: 16px;
    font-weight: 500;
    color: var(--d-ink-3);
    margin-left: 4px;
}

.pos-duty-shell .duty-card {
    background: var(--d-surface);
    border: 1px solid var(--d-line);
    border-radius: var(--d-radius);
    box-shadow: 0 1px 2px rgba(31,27,22,.06);
    padding: 22px 24px;
}

.pos-duty-shell .duty-blurb {
    font-size: 13.5px;
    line-height: 1.5;
    color: var(--d-ink-2);
    margin: 0 0 18px;
}
.pos-duty-shell .duty-blurb strong { color: var(--d-ink); }

.pos-duty-shell .alert-danger {
    border: 1px solid #E0B4A7;
    background: #FBEDE8;
    color: #7A2F22;
    border-radius: var(--d-radius-sm);
    padding: 10px 14px;
    margin-bottom: 14px;
    font-size: 13.5px;
}

.pos-duty-shell .field {
    display: block;
    margin-bottom: 18px;
}
.pos-duty-shell .field-prompt {
    font-size: 15px;
    font-weight: 700;
    color: var(--d-ink);
    display: block;
    margin: 0 0 10px;
    letter-spacing: -.005em;
}

/* Store pills — horizontal flex-wrap, smaller than duty pills since
   labels are short ("Pico", "HW", etc.). Same checked accent treatment. */
.pos-duty-shell .store-pills {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
.pos-duty-shell .store-pill {
    position: relative;
    display: inline-flex;
    align-items: center;
    padding: 10px 18px;
    min-height: 44px;
    background: var(--d-surface);
    border: 2px solid var(--d-line);
    border-radius: 999px;
    cursor: pointer;
    user-select: none;
    -webkit-tap-highlight-color: transparent;
    font-size: 14px;
    font-weight: 600;
    color: var(--d-ink);
    line-height: 1;
    transition: border-color .12s ease, background .12s ease, box-shadow .12s ease, transform .08s ease;
    margin: 0;
}
.pos-duty-shell .store-pill:hover {
    border-color: var(--d-line-2);
    background: var(--d-surface-2);
}
.pos-duty-shell .store-pill:active { transform: scale(.98); }
.pos-duty-shell .store-pill input[type="radio"] {
    position: absolute;
    opacity: 0;
    pointer-events: none;
}
.pos-duty-shell .store-pill:has(input:checked) {
    border-color: var(--d-accent-deep);
    background: var(--d-accent-soft);
    color: var(--d-accent-text);
    box-shadow: 0 0 0 3px rgba(232,207,104,.3);
}
/* Per-store color hooks so it's obvious at a glance which store is picked.
   Pico → cool blue, Hollywood → warm sunset coral, Both → yellow accent. */
.pos-duty-shell .store-pill[data-store="pico"]:has(input:checked) {
    border-color: #5C8FBF;
    background: #DCE9F5;
    color: #1F3E63;
    box-shadow: 0 0 0 3px rgba(92,143,191,.3);
}
.pos-duty-shell .store-pill[data-store="hollywood"]:has(input:checked) {
    border-color: #D9785A;
    background: #FBE2D5;
    color: #6E2B12;
    box-shadow: 0 0 0 3px rgba(217,120,90,.3);
}
/* Disabled state — used on "Both" when Cashier duty is picked, since a
   register can only be at one store. */
.pos-duty-shell .store-pill.is-disabled {
    opacity: .45;
    cursor: not-allowed;
    background: var(--d-surface);
    border-color: var(--d-line);
    color: var(--d-ink-3);
    box-shadow: none;
}
.pos-duty-shell .store-pill.is-disabled:hover {
    background: var(--d-surface);
    border-color: var(--d-line);
}

/* Duty options — 4 pills in one horizontal row, equal width. */
.pos-duty-shell .duty-options {
    display: flex;
    flex-direction: row;
    gap: 10px;
}
.pos-duty-shell .duty-option {
    position: relative;
    flex: 1 1 0;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 0 14px;
    min-height: 56px;
    background: var(--d-surface);
    border: 2px solid var(--d-line);
    border-radius: 999px;
    cursor: pointer;
    user-select: none;
    -webkit-tap-highlight-color: transparent;
    transition: border-color .12s ease, background .12s ease, box-shadow .12s ease, transform .08s ease;
    margin: 0;
    text-align: center;
}
.pos-duty-shell .duty-option:hover {
    border-color: var(--d-line-2);
    background: var(--d-surface-2);
}
.pos-duty-shell .duty-option:active {
    transform: scale(.98);
}
.pos-duty-shell .duty-option input[type="radio"] {
    position: absolute;
    opacity: 0;
    pointer-events: none;
}
.pos-duty-shell .duty-option:has(input:checked) {
    border-color: var(--d-accent-deep);
    background: var(--d-accent-soft);
    box-shadow: 0 0 0 3px rgba(232,207,104,.3);
}
.pos-duty-shell .duty-option .opt-title {
    font-size: 15px;
    font-weight: 700;
    color: var(--d-ink);
    line-height: 1.2;
    letter-spacing: -.005em;
}
.pos-duty-shell .duty-option:has(input:checked) .opt-title { color: var(--d-accent-text); }

/* Opening cash callout — keep the existing "warning yellow" feel but
   re-skinned to match the accent tokens used everywhere else here. */
.pos-duty-shell .opening-cash {
    margin-top: 14px;
    padding: 16px 18px;
    background: var(--d-accent);
    border: 2px solid var(--d-accent-deep);
    border-radius: var(--d-radius-sm);
    box-shadow: 0 0 0 3px rgba(232,207,104,.25);
    position: relative;
}
.pos-duty-shell .opening-cash::before {
    content: "REQUIRED FOR CASHIER";
    position: absolute;
    top: -9px;
    left: 14px;
    background: var(--d-ink);
    color: var(--d-accent);
    font-size: 10px;
    font-weight: 700;
    letter-spacing: .14em;
    padding: 3px 10px;
    border-radius: 999px;
}
.pos-duty-shell .opening-cash label {
    display: block;
    font-weight: 700;
    color: var(--d-accent-text);
    font-size: 14px;
    margin: 4px 0 4px;
}
.pos-duty-shell .opening-cash .hint {
    font-size: 12.5px;
    color: var(--d-accent-text);
    opacity: .8;
    margin: 0 0 10px;
}
/* Denomination grid — one row per bill: "$100 × [count] = $subtotal". */
.pos-duty-shell .opening-cash .denoms {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-bottom: 12px;
}
.pos-duty-shell .denom-row {
    display: grid;
    grid-template-columns: 54px 14px 1fr 14px 92px;
    align-items: center;
    gap: 8px;
}
.pos-duty-shell .denom-face {
    font-weight: 700;
    font-size: 15px;
    color: var(--d-accent-text);
    text-align: right;
}
.pos-duty-shell .denom-op {
    color: var(--d-accent-text);
    opacity: .6;
    font-size: 13px;
    text-align: center;
}
.pos-duty-shell .denom-count {
    height: 42px;
    width: 100%;
    min-width: 0;
    border: 1px solid var(--d-accent-deep);
    border-radius: var(--d-radius-sm);
    outline: none;
    padding: 0 12px;
    font-size: 16px;
    font-weight: 600;
    color: var(--d-ink);
    background: #fff;
    font-family: inherit;
    text-align: center;
}
.pos-duty-shell .denom-count:focus {
    box-shadow: 0 0 0 3px rgba(232,207,104,.35);
}
.pos-duty-shell .denom-sub {
    font-weight: 600;
    font-size: 14px;
    color: var(--d-accent-text);
    text-align: right;
    font-variant-numeric: tabular-nums;
}
.pos-duty-shell .denom-total-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 12px 2px 2px;
    margin-top: 4px;
    border-top: 2px dashed var(--d-accent-deep);
}
.pos-duty-shell .denom-total-label {
    font-weight: 700;
    font-size: 14px;
    color: var(--d-accent-text);
}
.pos-duty-shell .denom-total {
    font-weight: 800;
    font-size: 20px;
    color: var(--d-ink);
    font-variant-numeric: tabular-nums;
    letter-spacing: -.01em;
}
.pos-duty-shell .opening-cash .err {
    display: none;
    color: #7A2F22;
    font-size: 12.5px;
    font-weight: 600;
    margin-top: 8px;
}

.pos-duty-shell .duty-actions {
    margin-top: 20px;
    display: flex;
    align-items: center;
    gap: 10px;
}
.pos-duty-shell .duty-submit {
    background: var(--d-ink);
    color: #fff;
    border: none;
    border-radius: var(--d-radius-sm);
    height: 46px;
    padding: 0 22px;
    font-size: 14.5px;
    font-weight: 700;
    letter-spacing: .02em;
    cursor: pointer;
    font-family: inherit;
    transition: background .12s ease, transform .08s ease;
}
.pos-duty-shell .duty-submit:hover { background: #3a2e22; }
.pos-duty-shell .duty-submit:active { transform: translateY(1px); }
</style>

<section class="content" style="background:#FAF6EE;">
    <div class="pos-duty-shell">
        {{-- Time clock (Sarah 10/13): link only, no POS logic. --}}
        <a href="{{ url('/clock?mode=computer') }}" style="display:block;text-align:center;background:#FACC15;color:#111;font-size:22px;font-weight:800;padding:16px 18px;border-radius:14px;text-decoration:none;margin:0 0 18px;border:2px solid #E8B90F;">Clock in / out</a>
        <div class="duty-header">
            @php $me_name = trim((auth()->user()->first_name ?? '') . ' ' . (auth()->user()->last_name ?? '')); @endphp
            <div style="display:flex;align-items:center;gap:12px;font-size:18px;font-weight:700;margin-bottom:12px;">{!! \App\Services\StaffPhotos::face(auth()->id(), $me_name, 56) !!} {{ $me_name }}</div>
            <h1>What are you working on today? <span class="pick-one">(pick one)</span></h1>
        </div>

        <div class="duty-card">
            @if (session('status') && is_array(session('status')) && empty(session('status')['success']))
                <div class="alert-danger">{{ session('status')['msg'] ?? 'Something went wrong.' }}</div>
            @endif

            {!! Form::open(['url' => action('SellPosController@savePosDuty'), 'method' => 'post']) !!}
            {!! Form::hidden('intended', $intended) !!}

            @php
                $selectedLoc = (string) session('pos_duty_location_id');
                $storeKey = function ($name) {
                    $n = strtolower(trim((string) $name));
                    if (str_contains($n, 'pico')) return 'pico';
                    if (str_contains($n, 'holly') || str_contains($n, 'hw')) return 'hollywood';
                    return 'other';
                };
            @endphp
            <div class="field">
                <div class="field-prompt">Choose a store</div>
                <div class="store-pills">
                    @foreach($business_locations as $id => $name)
                        <label class="store-pill" data-store="{{ $storeKey($name) }}">
                            <input type="radio" name="location_id" value="{{ $id }}" required {{ $selectedLoc === (string)$id ? 'checked' : '' }}>
                            {{ $name }}
                        </label>
                    @endforeach
                    <label class="store-pill" data-store="both">
                        <input type="radio" name="location_id" value="" required {{ $selectedLoc === '' ? 'checked' : '' }}>
                        Both
                    </label>
                </div>
            </div>

            <div class="field">
                <div class="field-prompt">Choose your role</div>
                <div class="duty-options">
                    <label class="duty-option">
                        <input type="radio" name="duty" value="cashier" id="duty_cashier" required @if(request('duty') === 'cashier') checked @endif>
                        <span class="opt-title">Cashier</span>
                    </label>
                    @if(!empty($is_manager))
                    <label class="duty-option">
                        <input type="radio" name="duty" value="manager" id="duty_manager">
                        <span class="opt-title">Manager</span>
                    </label>
                    @endif
                    <label class="duty-option">
                        <input type="radio" name="duty" value="warehouse" id="duty_warehouse">
                        <span class="opt-title">Shipping</span>
                    </label>
                    <label class="duty-option">
                        <input type="radio" name="duty" value="discogs" id="duty_discogs">
                        <span class="opt-title">Discogs</span>
                    </label>
                    @if(!empty($is_admin))
                    <label class="duty-option">
                        <input type="radio" name="duty" value="admin" id="duty_admin">
                        <span class="opt-title">Admin</span>
                    </label>
                    @endif
                </div>
            </div>

            {{-- Opening cash count — only required when Cashier is picked.
                 Captured inline at duty selection so it can't be skipped on
                 the way to /pos/create. Sarah 2026-07-09: count by bill
                 denomination (100/50/20/10/5/1) instead of a single total —
                 we add it up live so the cashier just enters counts. The
                 computed total still feeds the existing `opening_cash` field
                 the backend reads, so nothing downstream changes. --}}
            <div class="opening-cash" id="opening_cash_group" style="display:none;">
                <label>
                    <i class="fa fa-cash-register"></i>
                    Count the drawer — how many of each bill?
                </label>
                <p class="hint">
                    Enter the number of each bill; we add it up for you. The closing count at end of shift gets checked against this. <strong>Include the cash under the tray too.</strong>
                </p>
                <div class="denoms">
                    @foreach([100, 50, 20, 10, 5, 1] as $face)
                        <div class="denom-row">
                            <span class="denom-face">${{ $face }}</span>
                            <span class="denom-op">&times;</span>
                            <input type="number" class="denom-count"
                                   name="denom[{{ $face }}]"
                                   data-face="{{ $face }}"
                                   min="0" step="1" inputmode="numeric"
                                   placeholder="0" autocomplete="off">
                            <span class="denom-op">=</span>
                            <span class="denom-sub" data-sub="{{ $face }}">$0.00</span>
                        </div>
                    @endforeach
                </div>
                <div class="denom-total-row">
                    <span class="denom-total-label">Total in drawer</span>
                    <span class="denom-total" id="denom_total">$0.00</span>
                </div>
                <input type="hidden" name="opening_cash" id="opening_cash" value="0">
                <div id="opening_cash_error" class="err">
                    Please count the drawer (an empty drawer is fine — just leave the counts blank).
                </div>
            </div>

            <div class="duty-actions">
                <button type="submit" class="duty-submit" id="duty_submit_btn">Continue</button>
            </div>
            {!! Form::close() !!}

            <script>
            (function () {
                var group = document.getElementById('opening_cash_group');
                var input = document.getElementById('opening_cash');
                var err = document.getElementById('opening_cash_error');
                if (!group || !input) return;

                // Live-sum the bill counts into the hidden opening_cash total.
                var counts = Array.prototype.slice.call(group.querySelectorAll('.denom-count'));
                var totalEl = document.getElementById('denom_total');
                function fmt(n) {
                    return '$' + n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                }
                function recompute() {
                    var total = 0;
                    counts.forEach(function (c) {
                        var face = parseInt(c.getAttribute('data-face'), 10) || 0;
                        var qty = parseInt(c.value, 10);
                        if (!isFinite(qty) || qty < 0) qty = 0;
                        var sub = face * qty;
                        total += sub;
                        var subEl = group.querySelector('.denom-sub[data-sub="' + face + '"]');
                        if (subEl) subEl.textContent = fmt(sub);
                    });
                    if (totalEl) totalEl.textContent = fmt(total);
                    input.value = total.toFixed(2);
                }
                counts.forEach(function (c) {
                    c.addEventListener('input', recompute);
                    c.addEventListener('change', recompute);
                });
                recompute();

                // Cashier locks out the "Both" store pill — a register sits
                // at exactly one store, so Both isn't valid here.
                var bothPill = document.querySelector('.store-pill[data-store="both"]');
                var bothInput = bothPill ? bothPill.querySelector('input[type="radio"]') : null;

                function refresh() {
                    var cashier = document.getElementById('duty_cashier');
                    var mgr = document.getElementById('duty_manager');
                    // Drawer count: Cashier only. Store required: Cashier and Manager.
                    var on = cashier && cashier.checked;
                    var needStore = on || (mgr && mgr.checked);
                    group.style.display = on ? 'block' : 'none';
                    if (!on) {
                        err.style.display = 'none';
                    }
                    if (bothPill && bothInput) {
                        if (needStore) {
                            // Deselect "Both" if it was checked; cashier needs
                            // to pick Pico or Hollywood specifically.
                            if (bothInput.checked) bothInput.checked = false;
                            bothInput.disabled = true;
                            bothPill.classList.add('is-disabled');
                        } else {
                            bothInput.disabled = false;
                            bothPill.classList.remove('is-disabled');
                        }
                    }
                }
                ['duty_cashier','duty_manager','duty_warehouse','duty_discogs','duty_admin'].forEach(function (id) {
                    var el = document.getElementById(id);
                    if (el) el.addEventListener('change', refresh);
                });
                refresh();

                var form = group.closest('form');
                if (form) {
                    form.addEventListener('submit', function (e) {
                        var cashier = document.getElementById('duty_cashier');
                        var mgr = document.getElementById('duty_manager');
                        if ((cashier && cashier.checked) || (mgr && mgr.checked)) {
                            // Total is derived from the bill counts, so it's
                            // always a valid number (an empty drawer = $0.00,
                            // which is allowed). Just make sure it's current.
                            if (cashier && cashier.checked) { recompute(); }
                            // Block Cashier + Both at the form level so the
                            // server doesn't have to bounce them back.
                            var locChecked = form.querySelector('input[name="location_id"]:checked');
                            if (!locChecked || locChecked.value === '') {
                                e.preventDefault();
                                alert('Pick a specific store (not "Both").');
                            }
                        }
                    });
                }
            })();
            </script>
        </div>
    </div>
</section>
@endsection
