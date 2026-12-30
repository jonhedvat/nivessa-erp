{{-- Basement event tile (Sarah 2026-12-30): sells the Hollywood basement at
     $300 for up to 3 hours, then $100 an hour, no tax. Once the sale is paid
     the event goes on nivessa.com/events and the slot is held online
     (App\Services\BasementEvents). --}}
<div class="pos-quick-grid-title">Quick Add — Basement Event</div>
<div class="pos-quick-grid" style="grid-template-columns:1fr;">
    <button type="button" class="pos-quick-tile" id="pos-basement-tile">
        <i class="fa fa-calendar"></i> Book the Basement <span class="pos-quick-price">$300 for 3 hours, then $100/hr, no tax</span>
    </button>
</div>

{{-- Fields have no name attribute on purpose: this sits inside the sale form
     until the script moves it out. --}}
<div class="modal fade" id="basement_event_modal" tabindex="-1" role="dialog" aria-labelledby="basement_event_title">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                <h4 class="modal-title" id="basement_event_title">Book the basement (Hollywood)</h4>
            </div>
            <div class="modal-body">
                <div class="row">
                    <div class="col-sm-8 form-group">
                        <label for="be_name">Event name *</label>
                        <input type="text" id="be_name" class="form-control" maxlength="80">
                    </div>
                    <div class="col-sm-4 form-group">
                        <label for="be_type">Type</label>
                        <select id="be_type" class="form-control">
                            @foreach(\App\Http\Controllers\EventsController::eventTypes() as $beKey => $beLabel)
                                @if($beKey !== 'listening_party')
                                    <option value="{{ $beKey }}">{{ $beLabel }}</option>
                                @endif
                            @endforeach
                        </select>
                    </div>
                </div>
                <div class="row">
                    <div class="col-sm-4 form-group">
                        <label for="be_date">Date *</label>
                        <input type="date" id="be_date" class="form-control" min="{{ now('America/Los_Angeles')->format('Y-m-d') }}">
                    </div>
                    <div class="col-sm-4 form-group">
                        <label for="be_start">Starts *</label>
                        <input type="time" id="be_start" class="form-control" step="900">
                    </div>
                    <div class="col-sm-4 form-group">
                        <label for="be_end">Ends *</label>
                        <input type="time" id="be_end" class="form-control" step="900">
                    </div>
                </div>
                <div class="row">
                    <div class="col-sm-4 form-group">
                        <label for="be_customer">Who is renting *</label>
                        <input type="text" id="be_customer" class="form-control" maxlength="120">
                    </div>
                    <div class="col-sm-4 form-group">
                        <label for="be_phone">Phone *</label>
                        <input type="tel" id="be_phone" class="form-control" maxlength="40">
                    </div>
                    <div class="col-sm-4 form-group">
                        <label for="be_email">Email</label>
                        <input type="email" id="be_email" class="form-control" maxlength="150">
                    </div>
                </div>
                <div class="checkbox" style="margin-top:0;">
                    <label><input type="checkbox" id="be_public" checked> Show this event on nivessa.com/events</label>
                </div>
                <div id="be_public_fields">
                    <div class="form-group">
                        <label for="be_description">Description for the website</label>
                        <textarea id="be_description" class="form-control" rows="3" maxlength="4000"></textarea>
                    </div>
                    <div class="form-group">
                        <label for="be_photo">Photo or flyer</label>
                        <input type="file" id="be_photo" accept="image/*">
                        <span class="help-block" id="be_photo_msg" style="margin-bottom:0;"></span>
                    </div>
                </div>
                <div class="row">
                    <div class="col-sm-4 form-group" style="margin-bottom:0;">
                        <label for="be_price">Price</label>
                        <input type="number" id="be_price" class="form-control" min="1" step="0.01">
                    </div>
                    <div class="col-sm-8" style="padding-top:30px;" id="be_price_note"></div>
                </div>
                <div class="alert alert-warning" id="be_msg" role="alert" style="display:none; margin:14px 0 0;"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="be_add">Add to sale</button>
            </div>
        </div>
    </div>
