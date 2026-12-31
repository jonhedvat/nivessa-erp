{{-- ===========================================================
     POS totals + receipt + payment (Sarah's 2026-04-21 mockup)

     Rewritten per nivessa_sale_column.html so the entire "sale column"
     (customer + cart + receipt + Cash/Card buttons) fits in one card
     without scrolling. Key changes:
       - Tight card padding (14px), tight row padding (3px).
       - Receipt row order: Discount → Shipping → Bag Fee → Subtotal
         (with items chip) → hero Pre-Tax → Clover bar → Tax → Grand.
       - Bag-fee toggle sits at the top of the receipt, with a +/-
         stepper so cashiers can add multiple bags inline.
       - Payment buttons (Cash / Card / More) render IMMEDIATELY
         below the grand total, in the same card. Cancel Sale is a
         subtle link below that.

     All existing IDs, spans, hidden inputs, and handlers are preserved
     so pos.js and pos_form_actions.blade.php keep working without
     modification. Any elements not visible in the mockup (Mark as
     Whatnot, Store Credit row) are kept in the markup but rendered as
     unobtrusive chips above the receipt.
     ============================================================ --}}

<style>
    /* Compact card — receipt + payment all live here, no scrolling. */
    .pos-tot-block {
        background: #fff;
        border: 1px solid #ECE3CF;
        border-radius: 10px;
        padding: 14px 16px;
        margin-top: 10px;
        box-shadow: 0 1px 2px rgba(31, 27, 22, .06);
        color: #1F1B16;
        font-family: "Inter Tight", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
    }

    /* Sale-flag chips row (Whatnot, Store Credit). Bag gets its own
       dedicated toggle below — the chip version is hidden. */
    .pos-tot-flags { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 8px; }
    .pos-tot-chip {
        display: inline-flex; align-items: center; gap: 6px;
        padding: 4px 10px; border-radius: 999px;
        background: transparent; border: 1px dashed #DFD2B3;
        font-size: 11px; font-weight: 500; color: #8E8273;
        cursor: pointer;
    }
    .pos-tot-chip input[type="checkbox"] { margin: 0; }
    .pos-tot-chip.active-whatnot, #whatnot_chip.active-whatnot {
        background: #FFF9DB; border-color: #E8CF68; color: #5A4410; font-weight: 600;
    }
    #bag_chip { display: none; }  /* replaced by .bag-toggle below */
    #pos_store_credit_row.pos-tot-chip { background: #dcfce7; border-color: #22c55e; color: #14532d; font-weight: 600; border-style: solid; }

    /* Bag Fee toggle + stepper (per mockup — mustard chip w/ inline +/−).
       Sarah 2026-04-22: sits inside the Add-discount / Add-shipping row now;
       margin-left:auto pushes it to the right edge so it lines up with the
       receipt amount column instead of floating next to the CTA chips. */
    .bag-toggle {
        display: inline-flex; align-items: center; gap: 8px;
        padding: 5px 12px; background: #FFF9DB;
        border: 1px solid #E8CF68; border-radius: 999px;
        font-size: 12px; color: #5A4410; font-weight: 600;
        margin-left: auto;
    }
    .bag-toggle input[type="checkbox"] { accent-color: #E8CF68; margin: 0; }
    .bag-stepper {
        display: inline-flex; align-items: center;
        background: #fff; border: 1px solid #E8CF68; border-radius: 999px;
    }
    .bag-stepper button {
        border: none; background: transparent;
        width: 22px; height: 20px;
        font-size: 13px; font-weight: 700; color: #5A4410; cursor: pointer;
        padding: 0;
    }
    .bag-stepper button:hover { background: #FFF2B3; border-radius: 999px; }
    .bag-stepper .bag-count {
        min-width: 16px; text-align: center; font-weight: 700; font-size: 12px; color: #5A4410;
    }

    /* Receipt rows — tight 3px padding, simple label : amount layout.
       Using .r-row (not Bootstrap's .row) so the global grid negative
       margins don't cramp the flex container. */
    .pos-receipt { margin: 0; width: 100%; display: block; }
    .pos-receipt .r-row {
        display: flex !important;
        justify-content: space-between !important;
        align-items: baseline;
        padding: 3px 0; margin: 0;
        font-size: 13px; gap: 16px; width: 100%;
    }
    .pos-receipt .r-row::before, .pos-receipt .r-row::after { display: none; content: none; }
    .pos-receipt .label { color: #5A5045; display: inline-flex; align-items: center; gap: 6px; flex-wrap: wrap; }
    .pos-receipt .amt { color: #1F1B16; font-weight: 600; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .pos-receipt .muted { color: #8E8273; font-size: 11px; font-weight: 400; }
    .pos-receipt .rate { color: #8E8273; font-size: 11px; font-weight: 500; }
    .pos-receipt .edit {
        font-size: 10px; color: #5A5045;
        padding: 1px 6px; border: 1px solid #ECE3CF;
        border-radius: 4px; background: #fff; cursor: pointer;
        line-height: 1.3;
    }
    .pos-receipt .edit:hover { background: #F7F1E3; }
    .pos-receipt .edit i { font-size: 9px; margin-right: 2px; }
    .pos-receipt .divider { border-top: 1px dashed #DFD2B3; margin: 5px 0; }
    .pos-receipt .r-row.subtotal { padding: 5px 0; }
    .pos-receipt .r-row.subtotal .label { font-weight: 700; color: #1F1B16; font-size: 13px; }
    .pos-receipt .r-row.subtotal .amt { font-weight: 700; font-size: 14px; }
    .pos-receipt .items-inline {
        font-size: 10px; color: #8E8273; font-weight: 500;
        background: #F7F1E3; padding: 1px 7px; border-radius: 999px;
        margin-left: 4px;
    }

    /* Hide adjust rows when their value is zero (toggled by JS below).
       The CTA chips take their place. */
    .pos-receipt .r-adjust-row.r-hidden { display: none !important; }
    .r-adjust-cta {
        display: flex; flex-wrap: wrap; gap: 6px;
        margin: 4px 0 2px;
    }
    .r-adjust-cta.r-hidden { display: none; }
    .r-adjust-chip {
        display: inline-flex; align-items: center; gap: 4px;
        padding: 3px 10px;
        background: transparent;
        border: 1px dashed #DFD2B3;
        border-radius: 999px;
        font-size: 11px; font-weight: 500; color: #8E8273;
        cursor: pointer; line-height: 1.4;
        font-family: inherit;
    }
    .r-adjust-chip i { font-size: 9px; }
    .r-adjust-chip:hover { border-color: #8E8273; color: #5A5045; background: #FAF6EE; }

    /* Discount dropdown menu (Manual / Preset). */
    .adj-discount-wrap { position: relative; display: inline-block; }
    .adj-discount-menu {
        display: none; position: absolute; top: calc(100% + 4px); left: 0;
        background: #fff; border: 1px solid #ECE3CF; border-radius: 8px;
        box-shadow: 0 4px 12px rgba(0,0,0,.08); padding: 4px; z-index: 30; min-width: 180px;
    }
    .adj-discount-wrap.open .adj-discount-menu { display: block; }
    .adj-discount-menu button {
        display: flex; align-items: center; gap: 8px; width: 100%;
        border: 0; background: transparent; text-align: left;
        padding: 7px 10px; border-radius: 6px;
        font-size: 12px; font-weight: 500; color: #5A5045; cursor: pointer;
    }
    .adj-discount-menu button:hover { background: #F7F1E3; }
    .adj-discount-menu button i { width: 14px; color: #8E8273; }

    /* Pre-Tax → Clover — the obvious bar. Most visible number on the page.
       Mirrors nivessa_sale_column.html: label on left, big mustard amount
       on right, black "KEY THIS INTO CLOVER" pill anchored to the top-left. */
    .pos-pretax-bar {
        position: relative;
        display: flex; align-items: center; justify-content: space-between; gap: 16px;
        background: #FFF2B3;
        border: 2px solid #F0DC7A;
        border-radius: 10px;
        padding: 14px 18px;
        margin: 12px 0 8px;
        box-shadow: 0 0 0 3px rgba(255, 242, 179, .4);
    }
    .pos-pretax-bar::before {
        content: "KEY THIS INTO CLOVER";
        position: absolute; top: -9px; left: 14px;
        background: #1F1B16; color: #FFF2B3;
        font-size: 9px; font-weight: 800;
        letter-spacing: .14em; padding: 3px 9px;
        border-radius: 999px;
        line-height: 1.2;
    }
    .pos-pretax-bar .pretax-label {
        display: flex; flex-direction: column; gap: 1px;
        color: #5A4410; font-weight: 700;
        font-size: 11px; text-transform: uppercase; letter-spacing: .08em;
        line-height: 1.25;
    }
    .pos-pretax-bar .pretax-sub {
        font-size: 9px; font-weight: 500; text-transform: none;
        letter-spacing: 0; opacity: .75;
        line-height: 1.2;
    }
    /* Amount: $ and number same size, same weight, same color. Explicit
       inheritance + line-height so nothing global can overlap the glyphs. */
    .pos-pretax-bar .pretax-amt {
        display: inline-flex; align-items: baseline; gap: 1px;
        color: #5A4410; font-weight: 800;
        font-size: 24px; line-height: 1.1;
        letter-spacing: -.02em;
        font-variant-numeric: tabular-nums;
        white-space: nowrap;
    }
    .pos-pretax-bar .pretax-amt > span {
        font: inherit; color: inherit; line-height: inherit; letter-spacing: inherit;
    }
    /* Original pre-tax (before store credit), struck through and muted. Its
       own smaller size + normal weight so it reads as the "was" price next to
       the big highlighted "now" figure. Includes its own $ glyph. */
    .pos-pretax-bar .pretax-orig {
        font-size: 15px; font-weight: 600;
        color: #9C8A55;
        text-decoration: line-through;
        text-decoration-thickness: 2px;
        margin-right: 8px;
        white-space: nowrap;
    }
    /* When store credit is applied, make the reduced (after-credit) figure pop
       so the cashier keys THAT into Clover — deeper mustard + subtle glow. */
    /* Bug #3 (11/10/26): sale has tax-free lines (bag fee etc). Hide the
       single amount and show two: normal key + No Tax key. */
    .pos-pretax-bar.has-split .pretax-amt { display: none; }
    .pos-pretax-bar .clover-split { color: #5A4410; display: none; flex-direction: column; align-items: flex-end; gap: 2px; }
    .pos-pretax-bar .clover-split-row { display: flex; align-items: baseline; gap: 8px; color: #5A4410; white-space: nowrap; }
    .pos-pretax-bar .clover-split-key { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .06em; }
    .pos-pretax-bar .clover-split-amt { font-size: 15px; font-weight: 700; line-height: 1.2; font-variant-numeric: tabular-nums; }
    .pos-pretax-bar .clover-split-main { display: flex; align-items: baseline; gap: 8px; color: #5A4410; white-space: nowrap; }
    .pos-pretax-bar .clover-split-step { font-size: 12px; font-weight: 800; text-transform: uppercase; letter-spacing: .06em; }
    .pos-pretax-bar .clover-split-big { font-size: 26px; font-weight: 800; line-height: 1.1; letter-spacing: -.02em; font-variant-numeric: tabular-nums; }
    .pos-pretax-bar .clover-split-total { border-top: 1px dashed #D9C46A; padding-top: 3px; margin-top: 2px; }
    .pos-pretax-bar.has-credit .pretax-cur,
    .pos-pretax-bar.has-credit #pre_tax_amount {
        color: #7A5A00;
        text-shadow: 0 0 1px rgba(122, 90, 0, .25);
    }

    /* Grand total row */
    .pos-receipt .r-row.grand { padding: 6px 0 2px; }
    .pos-receipt .r-row.grand .label {
        font-weight: 700; color: #1F1B16; font-size: 14px;
        display: flex; flex-direction: column; gap: 1px; align-items: flex-start;
    }
    /* Match the pre-tax hero amount (24px / 800 / tabular-nums) so the two
       bold figures line up visually. */
    .pos-receipt .r-row.grand .amt {
        font-size: 24px; font-weight: 800; letter-spacing: -.02em;
        font-variant-numeric: tabular-nums;
    }

    /* Payment buttons — Cash / Card / More, grid row flush against the grand
       total. Cash green, Card brown (brand), More neutral. Classes & IDs
       preserved from the old pos_form_actions markup so pos.js handlers
       (.pos-express-finalize, #pos-finalize) keep firing untouched. */
    .pos-pay-row {
        display: grid; grid-template-columns: 1fr 1fr auto;
        gap: 8px; margin-top: 12px;
    }
    .pos-pay-btn {
        padding: 10px 14px; border-radius: 7px;
        font-weight: 600; font-size: 13px;
        border: none; cursor: pointer;
        display: inline-flex; align-items: center; justify-content: center; gap: 7px;
        letter-spacing: .02em;
        line-height: 1.2;
    }
    .pos-pay-btn.pay-cash { background: #2F6B3E; color: #fff; }
    .pos-pay-btn.pay-cash:hover, .pos-pay-btn.pay-cash:focus { background: #235530; color: #fff; }
    .pos-pay-btn.pay-card { background: #1F1B16; color: #FAF6EE; }
    .pos-pay-btn.pay-card:hover, .pos-pay-btn.pay-card:focus { background: #0F0A06; color: #FAF6EE; }
    .pos-pay-row.has-split { grid-template-columns: 1fr 1fr 1fr auto; }
    .pos-pay-btn.pay-split { background: #1F4E79; color: #fff; }
    .pos-pay-btn.pay-split:hover, .pos-pay-btn.pay-split:focus { background: #163A5B; color: #fff; }
    .pos-pay-btn.pay-more { background: #fff; color: #1F1B16; border: 1px solid #DFD2B3; }
    .pos-pay-btn.pay-more:hover, .pos-pay-btn.pay-more:focus { background: #F7F1E3; color: #1F1B16; }
    .pos-pay-more { display: inline-block; }

    /* Zak/Sarah 2026-07-03: Whatnot & Discogs sales are paid off-register
       (those platforms collect the money), so finalizing them as "Cash"
       wrote phantom cash into the drawer and inflated the deposit count.
       For those channels we swap the Cash / Card / More trio for a single
       "Complete" button that finalizes as pay_method "other" — bucketed
       out of the cash drawer. Toggled by the .channel-offregister class
       that the channel-picker JS adds below. Hidden by default; we use a
       dedicated display rule (not Bootstrap .hide) so we never fight the
       server-side hide on the Cash/Card buttons. */
    .pos-complete-btn { display: none; }
    .pos-pay-btn.pay-complete { background: #2F6B3E; color: #fff; grid-column: 1 / -1; }
    .pos-pay-btn.pay-complete:hover, .pos-pay-btn.pay-complete:focus { background: #235530; color: #fff; }
    .pos-pay-row.channel-offregister { grid-template-columns: 1fr; }
    .pos-pay-row.channel-offregister .pay-cash,
    .pos-pay-row.channel-offregister .pay-card,
    .pos-pay-row.channel-offregister .pay-split,
    .pos-pay-row.channel-offregister .pos-pay-more { display: none !important; }
    .pos-pay-row.channel-offregister .pos-complete-btn { display: inline-flex !important; }

    /* Sarah 2026-08-26: when applied store credit covers the whole total,
       there's nothing left to charge to Cash/Card and no reason to open
       Multi-pay/Credit-sale — collapse the trio into one "Complete with
       Store Credit" button. Toggled by pos.js (see .store-credit-full on
       .pos-pay-row, driven by apply_store_credit_to_order_totals_display).
       Reverts to normal automatically once the sale finalizes and
       reset_pos_form() removes the class for the next customer. */
    .pos-storecredit-btn { display: none; }
    .pos-pay-row.store-credit-full { grid-template-columns: 1fr; }
    .pos-pay-row.store-credit-full .pay-cash,
    .pos-pay-row.store-credit-full .pay-card,
    .pos-pay-row.store-credit-full .pay-split,
    .pos-pay-row.store-credit-full .pos-pay-more { display: none !important; }
    .pos-pay-row.store-credit-full .pos-storecredit-btn { display: inline-flex !important; }
    .pos-pay-more .dropdown-menu { min-width: 220px; padding: 4px; }
    .pos-pay-more .dropdown-menu .btn-link {
        display: block; width: 100%; text-align: left;
        padding: 8px 14px; font-weight: 500; text-decoration: none; color: #1F1B16;
    }
    .pos-pay-more .dropdown-menu .btn-link:hover { background: #F7F1E3; text-decoration: none; }

    /* Utility row — Recent Transactions + Export Manual Products. Muted
       dashed pills that sit inside the receipt card, visually subordinate
       to the pay row and cancel link. */
    .pos-util-row {
        display: flex; flex-wrap: wrap; gap: 6px;
        justify-content: center;
        margin: 10px 0 0;
        padding-top: 10px;
        border-top: 1px dashed #ECE3CF;
    }
    .pos-util-btn {
        display: inline-flex; align-items: center; gap: 5px;
        padding: 4px 12px;
        background: #FAF6EE;
        border: 1px solid #ECE3CF;
        border-radius: 999px;
        font-size: 11px; font-weight: 500;
        color: #5A5045; text-decoration: none;
        cursor: pointer; line-height: 1.4;
        font-family: inherit;
    }
    .pos-util-btn:hover, .pos-util-btn:focus {
        background: #F7F1E3;
        border-color: #DFD2B3;
        color: #1F1B16;
        text-decoration: none;
    }
    .pos-util-btn i { font-size: 10px; opacity: .7; }

    /* Cancel Sale — subtle text link right under the pay row. */
    .pos-cancel-wrap { text-align: center; margin-top: 8px; }
    .pos-cancel-wrap .pos-cancel-link {
        display: inline-block; background: transparent; border: 0;
        color: #8E8273; font-size: 12px; padding: 4px 8px;
        text-transform: uppercase; letter-spacing: .05em; font-weight: 500;
        cursor: pointer;
    }
    .pos-cancel-wrap .pos-cancel-link:hover { color: #8A3A2E; text-decoration: underline; }

    /* Cashier confirm modals — Sarah 2026-05-06 ask: cash button must
       prompt for amount received and show change owed in big type;
       card button must show the amount to key into Clover. Layered
       BEFORE pos.js's express-finalize via native capture-phase intercept;
       the original submit path is unchanged. */
    .pos-cashier-modal .modal-content {
        border: 0; border-radius: 12px;
        box-shadow: 0 16px 40px rgba(0,0,0,.18);
    }
    .pos-cashier-modal .modal-header {
        background: #1F1B16; color: #FAF6EE;
        border-radius: 12px 12px 0 0;
        padding: 14px 20px; border: 0;
    }
    .pos-cashier-modal .modal-header .modal-title {
        font-weight: 700; letter-spacing: .02em; color: #FAF6EE;
    }
    .pos-cashier-modal .modal-header .close {
        color: #FAF6EE; opacity: .8; text-shadow: none;
    }
    .pos-cashier-modal .modal-body { padding: 22px 24px 18px; }
    .pos-cashier-modal .modal-footer {
        border-top: 1px solid #ECE3CF;
        padding: 12px 20px;
    }
    .pos-cashier-modal .btn-primary {
        background: #2F6B3E; border-color: #2F6B3E;
        font-weight: 600; padding: 10px 18px;
    }
    .pos-cashier-modal .btn-primary:hover,
    .pos-cashier-modal .btn-primary:focus {
        background: #235530; border-color: #235530;
    }
    .pos-cashier-modal .btn-primary:disabled,
    .pos-cashier-modal .btn-primary[disabled] {
        background: #B7B2A8; border-color: #B7B2A8; opacity: 1;
    }

    /* Cash modal */
    .cash-prompt-body .cash-row {
        display: flex; justify-content: space-between; align-items: center;
        padding: 8px 14px; background: #FAF6EE;
        border-radius: 8px; margin-bottom: 14px;
    }
    .cash-prompt-body .cash-label {
        font-size: 13px; font-weight: 600; color: #5A5045;
        text-transform: uppercase; letter-spacing: .05em;
    }
    .cash-prompt-body .cash-amt {
        font-size: 22px; font-weight: 800; color: #1F1B16;
        font-variant-numeric: tabular-nums;
    }
    .cash-prompt-body .cash-input-label {
        display: block; font-size: 13px; font-weight: 600;
        color: #1F1B16; margin: 4px 0 6px;
    }
    .cash-prompt-body .cash-input-wrap {
        position: relative; margin-bottom: 10px;
    }
    .cash-prompt-body .cash-currency {
        position: absolute; left: 14px; top: 50%;
        transform: translateY(-50%); font-size: 22px;
        font-weight: 700; color: #5A5045;
    }
    .cash-prompt-body #cash_prompt_received {
        width: 100%; padding: 12px 14px 12px 32px;
        font-size: 26px; font-weight: 700;
        border: 1px solid #DFD2B3; border-radius: 8px;
        background: #fff; color: #1F1B16;
        font-variant-numeric: tabular-nums;
    }
    .cash-prompt-body #cash_prompt_received:focus {
        outline: 0; border-color: #2F6B3E;
        box-shadow: 0 0 0 3px rgba(47,107,62,.18);
    }
    .cash-prompt-body .cash-quick-row {
        display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 14px;
    }
    .cash-prompt-body .cash-quick-row button {
        flex: 1 1 auto; padding: 8px 10px;
        background: #fff; border: 1px solid #DFD2B3;
        border-radius: 6px; font-size: 13px; font-weight: 600;
        color: #1F1B16; cursor: pointer;
        font-variant-numeric: tabular-nums;
    }
    .cash-prompt-body .cash-quick-row button:hover,
    .cash-prompt-body .cash-quick-row button:focus {
        background: #F7F1E3; border-color: #2F6B3E; color: #2F6B3E;
    }
    .cash-prompt-body .cash-change {
        margin: 8px 0 6px; padding: 14px 18px;
        background: #F7F1E3; border-radius: 10px;
        text-align: center;
    }
    .cash-prompt-body .cash-change.ready { background: #E5F2EA; }
    .cash-prompt-body .cash-change.owed  { background: #FBE9E5; }
    .cash-prompt-body .cash-change-label {
        display: block; font-size: 12px; font-weight: 600;
        text-transform: uppercase; letter-spacing: .06em;
        color: #5A5045; margin-bottom: 4px;
    }
    .cash-prompt-body .cash-change.ready .cash-change-label { color: #235530; }
    .cash-prompt-body .cash-change.owed  .cash-change-label { color: #8A3A2E; }
    .cash-prompt-body .cash-change-amt {
        display: block; font-size: 44px; font-weight: 800;
        letter-spacing: -.02em; color: #1F1B16;
        font-variant-numeric: tabular-nums; line-height: 1.05;
    }
    .cash-prompt-body .cash-change.ready .cash-change-amt { color: #235530; }
    .cash-prompt-body .cash-change.owed  .cash-change-amt { color: #8A3A2E; font-size: 22px; }
    .cash-prompt-body .keep-change-btn {
        display: block; width: 100%; margin: 6px 0 0; padding: 10px 14px;
        background: #fff; border: 1px solid #DFD2B3; border-radius: 8px;
        font-size: 14px; font-weight: 600; color: #1F1B16; cursor: pointer;
    }
    .cash-prompt-body .keep-change-btn.on {
        background: #E3F0FB; border-color: #6FA8DC; color: #1F4E79;
    }
    .cash-prompt-body .cash-reminder {
        margin-top: 10px; padding: 10px 14px;
        background: #FFF8E1; border: 1px solid #F5E2A5;
        border-radius: 8px; font-size: 13px; color: #6B5417;
        text-align: center; font-weight: 600;
    }

    /* Card modal — two stacked blocks:
       1) KEY row  = the pre-tax number the cashier types into Clover
          (mustard "Clover" box, big + prominent = the action).
       2) VERIFY row = the post-tax total Clover should display once it
          adds tax (lighter, smaller = the check). */
    .card-prompt-body { text-align: center; }
    .card-prompt-body .card-clover-row {
        background: #FDF6E3; border: 2px solid #E9C766;
        border-radius: 12px; padding: 16px 18px; margin-bottom: 10px;
    }
    .card-prompt-body .card-instr {
        font-size: 14px; font-weight: 700; color: #6B5417;
        text-transform: uppercase; letter-spacing: .04em; margin-bottom: 6px;
    }
    .card-prompt-body .card-amt {
        font-size: 52px; font-weight: 800; color: #1F1B16;
        letter-spacing: -.02em; font-variant-numeric: tabular-nums; line-height: 1;
    }
    .card-prompt-body .card-amt-tag {
        font-size: 12px; font-weight: 700; color: #A08B4A;
        text-transform: uppercase; letter-spacing: .08em; margin-top: 4px;
    }
    .card-prompt-body .card-verify-row {
        padding: 12px 18px; margin-bottom: 14px;
        border: 1px dashed #D8CEB8; border-radius: 10px; background: #FBFAF6;
    }
    .card-prompt-body .card-verify-instr {
        font-size: 13px; font-weight: 600; color: #5A5045; margin-bottom: 4px;
    }
    .card-prompt-body .card-verify-amt {
        font-size: 30px; font-weight: 800; color: #4A4034;
        font-variant-numeric: tabular-nums; line-height: 1;
    }
    .card-prompt-body .card-verify-row .card-amt-tag { color: #8A8172; }
    .card-prompt-body .card-reminder {
        padding: 10px 14px;
        background: #FFF8E1; border: 1px solid #F5E2A5;
        border-radius: 8px; font-size: 13px; color: #6B5417;
        font-weight: 600;
    }
</style>

<div class="pos_form_totals">
    <input type="hidden" name="store_credit_used_amount" id="store_credit_used_amount" value="0">
    {{-- Cash the customer told us to keep (store money, not a tip). Set by the cash popup. --}}
    <input type="hidden" name="kept_change" id="kept_change" value="0">

    {{-- Hidden inputs pos.js reads when calculating discount / tax / shipping.
         These used to live in the old pos_details.blade.php, which the
         redesign replaced. Without them, pos_discount() returns NaN,
         which zeros out pre-tax / tax / total. Keep them as hidden form
         fields (functional contract with pos.js), even though the user-
         facing Edit modals own the real UI. --}}
    <input type="hidden" name="discount_type" id="discount_type" value="@if(empty($edit)){{'percentage'}}@else{{$transaction->discount_type}}@endif" data-default="percentage">
    <input type="hidden" name="discount_amount" id="discount_amount" value="@if(empty($edit)){{@num_format($business_details->default_sales_discount)}}@else{{@num_format($transaction->discount_amount)}}@endif" data-default="{{$business_details->default_sales_discount}}">
    <input type="hidden" name="discount_reason" id="discount_reason" value="@if(empty($edit)){{''}}@else{{$transaction->discount_reason ?? ''}}@endif">
    <input type="hidden" name="rp_redeemed" id="rp_redeemed" value="@if(empty($edit)){{'0'}}@else{{$transaction->rp_redeemed}}@endif">
    <input type="hidden" name="rp_redeemed_amount" id="rp_redeemed_amount" value="@if(empty($edit)){{'0'}}@else{{$transaction->rp_redeemed_amount}}@endif">
    <input type="hidden" name="tax_rate_id" id="tax_rate_id" value="@if(empty($edit)){{$business_details->default_sales_tax}}@else{{$transaction->tax_id}}@endif" data-default="{{$business_details->default_sales_tax}}">
    <input type="hidden" name="tax_calculation_amount" id="tax_calculation_amount" value="@if(empty($edit)){{@num_format($business_details->tax_calculation_amount)}}@else{{@num_format(optional($transaction->tax)->amount)}}@endif" data-default="{{$business_details->tax_calculation_amount}}">
    <input type="hidden" name="shipping_details" id="shipping_details" value="@if(empty($edit)){{""}}@else{{$transaction->shipping_details}}@endif" data-default="">
    <input type="hidden" name="shipping_address" id="shipping_address" value="@if(empty($edit)){{""}}@else{{$transaction->shipping_address}}@endif">
    <input type="hidden" name="shipping_status" id="shipping_status" value="@if(empty($edit)){{""}}@else{{$transaction->shipping_status}}@endif">
    <input type="hidden" name="delivered_to" id="delivered_to" value="@if(empty($edit)){{""}}@else{{$transaction->delivered_to}}@endif">
    <input type="hidden" name="shipping_charges" id="shipping_charges" value="@if(empty($edit)){{@num_format(0.00)}}@else{{@num_format($transaction->shipping_charges)}}@endif" data-default="0.00">
    @if(empty($pos_settings['amount_rounding_method']) || $pos_settings['amount_rounding_method'] <= 0)
    <input type="hidden" name="round_off_amount" id="round_off_amount" value="0">
    @endif

    <div class="pos-tot-block">
        {{-- Sale flags row — Store Credit chip (when applicable). "Mark as
             Whatnot" moved up into the cart/scan area (pos_form.blade.php)
             since it's a cart-scope flag, not a totals-scope one. --}}
        <div class="pos-tot-flags">
            @if(!empty($pos_settings['enable_plastic_bag_charge']))
            {{-- Hidden but kept so pos.js can read #bag_chip / #add_plastic_bag / #plastic_bag_price. --}}
            <label id="bag_chip" style="display:none;">
                <input type="checkbox" id="add_plastic_bag" name="add_plastic_bag" value="1" checked>
                <span id="plastic_bag_price_display">(${{ number_format($pos_settings['plastic_bag_price'] ?? 0.10, 2) }})</span>
                <input type="hidden" id="plastic_bag_price" value="{{ $pos_settings['plastic_bag_price'] ?? 0.10 }}">
            </label>
            @endif
            <div id="pos_store_credit_row" class="pos-tot-chip store-credit" style="display:none; cursor:default;">
                <span id="pos_store_credit_label">Store credit:</span>
                <span id="pos_store_credit_amount" style="font-weight:700;">$0.00</span>
                <button type="button" class="edit" id="btn_use_store_credit">Use it</button>
                <button type="button" class="edit" id="btn_remove_store_credit" style="display:none;">&times; Remove</button>
            </div>
            <span id="pos_store_credit_hint" style="display:none; align-self:center; font-size:11px; color:#14532d; font-style:italic;">
                Now click <strong>Cash</strong> (or <strong>Credit Sale</strong> for tab) to finalize.
            </span>
        </div>

        <div class="pos-receipt">
            {{-- Discount row — hidden unless a discount is applied.
                 When zero, the '+ Add discount' chip below takes its place. --}}
            @if($is_discount_enabled)
            <div class="r-row r-adjust-row" id="pos-discount-row">
                <span class="label">
                    Discount
                    <span class="adj-discount-wrap" id="adj-discount-wrap">
                        <button type="button" class="edit" id="adj-discount-toggle" aria-haspopup="true" aria-expanded="false"><i class="fa fa-pencil-alt"></i> Edit ▾</button>
                        <div class="adj-discount-menu" role="menu">
                            <button type="button" id="pos-manual-discount"><i class="fa fa-percent"></i> Manual discount</button>
                            <button type="button" id="pos-preset-discount"><i class="fa fa-tags"></i> Preset discount</button>
                            @if(\Carbon\Carbon::now('America/Los_Angeles')->toDateString() === '2026-11-27')
                                <button type="button" id="pos-bf-used-20"><i class="fa fa-tags"></i> Black Friday: 20% off used</button>
                            @endif
                            @if($edit_discount)
                                <button type="button" id="pos-edit-discount" data-toggle="modal" data-target="#posEditDiscountModal"><i class="fa fa-edit"></i> @lang('sale.edit_discount')</button>
                            @endif
                        </div>
                    </span>
                </span>
                <span class="amt">− $<span id="total_discount">0</span></span>
            </div>
            @endif

            {{-- Shipping row — hidden unless shipping is applied. --}}
            <div class="r-row r-adjust-row" id="pos-shipping-row">
                <span class="label">
                    Shipping
                    <button type="button" class="edit" title="@lang('sale.shipping')" data-toggle="modal" data-target="#posShippingModal"><i class="fa fa-pencil-alt"></i> Edit</button>
                </span>
                <span class="amt">+ $<span id="shipping_charges_amount">0</span></span>
            </div>

            {{-- "+ Add discount / + Add shipping" chips. Only render when
                 the corresponding row is hidden (zero). JS below toggles
                 visibility based on the computed totals. --}}
            <div class="r-adjust-cta" id="pos-adjust-cta">
                @if($is_discount_enabled)
                <button type="button" class="r-adjust-chip" id="pos-add-discount" aria-label="Add a discount to this sale">
                    <i class="fa fa-plus"></i> Add discount
                </button>
                @endif
                <button type="button" class="r-adjust-chip" id="pos-add-shipping" data-toggle="modal" data-target="#posShippingModal" aria-label="Add shipping to this sale">
                    <i class="fa fa-plus"></i> Add shipping
                </button>
                @if(!empty($pos_settings['enable_plastic_bag_charge']))
                {{-- Bag-fee visible toggle with stepper. Sits next to the
                     Add-discount / Add-shipping chips per Sarah 2026-04-22.
                     Still linked to hidden #add_plastic_bag via pos.js. --}}
                <label class="bag-toggle" id="bag-toggle-visible">
                    <input type="checkbox" id="bag-toggle-checkbox" checked>
                    <span>Bag Fee</span>
                    <div class="bag-stepper" onclick="event.preventDefault();">
                        <button type="button" id="bag-step-minus" aria-label="Remove a bag">−</button>
                        <span class="bag-count" id="bag-count">1</span>
                        <button type="button" id="bag-step-plus" aria-label="Add a bag">+</button>
                    </div>
                    <span>· $<span id="bag-total-visible">{{ number_format($pos_settings['plastic_bag_price'] ?? 0.10, 2) }}</span></span>
                </label>
                @endif
            </div>

            {{-- Packing (only when types_of_service module is enabled) --}}
            @if(in_array('types_of_service', $enabled_modules))
            <div class="r-row">
                <span class="label">
                    Packing
                    <button type="button" class="edit service_modal_btn"><i class="fa fa-pencil-alt"></i> Edit</button>
                </span>
                <span class="amt">+ $<span id="packing_charge_text">0</span></span>
            </div>
            @endif

            {{-- Bag-fee receipt row removed per Sarah 2026-04-22 — the chip
                 in the adjustments row already shows count + amount, so the
                 duplicate line under Subtotal was redundant. #bag-fee-amount
                 and #pos-bag-fee-row kept as a hidden placeholder because
                 pos.js still writes the computed value into them. --}}
            @if(!empty($pos_settings['enable_plastic_bag_charge']))
            <div id="pos-bag-fee-row" style="display:none;">
                <span id="bag-fee-muted-label"></span>
                <span id="bag-fee-amount">{{ number_format($pos_settings['plastic_bag_price'] ?? 0.10, 2) }}</span>
            </div>
            @endif

            {{-- Round off (only when enabled) --}}
            @if(!empty($pos_settings['amount_rounding_method']) && $pos_settings['amount_rounding_method'] > 0)
            <div class="r-row">
                <span class="label" id="round_off">Round off</span>
                <span class="amt"><span id="round_off_text">0</span><input type="hidden" name="round_off_amount" id="round_off_amount" value=0></span>
            </div>
            @endif

            <div class="divider"></div>

            {{-- Subtotal (item subtotal, bold, with items count chip inline) --}}
            <div class="r-row subtotal">
                <span class="label">
                    Subtotal
                    <span class="items-inline"><span class="total_quantity">0</span> items</span>
                </span>
                <span class="amt">$<span class="price_total">0</span></span>
            </div>

            {{-- Pre-Tax → Clover — full-width hero bar. #pre_tax_amount is
                 populated by pos.js (pre-tax after discount/shipping/packing
                 — the exact value Clover expects). --}}
            <div class="pos-pretax-bar" title="Type this amount into the Clover terminal">
                <div class="pretax-label">
                    <span>Pre-Tax → Clover</span>
                    <span class="pretax-sub">Type this amount into the Clover terminal</span>
                </div>
                <div class="pretax-amt">
                    {{-- Shown only when store credit is applied: the pre-tax
                         amount BEFORE the deduction, struck through, so the
                         cashier can see what changed and key the reduced
                         (highlighted) number into Clover. Populated by
                         apply_store_credit_to_order_totals_display() in pos.js. --}}
                    <span class="pretax-orig" id="pre_tax_original" style="display:none;"></span>
                    <span class="pretax-cur">$</span><span id="pre_tax_amount">0.00</span>
                </div>
                <div class="clover-split" id="clover_split">
                    <span class="clover-split-big">$<span id="clover_split_taxed">0.00</span></span>
                </div>
            </div>

            {{-- Tax row --}}
            <div class="r-row @if($pos_settings['disable_order_tax'] != 0) hide @endif">
                <span class="label">
                    Tax
                    <button type="button" class="edit" title="@lang('sale.edit_order_tax')" data-toggle="modal" data-target="#posEditOrderTaxModal" id="pos-edit-tax"><i class="fa fa-pencil-alt"></i> Edit</button>
                    <span class="rate" id="tax_rate_display"></span>
                    <span class="rate hide" id="order_tax_rate_label"></span>
                </span>
                <span class="amt">+ $<span id="order_tax_display">0</span><span id="order_tax" style="display:none;">@if(empty($edit)) 0 @else {{$transaction->tax_amount}} @endif</span></span>
            </div>

            <div class="divider"></div>

            {{-- Grand total --}}
            <div class="r-row grand">
                <span class="label">Total + Tax</span>
                <span class="amt">$<span id="total_payable">0</span></span>
            </div>
        </div>
        @php
            $has_split_btn = array_key_exists('cash', $payment_types) && array_key_exists('card', $payment_types);
        @endphp
        <div class="pos-pay-row @if($has_split_btn) has-split @endif">
            <button type="button"
                class="pos-pay-btn pay-cash pos-express-finalize @if($pos_settings['disable_express_checkout'] != 0 || !array_key_exists('cash', $payment_types)) hide @endif"
                data-pay_method="cash"
                title="@lang('tooltip.express_checkout')">
                <i class="fas fa-money-bill-alt"></i> Cash
            </button>
            <button type="button"
                class="pos-pay-btn pay-card pos-express-finalize @if(!array_key_exists('card', $payment_types)) hide @endif"
                data-pay_method="card"
                title="@lang('lang_v1.tooltip_express_checkout_card')">
                <i class="fas fa-credit-card"></i> Card
            </button>
            {{-- Split Cash + Card (2026-11-18, moved out of More 2026-12-30:
                 cashiers missed it there and rang the whole sale on card).
                 Opens a 1-box prompt: type the cash, the card part fills in. --}}
            @if($has_split_btn)
            <button type="button" class="pos-pay-btn pay-split" id="pos-split-cash-card" title="Customer pays part cash, rest on card">
                <i class="fas fa-random"></i> Split
            </button>
            @endif
            <div class="dropup pos-pay-more">
                <button type="button" class="pos-pay-btn pay-more dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                    <i class="fa fa-ellipsis-h"></i> More <span class="caret"></span>
                </button>
                <ul class="dropdown-menu dropdown-menu-right">
                    {{-- Gift Card (2026-12-17): type 1-3 gift card codes; each is
                         checked live, the balances come off the total, and the
                         rest goes on cash or card. Writes one "Gift Card"
                         (custom_pay_2) payment row per code; SellPosController::
                         redeemGiftCardPayments takes the money off each card. --}}
                    @if(array_key_exists('custom_pay_2', $payment_types))
                    <li style="list-style:none;">
                        <button type="button" class="btn btn-link" id="pos-gift-card" title="Customer pays with 1, 2 or 3 gift cards">
                            <i class="fas fa-gift" style="color:#B45309;"></i> <strong>Gift Card</strong>
                        </button>
                    </li>
                    @endif
                    {{-- Zelle / Venmo (2026-12-24): custom_pay_3 / custom_pay_4. Asks
                         for the sender, the confirmation number and who saw the
                         money arrive before the sale can finish. --}}
                    @foreach(['custom_pay_3' => 'Zelle', 'custom_pay_4' => 'Venmo'] as $p2p_key => $p2p_name)
                    @if(array_key_exists($p2p_key, $payment_types))
                    <li style="list-style:none;">
                        <button type="button" class="btn btn-link pos-p2p-pay" data-method="{{ $p2p_key }}" data-name="{{ $p2p_name }}" data-pay-to="{{ config('constants.pos_pay_to.' . strtolower($p2p_name)) }}" title="Customer pays with {{ $p2p_name }}">
                            <i class="fas fa-mobile-alt" style="color:#5B21B6;"></i> <strong>{{ $p2p_name }}</strong>
                        </button>
                    </li>
                    @endif
                    @endforeach
                    <li style="list-style:none;">
                        <button type="button" class="btn btn-link" id="pos-finalize" title="@lang('lang_v1.tooltip_checkout_multi_pay')">
                            <i class="fas fa-money-check-alt text-primary"></i> Other split (advanced)
                        </button>
                    </li>
                    @if(empty($pos_settings['disable_credit_sale_button']))
                    <li style="list-style:none;">
                        <button type="button" class="btn btn-link pos-express-finalize" data-pay_method="credit_sale" title="@lang('lang_v1.tooltip_credit_sale')">
                            <i class="fas fa-check text-purple"></i> @lang('lang_v1.credit_sale')
                        </button>
                    </li>
                    @endif
                </ul>
            </div>

            {{-- Off-register "Complete" button — shown only for Whatnot /
                 Discogs channel sales (see .channel-offregister toggle in the
                 script below). Finalizes as pay_method "other" so the sale
                 stays out of the cashier's cash drawer / deposit math. Not
                 intercepted by the cash/card cashier-confirm modals since its
                 data-pay_method is neither "cash" nor "card". --}}
            <button type="button"
                class="pos-pay-btn pay-complete pos-complete-btn pos-express-finalize"
                id="pos-complete-offregister"
                data-pay_method="other"
                title="Complete this off-register sale (Whatnot / Discogs)">
                <i class="fas fa-check"></i> Complete
            </button>

            {{-- Store-credit-full "Complete" button — replaces Cash / Card / More
                 when the applied store credit covers the whole total (see
                 .store-credit-full toggle in pos.js, driven by
                 apply_store_credit_to_order_totals_display). Finalizes as
                 pay_method "store_credit" so pos.js submits the existing
                 `advance` payment row as-is instead of overwriting it with
                 cash/card — see the .pos-express-finalize handler. --}}
            <button type="button"
                class="pos-pay-btn pay-complete pos-storecredit-btn pos-express-finalize"
                id="pos-complete-storecredit"
                data-pay_method="store_credit"
                title="Complete this sale using store credit">
                <i class="fas fa-wallet"></i> Complete with Store Credit
            </button>
        </div>

        @if(empty($edit))
        <div class="pos-cancel-wrap">
            <button type="button" class="pos-cancel-link" id="pos-cancel"><i class="fas fa-times"></i> Cancel Sale</button>
        </div>
        @endif

        {{-- Utility row: Recent Transactions + Export Manual Products.
             Tucked subtly inside the receipt card instead of on a separate
             bar below, per Sarah's 2026-04-21 ask. --}}
        <div class="pos-util-row">
            @if(!isset($pos_settings['hide_recent_trans']) || $pos_settings['hide_recent_trans'] == 0)
            <button type="button" class="pos-util-btn" data-toggle="modal" data-target="#recent_transactions_modal" id="recent-transactions">
                <i class="fas fa-clock"></i> Recent transactions
            </button>
            @endif
            <a href="{{ route('pos.exportManualProducts') }}" class="pos-util-btn" title="Export manually added products from POS">
                <i class="fas fa-file-excel"></i> Export manual products
            </a>
            @if(empty($edit))
            {{-- Holds (Jon 2026-10-23): cart items go to the hold bin. Script in _holds_pos. --}}
            <button type="button" class="pos-util-btn" id="pos-hold-items" title="Put the items in the cart on hold for a customer or employee">
                <i class="fas fa-pause-circle"></i> Hold
            </button>
            @endif
        </div>

        <script>
        /* Discount dropdown + tax-rate display + bag stepper — runs inline
           but waits for jQuery since jQuery loads at the bottom of the layout. */
        (function runWhenReady(attempts) {
            if (typeof jQuery === 'undefined') {
                if ((attempts || 0) > 300) return;
                return setTimeout(function () { runWhenReady((attempts || 0) + 1); }, 50);
            }
            jQuery(function ($) {
                // Discount dropdown (Manual / Preset)
                $(document).on('click', '#adj-discount-toggle', function (e) {
                    e.stopPropagation();
                    $('#adj-discount-wrap').toggleClass('open');
                    $(this).attr('aria-expanded', $('#adj-discount-wrap').hasClass('open') ? 'true' : 'false');
                });
                $(document).on('click', function (e) {
                    if (!$(e.target).closest('#adj-discount-wrap').length) {
                        $('#adj-discount-wrap').removeClass('open');
                        $('#adj-discount-toggle').attr('aria-expanded', 'false');
                    }
                });
                $(document).on('click', '#pos-manual-discount, #pos-preset-discount, #pos-edit-discount', function () {
                    $('#adj-discount-wrap').removeClass('open');
                });

                // Tax rate display (e.g. "(9.75%)"). Sources: #tax_calculation_amount
                // input + the selected <option> text on the tax modal.
                function updateTaxRateLabel() {
                    var rate = null;
                    var calc = parseFloat($('#tax_calculation_amount').val());
                    if (!isNaN(calc) && calc > 0) rate = calc;
                    var $opt = $('#order_tax_modal option:selected');
                    if ($opt.length) {
                        var m = ($opt.text() || '').match(/([\d.]+)\s*%/);
                        if (m && m[1]) rate = parseFloat(m[1]);
                    }
                    var label = (rate !== null && !isNaN(rate) && rate > 0) ? '(' + rate + '%)' : '';
                    $('#tax_rate_display, #order_tax_rate_label').text(label);
                }
                updateTaxRateLabel();
                $(document).on('change', '#order_tax_modal, #tax_rate_id, #tax_calculation_amount', updateTaxRateLabel);
                $(document).on('hidden.bs.modal', '#posEditOrderTaxModal', updateTaxRateLabel);

                // Bag-fee visible toggle + stepper. Syncs state to the hidden
                // #add_plastic_bag checkbox and updates the plastic-bag row in
                // the cart table (which is what pos.js reads for totals).
                var $bagToggle = $('#bag-toggle-checkbox');
                var $addBag = $('#add_plastic_bag');
                var $bagCount = $('#bag-count');
                var $bagTotalVis = $('#bag-total-visible');
                var $bagFeeAmount = $('#bag-fee-amount');
                var $bagFeeMutedLabel = $('#bag-fee-muted-label');
                var bagPrice = parseFloat($('#plastic_bag_price').val()) || 0.10;

                function getBagQty() {
                    var $qty = $('#pos_table tbody tr[data-plastic-bag="true"] input.input_quantity');
                    if (!$qty.length) return parseInt($bagCount.text(), 10) || 1;
                    return parseInt($qty.val(), 10) || 1;
                }
                function setBagQty(n) {
                    if (n < 1) n = 1;
                    if (n > 20) n = 20;
                    $bagCount.text(n);
                    var total = (n * bagPrice).toFixed(2);
                    $bagTotalVis.text(total);
                    $bagFeeAmount.text(total);
                    $bagFeeMutedLabel.text('(' + n + ' bag' + (n === 1 ? '' : 's') + ')');
                    var $qty = $('#pos_table tbody tr[data-plastic-bag="true"] input.input_quantity');
                    // Must not .trigger('change'/'input') when the value is unchanged:
                    // a delegated handler below calls setBagQty on that same input's
                    // change/input — re-triggering synchronously freezes the tab.
                    if ($qty.length) {
                        var cur = parseInt(String($qty.val()).replace(/[^\d\-]/g, ''), 10);
                        if (isNaN(cur)) cur = 0;
                        if (cur !== n) {
                            $qty.val(n).trigger('change').trigger('input');
                        }
                    }
                }
                function refreshBagRow() {
                    var on = $bagToggle.is(':checked');
                    // #pos-bag-fee-row is a hidden placeholder now (receipt
                    // row was removed); pos.js still reads #bag-fee-amount.
                    $addBag.prop('checked', on).trigger('change');
                    if (on) setBagQty(getBagQty());
                }

                $bagToggle.on('change', refreshBagRow);
                $('#bag-step-minus').on('click', function (e) { e.preventDefault(); e.stopPropagation(); setBagQty(getBagQty() - 1); });
                $('#bag-step-plus').on('click', function (e) { e.preventDefault(); e.stopPropagation(); setBagQty(getBagQty() + 1); });
                $(document).on('change input', '#pos_table tbody tr[data-plastic-bag="true"] input.input_quantity', function () {
                    setBagQty(getBagQty());
                });
                setTimeout(refreshBagRow, 300);

                // Sarah 2026-04-22: #is_whatnot is now a hidden input kept
                // in sync by the Channel picker (pos_form.blade.php). No
                // visual chip to light up anymore — the Channel pill
                // handles its own active state.

                // + Add discount / + Add shipping — hide the real receipt
                // row until the cashier applies a non-zero value. Cuts clutter
                // on the 99% of sales that don't use either. Re-runs every
                // time pos.js recomputes totals (invoice_total_calculated).
                function parseAmt(txt) {
                    var n = parseFloat(String(txt || '0').replace(/[^0-9.\-]/g, ''));
                    return isNaN(n) ? 0 : n;
                }
                function syncAdjustRows() {
                    var discount = parseAmt($('#total_discount').text());
                    var shipping = parseAmt($('#shipping_charges_amount').text());
                    var $discountRow = $('#pos-discount-row');
                    var $shippingRow = $('#pos-shipping-row');
                    $discountRow.toggleClass('r-hidden', discount === 0);
                    $shippingRow.toggleClass('r-hidden', shipping === 0);

                    // CTA chips: hide each when its row is already visible.
                    var $cta = $('#pos-adjust-cta');
                    $('#pos-add-discount').toggle(discount === 0);
                    $('#pos-add-shipping').toggle(shipping === 0);
                    var anyChipVisible = $cta.children(':visible').length > 0;
                    $cta.toggleClass('r-hidden', !anyChipVisible);
                }
                syncAdjustRows();
                $(document).on('invoice_total_calculated', syncAdjustRows);
                // Also resync after the discount / shipping modals close,
                // since pos.js may update totals before the event fires.
                $(document).on('hidden.bs.modal', '#posEditDiscountModal, #posShippingModal', function () {
                    setTimeout(syncAdjustRows, 100);
                });

                // "+ Add discount" chip opens the same Manual/Preset
                // dropdown that the inline Edit button opens, so cashiers
                // don't have to learn two entry points.
                $(document).on('click', '#pos-add-discount', function (e) {
                    e.preventDefault();
                    $('#pos-discount-row').removeClass('r-hidden');
                    $('#adj-discount-toggle').trigger('click');
                });

                // Sarah 2026-04-22: "apply that cute ding sound [on cash] on
                // all button sounds please". Sarah 2026-05-15: routed
                // through window.playNivessaDing (defined in common.js) —
                // a gentle Web Audio sine chime instead of success.mp3,
                // which was too loud at the register. 250ms debounce
                // prevents stacking when a button click is followed by a
                // toastr.success (which also dings).
                var lastDing = 0;
                function pingDing() {
                    var now = Date.now();
                    if (now - lastDing < 250) return;
                    lastDing = now;
                    if (typeof window.playNivessaDing === 'function') {
                        window.playNivessaDing();
                    }
                }
                // Scoped to the POS action surfaces (quick-add tiles, pay
                // buttons, adjustment chips, bag toggle, customer CTAs) so
                // we don't ding on every tiny stepper click or modal close.
                $(document).on('click',
                    '.pos-quick-tile, .pos-pay-btn, .r-adjust-chip, ' +
                    '.bag-toggle, .add_new_customer, #pos-finalize, ' +
                    '#clear_customer_btn, #view_customer_details_btn, ' +
                    '.pos_add_quick_product, #pos_cancel_btn',
                    pingDing
                );

                /* Sarah 2026-05-06: cash + card cashier-confirm prompts.
                   Native capture-phase intercept fires BEFORE pos.js's
                   bubble-phase handler at pos.js:1239. On confirm we
                   call .click() on the original button with a bypass
                   flag so the second pass falls through to pos.js
                   untouched — submit path is identical to today.
                   Also covers the express-checkout keyboard shortcut
                   (keyboard_shortcuts.blade.php), which now dispatches
                   a native click event instead of a jQuery .trigger. */
                function readTotalDue() {
                    var raw = ($('#total_payable').text() || '0');
                    var n = parseFloat(String(raw).replace(/[^0-9.\-]/g, ''));
                    return isNaN(n) ? 0 : n;
                }
                function fmtMoney(n) {
                    if (isNaN(n) || n === null) n = 0;
                    return '$' + Number(n).toFixed(2);
                }
                function hasItemsInCart() {
                    return $('table#pos_table tbody').find('.product_row:not([data-plastic-bag="true"])').length > 0;
                }
                function buildQuickBills(total) {
                    var out = [];
                    out.push({ label: 'Exact', value: total });
                    var ladder = [5, 10, 20, 50, 100];
                    ladder.forEach(function (step) {
                        var rounded = Math.ceil(total / step) * step;
                        if (rounded > total && !out.some(function (s) { return Math.abs(s.value - rounded) < 0.005; })) {
                            out.push({ label: fmtMoney(rounded), value: rounded });
                        }
                    });
                    [20, 40, 60, 80, 100].forEach(function (b) {
                        if (b > total && !out.some(function (s) { return Math.abs(s.value - b) < 0.005; })) {
                            out.push({ label: '$' + b, value: b });
                        }
                    });
                    out = out.slice(0, 6);
                    var html = out.map(function (s) {
                        return '<button type="button" data-amount="' + s.value.toFixed(2) + '">' + s.label + '</button>';
                    }).join('');
                    $('#cash_quick_buttons').html(html);
                }
                function recalcChange() {
                    var total = readTotalDue();
                    var raw = $('#cash_prompt_received').val();
                    var received = parseFloat(raw);
                    var $block = $('#cash_change_block');
                    var $amt = $('#cash_change_amt');
                    var $label = $('#cash_change_label');
                    var $confirm = $('#cash_prompt_confirm');
                    if (raw === '' || isNaN(received) || received <= 0) {
                        $amt.text(fmtMoney(0));
                        $label.text('Change to give');
                        $block.removeClass('ready owed');
                        $confirm.prop('disabled', true);
                        return;
                    }
                    var change = Math.round((received - total) * 100) / 100;
                    if (change > 0) {
                        $('#keep_change_btn').show();
                    } else {
                        setKeepChange(false);
                        $('#keep_change_btn').hide();
                    }
                    if (change >= 0) {
                        var kept = $('#keep_change_btn').hasClass('on');
                        $amt.text(fmtMoney(kept ? 0 : change));
                        $label.text(kept ? 'Customer kept ' + fmtMoney(change) + ', no change to give' : 'Change to give');
                        $('#kept_change').val(kept ? change.toFixed(2) : '0');
                        $block.addClass('ready').removeClass('owed');
                        $confirm.prop('disabled', false);
                    } else {
                        $amt.text(fmtMoney(Math.abs(change)));
                        $label.text('Still owed');
                        $block.addClass('owed').removeClass('ready');
                        $confirm.prop('disabled', true);
                    }
                }
                // "Keep the change": the extra cash stays in the drawer as
                // store money. Server logs it as drawer cash on this sale.
                function setKeepChange(on) {
                    $('#keep_change_btn').toggleClass('on', !!on)
                        .text(on ? 'Customer kept the change (tap to undo)' : 'Customer said keep the change');
                    $('#cash_prompt_reminder').toggle(!on);
                    if (!on) { $('#kept_change').val('0'); }
                }
                $(document).on('click', '#keep_change_btn', function () {
                    setKeepChange(!$(this).hasClass('on'));
                    recalcChange();
                });
                // Any other way of paying clears it so it never carries over.
                $(document).on('click', '#pos-finalize, #pos-split-cash-card, #pos-gift-card, .pos-p2p-pay, .pos-express-finalize[data-pay_method="card"], .pos-express-finalize[data-pay_method="other"], .pos-express-finalize[data-pay_method="store_credit"], .pos-express-finalize[data-pay_method="credit_sale"]', function () {
                    $('#kept_change').val('0');
                });
                function openCashPrompt(btn) {
                    var total = readTotalDue();
                    $('#cash_prompt_total').text(fmtMoney(total));
                    $('#cash_prompt_received').val('');
                    $('#cash_change_amt').text(fmtMoney(0));
                    $('#cash_change_label').text('Change to give');
                    $('#cash_change_block').removeClass('ready owed');
                    $('#cash_prompt_confirm').prop('disabled', true);
                    setKeepChange(false);
                    $('#keep_change_btn').hide();
                    buildQuickBills(total);
                    $('#cash_prompt_confirm').off('click.cashier').on('click.cashier', function () {
                        btn._cashierBypass = true;
                        $('#cash_prompt_modal').modal('hide');
                        setTimeout(function () { btn.click(); }, 60);
                    });
                    $('#cash_prompt_modal').modal('show');
                    setTimeout(function () { $('#cash_prompt_received').trigger('focus'); }, 250);
                }
                function readPreTax() {
                    var raw = ($('#pre_tax_amount').text() || '0');
                    var n = parseFloat(String(raw).replace(/[^0-9.\-]/g, ''));
                    return isNaN(n) ? 0 : n;
                }
                function openCardPrompt(btn) {
                    var total = readTotalDue();
                    $('#card_prompt_pretax').text(fmtMoney(readPreTax()));
                    // Bug #3: tax-free part goes on Clover's No Tax key.
                    if ($('.pos-pretax-bar').hasClass('has-split')) {
                        $('#card_prompt_pretax').text('$' + $('#clover_split_taxed').text());
                    }
                    $('#card_prompt_notax').hide();
                    // Clover rounds tax up a cent; tell the customer Clover's number.
                    try { if (typeof update_clover_split === 'function') { update_clover_split(); } } catch (e) {}
                    $('#card_prompt_total').text(fmtMoney(window.__clover_after_tax || total));
                    $('#card_prompt_confirm').off('click.cashier').on('click.cashier', function () {
                        // Tell the show.bs.modal hook to suppress
                        // pos.js's #card_details_modal and submit directly
                        // (Clover already approved — no card details needed
                        // from the cashier).
                        window._cashier_card_auto_finish = true;
                        btn._cashierBypass = true;
                        $('#card_prompt_modal').modal('hide');
                        setTimeout(function () { btn.click(); }, 60);
                        // Safety: clear the flag if pos.js validation
                        // bailed and the modal never tried to show.
                        setTimeout(function () {
                            window._cashier_card_auto_finish = false;
                        }, 2000);
                    });
                    $('#card_prompt_modal').modal('show');
                    try { setupCloverPay(btn); } catch (e) {}
                }
                // ---- Pay on Clover ------------------------------------------
                // Sends the ERP's after-tax total to this store's Flex. Any
                // failure leaves the normal manual flow in place.
                var cloverPayBusy = false;
                function cloverPayLoc() { return $('input#location_id').val(); }
                function cloverPayMsg(t) { $('#clover_pay_msg').text(t || ''); }
                function cloverPayFinish(btn, paymentId) {
                    try { $('#card_transaction_number').val(paymentId); } catch (e) {}
                    window.__clover_rest_payment_id = paymentId;
                    cloverPayMsg('Approved on Clover. Finishing the sale...');
                    setTimeout(function () { $('#card_prompt_confirm').trigger('click'); }, 400);
                }
                function setupCloverPay(btn) {
                    $('#clover_pay_box').hide();
                    $('#clover_pay_send').prop('disabled', false).show();
                    $('#clover_pay_cancel').hide();
                    cloverPayMsg('');
                    window.__clover_rest_payment_id = null;
                    $.ajax({ url: '/pos/clover-pay/status', data: { location_id: cloverPayLoc() }, dataType: 'json', timeout: 5000 })
                        .done(function (r) { if (r && r.enabled) { $('#clover_pay_box').show(); } });
                    $('#clover_pay_send').off('click.cp').on('click.cp', function () {
                        if (cloverPayBusy) { return; }
                        cloverPayBusy = true;
                        var amount = window.__clover_after_tax || readTotalDue();
                        var ext = 'NV' + Date.now().toString(36).toUpperCase() + Math.random().toString(36).slice(2, 6).toUpperCase();
                        $('#clover_pay_send').prop('disabled', true);
                        $('#clover_pay_cancel').show();
                        cloverPayMsg('Sent ' + fmtMoney(amount) + ' to Clover. Have the customer tap or insert their card.');
                        $.ajax({ url: '/pos/clover-pay/pay', method: 'POST', dataType: 'json', timeout: 140000,
                                 data: { _token: $('meta[name="csrf-token"]').attr('content'), location_id: cloverPayLoc(), amount: amount, external_id: ext } })
                            .done(function (r) {
                                if (r && r.success && r.payment_id) { cloverPayFinish(btn, r.payment_id); return; }
                                if (r && r.unknown) { cloverPayRecover(btn, ext); return; }
                                cloverPayMsg((r && r.msg) || 'Not paid. Try again or key it in by hand.');
                                $('#clover_pay_send').prop('disabled', false);
                                $('#clover_pay_cancel').hide();
                            })
                            .fail(function () { cloverPayRecover(btn, ext); })
                            .always(function () { cloverPayBusy = false; });
                    });
                    $('#clover_pay_cancel').off('click.cp').on('click.cp', function () {
                        $.post('/pos/clover-pay/cancel', { _token: $('meta[name="csrf-token"]').attr('content'), location_id: cloverPayLoc() });
                        cloverPayMsg('Cancelled on Clover.');
                    });
                }
                function cloverPayRecover(btn, ext) {
                    cloverPayMsg('Checking with Clover...');
                    $.ajax({ url: '/pos/clover-pay/recover', method: 'POST', dataType: 'json', timeout: 25000,
                             data: { _token: $('meta[name="csrf-token"]').attr('content'), location_id: cloverPayLoc(), external_id: ext } })
                        .done(function (r) {
                            if (r && r.success && r.payment_id) { cloverPayFinish(btn, r.payment_id); return; }
                            cloverPayMsg('Clover did not finish this payment. Look at the Clover screen: if it says Approved, tap Approved below. If not, send it again.');
                            $('#clover_pay_send').prop('disabled', false);
                        })
                        .fail(function () {
                            cloverPayMsg('Could not reach Clover. Look at the Clover screen: if it says Approved, tap Approved below.');
                            $('#clover_pay_send').prop('disabled', false);
                        });
                }
                // Suppress pos.js's #card_details_modal once when the
                // cashier already confirmed via our card prompt; click
                // pos-save-card directly to copy (empty) card fields and
                // submit, matching the existing finalize flow.
                $(document).on('show.bs.modal', '#card_details_modal', function (e) {
                    if (window._cashier_card_auto_finish) {
                        window._cashier_card_auto_finish = false;
                        e.preventDefault();
                        setTimeout(function () { $('#pos-save-card').click(); }, 30);
                    }
                });
                $(document).on('input change', '#cash_prompt_received', recalcChange);
                $(document).on('click', '#cash_quick_buttons button', function () {
                    var amt = parseFloat($(this).data('amount'));
                    if (!isNaN(amt)) {
                        $('#cash_prompt_received').val(amt.toFixed(2)).trigger('input');
                    }
                });
                $(document).on('keydown', '#cash_prompt_received', function (e) {
                    if (e.which === 13 && !$('#cash_prompt_confirm').prop('disabled')) {
                        e.preventDefault();
                        $('#cash_prompt_confirm').click();
                    }
                });

                // ---- Split: Cash + Card (2026-11-18) ----------------------
                // Cashier types the cash part; the card part is the rest.
                // On finish we write the same payment rows the old Multiple
                // Pay modal would (cash row + card row, plus the store-credit
                // advance row if one was applied) and submit the normal form.
                function splitTaxRate() {
                    var r = parseFloat(String($('#tax_calculation_amount').val() || '0').replace(/[^0-9.]/g, ''));
                    if (!isNaN(r) && r > 0) { return r; }
                    // Fallback: infer from this cart's pre-tax vs invoice total.
                    var pre = readPreTax();
                    var fin = __read_number($('input#final_total_input'));
                    return (pre > 0 && fin > pre) ? (fin / pre - 1) * 100 : 0;
                }
                function splitRecalc() {
                    var total = readTotalDue();
                    var raw = $('#split_cash_amt').val();
                    var cash = parseFloat(raw);
                    var $ok = $('#split_confirm');
                    var $err = $('#split_error');
                    if (raw === '' || isNaN(cash)) {
                        $('#split_card_amt, #split_card_pretax, #split_cash_pretax, #split_cash_after').text('$0.00');
                        $('#split_summary').text('');
                        $err.text('');
                        $ok.prop('disabled', true);
                        return;
                    }
                    cash = Math.round(cash * 100) / 100;
                    var card = Math.round((total - cash) * 100) / 100;
                    if (cash <= 0 || card <= 0) {
                        $('#split_card_amt, #split_card_pretax, #split_cash_pretax, #split_cash_after').text('$0.00');
                        $('#split_summary').text('');
                        $err.text(cash <= 0 ? 'Enter the cash amount.' : 'Cash covers it all. Use the Cash button instead.');
                        $ok.prop('disabled', true);
                        return;
                    }
                    var rate = splitTaxRate();
                    var pre = rate > 0 ? Math.round(card / (1 + rate / 100) * 100) / 100 : card;
                    $('#split_card_amt').text(fmtMoney(card));
                    $('#split_card_pretax').text(fmtMoney(pre));
                    $('#split_cash_pretax').text(fmtMoney(rate > 0 ? Math.round(cash / (1 + rate / 100) * 100) / 100 : cash));
                    $('#split_cash_after').text(fmtMoney(cash));
                    $('#split_summary').text(fmtMoney(cash) + ' cash + ' + fmtMoney(card) + ' card = ' + fmtMoney(total));
                    $err.text('');
                    $ok.prop('disabled', false);
                }
                function splitAddRow(method, amount, done) {
                    var idx = parseInt($('#payment_row_index').val(), 10);
                    $.ajax({
                        method: 'POST',
                        url: '/sells/pos/get_payment_row',
                        data: { row_index: idx, location_id: $('input#location_id').val() },
                        dataType: 'html'
                    }).done(function (html) {
                        if (!html) { done(false); return; }
                        $('#payment_rows_div').append(html);
                        try { __select2($('#payment_rows_div').find('.select2')); } catch (e) {}
                        $('#method_' + idx).val(method).change();
                        __write_number($('#amount_' + idx), amount);
                        $('#payment_row_index').val(idx + 1);
                        done(true);
                    }).fail(function () { done(false); });
                }
                function splitFinish() {
                    var total = readTotalDue();
                    var cash = Math.round(parseFloat($('#split_cash_amt').val()) * 100) / 100;
                    var card = Math.round((total - cash) * 100) / 100;
                    if (!(cash > 0) || !(card > 0)) { return; }
                    $('#split_confirm').prop('disabled', true).text('Finishing...');

                    // Start from one payment row.
                    $('#payment_rows_div').find('.payment_row').slice(1).each(function () {
                        var $wrap = $(this).closest('#payment_rows_div > div');
                        ($wrap.length ? $wrap : $(this)).remove();
                    });
                    var $first = $('#payment_rows_div').find('.payment_row').first();
                    var $m0 = $first.find('select.payment_types_dropdown').first();
                    var sc = parseFloat($('#store_credit_used_amount').val() || 0) || 0;
                    var queue = [];
                    if (sc > 0 && $m0.val() === 'advance') {
                        queue = [['cash', cash], ['card', card]];
                    } else {
                        $m0.val('cash').change();
                        __write_number($first.find('input.payment-amount').first(), cash);
                        queue = [['card', card]];
                    }
                    var $note = $first.find('textarea[id^="note_"]').first();
                    if ($note.length) {
                        var n = 'Split: ' + fmtMoney(cash) + ' cash + ' + fmtMoney(card) + ' card';
                        if (sc > 0) { n += ' | Store credit used: ' + fmtMoney(sc); }
                        $note.val(n);
                    }
                    if ($('#is_credit_sale').length) { $('#is_credit_sale').val(0); }

                    (function next() {
                        if (!queue.length) {
                            $('#split_prompt_modal').modal('hide');
                            window.pos_submit_in_progress = false;
                            calculate_balance_due();
                            pos_form_obj.submit();
                            setTimeout(function () { $('#split_confirm').text('Card approved — finish sale'); }, 800);
                            return;
                        }
                        var item = queue.shift();
                        splitAddRow(item[0], item[1], function (ok) {
                            if (!ok) {
                                toastr.error('Could not set up the split. Try again.');
                                $('#split_confirm').prop('disabled', false).text('Card approved — finish sale');
                                return;
                            }
                            next();
                        });
                    })();
                }
                $(document).on('click', '#pos-split-cash-card', function (e) {
                    e.preventDefault();
                    if (!hasItemsInCart()) { toastr.warning(LANG.no_products_added); return; }
                    if ($('#reward_point_enabled').length && typeof isValidatRewardPoint === 'function') {
                        var rp = isValidatRewardPoint();
                        if (!rp['is_valid']) { toastr.error(rp['msg']); return; }
                    }
                    $('#split_total').text(fmtMoney(readTotalDue()));
                    $('#split_cash_amt').val('');
                    $('#split_confirm').text('Card approved — finish sale');
                    splitRecalc();
                    $('#split_prompt_modal').modal('show');
                    setTimeout(function () { $('#split_cash_amt').trigger('focus'); }, 250);
                });
                $(document).on('input change', '#split_cash_amt', splitRecalc);
                $(document).on('click', '#split_confirm', splitFinish);
                $(document).on('keydown', '#split_cash_amt', function (e) {
                    if (e.which === 13) { e.preventDefault(); if (!$('#split_confirm').prop('disabled')) { $('#split_confirm').click(); } }
                });

                // ---- Gift Card (2026-12-17) -------------------------------
                // Up to 3 codes. Each is looked up (/sells/pos/lookup-gift-card),
                // cards are used in order up to their balance until the total
                // is covered, and anything left goes on cash or card.
                var gcMax = 3;
                function gcRowHtml(n) {
                    return '<div class="gc-row" data-n="' + n + '" style="margin-bottom:10px;">'
                        + '<div style="display:flex;gap:8px;align-items:center;">'
                        + '<span style="font-weight:700;min-width:62px;">Card ' + n + '</span>'
                        + '<input type="text" class="gc-code" autocomplete="off" autocapitalize="characters" placeholder="Gift card code"'
                        + ' style="flex:1;padding:10px 12px;font-size:20px;font-weight:700;letter-spacing:1px;text-transform:uppercase;border:1px solid #DFD2B3;border-radius:8px;background:#fff;color:#1F1B16;" />'
                        + '<button type="button" class="btn btn-default gc-check" style="padding:10px 14px;">Check</button>'
                        + (n > 1 ? '<button type="button" class="btn btn-link gc-remove" title="Remove" style="color:#8A3A2E;font-size:18px;">&times;</button>' : '')
                        + '</div>'
                        + '<div class="gc-status" style="min-height:18px;margin:4px 0 0 70px;font-weight:600;"></div>'
                        + '</div>';
                }
                function gcCards() {
                    // Checked cards, in the order they were typed.
                    var out = [];
                    $('#gc_rows .gc-row').each(function () {
                        var $r = $(this);
                        if ($r.data('ok') && $r.data('code')) {
                            out.push({ code: $r.data('code'), balance: parseFloat($r.data('balance')) || 0 });
                        }
                    });
                    return out;
                }
                function gcPlan() {
                    var total = readTotalDue();
                    var left = Math.round(total * 100) / 100;
                    var uses = [];
                    gcCards().forEach(function (c) {
                        if (left <= 0) { uses.push({ code: c.code, amount: 0, balance: c.balance }); return; }
                        var amt = Math.round(Math.min(c.balance, left) * 100) / 100;
                        left = Math.round((left - amt) * 100) / 100;
                        uses.push({ code: c.code, amount: amt, balance: c.balance });
                    });
                    return { total: total, uses: uses, rest: Math.max(0, left) };
                }
                function gcRecalc() {
                    var plan = gcPlan();
                    var applied = 0, lines = [];
                    plan.uses.forEach(function (u) {
                        applied += u.amount;
                        var leftOn = Math.round((u.balance - u.amount) * 100) / 100;
                        lines.push(u.code + ': ' + fmtMoney(u.amount)
                            + (u.amount <= 0 ? ' (not needed)' : (leftOn > 0 ? ' &middot; ' + fmtMoney(leftOn) + ' stays on the card' : ' &middot; card used up')));
                    });
                    $('#gc_applied_list').html(lines.join('<br>'));
                    $('#gc_applied').text(fmtMoney(applied));
                    $('#gc_rest').text(fmtMoney(plan.rest));
                    var pending = $('#gc_rows .gc-row').filter(function () {
                        var v = $.trim($(this).find('.gc-code').val());
                        return v !== '' && !$(this).data('ok');
                    }).length;
                    $('#gc_add_row').toggle($('#gc_rows .gc-row').length < gcMax);
                    $('#gc_rest_block').toggle(plan.uses.length > 0 && plan.rest > 0);
                    $('#gc_finish_full').toggle(plan.uses.length > 0 && plan.rest <= 0)
                        .prop('disabled', pending > 0);
                    $('#gc_finish_cash, #gc_finish_card').prop('disabled', pending > 0 || !plan.uses.length);
                    if (plan.rest > 0) {
                        var rate = splitTaxRate();
                        var pre = rate > 0 ? Math.round(plan.rest / (1 + rate / 100) * 100) / 100 : plan.rest;
                        $('#gc_rest_pretax').text(fmtMoney(pre));
                    }
                    $('#gc_error').text(pending > 0 ? 'Tap Check on every code you typed (or clear it).' : '');
                }
                function gcCheck($row) {
                    var code = $.trim($row.find('.gc-code').val()).toUpperCase();
                    var $st = $row.find('.gc-status');
                    $row.data('ok', false).data('code', '').data('balance', 0);
                    if (!code) { $st.text(''); gcRecalc(); return; }
                    var dupe = false;
                    $('#gc_rows .gc-row').not($row).each(function () {
                        if ($(this).data('ok') && $(this).data('code') === code) { dupe = true; }
                    });
                    if (dupe) { $st.css('color', '#8A3A2E').text('That card is already added.'); gcRecalc(); return; }
                    $st.css('color', '#6B5E4B').text('Checking...');
                    $.ajax({
                        url: '/sells/pos/lookup-gift-card',
                        data: { card_number: code },
                        dataType: 'json'
                    }).done(function (r) {
                        if ($.trim($row.find('.gc-code').val()).toUpperCase() !== code) { return; }
                        if (!r || !r.success) {
                            $st.css('color', '#8A3A2E').text((r && r.msg) || 'Gift card not found');
                        } else {
                            var bal = parseFloat(r.data.balance) || 0;
                            $row.data('ok', true).data('code', code).data('balance', bal);
                            $row.find('.gc-code').val(code);
                            $st.css('color', '#235530').text(fmtMoney(bal) + ' on this card'
                                + (r.data.contact_name ? ' (' + r.data.contact_name + ')' : ''));
                        }
                        gcRecalc();
                    }).fail(function () {
                        $st.css('color', '#8A3A2E').text('Could not check that card. Try again.');
                        gcRecalc();
                    });
                }
                function gcAddRow(method, amount, code, done) {
                    splitAddRow(method, amount, function (ok) {
                        if (ok && code) {
                            var idx = parseInt($('#payment_row_index').val(), 10) - 1;
                            $('#transaction_no_2_' + idx).val(code);
                        }
                        done(ok);
                    });
                }
                function gcFinish(restMethod) {
                    var plan = gcPlan();
                    var uses = plan.uses.filter(function (u) { return u.amount > 0; });
                    if (!uses.length) { return; }
                    if (plan.rest > 0 && restMethod !== 'cash' && restMethod !== 'card') { return; }
                    $('#gc_finish_full, #gc_finish_cash, #gc_finish_card').prop('disabled', true);
                    window.__gcNoPrompt = true;

                    $('#payment_rows_div').find('.payment_row').slice(1).each(function () {
                        var $wrap = $(this).closest('#payment_rows_div > div');
                        ($wrap.length ? $wrap : $(this)).remove();
                    });
                    var $first = $('#payment_rows_div').find('.payment_row').first();
                    var $m0 = $first.find('select.payment_types_dropdown').first();
                    var sc = parseFloat($('#store_credit_used_amount').val() || 0) || 0;
                    var queue = uses.map(function (u) { return ['custom_pay_2', u.amount, u.code]; });
                    if (plan.rest > 0) { queue.push([restMethod, plan.rest, '']); }
                    if (!(sc > 0 && $m0.val() === 'advance')) {
                        var f = queue.shift();
                        $m0.val(f[0]).change();
                        __write_number($first.find('input.payment-amount').first(), f[1]);
                        var i0 = $first.find('.payment_row_index').val();
                        if (f[2]) { $('#transaction_no_2_' + i0).val(f[2]); }
                    }
                    var $note = $first.find('textarea[id^="note_"]').first();
                    if ($note.length) {
                        var n = 'Gift card: ' + uses.map(function (u) { return u.code + ' ' + fmtMoney(u.amount); }).join(', ');
                        if (plan.rest > 0) { n += ' + ' + fmtMoney(plan.rest) + ' ' + restMethod; }
                        if (sc > 0) { n += ' | Store credit used: ' + fmtMoney(sc); }
                        $note.val(n);
                    }
                    if ($('#is_credit_sale').length) { $('#is_credit_sale').val(0); }

                    (function next() {
                        if (!queue.length) {
                            window.__gcNoPrompt = false;
                            $('#gc_prompt_modal').modal('hide');
                            window.pos_submit_in_progress = false;
                            calculate_balance_due();
                            pos_form_obj.submit();
                            setTimeout(gcRecalc, 800);
                            return;
                        }
                        var item = queue.shift();
                        gcAddRow(item[0], item[1], item[2], function (ok) {
                            if (!ok) {
                                window.__gcNoPrompt = false;
                                toastr.error('Could not set up the gift card payment. Try again.');
                                gcRecalc();
                                return;
                            }
                            next();
                        });
                    })();
                }
                $(document).on('click', '#pos-gift-card', function (e) {
                    e.preventDefault();
                    if (!hasItemsInCart()) { toastr.warning(LANG.no_products_added); return; }
                    if ($('#reward_point_enabled').length && typeof isValidatRewardPoint === 'function') {
                        var rp = isValidatRewardPoint();
                        if (!rp['is_valid']) { toastr.error(rp['msg']); return; }
                    }
                    $('#gc_total').text(fmtMoney(readTotalDue()));
                    $('#gc_rows').html(gcRowHtml(1));
                    gcRecalc();
                    $('#gc_prompt_modal').modal('show');
                    setTimeout(function () { $('#gc_rows .gc-code').first().trigger('focus'); }, 250);
                });
                $(document).on('click', '#gc_add_row', function () {
                    var n = $('#gc_rows .gc-row').length;
                    if (n >= gcMax) { return; }
                    $('#gc_rows').append(gcRowHtml(n + 1));
                    gcRecalc();
                    $('#gc_rows .gc-code').last().trigger('focus');
                });
                $(document).on('click', '#gc_rows .gc-remove', function () {
                    $(this).closest('.gc-row').remove();
                    $('#gc_rows .gc-row').each(function (i) {
                        $(this).attr('data-n', i + 1).find('span').first().text('Card ' + (i + 1));
                    });
                    gcRecalc();
                });
                $(document).on('click', '#gc_rows .gc-check', function () { gcCheck($(this).closest('.gc-row')); });
                $(document).on('input', '#gc_rows .gc-code', function () {
                    var $r = $(this).closest('.gc-row');
                    if ($r.data('ok') && $.trim($(this).val()).toUpperCase() !== $r.data('code')) {
                        $r.data('ok', false).find('.gc-status').text('');
                    }
                    gcRecalc();
                });
                $(document).on('keydown', '#gc_rows .gc-code', function (e) {
                    if (e.which === 13) { e.preventDefault(); gcCheck($(this).closest('.gc-row')); }
                });
                $(document).on('blur', '#gc_rows .gc-code', function () {
                    var $r = $(this).closest('.gc-row');
                    if (!$r.data('ok') && $.trim($(this).val()) !== '') { gcCheck($r); }
                });
                $(document).on('click', '#gc_finish_full', function () { gcFinish(null); });
                $(document).on('click', '#gc_finish_cash', function () { gcFinish('cash'); });
                $(document).on('click', '#gc_finish_card', function () { gcFinish('card'); });

                // ---- Zelle / Venmo (2026-12-24) --------------------------
                // Whole balance on one payment row; the confirmation number is
                // saved as its transaction no., the rest in the payment note.
                var p2pPay = { method: '', name: '' };
                function p2pVal(id) { return $.trim($(id).val() || ''); }
                function p2pRecalc() {
                    $('#p2p_confirm').prop('disabled', !(p2pVal('#p2p_sender') && p2pVal('#p2p_conf') && p2pVal('#p2p_seen_by')));
                }
                function p2pSubmit() {
                    $('#p2p_prompt_modal').modal('hide');
                    window.pos_submit_in_progress = false;
                    calculate_balance_due();
                    pos_form_obj.submit();
                }
                function p2pFinish() {
                    var total = readTotalDue();
                    var conf = p2pVal('#p2p_conf');
                    if (!(total > 0) || $('#p2p_confirm').prop('disabled')) { return; }
                    $('#p2p_confirm').prop('disabled', true);
                    var n = p2pPay.name + ' ' + fmtMoney(total) + ' from ' + p2pVal('#p2p_sender') + ' | conf ' + conf + ' | seen by ' + p2pVal('#p2p_seen_by');
                    var sc = parseFloat($('#store_credit_used_amount').val() || 0) || 0;
                    if (sc > 0) { n += ' | Store credit used: ' + fmtMoney(sc); }
                    n = n.slice(0, 190);
                    if ($('#is_credit_sale').length) { $('#is_credit_sale').val(0); }
                    var num = p2pPay.method.replace('custom_pay_', '');

                    $('#payment_rows_div').find('.payment_row').slice(1).each(function () {
                        var $wrap = $(this).closest('#payment_rows_div > div');
                        ($wrap.length ? $wrap : $(this)).remove();
                    });
                    var $first = $('#payment_rows_div').find('.payment_row').first();
                    var $m0 = $first.find('select.payment_types_dropdown').first();
                    var isAdvance = $first.find('.payment_types_dropdown').filter(function () { return $(this).val() === 'advance'; }).length > 0;
                    if (!(sc > 0 && isAdvance)) {
                        $m0.val(p2pPay.method).change();
                        __write_number($first.find('input.payment-amount').first(), total);
                        $('#transaction_no_' + num + '_' + $first.find('.payment_row_index').val()).val(conf);
                        $first.find('textarea[id^="note_"]').first().val(n);
                        p2pSubmit();
                        return;
                    }
                    splitAddRow(p2pPay.method, total, function (ok) {
                        if (!ok) {
                            toastr.error('Could not set up the payment. Try again.');
                            p2pRecalc();
                            return;
                        }
                        var idx = parseInt($('#payment_row_index').val(), 10) - 1;
                        $('#transaction_no_' + num + '_' + idx).val(conf);
                        $('#note_' + idx).val(n);
                        p2pSubmit();
                    });
                }
                $(document).on('click', '.pos-p2p-pay', function (e) {
                    e.preventDefault();
                    if (!hasItemsInCart()) { toastr.warning(LANG.no_products_added); return; }
                    if ($('#reward_point_enabled').length && typeof isValidatRewardPoint === 'function') {
                        var rp = isValidatRewardPoint();
                        if (!rp['is_valid']) { toastr.error(rp['msg']); return; }
                    }
                    p2pPay = { method: $(this).data('method'), name: $(this).data('name') };
                    $('.p2p-name').text(p2pPay.name);
                    $('#p2p_total').text(fmtMoney(readTotalDue()));
                    $('#p2p_pay_to').text($(this).data('pay-to') || 'Ask Sarah or Jon');
                    $('#p2p_conf_hint').text(p2pPay.name === 'Venmo'
                        ? 'Open the payment in Venmo and copy the Transaction ID.'
                        : 'It is on the payment details in the bank app or the bank\'s Zelle email.');
                    $('#p2p_sender, #p2p_conf, #p2p_seen_by').val('');
                    p2pRecalc();
                    $('#p2p_prompt_modal').modal('show');
                });
                $(document).on('shown.bs.modal', '#p2p_prompt_modal', function () { $('#p2p_sender').trigger('focus'); });
                $(document).on('input change', '#p2p_sender, #p2p_conf, #p2p_seen_by', p2pRecalc);
                $(document).on('keydown', '#p2p_sender, #p2p_conf, #p2p_seen_by', function (e) {
                    if (e.which === 13) { e.preventDefault(); p2pFinish(); }
                });
                $(document).on('click', '#p2p_confirm', p2pFinish);

                function bindCashierIntercept() {
                    var els = document.querySelectorAll(
                        '.pos-pay-btn.pos-express-finalize[data-pay_method="cash"],' +
                        '.pos-pay-btn.pos-express-finalize[data-pay_method="card"]'
                    );
                    Array.prototype.forEach.call(els, function (btn) {
                        if (btn._cashierBound) return;
                        btn._cashierBound = true;
                        btn.addEventListener('click', function (e) {
                            if (btn._cashierBypass) {
                                btn._cashierBypass = false;
                                return;
                            }
                            if (!hasItemsInCart()) return;
                            e.stopImmediatePropagation();
                            e.preventDefault();
                            var pm = btn.getAttribute('data-pay_method');
                            if (pm === 'cash') openCashPrompt(btn);
                            else if (pm === 'card') openCardPrompt(btn);
                        }, true);
                    });
                }
                bindCashierIntercept();
                $(document).on('invoice_total_calculated', bindCashierIntercept);

                // Zak/Sarah 2026-07-03: swap Cash / Card / More for a single
                // "Complete" button on Whatnot & Discogs sales. Those channels
                // are paid off-register, so completing them as Cash inflated
                // the drawer/deposit count. The Complete button finalizes as
                // pay_method "other" (see markup above), which the register
                // close math buckets separately from cash.
                function currentPosChannel() {
                    var v = $('.pos-channel-picker input[name="channel"]:checked').val();
                    if (v) return v;
                    // Fallback for older markup that only kept #is_whatnot.
                    return String($('#is_whatnot').val()) === '1' ? 'whatnot' : 'in_store';
                }
                function syncPayModeForChannel() {
                    var offRegister = ['whatnot', 'discogs', 'prepaid_pickup'].indexOf(currentPosChannel()) !== -1;
                    var $payRow = $('.pos-pay-row').toggleClass('channel-offregister', offRegister);
                    // Off-register owns the pay row; don't let a store-credit-full
                    // sale show its "Complete with Store Credit" button alongside it.
                    if (offRegister) {
                        $payRow.removeClass('store-credit-full');
                    }
                }
                syncPayModeForChannel();
                $(document).on('change', '.pos-channel-picker input[name="channel"]', syncPayModeForChannel);
                // The channel chips flip the radio in their own click handler
                // (pos_form.blade.php); read after that runs.
                $(document).on('click', '.pos-channel-chip', function () {
                    setTimeout(syncPayModeForChannel, 0);
                });
            });
        })(0);
        </script>

        {{-- Cash confirm modal (Sarah 2026-05-06) --}}
        <div class="modal fade pos-cashier-modal" id="cash_prompt_modal" tabindex="-1" role="dialog" aria-labelledby="cash_prompt_title" aria-hidden="true">
            <div class="modal-dialog" role="document">
                <div class="modal-content">
                    <div class="modal-header">
                        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                        <h4 class="modal-title" id="cash_prompt_title"><i class="fas fa-money-bill-alt"></i> Cash payment</h4>
                    </div>
                    <div class="modal-body cash-prompt-body">
                        <div class="cash-row">
                            <span class="cash-label">Total due</span>
                            <span class="cash-amt" id="cash_prompt_total">$0.00</span>
                        </div>
                        <label for="cash_prompt_received" class="cash-input-label">Cash received from customer</label>
                        <div class="cash-input-wrap">
                            <span class="cash-currency">$</span>
                            <input type="number" inputmode="decimal" step="0.01" min="0" id="cash_prompt_received" autocomplete="off" />
                        </div>
                        <div class="cash-quick-row" id="cash_quick_buttons"></div>
                        <div class="cash-change" id="cash_change_block">
                            <span class="cash-change-label" id="cash_change_label">Change to give</span>
                            <span class="cash-change-amt" id="cash_change_amt">$0.00</span>
                        </div>
                        <button type="button" class="keep-change-btn" id="keep_change_btn" style="display:none;">Customer said keep the change</button>
                        <div class="cash-reminder" id="cash_prompt_reminder">Count the change out loud as you hand it back.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-link" data-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-primary" id="cash_prompt_confirm" disabled>Confirm sale</button>
                    </div>
                </div>
            </div>
        </div>

        {{-- Split: Cash + Card modal (2026-11-18) --}}
        <div class="modal fade pos-cashier-modal" id="split_prompt_modal" tabindex="-1" role="dialog" aria-labelledby="split_prompt_title" aria-hidden="true">
            <div class="modal-dialog" role="document">
                <div class="modal-content">
                    <div class="modal-header">
                        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                        <h4 class="modal-title" id="split_prompt_title"><i class="fas fa-random"></i> Split: Cash + Card</h4>
                    </div>
                    <div class="modal-body cash-prompt-body card-prompt-body" style="text-align:left;">
                        <div class="cash-row">
                            <span class="cash-label">Total due</span>
                            <span class="cash-amt" id="split_total">$0.00</span>
                        </div>
                        <label for="split_cash_amt" class="cash-input-label">1. How much is the customer paying in <u>cash</u>?</label>
                        <div class="cash-input-wrap">
                            <span class="cash-currency">$</span>
                            <input type="number" inputmode="decimal" step="0.01" min="0" id="split_cash_amt" autocomplete="off"
                                style="width:100%;padding:12px 14px 12px 32px;font-size:26px;font-weight:700;border:1px solid #DFD2B3;border-radius:8px;background:#fff;color:#1F1B16;" />
                        </div>
                        <div id="split_error" style="color:#8A3A2E;font-weight:600;min-height:18px;margin-bottom:8px;"></div>
                        {{-- Cash part goes on Clover too, as its own Cash payment (Sarah 2026-12-30). --}}
                        <div class="cash-input-label">2. Enter the cash part in Clover as <u>Cash</u></div>
                        <div class="card-clover-row" style="display:flex;align-items:center;justify-content:space-between;gap:12px;text-align:left;">
                            <div>
                                <div class="card-instr">Key this into Clover, tap Cash</div>
                                <div class="card-amt-tag" style="margin:0;">pre-tax. Clover should show <strong id="split_cash_after">$0.00</strong></div>
                            </div>
                            <div class="card-amt" id="split_cash_pretax" style="font-size:30px;">$0.00</div>
                        </div>
                        <div class="cash-input-label">3. Put the rest on the card</div>
                        <div class="card-clover-row" style="text-align:center;">
                            <div class="card-instr">Key this into Clover</div>
                            <div class="card-amt" id="split_card_pretax">$0.00</div>
                            <div class="card-amt-tag">pre-tax</div>
                        </div>
                        <div class="card-verify-row" style="text-align:center;">
                            <div class="card-verify-instr">Clover should charge</div>
                            <div class="card-verify-amt" id="split_card_amt">$0.00</div>
                            <div class="card-amt-tag">after tax</div>
                        </div>
                        <div id="split_summary" style="text-align:center;font-weight:700;font-size:15px;color:#235530;margin-bottom:10px;"></div>
                        <div class="card-reminder" style="text-align:center;">Enter both payments in Clover, then tap <strong>Card approved</strong>.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-link" data-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-primary" id="split_confirm" disabled>Card approved &mdash; finish sale</button>
                    </div>
                </div>
            </div>
        </div>

        {{-- Gift Card modal (2026-12-17) --}}
        <div class="modal fade pos-cashier-modal" id="gc_prompt_modal" tabindex="-1" role="dialog" aria-labelledby="gc_prompt_title" aria-hidden="true">
            <div class="modal-dialog" role="document">
                <div class="modal-content">
                    <div class="modal-header">
                        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                        <h4 class="modal-title" id="gc_prompt_title"><i class="fas fa-gift"></i> Pay with Gift Card</h4>
                    </div>
                    <div class="modal-body cash-prompt-body" style="text-align:left;">
                        <div class="cash-row">
                            <span class="cash-label">Total due</span>
                            <span class="cash-amt" id="gc_total">$0.00</span>
                        </div>
                        <div class="cash-input-label">Type the code from each gift card</div>
                        <div id="gc_rows"></div>
                        <button type="button" class="btn btn-link" id="gc_add_row" style="padding-left:0;font-weight:700;">+ Add another gift card</button>
                        <div id="gc_error" style="color:#8A3A2E;font-weight:600;min-height:18px;margin:6px 0;"></div>
                        <div style="border-top:1px solid #DFD2B3;padding-top:10px;">
                            <div class="cash-row"><span class="cash-label">Gift cards pay</span><span class="cash-amt" id="gc_applied" style="color:#235530;">$0.00</span></div>
                            <div id="gc_applied_list" style="font-size:13px;color:#6B5E4B;margin:-4px 0 8px;"></div>
                            <div class="cash-row"><span class="cash-label">Still owed</span><span class="cash-amt" id="gc_rest">$0.00</span></div>
                        </div>
                        <div id="gc_rest_block" style="display:none;text-align:center;margin-top:8px;">
                            <div style="font-weight:700;margin-bottom:6px;">How is the customer paying the rest?</div>
                            <div style="font-size:13px;color:#6B5E4B;margin-bottom:8px;">If card: key <strong id="gc_rest_pretax">$0.00</strong> pre-tax into Clover.</div>
                            <button type="button" class="btn btn-success btn-lg" id="gc_finish_cash" style="margin:0 6px;"><i class="fas fa-money-bill-alt"></i> Rest in cash &mdash; finish</button>
                            <button type="button" class="btn btn-primary btn-lg" id="gc_finish_card" style="margin:0 6px;"><i class="fas fa-credit-card"></i> Card approved &mdash; finish</button>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-link" data-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-primary" id="gc_finish_full" style="display:none;">Finish sale</button>
                    </div>
                </div>
            </div>
        </div>

        {{-- Zelle / Venmo modal (2026-12-24) --}}
        <div class="modal fade pos-cashier-modal" id="p2p_prompt_modal" tabindex="-1" role="dialog" aria-labelledby="p2p_prompt_title" aria-hidden="true">
            <div class="modal-dialog" role="document">
                <div class="modal-content">
                    <div class="modal-header">
                        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                        <h4 class="modal-title" id="p2p_prompt_title"><i class="fas fa-mobile-alt"></i> Pay with <span class="p2p-name">Zelle</span></h4>
                    </div>
                    <div class="modal-body cash-prompt-body" style="text-align:left;">
                        <div class="cash-row">
                            <span class="cash-label">Customer sends (tax included)</span>
                            <span class="cash-amt" id="p2p_total">$0.00</span>
                        </div>
                        <div class="cash-row">
                            <span class="cash-label">Send to</span>
                            <span id="p2p_pay_to" style="font-size:18px;font-weight:800;color:#1F1B16;text-align:right;"></span>
                        </div>
                        <div style="background:#FBEDEA;color:#8A3A2E;font-weight:700;border-radius:8px;padding:10px 12px;margin-bottom:14px;">
                            Wait until the money shows in Nivessa's <span class="p2p-name">Zelle</span> account. The customer's phone or a screenshot is not proof.
                        </div>
                        <label for="p2p_sender" class="cash-input-label">1. Name on the payment</label>
                        <input type="text" id="p2p_sender" class="form-control" autocomplete="off" maxlength="60" style="font-size:16px;height:42px;">
                        <div style="font-size:13px;color:#6B5E4B;margin:4px 0 12px;">The name the money came from.</div>
                        <label for="p2p_conf" class="cash-input-label">2. Confirmation number</label>
                        <input type="text" id="p2p_conf" class="form-control" autocomplete="off" maxlength="60" style="font-size:16px;height:42px;">
                        <div id="p2p_conf_hint" style="font-size:13px;color:#6B5E4B;margin:4px 0 12px;"></div>
                        <label for="p2p_seen_by" class="cash-input-label">3. Who saw it in our account?</label>
                        <input type="text" id="p2p_seen_by" class="form-control" autocomplete="off" maxlength="60" style="font-size:16px;height:42px;">
                        <div style="font-size:13px;color:#6B5E4B;margin:4px 0 12px;">Your name, or whoever checked for you.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-link" data-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-primary" id="p2p_confirm" disabled>Money received &mdash; finish sale</button>
                    </div>
                </div>
            </div>
        </div>

        {{-- Card confirm modal (Sarah 2026-05-06) --}}
        <div class="modal fade pos-cashier-modal" id="card_prompt_modal" tabindex="-1" role="dialog" aria-labelledby="card_prompt_title" aria-hidden="true">
            <div class="modal-dialog" role="document">
                <div class="modal-content">
                    <div class="modal-header">
                        <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                        <h4 class="modal-title" id="card_prompt_title"><i class="fas fa-credit-card"></i> Card payment</h4>
                    </div>
                    <div class="modal-body card-prompt-body">
                        {{-- Clover computes tax itself: the cashier keys the
                             PRE-TAX amount, Clover adds tax, and should then
                             DISPLAY the POST-TAX total. Top block = the number
                             to type; bottom block = the number to verify on
                             Clover's screen (Sarah 2026-07-24). --}}
                        <div class="card-clover-row">
                            <div class="card-instr">Key this amount into Clover</div>
                            <div class="card-amt" id="card_prompt_pretax">$0.00</div>
                            <div class="card-amt-tag">pre-tax</div>
                        </div>
                        <div class="card-clover-row" id="card_prompt_notax" style="display:none;">
                            <div class="card-instr">Then tap the No Tax item in Clover and enter</div>
                            <div class="card-amt" id="card_prompt_notax_amt">$0.00</div>
                            <div class="card-amt-tag">bag fee and other tax-free items</div>
                        </div>
                        <div class="card-verify-row">
                            <div class="card-verify-instr">Tell the customer it will be</div>
                            <div class="card-verify-amt" id="card_prompt_total">$0.00</div>
                            <div class="card-amt-tag">after tax</div>
                        </div>
                        {{-- Pay on Clover (Sarah 2026-11-13): only shown when the store is set up at /admin/clover-pay. --}}
                        <div id="clover_pay_box" style="display:none;margin:14px 0 4px;text-align:center;">
                            <button type="button" class="btn btn-primary" id="clover_pay_send" style="font-size:17px;font-weight:800;padding:12px 22px;border-radius:999px;">Send to Clover</button>
                            <div id="clover_pay_msg" style="margin-top:10px;font-weight:700;font-size:14.5px;color:#1F1B16;"></div>
                            <button type="button" class="btn btn-link" id="clover_pay_cancel" style="display:none;">Cancel on Clover</button>
                            <div style="font-size:13px;color:#2B2620;margin-top:6px;">Or key the amount into Clover by hand like before.</div>
                        </div>
                        <div class="card-reminder">Wait for Clover approval before tapping <strong>Approved</strong>.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-link" data-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-primary" id="card_prompt_confirm">Approved &mdash; finish sale</button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
