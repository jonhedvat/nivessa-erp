/*
 * Mass Add "Sells better online" note (Jon 2026-12-15).
 *
 * Every few seconds, rows whose artist / category / locations / Discogs box
 * changed since their last check are sent in ONE batch to
 * /product/mass-create/sells-online (App\Services\SellsOnlineCheck). Rows our
 * store doesn't sell but Discogs does get a non-blocking amber note under the
 * Discogs box with the evidence and a one-click "Tick Discogs". Never runs on
 * Save and never blocks it.
 *
 * Rows are matched back by a per-request key held here (not data-row-index,
 * which has collided before), and a reply is only applied if the row still
 * has the exact values that were sent.
 */
(function ($) {
    'use strict';
    var URL = window.massAddSellsOnlineUrl;
    if (!URL) return;

    var FMT = { Vinyl: 'vinyl', CD: 'CD', Cassette: 'cassette' };
    var STORE = { pico: 'Pico', hollywood: 'Hollywood' };
    var seq = 0;
    var inflight = false;

    function esc(s) { return $('<div>').text(String(s == null ? '' : s)).html(); }

    function rowItem($row) {
        var $opt = $row.find('.category-combo-select option:selected');
        var cat = $opt.attr('data-category-id') || $row.find('input[name$="[category_id]"]').val() || '';
        var locs = $row.find('.select2_business_locations').val() || [];
        return {
            artist: $.trim($row.find('input[name*="[artist]"]').val() || ''),
            category_id: String(cat),
            location_ids: $.isArray(locs) ? locs : [locs],
            to_discogs: $row.find('.massadd-to-discogs').prop('checked') ? 1 : 0,
            product_id: $.trim($row.find('input.product-id').val() || ''),
        };
    }

    function sig(it) {
        return [it.artist.toLowerCase(), it.category_id, it.location_ids.join(','), it.to_discogs, it.product_id].join('|');
    }

    function clearNote($row) { $row.find('.sells-online-note').remove(); }

    function render($row, r, s) {
        clearNote($row);
        if (!r || !r.warn || $row.data('soDismissed') === s) return;
        var artist = $.trim($row.find('input[name*="[artist]"]').val() || '');
        var fmt = FMT[r.fmt] || r.fmt;
        var parts = [];
        $.each(r.stores || {}, function (store, e) {
            var t = esc(STORE[store] || store) + ' sold <b>' + Number(e.sold || 0) + '</b>';
            var had = [];
            if (e.copies) had.push('had ' + Number(e.copies) + ' there 90+ days');
            if (e.on_hand) had.push(Number(e.on_hand) + ' on hand now');
            if (had.length) t += ' (' + had.join(', ') + ')';
            parts.push(t);
        });
        var noRelease = !$.trim($row.find('.discogs-release-id').val() || '');
        var html = '<b>Sells better online:</b> ' + esc(artist) + ' on ' + esc(fmt) + ', last 12 months: '
            + parts.join('; ') + '; Discogs sold <b>' + Number(r.discogs_sold || 0) + '</b>. '
            + '<a href="#" class="sells-online-tick" style="font-weight:700;">Tick Discogs?</a>'
            + (noRelease ? ' <span style="color:#92400e;">(needs a Discogs release: add it with Bulk Discogs IDs)</span>' : '')
            + ' <a href="#" class="sells-online-dismiss" title="Hide" style="color:#92400e; text-decoration:none; margin-left:4px;">&times;</a>';
        $('<div class="sells-online-note" style="font-size:11px; line-height:1.3; color:#78350f; background:#fffbeb; border:1px solid #f59e0b; border-radius:3px; padding:3px 5px; margin-top:4px; white-space:normal;"></div>')
            .html(html).data('soSig', s)
            .insertAfter($row.find('.massadd-discogs-wrap').first());
    }

    function sweep() {
        if (inflight) return;
        var items = [];
        var sent = {};
        $('#product_rows_container .product-row').each(function () {
            if (items.length >= 300) return false;
            var $r = $(this);
            var it = rowItem($r);
            var s = sig(it);
            if ($r.data('soSig') === s) return;
            if (!it.artist || !it.category_id || !it.location_ids.length || it.to_discogs || it.product_id) {
                $r.data('soSig', s);
                clearNote($r);
                return;
            }
            it.key = 'r' + (++seq);
            items.push(it);
            sent[it.key] = { $r: $r, sig: s };
        });
        if (!items.length) return;
        inflight = true;
        $.ajax({
            url: URL,
            type: 'POST',
            data: JSON.stringify({ items: items }),
            contentType: 'application/json',
            headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') },
            timeout: 60000,
            success: function (resp) {
                if (!resp || !resp.ok) return;
                var res = resp.results || {};
                $.each(sent, function (key, x) {
                    if (!x.$r.closest('body').length) return;
                    if (sig(rowItem(x.$r)) !== x.sig) return; // changed while we waited; next sweep re-checks
                    x.$r.data('soSig', x.sig);
                    render(x.$r, res[key], x.sig);
                });
            },
            complete: function () { inflight = false; },
        });
    }

    $(document).on('click', '.sells-online-tick', function (e) {
        e.preventDefault();
        var $row = $(this).closest('.product-row');
        $(this).closest('.sells-online-note').remove();
        if (typeof window.massAddSetDiscogs === 'function') {
            window.massAddSetDiscogs($row, true);
        } else {
            $row.find('.massadd-to-discogs').prop('checked', true).trigger('change');
        }
        $row.find('.massadd-discogs-kallax').focus();
    });

    $(document).on('click', '.sells-online-dismiss', function (e) {
        e.preventDefault();
        var $note = $(this).closest('.sells-online-note');
        $note.closest('.product-row').data('soDismissed', $note.data('soSig'));
        $note.remove();
    });

    $(function () { setInterval(sweep, 3000); });
})(jQuery);
