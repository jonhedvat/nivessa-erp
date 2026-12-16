@extends('layouts.app')
@section('title', 'Genre Bible')

@section('content')
<style>
.gb-wrap { max-width: 1000px; margin: 0 auto; padding: 24px 16px 60px; color: #1F1B16; }
.gb-wrap h1 { font-size: 26px; font-weight: 700; margin: 0 0 6px; }
.gb-intro { color: #6B6155; font-size: 14px; margin: 0 0 14px; }
.gb-controls { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-bottom: 8px; }
.gb-search { flex: 1 1 260px; height: 44px; font-size: 17px; border: 1px solid #E1D7C4; border-radius: 10px; padding: 0 14px; }
.gb-select { height: 44px; font-size: 15px; border: 1px solid #E1D7C4; border-radius: 10px; padding: 0 10px; background: #fff; }
.gb-check { font-size: 15px; font-weight: 600; display: inline-flex; gap: 6px; align-items: center; cursor: pointer; margin: 0; }
.gb-count { color: #6B6155; font-size: 13px; margin: 6px 0 10px; }
.gb-table { width: 100%; border-collapse: collapse; font-size: 15px; background: #fff; border: 1px solid #E6DCCF; }
.gb-table th { text-align: left; background: #FAF6EE; padding: 9px 12px; font-size: 12px; text-transform: uppercase; letter-spacing: .03em; color: #6B6155; position: sticky; top: 0; }
.gb-table td { padding: 8px 12px; border-top: 1px solid #F3ECE1; vertical-align: top; }
.gb-genre { font-weight: 700; }
.gb-diff td { background: #FFF8DC; }
.gb-was { color: #8E8273; text-decoration: line-through; }
.gb-filed { color: #6B6155; font-size: 13px; }
.gb-tabs { display: flex; gap: 6px; margin: 0 0 14px; }
.gb-tabs a { padding: 8px 14px; border-radius: 999px; border: 1px solid #E1D7C4; color: #3B2E2A; font-weight: 600; text-decoration: none; }
.gb-tabs a.on { background: #3B2E2A; color: #fff; border-color: #3B2E2A; }
.gb-new { color: #8E8273; font-size: 12px; }
.gb-fix { white-space: nowrap; }
.gb-fix select { height: 30px; font-size: 13px; border: 1px solid #E1D7C4; border-radius: 6px; max-width: 150px; }
.gb-btn { height: 30px; font-size: 13px; font-weight: 700; border: 0; border-radius: 6px; background: #3B2E2A; color: #fff; padding: 0 10px; margin-left: 4px; }
.gb-btn:disabled { opacity: .5; }
.gb-btn-lg { height: 44px; font-size: 15px; padding: 0 14px; border-radius: 10px; }
.gb-msg { font-size: 12px; color: #2E7D32; display: block; margin-top: 3px; white-space: normal; }
.gb-msg.err { color: #C62828; }
.gb-undo { background: none; border: 0; padding: 0; color: #1565C0; text-decoration: underline; font-size: 12px; }
.gb-bulk { margin: 6px 0 10px; font-size: 14px; }
.gb-fu { white-space: nowrap; }
.gb-fu input { width: 110px; height: 30px; font-size: 14px; font-weight: 700; text-transform: uppercase; border: 1px solid #E1D7C4; border-radius: 6px; padding: 0 6px; }
.gb-fu input.saved { border-color: #2E7D32; background: #F1F8E9; }
.gb-fu input.err { border-color: #C62828; }
.gb-futag { display: inline-block; border: 1px solid #1F1B16; padding: 0 5px; font-weight: 700; text-transform: uppercase; font-size: 13px; }
.gb-tabck { display: block; font-size: 12px; font-weight: 600; color: #3B2E2A; margin: 3px 0 0; cursor: pointer; }
.gb-tabck input { margin: 0 4px 0 0; vertical-align: -2px; }
.gb-tabck .n { color: #8E8273; font-weight: 400; }
.gb-tabck.need { color: #C62828; }
.gb-help { background: #FAF6EE; border: 1px solid #E6DCCF; border-radius: 10px; padding: 10px 14px; font-size: 14px; margin: 0 0 14px; }
</style>
<div class="gb-wrap">
    <h1>Genre Bible</h1>
    <div class="gb-tabs">
        <a href="/genre-bible" class="on">All artists</a>
        <a href="/genre-bible?tab=decide">Needs a decision ({{ $decideCount }})</a>
        <a href="/genre-bible?tab=tabs">Tabs to make ({{ $toMakeCount }})</a>
    </div>
    <p class="gb-intro">
        Every artist and the genre section they go in. The genre comes from the artist sheet, unless most of
        our products by that artist are filed in a different genre ({{ $minProducts }}+ products). Then that
        genre wins, and the row is highlighted. Artists we carry ({{ $minProducts }}+ products) who aren't on the
        sheet ({{ $extraCount }}) are added under the genre most of their products are in. Same list as
        <a href="https://nivessa.com/genre-bible" target="_blank" rel="noopener">nivessa.com/genre-bible</a>.
    </p>
    <div class="gb-help">
        <b>File under</b>: where an artist's records go in the bins when it isn't the obvious letter.
        Pink Floyd → their own <span class="gb-futag">Pink Floyd</span> tab (not F). Click <b>Make tab</b> (or type a tab name) and it saves;
        every label printed for that artist then says <span class="gb-futag">File under: Pink Floyd</span>.
        Tick <b>Pico tab</b> / <b>Hollywood tab</b> once that store has the divider; red means records are there but no tab yet
        (see <a href="/genre-bible?tab=tabs">Tabs to make</a>).
        Leave it blank for normal filing. Artists not listed? Add them below with a File under.
    </div>
    <div class="gb-controls">
        <input class="gb-search" id="gbQ" type="search" placeholder="Search an artist" autofocus>
        <select class="gb-select" id="gbG">
            <option value="">All genres</option>
            @foreach ($genres as $g)
                <option value="{{ $g }}">{{ $g }}</option>
            @endforeach
        </select>
        <label class="gb-check"><input type="checkbox" id="gbD"> Only where it differs ({{ $differCount }})</label>
        <label class="gb-check"><input type="checkbox" id="gbF"> Only with a File under (<span id="gbFN">{{ count(array_filter(array_column($rows, 'fileUnder'))) }}</span>)</label>
        @if ($canEdit)
            <label class="gb-check"><input type="checkbox" id="gbS"> Only split across genres ({{ collect($rows)->where('toMove', '>', 0)->count() }})</label>
        @endif
    </div>
    @if ($canEdit)
        <form class="gb-controls" id="gbAdd" autocomplete="off">
            <input class="gb-search" id="gbAddName" placeholder="Add an artist (or change one's genre)" maxlength="191">
            <select class="gb-select" id="gbAddGenre">
                <option value="">Genre…</option>
                @foreach ($genres as $g)
                    <option value="{{ $g }}">{{ $g }}</option>
                @endforeach
            </select>
            <input class="gb-select" id="gbAddFu" placeholder="File under (optional)" maxlength="64" style="width:180px">
            <button type="submit" class="gb-btn gb-btn-lg">Add artist</button>
            <span id="gbAddMsg"></span>
        </form>
        <div class="gb-bulk">
            <button type="button" class="gb-btn gb-btn-lg" id="gbAll">Make every shown artist one genre</button>
            <span style="margin-left:14px">Send checked (<b id="gbCk">0</b>) to</span>
            <select class="gb-select" id="gbTo">
                @foreach ($genres as $g)
                    <option value="{{ $g }}">{{ $g }}</option>
                @endforeach
            </select>
            <button type="button" class="gb-btn gb-btn-lg" id="gbSend">Send</button>
            <span id="gbAllMsg"></span>
        </div>
    @endif
    <div class="gb-count" id="gbN"></div>
    <div id="gbNone" style="display:none;margin:8px 0;color:#000">
        <b id="gbNoneName"></b> is not on the list yet.
        @if ($canEdit)
            <button type="button" class="gb-btn" id="gbNoneAdd">Add it</button>
        @else
            Ask a manager to add it.
        @endif
    </div>
    <table class="gb-table">
        <thead><tr>@if ($canEdit)<th><input type="checkbox" id="gbCkAll" title="Check all shown"></th>@endif<th>Artist</th><th>Genre</th><th>How we file it</th><th>File under</th>@if ($canEdit)<th>Make all one genre</th>@endif</tr></thead>
        <tbody id="gbBody">
        @foreach ($rows as $r)
            <tr class="{{ $r['differs'] ? 'gb-diff' : '' }}" data-n="{{ mb_strtolower($r['name']) }}" data-g="{{ $r['genre'] }}" data-d="{{ $r['differs'] ? 1 : 0 }}" data-m="{{ $r['toMove'] }}" data-a="{{ $r['name'] }}" data-f="{{ $r['fileUnder'] ? 1 : 0 }}">
                @if ($canEdit)
                    <td>@if ($r['counts'])<input type="checkbox" class="gb-ck" aria-label="Select {{ $r['name'] }}">@endif</td>
                @endif
                <td><a href="/stock-lookup?q={{ urlencode($r['name']) }}">{{ $r['name'] }}</a></td>
                <td>
                    <span class="gb-genre">{{ $r['genre'] }}</span>
                    @if ($r['differs'])
                        <br><span class="gb-was">Sheet: {{ $r['sheet'] }}</span>
                    @elseif ($r['added'])
                        <br><span class="gb-new">Added on this page</span>
                    @elseif ($r['sheet'] === null)
                        <br><span class="gb-new">Not on the sheet, from how we file it</span>
                    @endif
                </td>
                <td class="gb-filed">
                    @if ($r['counts'])
                        {{ implode(' · ', array_map(function ($bin, $n) { return $bin . ' ' . $n; }, array_keys($r['counts']), $r['counts'])) }}
                    @else
                        No products yet
                    @endif
                </td>
                <td class="gb-fu">
                    @if ($canEdit)
                        <input type="text" maxlength="64" value="{{ $r['fileUnder'] }}" data-was="{{ $r['fileUnder'] }}" placeholder="—" aria-label="File {{ $r['name'] }} under" title="Where {{ $r['name'] }} goes in the bins. Prints on the label. Enter to save, blank to clear.">
                        <button type="button" class="gb-undo gb-own" style="{{ $r['fileUnder'] ? 'display:none' : '' }}">Make tab</button>
                        <div class="gb-tabboxes" style="{{ $r['fileUnder'] ? '' : 'display:none' }}">
                            @foreach ($stores as $st => $label)
                                <label class="gb-tabck {{ !$r['tabs'][$st] && $r['stock'][$st] > 0 ? 'need' : '' }}"><input type="checkbox" class="gb-tab" data-s="{{ $st }}" {{ $r['tabs'][$st] ? 'checked' : '' }}>{{ $label }} tab <span class="n">({{ $r['stock'][$st] }} in stock)</span></label>
                            @endforeach
                        </div>
                    @elseif ($r['fileUnder'])
                        <span class="gb-futag">{{ $r['fileUnder'] }}</span>
                    @endif
                </td>
                @if ($canEdit)
                    <td class="gb-fix">
                        @if ($r['toMove'] > 0)
                            <select aria-label="Genre for {{ $r['name'] }}">
                                @foreach ($genres as $g)
                                    <option value="{{ $g }}" {{ $g === $r['genre'] ? 'selected' : '' }}>{{ $g }}</option>
                                @endforeach
                            </select><button type="button" class="gb-btn gb-one">Make all</button>
                        @endif
                    </td>
                @endif
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
@endsection

@section('javascript')
<script>
(function () {
    var q = document.getElementById('gbQ'), g = document.getElementById('gbG'), d = document.getElementById('gbD'),
        s = document.getElementById('gbS'), f = document.getElementById('gbF'),
        n = document.getElementById('gbN'), rows = document.getElementById('gbBody').rows, timer = null;
    // Match ignoring accents, punctuation, spacing and a leading "The".
    function norm(t) {
        t = String(t || '').toLowerCase();
        if (t.normalize) t = t.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
        t = t.replace(/&/g, ' and ').replace(/[^a-z0-9]+/g, ' ').trim().replace(/^the /, '');
        return t.replace(/ /g, '');
    }
    for (var k = 0; k < rows.length; k++) rows[k].setAttribute('data-nn', norm(rows[k].getAttribute('data-a')));
    var none = document.getElementById('gbNone'), noneName = document.getElementById('gbNoneName'),
        noneAdd = document.getElementById('gbNoneAdd');
    if (noneAdd) noneAdd.addEventListener('click', function () {
        var box = document.getElementById('gbAddName');
        box.value = q.value.trim();
        box.scrollIntoView({ block: 'center' });
        box.focus();
    });
    function run() {
        var term = norm(q.value), genre = g.value, only = d.checked, split = s && s.checked, shown = 0;
        for (var i = 0; i < rows.length; i++) {
            var r = rows[i], ok = (!term || r.getAttribute('data-nn').indexOf(term) !== -1)
                && (!genre || r.getAttribute('data-g') === genre)
                && (!only || r.getAttribute('data-d') === '1')
                && (!split || r.getAttribute('data-m') !== '0')
                && (!f.checked || r.getAttribute('data-f') === '1');
            r.style.display = ok ? '' : 'none';
            if (ok) shown++;
        }
        n.textContent = shown.toLocaleString() + ' of ' + rows.length.toLocaleString() + ' artists';
        var miss = !shown && term && !genre && !only && !split && !f.checked;
        none.style.display = miss ? '' : 'none';
        if (miss) noneName.textContent = q.value.trim();
    }
    q.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(run, 120); });
    g.addEventListener('change', run);
    d.addEventListener('change', run);
    if (s) s.addEventListener('change', run);
    f.addEventListener('change', run);
    var startQ = new URLSearchParams(location.search).get('q');
    if (startQ) q.value = startQ;
    run();

    // ── Make all one genre ────────────────────────────────────────────
    var token = (document.querySelector('meta[name="csrf-token"]') || {}).content;
    function esc(t) { var x = document.createElement('div'); x.textContent = t == null ? '' : String(t); return x.innerHTML; }
    function post(url, body) {
        return fetch(url, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
            body: JSON.stringify(body)
        }).then(function (r) { return r.json().then(function (j) { if (!r.ok) throw new Error(j.error || ('Error ' + r.status)); return j; }); });
    }
    function msg(row, html, err) {
        var cell = row.querySelector('.gb-fix') || row.cells[row.cells.length - 1], m = cell.querySelector('.gb-msg');
        if (!m) { m = document.createElement('span'); m.className = 'gb-msg'; cell.appendChild(m); }
        m.className = 'gb-msg' + (err ? ' err' : '');
        m.innerHTML = html;
    }
    function fmtCounts(c) {
        var parts = [];
        for (var k in c) parts.push(k + ' ' + c[k]);
        return parts.length ? parts.join(' · ') : 'No products yet';
    }
    function unify(row, forced) {
        var sel = row.querySelector('.gb-fix select'), btn = row.querySelector('.gb-one') || {}, genre = forced || sel.value;
        btn.disabled = true;
        return post('/genre-bible/unify', { artist: row.getAttribute('data-a'), genre: genre }).then(function (j) {
            row.querySelector('.gb-filed').textContent = fmtCounts(j.counts);
            row.querySelector('.gb-genre').textContent = genre;
            row.setAttribute('data-g', genre);
            row.setAttribute('data-m', '0');
            if (sel) sel.value = genre;
            var ck = row.querySelector('.gb-ck');
            if (ck) { ck.checked = false; countChecked(); }
            var text = 'Moved ' + j.moved + ' to ' + esc(genre) + '.';
            if (j.skipped.length) text += ' Skipped: ' + esc(j.skipped.join('; ')) + '.';
            if (j.undo) text += ' <button type="button" class="gb-undo" data-u="' + esc(j.undo) + '">Undo</button>';
            msg(row, text, false);
            return j;
        }).catch(function (e) {
            msg(row, esc(e.message), true);
            return null;
        }).then(function (j) { btn.disabled = false; return j; });
    }
    document.getElementById('gbBody').addEventListener('click', function (e) {
        var row = e.target.closest('tr');
        if (e.target.classList.contains('gb-own')) {
            var fi = row.querySelector('.gb-fu input');
            fi.value = row.getAttribute('data-a');
            saveFu(fi);
            return;
        }
        if (e.target.classList.contains('gb-one')) {
            var genre = row.querySelector('.gb-fix select').value;
            if (!confirm('Move every ' + row.getAttribute('data-a') + ' product to ' + genre + '?')) return;
            unify(row);
        } else if (e.target.classList.contains('gb-undo')) {
            e.target.disabled = true;
            post('/genre-bible/undo', { undo: e.target.getAttribute('data-u') }).then(function (j) {
                msg(row, 'Undone: ' + j.restored + ' product(s) put back. Reload to see counts.', false);
            }).catch(function (err) { msg(row, esc(err.message), true); });
        }
    });
    // ── File under (saves on Enter / leaving the box) ─────────────────
    function saveFu(inp) {
        var val = inp.value.trim(), row = inp.closest('tr');
        if (val === (inp.getAttribute('data-was') || '')) return;
        inp.classList.remove('saved', 'err');
        post('/genre-bible/file-under', { name: row.getAttribute('data-a'), file_under: val }).then(function (j) {
            inp.value = j.file_under || '';
            inp.setAttribute('data-was', inp.value);
            row.setAttribute('data-f', inp.value ? '1' : '0');
            var boxes = row.querySelector('.gb-tabboxes'), own = row.querySelector('.gb-own');
            if (boxes) boxes.style.display = inp.value ? '' : 'none';
            if (own) own.style.display = inp.value ? 'none' : '';
            inp.classList.add('saved');
            inp.title = inp.value ? 'Saved. Labels will say File under: ' + inp.value.toUpperCase() : 'Cleared.';
            var c = 0;
            for (var i = 0; i < rows.length; i++) if (rows[i].getAttribute('data-f') === '1') c++;
            document.getElementById('gbFN').textContent = c;
        }).catch(function (e) { inp.classList.add('err'); inp.title = e.message; });
    }
    document.getElementById('gbBody').addEventListener('change', function (e) {
        if (!e.target.classList.contains('gb-tab')) return;
        var cb = e.target, lab = cb.parentNode;
        cb.disabled = true;
        post('/genre-bible/tab', { name: cb.closest('tr').getAttribute('data-a'), store: cb.getAttribute('data-s'), has: cb.checked })
            .then(function () { if (cb.checked) lab.classList.remove('need'); })
            .catch(function (err) { cb.checked = !cb.checked; alert(err.message); })
            .then(function () { cb.disabled = false; });
    });
    document.getElementById('gbBody').addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && e.target.closest('.gb-fu')) { e.preventDefault(); e.target.blur(); }
    });
    document.getElementById('gbBody').addEventListener('focusout', function (e) {
        if (e.target.closest('.gb-fu') && e.target.tagName === 'INPUT') saveFu(e.target);
    });

    var addForm = document.getElementById('gbAdd');
    if (addForm) addForm.addEventListener('submit', function (e) {
        e.preventDefault();
        var name = document.getElementById('gbAddName').value.trim(), genre = document.getElementById('gbAddGenre').value,
            m = document.getElementById('gbAddMsg');
        if (!name || !genre) { m.textContent = 'Type an artist and pick a genre.'; return; }
        m.textContent = 'Saving...';
        post('/genre-bible/artist', { name: name, genre: genre, file_under: document.getElementById('gbAddFu').value.trim() }).then(function (j) {
            m.textContent = (j.updated ? 'Updated ' : 'Added ') + name + ' to ' + genre + '. Reloading...';
            location.href = location.pathname + '?q=' + encodeURIComponent(name);
        }).catch(function (err) { m.textContent = err.message; });
    });
    var allMsg = document.getElementById('gbAllMsg'), ckN = document.getElementById('gbCk');
    function countChecked() { if (ckN) ckN.textContent = document.querySelectorAll('.gb-ck:checked').length; }
    document.getElementById('gbBody').addEventListener('change', function (e) { if (e.target.classList.contains('gb-ck')) countChecked(); });
    var ckAll = document.getElementById('gbCkAll');
    if (ckAll) ckAll.addEventListener('change', function () {
        for (var i = 0; i < rows.length; i++) {
            var c = rows[i].querySelector('.gb-ck');
            if (c && rows[i].style.display !== 'none') c.checked = ckAll.checked;
        }
        countChecked();
    });
    function runQueue(todo, genre, button) {
        button.disabled = true;
        var done = 0, moved = 0, failed = 0;
        (function next() {
            if (!todo.length) {
                button.disabled = false;
                allMsg.textContent = 'Done: ' + moved + ' products moved for ' + done + ' artists' + (failed ? ', ' + failed + ' failed' : '') + '. Each row has its own Undo.';
                return;
            }
            var r = todo.shift();
            allMsg.textContent = 'Working... ' + done + ' artists done, ' + todo.length + ' left';
            unify(r, genre).then(function (j) { done++; if (j) moved += j.moved; else failed++; next(); });
        })();
    }
    var send = document.getElementById('gbSend');
    if (send) send.addEventListener('click', function () {
        var todo = [], genre = document.getElementById('gbTo').value;
        for (var i = 0; i < rows.length; i++) {
            var c = rows[i].querySelector('.gb-ck');
            if (c && c.checked) todo.push(rows[i]);
        }
        if (!todo.length) { allMsg.textContent = 'Check some artists first.'; return; }
        if (!confirm('Move every product by ' + todo.length + ' checked artist(s) to ' + genre + '?')) return;
        runQueue(todo, genre, send);
    });
    var all = document.getElementById('gbAll');
    if (all) all.addEventListener('click', function () {
        var todo = [], products = 0;
        for (var i = 0; i < rows.length; i++) {
            var r = rows[i];
            if (r.style.display !== 'none' && r.getAttribute('data-m') !== '0' && r.querySelector('.gb-one')) {
                todo.push(r);
                products += parseInt(r.getAttribute('data-m'), 10) || 0;
            }
        }
        if (!todo.length) { allMsg.textContent = 'Nothing to move in the rows shown.'; return; }
        if (!confirm('Make ' + todo.length + ' artists one genre each (about ' + products + ' products), using the genre picked on each row?')) return;
        runQueue(todo, null, all);
    });
})();
</script>
@endsection
