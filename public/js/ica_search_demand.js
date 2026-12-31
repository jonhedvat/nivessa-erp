/**
 * "What people asked for that we don't have" on Order for this Week.
 * Loads /search-demand once per period and filters in the browser. Ticked
 * titles are read by inventory_check_assistant.js through ICA_DEMAND.picks().
 *
 * Weekly Reorder shows it too, with window.ICD_OPTS = { store, format, page,
 * onList(upc) }: one store and one format, and titles its own list already
 * orders can't be ticked twice.
 */
(function () {
    'use strict';
    var card = document.getElementById('ica_search_demand');
    if (!card) return;
    var body = document.getElementById('icd_body');
    var OPT = window.ICD_OPTS || {};
    var PAGE = OPT.page || 25;
    var FORMATS = { lp: 'Vinyl', cd: 'CD', cassette: 'Cassette' };
    var state = { days: '30', source: 'all', stock: 'none' };
    var data = {};      // days -> payload
    var picked = {};    // listing key -> { listing, qty }
    var shown = PAGE;
    var expanded = {};  // term -> true when all its titles are showing

    window.ICA_DEMAND = {
        picks: function () {
            return Object.keys(picked).map(function (k) {
                return Object.assign({}, picked[k].l, { qty: picked[k].qty });
            });
        }
    };

    function esc(s) {
        return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }
    function keyOf(l) { return l.upc || (l.supplier_key + '|' + l.title); }
    function sum(o) { return Object.keys(o).reduce(function (t, k) { return t + o[k]; }, 0); }
    // Titles in the format being ordered (all of them on Order for this Week).
    function titles(r) { return OPT.format ? r.listings.filter(function (l) { return l.format === OPT.format; }) : r.listings; }
    function hits(r) { return state.source === 'web' ? r.web : (state.source === 'pos' ? r.pos : r.web + r.pos); }
    function storeId() {
        if (OPT.store) return String(OPT.store);
        var el = document.getElementById('ica_location_id');
        return el ? el.value : '';
    }
    function day(iso) {
        var p = (iso || '').split('-');
        return p.length === 3 ? Number(p[1]) + '/' + Number(p[2]) : '';
    }

    function load(fresh) {
        var days = state.days;
        if (data[days] && !fresh) { render(); return; }
        body.innerHTML = '<div class="icd-msg"><i class="fa fa-spinner fa-spin"></i> Checking searches against stock and distributors…</div>';
        fetch(window.ICA_DEMAND_URL + '?days=' + days + (fresh ? '&fresh=1' : ''), {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (j) {
            if (!j || !j.success) throw new Error((j && j.message) || 'no answer from the server');
            data[days] = j;
            if (state.days === days) render();
        }).catch(function (e) {
            if (state.days !== days) return;
            body.innerHTML = '<div class="icd-msg">Couldn\'t load searches: ' + esc(e.message)
                + ' <button type="button" class="btn btn-default btn-xs" data-icd-retry>Try again</button></div>';
        });
    }

    function visibleRows(d) {
        var store = storeId();
        var orderable = document.getElementById('icd_orderable').checked;
        var other = document.getElementById('icd_other').checked;
        return d.rows.filter(function (r) {
            if (!hits(r) || (!r.music && !other) || (orderable && !titles(r).length)) return false;
            if (OPT.format && r.upc_format && r.upc_format !== OPT.format) return false;
            if (state.stock === 'none' || !store) return sum(r.stock) <= 0;
            return !((state.stock === 'store' ? r.stock : r.sealed)[store] > 0);
        }).sort(function (a, b) {
            return hits(b) - hits(a) || (a.last < b.last ? 1 : (a.last > b.last ? -1 : 0));
        });
    }

    // Which format they typed. Most searches are just an artist or album.
    function askedCell(r) {
        if (r.upc) return r.upc_format ? FORMATS[r.upc_format] + '<div class="icd-sub">from the barcode</div>' : '<span class="icd-sub">Not specified</span>';
        var named = 0;
        var parts = Object.keys(FORMATS).map(function (f) {
            var n = (state.source !== 'pos' && r.asked.web[f] || 0) + (state.source !== 'web' && r.asked.pos[f] || 0);
            named += n;
            return n ? FORMATS[f] + ' ' + n : '';
        }).filter(Boolean);
        if (!named) return '<span class="icd-sub">Not specified</span>';
        var rest = hits(r) - named;
        return parts.join('<br>') + (rest > 0 ? '<div class="icd-sub">' + rest + ' didn\'t say</div>' : '');
    }

    function soldCell(r) {
        if (!r.sold) return '–';
        return r.sold + '<div class="icd-sub" style="white-space:nowrap;">' + Object.keys(FORMATS).filter(function (f) { return r.sold_by[f] > 0; })
            .map(function (f) { return FORMATS[f] + ' ' + r.sold_by[f]; }).join('<br>') + '</div>';
    }

    function stockCell(d, r) {
        var parts = Object.keys(d.locations).filter(function (id) { return r.stock[id] > 0; }).map(function (id) {
            var sealed = r.sealed[id] || 0;
            return esc(d.locations[id]) + ' ' + r.stock[id] + (sealed ? ' (' + sealed + ' sealed)' : ' used');
        });
        return parts.length ? parts.join('<br>') : '<span class="icd-zero">None</span>';
    }

    function titlesCell(r) {
        var list = titles(r);
        if (!list.length) return '<span class="icd-sub">No distributor lists it' + (OPT.format && r.listings.length ? ' on ' + (OPT.format === 'cd' ? 'CD' : FORMATS[OPT.format].toLowerCase()) : '') + '</span>';
        var all = expanded[r.term];
        var html = list.slice(0, all ? 99 : 3).map(function (l) {
            var k = keyOf(l), p = picked[k];
            var price = '$' + Number(l.cost).toFixed(2) + ' ' + esc(l.supplier);
            if (/^https?:/i.test(l.url || '')) price = '<a href="' + esc(l.url) + '" target="_blank" rel="noopener">' + price + '</a>';
            var ordered = l.ordered ? ' <b class="icd-ordered">Ordered ' + day(l.ordered) + '</b>' : '';
            if (!p && OPT.onList && OPT.onList(l.upc)) {
                return '<div class="icd-pick"><span class="icd-fmt">' + FORMATS[l.format] + '</span><span>' + esc(l.title) + ' <span class="icd-sub">' + esc(l.artist)
                    + '</span> <b class="icd-ordered">Already in the order below</b>' + ordered + '</span></div>';
            }
            return '<div class="icd-pick"><input type="checkbox" id="icd_' + esc(k) + '" data-k="' + esc(k) + '"' + (p ? ' checked' : '') + '>'
                + '<input type="number" class="form-control" min="1" max="99" aria-label="Quantity" data-q="' + esc(k) + '" value="' + (p ? p.qty : 1) + '">'
                + '<span class="icd-fmt">' + FORMATS[l.format] + '</span>'
                + '<label for="icd_' + esc(k) + '" style="margin:0;font-weight:400;">' + esc(l.title) + ' <span class="icd-sub">' + esc(l.artist) + '</span>' + ordered + '</label>'
                + '<span class="icd-sub" style="white-space:nowrap;">' + price + '</span></div>';
        }).join('');
        if (!all && list.length > 3) {
            html += '<button type="button" class="btn btn-link btn-xs" style="padding:0;" data-more="' + esc(r.term) + '">Show ' + (list.length - 3) + ' more titles</button>';
        }
        return html;
    }

    function render() {
        var d = data[state.days];
        if (!d) return;
        var rows = visibleRows(d);
        var html = '';
        if (d.web_error) {
            html += '<div class="alert alert-warning">' + (d.web_as_of
                ? 'Today\'s website searches didn\'t load, so these are from ' + esc(d.web_as_of) + '.'
                : 'Website searches didn\'t load, so only register searches are showing.')
                + ' <button type="button" class="btn btn-default btn-xs" data-icd-refresh>Try again</button></div>';
        }
        if (!rows.length) {
            html += '<div class="icd-msg">Nothing here with these filters.</div>';
        } else {
            html += '<div class="icd-scroll"><table class="icd-tbl"><thead><tr><th>Asked for</th><th class="num">Website</th><th class="num">Register</th>'
                + '<th>Format asked for</th><th>In stock</th><th class="num">Sold in a year</th><th>What to order</th></tr></thead><tbody>';
            rows.slice(0, shown).forEach(function (r) {
                var where = Object.keys(r.pos_by).map(function (id) { return esc(d.locations[id] || '') + ' ' + r.pos_by[id]; }).join('<br>');
                html += '<tr><td><span class="icd-term">' + esc(r.term) + '</span><div class="icd-sub">' + (r.upc ? 'Barcode ' + esc(r.upc) + ' · ' : '')
                    + 'last ' + day(r.last) + (r.carried ? '' : ' · never carried') + '</div></td>'
                    + '<td class="num">' + (r.web || '–') + '</td>'
                    + '<td class="num">' + (r.pos || '–') + (where ? '<div class="icd-sub">' + where + '</div>' : '') + '</td>'
                    + '<td>' + askedCell(r) + '</td>'
                    + '<td>' + stockCell(d, r) + '</td>'
                    + '<td class="num">' + soldCell(r) + '</td>'
                    + '<td>' + titlesCell(r) + '</td></tr>';
            });
            html += '</tbody></table></div>';
            if (rows.length > shown) html += '<div style="text-align:center;margin-top:10px;"><button type="button" class="btn btn-default btn-sm" data-icd-more>Show more (' + (rows.length - shown) + ' left)</button></div>';
        }
        html += '<div class="icd-note">' + rows.length + ' searches · checked ' + esc(d.loaded_at)
            + ' <button type="button" class="btn btn-link btn-xs" data-icd-refresh>Refresh</button></div>';
        body.innerHTML = html;
    }

    // ── Wishlists from the last 2 weeks (Weekly Reorder) ──
    var wishCard = document.getElementById('icd_wishlists');
    var wish = null, wishShown = PAGE;
    var KINDS = { request: 'Online request', heart: 'Hearted online', store: 'Asked in store' };

    function loadWishes(fresh) {
        var box = document.getElementById('icw_body');
        box.innerHTML = '<div class="icd-msg"><i class="fa fa-spinner fa-spin"></i> Checking wishlists against stock and distributors…</div>';
        fetch(window.ICD_WISHLIST_URL + (fresh ? '?fresh=1' : ''), {
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (j) {
            if (!j || !j.success) throw new Error((j && j.message) || 'no answer from the server');
            wish = j;
            renderWishes();
        }).catch(function (e) {
            box.innerHTML = '<div class="icd-msg">Couldn\'t load wishlists: ' + esc(e.message)
                + ' <button type="button" class="btn btn-default btn-xs" data-icw-refresh>Try again</button></div>';
        });
    }

    function renderWishes() {
        if (!wish) return;
        var have = document.getElementById('icw_have').checked;
        var rows = wish.rows.filter(function (r) {
            return (!r.format || !OPT.format || r.format === OPT.format) && (have || sum(r.have) <= 0);
        });
        var html = wish.web_error ? '<div class="alert alert-warning">Website wishlists didn\'t load, so only in-store wants are showing. <button type="button" class="btn btn-default btn-xs" data-icw-refresh>Try again</button></div>' : '';
        if (!rows.length) {
            html += '<div class="icd-msg">No wishlist items to order here.</div>';
        } else {
            html += '<div class="icd-scroll"><table class="icd-tbl"><thead><tr><th>Wanted</th><th>Format</th><th class="num">People</th><th>From</th><th>In stock</th><th>What to order</th></tr></thead><tbody>';
            rows.slice(0, wishShown).forEach(function (r) {
                var from = {}, notes = {};
                r.asks.forEach(function (a) {
                    from[KINDS[a.kind] + (a.store ? ', ' + a.store : '')] = 1;
                    if (a.notes) notes[a.notes] = 1;
                });
                var stock = Object.keys(r.have).map(function (s) { return esc(s) + ' ' + r.have[s]; }).join('<br>');
                html += '<tr><td><span class="icd-term">' + esc(r.label) + '</span><div class="icd-sub">last ' + day(r.last) + '</div>'
                    + Object.keys(notes).map(function (n) { return '<div class="icd-sub">Note: ' + esc(n) + '</div>'; }).join('') + '</td>'
                    + '<td>' + (r.format ? FORMATS[r.format] : '<span class="icd-sub">Any</span>') + '</td>'
                    + '<td class="num">' + r.people + '</td>'
                    + '<td>' + Object.keys(from).map(esc).join('<br>') + '</td>'
                    + '<td>' + (stock || '<span class="icd-zero">None</span>') + '</td>'
                    + '<td>' + titlesCell(r) + '</td></tr>';
            });
            html += '</tbody></table></div>';
            if (rows.length > wishShown) html += '<div style="text-align:center;margin-top:10px;"><button type="button" class="btn btn-default btn-sm" data-icw-more>Show more (' + (rows.length - wishShown) + ' left)</button></div>';
        }
        html += '<div class="icd-note">' + rows.length + ' wishlist items · checked ' + esc(wish.loaded_at)
            + ' <button type="button" class="btn btn-link btn-xs" data-icw-refresh>Refresh</button></div>';
        document.getElementById('icw_body').innerHTML = html;
    }

    function findListing(k) {
        var found = null;
        if (wish) wish.rows.forEach(function (r) { r.listings.forEach(function (l) { if (!found && keyOf(l) === k) found = l; }); });
        Object.keys(data).forEach(function (days) {
            data[days].rows.forEach(function (r) {
                r.listings.forEach(function (l) { if (!found && keyOf(l) === k) found = l; });
            });
        });
        return found;
    }
    function changed() { document.dispatchEvent(new CustomEvent('ica:demand-picks')); }

    card.addEventListener('click', function (e) {
        var pill = e.target.closest('.icd-pills button');
        if (pill) {
            var group = pill.parentNode;
            group.querySelectorAll('button').forEach(function (b) { b.classList.toggle('on', b === pill); });
            state[group.getAttribute('data-icd')] = pill.getAttribute('data-v');
            shown = PAGE;
            load(false);
            return;
        }
        var more = e.target.closest('[data-more]');
        if (more) { expanded[more.getAttribute('data-more')] = true; render(); return; }
        if (e.target.closest('[data-icd-more]')) { shown += PAGE; render(); return; }
        if (e.target.closest('[data-icd-retry], [data-icd-refresh]')) load(true);
    });

    function onChange(e) {
        var t = e.target;
        if (t.id === 'icw_have') { wishShown = PAGE; renderWishes(); return; }
        if (t.id === 'icd_orderable' || t.id === 'icd_other') { shown = PAGE; render(); return; }
        var k = t.getAttribute('data-k') || t.getAttribute('data-q');
        if (!k) return;
        // The same title can sit under two searches: keep every copy in step.
        var box = null, qty = null;
        t.closest('.icd-pick').querySelectorAll('input').forEach(function (i) {
            if (i.type === 'checkbox') box = i; else qty = i;
        });
        if (t === qty) box.checked = true; // typing a quantity means they want it
        var n = Math.min(99, Math.max(1, parseInt(qty.value, 10) || 1));
        if (box.checked) picked[k] = { l: findListing(k), qty: n };
        else delete picked[k];
        document.querySelectorAll('.icd-pick input[data-k]').forEach(function (i) { if (i.getAttribute('data-k') === k) i.checked = box.checked; });
        document.querySelectorAll('.icd-pick input[data-q]').forEach(function (i) { if (i.getAttribute('data-q') === k) i.value = n; });
        changed();
    }
    card.addEventListener('change', onChange);

    if (wishCard) {
        wishCard.addEventListener('change', onChange);
        wishCard.addEventListener('click', function (e) {
            var more = e.target.closest('[data-more]');
            if (more) { expanded[more.getAttribute('data-more')] = true; renderWishes(); return; }
            if (e.target.closest('[data-icw-more]')) { wishShown += PAGE; renderWishes(); return; }
            if (e.target.closest('[data-icw-refresh]')) loadWishes(true);
        });
        loadWishes(false);
    }

    // Switching store changes what "this store" means (select2 fires jQuery events).
    if (window.jQuery) window.jQuery('#ica_location_id').on('change', function () { render(); });

    load(false);
})();
