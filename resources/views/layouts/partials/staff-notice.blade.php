{{-- Pay change pop-up (Sarah 2026-12-31). Stays until it is e-signed,
     once per login. Never on the POS screen, so it can't interrupt a sale. --}}
@if(\App\Http\Controllers\StaffNoticeController::pendingFor(auth()->id()))
<div id="staff-notice" class="no-print" role="dialog" aria-modal="true" aria-labelledby="staff-notice-title" style="position:fixed;top:0;right:0;bottom:0;left:0;z-index:100000;background:rgba(17,24,39,.6);display:flex;padding:16px;overflow:auto;">
    <div style="background:#fff;color:#111827;border-radius:12px;max-width:480px;width:100%;margin:auto;padding:24px;font-size:16px;line-height:1.5;">
        <h2 id="staff-notice-title" style="margin:0 0 12px;font-size:22px;font-weight:700;">Your commission is changing on January 1</h2>
        <p style="margin:0 0 12px;"><strong>Used items you list: 3%.</strong> You earn 3% of the price when a used item you listed sells. It was 2%.</p>
        <p style="margin:0 0 12px;"><strong>Sales over your daily goal: 2.5%, all day.</strong> It was 2% in non-peak hours and 4% in peak hours.</p>
        <p style="margin:0 0 12px;"><strong>Why:</strong> we want to reward the work you put in, like finding, pricing and listing good used items, more than how busy the store happens to be on your shift.</p>
        <p style="margin:0 0 12px;">This counts for sales from January 1, 2027. Anything sold before then is paid at the old rates.</p>
        <p style="margin:0 0 20px;">These rates may change in the future. If they do, we'll tell you here in the ERP before the change starts.</p>
        <label for="staff-notice-sig" style="display:block;margin:0 0 6px;font-weight:600;">E-signature</label>
        <input type="text" id="staff-notice-sig" maxlength="120" autocomplete="off" placeholder="Type your full name" aria-describedby="staff-notice-err" style="width:100%;min-height:44px;margin:0 0 16px;padding:8px 12px;border:1px solid #6b7280;border-radius:8px;font-size:16px;color:#111827;background:#fff;">
        <button type="button" id="staff-notice-ok" style="width:100%;min-height:48px;border:0;border-radius:8px;background:#111827;color:#fff;font-size:16px;font-weight:600;">I understand</button>
        <p id="staff-notice-err" role="alert" style="display:none;margin:12px 0 0;color:#b91c1c;"></p>
    </div>
</div>
<script>
(function () {
    var box = document.getElementById('staff-notice'), ok = document.getElementById('staff-notice-ok'), err = document.getElementById('staff-notice-err'), sig = document.getElementById('staff-notice-sig');
    function show(msg) { err.textContent = msg; err.style.display = 'block'; }
    sig.focus();
    sig.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); ok.click(); } });
    ok.addEventListener('click', function () {
        if (sig.value.trim().length < 2) { show('Type your full name to sign.'); sig.focus(); return; }
        ok.disabled = true; err.style.display = 'none';
        fetch('{{ url('/staff-notice/acknowledge') }}', {
            method: 'POST', credentials: 'same-origin',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ signature: sig.value.trim() })
        }).then(function (r) {
            if (!r.ok) { throw new Error(r.status); }
            box.parentNode.removeChild(box);
        }).catch(function () { ok.disabled = false; show("That didn't save. Check the internet and try again. If it keeps happening, refresh the page."); });
    });
})();
</script>
@endif
