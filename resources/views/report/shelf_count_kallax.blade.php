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
.kx-b:disabled { opacity: .6; }
.kx-st { font-weight: 700; font-size: 13px; margin-top: 4px; }
.kx-st.bad { color: #8E1B1B; }
.kx-bottom { position: fixed; left: 0; right: 0; bottom: 0; background: #fff; border-top: 2px solid #2E6B2E; padding: 10px 16px calc(10px + env(safe-area-inset-bottom)); display: flex; gap: 12px; justify-content: center; align-items: center; z-index: 10; }
.kx-next { display: inline-flex; align-items: center; height: 50px; padding: 0 18px; border-radius: 10px; background: #2E6B2E; color: #fff !important; font-weight: 800; font-size: 16px; text-decoration: none !important; }
#erp-help-launcher { bottom: 130px !important; }
.kx-add { display: flex; gap: 8px; margin: 10px 0 4px; }
.kx-add input { flex: 1; height: 46px; font-size: 17px; border: 2px solid #1F1B16; border-radius: 10px; padding: 0 12px; }
.kx-hit { display: block; width: 100%; text-align: left; background: #fff; border: 1px solid #E6DCCF; border-radius: 10px; padding: 9px 12px; margin-bottom: 6px; cursor: pointer; font-size: 15px; }
@media (max-width: 480px) { .kx-ph, .kx-ph img, .kx-ph .kx-noph { width: 96px; height: 96px; } }
</style>
<div class="kx-wrap">
    <div class="kx-nav">
        <a class="kx-small" href="/reports/shelf-count/kallax?location_id={{ $loc }}">All kallaxes</a>
        <span class="kx-small">@if ($prev)<a href="/reports/shelf-count/kallax?location_id={{ $loc }}&code={{ urlencode($prev['key']) }}">&larr; {{ $prev['label'] }}</a>@endif</span>
    </div>
    <h1>Kallax {{ $label }}</h1>
    <div class="kx-small">{{ ucfirst($locName) }}@if ($pos), kallax {{ $pos }} of {{ $total }}@endif. {{ count($items) }} {{ count($items) == 1 ? 'record' : 'records' }} in the ERP here.</div>
    <div class="kx-how">Go through the photos. Tap <b>Here</b> if the record is in this kallax, <b>Not here</b> if it isn't. Each tap saves right away. <b>Not here</b> takes it out of ERP stock and puts it on the Missing list. Records you don't tap are left alone.</div>
    <div class="kx-add"><input id="kxAddQ" type="search" placeholder="Record here but not on the list? Scan or type SKU / title" autocomplete="off" enterkeyhint="search"></div>
    <div id="kxAddRes"></div>
    <div id="kxList"></div>
</div>
<div class="kx-bottom">
    <span class="kx-small" id="kxProg"></span>
    @if ($next)<a class="kx-next" id="kxNext" href="/reports/shelf-count/kallax?location_id={{ $loc }}&code={{ urlencode($next['key']) }}">Next: {{ $next['label'] }} &rarr;</a>
    @else<a class="kx-next" href="/reports/shelf-count/kallax?location_id={{ $loc }}">All kallaxes</a>@endif
</div>
@endsection

@section('javascript')
<script>
(function () {
    var csrf = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
    var LOC = {{ (int) $loc }}, BIN_KEY = @json($binKey), BIN_LABEL = @json('Kallax ' . $label);
    var items = @json($items), PH = {}, busy = {};
    function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
    function d8(t) { var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(t || ''); return m ? m[2] + '/' + m[3] : ''; }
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
            : (i.state === 'here' ? '<div class="kx-st" style="color:#2E6B2E">Here ✓</div>' : (i.state === 'gone' ? '<div class="kx-st bad">Not here: off ERP stock, on Missing list</div>'
            : (i.cnt && i.cnt.at ? '<div class="kx-small">Last checked ' + d8(i.cnt.at) + (i.cnt.by ? ' by ' + esc(i.cnt.by.split(' ')[0]) : '') + (i.cnt.bin ? ' in ' + esc(i.cnt.bin) : '') + '</div>' : '')));
        return '<div class="kx-item ' + (i.state || '') + '" data-id="' + i.id + '">' + photo(i)
            + '<div class="kx-t"><div class="a">' + esc(i.artist || '') + '</div><div class="n">' + esc(i.name) + '</div>'
            + '<div class="kx-small">' + bits.join(' · ') + '</div>' + st
            + '<div class="kx-btns"><button class="kx-b yes" type="button"' + (busy[i.id] ? ' disabled' : '') + '>Here</button>'
            + '<button class="kx-b no" type="button"' + (busy[i.id] ? ' disabled' : '') + '>Not here</button></div></div></div>';
    }
    function render() {
        document.getElementById('kxList').innerHTML = items.length ? items.map(row).join('') : '<div class="kx-how">The ERP has nothing in this kallax.</div>';
        var done = items.filter(function (i) { return i.state; }).length, gone = items.filter(function (i) { return i.state === 'gone'; }).length;
        document.getElementById('kxProg').textContent = done + ' of ' + items.length + ' checked' + (gone ? ', ' + gone + ' not here' : '');
    }
    function loadPhotos(list) {
        var ids = list.map(function (i) { return i.id; }).filter(function (id) { return PH[id] === undefined; });
        if (!ids.length) return;
        fetch('/reports/shelf-count/photos?ids=' + ids.join(','), { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); }).then(function (j) {
                ids.forEach(function (id) { PH[id] = j.ok ? ((j.data || {})[id] || null) : null; }); render();
            }, function () { ids.forEach(function (id) { PH[id] = null; }); render(); });
    }
    function save(i, here) {
        var qty = here ? Math.max(1, Math.round(i.erp || 0)) : 0;
        busy[i.id] = true; i.err = null; render();
        fetch('/reports/reorder/count', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
            body: JSON.stringify({ product_id: i.id, qty: String(qty), location_id: LOC, bin_key: BIN_KEY, bin: BIN_LABEL }) })
            .then(function (r) { return r.json(); }).then(function (j) {
                busy[i.id] = false;
                if (j && j.ok) { i.state = here ? 'here' : 'gone'; i.erp = here ? qty : 0; } else i.err = 'Did not save. Tap again.';
                render();
            }, function () { busy[i.id] = false; i.err = 'Did not save (no connection). Tap again.'; render(); });
    }
    document.getElementById('kxList').addEventListener('click', function (e) {
        var b = e.target.closest('.kx-b'); if (!b) return;
        var id = +b.closest('.kx-item').getAttribute('data-id'), i = items.filter(function (x) { return x.id === id; })[0];
        if (i && !busy[id]) save(i, b.classList.contains('yes'));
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
                res.innerHTML = list.map(function (x, n) { return '<button class="kx-hit" type="button" data-n="' + n + '"><b>' + esc(x.artist || '') + '</b> ' + esc(x.name) + ' <span class="kx-small">' + (x.nsku ? '#' + esc(x.nsku) + ' · ' : '') + 'ERP here ' + (x.erp || 0) + '</span></button>'; }).join('');
                res.onclick = function (ev) {
                    var h = ev.target.closest('.kx-hit'); if (!h) return;
                    var x = list[+h.getAttribute('data-n')], have = items.filter(function (y) { return y.id === x.id; })[0];
                    res.innerHTML = ''; q.value = '';
                    if (!have) { have = { id: x.id, name: x.name, artist: x.artist, sku: x.sku, nsku: x.nsku, price: x.price, cat: '', erp: x.erp || 0, added: true }; items.unshift(have); loadPhotos([have]); }
                    save(have, true);
                };
            }, function () { res.innerHTML = '<div class="kx-st bad">Lookup failed. Try again.</div>'; });
    });
    render();
    loadPhotos(items);
})();
</script>
@endsection
