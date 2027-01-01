@extends('layouts.app')
@section('title', 'Section Standards')

@section('content')
@include('spot_checks.style')
<div class="sc" id="sc-grade" data-store="{{ $store }}">
    <div style="margin-top:12px;"><a href="{{ url('/section-standards') }}?store={{ $store }}">Back to Section Standards</a></div>
    <h1>Section Standards: {{ $title }}</h1>
    <p class="lead">{{ $storeLabel }}. @if($byPerson && count($sections) > 1)Each section saves on its own, so you can stop and come back. @endif Comments are optional. Everyone on a section is alerted when you save it.</p>

    @foreach($sections as $s)
        <div class="card js-sec">
            <h2>{{ $s['name'] }} @if($s['due'])<span class="tag due">Due</span>@else<span class="tag ok">Checked {{ \Carbon\Carbon::parse($s['last']->created_at)->format('M j') }}</span>@endif</h2>
            <div class="dim">{{ \App\Utils\StoreSections::rulesLabel($s['rules'], $options) }}</div>
            <div class="dim">On it: {{ $s['people'] ? implode(', ', array_intersect_key($names, array_flip($s['people']))) : 'nobody yet, so nobody will be alerted' }}</div>

            <div class="need js-need" style="{{ $s['requirements'] === '' ? 'display:none;' : '' }}"><strong>Requirements</strong>
<span class="js-need-text">{{ $s['requirements'] }}</span></div>
            <button type="button" class="linkbtn js-need-edit">{{ $s['requirements'] === '' ? 'Add requirements for this section' : 'Edit requirements' }}</button>
            <div class="js-need-form" style="display:none;">
                <textarea rows="5" maxlength="2000" aria-label="Requirements for {{ $s['name'] }}" placeholder="What this section should look like. For example: A to Z by artist, a tab for every letter, room to flip, everything barcoded.">{{ $s['requirements'] }}</textarea>
                <button type="button" class="btn2 js-need-save" style="margin-top:8px;">Save requirements</button>
                <span class="msg js-need-msg" role="status"></span>
            </div>

            <form class="js-form" style="margin-top:10px;">
                <input type="hidden" name="store" value="{{ $store }}">
                <input type="hidden" name="section" value="{{ $s['id'] }}">
                <input type="hidden" name="id" value="">
                @foreach(\App\Utils\SpotChecks::SCORES as $k => $info)
                    <div class="q">
                        <div class="q-h">{{ $info[0] }} <span class="dim">{{ $info[1] }}</span></div>
                        <div class="pick" role="radiogroup" aria-label="{{ $info[0] }}">
                            @for($n = 1; $n <= 10; $n++)
                                <label><input type="radio" name="{{ $k }}" value="{{ $n }}"><span>{{ $n }}</span></label>
                            @endfor
                        </div>
                        <input type="text" name="note_{{ $k }}" maxlength="500" placeholder="Comment" aria-label="Comment on {{ $info[0] }}">
                    </div>
                @endforeach
                <div class="q">
                    <div class="q-h">Barcoded</div>
                    <div class="pick words" role="radiogroup" aria-label="Barcoded">
                        <label><input type="radio" name="barcoded" value="1"><span>Yes</span></label>
                        <label><input type="radio" name="barcoded" value="0"><span>No</span></label>
                    </div>
                    <input type="text" name="note_barcoded" maxlength="500" placeholder="Comment" aria-label="Comment on barcoded">
                </div>
                <div class="q">
                    <div class="q-h">Too full or lack of product</div>
                    <div class="pick words" role="radiogroup" aria-label="Too full or lack of product">
                        @foreach(\App\Utils\SpotChecks::FULLNESS as $k => $label)
                            <label><input type="radio" name="fullness" value="{{ $k }}"><span>{{ $label }}</span></label>
                        @endforeach
                    </div>
                    <input type="text" name="note_fullness" maxlength="500" placeholder="Comment" aria-label="Comment on stock">
                </div>
                <div class="q">
                    <div class="q-h">Overall comment</div>
                    <textarea name="comment" rows="3" maxlength="2000" aria-label="Overall comment" style="margin-top:0;"></textarea>
                </div>
                <button type="submit" class="btn2 go js-save">Save {{ $s['name'] }}</button>
                <div class="msg js-msg" role="status"></div>
            </form>
        </div>
    @endforeach
    <a class="btn2" href="{{ url('/section-standards') }}?store={{ $store }}">Done</a>
</div>
<script>
(function () {
    var root = document.getElementById('sc-grade');
    var token = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
    var dirty = 0;

    function post(url, data) {
        return fetch(url, {
            method: 'POST', credentials: 'same-origin', body: data,
            headers: { 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (d) {
                if (!r.ok || !d.success) { throw new Error(d.msg || 'That did not save. Check the connection and press Save again.'); }
                return d;
            });
        }, function () { throw new Error('That did not save. Check the connection and press Save again.'); });
    }
    function say(el, text, bad) { el.textContent = text; el.classList.toggle('err', !!bad); el.classList.toggle('ok', !bad); }

    root.querySelectorAll('.js-sec').forEach(function (card) {
        var form = card.querySelector('.js-form'), save = form.querySelector('.js-save'), msg = form.querySelector('.js-msg');
        var changed = false;
        function mark(on) { if (on !== changed) { changed = on; dirty += on ? 1 : -1; } }
        form.addEventListener('input', function () { mark(true); });
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            save.disabled = true;
            say(msg, 'Saving...');
            mark(false);
            post('{{ url('/section-standards') }}', new FormData(form)).then(function (d) {
                form.elements.id.value = d.id;
                save.textContent = 'Save changes';
                say(msg, d.told.length ? 'Saved. Alert sent to ' + d.told.join(', ') + '.' : 'Saved. Nobody is on this section, so nobody was alerted.');
            }).catch(function (err) { mark(true); say(msg, err.message, true); }).then(function () { save.disabled = false; });
        });

        var box = card.querySelector('.js-need-form'), edit = card.querySelector('.js-need-edit'), nmsg = card.querySelector('.js-need-msg');
        edit.addEventListener('click', function () {
            box.style.display = box.style.display === 'none' ? '' : 'none';
            if (box.style.display === '') { box.querySelector('textarea').focus(); }
        });
        box.querySelector('.js-need-save').addEventListener('click', function () {
            var btn = this, data = new FormData();
            data.append('store', root.getAttribute('data-store'));
            data.append('section', form.elements.section.value);
            data.append('requirements', box.querySelector('textarea').value);
            btn.disabled = true;
            post('{{ url('/section-standards/requirements') }}', data).then(function (d) {
                card.querySelector('.js-need-text').textContent = d.requirements;
                card.querySelector('.js-need').style.display = d.requirements ? '' : 'none';
                edit.textContent = d.requirements ? 'Edit requirements' : 'Add requirements for this section';
                box.style.display = 'none';
                say(nmsg, '');
            }).catch(function (err) { say(nmsg, err.message, true); }).then(function () { btn.disabled = false; });
        });
    });
    window.addEventListener('beforeunload', function (e) { if (dirty > 0) { e.preventDefault(); e.returnValue = ''; } });
})();
</script>
@endsection
