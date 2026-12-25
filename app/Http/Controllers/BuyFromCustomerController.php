<?php

namespace App\Http\Controllers;

use App\BusinessLocation;
use App\BuyCustomerOffer;
use App\Contact;
use App\Product;
use App\PurchaseLine;
use App\Services\BuyBetaOffers;
use App\Services\BuyDemandService;
use App\Services\BuyOfferCalculatorService;
use App\Services\BuyResultsReportService;
use App\Services\InventoryCheckService;
use App\Transaction;
use App\Utils\ProductUtil;
use App\Variation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class BuyFromCustomerController extends Controller
{
    /**
     * @var BuyOfferCalculatorService
     */
    protected $calculator;

    /**
     * @var ProductUtil
     */
    protected $productUtil;

    /**
     * @var InventoryCheckService
     */
    protected $inventoryCheckService;

    public function __construct(BuyOfferCalculatorService $calculator, ProductUtil $productUtil, InventoryCheckService $inventoryCheckService)
    {
        $this->calculator = $calculator;
        $this->productUtil = $productUtil;
        $this->inventoryCheckService = $inventoryCheckService;
    }

    /**
     * This week's purchasing budget for the Used-bar shown on the buy form.
     * Buy-from-customer is used inventory, so the cashier sees how much of the
     * weekly Used sub-budget (35% cap) is left before quoting. Reuses the same
     * figures as the ICA banner. Guarded so the form never breaks if it fails.
     */
    private function usedBudgetBar()
    {
        try {
            $business_id = request()->session()->get('user.business_id');
            $permitted = auth()->user()->permitted_locations();
            return $this->inventoryCheckService->currentPurchaseBudget($business_id, $permitted);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('BFC used-budget bar failed', ['err' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Beta buy form (Jon 2026-10-23): same form, same save / accept / approval
     * flow, but lines we're low on and selling fast at this store pay up to
     * 20% more (BuyDemandService). Carried through every step by a hidden
     * beta=1 input; the normal form never sees any of it.
     */
    public function createBeta()
    {
        return $this->create(true);
    }

    /** GET /buy-from-customer/original: the pre-Beta form (Jon 2026-10-23: Beta is the default now). */
    public function createOriginal()
    {
        return $this->create(false);
    }

    /** GET /buy-from-customer/beta: moved to /buy-from-customer, keeps ?contact_id= etc. */
    public function betaMoved()
    {
        return redirect()->route('buy-from-customer.create', request()->query());
    }

    public function create($beta = false)
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        // Plain [id => name] list. Passing receipt_printer_type_attribute=true
        // makes forDropdown return ['locations'=>…, 'attributes'=>…]; this form
        // fed that array straight into Form::select, which rendered "locations"/
        // "attributes" optgroup garbage in the Store Location picker (and broke
        // page-wide select2 init). This screen doesn't use the printer/price-group
        // data-attributes, so ask for the flat list. (Sarah 2026-07-20)
        $locations = BusinessLocation::forDropdown($business_id, false);
        // Sellers can be customers as well as suppliers (a customer can sell us
        // their collection), so load all contacts (excludes leads), not just suppliers.
        $contacts = Contact::contactDropdown($business_id, false, true, true);
        $itemTypes = $this->calculator->getItemTypesForDropdown($beta === true);
        $grades = $this->calculator->getGradesForDropdown();
        $purchaseBudget = $this->usedBudgetBar();

        // Default the Store location picker to wherever this employee is
        // actually logged in, same session field the POS/purchase screens use
        // to know an employee's working location. Left blank otherwise, the
        // select just falls back to whatever location sorts first, so a
        // cashier working one store can end up quietly attributing purchases
        // to another. Still just a default — the dropdown stays editable.
        $defaultLocationId = (int) request()->session()->get('user.business_location_id', 0) ?: null;

        // Prefill the seller when we arrive from a "Collection purchase with
        // credit" store-credit attempt (ContactController redirects here with
        // ?contact_id=…). $input_data drives the form's initial values, so
        // seed it with the picked contact in "existing account" mode.
        $input_data = ['location_id' => $defaultLocationId];
        $prefillContactId = (int) request()->query('contact_id', 0);
        if ($prefillContactId > 0 && Contact::where('business_id', $business_id)->where('id', $prefillContactId)->exists()) {
            $input_data = array_merge($input_data, [
                'seller_mode' => 'contact',
                'contact_id' => $prefillContactId,
                'payment_method' => 'store_credit',
            ]);
        }

        return view('buy_from_customer.create', compact('locations', 'contacts', 'itemTypes', 'grades', 'purchaseBudget', 'input_data'))
            ->with('bfcBeta', $beta === true);
    }

    /**
     * Reopen a saved draft in the create form so the cashier can keep
     * negotiating instead of starting over. The whole create view is driven by
     * an $input_data array shaped like the form request, so we rehydrate that
     * from the stored offer + its lines and hand back the offer id via
     * saved_offer_id — which fills the hidden offer_id field, so subsequent
     * Calculate / Save / Accept clicks UPDATE this same BFC rather than spawning
     * a duplicate (the "one BFC per quote" rule the save path already enforces).
     * Only drafts can be reopened; accepted/rejected offers are finalized.
     */
    public function edit($id)
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $offer = BuyCustomerOffer::with('lines')
            ->where('business_id', $business_id)
            ->findOrFail($id);

        if ($offer->status !== 'draft') {
            return redirect()->route('buy-from-customer.history')
                ->with('status', ['success' => 0, 'msg' => 'Only draft offers can be continued — this one is already ' . $offer->status . '.']);
        }

        $lines = $offer->lines
            ->sortBy('line_order')
            ->values()
            ->map(function ($line) {
                return [
                    // Old signed single records reopen as a Signed item line.
                    'item_type' => $line->item_type === 'individual_vinyl' && stripos((string) $line->title, '(signed)') !== false ? 'signed_item' : $line->item_type,
                    'title' => $line->title,
                    'discogs_link' => $line->discogs_link,
                    'condition_grade' => $line->condition_grade,
                    'quantity' => $line->quantity,
                    'discogs_median_price' => $line->discogs_median_price,
                    'standard_multiplier' => $line->standard_multiplier,
                    'disposition' => $line->disposition,
                    'upc' => $line->upc ?? null,
                    // Who typed this line in (Jon 11/29): kept so whoever
                    // finishes the draft only gets credit for the lines they add.
                    'added_by' => $line->added_by ?? null,
                ];
            })->all();

        // offer_id must ride along in input_data: the Save draft / Accept /
        // No deal forms build their hidden fields from it, and without it a
        // reopened draft's reject/accept spawned a NEW BFC while the draft
        // stayed open (Quenton 2026-10-22: 1 draft + 3 rejected copies).
        $input_data = [
            'offer_id' => $offer->id,
            'location_id' => $offer->location_id,
            'seller_mode' => $offer->seller_mode ?: 'phone',
            'contact_id' => $offer->contact_id,
            'payment_method' => $offer->payment_method ?: ($offer->payout_type === 'store_credit' ? 'store_credit' : 'cash_in_store'),
            'seller_first_name' => $offer->seller_first_name,
            'seller_last_name' => $offer->seller_last_name,
            'seller_name' => $offer->seller_name,
            'seller_phone' => $offer->seller_phone,
            'seller_email' => $offer->seller_email,
            'seller_id_type' => $offer->seller_id_type,
            'seller_id_last_four' => $offer->seller_id_last_four,
            'screen_intent' => $offer->screen_intent ?? null,
            'screen_other_offer' => $offer->screen_other_offer ?? null,
            'screen_other_amount' => $offer->screen_other_amount ?? null,
            'screen_other_where' => $offer->screen_other_where ?? null,
            'screen_asking' => $offer->screen_asking ?? null,
            'notes' => $offer->notes,
            'lines' => $lines,
        ];

        // A draft quoted on the Beta form reopens in Beta, keeping its quoted
        // demand bonus (pinned from the sidecar) and each line's genre pick.
        $betaRec = $this->betaRecord($business_id, $offer->id);
        $isBeta = request()->input('beta') == '1' || $betaRec !== null;
        if ($isBeta) {
            $input_data['beta'] = '1';
            $genres = [];
            $lastSold = [];
            foreach ((array) ($betaRec['lines'] ?? []) as $bl) {
                if (!empty($bl['genre'])) {
                    $genres[(string) ($bl['line_order'] ?? '')] = $bl['genre'];
                }
                if (!empty($bl['last_sold'])) {
                    $lastSold[(string) ($bl['line_order'] ?? '')] = $bl['last_sold'];
                }
            }
            foreach ($input_data['lines'] as $li => $l) {
                if (isset($genres[(string) $li])) {
                    $input_data['lines'][$li]['genre'] = $genres[(string) $li];
                }
                if (isset($lastSold[(string) $li])) {
                    if ($lastSold[(string) $li] === 'never') {
                        $input_data['lines'][$li]['discogs_never_sold'] = '1';
                    } else {
                        $input_data['lines'][$li]['discogs_last_sold'] = $lastSold[(string) $li];
                    }
                }
            }
            $lines = $input_data['lines'];
        }

        // Recompute the calculator so the offer ladder / totals panel shows the
        // draft's numbers on load. Best-effort — a calc failure must never block
        // reopening a draft, so fall back to the bare form.
        $calculation = null;
        try {
            $demand = $isBeta ? $this->demandHook($business_id, $offer->location_id, $offer->id, $lines) : null;
            $calculation = $this->calculator->calculate($lines, $input_data, $demand);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('BFC draft reopen calc failed', ['offer_id' => $offer->id, 'err' => $e->getMessage()]);
        }

        // Plain [id => name] list. Passing receipt_printer_type_attribute=true
        // makes forDropdown return ['locations'=>…, 'attributes'=>…]; this form
        // fed that array straight into Form::select, which rendered "locations"/
        // "attributes" optgroup garbage in the Store Location picker (and broke
        // page-wide select2 init). This screen doesn't use the printer/price-group
        // data-attributes, so ask for the flat list. (Sarah 2026-07-20)
        $locations = BusinessLocation::forDropdown($business_id, false);
        $contacts = Contact::contactDropdown($business_id, false, true, true);
        $itemTypes = $this->calculator->getItemTypesForDropdown($isBeta);
        $grades = $this->calculator->getGradesForDropdown();
        $purchaseBudget = $this->usedBudgetBar();

        return view('buy_from_customer.create', compact('locations', 'contacts', 'itemTypes', 'grades', 'purchaseBudget'))
            ->with('input_data', $input_data)
            ->with('calculation', $calculation)
            ->with('saved_offer_id', $offer->id)
            ->with('bfcBeta', $isBeta);
    }

    public function calculate(Request $request)
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }

        $this->validateRequest($request, false);
        $lines = $request->input('lines', []);
        $calculation = $this->calculator->calculate($lines, $request->all(), $this->demandFor($request, true));

        // Auto-save a draft on every Calculate so history captures the
        // negotiation even if the cashier doesn't explicitly hit Save Draft.
        // If the form already carries an offer_id (a draft from a previous
        // Calculate on the SAME quote), update that draft in place instead
        // of spawning a duplicate. Sarah explicitly asked for this — one
        // BFC per quote, not one per click.
        $offerId = $request->input('offer_id') ?: null;
        $saved = DB::transaction(function () use ($request, $offerId) {
            return $this->saveOffer($request, 'draft', $offerId);
        });

        // Inject the saved id back into the request so the Save Draft / Accept /
        // Reject hidden-input forms below also carry it — otherwise clicking
        // Save Draft after auto-save would spawn a second BFC record.
        $request->merge(['offer_id' => $saved->id]);
        // Re-rendered rows keep who added them, so a later save by someone
        // else on this same page doesn't take over these lines.
        $reqLines = $request->input('lines', []);
        if (is_array($reqLines)) {
            foreach ($saved->lines as $sl) {
                if (!empty($sl->added_by) && isset($reqLines[$sl->line_order]) && is_array($reqLines[$sl->line_order])) {
                    $reqLines[$sl->line_order]['added_by'] = (int) $sl->added_by;
                }
            }
            $request->merge(['lines' => $reqLines]);
        }

        // "Leaving items with us": text the seller that their quote is ready.
        // Once per buy, so re-saving after an edit doesn't text them again.
        $quoteText = $this->textQuoteReady($request, $saved);

        $business_id = request()->session()->get('user.business_id');
        // Plain [id => name] list. Passing receipt_printer_type_attribute=true
        // makes forDropdown return ['locations'=>…, 'attributes'=>…]; this form
        // fed that array straight into Form::select, which rendered "locations"/
        // "attributes" optgroup garbage in the Store Location picker (and broke
        // page-wide select2 init). This screen doesn't use the printer/price-group
        // data-attributes, so ask for the flat list. (Sarah 2026-07-20)
        $locations = BusinessLocation::forDropdown($business_id, false);
        // Sellers can be customers as well as suppliers (a customer can sell us
        // their collection), so load all contacts (excludes leads), not just suppliers.
        $contacts = Contact::contactDropdown($business_id, false, true, true);
        $itemTypes = $this->calculator->getItemTypesForDropdown($this->isBeta($request));
        $grades = $this->calculator->getGradesForDropdown();
        $purchaseBudget = $this->usedBudgetBar();

        return view('buy_from_customer.create', compact('locations', 'contacts', 'itemTypes', 'grades', 'calculation', 'purchaseBudget'))
            ->with('input_data', $request->all())
            ->with('saved_offer_id', $saved->id)
            ->with('quote_text', $quoteText)
            ->with('bfcBeta', $this->isBeta($request));
    }

    /**
     * Sarah 11/26: customers who leave their items to get a quote get a Quo
     * text from their store's line when the cashier clicks Save and continue.
     * No prices (the offer is said in person, opening offer first); the item
     * list is optional. Returns what happened so the form can show it, or null
     * when the box is unticked. Never throws.
     */
    protected function textQuoteReady(Request $request, BuyCustomerOffer $offer)
    {
        if ($request->input('quote_ready_text') !== '1') {
            return null;
        }
        try {
            $this->ensureQuoteTextedColumn();
            $offer->refresh();
            if (!empty($offer->quote_ready_texted_at)) {
                return ['ok' => true, 'msg' => 'Already texted ' . \Carbon\Carbon::parse($offer->quote_ready_texted_at)->timezone('America/Los_Angeles')->format('g:i A') . '. Not texting again.'];
            }
            $offer->load(['lines', 'location', 'contact']);
            [$phone, $email] = $this->dropoffReach($offer);
            if ($phone === null && $email === null) {
                return ['ok' => false, 'msg' => 'No text sent: no valid phone number or email for this seller.'];
            }
            if ($phone !== null && ($owner = $this->phoneOwnerMismatch($offer)) && $request->input('phone_owner_ok') !== '1') {
                return ['ok' => false, 'msg' => 'Not texted: ' . $phone . ' belongs to ' . $owner . ' in our system, not ' . $offer->seller_first_name . '. Check the number with the customer.'];
            }
            $items = $request->input('quote_ready_items') === '1' ? $this->sellerReceiptData($offer, true)['items'] : [];

            if ($phone === null) {
                $sent = $this->dropoffEmail($offer, $email, 'ready', ['items' => $items]);
                if ($sent === true) {
                    DB::table('buy_customer_offers')->where('id', $offer->id)->update(['quote_ready_texted_at' => now()]);
                }
                \Log::info(sprintf('BFC quote-ready email for offer %s to %s by user %s: %s', $offer->id, $email, auth()->id(), $sent === true ? 'sent' : $sent));
                return $sent === true
                    ? ['ok' => true, 'msg' => 'Emailed ' . $email . ' that their quote is ready.']
                    : ['ok' => false, 'msg' => 'Could not email ' . $email . ': ' . $sent];
            }

            $message = $this->quoteReadyText($offer, $items);
            $result = (new \App\Services\OpenPhoneService())->sendFromStore(optional($offer->location)->name, $phone, $message);

            $uncertain = empty($result['success']) && (array_key_exists('uncertain', $result) ? (bool) $result['uncertain'] : true);
            if (!empty($result['success']) || $uncertain) {
                // Uncertain counts as sent so a re-save can't text them twice.
                DB::table('buy_customer_offers')->where('id', $offer->id)->update(['quote_ready_texted_at' => now()]);
            }
            \Log::info(sprintf('BFC quote-ready text for offer %s to %s by user %s: %s',
                $offer->id, $phone, auth()->id(), !empty($result['success']) ? 'sent' : ($result['msg'] ?? 'failed')));

            if (!empty($result['success'])) {
                return ['ok' => true, 'msg' => 'Texted ' . $phone . ' that their quote is ready.'];
            }
            return ['ok' => false, 'msg' => $uncertain
                ? 'The text to ' . $phone . ' may still go through. Check with the seller before texting again.'
                : 'Could not text ' . $phone . ': ' . ($result['msg'] ?? 'unknown error')];
        } catch (\Throwable $e) {
            \Log::warning('BFC quote-ready text failed for offer ' . $offer->id . ': ' . $e->getMessage());
            return ['ok' => false, 'msg' => 'Could not send the text. Try texting them from Quo.'];
        }
    }

    /** Wait-time choices on the drop-off text: key => [form label, text wording]. */
    const DROPOFF_WAITS = [
        '30m' => ['30–45 minutes', 'usually takes about 30–45 minutes'],
        '1-2h' => ['1–2 hours', 'usually takes about 1–2 hours'],
        '3-4h' => ['3–4 hours', 'usually takes about 3–4 hours'],
        'tomorrow' => ['By tomorrow', 'usually takes until tomorrow'],
    ];

    /**
     * POST /buy-from-customer/dropoff-text. Sarah 11/26: when the customer
     * leaves their items, the associate types a rough count and texts them the
     * expected wait. Saves the draft first (same as autosave) so the text is
     * tied to this buy; once per buy. Times are kept so real wait times can
     * replace the guessed table later (dropoff_texted_at -> quote_ready_texted_at).
     */
    public function dropoffText(Request $request)
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }
        $count = (int) $request->input('dropoff_count');
        $waitKey = (string) $request->input('dropoff_wait');
        if ($count < 1) {
            return response()->json(['success' => false, 'msg' => 'Type a rough count of their items first.']);
        }
        if (!isset(self::DROPOFF_WAITS[$waitKey])) {
            return response()->json(['success' => false, 'msg' => 'Pick a wait time.']);
        }
        $offerId = $request->input('offer_id') ?: null;
        if ($offerId && $this->offerIsFinalized($offerId)) {
            return response()->json(['success' => false, 'msg' => 'This buy is already finished.']);
        }

        try {
            $this->ensureQuoteTextedColumn();
            $offer = DB::transaction(function () use ($request, $offerId) {
                return $this->saveOffer($request, 'draft', $offerId, false);
            });
        } catch (\Throwable $e) {
            \Log::warning('BFC drop-off text: draft save failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'msg' => 'Could not save the buy. Fill in the seller and try again.']);
        }
        $offer->refresh();
        if (!empty($offer->dropoff_texted_at)) {
            return response()->json(['success' => true, 'offer_id' => $offer->id, 'already' => true,
                'msg' => 'Already texted the wait time at ' . \Carbon\Carbon::parse($offer->dropoff_texted_at)->timezone('America/Los_Angeles')->format('g:i A') . '.']);
        }

        $offer->load(['contact', 'location']);
        [$phone, $email] = $this->dropoffReach($offer);
        if ($phone === null && $email === null) {
            return response()->json(['success' => false, 'offer_id' => $offer->id, 'msg' => 'Enter the seller\'s phone number (or their email) first.']);
        }
        if ($phone !== null && ($owner = $this->phoneOwnerMismatch($offer)) && $request->input('phone_owner_ok') !== '1') {
            return response()->json(['success' => false, 'offer_id' => $offer->id, 'msg' => 'Not texted: ' . $phone . ' belongs to ' . $owner . ' in our system, not ' . $offer->seller_first_name . '. Check the number with the customer.']);
        }
        if ($phone === null) {
            $sent = $this->dropoffEmail($offer, $email, 'wait', ['count' => $count, 'waitText' => self::DROPOFF_WAITS[$waitKey][1]]);
            if ($sent === true) {
                DB::table('buy_customer_offers')->where('id', $offer->id)->update([
                    'dropoff_texted_at' => now(),
                    'dropoff_item_count' => $count,
                    'dropoff_wait' => $waitKey,
                ]);
            }
            \Log::info(sprintf('BFC drop-off email for offer %s to %s (%d items, %s) by user %s: %s', $offer->id, $email, $count, $waitKey, auth()->id(), $sent === true ? 'sent' : $sent));
            return response()->json($sent === true
                ? ['success' => true, 'offer_id' => $offer->id, 'msg' => 'Emailed ' . $email . ': quote in ' . self::DROPOFF_WAITS[$waitKey][0] . '.']
                : ['success' => false, 'offer_id' => $offer->id, 'msg' => 'Could not email ' . $email . ': ' . $sent]);
        }

        $first = trim((string) $offer->seller_first_name)
            ?: trim(strtok((string) ($offer->seller_name ?: optional($offer->contact)->name), ' ') ?: '');
        $store = stripos((string) optional($offer->location)->name, 'pico') !== false ? 'Nivessa on Pico' : 'Nivessa Hollywood';
        $message = ($first !== '' ? "Hi {$first}! " : 'Hi! ')
            . "Thanks for bringing your items (about {$count}) to {$store}. A quote this size "
            . self::DROPOFF_WAITS[$waitKey][1] . ". We'll text you as soon as it's ready.";

        try {
            $result = (new \App\Services\OpenPhoneService())->sendFromStore(optional($offer->location)->name, $phone, $message);
        } catch (\Throwable $e) {
            $result = ['success' => false, 'msg' => $e->getMessage(), 'uncertain' => true];
        }
        $uncertain = empty($result['success']) && (array_key_exists('uncertain', $result) ? (bool) $result['uncertain'] : true);
        if (!empty($result['success']) || $uncertain) {
            DB::table('buy_customer_offers')->where('id', $offer->id)->update([
                'dropoff_texted_at' => now(),
                'dropoff_item_count' => $count,
                'dropoff_wait' => $waitKey,
            ]);
        }
        \Log::info(sprintf('BFC drop-off text for offer %s to %s (%d items, %s) by user %s: %s',
            $offer->id, $phone, $count, $waitKey, auth()->id(), !empty($result['success']) ? 'sent' : ($result['msg'] ?? 'failed')));

        if (!empty($result['success'])) {
            return response()->json(['success' => true, 'offer_id' => $offer->id, 'msg' => 'Texted ' . $phone . ': quote in ' . self::DROPOFF_WAITS[$waitKey][0] . '.']);
        }
        return response()->json(['success' => false, 'offer_id' => $offer->id, 'msg' => $uncertain
            ? 'The text to ' . $phone . ' may still go through. Check with the seller before texting again.'
            : 'Could not text ' . $phone . ': ' . ($result['msg'] ?? 'unknown error')]);
    }

    /**
     * Where the drop-off messages go: [phone|null, email|null]. A phone wins
     * when it is real (10+ digits, not 0000000000 / 0000000001 fillers);
     * otherwise the seller's email (Sarah 11/29: sellers who won't give a
     * phone can give an email instead).
     */
    protected function dropoffReach(BuyCustomerOffer $offer)
    {
        $phone = trim((string) $offer->seller_phone) ?: trim((string) optional($offer->contact)->mobile);
        $digits = preg_replace('/\D/', '', $phone);
        if (strlen($digits) < 10 || preg_match('/^0+1?$/', $digits)) {
            $phone = null;
        }
        $email = trim((string) $offer->seller_email) ?: trim((string) optional($offer->contact)->email);
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $email = null;
        }
        return [$phone, $email];
    }

    /**
     * Walk-in typed a phone that already belongs to a contact with a different
     * name (11/28: one filler number was typed for 7 different sellers, so
     * a stranger got their texts). Returns that contact's name, or null.
     */
    protected function phoneOwnerMismatch(BuyCustomerOffer $offer)
    {
        if ($offer->seller_mode !== 'phone') {
            return null;
        }
        $typed = mb_strtolower(trim((string) $offer->seller_first_name));
        if ($typed === '') {
            return null;
        }
        // 11/29: one wrong number was typed for aatifa and then lance, and the
        // stranger got both quote texts. Also catch a number already used on
        // another seller's buy, not only one saved on a contact.
        $digits = substr(preg_replace('/\D+/', '', (string) $offer->seller_phone), -10);
        foreach ($this->otherBuyNamesForPhone($offer->business_id, $digits, $offer->id) as $nm) {
            if (mb_strpos(mb_strtolower($nm), $typed) === false) {
                return $nm . ' (another buy)';
            }
        }
        if (!$offer->contact) {
            return null;
        }
        $c = $offer->contact;
        $names = mb_strtolower(trim($c->first_name . ' ' . $c->last_name . ' ' . $c->name));
        if ($names === '' || mb_strpos($names, $typed) !== false) {
            return null;
        }
        return trim((string) $c->name) ?: 'another customer';
    }

    /** Seller names on other buys that used this phone (last 10 digits). */
    protected function otherBuyNamesForPhone($business_id, $digits, $excludeOfferId = null)
    {
        if (strlen((string) $digits) < 10) {
            return [];
        }
        try {
            $norm = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(seller_phone,''),' ',''),'-',''),'(',''),')',''),'.',''),'+','')";
            return BuyCustomerOffer::where('business_id', $business_id)
                ->when($excludeOfferId, function ($q) use ($excludeOfferId) { $q->where('id', '!=', $excludeOfferId); })
                ->whereRaw($norm . ' LIKE ?', ['%' . $digits])
                ->whereNotNull('seller_first_name')->where('seller_first_name', '!=', '')
                ->orderByDesc('id')->limit(20)
                ->get(['seller_first_name', 'seller_last_name'])
                ->map(function ($o) { return trim($o->seller_first_name . ' ' . $o->seller_last_name); })
                ->unique()->values()->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Drop-off email (no phone given). true when sent, else the reason. */
    protected function dropoffEmail(BuyCustomerOffer $offer, $email, $kind, array $extra = [])
    {
        $first = trim((string) $offer->seller_first_name)
            ?: trim(strtok((string) ($offer->seller_name ?: optional($offer->contact)->name), ' ') ?: '');
        $items = [];
        foreach (($extra['items'] ?? []) as $it) {
            $q = (float) $it['quantity'];
            $items[] = (fmod($q, 1.0) == 0.0 ? (int) $q : number_format($q, 2)) . 'x ' . $it['title'] . ($it['grade'] !== '' ? ' (' . $it['grade'] . ')' : '');
        }
        try {
            $resp = \App\Services\WebsiteBridge::erp('POST', '/buy-dropoff/email', [
                'to' => $email,
                'kind' => $kind,
                'firstName' => $first,
                'store' => stripos((string) optional($offer->location)->name, 'pico') !== false ? 'pico' : 'hollywood',
                'recordNo' => (string) $offer->buy_record_number,
                'count' => (int) ($extra['count'] ?? 0),
                'waitText' => (string) ($extra['waitText'] ?? ''),
                'items' => $items,
            ], 20);
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
        if (!empty($resp['success'])) {
            return true;
        }
        return trim((string) ($resp['message'] ?? '')) ?: 'unknown error';
    }

    protected function quoteReadyText(BuyCustomerOffer $offer, array $items)
    {
        $first = trim((string) $offer->seller_first_name)
            ?: trim(strtok((string) ($offer->seller_name ?: optional($offer->contact)->name), ' ') ?: '');
        $store = stripos((string) optional($offer->location)->name, 'pico') !== false ? 'Nivessa on Pico' : 'Nivessa Hollywood';
        $out = [($first !== '' ? "Hi {$first}! " : 'Hi! ') . "Your quote from {$store} is ready. Come by the store to hear your offer."];

        if (!empty($items)) {
            $out[] = '';
            $out[] = 'What you left with us:';
            $max = 25;
            foreach (array_slice($items, 0, $max) as $it) {
                $q = (float) $it['quantity'];
                $qty = fmod($q, 1.0) == 0.0 ? (int) $q : number_format($q, 2);
                $out[] = '- ' . $qty . 'x ' . $it['title'] . ($it['grade'] !== '' ? ' (' . $it['grade'] . ')' : '');
            }
            if (count($items) > $max) {
                $out[] = '+ ' . (count($items) - $max) . ' more';
            }
        }
        $out[] = '';
        $out[] = 'Buy #' . $offer->buy_record_number;

        return implode("\n", $out);
    }

    protected function ensureScreeningColumns()
    {
        if (Schema::hasTable('buy_customer_offers') && !Schema::hasColumn('buy_customer_offers', 'screen_intent')) {
            Schema::table('buy_customer_offers', function (Blueprint $table) {
                $table->string('screen_intent', 16)->nullable();
                $table->string('screen_other_offer', 8)->nullable();
                $table->decimal('screen_other_amount', 10, 2)->nullable();
                $table->string('screen_other_where', 80)->nullable();
                $table->decimal('screen_asking', 10, 2)->nullable();
            });
        }
    }

    protected function ensureQuoteTextedColumn()
    {
        if (Schema::hasTable('buy_customer_offers') && !Schema::hasColumn('buy_customer_offers', 'quote_ready_texted_at')) {
            Schema::table('buy_customer_offers', function (Blueprint $table) {
                $table->timestamp('quote_ready_texted_at')->nullable();
            });
        }
        if (Schema::hasTable('buy_customer_offers') && !Schema::hasColumn('buy_customer_offers', 'dropoff_texted_at')) {
            Schema::table('buy_customer_offers', function (Blueprint $table) {
                $table->timestamp('dropoff_texted_at')->nullable();
                $table->unsignedInteger('dropoff_item_count')->nullable();
                $table->string('dropoff_wait', 16)->nullable();
            });
        }
    }

    /** POST /buy-from-customer/beta/calculate: the Beta form's Calculate. */
    public function calculateBeta(Request $request)
    {
        $request->merge(['beta' => '1']);
        return $this->calculate($request);
    }

    // Laravel 5.8 has no $request->boolean() (it 500'd this page once).
    protected function isBeta(Request $request)
    {
        return $request->input('beta') == '1';
    }

    /** @var BuyDemandService|null shared so its per-request memo spans every calculate() call */
    protected $demandService = null;

    /**
     * The calculator's demand hook for a Beta request, null for the normal form.
     * $pinned reuses the multipliers already quoted on this offer (sidecar), so
     * the overpay guard on accept compares against the number the cashier was
     * shown, not one that drifted when the 6h demand cache refreshed.
     */
    protected function demandFor(Request $request, $pinned = false)
    {
        if (!$this->isBeta($request)) {
            return null;
        }
        $business_id = (int) $request->session()->get('user.business_id');
        $offerId = $pinned ? (int) $request->input('offer_id', 0) : 0;
        return $this->demandHook($business_id, $request->input('location_id'), $offerId ?: null, (array) $request->input('lines', []));
    }

    protected function demandHook($business_id, $locationId, $pinOfferId = null, array $allLines = [])
    {
        // The whole buy's quantity per kind (type + genre), so the overstock
        // check sees a lot split over several lines as one lot.
        $incoming = [];
        foreach ($allLines as $al) {
            $ik = ($al['item_type'] ?? '') . '|' . ($al['genre'] ?? '');
            $incoming[$ik] = ($incoming[$ik] ?? 0) + max(0, (float) ($al['quantity'] ?? 0));
        }
        if ($this->demandService === null) {
            $this->demandService = app(BuyDemandService::class);
        }
        $service = $this->demandService;
        $quoted = [];
        if ($pinOfferId) {
            $prev = $this->betaRecord($business_id, $pinOfferId);
            // A draft reopened more than a day later gets today's numbers,
            // except on accept / reject, which always pay what was quoted.
            $route = request()->route();
            $acceptOrReject = $route && in_array($route->getActionMethod(), ['accept', 'reject'], true);
            if (!$acceptOrReject && !empty($prev['updated_at']) && \Carbon\Carbon::parse($prev['updated_at'])->lt(now()->subDay())) {
                $prev = [];
            }
            foreach ((array) ($prev['lines'] ?? []) as $pl) {
                $quoted[self::demandLineKey($pl['line_order'] ?? '', $pl['item_type'] ?? '', $pl['title'] ?? '', $pl['genre'] ?? '')] = $pl;
            }
        }
        return function ($line, $i) use ($service, $business_id, $locationId, $quoted, $incoming) {
            $ik = ($line['item_type'] ?? '') . '|' . ($line['genre'] ?? '');
            if (isset($incoming[$ik])) {
                $line['incoming_quantity'] = $incoming[$ik];
            }
            $k = self::demandLineKey($i, $line['item_type'] ?? '', $line['title'] ?? '', $line['genre'] ?? '');
            if (isset($quoted[$k])) {
                $q = ['multiplier' => (float) ($quoted[$k]['multiplier'] ?? 1), 'level' => $quoted[$k]['level'] ?? 'normal', 'reason' => $quoted[$k]['reason'] ?? null];
                if (isset($quoted[$k]['margin'])) {
                    // base_margin = tier margin before the $20+ cap (older quotes: margin).
                    $q['margin'] = (float) ($quoted[$k]['base_margin'] ?? $quoted[$k]['margin']);
                    $q['tier'] = $quoted[$k]['tier'] ?? 'normal';
                    $q['super_fast'] = !empty($quoted[$k]['super_fast']);
                    $q['hv'] = \App\Services\BuyMarginSettings::get($business_id);
                }
                return $q;
            }
            return $service->forLine($line, $business_id, $locationId);
        };
    }

    protected static function demandLineKey($order, $itemType, $title, $genre = '')
    {
        return $order . '|' . $itemType . '|' . mb_strtolower(trim((string) $title)) . '|' . (string) $genre;
    }

    /**
     * GET /buy-from-customer/beta/demand: one line's demand bonus, so the Beta
     * form shows it the moment a type / genre / title is picked instead of
     * only after Save and continue. Same service and cache as Calculate.
     */
    public function betaDemand(Request $request)
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = (int) $request->session()->get('user.business_id');
        $locationId = (int) $request->input('location_id');
        if (!BusinessLocation::where('business_id', $business_id)->where('id', $locationId)->exists()) {
            return response()->json(BuyDemandService::normal());
        }
        if ($this->demandService === null) {
            $this->demandService = app(BuyDemandService::class);
        }
        $line = [
            'item_type' => (string) $request->input('item_type', ''),
            'title' => (string) $request->input('title', ''),
            'genre' => (string) $request->input('genre', ''),
            'discogs_median_price' => (float) $request->input('discogs_median_price', 0),
            'discogs_last_sold' => (string) $request->input('discogs_last_sold', ''),
            'discogs_never_sold' => $request->input('discogs_never_sold') == '1' ? '1' : '',
            // The form sends the buy's total for this type + genre.
            'incoming_quantity' => max(0, (float) $request->input('incoming_quantity', 0)),
        ];
        return response()->json($this->demandService->forLine($line, $business_id, $locationId));
    }

    /** Buy form signed lines: eBay asking-price lookup (SignedValueLookupService). */
    /**
     * Contacts that can be found by NAME in the buy form seller box — sellers
     * with no phone on file. Everyone else is phone or email only, so staff
     * can't pick the wrong person's account by name. (Sarah 2026-11-27)
     * 407 = "Scooter" (no phone; the account the buy form actually uses).
     */
    const NAME_LOOKUP_CONTACT_IDS = [407];

    /**
     * Seller picker lookup for the buy form: phone number or email (needs
     * the "@"). Name search only reaches NAME_LOOKUP_CONTACT_IDS.
     */
    public function sellerLookup(Request $request)
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = request()->session()->get('user.business_id');
        $q = trim((string) $request->input('q', ''));

        $query = Contact::where('business_id', $business_id)
            ->where('type', '!=', 'lead')
            ->active();

        $digits = preg_replace('/\D+/', '', $q);
        $hasLetters = (bool) preg_match('/[a-z]/i', $q);
        $nameMode = false;
        if (strpos($q, '@') !== false) {
            if (strlen($q) < 3) {
                return response()->json(['results' => []]);
            }
            $query->where('contacts.email', 'like', '%' . $q . '%');
        } elseif ($hasLetters) {
            if (mb_strlen($q) < 3) {
                return response()->json(['results' => []]);
            }
            // Letters, no "@": name search, allowlisted no-phone sellers only.
            $nameMode = true;
            $words = array_values(array_filter(preg_split('/\s+/', $q)));
            // Email needs the "@" (branch above) so a name can't be found
            // through the email column either.
            $query->whereIn('contacts.id', self::NAME_LOOKUP_CONTACT_IDS);
            foreach ($words as $word) {
                $query->where(function ($x) use ($word) {
                    $x->where('contacts.name', 'like', '%' . $word . '%')
                      ->orWhere('contacts.supplier_business_name', 'like', '%' . $word . '%');
                });
            }
        } else {
            if (strlen($digits) < 4) {
                return response()->json(['results' => []]);
            }
            $norm = function ($col) {
                return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE($col,''),' ',''),'-',''),'(',''),')',''),'.',''),'+','')";
            };
            $like = '%' . $digits . '%';
            $query->where(function ($w) use ($norm, $like) {
                $w->whereRaw($norm('contacts.mobile') . ' LIKE ?', [$like])
                  ->orWhereRaw($norm('contacts.alternate_number') . ' LIKE ?', [$like])
                  ->orWhereRaw($norm('contacts.landline') . ' LIKE ?', [$like]);
            });
        }

        if (!auth()->user()->can('supplier.view') && auth()->user()->can('supplier.view_own')) {
            $user_id = auth()->user()->id;
            $query->leftjoin('user_contact_access AS ucas', 'contacts.id', 'ucas.contact_id')
                ->where(function ($w) use ($user_id) {
                    $w->where('contacts.created_by', $user_id)->orWhere('ucas.user_id', $user_id);
                });
        }

        $rows = $query->select('contacts.id', 'contacts.name', 'contacts.mobile', 'contacts.email', 'contacts.contact_id')
            ->orderBy('contacts.name')
            ->limit(20)
            ->get();

        $results = $rows->map(function ($c) use ($nameMode, $q) {
            // Found by name only (not by their email) → mask phone + email.
            $byEmail = $nameMode && stripos((string) $c->email, $q) !== false;
            if ($nameMode && !$byEmail) {
                $ph = preg_replace('/\D+/', '', (string) $c->mobile);
                $last4 = strlen($ph) >= 4 ? substr($ph, -4) : '';
                $text = $c->name . ($last4 !== '' ? ' — phone ends in ' . $last4 : ' — no phone on file');
                return ['id' => $c->id, 'text' => $text, 'name' => $c->name, 'verify' => $last4 !== '' ? $last4 : null, 'masked' => true];
            }
            $text = $c->name;
            if (!empty($c->mobile)) $text .= ' — ' . $c->mobile;
            if (!empty($c->email)) $text .= ' — ' . $c->email;
            if (!empty($c->contact_id)) $text .= ' (' . $c->contact_id . ')';
            return ['id' => $c->id, 'text' => $text, 'name' => $c->name];
        })->values();

        // Phone-owner check on the buy form also wants names from past buys
        // that used this number (walk-ins without a contact). Not for the picker.
        if ($request->input('owner_check') && !$nameMode && strlen($digits) >= 10) {
            foreach ($this->otherBuyNamesForPhone($business_id, substr($digits, -10), $request->input('offer_id') ?: null) as $nm) {
                $results->push(['id' => null, 'text' => $nm, 'name' => $nm]);
            }
        }

        return response()->json(['results' => $results]);
    }

    /**
     * Jon 2026-12-10: music lines (vinyl / CD / cassette) with a Discogs release
     * fill the median box themselves instead of staff reading it off Discogs.
     * discogs.com blocks server requests, so this is the Discogs API's
     * sales-based price (what copies actually sold for): the VG+ figure stands
     * in for the release page's Median, and the form's grade multiplier does the
     * condition as it always has. The picked grade's own Discogs price comes
     * back for the note. Shares Mass Add's 3-day Discogs cache.
     * Sarah 2026-12-24: that figure runs far over real prices (Thriller $166 vs
     * our $27), so the box gets the lower of it and what we usually sell it for.
     */
    public function discogsMedian(Request $request)
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = (int) $request->session()->get('user.business_id');
        $releaseId = (int) $request->input('release_id');
        if ($releaseId <= 0) {
            return response()->json(['ok' => false, 'msg' => 'No Discogs release ID.']);
        }
        \App\Http\Controllers\ProductController::markDiscogsInteractive();
        $dg = app(\App\Http\Controllers\ProductController::class)->guardDiscogsData($business_id, $releaseId);
        if (!$dg) {
            return response()->json(['ok' => false, 'msg' => 'Discogs did not answer (busy). Try again in a minute or type the median.']);
        }
        $median = $dg['grades']['Very Good Plus (VG+)'] ?? null;
        if (!($median > 0)) {
            // Too few sales for a VG+ figure: next best grade, else the cheapest copy listed.
            foreach (['Near Mint (NM or M-)', 'Very Good (VG)', 'Mint (M)'] as $label) {
                if (!empty($dg['grades'][$label])) { $median = $dg['grades'][$label]; break; }
            }
        }
        $source = 'sold';
        if (!($median > 0) && !empty($dg['lowest'])) {
            $median = $dg['lowest'];
            $source = 'lowest';
        }
        $discogsPrice = $median > 0 ? round((float) $median, 2) : null;
        $discogsLowest = $source === 'lowest';
        // Sealed box ticked, or graded Mint (= sealed, as in BuyScanService): our sealed sales, not used.
        $sealed = $request->input('sealed') === '1' || strtolower(trim((string) $request->input('grade'))) === 'mint';
        $ours = null;
        try {
            $ours = app(\App\Http\Controllers\ProductController::class)->usualSalePrice(
                $business_id, $releaseId, (strpos((string) $request->input('item_type'), 'cd_') === 0 ? 'CD - ' : 'Vinyl - ') . ($sealed ? 'Sealed' : 'Used')
            );
        } catch (\Throwable $e) {
            \Log::warning('buy form usual price ' . $releaseId . ': ' . $e->getMessage());
        }
        if ($ours && $ours['price'] > 0 && (!($median > 0) || $ours['price'] < $median)) {
            $median = $ours['price'];
            $source = 'ours';
        }
        // No sales of our own to go by: over $100, stop at 3x the cheapest copy,
        // same rule as Mass Add (Sarah 2026-12-24).
        $capped = null;
        if (!$ours && $median > 0) {
            $held = \App\Http\Controllers\ProductController::capDiscogsValue((float) $median, $dg['lowest'], 'Very Good Plus (VG+)');
            if ($held < $median) {
                $median = $capped = round((float) $held, 2);
            }
        }
        if (!($median > 0)) {
            return response()->json(['ok' => false, 'msg' => 'Discogs has no price for this release. Type the median by hand.']);
        }
        $gradeLabel = \App\Http\Controllers\ProductController::buyGradeToMassAdd(
            (string) $request->input('grade'), (string) $request->input('item_type')
        );
        if ($gradeLabel === 'Sealed') $gradeLabel = 'Mint (M)';
        return response()->json([
            'ok' => true,
            'median' => round((float) $median, 2),
            'source' => $source,
            'discogs_price' => $discogsPrice,
            'discogs_lowest' => $discogsLowest,
            'capped' => $capped,
            'sealed' => $sealed,
            'our_price' => $ours['price'] ?? null,
            'our_sales' => $ours['sales'] ?? 0,
            'grade' => $gradeLabel,
            'grade_price' => $gradeLabel && !empty($dg['grades'][$gradeLabel]) ? round((float) $dg['grades'][$gradeLabel], 2) : null,
            'for_sale' => $dg['for_sale'],
            'lowest' => $dg['lowest'],
            'url' => 'https://www.discogs.com/release/' . $releaseId,
        ]);
    }

    public function signedEbayValue(Request $request)
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = (int) $request->session()->get('user.business_id');
        $type = (string) $request->input('item_type', '');
        if (!array_key_exists($type, \App\Services\SignedValueLookupService::FORMAT_WORDS)) {
            return response()->json(['ok' => false, 'msg' => 'Not a signed line.']);
        }
        return response()->json(app(\App\Services\SignedValueLookupService::class)
            ->lookup($business_id, mb_substr((string) $request->input('title', ''), 0, 200), $type));
    }

    protected function betaRecord($business_id, $offerId)
    {
        try {
            return BuyBetaOffers::get((int) $business_id, (int) $offerId);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Background autosave. Fired debounced from the form (and on tab-close via
     * sendBeacon) so the seller's name / phone / email and whatever items have
     * been entered persist to a Draft even if the cashier never clicks Save &
     * continue — "the contact is the asset." Best-effort: skips strict
     * validation, never creates Contact records (a half-typed phone would spawn
     * junk — that happens on the real Save), and swallows errors so a failed
     * autosave never disrupts the counter. Reuses offer_id so it's one draft per
     * quote, not one per keystroke. Returns the id so the form keeps updating it.
     */
    public function autosave(Request $request)
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }

        // Sarah 11/30: "Save as draft" button on step 1 posts here with
        // save_draft=1. Same draft as autosave, but errors are shown and the
        // cashier is sent to Buy history afterwards.
        $explicit = $request->input('save_draft') === '1';

        if (!$this->autosaveHasContent($request)) {
            if ($explicit) {
                return response()->json(['saved' => false, 'msg' => 'Nothing to save yet. Enter the seller or at least one item first.'], 422);
            }
            return response()->json(['saved' => false, 'offer_id' => $request->input('offer_id') ?: null]);
        }

        $offerId = $request->input('offer_id') ?: null;
        // A late autosave (in-flight AJAX or tab-hide beacon) landing after the
        // offer was rejected/accepted must not spawn a new draft copy of it.
        if ($offerId && $this->offerIsFinalized($offerId)) {
            if ($explicit) {
                return response()->json(['saved' => false, 'msg' => 'This buy is already finished, so it can\'t go back to a draft.'], 422);
            }
            return response()->json(['saved' => false, 'offer_id' => $offerId]);
        }
        try {
            $saved = DB::transaction(function () use ($request, $offerId) {
                return $this->saveOffer($request, 'draft', $offerId, false);
            });
        } catch (\Throwable $e) {
            \Log::warning('BFC autosave failed: ' . $e->getMessage());
            if ($explicit) {
                return response()->json(['saved' => false, 'msg' => 'Could not save the draft. Please try again.'], 500);
            }
            return response()->json(['saved' => false], 200);
        }

        if ($explicit) {
            $label = $saved->buy_record_number ? ('Buy #' . $saved->buy_record_number) : 'Buy';
            $request->session()->flash('status', ['success' => 1, 'msg' => $label . ' saved as a draft. Open it here to pick it back up.']);
            return response()->json(['saved' => true, 'offer_id' => $saved->id, 'redirect' => route('buy-from-customer.history')]);
        }

        return response()->json(['saved' => true, 'offer_id' => $saved->id]);
    }

    /**
     * Only autosave once something worth keeping has been entered — a seller
     * field, or a line the cashier actually filled in. Keeps the 7 blank default
     * rows from creating empty draft records on page load.
     */
    protected function autosaveHasContent(Request $request)
    {
        // Sarah 2026-07-19: a returning seller is identified by their existing
        // account alone, so picking one (even before any items are entered) is
        // enough to persist the draft — mirrors the walk-in path, which saves as
        // soon as a name / phone / email is typed. Guarded on seller_mode so a
        // leftover contact_id from a prior selection can't trigger it once the
        // cashier has switched to walk-in.
        if ($request->input('seller_mode') === 'contact' && trim((string) $request->input('contact_id', '')) !== '') {
            return true;
        }
        foreach (['seller_first_name', 'seller_last_name', 'seller_name', 'seller_phone', 'seller_email'] as $f) {
            if (trim((string) $request->input($f, '')) !== '') {
                return true;
            }
        }
        foreach ((array) $request->input('lines', []) as $line) {
            if (!is_array($line)) {
                continue;
            }
            if (trim((string) ($line['title'] ?? '')) !== '') return true;
            if (trim((string) ($line['discogs_link'] ?? '')) !== '') return true;
            if (trim((string) ($line['discogs_median_price'] ?? '')) !== '') return true;
        }
        return false;
    }

    public function store(Request $request)
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }

        $this->validateRequest($request, false);
        $offerId = $request->input('offer_id') ?: null;
        $saved = DB::transaction(function () use ($request, $offerId) {
            return $this->saveOffer($request, 'draft', $offerId);
        });

        return redirect()->route($this->isBeta($request) ? 'buy-from-customer.create' : 'buy-from-customer.original')
            ->with('status', ['success' => 1, 'msg' => 'Draft saved. This buy is NOT finished: nothing is paid and no store credit is added until you click Accept and finish buy.'])
            ->with('saved_offer_id', $saved->id);
    }

    public function accept(Request $request, $id = null)
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }

        // Andy 2026-10-28: a failed Accept (a $250+ buy needing Zak's OK, a
        // missing signature) redirected back to GET /calculate, which is a
        // blank form: no offer, no accept step, no approval box. He couldn't
        // finish the buy and each retry made another draft. Show the same
        // quote again with the error and the approval box open instead.
        // One-time exception, Sarah 2026-11-14: BFC-001382 (Mike Lohr, Pico)
        // was a real $40 store-credit buy but the seller left before signing.
        // Lets an admin record it with no signature; the $40 was already put
        // on his account by hand, so the payout is not added again below.
        $oneOffNoSig = (int) ($id ?? $request->input('offer_id')) === 1382
            && auth()->user()->hasRole('Admin#' . request()->session()->get('user.business_id'));

        try {
            $this->validateRequest($request, true);
            if (!$oneOffNoSig) {
                $this->validateAcceptCompliance($request);
            }
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->reshowQuoteWithErrors($request, $e);
        }

        $offerId = $id ?? ($request->input('offer_id') ?: null);
        $result = DB::transaction(function () use ($request, $offerId) {
            $offer = $this->saveOffer($request, 'accepted', $offerId);
            $created = $this->createPurchaseFromOffer($offer, $offer->payout_type);
            $offer->accepted_purchase_id = $created['purchase']->id;
            $offer->save();
            // A store-credit payout actually owes the seller money — add it to
            // their contacts.balance (the store-credit pool the profile shows
            // and checkout spends from). Without this the purchase recorded the
            // payout but the credit was invisible and unusable. Mirror
            // ContactController::updateStoreCredit (balance + audit + storefront
            // sync). Inside the same transaction so a failure rolls back the
            // whole acceptance rather than leaving credit without a purchase.
            $created['credit'] = null;
            if ($offer->payout_type === 'store_credit' && !$offer->is_donated && (int) $offer->id !== 1382) {
                $created['credit'] = $this->creditStoreCreditPayout($offer, $created['purchase']);
            }
            $created['offer_id'] = $offer->id;
            return $created;
        });
        if ($this->usedApprovalId) {
            BuyApprovalController::markUsed($this->usedApprovalId, $result['offer_id']);
        }

        $msg = sprintf(
            'Offer accepted. Created %d draft purchase line(s)%s. Use "Send to Mass Add" on this sheet to list them.',
            $result['materialized'],
            $result['skipped_no_title'] > 0
                ? sprintf(' (skipped %d untitled line(s) — not added to inventory)', $result['skipped_no_title'])
                : ''
        );
        if (!empty($result['carried'])) {
            $msg .= sprintf(' %d item(s) we already carry were added to stock right away (purchase %s).',
                $result['carried'], optional($result['carried_purchase'])->ref_no);
        }

        // Straight to the intake sheet — that's the printout Sarah wants in
        // hand right after the box changes ownership, not buried in History.
        // Sarah 2026-10-26: tell the cashier in plain words that the credit
        // is on the account now (Andy kept adding it by hand while unsure).
        return redirect()->route('buy-from-customer.intake-sheet', $result['offer_id'])
            ->with('status', ['success' => 1, 'msg' => $msg])
            ->with('bfc_finished', ['credit' => $result['credit']]);
    }

    /**
     * Re-render the calculated quote (same draft, via calculate()) with the
     * accept step's errors, keeping what the cashier typed there. Accept-only
     * fields are taken out of the quote input so they don't come back as
     * hidden fields; the visible ones refill from old input. Passwords and
     * the signature are never refilled.
     */
    protected function reshowQuoteWithErrors(Request $request, \Illuminate\Validation\ValidationException $e)
    {
        $request->flashExcept(['approver_password', 'seller_signature_data', '_token']);
        $request->replace($request->except([
            'final_amount_paid', 'seller_signature_data', 'compliance_items_owned', 'compliance_sales_final',
            'approver_username', 'approver_password', 'overpay_request_id', 'is_donated', '_token',
        ]));
        view()->share('errors', (new \Illuminate\Support\ViewErrorBag)->put('default', new \Illuminate\Support\MessageBag($e->errors())));
        return $this->calculate($request);
    }

    public function reject(Request $request, $id = null)
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }

        $this->validateRequest($request, true);
        $request->validate([
            'rejection_reason' => 'required|string|max:1000',
        ]);

        $offerId = $id ?? ($request->input('offer_id') ?: null);
        // A second "No deal" submit (Enter in the reason box + click, double
        // click) used to hit saveOffer with an already-rejected id, which spawns
        // a fresh BFC and left a duplicate rejected buy in History. Treat a
        // repeat reject of a closed offer as a no-op. (Quenton 2026-10-22)
        if ($offerId && $this->offerIsFinalized($offerId)) {
            return redirect()->route('buy-from-customer.history')
                ->with('status', ['success' => 1, 'msg' => 'Offer marked as rejected.']);
        }
        DB::transaction(function () use ($request, $offerId) {
            $this->saveOffer($request, 'rejected', $offerId);
        });

        return redirect()->route('buy-from-customer.history')
            ->with('status', ['success' => 1, 'msg' => 'Offer marked as rejected.']);
    }

    public function destroy($id)
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        // Only admins can delete buy-from-customer history records.
        // Cashiers and other staff can view history but not destroy entries.
        if (!auth()->user()->hasRole('Admin#' . $business_id)) {
            return redirect()->route('buy-from-customer.history')
                ->with('status', ['success' => 0, 'msg' => 'Only admins can delete buy-from-customer records.']);
        }

        $offer = BuyCustomerOffer::where('business_id', $business_id)->findOrFail($id);

        // Accepted offers are tied to a real Purchase record (money paid out).
        // Refuse to delete those from the UI — they have to be voided through
        // the normal purchase flow first.
        if ($offer->status === 'accepted') {
            return redirect()->route('buy-from-customer.history')
                ->with('status', ['success' => 0, 'msg' => 'Cannot delete an accepted offer — void the linked purchase first.']);
        }

        $offer->lines()->delete();
        $offer->delete();

        return redirect()->route('buy-from-customer.history')
            ->with('status', ['success' => 1, 'msg' => 'Offer deleted.']);
    }

    public function history()
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $showAll = filter_var(request()->input('show_all'), FILTER_VALIDATE_BOOLEAN);

        // Diagnostic counts so Sarah can tell at a glance whether records exist
        // and which business_id they were saved under. If the totals disagree
        // with what she expects, the ?show_all=1 toggle reveals every record.
        $diagnostics = [
            'business_id' => $business_id,
            'total_in_db' => BuyCustomerOffer::count(),
            'total_for_business' => BuyCustomerOffer::where('business_id', $business_id)->count(),
            'distinct_business_ids' => BuyCustomerOffer::select('business_id')->distinct()->pluck('business_id')->all(),
            'show_all' => $showAll,
        ];

        $query = BuyCustomerOffer::with(['contact', 'createdBy', 'acceptedPurchase', 'location']);
        if (!$showAll) {
            $query->where('business_id', $business_id);
        }
        $offers = $query->latest()->paginate(30)->appends(request()->only('show_all'));

        $is_admin = auth()->user()->hasRole('Admin#' . $business_id);

        // Offers priced on the Beta form get a tag (sidecar, see BuyBetaOffers).
        $betaOffers = [];
        try {
            $betaOffers = BuyBetaOffers::load((int) $business_id);
        } catch (\Throwable $e) {
            $betaOffers = [];
        }

        return view('buy_from_customer.history', compact('offers', 'diagnostics', 'is_admin', 'betaOffers'));
    }

    /**
     * Buy results: what accepted buys cost vs. what they've sold for and how
     * fast, grouped by item type / median tier / grade / destination / store.
     * Admin-only since it shows margins. Read-only — see BuyResultsReportService.
     */
    public function results(Request $request, BuyResultsReportService $report)
    {
        $business_id = request()->session()->get('user.business_id');
        if (!$this->productUtil->is_admin(auth()->user(), $business_id)) {
            abort(403, 'Unauthorized action.');
        }

        $start = $request->input('start') ?: now()->subYear()->format('Y-m-d');
        $end = $request->input('end') ?: now()->format('Y-m-d');
        $location_id = $request->input('location_id') ?: null;
        $group_by = $request->input('group_by', 'item_type');

        $data = $report->build($business_id, $start, $end, $location_id, $group_by);
        $locations = BusinessLocation::forDropdown($business_id)->toArray();
        $group_options = BuyResultsReportService::GROUPS;

        return view('buy_from_customer.results', compact('data', 'start', 'end', 'location_id', 'locations', 'group_options'));
    }

    /**
     * Printable intake sheet for an accepted purchase: who it was bought
     * from/by, the record #, where the box is being stored, what was paid,
     * and its contents. Any logged-in employee can view/print this (not
     * gated on purchase.create) — the whole point is that whoever finds the
     * box later can look it up, not just the person who bought it.
     */
    public function intakeSheet($id)
    {
        $this->ensureCollectionStorageAndDispositionColumns();

        $business_id = request()->session()->get('user.business_id');
        $offer = BuyCustomerOffer::with(['lines', 'contact', 'createdBy', 'location'])
            ->where('business_id', $business_id)
            ->findOrFail($id);
        // Labels only: include Beta-only types so eBay-value lines are named.
        $itemTypes = $this->calculator->getItemTypesForDropdown(true, true);

        // Jon 2026-10-26: what the associate entered vs what the system said.
        // Pricing is for admins and the person who made the buy.
        $showInputs = (int) $offer->created_by === (int) auth()->id()
            || $this->productUtil->is_admin(auth()->user(), $business_id);
        $inputs = null;
        if ($showInputs) {
            $isCredit = $offer->payout_type === 'store_credit';
            $bonus = (float) ($this->calculator->getRules()['credit_bonus_multiplier'] ?? 1.5);
            $maxCash = round((float) $offer->calculated_cash_total * 0.95, 2);
            // Suggestions were whole dollars from 10/26 6:47pm (PR #199).
            if ((string) ($offer->accepted_at ?: $offer->updated_at) >= '2026-10-26 18:47:00') {
                $maxCash = BuyOfferCalculatorService::roundOffer($maxCash);
            }
            $max = $isCredit ? round($maxCash * $bonus, 2) : $maxCash;
            $paid = (float) ($isCredit ? $offer->final_offer_credit : $offer->final_offer_cash);
            $demand = [];
            try {
                foreach ((array) data_get(BuyBetaOffers::get((int) $business_id, (int) $offer->id), 'lines', []) as $d) {
                    $demand[$d['line_order'] ?? ''] = $d;
                }
            } catch (\Throwable $e) {
                $demand = [];
            }
            $inputs = compact('isCredit', 'max', 'paid', 'demand');
        }

        return view('buy_from_customer.intake_sheet', compact('offer', 'itemTypes', 'inputs'));
    }

    /**
     * POST /buy-from-customer/{id}/send-receipt
     *
     * Sarah 2026-11-09: send the seller a receipt for a finished buy, by
     * email (nivessa.com mailbox, same look as POS receipts) or text (the
     * store's own Quo line). mode=itemized lists every item; mode=total is
     * just the item count and what we paid. No per-item prices: the payout
     * is one negotiated total, so line values wouldn't add up to it.
     */
    public function sendSellerReceipt(Request $request, $id)
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $request->session()->get('user.business_id');
        $offer = BuyCustomerOffer::with(['lines', 'contact', 'location'])
            ->where('business_id', $business_id)
            ->find($id);
        if (!$offer) {
            return response()->json(['success' => false, 'msg' => 'Buy not found.']);
        }
        if ($offer->status !== 'accepted') {
            return response()->json(['success' => false, 'msg' => 'This buy is not finished yet. Accept it first.']);
        }

        $channel = $request->input('channel') === 'text' ? 'text' : 'email';
        $itemized = $request->input('mode') !== 'total';
        $r = $this->sellerReceiptData($offer, $itemized);

        try {
            if ($channel === 'email') {
                $email = trim((string) $request->input('to'));
                if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    return response()->json(['success' => false, 'msg' => 'Enter a valid email address.']);
                }
                $resp = \App\Services\WebsiteBridge::erp('POST', '/receipts/buy-email', array_merge(['to' => $email], $r), 20);
                if (empty($resp['success'])) {
                    $why = trim((string) ($resp['message'] ?? ''));
                    return response()->json(['success' => false, 'msg' => 'Could not send' . ($why !== '' ? ': ' . $why : '. Try again.')]);
                }
                $sentTo = $email;
            } else {
                $phone = preg_replace('/[^\d+]/', '', (string) $request->input('to'));
                if (strlen(preg_replace('/\D/', '', $phone)) < 10) {
                    return response()->json(['success' => false, 'msg' => 'Enter a valid phone number.']);
                }
                $result = (new \App\Services\OpenPhoneService())->sendFromStore(
                    optional($offer->location)->name,
                    $phone,
                    $this->sellerReceiptText($r)
                );
                if (empty($result['success'])) {
                    $uncertain = array_key_exists('uncertain', $result) ? (bool) $result['uncertain'] : true;
                    return response()->json(['success' => false, 'msg' => $uncertain
                        ? 'The text may still go through. Check with the seller before sending again.'
                        : 'Could not send: ' . ($result['msg'] ?? 'unknown error')]);
                }
                $sentTo = $phone;
            }
        } catch (\Throwable $e) {
            \Log::warning('sendSellerReceipt failed for offer ' . $offer->id . ': ' . $e->getMessage());
            return response()->json(['success' => false, 'msg' => 'Could not send. Try again.']);
        }

        \Log::info(sprintf('BFC seller receipt (%s, %s) sent for %s to %s by user %s',
            $channel, $itemized ? 'itemized' : 'total', $offer->buy_record_number, $sentTo, auth()->id()));

        return response()->json([
            'success' => true,
            'msg' => ($itemized ? 'Itemized receipt ' : 'Receipt ') . ($channel === 'email' ? 'emailed' : 'texted') . ' to ' . $sentTo . '.',
        ]);
    }

    protected function sellerReceiptData(BuyCustomerOffer $offer, $itemized)
    {
        $isCredit = $offer->payout_type === 'store_credit';
        $payoutLabel = [
            'cash_in_store' => 'Cash',
            'store_credit' => 'Store credit',
            'zelle_venmo' => 'Zelle / Venmo',
        ][$offer->payment_method] ?? ($isCredit ? 'Store credit' : 'Cash');

        $sellerName = trim($offer->seller_first_name . ' ' . $offer->seller_last_name)
            ?: ($offer->seller_name ?: optional($offer->contact)->name);

        $items = [];
        if ($itemized) {
            $types = $this->calculator->getItemTypesForDropdown(true, true);
            foreach ($offer->lines as $line) {
                $qty = (float) $line->quantity;
                if ($qty <= 0) {
                    continue;
                }
                $typeLabel = $types[$line->item_type] ?? ucwords(str_replace('_', ' ', (string) $line->item_type));
                $title = trim((string) $line->title);
                $items[] = [
                    'title' => $title !== '' ? $title : $typeLabel,
                    'type' => $title !== '' ? $typeLabel : '',
                    'grade' => trim((string) $line->condition_grade),
                    'quantity' => $qty,
                ];
            }
        }

        $when = $offer->accepted_at ?: $offer->updated_at;

        return [
            'sellerName' => (string) $sellerName,
            'recordNo' => $offer->buy_record_number,
            'buyDate' => $when ? \Carbon\Carbon::parse($when)->timezone('America/Los_Angeles')->format('F j, Y \a\t g:i A') : '',
            'storeLocation' => strtolower((string) optional($offer->location)->name),
            'payoutLabel' => $payoutLabel,
            'total' => round((float) ($isCredit ? $offer->final_offer_credit : $offer->final_offer_cash), 2),
            'itemCount' => $offer->total_item_quantity,
            'items' => $items,
            'donated' => (bool) $offer->is_donated,
        ];
    }

    protected function sellerReceiptText(array $r)
    {
        $first = trim(strtok((string) $r['sellerName'], ' ') ?: '');
        $store = stripos($r['storeLocation'], 'pico') !== false ? 'Nivessa on Pico' : 'Nivessa Hollywood';
        $out = [($first !== '' ? "Hi {$first}! " : 'Hi! ') . "Thanks for selling to {$store}."];
        $out[] = 'Buy #' . $r['recordNo'] . ($r['buyDate'] !== '' ? ', ' . $r['buyDate'] : '');

        if (!empty($r['items'])) {
            $out[] = '';
            $max = 25;
            foreach (array_slice($r['items'], 0, $max) as $it) {
                $q = (float) $it['quantity'];
                $qty = fmod($q, 1.0) == 0.0 ? (int) $q : number_format($q, 2);
                $out[] = '- ' . $qty . 'x ' . $it['title'] . ($it['grade'] !== '' ? ' (' . $it['grade'] . ')' : '');
            }
            if (count($r['items']) > $max) {
                $out[] = '+ ' . (count($r['items']) - $max) . ' more lines';
            }
            $out[] = '';
        }

        $out[] = 'Items: ' . $r['itemCount'];
        $out[] = $r['donated']
            ? 'Donated (no payout). Thank you!'
            : 'Paid: $' . number_format($r['total'], 2) . ' ' . strtolower($r['payoutLabel']);
        if (!$r['donated'] && stripos($r['payoutLabel'], 'credit') !== false) {
            $out[] = 'Your store credit is on your account, ready to use at either store.';
        }

        return implode("\n", $out);
    }

    /**
     * Shared, store-wide list of where every purchased collection physically
     * ended up. Visible/editable to any logged-in employee (not gated on
     * purchase.create) so whoever finds a box — not just whoever bought it —
     * can look up or correct its location.
     */
    public function storageLocations()
    {
        $this->ensureCollectionStorageAndDispositionColumns();

        $business_id = request()->session()->get('user.business_id');
        $search = trim((string) request()->input('q', ''));
        $locationId = request()->input('location_id');

        $query = BuyCustomerOffer::with(['contact', 'createdBy', 'lines', 'location', 'processingStatusUpdatedBy'])
            ->where('business_id', $business_id)
            ->where('status', 'accepted');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('storage_location', 'like', "%{$search}%")
                    ->orWhere('seller_name', 'like', "%{$search}%")
                    ->orWhere('seller_first_name', 'like', "%{$search}%")
                    ->orWhere('seller_last_name', 'like', "%{$search}%");
            });
        }

        if ($locationId !== null && $locationId !== '') {
            $query->where('location_id', $locationId);
        }

        $offers = $query->latest('accepted_at')->paginate(50)->appends(request()->only('q', 'location_id'));
        $locations = BusinessLocation::forDropdown($business_id, true);

        return view('buy_from_customer.storage_locations', compact('offers', 'search', 'locations', 'locationId'));
    }

    public function updateStorageLocation(Request $request, $id)
    {
        $this->ensureCollectionStorageAndDispositionColumns();

        $business_id = request()->session()->get('user.business_id');
        $offer = BuyCustomerOffer::where('business_id', $business_id)->findOrFail($id);

        $request->validate([
            'storage_location' => 'nullable|string|max:255',
        ]);

        $offer->storage_location = trim((string) $request->input('storage_location', '')) ?: null;
        $offer->storage_location_updated_by = request()->session()->get('user.id');
        $offer->storage_location_updated_at = now();
        $offer->save();

        return response()->json([
            'success' => true,
            'storage_location' => $offer->storage_location,
            'updated_by' => optional(auth()->user())->user_full_name ?? optional(auth()->user())->username,
            'updated_at' => optional($offer->storage_location_updated_at)->format('M j, Y g:ia'),
        ]);
    }

    /**
     * Where a purchased collection is in being sorted/priced/shelved. Same
     * shared, store-wide editability as storage_location above — whoever is
     * working a box updates it, so the status always reflects who touched
     * it last.
     */
    public function updateProcessingStatus(Request $request, $id)
    {
        $this->ensureCollectionStorageAndDispositionColumns();

        $business_id = request()->session()->get('user.business_id');
        $offer = BuyCustomerOffer::where('business_id', $business_id)->findOrFail($id);

        $request->validate([
            'processing_status' => 'required|string|in:not_started,in_progress,complete',
        ]);

        $currentName = trim((string) (optional(auth()->user())->user_full_name ?? optional(auth()->user())->username ?? ''));

        $contributors = json_decode($offer->processing_status_contributors ?: '[]', true) ?: [];
        if ($currentName !== '' && !in_array($currentName, $contributors, true)) {
            $contributors[] = $currentName;
        }

        $offer->processing_status = $request->input('processing_status');
        $offer->processing_status_updated_by = request()->session()->get('user.id');
        $offer->processing_status_updated_at = now();
        $offer->processing_status_contributors = json_encode($contributors);
        $offer->save();

        return response()->json([
            'success' => true,
            'processing_status' => $offer->processing_status,
            'updated_by' => $currentName,
            'updated_at' => optional($offer->processing_status_updated_at)->format('M j, Y g:ia'),
            'meta' => $offer->processing_status_meta,
        ]);
    }

    protected function validateRequest(Request $request, $requireFinal)
    {
        if (!$request->has('payment_method') && $request->has('payout_type')) {
            $request->merge([
                'payment_method' => $request->input('payout_type') === 'store_credit' ? 'store_credit' : 'cash_in_store',
            ]);
        }

        $rules = [
            'location_id' => 'nullable|integer',
            'seller_mode' => 'required|in:contact,phone',
            // Sarah 2026-07-19: the seller must be identified before a quote can
            // be produced ("the contact is the asset"). Returning seller → an
            // existing account must be picked; new / walk-in → at minimum a name
            // and phone so the buy is tied to a real, reachable person. These
            // run on calculate (quote), store, and accept, so the gate holds at
            // every step, not just the first Calculate.
            'contact_id' => 'nullable|integer|required_if:seller_mode,contact',
            'seller_name' => 'nullable|string|max:255',
            'seller_first_name' => 'nullable|string|max:120|required_if:seller_mode,phone',
            'seller_last_name' => 'nullable|string|max:120',
            // Sarah 11/30: walk-ins must give their own phone (email is optional).
            // Sarah 11/30 pm: not everyone has a phone. Walk-ins give their own
            // 10-digit phone OR an email (the account is then found by email).
            'seller_phone' => 'nullable|string|max:30' . ($request->input('seller_mode') === 'phone' ? '|required_without:seller_email|regex:/\d{3}\D*\d{3}\D*\d{4}/' : ''),
            'seller_email' => 'nullable|email|max:191',
            'seller_id_type' => 'nullable|string|max:60',
            'seller_id_last_four' => 'nullable|regex:/^[0-9]{1,4}$/',
            'payment_method' => 'required|in:cash_in_store,store_credit,zelle_venmo',
            'lines' => 'required|array|min:1',
            'lines.*.item_type' => 'required|string|max:60',
            'lines.*.quantity' => 'required|numeric|min:0.0001',
            'lines.*.discogs_median_price' => 'nullable|numeric|min:0',
            'lines.*.condition_grade' => 'nullable|string|max:30',
            'lines.*.disposition' => 'nullable|string|in:store,discogs,ebay,hollywood,trash,clearance_bin',
            'starting_offer_cash' => 'nullable|numeric|min:0',
            'starting_offer_credit' => 'nullable|numeric|min:0',
            'second_offer_cash' => 'nullable|numeric|min:0',
            'second_offer_credit' => 'nullable|numeric|min:0',
            'final_offer_cash' => 'nullable|numeric|min:0',
            'final_offer_credit' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string|max:5000',
            'price_override_reason' => 'nullable|string|max:500',
            // Sarah 2026-07-09: the accept step captures the actual amount paid
            // in one field, tagged with the payment method chosen there.
            'final_amount_paid' => 'nullable|numeric|min:0',
        ];

        if ($requireFinal) {
            $rules['final_offer_cash'] = 'required|numeric|min:0';
            $rules['final_offer_credit'] = 'required|numeric|min:0';
        }

        $request->validate($rules, [
            'contact_id.required_if' => 'Select the seller\'s existing account before getting a quote.',
            'seller_first_name.required_if' => 'Enter the seller\'s first name before getting a quote.',
            'seller_phone.required_without' => 'Type the seller\'s own phone number, or their email if they don\'t have a phone, before getting a quote.',
            'seller_phone.regex' => 'Enter the seller\'s full 10-digit phone number.',
        ]);
        $this->validateLineSanity($request);

        if ($requireFinal && !filter_var($request->input('is_donated'), FILTER_VALIDATE_BOOLEAN)) {
            // Sarah 2026-05-19: starting / 2nd / final offers are editable again,
            // so the calculator now respects user-typed offer values. To still
            // detect when the cashier actually overrode the suggested final, we
            // recompute the calculator's pure auto-final by passing an empty
            // offerInputs array (which forces the 50% / 75% / 95% defaults), and
            // compare that to whatever the cashier submitted. If they diverge,
            // require an override reason. Skipped entirely for a donated
            // collection — dropping to $0 is the whole point of "Donated" and
            // doesn't need a manager-approval-style reason typed in.
            // Beta: the demand bonus is part of the system number, so the guard
            // below compares against the bumped (quoted) figure.
            $autoCalc = $this->calculator->calculate($request->input('lines', []), [], $this->demandFor($request, true));
            $pm = $request->input('payment_method');
            $autoFinal = $pm === 'store_credit' ? (float) $autoCalc['final_offer_credit'] : (float) $autoCalc['final_offer_cash'];
            // Prefer the amount the cashier typed on the accept step; fall back
            // to the negotiated final from the offer table otherwise.
            $finalAmountPaid = $request->input('final_amount_paid');
            $final = is_numeric($finalAmountPaid)
                ? (float) $finalAmountPaid
                : ($pm === 'store_credit' ? (float) $request->input('final_offer_credit') : (float) $request->input('final_offer_cash'));
            // Jon 2026-10-26: only paying MORE than the suggestion needs a reason.
            if ($final - $autoFinal > 0.009) {
                $request->validate([
                    'price_override_reason' => 'required|string|max:500',
                ]);
            }
            // Sarah 2026-10-08: Quenton paid $115 cash for a collection the
            // calculator valued at $24.23. Paying way over the system's number
            // is a hard stop: an override reason isn't enough, Luis (or a
            // manager) has to sign off with their own login. Buys from the same
            // seller in the last 24h are added in so a collection can't be split
            // into small buys to slip under the limit.
            $creditBonus = (float) ($this->calculator->getRules()['credit_bonus_multiplier'] ?? 1) ?: 1;
            $toCash = function ($amt, $isCredit) use ($creditBonus) {
                return $isCredit ? (float) $amt / $creditBonus : (float) $amt;
            };
            $paidCash = $toCash($final, $pm === 'store_credit');
            $autoCash = $toCash($autoFinal, $pm === 'store_credit');
            foreach ($this->recentSellerBuys($request) as $prior) {
                $priorCredit = $prior->payout_type === 'store_credit';
                $paidCash += $toCash($priorCredit ? $prior->final_offer_credit : $prior->final_offer_cash, $priorCredit);
                $autoCash += BuyOfferCalculatorService::roundOffer((float) $prior->calculated_cash_total * 0.95);
            }
            $approver = null;
            if (self::isOverpay($paidCash, $autoCash)) {
                // Luis / Zak / a manager: here, by login, or from their phone.
                $approver = $this->resolveApprover($request, $pm, $final);
                if (!$approver) {
                    $msg = self::overpayMessage($final, $autoFinal, $request->input('location_id'), $pm)
                        . self::flatRateNudge((array) $request->input('lines', []), $this->isBeta($request));
                    if ($request->filled('approver_username')) {
                        $msg .= ' The approval login was not accepted.';
                    }
                    throw \Illuminate\Validation\ValidationException::withMessages(['final_amount_paid' => $msg]);
                }
                $request->merge(['price_override_reason' => mb_substr(sprintf(
                    '[Over limit: paid $%s vs system $%s, approved by %s] %s',
                    number_format($final, 2), number_format($autoFinal, 2),
                    trim($approver->first_name . ' ' . $approver->last_name),
                    $request->input('price_override_reason')
                ), 0, 500)]);
            }

            // Jon 2026-10-23: a buy worth $250+ in cash, or a seller's 3rd buy
            // in 7 days, needs Luis / Zak / a manager too, even at the system
            // price (a big pile of flat-rate items adds up with no overpay).
            $thisCash = $toCash($final, $pm === 'store_credit');
            $reasons = [];
            if ($thisCash >= self::SIGNOFF_CASH) {
                $reasons[] = sprintf('this buy is worth $%s cash (over $%d)', number_format($thisCash, 2), self::SIGNOFF_CASH);
            }
            // A whole bulk lot graded Near Mint / Mint is rare (sealed excluded).
            $mintLots = 0;
            foreach ((array) $request->input('lines', []) as $bl) {
                if (in_array((string) ($bl['condition_grade'] ?? ''), ['Near Mint', 'Mint'], true)
                    && (float) ($bl['quantity'] ?? 0) > 0
                    && $this->calculator->isBulkGraded((string) ($bl['item_type'] ?? ''))) {
                    $mintLots++;
                }
            }
            // Signed items worth over $100: someone checks the signature.
            $signedBig = 0;
            foreach ((array) $request->input('lines', []) as $bl) {
                if ((isset(BuyOfferCalculatorService::SIGNED_TYPES[$bl['item_type'] ?? '']) || (($bl['item_type'] ?? '') === 'individual_vinyl' && !empty($bl['signed'])))
                    && (float) ($bl['discogs_median_price'] ?? 0) > BuyOfferCalculatorService::SIGNED_SIGNOFF_VALUE) {
                    $signedBig++;
                }
            }
            if ($signedBig > 0) {
                $reasons[] = sprintf('%d signed item%s worth over $%d (check the signature)', $signedBig, $signedBig === 1 ? ' is' : 's are', BuyOfferCalculatorService::SIGNED_SIGNOFF_VALUE);
            }
            if ($mintLots > 0) {
                $reasons[] = sprintf('%d bulk lot%s graded Near Mint / Mint', $mintLots, $mintLots === 1 ? ' is' : 's are');
            }
            $weekBuys = $this->recentSellerBuys($request, self::SIGNOFF_REPEAT_DAYS * 24)->count();
            if ($weekBuys >= self::SIGNOFF_REPEAT_PRIOR) {
                $reasons[] = sprintf('this seller already sold to us %d times in the last %d days', $weekBuys, self::SIGNOFF_REPEAT_DAYS);
            }
            if (!empty($reasons)) {
                $approver = $approver ?: $this->resolveApprover($request, $pm, $final);
                if (!$approver) {
                    $msg = sprintf('A manager has to approve this buy: %s. Ask %s or a manager to type their login below.',
                        implode(' and ', $reasons), self::overpayContactName($request->input('location_id')));
                    if ($request->filled('approver_username')) {
                        $msg .= ' The approval login was not accepted.';
                    }
                    throw \Illuminate\Validation\ValidationException::withMessages(['final_amount_paid' => $msg]);
                }
                $request->merge(['price_override_reason' => mb_substr(sprintf(
                    '[Manager sign-off: %s, approved by %s] %s',
                    implode('; ', $reasons),
                    trim($approver->first_name . ' ' . $approver->last_name),
                    $request->input('price_override_reason')
                ), 0, 500)]);
            }
        }
    }

    /**
     * Jon 2026-10-23, both forms: lines the cashier can't just type in.
     *  - a value over VALUE_TYPO is a typo (BFC-000818 had a barcode in the
     *    median box: a $195 billion "record");
     *  - "1-9 items" vinyl lines max INDIVIDUAL_MAX_QTY (bigger lots use bulk);
     *  - single records at LINK_REQUIRED_FROM+ need the Discogs link / ID, so
     *    the median can be checked later.
     */
    protected function validateLineSanity(Request $request)
    {
        $errors = [];
        foreach ((array) $request->input('lines', []) as $i => $line) {
            $n = is_numeric($i) ? ((int) $i + 1) : $i;
            $type = (string) ($line['item_type'] ?? '');
            $qty = (float) ($line['quantity'] ?? 0);
            $value = (float) ($line['discogs_median_price'] ?? 0);
            $link = trim((string) ($line['discogs_link'] ?? ''));
            if ($value > BuyOfferCalculatorService::VALUE_TYPO) {
                $errors["lines.$i.discogs_median_price"] = sprintf('Line %s: $%s is not a real price (check you didn\'t type a barcode or Discogs ID into the value box).', $n, number_format($value, 2));
            }
            if ($type === 'individual_vinyl' && $qty > BuyOfferCalculatorService::INDIVIDUAL_MAX_QTY) {
                $errors["lines.$i.quantity"] = sprintf('Line %s: "1-9 items" vinyl is for up to %d records. Use a 10+ Bulk Vinyl type for a bigger lot.', $n, BuyOfferCalculatorService::INDIVIDUAL_MAX_QTY);
            }
            $cfg = $this->calculator->getRules()['item_types'][$type] ?? [];
            if (!empty($cfg['min_value']) && $qty > 0 && $value < $cfg['min_value']) {
                $errors["lines.$i.discogs_median_price"] = sprintf('Line %s: "%s" is for items worth $%d or more on eBay. Use the regular line for cheaper ones.', $n, $cfg['label'], $cfg['min_value']);
            }
            $title = trim((string) ($line['title'] ?? ''));
            if ($type === 'individual_vinyl' && empty($line['signed']) && $qty > 0 && ($title !== '' || $link !== '' || $value > 0) && trim((string) ($line['condition_grade'] ?? '')) === '') {
                $errors["lines.$i.condition_grade"] = sprintf('Line %s: pick the record\'s condition grade.', $n);
            }
            if ($type === 'cd_10_plus' && $qty > 0 && trim((string) ($line['condition_grade'] ?? '')) === '') {
                $errors["lines.$i.condition_grade"] = sprintf('Line %s: pick the CD\'s condition grade.', $n);
            }
            // The Beta category pick posts an id (c:123); match on its format name
            // ("Vinyl" of "Vinyl › Rock"), so "Audio Gear › Record Needle" still needs a link.
            $genre = (string) ($line['genre'] ?? '');
            if (strpos($genre, 'c:') === 0) {
                $cats = $cats ?? app(BuyDemandService::class)->categoryChoices((int) $request->session()->get('user.business_id'));
                $genre = explode(' › ', $cats[$genre] ?? '')[0];
            }
            if ($qty > 0 && $this->calculator->requiresEbaySoldLink($type, $value, $genre)) {
                if ($link === '') {
                    $errors["lines.$i.discogs_link"] = !empty($cfg['ebay_link_always'])
                        ? sprintf('Line %s: "Other" items need the eBay sold link (paste the eBay page link).', $n)
                        : sprintf('Line %s: items worth more than $%d need an eBay link (paste the eBay page link).', $n, BuyOfferCalculatorService::EBAY_LINK_REQUIRED_OVER);
                } elseif (!BuyOfferCalculatorService::isEbayUrl($link)) {
                    $errors["lines.$i.discogs_link"] = sprintf('Line %s: that is not an eBay link. Paste a link from ebay.com.', $n);
                }
            }
            if ($type === 'individual_vinyl' && $value >= BuyOfferCalculatorService::LINK_REQUIRED_FROM && $link === '') {
                $errors["lines.$i.discogs_link"] = sprintf('Line %s: records with a median of $%d or more need the Discogs link or release ID.', $n, BuyOfferCalculatorService::LINK_REQUIRED_FROM);
            }
        }
        if (!empty($errors)) {
            throw \Illuminate\Validation\ValidationException::withMessages($errors);
        }
    }

    // Big buys and repeat sellers need a manager (Jon 2026-10-23).
    const SIGNOFF_CASH = 250;
    const SIGNOFF_REPEAT_DAYS = 7;
    const SIGNOFF_REPEAT_PRIOR = 2; // the 3rd buy in 7 days needs sign-off

    /**
     * Who signed off on this accept, or null: the cashier if they can approve
     * (and aren't testing as a cashier), a manager typing their login on this
     * screen, or an approved phone request covering this amount.
     */
    protected function resolveApprover(Request $request, $pm, $final)
    {
        $cashier = auth()->user();
        $selfApprove = self::canApproveOverpay($cashier) && !filter_var($request->input('as_cashier'), FILTER_VALIDATE_BOOLEAN);
        $approver = $selfApprove ? $cashier : $this->overpayApprover($request, $cashier);
        if (!$approver && $request->filled('overpay_request_id')) {
            $approval = BuyApprovalController::approvedFor($request->input('overpay_request_id'), optional($cashier)->id, $pm, $final);
            if ($approval) {
                $approver = \App\User::find($approval['approver_id']);
                $this->usedApprovalId = $approval['rid'];
            }
        }
        return $approver;
    }

    // Accepted, paid buys from the same seller (account or phone) in the last
    // $hours, not counting the offer being accepted right now. The walk-in
    // default contact isn't a seller, so it falls back to the phone number.
    protected function recentSellerBuys(Request $request, $hours = 24)
    {
        $contactId = $request->input('seller_mode') === 'contact' ? $request->input('contact_id') : null;
        if (!empty($contactId) && \App\Contact::where('id', $contactId)->value('is_default')) {
            $contactId = null;
        }
        $phone = preg_replace('/\D+/', '', (string) $request->input('seller_phone'));
        if (empty($contactId) && strlen($phone) < 7) return collect();

        return BuyCustomerOffer::where('business_id', $request->session()->get('user.business_id'))
            ->where('status', 'accepted')
            ->where('accepted_at', '>=', now()->subHours($hours))
            ->where(function ($q) { $q->whereNull('is_donated')->orWhere('is_donated', false); })
            ->when($request->input('offer_id'), function ($q, $id) { $q->where('id', '!=', $id); })
            ->where(function ($q) use ($contactId, $phone) {
                if (!empty($contactId)) $q->orWhere('contact_id', $contactId);
                if (strlen($phone) >= 7) {
                    $q->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(seller_phone,' ',''),'-',''),'(',''),')',''),'+','') LIKE ?", ['%' . substr($phone, -10)]);
                }
            })
            ->get();
    }

    // Luis or a manager signs off by typing their own username + password on
    // the cashier's screen. They can't be the cashier, and must be active.
    protected function overpayApprover(Request $request, $cashier)
    {
        $username = trim((string) $request->input('approver_username', ''));
        $password = (string) $request->input('approver_password', '');
        if ($username === '' || $password === '') return null;

        $approver = \App\User::where('business_id', $request->session()->get('user.business_id'))
            ->where('username', $username)
            ->where('status', 'active')
            ->first();
        if (!$approver || ($cashier && $approver->id === $cashier->id)) return null;
        if (!\Illuminate\Support\Facades\Hash::check($password, $approver->password)) return null;
        return self::canApproveOverpay($approver) ? $approver : null;
    }

    // Phone approval consumed by this accept (marked used once it succeeds).
    protected $usedApprovalId = null;

    // Sarah 2026-10-08: block anything more than 20% AND at least $5 over the calculator. — small rounding
    // bumps on cheap buys still go through with just an override reason.
    const OVERPAY_RATIO = 1.20;
    const OVERPAY_MIN_DOLLARS = 5;

    public static function isOverpay($paid, $suggested)
    {
        $paid = (float) $paid;
        $suggested = max(0, (float) $suggested);
        return $paid > $suggested * self::OVERPAY_RATIO
            && ($paid - $suggested) >= self::OVERPAY_MIN_DOLLARS;
    }

    /**
     * Jon 2026-10-25: nearly every big overpay on posters / Funko / cards /
     * books / DVDs / VHS was one valuable item (signed, rare, $100 comic) rung
     * up on a flat per-item line. When a buy over the limit has a flat-rate
     * line, point to the eBay-value line ('' when there's none).
     */
    public static function flatRateNudge(array $lines, $isBeta)
    {
        $types = app(BuyOfferCalculatorService::class)->getRules()['item_types'];
        foreach ($lines as $l) {
            if (($l['item_type'] ?? '') === 'poster_2x3' && (float) ($l['quantity'] ?? 0) > 0) {
                return ' Is a poster signed or rare? Put it on its own "Poster: signed / rare (enter its sold value)" line instead of paying over.';
            }
        }
        // Rare VHS / DVD / book / comic / framed-art lines (checked comics before books).
        $rareLines = ['book_comic' => 'rare_comic', 'vhs_' => 'rare_vhs', 'dvd_' => 'rare_dvd', 'book' => 'rare_book', 'coffee_table_book' => 'rare_book', 'framed_art' => 'rare_framed_art', 'pokemon_' => 'rare_pokemon'];
        foreach ($lines as $l) {
            $type = (string) ($l['item_type'] ?? '');
            if ((float) ($l['quantity'] ?? 0) <= 0 || $type === 'dvd_player') {
                continue;
            }
            foreach ($rareLines as $prefix => $rare) {
                if (strpos($type, $prefix) === 0) {
                    return ' Is one of them rare? Put it on its own "' . $types[$rare]['label'] . '" line instead of paying over.';
                }
            }
        }
        foreach ($lines as $l) {
            $cfg = $types[$l['item_type'] ?? ''] ?? null;
            if ($cfg && $cfg['mode'] === 'bulk_fixed' && (float) ($l['quantity'] ?? 0) > 0) {
                return $isBeta
                    ? ' Is one item worth much more (signed, rare, sealed)? Put it on its own "Valuable item (eBay sold value)" line instead of paying over.'
                    : ' Is one item worth much more (signed, rare, sealed)? Use the Beta form and put it on its own "Valuable item (eBay sold value)" line instead of paying over.';
            }
        }
        return '';
    }

    public static function overpayMessage($paid, $suggested, $locationId = null, $pm = 'cash_in_store')
    {
        $pmWord = $pm === 'store_credit' ? 'in store credit' : ($pm === 'zelle_venmo' ? 'by Zelle/Venmo' : 'cash');
        return sprintf(
            'You cannot pay $%s %s for this. The system says it is worth $%s. Please call %s before buying.',
            number_format((float) $paid, 2),
            $pmWord,
            number_format(max(0, (float) $suggested), 2),
            self::overpayContactName($locationId)
        );
    }

    // Who to call for an over-limit buy: Zak at Pico, Luis at Hollywood.
    public static function overpayContactName($locationId)
    {
        $name = $locationId ? (string) BusinessLocation::where('id', $locationId)->value('name') : '';
        return stripos($name, 'pico') !== false ? 'Zak' : 'Luis';
    }

    // Luis (Hollywood), Zak (Pico), the managers and admins can still pay over. Names
    // can't be self-edited (UserController@updateProfile), so this can't be
    // gamed by renaming yourself.
    public static function canApproveOverpay($user)
    {
        if (!$user) return false;
        if (in_array(strtolower(trim((string) $user->first_name)), ['luis', 'zak', 'zakary', 'zachary'], true)) return true;
        if (ChooseRoleController::userCanManager($user)) return true;
        return !empty($user->business_id) && $user->hasRole('Admin#' . $user->business_id);
    }

    protected function validateAcceptCompliance(Request $request)
    {
        $request->validate([
            'seller_signature_data' => 'required|string|min:80',
            'compliance_items_owned' => 'accepted',
            'compliance_sales_final' => 'accepted',
        ]);
    }

    /**
     * @return array{payout_type: string, payment_method: string}
     */
    protected function resolvePaymentFields(Request $request)
    {
        $pm = $request->input('payment_method');
        if ($pm === 'store_credit') {
            return ['payout_type' => 'store_credit', 'payment_method' => 'store_credit'];
        }
        if ($pm === 'zelle_venmo') {
            return ['payout_type' => 'cash', 'payment_method' => 'zelle_venmo'];
        }

        return ['payout_type' => 'cash', 'payment_method' => 'cash_in_store'];
    }

    protected function offerIsFinalized($offerId)
    {
        $business_id = request()->session()->get('user.business_id');
        $status = BuyCustomerOffer::where('business_id', $business_id)->where('id', $offerId)->value('status');
        return in_array($status, ['accepted', 'rejected'], true);
    }

    protected function saveOffer(Request $request, $status = 'draft', $offerId = null, $createContact = true)
    {
        $this->ensureCollectionStorageAndDispositionColumns();
        $this->ensureOfferLineUpcColumn();
        $this->ensureOfferLineAddedByColumn();

        $business_id = request()->session()->get('user.business_id');
        $user_id = request()->session()->get('user.id');
        $contact = $this->resolveSellerContact($request, $business_id, $user_id, $createContact);
        // Every save keeps each already-quoted line's demand / speed rating
        // (draft saves used to re-price, so a quote texted at $78 reopened at
        // $66, Sarah 2026-12-03). Changed or new lines are priced fresh, and a
        // draft quoted over a day ago re-prices (demandHook).
        $calculation = $this->calculator->calculate($request->input('lines', []), $request->all(), $this->demandFor($request, true));

        // If we were handed an existing offer id, reuse it — UNLESS that offer
        // is already finalized (accepted/rejected). Finalized offers are
        // immutable; a Calculate that comes in after acceptance must spawn a
        // fresh BFC rather than rewrite the closed record.
        $offer = null;
        if (!empty($offerId)) {
            $existing = BuyCustomerOffer::where('business_id', $business_id)->find($offerId);
            if ($existing && in_array($existing->status, ['accepted', 'rejected'], true)) {
                $offer = new BuyCustomerOffer();
            } else {
                $offer = $existing ?: new BuyCustomerOffer();
            }
        } else {
            $offer = new BuyCustomerOffer();
        }
        $payment = $this->resolvePaymentFields($request);

        $first = trim((string) $request->input('seller_first_name', ''));
        $last = trim((string) $request->input('seller_last_name', ''));
        $legacyName = trim((string) $request->input('seller_name', ''));
        $combined = trim($first . ' ' . $last);
        $sellerDisplayName = $combined !== '' ? $combined : ($legacyName !== '' ? $legacyName : null);

        $offer->business_id = $business_id;
        $offer->location_id = $request->input('location_id') ?: null;
        $offer->created_by = $user_id;
        $offer->contact_id = optional($contact)->id;
        $offer->seller_mode = $request->input('seller_mode', 'phone');
        $offer->seller_name = $sellerDisplayName;
        $offer->seller_first_name = $first ?: null;
        $offer->seller_last_name = $last ?: null;
        $offer->seller_phone = $request->input('seller_phone');
        $offer->seller_email = $request->input('seller_email') ?: null;
        $offer->seller_id_type = $request->input('seller_id_type') ?: null;
        $offer->seller_id_last_four = $request->input('seller_id_last_four') ?: null;
        // "Before you price it" answers (Sarah 11/30). Only written when the
        // form sent them, so an older page or a stray post can't blank them.
        if ($request->has('screen_intent')) {
            $this->ensureScreeningColumns();
            $intent = (string) $request->input('screen_intent');
            $other = (string) $request->input('screen_other_offer');
            $money = function ($v) {
                $v = str_replace([',', '$', ' '], '', (string) $v);
                return is_numeric($v) && (float) $v > 0 ? round(min((float) $v, 9999999), 2) : null;
            };
            $offer->screen_intent = in_array($intent, ['selling', 'curious', 'unsure'], true) ? $intent : null;
            $offer->screen_other_offer = in_array($other, ['none', 'yes'], true) ? $other : null;
            $offer->screen_other_amount = $other === 'yes' ? $money($request->input('screen_other_amount')) : null;
            $offer->screen_other_where = $other === 'yes' ? (mb_substr(trim((string) $request->input('screen_other_where')), 0, 80) ?: null) : null;
            $offer->screen_asking = $money($request->input('screen_asking'));
        }
        $offer->status = $status;
        $offer->payout_type = $payment['payout_type'];
        $offer->payment_method = $payment['payment_method'];
        $offer->calculated_cash_total = $calculation['calculated_cash_total'];
        $offer->calculated_credit_total = $calculation['calculated_credit_total'];
        $offer->starting_offer_cash = $calculation['starting_offer_cash'];
        $offer->starting_offer_credit = $calculation['starting_offer_credit'];
        $offer->second_offer_cash = $calculation['second_offer_cash'];
        $offer->second_offer_credit = $calculation['second_offer_credit'];
        // Sarah 2026-05-20: cashier can edit the final CASH offer on the form
        // after Calculate (negotiated price ≠ calculator print-out). Honor the
        // submitted cash value when present; fall back to calc otherwise. The
        // Calculate auto-save path doesn't POST these fields (the editable
        // inputs are unnamed), so it always falls back — preserving prior
        // behavior. Override divergence is validated against
        // price_override_reason in validateRequest.
        //
        // Credit is NEVER taken from the submitted final_offer_credit field —
        // $calculation['final_offer_credit'] (BuyOfferCalculatorService) always
        // derives it as credit_bonus_multiplier × the cash figure above, so the
        // store-credit offer can't drift off its 1.5x-of-cash ratio the way it
        // used to when a negotiated cash figure left credit at its stale value.
        $submittedFinalCash = $request->input('final_offer_cash');
        $offer->final_offer_cash = is_numeric($submittedFinalCash)
            ? (float) $submittedFinalCash
            : $calculation['final_offer_cash'];
        $offer->final_offer_credit = $calculation['final_offer_credit'];
        // Sarah 2026-07-09: on the accept step the cashier types the single
        // amount actually handed over into "Final amount paid", tagged with the
        // payment method chosen there. That entered amount is authoritative — it
        // overrides the negotiated final for whichever payout type applies, so
        // History, the created purchase, and any store-credit added all record
        // what was really paid.
        $finalAmountPaid = $request->input('final_amount_paid');
        if (is_numeric($finalAmountPaid)) {
            if ($payment['payout_type'] === 'store_credit') {
                $offer->final_offer_credit = (float) $finalAmountPaid;
            } else {
                $offer->final_offer_cash = (float) $finalAmountPaid;
            }
        }
        $offer->rejection_reason = $request->input('rejection_reason');
        $notes = $request->input('notes');
        $isDonated = filter_var($request->input('is_donated'), FILTER_VALIDATE_BOOLEAN);
        $offer->is_donated = $isDonated;
        if ($isDonated) {
            // A donated collection is never negotiated — force the whole
            // payout ladder to $0 regardless of what the calculator or a
            // stray submitted value said, so History/the intake sheet never
            // show a "final offer" for a box nobody paid for.
            $offer->starting_offer_cash = 0;
            $offer->starting_offer_credit = 0;
            $offer->second_offer_cash = 0;
            $offer->second_offer_credit = 0;
            $offer->final_offer_cash = 0;
            $offer->final_offer_credit = 0;
            if (strpos((string) $notes, '[DONATED]') === false) {
                $notes = trim('[DONATED] ' . (string) $notes);
            }
        }
        $offer->notes = $notes;
        $offer->price_override_reason = $request->input('price_override_reason') ?: null;
        $offer->collection_summary_json = json_encode($calculation['collection_summary'] ?? []);
        if ($request->filled('seller_signature_data')) {
            $offer->seller_signature_data = $request->input('seller_signature_data');
        }
        if ($status === 'accepted') {
            $offer->compliance_items_owned = $request->has('compliance_items_owned');
            $offer->compliance_sales_final = $request->has('compliance_sales_final');
            $offer->accepted_at = now();
        }
        $offer->calculation_snapshot = json_encode($calculation['lines']);
        $offer->save();

        // Jon 11/29: a draft started by one employee and finished by another —
        // each line keeps whoever added it (the line's hidden added_by rides
        // along on the form), new lines belong to whoever is saving now. Mass
        // Add gives product credit per line from this.
        $hasAddedBy = Schema::hasColumn('buy_customer_offer_lines', 'added_by');
        $validAddedBy = [];
        if ($hasAddedBy) {
            $wanted = array_values(array_unique(array_filter(array_map(function ($l) {
                return (int) ($l['added_by'] ?? 0);
            }, $calculation['lines']))));
            if ($wanted) {
                $validAddedBy = \App\User::where('business_id', $business_id)->whereIn('id', $wanted)
                    ->pluck('id')->map(function ($x) { return (int) $x; })->all();
            }
        }

        $offer->lines()->delete();
        foreach ($calculation['lines'] as $line) {
            // demand_* are Beta-only and have no columns (they live in the sidecar).
            unset($line['demand_multiplier'], $line['demand_level'], $line['demand_reason'], $line['demand_genre'], $line['demand_margin'], $line['demand_tier'], $line['demand_super_fast'], $line['demand_base_margin'], $line['demand_last_sold']);
            if ($hasAddedBy) {
                $by = (int) ($line['added_by'] ?? 0);
                $line['added_by'] = in_array($by, $validAddedBy, true) ? $by : (int) $user_id;
            } else {
                unset($line['added_by']);
            }
            $offer->lines()->create($line);
        }

        if ($this->isBeta($request)) {
            try {
                BuyBetaOffers::put((int) $business_id, (int) $offer->id, $calculation);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('BFC beta sidecar write failed', ['offer_id' => $offer->id, 'err' => $e->getMessage()]);
            }
        }

        return $offer->fresh(['lines']);
    }

    protected function resolveSellerContact(Request $request, $business_id, $user_id, $createIfMissing = true)
    {
        // Direct picker — existing contact was chosen.
        $mode = $request->input('seller_mode');
        if ($mode === 'contact' && !empty($request->input('contact_id'))) {
            $picked = Contact::where('business_id', $business_id)->find($request->input('contact_id'));
            // A supplier-only contact picked here is being bought from AND must
            // stay findable in POS customer search (which filters type IN
            // customer, both). Apply the same upgrade the walk-in match path
            // does below — otherwise picking an existing supplier leaves them
            // invisible on /pos/create. Only on the real save/accept path
            // ($createIfMissing), never on background autosave keystrokes.
            if ($picked && $createIfMissing && in_array($picked->type, ['customer', 'supplier'], true)) {
                $picked->type = 'both';
                $picked->save();
            }
            return $picked;
        }

        // Background autosave passes $createIfMissing = false: a half-typed
        // walk-in must never spawn (or mutate) a Contact — otherwise every
        // keystroke of a phone number would create a fresh junk record. The raw
        // seller fields are still persisted on the offer draft itself; the real
        // Save / Accept path (createIfMissing = true) creates the contact once.
        if (!$createIfMissing) {
            return null;
        }

        // Walk-in seller. Phase 1 intake sends first + last + phone + email.
        // Build the canonical name from first+last when available, fall back
        // to legacy single seller_name, fall back to a stub if both are blank.
        $phone = trim((string) $request->input('seller_phone', ''));
        $email = trim((string) $request->input('seller_email', ''));
        $first = trim((string) $request->input('seller_first_name', ''));
        $last  = trim((string) $request->input('seller_last_name', ''));
        $legacyName = trim((string) $request->input('seller_name', ''));
        $combinedName = trim($first . ' ' . $last);
        $name = $combinedName !== '' ? $combinedName : ($legacyName ?: null);

        // Create a contact as long as we have at LEAST ONE of (phone, email,
        // name). Previously this bailed out when phone was empty — which meant
        // sellers who only gave name/email never got saved at all. Sarah
        // flagged this as "put in seller info, nothing happens."
        if (empty($phone) && empty($email) && empty($name)) {
            return null;
        }

        // Match existing contacts by phone first, then by email. Keeps us
        // from creating duplicate accounts when a repeat seller comes in.
        $existing = null;
        if (!empty($phone)) {
            $existing = Contact::where('business_id', $business_id)->where('mobile', $phone)->first();
        }
        if (!$existing && !empty($email)) {
            $existing = Contact::where('business_id', $business_id)->where('email', $email)->first();
        }
        if ($existing) {
            // Fill in any blanks on the existing record — if they gave us
            // new info this time, save it. Doesn't overwrite existing data.
            $dirty = false;
            if (!empty($first) && empty($existing->first_name)) { $existing->first_name = $first; $dirty = true; }
            if (!empty($last) && empty($existing->last_name))   { $existing->last_name  = $last;  $dirty = true; }
            if (!empty($email) && empty($existing->email))      { $existing->email      = $email; $dirty = true; }
            if (!empty($phone) && empty($existing->mobile))     { $existing->mobile     = $phone; $dirty = true; }
            // Make sure a matched seller is type 'both', not just 'customer' or
            // 'supplier'. Otherwise a customer-only contact stays usable as a
            // purchase supplier but, more importantly, a supplier-only contact
            // (e.g. one we created on a previous buy) is invisible to every
            // customer search — which filters type IN (customer, both) — while
            // still tripping the "mobile already registered" check (which has no
            // type filter). That mismatch is exactly the "can't find them but
            // says they're registered" bug.
            if (in_array($existing->type, ['customer', 'supplier'], true)) {
                $existing->type = 'both';
                $dirty = true;
            }
            if ($dirty) $existing->save();
            return $existing;
        }

        // New contact — save every field we have, not just name+mobile. This
        // is what made "seller info isn't saved anywhere" true: email was
        // silently dropped.
        // contacts.mobile is NOT NULL on prod, so when the seller didn't give
        // a phone we store the literal 0 — matches the convention used in
        // ContactController::createCustomer (the API-token path).
        $fallbackName = $name ?: ('Walk-in Seller ' . ($phone ?: $email ?: uniqid('buy-')));
        // type 'both': we bought from them (supplier side) AND they should be
        // findable in customer search + able to hold store credit (customer
        // side). Creating them as 'supplier' only made them invisible to every
        // customer lookup (which filters type IN (customer, both)) while still
        // tripping the no-type-filter "mobile already registered" check.
        return Contact::create([
            'business_id'    => $business_id,
            'type'           => 'both',
            'name'           => $fallbackName,
            'first_name'     => $first ?: null,
            'last_name'      => $last ?: null,
            'mobile'         => $phone ?: 0,
            'email'          => $email ?: null,
            'created_by'     => $user_id,
            'contact_status' => 'active',
        ]);
    }

    protected function createPurchaseFromOffer(BuyCustomerOffer $offer, $payoutType)
    {
        // Self-heal: add the FK columns the migration adds, in case the
        // server hasn't run `php artisan migrate` yet (Sarah doesn't SSH —
        // shipping ALTER TABLE behind a request avoids the manual step).
        // Idempotent: hasColumn() guards every add.
        $this->ensureOfferLineProductRefColumns();
        $this->ensureCollectionStorageAndDispositionColumns();

        $business_id = $offer->business_id;
        $location_id = $offer->location_id ?: BusinessLocation::where('business_id', $business_id)->value('id');

        $finalAmount = $payoutType === 'store_credit' ? $offer->final_offer_credit : $offer->final_offer_cash;
        $finalAmount = (float) $finalAmount;

        $purchase = new Transaction();
        $purchase->business_id = $business_id;
        $purchase->location_id = $location_id;
        $purchase->type = 'purchase';
        // Draft (not received) so qty_available stays at 0 until staff finalize
        // the purchase from /purchases — that's when they price each item and
        // flip not_for_selling off. Status flip from draft → received in the
        // standard PurchaseController flow runs ProductUtil::updateProductStock,
        // which is the only place we want stock to actually move into POS.
        // We do NOT call updateProductQuantity directly here for the same
        // reason: it would double-count when staff later marks received.
        $purchase->status = 'draft';
        $purchase->payment_status = 'due';
        $purchase->contact_id = $offer->contact_id ?: Contact::where('business_id', $business_id)->whereIn('type', ['supplier', 'both'])->value('id');
        $purchase->transaction_date = now();
        // Totals seeded to 0 — recomputed below from materialized lines so
        // the purchase total matches its line items (some BFC lines may be
        // skipped if they had no title and weren't inventoried).
        $purchase->total_before_tax = 0;
        $purchase->tax_amount = 0;
        $purchase->discount_amount = 0;
        $purchase->shipping_charges = 0;
        $purchase->final_total = 0;
        $purchase->created_by = $offer->created_by;
        $pmLabel = $offer->payment_method ?: $payoutType;
        $purchase->additional_notes = sprintf(
            '%sBuy from customer %s | payout: %s | payment: %s | record: %s | total payout: %.2f',
            $offer->is_donated ? '[DONATED] ' : '',
            $offer->id,
            $payoutType,
            $pmLabel,
            $offer->buy_record_number,
            $finalAmount
        );
        // Generate a purchase reference number the same way PurchaseController
        // does. Without this the transaction saves with ref_no = null, which
        // later crashes the /purchases/{id} detail view (the C128 barcode can't
        // encode an empty string) and leaves the buy with no human identifier.
        $ref_count = $this->productUtil->setAndGetReferenceCount('purchase');
        $purchase->ref_no = $this->productUtil->generateReferenceNumber('purchase', $ref_count);
        $purchase->save();

        // Materialize each offer line into a real Product + Variation + PurchaseLine.
        // Each line becomes its own SKU (used vinyl is one-of-one). SKUs are flagged
        // not_for_selling=1 so they cannot ring up at $0 before staff prices them.
        // We SKIP lines without a title — those are placeholders the cashier didn't
        // bother to identify (and would just clutter inventory as "BFC … — type"
        // ghosts). They still affect the offer payout but don't materialize.
        // Cost basis = the proportional share of final_offer_cash/credit, so
        // "Unit Cost" on the purchase reflects what Sarah actually paid out.
        $offer->load('lines');
        $snapshotLines = [];
        $skippedNoTitle = 0;
        $linesTotal = 0.0;

        // Compute payout ratio so each line's cost mirrors its share of the
        // negotiated final price (not the calculator's "fair value" total).
        $isCredit = ($payoutType === 'store_credit');
        $calculatedTotal = (float) ($isCredit ? $offer->calculated_credit_total : $offer->calculated_cash_total);
        $finalTotal = (float) ($isCredit ? $offer->final_offer_credit : $offer->final_offer_cash);
        $payoutRatio = $calculatedTotal > 0 ? ($finalTotal / $calculatedTotal) : 1.0;

        // Flat-rate fallback (Sarah 2026-06-23): on a quick buy the cashier may
        // enter items + a negotiated final cash WITHOUT per-line Discogs/unit
        // prices, so every line_cash_total is 0 and calculated_total is 0. The
        // payoutRatio then falls back to 1.0 and each unitPaid comes out $0 —
        // which left the materialized purchase with final_total = 0, so the buy
        // never showed cost basis OR pulled into the weekly purchase budget
        // (the budget skips $0 purchases). When the calculator didn't price the
        // lines, split the negotiated payout evenly across the units we are
        // actually inventorying so the purchase total = what was paid.
        $totalTitledQty = 0.0;
        if ($calculatedTotal <= 0 && $finalTotal > 0) {
            foreach ($offer->lines as $l) {
                $lq = (float) ($l->quantity ?: 0);
                if ($lq > 0 && trim((string) ($l->title ?: '')) !== '') {
                    $totalTitledQty += $lq;
                }
            }
        }
        $flatUnitPaid = ($totalTitledQty > 0) ? round($finalTotal / $totalTitledQty, 4) : 0.0;
        $scan = new \App\Services\BuyScanService();
        $carriedLines = [];

        foreach ($offer->lines as $line) {
            $qty = (float) ($line->quantity ?: 0);
            if ($qty <= 0) {
                continue;
            }
            $title = trim((string) ($line->title ?: ''));
            if ($title === '') {
                // No title = no inventoried SKU. Cashier didn't identify the
                // item; the offer payout still includes it but we don't spawn
                // a phantom product.
                $skippedNoTitle++;
                continue;
            }

            // Per-unit paid: line's calculated value × payout ratio ÷ qty.
            // When the calculator never priced the lines (calculatedTotal 0),
            // fall back to an even split of the negotiated payout so the buy
            // still carries a real cost basis and lands in the budget.
            $lineCalculated = (float) ($isCredit ? $line->line_credit_total : $line->line_cash_total);
            if ($calculatedTotal > 0) {
                $unitPaid = $qty > 0 ? round(($lineCalculated * $payoutRatio) / $qty, 4) : 0;
            } else {
                $unitPaid = $flatUnitPaid;
            }

            // Scanned copy of something we already carry (same barcode, format,
            // sealed/used): it goes on that product's stock, not a new listing.
            $carried = !empty($line->upc)
                ? $scan->carriedProductFor($business_id, $line->upc, $line->item_type, $line->condition_grade)
                : null;
            if ($carried) {
                $carriedLines[] = ['line' => $line, 'product' => $carried, 'qty' => $qty, 'unit' => $unitPaid];
                continue;
            }

            $description = sprintf(
                'Bought from customer | offer %s | type: %s | grade: %s',
                $offer->buy_record_number,
                $line->item_type,
                $line->condition_grade ?: '—'
            );

            $product = Product::create([
                'name' => $title,
                'sku' => 111, // placeholder, replaced by generateProductSku() once we have an id
                'tax' => null,
                'tax_type' => 'exclusive',
                'alert_quantity' => 0,
                'business_id' => $business_id,
                'created_by' => $offer->created_by,
                'added_via' => 'buy_from_customer',
                'enable_stock' => 1,
                'product_description' => $description,
                'unit_id' => 1,
                'type' => 'single',
                'not_for_selling' => 1,
                'disposition' => $line->disposition,
            ]);
            $product->sku = $this->productUtil->generateProductSku($product->id);
            $product->save();

            $product_variation = $product->product_variations()->create([
                'name' => 'DUMMY',
                'is_dummy' => 1,
            ]);
            $variation = $product_variation->variations()->create([
                'name' => 'DUMMY',
                'product_id' => $product->id,
                'sub_sku' => $product->sku,
                'default_purchase_price' => $unitPaid,
                'dpp_inc_tax' => $unitPaid,
                'profit_percent' => 0,
                'default_sell_price' => 0,
                'sell_price_inc_tax' => 0,
            ]);
            $product->product_locations()->sync([$location_id]);

            $purchase_line = new PurchaseLine();
            $purchase_line->product_id = $product->id;
            $purchase_line->variation_id = $variation->id;
            $purchase_line->item_tax = 0;
            $purchase_line->tax_id = null;
            $purchase_line->quantity = $qty;
            $purchase_line->pp_without_discount = $unitPaid;
            $purchase_line->purchase_price = $unitPaid;
            $purchase_line->purchase_price_inc_tax = $unitPaid;
            $purchase->purchase_lines()->save($purchase_line);
            $linesTotal += $unitPaid * $qty;

            // No updateProductQuantity here — purchase is draft. Stock will
            // post when staff flips status to received from /purchases edit.

            $line->product_id = $product->id;
            $line->variation_id = $variation->id;
            $line->purchase_line_id = $purchase_line->id;
            $line->save();

            $snapshotLines[] = [
                'offer_line_id' => $line->id,
                'product_id' => $product->id,
                'variation_id' => $variation->id,
                'product_variation_id' => $variation->product_variation_id,
                'purchase_line_id' => $purchase_line->id,
                'location_id' => $location_id,
                'quantity' => $qty,
                // Stock was NOT bumped on receive (purchase is draft). Undo
                // honors this and skips the VLD decrement so it doesn't go
                // negative.
                'stock_bumped' => false,
            ];
        }

        // Snapshot for /admin/admin-action-history undo. Captures everything
        // we need to walk this back: which products/variations were created,
        // which VLD rows to decrement, which transaction to flip to draft.
        // Recompute purchase totals from the lines we actually materialized.
        $purchase->total_before_tax = round($linesTotal, 2);
        $purchase->final_total = round($linesTotal, 2);
        $purchase->save();

        $carriedPurchase = $carriedLines ? $this->receiveCarriedLines($offer, $purchase, $location_id, $carriedLines, $payoutType) : null;

        if (!empty($snapshotLines)) {
            $timestamp = now()->format('Y-m-d_His');
            $snapshotKey = "bfc-receive-{$offer->id}-{$timestamp}";
            Storage::disk('local')->put(
                "admin-snapshots/{$snapshotKey}.json",
                json_encode([
                    'timestamp' => now()->toDateTimeString(),
                    'action' => 'bfc-receive',
                    'business_id' => $business_id,
                    'location_id' => $location_id,
                    'offer_id' => $offer->id,
                    'buy_record_number' => $offer->buy_record_number,
                    'transaction_id' => $purchase->id,
                    'rows' => $snapshotLines,
                ], JSON_PRETTY_PRINT)
            );
        }

        return [
            'purchase' => $purchase,
            'materialized' => count($snapshotLines),
            'skipped_no_title' => $skippedNoTitle,
            'carried' => count($carriedLines),
            'carried_purchase' => $carriedPurchase,
        ];
    }

    /**
     * Copies of items we already carry (scanned barcode matched one product):
     * their own RECEIVED purchase, so the stock lands on that product now at
     * what we paid — the same way any received purchase adds stock. They stay
     * off the draft purchase, so finalizing that one later can't add them twice.
     */
    protected function receiveCarriedLines(BuyCustomerOffer $offer, Transaction $draft, $location_id, array $carriedLines, $payoutType)
    {
        $recv = new Transaction();
        $recv->business_id = $offer->business_id;
        $recv->location_id = $location_id;
        $recv->type = 'purchase';
        $recv->status = 'received';
        $recv->payment_status = 'due';
        $recv->contact_id = $draft->contact_id;
        $recv->transaction_date = now();
        $recv->total_before_tax = 0;
        $recv->tax_amount = 0;
        $recv->discount_amount = 0;
        $recv->shipping_charges = 0;
        $recv->final_total = 0;
        $recv->created_by = $offer->created_by;
        $recv->additional_notes = sprintf(
            '%sBuy from customer %s | items we already carry, added to stock at accept | payout: %s | record: %s | rest of the buy: purchase %s',
            $offer->is_donated ? '[DONATED] ' : '',
            $offer->id,
            $payoutType,
            $offer->buy_record_number,
            $draft->ref_no
        );
        $recv->ref_no = $this->productUtil->generateReferenceNumber('purchase', $this->productUtil->setAndGetReferenceCount('purchase'));
        $recv->save();

        $total = 0.0;
        $touched = [];
        foreach ($carriedLines as $c) {
            $p = $c['product'];
            $pl = new PurchaseLine();
            $pl->product_id = $p['id'];
            $pl->variation_id = $p['variation_id'];
            $pl->item_tax = 0;
            $pl->tax_id = null;
            $pl->quantity = $c['qty'];
            $pl->pp_without_discount = $c['unit'];
            $pl->purchase_price = $c['unit'];
            $pl->purchase_price_inc_tax = $c['unit'];
            $recv->purchase_lines()->save($pl);
            $this->productUtil->updateProductQuantity($location_id, $p['id'], $p['variation_id'], $c['qty'], 0, null, false);
            $total += $c['unit'] * $c['qty'];
            $touched[] = (int) $p['id'];

            $line = $c['line'];
            $line->product_id = $p['id'];
            $line->variation_id = $p['variation_id'];
            $line->purchase_line_id = $pl->id;
            $line->save();
        }
        $recv->total_before_tax = round($total, 2);
        $recv->final_total = round($total, 2);
        $recv->save();
        $this->productUtil->adjustStockOverSelling($recv);

        try {
            (new \App\Services\NivessaStockNotifier())->pushProductChanged($touched);
        } catch (\Throwable $e) {
        }
        return $recv;
    }

    // Credits the seller's store-credit balance for an accepted store-credit
    // payout. Mirrors ContactController::updateStoreCredit so the credit shows
    // up in the profile's "Store Credit" row + "Credit history", and syncs to
    // the Nivessa storefront so the customer can spend it online too.
    protected function creditStoreCreditPayout(BuyCustomerOffer $offer, Transaction $purchase)
    {
        $amount = (float) $offer->final_offer_credit;
        if ($amount <= 0) {
            return null;
        }

        // Seller is resolved/created in saveOffer, so contact_id is normally
        // set; fall back to the purchase's contact just in case.
        $contactId = $offer->contact_id ?: $purchase->contact_id;
        if (empty($contactId)) {
            return null;
        }
        $contact = Contact::where('business_id', $offer->business_id)->find($contactId);
        if (empty($contact)) {
            return null;
        }

        $newBalance = (float) $contact->balance + $amount;
        $contact->balance = $newBalance;

        if (Schema::hasColumn('contacts', 'balance_notes')) {
            $stamp = now()->format('Y-m-d H:i');
            $who = auth()->user()->first_name ?? 'unknown';
            $line = sprintf(
                '[%s] store-credit +$%s by %s → new balance $%s. Reason: buy-from-customer payout (offer %s, record %s).',
                $stamp, number_format($amount, 2),
                $who, number_format($newBalance, 2),
                $offer->id, $offer->buy_record_number
            );
            $contact->balance_notes = trim(($contact->balance_notes ?? '') . "\n" . $line);
        }
        $contact->save();

        // Structured ledger row — this credit IS backed by a purchase form, so
        // record the linking offer id. Best-effort; balance_notes is the fallback.
        try {
            if (Schema::hasTable('store_credit_logs')) {
                \App\StoreCreditLog::create([
                    'business_id' => (int) $contact->business_id,
                    'contact_id' => (int) $contact->id,
                    'user_id' => auth()->id(),
                    'source' => 'buy_from_customer',
                    'amount' => (float) $amount,
                    'balance_after' => (float) $newBalance,
                    'reason' => 'buy-from-customer payout (offer ' . $offer->id . ', record ' . $offer->buy_record_number . ')',
                    'buy_customer_offer_id' => (int) $offer->id,
                ]);
            }
        } catch (\Exception $e) {
            \Log::warning('store_credit_logs write failed: ' . $e->getMessage());
        }

        // Push the delta to the storefront so the online balance matches the ERP.
        if (in_array($contact->type, ['customer', 'both']) && !empty($contact->email)) {
            app(\App\Services\NivessaBackendCreditSyncService::class)->syncDeltaByEmail(
                (string) $contact->email,
                $amount,
                'buy_from_customer_payout',
                ['contact_id' => (int) $contact->id, 'action' => 'add', 'offer_id' => (int) $offer->id]
            );
        }

        return ['name' => $contact->name, 'amount' => $amount, 'balance' => $newBalance];
    }

    // Adds product_id / variation_id / purchase_line_id to
    // buy_customer_offer_lines if not already present. Mirrors the migration
    // file 2026_05_07_120000_add_product_refs_to_buy_customer_offer_lines.php
    // for environments where artisan migrate hasn't been run yet.
    /** Scanned barcode per bought line (scan box, 11/23). Self-heals like the others. */
    /**
     * buy_customer_offer_lines.added_by: the employee who typed the line in.
     * Existing lines are backfilled with their buy's creator (who saved it last).
     */
    protected function ensureOfferLineAddedByColumn()
    {
        if (Schema::hasTable('buy_customer_offer_lines') && !Schema::hasColumn('buy_customer_offer_lines', 'added_by')) {
            Schema::table('buy_customer_offer_lines', function (Blueprint $table) {
                $table->unsignedInteger('added_by')->nullable();
            });
            \DB::statement('UPDATE buy_customer_offer_lines l JOIN buy_customer_offers o ON o.id = l.offer_id SET l.added_by = o.created_by WHERE l.added_by IS NULL');
        }
    }

    protected function ensureOfferLineUpcColumn()
    {
        if (Schema::hasTable('buy_customer_offer_lines') && !Schema::hasColumn('buy_customer_offer_lines', 'upc')) {
            Schema::table('buy_customer_offer_lines', function (Blueprint $table) {
                $table->string('upc', 20)->nullable();
            });
        }
    }

    /**
     * Scan box on the buy form: a UPC or Discogs release ID/link -> title,
     * format, the item type whose rate applies (used + sealed), and whether
     * we already carry it.
     */
    public function scanLookup(Request $request)
    {
        if (!auth()->user()->can('purchase.create')) {
            abort(403);
        }
        $business_id = (int) $request->session()->get('user.business_id');
        return response()->json((new \App\Services\BuyScanService())->lookup($business_id, $request->input('q')));
    }

    protected function ensureOfferLineProductRefColumns()
    {
        if (!Schema::hasTable('buy_customer_offer_lines')) {
            return;
        }
        $needsProduct = !Schema::hasColumn('buy_customer_offer_lines', 'product_id');
        $needsVariation = !Schema::hasColumn('buy_customer_offer_lines', 'variation_id');
        $needsPurchaseLine = !Schema::hasColumn('buy_customer_offer_lines', 'purchase_line_id');
        if (!$needsProduct && !$needsVariation && !$needsPurchaseLine) {
            return;
        }
        Schema::table('buy_customer_offer_lines', function (Blueprint $table) use ($needsProduct, $needsVariation, $needsPurchaseLine) {
            if ($needsProduct) {
                $table->unsignedInteger('product_id')->nullable();
            }
            if ($needsVariation) {
                $table->unsignedInteger('variation_id')->nullable();
            }
            if ($needsPurchaseLine) {
                $table->unsignedBigInteger('purchase_line_id')->nullable();
            }
        });
    }

    /**
     * Self-heal the storage-location / disposition columns the same way
     * ensureOfferLineProductRefColumns() does — deploys don't auto-run
     * `php artisan migrate`, so code that depends on these columns must be
     * able to add them itself the first time it runs.
     */
    protected function ensureCollectionStorageAndDispositionColumns()
    {
        if (Schema::hasTable('buy_customer_offers') && !Schema::hasColumn('buy_customer_offers', 'storage_location')) {
            Schema::table('buy_customer_offers', function (Blueprint $table) {
                $table->string('storage_location', 255)->nullable();
                $table->unsignedInteger('storage_location_updated_by')->nullable();
                $table->timestamp('storage_location_updated_at')->nullable();
            });
        }

        if (Schema::hasTable('buy_customer_offer_lines') && !Schema::hasColumn('buy_customer_offer_lines', 'disposition')) {
            Schema::table('buy_customer_offer_lines', function (Blueprint $table) {
                $table->string('disposition', 20)->nullable();
            });
        }

        if (Schema::hasTable('products') && !Schema::hasColumn('products', 'disposition')) {
            Schema::table('products', function (Blueprint $table) {
                $table->string('disposition', 20)->nullable();
            });
        }

        if (Schema::hasTable('buy_customer_offers') && !Schema::hasColumn('buy_customer_offers', 'processing_status')) {
            Schema::table('buy_customer_offers', function (Blueprint $table) {
                $table->string('processing_status', 20)->default('not_started');
                $table->unsignedInteger('processing_status_updated_by')->nullable();
                $table->timestamp('processing_status_updated_at')->nullable();
            });
        }

        if (Schema::hasTable('buy_customer_offers') && !Schema::hasColumn('buy_customer_offers', 'processing_status_contributors')) {
            Schema::table('buy_customer_offers', function (Blueprint $table) {
                $table->text('processing_status_contributors')->nullable();
            });
        }

        if (Schema::hasTable('buy_customer_offers') && !Schema::hasColumn('buy_customer_offers', 'is_donated')) {
            Schema::table('buy_customer_offers', function (Blueprint $table) {
                $table->boolean('is_donated')->default(false);
            });
        }
    }
}

