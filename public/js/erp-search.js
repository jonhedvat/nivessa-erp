/* "Search ERP" box at the top of the sidebar. Finds any page the person can
   open, by name, by everyday wording (resources/data/erp_search.json), with
   typos, and by what people picked before. Asks the AI when unsure. */
(function (root) {
    'use strict';
    var STOP = {};
    'how do i to the a an where is are can my go see page tab need show me of for in on at please what get find we our it with from this that does you'.split(' ').forEach(function (w) { STOP[w] = 1; });

    function norm(s) {
        return String(s || '').toLowerCase().replace(/['’]/g, '').replace(/&/g, ' and ').replace(/[^a-z0-9]+/g, ' ').trim();
    }
    function stem(w) {
        if (w.length > 4 && /ies$/.test(w)) { return w.slice(0, -3) + 'y'; }
        if (w.length > 5 && /ing$/.test(w)) { w = w.slice(0, -3); return /(.)\1$/.test(w) && !/ll$/.test(w) ? w.slice(0, -1) : w; }
        if (w.length > 4 && /[^aeiou]ed$/.test(w)) { return w.slice(0, -2); }
        if (w.length > 3 && /s$/.test(w) && !/ss$/.test(w)) { return w.slice(0, -1); }
        return w;
    }
    function words(s) { return norm(s).split(' ').filter(Boolean); }
    // Typo distance (swapped letters count once), giving up past max.
    function near(a, b, max) {
        if (Math.abs(a.length - b.length) > max) { return false; }
        var pp = null, p = [], c, i, j;
        for (j = 0; j <= b.length; j++) { p[j] = j; }
        for (i = 1; i <= a.length; i++) {
            c = [i];
            for (j = 1; j <= b.length; j++) {
                var cost = a[i - 1] === b[j - 1] ? 0 : 1;
                c[j] = Math.min(p[j] + 1, c[j - 1] + 1, p[j - 1] + cost);
                if (cost && pp && i > 1 && j > 1 && a[i - 1] === b[j - 2] && a[i - 2] === b[j - 1]) { c[j] = Math.min(c[j], pp[j - 2] + 1); }
            }
            pp = p; p = c;
        }
        return p[b.length] <= max;
    }
    function hit(q, list, exact, prefix, fuzzy) {
        var best = 0, qs = stem(q);
        for (var i = 0; i < list.length; i++) {
            var w = list[i];
            if (w === q || stem(w) === qs) { return exact; }
            if (q.length >= 2 && w.indexOf(q) === 0) { best = Math.max(best, prefix); }
            else if (fuzzy && q.length >= 4 && w.length >= 4 && w[0] === q[0] && near(q, w, q.length >= 7 ? 2 : 1)) { best = Math.max(best, fuzzy); }
        }
        return best;
    }
    function prepare(pages) {
        pages.forEach(function (p) {
            p._t = norm(p.t); p._ts = words(p.t).map(stem).join(' '); p._tw = words(p.t); p._tj = p._t.replace(/ /g, '');
            p._kp = String(p.k || '').split(',').map(norm).filter(Boolean);
            p._kw = p._kp.join(' ').split(' ').filter(Boolean);
            p._sw = words(p.s).concat(words(p.d));
        });
        return pages;
    }
    function search(pages, query) {
        // "where does this record go" is a which-section question, not a page name.
        if (/\bwhere\b.*\b(go|goes|belongs?)$/.test(norm(query))) { query = 'file under'; }
        var q = norm(query), all = words(query);
        if (!q) { return []; }
        var toks = all.filter(function (w) { return !STOP[w]; });
        if (!toks.length) { toks = all; }
        var core = toks.join(' '), stems = toks.map(stem).join(' '), joined = q.replace(/ /g, ''), raw = String(query).toLowerCase().replace(/\s+/g, ' ').trim(), out = [];
        pages.forEach(function (p) {
            var sum = 0, missed = 0;
            toks.forEach(function (w) {
                var s = Math.max(hit(w, p._tw, 10, 8, 6), hit(w, p._kw, 7, 5, 4), hit(w, p._sw, 3, 2, 0));
                if (!s) { missed++; }
                sum += s;
            });
            var score = sum / toks.length;
            if (missed) { score *= Math.pow(0.75, missed); }
            if (joined.length >= 4 && p._tj.indexOf(joined) === 0) { score = Math.max(score, 9); missed = 0; }
            // Typed without the space: "buyform", "giftcard".
            if (joined.length >= 5 && p._kp.some(function (k) { return k.replace(/ /g, '') === joined; })) { score = Math.max(score, 9); missed = 0; }
            if (score > 0) {
                var bonus = 0;
                if (p._t === q || p._ts === stems) { bonus = 8; }
                else if (q !== core && p._t.indexOf(q) === 0) { bonus = 7; } // typed the start of the name word for word ("buy from")
                else if (p._t.indexOf(q) === 0 || p._t.indexOf(core) === 0) { bonus = 4; }
                else if (toks.length > 1 && p._t.indexOf(core) > -1) { bonus = 3; }
                for (var i = 0; i < p._kp.length; i++) {
                    if (p._kp[i] === q || p._kp[i] === core) { bonus = Math.max(bonus, 16 - score); break; }
                    if (toks.length > 1 && (p._kp[i].indexOf(core) > -1 || (p._kp[i].indexOf(' ') > 0 && core.indexOf(p._kp[i]) > -1))) { bonus = Math.max(bonus, 2.5); }
                }
                // Between "Customers" and "Customer Groups Report", the shorter name is closer to what was typed.
                score += bonus + 1.5 * Math.min(1, q.length / p._t.length);
            }
            for (var lq in (p.l || {})) {
                if (lq === raw) { score += 4 + Math.min(4, p.l[lq]); missed = 0; }
                else if (raw.length >= 3 && lq.indexOf(raw) === 0) { score += 1.5; }
            }
            if (score < 2.5) { return; }
            // Pages the team and this person really use win close calls.
            score += Math.min(1.5, Math.log(1 + (p.p || 0)) / 4) + Math.min(1.5, Math.log(1 + (p.m || 0)) / 2);
            out.push({ page: p, score: score, missed: missed });
        });
        out.sort(function (a, b) { return b.score - a.score; });
        return out;
    }
    // Phone, email, barcode and order numbers aren't pages; look them up instead.
    function kind(q) {
        var d = q.replace(/[\s().+\-]/g, '');
        if (/^\S+@\S+$/.test(q)) { return 'email'; }
        if (/^#?\d{6}$/.test(d)) { return 'order'; }
        if (/^\d{10}$|^1\d{10}$/.test(d)) { return 'phone'; }
        if (/^\d{7,14}$/.test(d)) { return 'barcode'; }
        return 'text';
    }
    var api = { prepare: prepare, search: search, kind: kind, norm: norm };
    root.ErpSearch = api;
    if (typeof document === 'undefined') { return; }

    var box = document.getElementById('erp-search');
    if (!box) { return; }
    var input = document.getElementById('erp-search-input');
    var ghost = document.getElementById('erp-search-ghost');
    var cfg = JSON.parse(document.getElementById('erp-search-data').textContent);
    var pages = prepare(cfg.pages), byUrl = {};
    pages.forEach(function (p) { byUrl[p.u] = p; });
    var artists = {};
    (cfg.artists || []).forEach(function (a) { artists[a] = 1; });
    var token = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
    var drop = document.createElement('div');
    drop.id = 'erp-search-drop';
    drop.setAttribute('role', 'listbox');
    document.body.appendChild(drop);
    var rows = [], active = 0, timer = null, seq = 0, guesses = {};

    function post(url, body) {
        return fetch(url, {
            method: 'POST', credentials: 'same-origin', keepalive: true,
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify(body)
        });
    }
    function lookups(q) {
        var e = encodeURIComponent(q), k = kind(q), out = [];
        var stock = cfg.can.stock && { icon: 'fa-search', t: 'Do we have “' + q + '”?', s: 'Search stock at both stores', u: '/stock-lookup?q=' + e };
        var cust = cfg.can.customers && { icon: 'fa-user', t: 'Find customer “' + q + '”', s: 'Customers', u: '/contacts?type=customer&search=' + e };
        var order = cfg.can.orders && { icon: 'fa-globe', t: 'Find website order ' + q, s: 'Website Orders', u: '/website-orders/all?q=' + encodeURIComponent(q.replace('#', '')) };
        if (k === 'order') { out = [order, stock]; }
        else if (k === 'phone' || k === 'email') { out = [cust]; }
        else if (k === 'barcode') { out = [stock]; }
        else { out = [stock, cust]; }
        return out.filter(Boolean);
    }
    function pageRow(p, note) { return { icon: 'fa-file-alt', t: p.t, s: note || p.s, u: p.u, page: p }; }

    function build() {
        var q = input.value.trim(), my = ++seq;
        clearTimeout(timer);
        rows = []; active = 0;
        if (!q) {
            var mine = pages.filter(function (p) { return p.m > 0 && p.u !== '/home'; }).sort(function (a, b) { return b.m - a.m; }).slice(0, 6);
            rows = mine.map(function (p) { return pageRow(p); });
            return render(rows.length ? 'You use these most' : '');
        }
        var k = kind(q), found = k === 'text' ? search(pages, q) : [];
        var strong = found.length && found[0].score >= 7 && !found[0].missed;
        // An artist we carry whose name looks like a mistyped page ("prince" / "price").
        var artist = k === 'text' && artists[norm(q)] === 1;
        var ask = k === 'text' && !strong && !artist && q.length >= 4;
        var guessed = (guesses[q.toLowerCase()] || []).map(function (u) { return byUrl[u]; }).filter(Boolean);
        // One or two words matching no page: most likely an artist or a customer.
        var named = artist || (!found.length && k === 'text' && q.length >= 2 && words(q).length <= 2);
        if (named) { rows = lookups(q); }
        guessed.forEach(function (p) { rows.push(pageRow(p, (p.s ? p.s + ' · ' : '') + 'Best guess')); });
        // Weak matches are noise once there is a good one.
        var floor = found.length ? found[0].score * 0.45 : 0;
        found.filter(function (f) { return f.score >= floor && guessed.indexOf(f.page) < 0; }).slice(0, 7 - guessed.length)
            .forEach(function (f) { rows.push(pageRow(f.page)); });
        if (q.length >= 2 && !named) { rows = rows.concat(lookups(q)); }
        if (window.ErpHelpAsk && k === 'text' && q.length >= 4) { rows.push({ icon: 'fa-question-circle', t: 'Ask the ERP: “' + q + '”', s: 'Get an answer', ask: q }); }
        var waiting = ask && !(q.toLowerCase() in guesses);
        render('', waiting);
        if (waiting) {
            timer = setTimeout(function () {
                post(cfg.guessUrl, { q: q }).then(function (r) { return r.ok ? r.json() : { pages: [] }; }).catch(function () { return { pages: [] }; }).then(function (d) {
                    guesses[q.toLowerCase()] = d.pages || [];
                    if (my !== seq) { return; }
                    // Don't move the list under someone already arrowing through it.
                    if (active > 0) { var w = drop.querySelector('.es-wait'); if (w) { w.remove(); } return; }
                    if (drop.classList.contains('open')) { build(); }
                });
            }, 600);
        }
    }
    function el(tag, cls, text) { var n = document.createElement(tag); if (cls) { n.className = cls; } if (text != null) { n.textContent = text; } return n; }
    function render(head, waiting) {
        drop.innerHTML = '';
        if (head) { drop.appendChild(el('div', 'es-head', head)); }
        if (waiting) { drop.appendChild(el('div', 'es-head es-wait', 'Guessing what you mean…')); }
        rows.forEach(function (r, i) {
            var a = el('a', 'es-row' + (i === active ? ' on' : ''));
            a.href = r.u || '#';
            a.setAttribute('role', 'option');
            a.appendChild(el('i', 'fa fas ' + r.icon));
            var tx = el('span', 'es-tx');
            tx.appendChild(el('span', 'es-t', r.t));
            if (r.s) { tx.appendChild(el('span', 'es-s', r.s)); }
            a.appendChild(tx);
            a.addEventListener('mousedown', function (e) { e.preventDefault(); }); // keep the box focused until the click lands
            a.addEventListener('click', function (e) {
                if (r.ask) { e.preventDefault(); }
                go(r, e.metaKey || e.ctrlKey || e.shiftKey ? 'browser' : (r.ask ? '' : 'browser'));
            });
            drop.appendChild(a);
        });
        drop.classList.toggle('open', rows.length > 0 || !!waiting);
        place(); paintGhost();
    }
    // Gray rest-of-the-word inside the box; Tab or → fills it in.
    function completion() {
        var v = input.value, first = rows[active];
        if (!v || !first || !first.page || input.scrollWidth > input.clientWidth) { return ''; }
        var t = first.page.t;
        return t.toLowerCase().indexOf(v.toLowerCase()) === 0 ? t.slice(v.length) : '';
    }
    function paintGhost() {
        var rest = completion();
        ghost.innerHTML = '';
        if (!rest) { return; }
        var typed = el('span', '', input.value); typed.style.visibility = 'hidden';
        ghost.appendChild(typed); ghost.appendChild(document.createTextNode(rest));
    }
    function place() {
        var r = input.getBoundingClientRect();
        drop.style.left = Math.max(8, r.left) + 'px';
        drop.style.top = (r.bottom + 6) + 'px';
        drop.style.maxHeight = Math.max(160, window.innerHeight - r.bottom - 20) + 'px';
    }
    function close() { seq++; clearTimeout(timer); drop.classList.remove('open'); ghost.innerHTML = ''; }
    // Every finished search is saved: u is what they opened, '' when they left
    // without picking anything. Half-typed words are not sent.
    var saved = '', longest = '';
    function save(q, u) {
        q = q.trim();
        if (q.length < 2 || (!u && q === saved)) { return; }
        saved = q; longest = '';
        post(cfg.pickUrl, { q: q, u: u }).catch(function () {});
    }
    function go(r, how) {
        var q = input.value.trim();
        save(q, r.ask ? 'ask' : r.u);
        if (r.ask) { close(); input.value = ''; window.ErpHelpAsk(r.ask); return; }
        if (how !== 'browser') { window.location.href = r.u; }
    }
    function move(n) {
        if (!rows.length) { return; }
        active = (active + n + rows.length) % rows.length;
        drop.querySelectorAll('.es-row').forEach(function (a, i) {
            a.classList.toggle('on', i === active);
            if (i === active) { a.scrollIntoView({ block: 'nearest' }); }
        });
        paintGhost();
    }
    input.addEventListener('input', function () {
        var v = input.value.trim();
        if (!v) { save(longest, ''); longest = ''; saved = ''; } else if (v.length > longest.length) { longest = v; }
        build();
    });
    window.addEventListener('pagehide', function () { save(input.value, ''); });
    input.addEventListener('focus', build);
    input.addEventListener('blur', function () { setTimeout(function () { if (document.activeElement !== input) { save(input.value, ''); close(); } }, 120); });
    input.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowDown') { e.preventDefault(); move(1); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1); }
        else if (e.key === 'Enter') { e.preventDefault(); if (rows[active] && input.value.trim()) { go(rows[active]); } }
        else if (e.key === 'Escape') { save(input.value, ''); input.value = ''; longest = ''; close(); input.blur(); }
        else if ((e.key === 'Tab' && !e.shiftKey) || (e.key === 'ArrowRight' && input.selectionStart === input.value.length)) {
            var rest = completion();
            if (rest) { e.preventDefault(); input.value = rows[active].page.t; build(); }
        }
    });
    window.addEventListener('resize', place);
    window.addEventListener('scroll', function () { if (drop.classList.contains('open')) { place(); } }, true);

    function openBox() {
        if (document.body.classList.contains('sidebar-collapse') || input.offsetParent === null || input.getBoundingClientRect().left < 0) {
            var t = document.querySelector('.sidebar-toggle');
            if (t) { t.click(); }
            setTimeout(function () { input.focus(); }, 350);
        } else { input.focus(); input.select(); }
    }
    document.getElementById('erp-search-mini').addEventListener('click', openBox);
    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey && String(e.key).toLowerCase() === 'k') { e.preventDefault(); openBox(); }
    });
})(typeof window !== 'undefined' ? window : this);
