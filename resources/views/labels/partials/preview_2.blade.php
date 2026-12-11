@php
	// Embed the Nivessa logo inline (base64) for the 2x2 label, same as the
	// barcode image, so it renders reliably in the print view regardless of
	// asset-URL resolution. Computed once per page render.
	$is_nivessa_2x2_page = (abs(($barcode_details->width * 1) - 2) < 0.01 && abs(($barcode_details->height * 1) - 2) < 0.01);
	$nivessa_logo_b64 = '';
	if ($is_nivessa_2x2_page) {
		$logo_path = public_path('img/nivessa-logo.png');
		if (is_file($logo_path)) {
			$nivessa_logo_b64 = base64_encode(file_get_contents($logo_path));
		}
	}
@endphp
<table align="center" style="border-spacing: {{$barcode_details->col_distance * 1}}in {{$barcode_details->row_distance * 1}}in; overflow: hidden !important;">
@foreach($page_products as $page_product)

	@if($loop->index % $barcode_details->stickers_in_one_row == 0)
		<!-- create a new row -->
		<tr>
		<!-- <columns column-count="{{$barcode_details->stickers_in_one_row}}" column-gap="{{$barcode_details->col_distance*1}}"> -->
	@endif
		<td align="center" valign="center">
			@php $is_nivessa_2x2 = (abs(($barcode_details->width * 1) - 2) < 0.01 && abs(($barcode_details->height * 1) - 2) < 0.01); @endphp
			@if($is_nivessa_2x2)
			{{-- Nivessa 2"x2" large-barcode layout --}}
			<div class="nv-label" style="overflow: hidden !important; width: {{$barcode_details->width * 1}}in; height: {{$barcode_details->height * 1}}in; display: flex; flex-direction: column; align-items: center; justify-content: space-between; padding: 0.02in; box-sizing: border-box; text-align: center;">

				{{-- Nivessa logo --}}
				@if(!empty($nivessa_logo_b64))<img src="data:image/png;base64,{{ $nivessa_logo_b64 }}" style="height: 0.3in; width: auto; display: block; margin: 0 auto; flex-shrink: 0;">@endif

				{{-- Optional text fields (kept compact so the barcode dominates). Title + artist WRAP
				     instead of being one-line: a long one-line title made shrink-to-fit shrink the whole
				     label to fit it, leaving a big empty middle. --}}
				<div style="line-height: 1.05;">
					@if(!empty($print['name']))
						<span style="display: block !important; font-weight: bold; font-size: {{ max((int)($print['name_size'] ?? 10) + 5, 16) }}px; white-space: normal; overflow-wrap: anywhere; max-width: 100%;">{{$page_product->product_actual_name}}</span>
						@endif
						@if(!empty($page_product->artist))
							<span style="display: block !important; font-size: {{ max((int)($print['name_size'] ?? 10) + 4, 15) }}px; white-space: normal; overflow-wrap: anywhere; max-width: 100%;">{{$page_product->artist}}</span>
						@endif
						@if(!empty($page_product->sub_category))
							<span style="display: block !important; font-weight: bold; font-size: 12px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 100%;">{{ $page_product->sub_category }}</span>
					@endif

					@if(!empty($page_product->file_under))
						<span class="nv-pri" style="display: block !important; font-size: 12px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 100%;">File under: <b>{{ $page_product->file_under }}</b></span>
					@endif
					@if(!empty($print['variations']) && $page_product->is_dummy != 1)
						<span style="display: block !important; font-size: {{$print['variations_size']}}px;">{{$page_product->product_variation_name}}:<b>{{$page_product->variation_name}}</b></span>
					@endif

					@if(!empty($print['price']))
						<span style="display: block !important; font-weight: bold; font-size: {{ max((int)($print['price_size'] ?? 17), 24) }}px; line-height: 1.1;">
							<b>{{session('currency')['symbol'] ?? ''}}@if($print['price_type'] == 'inclusive'){{@num_format($page_product->sell_price_inc_tax)}}@else{{@num_format($page_product->default_sell_price)}}@endif</b>
							@if(!empty($page_product->purchase_date) && array_key_exists('purchase_date', $print ?? []))
								<span style="font-size: {{ (int) ($print['purchase_date_size'] ?? 12) }}px;">&nbsp;<b>{{ $page_product->purchase_date }}</b></span>
							@endif
						</span>
					@elseif(!empty($page_product->purchase_date) && array_key_exists('purchase_date', $print ?? []))
						<span style="display: block !important; font-size: {{$print['purchase_date_size'] ?? 12}}px;"><b>{{ $page_product->purchase_date }}</b></span>
					@endif
					@if(!empty($page_product->condition_label))
						<span style="display: block !important; font-weight: bold; font-size: {{ max((int)($print['name_size'] ?? 10) + 3, 14) }}px; white-space: nowrap; overflow: hidden; max-width: 100%;">{{ $page_product->condition_label }}</span>
					@endif
					{{-- DISCOGS + Kallax # (mass add Discogs checkbox, Sarah 2026-12-11) --}}
					@if(!empty($page_product->discogs_kallax))
						<span class="nv-pri" style="display: block !important; font-weight: 800; font-size: {{ max((int)($print['name_size'] ?? 10) + 4, 15) }}px; white-space: nowrap; overflow: hidden; max-width: 100%;">DISCOGS &middot; {{ $page_product->discogs_kallax }}</span>
					@endif
				</div>

				{{-- Large barcode fills the remaining width --}}
				<div style="width: 100%; flex: 1 0 auto; display: flex; flex-direction: column; justify-content: flex-end; align-items: center;">
					<img style="max-width: 96% !important; height: 0.45in !important; width: auto; display: block;" src="data:image/png;base64,{{DNS1D::getBarcodePNG($page_product->sub_sku, $page_product->barcode_type, 1, 30, array(0, 0, 0), false)}}">
					<span class="nv-keep" style="font-size: 13px !important; letter-spacing: 1px; flex-shrink: 0;">{{ $page_product->sub_sku }}</span>
				</div>
			</div>
			@else
			@php
				// 2"x1" detection + a text downscale so the barcode can dominate the label.
				$is_2x1 = (abs(($barcode_details->width * 1) - 2) < 0.01 && abs(($barcode_details->height * 1) - 1) < 0.01);
				$txt = 1;
			@endphp
			<div class="nv-label" style="overflow: hidden !important;display: flex; flex-wrap: wrap;align-content: {{ $is_2x1 ? 'flex-start; padding-top: 0.01in; box-sizing: border-box; line-height: 1.05;' : 'center;' }}width: {{$barcode_details->width * 1}}in; height: {{$barcode_details->height * 1}}in; justify-content: center;">


				<div style="@if($is_2x1) width:{{ $barcode_details->width * 1 }}in; text-align:center; @endif">

					{{-- Business Name --}}
					@if(!empty($print['business_name']))
						<b style="display: block !important; font-size: {{ round($print['business_name_size']*$txt) }}px">{{$business_name}}</b>
					@endif

					{{-- Product Name --}}
					@if(!empty($print['name']))
						<span style="display: block !important; font-size: {{ round($print['name_size']*$txt) }}px">
							{{$page_product->product_actual_name}}

							@if(!empty($print['lot_number']) && !empty($page_product->lot_number))
								<span style="font-size: {{12*$factor}}px">
									 ({{$page_product->lot_number}})
								</span>
							@endif
						</span>
					@endif

					{{-- Variation --}}
					@if(!empty($print['variations']) && $page_product->is_dummy != 1)
						<span style="display: block !important; font-size: {{ round($print['variations_size']*$txt) }}px">
							{{$page_product->product_variation_name}}:<b>{{$page_product->variation_name}}</b>
						</span>
					@endif
					
					{{-- Genre = the subcategory only. No subcategory -> no Genre line (a category name like "Vinyl - Sealed" is not a genre). --}}
					@if(!empty($page_product->sub_category))
						<span style="display: block !important; font-size: {{ round($print['name_size']*$txt) }}px">
							Genre: <b>{{ $page_product->sub_category }}</b>
						</span>
					@endif
					@if(!empty($page_product->file_under))
							<span class="nv-pri" style="display: block !important; font-size: {{ round($print['name_size']*$txt) }}px; line-height: 1.1; white-space: nowrap;">File under: <b>{{ $page_product->file_under }}</b></span>
					@endif

					{{-- Artist (skipped when File under already names the same artist: the extra line just made every line smaller) --}}
					@if(!empty($page_product->artist) && strtolower(preg_replace('/[^a-z0-9]/i', '', $page_product->artist)) !== strtolower(preg_replace('/[^a-z0-9]/i', '', (string) ($page_product->file_under ?? ''))))
						<span style="display: block !important; font-size: {{ round($print['name_size']*$txt) }}px">
							Artist:<b>{{ $page_product->artist }}</b>
						</span>
					@endif

				@if(!empty($page_product->condition_label))
					<span style="display: block !important; font-size: {{ round(($print['name_size'] ?? 12)*$txt) }}px; font-weight: bold;">{{ $page_product->condition_label }}</span>
				@endif
				{{-- DISCOGS + Kallax # (mass add Discogs checkbox, Sarah 2026-12-11) --}}
				@if(!empty($page_product->discogs_kallax))
					<span class="nv-pri" style="display: block !important; font-size: {{ round((($print['name_size'] ?? 12) + 2)*$txt) }}px; font-weight: 800; white-space: nowrap;">DISCOGS &middot; {{ $page_product->discogs_kallax }}</span>
				@endif

				{{-- Price + purchase date on one line (no "Price" label) --}}
					@if(!empty($print['price']))
					<span style="font-size: {{ round($print['price_size']*$txt) }}px;">
						<b>{{session('currency')['symbol'] ?? ''}}
						@if($print['price_type'] == 'inclusive')
							{{@num_format($page_product->sell_price_inc_tax)}}
						@else
							{{@num_format($page_product->default_sell_price)}}
						@endif</b>
						@if(!empty($page_product->purchase_date) && array_key_exists('purchase_date', $print ?? []))
							<span style="font-size: {{ (int) ($print['purchase_date_size'] ?? 12) }}px;">&nbsp;<b>{{ $page_product->purchase_date }}</b></span>
						@endif
					</span>
					@elseif(!empty($page_product->purchase_date) && array_key_exists('purchase_date', $print ?? []))
					<span style="font-size: {{$print['purchase_date_size'] ?? 12}}px;"><b>{{ $page_product->purchase_date }}</b></span>
					@endif
					@if(!empty($print['exp_date']) && !empty($page_product->exp_date))
						<br>
						<span style="font-size: {{$print['exp_date_size']}}px">
							<b>@lang('product.exp_date'):</b>
							{{$page_product->exp_date}}
						</span>
						@if($barcode_details->is_continuous)
						<br>
						@endif
					@endif

					@if(!empty($print['packing_date']) && !empty($page_product->packing_date))
						<span style="font-size: {{$print['packing_date_size']}}px">
							<b>@lang('lang_v1.packing_date'):</b>
							{{$page_product->packing_date}}
						</span>
					@endif
					{!! $is_2x1 ? '' : '<br>' !!}

					{{-- Barcode --}}
					@php
						// 2"x1" labels: render the barcode at a higher NATIVE resolution so
						// the bars stay crisp at print size (CSS only constrains, never upscales).
						// Symbology (barcode_type) is unchanged — only widthFactor/native height
						// are raised. All other label sizes keep the standard (1,30) call.
						$barcode_height_in   = $is_2x1 ? ($barcode_details->height * 0.42) : ($barcode_details->height * 0.24);
						$barcode_width_factor   = $is_2x1 ? 2  : 1;
						$barcode_native_height  = $is_2x1 ? 60 : 30;
						// 2"x1": size the bar image in ABSOLUTE inches (not %), because the
						// flex container collapses percentage widths down to the text width.
						// Width = label width minus a ~0.12in quiet zone (white space) each side.
						$barcode_width_in = ($barcode_details->width * 1) - 0.24;
						$barcode_css = $is_2x1
							? 'display:block; width:'.$barcode_width_in.'in !important; min-width:'.$barcode_width_in.'in !important; max-width:'.$barcode_width_in.'in !important; height:'.$barcode_height_in.'in !important; margin:0.01in auto 0; background:#fff;'
							: 'display:block; max-width:90% !important; height:'.$barcode_height_in.'in !important;';
					@endphp
					<img style="{{ $barcode_css }}" src="data:image/png;base64,{{DNS1D::getBarcodePNG($page_product->sub_sku, $page_product->barcode_type, $barcode_width_factor, $barcode_native_height, array(0, 0, 0), false)}}">
					<span class="nv-keep" style="font-size: {{ $is_2x1 ? 9 : 10 }}px !important">
						{{ $page_product->sub_sku }}
					</span>
				</div>
			</div>
			@endif

		</td>

	@if($loop->iteration % $barcode_details->stickers_in_one_row == 0)
		</tr>
	@endif
@endforeach
</table>

<style type="text/css">

@if(!empty($is_nivessa_2x2_page))
	table{ border-spacing: 0 !important; border-collapse: collapse !important; }
	td{ border: none !important; padding: 0 !important; }
@else
	td{
		border: 1px dotted lightgray;
	}
@endif
	@media print{

		/* Keep the dotted sticker outline on-screen only; never print it. */
		td{
			border: none !important;
		}

		table{
			page-break-after: always;
		}

		
		@page {
		size: {{$paper_width}}in {{$paper_height}}in;

		/*width: {{$barcode_details->paper_width}}in !important;*/
		/*height:@if($barcode_details->paper_height != 0){{$barcode_details->paper_height}}in !important @else auto @endif;*/
		margin-top: {{$margin_top}}in !important;
		margin-bottom: {{$margin_top}}in !important;
		margin-left: {{$margin_left}}in !important;
		margin-right: {{$margin_left}}in !important;
	}
	}
</style>

<script>
/* Shrink-to-fit: no text is ever cut off a 2"x1" / 2"x2" label (Sarah 11/23).
   Per label, shrink the barcode height first
   (to 80%), then text, then barcode again (to 55%, still scans), then the text again, until nothing pokes outside the label and no
   one-line field is ellipsised. The SKU under the barcode keeps its size. */
(function () {
  if (window.__nvFitDone) return;
  window.__nvFitDone = true;
  function overflows(label) {
    var box = label.getBoundingClientRect();
    var els = label.querySelectorAll('*');
    for (var i = 0; i < els.length; i++) {
      var el = els[i];
      if (!el.offsetParent && el.tagName !== 'IMG') continue;
      var r = el.getBoundingClientRect();
      if (r.width === 0 && r.height === 0) continue;
      if (r.bottom > box.bottom + 0.5 || r.top < box.top - 0.5 || r.right > box.right + 0.5 || r.left < box.left - 0.5) return true;
      if (el.tagName === 'SPAN' && el.scrollWidth > el.clientWidth + 1 && getComputedStyle(el).whiteSpace === 'nowrap') return true;
    }
    // Text must never sit on top of the barcode/logo (long wrapped titles used to
    // push the price + condition lines under the barcode, 11/27).
    var imgs = label.querySelectorAll('img');
    var texts = label.querySelectorAll('span, b');
    for (var j = 0; j < imgs.length; j++) {
      var ir = imgs[j].getBoundingClientRect();
      if (!ir.height) continue;
      for (var k = 0; k < texts.length; k++) {
        if (texts[k].classList.contains('nv-keep')) continue;
        var tr = texts[k].getBoundingClientRect();
        if (!tr.height) continue;
        if (tr.bottom > ir.top + 0.5 && tr.top < ir.bottom - 0.5 && tr.right > ir.left + 0.5 && tr.left < ir.right - 0.5) return true;
      }
    }
    return false;
  }
  function fit(label) {
    var texts = Array.prototype.filter.call(label.querySelectorAll('span, b'), function (el) {
      return !el.classList.contains('nv-keep');
    }).map(function (el) {
      return { el: el, px: parseFloat(getComputedStyle(el).fontSize) || 10, pri: !!el.closest('.nv-pri') };
    });
    var imgs = Array.prototype.map.call(label.querySelectorAll('img'), function (el) {
      return { el: el, h: el.getBoundingClientRect().height };
    });
    // t = all text (File under included, so it can't stay huge while the title and
    // price shrink to unreadable, 11/29), b = barcode height
    var t = 1, p = 1, b = 1;
    function apply() {
      texts.forEach(function (x) { x.el.style.setProperty('font-size', (x.px * (x.pri ? p : t)).toFixed(2) + 'px', 'important'); });
      imgs.forEach(function (x) { if (x.h) x.el.style.setProperty('height', (x.h * b).toFixed(2) + 'px', 'important'); });
    }
    var guard = 0;
    while (overflows(label) && guard++ < 60) {
      if (b > 0.8) b -= 0.05;
      else if (t > 0.6) t -= 0.05;
      else if (b > 0.55) b -= 0.05;
      else if (t > 0.25) t -= 0.03;
      else break;
      p = t;
      apply();
    }
  }
  function run() { Array.prototype.forEach.call(document.querySelectorAll('.nv-label'), fit); }
  if (document.readyState === 'complete') run(); else window.addEventListener('load', run);
})();
</script>
