@extends('layouts.app')
@section('title', $module['title'] . ' - Training')

@section('content')
@include('training._styles')
<div class="tr">
  <div class="tr-top"><div class="tr-in">
    <a class="tr-back tr-link" href="{{ route('training.index') }}">Back to Training</a>
    <h1>{{ $module['title'] }}</h1>

    <div class="tr-pos">
        <div class="tr-bar"><i id="tr-fill" style="width:0"></i></div>
        <span id="tr-count"></span>
    </div>
    <p class="tr-rule">You are graded on the first answer you tap. You can take it again for a fresh score.@if($result) Your last score: {{ round(100 * $result['score'] / max(1, $result['total'])) }}%.@endif</p>
  </div></div>
  <div class="tr-in tr-one">

    <div class="tr-card" id="tr-card"></div>

    <div class="tr-foot" id="tr-foot">
        <button type="button" class="tr-btn plain" id="tr-prev">Back</button>
        <button type="button" class="tr-btn" id="tr-next">Next</button>
    </div>

    @if($guides)
        <div class="tr-more">
            <strong>Full guides:</strong><br>
            @foreach($guides as $g)
                <a class="tr-link" href="{{ $g[1] }}" target="_blank">{{ $g[0] }}</a>
            @endforeach
        </div>
    @endif
  </div>
</div>

