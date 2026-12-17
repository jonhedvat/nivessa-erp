<style>
  .sf-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(320px,1fr)); gap:14px; }
  .sf-card { background:#fff; border:1px solid #e5e7eb; border-radius:12px; padding:12px 16px; }
  .sf-card h3 { margin:0 0 8px; font-size:16px; font-weight:800; color:#111827; }
  .sf-card a { display:block; padding:6px 0; font-size:14px; font-weight:600; color:#1e40af !important; border-bottom:1px solid #f1f5f9; }
  .sf-card a:last-child { border-bottom:0; }
</style>
<div style="font-size:14px; color:#111827; margin-bottom:10px;">Everything in Sabina's Drive folder. <a href="{{ $folder }}" target="_blank" style="font-weight:700;">Open the folder</a></div>
<div class="sf-grid">
  @foreach($lib as $g)
    <div class="sf-card"><h3>{{ $g[0] }}</h3>@foreach($g[1] as $l)<a href="{{ $l[1] }}" target="_blank">{{ $l[0] }}</a>@endforeach</div>
  @endforeach
</div>
