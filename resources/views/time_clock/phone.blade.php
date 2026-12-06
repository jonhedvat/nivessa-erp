<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="theme-color" content="#111111">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Clock">
<meta name="apple-mobile-web-app-status-bar-style" content="black">
<link rel="manifest" href="{{ url('/clock/manifest.webmanifest') }}">
<link rel="apple-touch-icon" href="{{ asset('img/clock-icon-180.png') }}?v={{ config('constants.asset_version') }}">
<link rel="icon" type="image/png" sizes="192x192" href="{{ asset('img/clock-icon-192.png') }}?v={{ config('constants.asset_version') }}">
<title>Nivessa Clock</title>
<style>
  * { box-sizing: border-box; -webkit-tap-highlight-color: transparent; }
  html, body { margin: 0; padding: 0; background: #111; color: #f5f5f5; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; }
  body { min-height: 100vh; min-height: 100dvh; padding: max(14px, env(safe-area-inset-top)) 16px max(18px, env(safe-area-inset-bottom)); display: flex; flex-direction: column; }
  .wrap { width: 100%; max-width: 520px; margin: 0 auto; flex: 1; display: flex; flex-direction: column; }
  body.computer .wrap { max-width: 720px; }
  .logo { text-align: center; margin-bottom: 14px; }
  .logo img { height: 30px; }
  body.computer .logo img { height: 40px; }
  .title { text-align: center; font-size: 30px; font-weight: 700; margin: 4px 0 14px; }
  body.computer .title { font-size: clamp(32px, 5vh, 54px); }
  .dots { display: flex; justify-content: center; gap: 18px; margin: 4px 0 12px; }
  .dot { width: 22px; height: 22px; border-radius: 50%; border: 3px solid #facc15; }
  .dot.on { background: #facc15; }
  body.computer .dot { width: clamp(22px, 3.6vh, 38px); height: clamp(22px, 3.6vh, 38px); }
  .msg { text-align: center; font-size: 22px; min-height: 32px; margin-bottom: 10px; color: #fca5a5; }
  .pad { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; flex: 1; max-height: 520px; }
  body.computer .pad { max-height: none; min-height: 58vh; }
  .key { border: 0; border-radius: 18px; background: #262626; color: #fff; font-size: 38px; font-weight: 600; min-height: 76px; cursor: pointer; -webkit-appearance: none; appearance: none; touch-action: manipulation; }
  body.computer .key { font-size: clamp(40px, 7vh, 80px); }
  .key:active { background: #3a3a3a; }
  .key.alt { background: transparent; color: #d4d4d4; font-size: 24px; }
  body.computer .key.alt { font-size: clamp(24px, 3.5vh, 40px); }
  .key[disabled] { opacity: .5; }
  .help { text-align: center; font-size: 19px; color: #bdbdbd; margin-top: 14px; }
  .help a { color: #facc15; }
  .name { text-align: center; font-size: 40px; font-weight: 800; margin: 6px 0 6px; }
  .status { text-align: center; font-size: 26px; font-weight: 600; margin-bottom: 4px; }
  .status.in { color: #facc15; }
  .today { text-align: center; font-size: 22px; color: #d4d4d4; margin-bottom: 18px; }
  .big { display: block; width: 100%; border: 0; border-radius: 26px; font-size: 52px; font-weight: 800; min-height: 42vh; padding: 20px; cursor: pointer; -webkit-appearance: none; appearance: none; touch-action: manipulation; }
  .big.in { background: #facc15; color: #111; }
  .big.out { background: #f5f5f5; color: #111; }
  .big[disabled] { opacity: .7; }
  .done { text-align: center; font-size: 24px; min-height: 34px; margin: 14px 0 6px; color: #bbf7d0; }
  .done.bad { color: #fca5a5; }
  .hint { background: #1d1d1d; border: 1px solid #333; border-radius: 16px; padding: 16px; margin-top: 18px; font-size: 19px; line-height: 1.45; }
  .hint b { display: block; font-size: 21px; margin-bottom: 6px; }
  .hint ol { margin: 6px 0 10px 22px; padding: 0; }
  .hint button { background: none; border: 2px solid #666; color: #eee; border-radius: 12px; padding: 10px 18px; font-size: 19px; }
  .switch { text-align: center; font-size: 20px; margin-top: 18px; }
  .switch a { color: #facc15; }
  .overlay { position: fixed; inset: 0; display: none; flex-direction: column; align-items: center; justify-content: center; text-align: center; padding: 24px; z-index: 10; }
  .overlay.show { display: flex; }
  .overlay.in { background: #facc15; color: #111; }
  .overlay.out { background: #f5f5f5; color: #111; }
  .overlay .h { font-size: clamp(40px, 8vw, 96px); font-weight: 800; line-height: 1.1; }
  .overlay .d { font-size: clamp(28px, 5vw, 60px); margin-top: 20px; font-weight: 600; }
  .ovbtns { display: flex; gap: 20px; margin-top: 40px; flex-wrap: wrap; justify-content: center; }
  .ovbtn { font-size: clamp(26px, 4vw, 44px); font-weight: 800; border-radius: 20px; padding: 22px 40px; border: 3px solid #111; cursor: pointer; }
  .ovbtn.stay { background: #111; color: #fff; }
  .ovbtn.flip { background: #fff; color: #111; }
  .notready { text-align: center; font-size: 24px; line-height: 1.45; margin-top: 30px; }
  .hidden { display: none !important; }
  .block { background: #3f1515; color: #fee2e2; border-radius: 18px; padding: 18px; margin: 12px 0; font-size: 22px; line-height: 1.4; text-align: center; }
  .block b { display: block; font-size: 26px; margin-bottom: 6px; }
  body.computer .block { font-size: clamp(22px, 3vh, 32px); }
  body.computer .block b { font-size: clamp(28px, 4vh, 44px); }
  .block .steps { text-align: left; margin-top: 12px; font-size: 19px; }
  .block .steps p { margin: 8px 0; }
</style>
</head>
<body class="{{ ($mode === 'computer' || ($mode === 'change' && $computer)) ? 'computer' : '' }}">
<div class="wrap">
  <div class="logo"><img src="{{ asset('img/nivessa-logo.png') }}" alt="Nivessa"></div>

  @if (!$ready)
    <div class="notready">
      <div class="title">Clock is not ready yet</div>
      Write down your start and end time and give it to your manager.
    </div>
  @elseif ($mode === 'phone')
    <div class="name">{{ $name }}</div>
    <div id="statusLine" class="status {{ $status['clocked_in'] ? 'in' : '' }}">
      @if ($status['clocked_in'])
        {{ 'Clocked in since ' . $status['since'] }}
      @elseif ($status['last_out'])
        {{ 'Clocked out at ' . $status['last_out'] }}
      @else
        Not clocked in
      @endif
    </div>
    <div id="todayLine" class="today">{{ $status['today_text'] }} today</div>
    <button type="button" id="bigBtn" class="big {{ $status['clocked_in'] ? 'out' : 'in' }}" data-action="{{ $status['clocked_in'] ? 'out' : 'in' }}">{{ $status['clocked_in'] ? 'Clock out' : 'Clock in' }}</button>
    <div id="done" class="done"></div>
    <div id="block" class="block hidden"><b id="blockMsg"></b><div id="blockSteps" class="steps hidden">
      <p><strong>iPhone:</strong> Settings, Privacy and Security, Location Services: turn it on, then Safari Websites: While Using the App. Come back, reload, and tap Allow.</p>
      <p><strong>Android:</strong> turn on Location in quick settings. In Chrome, tap the icon left of the address, then Permissions, Location, Allow.</p>
      <p><strong>Computer:</strong> click the icon left of the address, set Location to Allow, and reload.</p>
    </div></div>

    <div id="homeHint" class="hint hidden">
      <b>Put the clock on your home screen</b>
      <div id="hintIos">
        iPhone, in Safari:
        <ol>
          <li>Tap Share (the square with the arrow).</li>
          <li>Tap Add to Home Screen, then Add.</li>
          <li>Open the new icon and enter your PIN one more time.</li>
        </ol>
      </div>
      <div id="hintAndroid">
        Android, in Chrome:
        <ol>
          <li>Tap the menu (three dots, top right).</li>
          <li>Tap Add to Home screen or Install app.</li>
        </ol>
      </div>
      <button type="button" id="hintClose">Got it</button>
    </div>

    <div class="switch">Not {{ $name }}? <a href="{{ url('/clock?switch=1') }}">Switch person</a></div>
    <div class="help"><a href="{{ url('/clock?change=1') }}">Change my PIN</a></div>
  @else
    <div class="title" id="padTitle">{{ $mode === 'change' ? 'Type your current PIN' : ($mode === 'computer' ? 'Enter your PIN' : 'Enter your PIN to set up this phone') }}</div>
    <div class="dots" id="dots"><span class="dot"></span><span class="dot"></span><span class="dot"></span><span class="dot"></span></div>
    <div class="msg" id="msg"></div>
    <div id="block" class="block hidden"><b id="blockMsg"></b><div id="blockSteps" class="steps hidden">
      <p><strong>iPhone:</strong> Settings, Privacy and Security, Location Services: turn it on, then Safari Websites: While Using the App. Come back, reload, and tap Allow.</p>
      <p><strong>Android:</strong> turn on Location in quick settings. In Chrome, tap the icon left of the address, then Permissions, Location, Allow.</p>
      <p><strong>Computer:</strong> click the icon left of the address, set Location to Allow, and reload.</p>
    </div></div>
    <div class="pad" id="pad">
      <button type="button" class="key" data-k="1">1</button>
      <button type="button" class="key" data-k="2">2</button>
      <button type="button" class="key" data-k="3">3</button>
      <button type="button" class="key" data-k="4">4</button>
      <button type="button" class="key" data-k="5">5</button>
      <button type="button" class="key" data-k="6">6</button>
      <button type="button" class="key" data-k="7">7</button>
      <button type="button" class="key" data-k="8">8</button>
      <button type="button" class="key" data-k="9">9</button>
      <button type="button" class="key alt" data-k="clear">Clear</button>
      <button type="button" class="key" data-k="0">0</button>
      <button type="button" class="key alt" data-k="back" aria-label="Delete">Delete</button>
    </div>
    @if ($mode === 'change')
      <div class="help"><a href="{{ url($computer ? '/clock?mode=computer' : '/clock') }}">Back</a></div>
    @elseif ($mode === 'computer')
      <div class="help">Your PIN clocks you in, or out if you are already in. Allow location if the browser asks.</div>
      <div class="help"><a href="{{ url('/clock?change=1&mode=computer') }}">Change my PIN</a></div>
    @else
      <div class="help">No PIN yet? Ask a manager. <a href="{{ url('/clock?change=1') }}">Change my PIN</a></div>
      @if ($switch)<div class="switch"><a href="{{ url('/clock') }}">Back</a></div> @endif
    @endif
  @endif
</div>

<div id="overlay" class="overlay"><div class="h" id="ovH"></div><div class="d" id="ovD"></div><div id="ovBtns" class="ovbtns hidden"><button type="button" id="ovStay" class="ovbtn stay"></button><button type="button" id="ovFlip" class="ovbtn flip"></button></div></div>

@if ($ready)
<script>
(function () {
  var MODE = @json($mode);
  var COMPUTER = @json((bool) $computer);
  var token = document.querySelector('meta[name="csrf-token"]').getAttribute('content');

  function refresh() {
    return fetch('/clock/state', { credentials: 'same-origin', headers: { 'Accept': 'application/json' }, cache: 'no-store' })
      .then(function (r) { return r.json(); })
      .then(function (j) { if (j.csrf) { token = j.csrf; } return j; })
      .catch(function () { return null; });
  }
  function post(url, data, retried) {
    var body = new URLSearchParams();
    Object.keys(data).forEach(function (k) { if (data[k] !== undefined && data[k] !== null) { body.append(k, data[k]); } });
    return fetch(url, {
      method: 'POST', credentials: 'same-origin', cache: 'no-store',
      headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString()
    }).then(function (r) {
      if (r.status === 419 && !retried) { return refresh().then(function () { return post(url, data, true); }); }
      if (r.status === 429) { return { ok: false, msg: 'Too many tries, wait a minute.' }; }
      return r.json().catch(function () { return { ok: false, msg: 'That did not go through, try again.' }; });
    });
  }

  // Location: a punch never waits long on GPS. The last good fix is kept
  // (store computer: asked once on page load, then refreshed quietly), a
  // fix worse than 100 m gets one quick high-accuracy retry, and if nothing
  // comes in time the server falls back to the store Wi-Fi.
  var GOOD_M = 100, lastFix = null;
  function fixFrom(p) { return { lat: p.coords.latitude, lng: p.coords.longitude, accuracy: p.coords.accuracy, t: Date.now() }; }
  function better(a, b) { if (!a) { return b; } if (!b) { return a; } return b.accuracy < a.accuracy ? b : a; }
  function locate(opts, ms) {
    return new Promise(function (resolve) {
      if (!navigator.geolocation) { resolve({ err: 'unsupported' }); return; }
      var finished = false;
      var timer = setTimeout(function () { if (!finished) { finished = true; resolve({ err: 'timeout' }); } }, ms + 500);
      navigator.geolocation.getCurrentPosition(function (p) {
        if (finished) { return; } finished = true; clearTimeout(timer);
        var f = fixFrom(p); lastFix = better(lastFix && Date.now() - lastFix.t < 120000 ? lastFix : null, f);
        resolve({ fix: f });
      }, function (e) {
        if (finished) { return; } finished = true; clearTimeout(timer);
        resolve({ err: e && e.code === 1 ? 'denied' : (e && e.code === 3 ? 'timeout' : 'unavailable') });
      }, { enableHighAccuracy: opts.high, timeout: ms, maximumAge: opts.maxAge });
    });
  }
  function getGeo() {
    // Store computer: one short try (the page keeps a fix warm and the
    // store Wi-Fi is the fallback). Phone: one quick retry for a better fix.
    var quick = MODE === 'computer' || COMPUTER;
    var fresh = lastFix && Date.now() - lastFix.t < 120000 ? lastFix : null;
    var first = fresh && fresh.accuracy <= GOOD_M ? Promise.resolve({ fix: fresh }) : locate({ high: true, maxAge: 60000 }, quick ? 2500 : 4000);
    return first.then(function (r) {
      var fix = better(fresh, r.fix);
      if (fix && fix.accuracy <= GOOD_M) { return fix; }
      if (quick || r.err === 'denied' || r.err === 'unsupported') { return fix || { geo_error: r.err || 'unavailable' }; }
      return locate({ high: true, maxAge: 0 }, 3000).then(function (r2) {
        var f2 = better(fix, r2.fix);
        return f2 || { geo_error: r2.err || r.err || 'unavailable' };
      });
    }).then(function (f) {
      return f.geo_error ? f : { lat: f.lat, lng: f.lng, accuracy: f.accuracy };
    });
  }
  function warmGeo() { locate({ high: true, maxAge: 60000 }, 8000); }
  var blockEl = document.getElementById('block');
  function showBlock(j) {
    if (!blockEl) { return; }
    document.getElementById('blockMsg').textContent = j.msg || '';
    document.getElementById('blockSteps').className = 'steps' + (j.geo_denied ? '' : ' hidden');
    blockEl.className = 'block';
  }
  function hideBlock() { if (blockEl) { blockEl.className = 'block hidden'; } }

  // ---- Keypad (store computer, and phone setup) ----
  var pad = document.getElementById('pad');
  if (pad) {
    var pin = '', busy = false;
    var dots = document.querySelectorAll('#dots .dot');
    var msg = document.getElementById('msg');
    var overlay = document.getElementById('overlay');
    function draw() { for (var i = 0; i < dots.length; i++) { dots[i].className = 'dot' + (i < pin.length ? ' on' : ''); } }
    function setBusy(b) { busy = b; var ks = pad.querySelectorAll('.key'); for (var i = 0; i < ks.length; i++) { ks[i].disabled = b; } }
    // Change my PIN: current PIN, then the new one twice.
    var step = 0, curPin = '', newPin = '';
    var titleEl = document.getElementById('padTitle');
    var STEPS = ['Type your current PIN', 'Type your new PIN', 'Type your new PIN again'];
    function changeReset(text) { step = 0; curPin = ''; newPin = ''; pin = ''; draw(); titleEl.textContent = STEPS[0]; if (text) { msg.textContent = text; } }
    function changeNext() {
      if (step === 0) { curPin = pin; step = 1; pin = ''; draw(); titleEl.textContent = STEPS[1]; return; }
      if (step === 1) { newPin = pin; step = 2; pin = ''; draw(); titleEl.textContent = STEPS[2]; return; }
      if (pin !== newPin) { changeReset('The new PINs did not match, start again.'); return; }
      setBusy(true);
      hideBlock();
      getGeo().then(function (geo) {
        geo.pin = curPin; geo.new_pin = newPin;
        return post('/clock/change-pin', geo, false);
      }).then(function (j) {
        if (j && j.blocked) { changeReset(''); showBlock(j); setBusy(false); return; }
        if (!j || !j.ok) { changeReset((j && j.msg) || 'That did not work, try again.'); setBusy(false); return; }
        changeReset('');
        document.getElementById('ovH').textContent = j.msg || 'Your PIN is changed.';
        document.getElementById('ovD').textContent = '';
        overlay.className = 'overlay show in';
        setTimeout(function () { window.location.href = COMPUTER ? '/clock?mode=computer' : '/clock'; }, 3000);
      }).catch(function () { changeReset('No connection, try again.'); setBusy(false); });
    }
    function submit() {
      if (MODE === 'change') { changeNext(); return; }
      setBusy(true);
      msg.textContent = '';
      hideBlock();
      var url = MODE === 'computer' ? '/clock/computer' : '/clock/pin';
      var geoP = MODE === 'computer' ? getGeo() : Promise.resolve({});
      var typed = pin;
      geoP.then(function (geo) {
        geo.pin = typed;
        return post(url, geo, false);
      }).then(function (j) {
        pin = ''; draw();
        if (j && j.blocked) { showBlock(j); setBusy(false); return; }
        if (!j || !j.ok) { msg.textContent = (j && j.msg) || 'That did not work, try again.'; setBusy(false); return; }
        if (MODE === 'computer' && j.confirm) { askFlip(j, typed); return; }
        if (MODE === 'computer') {
          showDone(j);
        } else {
          window.location.href = '/clock';
        }
      }).catch(function () {
        pin = ''; draw();
        msg.textContent = 'No connection, try again.';
        setBusy(false);
      });
    }
    // Store computer: "already clocked in/out" with Stay / Flip buttons.
    // The PIN is kept only until a button is tapped or 15 seconds pass.
    var ovBtns = document.getElementById('ovBtns'), ovStay = document.getElementById('ovStay'), ovFlip = document.getElementById('ovFlip');
    var flipPin = '', flipWant = '', flipTimer = null;
    function closeAsk() {
      if (flipTimer) { clearTimeout(flipTimer); flipTimer = null; }
      flipPin = ''; flipWant = '';
      ovBtns.className = 'ovbtns hidden';
      overlay.className = 'overlay';
      setBusy(false);
    }
    function askFlip(j, typed) {
      flipPin = typed; flipWant = j.flip_want;
      document.getElementById('ovH').textContent = j.headline || '';
      document.getElementById('ovD').textContent = j.detail || '';
      ovStay.textContent = j.stay || 'OK';
      ovFlip.textContent = j.flip || '';
      ovBtns.className = 'ovbtns';
      overlay.className = 'overlay show ' + (j.action === 'out' ? 'out' : 'in');
      flipTimer = setTimeout(closeAsk, 15000);
    }
    // Big confirmation; after a clock-in the server also signed them into
    // the ERP (j.erp), so go there instead of back to the keypad.
    function showDone(j) {
      document.getElementById('ovH').textContent = j.headline || '';
      document.getElementById('ovD').textContent = (j.detail || '') + (j.erp ? ' \u00b7 Opening the ERP\u2026' : '');
      overlay.className = 'overlay show ' + (j.action === 'out' ? 'out' : 'in');
      if (j.erp) { setTimeout(function () { window.location.href = j.erp; }, 1800); return; }
      setTimeout(function () { overlay.className = 'overlay'; setBusy(false); }, 3000);
    }
    function sendChoice(w) {
      var p = flipPin;
      if (flipTimer) { clearTimeout(flipTimer); flipTimer = null; }
      flipPin = ''; flipWant = '';
      ovBtns.className = 'ovbtns hidden';
      overlay.className = 'overlay';
      if (!p) { setBusy(false); return; }
      getGeo().then(function (geo) {
        geo.pin = p; geo.want = w;
        return post('/clock/computer', geo, false);
      }).then(function (j) {
        if (j && j.blocked) { showBlock(j); setBusy(false); return; }
        if (!j || !j.ok) { msg.textContent = (j && j.msg) || 'That did not work, try again.'; setBusy(false); return; }
        showDone(j);
      }).catch(function () { msg.textContent = 'No connection, try again.'; setBusy(false); });
    }
    if (ovStay) {
      ovStay.addEventListener('click', function () {
        // Already clocked in + Stay: still sign them into the ERP.
        if (flipWant === 'out' && flipPin) { sendChoice('in'); return; }
        closeAsk();
      });
      ovFlip.addEventListener('click', function () { sendChoice(flipWant); });
    }
    function press(k) {
      if (busy) { return; }
      msg.textContent = '';
      if (pin.length === 0) { hideBlock(); }
      if (k === 'back') { pin = pin.slice(0, -1); }
      else if (k === 'clear') { pin = ''; }
      else if (/^\d$/.test(k) && pin.length < 4) { pin += k; }
      draw();
      if (pin.length === 4) { submit(); }
    }
    pad.addEventListener('click', function (e) {
      var b = e.target.closest ? e.target.closest('.key') : null;
      if (b) { press(b.getAttribute('data-k')); }
    });
    document.addEventListener('keydown', function (e) {
      if (e.repeat) { return; }
      if (/^\d$/.test(e.key)) { press(e.key); e.preventDefault(); }
      else if (e.key === 'Backspace') { press('back'); e.preventDefault(); }
      else if (e.key === 'Escape') { press('clear'); }
    });
    if (MODE === 'change') { warmGeo(); }
    if (MODE === 'computer') {
      setInterval(refresh, 30 * 60 * 1000);
      // Ask for location once when the page opens (the browser remembers
      // the answer), then keep a recent fix so punches don't wait on GPS.
      warmGeo();
      setInterval(warmGeo, 4 * 60 * 1000);
    }
  }

  // ---- Remembered phone: one big button ----
  var btn = document.getElementById('bigBtn');
  if (btn) {
    var done = document.getElementById('done');
    var busyBtn = false;
    function render(s) {
      if (!s) { return; }
      var line = document.getElementById('statusLine');
      line.textContent = s.clocked_in ? 'Clocked in since ' + s.since : (s.last_out ? 'Clocked out at ' + s.last_out : 'Not clocked in');
      line.className = 'status' + (s.clocked_in ? ' in' : '');
      document.getElementById('todayLine').textContent = (s.today_text || '0h 0m') + ' today';
      btn.setAttribute('data-action', s.clocked_in ? 'out' : 'in');
      btn.textContent = s.clocked_in ? 'Clock out' : 'Clock in';
      btn.className = 'big ' + (s.clocked_in ? 'out' : 'in');
    }
    btn.addEventListener('click', function () {
      if (busyBtn) { return; }
      busyBtn = true;
      btn.disabled = true;
      var label = btn.textContent;
      btn.textContent = 'One moment';
      done.textContent = '';
      hideBlock();
      getGeo().then(function (geo) {
        geo.action = btn.getAttribute('data-action');
        return post('/clock/punch', geo, false);
      }).then(function (j) {
        if (j && j.setup) { window.location.href = '/clock'; return; }
        if (j && j.blocked) { btn.textContent = label; showBlock(j); return; }
        if (!j || !j.ok) { btn.textContent = label; done.className = 'done bad'; done.textContent = (j && j.msg) || 'That did not work, try again.'; return; }
        render(j.status);
        done.className = 'done';
        done.textContent = (j.headline || '') + ' ' + (j.detail || '');
      }).catch(function () {
        btn.textContent = label;
        done.className = 'done bad';
        done.textContent = 'No connection, try again.';
      }).then(function () { busyBtn = false; btn.disabled = false; });
    });
    // Keep the button right when the phone wakes, the tab comes back, or
    // the home-screen app is reopened (it may show an old saved page).
    function resync() {
      if (busyBtn) { return; }
      refresh().then(function (j) {
        if (!j) { return; }
        if (j.ready && !j.status) { window.location.href = '/clock'; return; }
        if (j.status) { render(j.status); }
      });
    }
    document.addEventListener('visibilitychange', function () { if (!document.hidden) { resync(); } });
    window.addEventListener('pageshow', function (e) { if (e.persisted) { resync(); } });
    window.addEventListener('focus', resync);
    // Warm up location only when it is already allowed (no surprise prompt).
    try {
      if (navigator.permissions && navigator.permissions.query) {
        navigator.permissions.query({ name: 'geolocation' }).then(function (r) { if (r.state === 'granted') { warmGeo(); } }).catch(function () {});
      }
    } catch (e) {}

    // One-time home screen hint (not when opened from the icon).
    try {
      var standalone = window.navigator.standalone === true || (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches);
      if (!standalone && !localStorage.getItem('nv_clock_hint_seen')) {
        var ua = navigator.userAgent || '';
        if (/iPhone|iPad|iPod/i.test(ua)) { document.getElementById('hintAndroid').className = 'hidden'; }
        if (/Android/i.test(ua)) { document.getElementById('hintIos').className = 'hidden'; }
        var hint = document.getElementById('homeHint');
        hint.className = 'hint';
        document.getElementById('hintClose').addEventListener('click', function () {
          try { localStorage.setItem('nv_clock_hint_seen', '1'); } catch (e) {}
          hint.className = 'hint hidden';
        });
      }
    } catch (e) {}
  }
})();
</script>
@endif
</body>
</html>
