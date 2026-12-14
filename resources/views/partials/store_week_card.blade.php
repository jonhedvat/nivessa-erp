{{-- Store's week (Sarah 2026-12-14): sales vs the week before, by format
     (tap for genres), per section, conversion, Discogs cancels + website
     Can't Find. Data: StoreSections::storeWeek + ManagerCheckinController::orderMisses.
     Shown on Manager Check-ins and the Manager Dashboard. --}}
<style>
.ci-wk-tiles { display: flex; gap: 22px; flex-wrap: wrap; margin-bottom: 14px; }
.ci-wk-tiles > div { min-width: 140px; }
.ci-wk-tiles b { font-size: 26px; line-height: 1; }
.ci-wk-tiles .up { color: #2E7D32; font-weight: 800; margin-left: 6px; font-size: 13px; }
.ci-wk-tiles .down { color: #B3261E; font-weight: 800; margin-left: 6px; font-size: 13px; }
.ci-wk .ci-wk-tiles .meta { font-size: 13px; color: #2B2620; margin-top: 4px; }
.ci-wk h3 { font-size: 13px; font-weight: 800; text-transform: uppercase; letter-spacing: .04em; color: #2B2620; margin: 16px 0 6px; }
.ci-wk-tbl-wrap { overflow-x: auto; }
.ci-wk table { width: 100%; border-collapse: collapse; font-size: 14px; }
.ci-wk th { text-align: right; font-size: 12px; font-weight: 800; color: #2B2620; padding: 5px 8px; border-bottom: 1px solid #ECE3CF; white-space: nowrap; }
.ci-wk td { text-align: right; padding: 5px 8px; border-bottom: 1px solid #ECE3CF; white-space: nowrap; }
.ci-wk th:first-child, .ci-wk td:first-child { text-align: left; white-space: normal; }
.ci-wk td .up { color: #2E7D32; font-weight: 700; }
.ci-wk td .down { color: #B3261E; font-weight: 700; }
.ci-wk .bad { color: #B3261E; font-weight: 800; }
.ci-wk .fmt-row { cursor: pointer; font-weight: 700; }
.ci-wk .fmt-row .tw { display: inline-block; width: 12px; color: #8E8273; transition: transform .15s; }
.ci-wk .fmt-row.open .tw { transform: rotate(90deg); }
.ci-wk .sub-row { display: none; background: #FBF8F1; font-size: 13.5px; }
.ci-wk .sub-row td:first-child { padding-left: 26px; }
.ci-wk ul.miss { margin: 4px 0 0 18px; padding: 0; font-size: 13.5px; }
.ci-wk-head { display: flex; justify-content: space-between; align-items: center; gap: 12px; flex-wrap: wrap; margin-bottom: 10px; }
.ci-wk-head h2 { font-size: 17px; font-weight: 800; margin: 0; }
.ci-wk .meta { font-size: 13px; color: #2B2620; font-weight: 600; }
.ci-wk.md-box { background: #fff; border: 1px solid #edeae9; border-radius: 8px; padding: 14px 16px; margin-bottom: 18px; }
.ci-wk .top-more { display: none; }
.ci-wk .top-toggle { margin-top: 6px; background: none; border: 1px solid #dcd9d7; border-radius: 14px; padding: 3px 12px; font-size: 13px; cursor: pointer; }
</style>
    @if($storeWeek || $orderMisses)
        @php
            $wk = $storeWeek;
            $chg = function ($now, $prev, $money = false) {
                $d = $now - $prev;
                if (!$prev && !$now) return '';
                $txt = ($money ? '$' . number_format(abs($d)) : number_format(abs($d))) . ($prev > 0 ? ' (' . number_format(abs($d) / $prev * 100) . '%)' : '');
                return '<span class="' . ($d >= 0 ? 'up' : 'down') . '">' . ($d >= 0 ? '&#9650; ' : '&#9660; ') . $txt . '</span>';
            };
            // Fewer misses = good, so the arrow color flips.
            $chgBad = function ($now, $prev) {
                $d = $now - $prev;
                if (!$d) return '';
                return '<span class="' . ($d > 0 ? 'down' : 'up') . '">' . ($d > 0 ? '&#9650; ' : '&#9660; ') . number_format(abs($d)) . '</span>';
            };
            $om = $orderMisses;
        @endphp
        <div class="ci-wk {{ $wkCardClass ?? '' }}">
            <div class="ci-wk-head"><h2>{{ $storeLabel }} this week</h2>@if($wk)<span class="meta">{{ $wk['from'] }} to {{ $wk['to'] }}, vs the 7 days before</span>@endif</div>
            <div class="ci-wk-tiles">
                @if($wk)
                    <div><b>${{ number_format($wk['amt']) }}</b>{!! $chg($wk['amt'], $wk['amt_prev'], true) !!}
                        <div class="meta">store sales. Week before: ${{ number_format($wk['amt_prev']) }}</div></div>
                    <div><b>{{ number_format($wk['units']) }}</b>{!! $chg($wk['units'], $wk['units_prev']) !!}
                        <div class="meta">items sold in {{ number_format($wk['sales']) }} sales. Week before: {{ number_format($wk['units_prev']) }}</div></div>
                    <div><b>{{ number_format($wk['added']) }}</b>
                        <div class="meta">barcoded this week, {{ number_format($wk['added_sold']) }} of them already sold{{ $wk['added'] > 0 ? ' (' . round(min($wk['added_sold'], $wk['added']) / $wk['added'] * 100) . '% conversion)' : '' }}</div></div>
                @endif
                @if($om)
                    <div><b class="{{ $om['discogs_cancelled'] ? 'bad' : '' }}">{{ number_format($om['discogs_cancelled']) }}</b>{!! $chgBad($om['discogs_cancelled'], $om['discogs_cancelled_prev']) !!}
                        <div class="meta">Discogs orders cancelled. Week before: {{ number_format($om['discogs_cancelled_prev']) }}</div></div>
                    <div><b class="{{ $om['cant_find'] ? 'bad' : '' }}">{{ number_format($om['cant_find']) }}</b>{!! $chgBad($om['cant_find'], $om['cant_find_prev']) !!}
                        <div class="meta">website orders "Can't Find". Week before: {{ number_format($om['cant_find_prev']) }}</div></div>
                @endif
            </div>

            @if($wk && !empty($wk['top']))
                <h3>Top sellers this week</h3>
                <div class="ci-wk-tbl-wrap"><table>
                    <tr><th>Title</th><th>Format</th><th>Sold</th><th>Sales $</th><th>Left here</th></tr>
                    @foreach($wk['top'] as $ti => $tp)
                        <tr class="{{ $ti >= 10 ? 'top-more' : '' }}"><td>{{ $tp['name'] }}</td><td>{{ $tp['format'] }}</td><td>{{ number_format($tp['sold']) }}</td><td>${{ number_format($tp['amt']) }}</td>
                            <td class="{{ $tp['left'] <= 0 ? 'bad' : '' }}">{{ $tp['left'] <= 0 ? 'Sold out' : number_format($tp['left']) }}</td></tr>
                    @endforeach
                </table></div>
                @if(count($wk['top']) > 10)
                    <button type="button" class="top-toggle" onclick="var o=this.classList.toggle('open');this.closest('.ci-wk').querySelectorAll('.top-more').forEach(function(x){x.style.display=o?'table-row':'none';});this.textContent=o?'Show top 10':'Show top {{ count($wk['top']) }}';">Show top {{ count($wk['top']) }}</button>
                @endif
            @endif

            @if($wk && $wk['formats'])
                <h3>What sold, by format <span class="meta" style="text-transform:none;letter-spacing:0;font-weight:600;">tap a format to see its genres</span></h3>
                <div class="ci-wk-tbl-wrap"><table>
                    <tr><th>Format</th><th>Sold</th><th>Sales $</th><th>vs week before</th><th>Barcoded this week</th><th>Of those, sold</th><th>Conversion</th></tr>
                    @foreach($wk['formats'] as $fi => $f)
                        <tr class="fmt-row" data-fmt="{{ $fi }}"><td><span class="tw">&#9656;</span> {{ $f['label'] }}</td><td>{{ number_format($f['sold']) }}</td><td>${{ number_format($f['amt']) }}</td>
                            <td>{!! $chg($f['amt'], $f['amt_prev'], true) ?: '&ndash;' !!}</td>
                            <td>{{ number_format($f['added']) }}</td><td>{{ number_format($f['added_sold']) }}</td><td>{{ isset($f['conv']) && $f['conv'] !== null ? $f['conv'] . '%' : '–' }}</td></tr>
                        @foreach(($f['subs'] ?? []) as $g)
                            <tr class="sub-row" data-sub="{{ $fi }}"><td>{{ $g['label'] }}</td><td>{{ number_format($g['sold']) }}</td><td>${{ number_format($g['amt']) }}</td>
                                <td>{!! $chg($g['amt'], $g['amt_prev'], true) ?: '&ndash;' !!}</td>
                                <td>{{ number_format($g['added']) }}</td><td>{{ number_format($g['added_sold']) }}</td><td>{{ $g['conv'] !== null ? $g['conv'] . '%' : '–' }}</td></tr>
                        @endforeach
                    @endforeach
                </table></div>
                <script>
                document.querySelectorAll('.ci-wk .fmt-row').forEach(function (r) {
                    r.addEventListener('click', function () {
                        var open = r.classList.toggle('open');
                        document.querySelectorAll('.ci-wk .sub-row[data-sub="' + r.dataset.fmt + '"]').forEach(function (x) { x.style.display = open ? 'table-row' : 'none'; });
                    });
                });
                </script>
            @endif

            @if($wk && $wk['sections'])
                <h3>By section</h3>
                <div class="ci-wk-tbl-wrap"><table>
                    <tr><th>Section</th><th>Sold</th><th>Sales $</th><th>vs week before</th><th>Barcoded this week</th><th>Of those, sold</th><th>Conversion</th></tr>
                    @foreach($wk['sections'] as $sx)
                        <tr><td>{{ $sx['name'] }}</td><td>{{ number_format($sx['sold']) }}</td><td>${{ number_format($sx['amt']) }}</td>
                            <td>{!! $chg($sx['sold'], $sx['sold_prev']) ?: '&ndash;' !!}</td>
                            <td>{{ number_format($sx['added']) }}</td><td>{{ number_format($sx['added_sold']) }}</td><td>{{ isset($sx['conv']) && $sx['conv'] !== null ? $sx['conv'] . '%' : '–' }}</td></tr>
                    @endforeach
                </table></div>
            @elseif($wk)
                <p class="meta" style="margin-top:10px;">No sections set up for {{ $storeLabel }} yet. Add them on the Manager Dashboard to see each section here.</p>
            @endif

            @if($om && ($om['discogs_list'] || $om['cant_find_list']))
                @if($om['discogs_list'])
                    <h3>Discogs cancelled ({{ implode(', ', array_map(function ($k, $v) { return $k . ' ' . $v; }, array_keys($om['discogs_reasons']), $om['discogs_reasons'])) }})</h3>
                    <ul class="miss">
                        @foreach($om['discogs_list'] as $m)
                            <li>{{ date('m/d', strtotime($m['date'])) }} #{{ $m['order'] }}: {{ implode(', ', array_filter($m['items'])) ?: 'item' }} <span class="meta">({{ $m['reason'] }})</span></li>
                        @endforeach
                    </ul>
                @endif
                @if($om['cant_find_list'])
                    <h3>Website "Can't Find"</h3>
                    <ul class="miss">
                        @foreach($om['cant_find_list'] as $m)
                            <li>{{ date('m/d', strtotime($m['date'])) }} #{{ $m['order'] }}: {{ implode(', ', array_filter($m['items'])) ?: 'item' }}</li>
                        @endforeach
                    </ul>
                @endif
            @endif
            <p class="meta" style="margin-top:10px;">Sales = this store's register, returns taken off. Barcoded = items added to the ERP at this store. Conversion = of the items barcoded this week, the share that already sold. Cancelled and Can't Find count orders placed in each week, by the store the item pulls from.</p>
        </div>
    @endif

