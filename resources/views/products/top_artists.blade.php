@extends('layouts.app')
@section('title', 'Top 150 Selling Artists')

@section('content')
<style>
.ta-wrap { max-width: 1100px; margin: 0 auto; padding: 24px 16px 60px; color: #1F1B16; }
.ta-wrap h1 { font-size: 26px; font-weight: 700; margin: 0 0 6px; }
.ta-wrap p { font-size: 15px; color: #1F1B16; margin: 0 0 14px; }
.ta-find { width: 100%; max-width: 420px; height: 42px; border: 1px solid #E1D7C4; border-radius: 10px; padding: 0 14px; font-size: 16px; margin-bottom: 8px; background: #fff; }
.ta-cols { display: grid; grid-template-columns: 1fr 1fr; gap: 24px; margin-top: 12px; }
.ta-cols h2 { font-size: 19px; font-weight: 700; margin: 0 0 8px; }
.ta-table { width: 100%; border-collapse: collapse; background: #fff; border: 1px solid #E6DCCF; font-size: 15px; }
.ta-table th { background: #FAF6EE; text-align: left; padding: 9px 12px; }
.ta-table td { padding: 7px 12px; border-top: 1px solid #F3ECE1; }
.ta-table .n { text-align: right; width: 70px; }
@media (max-width: 700px) { .ta-cols { grid-template-columns: 1fr; } }
</style>
<div class="ta-wrap">
    <h1>Top {{ $top }} Selling Artists</h1>
    <p>Worth more than $70 and not on your store's list? List it on Discogs. Copies sold in the store in the last 12 months.</p>
    <input type="search" class="ta-find" id="taFind" placeholder="Find an artist" aria-label="Find an artist" autocomplete="off">
    <p id="taNone" role="status" style="display:none"><strong>Not in the top {{ $top }} at either store.</strong></p>
    <div class="ta-cols">
        @foreach($stores as $store => $list)
            <section>
                <h2>{{ $store }}</h2>
                <table class="ta-table">
                    <thead><tr><th class="n">#</th><th>Artist</th><th class="n">Sold</th></tr></thead>
                    <tbody>
                        @foreach($list as $i => $a)
                            <tr data-a="{{ mb_strtolower($a['name']) }}"><td class="n">{{ $i + 1 }}</td><td>{{ $a['name'] }}</td><td class="n">{{ $a['qty'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endforeach
    </div>
</div>
<script>
document.getElementById('taFind').addEventListener('input', function () {
    var q = this.value.trim().toLowerCase(), hit = 0;
    document.querySelectorAll('.ta-table tbody tr').forEach(function (r) {
        var ok = r.getAttribute('data-a').indexOf(q) > -1;
        r.style.display = ok ? '' : 'none';
        if (ok) { hit++; }
    });
    document.getElementById('taNone').style.display = q && !hit ? '' : 'none';
});
</script>
@endsection