<script>
(function () {
    var STEPS = {!! json_encode($module['steps'], JSON_HEX_TAG | JSON_HEX_AMP) !!};
    var NEXT = {!! json_encode($next ? ['title' => $next['title'], 'url' => route('training.show', $next['slug'])] : null, JSON_HEX_TAG | JSON_HEX_AMP) !!};
    var SAVE_URL = {!! json_encode(route('training.complete', $module['slug'])) !!};
    var HOME_URL = {!! json_encode(route('training.index')) !!};
    // Keyed by person, because the store computers are shared.
    var KEY = 'training:' + {{ (int) auth()->id() }} + ':' + {!! json_encode($module['slug']) !!};

    var card = document.getElementById('tr-card');
    var foot = document.getElementById('tr-foot');
    var prev = document.getElementById('tr-prev');
    var next = document.getElementById('tr-next');

    // first[i] = first answer to question i (this is what gets scored).
    var state = { at: 0, first: {} };
    try {
        var saved = JSON.parse(localStorage.getItem(KEY) || 'null');
        if (saved && saved.n === STEPS.length && saved.at < STEPS.length) { state = saved; }
    } catch (e) {}
    state.first = state.first || {};

    function keep() {
        state.n = STEPS.length;
        try { localStorage.setItem(KEY, JSON.stringify(state)); } catch (e) {}
    }
    function forget() { try { localStorage.removeItem(KEY); } catch (e) {} }

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (text !== undefined) { n.textContent = text; }
        return n;
    }
    function button(cls, text) { var b = el('button', cls, text); b.type = 'button'; return b; }
    function shuffled(n) {
        var a = [], i, j, t;
        for (i = 0; i < n; i++) { a.push(i); }
        for (i = n - 1; i > 0; i--) { j = Math.floor(Math.random() * (i + 1)); t = a[i]; a[i] = a[j]; a[j] = t; }
        return a;
    }
    function isRight(s, given) {
        if (s.type === 'choice') { return given === s.answer; }
        return given.every(function (v, k) { return v === (s.type === 'order' ? k : s.items[k][1]); });
    }

    // Save the first answer, show the reason, and unlock Next.
    function answered(s, given) {
        if (!(state.at in state.first)) { state.first[state.at] = given; delete state.part; keep(); }
        var ok = isRight(s, given);
        var box = el('div', 'tr-say ' + (ok ? 'good' : 'bad'));
        box.setAttribute('role', 'status');
        box.appendChild(el('strong', '', ok ? 'That\'s right.' : 'Not quite.'));
        if (!ok && s.type === 'order') { box.appendChild(el('p', '', 'The right order is shown above.')); }
        // **text** in an explanation shows in bold.
        var why = el('p', '', '');
        s.why.split('**').forEach(function (part, i) {
            if (part) why.appendChild(i % 2 ? el('strong', '', part) : document.createTextNode(part));
        });
        box.appendChild(why);
        linkUp(box);
        card.appendChild(box);
        if (s.after) { var pic = el('img', 'tr-shot tr-after'); pic.src = s.after; pic.alt = s.after_alt || ''; card.appendChild(pic); }
        next.disabled = false;
        next.focus({ preventScroll: true });
        if (box.scrollIntoView) { box.scrollIntoView({ block: 'nearest' }); }
    }

    // Link the first mention of each tool, page and guide in lessons and answers
    // (Sarah 2026-12-28: every page needs all its links). Longer names go first.
    var LINKS = [
        ['nivessa.com/sell-your-stuff/quote', 'https://nivessa.com/sell-your-stuff/quote'],
        ['nivessa.com/venues', 'https://nivessa.com/venues'],
        ['nivessa.com', 'https://nivessa.com'],
        ['567-459-9663', 'tel:+15674599663'],
        ['#incident-log', 'https://nivessarecords.slack.com/archives/C090RGL1K5F'],
        ['#erp-bugs', 'https://nivessarecords.slack.com/app_redirect?channel=erp-bugs'],
        ['Phone Playbook', '/phone-playbook'],
        ['Recent Sales Feed', '/pos/recent-feed'],
        ['Opening Checklist', '/opening-checklist'],
        ['Closing Checklist', '/closing-checklist'],
        ['In Store Orders', '/in-store-orders'],
        ['Buy from Customer', '/buy-from-customer'],
        ['buy form', '/buy-from-customer'],
        ['My Earnings', '/my-earnings'],
        ['sales commission', '/help/earning-at-nivessa'],
        ['daily sales goal', '/help/earning-at-nivessa'],
        ['rewards program', 'https://nivessa.com/loyalty'],
        ['sticker price', '/help/pricing-in-store'],
        ['Products', '/products'],
        ['Purchases', '/purchases'],
        ['Whatnot', '/help/whatnot-orders'],
        ['ShipStation', 'https://ship.shipstation.com'],
        ['PirateShip', 'https://ship.pirateship.com'],
        ['Discogs', 'https://www.discogs.com'],
        ['eBay', 'https://www.ebay.com'],
        ['Sling', 'https://app.getsling.com'],
        ['Slack', 'https://app.slack.com/client'],
        ['Quo', 'https://my.quo.com'],
        ['Alliance', 'https://webami.aent.com'],
        ['AMS', 'https://www.allmediasupply.com'],
        ['consignment', '/help/consignment'],
        ['Zelle', '/help/zelle-venmo-at-register'],
        ['gift card', '/help/gift-cards'],
        ['Store credit', '/help/store-credit'],
        ['store credit', '/help/store-credit'],
        ['sick leave', '/help/sick-leave-and-benefits'],
        ['time off', '/help/shifts-and-sling'],
        ['shift notes', '/help/shift-notes'],
        ['Restroom', '/help/filming-food-trucks-restroom'],
        ['Refunds', '/help/customer-service-basics'],
        ['refund', '/help/customer-service-basics'],
        ['Mold', '/help/buy-collection-from-customer'],
        ['Section signs', '/help/floor-lead-checklist'],
        ['new hire', '/training/team'],
        ['same standard', '/help/store-manager-handbook'],
        ['better sellers', '/help/floor-sales-lead']
    ];
    function linkUp(box) {
        var used = [];
        box.querySelectorAll('a').forEach(function (a) { used.push(a.getAttribute('href'), a.textContent.trim().toLowerCase()); });
        LINKS.forEach(function (l) {
            if (used.indexOf(l[1]) > -1 || used.indexOf(l[0].toLowerCase()) > -1) { return; }
            var walk = document.createTreeWalker(box, NodeFilter.SHOW_TEXT), t;
            while ((t = walk.nextNode())) {
                if (t.parentNode.closest('a, .tr-meme')) { continue; }
                var at = t.data.indexOf(l[0]), end = at + l[0].length;
                if (at < 0 || /[\w.\/]/.test(t.data.charAt(at - 1)) || /[a-z0-9]/i.test(t.data.charAt(end).replace('s', ''))) { continue; }
                var hit = t.splitText(at);
                hit.splitText(l[0].length);
                var a = el('a', 'tr-link', l[0]);
                a.href = l[1];
                if (l[1].indexOf('tel:') !== 0) { a.target = '_blank'; a.rel = 'noopener'; }
                hit.parentNode.replaceChild(a, hit);
                used.push(l[1], l[0].toLowerCase());
                break;
            }
        });
    }

    var draw = {
        lesson: function (s) {
            var body = el('div', 'tr-body');
            body.innerHTML = s.html; // written by us in App\Training\Modules
            linkUp(body);
            card.appendChild(body);
        },
        choice: function (s, given) {
            var btns = {};
            if (s.img) { var shot = el('img', 'tr-shot'); shot.src = s.img; shot.alt = s.alt || ''; card.appendChild(shot); }
            function mark(pick) {
                Object.keys(btns).forEach(function (k) { btns[k].disabled = true; });
                btns[s.answer].classList.add('right');
                if (pick !== s.answer) { btns[pick].classList.add('wrong'); }
                answered(s, pick);
            }
            shuffled(s.options.length).forEach(function (i) {
                var b = btns[i] = button('tr-opt', s.options[i]);
                b.addEventListener('click', function () { mark(i); });
                card.appendChild(b);
            });
            if (given !== undefined) { mark(given); }
        },
        order: function (s, given) {
            var picked = [], btns = {};
            var order = shuffled(s.items.length);
            if (order.every(function (v, k) { return v === k; })) { order.reverse(); }
            function paint() {
                order.forEach(function (i) {
                    var at = picked.indexOf(i);
                    btns[i].classList.toggle('on', at > -1);
                    btns[i].firstChild.textContent = at > -1 ? at + 1 : '';
                });
            }
            function finish() {
                // Line the steps up in the right order, and say what they tapped where it was off.
                var hint = card.querySelector('.tr-hint');
                if (hint) { hint.remove(); }
                s.items.forEach(function (t, i) {
                    var b = btns[i], at = picked.indexOf(i);
                    b.disabled = true;
                    b.classList.remove('on');
                    b.classList.add(at === i ? 'right' : 'wrong');
                    b.firstChild.textContent = i + 1;
                    if (at !== i) { (window.innerWidth <= 600 ? b.lastChild : b).appendChild(el('span', 'tr-was', 'You tapped this ' + ['1st', '2nd', '3rd', '4th', '5th', '6th', '7th', '8th'][at])); }
                    card.appendChild(b);
                });
                answered(s, picked.slice());
            }
            order.forEach(function (i) {
                var b = btns[i] = button('tr-opt');
                b.appendChild(el('span', 'tr-num'));
                b.appendChild(el('span', '', s.items[i]));
                b.addEventListener('click', function () {
                    if (picked.indexOf(i) > -1) { return; } // first tap counts
                    picked.push(i);
                    b.disabled = true;
                    state.part = picked.slice(); keep();
                    paint();
                    if (picked.length === s.items.length) { finish(); }
                });
                card.appendChild(b);
            });
            if (given) { picked = given.slice(); paint(); finish(); }
            else if (state.part) { picked = state.part.slice(); picked.forEach(function (i) { btns[i].disabled = true; }); paint(); }
        },
        sort: function (s, given) {
            var picks = s.items.map(function () { return null; }), rows = [];
            function finish() {
                rows.forEach(function (pair, i) {
                    pair.forEach(function (b, k) {
                        b.disabled = true;
                        b.classList.remove('on');
                        if (k === s.items[i][1]) { b.classList.add('right'); }
                        else if (k === picks[i]) { b.classList.add('wrong'); }
                    });
                });
                answered(s, picks.slice());
            }
            function lock(i) {
                rows[i].forEach(function (x, n) { x.classList.toggle('on', n === picks[i]); x.disabled = true; });
            }
            s.items.forEach(function (it, i) {
                var row = el('div', 'tr-row'), side = el('div');
                row.appendChild(el('span', '', it[0]));
                rows[i] = s.buckets.map(function (name, k) {
                    var b = button('tr-opt', name);
                    b.setAttribute('aria-label', it[0] + ': ' + name);
                    b.addEventListener('click', function () {
                        if (picks[i] !== null) { return; } // first tap counts
                        picks[i] = k;
                        lock(i);
                        state.part = picks.slice(); keep();
                        if (picks.indexOf(null) === -1) { finish(); }
                    });
                    side.appendChild(b);
                    return b;
                });
                row.appendChild(side);
                card.appendChild(row);
            });
            if (given) { picks = given.slice(); finish(); }
            else if (state.part) { picks = state.part.slice(); picks.forEach(function (p, i) { if (p !== null) { lock(i); } }); }
        }
    };

    function show(moveFocus) {
        var s = STEPS[state.at];
        card.innerHTML = '';
        foot.hidden = false;
        var h = el('h2', '', s.title || s.q);
        h.tabIndex = -1;
        card.appendChild(h);
        prev.style.visibility = state.at ? 'visible' : 'hidden';
        next.textContent = state.at === STEPS.length - 1 ? 'Finish' : 'Next';
        next.disabled = s.type !== 'lesson';
        if (s.type !== 'lesson' && !(state.at in state.first)) { card.appendChild(el('p', 'tr-hint', s.type === 'order' ? 'Tap what comes first, then second, and keep going until every one has a number.' : 'Your first tap is your answer.')); }
        document.getElementById('tr-count').textContent = (state.at + 1) + ' of ' + STEPS.length;
        document.getElementById('tr-fill').style.width = (100 * state.at / STEPS.length) + '%';
        if (moveFocus) { h.focus({ preventScroll: true }); window.scrollTo(0, 0); }
        draw[s.type](s, state.first[state.at]);
    }

    function finishModule() {
        next.disabled = true;
        next.textContent = 'Saving...';
        fetch(SAVE_URL, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')
            },
            body: JSON.stringify({ answers: state.first })
        }).then(function (r) {
            return r.json().then(function (d) { if (!r.ok || !d.ok) { throw new Error(d.msg || ''); } return d; });
        }).then(done).catch(function () {
            next.disabled = false;
            next.textContent = 'Finish';
            var old = card.querySelector('.tr-notsaved');
            if (old) { old.remove(); }
            var box = el('div', 'tr-say bad tr-notsaved', 'That did not save. Check the internet and tap Finish again. If it still does not work, refresh the page. Your answers are kept.');
            box.setAttribute('role', 'alert');
            card.appendChild(box);
        });
    }

    function done(d) {
        forget();
        foot.hidden = true;
        document.getElementById('tr-fill').style.width = '100%';
        document.getElementById('tr-count').textContent = 'Done';
        card.innerHTML = '';
        var end = el('div', 'tr-end');
        var rec = el('img'); rec.src = {!! json_encode(asset('img/training/record.webp')) !!}; rec.alt = ''; end.appendChild(rec);
        end.appendChild(el('h2', '', d.score === d.total ? 'Perfect, you got them all' : 'Your grade'));
        end.appendChild(el('div', 'big tr-mark', Math.round(100 * d.score / d.total) + '%'));
        end.appendChild(el('p', '', d.score + ' of ' + d.total + ' right on the first try. ' + (d.score === d.total ? 'Nice work. This is saved.' : 'This is saved. You can take it again for a fresh score.')));
        var btns = el('div', 'tr-end-btns');
        if (NEXT) {
            var a = el('a', 'tr-btn', 'Next: ' + NEXT.title); a.href = NEXT.url; btns.appendChild(a);
        }
        var again = button('tr-btn plain', 'Take it again');
        again.addEventListener('click', function () { state = { at: 0, first: {} }; keep(); show(true); });
        btns.appendChild(again);
        var home = el('a', 'tr-btn plain', 'All training'); home.href = HOME_URL; btns.appendChild(home);
        end.appendChild(btns);
        card.appendChild(end);
        window.scrollTo(0, 0);
    }

    prev.addEventListener('click', function () { if (state.at) { state.at--; keep(); show(true); } });
    next.addEventListener('click', function () {
        if (state.at < STEPS.length - 1) { state.at++; keep(); show(true); } else { finishModule(); }
    });
    show(false);
})();
</script>
@endsection
