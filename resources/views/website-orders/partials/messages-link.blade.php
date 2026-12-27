{{-- Link to the customer message inbox with how many are waiting on us. The
     number loads after the page, so it never slows the order lists down. --}}
<a href="{{ route('website-orders.messages') }}" style="color:#000;font-weight:700;white-space:nowrap;">Messages <span id="wo-msg-count" style="display:none;min-width:20px;padding:1px 7px;border-radius:999px;background:#b91c1c;color:#fff;font-size:12px;text-align:center;"></span></a>
<script>
  fetch('{{ route('website-orders.messages.count') }}', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
    .then(function (r) { return r.json(); })
    .then(function (d) {
      if (!d.waiting) return;
      var el = document.getElementById('wo-msg-count');
      el.textContent = d.waiting;
      el.title = d.waiting + ' waiting for a reply';
      el.style.display = 'inline-block';
    }).catch(function () {});
</script>
