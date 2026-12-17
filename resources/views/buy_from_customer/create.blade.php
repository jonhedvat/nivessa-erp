@extends('layouts.app')
@section('title', !empty($bfcBeta) ? 'Buy from Customer Form (Beta)' : 'Buy from Customer Form')

@php
    $is_embed = request()->get('embed') == '1';
    $idTypes = [
        '' => '—',
        'drivers_license' => "Driver's license",
        'passport' => 'Passport',
        'state_id' => 'State ID',
        'military_id' => 'Military ID',
        'other' => 'Other',
    ];
    $paymentMethods = [
        'cash_in_store' => 'Cash (in store)',
        'store_credit' => 'Store credit',
        'zelle_venmo' => 'Zelle / Venmo (Jon)',
    ];
@endphp

@section('css')
<style>
    .bfc-leave-items { background:#fffbea; border:1px solid #f0dc8c; border-radius:6px; padding:10px 12px; margin:6px 0 4px; }
    .bfc-leave-main { font-weight:600; font-size:15px; margin:0; cursor:pointer; }
    .bfc-leave-main input { margin-right:6px; }
    .bfc-leave-script { margin-top:8px; padding:8px 10px; background:#fff; border-left:4px solid #e0b100; border-radius:3px; font-size:14px; }
    .bfc-leave-result { margin-top:8px; font-weight:600; }
    .bfc-dropoff { display:flex; flex-wrap:wrap; align-items:center; gap:8px; margin-top:10px; }
    .bfc-dropoff #bfc_dropoff_count { width:100px; }
    .bfc-dropoff #bfc_dropoff_wait { width:auto; }
    .bfc-screen { border:2px solid #3c8dbc; background:#f0f7fc; border-radius:6px; padding:12px 14px; margin:14px 0; }
    .bfc-screen.bfc-screen-missing { border-color:#d9534f; background:#fdf3f3; }
    .bfc-screen-title { font-size:17px; font-weight:700; margin-bottom:8px; color:#111; }
    .bfc-screen-q { margin:8px 0; }
    .bfc-screen-q label { font-weight:400; margin:2px 14px 2px 0; display:inline-flex; align-items:center; gap:5px; }
    .bfc-screen-ask { font-weight:600; font-size:15px; margin-bottom:3px; }
    .bfc-screen-money { display:inline-flex; align-items:center; gap:3px; font-weight:600; }
    .bfc-screen-money input { width:110px; display:inline-block; }
    .bfc-screen-other { display:inline-flex; gap:6px; align-items:center; flex-wrap:wrap; }
    .bfc-screen-other input[name=screen_other_where] { width:170px; display:inline-block; }
    .bfc-screen-tip { margin-top:8px; padding:8px 10px; background:#fff8e1; border:1px solid #f0ad4e; border-radius:4px; font-size:14px; }
    .bfc-screen-compare { margin:8px 0; padding:8px 12px; border-radius:4px; font-size:15px; font-weight:600; }
    .bfc-screen-compare.is-ok { background:#dff0d8; border:1px solid #5cb85c; color:#2b542c; }
    .bfc-screen-compare.is-mid { background:#fcf8e3; border:1px solid #f0ad4e; color:#8a6d3b; }
    .bfc-screen-compare.is-bad { background:#f2dede; border:1px solid #d9534f; color:#a94442; }
    .bfc-leave-result.is-ok { color:#1f7a3a; }
    .bfc-leave-result.is-bad { color:#b03a2e; }
    .bfc-quote-check { background:#f7f9fc; border:1px solid #dde3ea; border-radius:6px; padding:10px 12px; margin:0 0 14px; }
    .bfc-quote-check label { font-weight:600; margin-bottom:6px; display:block; }
    .bfc-quote-row { display:flex; gap:8px; max-width:420px; }
    .bfc-quote-row .form-control { text-transform:uppercase; }
    .bfc-quote-card { margin-top:10px; background:#fff; border:1px solid #cfe3d3; border-left:4px solid #2e9e4f; border-radius:4px; padding:10px 12px; }
    .bfc-quote-card.is-expired { border-color:#f0c2c2; border-left-color:#c0392b; }
    .bfc-quote-card .bfc-q-head { font-size:15px; font-weight:700; }
    .bfc-quote-card .bfc-q-amt { font-size:20px; font-weight:700; margin:4px 0; }
    .bfc-quote-card .bfc-q-flag { display:inline-block; padding:1px 7px; border-radius:10px; font-size:12px; font-weight:700; margin-left:6px; }
    .bfc-quote-card .bfc-q-ok { background:#e3f4e8; color:#1e7a3c; }
    .bfc-quote-card .bfc-q-bad { background:#fbe3e3; color:#a12a1f; }
    .bfc-quote-card .bfc-q-info { background:#eef2f7; color:#44515f; }
    .bfc-quote-card table { width:100%; font-size:13px; margin:8px 0; }
    .bfc-quote-card td { padding:2px 6px 2px 0; border-top:1px solid #f0f0f0; }
    .bfc-quote-card .bfc-q-actions { display:flex; flex-wrap:wrap; gap:6px; margin-top:6px; }
    .bfc-quote-error { margin-top:8px; color:#a12a1f; font-weight:600; }
    /* Compact top (Jon 11/23). */
    .bfc-compact-header { padding-top: 8px !important; padding-bottom: 0 !important; }
    .content .bfc-top-box { border: 2px solid #c62828; background: #fff5f5; border-radius: 6px; padding: 7px 12px; margin-bottom: 8px; font-size: 14px; line-height: 1.45; color: #111; }
    .content .bfc-top-box .bfc-top-red { color: #c62828; font-weight: 700; }
    .bfc-create .bfc-beta-banner.bfc-beta-compact { display: block; padding: 5px 12px; margin-bottom: 8px; font-size: 13px; }
    .bfc-beta-compact summary { cursor: pointer; }
    .bfc-create .meta-row.bfc-meta-compact { padding: 5px 12px; margin-bottom: 6px; font-size: 13px; }
    .bfc-create .bfc-used-budget.bfc-budget-compact { padding: 5px 12px; margin-bottom: 8px; }
    .bfc-budget-compact > summary { cursor: pointer; font-size: 13px; list-style: none; }
    .bfc-budget-compact > summary::-webkit-details-marker { display: none; }
    .bfc-budget-compact[open] > summary { margin-bottom: 8px; }
    .bfc-budget-label { font-weight: 600; margin-right: 4px; }
    .bfc-budget-chip { display: inline-block; padding: 1px 8px; border-radius: 999px; background: #e8f5e9; color: #1b5e20; margin-right: 4px; font-weight: 600; }
    .bfc-budget-chip.warn { background: #fff8e1; color: #8a6d00; }
    .bfc-budget-chip.over { background: #ffebee; color: #c62828; }
    .bfc-budget-more { font-size: 12px; color: #3c8dbc; text-decoration: underline; }
    .bfc-budget-alerts:empty { display: none; }
    /* Scan mode (Jon 11/23). Off = the form looks exactly like before. */
    .bfc-scan-wrap, .bfc-scan-on-only { display: none; }
    body.bfc-scan-on .bfc-scan-wrap, body.bfc-scan-on .bfc-scan-on-only { display: block; }
    .bfc-scan-wrap { margin-bottom: 4px; }
    .bfc-scan-wrap .bfc-scan { border: 2px dashed #3c8dbc; background: #f5faff; }
    .bfc-sealed-toggle { font-weight: 400; font-size: 12px; margin: 2px 0 0; cursor: pointer; }
    .bfc-scan-info { font-size: 12px; line-height: 1.35; margin-top: 2px; }
    .bfc-scan-info .ok { color: #1b6e20; }
    .bfc-scan-info .warn { color: #8a6d00; }
    .bfc-scan-info .ours { color: #31708f; }
    .bfc-scan-banner { margin: 6px 0; font-size: 13px; }
    body.bfc-scan-on .bfc-scan-banner { background: #eef6fc; border: 1px solid #bcdff1; border-radius: 4px; padding: 6px 10px; }
    .bfc-scan-toggle { font-size: 12px; margin-left: 6px; }
</style>
    <style>
        /* Buy-from-customer create — Sarah 2026-04-28: tighter, easier to read.
           Scoped to .bfc-create so nothing else on the site is affected. */
        .bfc-create { max-width: 1200px; margin: 0 auto; }
        .bfc-create .box { border-radius: 8px; box-shadow: 0 1px 2px rgba(0,0,0,0.05); }
        .bfc-create .box-header { padding: 10px 14px; }
        .bfc-create .box-header .box-title { font-size: 14px; font-weight: 700; letter-spacing: 0.2px; }
        .bfc-create .box-body { padding: 14px; }
        .bfc-create .form-group { margin-bottom: 10px; }
        .bfc-create label { font-size: 12px; font-weight: 600; color: #555; margin-bottom: 4px; text-transform: uppercase; letter-spacing: 0.3px; }
        .bfc-create label .text-muted { text-transform: none; font-weight: 400; letter-spacing: 0; }
        .bfc-create .form-control { height: 34px; padding: 6px 10px; font-size: 13px; border-radius: 6px; }
        .bfc-create textarea.form-control { height: auto; min-height: 60px; }
        .bfc-create .select2-container .select2-selection--single { height: 34px !important; }
        .bfc-create .select2-container--default .select2-selection--single .select2-selection__rendered { line-height: 32px !important; font-size: 13px; }
        .bfc-create .select2-container--default .select2-selection--single .select2-selection__arrow { height: 32px !important; }
        .bfc-create hr { margin: 16px 0 12px; border-top-color: #eee; }
        .bfc-create h4 { font-size: 13px; font-weight: 700; color: #333; text-transform: uppercase; letter-spacing: 0.4px; margin: 0 0 10px; }
        .bfc-create h4 small { text-transform: none; letter-spacing: 0; font-weight: 400; }
        .bfc-create #offer_lines_table { font-size: 13px; }
        .bfc-create #offer_lines_table th { font-size: 11px; text-transform: uppercase; letter-spacing: 0.3px; color: #666; background: #f7f7f7; padding: 8px 10px; border-bottom: 1px solid #ddd; }
        .bfc-create #offer_lines_table td { padding: 6px; vertical-align: middle; }
        .bfc-create #offer_lines_table .form-control { height: 32px; font-size: 12px; padding: 4px 8px; }
        .bfc-create #offer_lines_table td:first-child { width: 150px; max-width: 150px; }
        .bfc-create #offer_lines_table td:nth-child(3) { width: 110px; }
        .bfc-create #offer_lines_table td:nth-child(4) { width: 70px; }
        .bfc-create #offer_lines_table td:nth-child(5) { width: 230px; }
        .bfc-create #offer_lines_table td:nth-child(6) { width: 120px; }
        .bfc-create #offer_lines_table td:last-child { width: 40px; text-align: center; }
        /* Individual-Discogs line missing its median price — the grade multiplier
           has nothing to scale, so flag the cell before Calculate. */
        .bfc-create #offer_lines_table input.bfc-median-missing { background: #fff3cd; border-color: #d9534f; box-shadow: 0 0 0 2px rgba(217,83,79,0.18); }
        /* Cells that don't apply to the selected item type (e.g. median on a
           bulk line, grade on a no-grading type) are disabled + grayed. */
        .bfc-create #offer_lines_table .bfc-cell-off { background: #f0f0f0; color: #bbb; cursor: not-allowed; text-align: center; }
        /* Live per-line value (read-out, computed client-side to mirror the server). */
        .bfc-create #offer_lines_table td.bfc-line-cell { text-align: right; white-space: nowrap; }
        .bfc-create .bfc-line-value { font-weight: 600; font-variant-numeric: tabular-nums; color: #333; }
        .bfc-create #offer_lines_table td.bfc-line-credit-cell { text-align: right; white-space: nowrap; }
        .bfc-create .bfc-line-credit { font-weight: 600; font-variant-numeric: tabular-nums; color: #2c699a; }
        .bfc-create .bfc-line-value.bfc-needs-grade { color: #c77700; font-size: 12px; font-weight: 600; }
        .bfc-create .bfc-line-formula { display: block; font-size: 11px; color: #aaa; font-weight: 400; font-variant-numeric: tabular-nums; }
        /* Running totals bar above Calculate — offer builds live as items are typed. */
        .bfc-create .bfc-running { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin: 12px 0 8px; padding: 10px 14px; background: #fafafa; border: 1px solid #eee; border-radius: 8px; }
        .bfc-create .bfc-running-note { font-size: 11px; color: #999; }
        .bfc-create .bfc-running-figs { display: flex; gap: 22px; font-size: 12px; color: #666; }
        .bfc-create .bfc-running-figs strong { font-size: 18px; color: #333; margin-left: 6px; font-variant-numeric: tabular-nums; }
        .bfc-create .bfc-running-figs strong#bfc_running_final, .bfc-create .bfc-running-figs strong#bfc_running_credit { color: #2c699a; }
        .bfc-create .negotiation-row { display: grid; grid-template-columns: repeat(4, minmax(0, 180px)) 1fr; gap: 12px; align-items: end; }
        .bfc-create .negotiation-row .form-control { max-width: 180px; }
        .bfc-create .meta-row { background: #fafafa; border: 1px solid #eee; border-radius: 8px; padding: 10px 14px; margin-bottom: 12px; font-size: 12px; }
        .bfc-create .meta-row strong { color: #333; }
        .bfc-create details.bfc-advanced { margin: 8px 0 0; font-size: 12px; }
        .bfc-create details.bfc-advanced summary { cursor: pointer; color: #888; padding: 4px 0; }
        .bfc-create details.bfc-advanced[open] summary { color: #555; margin-bottom: 6px; }
        .bfc-create .pos-action-row { display: flex; justify-content: flex-end; gap: 8px; margin-top: 14px; }
        .bfc-create .well { background: #fafafa; border: 1px solid #eee; border-radius: 8px; padding: 14px; }
        /* Readonly offer-amount displays — look like read-outs, not inputs. */
        .bfc-create .bfc-offer-display { background: #f5f5f5; border-color: #e6e6e6; color: #333; font-weight: 600; cursor: default; }
        .bfc-create .bfc-offer-display:focus { outline: none; box-shadow: none; }
        /* Editable final-offer inputs — visually distinct so cashier knows they can adjust. */
        .bfc-create .bfc-final-edit { background: #fffdf0; border-color: #e0c46c; color: #333; font-weight: 600; }
        .bfc-create .bfc-final-edit.bfc-final-overridden { background: #fff3cd; border-color: #d4a017; }
        /* Derived credit (readonly) still needs to show the overridden state when
           the paired cash figure was negotiated, even though .bfc-offer-display's
           gray styling normally wins over .bfc-final-edit's cascade order. */
        .bfc-create .bfc-offer-display.bfc-final-overridden { background: #fff3cd; border-color: #d4a017; }
        /* "Calculator: $X.XX" hint under each editable final input. */
        .bfc-create .bfc-calc-hint { display: block; margin-top: 3px; font-size: 11px; color: #888; }
        .bfc-create .bfc-delta { font-weight: 600; margin-left: 2px; }
        .bfc-create .bfc-delta.bfc-delta-up { color: #27ae60; }
        .bfc-create .bfc-delta.bfc-delta-down { color: #c0392b; }
        /* Three-row offer table: Starting / 2nd / Final × Cash / Credit. */
        .bfc-create .bfc-offer-table { max-width: 560px; margin-bottom: 12px; }
        .bfc-create .bfc-offer-table th { font-size: 11px; text-transform: uppercase; letter-spacing: 0.3px; color: #666; background: #f7f7f7; padding: 8px 10px; border-bottom: 1px solid #ddd; }
        .bfc-create .bfc-offer-table td { padding: 6px; vertical-align: middle; }
        .bfc-create .bfc-offer-table .bfc-offer-rowlabel { width: 200px; font-weight: 600; color: #333; text-transform: none; letter-spacing: 0; background: #fafafa; }
        /* Final row is the one that actually gets recorded — make it read as the destination of the ladder. */
        .bfc-create .bfc-offer-table tr.bfc-final-row .bfc-offer-rowlabel { background: #fffdf0; border-left: 3px solid #d4a017; }
        .bfc-create .bfc-offer-table tr.bfc-final-row td { background: #fffef8; }
        /* Make per-row remove "X" subtle — just a muted glyph, no big red block. */
        .bfc-create #offer_lines_table .remove-line {
            background: transparent;
            border: 0;
            color: #c8c0b8;
            padding: 4px 6px;
            line-height: 1;
            box-shadow: none;
            opacity: 0.7;
            transition: color 0.15s ease, opacity 0.15s ease;
        }
        .bfc-create #offer_lines_table .remove-line:hover,
        .bfc-create #offer_lines_table .remove-line:focus {
            background: transparent;
            color: #c0392b;
            opacity: 1;
            outline: none;
        }
        .bfc-create #offer_lines_table .remove-line .fa { font-size: 11px; }
        /* Compliance + signature — visually obvious so the cashier doesn't skip them. */
        .bfc-create .bfc-compliance-row { padding: 6px 10px; margin-bottom: 4px; border-left: 3px solid #d9534f; background: #fff7f6; border-radius: 3px; }
        .bfc-create .bfc-compliance-row label { font-size: 13px; color: #333; text-transform: none; letter-spacing: 0; font-weight: 500; margin-bottom: 0; cursor: pointer; }
        .bfc-create .bfc-compliance-row .bfc-compliance-cb { margin-right: 6px; transform: scale(1.1); }
        .bfc-create #buy_signature_box { border: 2px dashed #c0392b !important; }
        /* Sarah 2026-07-19: items + quote are locked until the seller is
           identified. Banner explains why; disabled inputs grey out on their own. */
        .bfc-create .bfc-items-gate-hint { padding: 10px 14px; margin-bottom: 12px; background: #fff7f6; border: 1px solid #f1c2c2; border-left: 4px solid #c0392b; border-radius: 4px; font-size: 13px; color: #842029; }
        .bfc-create .bfc-items-gate-hint .fa { margin-right: 6px; }
        /* Used buying-budget bars by store — mirrors the ICA banner figures so
           the cashier knows how much of this week's per-store Used (35% cap)
           budget is left before quoting. Buys are used inventory, so only the
           Used cap shows here (New lives on the inventory purchase tool).
           Hollywood 75% / Pico 25% of the weekly total. Data from
           InventoryCheckService::currentPurchaseBudget. */
        .bfc-create .bfc-used-budget { background: #fafafa; border: 1px solid #eee; border-radius: 8px; padding: 10px 14px; margin-bottom: 12px; }
        .bfc-create .bfc-used-budget-head { display: flex; justify-content: space-between; align-items: baseline; flex-wrap: wrap; gap: 6px; margin-bottom: 6px; }
        .bfc-create .bfc-used-budget-title { font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.3px; color: #333; }
        .bfc-create .bfc-used-budget-title small { text-transform: none; letter-spacing: 0; font-weight: 400; }
        .bfc-create .bfc-used-budget-figures { font-size: 12px; color: #555; }
        .bfc-create .bfc-used-budget-figures strong { color: #333; }
        /* Mirror the inventory-check-assistant budget bars (Sarah 2026-06-19). */
        .bfc-create .ica-bar-row { display: grid; grid-template-columns: 200px 1fr 180px; gap: 18px; align-items: center; margin-top: 14px; padding: 10px 12px; border-radius: 6px; background: #fafafa; border: 1px solid #ececec; }
        .bfc-create .ica-bar-row:first-of-type { margin-top: 6px; }
        .bfc-create .ica-bar-used { background: #f5faf6; border-color: #d6ead9; }
        .bfc-create .ica-bar-left { min-width: 0; }
        .bfc-create .ica-bar-kind { font-size: 18px; font-weight: 800; letter-spacing: 1.2px; color: #2e7d32; line-height: 1.1; }
        .bfc-create .ica-bar-caption { font-size: 11px; color: #888; margin-top: 2px; line-height: 1.3; }
        .bfc-create .ica-bar-track-wrap { min-width: 0; }
        .bfc-create .ica-bar-track { position: relative; height: 28px; border-radius: 4px; background: #e8e8e8; overflow: hidden; box-shadow: inset 0 1px 2px rgba(0,0,0,0.04); }
        .bfc-create .ica-bar-fill { position: absolute; top: 0; left: 0; bottom: 0; transition: width 0.3s ease; background-color: #5cb85c; }
        .bfc-create .ica-bar-fill.progress-bar-success { background-color: #5cb85c; }
        .bfc-create .ica-bar-fill.progress-bar-warning { background-color: #f0ad4e; }
        .bfc-create .ica-bar-fill.progress-bar-danger  { background-color: #d9534f; }
        /* Slice of the Used cap New's overspend consumed — sits after the spent fill. */
        .bfc-create .ica-bar-eaten { position: absolute; top: 0; bottom: 0; z-index: 1; background-image: repeating-linear-gradient(45deg, #cfcfcf, #cfcfcf 5px, #c2c2c2 5px, #c2c2c2 10px); }
        .bfc-create .ica-bar-track-label { position: relative; z-index: 2; line-height: 28px; padding: 0 12px; font-size: 14px; font-weight: 600; color: #222; text-shadow: 0 1px 0 rgba(255,255,255,0.6); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .bfc-create .ica-bar-track-of { color: #888; font-weight: 400; font-size: 12px; }
        .bfc-create .ica-bar-right { text-align: right; }
        .bfc-create .ica-bar-pct { font-size: 22px; font-weight: 800; color: #2e7d32; line-height: 1; }
        .bfc-create .ica-bar-remaining-wrap { font-size: 12px; color: #666; margin-top: 4px; }
        .bfc-create .ica-bar-remaining { color: #2c699a; font-weight: 600; }
        .bfc-create .ica-bar-remaining-over { color: #a94442; font-weight: 700; }
        @media (max-width: 900px) {
            .bfc-create .ica-bar-row { grid-template-columns: 1fr; gap: 8px; }
            .bfc-create .ica-bar-right { text-align: left; display: flex; align-items: baseline; gap: 12px; }
            .bfc-create .ica-bar-remaining-wrap { margin-top: 0; }
        }
        .bfc-create .bfc-used-budget-warn { margin-top: 10px; padding: 10px 12px; font-size: 13px; font-weight: 400; line-height: 1.45; color: #842029; background: #fff5f5; border: 1px solid #f1c2c2; border-left: 4px solid #c0392b; border-radius: 4px; }
        .bfc-create .bfc-used-budget-warn strong { color: #842029; }
        .bfc-create .bfc-used-budget-warn + .bfc-used-budget-warn { margin-top: 6px; }
        /* Advisory (amber), not a hard stop: over the used cap but still a judgment
           call for the cashier — buy the best items, don't overpay unless it's a
           fast mover. (Sarah 2026-07-26) */
        .bfc-create .bfc-used-budget-coach { margin-top: 10px; padding: 10px 12px; font-size: 13px; font-weight: 400; line-height: 1.45; color: #7a5b00; background: #fffaf0; border: 1px solid #f0d9a8; border-left: 4px solid #e0a800; border-radius: 4px; }
        /* Sarah 2026-10-08: make the whole form easy to read. One base size,
           clear numbered steps, bigger inputs. */
        .content .box-body, .content .box-body label, .content .box-body .form-control,
        .content .box-body td, .content .box-body .help-block { font-size: 15px; }
        .content .box-body label { font-weight: 600; color: #222; }
        .content .box-body .form-control { height: 40px; }
        .content .box-body textarea.form-control { height: auto; }
        .content .box-body th { font-size: 13px; color: #333; text-transform: none; }
        .content h4.bfc-step { font-size: 23px !important; font-weight: 700 !important; text-transform: none !important; letter-spacing: 0 !important; margin: 22px 0 10px; color: #111; display: flex; align-items: center; gap: 10px; }
        .content h4.bfc-step-sub { text-transform: none !important; letter-spacing: 0 !important; }
        .content .box-body th, .content .box-body label { text-transform: none !important; letter-spacing: 0 !important; }
        .bfc-rules { font-size: 16px !important; line-height: 1.5; }
        .bfc-rules li { margin-bottom: 4px; }
        .content .bfc-offer-box { background: #e7f0fb; border: 2px solid #2c699a; border-radius: 10px; padding: 6px 18px 12px; margin: 16px 0; }
        .content .bfc-offer-box h4.bfc-step { margin-top: 12px; }
        .content .bfc-offer-box table { background: #fff; }
        /* Offer table: rows 1-2 plain, row 3 (the max) stands out in green. */
        .bfc-create .bfc-offer-box .bfc-offer-table { max-width: 760px; width: 100%; background: #fff; border-radius: 8px; overflow: hidden; border: 1px solid #c9d6e3; }
        .bfc-create .bfc-offer-box .bfc-offer-table th { font-size: 15px !important; color: #111 !important; background: #f3f6f9 !important; padding: 10px 12px; }
        .bfc-create .bfc-offer-box .bfc-offer-table td, .bfc-create .bfc-offer-box .bfc-offer-table th.bfc-offer-rowlabel { padding: 10px 12px; vertical-align: middle; background: #fff; }
        .bfc-create .bfc-offer-box .bfc-offer-table th.bfc-offer-rowlabel { width: 210px; font-size: 16px !important; border-left: 0; }
        .bfc-create .bfc-offer-box .bfc-offer-table .form-control { background: #fff !important; border: 1px solid #c8c8c8 !important; color: #111 !important; font-size: 17px !important; font-weight: 500; height: 44px; box-shadow: none; }
        .bfc-create .bfc-offer-box .bfc-offer-table tr.bfc-final-row td,
        .bfc-create .bfc-offer-box .bfc-offer-table tr.bfc-final-row th.bfc-offer-rowlabel { background: #e6f4ea !important; }
        .bfc-create .bfc-offer-box .bfc-offer-table tr.bfc-final-row th.bfc-offer-rowlabel { border-left: 6px solid #1e8e3e !important; font-size: 18px !important; }
        .bfc-create .bfc-offer-box .bfc-offer-table tr.bfc-final-row th.bfc-offer-rowlabel small { color: #1e8e3e !important; font-size: 14px !important; font-weight: 700 !important; }
        .bfc-create .bfc-offer-box .bfc-offer-table tr.bfc-final-row .form-control { border: 2px solid #1e8e3e !important; font-size: 22px !important; font-weight: 800 !important; height: 52px; }
        .bfc-create .bfc-offer-box .bfc-calc-hint { display: none; }
        .bfc-create .bfc-max-warning { margin: 12px 0 8px; padding: 12px 16px; background: #fdecea; border: 2px solid #c62828; border-radius: 8px; color: #b71c1c !important; font-size: 17px; font-weight: 700; max-width: 760px; }
        .bfc-create .bfc-max-warning span { color: #b71c1c !important; font-size: 19px; font-weight: 800; }
        .bfc-create .bfc-max-summary { display: flex; gap: 16px; flex-wrap: wrap; margin-bottom: 10px; }
        .bfc-create .bfc-max-summary > div { flex: 1; min-width: 220px; background: #e6f4ea; border: 2px solid #1e8e3e; border-radius: 8px; padding: 12px 16px; }
        .bfc-create .bfc-max-summary span { display: block; font-size: 15px; font-weight: 600; }
        .bfc-create .bfc-max-summary strong { font-size: 26px; font-weight: 800; color: #111; }
        .bfc-create .bfc-max-summary > div.bfc-max-credit { background: #e8f0fe; border-color: #1a5fa0; }
        .bfc-create .bfc-breakdown summary { text-decoration: underline; color: #1a5fa0 !important; }
        .bfc-create .bfc-breakdown summary { cursor: pointer; font-weight: 600; font-size: 15px; margin: 8px 0; }
        /* Buy form buttons: same size, aligned, readable. */
        .content .bfc-btn { font-size: 16px !important; padding: 10px 20px !important; height: 46px; line-height: 1.5; border-radius: 6px; }
        .content .bfc-btn .fa { font-size: 16px !important; margin-right: 6px; vertical-align: 0; }
        .content #reject_buy_offer_form, .content #save_draft_buy_offer_form { display: none !important; }
        .content .bfc-not-finished { border: 3px solid #c62828; background: #ffebee; color: #7f1d1d; border-radius: 6px; padding: 12px 16px; margin-bottom: 15px; font-size: 16px; }
        .content .bfc-action-bar { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; margin-top: 18px; padding-top: 16px; border-top: 1px solid #ddd; }
        .content .bfc-action-spacer { flex: 1; }
        .content .bfc-btn-accept { background: #1e8e3e !important; border-color: #1e8e3e !important; color: #fff !important; font-weight: 700; font-size: 18px !important; }
        .content .bfc-btn-accept .fa { color: #fff !important; }
        .content .bfc-btn-draft { background: #fff !important; border: 2px solid #333 !important; color: #111 !important; font-weight: 700; }
        .content .bfc-btn-reject { background: #c62828 !important; border-color: #c62828 !important; color: #fff !important; font-weight: 700; }
        .content .bfc-btn-reject .fa { color: #fff !important; }
        .content .bfc-reject-input { width: 260px; height: 46px; }
        .content .bfc-reject-label { font-weight: 700; font-size: 16px; white-space: nowrap; }
        /* Sarah 2026-10-08: black text, not gray. */
        .content, .content .text-muted, .content .help-block, .content small, .content .small,
        .content .bfc-step-help, .content .bfc-running-note, .content .box-title,
        .content label, .content th, .content td, .content .meta-row, .content details summary { color: #111 !important; }
        .content .form-control::placeholder { color: #555 !important; opacity: 1; }
        .content .alert.bfc-rules { background: #fdecea !important; border: 0 !important; border-radius: 10px; padding: 16px 20px; }
        .bfc-create .bfc-items-gate-hint { border-left: 0 !important; border: 0 !important; background: #fdecea !important; border-radius: 8px; font-size: 17px !important; }
        .bfc-create .select2-container .select2-selection__rendered { font-size: 17px !important; color: #111 !important; line-height: 42px !important; }
        .bfc-create .select2-container .select2-selection--single { height: 44px !important; }
        /* Select2 greys the currently-selected option in the open list; show it like the rest. */
        .select2-container--default .select2-results__option[aria-selected=true]:not(.select2-results__option--highlighted) { background-color: #fff !important; color: #111 !important; }
        .content .alert.bfc-rules, .content .alert.bfc-rules * { color: #111 !important; background-color: transparent !important; }
        .content h4.bfc-step-sub { font-size: 19px !important; font-weight: 700 !important; }
        .bfc-step-num { display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 32px; border-radius: 50%; background: #1f2937; color: #fff; font-size: 16px; flex: none; }
        .bfc-step-sub { font-size: 17px; font-weight: 700; margin: 16px 0 4px; }
        .bfc-step-help { font-size: 15px; color: #444; margin: 0 0 10px; }
        .bfc-offer-rowlabel { font-size: 15px !important; }
        .bfc-offer-rowlabel small { font-size: 13px !important; display: block; margin-top: 2px; }
        .bfc-running { font-size: 15px; }
        .bfc-running-note { font-size: 13px; color: #666; }
        /* Sarah 2026-10-08: one text size (15px) and black text everywhere on
           this page. Only step titles, big money numbers and buttons differ. */
        .bfc-create th, .bfc-create td, .bfc-create label, .bfc-create small, .bfc-create .small,
        .bfc-create .text-muted, .bfc-create .help-block, .bfc-create .meta-row, .bfc-create .meta-row *,
        .bfc-create select, .bfc-create option, .bfc-create input, .bfc-create textarea,
        .bfc-create .input-group-addon, .bfc-create .bfc-running-note, .bfc-create .bfc-running-figs span,
        .bfc-create .bfc-line-value, .bfc-create details summary, .bfc-create .btn-sm, .bfc-create .btn-xs,
        .bfc-create .btn-default, .bfc-create .btn-warning, .bfc-create p, .bfc-create li {
            font-size: 17px !important; color: #111 !important; letter-spacing: 0 !important; text-transform: none !important;
        }
        .bfc-create .form-control::placeholder { color: #555 !important; }
        .bfc-create .box-header .box-title { font-size: 21px !important; color: #111 !important; }
        .bfc-create h4:not(.bfc-step):not(.bfc-step-sub) { font-size: 19px !important; color: #111 !important; text-transform: none !important; letter-spacing: 0 !important; }
        .bfc-create .text-danger { color: #c62828 !important; }
        .bfc-create .btn-link { color: #1a5fa0 !important; }
        .bfc-create .btn-warning { color: #fff !important; font-weight: 700; }
        .bfc-create .bfc-offer-box .bfc-final-row small { color: #1e8e3e !important; font-weight: 700 !important; }
        .bfc-create .bfc-max-warning, .bfc-create .bfc-max-warning span { color: #b71c1c !important; }
        .bfc-create .bfc-max-warning { font-size: 18px !important; }
        .bfc-create .bfc-max-warning span { font-size: 20px !important; }
        .bfc-create .bfc-offer-box .bfc-final-row input { font-size: 22px !important; }
        .bfc-create .bfc-running-figs strong { font-size: 22px !important; }
        .bfc-create .bfc-btn, .bfc-create .btn-lg { font-size: 18px !important; }
        .bfc-create #bfc_overpay_alert, .bfc-create .alert { font-size: 17px !important; }
        .bfc-create .form-control { height: 44px; }
        .bfc-create .bfc-offer-box .bfc-final-row input { font-size: 24px !important; }
        /* Beta buy form (demand bonus). Hot = light red, warm = light blue. */
        .bfc-create .bfc-beta-banner { background: #DCEBFF; border: 1px solid #A9C8F0; color: #1F4E8C; border-radius: 8px; padding: 12px 16px; margin-bottom: 14px; font-size: 16px; display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; }
        .bfc-create .bfc-beta-banner strong { color: #1F4E8C; }
        .bfc-create .bfc-beta-banner a { color: #1F4E8C; text-decoration: underline; font-weight: 600; }
        .bfc-create .bfc-demand-chip { display: inline-block; margin-top: 4px; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 600; line-height: 1.5; white-space: normal; text-align: left; }
        .bfc-create .bfc-demand-hot { background: #FBE3E3; color: #7A1F1F; border: 1px solid #F0B8B8; }
        .bfc-create .bfc-demand-warm { background: #DCEBFF; color: #1F4E8C; border: 1px solid #A9C8F0; }
        .bfc-create .bfc-demand-cool, .bfc-create .bfc-demand-cold, .bfc-create .bfc-demand-lot { background: #E6F4EA; color: #1E5631; border: 1px solid #A8D5B5; }
        .bfc-create .bfc-lastsold { margin-top: 4px; }
        .bfc-create .bfc-link { margin-top: 4px; }
        .bfc-create .bfc-ebay-search { display: inline-block; margin: 4px 8px 0 0; font-size: 12px; white-space: nowrap; }
        .bfc-create .bfc-signed-lookup { margin-top: 4px; max-width: 320px; }
        .bfc-create .bfc-signed-lookup small { line-height: 1.4; }
        .bfc-create .bfc-signed-bible { color: #2a7a2a; }
        .bfc-create .bfc-ebay-help { background: #fff8e1; border-radius: 8px; padding: 10px 16px; margin-bottom: 12px; font-size: 14px; }
        .bfc-create .bfc-ebay-help summary { font-weight: 700; cursor: pointer; }
        .bfc-create .bfc-ebay-help ol { margin: 8px 0 4px; padding-left: 20px; }
        .bfc-create .bfc-ebay-help li { margin-bottom: 4px; }
        .bfc-create .bfc-ebay-howto { font-size: 12px; }
        .bfc-create .bfc-lastsold small { display: block; font-size: 11px; color: #666; }
        .bfc-create .bfc-lastsold-date { height: 28px; padding: 2px 6px; font-size: 12px; }
        .bfc-create .bfc-lastsold-never { font-size: 11px; font-weight: 400; margin: 2px 0 0; text-transform: none; letter-spacing: 0; }
        .bfc-create .bfc-demand-stale { background: #E6F4EA; color: #1E5631; border: 1px solid #A8D5B5; }
        .bfc-create .bfc-demand-recent { background: #FBE3E3; color: #7A1F1F; border: 1px solid #F0B8B8; }
        .bfc-create .bfc-demand-margin { background: #FFF6D6; color: #6B5300; border: 1px solid #EBD58A; }
        .bfc-create .bfc-demand-normal { background: #F1F1F1; color: #555; border: 1px solid #DDD; font-weight: 500; }
        .bfc-create .bfc-genre { margin-top: 4px; height: 28px; padding: 2px 6px; font-size: 12px; }
        .bfc-create .bfc-demand-bonus { font-size: 15px; font-weight: 700; color: #7A1F1F; }
    </style>
    @if($is_embed)
        {{-- When opened inside the POS modal iframe, hide the admin chrome so only the calculator shows. --}}
        <style>
            body, body.skin-blue, body.hold-transition { background: #fff !important; padding-top: 0 !important; }
            .main-header, .main-sidebar, .main-footer, .content-header > h1 > small, .left-side { display: none !important; }
            .content-wrapper { margin-left: 0 !important; min-height: auto !important; padding-top: 0 !important; }
            .content-header { padding: 10px 15px 0 !important; }
            section.content { padding: 10px 15px !important; }
            .wrapper { min-height: auto !important; }
        </style>
    @endif
@stop

@section('content')
<section class="content-header bfc-compact-header">
    <h1 style="display:inline-block; margin:0; font-size:22px; vertical-align:middle;">Buy from Customer Form @if(!empty($bfcBeta)) (Beta) @endif</h1>
    @if(empty(request()->route('id')))
        {{-- Normal / Beta live on one page as tabs (Sarah 10/23). --}}
        <div class="bfc-form-tabs">
            <a href="{{ route('buy-from-customer.create') }}" class="{{ !empty($bfcBeta) ? 'on' : '' }}">Beta</a>
            <a href="{{ route('buy-from-customer.original') }}" class="{{ empty($bfcBeta) ? 'on' : '' }}">Original</a>
        </div>
        <style>
            .bfc-form-tabs { display: inline-flex; gap: 6px; margin: 0 0 0 12px; vertical-align: middle; }
            .bfc-form-tabs a { padding: 3px 12px; border-radius: 999px; border: 1px solid #DFD2B3; background: #FFFFFF; color: #1F1B16; font-weight: 700; font-size: 14px; text-decoration: none; }
            .bfc-form-tabs a.on { background: #DCEBFF; border-color: #9DC1F0; color: #1F4E8C; }
        </style>
    @endif
</section>

<section class="content bfc-create">
    @if(session('status'))
        <div class="alert alert-{{ session('status.success') ? 'success' : 'danger' }}">
            {{ session('status.msg') }}
            @if(($saved_offer_id ?? session('saved_offer_id')))
                <br><strong>Buy record:</strong> BFC-{{ str_pad((string) ($saved_offer_id ?? session('saved_offer_id')), 6, '0', STR_PAD_LEFT) }}
            @endif
        </div>
    @endif

    {{-- Sarah 2026-05-06: surface validation failures. Without this the Accept
         button silently rejects (e.g. compliance boxes unchecked, signature
         missing) and the offer stays at its prior auto-saved Draft, which
         looks like the form just did nothing. --}}
    @if ($errors->any())
        <div class="alert alert-danger">
            <strong>The form couldn't be submitted:</strong>
            <ul style="margin-top:6px; margin-bottom:0;">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- Sarah 2026-10-26: staff thought a draft meant the credit was on the
         account, then added it by hand. Say it at the top and at the buttons. --}}
    {{-- Jon 11/23: the warnings, rules, date/employee and budget used to take a
         whole screen before the form. Same content, compact. --}}
    <div class="bfc-top-box">
        <div><strong>Not finished</strong> until the seller signs and you click <strong>Accept and finish buy</strong> at the bottom. Nothing is paid or credited before that. Never add buy credit by hand.</div>
        <div><strong>Pay the number the system gives you.</strong> <span class="bfc-top-red">Overpaying too often loses buying privileges.</span> Unsure? Call your store manager.</div>
    </div>

    @php
        $input = $input_data ?? old();
        $input = is_array($input) ? $input : [];
        // Sarah 2026-10-08: buys only happen at Pico or Hollywood.
        $bfcStoreLocations = [];
        foreach ((array) (is_object($locations) && method_exists($locations, 'toArray') ? $locations->toArray() : $locations) as $bfcLocId => $bfcLocName) {
            if (preg_match('/pico|hollywood/i', (string) $bfcLocName)) {
                $bfcStoreLocations[$bfcLocId] = ucwords(strtolower((string) $bfcLocName));
            }
        }
        if (empty($bfcStoreLocations)) $bfcStoreLocations = $locations;
        // Never echo an approver's login back into the page as hidden fields.
        unset($input['approver_username'], $input['approver_password'], $input['overpay_request_id']);
        $calc = $calculation ?? null;
        // Beta buy form: demand bonus per line, keyed by row index (line_order).
        $bfcBeta = !empty($bfcBeta) || (($input['beta'] ?? '') == '1');
        $bfcDemand = [];
        if ($bfcBeta && $calc) {
            foreach ((array) data_get($calc, 'lines', []) as $bfcCl) {
                if (isset($bfcCl['line_order'])) $bfcDemand[$bfcCl['line_order']] = $bfcCl;
            }
        }
        $bfcDemandChip = function ($cl) {
            $lvl = $cl['demand_level'] ?? 'normal';
            $why = (string) ($cl['demand_reason'] ?? '');
            // eBay-value line: the margin is the price, show it with the category speed.
            if ($lvl === 'margin') {
                $m = (float) ($cl['demand_margin'] ?? 0);
                $label = 'Margin ' . round($m) . '% · pay ' . round(100 - $m) . '% of eBay' . (!empty($cl['demand_super_fast']) ? ' (super-fast boost)' : '');
                return '<span class="bfc-demand-chip bfc-demand-margin">' . e($label . ($why !== '' ? ' · ' . $why : ' · pick a category to price by its sales speed')) . '</span>';
            }
            // Normal lines still show their sales speed (gray), so the cashier
            // can see why there's no bonus.
            if (!in_array($lvl, ['hot', 'warm', 'cool', 'cold', 'lot', 'recent', 'stale'], true)) {
                return $why !== '' ? '<span class="bfc-demand-chip bfc-demand-normal">' . e('No change: ' . $why) . '</span>' : '';
            }
            $pct = (int) round((((float) ($cl['demand_multiplier'] ?? 1)) - 1) * 100);
            $names = ['hot' => 'Hot', 'warm' => 'Warm', 'cool' => 'Overstocked', 'cold' => 'Way overstocked', 'lot' => 'Big lot', 'recent' => 'Sold recently', 'stale' => 'Old Discogs sales'];
            // Cuts only: hot / warm are info, they never add pay.
            $label = $pct < 0 ? $names[$lvl] . ' −' . abs($pct) . '%' : ($pct > 0 ? $names[$lvl] . ' +' . $pct . '%' : $names[$lvl] . ' (sells fast)');
            return '<span class="bfc-demand-chip bfc-demand-' . $lvl . '">' . e($label . ($why !== '' ? ': ' . $why : '')) . '</span>';
        };
        // Beta: per item type, the genres a line can be narrowed to ([canon => label]).
        $bfcGenres = [];
        $bfcMargins = \App\Services\BuyMarginSettings::DEFAULTS;
        if ($bfcBeta) {
            try {
                $bfcMargins = \App\Services\BuyMarginSettings::get((int) session('user.business_id'));
            } catch (\Throwable $e) {
                $bfcMargins = \App\Services\BuyMarginSettings::DEFAULTS;
            }
            try {
                $bfcGenres = app(\App\Services\BuyDemandService::class)->allGenreChoices((int) session('user.business_id'));
            } catch (\Throwable $e) {
                $bfcGenres = [];
            }
        }
        // Every type's label, so a reopened draft on a retired type keeps its pick.
        $bfcAllTypes = app(\App\Services\BuyOfferCalculatorService::class)->getItemTypesForDropdown(true, true);
        $pmVal = $input['payment_method'] ?? ($input['payout_type'] ?? 'cash');
        if ($pmVal === 'cash') {
            $pmVal = 'cash_in_store';
        }
        // Sarah 2026-05-06: starting / 2nd / final offers are no longer typed by the
        // cashier — they're whatever the calculator returned (50% / 75% / 95% of the
        // calculated total). Mirror $calc back into $input so the Save / Accept /
        // Reject foreach loops below still emit them as hidden inputs (and the
        // override-reason validation in BuyFromCustomerController still sees a
        // matching final amount).
        if ($calc) {
            foreach (['starting_offer_cash', 'starting_offer_credit', 'second_offer_cash', 'second_offer_credit', 'final_offer_cash', 'final_offer_credit'] as $offerKey) {
                $input[$offerKey] = data_get($calc, $offerKey);
            }
        }
    @endphp

    @if($bfcBeta)
        <details class="bfc-beta-banner bfc-beta-compact">
            <summary><strong>Beta buy form</strong> — how it prices</summary>
            Pays more on bulk that sells fast at this store and less on what we have too much of (or huge lots). Pick the genre under the title when there's a dropdown. Each line shows how fast it sells and any cut right away.@if(auth()->user()->can('business_settings.access')) <a href="{{ url('/business/settings') }}#buy-margins" target="_blank">Edit margins</a>@endif
        </details>
    @endif

    <div class="row">
        <div class="col-md-12">
            <div class="meta-row bfc-meta-compact">
                {{ @format_datetime(\Carbon\Carbon::now()) }} · {{ auth()->user()->user_full_name ?? auth()->user()->username ?? '—' }} ·
                @if(($saved_offer_id ?? session('saved_offer_id'))) <strong>BFC-{{ str_pad((string) ($saved_offer_id ?? session('saved_offer_id')), 6, '0', STR_PAD_LEFT) }}</strong> @else <span class="text-muted">buy # assigned on save</span> @endif
            </div>

            {{-- Used buying budget by store — same figures as the inventory
                 purchase tool. Buys are used inventory, so only the per-store
                 Used cap (35% of each store's weekly share) shows here; the
                 New split lives on the inventory purchase tool. --}}
            @php $perStore = ($purchaseBudget ?? null)['per_store'] ?? null; @endphp
            @if(!empty($perStore))
                @php
                    $bfcBar = function ($label, $caption, $bucket, $capFull = null, $eaten = null) {
                        if ($bucket['over_budget']) { $band = 'progress-bar-danger'; $accent = '#a94442'; }
                        elseif ($bucket['pct_spent'] >= 80) { $band = 'progress-bar-warning'; $accent = '#8a6d3b'; }
                        else { $band = 'progress-bar-success'; $accent = '#2c699a'; }
                        $spent = number_format($bucket['spent'], 0);
                        $budget = number_format($bucket['budget'], 0);
                        $pct = $bucket['pct_spent'];
                        $remaining = $bucket['remaining'];
                        $remainLine = $bucket['over_budget']
                            ? '<span class="ica-bar-remaining-over">over by $' . number_format(abs($remaining), 0) . '</span>'
                            : '<span class="ica-bar-remaining">$' . number_format($remaining, 0) . ' left</span>';
                        // Slice of the cap that New's overspend ate, drawn gray right
                        // after the spent fill so the bar reads: spent | eaten | left.
                        $grayEl = '';
                        $eaten = (float) ($eaten ?? 0);
                        $capFull = (float) ($capFull ?? $bucket['budget']);
                        if ($eaten > 0 && $capFull > 0) {
                            $grayPct = min(100, ($eaten / $capFull) * 100);
                            $grayTitle = 'Held by New overspend: $' . number_format($eaten, 0);
                            $grayEl = '<div class="ica-bar-eaten" style="left: ' . $pct . '%; width: ' . $grayPct . '%;" title="' . $grayTitle . '"></div>';
                        }
                        return <<<HTML
                    <div class="ica-bar-row ica-bar-used">
                        <div class="ica-bar-left">
                            <div class="ica-bar-kind">{$label}</div>
                            <div class="ica-bar-caption">{$caption}</div>
                        </div>
                        <div class="ica-bar-track-wrap">
                            <div class="ica-bar-track">
                                <div class="ica-bar-fill {$band}" style="width: {$pct}%;"></div>
                                {$grayEl}
                                <div class="ica-bar-track-label">\${$spent} <span class="ica-bar-track-of">of</span> \${$budget}</div>
                            </div>
                        </div>
                        <div class="ica-bar-right">
                            <div class="ica-bar-pct" style="color: {$accent};">{$pct}%</div>
                            <div class="ica-bar-remaining-wrap">{$remainLine}</div>
                        </div>
                    </div>
HTML;
                    };
                @endphp
                <details class="bfc-used-budget bfc-budget-compact">
                    <summary>
                        <span class="bfc-budget-label">Used budget · week {{ $purchaseBudget['week_no'] }}:</span>
                        @foreach($perStore as $st)
                            @php $u = $st['used']; @endphp
                            <span class="bfc-budget-chip {{ $u['over_budget'] ? 'over' : ($u['pct_spent'] >= 80 ? 'warn' : '') }}">
                                {{ $st['label'] }}
                                @if($u['over_budget']) over by ${{ number_format(abs($u['remaining']), 0) }} @else ${{ number_format($u['remaining'], 0) }} left @endif
                                <small>({{ $u['pct_spent'] }}%)</small>
                            </span>
                        @endforeach
                        <span class="bfc-budget-more">details</span>
                    </summary>
                    <div class="bfc-used-budget-head">
                        <span class="bfc-used-budget-title">Used buying budget by store — week {{ $purchaseBudget['week_no'] }} of 13 <small class="text-muted">({{ \Carbon\Carbon::parse($purchaseBudget['start'])->format('M j') }} – {{ \Carbon\Carbon::parse($purchaseBudget['end'])->format('M j') }}) · 35% cap</small></span>
                        <span class="bfc-used-budget-figures">Weekly total <strong>${{ number_format($purchaseBudget['budget'], 0) }}</strong></span>
                    </div>
                    @foreach($perStore as $st)
                        @php
                            $bfcCaption = rtrim(rtrim(number_format($st['pct_of_total'] * 100, 1), '0'), '.') . '% of week · 35% cap';
                            if (!empty($st['used_eaten'])) {
                                $bfcCaption .= ' · $' . number_format($st['used_eaten'], 0) . ' held by New overspend';
                            }
                        @endphp
                        {!! $bfcBar($st['label'], $bfcCaption, $st['used'], $st['used_cap_full'] ?? null, $st['used_eaten'] ?? null) !!}
                    @endforeach
                </details>
                <div class="bfc-budget-alerts">
                    @php
                        // Stores where New's overspend ate the whole shared pot, so
                        // there's no used budget left to buy collections against.
                        $blocked = collect($perStore)->filter(function ($s) {
                            return !empty($s['used_eaten']) && ($s['used']['remaining'] ?? 0) <= 0;
                        });
                    @endphp
                    @foreach($blocked as $s)
                        @php $newOver = abs($s['new']['remaining'] ?? 0); @endphp
                        <div class="bfc-used-budget-warn">
                            <strong>{{ $s['label'] }}: no used buying budget left this week.</strong>
                            New purchases ran ${{ number_format($newOver, 0) }} over and used up {{ $s['label'] }}'s whole weekly pot — so there's nothing left to buy collections against. Hold off on buying more used here, or get Jon's OK first.
                        </div>
                    @endforeach
                    @php
                        // Over the used cap on any permitted store — advisory coaching
                        // note (not a hard stop). Verbatim wording per Sarah 2026-07-26.
                        $anyUsedOver = collect($perStore)->contains(function ($s) {
                            return !empty($s['used']['over_budget']);
                        });
                    @endphp
                    @if($anyUsedOver)
                        <div class="bfc-used-budget-coach">
                            We are currently over budget, but if you really believe we should be buying it, buy the best items you can and try not to pay too much...unless you think its a very fast mover!
                        </div>
                    @endif
                </div>
            @endif

            <div class="box box-solid">
                <div class="box-header with-border">
                    <h3 class="box-title">Buy from a customer</h3>
                    <div class="box-tools">
                        <a class="btn btn-default btn-sm" href="{{ route('buy-from-customer.history') }}">
                            <i class="fa fa-history"></i> History
                        </a>
                    </div>
                </div>
                <div class="box-body">
                    <form id="buy_offer_form" method="POST" action="{{ $bfcBeta ? route('buy-from-customer.beta.calculate') : route('buy-from-customer.calculate') }}">
                        @if($bfcBeta)
                            <input type="hidden" name="beta" value="1">
                        @endif
                        @if(filter_var(request()->input('as_cashier'), FILTER_VALIDATE_BOOLEAN))
                            <input type="hidden" name="as_cashier" value="1">
                        @endif
                        @csrf
                        {{-- offer_id is set after the first auto-saved Calculate so subsequent
                             Calculates UPDATE that draft instead of creating a new BFC each click. --}}
                        <input type="hidden" name="offer_id" id="bfc_offer_id" value="{{ $saved_offer_id ?? session('saved_offer_id') ?? '' }}">
                        <h4 class="bfc-step"><span class="bfc-step-num">1</span> Who is selling?</h4>
                    <div class="bfc-quote-check" id="bfc_quote_check">
                        <label for="bfc_quote_number">Got a quote on nivessa.com? Ask for their quote number</label>
                        <div class="bfc-quote-row">
                            <input type="text" id="bfc_quote_number" class="form-control" placeholder="e.g. Q1234" autocomplete="off" inputmode="text">
                            <button type="button" class="btn btn-default" id="bfc_quote_lookup_btn"><i class="fa fa-search"></i> Check quote</button>
                        </div>
                        <div id="bfc_quote_result" style="display:none;"></div>
                    </div>
                    <div class="row">
                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Store location</label>
                                {!! Form::select('location_id', $bfcStoreLocations, $input['location_id'] ?? null, ['class' => 'form-control select2', 'id' => 'location_id', 'style' => 'width:100%;']) !!}
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                <label>New or returning seller?</label>
                                {!! Form::select('seller_mode', ['contact' => 'Returning — has an account', 'phone' => 'New / walk-in'], $input['seller_mode'] ?? null, ['class' => 'form-control', 'id' => 'seller_mode', 'placeholder' => 'Select seller type']) !!}
                            </div>
                        </div>
                        <div class="col-md-3 seller-contact-block">
                            <div class="form-group">
                                <label>Existing contact <span class="text-danger">*</span></label>
                                {{-- Lookup by phone, email or name via the seller-lookup endpoint; the page
                                     only ships the already-picked contact. Name search only finds no-phone sellers (Scooter); hits show just the last 4
                                     of the phone so staff verify it with the seller. (Sarah 2026-11-27) --}}
                                {!! Form::select('contact_id', collect($contacts)->only(array_filter([(string) ($input['contact_id'] ?? '')]))->all(), $input['contact_id'] ?? null, ['class' => 'form-control bfc-seller-lookup', 'id' => 'contact_id', 'style' => 'display:none;']) !!}
                                <input type="text" id="bfc_seller_q" class="form-control" autocomplete="off" placeholder="Phone number or email"
                                       value="{{ !empty($input['contact_id']) ? collect($contacts)->get((string) $input['contact_id'], '') : '' }}">
                                <div id="bfc_seller_picked" style="display:none; align-items:center; gap:8px; padding:6px 10px; border:1px solid #3c8dbc; border-radius:4px; background:#f0f7fc;">
                                    <i class="fa fa-user" style="color:#3c8dbc;"></i>
                                    <span id="bfc_seller_picked_text" style="flex:1; min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; font-weight:600;"></span>
                                    <button type="button" class="btn btn-default btn-xs" id="bfc_seller_change_btn"><i class="fa fa-exchange"></i> Change</button>
                                </div>
                                <div id="bfc_seller_results" class="list-group" style="display:none; position:absolute; z-index:1050; width:calc(100% - 30px); max-height:260px; overflow-y:auto; margin:0; box-shadow:0 4px 12px rgba(0,0,0,.15);"></div>
                                <button type="button" class="btn btn-link btn-xs" id="bfc_view_account_btn" style="padding-left:0;">
                                    <i class="fa fa-user"></i> View account (store credit &amp; history)
                                </button>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                <label>How do they want to be paid?</label>
                                {!! Form::select('payment_method', $paymentMethods, $pmVal, ['class' => 'form-control', 'id' => 'payment_method']) !!}
                            </div>
                        </div>
                    </div>

                    <div class="row seller-phone-block">
                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Seller first name <span class="text-danger">*</span></label>
                                {!! Form::text('seller_first_name', $input['seller_first_name'] ?? null, ['class' => 'form-control', 'autocomplete' => 'off']) !!}
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Seller last name</label>
                                {!! Form::text('seller_last_name', $input['seller_last_name'] ?? null, ['class' => 'form-control', 'autocomplete' => 'off']) !!}
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Phone <small class="text-muted">(or email)</small></label>
                                {!! Form::text('seller_phone', $input['seller_phone'] ?? null, ['class' => 'form-control', 'autocomplete' => 'off', 'placeholder' => 'Their own phone number']) !!}
                                <div class="bfc-step-help" style="margin-top:3px;">Ask the seller for their own number and type it in. No phone? Leave it blank and take their email. Never pick a suggested number or type someone else's.</div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                <label>Email <small class="text-muted">(needed if no phone)</small></label>
                                {!! Form::email('seller_email', $input['seller_email'] ?? null, ['class' => 'form-control', 'autocomplete' => 'off']) !!}
                            </div>
                        </div>
                    </div>
                    <div class="seller-phone-block">
                        <details class="bfc-advanced">
                            <summary>+ legacy single-name field</summary>
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="form-group">
                                        <label>Legacy single name <span class="text-muted">(only if you can't split into first / last)</span></label>
                                        {!! Form::text('seller_name', $input['seller_name'] ?? null, ['class' => 'form-control', 'autocomplete' => 'off']) !!}
                                    </div>
                                </div>
                            </div>
                        </details>
                    </div>
                    {{-- ID capture is hidden behind "more" — only fill if you suspect the seller may
                         be sketchy. Auto-opens if either field already has a value (e.g. on re-render
                         after Calculate) so the cashier doesn't lose what they typed. --}}
                    <details class="bfc-advanced bfc-id-block" @if(!empty($input['seller_id_type']) || !empty($input['seller_id_last_four'])) open @endif>
                        <summary>more</summary>
                        <div class="row">
                            <div class="col-md-3">
                                <div class="form-group">
                                    <label>ID type <span class="text-muted">(optional)</span></label>
                                    {!! Form::select('seller_id_type', $idTypes, $input['seller_id_type'] ?? null, ['class' => 'form-control']) !!}
                                </div>
                            </div>
                            <div class="col-md-3">
                                <div class="form-group">
                                    <label>Last 4 of ID # <span class="text-muted">(optional)</span></label>
                                    {!! Form::text('seller_id_last_four', $input['seller_id_last_four'] ?? null, ['class' => 'form-control', 'autocomplete' => 'off', 'maxlength' => 4, 'pattern' => '[0-9]*', 'inputmode' => 'numeric', 'placeholder' => '1234']) !!}
                                </div>
                            </div>
                        </div>
                    </details>

                    {{-- Sarah 11/30: ask these before spending an hour pricing a collection
                         someone is only shopping around. Answers save with the buy. --}}
                    @php
                        $scIntent = $input['screen_intent'] ?? '';
                        $scOther = $input['screen_other_offer'] ?? '';
                        $scFmt = function ($v) { return is_numeric($v) && (float) $v > 0 ? rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.') : ''; };
                    @endphp
                    <div class="bfc-screen" id="bfc_screen">
                        <div class="bfc-screen-title"><i class="fa fa-comments"></i> Before you start pricing, ask these 3 questions</div>
                        <div class="bfc-screen-q">
                            <div class="bfc-screen-ask">1. "Are you looking to sell today, or mostly want to know what it's worth?"</div>
                            <label><input type="radio" name="screen_intent" value="selling" @if($scIntent === 'selling') checked @endif> Selling today</label>
                            <label><input type="radio" name="screen_intent" value="unsure" @if($scIntent === 'unsure') checked @endif> Not sure yet</label>
                            <label><input type="radio" name="screen_intent" value="curious" @if($scIntent === 'curious') checked @endif> Just wants to know what it's worth</label>
                        </div>
                        <div class="bfc-screen-q">
                            <div class="bfc-screen-ask">2. "Have you had this looked at anywhere else, or gotten any offers yet?"</div>
                            <label><input type="radio" name="screen_other_offer" value="none" @if($scOther === 'none') checked @endif> No</label>
                            <label><input type="radio" name="screen_other_offer" value="yes" @if($scOther === 'yes') checked @endif> Yes</label>
                            <span class="bfc-screen-other" @if($scOther !== 'yes') style="display:none;" @endif>
                                <span class="bfc-screen-money">$<input type="text" inputmode="decimal" name="screen_other_amount" class="form-control input-sm" placeholder="offer" value="{{ $scFmt($input['screen_other_amount'] ?? null) }}" autocomplete="off"></span>
                                <input type="text" name="screen_other_where" class="form-control input-sm" maxlength="80" placeholder="from which store?" value="{{ $input['screen_other_where'] ?? '' }}" autocomplete="off">
                            </span>
                        </div>
                        <div class="bfc-screen-q">
                            <div class="bfc-screen-ask">3. "Do you have a number in mind you're hoping to get?"</div>
                            <span class="bfc-screen-money">$<input type="text" inputmode="decimal" name="screen_asking" id="bfc_screen_asking" class="form-control input-sm" placeholder="their number" value="{{ $scFmt($input['screen_asking'] ?? null) }}" autocomplete="off"></span>
                            <span class="bfc-step-help" style="margin:0 0 0 6px;">Leave blank if they don't have one.</span>
                        </div>
                        <div class="bfc-screen-tip" id="bfc_screen_curious" @if($scIntent !== 'curious') style="display:none;" @endif>
                            <strong>Don't do a full count.</strong> Take a 5–10 minute look and give a rough range: "Just from a quick look, collections like this usually land around $X–$Y." If they decide to sell, then price it all. They can also get a free quote online at <strong>nivessa.com/sell-your-stuff/quote</strong>.
                        </div>
                        <div class="bfc-screen-tip" id="bfc_screen_number" style="display:none;">
                            <strong>Quick look first.</strong> They're hoping for <strong id="bfc_screen_number_amt"></strong>. Spend 5–10 minutes looking through it before the full count. If we can't get near that, tell them now: it saves you both an hour.
                        </div>
                    </div>

                    {{-- Sarah 11/26: customer leaves items, gets a Quo text when the quote is done. --}}
                    @php
                        $qrOfferId = $saved_offer_id ?? session('saved_offer_id') ?? ($input['offer_id'] ?? null);
                        $qrTextedAt = null;
                        $qrDrop = null;
                        if ($qrOfferId && \Illuminate\Support\Facades\Schema::hasColumn('buy_customer_offers', 'quote_ready_texted_at')) {
                            $qrTextedAt = \Illuminate\Support\Facades\DB::table('buy_customer_offers')->where('id', $qrOfferId)->value('quote_ready_texted_at');
                        }
                        if ($qrOfferId && \Illuminate\Support\Facades\Schema::hasColumn('buy_customer_offers', 'dropoff_texted_at')) {
                            $qrDrop = \Illuminate\Support\Facades\DB::table('buy_customer_offers')->where('id', $qrOfferId)->whereNotNull('dropoff_texted_at')->first(['dropoff_texted_at', 'dropoff_item_count', 'dropoff_wait']);
                        }
                        $qrWaits = \App\Http\Controllers\BuyFromCustomerController::DROPOFF_WAITS;
                        $qrOn = ($input['quote_ready_text'] ?? '1') === '1';
                        $qrItems = ($input['quote_ready_items'] ?? '0') === '1';
                    @endphp
                    <div class="bfc-leave-items" id="bfc_leave_items">
                        <input type="hidden" name="quote_ready_text" value="0">
                        <label class="bfc-leave-main">
                            <input type="checkbox" name="quote_ready_text" value="1" id="bfc_quote_ready_text" @if($qrOn) checked @endif>
                            Customer is leaving their items with us. Text (or email) them when the quote is ready.
                        </label>
                        <div class="bfc-leave-script" id="bfc_leave_script" @if(!$qrOn) style="display:none;" @endif>
                            <strong>Tell the customer:</strong> "To get a quote, you'll need to leave your items with us. We'll <span id="bfc_leave_how">text</span> you at <span id="bfc_leave_phone">the number you gave us</span> as soon as your quote is ready."
                            <div class="bfc-leave-check" id="bfc_leave_check" style="margin-top:6px; padding:6px 8px; background:#fff; border:1px solid #f0ad4e; border-radius:4px;">
                                <i class="fa fa-exclamation-circle" style="color:#f0ad4e;"></i>
                                <strong id="bfc_leave_who">This person</strong> will get these messages. Read the <span class="bfc-leave-kind">number</span> back to the customer and make sure it's <em>their own</em>.
                            </div>
                            <div id="bfc_phone_owner_warn" style="display:none; margin-top:6px; padding:6px 8px; background:#f2dede; border:1px solid #d9534f; border-radius:4px; color:#a94442;">
                                <i class="fa fa-warning"></i> <span id="bfc_phone_owner_text"></span>
                                <label style="display:block; font-weight:600; margin:4px 0 0;">
                                    <input type="checkbox" name="phone_owner_ok" value="1" id="bfc_phone_owner_ok"> I checked with the customer. This is their number.
                                </label>
                            </div>
                            <div class="bfc-dropoff">
                                <label for="bfc_dropoff_count" style="margin:0;">Rough count of their items</label>
                                <input type="number" id="bfc_dropoff_count" class="form-control input-sm" min="1" step="1" placeholder="e.g. 120" value="{{ optional($qrDrop)->dropoff_item_count }}" @if($qrDrop) disabled @endif>
                                <label for="bfc_dropoff_wait" style="margin:0;">Wait</label>
                                <select id="bfc_dropoff_wait" class="form-control input-sm" @if($qrDrop) disabled @endif>
                                    @foreach($qrWaits as $wk => $wv)
                                        <option value="{{ $wk }}" @if(optional($qrDrop)->dropoff_wait === $wk) selected @endif>{{ $wv[0] }}</option>
                                    @endforeach
                                </select>
                                <button type="button" class="btn btn-warning btn-sm" id="bfc_dropoff_send" @if($qrDrop) disabled @endif><i class="fa fa-commenting"></i> Text them the wait time</button>
                            </div>
                            <div class="bfc-step-help" style="margin-top:4px;">Send this as they leave. Busy day? Pick a longer wait.</div>
                            <div id="bfc_dropoff_result" class="bfc-leave-result {{ $qrDrop ? 'is-ok' : '' }}" @if(!$qrDrop) style="display:none;" @endif>
                                @if($qrDrop)
                                    <i class="fa fa-check"></i> Wait time texted {{ \Carbon\Carbon::parse($qrDrop->dropoff_texted_at)->timezone('America/Los_Angeles')->format('M j, g:i A') }} ({{ $qrDrop->dropoff_item_count }} items, {{ $qrWaits[$qrDrop->dropoff_wait][0] ?? $qrDrop->dropoff_wait }}).
                                @endif
                            </div>
                            <div style="margin-top:6px;">
                                <input type="hidden" name="quote_ready_items" value="0">
                                <label style="font-weight:400; margin:0;">
                                    <input type="checkbox" name="quote_ready_items" value="1" @if($qrItems) checked @endif>
                                    Put the list of their items in the text (no prices)
                                </label>
                            </div>
                        </div>
                        @if(!empty($quote_text))
                            <div class="bfc-leave-result {{ $quote_text['ok'] ? 'is-ok' : 'is-bad' }}">
                                <i class="fa {{ $quote_text['ok'] ? 'fa-check' : 'fa-exclamation-triangle' }}"></i> {{ $quote_text['msg'] }}
                            </div>
                        @elseif($qrTextedAt)
                            <div class="bfc-leave-result is-ok"><i class="fa fa-check"></i> Customer was texted {{ \Carbon\Carbon::parse($qrTextedAt)->timezone('America/Los_Angeles')->format('M j, g:i A') }} that their quote is ready.</div>
                        @endif
                    </div>
                    <input type="hidden" id="bfc_quote_already_texted" value="{{ $qrTextedAt ? '1' : '0' }}">

                    <hr>
                    <h4 class="bfc-step"><span class="bfc-step-num">2</span> What are they selling?</h4>
                    <div id="bfc_items_gate_hint" class="bfc-items-gate-hint" style="display:none;">
                        <i class="fa fa-lock"></i> Fill in the seller first (pick their account, or type a first name and a phone or email). Then you can add items.
                    </div>
                    {{-- Jon 2026-10-26: how to get an eBay recently sold price + link. Shown while any line is eBay-priced. --}}
                    <details id="bfc_ebay_help" class="bfc-ebay-help" style="display:none;" open>
                        <summary>How to find the eBay recently sold price and link</summary>
                        <ol>
                            <li>Type the item's title on the line: artist / name, format, year or edition.</li>
                            <li>Click <strong>Search eBay sold items ↗</strong> under the link box. eBay opens showing only <strong>sold</strong> listings (sold prices are green).<br>
                                <small>Searching on eBay yourself? Turn on <strong>Sold items</strong>: on a computer it's on the left under "Show only"; on a phone tap <strong>Filter</strong>, then <strong>Sold items</strong>.</small></li>
                            <li>Check the results are the same item: same edition, format and condition. Skip lots, bundles and "for parts". Change the search words until they match.</li>
                            <li>Look at what sold in the last few months and type the <strong>typical (middle) price</strong> in the value box, not the highest one.</li>
                            <li>Copy the link from the address bar of that sold-results page and paste it in the link box.</li>
                        </ol>
                        <small>The link is only required for items worth more than ${{ (int) \App\Services\BuyOfferCalculatorService::EBAY_LINK_REQUIRED_OVER }} (not records or cassettes). Any eBay link works.</small>
                    </details>
                    <div class="bfc-scan-banner">
                        <span class="bfc-scan-on-only"><strong><i class="fa fa-barcode"></i> Scan mode (new, testing):</strong> scan a CD/DVD barcode or paste a Discogs link on each line. Title and item type fill in. Check <em>Sealed</em> for sealed items.</span>
                        <a href="#" id="bfc_scan_toggle" class="bfc-scan-toggle"></a>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-bordered" id="offer_lines_table">
                            <thead>
                                <tr>
                                    <th>Type</th>
                                    <th>Title/Notes</th>
                                    <th>Grade</th>
                                    <th>Qty</th>
                                    <th>Discogs median / eBay recently sold<br><small>price + link</small></th>
                                    <th>Cash value</th>
                                    <th>Store credit value</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                @php
                                    // Sarah 2026-05-06: render 7 blank rows on first load so the cashier can
                                    // type a typical haul without having to click "Add line" each time.
                                    // Jon 2026-10-25: no default grade on single records; the cashier picks.
                                    $defaultRow = ['item_type' => 'individual_vinyl', 'quantity' => 1, 'condition_grade' => '', 'standard_multiplier' => 0.10];
                                    $lines = $input['lines'] ?? array_fill(0, 7, $defaultRow);
                                @endphp
                                @foreach($lines as $i => $line)
                                    @php $bfcRowTypes = isset($itemTypes[$line['item_type'] ?? '']) || empty($line['item_type']) ? $itemTypes : $itemTypes + [$line['item_type'] => $bfcAllTypes[$line['item_type']] ?? $line['item_type']]; $bfcRowDemand = $bfcDemand[$i] ?? null; $bfcRowGenres = $bfcGenres[$line['item_type'] ?? ''] ?? []; $bfcRowGenre = (string) ($line['genre'] ?? ''); @endphp
                                    <tr @if($bfcRowDemand) data-demand-mult="{{ (float) ($bfcRowDemand['demand_multiplier'] ?? 1) }}" @if(($bfcRowDemand['demand_level'] ?? '') === 'margin') data-pay-pct="{{ round((100 - (float) ($bfcRowDemand['demand_base_margin'] ?? $bfcRowDemand['demand_margin'] ?? 65)) / 100, 4) }}" data-super-fast="{{ !empty($bfcRowDemand['demand_super_fast']) ? 1 : 0 }}" data-tier="{{ $bfcRowDemand['demand_tier'] ?? 'normal' }}" @endif @endif>
                                        <td>{!! Form::select("lines[$i][item_type]", $bfcRowTypes, $line['item_type'] ?? null, ['class' => 'form-control']) !!}</td>
                                        <td><div class="bfc-scan-wrap"><input type="text" class="form-control bfc-scan" placeholder="UPC or Discogs ID" title="Scan a UPC barcode, or type/paste a Discogs release ID or link" autocomplete="off"><label class="bfc-sealed-toggle"><input type="checkbox" class="bfc-sealed" @if(strpos((string) ($line['item_type'] ?? ''), 'sealed') !== false) checked @endif> Sealed</label><div class="bfc-scan-info"></div></div><input type="hidden" name="lines[{{ $i }}][upc]" value="{{ $line['upc'] ?? '' }}" class="bfc-upc">@if(!empty($line['added_by']))<input type="hidden" name="lines[{{ $i }}][added_by]" value="{{ (int) $line['added_by'] }}">@endif
                                        {!! Form::text("lines[$i][title]", $line['title'] ?? null, ['class' => 'form-control']) !!}
                                        @if($bfcBeta)
                                            <select name="lines[{{ $i }}][genre]" class="form-control bfc-genre" @if(empty($bfcRowGenres)) style="display:none;" @endif>
                                                <option value="">{{ ($line['item_type'] ?? '') === 'ebay_value' ? 'Category (sets the margin)' : 'Genre (optional)' }}</option>
                                                @foreach($bfcRowGenres as $gk => $gl)
                                                    <option value="{{ $gk }}" @if($gk === $bfcRowGenre) selected @endif>{{ $gl }}</option>
                                                @endforeach
                                            </select>
                                        @endif</td>
                                        <td>{!! Form::select("lines[$i][condition_grade]", ['' => 'Pick grade'] + array_combine($grades, $grades), $line['condition_grade'] ?? '', ['class' => 'form-control bfc-grade']) !!}</td>
                                        <td>{!! Form::number("lines[$i][quantity]", $line['quantity'] ?? 1, ['class' => 'form-control', 'step' => '0.01', 'min' => '0.01']) !!}</td>
                                        <td>
                                            {!! Form::number("lines[$i][discogs_median_price]", $line['discogs_median_price'] ?? null, ['class' => 'form-control', 'step' => '0.01', 'min' => '0']) !!}
                                            {!! Form::hidden("lines[$i][standard_multiplier]", $line['standard_multiplier'] ?? 0.10, ['class' => 'bfc-std']) !!}
                                            {{-- Jon 2026-10-26: one column for the price and its Discogs / eBay sold link. --}}
                                            {!! Form::text("lines[$i][discogs_link]", $line['discogs_link'] ?? null, ['class' => 'form-control bfc-link', 'placeholder' => 'Release ID or URL']) !!}
                                        <a class="bfc-ebay-search" href="#" target="_blank" rel="noopener" style="display:none;">Search eBay sold items ↗</a>
                                        <a class="bfc-ebay-howto" href="#bfc_ebay_help" style="display:none;">How?</a>
                                        @if($bfcBeta)
                                            <div class="bfc-lastsold" style="display:none;">
                                                <small>Last sold on Discogs</small>
                                                <input type="date" name="lines[{{ $i }}][discogs_last_sold]" value="{{ $line['discogs_last_sold'] ?? '' }}" max="{{ date('Y-m-d') }}" class="form-control bfc-lastsold-date">
                                                <label class="bfc-lastsold-never"><input type="checkbox" name="lines[{{ $i }}][discogs_never_sold]" value="1" @if(!empty($line['discogs_never_sold'])) checked @endif> never sold</label>
                                            </div>
                                        @endif
                                        </td>
                                        {{-- Jon 2026-10-26: no Destination column; an old draft keeps its pick. --}}
                                        <td class="bfc-line-cell">@if(!empty($line['disposition'])){!! Form::hidden("lines[$i][disposition]", $line['disposition']) !!}@endif<span class="bfc-line-value">$0.00</span><small class="bfc-line-formula"></small>@if($bfcRowDemand) {!! $bfcDemandChip($bfcRowDemand) !!} @endif</td>
                                        <td class="bfc-line-credit-cell"><span class="bfc-line-credit">$0.00</span></td>
                                        <td><button type="button" class="btn btn-danger btn-xs remove-line"><i class="fa fa-times"></i></button></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <button type="button" class="btn btn-default btn-sm" id="add_line_btn"><i class="fa fa-plus"></i> Add line</button>

                    <hr>
                    {{-- Sarah 2026-05-19: offer fields are editable again. The calculator
                         suggests 50% / 75% / 95% of the calculated total, but the cashier
                         needs to type the actual offered + accepted prices (e.g. for
                         fixed-rate item types like Book/CD where the Discogs Median +
                         Multiplier are ignored, or any negotiated number that diverges
                         from the suggestion). Blank a field to fall back to the auto
                         suggestion on the next Calculate. --}}
                    <div class="bfc-running">
                        <span class="bfc-running-note">You can skip gray boxes. That item type doesn't need them.</span>
                        <span class="bfc-running-figs">
                            <strong id="bfc_running_total" style="display:none;">$0.00</strong>
                            <span>Max cash offer <strong id="bfc_running_final">$0.00</strong></span>
                            <span>Max store credit offer <strong id="bfc_running_credit">$0.00</strong></span>
                            @if($bfcBeta && $calc)
                                @php $bfcAdj = (float) data_get($calc, 'demand_bonus_cash', 0); @endphp
                                <span class="bfc-demand-bonus">Speed adjustment: {{ $bfcAdj < 0 ? '−' : '+' }}${{ number_format(abs($bfcAdj), 2) }}</span>
                            @endif
                        </span>
                    </div>
                    <div class="bfc-offer-box">
                    <h4 class="bfc-step"><span class="bfc-step-num">3</span> Make your offer</h4>
                    <p class="bfc-step-help">Start with row 1. Only go up if they say no. <strong style="color:#c62828 !important; font-weight:800;">Row 3 is the most you can pay.</strong></p>
                    @php
                        $offerStartingCash = data_get($calc, 'starting_offer_cash');
                        $offerStartingCredit = data_get($calc, 'starting_offer_credit');
                        $offerSecondCash = data_get($calc, 'second_offer_cash');
                        $offerSecondCredit = data_get($calc, 'second_offer_credit');
                        $offerFinalCash = data_get($calc, 'final_offer_cash');
                        $offerFinalCredit = data_get($calc, 'final_offer_credit');
                        $offerInput = function ($v) {
                            return $v === null || $v === '' ? '' : number_format((float) $v, 2, '.', '');
                        };
                    @endphp
                    <table class="table table-bordered bfc-offer-table">
                        <thead>
                            <tr>
                                <th class="bfc-offer-rowlabel"></th>
                                <th style="font-size:15px;">Cash Offer</th>
                                <th style="font-size:15px;">In Store Credit Offer</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <th class="bfc-offer-rowlabel">1. Opening offer <small class="text-muted" style="font-weight:400;">say this first</small></th>
                                <td>{!! Form::number('starting_offer_cash', $offerInput($offerStartingCash), ['class' => 'form-control', 'step' => '0.01', 'min' => '0', 'placeholder' => 'auto (50%)']) !!}</td>
                                <td>{!! Form::number('starting_offer_credit', $offerInput($offerStartingCredit), ['class' => 'form-control bfc-offer-display', 'id' => 'bfc_starting_credit', 'step' => '0.01', 'min' => '0', 'readonly' => 'readonly', 'tabindex' => '-1']) !!}</td>
                            </tr>
                            <tr>
                                <th class="bfc-offer-rowlabel">2. Counter offer <small class="text-muted" style="font-weight:400;">if they say no</small></th>
                                <td>{!! Form::number('second_offer_cash', $offerInput($offerSecondCash), ['class' => 'form-control', 'step' => '0.01', 'min' => '0', 'placeholder' => 'auto (75%)']) !!}</td>
                                <td>{!! Form::number('second_offer_credit', $offerInput($offerSecondCredit), ['class' => 'form-control bfc-offer-display', 'id' => 'bfc_second_credit', 'step' => '0.01', 'min' => '0', 'readonly' => 'readonly', 'tabindex' => '-1']) !!}</td>
                            </tr>
                            <tr class="bfc-final-row">
                                <th class="bfc-offer-rowlabel">3. Final price <small style="font-weight:600; color:#8a6d00;">most you can pay</small></th>
                                <td>
                                    {!! Form::number('final_offer_cash', $offerInput($offerFinalCash), ['class' => 'form-control bfc-final-edit', 'id' => 'bfc_final_cash', 'step' => '0.01', 'min' => '0', 'placeholder' => 'auto (95%)', 'data-auto' => $offerInput($offerFinalCash)]) !!}
                                    @if(!empty($calc) && $offerFinalCash !== null)
                                        <small class="bfc-calc-hint">Calculator: ${{ number_format((float) $offerFinalCash, 2) }} <span class="bfc-delta" id="bfc_final_cash_delta"></span></small>
                                    @endif
                                </td>
                                <td>
                                    {!! Form::number('final_offer_credit', $offerInput($offerFinalCredit), ['class' => 'form-control bfc-offer-display bfc-final-edit', 'id' => 'bfc_final_credit', 'step' => '0.01', 'min' => '0', 'readonly' => 'readonly', 'tabindex' => '-1', 'data-auto' => $offerInput($offerFinalCredit)]) !!}
                                    @if(!empty($calc) && $offerFinalCredit !== null)
                                        <small class="bfc-calc-hint">Calculator: ${{ number_format((float) $offerFinalCredit, 2) }} <span class="bfc-delta" id="bfc_final_credit_delta"></span></small>
                                    @endif
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    @php
                        $bfcCreditBonus = app(\App\Services\BuyOfferCalculatorService::class)->getRules()['credit_bonus_multiplier'];
                    @endphp
                    <div class="bfc-max-warning">
                        Do not pay more than <span id="bfc_max_warn_cash">${{ number_format((float) ($offerFinalCash ?? 0), 2) }}</span> cash or <span id="bfc_max_warn_credit">${{ number_format((float) ($offerFinalCredit ?? 0), 2) }}</span> in store credit. Paying more needs your store manager's approval.
                    </div>
                    @php
                        $scWant = max((float) ($input['screen_asking'] ?? 0), (float) (($input['screen_other_offer'] ?? '') === 'yes' ? ($input['screen_other_amount'] ?? 0) : 0));
                    @endphp
                    @if(!empty($calc) && $scWant > 0 && $offerFinalCash !== null)
                        @php
                            $scOtherAmt = ($input['screen_other_offer'] ?? '') === 'yes' ? (float) ($input['screen_other_amount'] ?? 0) : 0;
                            $scAsk = (float) ($input['screen_asking'] ?? 0);
                            $scCash = (float) $offerFinalCash;
                            $scCredit = (float) ($offerFinalCredit ?? 0);
                            $scWhat = [];
                            if ($scAsk > 0) { $scWhat[] = 'they want $' . number_format($scAsk, 0); }
                            if ($scOtherAmt > 0) { $scWhat[] = 'another offer of $' . number_format($scOtherAmt, 0) . (!empty($input['screen_other_where']) ? ' from ' . $input['screen_other_where'] : ''); }
                        @endphp
                        <div class="bfc-screen-compare {{ $scCash >= $scWant ? 'is-ok' : ($scCredit >= $scWant ? 'is-mid' : 'is-bad') }}">
                            Seller said: {{ implode(', ', $scWhat) }}.
                            @if($scCash >= $scWant)
                                Our max cash (${{ number_format($scCash, 2) }}) covers it. Still start at row 1.
                            @elseif($scCredit >= $scWant)
                                Our max cash is ${{ number_format($scCash, 2) }}, under their number. Store credit (${{ number_format($scCredit, 2) }}) beats it: offer credit.
                            @else
                                Our most is ${{ number_format($scCash, 2) }} cash / ${{ number_format($scCredit, 2) }} credit, under their number. Tell them now so nobody wastes more time.
                            @endif
                        </div>
                    @endif
                    @if(!empty($calc))
                        <div id="bfc_lines_changed_note" class="alert alert-warning" style="display:none; margin:8px 0;">
                            You changed the items, so the offers above were updated. Click <strong>Save and continue</strong> before you accept.
                        </div>
                    @endif
                    <p class="bfc-step-help">Store credit is always {{ rtrim(rtrim(number_format($bfcCreditBonus, 2), '0'), '.') }}x the cash offer.</p>
                    </div>
                    <div class="form-group">
                        <label>Notes <span class="text-muted">(optional: sealed items, rare finds, condition)</span></label>
                        {!! Form::textarea('notes', $input['notes'] ?? null, ['class' => 'form-control', 'rows' => 2]) !!}
                    </div>

                    <hr>
                    <div id="bfc_calc_error" class="alert alert-danger" style="display:none;"></div>
                    <div class="pos-action-row">
                        <span class="bfc-step-help" style="margin-right:auto; align-self:center; max-width:520px;">Next you'll enter what you paid and get the seller's signature.</span>
                        <button type="button" class="btn btn-default btn-lg" id="bfc_step1_draft_btn" style="border:2px solid #333; font-weight:700;"><i class="fa fa-save"></i> Save as draft</button>
                        <button type="submit" class="btn btn-primary btn-lg" id="bfc_save_continue_btn"><i class="fa fa-arrow-right"></i> <span id="bfc_save_continue_label">Save and continue</span></button>
                    </div>

                    </form>
                </div>
            </div>
        </div>
    </div>

    @if(!empty($calc))
        @php
            $summary = data_get($calc, 'collection_summary', []);
            $fc = data_get($summary, 'format_counts', []);
            $cb = data_get($summary, 'condition_buckets', []);
            $locName = '—';
            if (!empty($input['location_id'])) {
                $locName = $locations[$input['location_id']] ?? ('#' . $input['location_id']);
            }
        @endphp
        <div class="row">
            <div class="col-md-12">
                <div class="box box-success" id="bfc_calc_result">
                    <div class="box-header with-border"><h3 class="box-title">Your max offer</h3></div>
                    <div class="box-body">
                        <div class="bfc-max-summary">
                            <div><span>Max cash offer</span><strong>@format_currency(data_get($calc, 'final_offer_cash', 0))</strong></div>
                            <div class="bfc-max-credit"><span>Max store credit offer</span><strong>@format_currency(data_get($calc, 'final_offer_credit', 0))</strong></div>
                        </div>
                        @if($bfcBeta)
                            @php $bfcAdj = (float) data_get($calc, 'demand_bonus_cash', 0); @endphp
                            <p class="bfc-demand-bonus" style="margin:8px 0 0;">Speed adjustment: {{ $bfcAdj < 0 ? '−' : '+' }}${{ number_format(abs($bfcAdj), 2) }} cash value (Beta, included in the offers above)</p>
                        @endif

                        <details class="bfc-breakdown">
                        <summary>See item breakdown</summary>
                        <hr>
                        @php $calcLines = data_get($calc, 'lines', []); @endphp
                        @if(!empty($calcLines))
                            <h4>Per-item breakdown <small class="text-muted">(calculator value per line, at 100% — before the 50/75/95% offer steps)</small></h4>
                            <div class="table-responsive">
                                <table class="table table-condensed table-bordered">
                                    <thead>
                                        <tr>
                                            <th>Item type</th>
                                            <th>Title</th>
                                            <th>Grade</th>
                                            <th class="text-right">Qty</th>
                                            <th class="text-right">Line cash value</th>
                                            <th class="text-right">Line credit value</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($calcLines as $cl)
                                            <tr>
                                                <td>{{ $itemTypes[data_get($cl, 'item_type')] ?? data_get($cl, 'item_type') }}</td>
                                                <td>{{ data_get($cl, 'title') ?: '—' }}@if($bfcBeta) {!! $bfcDemandChip($cl) !!} @endif</td>
                                                <td>{{ data_get($cl, 'condition_grade') ?: '—' }}</td>
                                                <td class="text-right">{{ (float) data_get($cl, 'quantity', 0) + 0 }}</td>
                                                <td class="text-right">@format_currency(data_get($cl, 'line_cash_total', 0))</td>
                                                <td class="text-right">@format_currency(data_get($cl, 'line_credit_total', 0))</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                    <tfoot>
                                        <tr>
                                            <th colspan="4" class="text-right">Calculator total</th>
                                            <th class="text-right">@format_currency(data_get($calc, 'calculated_cash_total', 0))</th>
                                            <th class="text-right">@format_currency(data_get($calc, 'calculated_credit_total', 0))</th>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        @endif

                        <hr>
                        <h4>Collection buy <small class="text-muted">(from line items)</small></h4>
                        <div class="row">
                            <div class="col-md-6">
                                <table class="table table-condensed table-bordered">
                                    <thead><tr><th>Format</th><th class="text-right">Qty</th></tr></thead>
                                    <tbody>
                                        @if((float) data_get($fc, 'lp', 0) > 0)<tr><td>LPs / vinyl bulk &amp; individual</td><td class="text-right">{{ (float) data_get($fc, 'lp', 0) + 0 }}</td></tr>@endif
                                        @if((float) data_get($fc, 'rpm45', 0) > 0)<tr><td>45s</td><td class="text-right">{{ (float) data_get($fc, 'rpm45', 0) + 0 }}</td></tr>@endif
                                        @if((float) data_get($fc, 'cd', 0) > 0)<tr><td>CDs</td><td class="text-right">{{ (float) data_get($fc, 'cd', 0) + 0 }}</td></tr>@endif
                                        @if((float) data_get($fc, 'cassette', 0) > 0)<tr><td>Cassettes</td><td class="text-right">{{ (float) data_get($fc, 'cassette', 0) + 0 }}</td></tr>@endif
                                        @if((float) data_get($fc, 'dvd', 0) > 0)<tr><td>DVDs</td><td class="text-right">{{ (float) data_get($fc, 'dvd', 0) + 0 }}</td></tr>@endif
                                        @if((float) data_get($fc, 'bluray', 0) > 0)<tr><td>Blu-rays</td><td class="text-right">{{ (float) data_get($fc, 'bluray', 0) + 0 }}</td></tr>@endif
                                        @if((float) data_get($fc, 'other', 0) > 0)<tr><td>Other</td><td class="text-right">{{ (float) data_get($fc, 'other', 0) + 0 }}</td></tr>@endif
                                    </tbody>
                                </table>
                            </div>
                            <div class="col-md-6">
                                <table class="table table-condensed table-bordered">
                                    <thead><tr><th>Condition bucket</th><th class="text-right">Qty</th></tr></thead>
                                    <tbody>
                                        @if((float) data_get($cb, 'mint_nm', 0) > 0)<tr><td>Mint / Near Mint</td><td class="text-right">{{ (float) data_get($cb, 'mint_nm', 0) + 0 }}</td></tr>@endif
                                        @if((float) data_get($cb, 'vg_plus_vg', 0) > 0)<tr><td>VG+ / VG</td><td class="text-right">{{ (float) data_get($cb, 'vg_plus_vg', 0) + 0 }}</td></tr>@endif
                                        @if((float) data_get($cb, 'g_plus_below', 0) > 0)<tr><td>Good+ and below / other grades</td><td class="text-right">{{ (float) data_get($cb, 'g_plus_below', 0) + 0 }}</td></tr>@endif
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        </details>

                        <div class="row" style="margin-top:15px;">
                            <div class="col-md-12">
                                {!! Form::open(['url' => route('buy-from-customer.store'), 'method' => 'post', 'style' => 'display:inline-block;', 'id' => 'save_draft_buy_offer_form']) !!}
                                @foreach($input as $k => $v)
                                    @if($k === 'lines' && is_array($v))
                                        @foreach($v as $li => $line)
                                            @foreach($line as $lk => $lv)
                                                <input type="hidden" name="lines[{{$li}}][{{$lk}}]" value="{{ $lv }}">
                                            @endforeach
                                        @endforeach
                                    @elseif(!is_array($v))
                                        <input type="hidden" name="{{$k}}" value="{{ $v }}">
                                    @endif
                                @endforeach
                                {!! Form::close() !!}

                                {!! Form::open(['url' => route('buy-from-customer.accept'), 'method' => 'post', 'style' => 'display:inline-block; margin-left:6px;', 'id' => 'accept_buy_offer_form']) !!}
                                @foreach($input as $k => $v)
                                    @if($k === 'lines' && is_array($v))
                                        @foreach($v as $li => $line)
                                            @foreach($line as $lk => $lv)
                                                <input type="hidden" name="lines[{{$li}}][{{$lk}}]" value="{{ $lv }}">
                                            @endforeach
                                        @endforeach
                                    {{-- payment_method is chosen fresh on the accept step below, so
                                         don't carry the step-1 value in as a duplicate hidden field. --}}
                                    @elseif(!is_array($v) && $k !== 'payment_method')
                                        <input type="hidden" name="{{$k}}" value="{{ $v }}">
                                    @endif
                                @endforeach

                                <div class="well bfc-accept-well" style="margin-top:15px; max-width:920px;">
                                    <div class="form-group" style="background:#FFF8E1; border:1px solid #F0DC7A; border-radius:6px; padding:10px 14px;">
                                        <label style="margin:0; font-weight:600; color:#5A4410; cursor:pointer;">
                                            <input type="checkbox" name="is_donated" value="1" id="bfc_is_donated_checkbox" style="margin-right:8px;">
                                            Donated: the seller gave us the items for free and we paid $0
                                        </label>
                                    </div>
                                    {{-- Sarah 2026-07-09: capture the amount actually handed over
                                         (cash / store credit / Zelle-Venmo) in one blank field. This is
                                         the number that gets recorded — it overrides the suggestions above. --}}
                                    <h4 class="bfc-step"><span class="bfc-step-num">4</span> What did you pay?</h4>
                                    <div class="row">
                                        <div class="col-md-4">
                                            <div class="form-group">
                                                <label>Paid by</label>
                                                <select name="payment_method" id="bfc_accept_pm" class="form-control">
                                                    <option value="cash_in_store" @if($pmVal === 'cash_in_store') selected @endif>Cash (in store)</option>
                                                    <option value="store_credit" @if($pmVal === 'store_credit') selected @endif>Store credit</option>
                                                    <option value="zelle_venmo" @if($pmVal === 'zelle_venmo') selected @endif>Zelle / Venmo (Jon)</option>
                                                </select>
                                            </div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="form-group">
                                                <label>Final amount paid <span class="text-danger">*</span></label>
                                                <div class="input-group">
                                                    <span class="input-group-addon">$</span>
                                                    {!! Form::number('final_amount_paid', null, ['class' => 'form-control', 'id' => 'bfc_accept_final_amount', 'step' => '0.01', 'min' => '0', 'placeholder' => 'amount handed over']) !!}
                                                </div>
                                            </div>
                                        </div>
                                        @php
                                            try {
                                                if ($bfcBeta && $calc) {
                                                    // Beta: the system number includes the demand bonus. Same
                                                    // 95% / x credit math as the calculator's untouched final.
                                                    $bfcAutoCash = \App\Services\BuyOfferCalculatorService::roundOffer((float) data_get($calc, 'calculated_cash_total', 0) * 0.95);
                                                    $bfcPureAuto = [
                                                        'final_offer_cash' => $bfcAutoCash,
                                                        'final_offer_credit' => round($bfcAutoCash * (float) app(\App\Services\BuyOfferCalculatorService::class)->getRules()['credit_bonus_multiplier'], 2),
                                                    ];
                                                } else {
                                                    $bfcPureAuto = app(\App\Services\BuyOfferCalculatorService::class)->calculate($input['lines'] ?? [], []);
                                                }
                                            } catch (\Throwable $e) {
                                                $bfcPureAuto = null;
                                            }
                                            // ?as_cashier=1 lets a manager walk through the cashier flow (approval texts go to themselves).
                                            $bfcCanOverpay = \App\Http\Controllers\BuyFromCustomerController::canApproveOverpay(auth()->user()) && empty($input['as_cashier']) && !filter_var(request()->input('as_cashier'), FILTER_VALIDATE_BOOLEAN);
                                            $bfcCallWho = \App\Http\Controllers\BuyFromCustomerController::overpayContactName($input['location_id'] ?? null);
                                        @endphp
                                        <div class="col-md-4">
                                            <p class="help-block small" style="margin-top:24px;">
                                                Max offer: Cash <strong>${{ number_format((float) data_get($calc, 'final_offer_cash', 0), 2) }}</strong>
                                                · Store credit <strong>${{ number_format((float) data_get($calc, 'final_offer_credit', 0), 2) }}</strong>
                                            </p>
                                        </div>
                                    </div>
                                    <div id="bfc_overpay_alert" class="alert alert-danger" style="display:none; font-size:15px; font-weight:600;"
                                         data-auto-cash="{{ $bfcPureAuto ? number_format((float) $bfcPureAuto['final_offer_cash'], 2, '.', '') : '' }}"
                                         data-auto-credit="{{ $bfcPureAuto ? number_format((float) $bfcPureAuto['final_offer_credit'], 2, '.', '') : '' }}"
                                         data-can-overpay="{{ $bfcCanOverpay ? '1' : '0' }}"
                                         data-call-who="{{ $bfcCallWho }}"
                                         data-nudge="{{ \App\Http\Controllers\BuyFromCustomerController::flatRateNudge((array) ($input['lines'] ?? []), !empty($bfcBeta)) }}"></div>
                                    @if(!$bfcCanOverpay)
                                        <div id="bfc_overpay_approval" class="well well-sm" style="display:none; border-color:#d9534f;" data-force="{{ $errors->has('final_amount_paid') ? '1' : '0' }}">
                                            <strong>Text {{ $bfcCallWho }} for approval.</strong> Add photos of the collection so they can see it.
                                            <div style="margin-top:8px;">
                                                <input type="file" id="bfc_approval_photos" accept="image/*" multiple style="display:inline-block;">
                                                <button type="button" class="btn btn-warning" id="bfc_request_approval_btn" style="margin-top:6px;">Text {{ $bfcCallWho }} for approval</button>
                                            </div>
                                            <input type="hidden" name="overpay_request_id" id="bfc_overpay_request_id" value="">
                                            <div id="bfc_approval_status" style="margin-top:8px; font-weight:600;"></div>
                                            <div class="text-muted small" style="margin-top:10px;">If {{ $bfcCallWho }} or a manager is here, they can type their login instead:</div>
                                            <div class="row" style="margin-top:6px;">
                                                <div class="col-md-5"><input type="text" name="approver_username" class="form-control" placeholder="Their username" autocomplete="off"></div>
                                                <div class="col-md-5"><input type="password" name="approver_password" class="form-control" placeholder="Their password" autocomplete="new-password"></div>
                                            </div>
                                        </div>
                                    @endif
                                    <hr style="margin:6px 0 14px;">
                                    <div id="bfc_override_box" style="display:none;">
                                        <h4 class="bfc-step-sub" id="bfc_override_heading">You are paying a different amount than the max offer. Why?</h4>
                                        <div class="form-group">
                                            <span id="override_required_label" style="display:none;"></span>
                                            <textarea name="price_override_reason" class="form-control" rows="2" placeholder="Example: Luis approved it because it's a sealed box set">{{ $input['price_override_reason'] ?? '' }}</textarea>
                                        </div>
                                    </div>

                                    <h4 class="bfc-step"><span class="bfc-step-num">5</span> Seller checks both boxes and signs</h4>
                                    <div class="bfc-compliance-row">
                                        <label>
                                            <input type="checkbox" name="compliance_items_owned" value="1" class="bfc-compliance-cb"> Seller confirms the items are legally theirs and not stolen.
                                        </label>
                                    </div>
                                    <div class="bfc-compliance-row">
                                        <label>
                                            <input type="checkbox" name="compliance_sales_final" value="1" class="bfc-compliance-cb"> Seller acknowledges all sales are final.
                                        </label>
                                    </div>
                                    <p class="help-block">Seller signs below to acknowledge the statements above. <strong class="text-danger">Signature is required.</strong></p>
                                    <div class="form-group">
                                        <label>Signature <span class="text-danger">*</span></label>
                                        <div id="buy_signature_box" style="border:1px solid #ccc; background:#fafafa; display:inline-block;">
                                            <canvas id="buy_signature_canvas" width="700" height="180" style="max-width:100%; height:auto; touch-action:none;"></canvas>
                                        </div>
                                        <div style="margin-top:6px;">
                                            <button type="button" class="btn btn-default btn-sm" id="buy_signature_clear"><i class="fa fa-eraser"></i> Clear signature</button>
                                        </div>
                                        <input type="hidden" name="seller_signature_data" id="buy_signature_input" value="">
                                    </div>
                                    <div id="bfc_accept_error" class="alert alert-danger" style="display:none;"></div>
                                </div>

                                {!! Form::close() !!}

                                {!! Form::open(['url' => route('buy-from-customer.reject'), 'method' => 'post', 'style' => 'display:inline-block; margin-left:6px;', 'id' => 'reject_buy_offer_form']) !!}
                                @foreach($input as $k => $v)
                                    @if($k === 'lines' && is_array($v))
                                        @foreach($v as $li => $line)
                                            @foreach($line as $lk => $lv)
                                                <input type="hidden" name="lines[{{$li}}][{{$lk}}]" value="{{ $lv }}">
                                            @endforeach
                                        @endforeach
                                    @elseif(!is_array($v))
                                        <input type="hidden" name="{{$k}}" value="{{ $v }}">
                                    @endif
                                @endforeach
                                {!! Form::close() !!}

                                {{-- One action row; buttons submit their forms via the form= attribute. --}}
                                <div class="bfc-not-finished" style="margin-top:18px; margin-bottom:0;">
                                    Store credit goes on the customer's account <strong>only</strong> when you click <strong>Accept and finish buy</strong>. Save draft does not add any credit.
                                </div>
                                <div class="bfc-action-bar">
                                    <button type="submit" form="accept_buy_offer_form" class="btn bfc-btn bfc-btn-accept" id="accept_buy_offer_btn"><i class="fa fa-check"></i> Accept and finish buy</button>
                                    <button type="submit" form="save_draft_buy_offer_form" class="btn bfc-btn bfc-btn-draft"><i class="fa fa-save"></i> Save draft</button>
                                    <span class="bfc-action-spacer"></span>
                                    <input type="text" form="reject_buy_offer_form" name="rejection_reason" class="form-control bfc-reject-input" placeholder="Seller said no? Why?" required>
                                    <button type="submit" form="reject_buy_offer_form" class="btn bfc-btn bfc-btn-reject"><i class="fa fa-times"></i> No deal</button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @endif
</section>

@include('sale_pos.partials.customer_account_modal')
@include('help.partials.tour_button', ['tourSteps' => \App\Help\Catalog::tour('buy_from_customer')])
@endsection

@section('javascript')
<script>
    // Sarah 11/26: "leaving items with us" box: show the script to read the
    // customer, fill in their phone, and relabel the save button.
    $(function () {
        function bfcLeaveItemsSync() {
            var on = $('#bfc_quote_ready_text').is(':checked');
            var texted = $('#bfc_quote_already_texted').val() === '1';
            $('#bfc_leave_script').toggle(on);
            $('#bfc_save_continue_label').text(on && !texted ? (bfcReach().kind === 'email' ? 'Quote done, please email customer' : 'Quote done, please text customer') : 'Save and continue');
            var r = bfcReach();
            $('#bfc_leave_how').text(r.kind === 'email' ? 'email' : 'text');
            $('#bfc_leave_phone').text(r.to || 'the number you gave us');
            $('.bfc-leave-kind').text(r.kind === 'email' ? 'email' : 'number');
            $('#bfc_leave_who').text(r.to ? (r.to + (r.name ? ' (' + r.name + ')' : '')) : 'This person');
        }
        // Who the drop-off messages go to: a real phone, else their email
        // (Sarah 11/29). Mirrors BuyFromCustomerController::dropoffReach.
        window.bfcReach = function () {
            var walkin = $('#seller_mode').val() === 'phone';
            var ph = walkin ? $.trim($('input[name="seller_phone"]').val() || '') : '';
            var em = walkin ? $.trim($('input[name="seller_email"]').val() || '') : '';
            var name = walkin ? $.trim($('input[name="seller_first_name"]').val() || '') : '';
            if (!walkin) {
                var c = $.trim($('#bfc_seller_picked_text').text() || $('#bfc_seller_q').val() || '');
                var m = c.match(/\(?\d{3}\)?[\s.-]?\d{3}[\s.-]?\d{4}/);
                if (m) { ph = m[0]; }
                name = $.trim(c.split(' — ')[0] || '');
            }
            var d = ph.replace(/\D/g, '');
            if (d.length >= 10 && !/^0+1?$/.test(d)) return { kind: 'text', to: ph, name: name };
            if (/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(em)) return { kind: 'email', to: em, name: name };
            return { kind: 'text', to: '', name: name };
        };
        var bfcReach = window.bfcReach;
        $(document).on('change', '#bfc_quote_ready_text', bfcLeaveItemsSync);
        $(document).on('input change', 'input[name="seller_phone"], input[name="seller_email"], input[name="seller_first_name"], #bfc_seller_q, #seller_mode', bfcLeaveItemsSync);
        bfcLeaveItemsSync();

        // 11/28: one filler number was typed in for 7 different walk-ins, so a
        // stranger got their texts. If the typed phone already belongs to a
        // contact with another name, say so and make them confirm it.
        var bfcOwnerTimer = null, bfcOwnerSeq = 0;
        function bfcPhoneOwnerCheck() {
            clearTimeout(bfcOwnerTimer);
            var $w = $('#bfc_phone_owner_warn');
            var ph = $.trim($('input[name="seller_phone"]').val() || '');
            var d = ph.replace(/\D/g, '');
            var first = $.trim($('input[name="seller_first_name"]').val() || '').toLowerCase();
            if ($('#seller_mode').val() !== 'phone' || d.length < 10 || /^0+1?$/.test(d) || !first) { $w.hide(); $('#bfc_phone_owner_ok').prop('checked', false); return; }
            bfcOwnerTimer = setTimeout(function () {
                var seq = ++bfcOwnerSeq;
                $.getJSON(@json(url('/buy-from-customer/seller-lookup')), { q: d.slice(-10), owner_check: 1, offer_id: $('input[name="offer_id"]').first().val() || '' }).done(function (resp) {
                    if (seq !== bfcOwnerSeq) return;
                    var other = null;
                    $.each((resp && resp.results) || [], function (i, r) {
                        var nm = String(r.name || '');
                        if (nm && nm.toLowerCase().indexOf(first) === -1) { other = nm; return false; }
                    });
                    if (other) {
                        $('#bfc_phone_owner_text').text(ph + ' belongs to ' + other + ' in our system, not ' + $.trim($('input[name="seller_first_name"]').val()) + '. Texts to this number go to ' + other + '. Ask the customer for their own number, or take their email instead.');
                        $w.show();
                    } else { $w.hide(); $('#bfc_phone_owner_ok').prop('checked', false); }
                });
            }, 400);
        }
        $(document).on('input change', 'input[name="seller_phone"], input[name="seller_first_name"], #seller_mode', bfcPhoneOwnerCheck);

        // 11/30: the Pico browser kept suggesting one customer's number and it
        // got picked for 13 walk-ins. A number filled in by the browser (not
        // typed or pasted) is cleared so it has to be typed.
        $(document).on('input', 'input[name="seller_phone"]', function (e) {
            var t = e.originalEvent && e.originalEvent.inputType;
            if (e.originalEvent && (!t || t === 'insertReplacementText')) {
                $(this).val('');
                window.alert('Please type the seller\'s own phone number. Don\'t pick a suggested one.');
            }
        });
        bfcPhoneOwnerCheck();

        // Before any drop-off text/email goes out: who exactly gets it.
        window.bfcConfirmRecipient = function (what) {
            if ($('#bfc_phone_owner_warn').is(':visible') && !$('#bfc_phone_owner_ok').is(':checked')) {
                window.alert('This phone number belongs to someone else in our system. Check it with the customer (or use their email), then tick "I checked with the customer".');
                return false;
            }
            var r = bfcReach();
            if (!r.to) return true; // server says what's missing
            var who = r.name || 'the customer';
            return window.confirm((r.kind === 'email' ? 'This will email ' : 'This will text ') + r.to + ' ' + what + '.\n\nIs this ' + who + '\'s own ' + (r.kind === 'email' ? 'email' : 'phone number') + '? Read it back to them before you press OK.');
        };

        // Rough count -> suggested wait (associate can change it before sending).
        var bfcWaitTouched = false;
        $(document).on('change', '#bfc_dropoff_wait', function () { bfcWaitTouched = true; });
        $(document).on('input change', '#bfc_dropoff_count', function () {
            if (bfcWaitTouched) return;
            var n = parseInt($(this).val(), 10) || 0;
            $('#bfc_dropoff_wait').val(n >= 300 ? 'tomorrow' : n >= 100 ? '3-4h' : n >= 25 ? '1-2h' : '30m');
        });
        $(document).on('click', '#bfc_dropoff_send', function () {
            var $btn = $(this), $res = $('#bfc_dropoff_result');
            var n = parseInt($('#bfc_dropoff_count').val(), 10) || 0;
            if (n < 1) { $res.removeClass('is-ok').addClass('is-bad').text('Type a rough count of their items first.').show(); return; }
            if (!window.bfcConfirmRecipient('the wait time for their quote')) return;
            $btn.prop('disabled', true);
            var send = function () {
                if (window.bfcAutosaveCtl) window.bfcAutosaveCtl.pause(true);
                var data = $('#buy_offer_form').serialize() + '&dropoff_count=' + n + '&dropoff_wait=' + encodeURIComponent($('#bfc_dropoff_wait').val());
                $.ajax({ url: '{{ route('buy-from-customer.dropoff-text') }}', method: 'POST', dataType: 'json', data: data })
                    .done(function (r) {
                        if (r && r.offer_id) $('#bfc_offer_id').val(r.offer_id);
                        var ok = r && r.success;
                        $res.removeClass('is-ok is-bad').addClass(ok ? 'is-ok' : 'is-bad').text((r && r.msg) || 'Could not send.').show();
                        if (ok) { $('#bfc_dropoff_count, #bfc_dropoff_wait').prop('disabled', true); }
                        else if (!(r && /may still go through/.test(r.msg || ''))) { $btn.prop('disabled', false); }
                    })
                    .fail(function () {
                        $res.removeClass('is-ok').addClass('is-bad').text('Could not send. Check the seller name and phone, then try again.').show();
                        $btn.prop('disabled', false);
                    })
                    .always(function () { if (window.bfcAutosaveCtl) window.bfcAutosaveCtl.pause(false); });
            };
            // Let a running autosave finish first so both use the same draft.
            if (window.bfcAutosaveCtl) { window.bfcAutosaveCtl.idle().always(send); } else { send(); }
        });
    });

    (function () {
        // Website quote check: staff type the seller's quote number (Q1234)
        // and see what nivessa.com quoted, its expiry, and the items.
        var lookupUrl = @json(url('/sell-quotes/lookup'));
        var csrf = @json(csrf_token());
        var lastQuote = null;
        function esc(s) { return $('<div>').text(s == null ? '' : String(s)).html(); }
        function money(n) { return '$' + Number(n || 0).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
        function render(q) {
            var amt = q.large && q.estimate_low_cash != null
                ? money(q.estimate_low_cash) + '–' + money(q.cash) + ' cash (estimate)'
                : money(q.cash) + ' cash';
            if (q.credit != null) amt += ' or ' + money(q.credit) + ' credit';
            var flag = q.expired
                ? '<span class="bfc-q-flag bfc-q-bad">Expired ' + esc(q.expires_at) + '</span>'
                : '<span class="bfc-q-flag bfc-q-ok">Valid through ' + esc(q.expires_at || '—') + '</span>';
            if (q.status === 'in_buy') flag += '<span class="bfc-q-flag bfc-q-info">Buy already started</span>';
            var rows = q.lines.slice(0, 15).map(function (l) {
                return '<tr><td>' + esc(l.label) + '</td><td>x' + esc(+l.qty) + '</td><td>' + esc(l.grade || '') + '</td><td>' + (l.cash != null ? money(l.cash) : '') + '</td></tr>';
            }).join('');
            if (q.lines.length > 15) rows += '<tr><td colspan="4" class="text-muted">+ ' + (q.lines.length - 15) + ' more lines (open full quote)</td></tr>';
            var actions;
            if (q.buy_url) {
                actions = '<a class="btn btn-primary" href="' + esc(q.buy_url) + '">Open the buy already loaded from this quote</a>';
            } else {
                actions = '<button type="button" class="btn btn-success" id="bfc_quote_start"><i class="fa fa-download"></i> Load this quote into the form</button>';
            }
            actions += '<a class="btn btn-default" target="_blank" rel="noopener" href="' + esc(q.view_url) + '">Open full quote</a>';
            $('#bfc_quote_result').html(
                '<div class="bfc-quote-card' + (q.expired ? ' is-expired' : '') + '">'
                + '<div class="bfc-q-head">Quote ' + esc(q.number) + flag + '</div>'
                + '<div>' + esc(q.name) + ' · ' + esc(q.phone) + (q.email ? ' · ' + esc(q.email) : '') + (q.store ? ' · ' + esc(q.store) : '') + '</div>'
                + '<div class="bfc-q-amt">' + amt + '</div>'
                + '<div class="text-muted">' + esc(q.item_count) + ' item(s)' + (q.quoted_at ? ', quoted ' + esc(q.quoted_at) : '') + '. Loading fills in the seller and every quoted item. Then fix anything that doesn\'t match (grade, count, missing items) before paying.</div>'
                + (rows ? '<table>' + rows + '</table>' : '')
                + (q.notes ? '<div><strong>Seller notes:</strong> ' + esc(q.notes) + '</div>' : '')
                + '<div class="bfc-q-actions">' + actions + '</div>'
                + '</div>'
            ).show();
        }
        function lookup() {
            var num = $.trim($('#bfc_quote_number').val());
            if (!num) { $('#bfc_quote_number').focus(); return; }
            var $btn = $('#bfc_quote_lookup_btn').prop('disabled', true);
            $.ajax({ url: lookupUrl, data: { number: num }, dataType: 'json' })
                .done(function (q) { lastQuote = q; render(q); })
                .fail(function (xhr) {
                    lastQuote = null;
                    var msg = (xhr.responseJSON && xhr.responseJSON.error) || 'Could not look up that quote.';
                    $('#bfc_quote_result').html('<div class="bfc-quote-error">' + esc(msg) + '</div>').show();
                })
                .always(function () { $btn.prop('disabled', false); });
        }
        $(document).on('click', '#bfc_quote_lookup_btn', lookup);
        $(document).on('keydown', '#bfc_quote_number', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); lookup(); }
        });
        $(document).on('click', '#bfc_quote_start', function () {
            var q = lastQuote; if (!q) return;
            if (q.expired && !confirm('Quote ' + q.number + ' expired ' + q.expires_at + '. Load it anyway?')) return;
            $('<form method="POST">').attr('action', q.start_buy_url)
                .append($('<input type="hidden" name="_token">').val(csrf))
                .appendTo('body').trigger('submit');
        });
    })();
    (function () {
        function toggleSellerMode() {
            var mode = $('#seller_mode').val();
            // Sarah 2026-08-06: default is now the "Select New/Returning" prompt
            // (empty), so show NEITHER block until the cashier picks a mode —
            // don't fall through to the walk-in block on the empty value.
            $('.seller-contact-block').toggle(mode === 'contact');
            $('.seller-phone-block').toggle(mode === 'phone');
        }

        $(document).on('change', '#seller_mode', toggleSellerMode);

        // Sarah 2026-07-19: hard-gate the items + quote behind seller capture.
        // Until the seller is identified — an existing account picked, or a
        // walk-in's first name + phone entered — the item table, Add line,
        // negotiation offers, notes and the Save-quote button are all disabled.
        // Mirrors the server-side required_if rule in validateRequest, and uses
        // the same bfcSellerGate() check the submit handler does, so the client
        // and server agree on what "identified" means. "The contact is the asset."
        function bfcSellerReady() {
            return !bfcSellerGate();
        }
        function bfcApplyItemsGate() {
            var locked = !bfcSellerReady();
            $('#offer_lines_table :input')
                .add('#add_line_btn')
                .add('.bfc-offer-table :input')
                .add('#buy_offer_form textarea[name="notes"]')
                .add('#buy_offer_form button[type="submit"]')
                .prop('disabled', locked);
            $('#bfc_items_gate_hint').toggle(locked);
        }
        // Re-evaluate the gate on any seller-field change (plain inputs + the
        // mode dropdown fire input/change and delegate fine from document).
        $(document).on('input change',
            '#buy_offer_form input[name="seller_first_name"], #buy_offer_form input[name="seller_phone"], #buy_offer_form input[name="seller_email"], #seller_mode',
            bfcApplyItemsGate);
        // #contact_id is a select2 picker. Its select2:select event does NOT
        // reliably bubble to a delegated document handler in this build (an
        // earlier delegated binding left the items greyed), so bind DIRECTLY to
        // the element — the same pattern pos.js uses for #customer_id — plus a
        // delegated native `change` as a fallback in case select2 isn't
        // initialized. One of these fires whenever an account is picked, so the
        // gate re-runs and unlocks the items. (Sarah 2026-07-21)
        // Seller lookup by phone, email or name. Plain input + result list
        // (select2 here left a stacked dead copy you couldn't type into).
        // Picking a result sets the hidden #contact_id and swaps the input for
        // a "picked" chip with a Change button. Name-only hits are masked to
        // the phone's last 4 and need a verify confirm. (Sarah 2026-11-27)
        (function () {
            var $c = $('#contact_id'), $q = $('#bfc_seller_q'), $list = $('#bfc_seller_results');
            var $picked = $('#bfc_seller_picked'), $pickedText = $('#bfc_seller_picked_text');
            if (!$q.length) return;
            var url = @json(url('/buy-from-customer/seller-lookup')), timer = null, seq = 0, byId = {};
            function msg(t) { $list.html($('<div class="list-group-item text-muted"></div>').text(t)).show(); }
            function setContact(id, text) {
                $c.empty();
                if (id) $c.append($('<option></option>').attr('value', id).text(text));
                $c.val(id || '').trigger('change');
            }
            function showPicked(text) {
                $pickedText.text(text).attr('title', text);
                $q.hide(); $list.hide(); $picked.css('display', 'flex');
            }
            function showSearch() {
                $picked.hide(); $q.show();
            }
            // The hidden input only feeds the "we'll text you at ..." line, so
            // keep just the phone number in it, not name/email/account #.
            function phoneFrom(t) { var m = String(t || '').match(/\+?\d[\d\s().-]{6,}\d/); return m ? m[0] : ''; }
            if ($c.val()) { var pt = $.trim($c.find('option:selected').text()) || $q.val(); showPicked(pt); $q.val(phoneFrom(pt)).trigger('change'); }
            else if (/^none$/i.test($.trim($q.val()))) $q.val('');
            $('#bfc_seller_change_btn').on('click', function () {
                setContact('', '');
                $q.val('').trigger('change');
                showSearch();
                $q.trigger('focus');
            });
            $q.on('input', function () {
                var q = $.trim($q.val());
                if ($c.val()) setContact('', '');
                clearTimeout(timer);
                var digits = q.replace(/\D/g, '');
                var letters = /[a-z]/i.test(q);
                if (q.indexOf('@') === -1 && !letters && digits.length < 4) {
                    if (q.length) msg('Keep typing the phone number…'); else $list.hide();
                    return;
                }
                if (letters && q.length < 3) { msg('Keep typing…'); return; }
                timer = setTimeout(function () {
                    var my = ++seq;
                    $.getJSON(url, { q: q }).done(function (d) {
                        if (my !== seq) return;
                        var res = (d && d.results) || [];
                        if (!res.length) return msg(/[a-z]/i.test(q) && q.indexOf('@') === -1 ? 'Type their phone number, or their email with the @' : 'No account with that phone number or email');
                        $list.empty(); byId = {};
                        if (res.some(function (r) { return r.masked && r.verify; })) {
                            $('<div class="list-group-item text-muted small"></div>')
                                .text('Name matches: ask the seller for their phone number and check the last 4 digits.')
                                .appendTo($list);
                        }
                        res.forEach(function (r) {
                            byId[r.id] = r;
                            $('<a href="#" class="list-group-item"></a>').text(r.text).attr('data-id', r.id).appendTo($list);
                        });
                        $list.show();
                    }).fail(function () { if (my === seq) msg('Lookup failed, try again'); });
                }, 250);
            });
            $list.on('mousedown', 'a.list-group-item', function (e) {
                e.preventDefault();
                var $a = $(this), r = byId[$a.attr('data-id')] || { text: $a.text() };
                if (r.masked) {
                    var ok = r.verify
                        ? window.confirm('Verify with the seller: ask for their phone number.\n\nDoes it end in ' + r.verify + '?')
                        : window.confirm(r.name + ' has no phone on file. Are you sure this is the right person?');
                    if (!ok) return;
                }
                setContact($a.attr('data-id'), r.text);
                $q.val(r.masked ? '' : phoneFrom(r.text)).trigger('change');
                showPicked(r.name || r.text);
                $pickedText.attr('title', r.text);
            });
            $q.on('blur', function () { setTimeout(function () { $list.hide(); }, 150); });
            $q.on('keydown', function (e) {
                if (e.key === 'Enter') { e.preventDefault(); var $f = $list.find('a.list-group-item').first(); if ($list.is(':visible') && $f.length) $f.trigger('mousedown'); }
                if (e.key === 'Escape') $list.hide();
            });
        })();
        $('#contact_id').on('select2:select select2:unselect select2:clear change', bfcApplyItemsGate);
        $(document).on('change', '#contact_id', bfcApplyItemsGate);

        toggleSellerMode();
        bfcApplyItemsGate();

        // View account: load the selected contact's store credit, gift cards,
        // preorders and purchase history into the shared POS customer modal so
        // the cashier can check balances before quoting a store-credit offer.
        function loadCustomerAccount(contactId) {
            $('#customer_account_loading').show();
            $('#customer_account_content').hide();
            $('#customer_account_modal').modal('show');

            $.ajax({
                url: '/sells/pos/get-customer-account-info',
                type: 'GET',
                data: { contact_id: contactId },
                dataType: 'json',
                success: function (response) {
                    $('#customer_account_loading').hide();
                    if (!response || !response.success || !response.data) {
                        $('#customer_account_content').show();
                        toastr.error('Failed to load customer information.');
                        return;
                    }
                    var data = response.data;
                    var contact = data.contact;

                    $('#modal_customer_name').text(contact.name);
                    $('#modal_account_balance').text(__currency_trans_from_en(contact.balance || 0, true));
                    $('#modal_lifetime_purchases').text(__currency_trans_from_en(contact.lifetime_purchases || 0, true));
                    $('#modal_loyalty_points').text(contact.loyalty_points || 0);
                    $('#modal_loyalty_tier').text(contact.loyalty_tier || 'Bronze');
                    $('#modal_last_purchase_date').text(contact.last_purchase_date || 'Never');
                    $('#modal_total_gift_card_balance').text(__currency_trans_from_en(data.total_gift_card_balance || 0, true));
                    $('#modal_store_credit_contact_id').val(contact.id);
                    if (typeof window.loadCustomerCreditHistory === 'function') { window.loadCustomerCreditHistory(contact.id); }
                    $('#modal_store_credit_amount').val('');

                    var giftCardsHtml = '';
                    if (data.gift_cards && data.gift_cards.length > 0) {
                        data.gift_cards.forEach(function (card) {
                            giftCardsHtml += '<p><strong>Card:</strong> ' + card.card_number +
                                ' | <strong>Balance:</strong> ' + __currency_trans_from_en(card.balance, true);
                            if (card.expiry_date) {
                                giftCardsHtml += ' | <strong>Expires:</strong> ' + card.expiry_date;
                            }
                            giftCardsHtml += '</p>';
                        });
                    } else {
                        giftCardsHtml = '<p class="text-muted">No active gift cards</p>';
                    }
                    $('#modal_gift_cards_list').html(giftCardsHtml);

                    var preordersHtml = '';
                    var preorderCount = 0;
                    if (data.preorders && data.preorders.length > 0) {
                        preorderCount = data.preorders.length;
                        data.preorders.forEach(function (preorder) {
                            var productDisplay = preorder.product_name;
                            if (preorder.artist) {
                                productDisplay = preorder.artist + ' - ' + productDisplay;
                            }
                            preordersHtml += '<tr>' +
                                '<td>' + productDisplay + '</td>' +
                                '<td>' + (preorder.sub_sku || 'N/A') + '</td>' +
                                '<td>' + preorder.quantity + '</td>' +
                                '<td>' + preorder.order_date + '</td>' +
                                '<td>' + (preorder.expected_date || 'Not set') + '</td>' +
                                '</tr>';
                        });
                    } else {
                        preordersHtml = '<tr><td colspan="5" class="text-center text-muted">No pending preorders</td></tr>';
                    }
                    $('#modal_preorders_list').html(preordersHtml);
                    $('#modal_preorder_count').text('(' + preorderCount + ' preorder' + (preorderCount !== 1 ? 's' : '') + ')');

                    var totalPurchases = data.total_purchases_count || 0;
                    $('#modal_purchase_count').text('(' + totalPurchases + ' purchase' + (totalPurchases !== 1 ? 's' : '') + ')');

                    var purchasesHtml = '';
                    if (data.all_purchases && data.all_purchases.length > 0) {
                        data.all_purchases.forEach(function (purchase) {
                            var itemsText = purchase.item_count + ' item' + (purchase.item_count !== 1 ? 's' : '');
                            var viewLink = '<a href="/sells/' + purchase.id + '" target="_blank" class="btn btn-xs btn-info"><i class="fa fa-eye"></i> View</a>';
                            purchasesHtml += '<tr>' +
                                '<td><strong>' + purchase.invoice_no + '</strong></td>' +
                                '<td>' + purchase.date + '</td>' +
                                '<td>' + itemsText + '</td>' +
                                '<td>' + __currency_trans_from_en(purchase.total, true) + '</td>' +
                                '<td><span class="label label-' + (purchase.payment_status === 'paid' ? 'success' : purchase.payment_status === 'partial' ? 'warning' : 'danger') + '">' + purchase.payment_status + '</span></td>' +
                                '<td>' + viewLink + '</td>' +
                                '</tr>';
                        });
                    } else {
                        purchasesHtml = '<tr><td colspan="6" class="text-center text-muted">No purchases found</td></tr>';
                    }
                    $('#modal_all_purchases_list').html(purchasesHtml);

                    $('#customer_account_content').show();
                },
                error: function (xhr, status, error) {
                    $('#customer_account_loading').hide();
                    $('#customer_account_content').show();
                    toastr.error('Error loading customer information: ' + error);
                }
            });
        }

        $(document).on('click', '#bfc_view_account_btn', function (e) {
            e.preventDefault();
            var contactId = $('#contact_id').val();
            if (!contactId) {
                toastr.error('Select an existing contact first.');
                return;
            }
            loadCustomerAccount(contactId);
        });

        // Add store credit from inside the modal is handled by the shared
        // partial contact/partials/store_credit_js.blade.php (reason required).

        // Sarah 2026-05-06: auto-fill the per-row "Standard Multiplier" from the
        // Discogs median price (the value tier from Sarah's sheet). Condition is
        // already factored in separately by the calculator's gradeMultiplier, so
        // we don't double-apply it here. Cashier can type over the value and the
        // override sticks (we mark the cell as touched on input).
        function computeStdMult(price) {
            var p = parseFloat(price);
            if (!isFinite(p) || p <= 0) {
                return 0.10;
            }
            if (p < 5)    return 0.10;
            if (p < 10)   return 0.20;
            if (p < 15)   return 0.22;
            if (p < 20)   return 0.25;
            if (p < 30)   return 0.26;
            if (p < 375)  return 0.27;
            return 0.31;
        }

        function refreshStdMultForRow($row) {
            var $stdMult = $row.find('input[name$="[standard_multiplier]"]');
            if (!$stdMult.length) return;
            if ($stdMult.data('manual')) return;
            var price = $row.find('input[name$="[discogs_median_price]"]').val();
            $stdMult.val(computeStdMult(price).toFixed(2));
        }

        $(document).on('input change', '#offer_lines_table input[name$="[discogs_median_price]"]', function () {
            refreshStdMultForRow($(this).closest('tr'));
        });

        // If the cashier types directly into the multiplier, treat it as a
        // manual override and stop auto-recomputing for that row.
        $(document).on('input', '#offer_lines_table input[name$="[standard_multiplier]"]', function () {
            $(this).data('manual', true);
        });

        $(document).on('click', '#add_line_btn', function () {
            var $tbody = $('#offer_lines_table tbody');
            var $lastRow = $tbody.find('tr').last();
            // Inherit type / grade / standard multiplier from the row above so
            // a fresh row doesn't snap to whichever option is first in the
            // dropdown (which is alphabetical "Fair" — almost never right).
            var prevType = $lastRow.find('select[name$="[item_type]"]').val() || 'individual_vinyl';
            // Grade isn't copied from the row above: each row gets its type's
            // default (none for single records, VG for bulk, VG+ sealed).
            var prevStdMult = $lastRow.find('input[name$="[standard_multiplier]"]').val() || '0.10';
            var idx = $tbody.find('tr').length;
            var row = '<tr>'
                + '<td><select name="lines[' + idx + '][item_type]" class="form-control">@foreach($itemTypes as $k => $label)<option value="{{$k}}">{{ $label }}</option>@endforeach</select></td>'
                + '<td><div class="bfc-scan-wrap"><input type="text" class="form-control bfc-scan" placeholder="UPC or Discogs ID" title="Scan a UPC barcode, or type/paste a Discogs release ID or link" autocomplete="off"><label class="bfc-sealed-toggle"><input type="checkbox" class="bfc-sealed"> Sealed</label><div class="bfc-scan-info"></div></div><input type="hidden" name="lines[' + idx + '][upc]" class="bfc-upc"><input type="text" name="lines[' + idx + '][title]" class="form-control">' + (BFC_BETA ? '<select name="lines[' + idx + '][genre]" class="form-control bfc-genre" style="display:none;"></select>' : '') + '</td>'
                + '<td><select name="lines[' + idx + '][condition_grade]" class="form-control bfc-grade"><option value="">Pick grade</option>@foreach($grades as $g)<option value="{{$g}}">{{ $g }}</option>@endforeach</select></td>'
                + '<td><input type="number" step="0.01" min="0.01" name="lines[' + idx + '][quantity]" value="1" class="form-control"></td>'
                + '<td><input type="number" step="0.01" min="0" name="lines[' + idx + '][discogs_median_price]" class="form-control"><input type="hidden" name="lines[' + idx + '][standard_multiplier]" value="' + prevStdMult + '" class="bfc-std"><input type="text" name="lines[' + idx + '][discogs_link]" class="form-control bfc-link" placeholder="Release ID or URL"><a class="bfc-ebay-search" href="#" target="_blank" rel="noopener" style="display:none;">Search eBay sold items ↗</a><a class="bfc-ebay-howto" href="#bfc_ebay_help" style="display:none;">How?</a>' + (BFC_BETA ? '<div class="bfc-lastsold" style="display:none;"><small>Last sold on Discogs</small><input type="date" name="lines[' + idx + '][discogs_last_sold]" max="{{ date('Y-m-d') }}" class="form-control bfc-lastsold-date"><label class="bfc-lastsold-never"><input type="checkbox" name="lines[' + idx + '][discogs_never_sold]" value="1"> never sold</label></div>' : '') + '</td>'
                + '<td class="bfc-line-cell"><span class="bfc-line-value">$0.00</span><small class="bfc-line-formula"></small></td>'
                + '<td class="bfc-line-credit-cell"><span class="bfc-line-credit">$0.00</span></td>'
                + '<td><button type="button" class="btn btn-danger btn-xs remove-line"><i class="fa fa-times"></i></button></td>'
                + '</tr>';
            var $newRow = $($.parseHTML(row));
            $newRow.find('select[name$="[item_type]"]').val(prevType);
            $newRow.find('select[name$="[condition_grade]"]').val(bfcDefaultGrade(prevType));
            bfcFillGenres($newRow);
            $tbody.append($newRow);
            bfcTypeSearch($newRow);
            bfcApplyRowState($newRow);
            bfcRecalcAll();
        });

        $(document).on('click', '.remove-line', function () {
            if ($('#offer_lines_table tbody tr').length > 1) {
                $(this).closest('tr').remove();
                bfcRecalcAll();
            }
        });

        // Sarah 2026-07-05: individual-Discogs lines are priced as
        // Median × grade × standard multiplier, so a blank Discogs Median
        // flattens every grade to $0 — it looks like grade "does nothing".
        // Guard Calculate: if a filled-in individual line (has a title/discogs
        // link) is missing its median, highlight the cell and stop. Blank
        // default rows (no title) are ignored so the form still calculates normally.
        function bfcFlagMissingMedians() {
            var problems = 0;
            $('#offer_lines_table tbody tr').each(function () {
                var $row = $(this);
                if ($row.find('select[name$="[item_type]"]').val() !== 'individual_vinyl') {
                    return;
                }
                var qty = parseFloat($row.find('input[name$="[quantity]"]').val()) || 0;
                var title = ($row.find('input[name$="[title]"]').val() || '').trim();
                var discogsLink = ($row.find('input[name$="[discogs_link]"]').val() || '').trim();
                var $median = $row.find('input[name$="[discogs_median_price]"]');
                var median = parseFloat($median.val()) || 0;
                var inUse = qty > 0 && (title !== '' || discogsLink !== '');
                if (inUse && median <= 0) {
                    $median.addClass('bfc-median-missing');
                    problems++;
                } else {
                    $median.removeClass('bfc-median-missing');
                }
            });
            return problems;
        }

        // Clear a row's flag as soon as a median is typed in.
        $(document).on('input change', '#offer_lines_table input[name$="[discogs_median_price]"]', function () {
            if ((parseFloat($(this).val()) || 0) > 0) {
                $(this).removeClass('bfc-median-missing');
            }
        });

        // Sarah 2026-07-19: the seller must be identified before a quote can be
        // produced. Returning seller → pick an existing account; new / walk-in →
        // first name + phone at minimum. Mirrors the server-side required_if
        // gate in BuyFromCustomerController::validateRequest so the cashier gets
        // an instant, clear message instead of a round-trip.
        function bfcSellerGate() {
            var mode = $('#seller_mode').val();
            if (!mode) {
                return { field: '#seller_mode', msg: 'Select a seller type before getting a quote.' };
            }
            if (mode === 'contact') {
                if (!$('#contact_id').val()) {
                    return { field: '#bfc_seller_q', msg: 'Select the seller\'s existing account before getting a quote.' };
                }
                return null;
            }
            // New / walk-in
            if (!$.trim($('input[name="seller_first_name"]').val())) {
                return { field: 'input[name="seller_first_name"]', msg: 'Enter the seller\'s first name before getting a quote.' };
            }
            // Own 10-digit phone, or (no phone) an email. Sarah 11/30 pm.
            var bfcPhRaw = $.trim($('input[name="seller_phone"]').val());
            var bfcPh = bfcPhRaw.replace(/\D/g, '');
            var bfcEm = $.trim($('input[name="seller_email"]').val());
            if (bfcPhRaw !== '' && (bfcPh.length < 10 || /^0+1?$/.test(bfcPh))) {
                return { field: 'input[name="seller_phone"]', msg: 'Enter the seller\'s own full 10-digit phone number (or leave it blank and take their email).' };
            }
            if (bfcPhRaw === '' && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(bfcEm)) {
                return { field: 'input[name="seller_email"]', msg: 'Type the seller\'s own phone number, or their email if they don\'t have a phone.' };
            }
            return null;
        }

        // Sarah 11/30: the 3 "before you price it" questions.
        function bfcScreenUpdate() {
            var intent = $('input[name=screen_intent]:checked').val() || '';
            var other = $('input[name=screen_other_offer]:checked').val() || '';
            $('.bfc-screen-other').toggle(other === 'yes');
            $('#bfc_screen_curious').toggle(intent === 'curious');
            var num = function (v) { v = parseFloat(String(v || '').replace(/[$,\s]/g, '')); return isFinite(v) && v > 0 ? v : 0; };
            var want = Math.max(num($('#bfc_screen_asking').val()), other === 'yes' ? num($('input[name=screen_other_amount]').val()) : 0);
            $('#bfc_screen_number_amt').text('$' + Math.round(want).toLocaleString());
            $('#bfc_screen_number').toggle(want > 0 && intent !== 'curious');
            if (intent && other) { $('#bfc_screen').removeClass('bfc-screen-missing'); }
        }
        $(document).on('change input', '#bfc_screen input', bfcScreenUpdate);
        bfcScreenUpdate();
        function bfcScreenGate() {
            // Old drafts saved before these questions existed can still be re-quoted.
            if ($('#bfc_offer_id').val()) { return false; }
            return !$('input[name=screen_intent]:checked').length || !$('input[name=screen_other_offer]:checked').length;
        }

        $('#buy_offer_form').on('submit', function (e) {
            var sellerErr = bfcSellerGate();
            if (bfcScreenGate()) {
                e.preventDefault();
                $('#bfc_screen').addClass('bfc-screen-missing');
                $('#bfc_calc_error').html('<strong>Ask the seller the 3 questions in the blue box first</strong> (selling today? any other offers?).').show();
                $('html, body').animate({ scrollTop: $('#bfc_screen').offset().top - 120 }, 200);
                return false;
            }
            if (sellerErr) {
                e.preventDefault();
                $('#bfc_calc_error').html('<strong>' + sellerErr.msg + '</strong>').show();
                var $f = $(sellerErr.field);
                if ($f.length) {
                    $('html, body').animate({ scrollTop: $f.offset().top - 140 }, 200);
                    // select2-backed contact picker opens on .select2-open; a plain
                    // input just focuses.
                    if ($f.hasClass('select2') || $f.hasClass('select2-hidden-accessible')) { $f.select2('open'); } else { $f.trigger('focus'); }
                }
                return false;
            }
            if (bfcFlagMissingMedians() > 0) {
                e.preventDefault();
                $('#bfc_calc_error').html(
                    '<strong>Enter a Discogs Median Price for each highlighted line.</strong> ' +
                    'Individual Discogs items are priced as Median × grade × standard multiplier, so with a blank median ' +
                    'every grade calculates to $0 — the grade can\'t lower the offer until there\'s a median for it to scale.'
                ).show();
                var $first = $('#offer_lines_table .bfc-median-missing').first();
                if ($first.length) {
                    $('html, body').animate({ scrollTop: $first.offset().top - 140 }, 200);
                    $first.trigger('focus');
                }
                return false;
            }
            // Jon 2026-10-23: same checks as BuyFromCustomerController::validateLineSanity.
            var sanity = [];
            $('#offer_lines_table tbody tr').each(function (i) {
                var $row = $(this);
                var type = $row.find('select[name$="[item_type]"]').val();
                var qty = parseFloat($row.find('input[name$="[quantity]"]').val()) || 0;
                var val = parseFloat($row.find('input[name$="[discogs_median_price]"]').val()) || 0;
                var link = $.trim($row.find('input[name$="[discogs_link]"]').val() || '');
                if (val > {{ (int) \App\Services\BuyOfferCalculatorService::VALUE_TYPO }}) sanity.push('Line ' + (i + 1) + ': $' + val + ' is not a real price (a barcode or Discogs ID in the value box?).');
                if (type === 'individual_vinyl' && qty > {{ (int) \App\Services\BuyOfferCalculatorService::INDIVIDUAL_MAX_QTY }}) sanity.push('Line ' + (i + 1) + ': "1-9 items" vinyl is for up to {{ (int) \App\Services\BuyOfferCalculatorService::INDIVIDUAL_MAX_QTY }} records. Use a 10+ Bulk Vinyl type.');
                var title = $.trim($row.find('input[name$="[title]"]').val() || '');
                if (type === 'individual_vinyl' && qty > 0 && (title || link || val > 0) && !$row.find('select.bfc-grade').val()) sanity.push('Line ' + (i + 1) + ': pick the record\'s condition grade.');
                if (type === 'cd_10_plus' && qty > 0 && !$row.find('select.bfc-grade').val()) sanity.push('Line ' + (i + 1) + ': pick the CD\'s condition grade.');
                var tcfg = BFC_RULES.types[type] || {};
                if (bfcEbayLinkRequired(type + ' ' + ($row.find('select.bfc-genre').val() ? $row.find('select.bfc-genre option:selected').text().split(' › ')[0] : ''), tcfg, val) && qty > 0) {
                    if (!link) sanity.push('Line ' + (i + 1) + ': ' + (tcfg.ebay_link_always ? '"Other" items need the eBay sold link' : 'items worth more than ${{ (int) \App\Services\BuyOfferCalculatorService::EBAY_LINK_REQUIRED_OVER }} need an eBay link') + ' (paste the eBay page link).');
                    else if (!bfcIsEbayUrl(link)) sanity.push('Line ' + (i + 1) + ': that is not an eBay link. Paste a link from ebay.com.');
                }
                if (tcfg.min_value && qty > 0 && val < tcfg.min_value) sanity.push('Line ' + (i + 1) + ': "' + $row.find('select[name$="[item_type]"] option:selected').text() + '" is for items worth $' + tcfg.min_value + '+ on eBay. Use the regular line for cheaper ones.');
                if (type === 'individual_vinyl' && qty > 0 && val >= {{ (int) \App\Services\BuyOfferCalculatorService::LINK_REQUIRED_FROM }} && link === '') sanity.push('Line ' + (i + 1) + ': records with a median of ${{ (int) \App\Services\BuyOfferCalculatorService::LINK_REQUIRED_FROM }}+ need the Discogs link or release ID.');
            });
            if (sanity.length) {
                e.preventDefault();
                $('#bfc_calc_error').html('<strong>Fix these lines first:</strong><br>' + sanity.map(function (m) { return $('<span>').text(m).html(); }).join('<br>')).show();
                $('html, body').animate({ scrollTop: $('#bfc_calc_error').offset().top - 140 }, 200);
                return false;
            }
            // Leaving items + not texted yet: confirm who gets the "quote ready" message.
            if ($('#bfc_quote_ready_text').is(':checked') && $('#bfc_quote_already_texted').val() !== '1'
                && !window.bfcConfirmRecipient('that their quote is ready')) {
                e.preventDefault();
                return false;
            }
            $('#bfc_calc_error').hide();
        });

        // Sarah 2026-07-05: live per-line value + running total. Mirrors the
        // server's BuyOfferCalculatorService::calculate so what the cashier sees
        // while typing matches the numbers Calculate returns. Rules (modes, unit
        // rates, grade multipliers, value tiers) come straight from getRules() so
        // the two can't drift. Also drives the per-row enable/disable: median only
        // applies to individual/value-percent types, grade only to graded types.
        @php
            $bfcRulesRaw = app(\App\Services\BuyOfferCalculatorService::class)->getRules();
            $bfcRules = [
                'credit_bonus' => $bfcRulesRaw['credit_bonus_multiplier'],
                'grades' => $bfcRulesRaw['grade_multipliers'],
                'types' => [],
            ];
            foreach ($bfcRulesRaw['item_types'] as $bfcK => $bfcCfg) {
                $bfcRules['types'][$bfcK] = [
                    'mode' => $bfcCfg['mode'],
                    'unit_rate' => $bfcCfg['unit_rate'] ?? null,
                    'no_grading' => !empty($bfcCfg['no_grading']),
                    'default_grade' => app(\App\Services\BuyOfferCalculatorService::class)->defaultGradeFor($bfcK),
                    'value_tiers' => $bfcCfg['value_tiers'] ?? null,
                    'fixed_hv' => !empty($bfcCfg['fixed_hv']),
                    'speed_pay' => !empty($bfcCfg['speed_pay']),
                    'min_value' => $bfcCfg['min_value'] ?? null,
                    'ebay_link_always' => !empty($bfcCfg['ebay_link_always']),
                    // Jon 2026-12-10: vinyl / CD / cassette lines priced off a value -> Discogs median auto-fill.
                    'discogs_auto' => $bfcCfg['mode'] === 'individual_discogs' || (in_array($bfcCfg['mode'], ['value_percent'], true) && preg_match('/\\b(cds?|vinyl|cassettes?|lps?|records?)\\b/i', (string) $bfcCfg['label'])),
                ];
            }
        @endphp
        // Sarah 2026-10-08: item Type is searchable (type "sweat" to find Sweatshirt).
        // Jon 2026-10-25: grade too (genre: see bfcFillGenres).
        // Options that start with the search come first ("signed" -> Signed item,
        // not "Poster: signed / rare").
        function bfcStartsFirst(data) {
            var q = $.trim($('.select2-container--open .select2-search__field').val() || '').toLowerCase();
            if (!q) return data;
            var starts = function (d) { return (d.text || '').toLowerCase().indexOf(q) === 0 ? 0 : 1; };
            return data.map(function (d, i) { return [d, i]; })
                .sort(function (a, b) { return (starts(a[0]) - starts(b[0])) || (a[1] - b[1]); })
                .map(function (p) { return p[0]; });
        }
        function bfcTypeSearch($scope) {
            if (!$.fn.select2) return;
            $scope.find('select[name$="[item_type]"], select.bfc-grade').not('.select2-hidden-accessible').select2({ width: '100%', sorter: bfcStartsFirst });
        }
        $(function () { bfcTypeSearch($('#offer_lines_table')); });
        // Typing on a focused (closed) line dropdown opens it with those letters
        // already in its search box, so Tab + "sig" lands on Signed item.
        // Keys can keep landing here after it opens, so they add to the search.
        $(document).on('keydown', '#offer_lines_table .select2-selection', function (e) {
            if (e.ctrlKey || e.metaKey || e.altKey || !e.key) return;
            var $sel = $(this).closest('.select2-container').prev('select');
            if (!$sel.hasClass('select2-hidden-accessible') || $sel.prop('disabled')) return;
            var isOpen = $sel.data('select2') && $sel.data('select2').isOpen();
            var printable = e.key.length === 1 && (isOpen || e.key !== ' ');
            if (!printable && !(isOpen && e.key === 'Backspace')) return;
            e.preventDefault();
            if (!isOpen) $sel.select2('open');
            var $search = $('.select2-container--open .select2-search__field');
            var q = isOpen ? ($search.val() || '') : '';
            $search.val(e.key === 'Backspace' ? q.slice(0, -1) : q + e.key).trigger('input').trigger('focus');
        });
        var BFC_RULES = @json($bfcRules);
        var BFC_VALUE_CAP = {{ (int) \App\Services\BuyOfferCalculatorService::VALUE_CAP }};
        var BFC_SIGNED_PAY = {!! json_encode(array_map(function ($k) { return \App\Services\BuyOfferCalculatorService::signedPayFor($k); }, array_combine(array_keys(\App\Services\BuyOfferCalculatorService::SIGNED_TYPES), array_keys(\App\Services\BuyOfferCalculatorService::SIGNED_TYPES)))) !!};
        // Signed item line: priced by the signed copy's value, no speed /
        // last-sold adjustments.
        function bfcIsSigned($row) {
            return BFC_SIGNED_PAY.hasOwnProperty($row.find('select[name$="[item_type]"]').val() || '');
        }
        var BFC_BETA = @json((bool) $bfcBeta);
        var BFC_GENRES = @json((object) $bfcGenres);
        var BFC_DEMAND_URL = @json(route('buy-from-customer.beta.demand'));
        var BFC_MARGINS = @json($bfcMargins);
        var BFC_RARE_PAY = @json(\App\Services\BuyOfferCalculatorService::RARE_SPEED_PAY);
        var BFC_SPEED_NAMES = { slow: 'slow seller', normal: 'normal speed', fast: 'fast seller', super_fast: 'super-fast seller' };
        // Until the server says how fast the category sells, price at the
        // lowest (slow) rate so the screen never shows more than Save will pay
        // (Sarah 2026-12-03: screen said $78 for framed art, saved $66).
        function bfcRareSpeed($row) {
            return $row.attr('data-super-fast') === '1' ? 'super_fast' : ($row.attr('data-tier') || 'slow');
        }
        // eBay-value line: fraction of the eBay value we pay. The server's
        // margin for the line's category once known, else the normal margin.
        // Mirrors BuyMarginSettings::payFraction: items worth hv_min+ pay at
        // most hv_pay% (hv_fast_pay% when the category is a super-fast seller).
        function bfcPayPct($row) {
            var p = parseFloat($row.attr('data-pay-pct'));
            if (!(isFinite(p) && p > 0)) {
                var m = Math.max(parseFloat(BFC_MARGINS.floor) || 0, parseFloat(BFC_MARGINS.normal) || 65);
                p = (100 - m) / 100;
            }
            var value = parseFloat($row.find('input[name$="[discogs_median_price]"]').val()) || 0;
            var tcfg = BFC_RULES.types[$row.find('select[name$="[item_type]"]').val()] || {};
            // "- rare" lines: pay by the category's speed (RARE_SPEED_PAY).
            if (tcfg.speed_pay) return BFC_RARE_PAY[bfcRareSpeed($row)] || BFC_RARE_PAY.normal;
            if (value >= (parseFloat(BFC_MARGINS.hv_min) || 20) || tcfg.fixed_hv) {
                p = $row.attr('data-super-fast') === '1'
                    ? (parseFloat(BFC_MARGINS.hv_fast_pay) || 25) / 100
                    : Math.min(p, (parseFloat(BFC_MARGINS.hv_pay) || 20) / 100);
            }
            return p;
        }
        // Beta: the genre dropdown under a line's title offers only the genres
        // its item type covers; keep the pick if the new type still has it.
        function bfcFillGenres($row) {
            var $g = $row.find('select.bfc-genre');
            if (!$g.length) return;
            var keep = $g.val() || '';
            var type = $row.find('select[name$="[item_type]"]').val();
            var isEbay = type === 'ebay_value';
            var choices = BFC_GENRES[type] || {};
            var keys = Object.keys(choices).sort(function (a, b) { return choices[a].localeCompare(choices[b]); });
            if ($g.hasClass('select2-hidden-accessible')) $g.select2('destroy');
            $g.empty().append($('<option>').val('').text(isEbay ? 'Category (sets the margin)' : 'Genre (optional)'));
            keys.forEach(function (k) { $g.append($('<option>').val(k).text(choices[k])); });
            $g.val(keys.indexOf(keep) >= 0 ? keep : '').toggle(keys.length > 0);
            if (keys.length && $.fn.select2) $g.select2({ width: '100%' });
        }
        $(function () {
            $('#offer_lines_table tbody tr').each(function () {
                var $g = $(this).find('select.bfc-genre');
                if ($g.length && $g.find('option').length > 1 && $.fn.select2) $g.select2({ width: '100%' });
            });
        });
        // Beta: ask the server for this line's bonus as soon as its type, genre
        // or title changes (same numbers Save and continue will use).
        var bfcDemandSeq = 0;
        function bfcPreviewDemand($row) {
            if (!BFC_BETA) return;
            var type = $row.find('select[name$="[item_type]"]').val() || '';
            var title = ($row.find('input[name$="[title]"]').val() || '').trim();
            var genre = $row.find('select.bfc-genre').val() || '';
            var loc = $('#location_id').val() || '';
            $row.find('.bfc-demand-chip').remove();
            $row.removeAttr('data-demand-mult').removeAttr('data-pay-pct').removeAttr('data-tier').removeAttr('data-super-fast');
            var lastSold = $row.find('input.bfc-lastsold-date').val() || '';
            var neverSold = $row.find('.bfc-lastsold-never input').is(':checked') ? '1' : '';
            var median = $row.find('input[name$="[discogs_median_price]"]').val() || '';
            if (bfcIsSigned($row)) { bfcRecalcAll(); return; }
            if (!type || !loc || (type === 'individual_vinyl' && !title && !genre && !lastSold && !neverSold)) { bfcRecalcAll(); return; }
            var seq = ++bfcDemandSeq;
            $row.data('demand-seq', seq);
            // The whole buy's quantity of this type + genre (overstock counts the lot).
            var incoming = 0;
            $('#offer_lines_table tbody tr').each(function () {
                var $r = $(this);
                if ($r.find('select[name$="[item_type]"]').val() === type && ($r.find('select.bfc-genre').val() || '') === genre) {
                    incoming += parseFloat($r.find('input[name$="[quantity]"]').val()) || 0;
                }
            });
            $.getJSON(BFC_DEMAND_URL, { location_id: loc, item_type: type, title: title, genre: genre, incoming_quantity: incoming, discogs_median_price: median, discogs_last_sold: lastSold, discogs_never_sold: neverSold }).done(function (d) {
                if ($row.data('demand-seq') !== seq || !d) return;
                if (d.level === 'margin') {
                    var m = parseFloat(d.margin) || 65;
                    $row.attr('data-pay-pct', (100 - m) / 100).attr('data-super-fast', d.super_fast ? '1' : '0').attr('data-tier', d.tier || 'normal');
                    if ((BFC_RULES.types[type] || {}).speed_pay) {
                        var sp = bfcRareSpeed($row);
                        $row.find('.bfc-line-cell').append($('<span>').addClass('bfc-demand-chip bfc-demand-margin')
                            .text(BFC_SPEED_NAMES[sp].charAt(0).toUpperCase() + BFC_SPEED_NAMES[sp].slice(1) + ': pay ' + Math.round(BFC_RARE_PAY[sp] * 100) + '% of eBay' + (d.reason ? ' · ' + d.reason : '')));
                        bfcRecalcAll();
                        return;
                    }
                    var hvMin = parseFloat(BFC_MARGINS.hv_min) || 20;
                    var hvNote = ' · $' + hvMin + '+ items: pay ' + (d.super_fast ? (BFC_MARGINS.hv_fast_pay + '% (super-fast boost)') : (BFC_MARGINS.hv_pay + '% max'));
                    $row.find('.bfc-line-cell').append($('<span>').addClass('bfc-demand-chip bfc-demand-margin')
                        .text('Margin ' + Math.round(m) + '% · pay ' + Math.round(100 - m) + '% of eBay' + hvNote + ' · ' + (d.reason || 'pick a category to price by its sales speed')));
                    bfcRecalcAll();
                    return;
                }
                var mult = parseFloat(d.multiplier) || 1;
                var names = { hot: 'Hot', warm: 'Warm', cool: 'Overstocked', cold: 'Way overstocked', lot: 'Big lot', recent: 'Sold recently', stale: 'Old Discogs sales' };
                // Same bounds as the calculator: 25% (huge lot) to +50%.
                mult = Math.max(0.25, Math.min(1.5, mult));
                var lvl = names[d.level] ? d.level : 'normal';
                $row.attr('data-demand-mult', mult);
                if (d.reason) {
                    var pct = Math.round((mult - 1) * 100);
                    var label = lvl === 'normal' ? 'No change' : (pct < 0 ? names[lvl] + ' −' + Math.abs(pct) + '%' : (pct > 0 ? names[lvl] + ' +' + pct + '%' : names[lvl] + ' (sells fast)'));
                    $row.find('.bfc-line-cell').append($('<span>').addClass('bfc-demand-chip bfc-demand-' + lvl).text(label + ': ' + d.reason));
                }
                bfcRecalcAll();
            }).fail(function () {
                if ($row.data('demand-seq') !== seq) return;
                $row.find('.bfc-line-cell').append($('<span>').addClass('bfc-demand-chip bfc-demand-cool')
                    .text("Couldn't check sales speed. Priced low for now; Save and continue shows the real number."));
                bfcRecalcAll();
            });
        }
        var BFC_HAS_CALC = @json(!empty($calc));
        // The negotiation ladder auto-fills from the live total at 50 / 75 / 95%
        // (credit at ×credit_bonus), mirroring the server. We only drive it live
        // BEFORE the first save — after a save the server owns those values and the
        // override tracking further down manages the Final row. A field the cashier
        // has typed into is left alone; blanking it re-enables auto-fill.
        var BFC_LADDER = [
            ['starting_offer_cash', 'cash', 0.50], ['starting_offer_credit', 'credit', 0.50],
            ['second_offer_cash', 'cash', 0.75], ['second_offer_credit', 'credit', 0.75],
            ['final_offer_cash', 'cash', 0.95], ['final_offer_credit', 'credit', 0.95]
        ];
        // Same as BuyOfferCalculatorService::roundOffer: whole dollars, $1 minimum.
        function bfcRoundOffer(x) { return x > 0 ? Math.max(1, Math.round(x)) : 0; }
        function bfcPopulateLadder(cashTotal) {
            var bonus = parseFloat(BFC_RULES.credit_bonus) || 1;
            BFC_LADDER.forEach(function (f) {
                var $inp = $('#buy_offer_form').find('[name="' + f[0] + '"]');
                if (!$inp.length || $inp.data('manual')) return;
                var cash = bfcRoundOffer(cashTotal * f[2]);
                var val = cashTotal > 0 ? (f[1] === 'credit' ? Math.round(cash * bonus * 100) / 100 : cash).toFixed(2) : '';
                $inp.val(val).attr('data-auto', val);
            });
        }

        function bfcGradeMult(type, grade) {
            var t = BFC_RULES.types[type];
            if (!t || t.no_grading) return 1.0;
            var g = BFC_RULES.grades[grade || bfcDefaultGrade(type)];
            // No grade picked on a single record: $0 until the cashier picks one.
            return (g === undefined || g === null) ? 0 : g;
        }
        // Same as BuyOfferCalculatorService::defaultGradeFor.
        function bfcDefaultGrade(type) {
            var t = BFC_RULES.types[type];
            return (t && t.default_grade) ? t.default_grade : '';
        }
        // A grade the cashier picked stays; otherwise switching the type
        // resets it to the new type's default.
        $(document).on('change', '#offer_lines_table select.bfc-grade', function (e) {
            if (e.originalEvent) $(this).data('manual', true);
        });
        $(document).on('select2:select', '#offer_lines_table select.bfc-grade', function () { $(this).data('manual', true); });
        $(document).on('change', '#offer_lines_table select[name$="[item_type]"]', function () {
            var $g = $(this).closest('tr').find('select.bfc-grade');
            if (!$g.data('manual')) $g.val(bfcDefaultGrade($(this).val())).trigger('change');
        });
        function bfcPercentForValue(v, tiers) {
            v = parseFloat(v) || 0;
            tiers = tiers || [];
            for (var i = 0; i < tiers.length; i++) {
                var u = tiers[i].under;
                if (u === null || u === undefined || v < parseFloat(u)) {
                    return parseFloat(tiers[i].percent) || 0;
                }
            }
            return 0;
        }
        function bfcMoney(n) { n = Math.round(n * 100) / 100; return '$' + n.toFixed(2); }
        function bfcLineValue($row) {
            var type = $row.find('select[name$="[item_type]"]').val();
            var t = BFC_RULES.types[type];
            if (!t) return 0;
            var qty = parseFloat($row.find('input[name$="[quantity]"]').val()) || 0;
            if (qty <= 0) return 0;
            var gm = bfcGradeMult(type, $row.find('select[name$="[condition_grade]"]').val());
            var median = parseFloat($row.find('input[name$="[discogs_median_price]"]').val()) || 0;
            // Priced on at most BFC_VALUE_CAP per item (BuyOfferCalculatorService::VALUE_CAP).
            median = Math.min(median, BFC_VALUE_CAP);
            var line = 0;
            if (t.mode === 'signed_value') {
                line = qty * median * (BFC_SIGNED_PAY[type] || 0.2);
            } else if (t.mode === 'individual_discogs') {
                line = qty * median * gm * computeStdMult(median);
            } else if (t.mode === 'value_percent') {
                line = qty * median * bfcPercentForValue(median, t.value_tiers) * gm;
            } else if (t.mode === 'ebay_margin') {
                line = qty * median * bfcPayPct($row);
            } else {
                line = qty * (parseFloat(t.unit_rate) || 0) * gm;
            }
            line = Math.round(line * 100) / 100;
            // Beta: the server's demand bonus for this row (set after Save and continue).
            var dm = parseFloat($row.attr('data-demand-mult'));
            if (isFinite(dm) && dm > 0 && dm !== 1) { line = Math.round(line * dm * 100) / 100; }
            return line;
        }
        function bfcLineFormula($row) {
            var type = $row.find('select[name$="[item_type]"]').val();
            var t = BFC_RULES.types[type];
            if (!t) return '';
            var qty = parseFloat($row.find('input[name$="[quantity]"]').val()) || 0;
            if (qty <= 0) return '';
            var median = Math.min(parseFloat($row.find('input[name$="[discogs_median_price]"]').val()) || 0, BFC_VALUE_CAP);
            var gm = bfcGradeMult(type, $row.find('select[name$="[condition_grade]"]').val());
            if (t.mode === 'signed_value') {
                if (median <= 0) return '';
                return qty + ' × ' + median + ' × ' + Math.round((BFC_SIGNED_PAY[type] || 0.2) * 100) + '% (signed)';
            }
            if (t.mode === 'individual_discogs') {
                if (median <= 0) return '';
                var f = median + ' × ' + gm + ' × ' + computeStdMult(median).toFixed(2);
                return qty !== 1 ? (qty + ' × (' + f + ')') : f;
            }
            if (t.mode === 'ebay_margin') {
                if (median <= 0) return '';
                return qty + ' × ' + median + ' × ' + Math.round(bfcPayPct($row) * 100) + '%';
            }
            if (t.mode === 'value_percent') {
                if (median <= 0) return '';
                return qty + ' × ' + median + ' × ' + Math.round(bfcPercentForValue(median, t.value_tiers) * 100) + '%' + (t.no_grading ? '' : ' × ' + gm);
            }
            return qty + ' × ' + (parseFloat(t.unit_rate) || 0).toFixed(2) + (t.no_grading ? '' : ' × ' + gm);
        }
        // eBay-value lines: an eBay link (any, sold filter or not) is required only
        // above ${{ (int) \App\Services\BuyOfferCalculatorService::EBAY_LINK_REQUIRED_OVER }} and not for records / cassettes (mirrors
        // BuyOfferCalculatorService::requiresEbaySoldLink / isEbayUrl).
        function bfcNeedsEbaySold(t) { return t.mode === 'ebay_margin' || t.mode === 'value_percent'; }
        function bfcEbayLinkRequired(type, t, val) {
            if (t.ebay_link_always) return true;
            return bfcNeedsEbaySold(t) && !/^cd_|vinyl|record|cassette|\b7"|45 ?rpm/i.test((type || '') + ' ' + (t.label || '')) && val > {{ (int) \App\Services\BuyOfferCalculatorService::EBAY_LINK_REQUIRED_OVER }};
        }
        function bfcIsEbayUrl(u) {
            u = $.trim(u || '');
            var m = (/^https?:\/\//i.test(u) ? u : 'https://' + u).match(/^https?:\/\/([^\/?#:]+)/i);
            return !!m && /(^|\.)ebay\.[a-z.]+$|^ebay\.us$/i.test(m[1]);
        }
        function bfcEbaySearchHref($row) {
            var q = $.trim($row.find('input[name$="[title]"]').val() || '');
            return 'https://www.ebay.com/sch/i.html?_nkw=' + encodeURIComponent(q) + '&LH_Sold=1&LH_Complete=1';
        }
        $(document).on('click', '#offer_lines_table a.bfc-ebay-howto', function (e) {
            e.preventDefault();
            var $h = $('#bfc_ebay_help').show().prop('open', true);
            $('html, body').animate({ scrollTop: $h.offset().top - 90 }, 200);
        });
        $(document).on('input', '#offer_lines_table input[name$="[title]"]', function () {
            var $row = $(this).closest('tr');
            $row.find('a.bfc-ebay-search').attr('href', bfcEbaySearchHref($row));
        });
        // Signed lines: "Look up eBay value" = current signed Buy It Now listings
        // on eBay -> suggested value (SignedValueLookupService). Staff can overwrite.
        var BFC_SIGNED_URL = @json(route('buy-from-customer.signed-ebay-value'));
        function bfcSignedLookupUi($row, t) {
            var $cell = $row.find('input[name$="[discogs_median_price]"]').closest('td');
            var $box = $cell.find('.bfc-signed-lookup');
            if (t.mode !== 'signed_value') { $box.remove(); return; }
            if ($box.length) return;
            $box = $('<div class="bfc-signed-lookup"><button type="button" class="btn btn-xs btn-info bfc-signed-btn"><i class="fa fa-search"></i> Look up eBay value</button><div class="bfc-signed-out"></div></div>');
            $cell.append($box);
        }
        function bfcEsc(s) { return $('<div>').text(s == null ? '' : String(s)).html(); }
        $(document).on('click', '#offer_lines_table .bfc-signed-btn', function () {
            var $btn = $(this), $row = $btn.closest('tr'), $out = $row.find('.bfc-signed-out');
            var title = $.trim($row.find('input[name$="[title]"]').val() || '');
            if (!title) { $out.html('<small class="text-danger">Type the artist and title first.</small>'); return; }
            $btn.prop('disabled', true);
            $out.html('<small class="text-muted">Checking eBay…</small>');
            $.getJSON(BFC_SIGNED_URL, { title: title, item_type: $row.find('select[name$="[item_type]"]').val() || '' }).done(function (d) {
                var h = '';
                if (d.bible) {
                    h += '<small class="bfc-signed-bible">Genre Bible: ' + bfcEsc(d.bible.name) + ' (' + bfcEsc(d.bible.genre) + ')</small><br>';
                } else {
                    h += '<small class="text-muted">Artist not in the Genre Bible</small><br>';
                }
                if (d.ok) {
                    h += '<small>eBay asking ~<b>$' + Math.round(d.median) + '</b> (' + d.count + ' signed listings, $' + Math.round(d.low) + '–$' + Math.round(d.high) + ')<br>'
                        + '→ suggested value <b>$' + d.suggested + '</b> (' + d.pct + '% of asking) '
                        + '<a href="#" class="bfc-signed-use" data-v="' + d.suggested + '">use</a></small>';
                } else {
                    h += '<small class="text-warning">' + bfcEsc(d.msg || 'No result.') + '</small>';
                }
                if (d.listings && d.listings.length) {
                    h += '<details class="bfc-signed-list"><summary><small>listings</small></summary>';
                    $.each(d.listings, function (_, it) {
                        h += '<small><a href="' + bfcEsc(it.url) + '" target="_blank" rel="noopener">$' + Math.round(it.price) + ' · ' + bfcEsc(it.title) + '</a></small><br>';
                    });
                    h += '</details>';
                }
                if (d.search_url) h += '<small><a href="' + bfcEsc(d.search_url) + '" target="_blank" rel="noopener">check sold prices on eBay ↗</a></small>';
                $out.html(h);
                var $m = $row.find('input[name$="[discogs_median_price]"]');
                if (d.ok && !$.trim($m.val())) { $m.val(d.suggested).trigger('input').trigger('change'); }
            }).fail(function () {
                $out.html('<small class="text-danger">eBay lookup failed. Use eBay by hand.</small>');
            }).always(function () { $btn.prop('disabled', false); });
        });
        $(document).on('click', '#offer_lines_table .bfc-signed-use', function (e) {
            e.preventDefault();
            $(this).closest('tr').find('input[name$="[discogs_median_price]"]').val($(this).data('v')).trigger('input').trigger('change');
        });
        $(document).on('input', '#offer_lines_table input[name$="[title]"]', function () {
            $(this).closest('tr').find('.bfc-signed-out').empty();
        });
        // Jon 2026-12-10: vinyl / CD / cassette lines: a Discogs release ID or link
        // in the link box fills the median box from Discogs (sales-based VG+ price;
        // the grade multiplier still does condition). Never overwrites a number
        // staff typed; a box it filled itself refreshes when the release changes.
        var BFC_DGM_URL = @json(route('buy-from-customer.discogs-median'));
        function bfcReleaseId(v) {
            v = $.trim(v || '');
            if (!v || /\/master\//i.test(v)) return 0;
            var m = v.match(/\/release\/(\d+)/i) || v.match(/^\[?r?(\d+)\]?$/i);
            return m ? parseInt(m[1], 10) : 0;
        }
        function bfcDiscogsMedian($row, force) {
            var t = BFC_RULES.types[$row.find('select[name$="[item_type]"]').val()] || {};
            var $m = $row.find('input[name$="[discogs_median_price]"]');
            var $cell = $m.closest('td');
            var $out = $cell.find('.bfc-dgm');
            var rid = t.discogs_auto ? bfcReleaseId($row.find('input[name$="[discogs_link]"]').val()) : 0;
            if (!rid) { $out.remove(); return; }
            var grade = $row.find('select.bfc-grade').val() || '';
            var key = rid + '|' + grade;
            if (!force && $row.data('dgmKey') === key) return;
            $row.data('dgmKey', key);
            if (!$out.length) { $out = $('<div class="bfc-dgm"></div>'); $m.after($out); }
            $out.html('<small class="text-muted"><i class="fa fa-spinner fa-spin"></i> Getting the Discogs median…</small>');
            $.getJSON(BFC_DGM_URL, { release_id: rid, grade: grade, item_type: $row.find('select[name$="[item_type]"]').val() || '' }).done(function (d) {
                if ($row.data('dgmKey') !== key) return; // release / grade changed meanwhile
                if (!d.ok) {
                    $out.html('<small class="text-warning">' + bfcEsc(d.msg || 'No Discogs price.') + ' <a href="#" class="bfc-dgm-retry">retry</a></small>');
                    return;
                }
                var typed = $.trim($m.val()) !== '' && !$m.data('dgmAuto');
                var h = '<small>Discogs ' + (d.source === 'lowest' ? 'cheapest copy' : 'median') + ' <b>$' + d.median.toFixed(2) + '</b>';
                if (d.grade_price && d.grade) h += ' · ' + bfcEsc(d.grade.replace(/^.*\(|\)$/g, '')) + ' copies ~$' + d.grade_price.toFixed(2);
                if (d.for_sale !== null && d.for_sale !== undefined) h += ' · ' + d.for_sale + ' for sale' + (d.lowest ? ' from $' + d.lowest.toFixed(2) : '');
                h += ' <a href="' + bfcEsc(d.url) + '" target="_blank" rel="noopener">↗</a>';
                if (typed && parseFloat($m.val()) !== d.median) h += ' <a href="#" class="bfc-dgm-use" data-v="' + d.median + '">use</a>';
                $out.html(h + '</small>');
                if (!typed) {
                    $m.val(d.median.toFixed(2)).data('dgmAuto', true).trigger('input').trigger('change');
                }
            }).fail(function () {
                if ($row.data('dgmKey') !== key) return;
                $out.html('<small class="text-danger">Discogs lookup failed. <a href="#" class="bfc-dgm-retry">retry</a> or type the median.</small>');
            });
        }
        var bfcDgmTimer = {};
        $(document).on('input change', '#offer_lines_table input[name$="[discogs_link]"], #offer_lines_table select[name$="[item_type]"], #offer_lines_table select.bfc-grade', function () {
            var $row = $(this).closest('tr'), idx = $row.index();
            clearTimeout(bfcDgmTimer[idx]);
            bfcDgmTimer[idx] = setTimeout(function () { bfcDiscogsMedian($row, false); }, 500);
        });
        // Staff typing in the median box: it's theirs now, never auto-replaced.
        $(document).on('input', '#offer_lines_table input[name$="[discogs_median_price]"]', function (e) {
            if (!e.isTrigger) $(this).data('dgmAuto', false);
        });
        $(document).on('click', '#offer_lines_table .bfc-dgm-use', function (e) {
            e.preventDefault();
            $(this).closest('tr').find('input[name$="[discogs_median_price]"]').val(parseFloat($(this).data('v')).toFixed(2)).data('dgmAuto', true).trigger('input').trigger('change');
            $(this).remove();
        });
        $(document).on('click', '#offer_lines_table .bfc-dgm-retry', function (e) {
            e.preventDefault();
            bfcDiscogsMedian($(this).closest('tr'), true);
        });
        // Draft reopened with a release already on a line but no median yet: fill it.
        $(function () {
            $('#offer_lines_table tbody tr').each(function () {
                var $r = $(this);
                if ($.trim($r.find('input[name$="[discogs_median_price]"]').val() || '') === '') bfcDiscogsMedian($r, false);
            });
        });
        function bfcApplyRowState($row) {
            var type = $row.find('select[name$="[item_type]"]').val();
            var t = BFC_RULES.types[type] || {};
            var ebay = bfcNeedsEbaySold(t);
            // The link box only where a link means something: Discogs records and eBay lines.
            $row.find('input[name$="[discogs_link]"]').attr('placeholder', ebay ? (t.ebay_link_always ? 'eBay sold link (required)' : 'eBay link (required over ${{ (int) \App\Services\BuyOfferCalculatorService::EBAY_LINK_REQUIRED_OVER }})') : 'Discogs release ID or URL')
                .toggle(ebay || t.mode === 'individual_discogs' || !!$.trim($row.find('input[name$="[discogs_link]"]').val()));
            $row.find('a.bfc-ebay-search').attr('href', bfcEbaySearchHref($row)).toggle(ebay);
            $row.find('a.bfc-ebay-howto').toggle(ebay);
            bfcSignedLookupUi($row, t);
            $('#bfc_ebay_help').toggle($('#offer_lines_table a.bfc-ebay-howto').filter(function () { return this.style.display !== 'none'; }).length > 0);
            var usesValue = (t.mode === 'individual_discogs' || t.mode === 'value_percent' || t.mode === 'ebay_margin' || t.mode === 'signed_value');
            var $median = $row.find('input[name$="[discogs_median_price]"]');
            $median.prop('disabled', !usesValue).toggleClass('bfc-cell-off', !usesValue);
            $median.attr('placeholder', usesValue ? (t.mode === 'signed_value' ? 'signed value $' : (t.mode === 'ebay_margin' ? (t.fixed_hv ? 'sold value $' : 'eBay sold $') : (t.mode === 'value_percent' ? 'value $' : 'median $'))) : 'n/a');
            if (!usesValue) { $median.removeClass('bfc-median-missing'); }
            var $grade = $row.find('select[name$="[condition_grade]"]');
            $grade.prop('disabled', !!t.no_grading).toggleClass('bfc-cell-off', !!t.no_grading);
            // Bulk lots don't need a title; grey it out (readonly keeps an old draft's text).
            var bulk = /bulk/i.test($row.find('select[name$="[item_type]"] option:selected').text());
            $row.find('input[name$="[title]"]').prop('readonly', bulk).toggleClass('bfc-cell-off', bulk).attr('placeholder', bulk ? 'not needed for bulk' : '');
        }
        function bfcRecalcAll() {
            var cashTotal = 0;
            $('#offer_lines_table tbody tr').each(function () {
                var $row = $(this);
                var v = bfcLineValue($row);
                // Jon 11/23: a filled-in line with no grade is $0 until graded; say so.
                var type = $row.find('select[name$="[item_type]"]').val();
                var tcfg = BFC_RULES.types[type];
                var grade = $row.find('select.bfc-grade').val() || bfcDefaultGrade(type);
                var inUse = $.trim($row.find('input[name$="[title]"]').val() || '') !== ''
                    || (parseFloat($row.find('input[name$="[discogs_median_price]"]').val()) || 0) > 0
                    || $.trim($row.find('input[name$="[discogs_link]"]').val() || '') !== '';
                var needsGrade = inUse && tcfg && !tcfg.no_grading && (BFC_RULES.grades[grade] === undefined || BFC_RULES.grades[grade] === null);
                $row.find('.bfc-line-value').text(needsGrade ? 'Select grade for price' : bfcMoney(v)).toggleClass('bfc-needs-grade', !!needsGrade);
                // Jon 2026-11-10: store credit value = cash value x credit bonus (1.5x).
                $row.find('.bfc-line-credit').text(needsGrade ? '—' : bfcMoney(Math.round(v * (parseFloat(BFC_RULES.credit_bonus) || 1.5) * 100) / 100));
                $row.find('.bfc-line-formula').text(bfcLineFormula($row));
                cashTotal += v;
            });
            cashTotal = Math.round(cashTotal * 100) / 100;
            $('#bfc_running_total').text(bfcMoney(cashTotal));
            $('#bfc_running_final').text(bfcMoney(bfcRoundOffer(cashTotal * 0.95)));
            $('#bfc_max_warn_cash').text(bfcMoney(bfcRoundOffer(cashTotal * 0.95)));
            $('#bfc_max_warn_credit').text(bfcMoney(Math.round(bfcRoundOffer(cashTotal * 0.95) * {{ (float) app(\App\Services\BuyOfferCalculatorService::class)->getRules()['credit_bonus_multiplier'] }} * 100) / 100));
            $('#bfc_running_credit').text(bfcMoney(Math.round(bfcRoundOffer(cashTotal * 0.95) * {{ (float) app(\App\Services\BuyOfferCalculatorService::class)->getRules()['credit_bonus_multiplier'] }} * 100) / 100));
            if (!BFC_HAS_CALC) {
                bfcPopulateLadder(cashTotal);
            } else if (bfcLinesChanged()) {
                // Sarah 11/24: after Save and continue, adding a line updated the
                // Max line but left the 3 offer rows on the old total. Follow the
                // live total once the items change (a typed offer stays put) and
                // ask for another Save and continue before Accept / Save draft,
                // since those still carry the saved items.
                bfcPopulateLadder(cashTotal);
                $('#buy_offer_form [name="final_offer_cash"], #buy_offer_form [name="final_offer_credit"]').trigger('bfc:auto-changed');
                $('#bfc_lines_changed_note').show();
            } else {
                $('#bfc_lines_changed_note').hide();
            }
        }
        // Items as saved by the last Save and continue (set once lines are built).
        var BFC_SAVED_LINES = null;
        function bfcLinesSnapshot() {
            // Blank rows (a fresh "+ Add line") don't count until something is typed.
            return $('#offer_lines_table tbody tr').map(function () {
                var $r = $(this);
                var inUse = $.trim($r.find('input[name$="[title]"]').val() || '') !== ''
                    || $.trim($r.find('input[name$="[discogs_median_price]"]').val() || '') !== ''
                    || $.trim($r.find('input[name$="[discogs_link]"]').val() || '') !== '';
                if (!inUse) return null;
                return $r.find('input[name^="lines["], select[name^="lines["]').filter(function () {
                    return this.type !== 'checkbox' || this.checked;
                }).map(function () { return this.name.replace(/^lines\[\d+\]/, '') + '=' + $.trim($(this).val() || ''); }).get().join('&');
            }).get().join('|');
        }
        function bfcLinesChanged() {
            return typeof BFC_SAVED_LINES === 'string' && bfcLinesSnapshot() !== BFC_SAVED_LINES;
        }

        // Beta: a row's demand bonus belongs to the type + title it was priced
        // for. Changing either drops it until the next Save and continue.
        $(document).on('input change', '#offer_lines_table input[name$="[title]"], #offer_lines_table select[name$="[item_type]"], #offer_lines_table select.bfc-genre', function () {
            var $row = $(this).closest('tr');
            if ($row.attr('data-demand-mult') === undefined) return;
            $row.removeAttr('data-demand-mult');
            $row.find('.bfc-demand-chip').remove();
        });
        if (BFC_BETA) {
            $(document).on('change', '#offer_lines_table select[name$="[item_type]"]', function () {
                var $row = $(this).closest('tr');
                bfcFillGenres($row);
                bfcPreviewDemand($row);
            });
            $(document).on('change', '#offer_lines_table select.bfc-genre, #offer_lines_table input[name$="[title]"]', function () {
                bfcPreviewDemand($(this).closest('tr'));
            });
            // Last sold on Discogs: shown on single records at the threshold
            // median+ (Settings -> Buy Margins), re-priced when it changes.
            var BFC_LS_MIN = {{ (float) ($bfcMargins['ls_min_median'] ?? 20) }};
            function bfcToggleLastSold($row) {
                var on = $row.find('select[name$="[item_type]"]').val() === 'individual_vinyl'
                    && (parseFloat($row.find('input[name$="[discogs_median_price]"]').val()) || 0) >= BFC_LS_MIN;
                $row.find('.bfc-lastsold').toggle(on);
                if (!on) { $row.find('input.bfc-lastsold-date').val(''); $row.find('.bfc-lastsold-never input').prop('checked', false); }
            }
            $(function () { $('#offer_lines_table tbody tr').each(function () { bfcToggleLastSold($(this)); }); });
            $(document).on('input change', '#offer_lines_table input[name$="[discogs_median_price]"], #offer_lines_table select[name$="[item_type]"]', function () {
                bfcToggleLastSold($(this).closest('tr'));
            });
            $(document).on('change', '#offer_lines_table input.bfc-lastsold-date, #offer_lines_table .bfc-lastsold-never input', function () {
                var $row = $(this).closest('tr');
                if ($(this).is(':checkbox') && $(this).is(':checked')) $row.find('input.bfc-lastsold-date').val('');
                if ($(this).hasClass('bfc-lastsold-date') && $(this).val()) $row.find('.bfc-lastsold-never input').prop('checked', false);
                bfcPreviewDemand($row);
            });
            $(document).on('change', '#offer_lines_table input[name$="[discogs_median_price]"]', function () {
                var $row = $(this).closest('tr');
                if ($row.find('input.bfc-lastsold-date').val() || $row.find('.bfc-lastsold-never input').is(':checked')) bfcPreviewDemand($row);
            });
            // A quantity change can tip a lot into overstock: re-check every
            // line of the same type + genre (the cut counts the whole lot).
            $(document).on('change', '#offer_lines_table input[name$="[quantity]"]', function () {
                var $row = $(this).closest('tr');
                var type = $row.find('select[name$="[item_type]"]').val();
                var genre = $row.find('select.bfc-genre').val() || '';
                if (type === 'individual_vinyl' || type === 'ebay_value') return;
                $('#offer_lines_table tbody tr').each(function () {
                    var $r = $(this);
                    if ($r.find('select[name$="[item_type]"]').val() === type && ($r.find('select.bfc-genre').val() || '') === genre) {
                        bfcPreviewDemand($r);
                    }
                });
            });
            // Demand is per store: re-check every line that has something in it.
            $(document).on('change', '#location_id', function () {
                $('#offer_lines_table tbody tr').each(function () {
                    var $row = $(this);
                    if ($row.attr('data-demand-mult') !== undefined || $row.find('select.bfc-genre').val() || $row.find('select[name$="[item_type]"]').val() !== 'individual_vinyl') {
                        bfcPreviewDemand($row);
                    }
                });
            });
        }
        $(document).on('input change', '#offer_lines_table input', bfcRecalcAll);
        $(document).on('change', '#offer_lines_table select', function () {
            bfcApplyRowState($(this).closest('tr'));
            bfcRecalcAll();
        });

        // Pre-save: a ladder field the cashier edits is marked manual so the
        // auto-fill leaves it alone; blanking it clears the flag so it snaps back
        // to the suggestion on the next recalc.
        $(document).on('input', '#buy_offer_form input[name$="_offer_cash"], #buy_offer_form input[name$="_offer_credit"]', function () {
            $(this).data('manual', $(this).val() !== '');
            if (!BFC_HAS_CALC) bfcRecalcAll();
        });

        // Credit is read-only and always mirrors its paired Cash figure at
        // credit_bonus_multiplier × cash (BuyOfferCalculatorService derives it
        // the same way server-side, ignoring any submitted credit value — see
        // BuyFromCustomerController::saveOffer). Previously a cashier negotiating
        // a Cash figure — the normal case, especially AFTER Calculate when
        // bfcPopulateLadder above no longer runs — left the paired Credit figure
        // stuck at its old value, so the store-credit offer quietly stopped
        // being 1.5x cash. This keeps the on-screen number honest at every tier,
        // not just the untouched default. Doesn't touch data-auto — the Final
        // row's override-highlight below still needs that to hold the original
        // calculator suggestion.
        var BFC_CASH_CREDIT_PAIRS = {
            'starting_offer_cash': 'starting_offer_credit',
            'second_offer_cash': 'second_offer_credit',
            'final_offer_cash': 'final_offer_credit'
        };
        function bfcSyncCreditFromCash($cashInput) {
            var creditName = BFC_CASH_CREDIT_PAIRS[$cashInput.attr('name')];
            if (!creditName) return;
            var $credit = $('#buy_offer_form').find('[name="' + creditName + '"]');
            if (!$credit.length) return;
            var cash = parseFloat($cashInput.val());
            var bonus = parseFloat(BFC_RULES.credit_bonus) || 1;
            var val = isFinite(cash) ? (Math.round(cash * bonus * 100) / 100).toFixed(2) : '';
            $credit.val(val).trigger('change');
        }
        $(document).on('input change', '#buy_offer_form input[name="starting_offer_cash"], #buy_offer_form input[name="second_offer_cash"], #buy_offer_form input[name="final_offer_cash"]', function () {
            bfcSyncCreditFromCash($(this));
        });

        $('#offer_lines_table tbody tr').each(function () { bfcApplyRowState($(this)); });
        if (BFC_HAS_CALC) BFC_SAVED_LINES = bfcLinesSnapshot();
        bfcRecalcAll();

        // Sarah 2026-07-05: background autosave. Persists seller name / phone /
        // email + whatever items are entered to a Draft (visible in History) even
        // if the cashier never clicks Save & continue — the contact is the asset.
        // Debounced; reuses offer_id so it's one draft per quote, not one per
        // keystroke. The server skips Contact creation on this path (a half-typed
        // phone would spawn junk) and swallows errors. A final flush fires on
        // tab-hide / close via sendBeacon.
        (function bfcAutosave() {
            var $form = $('#buy_offer_form');
            if (!$form.length) return;
            var url = '{{ route('buy-from-customer.autosave') }}';
            var timer = null, inFlight = false, pending = false, submitting = false, xhr = null;

            function hasContent() {
                // Returning seller: an existing account selected is enough on its
                // own to save a draft (matches the server's autosaveHasContent).
                if ($('#seller_mode').val() === 'contact' && ($form.find('[name="contact_id"]').val() || '').toString().trim() !== '') {
                    return true;
                }
                var seller = ['seller_first_name', 'seller_last_name', 'seller_name', 'seller_phone', 'seller_email'].some(function (n) {
                    return ($form.find('[name="' + n + '"]').val() || '').trim() !== '';
                });
                if (seller) return true;
                var line = false;
                $('#offer_lines_table tbody tr').each(function () {
                    var $r = $(this);
                    if (($r.find('input[name$="[title]"]').val() || '').trim() !== '') line = true;
                    if (($r.find('input[name$="[discogs_link]"]').val() || '').trim() !== '') line = true;
                    if (($r.find('input[name$="[discogs_median_price]"]').val() || '').trim() !== '') line = true;
                });
                return line;
            }

            var paused = false;
            // Drop-off text saves the draft itself; hold autosave meanwhile so
            // the two can't each make a draft.
            window.bfcAutosaveCtl = {
                pause: function (p) { paused = p; if (!p && pending) { pending = false; doSave(); } },
                idle: function () { return (inFlight && xhr) ? xhr : $.Deferred().resolve().promise(); }
            };

            function doSave() {
                if (submitting) return;
                if (paused) { pending = true; return; }
                if (!hasContent()) return;
                if (inFlight) { pending = true; return; }
                inFlight = true;
                xhr = $.ajax({ url: url, method: 'POST', dataType: 'json', data: $form.serialize() })
                    .done(function (resp) {
                        if (resp && resp.offer_id) { $('#bfc_offer_id').val(resp.offer_id); }
                    })
                    .always(function () {
                        inFlight = false;
                        if (pending) { pending = false; doSave(); }
                    });
            }

            function schedule() { clearTimeout(timer); timer = setTimeout(doSave, 1200); }

            $form.on('input change', 'input, select, textarea', schedule);
            // Once the cashier intentionally submits ANY buy form (Calculate on
            // #buy_offer_form, or the separate Save-draft / Accept / Reject forms),
            // stop autosaving entirely. Otherwise the unload path below fires a
            // sendBeacon autosave AS the page navigates away on submit — and when
            // the async autosave hasn't returned an offer_id yet, that beacon POSTs
            // with an empty offer_id and spawns a SECOND draft alongside the one the
            // submitted form creates. That's the "2 drafts per buy" bug. Guard both
            // the debounced save and the unload beacon on this flag; a genuine tab
            // close (submitting stays false) still flushes as intended.
            // Scoped to the buy forms by action (Calculate/Save/Accept/Reject all
            // POST to a buy-from-customer.* route) so an unrelated AJAX form in the
            // layout can't permanently kill autosave for the page.
            // Two more ways the Calculate form made a second draft (Quenton
            // 2026-10-22, BFC 1187/1188): a double click posted it twice, and
            // submitting while an autosave was still in flight posted it with
            // an empty offer_id before the autosave's new id came back. So
            // submit Calculate once, and if an autosave is mid-request, wait
            // for it to fill offer_id and then submit.
            $(document).on('submit', 'form', function (e) {
                var action = ($(this).attr('action') || '');
                if (action.indexOf('buy-from-customer') === -1 && this.id !== 'buy_offer_form') return;
                if (e.isDefaultPrevented()) return;
                if (this.id === 'buy_offer_form') {
                    if (submitting) { e.preventDefault(); return false; }
                    if (inFlight && xhr) {
                        e.preventDefault();
                        submitting = true;
                        clearTimeout(timer);
                        var formEl = this;
                        xhr.always(function () { formEl.submit(); });
                        return false;
                    }
                }
                submitting = true;
                clearTimeout(timer);
            });

            // Final flush when the tab is hidden / closed — sendBeacon survives unload.
            function flushBeacon() {
                if (submitting || window.bfcDraftLeaving) return;
                if (!hasContent() || !navigator.sendBeacon) return;
                try {
                    var blob = new Blob([$form.serialize()], { type: 'application/x-www-form-urlencoded' });
                    navigator.sendBeacon(url, blob);
                } catch (e) {}
            }
            document.addEventListener('visibilitychange', function () {
                if (document.visibilityState === 'hidden') flushBeacon();
            });
            window.addEventListener('pagehide', flushBeacon);
            // Back button restores this page from cache with submitting still
            // true, which would leave Calculate dead. Re-arm it.
            window.addEventListener('pageshow', function (ev) { if (ev.persisted) submitting = false; });
        })();

        @if(!empty($calc))
        // Sarah 2026-08-06: after "Save quote & continue" the page reloads with the
        // calculated offer + accept/reject step rendered below the fold. Scroll the
        // cashier straight down to it so the newly-revealed content is in view
        // instead of leaving them looking at the (now-quoted) setup form up top.
        (function scrollToCalcResult() {
            var el = document.getElementById('bfc_calc_result');
            if (!el) return;
            // Defer a tick so layout (select2, budget bars, images) has settled and
            // the offset is accurate.
            setTimeout(function () {
                var top = $(el).offset().top - 70;
                $('html, body').animate({ scrollTop: top }, 350);
            }, 150);
        })();

        // Sarah 2026-05-19: the offer fields live inside the Calculate form, but
        // Save / Accept / Reject are separate forms whose offer values come from
        // hidden inputs emitted server-side (last Calculate's $input). If the
        // cashier types into an offer field AFTER Calculate, that typed value
        // would be lost when they click Accept. So at submit time, sync the live
        // offer field values into matching hidden inputs in the submitting form.
        var BFC_OFFER_FIELDS = [
            'starting_offer_cash', 'starting_offer_credit',
            'second_offer_cash', 'second_offer_credit',
            'final_offer_cash', 'final_offer_credit',
        ];
        function syncOffersIntoForm($form) {
            BFC_OFFER_FIELDS.forEach(function (name) {
                var live = $('#buy_offer_form').find('[name="' + name + '"]').val();
                if (live === undefined) return;
                var $h = $form.find('input[name="' + name + '"]').not(':visible');
                if ($h.length) {
                    $h.val(live);
                } else {
                    $form.append('<input type="hidden" name="' + name + '" value="' + $('<div>').text(live).html() + '">');
                }
            });
        }
        $('form').each(function () {
            var $form = $(this);
            if ($form.attr('id') === 'buy_offer_form') return;
            $form.on('submit', function () { syncOffersIntoForm($form); });
        });

        // Sarah 2026-05-20: side-by-side calc reference under each editable Final
        // input ("Calculator: $X.XX  (+$5.00)") so the cashier can always see both
        // their actual offer and the auto suggestion. Also toggles the override-
        // required label live, and resets the Reject form's final back to the
        // calc auto so rejecting after an override doesn't trip the server's
        // override-reason validation (Reject has no override-reason field).
        // Runs AFTER the per-form submit handler above so the Reject reset wins.
        (function finalOverrideSync() {
            var $cash = $('#bfc_final_cash');
            var $credit = $('#bfc_final_credit');
            if (!$cash.length && !$credit.length) return;

            var autoCash = parseFloat($cash.attr('data-auto'));
            var autoCredit = parseFloat($credit.attr('data-auto'));
            $cash.add($credit).on('bfc:auto-changed', function () {
                autoCash = parseFloat($cash.attr('data-auto'));
                autoCredit = parseFloat($credit.attr('data-auto'));
                refresh();
            });

            function diverged($input, auto) {
                var v = parseFloat($input.val());
                return isFinite(v) && isFinite(auto) && Math.abs(v - auto) > 0.009;
            }

            function paintDelta($deltaSpan, $input, auto) {
                $deltaSpan.removeClass('bfc-delta-up bfc-delta-down');
                var v = parseFloat($input.val());
                if (!isFinite(v) || !isFinite(auto)) { $deltaSpan.text(''); return; }
                var d = v - auto;
                if (Math.abs(d) < 0.005) { $deltaSpan.text(''); return; }
                var sign = d > 0 ? '+' : '−'; // unicode minus
                $deltaSpan.text('(' + sign + '$' + Math.abs(d).toFixed(2) + ')');
                $deltaSpan.addClass(d > 0 ? 'bfc-delta-up' : 'bfc-delta-down');
            }

            function refresh() {
                if ($cash.length) {
                    $cash.toggleClass('bfc-final-overridden', diverged($cash, autoCash));
                    paintDelta($('#bfc_final_cash_delta'), $cash, autoCash);
                }
                if ($credit.length) {
                    $credit.toggleClass('bfc-final-overridden', diverged($credit, autoCredit));
                    paintDelta($('#bfc_final_credit_delta'), $credit, autoCredit);
                }
                var pm = $('#payment_method').val();
                var activeDiverged = (pm === 'store_credit')
                    ? diverged($credit, autoCredit)
                    : diverged($cash, autoCash);
                $('#override_required_label').toggle(activeDiverged);
            }

            $cash.on('input change', refresh);
            $credit.on('input change', refresh);
            $(document).on('change', '#payment_method', refresh);
            refresh();

            $('#reject_buy_offer_form').on('submit', function (e) {
                // One reject per quote: a double click / Enter + click used to post twice.
                if ($(this).data('bfcSubmitted')) { e.preventDefault(); return false; }
                $(this).data('bfcSubmitted', true);
                $('.bfc-btn-reject').prop('disabled', true);
                $(this).find('input[type="hidden"][name="final_offer_cash"]').val(isFinite(autoCash) ? autoCash.toFixed(2) : '');
                $(this).find('input[type="hidden"][name="final_offer_credit"]').val(isFinite(autoCredit) ? autoCredit.toFixed(2) : '');
            });
        })();

        // "This collection was donated" — locks the final amount to $0 and
        // hides the override-reason prompt (the accept-form submit handler
        // below skips requiring both when this box is checked), so the
        // cashier doesn't have to type a dollar amount that never existed.
        (function donatedToggle() {
            var $checkbox = $('#bfc_is_donated_checkbox');
            var $amount = $('#bfc_accept_final_amount');
            if (!$checkbox.length) return;
            var priorAmount = '';

            function apply() {
                var checked = $checkbox.is(':checked');
                if (checked) {
                    priorAmount = $amount.val() || priorAmount;
                    $amount.val('0.00').prop('readonly', true);
                    $('#override_required_label').hide();
                } else {
                    $amount.prop('readonly', false).val(priorAmount);
                }
            }

            $checkbox.on('change', apply);
            apply();
        })();

        (function signaturePad() {
            var canvas = document.getElementById('buy_signature_canvas');
            if (!canvas || !canvas.getContext) return;
            var ctx = canvas.getContext('2d');
            var drawing = false;
            var hasSignature = false; // tracks whether the user actually drew anything

            function pos(e) {
                var r = canvas.getBoundingClientRect();
                var x = (e.clientX !== undefined ? e.clientX : e.touches[0].clientX) - r.left;
                var y = (e.clientY !== undefined ? e.clientY : e.touches[0].clientY) - r.top;
                var sx = canvas.width / r.width;
                var sy = canvas.height / r.height;
                return { x: x * sx, y: y * sy };
            }
            function start(e) {
                drawing = true;
                hasSignature = true;
                ctx.beginPath();
                var p = pos(e);
                ctx.moveTo(p.x, p.y);
                e.preventDefault();
            }
            function move(e) {
                if (!drawing) return;
                hasSignature = true;
                var p = pos(e);
                ctx.lineTo(p.x, p.y);
                ctx.strokeStyle = '#111';
                ctx.lineWidth = 2;
                ctx.stroke();
                ctx.beginPath();
                ctx.moveTo(p.x, p.y);
                e.preventDefault();
            }
            function end() {
                drawing = false;
                ctx.beginPath();
            }
            canvas.addEventListener('mousedown', start);
            canvas.addEventListener('mousemove', move);
            window.addEventListener('mouseup', end);
            canvas.addEventListener('touchstart', start, { passive: false });
            canvas.addEventListener('touchmove', move, { passive: false });
            window.addEventListener('touchend', end);

            $('#buy_signature_clear').on('click', function () {
                ctx.clearRect(0, 0, canvas.width, canvas.height);
                $('#buy_signature_input').val('');
                hasSignature = false;
            });

            // Pre-flight check on Accept submit. Catches the silent-fail cases
            // (compliance unchecked, signature blank) on the client so the
            // cashier sees an inline error instead of a server redirect that
            // looks like nothing happened. Sarah 2026-05-06: BFC offers were
            // staying as Drafts because Accept was failing validation server-
            // side with no UI feedback. We still show server errors at the top
            // (see $errors block) — this is the first line of defense.
            // Sarah 2026-10-08: hard stop when the amount paid is way over the
            // calculator (mirrors BuyFromCustomerController::isOverpay). Luis,
            // managers and admins just see the warning; everyone else is blocked.
            function bfcPmWord() {
                var pm = $('#bfc_accept_pm').val();
                return pm === 'store_credit' ? 'in store credit' : (pm === 'zelle_venmo' ? 'by Zelle/Venmo' : 'cash');
            }
            // Show the "why?" box only when the amount paid differs from the max offer.
            function bfcRefreshOverrideBox() {
                var $a = $('#bfc_overpay_alert');
                var $box = $('#bfc_override_box');
                if (!$box.length || !$a.length) return;
                var donated = $('#bfc_is_donated_checkbox').is(':checked');
                var paid = parseFloat($('#bfc_accept_final_amount').val());
                var auto = parseFloat($('#bfc_accept_pm').val() === 'store_credit' ? $a.data('auto-credit') : $a.data('auto-cash'));
                var hasText = $.trim($box.find('textarea').val()) !== '';
                // Paying less than the max offer needs no reason (Jon 2026-10-26).
                if (donated || !isFinite(paid) || !isFinite(auto) || paid - auto <= 0.009) {
                    $box.toggle(hasText && !donated);
                    return;
                }
                var diff = (paid - auto).toFixed(2);
                $('#bfc_override_heading').css('cssText', 'color:#c62828 !important').text('You are paying $' + diff + ' MORE than the max offer. Explain why:');
                $box.show();
            }
            $(document).on('input change', '#bfc_accept_final_amount, #bfc_accept_pm, #bfc_is_donated_checkbox', bfcRefreshOverrideBox);
            bfcRefreshOverrideBox();

            function bfcOverpayMessage() {
                var $a = $('#bfc_overpay_alert');
                if (!$a.length || $('#bfc_is_donated_checkbox').is(':checked')) return '';
                var paid = parseFloat($('#bfc_accept_final_amount').val());
                var auto = parseFloat($('#bfc_accept_pm').val() === 'store_credit' ? $a.data('auto-credit') : $a.data('auto-cash'));
                if (!isFinite(paid) || !isFinite(auto)) return '';
                auto = Math.max(0, auto);
                if (!(paid > auto * 1.20 + 0.009 && (paid - auto) >= 5)) return '';
                return 'You cannot pay $' + paid.toFixed(2) + ' ' + bfcPmWord() + ' for this. The system says it is worth $' + auto.toFixed(2) + '. Please call ' + $a.data('call-who') + ' before buying.' + ($a.data('nudge') || '');
            }
            function bfcRefreshOverpay() {
                var $a = $('#bfc_overpay_alert');
                var msg = bfcOverpayMessage();
                if (!msg && String($('#bfc_overpay_approval').data('force')) === '1') {
                    $('#bfc_overpay_approval').show();
                }
                if (!msg) { $a.hide(); if (String($('#bfc_overpay_approval').data('force')) !== '1') $('#bfc_overpay_approval').hide(); return; }
                // Luis / Zak / managers approve their own buys at any amount: no
                // "you cannot pay / call Zak" wall, just a heads-up (Sarah 2026-11-04).
                if (String($a.data('can-overpay')) === '1') {
                    var paidM = parseFloat($('#bfc_accept_final_amount').val());
                    var autoM = Math.max(0, parseFloat($('#bfc_accept_pm').val() === 'store_credit' ? $a.data('auto-credit') : $a.data('auto-cash')));
                    $a.removeClass('alert-danger').addClass('alert-warning')
                        .text('You are paying $' + paidM.toFixed(2) + ' ' + bfcPmWord() + '. The system says $' + autoM.toFixed(2) + '. You are a manager, so you approve this yourself. Just add a reason below.')
                        .show();
                    return;
                }
                $a.removeClass('alert-warning').addClass('alert-danger').text(msg).show();
                $('#bfc_overpay_approval').show();
            }
            $(document).on('input change', '#bfc_accept_final_amount, #bfc_accept_pm, #bfc_is_donated_checkbox', function () {
                // Changing the amount or payment type after approval needs a new approval.
                if ($('#bfc_overpay_request_id').val()) {
                    $('#bfc_overpay_request_id').val('');
                    bfcStopPolling();
                    $('#bfc_approval_status').css('color', '#a94442').text('The amount changed, so text for approval again.');
                }
                bfcRefreshOverpay();
            });
            bfcRefreshOverpay();

            // Phone approval: text Luis / Zak a link, then wait for their tap.
            var bfcPollTimer = null;
            function bfcStopPolling() { if (bfcPollTimer) { clearInterval(bfcPollTimer); bfcPollTimer = null; } }
            $('#bfc_request_approval_btn').on('click', function () {
                var $btn = $(this);
                var $st = $('#bfc_approval_status');
                var form = document.getElementById('accept_buy_offer_form');
                var fd = new FormData(form);
                fd.delete('approver_password');
                fd.delete('seller_signature_data');
                var files = document.getElementById('bfc_approval_photos').files;
                for (var i = 0; i < files.length && i < 6; i++) fd.append('photos[]', files[i]);
                bfcStopPolling();
                $('#bfc_overpay_request_id').val('');
                $btn.prop('disabled', true);
                $st.css('color', '#555').text('Sending text...');
                $.ajax({
                    url: @json(route('buy-from-customer.request-approval')),
                    method: 'POST', data: fd, processData: false, contentType: false,
                    headers: { 'Accept': 'application/json' }
                }).done(function (res) {
                    $st.text('Text sent to ' + res.who + '. Waiting for them to approve...');
                    var rid = res.rid;
                    bfcPollTimer = setInterval(function () {
                        $.getJSON(@json(url('/buy-from-customer/approval-status')) + '/' + rid).done(function (s) {
                            if (s.status === 'approved') {
                                bfcStopPolling();
                                $('#bfc_overpay_request_id').val(rid);
                                $st.css('color', '#3c763d').text('Approved by ' + s.approver + '. You can accept the buy now.');
                                $('#bfc_accept_error').hide();
                            } else if (s.status === 'denied') {
                                bfcStopPolling();
                                $st.css('color', '#a94442').text('Denied by ' + s.approver + '. You cannot pay this amount.');
                            }
                        });
                    }, 4000);
                }).fail(function (xhr) {
                    var j = xhr.responseJSON || {};
                    var msg = j.msg || (j.errors ? Object.values(j.errors)[0][0] : 'Could not send the text. Please call instead.');
                    $st.css('color', '#a94442').text(msg);
                }).always(function () { $btn.prop('disabled', false); });
            });

            // Sarah 11/30: Save as draft on step 1. Waits for any running
            // autosave (same offer_id, so no second draft), saves, then goes to
            // Buy history where the draft can be reopened.
            $('#bfc_step1_draft_btn').on('click', function () {
                var $btn = $(this), $err = $('#bfc_calc_error');
                $btn.prop('disabled', true).find('i').attr('class', 'fa fa-spinner fa-spin');
                $err.hide();
                if (window.bfcAutosaveCtl) window.bfcAutosaveCtl.pause(true);
                function done() { if (window.bfcAutosaveCtl) window.bfcAutosaveCtl.pause(false); $btn.prop('disabled', false).find('i').attr('class', 'fa fa-save'); }
                function send() {
                    var data = $('#buy_offer_form').serialize() + '&save_draft=1';
                    $.ajax({ url: @json(route('buy-from-customer.autosave')), method: 'POST', dataType: 'json', data: data })
                        .done(function (r) {
                            if (r && r.offer_id) $('#bfc_offer_id').val(r.offer_id);
                            if (r && r.saved && r.redirect) { window.bfcDraftLeaving = true; window.location.href = r.redirect; return; }
                            done();
                        })
                        .fail(function (x) {
                            var j = (x && x.responseJSON) || {};
                            $err.text(j.msg || 'Could not save the draft. Please try again.').show();
                            done();
                        });
                }
                if (window.bfcAutosaveCtl) { window.bfcAutosaveCtl.idle().always(send); } else { send(); }
            });

            $('#save_draft_buy_offer_form').on('submit', function (e) {
                if (typeof bfcLinesChanged === 'function' && bfcLinesChanged()) {
                    e.preventDefault(); e.stopImmediatePropagation();
                    alert('You changed the items. Click "Save and continue" first so the offer includes them.');
                    $('html, body').animate({ scrollTop: $('#bfc_lines_changed_note').offset().top - 120 }, 300);
                    return false;
                }
            });
            $('#accept_buy_offer_form').on('submit', function (e) {
                var problems = [];
                if (typeof bfcLinesChanged === 'function' && bfcLinesChanged()) {
                    problems.push('You changed the items. Click "Save and continue" first so the offer includes them.');
                }
                var overpayMsg = bfcOverpayMessage();
                if (overpayMsg && String($('#bfc_overpay_alert').data('can-overpay')) !== '1'
                    && !$('#bfc_overpay_request_id').val()
                    && (!$.trim($('input[name="approver_username"]').val()) || !$('input[name="approver_password"]').val())) {
                    problems.push(overpayMsg + ' Text ' + $('#bfc_overpay_alert').data('call-who') + ' for approval below.');
                }
                if (!$('input[name="compliance_items_owned"]').is(':checked')) {
                    problems.push('Tick "Seller confirms the items are legally theirs and not stolen."');
                }
                if (!$('input[name="compliance_sales_final"]').is(':checked')) {
                    problems.push('Tick "Seller acknowledges all sales are final."');
                }
                if (!hasSignature) {
                    problems.push('Seller must sign in the signature box.');
                }
                var isDonated = $('#bfc_is_donated_checkbox').is(':checked');
                // Sarah 2026-07-09: the actual amount paid must be entered here —
                // it's the number that gets recorded. A donated collection has
                // no payout at all, so $0 is the correct (and only) value —
                // skip the ">0" check entirely rather than asking the cashier
                // to justify a number that was never going to be positive.
                var finalAmt = parseFloat($('#bfc_accept_final_amount').val());
                if (!isDonated && (!isFinite(finalAmt) || finalAmt <= 0)) {
                    problems.push('Enter the final amount actually paid.');
                }
                // Mirror the server's override gate: if the amount paid differs
                // from the suggested final for the selected payment method, a
                // reason is required (matches validateRequest()) — unless the
                // collection was donated, where dropping to $0 IS the reason.
                var acceptPm = $('#bfc_accept_pm').val();
                var autoForPm = parseFloat(acceptPm === 'store_credit'
                    ? $('#bfc_final_credit').data('auto')
                    : $('#bfc_final_cash').data('auto'));
                if (!isDonated && isFinite(finalAmt) && isFinite(autoForPm) && finalAmt - autoForPm > 0.009
                    && !$.trim($('textarea[name="price_override_reason"]').val())) {
                    problems.push('Final amount is more than the suggestion — add an override reason.');
                }
                if (problems.length) {
                    e.preventDefault();
                    var $err = $('#bfc_accept_error');
                    $err.html('<strong>Can\'t accept yet:</strong><ul style="margin-top:6px; margin-bottom:0;"><li>' + problems.join('</li><li>') + '</li></ul>').show();
                    $('html, body').animate({ scrollTop: $err.offset().top - 80 }, 200);
                    return false;
                }
                try {
                    $('#buy_signature_input').val(canvas.toDataURL('image/png'));
                } catch (err) {
                    $('#buy_signature_input').val('');
                }
                $('#bfc_accept_error').hide();
            });
        })();
        @endif
    })();

    // Scan mode (Jon 11/23): one box per line takes a UPC or a Discogs
    // link/ID, fills the title and picks the item type whose rate applies.
    // Turned on per device with ?scan=1 (off with ?scan=0) while it's tested.
    (function () {
        var KEY = 'bfc_scan_mode';
        var url = @json(route('buy-from-customer.scan-lookup'));
        var qs = new URLSearchParams(window.location.search);
        try {
            if (qs.get('scan') === '1') localStorage.setItem(KEY, '1');
            if (qs.get('scan') === '0') localStorage.removeItem(KEY);
        } catch (e) {}
        var on = qs.get('scan') === '1';
        try { on = on || localStorage.getItem(KEY) === '1'; } catch (e) {}
        function paint() {
            $('body').toggleClass('bfc-scan-on', on);
            $('#bfc_scan_toggle').text(on ? 'Turn scan mode off' : 'Try the new scan mode (barcodes + Discogs links)');
        }
        paint();
        $('#bfc_scan_toggle').on('click', function (e) {
            e.preventDefault();
            on = !on;
            try { on ? localStorage.setItem(KEY, '1') : localStorage.removeItem(KEY); } catch (err) {}
            paint();
        });

        function esc(t) { return $('<div>').text(t == null ? '' : String(t)).html(); }
        function money(n) { return '$' + Number(n || 0).toFixed(2); }
        var ICON = { cd: '💿', dvd: '📀', bluray: '📀', '4k': '📀', vinyl: '🎵', rpm45: '🎵', cassette: '📼', vhs: '📼' };

        function setType($row, type) {
            var $sel = $row.find('select[name$="[item_type]"]');
            if (!type || !$sel.find('option[value="' + type + '"]').length || $sel.val() === type) return;
            $sel.val(type).trigger('change');
        }

        function render($row) {
            var d = $row.data('bfcScan');
            var $info = $row.find('.bfc-scan-info');
            if (!d) { $info.empty(); return; }
            var sealed = $row.find('.bfc-sealed').prop('checked');
            var html = '';
            if (!d.found) {
                html = '<span class="warn"><i class="fa fa-question-circle"></i> Not found' + (d.upc ? ' (barcode ' + esc(d.upc) + ')' : '')
                    + '. Type the title and pick the item type.</span>';
            } else {
                html = '<span class="ok">' + (ICON[d.format] || '✓') + ' ' + esc(d.format_label || 'Found')
                    + (d.source === 'discogs' ? ' · from Discogs' : ' · from our products') + '</span>';
                if (!d.item_type_used && !d.item_type_sealed) html += ' <span class="warn">· pick the item type</span>';
            }
            var want = sealed ? 'sealed' : 'used';
            var fmt = d.format;
            (d.ours || []).slice(0, 3).forEach(function (p) {
                var stock = Object.keys(p.stock || {}).map(function (k) { return esc(k) + ' ' + Number(p.stock[k]); }).join(', ');
                var same = p.single && p.format === fmt && p.condition === want && !(want === 'used' && (fmt === 'vinyl' || fmt === 'rpm45'))
                    && (d.ours || []).filter(function (o) { return o.format === fmt && o.condition === want; }).length === 1;
                html += '<div class="ours"><i class="fa fa-archive"></i> We carry: ' + esc(p.name) + ' <small>(' + esc(p.category) + ')</small>'
                    + (p.price != null ? ' · ' + money(p.price) : '') + (stock ? ' · ' + stock : '')
                    + (same ? ' · <strong>this copy will be added to its stock</strong>' : '') + '</div>';
            });
            $info.html(html);
        }

        function apply($row) {
            var d = $row.data('bfcScan');
            if (!d) return;
            var sealed = $row.find('.bfc-sealed').prop('checked');
            var type = sealed ? (d.item_type_sealed || d.item_type_used) : (d.item_type_used || d.item_type_sealed);
            setType($row, type);
            // Genre dropdown on this line (broad types): pick the scanned item's genre.
            var $g = $row.find('select.bfc-genre');
            if ($g.length && !$g.val()) {
                (d.genre_candidates || []).some(function (c) {
                    if (!$g.find('option[value="' + c + '"]').length) return false;
                    $g.val(c).trigger('change');
                    return true;
                });
            }
            // Nothing to go on: make the cashier pick (the blank line's default is a vinyl type).
            $row.find('select[name$="[item_type]"]').next('.select2').find('.select2-selection').css('border', type ? '' : '2px solid #d9534f');
            render($row);
        }

        function lookup($input) {
            var q = $.trim($input.val());
            var $row = $input.closest('tr');
            if (!q || $input.data('lastQ') === q) return;
            $input.data('lastQ', q);
            $row.find('.bfc-scan-info').html('<span class="text-muted"><i class="fa fa-spinner fa-spin"></i> Looking up…</span>');
            $.getJSON(url, { q: q }).done(function (d) {
                if ($.trim($input.val()) !== q) return; // rescanned meanwhile
                $row.data('bfcScan', d);
                $row.find('.bfc-upc').val(d.upc || '');
                var $title = $row.find('input[name$="[title]"]');
                var cur = $.trim($title.val());
                if (d.found && d.title && (cur === '' || cur === $row.data('bfcScanTitle'))) {
                    $title.val(d.title).trigger('input');
                    $row.data('bfcScanTitle', d.title);
                }
                // Sealed is the cashier's call (same barcode either way); default Used.
                apply($row);
                var $link = $row.find('input[name$="[discogs_link]"]');
                // Keep the Discogs match on every kind of line: Mass Add uses it for the
                // cover, artist and genre later. (Only single records price off it.)
                if (d.discogs_release_id && !$.trim($link.val())) {
                    $link.val('https://www.discogs.com/release/' + d.discogs_release_id).trigger('input');
                }
                if (typeof bfcRecalcAll === 'function') bfcRecalcAll();
            }).fail(function () {
                $input.data('lastQ', '');
                $row.find('.bfc-scan-info').html('<span class="warn">Lookup failed. Try again or type it in.</span>');
            });
        }

        // Lines scanned before a Calculate keep their barcode; say so.
        $('#offer_lines_table .bfc-upc').each(function () {
            if (this.value) $(this).closest('td').find('.bfc-scan-info').html('<span class="ok"><i class="fa fa-barcode"></i> Barcode ' + esc(this.value) + '</span>');
        });

        // Scanners type the code and press Enter: look it up, never submit the form.
        $(document).on('keydown', '#offer_lines_table .bfc-scan', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                lookup($(this));
                // Next scan goes on the next line (adds one at the end).
                var $next = $(this).closest('tr').next('tr');
                if (!$next.length) { $('#add_line_btn').click(); $next = $('#offer_lines_table tbody tr').last(); }
                $next.find('.bfc-scan').focus();
            }
        });
        $(document).on('change paste', '#offer_lines_table .bfc-scan', function () {
            var $i = $(this);
            setTimeout(function () { lookup($i); }, 0);
        });
        $(document).on('change', '#offer_lines_table select[name$="[item_type]"]', function () {
            $(this).next('.select2').find('.select2-selection').css('border', '');
        });
        $(document).on('change', '#offer_lines_table .bfc-sealed', function () {
            var $row = $(this).closest('tr');
            if ($row.data('bfcScan')) { apply($row); return; }
            // No scan on this line: flip between the USED and SEALED version of the picked type.
            var $sel = $row.find('select[name$="[item_type]"]');
            var v = $sel.val() || '';
            var flip = this.checked ? v.replace(/_used$/, '_sealed') : v.replace(/_sealed$/, '_used');
            if (flip !== v) setType($row, flip);
        });
    })();
</script>
@include('contact.partials.store_credit_js')
@endsection
