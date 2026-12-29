{{-- ===========================================================
     Close Register modal — redesigned 2026-04-20 per Sarah's ask.

     Goals:
       1. What the cashier has to type ("closing balance") is HERO at
          the top of the modal, not buried below a 20-row breakdown.
       2. "Total cheques" field removed — Nivessa doesn't take cheques.
          Still send total_cheques=0 as a hidden input so the backend
          (which does $request->only([..., 'total_cheques', ...])) gets
          a value and the DB column stays consistent.
       3. Reference data (payment breakdown + product detail) is still
          there but collapsed below the action, so the primary flow is
          instantly obvious: count the cash, type it, hit Close.
       4. Styling inherits from body.pos-v2 (Inter Tight, cream surface,
          pastel-yellow accent) since the modal is rendered inside the
          POS page. No separate font imports needed.
     ============================================================ --}}

<style>
	.cr-v2 {
		font-family: "Inter Tight", system-ui, sans-serif;
		color: #1F1B16;
	}
	.cr-v2 .modal-header {
		background: #1F1B16; color: #FAF6EE; border: none;
		padding: 16px 20px; border-radius: 10px 10px 0 0;
	}
	.cr-v2 .modal-header .modal-title {
		font-size: 18px; font-weight: 800; letter-spacing: .02em;
	}
	.cr-v2 .modal-header .cr-shift {
		font-size: 12px; font-weight: 400; opacity: .75; margin-top: 2px; display: block;
	}
	.cr-v2 .modal-header .close {
		color: #FAF6EE; opacity: .7; text-shadow: none; font-size: 22px;
	}
	.cr-v2 .modal-header .close:hover { opacity: 1; }

	.cr-v2 .modal-body { padding: 22px 24px; background: #FAF6EE; }
	.cr-v2 .modal-footer { background: #FAF6EE; border-top: 1px solid #ECE3CF; padding: 14px 22px; border-radius: 0 0 10px 10px; }

	/* Hero block — the closing-cash input dominates the modal. */
	.cr-hero {
		background: #FFF2B3; border: 2px solid #E8CF68; border-radius: 14px;
		padding: 22px 24px 20px; position: relative;
		box-shadow: 0 0 0 4px rgba(232, 207, 104, .25), 0 4px 10px rgba(0,0,0,.06);
	}
	.cr-hero::before {
		content: "STEP 1 · COUNT THE DRAWER";
		position: absolute; top: -10px; left: 16px;
		background: #1F1B16; color: #FFF2B3;
		font-size: 10px; font-weight: 800;
		letter-spacing: .16em; padding: 4px 12px; border-radius: 999px;
	}
	.cr-hero-label {
		font-size: 14px; font-weight: 700; color: #5A4410;
		margin-bottom: 4px; letter-spacing: .01em;
	}
	.cr-hero-hint {
		font-size: 12px; color: #5A4410; opacity: .75;
		margin-bottom: 14px;
	}
	.cr-hero-inputwrap {
		display: flex; align-items: center; gap: 12px;
		background: #fff; border: 2px solid #E8CF68; border-radius: 12px;
		padding: 10px 16px;
	}
	.cr-hero-currency {
		font-size: 32px; font-weight: 800; color: #5A4410; line-height: 1;
	}
	.cr-hero-input {
		flex: 1; border: none; outline: none; background: transparent;
		font-family: inherit; font-size: 36px; font-weight: 800;
		color: #1F1B16; padding: 0; letter-spacing: -.02em;
		font-variant-numeric: tabular-nums;
	}
	.cr-hero-input::placeholder { color: #c9b670; }

	/* Denomination grid — one row per bill: "$100 × [count] = $subtotal".
	   Mirrors the opening count on the duty picker. */
	.cr-denom-grid {
		display: flex; flex-direction: column; gap: 8px;
	}
	.cr-denom-row {
		display: grid;
		grid-template-columns: 56px 16px 1fr 16px 104px;
		align-items: center; gap: 10px;
	}
	.cr-denom-face {
		font-weight: 800; font-size: 17px; color: #5A4410; text-align: right;
	}
	.cr-denom-op {
		color: #5A4410; opacity: .6; font-size: 14px; text-align: center;
	}
	.cr-denom-count {
		height: 46px; width: 100%; min-width: 0;
		border: 2px solid #E8CF68; border-radius: 10px; outline: none;
		padding: 0 12px; font-family: inherit; font-size: 20px; font-weight: 700;
		color: #1F1B16; background: #fff; text-align: center;
		font-variant-numeric: tabular-nums;
	}
	.cr-denom-count:focus { box-shadow: 0 0 0 3px rgba(232,207,104,.4); }
	.cr-denom-sub {
		font-weight: 700; font-size: 16px; color: #5A4410; text-align: right;
		font-variant-numeric: tabular-nums;
	}
	.cr-denom-total-row {
		display: flex; align-items: center; justify-content: space-between;
		margin-top: 12px; padding-top: 12px;
		border-top: 2px dashed #E8CF68;
	}
	.cr-denom-total-label {
		font-weight: 700; font-size: 15px; color: #5A4410;
	}
	.cr-denom-total {
		font-weight: 800; font-size: 30px; color: #1F1B16;
		font-variant-numeric: tabular-nums; letter-spacing: -.02em;
	}

	/* Secondary: card slips (kept, smaller). */
	.cr-card-slips {
		margin-top: 18px; display: flex; align-items: center; gap: 14px;
	}
	.cr-card-slips label {
		font-size: 13px; font-weight: 600; color: #5A5045; margin: 0;
	}
	.cr-card-slips input {
		width: 100px; padding: 8px 12px;
		border: 1px solid #DFD2B3; border-radius: 8px;
		font-family: inherit; font-size: 15px; font-weight: 600;
		background: #fff;
	}
	.cr-card-slips .cr-sub {
		font-size: 11px; color: #8E8273;
	}

	/* Optional closing note */
	.cr-note {
		margin-top: 18px;
	}
	.cr-note label {
		font-size: 12px; font-weight: 600; color: #5A5045;
		letter-spacing: .04em; text-transform: uppercase;
	}
	.cr-note textarea {
		width: 100%; padding: 10px 12px;
		border: 1px solid #DFD2B3; border-radius: 8px;
		font-family: inherit; font-size: 13px; background: #fff;
		min-height: 60px;
	}

	/* Collapsible reference block — payment breakdown + products --*/
	.cr-ref {
		margin-top: 22px; border-top: 1px dashed #DFD2B3; padding-top: 16px;
	}
	.cr-ref-toggle {
		background: none; border: none; padding: 4px 0;
		font-family: inherit; font-size: 13px; font-weight: 600;
		color: #5A5045; cursor: pointer;
		display: flex; align-items: center; gap: 6px;
	}
	.cr-ref-toggle::before {
		content: "▸"; font-size: 12px; transition: transform .15s;
	}
	.cr-ref-open .cr-ref-toggle::before {
		transform: rotate(90deg);
	}
	.cr-ref-body { display: none; margin-top: 12px; font-size: 12px; }
	.cr-ref-open .cr-ref-body { display: block; }
	.cr-ref-body table {
		background: #fff; border-radius: 8px; overflow: hidden;
		border: 1px solid #ECE3CF;
	}
	.cr-ref-body .box-header { display: none; }
	.cr-ref-body .box { box-shadow: none; border: none; margin: 0; }

	/* Submit button — big, obvious, dark. */
	.cr-v2 .cr-submit {
		padding: 12px 22px; background: #1F1B16; color: #FAF6EE;
		border: none; border-radius: 10px;
		font-family: inherit; font-size: 15px; font-weight: 700;
		letter-spacing: .02em; cursor: pointer;
		display: inline-flex; align-items: center; gap: 8px;
	}
	.cr-v2 .cr-submit:hover { background: #3a2e22; }
	.cr-v2 .cr-cancel {
		padding: 12px 18px; background: transparent; color: #8E8273;
		border: 1px solid #DFD2B3; border-radius: 10px;
		font-family: inherit; font-size: 14px; font-weight: 600; cursor: pointer;
	}
	.cr-v2 .cr-cancel:hover { color: #1F1B16; border-color: #8E8273; }

	/* Over-$500 safe alert (Sarah 2026-05-07): if the closing count is
	   over $500, nudge the cashier to move the excess (rounded down to
	   nearest $100) into the safe. Big amount + explicit "count what
	   you're putting in" + post-it instruction, because people often
	   drop the wrong amount in the safe. Soft warning — does not block
	   submit. */
	.cr-safe-alert {
		display: none;
		margin-top: 16px;
		background: #FFE5DA;
		border: 2px solid #E8A07A;
		border-radius: 12px;
		padding: 18px 20px;
		color: #6B2A14;
	}
	.cr-safe-alert.cr-safe-alert-on { display: block; }
	.cr-safe-alert-tag {
		display: block;
		font-size: 11px; font-weight: 800;
		letter-spacing: .14em; text-transform: uppercase;
		color: #6B2A14; margin-bottom: 6px;
	}
	.cr-safe-alert-amount {
		font-size: 28px; font-weight: 800; line-height: 1.15;
		letter-spacing: -.01em; color: #6B2A14;
	}
	.cr-safe-alert-amount #cr-safe-amount {
		font-variant-numeric: tabular-nums;
	}
	.cr-safe-alert-count {
		font-size: 15px; font-weight: 700; margin-top: 10px; color: #6B2A14;
	}
	.cr-safe-alert-postit {
		font-size: 14px; font-weight: 600; margin-top: 8px; color: #6B2A14;
	}
	.cr-deposit-slip {
		margin-top: 10px; background: #FFF7E8; border: 1.5px dashed #E8A07A;
		border-radius: 10px; padding: 12px 14px;
	}
	.cr-deposit-slip-title {
		font-size: 11px; font-weight: 800; letter-spacing: .12em;
		text-transform: uppercase; color: #8A3A2E; margin-bottom: 8px;
	}
	.cr-deposit-line {
		display: flex; justify-content: space-between; align-items: baseline;
		gap: 12px; padding: 4px 0; border-bottom: 1px dotted #E8C9B3;
	}
	.cr-deposit-line:last-child { border-bottom: 0; }
	.cr-deposit-line .cr-deposit-label {
		font-size: 12px; font-weight: 700; text-transform: uppercase;
		letter-spacing: .04em; color: #8A3A2E;
	}
	.cr-deposit-line .cr-deposit-val {
		font-size: 17px; font-weight: 800; color: #6B2A14;
		font-variant-numeric: tabular-nums; text-align: right;
	}
	.cr-safe-alert-confirm {
		margin-top: 14px; padding-top: 12px; border-top: 1px dashed #E8A07A;
		display: flex; align-items: center; gap: 10px; flex-wrap: wrap;
	}
	.cr-safe-alert-confirm label {
		font-size: 12px; font-weight: 700; color: #6B2A14;
		text-transform: uppercase; letter-spacing: .04em; margin: 0;
	}
	.cr-safe-alert-confirm-input {
		display: inline-flex; align-items: center; gap: 4px;
		background: #fff; border: 1px solid #E8A07A; border-radius: 8px;
		padding: 4px 10px;
	}
	.cr-safe-alert-confirm-input span {
		font-size: 16px; font-weight: 700; color: #6B2A14;
	}
	.cr-safe-alert-confirm-input input {
		border: none; outline: none; background: transparent;
		font-family: inherit; font-size: 18px; font-weight: 700;
		color: #1F1B16; width: 100px; padding: 4px 0;
		font-variant-numeric: tabular-nums;
	}

	/* Denominations — kept but tucked into the reference block */
	.cr-denom {
		margin-top: 14px; padding: 12px;
		background: #fff; border: 1px solid #ECE3CF; border-radius: 8px;
	}
	.cr-denom h4 {
		margin: 0 0 10px; font-size: 12px; font-weight: 700;
		color: #5A5045; text-transform: uppercase; letter-spacing: .08em;
	}

	/* Auto shift summary — read-only stats pulled for this shift. */
	.cr-shift-sum {
		margin-top: 20px;
		background: #fff; border: 1px solid #ECE3CF; border-radius: 12px;
		padding: 16px 18px;
	}
	.cr-shift-sum-tag {
		display: inline-block; font-size: 10px; font-weight: 800;
		letter-spacing: .14em; text-transform: uppercase;
		color: #5A4410; background: #FFF2B3; border: 1px solid #E8CF68;
		border-radius: 999px; padding: 3px 10px; margin-bottom: 12px;
	}
	.cr-shift-grid {
		display: grid; grid-template-columns: repeat(2, 1fr);
		gap: 10px 18px;
	}
	.cr-shift-stat {
		display: flex; flex-direction: column; gap: 2px;
		padding: 8px 10px; background: #FAF6EE;
		border: 1px solid #ECE3CF; border-radius: 8px;
	}
	.cr-shift-stat .cr-shift-num {
		font-size: 20px; font-weight: 800; color: #1F1B16;
		font-variant-numeric: tabular-nums; line-height: 1.1;
	}
	.cr-shift-stat .cr-shift-cap {
		font-size: 11px; font-weight: 600; color: #8E8273;
		letter-spacing: .02em;
	}
	.cr-shift-cats {
		margin-top: 12px; padding-top: 10px;
		border-top: 1px dashed #ECE3CF;
	}
	.cr-shift-cats-title {
		font-size: 11px; font-weight: 700; color: #5A5045;
		text-transform: uppercase; letter-spacing: .06em; margin-bottom: 6px;
	}
	.cr-shift-cat {
		display: inline-flex; align-items: center; gap: 5px;
		font-size: 12px; color: #1F1B16;
		background: #FAF6EE; border: 1px solid #ECE3CF;
		border-radius: 999px; padding: 3px 10px; margin: 0 5px 5px 0;
	}
	.cr-shift-cat b { font-weight: 800; }
	.cr-shift-empty { font-size: 12px; color: #8E8273; }
</style>

<div class="modal-dialog modal-lg cr-v2" role="document">
	<div class="modal-content" style="border-radius: 10px; border: none; box-shadow: 0 20px 50px rgba(0,0,0,.3);">
		{!! Form::open(['url' => action('CashRegisterController@postCloseRegister'), 'method' => 'post' ]) !!}
		{!! Form::hidden('user_id', $register_details->user_id); !!}
		{{-- Cheque payment form field kept as a hidden 0 because Nivessa doesn't
			 take cheques, but $request->only() in postCloseRegister expects the
			 key. Removing the input entirely would save a payload byte but also
			 creates risk if the backend ever starts validating presence. --}}
		{!! Form::hidden('total_cheques', 0); !!}

		<div class="modal-header">
			<button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
			<h3 class="modal-title">Close Register</h3>
			<small class="cr-shift">
				Shift: {{ !empty($register_details->open_time) ? \Carbon::parse($register_details->open_time)->format('M j, g:i A') : '—' }}
				&nbsp;→&nbsp;
				{{ \Carbon::now()->format('M j, g:i A') }}
			</small>
		</div>

		<div class="modal-body">

			{{-- All of this cashier's still-open assigned tasks, ABOVE the
			     cash count (manager ask, 2026-09-14) — they should see and
			     update these before they get to counting the drawer, not
			     after. Same checklist/status buttons as the standalone
			     /tasks/end-shift page, just a broader "everything assigned
			     to you" list instead of only what's due today. --}}
			@if(!empty($end_tasks))
				<div id="end_shift_tasks" style="background:#FFF3E0;border:1px solid #F0C27B;border-left:6px solid #E8912B;border-radius:12px;padding:16px 20px;margin:0 0 15px;">
					<div style="font-size:16px;font-weight:800;color:#5A4410;">Your tasks this shift</div>
					<div style="font-size:13px;color:#7a6a3a;margin-bottom:10px;">Check off each one: did you do it or not? Required to close.</div>
					@foreach($end_tasks as $t)
					<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;background:#fff;border:1px solid #F0DDBE;border-radius:8px;padding:8px 12px;margin-bottom:8px;">
						<span class="label label-{{ ['high'=>'danger','medium'=>'warning','low'=>'default'][$t['priority']] ?? 'default' }}">{{ ucfirst($t['priority']) }}</span>
						<span style="flex:1 1 180px;font-weight:600;color:#333;">{{ $t['title'] }}</span>
						<label style="font-weight:600;color:#2e7d32;margin:0;cursor:pointer;"><input type="radio" name="task_end[{{ $t['id'] }}]" value="done" required @if($t['status']==='complete') checked @endif> I did it</label>
						<label style="font-weight:600;color:#c62828;margin:0 0 0 8px;cursor:pointer;"><input type="radio" name="task_end[{{ $t['id'] }}]" value="not_done" required class="end-task-notdone"> I didn't do it</label>
						<textarea name="task_end_reason[{{ $t['id'] }}]" class="form-control end-task-reason" rows="2" maxlength="2000" placeholder="Why couldn't you complete it?" style="display:none;flex:1 1 100%;margin-top:6px;" disabled></textarea>
					</div>
					@endforeach
				</div>
				<script>
				/* "I didn't do it" needs a reason: show + require the box for that task only. */
				(function () {
					var wrap = document.getElementById('end_shift_tasks');
					if (!wrap) { return; }
					wrap.addEventListener('change', function (e) {
						if (!e.target || e.target.type !== 'radio') { return; }
						var row = e.target.parentNode.parentNode;
						var box = row.querySelector('.end-task-reason');
						if (!box) { return; }
						var on = e.target.value === 'not_done';
						box.style.display = on ? 'block' : 'none';
						box.disabled = !on;
						box.required = on;
						if (on) { box.focus(); }
					});
				})();
				</script>
			@elseif(!empty($due_tasks))
				@include('tasks.partials.due_today_bubble', [
					'dueTodayTasks' => $due_tasks,
					'bubbleTitle' => 'Your assigned tasks',
					'bubbleSubtitle' => 'Update these before you close out — anything still open carries over to your next shift.',
					'bubbleLinkParams' => ['assigned_to_me' => 1],
				])
			@endif

			{{-- HERO: count the drawer.
				 Sarah 2026-07-09: count by bill denomination (100/50/20/10/5/1)
				 to match the opening count on the duty picker. We add it up live
				 and feed the total into the hidden closing_amount the backend
				 reads; the counts also persist to the denominations column. --}}
			<div class="cr-hero">
				<div class="cr-hero-label">Closing balance — count the drawer</div>
				<div class="cr-hero-hint">
					Enter how many of each bill; we add it up for you. This is what gets reconciled against ERP cash sales. <strong>Include the cash under the tray too.</strong>
				</div>
				<div class="cr-denom-grid">
					@foreach([100, 50, 20, 10, 5, 1] as $face)
						<div class="cr-denom-row">
							<span class="cr-denom-face">${{ $face }}</span>
							<span class="cr-denom-op">&times;</span>
							{!! Form::number("denominations[$face]", null, [
								'class' => 'cr-denom-count',
								'data-face' => $face,
								'min' => 0, 'step' => 1, 'inputmode' => 'numeric',
								'placeholder' => '0', 'autocomplete' => 'off',
								'id' => 'cr_denom_' . $face,
							] + ($face === 100 ? ['autofocus'] : [])) !!}
							<span class="cr-denom-op">=</span>
							<span class="cr-denom-sub" data-sub="{{ $face }}">$0.00</span>
						</div>
					@endforeach
				</div>
				<div class="cr-denom-total-row">
					<span class="cr-denom-total-label">Total counted</span>
					<span class="cr-denom-total" id="cr_denom_total">$0.00</span>
				</div>
				{!! Form::hidden('closing_amount', 0, ['id' => 'cr_closing_amount']) !!}
				@if(isset($expected_cash) && $expected_cash !== null)
				{{-- Count-mismatch warning (2026-11-23). Blind count: the expected
				     amount is not shown, only whether the count is over or short
				     by more than $5. Closing needs the recount box ticked. --}}
				<div class="cr-count-off" id="cr-count-off" data-expected="{{ number_format((float) $expected_cash, 2, '.', '') }}" style="display:none;margin:10px 0 4px;padding:12px 14px;border:2px solid #C62828;background:#FDECEA;border-radius:10px;">
					<div style="font-weight:800;color:#B71C1C;font-size:15px;margin-bottom:4px;">Your count doesn't match the register. It looks <span class="cr-count-off-dir"></span>.</div>
					<div style="font-size:13px;color:#3B2E2A;margin-bottom:8px;">Please recount the drawer. Check that every bill is in the right row (a $20 is not a $50), and that you counted every bill, not just the $20s. Include the cash under the tray.</div>
					<label style="font-size:13px;font-weight:600;display:flex;gap:8px;align-items:center;margin:0;">
						<input type="checkbox" class="cr-count-off-ok" name="count_mismatch_confirmed" value="1"> I recounted and this is correct
					</label>
				</div>
				@endif
				{{-- Coins aren't counted above; this feeds the change-run task (Sarah 2026-10-11). --}}
				<label class="cr-hero-hint" style="display:block; margin-top:8px; font-weight:600;">
					<input type="checkbox" name="low_on_coins" value="1"> Low on coins
				</label>

				<script>
				/* Live-sum the bill counts into the hidden closing_amount, then
				   nudge the over-$500 safe-drop alert (which watches
				   #cr_closing_amount) to re-check against the new total. */
				(function () {
					var grid = document.querySelector('.cr-denom-grid');
					var hidden = document.getElementById('cr_closing_amount');
					var totalEl = document.getElementById('cr_denom_total');
					if (!grid || !hidden) return;
					var counts = Array.prototype.slice.call(grid.querySelectorAll('.cr-denom-count'));
					function fmt(n) {
						return '$' + n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
					}
					function recompute() {
						var total = 0;
						counts.forEach(function (c) {
							var face = parseInt(c.getAttribute('data-face'), 10) || 0;
							var qty = parseInt(c.value, 10);
							if (!isFinite(qty) || qty < 0) qty = 0;
							var sub = face * qty;
							total += sub;
							var subEl = grid.querySelector('.cr-denom-sub[data-sub="' + face + '"]');
							if (subEl) subEl.textContent = fmt(sub);
						});
						if (totalEl) totalEl.textContent = fmt(total);
						hidden.value = total.toFixed(2);
						checkCountOff(total);
						// Fire input/change so the safe-drop alert recomputes
						// off the new total (it binds to #cr_closing_amount).
						if (window.jQuery) {
							window.jQuery(hidden).trigger('input').trigger('change');
						}
					}
					var off = document.getElementById('cr-count-off');
					var offOk = off ? off.querySelector('.cr-count-off-ok') : null;
					var lastTotal = 0;
					function isOff(total) {
						if (!off) return false;
						var exp = parseFloat(off.getAttribute('data-expected'));
						return isFinite(exp) && Math.abs(total - exp) > 5;
					}
					function checkCountOff(total) {
						lastTotal = total;
						if (!off) return;
						var touched = counts.some(function (c) { return c.value !== ''; });
						if (!touched || !isOff(total)) { off.style.display = 'none'; return; }
						var exp = parseFloat(off.getAttribute('data-expected'));
						off.querySelector('.cr-count-off-dir').textContent = total > exp ? 'OVER' : 'SHORT';
						off.style.display = 'block';
					}
					if (off && window.jQuery) {
						window.jQuery(off).closest('form').on('submit.countoff', function (e) {
							if (isOff(lastTotal) && !(offOk && offOk.checked)) {
								e.preventDefault();
								off.style.display = 'block';
								off.style.borderColor = '#7F0000';
								off.scrollIntoView({ behavior: 'smooth', block: 'center' });
								return false;
							}
						});
					}
					counts.forEach(function (c) {
						c.addEventListener('input', recompute);
						c.addEventListener('change', recompute);
					});
					recompute();
				})();
				</script>

				<div class="cr-safe-alert" id="cr-safe-alert">
					<span class="cr-safe-alert-tag">⚠ Heads up — safe drop</span>
					<div class="cr-safe-alert-amount">
						Put <span id="cr-safe-amount">$0</span> in the safe.
					</div>
					<div class="cr-safe-alert-count">
						Count what you're putting in the safe <u>very</u> carefully.
					</div>
					<div class="cr-safe-alert-postit">
						Put the cash in one of the <strong>small brown envelopes</strong>
						next to the cash box, then write this on the envelope:
					</div>
					<div class="cr-deposit-slip">
						<div class="cr-deposit-slip-title">Deposit slip</div>
						<div class="cr-deposit-line">
							<span class="cr-deposit-label">Deposit #</span>
							<span class="cr-deposit-val">{{ $next_deposit_seq ?? '—' }}</span>
						</div>
						<div class="cr-deposit-line">
							<span class="cr-deposit-label">Name</span>
							<span class="cr-deposit-val">{{ $cashier_name ?: 'your name' }}</span>
						</div>
						<div class="cr-deposit-line">
							<span class="cr-deposit-label">Time</span>
							<span class="cr-deposit-val">{{ \Carbon::now()->setTimezone('America/Los_Angeles')->format('g:i A') }}</span>
						</div>
						<div class="cr-deposit-line">
							<span class="cr-deposit-label">Amount</span>
							<span class="cr-deposit-val">$<span id="cr-slip-amount">0</span></span>
						</div>
					</div>

					{{-- Capture the actual amount the cashier moved to the safe so
					     daily reconciliation can sum it. Pre-filled with the
					     suggested figure; the cashier can edit if they dropped
					     a different amount. --}}
					<div class="cr-safe-alert-confirm">
						<label for="cr_safe_drop_amount">Amount you actually moved to the safe:</label>
						<div class="cr-safe-alert-confirm-input">
							<span>$</span>
							{!! Form::text('safe_drop_amount', null, [
								'id' => 'cr_safe_drop_amount',
								'class' => 'input_number',
								'placeholder' => '0',
								'data-decimal' => '1',
							]) !!}
						</div>
					</div>
				</div>

				<div class="cr-card-slips"
					data-location-id="{{ $register_details->location_id }}"
					data-shift-start="{{ $register_details->open_time }}"
					data-shift-end="{{ \Carbon::now()->toDateTimeString() }}">
					<label for="total_card_slips">Total card slips:</label>
					{!! Form::number('total_card_slips', $register_details->total_card_slips, ['class' => '', 'id' => 'total_card_slips', 'min' => 0, 'placeholder' => '0']); !!}
					<span class="cr-sub" id="cr-card-slips-sub">count of swipes, not dollars</span>
				</div>
				<script>
				/* Clover auto-fill for 'Total card slips'. Fires once when the
				   close-register modal renders: calls /clover/shift-summary
				   with the register's location + shift window, drops the
				   returned count into the input, and shows a small badge so
				   the cashier knows the number came from Clover (editable
				   if they want to override). Silently falls back to manual
				   if Clover is down or not configured for this location. */
				(function () {
					function onReady(fn) {
						if (typeof jQuery === 'undefined') { setTimeout(function () { onReady(fn); }, 50); return; }
						jQuery(fn);
					}
					onReady(function ($) {
						var $wrap = $('.cr-card-slips').last();
						if (!$wrap.length || $wrap.data('clover-fetched')) return;
						$wrap.data('clover-fetched', true);

						var locationId = $wrap.data('location-id');
						var start = $wrap.data('shift-start');
						var end   = $wrap.data('shift-end');
						if (!locationId || !start || !end) return;

						var $input = $wrap.find('#total_card_slips');
						var $sub = $wrap.find('#cr-card-slips-sub');
						var originalSub = $sub.text();
						$sub.text('Fetching from Clover…').css('color', '#8E8273');

						$.get('/clover/shift-summary', {
							location_id: locationId,
							start: start,
							end: end
						}).done(function (r) {
							if (r && r.success) {
								$input.val(r.card_slip_count || 0);
								var total = '$' + parseFloat(r.card_total || 0).toFixed(2);
								$sub.html('✓ From Clover · ' + total + ' in credit-card payments <span style="opacity:.7;">(editable)</span>')
									.css('color', '#2F6B3E');
							} else {
								$sub.text(originalSub + ' · Clover unavailable, enter manually')
									.css('color', '#8A3A2E');
							}
						}).fail(function () {
							$sub.text(originalSub + ' · Clover unavailable, enter manually')
								.css('color', '#8A3A2E');
						});

						// If the cashier edits the field themselves, stop
						// claiming the number came from Clover.
						$input.on('input change', function () {
							$sub.text(originalSub).css('color', '');
						});
					});
				})();
				</script>

				<div class="cr-unrung" style="display:none;margin:12px 0;padding:12px 14px;border:1px solid #E8B4A8;background:#FDF1EE;border-radius:10px;">
					<div style="font-weight:700;color:#8A3A2E;margin-bottom:6px;" class="cr-unrung-title"></div>
					<div class="cr-unrung-list" style="font-size:13px;color:#3B2E2A;margin-bottom:8px;"></div>
					<div style="font-size:13px;color:#3B2E2A;margin-bottom:8px;">These were charged on Clover but never rung in the ERP, so the records still show as in stock. Please ring the items in on the POS (open it in a new tab) before closing.</div>
					<label style="font-size:13px;font-weight:600;display:flex;gap:8px;align-items:center;margin:0;">
						<input type="checkbox" class="cr-unrung-ok"> I rang these in, or wrote what happened in the closing note
					</label>
				</div>
				<script>
				/* Clover charges not rung in the ERP this shift (Sarah 10/8).
				   Loads after the modal opens; if the check fails or finds
				   nothing, this stays hidden and closing works as before. When
				   it finds charges, Close Register needs the checkbox ticked. */
				(function () {
					function onReady(fn) {
						if (typeof jQuery === 'undefined') { setTimeout(function () { onReady(fn); }, 50); return; }
						jQuery(fn);
					}
					onReady(function ($) {
						try {
							var $wrap = $('.cr-card-slips').last();
							var $box = $('.cr-unrung').last();
							if (!$wrap.length || !$box.length || $box.data('checked')) return;
							$box.data('checked', true);
							var $form = $box.closest('form');
							$.get('/cash-register/clover-unrung', {
								location_id: $wrap.data('location-id'),
								start: $wrap.data('shift-start')
							}).done(function (r) {
								if (!r || !r.ok || !r.charges || !r.charges.length) return;
								var total = 0;
								var lines = r.charges.map(function (c) { total += c.amount; return '$' + c.amount.toFixed(2) + ' at ' + c.time; });
								$box.find('.cr-unrung-title').text(r.charges.length + ' Clover charge' + (r.charges.length > 1 ? 's' : '') + ' this shift not rung in the ERP ($' + total.toFixed(2) + ')');
								$box.find('.cr-unrung-list').text(lines.join(' · '));
								$box.show();
								$form.on('submit.unrung', function (e) {
									if (!$box.find('.cr-unrung-ok').is(':checked')) {
										e.preventDefault();
										$box.css('border-color', '#B71C1C');
										$box.find('.cr-unrung-ok').focus();
										return false;
									}
								});
							});
						} catch (err) { /* never block closing */ }
					});
				})();
				</script>

				@php $safeKeep = stripos($register_details->location_name ?? '', 'pico') !== false ? 300 : 500; @endphp
				<script>
				/* Over-$500 safe alert: watch the closing-amount field and
				   suggest moving the excess (rounded down to nearest $100)
				   into the safe. So $1250 → put $700 in safe, recount $550.
				   Soft warning — does not block submit. */
				(function () {
					function onReady(fn) {
						if (typeof jQuery === 'undefined') { setTimeout(function () { onReady(fn); }, 50); return; }
						jQuery(fn);
					}
					onReady(function ($) {
						var $input  = $('#cr_closing_amount');
						var $alert  = $('#cr-safe-alert');
						var $amount = $('#cr-safe-amount');
						var $slip   = $('#cr-slip-amount');
						var $drop   = $('#cr_safe_drop_amount');
						if (!$input.length || !$alert.length) return;

						// Once the cashier has typed their own number into the
						// "amount you actually moved" field, stop auto-syncing
						// it with the suggestion. We still recompute the
						// suggestion shown above, but don't overwrite their input.
						var dropEdited = false;
						$drop.on('input change keyup', function () {
							dropEdited = true;
							if ($slip.length) {
								var d = ($drop.val() || '').toString().replace(/,/g, '').trim();
								var dv = parseFloat(d);
								$slip.text(isFinite(dv) ? dv.toLocaleString('en-US') : '0');
							}
						});

						function recheck() {
							var raw = ($input.val() || '').toString().replace(/,/g, '').trim();
							var val = parseFloat(raw);
							if (!isFinite(val)) { $alert.removeClass('cr-safe-alert-on'); return; }
							// Drawer keeps $500 at Hollywood, $300 at Pico (Pico
							// drawers run ~$40 median, Sarah 2026-10-15).
							var toSafe = Math.floor((val - {{ $safeKeep }}) / 100) * 100;
							if (toSafe >= 100) {
								$amount.text('$' + toSafe.toLocaleString('en-US'));
								if ($slip.length) { $slip.text(toSafe.toLocaleString('en-US')); }
								$alert.addClass('cr-safe-alert-on');
								if (!dropEdited) { $drop.val(toSafe.toLocaleString('en-US')); }
							} else {
								$alert.removeClass('cr-safe-alert-on');
								if (!dropEdited) { $drop.val(''); }
							}
						}

						$input.on('input change keyup blur', recheck);
						recheck();
					});
				})();
				</script>
			</div>

			{{-- Auto shift summary (Sarah): replaces the manual #shift-notes
			     Slack post. Read-only — these numbers are pulled for the
			     shift; the cashier only types the free-text note below.
			     Only present when the feature is enabled (admins always;
			     all staff once flipped live). --}}
			@if(!empty($shift_summary))
			<div class="cr-shift-sum">
				<span class="cr-shift-sum-tag">Shift summary · auto-filled</span>
				<div class="cr-shift-grid">
					<div class="cr-shift-stat">
						<span class="cr-shift-num">${{ number_format((float) $shift_summary['sales'], 2) }}</span>
						<span class="cr-shift-cap">Sales this shift</span>
					</div>
					<div class="cr-shift-stat">
						<span class="cr-shift-num">{{ (int) $shift_summary['transactions_count'] }}</span>
						<span class="cr-shift-cap">Transactions rung</span>
					</div>
					<div class="cr-shift-stat">
						<span class="cr-shift-num">{{ (int) $shift_summary['labels_printed_count'] }}</span>
						<span class="cr-shift-cap">Labels printed (items put out){{ $shift_summary['labels_value'] > 0 ? ' · $' . number_format((float) $shift_summary['labels_value'], 2) . ' value' : '' }}</span>
					</div>
					<div class="cr-shift-stat">
						<span class="cr-shift-num">{{ (int) $shift_summary['mass_add_count'] }}</span>
						<span class="cr-shift-cap">Items added (mass add)</span>
					</div>
					<div class="cr-shift-stat">
						<span class="cr-shift-num">{{ (int) $shift_summary['purchase_add_count'] }}</span>
						<span class="cr-shift-cap">Items added (purchase form)</span>
					</div>
					@if(!empty($shift_summary['packages_picked_count']))
					<div class="cr-shift-stat">
						<span class="cr-shift-num">{{ (int) $shift_summary['packages_picked_count'] }}</span>
						<span class="cr-shift-cap">Packages picked</span>
					</div>
					@endif
					@if(!empty($shift_summary['packages_shipped_count']))
					<div class="cr-shift-stat">
						<span class="cr-shift-num">{{ (int) $shift_summary['packages_shipped_count'] }}</span>
						<span class="cr-shift-cap">Packages shipped</span>
					</div>
					@endif
				</div>
				@if(!empty($shift_summary['labels_categories']))
				<div class="cr-shift-cats">
					<div class="cr-shift-cats-title">Categories labeled</div>
					@foreach($shift_summary['labels_categories'] as $cat => $cnt)
						<span class="cr-shift-cat">{{ $cat }} <b>{{ (int) $cnt }}</b></span>
					@endforeach
				</div>
				@endif
			</div>
			@endif

			@if(!empty($shift_summary))
				{{-- The stats above are auto-generated and not editable, so the
				     record reflects what was actually done in the system. The
				     box below is just for optional qualitative color. --}}
				<div class="cr-note">
					<div style="display:flex; align-items:center; gap:6px; font-size:12px; color:#8E8273; margin-bottom:6px;">
						<i class="fa fa-magic"></i> Your shift summary fills in automatically above.
					</div>
					{!! Form::label('note_running_low', 'What are we running out of? (optional)') !!}
					{!! Form::textarea('note_running_low', null, ['class' => '', 'placeholder' => 'e.g. low on reggae, out of poly sleeves…', 'rows' => 2 ]); !!}

					{!! Form::label('note_weird', 'Weird occurrences (optional)') !!}
					{!! Form::textarea('note_weird', null, ['class' => '', 'placeholder' => 'e.g. label printer jammed, customer dispute…', 'rows' => 2 ]); !!}

					{!! Form::label('closing_note', 'Shift note details / Other comments (optional)') !!}
					{!! Form::textarea('closing_note', null, ['class' => '', 'placeholder' => 'e.g. big collection came in, anything else for the staff…', 'rows' => 3 ]); !!}
				</div>
			@else
				{{-- Optional closing note (legacy, when shift summary is off) --}}
				<div class="cr-note">
					{!! Form::label('closing_note', 'Closing note (optional)') !!}
					{!! Form::textarea('closing_note', null, ['class' => '', 'placeholder' => 'Anything unusual about today?', 'rows' => 2 ]); !!}
				</div>
			@endif

			{{-- Clover keying-error feedback (Sarah 2026-05-06): show
			     during close so the cashier sees their typos before
			     leaving the shift and can self-correct next time.
			     Server-side $keying_errors is an array of pairs where
			     this cashier's Clover swipe drifted >5¢ from the
			     matching ERP sale; empty array = no feedback. --}}
			@if(!empty($keying_errors))
				<div style="background:#fffbeb; border:1px solid #fde68a; border-radius:10px; padding:14px 16px; margin-top:14px;">
					<div style="font-size:12px; font-weight:800; color:#92400e; text-transform:uppercase; letter-spacing:.04em; margin-bottom:6px;">
						⚠ {{ count($keying_errors) }} Clover amount{{ count($keying_errors) === 1 ? '' : 's' }} didn't match the ERP sale
					</div>
					<div style="font-size:12px; color:#78350f; margin-bottom:8px;">
						Type the same amount on Clover that the POS shows. Mismatches by even a few cents add up to drawer variance at end of shift.
					</div>
					<div style="font-size:12px; font-variant-numeric: tabular-nums;">
						@foreach($keying_errors as $err)
							@php
								$_diffCents = (int) round(abs((float) $err['diff']) * 100);
								$_isBagFee  = $_diffCents > 0 && $_diffCents <= 144 && $_diffCents % 12 === 0;
							@endphp
							<div style="display:flex; justify-content:space-between; padding:3px 0; border-top:1px solid #fef3c7;">
								<span style="color:#92400e;">
									{{ \Carbon\Carbon::parse($err['ts'])->setTimezone(config('app.timezone'))->format('g:i a') }}
									@if($_isBagFee)<span style="color:#1d4ed8; font-size:10px; font-weight:700; margin-left:4px;" title="Diff is an exact multiple of $0.12 — likely a bag fee you forgot to add on Clover">· likely bag fee</span>@endif
								</span>
								<span>
									Clover <strong>${{ number_format($err['clover_amount'], 2) }}</strong>
									vs POS <strong>${{ number_format($err['erp_amount'], 2) }}</strong>
									<span style="color:{{ $err['diff'] < 0 ? '#b91c1c' : '#92400e' }}; font-weight:700; margin-left:6px;">
										{{ $err['diff'] < 0 ? 'under' : 'over' }} ${{ number_format(abs($err['diff']), 2) }}
									</span>
								</span>
							</div>
						@endforeach
					</div>
				</div>
			@endif

			{{-- Reference breakdown (collapsed) --}}
			<div class="cr-ref" id="cr-ref">
				<button type="button" class="cr-ref-toggle" onclick="document.getElementById('cr-ref').classList.toggle('cr-ref-open')">
					Show payment breakdown &amp; products sold
				</button>
				<div class="cr-ref-body">
					@include('cash_register.payment_details')

					{{-- Legacy per-denomination table removed 2026-07-09: the
					     drawer is now counted by bill denomination up top in the
					     hero (feeds closing_amount + the denominations column),
					     so this second counter was redundant. --}}

					<div style="margin-top:10px; font-size:11px; color:#8E8273;">
						User: {{ $register_details->user_name }} · Location: {{ $register_details->location_name }}
					</div>
				</div>
			</div>

		</div>

		<div class="modal-footer">
			{{-- Says, next to the button, why Close Register didn't go through
			     (2026-12-28): the checks that stop it sit further up this long
			     window, so the button looked stuck. Only explains, never blocks. --}}
			<div class="cr-blocked" role="alert" style="display:none;text-align:left;margin:0 0 12px;padding:10px 14px;border:2px solid #C62828;background:#FDECEA;border-radius:10px;color:#B71C1C;font-size:14px;">
				<strong>Not closed yet. Still needed above:</strong>
				<ul class="cr-blocked-list" style="margin:6px 0 0;padding-left:20px;"></ul>
			</div>
			<button type="button" class="cr-cancel" data-dismiss="modal">Cancel</button>
			<button type="submit" class="cr-submit">
				<i class="fa fa-lock"></i> Close Register
			</button>
			<script>
			(function () {
				var note = document.querySelector('.close_register_modal .cr-blocked') || document.querySelector('.cr-blocked');
				var form = note && note.closest('form');
				var btn = form && form.querySelector('.cr-submit');
				if (!btn) return;
				function unticked(boxSel, tickSel) {
					var box = form.querySelector(boxSel);
					var tick = box && box.querySelector(tickSel);
					return !!tick && box.style.display !== 'none' && !tick.checked;
				}
				function explain() {
					var why = [];
					if (form.querySelector('#end_shift_tasks input[type="radio"]:invalid')) why.push('Answer "I did it" or "I didn\'t do it" for every task at the top.');
					if (form.querySelector('.end-task-reason:invalid')) why.push('Write why, for each task marked "I didn\'t do it".');
					if (form.querySelector('.cr-denom-count:invalid, #total_card_slips:invalid')) why.push('Bill counts and card slips must be whole numbers.');
					if (unticked('.cr-count-off', '.cr-count-off-ok')) why.push('The drawer count doesn\'t match. Recount, then tick "I recounted and this is correct".');
					if (unticked('.cr-unrung', '.cr-unrung-ok')) why.push('Clover charges aren\'t rung in the ERP. Ring them in or explain in the closing note, then tick the box.');
					var list = note.querySelector('.cr-blocked-list');
					list.innerHTML = '';
					why.forEach(function (t) { var li = document.createElement('li'); li.textContent = t; list.appendChild(li); });
					note.style.display = why.length ? 'block' : 'none';
				}
				// After the click's own submit checks have run.
				btn.addEventListener('click', function () { setTimeout(explain, 0); });
				form.addEventListener('change', function () { if (note.style.display !== 'none') explain(); });
			})();
			</script>
		</div>
		{!! Form::close() !!}
	</div>
</div>
