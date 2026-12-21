@extends('layouts.app')
@section('title',  __('cash_register.open_cash_register'))

@section('content')
@php
    // Sarah 2026-05-11: prefill from the duty-picker session so cashiers
    // who already counted the drawer + picked a store there don't have to
    // do it again here. Falls back to old behavior if the session keys are
    // missing (e.g. arriving via a deep link that skipped the duty picker).
    // Only carry the duty-picker count over if it was just entered - a count
    // from earlier in the day (Manolo 9/26: 2:44pm count reused for a 7:33pm
    // open) must not be locked in.
    $countFresh = false;
    try {
        $countAt = session('pos_duty_opening_cash_at');
        $countFresh = $countAt && \Carbon\Carbon::parse($countAt)->gt(\Carbon\Carbon::now()->subMinutes(30));
    } catch (\Throwable $e) {
        $countFresh = false;
    }
    $prefillAmount = null;
    if ($countFresh && in_array(session('pos_duty'), ['cashier', 'manager'], true) && session('pos_duty_opening_cash') !== null) {
        $prefillAmount = number_format((float) session('pos_duty_opening_cash'), 2, '.', '');
    }
    // Sarah 2026-07-10: this page now counts the drawer by bill denomination
    // (same 100/50/20/10/5/1 grid as the POS duty picker) instead of a single
    // total, so cashiers who open a register straight from the Cash Register
    // page — skipping the duty picker — still count by bill. If they DID come
    // through the picker, prefill each bill count from that session so they
    // don't recount. Keyed by face value; missing = empty (0) count.
    $prefillDenoms = [];
    if ($countFresh && in_array(session('pos_duty'), ['cashier', 'manager'], true) && is_array(session('pos_duty_opening_cash_denoms'))) {
        $prefillDenoms = session('pos_duty_opening_cash_denoms');
    }
    $prefillLoc = session('pos_duty_location_id');
    if ($prefillLoc !== null && $prefillLoc !== '' && !$business_locations->has((int) $prefillLoc)) {
        $prefillLoc = null;
    }
