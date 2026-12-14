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
.kx-bottom { position: fixed; left: 0; right: 0; bottom: 0; background: #fff; border-top: 2px solid #2E6B2E; padding: 10px 16px calc(10px + env(safe-area-inset-bottom)); display: flex; gap: 12px; justify-content: center; align-items: center; z-index: 10; }
.kx-next { display: inline-flex; align-items: center; height: 50px; padding: 0 18px; border-radius: 10px; background: #2E6B2E; color: #fff !important; font-weight: 800; font-size: 16px; text-decoration: none !important; }
#erp-help-launcher { bottom: 130px !important; }
.kx-add { display: flex; gap: 8px; margin: 10px 0 4px; }
.kx-add input { flex: 1; height: 46px; font-size: 17px; border: 2px solid #1F1B16; border-radius: 10px; padding: 0 12px; }
.kx-elsewhere { background: #FFF6E0; border: 2px solid #C58A00; border-radius: 10px; padding: 10px 12px; margin-bottom: 8px; font-size: 15px; }
.kx-elsewhere .kx-btns { display: flex; gap: 8px; flex-wrap: wrap; margin-top: 8px; }
.kx-elsewhere button { flex: 1; min-width: 150px; height: 46px; border-radius: 10px; font-size: 15px; font-weight: 800; cursor: pointer; background: #fff; border: 2px solid #1F1B16; }
.kx-elsewhere button.keep { background: #2E6B2E; border-color: #2E6B2E; color: #fff; }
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
    <div class="kx-how">Go through the photos. Tap <b>Here</b> if the record is in this kallax (saves right away). Tap <b>Not here</b> if it isn't: it turns orange and nothing is saved yet. When you finish the kallax, tap the red <b>Save not here</b> button and check the list. Only then do those records come off ERP stock, nivessa.com and Discogs. Tap Not here again to undo. Records you don't tap are left alone.</div>
    @if (!\App\Http\Controllers\ReorderController::canKallaxRemove())
    <div class="kx-how" style="border-color:#C58A00;background:#FFF6E0">Only admin, Fateen, Clarissa and Nick can mark records <b>Not here</b> (it takes them off Discogs). Tap <b>Here</b> on what you find, and tell one of them which records are missing.</div>
    @endif
    <div class="kx-add"><input id="kxAddQ" type="search" placeholder="Record here but not on the list? Scan or type SKU / title" autocomplete="off" enterkeyhint="search"></div>
    <div id="kxAddRes"></div>
    <div id="kxList"></div>
</div>
<div class="kx-bottom">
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
        if (i.erp > 1) bits.push('ERP ' + i.erp + ' copies');
        if (i.added) bits.push('added here');
        var st = i.err ? '<div class="kx-st bad">' + esc(i.err) + '</div>'
            : (i.state === 'here' ? '<div class="kx-st" style="color:#2E6B2E">Here ✓</div>' : (i.state === 'gone' ? '<div class="kx-st bad">Not here: saved, off ERP stock + Discogs, on Missing list</div>' : i.state === 'pend' ? '<div class="kx-st" style="color:#8A5A00">Not here (not saved yet). Tap Save not here at the bottom.</div>'
            : ''));
        st = confLine(i) + st;
        return '<div class="kx-item ' + (i.state || '') + '" data-id="' + i.id + '">' + photo(i)
            + '<div class="kx-t"><div class="a">' + esc(i.artist || '') + '</div><div class="n">' + esc(i.name) + '</div>'
            + '<div class="kx-small">' + bits.join(' · ') + '</div>' + st
            + '<div class="kx-btns"><button class="kx-b yes" type="button"' + (busy[i.id] ? ' disabled' : '') + '>Here</button>'
            + (CAN_REMOVE ? '<button class="kx-b no" type="button"' + (busy[i.id] ? ' disabled' : '') + '>Not here</button>' : '') + '</div></div></div>';
    }
    function render() {
        document.getElementById('kxList').innerHTML = items.length ? items.map(row).join('') : '<div class="kx-how">The ERP has nothing in this kallax.</div>';
        var done = items.filter(function (i) { return i.state; }).length, gone = items.filter(function (i) { return i.state === 'gone'; }).length, pend = pending().length;
        document.getElementById('kxProg').textContent = done + ' of ' + items.length + ' checked' + (gone ? ', ' + gone + ' not here' : '');
        var sb = document.getElementById('kxSaveGone');
        sb.style.display = pend ? '' : 'none'; sb.disabled = saving; sb.textContent = saving ? 'Saving...' : 'Save ' + pend + ' not here';
    }
    function loadPhotos(list) {
        var ids = list.map(function (i) { return i.id; }).filter(function (id) { return PH[id] === undefined; });
        if (!ids.length) return;
        fetch('/reports/shelf-count/photos?ids=' + ids.join(','), { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); }).then(function (j) {
                ids.forEach(function (id) { PH[id] = j.ok ? ((j.data || {})[id] || null) : null; }); render();
            }, function () { ids.forEach(function (id) { PH[id] = null; }); render(); });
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
                res.innerHTML = list.map(function (x, n) { return '<button class="kx-hit" type="button" data-n="' + n + '"><b>' + esc(x.artist || '') + '</b> ' + esc(x.name) + ' <span class="kx-small">' + (x.nsku ? '#' + esc(x.nsku) + ' · ' : '') + 'ERP here ' + (x.erp || 0) + '</span>' + (x.kallax_key ? ' <span class="kx-small" style="font-weight:700;color:' + (x.kallax_key === KEY ? '#2E6B2E' : '#8A5A00') + '">' + (x.kallax_key === KEY ? 'in this kallax' : 'in ' + esc(x.kallax_key)) + '</span>' : '') + '</button>'; }).join('');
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
    function elsewhere(x) {
        var there = x.kallax_key, nm = '<b>' + esc(x.artist || '') + '</b> ' + esc(x.name);
        res.innerHTML = '<div class="kx-elsewhere">' + nm + '<div style="margin-top:4px">The ERP has this in <b>' + esc(there) + '</b>' + (x.kallax && x.kallax.toUpperCase().replace(/[^A-Z0-9]/g, '') !== there ? ' (filed as ' + esc(x.kallax) + ')' : '') + ', not ' + esc(KX) + '.</div>'
            + '<div class="kx-btns"><button type="button" class="back">Put it back in ' + esc(there) + '</button>'
            + (CAN_REMOVE ? '<button type="button" class="keep">Keep it here (move to ' + esc(KX) + ')</button>' : '') + '</div>'
            + (CAN_REMOVE ? '<div style="display:flex;gap:8px;margin-top:8px;flex-wrap:wrap"><input class="kx-other" type="text" placeholder="Or keep it in another kallax (like FL86)" autocomplete="off" style="flex:1;min-width:180px;height:44px;font-size:16px;border:2px solid #1F1B16;border-radius:10px;padding:0 10px"><button type="button" class="other" style="flex:0 0 auto;min-width:110px">Move there</button></div>' : '')
            + (CAN_REMOVE ? '' : '<div class="kx-small" style="margin-top:6px">Only admin, Fateen, Clarissa and Nick can move a record to another kallax. Put it back, or tell one of them.</div>')
            + '<div class="kx-small" id="kxElseMsg" style="margin-top:6px"></div></div>';
        var msg = document.getElementById('kxElseMsg');
        res.querySelector('.back').onclick = function () {
            // Found: counted in its own kallax, nothing else changes.
            var qty = Math.max(1, Math.round(x.erp || 0));
            msg.textContent = 'Saving...';
            fetch('/reports/reorder/count', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                body: JSON.stringify({ product_id: x.id, qty: String(qty), location_id: LOC, bin_key: 'kallax|' + there, bin: 'Kallax ' + there, confirm_zero: 0 }) })
                .then(function (r) { return r.json(); }).then(function (j) {
                    if (j && j.ok) res.innerHTML = '<div class="kx-st">Saved as found. Put it back in ' + esc(there) + '.</div>';
                    else msg.textContent = (j && j.msg) || 'Did not save. Tap again.';
                }, function () { msg.textContent = 'Did not save (no connection). Tap again.'; });
        };
        function moveTo(dest, btn) {
            var d = String(dest || '').toUpperCase().replace(/[^A-Z0-9]/g, '');
            if (!d) { msg.textContent = 'Type a kallax, like FL86.'; return; }
            var here = d === KEY;
            if (!window.confirm('Move this record to ' + (here ? KX : d) + '? Its location changes from ' + there + ' to ' + (here ? KX : d) + ' in the ERP and on Discogs.')) return;
            btn.disabled = true; msg.textContent = 'Moving...';
            fetch('/reports/shelf-count/kallax/move', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                body: JSON.stringify({ product_id: x.id, to: d, location_id: LOC }) })
                .then(function (r) { return r.json(); }).then(function (j) {
                    if (!(j && j.ok)) { btn.disabled = false; msg.textContent = (j && j.msg) || 'Did not move. Tap again.'; return; }
                    var to = j.to || d;
                    if (to === KEY) { res.innerHTML = '<div class="kx-st">' + esc(j.msg) + ' Leave it here.</div>'; addHere(x); return; }
                    // Moved to a different kallax: count it there, and take it over.
                    res.innerHTML = '<div class="kx-st">' + esc(j.msg) + ' Put it in ' + esc(to) + '.</div>';
                    fetch('/reports/reorder/count', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                        body: JSON.stringify({ product_id: x.id, qty: String(Math.max(1, Math.round(x.erp || 0))), location_id: LOC, bin_key: 'kallax|' + to, bin: 'Kallax ' + to, confirm_zero: 0 }) });
                }, function () { btn.disabled = false; msg.textContent = 'Did not move (no connection). Tap again.'; });
        }
        var keep = res.querySelector('.keep'), other = res.querySelector('.other'), otherIn = res.querySelector('.kx-other');
        if (keep) keep.onclick = function () { moveTo(KEY, keep); };
        if (other) other.onclick = function () { moveTo(otherIn.value, other); };
        if (otherIn) otherIn.addEventListener('keydown', function (e) { if (e.key === 'Enter') moveTo(otherIn.value, other); });
    }
    render();
    loadPhotos(items);
})();
</script>
@endsection
