@extends('layouts.app')
@section('title', 'Count Bin')

@section('content')
<style>
.sc-wrap { max-width: 760px; margin: 0 auto; padding: 18px 16px 80px; color: #1F1B16; }
.sc-wrap h1 { font-size: 22px; font-weight: 700; margin: 4px 0; }
.sc-small { color: #2B2620; font-size: 13px; }
.sc-sticky { position: sticky; top: 0; background: #F7F4EE; padding: 8px 0; margin: 12px 0 6px; z-index: 5; }
.sc-scan { display: flex; gap: 8px; }
.sc-find { display: flex; gap: 8px; margin-top: 8px; }
.sc-find input { flex: 1; height: 44px; font-size: 17px; border: 1px solid #1F1B16; border-radius: 10px; padding: 0 12px; background: #fff; }
.sc-find .sc-btn { height: 44px; padding: 0 14px; font-size: 15px; }
.sc-scan input { flex: 1; height: 52px; font-size: 20px; border: 2px solid #1F1B16; border-radius: 12px; padding: 0 14px; }
.sc-btn { border: 0; border-radius: 10px; padding: 0 20px; height: 52px; font-size: 17px; font-weight: 700; background: #2E6B2E; color: #fff; cursor: pointer; }
.sc-btn.light { background: #F1EADF; color: #1F1B16; }
.sc-flash { min-height: 24px; font-size: 15px; font-weight: 600; }
.sc-flash.bad { color: #8E1B1B; }
.sc-flash.ok { color: #2E6B2E; }
.sc-qty { margin-left: 6px; min-width: 52px; height: 40px; border: 2px solid #2E6B2E; border-radius: 10px; background: #fff; color: #2E6B2E; font-size: 20px; font-weight: 800; cursor: pointer; vertical-align: middle; }
.sc-qin { margin-left: 6px; width: 76px; height: 40px; border: 2px solid #2E6B2E; border-radius: 10px; font-size: 20px; font-weight: 800; text-align: center; vertical-align: middle; }
.sc-flash .sc-small { font-weight: 400; }
.sc-aprice { margin-left: 8px; width: 110px; height: 40px; border: 2px solid #2E6B2E; border-radius: 10px; font-size: 18px; padding: 0 8px; vertical-align: middle; }
.sc-addbtn { margin-left: 8px; height: 40px; border: 0; border-radius: 10px; background: #2E6B2E; color: #fff; font-size: 15px; font-weight: 700; padding: 0 14px; cursor: pointer; vertical-align: middle; }
#scAdd .sc-shade { position: fixed; inset: 0; background: rgba(0,0,0,.45); z-index: 1050; display: flex; align-items: flex-end; justify-content: center; }
.sc-addbox { background: #fff; border-radius: 16px 16px 0 0; padding: 14px 16px calc(14px + env(safe-area-inset-bottom)); width: 100%; max-width: 520px; max-height: 92vh; overflow-y: auto; box-shadow: 0 -4px 20px rgba(0,0,0,.25); }
.sc-addbox h3 { margin: 0 0 8px; font-size: 18px; font-weight: 800; }
@media (min-width: 600px) { #scAdd .sc-shade { align-items: center; } .sc-addbox { border-radius: 16px; } }
.sc-addbox .row2 { display: flex; gap: 10px; align-items: flex-start; }
.sc-addbox img { width: 72px; height: 72px; object-fit: cover; border-radius: 8px; background: #F1EADF; flex: none; }
.sc-addbox label { display: block; font-size: 13px; color: #2B2620; margin: 6px 0 2px; }
.sc-addbox input { width: 100%; height: 44px; font-size: 17px; border: 1px solid #1F1B16; border-radius: 10px; padding: 0 10px; }
.sc-addbox .prices { display: flex; gap: 10px; }
.sc-addbox .prices > div { flex: 1; }
.sc-addbox .acts { display: flex; gap: 8px; margin-top: 12px; align-items: center; flex-wrap: wrap; }
.sc-addbox .acts #scAGo { flex: 1; }
.sc-item { display: flex; align-items: center; gap: 10px; background: #fff; border: 1px solid #E6DCCF; border-radius: 10px; padding: 10px 12px; margin-bottom: 6px; }
.sc-item .t { flex: 1; min-width: 0; font-size: 15px; overflow-wrap: anywhere; }
/* Buttons + count box in their own group. On phones they drop to a full-width line under the title so nothing pushes off-screen (Jon 12/9). */
.sc-acts { display: flex; align-items: center; gap: 6px; flex: none; }
.sc-acts .sc-genre, .sc-acts .sc-all { margin-right: 0; }
@media (max-width: 600px) {
  .sc-item { flex-wrap: wrap; }
  .sc-acts { flex: 1 0 100%; justify-content: flex-end; flex-wrap: wrap; }
  .sc-acts .sc-genre, .sc-acts .sc-all { padding: 0 8px; font-size: 13px; }
  .sc-acts .sc-n { width: 58px; }
}
.sc-item .n { font-size: 22px; font-weight: 800; min-width: 34px; text-align: center; }
.sc-item.seen { border-color: #2E6B2E; background: #F2FAF2; }
.sc-old { color: #8E1B1B; font-weight: 700; }
.sc-item.none { border-color: #8E1B1B; background: #FBF1F1; }
.sc-item.none .n { font-size: 15px; color: #8E1B1B; }
.sc-n { width: 64px; height: 44px; border-radius: 10px; border: 2px solid #1F1B16; font-size: 20px; font-weight: 800; text-align: center; }
.sc-item.none .sc-n { border-color: #8E1B1B; color: #8E1B1B; }
.sc-pm { width: 44px; height: 44px; border-radius: 10px; border: 1px solid #E1D7C4; background: #fff; font-size: 22px; font-weight: 700; cursor: pointer; }
.sc-h { font-size: 13px; text-transform: uppercase; letter-spacing: .04em; color: #2B2620; margin: 16px 0 6px; }
#scCam { width: 100%; max-width: 420px; margin: 6px 0; display: none; position: relative; }
#scCam video { width: 100%; display: block; border-radius: 10px; background: #000; }
#scCam .sc-aim { position: absolute; left: 6%; right: 6%; top: 50%; height: 2px; background: #E0342B; box-shadow: 0 0 6px #E0342B; }
#scCam .sc-camhint { position: absolute; left: 0; right: 0; bottom: 6px; text-align: center; color: #fff; font-size: 13px; text-shadow: 0 1px 2px #000; }
.sc-restlist { max-height: 42vh; overflow-y: auto; border: 1px solid #E6DCCF; border-radius: 8px; margin: 10px 0; }
.sc-restlist div { padding: 7px 10px; border-top: 1px solid #F3ECE1; font-size: 14px; }
.sc-restlist div:first-child { border-top: 0; }
@media (max-width: 600px) { .sc-bottom.sealed { flex-wrap: wrap; gap: 8px; } .sc-bottom.sealed #scProg { flex-basis: 100%; text-align: center; } .sc-bottom.sealed .sc-btn { flex: 1; height: 48px; padding: 0 8px; font-size: 15px; } }
/* Ask the ERP button sat on top of Done (Jon 11/8): lift it above the bottom bar on this page. */
#erp-help-launcher { bottom: 130px !important; }
.sc-bottom { position: fixed; left: 0; right: 0; bottom: 0; background: #fff; border-top: 2px solid #2E6B2E; padding: 10px 16px; display: flex; gap: 14px; justify-content: center; align-items: center; z-index: 10; }
#scProg { font-size: 15px; color: #1F1B16; }
.sc-sum td { padding: 6px 8px; border-top: 1px solid #F3ECE1; font-size: 14px; }
.miss { color: #8E1B1B; font-weight: 700; }
.sc-how { background: #fff; border: 1px solid #E6DCCF; border-radius: 10px; padding: 10px 14px; margin: 8px 0; font-size: 15px; color: #1F1B16; }
.sc-how ol { margin: 6px 0 0 18px; padding: 0; }
.sc-how li { margin-bottom: 4px; }
.sc-zero { border-color: #8E1B1B !important; color: #8E1B1B !important; }
.sc-genre { height: 44px; border-radius: 10px; border: 1px solid #E1D7C4; background: #fff; color: #1F1B16; font-size: 14px; padding: 0 10px; cursor: pointer; margin-right: 6px; }
.sc-gsel { display: block; margin-top: 6px; height: 40px; font-size: 15px; border: 2px solid #1F1B16; border-radius: 8px; padding: 0 8px; max-width: 100%; }
.sc-moved { color: #2E6B2E; font-weight: 700; }
.sc-nform { margin-top: 6px; }
.sc-nform label { display: block; font-size: 13px; color: #6B6257; margin-top: 4px; }
.sc-nform input { display: block; width: 100%; max-width: 420px; height: 40px; font-size: 16px; border: 2px solid #1F1B16; border-radius: 8px; padding: 0 8px; }
.sc-nsave { margin-top: 6px; height: 40px; border-radius: 8px; border: 0; background: #1F1B16; color: #fff; font-size: 15px; font-weight: 700; padding: 0 14px; cursor: pointer; }
.sc-prev { color: #8A4B00; font-weight: 700; }
.sc-all { height: 44px; border-radius: 10px; border: 1px solid #2E6B2E; background: #fff; color: #2E6B2E; font-size: 14px; font-weight: 700; padding: 0 10px; cursor: pointer; margin-right: 6px; }
.sc-ph { flex: none; width: 64px; text-align: center; }
.sc-ph img, .sc-ph .sc-noph { width: 64px; height: 64px; object-fit: cover; border-radius: 6px; background: #F1EADF; display: block; }
.sc-ph .sc-noph { font-size: 11px; color: #6B6257; display: flex; align-items: center; justify-content: center; line-height: 1.2; }
.sc-wph { margin-top: 4px; width: 64px; border: 1px solid #8E1B1B; border-radius: 6px; background: #fff; color: #8E1B1B; font-size: 11px; font-weight: 700; padding: 3px 0; cursor: pointer; }
.sc-pgrid { display: grid; grid-template-columns: repeat(auto-fill, minmax(96px, 1fr)); gap: 8px; margin: 8px 0; }
.sc-pgrid button { border: 2px solid #E6DCCF; border-radius: 8px; background: #fff; padding: 4px; cursor: pointer; text-align: left; font-size: 11px; line-height: 1.2; color: #1F1B16; }
.sc-pgrid button:hover { border-color: #2E6B2E; }
.sc-pgrid img { width: 100%; height: 110px; object-fit: contain; background: #F1EADF; border-radius: 6px; display: block; margin-bottom: 3px; }
.sc-nosold { color: #B91C1C; font-weight: 800; }
.sc-never { display: inline-block; background: #FCE9B8; color: #1F1B16; font-weight: 800; border-radius: 6px; padding: 2px 8px; margin: 2px 0; }
.sc-dg { color: #1D4ED8; font-weight: 800; }
.sc-dgmv { margin-top: 4px; height: 34px; font-size: 14px; border: 1px solid #1D4ED8; color: #1D4ED8; background: #fff; border-radius: 8px; padding: 0 10px; font-weight: 700; }
.sc-fixnote { background: #fff; border: 2px solid #1F1B16; border-left: 8px solid #1F1B16; border-radius: 10px; padding: 12px 16px; margin: 0 0 12px; font-size: 16px; line-height: 1.45; color: #1F1B16; }
</style>
<div class="sc-wrap">
    <a class="sc-small" href="/reports/shelf-count?location_id={{ $loc }}&kind={{ $kind }}">Back to bins</a>
    <h1>{{ $kindLabel }} / {{ $name }}</h1>
    <div class="sc-fixnote"><b style="color:#B91C1C">If the record is in the wrong bin in the ERP, please fix it!</b> Tap <b>Genre</b> and pick the right one, so we know exactly where to find things.</div>
    <div class="sc-how">
        <b>How to count ({{ count($items) }} titles)</b>
        <ol>
            @if ($sealed)
            <li><b>Scan every record in this section</b>, every copy. Include any on the walls or in the window.</li>
            <li><b>Every scan saves by itself.</b> Stop any time and tap <b>Save, finish later</b>. Open this section again on any phone or computer and keep going.</li>
            <li>All scanned? Tap <b>Finished: remove unscanned</b>. It shows you what wasn't scanned and takes it all out of stock at once, so you don't need to mark each one None. Nothing is removed until you do this.</li>
            @else
            <li>Go down the list as you flip through the bin.</li>
            <li>Tap <b>All here</b>, or type how many you see.</li>
            <li><b>If a title shows in a bin in the ERP but it is not physically there, please tap None to mark it 0.</b></li>
            @endif
            <li>Record not on the list? Scan its barcode or type the Nivessa SKU from its sticker (like EKS-75022) in the box and press Enter. It gets added and counted here.</li>
            <li>If a record was already counted in another bin this week, or you have more than the ERP says, it asks you first so nothing gets counted twice.</li>
            @can('product.update')<li>Title or artist spelled wrong? Tap <b>Edit</b> on that record, fix it and tap Save. It saves right away and updates the website.</li>@endcan
            @if(count((array) $genres))<li>Wrong genre? Tap <b>Genre</b> on that record and pick the right one. It saves right away.</li>@endif
            @if (!$sealed)<li>Tap the green <b>Done</b> button at the bottom. It saves and takes you back to the bins for the next one. Anything short goes on the Missing list.</li>@endif
        </ol>
    </div>
    <div class="sc-sticky">
    <div class="sc-scan">
        <input id="scQ" type="text" placeholder="{{ $sealed ? 'Scan here' : 'Not on the list? Scan or type its Nivessa SKU' }}" autocomplete="off">
        <button class="sc-btn light" id="scCamBtn" type="button">Camera</button>
    </div>
    <div class="sc-find">
        <input id="scFind" type="search" placeholder="Search this list (artist, title, SKU)" autocomplete="off" enterkeyhint="go">
        <button class="sc-btn light" id="scFindClear" type="button" style="display:none;">Clear</button>
    </div>
    </div>
    <div id="scCam"></div>
    <div class="sc-flash" id="scFlash"></div>
    <div id="scAdd"></div>
    <div id="scChoices"></div>
    <div class="sc-h" style="display:flex;justify-content:space-between;align-items:center;gap:8px;">In this bin (ERP list)
        <select id="scSort" style="height:36px;font-size:15px;border:1px solid #E1D7C4;border-radius:8px;padding:0 8px;font-weight:400;">
            <option value="artist">Sort: Artist</option><option value="title">Sort: Title</option><option value="bin">Sort: Bin spot</option>
        </select></div>
    <div id="scList"></div>
    <div class="sc-h" id="scExtraH" style="display:none;">Found here but the ERP had it somewhere else</div>
    <div id="scExtra"></div>
    <div class="sc-small" id="scOnDg" style="display:none;margin-top:14px;color:#555;"></div>
    <div id="scSummary"></div>
</div>
<div class="sc-bottom{{ $sealed ? ' sealed' : '' }}"><span class="sc-small" id="scProg" style="align-self:center;"></span>@if ($sealed)<button class="sc-btn light" id="scLater" type="button">Save, finish later</button><button class="sc-btn" id="scFinish" type="button">Finished: remove unscanned</button>@else<button class="sc-btn" id="scFinish" type="button">Done: save, next bin</button>@endif</div>
@endsection

@section('javascript')
<script src="https://cdn.jsdelivr.net/npm/barcode-detector@3.2.2/dist/iife/ponyfill.min.js"></script>
<script>
(function () {
    var csrf = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
    var LOC = {{ (int) $loc }}, KIND = @json($kind), CAN_ADD = {{ auth()->user()->can('product.create') ? 'true' : 'false' }}, CAN_EDIT = {{ auth()->user()->can('product.update') ? 'true' : 'false' }};
    var items = @json($items);
    // Already moved to Discogs Warehouse (Jon 12/15): not in the store bins, so off the count list.
    var onDiscogs = items.filter(function (i) { return i.dg && i.dg.wh > 0; });
    items = items.filter(function (i) { return !(i.dg && i.dg.wh > 0); });
    var GENRES = @json($genres), SUB = {{ (int) $sub }}, VINYL = @json($vinylCats ?? []), POSTER = @json($posterCats ?? []);
    var BIN_KEY = @json($binKey), BIN_LABEL = @json($binLabel);
    var DG_LOC = @json($dgLocName ?? '');
    // Sealed sections (Sarah 12/24): each scan is saved on the server; Finished takes out what wasn't scanned.
    var SEALED = @json($sealed), PASS = @json($pass), CLIENT = Math.random().toString(36).slice(2) + Date.now().toString(36);
    var unsent = {}, base = {}, erpAt = {}, sending = false, sendFail = '', idle = [];
    var byId = {}, count = {}, touched = {}, extra = [], moved = {}, editing = null, naming = null, renamed = {};
    // another: said "another copy" for a title counted in a different bin; overOk: highest count okayed above the ERP.
    var another = {}, overOk = {}, lastDialog = 0;
    items.forEach(function (i) { byId[i.id] = i; count[i.id] = 0; erpAt[i.id] = i.erp; });
    function d8(t) { var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(t || ''); return m ? m[2] + '/' + m[3] + '/' + m[1].slice(2) : (t || ''); }
    function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
    function label(i) { return (i.artist && (i.name || '').toLowerCase().indexOf(String(i.artist).toLowerCase()) === -1 ? i.artist + ' - ' : '') + i.name; }
    // Nivessa SKU (shelf sticker) + price + UPC, so you can tell which copy you're holding (Jon 11/9).
    function ids(i) {
        var p = [];
        if (i.nsku) p.push('#' + esc(i.nsku));
        if (i.price != null && i.price !== '') p.push('<b>$' + esc(Number(i.price).toFixed(2)) + '</b>');
        if (i.sku && String(i.sku) !== String(i.nsku || '')) p.push('UPC ' + esc(i.sku));
        return p.join(' · ');
    }
    function row(i) {
        var n = count[i.id] || 0, none = touched[i.id] && !n;
        return '<div class="sc-item' + (n ? ' seen' : '') + (none ? ' none' : '') + '" data-id="' + i.id + '">' + photo(i) + '<div class="t">' + esc(label(i))
            + (i.nosold ? '<div class="sc-small sc-nosold">Artist never sold</div>' : '')
            // Used item no store has ever counted (Sarah 12/23); goes away once it's counted.
            + (i.never && !touched[i.id] ? '<div><span class="sc-small sc-never">Never counted before</span></div>' : '') + dgLine(i) + '<div class="sc-small">' + (ids(i) ? ids(i) + ', ' : '') + (i.bin ? esc(i.bin) + ', ' : '') + 'ERP ' + (i.erp != null ? i.erp : '-') + (none ? ', marked none here' : (touched[i.id] ? '' : (i.never || (i.cnt && i.cnt.recent && !elsewhere(i)) ? '' : ', not counted yet'))) + '</div>'
            + (i.days != null ? '<div class="sc-small">' + i.days + ' day' + (i.days === 1 ? '' : 's') + ' in store' + (i.days > 365 ? ' <span class="sc-old">⚠ Over 1 year: consider markdown or marketplaces</span>' : '') + '</div>' : '')
            + prevLine(i)
            + (moved[i.id] ? '<div class="sc-small sc-moved">Genre changed to ' + esc(moved[i.id]) + '</div>' : '')
            + (renamed[i.id] ? '<div class="sc-small sc-moved">Name fixed</div>' : '')
            + (editing === i.id ? genreSelect(i) : '') + (naming === i.id ? nameForm(i) : '') + '</div>'
            + '<div class="sc-acts">' + (CAN_EDIT ? '<button class="sc-genre sc-edit" type="button">Edit</button>' : '')
            + (GENRES[i.cat] ? '<button class="sc-genre" type="button">Genre</button>' : '')
            + (i.erp > 0 && i.erp <= 2 && !(touched[i.id] && n === Math.round(i.erp)) ? '<button class="sc-all" type="button">All here</button>' : '')
            + (!none ? '<button class="sc-all sc-zero" type="button">None</button>' : '')
            + '<input class="sc-n" type="number" inputmode="numeric" enterkeyhint="next" min="0" step="1" aria-label="Copies here" placeholder="#" value="' + (touched[i.id] ? n : '') + '"></div></div>';
    }
    // On Discogs but still in this store's stock (Jon 12/15): tag it + one tap moves the copy to Discogs Warehouse.
    function mvLabel(i) { return 'Move to ' + (i.dg && i.dg.kallax ? esc(i.dg.kallax) : esc(DG_LOC)); }
    function dgLine(i) {
        if (!i.dg || !(i.erp > 0)) return '';
        var where = i.dg.kallax ? ' (' + esc(i.dg.kallax) + ')' : '';
        // Discogs copy already moved out (Jon 12/15): this is a second, separate copy, so count it like any other.
        // Button names the kallax (Jon 12/15): "Move to PICO30". Found in the bin? Take it there, then tap. Not here? It's likely already there: tap.
        return '<div class="sc-small sc-dg">' + (i.dg.listed ? 'Listed on Discogs' : 'Has a Discogs kallax') + where + ', but the ERP still has it in this store.'
            + ' Found it here? Take it to ' + (i.dg.kallax ? esc(i.dg.kallax) : 'its kallax') + ' and tap below. Not here? It is probably already there: tap below.</div>'
            + (CAN_EDIT && DG_LOC ? '<button class="sc-dgmv" type="button">' + mvLabel(i) + '</button>' : '');
    }
    // The photo nivessa.com shows (Jon 12/8). Wrong? Tap Wrong photo: it comes off the website right away.
    var PH = {}, phAsked = {}, phTimer = null;
    function photo(i) {
        var p = PH[i.id];
        if (p === undefined) return '<div class="sc-ph"><div class="sc-noph">...</div></div>';
        if (!p || !p.img) return '<div class="sc-ph"><div class="sc-noph">' + (p && p.rejected ? 'Photo removed' : (p === null ? 'Not on website' : 'No photo')) + '</div></div>';
        return '<div class="sc-ph"><a href="' + esc(p.img) + '" target="_blank" rel="noopener"><img src="' + esc(p.img) + '" alt="" loading="lazy"></a>'
            + (CAN_EDIT ? '<button class="sc-wph" type="button">Wrong photo</button>' : '') + '</div>';
    }
    function needPhotos() {
        var want = items.concat(extra).map(function (i) { return i.id; }).filter(function (id) { return id && !phAsked[id]; });
        if (!want.length || phTimer) return;
        phTimer = setTimeout(function () {
            phTimer = null;
            var batch = items.concat(extra).map(function (i) { return i.id; }).filter(function (id) { return id && !phAsked[id]; }).slice(0, 1500);
            batch.forEach(function (id) { phAsked[id] = true; });
            if (!batch.length) return;
            fetch('/reports/shelf-count/photos?ids=' + batch.join(','), { headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.json(); }).then(function (j) {
                    batch.forEach(function (id) { PH[id] = j.ok ? ((j.data || {})[id] || null) : { img: null }; });
                    render();
                }, function () { batch.forEach(function (id) { PH[id] = { img: null }; }); render(); });
        }, 50);
    }
    // Used/sealed vinyl (Jon 12/9): ask for the right Discogs release, then import its cover.
    function releaseId(v) { var m = String(v || '').match(/release\/(\d+)/i) || String(v || '').trim().replace(/^\[?r/i, '').match(/^(\d+)\]?$/); return m ? +m[1] : 0; }
    function itemById(id) { return items.concat(extra).filter(function (i) { return i.id === id; })[0]; }
    // Non-vinyl Wrong photo (Jon 12/10): posters search posterswholesale.com; anything else
    // gets a Temu search button + paste a photo link. Remove only is still there.
    function photoPicker(id, btn, it) {
        var box = document.getElementById('scAdd'), f = document.getElementById('scFlash');
        var name = it ? label(it) : '', isPoster = !!(it && POSTER.indexOf(+it.cat) !== -1);
        var post = function (url, body) { return fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' }, body: JSON.stringify(body) }).then(function (r) { return r.json(); }); };
        box.innerHTML = '<div class="sc-shade"><div class="sc-addbox"><h3>Wrong photo</h3><div class="sc-small">' + esc(name) + '</div>'
            + (isPoster ? '<label>Search posterswholesale.com</label><div style="display:flex;gap:8px"><input id="scPQ" type="search" value="' + esc(name) + '"><button class="sc-addbtn" id="scPGo" type="button" style="margin:0">Search</button></div><div id="scPRes" class="sc-small"></div>'
                : '<a class="sc-btn light" style="display:flex;align-items:center;justify-content:center;height:44px;margin-top:8px;text-decoration:none" target="_blank" rel="noopener" href="https://www.temu.com/search_result.html?search_key=' + encodeURIComponent(name) + '">Search Temu for this</a>'
                  + '<div class="sc-small" style="margin-top:4px">Find the right one, press and hold its photo, pick <b>Copy image address</b> (or copy the page link), then paste it here.</div>')
            + '<label>' + (isPoster ? 'Or paste' : 'Paste') + ' a photo link</label><div style="display:flex;gap:8px"><input id="scPUrl" type="url" placeholder="https://..."><button class="sc-addbtn" id="scPUse" type="button" style="margin:0">Use</button></div>'
            + '<div class="sc-flash" id="scPMsg"></div>'
            + '<div class="acts"><button class="sc-btn light" id="scPRemove" type="button" style="height:44px;font-size:15px">Just remove the photo</button><button class="sc-btn light" id="scPClose" type="button" style="height:44px;font-size:15px">Cancel</button></div></div></div>';
        var msg = document.getElementById('scPMsg'), busy = false;
        function close() { box.innerHTML = ''; }
        function useUrl(u) {
            if (busy) return; busy = true; msg.className = 'sc-flash'; msg.textContent = 'Saving the new photo...';
            post('/reports/shelf-count/set-photo', { product_id: id, image_url: u }).then(function (j) {
                busy = false;
                if (!j.ok) { msg.className = 'sc-flash bad'; msg.textContent = j.msg || 'Could not save that photo.'; return; }
                close(); PH[id] = { img: u }; delete phAsked[id]; render();
                f.className = 'sc-flash ok'; f.textContent = 'New photo saved. It is on the website now.';
            }, function () { busy = false; msg.className = 'sc-flash bad'; msg.textContent = 'Could not save. Check the connection.'; });
        }
        function search() {
            var q = document.getElementById('scPQ').value.trim(), res = document.getElementById('scPRes');
            if (!q) return; res.textContent = 'Searching...';
            fetch('/reports/shelf-count/poster-search?q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } }).then(function (r) { return r.json(); }).then(function (j) {
                if (!j.ok) { res.textContent = j.msg || 'Search failed.'; return; }
                if (!(j.items || []).length) { res.textContent = 'Nothing found. Try fewer words (like just the band or movie).'; return; }
                res.innerHTML = 'Tap the right poster:<div class="sc-pgrid">' + j.items.map(function (x, n) { return '<button type="button" data-n="' + n + '"><img src="' + esc(x.thumb) + '" alt="" loading="lazy">' + esc(x.title) + '</button>'; }).join('') + '</div>';
                res.onclick = function (e) { var b = e.target.closest('button[data-n]'); if (b) useUrl(j.items[+b.getAttribute('data-n')].img); };
            }, function () { res.textContent = 'Search failed. Check the connection.'; });
        }
        if (isPoster) {
            document.getElementById('scPGo').addEventListener('click', search);
            document.getElementById('scPQ').addEventListener('keydown', function (e) { if (e.key === 'Enter') search(); });
            search();
        }
        document.getElementById('scPUse').addEventListener('click', function () { var u = document.getElementById('scPUrl').value.trim(); if (u) useUrl(u); });
        document.getElementById('scPClose').addEventListener('click', close);
        document.getElementById('scPRemove').addEventListener('click', function () {
            if (busy) return; busy = true; msg.className = 'sc-flash'; msg.textContent = 'Removing...';
            post('/reports/shelf-count/wrong-photo', { product_id: id }).then(function (j) {
                busy = false;
                if (!j.ok) { msg.className = 'sc-flash bad'; msg.textContent = j.msg || 'Could not remove the photo.'; return; }
                close(); PH[id] = { img: null, rejected: true }; render(); f.className = 'sc-flash ok'; f.textContent = 'Photo removed from the website.';
            }, function () { busy = false; msg.className = 'sc-flash bad'; msg.textContent = 'Could not remove. Check the connection.'; });
        });
    }
    function wrongPhoto(btn) {
        var id = +btn.closest('.sc-item').getAttribute('data-id'), f = document.getElementById('scFlash'), it = itemById(id), rid = 0;
        if (it && VINYL.indexOf(+it.cat) !== -1) {
            var v = prompt('Wrong photo. Paste the Discogs release ID or link for this exact record and we\'ll import the right cover.\n\nLeave blank to just remove the photo.', '');
            if (v === null) return;
            if (String(v).trim() !== '') { rid = releaseId(v); if (!rid) { f.className = 'sc-flash bad'; f.textContent = 'That is not a Discogs release ID or link (example: discogs.com/release/1234567).'; return; } }
        } else { photoPicker(id, btn, it); return; }
        btn.disabled = true; btn.textContent = rid ? 'Importing...' : 'Removing...';
        var fail = function (msg) { btn.disabled = false; btn.textContent = 'Wrong photo'; f.className = 'sc-flash bad'; f.textContent = msg; };
        var post = function (url, body) { return fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' }, body: JSON.stringify(body) }).then(function (r) { return r.json(); }); };
        post('/reports/shelf-count/wrong-photo', { product_id: id }).then(function (j) {
            if (!j.ok) return fail(j.msg || 'Could not remove the photo.');
            PH[id] = { img: null, rejected: true };
            if (!rid) { render(); f.className = 'sc-flash ok'; f.textContent = 'Photo removed from the website.'; return; }
            render(); f.className = 'sc-flash'; f.textContent = 'Old photo removed. Importing the cover from Discogs release ' + rid + '...';
            return post('/product/' + id + '/discogs-release-id', { release_id: rid }).then(function (k) {
                var got = k && k.success && (k.imported || []).indexOf('cover art') !== -1;
                if (!got) { f.className = 'sc-flash bad'; f.textContent = 'Old photo removed, but no cover came from Discogs release ' + rid + (k && k.msg ? ' (' + k.msg + ')' : '') + '.'; return; }
                f.className = 'sc-flash ok'; f.textContent = 'New cover imported from Discogs' + (k.release_label ? ': ' + k.release_label : '') + '. It is on the website now.';
                delete PH[id]; delete phAsked[id]; needPhotos(); render();
            }, function () { f.className = 'sc-flash bad'; f.textContent = 'Old photo removed, but the Discogs import did not go through. Check the connection.'; });
        }, function () { fail('Could not remove the photo. Check the connection.'); });
    }
    // Last saved count of this title at this store, and where (Jon 11/8).
    function elsewhere(i) { var c = i.cnt; return !!(c && c.recent && c.bin_key && c.bin_key !== BIN_KEY); }
    function prevLine(i) {
        var c = i.cnt; if (!c || !c.at) return '';
        if (elsewhere(i)) return '<div class="sc-small sc-prev">Already counted ' + d8(c.at) + ' in ' + esc(c.bin) + ' (' + c.qty + ')' + (another[i.id] ? ', counting another copy here' : '') + '</div>';
        // Counted in this bin recently (Sarah 11/12: overview said counted, bin said "not counted yet").
        if (c.recent && !touched[i.id]) return '<div class="sc-small sc-prev" style="color:#2E6B2E;font-weight:700;">Counted ' + d8(c.at) + (c.by ? ' by ' + esc(c.by) : '') + ': ' + c.qty + (c.qty === 1 ? ' copy' : ' copies') + '. Count again only if it changed.</div>';
        return '';
    }
    // Wrong genre (Sarah 10/21): pick another genre of the same format. Saves at once.
    function genreSelect(i) {
        return '<select class="sc-gsel"><option value="">Move to genre...</option>' + GENRES[i.cat].map(function (g) {
            return '<option value="' + g.id + '"' + (g.id === (i.sub || SUB) ? ' disabled' : '') + '>' + esc(g.name) + (g.id === (i.sub || SUB) ? ' (now)' : '') + '</option>';
        }).join('') + '</select>';
    }
    // Misspelled title/artist (Clarissa 11/12, "AVRIL LAGIGNE"): fix it here. Saves at once.
    function nameForm(i) {
        return '<div class="sc-nform"><label>Artist</label><input class="sc-nart" type="text" autocomplete="off" autocapitalize="words" value="' + esc(i.artist || '') + '">'
            + '<label>Title</label><input class="sc-nname" type="text" autocomplete="off" autocapitalize="words" value="' + esc(i.name || '') + '">'
            + '<button class="sc-nsave" type="button">Save</button></div>';
    }
    function saveName(box) {
        var it = byId[box.closest('.sc-item').getAttribute('data-id')], f = document.getElementById('scFlash'), btn = box.querySelector('.sc-nsave');
        if (!it) { extra.forEach(function (x) { if (String(x.id) === box.closest('.sc-item').getAttribute('data-id')) it = x; }); }
        var nm = box.querySelector('.sc-nname').value.trim(), ar = box.querySelector('.sc-nart').value.trim();
        if (!nm) { f.className = 'sc-flash bad'; f.textContent = 'The title can\'t be blank.'; return; }
        btn.disabled = true; btn.textContent = 'Saving...';
        fetch('/reports/shelf-count/name', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
            body: JSON.stringify({ product_id: it.id, name: nm, artist: ar }) })
            .then(function (r) { return r.json(); }).then(function (j) {
                if (!j.ok) { btn.disabled = false; btn.textContent = 'Save'; f.className = 'sc-flash bad'; f.textContent = j.msg || 'Could not save the name.'; return; }
                it.name = j.name; it.artist = j.artist; renamed[it.id] = true; naming = null; render();
                f.className = 'sc-flash ok'; f.textContent = 'Saved: ' + label(it);
            }, function () { btn.disabled = false; btn.textContent = 'Save'; f.className = 'sc-flash bad'; f.textContent = 'Could not save the name. Check the connection.'; });
    }
    // Sort the list the way the shelf is laid out (Sarah 10/20): artist,
    // title or bin spot. Choice remembered on this device.
    var SORT_KEY = 'shelfcount:sort';
    // People are filed by last name like the shelf (Sarah 10/21): "Bob Dylan"
    // sorts as "Dylan Bob", "Tom Petty & The Heartbreakers" as "Petty Tom".
    // The ERP doesn't know person vs band, so only flip 2-3 word names that
    // start with a common first name; bands that do are listed in NOT_PEOPLE.
    var FIRST = ('aaron adam al alan albert alex alice alicia amy andre andrew andy angel angie ann anna anne annie anthony antonio archie aretha art arthur barbara barry ben benny bernard bert bessie beth betty bill billie billy bing blake bo bob bobbie bobby bonnie brad brandon brenda brian bruce bruno bryan bud buddy burt carl carla carlos carly carol carole caroline carrie cass cat celine charles charley charlie chet chris christina christine chuck cindy claire clarence cliff clint cole colin connie conway cyndi dan daniel danny darlene dave david dean debbie dee del dennis diana diane dick dinah dion dolly don donald donna donny doris dorothy doug duane dusty dwight earl ed eddie eddy edgar edith edward elizabeth ella ellie elton elvis emily emmylou eric erykah etta eva frank frankie fred freddie freddy gary gene george gil gilbert gladys glen glenn gloria gordon grace graham greg gregory gwen hank harold harry hayley helen herb herbie howard ian ike irma isaac isaiah jack jackie jackson jake james jamie jan jane janet janis jason jay jean jeff jeffrey jennifer jenny jerry jessica jesse jill jim jimi jimmie jimmy jo joan joanna joe joel john johnnie johnny jon jonathan joni joseph josh joshua judy julia julian julie justin karen kate katie kay keith kelly ken kenny kevin kim kirk kris kurt kylie lana larry laura lauren lee lena lenny leon leonard les leslie lily linda lionel liz lloyd lou louis lucinda lucy luke lyle mac marc marcus margo maria mariah marian marianne mark marshall martha martin marty marvin mary matt matthew maurice max mel melanie melissa merle michael mick mickey miguel mike miles miley minnie miriam mitch molly muddy nancy nat natalie neil nick nicky nina nora norah norman otis pat patrick patsy patti patty paul paula peggy percy pete peter phil philip phoebe quincy rachel randy ray rick ricky rita rob robert roberta robbie robin rod roger ron ronnie rosanne rose roy ruby rufus russell ruth ry ryan sam sammy sarah scott sean shania sharon sheryl shirley simon sonny stan stephen steve steven stevie sue susan suzanne taylor ted teddy terry thelma thomas tim tina toby todd tom tommy tony townes tracy van vance vern vic victor vince walter warren wayne wendy wes whitney will william willie wilson woody yoko zach').split(' ');
    var NOT_PEOPLE = ['joy division', 'jethro tull', 'molly hatchet', 'van halen', 'ben folds five', 'billy talent', 'tom tom club', 'mac demarco band', 'marshall tucker band', 'lucy dacus band', 'archie bronson outfit', 'joe jackson band'];
    function fileAs(artist) {
        var full = String(artist || '').replace(/\s*\(\d+\)\s*$/, '').trim();
        var lead = full.split(/\s*(?:&|\+|,|\/)\s*|\s+(?:and|with|feat\.?|featuring|ft\.?|x)\s+/i)[0].trim();
        if (NOT_PEOPLE.indexOf(lead.toLowerCase()) !== -1 || NOT_PEOPLE.indexOf(full.toLowerCase()) !== -1) return full;
        var w = lead.split(/\s+/), sfx = /^(jr\.?|sr\.?|ii|iii|iv)$/i.test(w[w.length - 1]) ? w.pop() : '';
        if (w.length < 2 || w.length > 3 || FIRST.indexOf(w[0].toLowerCase()) === -1 || /\d|band$|group$|orchestra$|trio$|quartet$/i.test(lead)) return full;
        var last = w.pop();
        return last + ' ' + w.join(' ') + (sfx ? ' ' + sfx : '') + full.slice(lead.length);
    }
    function sortKey(i, by) {
        var a = i.artist ? fileAs(i.artist) : String(i.name || ''), t = String(i.name || '');
        return (by === 'title' ? t : by === 'bin' ? (i.bin || '~') + ' ' + a : a + ' ' + t).toLowerCase().replace(/^the\s+/, '');
    }
    function sortItems(by) {
        items.sort(function (x, y) { return sortKey(x, by).localeCompare(sortKey(y, by), undefined, { numeric: true }); });
    }
    var sortSel = document.getElementById('scSort');
    try { sortSel.value = localStorage.getItem(SORT_KEY) || 'artist'; } catch (e) {}
    sortItems(sortSel.value);
    sortSel.addEventListener('change', function () { try { localStorage.setItem(SORT_KEY, sortSel.value); } catch (e) {} sortItems(sortSel.value); render(); });
    function render() {
        // Keep the cursor in the box she moved to while the list redraws.
        var ae = document.activeElement, keep = ae && ae.classList && ae.classList.contains('sc-n') ? ae.closest('.sc-item').getAttribute('data-id') : null;
        var shown = items.filter(matches);
        document.getElementById('scList').innerHTML = shown.length ? shown.map(row).join('') : (findQ ? '<div class="sc-small">Nothing on this list matches "' + esc(findQ) + '". Not on the list? Scan it in the box above.</div>' : '');
        if (pendingFocus) setTimeout(focusPending, 0);
        else if (keep) setTimeout(function () { var el = document.querySelector('.sc-item[data-id="' + keep + '"] .sc-n'); if (el) el.focus(); }, 0);
        var shownX = extra.filter(matches);
        document.getElementById('scExtraH').style.display = shownX.length ? '' : 'none';
        document.getElementById('scExtra').innerHTML = shownX.map(row).join('');
        var seen = items.filter(function (i) { return count[i.id] > 0; }).length, done = items.filter(function (i) { return touched[i.id]; }).length;
        needPhotos();
        if (SEALED) document.getElementById('scProg').textContent = passLine(); else document.getElementById('scProg').textContent = done + ' of ' + items.length + ' titles counted (' + seen + ' found). Counts save when you tap Done. Genre changes save right away.'
            + (findQ ? ' Showing ' + shown.length + ' matching "' + findQ + '".' : '');
    }
    // Search this list as you type (Sarah 11/3). Every word has to match
    // somewhere in artist, title, SKU or bin spot; accents ignored.
    var findQ = '', findWords = [];
    function fold(t) { return String(t == null ? '' : t).toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/g, ' '); }
    function matches(i) {
        if (!findWords.length) return true;
        var hay = ' ' + fold([i.artist, i.artist ? fileAs(i.artist) : '', i.name, i.sku, i.nsku, i.bin].join(' ')) + ' ';
        return findWords.every(function (w) { return hay.indexOf(w) !== -1; });
    }
    var findEl = document.getElementById('scFind'), findClr = document.getElementById('scFindClear');
    function setFind(v) {
        findQ = v.trim(); findWords = fold(findQ).split(' ').filter(Boolean);
        findClr.style.display = findQ ? '' : 'none';
        render();
    }
    findEl.addEventListener('input', function () { setFind(findEl.value); });
    findEl.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { findEl.value = ''; setFind(''); return; }
        // Enter jumps to the first match's count box.
        if (e.key === 'Enter') { e.preventDefault(); var b = document.querySelector('#scList .sc-n, #scExtra .sc-n'); if (b) { b.focus(); b.scrollIntoView({ block: 'center', behavior: 'smooth' }); } }
    });
    findClr.addEventListener('click', function () { findEl.value = ''; setFind(''); findEl.focus(); });
    // Opened from the Shelf Count home search (Jon 12/8): start filtered to that artist/title.
    try { var pf = new URLSearchParams(location.search).get('find'); if (pf) { findEl.value = pf; setTimeout(function () { setFind(pf); }, 0); } } catch (e) {}
    // Draft kept on this device after every scan, so closing the tab, a
    // dead battery or a refresh never loses a half-counted bin (Sarah 10/14).
    var DRAFT = 'shelfcount:' + LOC + ':{{ $kind }}:{{ (int) request('sub') }}', saved = true;
    function keepDraft() {
        saved = false;
        try { localStorage.setItem(DRAFT, JSON.stringify({ count: count, touched: touched, extra: extra, another: another, overOk: overOk, unsent: SEALED ? unsent : undefined, at: Date.now() })); } catch (e) {}
    }
    // ---- Sealed: save every scan as it happens ----
    function passLine() {
        var n = 0, c = 0, left = items.filter(function (i) { return !touched[i.id]; }).length;
        Object.keys(touched).forEach(function (k) { if (touched[k] && count[k] > 0) { n++; c += count[k]; } });
        return 'Scanned ' + n + (n === 1 ? ' title' : ' titles') + ' (' + c + (c === 1 ? ' copy' : ' copies') + '). ' + left + ' on the list not scanned. '
            + (sendFail || (Object.keys(unsent).length ? 'Saving...' : n ? 'All scans saved.' : '')) + (findQ ? ' Showing matches for "' + findQ + '".' : '');
    }
    function progress(id) { if (!SEALED) return; unsent[id] = true; setTimeout(pump, 0); }
    function pump() {
        if (!SEALED || sending) return;
        var id = Object.keys(unsent)[0];
        if (id === undefined) { saved = true; sendFail = ''; try { localStorage.removeItem(DRAFT); } catch (e) {} idle.splice(0).forEach(function (f) { f(true); }); document.getElementById('scProg').textContent = passLine(); return; }
        sending = true;
        var sent = touched[id] ? (count[id] || 0) : null;
        var fail = function (why) {
            sending = false; sendFail = why; document.getElementById('scProg').textContent = passLine();
            idle.splice(0).forEach(function (f) { f(false); });
            setTimeout(pump, 4000);
        };
        fetch('/reports/shelf-count/progress', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
            body: JSON.stringify({ location_id: LOC, kind: KIND, sub: SUB, product_id: +id, qty: sent, base: base[id] || 0, erp: erpAt[id] == null ? null : erpAt[id], client: CLIENT }) })
            .then(function (r) {
                if (r.status === 401 || r.status === 419) return fail('NOT SAVED: you were signed out. Reload this page; your scans are kept on this device.');
                return r.json().then(function (j) {
                    if (!j.ok) return fail('NOT SAVED: ' + (j.msg || 'trying again...'));
                    sending = false; sendFail = '';
                    var mine = touched[id] ? (count[id] || 0) : null, got = j.qty == null ? 0 : j.qty;
                    if (mine === sent) delete unsent[id];
                    // Someone else scanned this title too: show both counts together.
                    if (sent !== null && got !== sent && mine !== null) { count[id] = Math.max(0, mine + got - sent); render(); }
                    base[id] = got;
                    keepDraft(); pump();
                });
            }).catch(function () { fail('NOT SAVED yet: no connection, trying again...'); });
    }
    /** Run f(true) once every scan is on the server, f(false) if one can't get there. */
    function whenSaved(f) { idle.push(f); pump(); }
    if (SEALED && PASS) {
        PASS.items.forEach(function (i) {
            if (!byId[i.id]) { byId[i.id] = i; extra.push(i); }
            count[i.id] = i.scanned; base[i.id] = i.scanned; touched[i.id] = true;
        });
        setTimeout(function () { var f = document.getElementById('scFlash'); if (!f.textContent) { f.className = 'sc-flash ok'; f.textContent = 'Picked up where this count left off: ' + PASS.items.length + (PASS.items.length === 1 ? ' title' : ' titles') + ' already done, last on ' + d8(PASS.at) + (PASS.by ? ' by ' + PASS.by : '') + '. Keep scanning.'; } }, 0);
    }
    try {
        var dr = JSON.parse(localStorage.getItem(DRAFT) || 'null');
        // Sealed: the server has the count. Only scans that never reached it come from this device.
        if (SEALED && dr && dr.count) {
            (dr.extra || []).forEach(function (i) { if (!byId[i.id]) { byId[i.id] = i; extra.push(i); count[i.id] = 0; } });
            Object.keys(dr.unsent || dr.touched || {}).forEach(function (k) {
                if (!byId[k] || !(dr.touched || {})[k] || (!dr.unsent && touched[k])) return;
                count[k] = dr.count[k] || 0; touched[k] = true; progress(k);
            });
            another = dr.another || {};
            saved = !Object.keys(unsent).length;
        } else if (dr && dr.count) {
            Object.keys(dr.count).forEach(function (k) { count[k] = dr.count[k]; if (dr.touched ? dr.touched[k] : dr.count[k] > 0) touched[k] = true; });
            another = dr.another || {}; overOk = dr.overOk || {};
            (dr.extra || []).forEach(function (i) { if (!byId[i.id]) { byId[i.id] = i; extra.push(i); } });
            saved = false;
            setTimeout(function () { var f = document.getElementById('scFlash'); f.className = 'sc-flash ok'; f.textContent = 'Picked up where you left off (' + new Date(dr.at).toLocaleString() + ').'; }, 0);
        }
    } catch (e) {}
    window.addEventListener('beforeunload', function (e) { if (!saved) { e.preventDefault(); e.returnValue = ''; } });
    // Scan sounds (Jon 11/6): high beep on every scan, low buzz when it isn't in the ERP.
    // Phones only allow sound after a tap/keypress, so the audio is unlocked on the first one.
    var actx = null;
    function unlockAudio() {
        try { if (!actx) actx = new (window.AudioContext || window.webkitAudioContext)(); if (actx.state === 'suspended') actx.resume(); } catch (e) {}
    }
    document.addEventListener('pointerdown', unlockAudio, true);
    document.addEventListener('keydown', unlockAudio, true);
    function tone(freq, ms, type) {
        try {
            unlockAudio(); if (!actx) return;
            var o = actx.createOscillator(), g = actx.createGain(), t = actx.currentTime;
            o.type = type || 'square'; o.frequency.value = freq;
            g.gain.setValueAtTime(0.0001, t); g.gain.exponentialRampToValueAtTime(0.25, t + 0.01); g.gain.exponentialRampToValueAtTime(0.0001, t + ms / 1000);
            o.connect(g); g.connect(actx.destination); o.start(t); o.stop(t + ms / 1000 + 0.02);
        } catch (e) {}
    }
    function beepOk() { tone(1760, 120); }
    function beepBad() { tone(220, 160, 'sawtooth'); setTimeout(function () { tone(180, 220, 'sawtooth'); }, 180); }
    // After a pop-up the camera may still see the same barcode; don't count it again for 1.5s.
    function quiet() { lastDialog = Date.now(); }
    function skipped(i, why) {
        var f = document.getElementById('scFlash'); f.className = 'sc-flash bad'; f.textContent = why + label(i);
        render();
    }
    /**
     * Ask before a count that might be a double (Jon 11/8):
     *  - counted in another bin in the last 7 days (record moved from Rock to Pop
     *    and scanned again): same copy = don't count it; another copy = add it on
     *    top of the ERP stock, which that count already set.
     * (The over-ERP "are you sure?" popup was removed 11/9: staff disliked it, and
     *  if it's being scanned, we have it. Tap the count to fix a double scan.)
     * Returns the new count, or null to not count it.
     */
    function gate(i, next, cur) {
        if (next <= cur) return next;
        if (!touched[i.id] && !another[i.id] && elsewhere(i)) {
            var c = i.cnt;
            var ok = window.confirm(label(i) + '\n\nAlready counted ' + d8(c.at) + ' in ' + c.bin + ' (' + c.qty + ' there' + (c.by ? ', by ' + c.by : '') + ').\n\n'
                + 'OK = this is ANOTHER copy, count it too\nCancel = same copy that got moved here, don\'t count it twice');
            quiet();
            if (!ok) { skipped(i, 'Not counted twice (already counted in ' + c.bin + '): '); return null; }
            another[i.id] = true;
            // That count already set the ERP, so copies here go on top of it.
            return Math.round(i.erp || 0) + (next - cur);
        }
        return next;
    }
    function bump(i, d) {
        var known = byId[i.id] || i, cur = count[i.id] || 0;
        var want = gate(known, Math.max(0, cur + d), cur);
        if (want === null) return;
        d = want - cur;
        if (!byId[i.id]) { byId[i.id] = i; extra.unshift(i); count[i.id] = 0; }
        count[i.id] = Math.max(0, (count[i.id] || 0) + d);
        touched[i.id] = true;
        progress(i.id);
        keepDraft();
        render();
        var f = document.getElementById('scFlash'); f.className = 'sc-flash ok';
        // The count is a button (Jon 11/6): tap it to type the right number, e.g. after scanning the same record twice.
        f.innerHTML = esc((d > 0 ? (count[i.id] > 1 && d === 1 ? 'Another copy: ' : 'Added: ') : (count[i.id] ? 'Changed: ' : 'None here: ')) + label(i)) + (ids(known) ? ' <span class="sc-small">' + ids(known) + '</span>' : '')
            + (known.never ? ' <span class="sc-small sc-never">First time counted</span>' : '')
            + (count[i.id] || d > 0 ? ' <button class="sc-qty" type="button" data-id="' + i.id + '" aria-label="Copies counted, tap to change">' + count[i.id] + '</button> <span class="sc-small">tap the number to change it</span>' : '');
    }
    function setQty(inp) {
        var it = byId[inp.getAttribute('data-id')]; if (!it || inp.dataset.done) return;
        inp.dataset.done = '1';
        var v = Math.max(0, parseInt(inp.value, 10) || 0);
        bump(it, v - (count[it.id] || 0));
    }
    // Type the number of copies on the shelf (Sarah 10/20: "key in instead of + and -").
    document.querySelector('.sc-wrap').addEventListener('change', function (e) {
        var gs = e.target.closest('.sc-gsel');
        if (gs && gs.value) {
            var gi = byId[gs.closest('.sc-item').getAttribute('data-id')], f = document.getElementById('scFlash');
            gs.disabled = true;
            fetch('/reports/shelf-count/genre', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                body: JSON.stringify({ product_id: gi.id, sub_id: parseInt(gs.value, 10) }) })
                .then(function (r) { return r.json(); }).then(function (j) {
                    if (!j.ok) { gs.disabled = false; f.className = 'sc-flash bad'; f.textContent = j.msg || 'Could not change the genre.'; return; }
                    gi.sub = parseInt(gs.value, 10); moved[gi.id] = j.genre; editing = null; render();
                    f.className = 'sc-flash ok'; f.textContent = 'Moved to ' + j.genre + ': ' + label(gi);
                }, function () { gs.disabled = false; f.className = 'sc-flash bad'; f.textContent = 'Could not change the genre. Check the connection.'; });
            return;
        }
        var qi = e.target.closest('.sc-qin'); if (qi) { setQty(qi); return; }
        var inp = e.target.closest('.sc-n'); if (!inp) return;
        var it = byId[inp.closest('.sc-item').getAttribute('data-id')];
        if (inp.value === '') { delete touched[it.id]; count[it.id] = 0; progress(it.id); keepDraft(); render(); return; }
        var v = Math.max(0, parseInt(inp.value, 10) || 0);
        bump(it, v - (count[it.id] || 0));
    });
    // Enter saves the number and jumps to the next title's box, so a bin
    // can be done on the number pad alone (Sarah 10/20).
    var pendingFocus = null;
    function focusPending() {
        if (!pendingFocus) return;
        var el = document.querySelector('.sc-item[data-id="' + pendingFocus + '"] .sc-n');
        pendingFocus = null;
        if (el) { el.focus(); el.scrollIntoView({ block: 'center', behavior: 'smooth' }); }
    }
    document.querySelector('.sc-wrap').addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && e.target.closest('.sc-nform')) { e.preventDefault(); saveName(e.target.closest('.sc-nform')); return; }
        if (e.key === 'Enter' && e.target.closest('.sc-qin')) { e.preventDefault(); setQty(e.target); document.getElementById('scQ').focus(); return; }
        if (e.key !== 'Enter' || !e.target.closest('.sc-n')) return;
        e.preventDefault();
        var next = e.target.closest('.sc-item').nextElementSibling;
        pendingFocus = next ? next.getAttribute('data-id') : null;
        e.target.blur();
        setTimeout(focusPending, 0);
    });
    document.querySelector('.sc-wrap').addEventListener('click', function (e) {
        var qb = e.target.closest('.sc-qty');
        if (qb) {
            var qin = document.createElement('input');
            qin.type = 'number'; qin.className = 'sc-qin'; qin.min = '0'; qin.step = '1'; qin.setAttribute('inputmode', 'numeric'); qin.setAttribute('enterkeyhint', 'done');
            qin.setAttribute('data-id', qb.getAttribute('data-id')); qin.value = qb.textContent; qin.setAttribute('aria-label', 'Copies here');
            qb.replaceWith(qin); qin.focus(); qin.select();
            qin.addEventListener('blur', function () { setQty(qin); });
            return;
        }
        var wp = e.target.closest('.sc-wph'); if (wp) { wrongPhoto(wp); return; }
        var ns = e.target.closest('.sc-nsave'); if (ns) { saveName(ns.closest('.sc-nform')); return; }
        var eb = e.target.closest('.sc-edit'); if (eb) { var nid = +eb.closest('.sc-item').getAttribute('data-id'); naming = naming === nid ? null : nid; render(); var ni = document.querySelector('.sc-item[data-id="' + nid + '"] .sc-nart'); if (ni) ni.focus(); return; }
        var gb = e.target.closest('.sc-genre'); if (gb) { var gid = +gb.closest('.sc-item').getAttribute('data-id'); editing = editing === gid ? null : gid; render(); return; }
        var z = e.target.closest('.sc-zero'); if (z) { var zi = byId[z.closest('.sc-item').getAttribute('data-id')]; count[zi.id] = 0; bump(zi, 0); return; }
        var all = e.target.closest('.sc-all'); if (all) { var ai = byId[all.closest('.sc-item').getAttribute('data-id')]; bump(ai, Math.round(ai.erp) - (count[ai.id] || 0)); return; }
        var b = e.target.closest('.sc-pm'); if (b) { var id = b.closest('.sc-item').getAttribute('data-id'); bump(byId[id], parseInt(b.getAttribute('data-d'), 10)); return; }
        // Tap a "Which one?" pick (fixed 11/6: the old data-i JSON attribute was cut off at the first quote, so taps did nothing).
        var c = e.target.closest('.sc-choice'); if (c) { var x = choices[+c.getAttribute('data-k')]; if (x) bump(byId[x.id] || x, 1); clearChoices(); document.getElementById('scQ').focus(); }
    });
    // Not in the ERP: add it from here (Jon 11/6). Discogs fills in title, artist,
    // cover and a price from the barcode; one tap creates it like Mass Add does
    // (1 copy in stock at this store, this bin's format + genre) and counts it.
    function openAdd(code, price) {
        var box = document.getElementById('scAdd'), f = document.getElementById('scFlash');
        f.className = 'sc-flash'; f.textContent = 'Adding ' + code + ': getting artist and title from Discogs...';
        box.innerHTML = '';
        fetch('/reports/shelf-count/barcode-info?' + new URLSearchParams({ code: code, kind: KIND, sub: SUB, location_id: LOC }), { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); }, function () { return {}; })
            .then(function (d) {
                d = d || {};
                // Jon 11/6: just submit it. Discogs knows the artist + title: add it now with the typed price, no popup.
                if (d.found && d.name && d.artist) {
                    submitAdd(code, d, { name: d.name, artist: d.artist, price: price, qty: 1 }, function (err) { showAddForm(code, d, err, price); });
                } else {
                    showAddForm(code, d, '', price);
                }
            });
    }
    function submitAdd(code, d, v, onFail) {
        var f = document.getElementById('scFlash');
        f.className = 'sc-flash'; f.textContent = 'Adding to the ERP...';
        fetch('/reports/shelf-count/quick-add', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
            body: JSON.stringify({ code: code, kind: KIND, sub: SUB, location_id: LOC, name: v.name, artist: v.artist, price: v.price, qty: v.qty,
                image_url: d.image_url || '', discogs_release_id: d.discogs_release_id || '' }) })
            .then(function (r) { return r.json(); }).then(function (j) {
                if (!j.ok) { onFail(j.msg || 'Could not add it.'); return; }
                document.getElementById('scAdd').innerHTML = '';
                bump(byId[j.item.id] || j.item, j.existing ? 1 : Math.max(1, parseInt(v.qty, 10) || 1));
                beepOk();
                f.insertAdjacentHTML('beforeend', '<div class="sc-small" style="margin-top:4px;">'
                    + (j.existing ? 'It was already in the ERP, so it was counted.' : 'New in the ERP: ' + esc(label(j.item)) + ', $' + esc(Number(v.price).toFixed(2)) + ', SKU ' + esc(j.item.sku) + '.')
                    + ' <a href="' + esc(j.edit_url) + '" target="_blank">Edit price</a></div>');
                document.getElementById('scQ').focus();
            }, function () { onFail('Could not add it. Check the connection.'); });
    }
    // Only when Discogs can't fill it in: a small phone popup for artist, title and price.
    function showAddForm(code, d, err, price) {
        var box = document.getElementById('scAdd'), f = document.getElementById('scFlash');
        f.className = 'sc-flash'; f.textContent = '';
        var hint = d.found ? 'Check the artist and title, then tap Add.' : 'Not on Discogs. Type the artist and title, then tap Add.';
        box.innerHTML = '<div class="sc-shade"><div class="sc-addbox" role="dialog" aria-label="Add to ERP"><h3>Add to ERP</h3><div class="row2">' + (d.image_url ? '<img src="' + esc(d.image_url) + '" alt="">' : '')
            + '<div style="flex:1;"><div class="sc-small">' + esc(hint) + ' Barcode ' + esc(code) + '</div>'
            + '<label>Artist</label><input id="scAArtist" value="' + esc(d.artist || '') + '" autocomplete="off">'
            + '<label>Title</label><input id="scAName" value="' + esc(d.name || '') + '" autocomplete="off"></div></div>'
            + '<div class="prices"><div><label>Selling price $</label><input id="scAPrice" type="number" inputmode="decimal" step="0.01" min="0" value="' + esc(price || '') + '"></div>'
            + '<div><label>Copies here</label><input id="scAQty" type="number" inputmode="numeric" min="1" step="1" value="1"></div></div>'
            + '<div class="acts"><button class="sc-btn" id="scAGo" type="button">Add</button><button class="sc-btn light" id="scACancel" type="button">Cancel</button></div>'
            + '<div class="sc-small" id="scAMsg" style="color:#8E1B1B;font-weight:700;margin-top:6px;">' + esc(err || '') + '</div></div></div>';
        function closeAdd() { box.innerHTML = ''; document.getElementById('scQ').focus(); }
        document.getElementById('scACancel').addEventListener('click', closeAdd);
        box.querySelector('.sc-shade').addEventListener('click', function (e) { if (e.target === this) closeAdd(); });
        // Enter in any box = Add (one less tap on the phone keyboard).
        box.querySelectorAll('input').forEach(function (el) { el.setAttribute('enterkeyhint', 'done'); el.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); document.getElementById('scAGo').click(); } }); });
        document.getElementById('scAGo').addEventListener('click', function () {
            var btn = this, msg = document.getElementById('scAMsg');
            btn.disabled = true; msg.textContent = '';
            submitAdd(code, d, { name: document.getElementById('scAName').value, artist: document.getElementById('scAArtist').value,
                price: document.getElementById('scAPrice').value, qty: document.getElementById('scAQty').value },
                function (e) { btn.disabled = false; msg.textContent = e; });
        });
        var first = !d.artist ? document.getElementById('scAArtist') : !d.name ? document.getElementById('scAName') : document.getElementById('scAPrice');
        if (first) first.focus();
    }
    var choices = [];
    function showChoices(list) {
        choices = list;
        document.getElementById('scChoices').innerHTML = '<div class="sc-small">Which one? Tap it to add 1.</div>' + list.map(function (x, k) {
            return '<div class="sc-item sc-choice" role="button" tabindex="0" data-k="' + k + '" style="cursor:pointer;"><div class="t">' + esc(label(x)) + '<div class="sc-small">' + ids(x) + '</div></div></div>';
        }).join('');
    }
    function clearChoices() { choices = []; document.getElementById('scChoices').innerHTML = ''; }
    function lookup(q) {
        q = q.trim(); if (!q) return;
        clearChoices();
        beepOk();
        var digits = q.replace(/^#/, '').replace(/[\s-]/g, '').toUpperCase();
        // Barcode or Nivessa SKU already in this bin (letters too, e.g. EKS-75022): count it without a server call.
        if (/\d/.test(digits) && /^[A-Z0-9.\/_#]{3,30}$/.test(digits)) {
            var key = digits.replace(/^0+/, '');
            var hit = items.concat(extra).filter(function (i) { return [i.sku, i.nsku].some(function (s) { return String(s || '').replace(/[\s-]/g, '').toUpperCase().replace(/^0+/, '') === key; }); });
            if (hit.length === 1) { bump(hit[0], 1); return; }
        }
        fetch('/reports/shelf-count/lookup?location_id=' + LOC + '&q=' + encodeURIComponent(q), { headers: { 'Accept': 'application/json' } }).then(function (r) { return r.json(); }).then(function (j) {
            var f = document.getElementById('scFlash');
            if (!j.items.length) {
                beepBad(); f.className = 'sc-flash bad'; f.textContent = 'Not found in the ERP: ' + q;
                // Add it right here (Jon 11/6): type the price, Enter. Artist + title come from Discogs, the barcode is the SKU.
                if (CAN_ADD) {
                    var row = document.createElement('div'); row.style.marginTop = '6px';
                    row.innerHTML = '<span class="sc-small">Add it:</span><input class="sc-aprice" type="number" inputmode="decimal" step="0.01" min="0" placeholder="$ price" enterkeyhint="done"><button type="button" class="sc-addbtn">Add to ERP</button>';
                    f.appendChild(row);
                    // Or it's in the ERP under another barcode / no barcode (Jon 11/6): find it by artist or title.
                    var srow = document.createElement('div'); srow.style.marginTop = '6px';
                    srow.innerHTML = '<span class="sc-small">Or find it:</span><input class="sc-aprice sc-afind" type="search" placeholder="Type artist or title" enterkeyhint="search" style="width:220px;"><button type="button" class="sc-addbtn sc-afindgo">Find</button>';
                    f.insertBefore(srow, row);
                    var fi = srow.querySelector('.sc-afind');
                    var find = function () {
                        var t = fi.value.trim(); if (t.length < 2) { fi.focus(); return; }
                        fetch('/reports/shelf-count/lookup?location_id=' + LOC + '&q=' + encodeURIComponent(t), { headers: { 'Accept': 'application/json' } }).then(function (r) { return r.json(); }).then(function (k) {
                            if (!k.items.length) { document.getElementById('scChoices').innerHTML = '<div class="sc-small">Nothing in the ERP matches "' + esc(t) + '". Add it below with a price.</div>'; return; }
                            showChoices(k.items);
                        });
                    };
                    srow.querySelector('.sc-afindgo').addEventListener('click', find);
                    fi.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); find(); } });
                    var pr = row.querySelector('.sc-aprice'), go = row.querySelector('.sc-addbtn');
                    var send = function () { if (!(parseFloat(pr.value) > 0)) { pr.focus(); pr.style.borderColor = '#8E1B1B'; return; } go.disabled = true; openAdd(q, pr.value); };
                    go.addEventListener('click', send);
                    pr.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); send(); } });
                }
                return;
            }
            if (j.items.length === 1) { bump(byId[j.items[0].id] || j.items[0], 1); return; }
            showChoices(j.items);
        });
    }
    document.getElementById('scQ').addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); lookup(this.value); this.value = ''; }
    });
    // Camera barcode reader (rewritten 11/6: html5-qrcode's JS decoder almost never read record UPC/EAN
    // barcodes on phones). Uses the phone's built-in BarcodeDetector when it has one (Android Chrome),
    // otherwise ZXing-C++ compiled to WebAssembly (iPhone), which reads 1D barcodes well.
    var cam = null;
    function stopCam() {
        if (!cam) return;
        cam.on = false; clearTimeout(cam.t);
        cam.stream.getTracks().forEach(function (t) { t.stop(); });
        cam = null;
        var box = document.getElementById('scCam'); box.innerHTML = ''; box.style.display = 'none';
        document.getElementById('scCamBtn').textContent = 'Camera';
    }
    function makeDetector() {
        var fmts = ['ean_13', 'upc_a', 'ean_8', 'upc_e', 'code_128', 'code_39'];
        var Native = window.BarcodeDetector;
        var Pony = window.BarcodeDetectionAPI && window.BarcodeDetectionAPI.BarcodeDetector;
        var p = (Native && Native.getSupportedFormats) ? Native.getSupportedFormats().catch(function () { return []; }) : Promise.resolve([]);
        return p.then(function (have) {
            if (have.indexOf('ean_13') >= 0) return new Native({ formats: fmts.filter(function (f) { return have.indexOf(f) >= 0; }) });
            if (Pony) return new Pony({ formats: fmts });
            throw new Error('Barcode reader did not load. Reload the page and try again.');
        });
    }
    document.getElementById('scCamBtn').addEventListener('click', function () {
        if (cam) { stopCam(); return; }
        var box = document.getElementById('scCam'), btn = this;
        if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) { alert('This browser cannot open the camera.'); return; }
        btn.textContent = 'Starting...';
        var flash = document.getElementById('scFlash');
        Promise.all([
            navigator.mediaDevices.getUserMedia({ audio: false, video: { facingMode: { ideal: 'environment' }, width: { ideal: 1920 }, height: { ideal: 1080 } } }),
            makeDetector()
        ]).then(function (r) {
            var stream = r[0], det = r[1];
            box.innerHTML = '<video playsinline muted autoplay></video><div class="sc-aim"></div><div class="sc-camhint">Fill the screen with the barcode, line across the bars</div>';
            box.style.display = 'block';
            var v = box.querySelector('video'); v.srcObject = stream; v.setAttribute('playsinline', ''); v.muted = true;
            var p = v.play(); if (p && p.catch) p.catch(function () {});
            // Ask for continuous autofocus where the phone allows it.
            try { var tr = stream.getVideoTracks()[0], caps = tr.getCapabilities ? tr.getCapabilities() : {};
                if (caps.focusMode && caps.focusMode.indexOf('continuous') >= 0) tr.applyConstraints({ advanced: [{ focusMode: 'continuous' }] }).catch(function () {}); } catch (e) {}
            btn.textContent = 'Stop camera';
            cam = { stream: stream, on: true, t: null };
            var me = cam, last = '', lastAt = 0;
            (function tick() {
                if (!me.on) return;
                if (v.readyState < 2) { me.t = setTimeout(tick, 150); return; }
                det.detect(v).then(function (codes) {
                    if (!me.on) return;
                    var code = codes && codes.length ? String(codes[0].rawValue || '').trim() : '';
                    var now = Date.now();
                    // Same barcode only counts again after it has left the camera for 1.5s, so holding
                    // a record in view no longer adds a copy every few seconds.
                    if (code && code === last && now - Math.max(lastAt, lastDialog) < 1500) { lastAt = now; }
                    else if (code) {
                        last = code; lastAt = now;
                        try { if (navigator.vibrate) navigator.vibrate(80); } catch (e) {}
                        flash.className = 'sc-flash ok'; flash.textContent = 'Read ' + code + ', looking it up...';
                        lookup(code);
                    }
                    me.t = setTimeout(tick, 120);
                }, function () { if (me.on) me.t = setTimeout(tick, 300); });
            })();
        }).catch(function (err) {
            stopCam(); btn.textContent = 'Camera';
            var m = String(err && (err.name + ': ' + err.message) || err);
            alert(/NotAllowed|Permission|Security/i.test(m) ? 'Camera is blocked. Allow camera access for this site in your browser settings, then try again.' : 'Camera not available. ' + m);
        });
    });
    document.addEventListener('click', function (e) {
        var b = e.target.closest && e.target.closest('.sc-dgmv'); if (!b) return;
        var id = +b.closest('.sc-item').getAttribute('data-id'), it = itemById(id), f = document.getElementById('scFlash');
        if (!it || !window.confirm('Move 1 copy of ' + label(it) + ' to ' + (it.dg && it.dg.kallax ? it.dg.kallax + ' (' + DG_LOC + ')' : DG_LOC) + '? It comes off this store\'s stock.')) return;
        b.disabled = true; b.textContent = 'Moving...';
        fetch('/reports/shelf-count/to-discogs', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
            body: JSON.stringify({ product_id: id, location_id: LOC, qty: 1 }) })
            .then(function (r) { return r.json(); }).then(function (j) {
                if (!j.ok) { b.disabled = false; b.innerHTML = mvLabel(it); f.className = 'sc-flash bad'; f.textContent = j.msg || 'Could not move it.'; return; }
                it.erp = j.left; if (it.dg) it.dg.wh = (it.dg.wh || 0) + j.moved;
                if (!(j.left > 0)) { items = items.filter(function (x) { return x.id !== id; }); extra = extra.filter(function (x) { return x.id !== id; }); delete touched[id]; delete count[id]; }
                render(); f.className = 'sc-flash ok';
                f.textContent = 'Moved 1 copy of ' + label(it) + ' to ' + (it.dg && it.dg.kallax ? it.dg.kallax + ' (' + j.to + ')' : j.to) + '.' + (j.left > 0 ? ' ' + j.left + ' still here in the ERP.' : ' It is off this store\'s count.');
            }, function () { b.disabled = false; b.innerHTML = mvLabel(it); f.className = 'sc-flash bad'; f.textContent = 'Could not move it. Check the connection.'; });
    });
    // Done = save + back to the bin list for the next bin (Jon 11/8: one tap, no review step).
    var BACK = '/reports/shelf-count?location_id=' + LOC + '&kind=' + encodeURIComponent(KIND);
    document.getElementById('scFinish').addEventListener('click', SEALED ? finishSealed : save);
    if (SEALED) document.getElementById('scLater').addEventListener('click', function () {
        if (!Object.keys(touched).length) { saved = true; location.href = BACK; return; }
        lockBtns(true);
        whenSaved(function (ok) {
            if (!ok) { lockBtns(false); return; }
            if (!CAN_EDIT) { location.href = BACK; return; }
            runFinish({ rest: 0 }, function (n) { document.getElementById('scProg').textContent = 'Saving...'; }, function () { saved = true; location.href = BACK; }, function (m) { lockBtns(false); showBad(m + ' Your scans are saved.'); });
        });
    });
    function lockBtns(on) { ['scLater', 'scFinish'].forEach(function (b) { document.getElementById(b).disabled = on; }); }
    function showBad(m) { var f = document.getElementById('scFlash'); f.className = 'sc-flash bad'; f.textContent = m; f.scrollIntoView({ block: 'center' }); }
    function askFinish(extraBody) {
        return fetch('/reports/shelf-count/finish', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
            body: JSON.stringify(Object.assign({ location_id: LOC, kind: KIND, sub: SUB }, extraBody)) }).then(function (r) { return r.json(); });
    }
    // The server saves a few titles per call; keep calling until it says there are no more.
    function runFinish(body, tick, done, bad) {
        var took = 0, problems = [];
        (function next() {
            askFinish(body).then(function (j) {
                problems = problems.concat(j.problems || []); took += j.took || 0;
                if (!j.ok) { bad(j.msg || 'Could not finish.'); return; }
                if (j.more) { tick(took); next(); return; }
                done(took, problems);
            }).catch(function () { bad('Could not finish. Check the connection and tap it again; it carries on from here.'); });
        })();
    }
    function finishSealed() {
        if (!CAN_EDIT) { showBad('Your scans are saved. A manager has to tap Finished: remove unscanned, since it changes stock.'); return; }
        lockBtns(true);
        whenSaved(function (ok) {
            if (!ok) { lockBtns(false); return; }
            askFinish({ rest: 1, preview: 1 }).then(function (p) {
                lockBtns(false);
                if (!p.ok) { showBad(p.msg || 'Could not finish.'); return; }
                showFinish(p);
            }).catch(function () { lockBtns(false); showBad('Could not check the list. Check the connection and try again.'); });
        });
    }
    function showFinish(p) {
        var box = document.getElementById('scAdd'), n = p.rest.length, copies = p.rest.reduce(function (t, i) { return t + (+i.erp || 0); }, 0);
        var t = function (k) { return k + (k === 1 ? ' title' : ' titles'); }, c = function (k) { return k + (k === 1 ? ' copy' : ' copies'); };
        box.innerHTML = '<div class="sc-shade"><div class="sc-addbox" role="dialog" aria-label="Finish this section"><h3>' + (n ? 'Take out ' + t(n) + ' you didn\'t scan?' : 'Everything on the list was scanned') + '</h3>'
            + '<div style="font-size:15px">You scanned ' + t(p.scanned) + '.' + (n ? ' These ' + c(copies) + ' weren\'t scanned, so they come out of stock.' : '') + '</div>'
            + (n > p.scanned ? '<div class="miss" style="margin-top:6px">That is more than you scanned. If you are not done yet, tap Keep scanning.</div>' : '')
            + (n ? '<div class="sc-restlist">' + p.rest.map(function (i) { return '<div>' + esc(label(i)) + '<div class="sc-small">' + (ids(i) ? ids(i) + ', ' : '') + 'ERP ' + esc(i.erp) + '</div></div>'; }).join('') + '</div>' : '')
            + (p.short_titles ? '<div class="sc-small">Also ' + c(p.short_copies) + ' of ' + t(p.short_titles) + ' you scanned fewer of than the ERP has.</div>' : '')
            + (p.recent ? '<div class="sc-small">' + t(p.recent) + ' not scanned but counted in the last 7 days: left as counted.</div>' : '')
            + (p.arrived ? '<div class="sc-small">' + t(p.arrived) + ' that arrived after this count started: left in stock.</div>' : '')
            + '<div class="acts"><button class="sc-btn" id="scRGo" type="button">' + (n ? 'Take out ' + n + ' and finish' : 'Finish') + '</button><button class="sc-btn light" id="scRNo" type="button">Keep scanning</button></div>'
            + '<div class="sc-flash" id="scRMsg"></div></div></div>';
        var go = document.getElementById('scRGo'), no = document.getElementById('scRNo'), msg = document.getElementById('scRMsg');
        no.addEventListener('click', function () { box.innerHTML = ''; });
        go.addEventListener('click', function () {
            go.disabled = no.disabled = true; msg.className = 'sc-flash'; msg.textContent = 'Saving... keep this page open.';
            runFinish({ rest: 1, expect: n }, function (k) { msg.textContent = 'Saving... ' + (k ? k + ' of ' + n + ' taken out. ' : '') + 'Keep this page open.'; }, function (k, problems) {
                saved = true; try { localStorage.removeItem(DRAFT); } catch (e) {}
                if (!problems.length) { msg.className = 'sc-flash ok'; msg.textContent = 'Done. Going back to the sections...'; location.href = BACK; return; }
                msg.className = 'sc-flash bad'; msg.textContent = 'Finished, but the ERP stock did not change for: ' + problems.join('; ');
                no.disabled = false; no.textContent = 'Back to sections'; no.addEventListener('click', function () { location.href = BACK; });
            }, function (m) { msg.className = 'sc-flash bad'; msg.textContent = m; no.disabled = false; });
        });
    }
    function save() {
        // Only titles someone counted (Sarah 10/16: "what if she didnt count it yet?").
        var all = (save.retry || items.concat(extra).filter(function (x) { return touched[x.id]; })), i = 0, failed = [], msg = document.getElementById('scProg'), btn = document.getElementById('scFinish');
        if (!all.length) {
            if (window.confirm('Nothing counted in this bin yet. Go back to the bins anyway?')) { saved = true; location.href = BACK; }
            return;
        }
        btn.disabled = true;
        (function next() {
            if (i >= all.length) {
                if (failed.length) { msg.textContent = failed.length + ' did not save. Tap Done again to retry them (nothing is lost).'; save.retry = failed; btn.disabled = false; return; }
                saved = true; save.retry = null; try { localStorage.removeItem(DRAFT); } catch (e) {}
                msg.textContent = 'Saved ' + all.length + ' titles. Going back to the bins...';
                location.href = BACK;
                return;
            }
            var x = all[i++];
            msg.textContent = 'Saving ' + i + ' of ' + all.length + '...';
            fetch('/reports/reorder/count', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                body: JSON.stringify(Object.assign({ product_id: x.id, qty: String(count[x.id] || 0), location_id: LOC, bin_key: BIN_KEY, bin: BIN_LABEL }, byId[x.id] && byId[x.id].erp != null ? { erp_seen: byId[x.id].erp } : {})) })
                .then(function (r) { return r.json(); }).then(function (j) { if (!j.ok) failed.push(x); next(); }, function () { failed.push(x); next(); });
        })();
    }
    if (onDiscogs.length) {
        var od = document.getElementById('scOnDg'); od.style.display = '';
        od.innerHTML = '<b>Not on this list (moved to ' + esc(DG_LOC || 'Discogs Warehouse') + '):</b> ' + onDiscogs.map(function (i) { return esc(label(i)) + (i.dg.kallax ? ' (' + esc(i.dg.kallax) + ')' : ''); }).join(', ') + '. Found one in this bin anyway? Take it to its kallax.';
    }
    render();
})();
</script>
@endsection
