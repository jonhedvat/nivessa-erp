@extends('layouts.app')
@section('title', 'Window Display')

@section('content')
@include('tasks.partials.asana_styles')
<style>
.as-head { justify-content: space-between; }
.wd-sub { color: #6d6e6f; font-size: 13px; margin-top: 2px; }
.wd-stores { display: flex; gap: 6px; margin: 10px 0 4px; flex-wrap: wrap; }
.wd-stores a, .wd-stores a:visited, .wd-stores a:hover, .wd-stores a:focus { border: 1px solid #d5d5d5; border-radius: 16px; padding: 4px 14px; color: #1e1f21 !important; background: #fff; font-size: 13px; text-decoration: none !important; }
.wd-stores a.on, .wd-stores a.on:visited, .wd-stores a.on:hover, .wd-stores a.on:focus { background: #e8f0fe; border-color: #1a73e8; color: #1a4fb8 !important; font-weight: 600; }
.wd-h { font-size: 17px; font-weight: 600; margin: 22px 0 4px; }
.wd-hint { color: #6d6e6f; font-size: 12px; margin-bottom: 10px; }
.wd-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 12px; }
.wd-grid.wd-small { grid-template-columns: repeat(auto-fill, minmax(112px, 1fr)); gap: 8px; }
.wd-small .wd-body { font-size: 11px; padding: 5px 6px 6px; line-height: 1.25; }
.wd-small .wd-meta { margin-top: 2px; }
.wd-small .wd-rank { font-size: 11px; min-width: 20px; height: 20px; line-height: 20px; top: 4px; left: 4px; }
.wd-card { border: 1px solid #edeae9; border-radius: 8px; background: #fff; overflow: hidden; display: flex; flex-direction: column; page-break-inside: avoid; break-inside: avoid; }
.wd-cover { position: relative; aspect-ratio: 1 / 1; background: #f3f2f1; display: flex; align-items: center; justify-content: center; text-align: center; padding: 8px; color: #6d6e6f; font-size: 12px; overflow: hidden; }
.wd-cover img { width: 100%; height: 100%; object-fit: cover; position: absolute; inset: 0; }
.wd-rank { position: absolute; top: 6px; left: 6px; background: #fff; color: #1e1f21 !important; border: 1px solid #d5d5d5; font-weight: 700; font-size: 12px; border-radius: 10px; min-width: 22px; height: 22px; line-height: 22px; text-align: center; padding: 0 6px; z-index: 1; }
.wd-used { position: absolute; top: 4px; right: 4px; background: #1e1f21; color: #fff !important; font-weight: 700; font-size: 10px; border-radius: 4px; padding: 1px 5px; z-index: 1; letter-spacing: .03em; }
.wd-body { padding: 8px 9px 9px; font-size: 12px; line-height: 1.35; }
.wd-artist { font-weight: 600; color: #1e1f21; }
.wd-title { color: #1e1f21; }
.wd-meta { color: #6d6e6f; margin-top: 4px; }
.wd-note { margin: 14px 0 0; padding: 8px 12px; background: #fff8e1; border: 1px solid #f1e3a8; border-radius: 6px; font-size: 13px; color: #1e1f21; }
.wd-nothere { margin-top: 6px; }
.wd-nothere button { width: 100%; border: 1px solid #d5d5d5; background: #fff; color: #1e1f21; border-radius: 6px; padding: 5px 0; font-size: 12px; cursor: pointer; }
.wd-nothere button:hover { background: #fdecea; border-color: #e57373; }
.wd-empty { color: #6d6e6f; font-size: 13px; padding: 10px 0; }
.wd-print { border: 1px solid #d5d5d5; background: #fff; border-radius: 6px; padding: 5px 12px; font-size: 13px; }
@media print {
    .main-sidebar, .main-header, .main-footer, .as-nav, .wd-stores, .wd-print, .no-print { display: none !important; }
    .content-wrapper { margin-left: 0 !important; }
    .wd-grid { grid-template-columns: repeat(6, 1fr); gap: 6px; }
    .wd-grid.wd-small { grid-template-columns: repeat(8, 1fr); gap: 4px; }
    .wd-small .wd-body { font-size: 9px; padding: 3px 4px; }
    .wd-body { font-size: 10px; padding: 4px 5px; }
    .wd-h { margin-top: 12px; }
}
</style>

<section class="content">
<div class="as-wrap">

    <div class="as-head">
        <div>
            <h1 class="as-title">Window Display: {{ $storeLabel }}</h1>
            <div class="wd-sub">Picked from sales, not taste: the best-selling titles at {{ $storeLabel }} in the last {{ $days / 7 }} weeks that are in stock here now. Updated {{ $data['built_at'] }}.</div>
        </div>
        <button type="button" class="wd-print" onclick="window.print()">Print</button>
    </div>


    @if(count($stores) > 1)
        <div class="wd-stores">
            @foreach($stores as $key => $label)
                <a href="{{ route('window-display', ['store' => $key]) }}" class="{{ $key === $store ? 'on' : '' }}">{{ $label }}</a>
            @endforeach
        </div>
    @endif

    @if($noWindowNote)
        <div class="wd-note">{{ $noWindowNote }}</div>
    @endif

    @foreach($sections as $sec)
        <div class="wd-h">{{ $sec['title'] }}</div>
        <div class="wd-hint">{{ $sec['hint'] }}</div>
        @if(empty($data[$sec['key']] ?? []))
            <div class="wd-empty">Nothing sold and in stock in the last {{ $days / 7 }} weeks.</div>
        @else
            <div class="wd-grid {{ $sec['small'] ? 'wd-small' : '' }}">
                @foreach($data[$sec['key']] as $i => $r)
                    <div class="wd-card">
                        <div class="wd-cover">
                            <span class="wd-rank">{{ $sec['offset'] + $i + 1 }}</span>
                            @if(!empty($r['used']))
                                <span class="wd-used">USED</span>
                            @endif
                            @if(!empty($r['image']))
                                <img src="{{ $r['image'] }}" alt="" loading="lazy" onerror="this.remove()">
                            @endif
                            <span>{{ $r['artist'] !== '' ? $r['artist'] : $r['name'] }}</span>
                        </div>
                        <div class="wd-body">
                            @if($r['artist'] !== '')
                                <div class="wd-artist">{{ $r['artist'] }}</div>
                            @endif
                            <div class="wd-title">{{ $r['name'] }}</div>
                            <div class="wd-meta">
                                {{ $r['sold'] }} sold, {{ $r['qty'] }} on hand
                                @if($sec['key'] === 'cds' && $r['format'] !== '')
                                    <br>{{ $r['format'] }}
                                @endif
                                @if($r['section'] !== '' || $r['bin'] !== '')
                                    <br>Section: {{ $r['section'] }}{{ $r['bin'] !== '' ? ' (' . $r['bin'] . ')' : '' }}
                                @endif
                            </div>
                            <form method="POST" action="{{ url('/window-display/not-here') }}" class="no-print wd-nothere">
                                @csrf
                                <input type="hidden" name="store" value="{{ $store }}">
                                <input type="hidden" name="sku" value="{{ $r['sku'] }}">
                                <input type="hidden" name="artist" value="{{ $r['artist'] }}">
                                <input type="hidden" name="name" value="{{ $r['name'] }}">
                                <input type="hidden" name="section" value="{{ $r['section'] }}">
                                <input type="hidden" name="qty" value="{{ $r['qty'] }}">
                                <button type="submit">Not here</button>
                            </form>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    @endforeach

</div>
</section>
@endsection
