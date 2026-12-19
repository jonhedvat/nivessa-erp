@extends('layouts.app')
@section('title', 'Kallax ' . $label)

@section('content')
<style>
.kx-wrap { max-width: 760px; margin: 0 auto; padding: 14px 16px 110px; color: #1F1B16; }
.kx-wrap h1 { font-size: 26px; font-weight: 800; margin: 4px 0 2px; }
.kx-small { color: #2B2620; font-size: 13px; }
.kx-how { background: #fff; border: 1px solid #E6DCCF; border-radius: 10px; padding: 10px 14px; margin: 8px 0; font-size: 15px; }
.kx-nav { display: flex; justify-content: space-between; gap: 8px; margin: 4px 0; }
.kx-item { display: flex; gap: 12px; background: #fff; border: 2px solid #E6DCCF; border-radius: 12px; padding: 10px; margin-bottom: 8px; }
.kx-item.here { border-color: #2E6B2E; background: #F2FAF2; }
.kx-item.gone { border-color: #8E1B1B; background: #FBF1F1; }
.kx-ph { flex: none; width: 120px; }
.kx-ph img, .kx-ph .kx-noph { width: 120px; height: 120px; object-fit: cover; border-radius: 8px; background: #F1EADF; display: block; }
.kx-ph .kx-noph { font-size: 12px; color: #6B6257; display: flex; align-items: center; justify-content: center; text-align: center; padding: 6px; }
.kx-t { flex: 1; min-width: 0; overflow-wrap: anywhere; }
.kx-t .a { font-size: 16px; font-weight: 800; }
.kx-t .n { font-size: 15px; }
.kx-btns { display: flex; gap: 8px; margin-top: 8px; flex-wrap: wrap; }
.kx-b { flex: 1; min-width: 110px; height: 48px; border-radius: 10px; font-size: 17px; font-weight: 800; cursor: pointer; background: #fff; }
.kx-b.yes { border: 2px solid #2E6B2E; color: #2E6B2E; }
.kx-b.no { border: 2px solid #8E1B1B; color: #8E1B1B; }
.kx-item.here .kx-b.yes { background: #2E6B2E; color: #fff; }
.kx-item.gone .kx-b.no { background: #8E1B1B; color: #fff; }
.kx-item.pend { border-color: #C58A00; background: #FFF6E0; }
.kx-item.pend .kx-b.no { background: #C58A00; border-color: #C58A00; color: #fff; }
.kx-savegone { height: 50px; padding: 0 16px; border: 0; border-radius: 10px; background: #8E1B1B; color: #fff; font-weight: 800; font-size: 15px; cursor: pointer; }
.kx-b:disabled { opacity: .6; }
.kx-st { font-weight: 700; font-size: 13px; margin-top: 4px; }
.kx-st.bad { color: #8E1B1B; }
.kx-bottom { position: fixed; left: 0; right: 0; bottom: 0; background: #fff; border-top: 2px solid #2E6B2E; padding: 10px 16px calc(10px + env(safe-area-inset-bottom)); display: flex; flex-wrap: wrap; gap: 8px 12px; justify-content: center; align-items: center; z-index: 10; }
.kx-bottom.must { border-top: 4px solid #8E1B1B; background: #FDECEA; }
.kx-mustnote { flex-basis: 100%; text-align: center; font-size: 14px; font-weight: 700; color: #2E6B2E; }
.kx-bottom.must .kx-mustnote { color: #8E1B1B; }
.kx-bottom.must .kx-next { opacity: .45; }
.kx-must { background: #FDECEA; border: 3px solid #8E1B1B; border-radius: 10px; padding: 10px 12px; margin: 10px 0; color: #5A1010; font-size: 15px; }
.kx-must b { color: #8E1B1B; }
.kx-must button { display: block; width: 100%; margin-top: 8px; height: 50px; border: 0; border-radius: 10px; background: #8E1B1B; color: #fff; font-size: 16px; font-weight: 800; cursor: pointer; }
.kx-next { display: inline-flex; align-items: center; height: 50px; padding: 0 18px; border-radius: 10px; background: #2E6B2E; color: #fff !important; font-weight: 800; font-size: 16px; text-decoration: none !important; }
#erp-help-launcher { bottom: 130px !important; }
.kx-add { display: flex; gap: 8px; margin: 10px 0 4px; }
.kx-add input { flex: 1; height: 46px; font-size: 17px; border: 2px solid #1F1B16; border-radius: 10px; padding: 0 12px; }
.kx-elsewhere { background: #FFF6E0; border: 2px solid #C58A00; border-radius: 10px; padding: 10px 12px; margin-bottom: 8px; font-size: 15px; }
.kx-elsewhere .kx-btns { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 8px; }
.kx-elsewhere button { flex: 1; min-width: 150px; height: 46px; border-radius: 10px; font-size: 15px; font-weight: 800; cursor: pointer; background: #fff; border: 2px solid #1F1B16; }
.kx-elsewhere button.keep { background: #2E6B2E; border-color: #2E6B2E; color: #fff; }
.kx-sync { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; margin: 10px 0 0; }
.kx-synccheck { font-size: 14px; font-weight: 700; padding: 4px 8px; border-radius: 6px; }
.kx-synccheck.ok { background: #E6F4E6; color: #1E5A1E; }
.kx-synccheck.off { background: #FFF6E0; color: #7A5200; }
.kx-syncbtn { height: 38px; padding: 0 14px; border-radius: 10px; border: 2px solid #1F1B16; background: #fff; color: #1F1B16; font-weight: 800; font-size: 14px; cursor: pointer; }
.kx-cambtn { flex: 0 0 auto; height: 46px; padding: 0 16px; border-radius: 10px; border: 2px solid #1F1B16; background: #1F1B16; color: #fff; font-weight: 800; font-size: 15px; cursor: pointer; }
.kx-cam { display: none; position: fixed; inset: 0; z-index: 3000; background: #000; flex-direction: column; }
.kx-cam video { flex: 1; width: 100%; min-height: 0; object-fit: cover; }
.kx-camst { position: absolute; top: 12px; left: 12px; right: 12px; color: #fff; font-size: 15px; font-weight: 700; text-shadow: 0 1px 3px #000; text-align: center; }
.kx-cambar { display: flex; gap: 12px; padding: 14px 16px calc(14px + env(safe-area-inset-bottom)); background: #000; }
.kx-cambar button { height: 56px; border-radius: 12px; font-size: 18px; font-weight: 800; cursor: pointer; border: 0; }
.kx-camx { flex: 0 0 96px; background: #444; color: #fff; }
.kx-snap { flex: 1; background: #fff; color: #000; }
.kx-pop { display: none; position: absolute; left: 0; right: 0; bottom: 0; max-height: 78%; overflow-y: auto; background: #FFFDF8; color: #1F1B16; border-radius: 16px 16px 0 0; padding: 14px 16px calc(16px + env(safe-area-inset-bottom)); box-shadow: 0 -6px 24px rgba(0,0,0,.4); }
.kx-exact { display: inline-block; margin-top: 6px; padding: 3px 8px; border-radius: 6px; background: #E6F4E6; color: #1E5A1E; font-weight: 800; font-size: 13px; }
.kx-popmatch { display: flex; gap: 10px; align-items: flex-start; margin: 8px 0; font-size: 15px; }
.kx-popimg { flex: 0 0 84px; height: 84px; border-radius: 8px; background: #F1EADF; display: flex; align-items: center; justify-content: center; overflow: hidden; }
.kx-popimg img { width: 100%; height: 100%; object-fit: cover; }
/* Next record always visible at the bottom of the popup; the floating help/bug buttons hide while the camera is open. */
.kx-popfoot { position: sticky; bottom: calc(-16px - env(safe-area-inset-bottom)); background: #FFFDF8; padding: 8px 0 calc(16px + env(safe-area-inset-bottom)); margin-bottom: calc(-16px - env(safe-area-inset-bottom)); }
/* No Ask the ERP on kallax pages (Jon 12/14); the bug button hides only while the camera is open. */
#erp-help-launcher { display: none !important; }
body.kx-cam-open #erp-bug-launcher { display: none !important; }
.kx-popbtns { display: flex; gap: 8px; margin-top: 10px; flex-wrap: wrap; }
.kx-popbtns button { flex: 1; min-width: 130px; height: 50px; border-radius: 10px; font-size: 16px; font-weight: 800; cursor: pointer; background: #fff; border: 2px solid #1F1B16; color: #1F1B16; }
.kx-popbtns button.go { background: #2E6B2E; border-color: #2E6B2E; color: #fff; }
.kx-near { background: #FFF6E0; border: 2px solid #C58A00; border-radius: 10px; padding: 10px 12px; margin: 10px 0; }
.kx-near h2 { font-size: 17px; margin: 0 0 4px; }
.kx-nrow { display: flex; gap: 10px; align-items: center; background: #fff; border: 1px solid #E6DCCF; border-radius: 10px; padding: 8px; margin-top: 8px; }
.kx-nrow .kx-ph, .kx-nrow .kx-ph img, .kx-nrow .kx-ph .kx-noph { width: 72px; height: 72px; }
.kx-nrow .kx-t { flex: 1; min-width: 0; }
.kx-nrow input[type=checkbox] { width: 26px; height: 26px; flex: 0 0 auto; }
.kx-nrow button, .kx-nall { height: 44px; border-radius: 10px; font-size: 15px; font-weight: 800; cursor: pointer; background: #2E6B2E; border: 2px solid #2E6B2E; color: #fff; padding: 0 12px; }
.kx-nrow button.alt { background: #fff; color: #1F1B16; border-color: #1F1B16; }
.kx-nall { width: 100%; margin-top: 10px; }
.kx-nrow.found { opacity: .6; }
.kx-hit { display: block; width: 100%; text-align: left; background: #fff; border: 1px solid #E6DCCF; border-radius: 10px; padding: 9px 12px; margin-bottom: 6px; cursor: pointer; font-size: 15px; }
@media (max-width: 480px) { .kx-ph, .kx-ph img, .kx-ph .kx-noph { width: 96px; height: 96px; } }
</style>
<div class="kx-wrap">
    <div class="kx-nav">
        <a class="kx-small" href="/reports/shelf-count/kallax?location_id={{ $loc }}">All kallaxes</a>
        <span class="kx-small">@if ($prev)<a href="/reports/shelf-count/kallax?location_id={{ $loc }}&code={{ urlencode($prev['key']) }}">&larr; {{ $prev['label'] }}</a>@endif</span>
    </div>
    <h1>Kallax {{ $label }}</h1>
    <div class="kx-small">{{ ucfirst($locName) }}@if ($pos), kallax {{ $pos }} of {{ $total }}@endif. {{ count($items) }} {{ count($items) == 1 ? 'record' : 'records' }} in the ERP here.@if (!empty($byLast)) Sorted by artist last name.@endif</div>
    <div class="kx-small" style="margin-top:4px;font-size:14px"><b>Median {{ isset($stats['median']) ? '$' . number_format($stats['median'], 2) : '—' }}</b> · <b>Total value ${{ number_format($stats['value'] ?? 0) }}</b> · @if (isset($stats['sold']))<b>{{ number_format($stats['sold']) }} sold</b> on Discogs in the last 12 months @if (isset($stats['sold_all'])) · <b>{{ number_format($stats['sold_all']) }} all time</b>@if (!empty($stats['since'])) (since {{ $stats['since'] }})@endif @endif @else Sold count not available here @endif</div>
    <div class="kx-how">Go through the photos. Tap <b>Here</b> if the record is in this kallax (saves right away). Tap <b>Not here</b> if it isn't: it turns orange and nothing is saved yet. When you finish the kallax, you must tap the red <b>Save Not here</b> button and check the list. Only then do those records come off ERP stock, nivessa.com and Discogs. Tap Not here again to undo. Records you don't tap are left alone.</div>
    @if (!\App\Http\Controllers\ReorderController::canKallaxRemove())
    <div class="kx-how" style="border-color:#C58A00;background:#FFF6E0">Only admin, Fateen, Clarissa and Nick can mark records <b>Not here</b> (it takes them off Discogs). Tap <b>Here</b> on what you find, and tell one of them which records are missing.</div>
    @endif
    @if (!empty($isDiscogsLoc))
    <div class="kx-sync">
        @if (!empty($discogsCheck))
            @php $kxMatch = (int) $discogsCheck['discogs'] === count($items); @endphp
            <span class="kx-synccheck {{ $kxMatch ? 'ok' : 'off' }}">Discogs had {{ $discogsCheck['discogs'] }} here ({{ $discogsCheck['at'] }}) · ERP has {{ count($items) }} {{ $kxMatch ? '✓' : '' }}</span>
        @else
            <span class="kx-small">Discogs check appears after the first full nightly sync.</span>
        @endif
        <button type="button" id="kxSyncBtn" class="kx-syncbtn">Sync from Discogs</button>
        <span class="kx-small" id="kxSyncMsg">@if (!empty($lastSync))Last sync {{ $lastSync }}@endif</span>
    </div>
    @endif
    <div id="kxMustTop" class="kx-must" style="display:none"></div>
    <div class="kx-add"><input id="kxAddQ" type="search" placeholder="Record here but not on the list? Scan or type SKU / title" autocomplete="off" enterkeyhint="search"><button type="button" class="kx-cambtn" id="kxCamBtn">Camera</button></div>
    <div id="kxAddRes"></div>
    <div id="kxNear"></div>
    <div id="kxList"></div>
</div>
<div class="kx-cam" id="kxCam">
    <video id="kxVid" playsinline muted autoplay></video>
    <div class="kx-camst" id="kxCamSt"></div>
    <div class="kx-cambar"><button type="button" id="kxCamClose" class="kx-camx">Done</button><button type="button" id="kxSnap" class="kx-snap">Snap</button></div>
    <input type="file" id="kxCamFile" accept="image/*" capture="environment" style="display:none">
    <div class="kx-pop" id="kxPop"><div id="kxPopBody"></div></div>
</div>
<div class="kx-bottom" id="kxBottom">
    <div class="kx-mustnote" id="kxMustBot"></div>
    <span class="kx-small" id="kxProg"></span>
    <button class="kx-savegone" id="kxSaveGone" type="button" style="display:none"></button>
    @if ($next)<a class="kx-next" id="kxNext" href="/reports/shelf-count/kallax?location_id={{ $loc }}&code={{ urlencode($next['key']) }}">Next: {{ $next['label'] }} &rarr;</a>
    @else<a class="kx-next" href="/reports/shelf-count/kallax?location_id={{ $loc }}">All kallaxes</a>@endif
</div>
@endsection

@section('javascript')
<script>
(function () {
    var csrf = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
    var ME = @json(auth()->user()->first_name ?? '');
    var CAN_REMOVE = {{ \App\Http\Controllers\ReorderController::canKallaxRemove() ? 'true' : 'false' }};
    var KEY = @json($key), KX = @json($label), LOC = {{ (int) $loc }}, BIN_KEY = @json($binKey), BIN_LABEL = @json('Kallax ' . $label);
    var items = @json($items), PH = {}, busy = {};
    var NEAR = @json($nearMissing ?? []), nearBusy = false;
    // "FL82-FL88" next to this kallax, or "the kallaxes next to it" for named ones (ROCK, JAZZ...).
    var NEAR_SPAN = (function () { var m = /^([A-Z]+)(\d+)$/.exec(KEY); if (!m) return 'the kallaxes next to it'; var n = +m[2]; return m[1] + Math.max(1, n - 3) + '–' + m[1] + (n + 3); })();
    function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
    function d8(t) { var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(t || ''); return m ? m[2] + '/' + m[3] : ''; }
    function d8y(t) { var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(t || ''); return m ? m[2] + '/' + m[3] + '/' + m[1].slice(2) : ''; }
    function todayStr() { var d = new Date(); return d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2); }
    // Last time someone confirmed a copy on the shelf (Jon 12/10).
    function confLine(i) {
        var h = i.cnt && i.cnt.here;
        if (!h || !h.at) return '<div class="kx-small" style="color:#8E1B1B">Never confirmed here</div>';
        var when = h.at.slice(0, 10) === todayStr() ? 'today' : d8y(h.at);
        return '<div class="kx-small" style="color:#2E6B2E"><b>Last confirmed here: ' + when + '</b>' + (h.by ? ' by ' + esc(String(h.by).split(' ')[0]) : '')
            + (h.bin && h.bin !== BIN_LABEL ? ' (' + esc(h.bin) + ')' : '') + '</div>';
    }
    function photo(i) {
        var p = PH[i.id];
        if (p === undefined) return '<div class="kx-ph"><div class="kx-noph">...</div></div>';
        if (!p || !p.img) return '<div class="kx-ph"><div class="kx-noph">' + (p && p.rejected ? 'Photo removed' : 'No photo') + '</div></div>';
        return '<div class="kx-ph"><a href="' + esc(p.img) + '" target="_blank" rel="noopener"><img src="' + esc(p.img) + '" alt="" loading="lazy"></a></div>';
    }
    function row(i) {
        var bits = [];
        if (i.nsku) bits.push('#' + esc(i.nsku));
        if (i.price != null) bits.push('<b>$' + Number(i.price).toFixed(2) + '</b>');
        if (i.cat) bits.push(esc(i.cat));
        if (i.media || i.cover) bits.push('Media <b>' + esc(i.media || '-') + '</b> / Cover <b>' + esc(i.cover || '-') + '</b>');
        if (i.erp > 1) bits.push('ERP ' + i.erp + ' copies');
        if (i.added) bits.push('added here');
        var st = i.err ? '<div class="kx-st bad">' + esc(i.err) + '</div>'
            : (i.state === 'here' ? '<div class="kx-st" style="color:#2E6B2E">Here ✓ saved</div>' : (i.state === 'gone' ? '<div class="kx-st bad">Not here: saved, off ERP stock + Discogs, on Missing list</div>' : i.state === 'pend' ? '<div class="kx-st" style="color:#8E1B1B">Not here: NOT saved yet. Tap Save when you finish this kallax.</div>'
            : ''));
        st = confLine(i) + st;
        return '<div class="kx-item ' + (i.state || '') + '" data-id="' + i.id + '">' + photo(i)
            + '<div class="kx-t"><div class="a">' + esc(i.artist || '') + '</div><div class="n">' + esc(i.name) + '</div>'
            + '<div class="kx-small">' + bits.join(' · ') + '</div>' + st
            + '<div class="kx-btns"><button class="kx-b yes" type="button"' + (busy[i.id] ? ' disabled' : '') + '>Here</button>'
            + (CAN_REMOVE ? '<button class="kx-b no" type="button"' + (busy[i.id] ? ' disabled' : '') + '>Not here</button>' : '') + '</div></div></div>';
    }
    // "Not here in FL84 on 12/12 by Nick" (Jon 12/14).
    function goneLine(g) {
        if (!g) return '';
        return 'Marked <b>Not here</b> in ' + esc(g.from) + ' on ' + d8y(g.at) + (g.by ? ' by ' + esc(g.by) : '');
    }
    // Missing from here and nearby kallaxes (Jon 12/14): records saved as Not here in this
    // kallax or the 3 on each side, still at 0. Found here = moved to this kallax (ERP + Discogs),
    // back in stock, and back on sale on Discogs.
    function nearCanHere(x) { return x.from === KEY || CAN_REMOVE; }
    function renderNear() {
        var box = document.getElementById('kxNear');
        // Always shown (Jon 12/14: "i dont see anything new"), so staff know the check ran.
        if (!NEAR.length) { box.innerHTML = '<div class="kx-near" style="background:#F1F7EE;border-color:#2E6B2E"><b>Missing from here and nearby: none.</b> <span class="kx-small">Nothing was marked Not here in ' + esc(KX) + ' or ' + NEAR_SPAN + ' in the last 90 days. When something is, it shows here with a Found here button.</span></div>'; return; }
        var open = NEAR.filter(function (x) { return !x.found; }), canAll = open.filter(nearCanHere);
        box.innerHTML = '<div class="kx-near"><h2>Missing from here and nearby (' + open.length + ')</h2>'
            + '<div class="kx-small">Saved as Not here in the last 90 days in ' + esc(KX) + ' or ' + NEAR_SPAN + ', and not found since. Found one? Tap <b>Found here</b>: it goes back in ERP stock and back on sale on Discogs, filed in ' + esc(KX) + '. Records that shifted together: tick them and tap Found all ticked.</div>'
            + NEAR.map(function (x, n) {
                var bits = []; if (x.nsku) bits.push('#' + esc(x.nsku)); if (x.price != null) bits.push('<b>$' + Number(x.price).toFixed(2) + '</b>');
                var act = x.found ? '<div class="kx-st" style="color:#2E6B2E">' + esc(x.found) + '</div>'
                    : x.err ? '<div class="kx-st bad">' + esc(x.err) + '</div>' : '';
                var btns = x.found ? '' : (nearCanHere(x) ? '<input type="checkbox" data-nck="' + n + '"' + (x.ck ? ' checked' : '') + (nearBusy ? ' disabled' : '') + ' aria-label="Tick">'
                    + '<button type="button" data-nf="' + n + '"' + (nearBusy ? ' disabled' : '') + '>Found here</button>'
                    : '<button type="button" class="alt" data-nb="' + n + '"' + (nearBusy ? ' disabled' : '') + '>Found: put back in ' + esc(x.from) + '</button>');
                return '<div class="kx-nrow' + (x.found ? ' found' : '') + '">' + photo(x) + '<div class="kx-t"><div class="a">' + esc(x.artist || '') + '</div><div class="n">' + esc(x.name) + '</div>'
                    + '<div class="kx-small">' + bits.join(' · ') + '</div><div class="kx-small" style="color:#8A5A00">' + goneLine(x) + '</div>' + act + '</div>' + btns + '</div>';
            }).join('')
            + (canAll.length > 1 ? '<button type="button" class="kx-nall" id="kxNearAll"' + (nearBusy ? ' disabled' : '') + '>' + (nearBusy ? 'Saving...' : 'Found all ticked (' + canAll.filter(function (x) { return x.ck; }).length + ')') + '</button>' : '')
            + (!CAN_REMOVE && open.some(function (x) { return x.from !== KEY; }) ? '<div class="kx-small" style="margin-top:6px">Only admin, Fateen, Clarissa and Nick can file a record from another kallax here. Put it back where it was, or tell one of them.</div>' : '')
            + '</div>';
    }
    function post(url, body) {
        return fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' }, body: JSON.stringify(body) })
            .then(function (r) { return r.json(); });
    }
    // Back in stock in kallax `to` (1 copy): the website then puts the Discogs listing back on sale.
    function countIn(x, to) {
        return post('/reports/reorder/count', { product_id: x.id, qty: '1', location_id: LOC, bin_key: 'kallax|' + to, bin: 'Kallax ' + to, confirm_zero: 0 });
    }
    function nearFound(x, back, done) {
        x.err = null;
        var to = back ? x.from : KEY;
        var step = (!back && x.from !== KEY) ? post('/reports/shelf-count/kallax/move', { product_id: x.id, to: KEY, location_id: LOC }) : Promise.resolve({ ok: true });
        step.then(function (j) {
            if (!(j && j.ok)) throw new Error((j && j.msg) || 'Did not move. Tap again.');
            return countIn(x, to);
        }).then(function (j) {
            if (!(j && j.ok)) throw new Error((j && j.msg) || 'Did not save. Tap again.');
            x.found = back ? 'Found ✓ Back in stock, on sale again. Put it back in ' + x.from + '.' : 'Found here ✓ Back in stock, on sale again, filed in ' + KX + '.';
            if (!back && !items.some(function (y) { return y.id === x.id; })) {
                items.unshift({ id: x.id, name: x.name, artist: x.artist, sku: x.sku, nsku: x.nsku, price: x.price, cat: '', erp: 1, added: true, state: 'here', cnt: { here: { at: todayStr(), by: ME, bin: BIN_LABEL } } });
            }
        }).catch(function (e) { x.err = e && e.message && e.message !== 'Failed to fetch' ? e.message : 'Did not save (no connection). Tap again.'; })
          .then(function () { renderNear(); render(); if (done) done(); });
    }
    document.getElementById('kxNear').addEventListener('click', function (e) {
        var t = e.target;
        if (t.matches('input[data-nck]')) { NEAR[+t.getAttribute('data-nck')].ck = t.checked; renderNear(); return; }
        if (nearBusy) return;
        var b = t.closest('button'); if (!b) return;
        if (b.id === 'kxNearAll') {
            var list = NEAR.filter(function (x) { return x.ck && !x.found && nearCanHere(x); });
            if (!list.length) { window.alert('Tick the records you found first.'); return; }
            if (!window.confirm('Found ' + list.length + ' record' + (list.length === 1 ? '' : 's') + ' here in ' + KX + '?\n\nThey go back in ERP stock, get filed in ' + KX + ' (ERP and Discogs), and go back on sale on Discogs.')) return;
            nearBusy = true; renderNear();
            var k = 0;
            (function next() { if (k >= list.length) { nearBusy = false; renderNear(); return; } nearFound(list[k++], false, next); })();
            return;
        }
        var nf = b.getAttribute('data-nf'), nb = b.getAttribute('data-nb');
        if (nf !== null) { var x = NEAR[+nf]; if (x.from !== KEY && !window.confirm('Found it here? It gets filed in ' + KX + ' instead of ' + x.from + ' (ERP and Discogs) and goes back on sale.')) return; b.disabled = true; nearFound(x, false); }
        if (nb !== null) { b.disabled = true; nearFound(NEAR[+nb], true); }
    });
    function render() {
        document.getElementById('kxList').innerHTML = items.length ? items.map(row).join('') : '<div class="kx-how">The ERP has nothing in this kallax.</div>';
        var done = items.filter(function (i) { return i.state; }).length, gone = items.filter(function (i) { return i.state === 'gone'; }).length, pend = pending().length;
        document.getElementById('kxProg').textContent = done + ' of ' + items.length + ' checked' + (gone ? ', ' + gone + ' not here' : '');
        var sb = document.getElementById('kxSaveGone');
        sb.style.display = pend ? '' : 'none'; sb.disabled = saving; sb.textContent = saving ? 'Saving...' : 'Save ' + pend + ' Not here (required)';
        // Must-save prompts, top and bottom (Jon 12/14: Clarissa didn't know if she had to tap the bottom button).
        var rec = pend + ' record' + (pend === 1 ? '' : 's'), top = document.getElementById('kxMustTop'), bot = document.getElementById('kxMustBot');
        document.getElementById('kxBottom').classList.toggle('must', pend > 0 || saving);
        if (saving) {
            bot.textContent = 'Saving... please stay on this page until it finishes.';
            top.style.display = ''; top.innerHTML = '<b>Saving your Not here records...</b> Please stay on this page until it finishes.';
        } else if (pend) {
            bot.textContent = 'You must save: ' + rec + ' marked Not here ' + (pend === 1 ? 'is' : 'are') + ' not saved yet.';
            top.style.display = '';
            top.innerHTML = '<b>Almost done: you must tap Save.</b> You marked ' + rec + ' Not here. ' + (pend === 1 ? 'It is' : 'They are') + ' not saved yet, so nothing has changed: '
                + (pend === 1 ? 'it is' : 'they are') + ' still in ERP stock and for sale on Discogs. Tap Save when you have checked the whole kallax. You can still tap Not here again to undo one.'
                + '<button type="button" id="kxMustSave">Save ' + pend + ' Not here now</button>';
        } else {
            top.style.display = 'none'; top.innerHTML = '';
            bot.textContent = done ? 'All taps saved ✓ Nothing else to save here.' : 'Here saves as soon as you tap it.';
        }
    }
    function loadPhotos(list) {
        var ids = list.map(function (i) { return i.id; }).filter(function (id) { return PH[id] === undefined; });
        if (!ids.length) return;
        fetch('/reports/shelf-count/photos?ids=' + ids.join(','), { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); }).then(function (j) {
                ids.forEach(function (id) { PH[id] = j.ok ? ((j.data || {})[id] || null) : null; }); render(); renderNear();
            }, function () { ids.forEach(function (id) { PH[id] = null; }); render(); renderNear(); });
    }
    var saving = false;
    function pending() { return items.filter(function (i) { return i.state === 'pend'; }); }
    // Not here never saves on one tap (Jon 12/10: no accidental Discogs removals). It waits for a
    // reviewed "Save not here"; the server also refuses a kallax 0 without that confirmation.
    function saveGone() {
        var list = pending(); if (!list.length || saving) return;
        var names = list.slice(0, 15).map(function (i) { return '- ' + (i.artist ? i.artist + ' - ' : '') + i.name; }).join('\n') + (list.length > 15 ? '\n...and ' + (list.length - 15) + ' more' : '');
        if (!window.confirm('Mark ' + list.length + ' record' + (list.length === 1 ? '' : 's') + ' NOT in kallax ' + KX + '?\n\n' + names + '\n\nThey come off ERP stock, nivessa.com and Discogs, and go on the Missing list.')) return;
        if (items.length >= 5 && list.length / items.length > 0.5 && !window.confirm('That is more than half of this kallax. Are you sure you are standing at kallax ' + KX + '?')) return;
        saving = true; render();
        var k = 0;
        (function next() {
            if (k >= list.length) { saving = false; render(); return; }
            save(list[k++], false, next);
        })();
    }
    document.getElementById('kxSaveGone').addEventListener('click', saveGone);
    document.getElementById('kxMustTop').addEventListener('click', function (e) { if (e.target.id === 'kxMustSave') saveGone(); });
    function leaving(e) {
        var n = pending().length; if (!n) return;
        if (e.type === 'beforeunload') { e.preventDefault(); e.returnValue = ''; return ''; }
        if (!window.confirm(n + ' Not here tap' + (n === 1 ? ' is' : 's are') + ' not saved. Leave without saving them? (Nothing comes off Discogs.)')) e.preventDefault();
        else window.removeEventListener('beforeunload', leaving);
    }
    window.addEventListener('beforeunload', leaving);
    [].forEach.call(document.querySelectorAll('.kx-next, .kx-nav a, .kx-wrap > .kx-nav a'), function (a) { a.addEventListener('click', leaving); });
    function save(i, here, done) {
        var qty = here ? Math.max(1, Math.round(i.erp || 0)) : 0;
        busy[i.id] = true; i.err = null; render();
        fetch('/reports/reorder/count', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
            body: JSON.stringify({ product_id: i.id, qty: String(qty), location_id: LOC, bin_key: BIN_KEY, bin: BIN_LABEL, confirm_zero: here ? 0 : 1 }) })
            .then(function (r) { return r.json(); }).then(function (j) {
                busy[i.id] = false;
                if (j && j.ok) { i.state = here ? 'here' : 'gone'; i.erp = here ? qty : 0; if (here) { i.cnt = i.cnt || {}; i.cnt.here = { at: todayStr(), by: ME, bin: BIN_LABEL }; } } else i.err = (j && j.msg) || 'Did not save. Tap again.';
                render(); if (done) done();
            }, function () { busy[i.id] = false; i.err = 'Did not save (no connection). Tap again.'; render(); if (done) done(); });
    }
    document.getElementById('kxList').addEventListener('click', function (e) {
        var b = e.target.closest('.kx-b'); if (!b) return;
        var id = +b.closest('.kx-item').getAttribute('data-id'), i = items.filter(function (x) { return x.id === id; })[0];
        if (!i || busy[id] || saving) return;
        if (b.classList.contains('yes')) { if (i.state === 'pend') i.state = null; save(i, true); return; }
        if (i.state === 'gone' || !CAN_REMOVE) return; // already saved as not here; tap Here to put it back
        i.state = i.state === 'pend' ? null : 'pend'; i.err = null; render();
    });
    // Found here but the ERP has it somewhere else (or not at this location): look it up, add it, mark Here.
    var q = document.getElementById('kxAddQ'), res = document.getElementById('kxAddRes');
    q.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter' || !q.value.trim()) return;
        res.innerHTML = '<div class="kx-small">Looking...</div>';
        fetch('/reports/shelf-count/lookup?location_id=' + LOC + '&q=' + encodeURIComponent(q.value.trim()), { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); }).then(function (j) {
                var list = (j.items || []);
                if (!list.length) { res.innerHTML = '<div class="kx-st bad">Not found in the ERP.</div>'; return; }
                res.innerHTML = list.map(function (x, n) { return '<button class="kx-hit" type="button" data-n="' + n + '"><b>' + esc(x.artist || '') + '</b> ' + esc(x.name) + ' <span class="kx-small">' + (x.nsku ? '#' + esc(x.nsku) + ' · ' : '') + 'ERP here ' + (x.erp || 0) + '</span>' + (x.gone ? ' <span class="kx-small" style="font-weight:700;color:#8E1B1B">not here since ' + d8(x.gone.at) + '</span>' : '') + (x.kallax_key ? ' <span class="kx-small" style="font-weight:700;color:' + (x.kallax_key === KEY ? '#2E6B2E' : '#8A5A00') + '">' + (x.kallax_key === KEY ? 'in this kallax' : 'in ' + esc(x.kallax_key)) + '</span>' : '') + '</button>'; }).join('');
                res.onclick = function (ev) {
                    var h = ev.target.closest('.kx-hit'); if (!h) return;
                    var x = list[+h.getAttribute('data-n')];
                    q.value = '';
                    // ERP has it in another kallax (Jon 12/13): put it back there, or keep it here.
                    if (x.kallax_key && x.kallax_key !== KEY && KEY.indexOf('NOLOC') !== 0) { elsewhere(x); return; }
                    res.innerHTML = '';
                    addHere(x);
                };
            }, function () { res.innerHTML = '<div class="kx-st bad">Lookup failed. Try again.</div>'; });
    });
    function addHere(x) {
        var have = items.filter(function (y) { return y.id === x.id; })[0];
        if (!have) { have = { id: x.id, name: x.name, artist: x.artist, sku: x.sku, nsku: x.nsku, price: x.price, cat: '', erp: x.erp || 0, added: true }; items.unshift(have); loadPhotos([have]); }
        save(have, true);
    }
    function elsewhere(x, box, after) {
        box = box || res;
        var there = x.kallax_key, nm = '<b>' + esc(x.artist || '') + '</b> ' + esc(x.name);
        box.innerHTML = '<div class="kx-elsewhere">' + nm + (x.gone ? '<div style="margin-top:4px;color:#8A5A00">' + goneLine(x.gone) + '. Saving it as found puts it back in stock and back on sale on Discogs.</div>' : '') + '<div style="margin-top:4px">' + (there ? 'The ERP has this in <b>' + esc(there) + '</b>' : '<b>Not filed in any kallax</b> in the ERP') + '' + (x.kallax && x.kallax.toUpperCase().replace(/[^A-Z0-9]/g, '') !== there ? ' (filed as ' + esc(x.kallax) + ')' : '') + ', not ' + esc(KX) + '.</div>'
            + '<div class="kx-btns">' + (there ? '<button type="button" class="back">Put it back in ' + esc(there) + '</button>' : '<button type="button" class="back">Here, count only</button>')
            + (CAN_REMOVE ? '<button type="button" class="keep">Keep it here (move to ' + esc(KX) + ')</button>' : '') + '</div>'
            + (CAN_REMOVE ? '<div style="display:flex;gap:8px;margin-top:8px;flex-wrap:wrap"><input class="kx-other" type="text" placeholder="Or keep it in another kallax (like FL86)" autocomplete="off" style="flex:1;min-width:180px;height:44px;font-size:16px;border:2px solid #1F1B16;border-radius:10px;padding:0 10px"><button type="button" class="other" style="flex:0 0 auto;min-width:110px">Move there</button></div>' : '')
            + (CAN_REMOVE ? '' : '<div class="kx-small" style="margin-top:6px">Only admin, Fateen, Clarissa and Nick can move a record to another kallax. Put it back, or tell one of them.</div>')
            + '<div class="kx-small" id="kxElseMsg" style="margin-top:6px"></div></div>';
        var msg = box.querySelector('#kxElseMsg');
        box.querySelector('.back').onclick = function () {
            if (!there) { box.innerHTML = '<div class="kx-st">Counted here.</div>'; addHere(x); if (after) after(); return; }
            // Found: counted in its own kallax, nothing else changes.
            var qty = Math.max(1, Math.round(x.erp || 0));
            msg.textContent = 'Saving...';
            fetch('/reports/reorder/count', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                body: JSON.stringify({ product_id: x.id, qty: String(qty), location_id: LOC, bin_key: 'kallax|' + there, bin: 'Kallax ' + there, confirm_zero: 0 }) })
                .then(function (r) { return r.json(); }).then(function (j) {
                    if (j && j.ok) { box.innerHTML = '<div class="kx-st">Saved as found. Put it back in ' + esc(there) + '.</div>'; if (after) after(); }
                    else msg.textContent = (j && j.msg) || 'Did not save. Tap again.';
                }, function () { msg.textContent = 'Did not save (no connection). Tap again.'; });
        };
        function moveTo(dest, btn) {
            var d = String(dest || '').toUpperCase().replace(/[^A-Z0-9]/g, '');
            if (!d) { msg.textContent = 'Type a kallax, like FL86.'; return; }
            var here = d === KEY;
            if (!window.confirm('Move this record to ' + (here ? KX : d) + '? Its location changes from ' + (there || 'no kallax') + ' to ' + (here ? KX : d) + ' in the ERP and on Discogs.')) return;
            btn.disabled = true; msg.textContent = 'Moving...';
            fetch('/reports/shelf-count/kallax/move', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                body: JSON.stringify({ product_id: x.id, to: d, location_id: LOC }) })
                .then(function (r) { return r.json(); }).then(function (j) {
                    if (!(j && j.ok)) { btn.disabled = false; msg.textContent = (j && j.msg) || 'Did not move. Tap again.'; return; }
                    var to = j.to || d;
                    if (to === KEY) { box.innerHTML = '<div class="kx-st">' + esc(j.msg) + ' Leave it here.</div>'; addHere(x); if (after) after(); return; }
                    // Moved to a different kallax: count it there, and take it over.
                    box.innerHTML = '<div class="kx-st">' + esc(j.msg) + ' Put it in ' + esc(to) + '.</div>';
                    fetch('/reports/reorder/count', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                        body: JSON.stringify({ product_id: x.id, qty: String(Math.max(1, Math.round(x.erp || 0))), location_id: LOC, bin_key: 'kallax|' + to, bin: 'Kallax ' + to, confirm_zero: 0 }) });
                }, function () { btn.disabled = false; msg.textContent = 'Did not move (no connection). Tap again.'; });
        }
        var keep = box.querySelector('.keep'), other = box.querySelector('.other'), otherIn = box.querySelector('.kx-other');
        if (keep) keep.onclick = function () { moveTo(KEY, keep); };
        if (other) other.onclick = function () { moveTo(otherIn.value, other); };
        if (otherIn) otherIn.addEventListener('keydown', function (e) { if (e.key === 'Enter') moveTo(otherIn.value, other); });
    }
    // Camera (Jon 12/14): snap a record, the AI reads it, a popup says what to do with it.
    var cam = document.getElementById('kxCam'), vid = document.getElementById('kxVid'), camSt = document.getElementById('kxCamSt'),
        pop = document.getElementById('kxPop'), popBody = document.getElementById('kxPopBody'), camFile = document.getElementById('kxCamFile'), stream = null, reading = false;
    function camOpen() {
        cam.style.display = 'flex'; pop.style.display = 'none'; document.body.classList.add('kx-cam-open'); camSt.textContent = 'Point at the cover or label, then tap Snap.';
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { camSt.textContent = 'Live camera not available here: tap Snap to take a photo.'; return; }
        if (stream) return;
        navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' }, width: { ideal: 1920 }, height: { ideal: 1080 } }, audio: false })
            .then(function (s) { stream = s; vid.srcObject = s; vid.play(); }, function () { camSt.textContent = 'Camera blocked. Tap Snap to take a photo instead.'; });
    }
    function camClose() {
        cam.style.display = 'none'; pop.style.display = 'none'; document.body.classList.remove('kx-cam-open');
        if (stream) { stream.getTracks().forEach(function (t) { t.stop(); }); stream = null; vid.srcObject = null; }
    }
    function shrink(src, w, h) {
        var k = Math.min(1, 1280 / Math.max(w, h)), c = document.createElement('canvas');
        c.width = Math.round(w * k); c.height = Math.round(h * k);
        c.getContext('2d').drawImage(src, 0, 0, c.width, c.height);
        return c.toDataURL('image/jpeg', 0.82);
    }
    function snap() {
        if (reading) return;
        if (stream && vid.videoWidth) { send(shrink(vid, vid.videoWidth, vid.videoHeight)); return; }
        camFile.click();
    }
    camFile.addEventListener('change', function () {
        var f = camFile.files && camFile.files[0]; if (!f) return;
        var im = new Image(), u = URL.createObjectURL(f);
        im.onload = function () { var d = shrink(im, im.naturalWidth, im.naturalHeight); URL.revokeObjectURL(u); camFile.value = ''; send(d); };
        im.src = u;
    });
    function send(dataUrl) {
        reading = true; camSt.textContent = 'Reading the record...';
        fetch('/reports/shelf-count/kallax/photo', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
            body: JSON.stringify({ image: dataUrl, location_id: LOC, code: KEY }) })
            .then(function (r) { return r.json(); }).then(function (j) {
                reading = false; camSt.textContent = 'Point at the cover or label, then tap Snap.';
                showPop(j);
            }, function () { reading = false; camSt.textContent = 'No connection. Tap Snap again.'; });
    }
    function readLine(rd) {
        if (!rd) return '';
        var t = [rd.artist, rd.title].filter(function (v) { return v; }).join(' – '), x = [rd.label, rd.catno, rd.format].filter(function (v) { return v; }).join(' · ');
        return '<div class="kx-small">Read: <b>' + esc(t || '?') + '</b>' + (x ? ' (' + esc(x) + ')' : '') + '</div>';
    }
    function showPop(j) {
        pop.style.display = 'block';
        if (!j || !j.ok) { popBody.innerHTML = '<div class="kx-st bad">' + esc((j && j.msg) || 'Did not work. Try again.') + '</div>' + popBtns(true); return; }
        var list = j.items || [];
        if (!list.length) {
            popBody.innerHTML = readLine(j.read) + '<div class="kx-st bad">' + esc(j.msg || 'Not found in the ERP.') + '</div>' + popBtns(true, j.read);
            return;
        }
        if (!j.matched) { notFound(list, j.read); return; }
        suggest(list[0], list, j.read);
    }
    // Nothing matches both artist and title: say so, offer the closest records to pick from.
    function notFound(list, rd) {
        popBody.innerHTML = readLine(rd) + '<div class="kx-st bad" style="font-size:16px">Not in the ERP as read.</div>'
            + '<div class="kx-small">If it is one of these, tap it. Otherwise type it in, or set it aside for a manager to add.</div>'
            + list.slice(0, 6).map(function (y) {
                return '<button type="button" class="kx-hit" data-pick="' + y.id + '"><b>' + esc(y.artist || '') + '</b> ' + esc(y.name) + ' <span class="kx-small">'
                    + (y.nsku ? '#' + esc(y.nsku) + ' · ' : '') + (y.kallax_key ? (y.kallax_key === KEY ? 'in this kallax' : 'in ' + esc(y.kallax_key)) : 'no kallax') + '</span></button>'; }).join('')
            + popBtns(false, rd);
        popBody.onclick = function (e) {
            var b = e.target.closest('button[data-pick]'); if (!b) return;
            var y = list.filter(function (z) { return String(z.id) === b.getAttribute('data-pick'); })[0]; if (y) suggest(y, list, rd);
        };
    }
    // Saved (Jon 12/14): back to the camera on its own, ready for the next record.
    function popDone(msg) {
        if (msg) { var act = document.getElementById('kxPopAct'); if (act) act.innerHTML = '<div class="kx-st" style="color:#2E6B2E;font-size:18px">' + esc(msg) + '</div>'; }
        setTimeout(function () { pop.style.display = 'none'; popBody.innerHTML = ''; camSt.textContent = 'Saved ✓  Next record: point and tap Snap.'; }, 1200);
    }
    function popBtns(retry, rd) {
        return '<div class="kx-popbtns kx-popfoot"><button type="button" data-a="type">Type it instead</button>'
            + '<button type="button" data-a="next" class="go">' + (retry ? 'Try again' : 'Next record') + '</button></div>';
    }
    function suggest(x, list, rd) {
        var onList = items.filter(function (y) { return y.id === x.id; })[0], k = x.kallax_key || '';
        var thumb = '<div class="kx-popimg" data-id="' + x.id + '"></div>';
        var head = readLine(rd) + (x.exact ? '<div class="kx-exact">Exact pressing: catalog # ' + esc(rd && rd.catno || '') + ' matches this listing</div>' : '') + '<div class="kx-popmatch">' + thumb + '<div><b>' + esc(x.artist || '') + '</b><br>' + esc(x.name)
            + '<div class="kx-small">' + (x.nsku ? '#' + esc(x.nsku) + ' · ' : '') + (x.price != null ? '$' + Number(x.price).toFixed(2) + ' · ' : '') + 'ERP here ' + (x.erp || 0) + '</div></div></div>';
        var others = list.filter(function (y) { return y.id !== x.id; }).slice(0, 4);
        var warn = x.strong === false ? '<div class="kx-st bad">Not a sure match: check it is the same record before you tap.</div>' : '';
        var more = others.length ? '<div class="kx-small" style="margin-top:8px">Not this one?</div>' + others.map(function (y) {
            return '<button type="button" class="kx-hit" data-pick="' + y.id + '"><b>' + esc(y.artist || '') + '</b> ' + esc(y.name) + ' <span class="kx-small">'
                + (y.exact ? '<b style="color:#2E6B2E">exact pressing</b> · ' : '') + (y.nsku ? '#' + esc(y.nsku) + ' · ' : '') + (y.kallax_key ? (y.kallax_key === KEY ? 'in this kallax' : 'in ' + esc(y.kallax_key)) : 'no kallax') + '</span></button>'; }).join('') : '';
        if (onList || k === KEY) {
            popBody.innerHTML = head + warn + (x.gone ? '<div class="kx-small" style="color:#8A5A00">' + goneLine(x.gone) + '. Here puts it back in stock and back on sale on Discogs.</div>' : '') + '<div class="kx-st" style="color:#2E6B2E;font-size:16px">Belongs in this kallax. Tap Here.</div>'
                + '<div class="kx-popbtns"><button type="button" class="go" data-a="here">Here ✓</button></div><div id="kxPopAct"></div>' + more + popBtns(false, rd);
        } else {
            popBody.innerHTML = head + warn + '<div id="kxPopAct"></div>' + more + popBtns(false, rd);
            elsewhere(x, document.getElementById('kxPopAct'), function () { popDone(null); });
        }
        popBody.onclick = function (e) {
            var b = e.target.closest('button'); if (!b) return;
            if (b.getAttribute('data-pick')) { var y = list.filter(function (z) { return String(z.id) === b.getAttribute('data-pick'); })[0]; if (y) suggest(y, list, rd); return; }
            var a = b.getAttribute('data-a');
            if (a === 'here') { addHere(x); b.disabled = true; popDone('Saved: Here ✓'); }
        };
        fetch('/reports/shelf-count/photos?ids=' + x.id, { headers: { 'Accept': 'application/json' } }).then(function (r) { return r.json(); }).then(function (pj) {
            var p = pj && pj.ok ? (pj.data || {})[x.id] : null, el = popBody.querySelector('.kx-popimg[data-id="' + x.id + '"]');
            if (el) el.innerHTML = p && p.img ? '<img src="' + esc(p.img) + '" alt="">' : '<span class="kx-small">No photo</span>';
        }, function () {});
    }
    pop.addEventListener('click', function (e) {
        var b = e.target.closest('button[data-a]'); if (!b) return;
        var a = b.getAttribute('data-a');
        if (a === 'next') { pop.style.display = 'none'; popBody.innerHTML = ''; }
        if (a === 'type') {
            var t = (popBody.querySelector('.kx-small b') || {}).textContent || '';
            camClose(); q.value = t === '?' ? '' : t.replace(' – ', ' '); q.scrollIntoView({ block: 'center' }); q.focus();
            if (q.value) q.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
        }
    });
    document.getElementById('kxCamBtn').addEventListener('click', camOpen);
    var syncBtn = document.getElementById('kxSyncBtn');
    if (syncBtn) syncBtn.addEventListener('click', function () {
        var m = document.getElementById('kxSyncMsg');
        syncBtn.disabled = true; m.textContent = 'Checking the newest Discogs listings (about 20 seconds)...';
        fetch('/reports/shelf-count/kallax/sync', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
            body: JSON.stringify({ location_id: LOC, code: KEY }) })
            .then(function (r) { return r.json(); }).then(function (j) {
                syncBtn.disabled = false; m.textContent = (j && j.msg) || 'Did not work. Try again.';
                if (j && j.ok && j.created_here > 0) { m.textContent += ' Reloading...'; setTimeout(function () { location.reload(); }, 1500); }
            }, function () { syncBtn.disabled = false; m.textContent = 'No connection. Try again.'; });
    });
    document.getElementById('kxCamClose').addEventListener('click', camClose);
    document.getElementById('kxSnap').addEventListener('click', snap);
    render();
    renderNear();
    loadPhotos(items.concat(NEAR));
})();
</script>
@endsection
