{{-- The store sections this person is on (set by managers on the Manager
     Dashboard, Sarah 2026-12-07): how each sold the last 4 weeks and what it needs. --}}
<style>
.mysec { background: #fff; border: 1px solid #e6e1d8; border-radius: 10px; padding: 14px 16px; margin-bottom: 14px; }
.mysec h3 { font-size: 16px; font-weight: 700; margin: 0 0 2px; }
.mysec .sub { font-size: 12.5px; color: #2B2620; margin-bottom: 8px; }
.mysec .one { border-top: 1px solid #f0ece6; padding: 10px 0 4px; }
.mysec .one:first-of-type { border-top: 0; }
.mysec .nm { font-weight: 700; font-size: 15px; }
.mysec .nums { display: flex; flex-wrap: wrap; gap: 6px 18px; font-size: 13.5px; margin: 4px 0; }
.mysec .nums b { font-size: 16px; }
.mysec .up { color: #2E7D32; font-weight: 700; }
.mysec .down { color: #B3261E; font-weight: 700; }
.mysec ul { margin: 4px 0 0; padding-left: 18px; font-size: 13.5px; color: #1F1B16; }
.mysec .wk { margin: 8px 0 6px; background: #FBF8F1; border-radius: 8px; padding: 8px 10px; }
.mysec .wk-h { font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; color: #2B2620; margin: 6px 0 4px; }
.mysec .wk-tbl { overflow-x: auto; }
.mysec table { width: 100%; border-collapse: collapse; font-size: 13.5px; }
.mysec th { text-align: right; font-size: 11.5px; font-weight: 800; color: #2B2620; padding: 4px 6px; border-bottom: 1px solid #ECE3CF; white-space: nowrap; }
.mysec td { text-align: right; padding: 4px 6px; border-bottom: 1px solid #ECE3CF; white-space: nowrap; }
.mysec th:first-child, .mysec td:first-child { text-align: left; white-space: normal; }
.mysec tr.tot td { font-weight: 800; }
.mysec .bad { color: #B3261E; font-weight: 800; }
</style>
<div class="mysec">
    <h3>Your {{ count($my_sections) === 1 ? 'section' : 'sections' }}</h3>
    <div class="sub">Last 4 weeks at the store. Keep it full, neat and faced out, and work on what it needs.</div>
    @foreach($my_sections as $sec)
        @php $x = $sec['stats']; @endphp
        <div class="one">
            <div class="nm">{{ $sec['name'] }} <span style="font-weight:500;font-size:12px;color:#2B2620;">{{ $sec['store'] }}</span></div>
            @if($x)
                @php $diff = $x['sold'] - $x['sold_prev']; @endphp
                <div class="nums">
                    <span><b>{{ number_format($x['sold']) }}</b> sold (${{ number_format($x['sold_amt']) }})
                        @if($x['sold'] > 0 || $x['sold_prev'] > 0)
                            <span class="{{ $diff >= 0 ? 'up' : 'down' }}">{!! $diff >= 0 ? '&#9650;' : '&#9660;' !!} {{ abs($diff) }}</span>
                        @endif
                    </span>
                    <span><b>{{ number_format($x['added']) }}</b> added</span>
                    <span><b>{{ number_format($x['on_hand']) }}</b> on hand</span>
                    <span><b>{{ $x['weeks_left'] === null ? '-' : number_format($x['weeks_left'], 1) }}</b> weeks of stock</span>
                </div>
                @if(!empty($sec['week']))
                    @php
                        $w = $sec['week'];
                        $wchg = function ($now, $prev) {
                            $d = $now - $prev;
                            if (!$now && !$prev) return '&ndash;';
                            return '<span class="' . ($d >= 0 ? 'up' : 'down') . '">' . ($d >= 0 ? '&#9650; ' : '&#9660; ') . '$' . number_format(abs($d)) . ($prev > 0 ? ' (' . number_format(abs($d) / $prev * 100) . '%)' : '') . '</span>';
                        };
                    @endphp
                    <div class="wk">
                        <div class="wk-h">This week vs the week before</div>
                        <div class="wk-tbl"><table>
                            <tr><th>Genre</th><th>Sold</th><th>Sales $</th><th>vs week before</th><th>Barcoded</th><th>Of those, sold</th><th>Conversion</th></tr>
                            <tr class="tot"><td>Whole section</td><td>{{ number_format($w['sold']) }}</td><td>${{ number_format($w['amt']) }}</td><td>{!! $wchg($w['amt'], $w['amt_prev']) !!}</td>
                                <td>{{ number_format($w['added']) }}</td><td>{{ number_format($w['added_sold']) }}</td><td>{{ $w['conv'] === null ? '–' : $w['conv'] . '%' }}</td></tr>
                            @if(count($w['genres']) > 1)
                                @foreach($w['genres'] as $gx)
                                    <tr><td>{{ $gx['label'] }}</td><td>{{ number_format($gx['sold']) }}</td><td>${{ number_format($gx['amt']) }}</td><td>{!! $wchg($gx['amt'], $gx['amt_prev']) !!}</td>
                                        <td>{{ number_format($gx['added']) }}</td><td>{{ number_format($gx['added_sold']) }}</td><td>{{ $gx['conv'] === null ? '–' : $gx['conv'] . '%' }}</td></tr>
                                @endforeach
                            @endif
                        </table></div>
                        @if($w['top'])
                            <div class="wk-h" style="margin-top:10px;">Selling this week</div>
                            <div class="wk-tbl"><table>
                                <tr><th>Title</th><th>Sold</th><th>Sales $</th><th>Left here</th></tr>
                                @foreach($w['top'] as $tp)
                                    <tr><td>{{ $tp['name'] }}</td><td>{{ number_format($tp['sold']) }}</td><td>${{ number_format($tp['amt']) }}</td>
                                        <td class="{{ $tp['left'] <= 0 ? 'bad' : '' }}">{{ $tp['left'] <= 0 ? 'Sold out' : number_format($tp['left']) }}</td></tr>
                                @endforeach
                            </table></div>
                        @endif
                        <div class="sub" style="margin:6px 0 0;">Conversion = of what was barcoded this week, the share that already sold.</div>
                    </div>
                @endif
                <ul>
                    @foreach(array_slice($x['needs'], 0, 4) as $nd)
                        <li>{{ $nd }}</li>
                    @endforeach
                </ul>
            @else
                <div class="sub">Couldn't load its numbers right now.</div>
            @endif
        </div>
    @endforeach
</div>