</div>
<script>
(function runWhenReady(attempts) {
    if (typeof jQuery === 'undefined') {
        if ((attempts || 0) > 300) return;
        return setTimeout(function () { runWhenReady((attempts || 0) + 1); }, 50);
    }
    jQuery(function ($) {
        var $modal = $('#basement_event_modal').appendTo('body');
        var csrf = $('meta[name="csrf-token"]').attr('content');
        var imageUrl = '';
        var priceEdited = false;
        var uploading = false;
        var confirmedFor = null; // the slot whose warning the cashier accepted

        function minutes(t) { var p = t.split(':'); return p[0] * 60 + (+p[1]); }
        function hours() {
            var s = $('#be_start').val(), e = $('#be_end').val();
            if (!s || !e || s === e) return 0;
            var m = minutes(e) - minutes(s);
            return (m <= 0 ? m + 1440 : m) / 60;
        }
        function clock(t) {
            var p = t.split(':'), h = +p[0];
            return (h % 12 || 12) + (p[1] === '00' ? '' : ':' + p[1]) + (h < 12 ? ' AM' : ' PM');
        }
        function showMsg(text) { $('#be_msg').text(text || '').toggle(!!text); }
        function resetConfirm() { confirmedFor = null; $('#be_add').text('Add to sale'); showMsg(''); }
        function refreshPrice() {
            var h = hours();
            if (!priceEdited) $('#be_price').val((Math.max(h, 3) * 100).toFixed(2));
            var note = h ? (Math.round(h * 100) / 100) + ' hours' : '$300 covers up to 3 hours';
            if (h && minutes($('#be_end').val()) <= minutes($('#be_start').val())) note += ', ends the next day';
            $('#be_price_note').text(note + '. No tax.');
        }

        $('#pos-basement-tile').on('click', function () {
            if ($('#pos_table tr[data-basement-event="true"]').length) {
                toastr.warning('There is already a basement event in this sale. Remove it first to change it.');
                return;
            }
            $modal.find('input:not([type=checkbox]), textarea').val('');
            $('#be_type').prop('selectedIndex', 0);
            $('#be_public').prop('checked', true).trigger('change');
            $('#be_photo_msg').text('');
            imageUrl = ''; priceEdited = false;
            resetConfirm();
            refreshPrice();
            $modal.modal('show');
        });
        $modal.on('shown.bs.modal', function () { $('#be_name').focus(); });
        $('#be_public').on('change', function () { $('#be_public_fields').toggle(this.checked); });
        $('#be_price').on('input', function () { priceEdited = true; });
        $('#be_start').on('change', function () {
            if (this.value && !$('#be_end').val()) {
                var m = (minutes(this.value) + 180) % 1440;
                $('#be_end').val(('0' + Math.floor(m / 60)).slice(-2) + ':' + ('0' + m % 60).slice(-2));
            }
        });
        $('#be_date, #be_start, #be_end').on('change', function () { resetConfirm(); refreshPrice(); });

        $('#be_photo').on('change', function () {
            imageUrl = '';
            if (!this.files || !this.files[0]) return;
            var fd = new FormData();
            fd.append('image', this.files[0]);
            fd.append('_token', csrf);
            uploading = true;
            $('#be_photo_msg').text('Uploading...');
            $.ajax({ method: 'POST', url: '/sells/pos/basement-event/photo', data: fd, processData: false, contentType: false, dataType: 'json' })
                .done(function (r) {
                    imageUrl = r.success ? r.url : '';
                    $('#be_photo_msg').text(r.success ? 'Uploaded.' : r.message);
                })
                .fail(function () { $('#be_photo_msg').text('The photo did not upload. You can add it later on the Events page.'); })
                .always(function () { uploading = false; });
        });

        $('#be_add').on('click', function () {
            var $btn = $(this);
            var isPublic = $('#be_public').is(':checked');
            var ev = {
                name: $.trim($('#be_name').val()),
                eventType: $('#be_type').val(),
                date: $('#be_date').val(),
                time: $('#be_start').val(),
                endTime: $('#be_end').val(),
                customerName: $.trim($('#be_customer').val()),
                customerPhone: $.trim($('#be_phone').val()),
                customerEmail: $.trim($('#be_email').val()),
                public: isPublic ? 1 : 0,
                description: isPublic ? $.trim($('#be_description').val()) : '',
                image: isPublic ? imageUrl : ''
            };
            var price = parseFloat($('#be_price').val());
            if (!ev.name || !ev.date || !ev.time || !ev.endTime || !ev.customerName || !ev.customerPhone) {
                return showMsg('Fill in the event name, date, times, and who is renting with a phone number.');
            }
            if (!(price > 0)) return showMsg('Enter a price.');
            if (uploading) return showMsg('Wait for the photo to finish uploading.');

            var slot = [ev.date, ev.time, ev.endTime].join('|');
            if (confirmedFor === slot) return addToCart(ev, price, $btn);
            $btn.prop('disabled', true).text('Checking the calendar...');
            $.ajax({ method: 'POST', url: '/sells/pos/basement-event/check', data: $.extend({ _token: csrf }, ev), dataType: 'json' })
                .done(function (r) {
                    $btn.prop('disabled', false).text('Add to sale');
                    if (!r.success) return showMsg(r.message);
                    if (r.taken) return showMsg(r.taken);
                    if (r.warning) {
                        confirmedFor = slot;
                        $btn.text('Book it anyway');
                        return showMsg(r.warning);
                    }
                    addToCart(ev, price, $btn);
                })
                .fail(function () {
                    $btn.prop('disabled', false).text('Add to sale');
                    showMsg('Could not check the calendar. Try again.');
                });
        });

        function addToCart(ev, price, $btn) {
            var d = ev.date.split('-');
            var label = 'Basement rental: ' + ev.name + ' (' + (+d[1]) + '/' + (+d[2]) + '/' + d[0].slice(2) + ', ' + clock(ev.time) + ' to ' + clock(ev.endTime) + ')';
            var cartWasEmpty = !$('#pos_table tbody tr.product_row').not('[data-plastic-bag="true"]').length;
            $btn.prop('disabled', true);
            $.ajax({
                method: 'POST',
                url: '/sells/pos/get_manual_product_rows',
                data: {
                    _token: csrf,
                    product_row: $('#pos_table tbody tr.product_row').length,
                    location_id: $('#location_id').val(),
                    products: [{ name: label, artist: '', price: price.toFixed(2), category_name: @json(\App\Services\BasementEvents::CATEGORY) }]
                },
                dataType: 'json'
            }).done(function (r) {
                if (!r || !r.success || !r.html_content) return showMsg((r && r.msg) || 'Could not add it to the sale.');
                var $row = $($.trim(r.html_content[0])).filter('tr');
                var prefix = ($row.find('[name^="products["]').attr('name') || '').match(/^products\[\d+\]/)[0];
                $row.attr({ 'data-basement-event': 'true', 'data-tax-exempt': 'true' });
                $('<input type="hidden">').attr('name', prefix + '[basement_event]').val(JSON.stringify(ev)).appendTo($row.find('td').first());
                $row.find('.quantity-up, .quantity-down').prop('disabled', true);
                $row.find('.pos_quantity').prop('readonly', true);
                var $bag = $('#pos_table tbody tr[data-plastic-bag="true"]').first();
                $bag.length ? $bag.before($row) : $('#pos_table tbody').append($row);
                if (cartWasEmpty) { // a rental on its own needs no bag
                    if ($('#bag-toggle-checkbox').length) $('#bag-toggle-checkbox').prop('checked', false).trigger('change');
                    else if ($('#add_plastic_bag').is(':checked')) $('#add_plastic_bag').prop('checked', false).trigger('change');
                }
                if (typeof pos_each_row === 'function') pos_each_row($row);
                if (typeof pos_total_row === 'function') pos_total_row();
                $modal.modal('hide');
                toastr.success('Basement event added. It is booked once the sale is paid.');
            }).fail(function () { showMsg('Could not add it to the sale. Try again.'); })
              .always(function () { $btn.prop('disabled', false); });
        }
    });
})(0);
</script>
