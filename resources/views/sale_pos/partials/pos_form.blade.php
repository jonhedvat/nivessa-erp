{{-- Layout per Jonathan 2026-04-20: Customer block + Sign Up Nivessa Bucks stacked
     on the left, RING UP / SCAN PRODUCT directly UNDER the customer (not beside it).
     Previously split col-md-5 / col-md-7 side-by-side; now single col stacking so the
     eye flows top-to-bottom: pick customer → (see their account) → ring up item. --}}
<div class="row">
	<div class="col-md-12 pos-customer-block">
		<style>
		.pos-customer-block .select2-container { width: 100% !important; min-width: 0; margin-bottom: 8px; }
		.pos-customer-select2-dropdown { min-width: 320px !important; }
		.pos-customer-block .select2-selection__rendered { white-space: normal !important; word-break: break-word; }
		/* Sarah 2026-04-22: "customer bar is confusing w the dropdown i want
		   it to be a simple box u type into not a dropdown". Style the
		   closed state so the field reads as a plain text input with a
		   placeholder, not as a fancy select widget with a pre-selected
		   "Walk-In Customer" value. The underlying <select> still holds the
		   walk-in id so the form submits correctly; we just swap the
		   visible text to the placeholder via templateSelection (see
		   pos.js) and strip the select-chrome styling here. */
		.pos-customer-block .select2-selection--single .select2-selection__rendered.is-walk-in-placeholder {
			color: #9ca3af !important; font-style: italic; font-weight: 400;
		}
		.pos-customer-block .select2-selection--single {
			background: #fff !important;
			border: 1px solid #d1d5db !important;
			border-radius: 6px !important;
			height: 42px !important;
			display: flex !important; align-items: center;
		}
		.pos-customer-block .select2-selection--single:hover {
			border-color: #9ca3af !important;
			cursor: text;
		}
		.pos-customer-block .select2-container--focus .select2-selection--single,
		.pos-customer-block .select2-container--open .select2-selection--single {
			border-color: #6366f1 !important;
			box-shadow: 0 0 0 2px rgba(99, 102, 241, 0.15) !important;
		}
		/* Sarah 2026-04-22: guarantee the AJAX search input inside the customer
		   dropdown is visible + full-width. Some themes collapse .select2-search
		   or style .select2-search__field too small, leaving the dropdown looking
		   like a dead placeholder row. */
		.pos-customer-select2-dropdown .select2-search {
			display: block !important;
			padding: 8px !important;
			background: #fff;
		}
		.pos-customer-select2-dropdown .select2-search__field {
			display: block !important;
			width: 100% !important;
			box-sizing: border-box !important;
			padding: 7px 10px !important;
			border: 1px solid #d1d5db !important;
			border-radius: 4px !important;
			font-size: 14px !important;
			outline: none !important;
		}
		.pos-customer-select2-dropdown .select2-search__field:focus {
			border-color: #6366f1 !important;
			box-shadow: 0 0 0 2px rgba(99, 102, 241, 0.15) !important;
		}
		/* Sarah 2026-04-22 (UX): "i just want it simple to type into 1 box
		   and list pops up" + "customer bar still has a dropdown". Strip
		   the select-y chrome entirely so the field reads as a plain
		   search input:
		   1. Hide the ▼ dropdown arrow always (no more "this is a select"
		      affordance — the field is a search box now).
		   2. When the dropdown is open, hide the currently-selected
		      walk-in text + the × clear so the search input takes over
		      the slot visually. One box, list pops up below.
		   3. Style the closed state so the walk-in display reads as a
		      placeholder-style hint, not a hard-selected value.
		   The underlying <select> still holds the walk-in value so the
		   form submits a contact_id as before. */
		.pos-customer-block .select2-selection__arrow {
			display: none !important;
		}
		.pos-customer-block .select2-selection--single {
			padding-right: 12px !important;
		}
		/* Sarah 2026-04-22 (one-box UX): the cashier should see exactly
		   ONE box — the search input. When the dropdown is open, collapse
		   the selection slot to zero (height 0 + no border/padding) so
		   the dropdown's search input becomes the only visible field.
		   The underlying <select> still holds the walk-in value so the
		   form submits correctly; closing the dropdown un-collapses the
		   slot and the walk-in display returns. */
		.pos-customer-block .select2-container--open .select2-selection--single {
			height: 0 !important;
			min-height: 0 !important;
			padding: 0 !important;
			border: 0 !important;
			overflow: hidden !important;
		}
		/* Dropdown sits flush in the slot the selection just vacated. */
		.pos-customer-select2-dropdown {
			margin-top: 0 !important;
			border-top: 1px solid #d1d5db !important;
		}
		.pos-customer-select2-dropdown .select2-search__field {
			border-color: #6366f1 !important;
			box-shadow: 0 0 0 2px rgba(99, 102, 241, 0.15) !important;
		}
		</style>
		<div class="form-group" style="max-width: 480px;">
			<label class="control-label">@lang('contact.customer')</label>
			<div class="input-group" style="margin-bottom: 4px;">
				<span class="input-group-addon">
					<i class="fa fa-user"></i>
				</span>
				<input type="hidden" id="default_customer_id"
				value="{{ $walk_in_customer['id'] ?? ''}}" >
				<input type="hidden" id="default_customer_name"
				value="{{ $walk_in_customer['name'] ?? ''}}" >
				<input type="hidden" id="default_customer_display_name"
				value="{{ $walk_in_display_name ?? $walk_in_customer['name'] ?? ''}}" >
				<input type="hidden" id="default_customer_balance"
				value="{{ $walk_in_customer['balance'] ?? ''}}" >
				<input type="hidden" id="default_customer_address"
				value="{{ $walk_in_customer['shipping_address'] ?? ''}}" >
				@if(!empty($walk_in_customer['price_calculation_type']) && $walk_in_customer['price_calculation_type'] == 'selling_price_group')
					<input type="hidden" id="default_selling_price_group"
				value="{{ $walk_in_customer['selling_price_group_id'] ?? ''}}" >
				@endif
				{!! Form::select('contact_id',
					[], null, ['class' => 'form-control mousetrap', 'id' => 'customer_id', 'placeholder' => 'Phone # (or name / email)…', 'style' => 'width: 100%;']) !!}
			</div>
			<div style="margin-top: 10px;">
				<button type="button" class="btn add_new_customer" data-name="" @if(!auth()->user()->can('customer.create')) disabled @endif title="Create a new Nivessa customer account">
					<i class="fa fa-star"></i>&nbsp; Sign up for a Nivessa account
				</button>
			</div>
			<small class="text-danger hide contact_due_text"><strong>Unpaid sale in ERP:</strong> <span></span> &mdash; possibly paid but not rung up. Not money the customer owes &mdash; don't charge them.</small>
		</div>
	</div>
	<div class="col-md-12">
		<!-- Customer Account Info Display -->
		<div id="customer_account_info" class="customer-account-info" style="display: none; margin-bottom: 10px; padding: 8px; background-color: #f8f9fa; border-radius: 4px; border: 1px solid #dee2e6;">
			<div class="row">
				<div class="col-xs-12 col-sm-8">
					<strong id="customer_account_name" style="color: #495057;"></strong>
				</div>
				<div class="col-xs-12 col-sm-4 text-right" style="margin-top: 4px;">
					<button type="button" class="btn btn-xs btn-default" id="clear_customer_btn" title="Clear selected account">
						<i class="fa fa-times-circle"></i> Clear Account
					</button>
					<button type="button" class="btn btn-xs btn-info" id="view_customer_details_btn">
						<i class="fa fa-info-circle"></i> View/Edit Account
					</button>
				</div>
			</div>
			<div class="row" style="margin-top: 5px;">
				<div class="col-xs-6 col-sm-6 col-md-3">
					<small>
						<strong>Credit:</strong>
						<span id="customer_account_balance" class="text-danger">$0.00</span>
						{{-- Inline "Use it" button — Sarah 2026-04-22: applying credit
						     belongs right next to the credit amount in the customer
						     snapshot, not buried down in the receipt card. Hidden
						     until balance > 0; clicks forward to #btn_use_store_credit
						     so application logic stays in one place. --}}
						<button type="button"
						        id="inline_use_store_credit_btn"
						        class="btn btn-xs btn-success"
						        style="display:none; margin-left:6px; padding:1px 8px; font-size:11px; font-weight:600;"
						        title="Apply this credit to the current sale">
							Use it
						</button>
					</small>
				</div>
				<div class="col-xs-6 col-sm-6 col-md-3">
					<small><strong>Gift Cards:</strong> <span id="customer_gift_card_balance" class="text-success">$0.00</span></small>
				</div>
				<div class="col-xs-6 col-sm-6 col-md-3">
					<small><strong>Lifetime:</strong> <span id="customer_lifetime_purchases">$0.00</span></small>
				</div>
				<div class="col-xs-6 col-sm-6 col-md-3">
					<small><strong>Points:</strong> <span id="customer_loyalty_points">0</span></small>
				</div>
			</div>
			<!-- Employee Discount Checkbox - Only shown for employee customers -->
			<div class="row" id="employee_discount_row" style="margin-top: 10px; display: none;">
				<div class="col-md-12">
					<div class="checkbox">
						<label>
							<input type="checkbox" id="apply_employee_discount" name="apply_employee_discount" value="1">
							<strong style="color: #f39c12;">Apply Employee Discount (20%)</strong>
							<span class="text-muted">(20% discount on all items)</span>
						</label>
					</div>
				</div>
			</div>
		</div>
		
		<div class="form-group">
			<style>
				/* Product search — dominant, standalone row */
				.pos-product-search-wrap { position: relative; display: flex; align-items: stretch; }
				.pos-product-search-label { display: block; font-size: 11px; text-transform: uppercase; letter-spacing: 1.2px; color: #1b6ca8; font-weight: 700; margin-bottom: 6px; }
				.pos-product-search-configbtn {
					flex: 0 0 auto;
					height: 56px; width: 52px;
					border: 2px solid #1b6ca8; border-right: none;
					background: #f0f7fc; color: #1b6ca8;
					border-radius: 8px 0 0 8px;
					display: inline-flex; align-items: center; justify-content: center;
					cursor: pointer; font-size: 18px;
				}
				.pos-product-search-configbtn:hover { background: #e1eef8; }
				.pos-product-search-wrap #search_product {
					flex: 1 1 auto;
					height: 56px;
					font-size: 22px;
					font-weight: 600;
					padding: 10px 16px;
					border: 2px solid #1b6ca8;
					border-radius: 0 8px 8px 0;
					box-shadow: 0 0 0 3px rgba(27, 108, 168, 0.12);
					background: #ffffff;
				}
				.pos-product-search-wrap #search_product:focus {
					border-color: #13507a;
					box-shadow: 0 0 0 4px rgba(27, 108, 168, 0.25);
					outline: none;
				}
				.pos-product-search-wrap #search_product::placeholder { color: #8a9ba8; font-weight: 500; }

				/* Format pill in the Ring Up dropdown — bold, color-coded by media type
				   (vinyl / CD / cassette / 8-track / video / other) so cashiers can scan
				   the list at a glance. Classes are applied in pos.js renderItem. */
				.pos-format-tag {
					display: inline-block;
					font-weight: 700;
					font-size: 12px;
					letter-spacing: 0.3px;
					padding: 1px 7px;
					margin-left: 6px;
					border-radius: 4px;
					vertical-align: 1px;
				}
				.pos-format-tag.pos-format-vinyl       { color: #6b21a8; background: #f3e8ff; border: 1px solid #d8b4fe; }
				.pos-format-tag.pos-format-cd          { color: #1e40af; background: #dbeafe; border: 1px solid #93c5fd; }
				.pos-format-tag.pos-format-cassette    { color: #92400e; background: #fef3c7; border: 1px solid #fcd34d; }
				.pos-format-tag.pos-format-eighttrack  { color: #7c2d12; background: #ffedd5; border: 1px solid #fdba74; }
				.pos-format-tag.pos-format-video       { color: #991b1b; background: #fee2e2; border: 1px solid #fca5a5; }
				.pos-format-tag.pos-format-other       { color: #374151; background: #e5e7eb; border: 1px solid #cbd5e1; }

				.pos-row-title { display: block; font-weight: 700; font-size: 15px; }
				.pos-row-artist { display: block; font-size: 14px; }
				.pos-row-title + .pos-format-tag, .pos-row-artist + .pos-format-tag, .pos-row-title + .pos-section-tag, .pos-row-artist + .pos-section-tag { margin-left: 0; }

				/* "Nivessa Stores Nearby" rows under this store's search results. */
				.pos-nearby-bar { position: sticky; top: 0; bottom: 0; z-index: 1; padding: 8px 10px; background: #1F1B16; color: #fff; font-weight: 700; font-size: 14px; cursor: pointer; }
				.pos-nearby-row { display: flex; gap: 10px; align-items: flex-start; padding: 6px 10px; border-bottom: 1px solid #E6DCCF; background: #FAF6EE; cursor: default; }
				.pos-nearby-store { flex: 0 0 96px; text-align: center; font-weight: 700; font-size: 13px; padding: 4px 0; border-radius: 4px; color: #fff; }
				.pos-nearby-hollywood { background: #b91c1c; }
				.pos-nearby-pico { background: #1d4ed8; }

				/* Sub-category / store-section tag (genre, e.g. Hip-Hop, Rock) so the
				   cashier can tell where in the store to find the item. */
				.pos-section-tag {
					display: inline-block;
					font-weight: 600;
					font-size: 12px;
					letter-spacing: 0.3px;
					padding: 1px 7px;
					margin-left: 6px;
					border-radius: 4px;
					vertical-align: 1px;
					color: #065f46;
					background: #d1fae5;
					border: 1px solid #6ee7b7;
				}

				/* Secondary action row — sits below search, not inside it */
				.pos-action-row { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
				.pos-action-row .btn { height: 40px; padding: 0 16px; font-weight: 600; font-size: 13px; border-radius: 8px; display: inline-flex; align-items: center; gap: 6px; }
				.pos-quick-preset {
					background: linear-gradient(135deg, #fef3c7, #fde68a);
					color: #78350f; border: 1px solid #f59e0b;
				}
				.pos-quick-preset:hover { background: linear-gradient(135deg, #fde68a, #fcd34d); color: #78350f; }
				.pos-quick-preset .preset-price { font-size: 11px; opacity: 0.75; font-weight: 700; margin-left: 2px; }
			</style>
			<label class="pos-product-search-label" for="search_product"><i class="fa fa-search"></i> Ring Up / Scan Product</label>
			<div class="pos-product-search-wrap">
				<button type="button" class="pos-product-search-configbtn" data-toggle="modal" data-target="#configure_search_modal" title="{{__('lang_v1.configure_product_search')}}"><i class="fas fa-search-plus"></i></button>
				{!! Form::text('search_product', null, ['class' => 'form-control', 'id' => 'search_product', 'placeholder' => 'Type product name, artist, or scan barcode…',
					'disabled' => is_null($default_location)? true : false,
					'autofocus' => is_null($default_location)? false : true,
				]) !!}
			</div>
			{{-- Sarah 10/14: ~187 duplicate listings were made at the register when a search missed. --}}
			<div style="font-size:12px;color:#6b7c8a;margin-top:4px;">Sealed: scan the barcode on the shrink wrap. Can't find it? Search the artist before making a New Product.</div>

			<div class="pos-action-row">
				@if(isset($pos_settings['enable_weighing_scale']) && $pos_settings['enable_weighing_scale'] == 1)
					<button type="button" class="btn btn-default" id="weighing_scale_btn" data-toggle="modal" data-target="#weighing_scale_modal" title="@lang('lang_v1.weighing_scale')"><i class="fa fa-digital-tachograph text-primary"></i> Scale</button>
				@endif
				<button type="button" class="btn btn-default pos_add_quick_product" data-href="{{action('ProductController@quickAdd')}}" data-container=".quick_add_product_modal" title="Quick add product"><i class="fa fa-plus-circle text-primary"></i> New Product</button>
				<button type="button" class="btn btn-default pos_add_manual_product" title="Item With No Barcode" data-href="/" data-container=".add_manual_product_modal"><i class="fa fa-pen"></i> Item With No Barcode</button>
				<a href="{{ route('buy-from-customer.create') }}" target="_blank" rel="noopener" class="btn btn-info" title="Open Buy from Customer Form in a new tab">
					<i class="fa fa-calculator"></i> Buy Calculator <i class="fa fa-external-link-alt" style="font-size: 11px; opacity: 0.7; margin-left: 4px;"></i>
				</a>
			</div>

			{{-- Sarah 2026-04-22: Channel selector replaces the single
				 "Mark as Whatnot" checkbox. Only In Store (default) and
				 Whatnot — Discogs/eBay come in via their own syncs, so
				 cashiers never tag those at the register. Hidden
				 #is_whatnot input is kept for backward compatibility with
				 filters / reports that still read it (TransactionUtil
				 also derives is_whatnot from channel server-side). --}}
			<div class="pos-sale-flag-row">
				<div class="pos-channel-picker" role="radiogroup" aria-label="Sales channel">
					@php
						$pos_channels = [
							'in_store'       => ['label' => 'In Store',       'icon' => 'fa-store'],
							'discogs'        => ['label' => 'Discogs',        'icon' => null],
							'whatnot'        => ['label' => 'Whatnot',        'icon' => null],
							'prepaid_pickup' => ['label' => 'Prepaid Pickup', 'icon' => 'fa-box'],
						];
					@endphp
					@foreach($pos_channels as $value => $meta)
						{{-- is-active rendered server-side so the default pill
						     is highlighted even if the sync script below
						     somehow doesn't run. --}}
						<label class="pos-channel-chip{{ $value === 'in_store' ? ' is-active' : '' }}" data-channel="{{ $value }}">
							<input type="radio" name="channel" value="{{ $value }}" {{ $value === 'in_store' ? 'checked' : '' }}>
							@if(!empty($meta['icon']))
								<i class="fa {{ $meta['icon'] }}"></i>
							@endif
							<span>{{ $meta['label'] }}</span>
						</label>
					@endforeach
					{{-- Website orders are never rung here: they come into the ERP
					     at checkout. This just opens Orders, where substitutes and
					     extra payments are done (Sarah, 2026-10-21, Apurva #100221). --}}
					<a href="{{ url('/website-orders') }}" target="_blank" rel="noopener" class="pos-web-link" title="Website orders aren't rung on the POS. Opens Orders: find the order, then Substitute or Add extra payment there.">
						<i class="fa fa-globe"></i><span>Website order</span>
					</a>
					{{-- Kept in sync by JS; legacy code reads this directly. --}}
					<input type="hidden" name="is_whatnot" id="is_whatnot" value="0">
				</div>
			</div>
			<style>
				.pos-sale-flag-row {
					margin: 10px 0 6px;
					display: flex; flex-direction: column; align-items: flex-end; gap: 4px;
					position: relative; z-index: 5;
				}
				.pos-channel-picker {
					display: inline-flex; align-items: center; gap: 6px;
					flex-wrap: wrap;
				}
				.pos-channel-chip {
					display: inline-flex; align-items: center; gap: 6px;
					padding: 5px 12px;
					background: #fff;
					border: 1px dashed #d1d5db;
					border-radius: 999px;
					font-size: 12px; font-weight: 500; color: #6b7280;
					cursor: pointer; user-select: none;
					margin: 0;
					transition: background 120ms ease, border-color 120ms ease, color 120ms ease;
				}
				.pos-channel-chip input[type="radio"] {
					position: absolute; opacity: 0; pointer-events: none;
				}
				.pos-channel-chip i { font-size: 11px; opacity: .7; }
				.pos-channel-chip:hover { border-color: #9ca3af; color: #374151; }
				/* Active styles per channel — each one clearly filled so the
				   cashier can see at a glance which channel this sale is tagged
				   as. In Store is the default; uses Nivessa-friendly dark green
				   so it reads as "confirmed / default" rather than "alert". */
				.pos-channel-chip.is-active[data-channel="in_store"] {
					background: #166534; border: 1px solid #14532d; color: #fff; font-weight: 700;
				}
				.pos-channel-chip.is-active[data-channel="whatnot"] {
					background: #fcd34d; border: 1px solid #d4a92a; color: #2b1e16; font-weight: 700;
				}
				.pos-channel-chip.is-active[data-channel="discogs"] {
					background: #16a34a; border: 1px solid #15803d; color: #fff; font-weight: 700;
				}
				/* Prepaid Pickup — paid ahead, collected in store. Blue so it
				   reads as distinct from the register-cash channels. */
				.pos-channel-chip.is-active[data-channel="prepaid_pickup"] {
					background: #2563eb; border: 1px solid #1d4ed8; color: #fff; font-weight: 700;
				}
				.pos-channel-chip.is-active i { opacity: 1; }
				.pos-web-link, .pos-web-link:hover, .pos-web-link:focus { display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px; background: #fff; border: 1px solid #bfdbfe; border-radius: 999px; font-size: 12px; font-weight: 600; color: #1e40af; text-decoration: none; }
				.pos-web-link i { font-size: 11px; }
			</style>
			<script>
				// Sarah 2026-04-22 (take 3): Root cause of "whatnot button isnt
				// working" — this script runs inside the content section,
				// which is yielded by app.blade.php BEFORE layouts/partials/
				// javascripts.blade.php loads jQuery. So `$` was undefined when
				// the IIFE executed, the whole block threw "ReferenceError: $
				// is not defined", and no click/change handlers ever got
				// bound. (Visible in Sarah's DevTools: 4x `$ is not defined`
				// at create:19xx + 32xx.) Poll for jQuery and run once it's
				// there — below-the-fold scripts bind as soon as vendor.js
				// finishes parsing.
				// NOTE: Do NOT write at-section / at-yield / at-extends anywhere
				// in this file (even inside JS comments) — Blade compiles those
				// directives regardless of their lexical context, and having an
				// at-section('content') inside create.blade.php's content yield
				// re-starts the section mid-render and breaks the whole page
				// layout. We hit that earlier today.
				(function waitForJq(attempts) {
					if (typeof window.jQuery === 'undefined') {
						if ((attempts || 0) > 300) return; // ~6s max
						return setTimeout(function () { waitForJq((attempts || 0) + 1); }, 20);
					}
					(function ($) {
						function syncChannelChips() {
							var $checked = $('.pos-channel-picker input[name="channel"]:checked');
							var val = $checked.val() || 'in_store';
							$('.pos-channel-chip').each(function () {
								$(this).toggleClass('is-active', $(this).data('channel') === val);
							});
							$('#is_whatnot').val(val === 'whatnot' ? 1 : 0);
							// Sarah 2026-08-06: Discogs/Whatnot are tax-exempt at
							// the register — recompute totals whenever the channel
							// changes so the on-screen order tax drops to 0 (and
							// comes back when switching to a taxed channel). The
							// zeroing itself lives in pos_order_tax() in pos.js.
							if (typeof pos_total_row === 'function') {
								pos_total_row();
							}
						}
						$(document).on('change', '.pos-channel-picker input[name="channel"]', syncChannelChips);

						// preventDefault + manual radio flip — browser's
						// label→radio default activation is unreliable when
						// the radio has pointer-events:none.
						$(document).on('click', '.pos-channel-chip', function (e) {
							e.preventDefault();
							var channel = $(this).data('channel');
							if (!channel) return;
							$('.pos-channel-picker input[type="radio"][name="channel"]').prop('checked', false);
							$(this).find('input[type="radio"][name="channel"]').prop('checked', true);
							syncChannelChips();
						});

						$(function () { syncChannelChips(); });
					})(window.jQuery);
				})();
			</script>

			{{-- Quick-add preset tiles: handlers live in pos_sidebar.blade.php behind
			     a wait-for-jQuery guard. Do not duplicate $(document).on(...) here —
			     this section runs before vendor.js and throws "$ is not defined". --}}
		</div>
	</div>
</div>
<div class="row">
	@if(!empty($pos_settings['show_invoice_layout']))
	<div class="col-md-4">
		<div class="form-group">
		{!! Form::select('invoice_layout_id', 
					$invoice_layouts, $default_location->invoice_layout_id, ['class' => 'form-control select2', 'placeholder' => __('lang_v1.select_invoice_layout'), 'id' => 'invoice_layout_id']) !!}
		</div>
	</div>
	@endif
	<input type="hidden" name="pay_term_number" id="pay_term_number" value="{{$walk_in_customer['pay_term_number'] ?? ''}}">
	<input type="hidden" name="pay_term_type" id="pay_term_type" value="{{$walk_in_customer['pay_term_type'] ?? ''}}">
	
	@if(!empty($commission_agent))
		@php
			$is_commission_agent_required = !empty($pos_settings['is_commission_agent_required']);
		@endphp
		<div class="col-md-4">
			<div class="form-group">
			{!! Form::select('commission_agent', 
						$commission_agent, null, ['class' => 'form-control select2', 'placeholder' => __('lang_v1.commission_agent'), 'id' => 'commission_agent', 'required' => $is_commission_agent_required]) !!}
			</div>
		</div>
	@endif
	@if(!empty($pos_settings['enable_transaction_date']))
		<div class="col-md-4 col-sm-6">
			<div class="form-group">
				<div class="input-group">
					<span class="input-group-addon">
						<i class="fa fa-calendar"></i>
					</span>
					{!! Form::text('transaction_date', $default_datetime, ['class' => 'form-control', 'readonly', 'required', 'id' => 'transaction_date']) !!}
				</div>
			</div>
		</div>
	@endif
	@if(config('constants.enable_sell_in_diff_currency') == true)
		<div class="col-md-4 col-sm-6">
			<div class="form-group">
				<div class="input-group">
					<span class="input-group-addon">
						<i class="fas fa-exchange-alt"></i>
					</span>
					{!! Form::text('exchange_rate', config('constants.currency_exchange_rate'), ['class' => 'form-control input-sm input_number', 'placeholder' => __('lang_v1.currency_exchange_rate'), 'id' => 'exchange_rate']) !!}
				</div>
			</div>
		</div>
	@endif
	@if(!empty($price_groups) && count($price_groups) > 1)
		<div class="col-md-4 col-sm-6">
			<div class="form-group">
				<div class="input-group">
					<span class="input-group-addon">
						<i class="fas fa-money-bill-alt"></i>
					</span>
					@php
						reset($price_groups);
						$selected_price_group = !empty($default_price_group_id) && array_key_exists($default_price_group_id, $price_groups) ? $default_price_group_id : null;
					@endphp
					{!! Form::hidden('hidden_price_group', key($price_groups), ['id' => 'hidden_price_group']) !!}
					{!! Form::select('price_group', $price_groups, $selected_price_group, ['class' => 'form-control select2', 'id' => 'price_group']) !!}
					<span class="input-group-addon">
						@show_tooltip(__('lang_v1.price_group_help_text'))
					</span> 
				</div>
			</div>
		</div>
	@else
		@php
			reset($price_groups);
		@endphp
		{!! Form::hidden('price_group', key($price_groups), ['id' => 'price_group']) !!}
	@endif
	@if(!empty($default_price_group_id))
		{!! Form::hidden('default_price_group', $default_price_group_id, ['id' => 'default_price_group']) !!}
	@endif

	@if(in_array('types_of_service', $enabled_modules) && !empty($types_of_service))
		<div class="col-md-4 col-sm-6">
			<div class="form-group">
				<div class="input-group">
					<span class="input-group-addon">
						<i class="fa fa-external-link-square-alt text-primary service_modal_btn"></i>
					</span>
					{!! Form::select('types_of_service_id', $types_of_service, null, ['class' => 'form-control', 'id' => 'types_of_service_id', 'style' => 'width: 100%;', 'placeholder' => __('lang_v1.select_types_of_service')]) !!}

					{!! Form::hidden('types_of_service_price_group', null, ['id' => 'types_of_service_price_group']) !!}

					<span class="input-group-addon">
						@show_tooltip(__('lang_v1.types_of_service_help'))
					</span> 
				</div>
				<small><p class="help-block hide" id="price_group_text">@lang('lang_v1.price_group'): <span></span></p></small>
			</div>
		</div>
		<div class="modal fade types_of_service_modal" tabindex="-1" role="dialog" aria-labelledby="gridSystemModalLabel"></div>
	@endif

	@if(!empty($pos_settings['show_invoice_scheme']))
		<div class="col-md-4 col-sm-6">
			<div class="form-group">
				{!! Form::select('invoice_scheme_id', $invoice_schemes, $default_invoice_schemes->id, ['class' => 'form-control', 'placeholder' => __('lang_v1.select_invoice_scheme')]) !!}
			</div>
		</div>
	@endif
	@if(in_array('subscription', $enabled_modules))
		<div class="col-md-4 col-sm-6">
			<label>
              {!! Form::checkbox('is_recurring', 1, false, ['class' => 'input-icheck', 'id' => 'is_recurring']) !!} @lang('lang_v1.subscribe')?
            </label><button type="button" data-toggle="modal" data-target="#recurringInvoiceModal" class="btn btn-link"><i class="fa fa-external-link-square-alt"></i></button>@show_tooltip(__('lang_v1.recurring_invoice_help'))
		</div>
	@endif
	<!-- Call restaurant module if defined -->
    @if(in_array('tables' ,$enabled_modules) || in_array('service_staff' ,$enabled_modules))
    	<div class="clearfix"></div>
    	<span id="restaurant_module_span">
      		<div class="col-md-3"></div>
    	</span>
    @endif
    
</div>
<!-- include module fields -->
@if(!empty($pos_module_data))
    @foreach($pos_module_data as $key => $value)
        @if(!empty($value['view_path']))
            @includeIf($value['view_path'], ['view_data' => $value['view_data']])
        @endif
    @endforeach
@endif
<div class="row">
	<div class="col-sm-12 pos_product_div">
		<input type="hidden" name="sell_price_tax" id="sell_price_tax" value="{{$business_details->sell_price_tax}}">

		<!-- Keeps count of product rows -->
		<input type="hidden" id="product_row_count" 
			value="0">
		@php
			$hide_tax = '';
			if( session()->get('business.enable_inline_tax') == 0){
				$hide_tax = 'hide';
			}
		@endphp
		<table class="table table-condensed table-bordered table-striped table-responsive" id="pos_table">
			<thead>
				<tr>
					<th class="tex-center @if(!empty($pos_settings['inline_service_staff'])) col-md-3 @else col-md-4 @endif">
						@lang('sale.product') @show_tooltip(__('lang_v1.tooltip_sell_product_column'))
					</th>
					<th class="text-center col-md-3">
						@lang('sale.qty')
					</th>
					@if(!empty($pos_settings['inline_service_staff']))
						<th class="text-center col-md-2">
							@lang('restaurant.service_staff')
						</th>
					@endif
					<th class="text-center col-md-2 {{$hide_tax}}">
						@lang('lang_v1.purchase_price')
					</th>
					{{-- Show the unit-price column whenever the cashier has
						 edit-price permission, even when inline tax is off.
						 That's the field they need to fix when the sticker
						 disagrees with the ERP. --}}
					<th class="text-center col-md-2 @if(!auth()->user()->can('edit_product_price_from_pos_screen')) {{$hide_tax}} @endif">
						@lang('sale.price_inc_tax')
					</th>
					<th class="text-center col-md-2">
						@lang('sale.subtotal')
					</th>
					<th class="text-center" title="Remove item"><i class="fas fa-times" aria-hidden="true"></i></th>
				</tr>
			</thead>
			<tbody></tbody>
		</table>
		{{-- Friendly empty-cart state — shown whenever #pos_table tbody has zero rows.
			 Toggled by a small MutationObserver at the end of this partial. --}}
		<div id="pos_cart_empty_state" style="text-align:center; padding:40px 20px; color:#9ca3af; background:#fafbfc; border:2px dashed #e5e7eb; border-radius:12px; margin:0 0 8px 0;">
			<i class="fa fa-cart-plus" style="font-size:40px; color:#cbd5e1; display:block; margin-bottom:10px;"></i>
			<div style="font-size:15px; font-weight:600; color:#6b7280;">Scan a barcode, search a product, or tap a quick-add tile to start ringing up.</div>
		</div>
		<script>
		(function(){
			var tbody = document.querySelector('#pos_table tbody');
			var empty = document.getElementById('pos_cart_empty_state');
			if (!tbody || !empty) return;
			// Bag Fee row (data-plastic-bag="true") doesn't count — cart is still "empty"
			// from the cashier's point of view when the only row is the auto bag fee.
			function realRowCount() {
				return tbody.querySelectorAll('tr:not([data-plastic-bag="true"])').length;
			}
			function toggle() { empty.style.display = realRowCount() === 0 ? '' : 'none'; }
			toggle();
			new MutationObserver(toggle).observe(tbody, { childList: true });
		})();
		</script>
	</div>
</div>

@include('sale_pos.partials.price_override_modal')
@include('sale_pos.partials.quick_receive_modal')