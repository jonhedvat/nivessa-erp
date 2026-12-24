@extends('layouts.app')
@section('title', 'Do We Have It?')

@section('content')
<style>
.sl-wrap { max-width: 920px; margin: 0 auto; padding: 24px 16px 60px; color: #1F1B16; }
.sl-wrap h1 { font-size: 26px; font-weight: 700; margin: 0 0 12px; }
.sl-search { width: 100%; height: 48px; font-size: 18px; border: 1px solid #E1D7C4; border-radius: 12px; padding: 0 16px; }
.sl-table { width: 100%; border-collapse: collapse; margin-top: 18px; font-size: 17px; background: #fff; border: 1px solid #E6DCCF; border-radius: 12px; overflow: hidden; }
.sl-table th { text-align: left; background: #FAF6EE; padding: 10px 14px; font-size: 13px; text-transform: uppercase; letter-spacing: .03em; color: #6B6155; }
.sl-table td { padding: 12px 14px; border-top: 1px solid #F3ECE1; vertical-align: top; }
.sl-num { font-weight: 700; font-size: 20px; }
.sl-zero { color: #B9AFA2; font-weight: 600; }
.sl-group td { background: #FDFBF6; font-weight: 700; }
.sl-more { font-size: 13px; font-weight: 400; color: #6B6155; cursor: pointer; text-decoration: underline; background: none; border: 0; padding: 0; }
.sl-out { display: none; }
.sl-out.sl-show { display: table-row; }
.sl-item { display: flex; gap: 12px; align-items: flex-start; }
.sl-photo { flex: 0 0 64px; width: 64px; height: 64px; border-radius: 6px; background: #F3ECE1; overflow: hidden; }
.sl-photo img { width: 100%; height: 100%; object-fit: contain; display: block; }
.sl-title { font-weight: 600; color: #1F1B16; }
.sl-artist { font-size: 15px; }
.sl-tags { margin: 4px 0 2px; }
.sl-tag { display: inline-block; font-size: 13px; font-weight: 700; color: #fff; border-radius: 4px; padding: 2px 8px; margin: 0 6px 4px 0; }
.sl-tag-hw { background: #b91c1c; }
.sl-tag-pico { background: #1d4ed8; }
.sl-tag-dg { background: #1F1B16; }
.sl-tag-listed { background: #fff; color: #1F1B16; box-shadow: inset 0 0 0 1px #1F1B16; }
.sl-meta { font-size: 13px; color: #6B6155; margin-top: 2px; }
.sl-note { color: #6B6155; font-size: 13px; margin-top: 10px; }
</style>
<div class="sl-wrap">
    <h1>Do we have it?</h1>
    <input class="sl-search" id="slQ" type="search" placeholder="Artist and album, e.g. wu-tang forever" autofocus>
    <div id="slOut"></div>
</div>
@endsection

@section('javascript')
<script>
(function () {
    var q = document.getElementById('slQ'), out = document.getElementById('slOut'), timer = null, seq = 0;
    function esc(t) { return String(t == null ? '' : t).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }
    function num(n) { return n > 0 ? '<span class="sl-num">' + n + '</span>' : '<span class="sl-zero">0</span>'; }
    function money(n) { return n > 0 ? '$' + (n % 1 ? n.toFixed(2) : n) : ''; }
    function row(l, i) {
        var inStock = l.hw + l.pico + l.discogs > 0, tags = '';
        function tag(cls, t) { tags += '<span class="sl-tag sl-tag-' + cls + '">' + esc(t) + '</span>'; }
        if (l.hw > 0) tag('hw', 'Hollywood: ' + l.hw);
        if (l.pico > 0) tag('pico', 'Pico: ' + l.pico);
        if (l.discogs > 0) tag('dg', (l.hw + l.pico > 0 ? 'On Discogs' : 'Only on Discogs') + ' · ' + (l.discogs_location ? 'Location: ' + l.discogs_location : 'no location recorded'));
        else if (l.listed && inStock) tag('listed', 'Also listed on Discogs');
        var meta = [[l.category, l.subcategory].filter(Boolean).join(' > '), l.format ? 'Format: ' + l.format : '', l.bin ? 'Bin: ' + l.bin : '', l.sku ? 'SKU: ' + l.sku : ''].filter(Boolean);
        return '<tr class="' + (inStock ? '' : 'sl-out') + '" data-g="' + i + '"><td><div class="sl-item"><div class="sl-photo" data-id="' + l.id + '" data-erp="' + esc(l.image) + '"></div><div>'
            + '<a class="sl-title" href="/products/' + l.id + '/edit" target="_blank">' + esc(l.name) + '</a>'
            + (l.artist ? '<div class="sl-artist">Artist: ' + esc(l.artist) + '</div>' : '')
            + (tags ? '<div class="sl-tags">' + tags + '</div>' : '')
            + '<div class="sl-meta">' + meta.map(esc).join('<br>') + '</div></div></div></td><td>' + num(l.hw) + '</td><td>' + num(l.pico) + '</td><td>' + num(l.discogs) + '</td><td>' + money(l.price) + '</td></tr>';
    }
    // First photo that loads wins; if none do, the box stays blank.
    function show(box, urls) {
        if (!urls.length) return;
        var img = new Image();
        img.alt = '';
        img.referrerPolicy = 'no-referrer';
        img.onload = function () { box.innerHTML = ''; box.appendChild(img); };
        img.onerror = function () { show(box, urls.slice(1)); };
        img.src = urls[0];
    }
    // Website cover first, then the ERP's own photo.
    function photos(mine) {
        var boxes = [].slice.call(out.querySelectorAll('.sl-photo'));
        function fill(data) {
            if (mine !== seq) return;
            boxes.forEach(function (b) {
                var w = data[b.getAttribute('data-id')] || {};
                if (w.rejected) return;
                show(b, [w.img, b.getAttribute('data-erp')].filter(Boolean));
            });
        }
        fetch('/reports/shelf-count/photos?ids=' + boxes.map(function (b) { return b.getAttribute('data-id'); }).join(','), { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); }).then(function (j) { fill(j.data || {}); }).catch(function () { fill({}); });
    }
    function run() {
        var v = q.value.trim(), mine = ++seq;
        try { history.replaceState(null, '', v ? ('?q=' + encodeURIComponent(v)) : location.pathname); } catch (e) {}
        if (v.length < 3) { out.innerHTML = ''; return; }
        out.innerHTML = '<div class="sl-note">Looking...</div>';
        fetch('/stock-lookup/data?q=' + encodeURIComponent(v), { headers: { 'Accept': 'application/json' } }).then(function (r) { return r.json(); }).then(function (j) {
            if (mine !== seq) return;
            if (!j.groups.length) { out.innerHTML = '<div class="sl-note">Nothing found.</div>'; return; }
            out.innerHTML = '<table class="sl-table"><thead><tr><th>Item</th><th>Hollywood</th><th>Pico</th><th>Discogs</th><th>Price</th></tr></thead><tbody>'
                + j.groups.map(function (g, i) {
                    var gone = g.listings.filter(function (l) { return l.hw + l.pico + l.discogs <= 0; }).length;
                    return '<tr class="sl-group"><td>' + esc(g.format) + (gone ? '<div><button type="button" class="sl-more" data-i="' + i + '" data-n="' + gone + '">Show ' + gone + ' not in stock</button></div>' : '')
                        + '</td><td>' + num(g.hw) + '</td><td>' + num(g.pico) + '</td><td>' + num(g.discogs) + '</td><td></td></tr>' + g.listings.map(function (l) { return row(l, i); }).join('');
                }).join('') + '</tbody></table><div class="sl-note">Counts are what the ERP shows. The shaded line is the total for that format.'
                + (j.listings >= 300 ? ' Too many matches to show them all, so add the artist or album.' : '') + '</div>';
            photos(mine);
        }).catch(function () { if (mine === seq) out.innerHTML = '<div class="sl-note">Search did not load. Try again.</div>'; });
    }
    q.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(run, 300); });
    out.addEventListener('click', function (e) {
        var m = e.target.closest('.sl-more');
        if (!m) return;
        var open = m.classList.toggle('sl-on');
        out.querySelectorAll('.sl-out[data-g="' + m.getAttribute('data-i') + '"]').forEach(function (r) { r.classList.toggle('sl-show', open); });
        m.textContent = (open ? 'Hide ' : 'Show ') + m.getAttribute('data-n') + ' not in stock';
    });
    // Prefill from ?q= after the page finishes loading (a global script
    // clears inputs on load).
    var start = new URLSearchParams(location.search).get('q');
    if (start) { setTimeout(function () { q.value = start; run(); }, 700); }
})();
</script>
@endsection