@endphp
<style type="text/css">
  /* Hero "Cash in hand" input — Sarah 2026-05-08: this is the primary
     action on the page; make it the visual anchor. Same input shape as
     the safe-drop box below but larger font, thicker border, accent
     stripe so the eye lands here first. */
  .ocr-hero-label {
    display: block;
    font-size: 13px; font-weight: 800;
    text-transform: uppercase; letter-spacing: .08em;
    color: #5A4410;
    margin-bottom: 8px;
  }
  .ocr-hero-wrap {
    display: flex; align-items: center; gap: 10px;
    background: #fff;
    border: 3px solid #E8CF68;
    border-radius: 14px;
    padding: 14px 20px;
    box-shadow: 0 0 0 4px rgba(232, 207, 104, .25),
                0 4px 12px rgba(0, 0, 0, .06);
    max-width: 520px;
  }
  .ocr-hero-currency {
    font-size: 32px; font-weight: 800; color: #5A4410; line-height: 1;
  }
  .ocr-hero-input {
    flex: 1;
    border: none; outline: none; background: transparent;
    font-family: inherit; font-size: 36px; font-weight: 800;
    color: #1F1B16; padding: 0; letter-spacing: -.02em;
    font-variant-numeric: tabular-nums;
    width: 100%;
  }
  .ocr-hero-input::placeholder { color: #c9b670; }
  .ocr-hero-help {
    margin-top: 8px; max-width: 520px;
    font-size: 12px; color: #8E8273;
  }

  /* Safe-drop input — sub-hero. Same shape as the hero but smaller and
     unaccented so the visual hierarchy reads "count first, drop second". */
  .ocr-drop-label {
    display: block;
    font-size: 12px; font-weight: 700;
    text-transform: uppercase; letter-spacing: .04em;
    color: #5A4410;
    margin-bottom: 6px;
  }
  .ocr-drop-label .ocr-drop-sub {
    font-weight: 500; text-transform: none; letter-spacing: 0;
    color: #8E8273;
  }
  .ocr-drop-wrap {
    display: inline-flex; align-items: center; gap: 8px;
    background: #fff;
    border: 1.5px solid #DFD2B3;
    border-radius: 10px;
    padding: 10px 16px;
  }
  .ocr-drop-currency {
    font-size: 22px; font-weight: 700; color: #5A4410; line-height: 1;
  }
  .ocr-drop-input {
    border: none; outline: none; background: transparent;
    font-family: inherit; font-size: 22px; font-weight: 700;
    color: #1F1B16; width: 140px; padding: 0;
    font-variant-numeric: tabular-nums;
  }
  .ocr-drop-hint {
    margin-left: 12px; font-size: 13px; color: #8E8273; font-weight: 600;
    vertical-align: middle;
  }

  /* Pill picker for Pico / Hollywood (Sarah 2026-05-07): replace the
     select2 dropdown so the cashier picks a location with one big tap. */
  .ocr-loc-pills {
    display: flex; gap: 14px; flex-wrap: wrap;
    margin-top: 6px;
  }
  .ocr-loc-pill {
    flex: 1 1 220px;
    min-height: 96px;
    padding: 18px 22px;
    border: 2px solid #DFD2B3;
    background: #fff;
    border-radius: 16px;
    font-family: inherit;
    font-size: 22px;
    font-weight: 800;
    color: #1F1B16;
    letter-spacing: -.01em;
    cursor: pointer;
    transition: transform .06s ease, border-color .12s ease,
                background .12s ease, box-shadow .12s ease;
    text-align: center;
    box-shadow: 0 1px 2px rgba(31,27,22,.06);
  }
  .ocr-loc-pill:hover {
    border-color: #1F1B16;
    transform: translateY(-1px);
    box-shadow: 0 4px 14px rgba(31,27,22,.10);
  }
  .ocr-loc-pill.is-selected {
    background: #1F1B16; color: #FAF6EE; border-color: #1F1B16;
    box-shadow: 0 4px 14px rgba(31,27,22,.20);
  }

  /* Denomination grid (Sarah 2026-07-10) — one row per bill:
     "$100 × [count] = $subtotal". Mirrors the POS duty-picker grid so the
     open-register flow counts by bill no matter which entry point the
     cashier used. Live-summed into the hidden #cash_in_hand_amount field. */
  .ocr-denoms {
    max-width: 520px;
    background: #fff;
    border: 3px solid #E8CF68;
    border-radius: 14px;
    padding: 14px 20px;
    box-shadow: 0 0 0 4px rgba(232, 207, 104, .25),
                0 4px 12px rgba(0, 0, 0, .06);
  }
  .ocr-denom-row {
    display: grid;
    grid-template-columns: 64px 16px 1fr 16px 120px;
    align-items: center;
    gap: 10px;
    padding: 6px 0;
  }
  .ocr-denom-row + .ocr-denom-row { border-top: 1px solid #F2E9CE; }
  .ocr-denom-face {
    font-size: 24px; font-weight: 800; color: #5A4410;
    font-variant-numeric: tabular-nums;
  }
  .ocr-denom-op { font-size: 20px; font-weight: 700; color: #C9B670; text-align: center; }
  .ocr-denom-count {
    width: 100%;
    border: 1.5px solid #DFD2B3; outline: none; background: #FFFDF6;
    border-radius: 10px; padding: 10px 12px;
    font-family: inherit; font-size: 24px; font-weight: 800;
    color: #1F1B16; text-align: center;
    font-variant-numeric: tabular-nums;
  }
  .ocr-denom-count::placeholder { color: #c9b670; }
  .ocr-denom-count:focus { box-shadow: 0 0 0 3px rgba(232,207,104,.35); border-color: #E8CF68; }
  .ocr-denom-sub {
    font-size: 20px; font-weight: 700; color: #1F1B16; text-align: right;
    font-variant-numeric: tabular-nums;
  }
  .ocr-denom-total-row {
    display: flex; align-items: baseline; justify-content: space-between;
    margin-top: 12px; padding-top: 12px; border-top: 2px solid #E8CF68;
  }
  .ocr-denom-total-label {
    font-size: 13px; font-weight: 800; text-transform: uppercase;
    letter-spacing: .08em; color: #5A4410;
  }
  .ocr-denom-total {
    font-size: 32px; font-weight: 800; color: #1F1B16;
    letter-spacing: -.02em; font-variant-numeric: tabular-nums;
  }
</style>
<!-- Content Header (Page header) -->
<section class="content-header">
    <h1>@lang('cash_register.open_cash_register')</h1>
</section>

<!-- Main content -->
<section class="content">
{{-- Sarah 2026-05-13: another cashier already has a register open at
     this store. Block the new open until that shift is closed so the
     prior cashier's closing count + safe drop get recorded.
     (Same-cashier double-open is handled in the controller — they're
     just redirected back to POS rather than shown this banner, since
     one-register-per-shift policy means "keep using the one you have".) --}}
@if(session('error'))
    <div style="background:#FDECCB; border:2px solid #E0A93A; border-radius:12px; padding:18px 22px; margin:18px auto; max-width:780px; color:#3A2E0F;">
        <div style="font-size:12px; font-weight:800; letter-spacing:.14em; text-transform:uppercase; color:#7A4E0A; margin-bottom:8px;">
            ⚠ Can't open yet
        </div>
        <div style="font-size:15px; line-height:1.55; font-weight:600;">
            {{ session('error') }}
        </div>
    </div>
@endif

{{-- Sarah 2026-05-13: FYI heads-up — another cashier still has an open
     register somewhere. Purely informational; both registers will stay
     open if you proceed. Useful when you're the cashier taking over so
     you know to ask the prior cashier to close their own shift. --}}
@if(!empty($other_open_cashiers))
    <div style="background:#E8F0FE; border:2px solid #6A8FD1; border-radius:12px; padding:18px 22px; margin:18px auto; max-width:780px; color:#1F2C4D;">
        <div style="font-size:12px; font-weight:800; letter-spacing:.14em; text-transform:uppercase; color:#3A52A0; margin-bottom:8px;">
            ℹ FYI — other cashier(s) currently open
        </div>
        <div style="font-size:15px; line-height:1.55;">
            @foreach($other_open_cashiers as $c)
                <div style="margin-bottom:6px;">
                    <strong>{{ $c['name'] }}</strong> has an open register at
                    <strong>{{ $c['location'] }}</strong> since {{ $c['opened'] }}.
                </div>
            @endforeach
            <div style="margin-top:10px; font-weight:600;">
                If you're the cashier taking over, please ask them to close their register before you start.
            </div>
        </div>
    </div>
@endif
{!! Form::open(['url' => action('CashRegisterController@store'), 'method' => 'post',
'id' => 'add_cash_register_form' ]) !!}
{{-- Sarah 2026-05-14: if this cashier has a recent register that
     was auto-closed (they forgot to close it manually), block them
     from opening a new shift until they type why. Reason is stamped
     to the prior register's closing_note. --}}
@if(!empty($prior_unclosed))
    <div style="background:#F1F4FA; border:2px solid #8FA4C7; border-radius:12px; padding:18px 22px; margin:18px auto; max-width:780px; color:#1F2C4D;">
        <div style="font-size:12px; font-weight:800; letter-spacing:.14em; text-transform:uppercase; color:#3A52A0; margin-bottom:8px;">
            Quick note before you open
        </div>
        <div style="font-size:15px; line-height:1.55; margin-bottom:10px;">
            Your last register at <strong>{{ $prior_unclosed['location'] }}</strong>
            (opened {{ $prior_unclosed['opened_at'] }}) was auto-closed
            {{ $prior_unclosed['closed_at'] }} because it stayed open past
            12 hours. Please make sure to close your register and count
            the cash daily. Anything we should know about how your shift
            ended?
        </div>
        <textarea name="prev_close_reason" rows="2" required
            placeholder="e.g. forgot to close, had to leave early"
            style="width:100%; font-size:15px; padding:10px 12px; border:1.5px solid #8FA4C7; border-radius:8px; background:#FFFFFF; color:#1F1B16; resize:vertical;"></textarea>
        <div style="font-size:11px; color:#5A6987; margin-top:6px;">
            One sentence is fine — so we can match up the drawer count.
        </div>
    </div>
@endif
  <div class="box box-solid">
    <div class="box-body">
    <br><br><br>
    <input type="hidden" name="sub_type" value="{{$sub_type}}">
      <div class="row">
        @if($business_locations->count() > 0)
        <div class="col-sm-8 col-sm-offset-2">
          <div class="form-group">
            <label class="ocr-hero-label">
              Count the drawer — how many of each bill? <span style="color:#b91c1c;">*</span>
            </label>
            {{-- Zak 9/28: $100 under the tray was left out of the count. --}}
            <div style="font-size:13px;font-weight:700;color:#5A4410;margin-bottom:6px;">Include the cash under the tray too.</div>
            {{-- Bill-count grid (Sarah 2026-07-10). The cashier enters the
                 number of each bill; JS sums it live into the hidden
                 #cash_in_hand_amount below, which the backend and the
                 over-$500 safe-drop alert both read. Prefilled from the duty
                 picker's counts when the cashier came through there. --}}
            <div class="ocr-denoms" id="ocr-denoms">
              @foreach([100, 50, 20, 10, 5, 1] as $face)
                <div class="ocr-denom-row">
                  <span class="ocr-denom-face">${{ $face }}</span>
                  <span class="ocr-denom-op">&times;</span>
                  <input type="number" class="ocr-denom-count"
                         data-face="{{ $face }}"
                         value="{{ !empty($prefillDenoms[$face]) ? (int) $prefillDenoms[$face] : '' }}"
                         min="0" step="1" inputmode="numeric"
                         placeholder="0" autocomplete="off"
                         {{ !empty($prefillDenoms) ? 'readonly' : '' }}
                         @if($face === 100 && empty($prefillDenoms)) autofocus @endif>
                  <span class="ocr-denom-op">=</span>
                  <span class="ocr-denom-sub" data-sub="{{ $face }}">$0.00</span>
                </div>
              @endforeach
              {{-- Sarah 2026-09-26: cashiers already counted on the duty
                   picker; recounting here produced a different number (Andy
                   9/25: $505 counted, $655 saved). Lock to that count; the
                   Edit button unlocks for a genuine recount. --}}
              @if(!empty($prefillDenoms))
                <div id="ocr-locked-note" style="font-size:13px;color:#5A4410;padding:8px 0;">
                  This is the count you entered on the last screen.
                  <button type="button" id="ocr-edit-count" style="margin-left:6px;padding:4px 10px;border:1px solid #DFD2B3;border-radius:8px;background:#fff;font-weight:700;cursor:pointer;">Edit count</button>
                </div>
              @endif
              <div class="ocr-denom-total-row">
                <span class="ocr-denom-total-label">Cash in hand</span>
                <span class="ocr-denom-total" id="ocr-denom-total">$0.00</span>
              </div>
            </div>
            {{-- Hidden total the backend reads. Kept id/name so store() and
                 the safe-drop alert JS need no changes — the grid just feeds
                 this value and dispatches an input event. --}}
            <input type="hidden" name="amount" id="cash_in_hand_amount"
                   value="{{ $prefillAmount ?? '' }}">
            <p class="ocr-hero-help">
              Count the drawer right now, bill by bill. After your safe drop below, the rest is your opening balance for the shift.
            </p>

            {{-- Over-$500 safe alert (Sarah 2026-05-07): if the cashier
                 reports more than $500 in the drawer at open, ask them
                 to move the excess (rounded down to the nearest $100)
                 into the safe and recount what's left. Soft warning,
                 doesn't block the open-register submit. --}}
            <div id="cr-safe-alert" style="display:none; margin-top:14px;
                background:#FFE5DA; border:2px solid #E8A07A; border-radius:12px;
                padding:18px 20px; color:#6B2A14;">
              <div style="font-size:11px; font-weight:800; letter-spacing:.14em;
                  text-transform:uppercase; color:#6B2A14; margin-bottom:6px;">
                ⚠ Heads up — safe drop
              </div>
              <div style="font-size:28px; font-weight:800; line-height:1.15; color:#6B2A14;
                  letter-spacing:-.01em;">
                Put <span id="cr-safe-amount" style="font-variant-numeric:tabular-nums;">$0</span>
                in the safe.
              </div>
              <div style="font-size:15px; font-weight:700; margin-top:10px; color:#6B2A14;">
                Count what you're putting in the safe <u>very</u> carefully.
              </div>
              <div style="font-size:14px; font-weight:600; margin-top:8px; color:#6B2A14;">
                Put the cash in one of the <strong>small brown envelopes</strong>
                next to the cash box, then write this on the envelope:
              </div>
              <div style="margin-top:10px; background:#FFF7E8; border:1.5px dashed #E8A07A;
                  border-radius:10px; padding:12px 14px;">
                <div style="font-size:11px; font-weight:800; letter-spacing:.12em;
                    text-transform:uppercase; color:#8A3A2E; margin-bottom:8px;">Deposit slip</div>
                <div style="display:flex; justify-content:space-between; align-items:baseline;
                    gap:12px; padding:4px 0; border-bottom:1px dotted #E8C9B3;">
                  <span style="font-size:12px; font-weight:700; text-transform:uppercase; letter-spacing:.04em; color:#8A3A2E;">Deposit #</span>
                  <span id="cr-deposit-seq" style="font-size:17px; font-weight:800; color:#6B2A14; font-variant-numeric:tabular-nums;">—</span>
                </div>
                <div style="display:flex; justify-content:space-between; align-items:baseline;
                    gap:12px; padding:4px 0; border-bottom:1px dotted #E8C9B3;">
                  <span style="font-size:12px; font-weight:700; text-transform:uppercase; letter-spacing:.04em; color:#8A3A2E;">Name</span>
                  <span style="font-size:17px; font-weight:800; color:#6B2A14;">{{ $cashier_name ?: 'your name' }}</span>
                </div>
                <div style="display:flex; justify-content:space-between; align-items:baseline;
                    gap:12px; padding:4px 0; border-bottom:1px dotted #E8C9B3;">
                  <span style="font-size:12px; font-weight:700; text-transform:uppercase; letter-spacing:.04em; color:#8A3A2E;">Time</span>
                  <span style="font-size:17px; font-weight:800; color:#6B2A14;">{{ \Carbon::now()->setTimezone('America/Los_Angeles')->format('g:i A') }}</span>
                </div>
                <div style="display:flex; justify-content:space-between; align-items:baseline;
                    gap:12px; padding:4px 0;">
                  <span style="font-size:12px; font-weight:700; text-transform:uppercase; letter-spacing:.04em; color:#8A3A2E;">Amount</span>
                  <span style="font-size:17px; font-weight:800; color:#6B2A14; font-variant-numeric:tabular-nums;">$<span id="cr-slip-amount">0</span></span>
                </div>
              </div>
            </div>

            {{-- Per-store next deposit numbers, keyed by location id. JS
                 swaps the "Deposit #" shown on the slip to match the
                 location the cashier picks below. --}}
            <script>
              window.crDepositSeqs = {!! json_encode($next_deposit_seqs ?? []) !!};
              {{-- Cash the drawer keeps before a safe drop, per location:
                   $300 at Pico (covers ~90% of cash buy days), $500 elsewhere. --}}
              window.crSafeKeep = {!! json_encode(collect($business_locations ?? [])->map(function ($n) { return stripos((string) $n, 'pico') !== false ? 300 : 500; })) !!};
            </script>

            {{-- Capture the actual amount the cashier moved at open. Left
                 BLANK by design (Sarah 2026-05-08) so cashiers must
                 deliberately type what they dropped — pre-filling risks
                 recording a phantom drop when nothing was moved. The
                 suggestion is shown next to the input as a hint. Opening
                 balance = (cash counted - safe drop). --}}
            <div style="margin-top:14px;">
              <label for="cash_in_hand_safe_drop" class="ocr-drop-label">
                Amount you put in the safe
                <span class="ocr-drop-sub">— leave blank if nothing</span>
              </label>
              <div class="ocr-drop-wrap">
                <span class="ocr-drop-currency">$</span>
                <input type="text" name="safe_drop_amount" id="cash_in_hand_safe_drop"
                       class="ocr-drop-input input_number" placeholder="0" data-decimal="1">
              </div>
              <span id="cr-safe-drop-hint" class="ocr-drop-hint"></span>
            </div>
            {{-- Shown only when the count is $20+ below what the last shift
                 left (Sarah 11/12). Display only, never blocks opening. --}}
            <div id="cr-last-left" style="display:none; margin-top:12px; padding:10px 12px; border:1px solid #E7C9A9; background:#FFF6EC; border-radius:8px; font-size:14px; font-weight:600; color:#8A3A2E;"></div>
            <script>
              (function () {
                var left = {!! json_encode($last_left ?? []) !!};
                function money(n) { return '$' + Math.round(n).toLocaleString('en-US'); }
                function check() {
                  try {
                    var box = document.getElementById('cr-last-left');
                    var amt = document.getElementById('cash_in_hand_amount');
                    var loc = document.querySelector('[name="location_id"]');
                    if (!box || !amt || !loc) return;
                    var info = left[loc.value];
                    var val = parseFloat((amt.value || '').toString().replace(/,/g, ''));
                    if (!info || !isFinite(val) || val <= 0 || info.amount - val < 20) { box.style.display = 'none'; return; }
                    box.textContent = info.who + ' left ' + money(info.amount) + ' in the drawer. Your count is '
                      + money(info.amount - val) + ' less. Please recount, and check under the tray. '
                      + 'If you put cash in the safe, add it to your count and type it in the safe box above.';
                    box.style.display = 'block';
                  } catch (e) {}
                }
                setInterval(check, 700);
              })();
            </script>
          </div>
        </div>
        @if(count($business_locations) > 1)
        <div class="clearfix"></div>
        <div class="col-sm-8 col-sm-offset-2">
          <div class="form-group">
            {!! Form::label('location_id', __('business.business_location') . ':') !!}
            {{-- Pill-button location picker. Renders one big tap-target per
                 location (typically Pico + Hollywood). Selecting a pill
                 writes the id into the hidden #location_id input that the
                 form posts. --}}
            <input type="hidden" name="location_id" id="location_id" value="{{ $prefillLoc ?? '' }}">
            <div class="ocr-loc-pills" id="ocr-loc-pills">
              @foreach($business_locations as $loc_id => $loc_name)
                <button type="button"
                        class="ocr-loc-pill {{ $prefillLoc !== null && (int) $prefillLoc === (int) $loc_id ? 'is-selected' : '' }}"
                        data-loc-id="{{ $loc_id }}">
                  {{-- Title-case the label so DB values stored as "pico"
                       render as "Pico" without forcing Sarah to fix the
                       location name in settings. --}}
                  {{ ucwords(strtolower(trim($loc_name))) }}
                </button>
              @endforeach
            </div>
          </div>
        </div>
        @else
          {!! Form::hidden('location_id', array_key_first($business_locations->toArray()) ); !!}
        @endif
        <div class="col-sm-8 col-sm-offset-2">
          <button type="submit" class="btn btn-primary pull-right">@lang('cash_register.open_register')</button>
        </div>
        @else
        <div class="col-sm-8 col-sm-offset-2 text-center">
          <h3>@lang('lang_v1.no_location_access_found')</h3>
        </div>
      @endif
      </div>
      <br><br><br>
    </div>
  </div>
  {!! Form::close() !!}
</section>
<!-- /.content -->

<script>
  /* Bill-count grid → hidden total (Sarah 2026-07-10). Sums the per-bill
     counts into #cash_in_hand_amount and dispatches an 'input' event so the
     safe-drop alert below (which watches that field) recomputes. The hidden
     field is the single source of truth the form posts. */
  (function () {
    var grid = document.getElementById('ocr-denoms');
    var amount = document.getElementById('cash_in_hand_amount');
    if (!grid || !amount) return;
    var counts = Array.prototype.slice.call(grid.querySelectorAll('.ocr-denom-count'));
    var totalEl = document.getElementById('ocr-denom-total');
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
        var subEl = grid.querySelector('.ocr-denom-sub[data-sub="' + face + '"]');
        if (subEl) subEl.textContent = fmt(sub);
      });
      if (totalEl) totalEl.textContent = fmt(total);
      amount.value = total.toFixed(2);
      // Let the safe-drop alert (and its polling fallback) see the new total.
      amount.dispatchEvent(new Event('input', { bubbles: true }));
    }
    counts.forEach(function (c) {
      c.addEventListener('input', recompute);
      c.addEventListener('change', recompute);
    });
    var editBtn = document.getElementById('ocr-edit-count');
    if (editBtn) {
      editBtn.addEventListener('click', function () {
        counts.forEach(function (c) { c.removeAttribute('readonly'); });
        var note = document.getElementById('ocr-locked-note');
        if (note) note.textContent = 'Recount the drawer and enter each bill again.';
        if (counts[0]) counts[0].focus();
      });
    }
    recompute();
  })();

  /* Safe-drop alert + location pill picker — vanilla JS so we don't depend
     on jQuery ready timing or the input_number plugin's event handling
     (the previous jQuery `$('...').on('input', ...)` version didn't fire
     on this page). Polling watch is a safety net for any plugin that
     mutates the input value without dispatching events. */
  (function () {
    function go() {
      var input = document.getElementById('cash_in_hand_amount');
      var alertEl = document.getElementById('cr-safe-alert');
      var amountEl = document.getElementById('cr-safe-amount');
      if (!input || !alertEl || !amountEl) {
        // DOM not ready yet — try again on the next tick.
        return setTimeout(go, 50);
      }

      var hintEl = document.getElementById('cr-safe-drop-hint');
      var slipEl = document.getElementById('cr-slip-amount');
      var lastSeen = null;
      function recheck() {
        var raw = (input.value || '').toString().replace(/,/g, '').trim();
        if (raw === lastSeen) return;
        lastSeen = raw;
        var val = parseFloat(raw);
        if (!isFinite(val)) {
          alertEl.style.display = 'none';
          if (hintEl) hintEl.textContent = '';
          if (slipEl) slipEl.textContent = '0';
          return;
        }
        // Excess above the store's drawer keep ($500 Hollywood, $300
        // Pico), rounded down to the nearest $100.
        // $1250 at Hollywood → $700 (leaves $550 in the drawer).
        var locEl = document.querySelector('[name="location_id"]');
        var keepMap = window.crSafeKeep || {};
        var keep = locEl && keepMap[locEl.value] != null ? keepMap[locEl.value] : 500;
        var toSafe = Math.floor((val - keep) / 100) * 100;
        if (toSafe >= 100) {
          var label = '$' + toSafe.toLocaleString('en-US');
          amountEl.textContent = label;
          if (slipEl) slipEl.textContent = toSafe.toLocaleString('en-US');
          alertEl.style.display = 'block';
          if (hintEl) hintEl.textContent = 'Suggested: ' + label;
        } else {
          alertEl.style.display = 'none';
          if (hintEl) hintEl.textContent = '';
          if (slipEl) slipEl.textContent = '0';
        }
      }

      // Show the next deposit number for whichever store is selected.
      var seqEl  = document.getElementById('cr-deposit-seq');
      var seqMap = window.crDepositSeqs || {};
      function updateDepositSeq(locId) {
        if (!seqEl) return;
        var n = locId != null && seqMap[locId] != null ? seqMap[locId] : null;
        seqEl.textContent = n != null ? n : '—';
      }

      ['input', 'change', 'keyup', 'blur', 'paste'].forEach(function (ev) {
        input.addEventListener(ev, recheck);
      });
      // Polling fallback in case the input_number plugin sets values
      // programmatically without dispatching events.
      setInterval(recheck, 250);
      recheck();

      // Location pills: clicking a pill marks it selected and copies the
      // id into the hidden #location_id input the form posts. Clicking
      // again on the same pill keeps it selected (no toggle-off — the
      // form requires a location to submit).
      var pillsHost = document.getElementById('ocr-loc-pills');
      var locInput  = document.getElementById('location_id');
      if (pillsHost && locInput) {
        pillsHost.addEventListener('click', function (e) {
          var btn = e.target.closest('.ocr-loc-pill');
          if (!btn) return;
          var pills = pillsHost.querySelectorAll('.ocr-loc-pill');
          for (var i = 0; i < pills.length; i++) {
            pills[i].classList.remove('is-selected');
          }
          btn.classList.add('is-selected');
          locInput.value = btn.getAttribute('data-loc-id') || '';
          updateDepositSeq(locInput.value);
          lastSeen = null;
          recheck();
        });
      }

      // Initial deposit number: from the prefilled/hidden location (single
      // store, or a remembered duty location). Falls back to "—" until the
      // cashier picks a store.
      // Single-store cashiers (e.g. Pico) get a Form::hidden with no id, so
      // read it by name — getElementById missed it and left "—" (12/21).
      var initLoc = locInput || document.querySelector('[name="location_id"]');
      updateDepositSeq(initLoc ? initLoc.value : null);
    }

    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', go);
    } else {
      go();
    }
  })();
</script>
@endsection