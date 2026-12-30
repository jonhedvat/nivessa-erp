<?php
/* LICENSE: This source file belongs to The Web Fosters. The customer
 * is provided a licence to use it.
 * Permission is hereby granted, to any person obtaining the licence of this
 * software and associated documentation files (the "Software"), to use the
 * Software for personal or business purpose ONLY. The Software cannot be
 * copied, published, distribute, sublicense, and/or sell copies of the
 * Software, and to permit persons to whom the Software is furnished to do so,
 * subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. THE AUTHOR CAN FIX
 * ISSUES ON INTIMATION. IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT HOLDERS
 * BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY, WHETHER IN AN ACTION
 * OF CONTRACT, TORT OR OTHERWISE, ARISING FROM, OUT OF OR IN CONNECTION WITH
 * THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.
 *
 * @author     The Web Fosters <thewebfosters@gmail.com>
 * @owner      The Web Fosters <thewebfosters@gmail.com>
 * @copyright  2018 The Web Fosters
 * @license    As attached in zip file.
 */
namespace App\Http\Controllers;

use App\Account;
use App\Brands;
use App\Business;
use App\BusinessLocation;
use App\Category;
use App\Contact;
use App\CustomerGroup;
use App\Discount;
use App\Media;
use App\Product;
use App\SellingPriceGroup;
use App\TaxRate;
use App\Transaction;
use App\TransactionSellLine;
use App\TypesOfService;
use App\User;
use App\Utils\BusinessUtil;
use App\Utils\CashRegisterUtil;
use App\Utils\ContactUtil;
use App\Utils\ModuleUtil;
use App\Utils\NotificationUtil;
use App\Utils\ProductUtil;
use App\Utils\TransactionUtil;
use App\ManualItemPriceRule;
use App\Variation;
use App\Warranty;
use App\InvoiceLayout;
use App\GiftCard;
use App\LoyaltyTier;
use App\Preorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Yajra\DataTables\Facades\DataTables;
use App\InvoiceScheme;
use App\SalesOrderController;
use Razorpay\Api\Api;
use App\TransactionPayment;
use Stripe\Charge;
use Stripe\Stripe;
use App\VariationLocationDetails;
use Excel;
use App\Exports\PosSalesExport;

class SellPosController extends Controller
{
    /**
     * All Utils instance.
     *
     */
    protected $contactUtil;
    protected $productUtil;
    protected $businessUtil;
    protected $transactionUtil;
    protected $cashRegisterUtil;
    protected $moduleUtil;
    protected $notificationUtil;

    /**
     * Constructor
     *
     * @param ProductUtils $product
     * @return void
     */
    public function __construct(
        ContactUtil $contactUtil,
        ProductUtil $productUtil,
        BusinessUtil $businessUtil,
        TransactionUtil $transactionUtil,
        CashRegisterUtil $cashRegisterUtil,
        ModuleUtil $moduleUtil,
        NotificationUtil $notificationUtil
    ) {
        $this->contactUtil = $contactUtil;
        $this->productUtil = $productUtil;
        $this->businessUtil = $businessUtil;
        $this->transactionUtil = $transactionUtil;
        $this->cashRegisterUtil = $cashRegisterUtil;
        $this->moduleUtil = $moduleUtil;
        $this->notificationUtil = $notificationUtil;

        $this->dummyPaymentLine = ['method' => 'cash', 'amount' => 0, 'note' => '', 'card_transaction_number' => '', 'card_number' => '', 'card_type' => '', 'card_holder_name' => '', 'card_month' => '', 'card_year' => '', 'card_security' => '', 'cheque_number' => '', 'bank_account_number' => '',
        'is_return' => 0, 'transaction_no' => ''];
    }

    /**
     * Mixed-TZ state (Sarah 2026-05-11): the scheduled cron writes
     * paid_at as IST (env loads .env.example's APP_TIMEZONE), while
     * the in-process "Refresh Clover swipes" button runs the same
     * sync from the HTTP request (config('app.timezone')=LA) so its
     * rows land as LA-local. Same payment ID can flip TZ on each
     * refresh via updateOrCreate. Until Sohaib aligns the cron env
     * and we backfill, every read path has to tolerate both shapes.
     *
     * Approach: prefer raw_payload->createdTime (UTC unix-ms — always
     * correct, TZ-unambiguous) when present; fall back to interpreting
     * paid_at against whichever TZ leaves the value closest to "now"
     * (heuristic that picks the right interpretation per row).
     */
    const CLOVER_PAID_AT_STORED_TZ = 'Asia/Kolkata';

    /**
     * Derive a row's true LA Carbon. $row may be:
     *  - object with ->raw_payload (preferred — JSON with createdTime)
     *  - object with ->paid_at only (legacy callsites)
     *  - a paid_at string directly
     */
    public static function parseCloverPaidAtLa($row): \Carbon\Carbon
    {
        // Raw object/array carrying createdTime — canonical source.
        if (is_object($row) || is_array($row)) {
            $raw = is_object($row) ? ($row->raw_payload ?? null) : ($row['raw_payload'] ?? null);
            if (!empty($raw)) {
                $json = is_string($raw) ? json_decode($raw, true) : $raw;
                if (is_array($json) && !empty($json['createdTime'])) {
                    return \Carbon\Carbon::createFromTimestampMs((int) $json['createdTime'], 'UTC')
                        ->setTimezone('America/Los_Angeles');
                }
            }
            $paidAt = is_object($row) ? ($row->paid_at ?? null) : ($row['paid_at'] ?? null);
        } else {
            $paidAt = $row;
        }

        if ($paidAt instanceof \Carbon\Carbon) {
            return $paidAt->copy()->setTimezone('America/Los_Angeles');
        }
        if (empty($paidAt)) return \Carbon\Carbon::now('America/Los_Angeles');

        // No createdTime — interpret paid_at as whichever TZ lands the
        // value closest to "now". IST-stored values for the last week
        // are ~12.5h ahead of LA-stored values; whichever is closer to
        // wall-clock now wins. Tolerates both legacy IST rows and
        // freshly-refreshed LA rows in the same query.
        $now    = \Carbon\Carbon::now('America/Los_Angeles');
        $asIst  = \Carbon\Carbon::parse((string) $paidAt, self::CLOVER_PAID_AT_STORED_TZ)->setTimezone('America/Los_Angeles');
        $asLa   = \Carbon\Carbon::parse((string) $paidAt, 'America/Los_Angeles');
        return abs($asIst->diffInSeconds($now)) <= abs($asLa->diffInSeconds($now)) ? $asIst : $asLa;
    }

    /**
     * Format a CloverPayment->paid_at as LA-local time. See parse helper
     * above for the mixed-TZ caveats — pass the full row when possible
     * so it can use raw_payload->createdTime.
     */
    public static function formatCloverPaidAt($row): string
    {
        try {
            return self::parseCloverPaidAtLa($row)->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return is_object($row) ? (string) ($row->paid_at ?? '') : (string) $row;
        }
    }

    /**
     * Per-store ERP / Clover / Whatnot gross totals for an LA date range.
     * The /pos/recent-feed page builds its banner from this; the Clover
     * EOD Reconciliation report calls into it too so both pages report
     * the same numbers (Sarah 2026-05-13: "i want the recent feed to be
     * the source of truth").
     *
     * Gross-vs-gross (Sarah 2026-05-13) — ERP final_total vs Clover
     * amount. Earlier net-vs-net flagged false discrepancies when ERP's
     * stored tax_amount and Clover's tax_cents disagreed on a manual line
     * even though the customer paid identical amounts both places. Field
     * names `erp_net` / `clover_total` etc. are kept to avoid a wide
     * rename; they now carry gross values.
     *
     * Returns:
     *   by_store        — [loc_key => ['name','erp_net','erp_count',
     *                      'clover','clover_count','whatnot_net',
     *                      'whatnot_count','clover_charges','diff']]
     *   erp_total / erp_count / clover_total / clover_count /
     *   whatnot_total / whatnot_count — aggregates across stores
     *   clover_rows_raw — the LA-tightened clover_payments rows used to
     *                     build the buckets (callers that match per-charge
     *                     should reuse these to stay in lockstep).
     *
     * ERP side: transactions where status=final, type=sell, no
     * import_source, transaction_date in [startDate, endDate]. is_whatnot=1
     * split into the whatnot_* fields so the in-store Diff isn't polluted.
     *
     * Clover side: clover_payments with result NULL/SUCCESS/APPROVED
     * whose canonical LA time (createdTime when present, else paid_at
     * with IST/LA TZ-flip tolerance via parseCloverPaidAtLa) lands in
     * the LA range. SQL pre-filter is OR-of-IST-and-LA paid_at windows
     * so mixed-TZ paid_at strings don't drop rows; PHP filter is the
     * authoritative answer.
     */
    public static function dayByStoreTotals(int $businessId, string $startDate, string $endDate, $locationId, $businessLocations): array
    {
        // Caller may pass a Laravel Collection (BusinessLocation::forDropdown
        // returns one in some versions) — coerce to plain array so the
        // [$k] lookup and isset() work uniformly. Sarah 2026-05-13.
        if (is_object($businessLocations) && method_exists($businessLocations, 'all')) {
            $businessLocations = $businessLocations->all();
        } elseif (!is_array($businessLocations)) {
            $businessLocations = (array) $businessLocations;
        }

        $erpBase = \DB::table('transactions')
            ->where('business_id', $businessId)
            ->where('type', 'sell')
            ->where('status', 'final')
            ->whereNull('import_source')
            ->whereDate('transaction_date', '>=', $startDate)
            ->whereDate('transaction_date', '<=', $endDate)
            ->when(!empty($locationId), fn($q) => $q->where('location_id', $locationId));

        $erpRows = (clone $erpBase)
            ->where(function ($q) { $q->where('is_whatnot', 0)->orWhereNull('is_whatnot'); })
            // Sarah 2026-07-06: exclude off-register / paid-online sales from the
            // Clover comparison. Website, Discogs and eBay orders (and manual
            // off-register rings tendered entirely as 'other') are entered only
            // to move inventory - they're paid online, never on the Clover
            // terminal - so counting them here falsely flags the store as "off".
            // Mirrors the per-sale off-register exclusion in the feed below.
            ->whereRaw("LOWER(COALESCE(channel, '')) NOT IN ('web', 'discogs', 'ebay', 'prepaid_pickup')")
            ->where(function ($q) {
                $q->whereNull('additional_notes')
                  ->orWhere(function ($q2) {
                      $q2->where('additional_notes', 'not like', 'Website order%')
                         ->where('additional_notes', 'not like', 'Discogs order%')
                         ->where('additional_notes', 'not like', 'eBay order%');
                  });
            })
            ->where(function ($q) {
                // Exclude sales whose every tender is 'other' (off-register).
                // Keep sales with any card/cash/store-credit tender, and sales
                // with no payment rows at all (defensive - never suppress a
                // genuine register sale).
                $q->whereExists(function ($sub) {
                    $sub->selectRaw('1')->from('transaction_payments as tp')
                        ->whereColumn('tp.transaction_id', 'transactions.id')
                        ->whereNotIn('tp.method', ['other', 'custom_pay_3', 'custom_pay_4']);
                })->orWhereNotExists(function ($sub) {
                    $sub->selectRaw('1')->from('transaction_payments as tp2')
                        ->whereColumn('tp2.transaction_id', 'transactions.id');
                });
            })
            ->selectRaw('id, location_id, final_total as gross_sales')
            ->get();

        $whatnotRows = (clone $erpBase)
            ->where('is_whatnot', 1)
            ->selectRaw('id, location_id, final_total as gross_sales')
            ->get();

        $startLa = \Carbon\Carbon::parse($startDate, 'America/Los_Angeles')->startOfDay();
        $endLa   = \Carbon\Carbon::parse($endDate,   'America/Los_Angeles')->endOfDay();
        $startInIst = $startLa->copy()->setTimezone(self::CLOVER_PAID_AT_STORED_TZ)->format('Y-m-d H:i:s');
        $endInIst   = $endLa->copy()->setTimezone(self::CLOVER_PAID_AT_STORED_TZ)->format('Y-m-d H:i:s');
        $startInLaStr = $startLa->format('Y-m-d H:i:s');
        $endInLaStr   = $endLa->format('Y-m-d H:i:s');

        $cloverRows = \DB::table('clover_payments')
            ->where('business_id', $businessId)
            ->where(function ($q) use ($startInIst, $endInIst, $startInLaStr, $endInLaStr) {
                $q->whereBetween('paid_at', [$startInIst, $endInIst])
                  ->orWhereBetween('paid_at', [$startInLaStr, $endInLaStr]);
            })
            ->where(function ($q) {
                $q->whereNull('result')->orWhere('result', 'SUCCESS')->orWhere('result', 'APPROVED');
            })
            ->when(!empty($locationId), fn($q) => $q->where('location_id', $locationId))
            ->select('location_id', 'amount', 'tax_cents', 'paid_at', 'employee_name', 'card_type', 'card_last4', 'clover_payment_id', 'raw_payload')
            ->orderBy('paid_at')
            ->get();

        // PHP-side LA tightening — keep only rows whose canonical LA
        // time is in the [start, end] LA window. Tolerates IST/LA mixed
        // paid_at by reading createdTime from raw_payload when present.
        $cloverRows = $cloverRows->filter(function ($r) use ($startLa, $endLa) {
            try {
                return self::parseCloverPaidAtLa($r)->between($startLa, $endLa);
            } catch (\Throwable $e) {
                return false;
            }
        })->values();

        $locKey = function ($id) { return (int) ($id ?? 0); };
        $byStore = [];
        $ensure = function (&$store, $key, $name) {
            if (!isset($store[$key])) {
                $store[$key] = [
                    'location_id'    => $key ?: null,
                    'name'           => $name,
                    'erp_net'        => 0.0,
                    'erp_count'      => 0,
                    'clover'         => 0.0,
                    'clover_count'   => 0,
                    'whatnot_net'    => 0.0,
                    'whatnot_count'  => 0,
                    'clover_charges' => [],
                ];
            }
        };
        foreach ($erpRows as $r) {
            $k = $locKey($r->location_id);
            $name = $k && isset($businessLocations[$k]) ? $businessLocations[$k] : '(no location)';
            $ensure($byStore, $k, $name);
            $byStore[$k]['erp_net']   += (float) $r->gross_sales;
            $byStore[$k]['erp_count']++;
        }
        foreach ($whatnotRows as $r) {
            $k = $locKey($r->location_id);
            $name = $k && isset($businessLocations[$k]) ? $businessLocations[$k] : '(no location)';
            $ensure($byStore, $k, $name);
            $byStore[$k]['whatnot_net']  += (float) $r->gross_sales;
            $byStore[$k]['whatnot_count']++;
        }
        foreach ($cloverRows as $r) {
            $k = $locKey($r->location_id);
            $name = $k && isset($businessLocations[$k]) ? $businessLocations[$k] : '(no location)';
            $ensure($byStore, $k, $name);
            $cloverGross = (float) $r->amount;
            $cloverTax   = max(0.0, ((int) ($r->tax_cents ?? 0)) / 100);
            $cloverNet   = max(0.0, $cloverGross - $cloverTax);
            $byStore[$k]['clover'] += $cloverGross;
            $byStore[$k]['clover_tax'] = ($byStore[$k]['clover_tax'] ?? 0) + $cloverTax;
            $byStore[$k]['clover_count']++;
            $cardBits = [];
            if (!empty($r->card_type))  $cardBits[] = strtoupper($r->card_type);
            if (!empty($r->card_last4)) $cardBits[] = '••' . $r->card_last4;
            $byStore[$k]['clover_charges'][] = [
                'paid_at'  => self::formatCloverPaidAt($r),
                'amount'   => round($cloverGross, 2),
                'net'      => round($cloverNet, 2),
                'employee' => $r->employee_name,
                'card'     => trim(implode(' ', $cardBits)),
                'cp_id'    => $r->clover_payment_id,
            ];
        }
        foreach ($byStore as &$s) {
            $s['erp_net']     = round($s['erp_net'], 2);
            $s['clover']      = round($s['clover'], 2);
            $s['clover_tax']  = round((float) ($s['clover_tax'] ?? 0), 2);
            $s['whatnot_net'] = round($s['whatnot_net'], 2);

            // Sarah 2026-05-13: report ONE "true" diff per store. Some
            // stores ring tax-inclusive in ERP (Pico — gross-vs-gross
            // matches Clover); others ring sticker pre-tax (HW — needs
            // Clover net-of-tax to reconcile). Auto-detect from the data:
            // whichever basis gives the smaller absolute discrepancy is
            // the basis this store actually uses. The tax-accounting
            // 12% noise on HW gross stops polluting the headline.
            $diffGross = $s['clover'] - $s['erp_net'];
            $diffNet   = ($s['clover'] - $s['clover_tax']) - $s['erp_net'];
            // Only switch to pre-tax when the gross gap looks like the whole
            // tax (a store ringing sticker price). A smaller gross gap is a
            // real sale difference - Pico 9/27 flipped to pre-tax over one
            // $21.95 website pickup and showed -$17.29 with every sale matched.
            $useNet    = $s['clover_tax'] > 1.00 && abs($diffNet) < abs($diffGross)
                && abs($diffGross) >= 0.8 * $s['clover_tax'];
            $s['diff']        = round($useNet ? $diffNet : $diffGross, 2);
            $s['diff_basis']  = $useNet ? 'pre-tax' : 'gross';
            $s['diff_gross']  = round($diffGross, 2);
            $s['diff_pretax'] = round($diffNet, 2);
        }
        unset($s);
        uasort($byStore, function ($a, $b) {
            if (($a['location_id'] === null) !== ($b['location_id'] === null)) {
                return ($a['location_id'] === null) ? 1 : -1;
            }
            return strcasecmp($a['name'], $b['name']);
        });

        return [
            'by_store'        => $byStore,
            'erp_total'       => round((float) array_sum(array_column($byStore, 'erp_net')), 2),
            'erp_count'       => (int) array_sum(array_column($byStore, 'erp_count')),
            'clover_total'    => round((float) array_sum(array_column($byStore, 'clover')), 2),
            'clover_count'    => (int) array_sum(array_column($byStore, 'clover_count')),
            'whatnot_total'   => round((float) array_sum(array_column($byStore, 'whatnot_net')), 2),
            'whatnot_count'   => (int) array_sum(array_column($byStore, 'whatnot_count')),
            'clover_rows_raw' => $cloverRows,
        ];
    }

    /**
     * One-time screen after login: what are you doing at the store today?
     * Session-only + activity log — does not alter auth roles (Sarah 2026-05).
     */
    public function selectPosDuty(Request $request)
    {
        if (!auth()->user()->can('sell.view') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = (int) $request->session()->get('user.business_id');
        $business_locations = BusinessLocation::forDropdown($business_id, false);
        $intended = $request->input('intended', action('SellPosController@create'));
        if (!is_string($intended)) {
            $intended = action('SellPosController@create');
        } else {
            $parsed = @parse_url($intended);
            if (!empty($parsed['host']) && strcasecmp($parsed['host'], $request->getHost()) !== 0) {
                $intended = action('SellPosController@create');
            }
        }

        // Only ERP admins get the "Admin" duty option — non-admin staff
        // (cashier/shipping/discogs) shouldn't even see it on the picker.
        // Match the reconciliation gate: is_admin() OR the named admins
        // (Sarah / Jon / Fatteen), since Jon's account isn't flagged with the
        // Admin# role but is treated as an admin everywhere else.
        $is_admin = $this->businessUtil->is_admin(auth()->user(), $business_id)
            || self::canFixPaymentMethod();
        // Manager duty (Sarah 10/13): store managers (Luis, Zak; owner-editable
        // list on Time clock settings) plus admins. A label only, no new access.
        $is_manager = $is_admin || \App\Services\TimeClockService::isPosManager(auth()->user());

        return view('sale_pos.select_pos_duty', compact('business_locations', 'intended', 'is_admin', 'is_manager'));
    }

    /**
     * Manager duty with no open register (Sarah 10/13): one line and a button
     * to the duty page with Cashier preselected.
     */
    public function managerNeedsRegister(Request $request)
    {
        if (!auth()->user()->can('sell.view') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        return view('sale_pos.manager_needs_register');
    }

    /**
     * Persist POS duty to session and activity_log (pos_duty).
     */
    public function savePosDuty(Request $request)
    {
        if (!auth()->user()->can('sell.view') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        $request->validate([
            'duty' => 'required|in:cashier,manager,warehouse,discogs,admin',
            'location_id' => 'nullable|integer',
            'intended' => 'nullable|string|max:2048',
        ]);

        $business_id = (int) $request->session()->get('user.business_id');
        $duty = $request->input('duty');

        // Only ERP admins may take the "Admin" duty. The option is hidden on
        // the picker for non-admins, but reject a directly-posted value too.
        // Same gate as the picker: is_admin() OR the named admins.
        $can_be_admin = $this->businessUtil->is_admin(auth()->user(), $business_id)
            || self::canFixPaymentMethod();
        if ($duty === 'admin' && !$can_be_admin) {
            return back()->with('status', ['success' => 0, 'msg' => 'You are not authorized to select the Admin role.'])->withInput();
        }
        // Manager: same server-side gate as the picker (admins + the store
        // manager list). It is a shift label only and grants nothing.
        if ($duty === 'manager' && !$can_be_admin && !\App\Services\TimeClockService::isPosManager(auth()->user())) {
            return back()->with('status', ['success' => 0, 'msg' => 'You are not authorized to select the Manager role.'])->withInput();
        }
        $locationId = $request->input('location_id');
        if ($locationId !== null && $locationId !== '') {
            $ok = BusinessLocation::where('business_id', $business_id)->where('id', $locationId)->exists();
            if (!$ok) {
                return back()->with('status', ['success' => 0, 'msg' => 'Invalid store for this business.'])->withInput();
            }
        } else {
            $locationId = null;
        }

        // Cashier must pick a specific store — "Both" doesn't make sense at
        // the register since a single Clover terminal can only be at one
        // location at a time.
        if (\App\Services\TimeClockService::isRegisterDuty($duty) && $locationId === null) {
            return back()->with('status', ['success' => 0, 'msg' => ucfirst($duty) . ' must pick a specific store (not "Both").'])->withInput();
        }

        $request->session()->put('pos_duty', $duty);
        $request->session()->put('pos_duty_location_id', $locationId);
        $locLabel = null;
        if ($locationId) {
            $locLabel = BusinessLocation::where('business_id', $business_id)->where('id', $locationId)->value('name');
        }
        $request->session()->put('pos_duty_location_label', $locLabel);

        $openingCash = null;
        $openingCashDenoms = null;
        if ($duty === 'cashier') {
            // The duty picker now counts the drawer by bill denomination
            // (100/50/20/10/5/1). Recompute the total server-side from those
            // counts so we don't trust the client-computed hidden field. Fall
            // back to the raw opening_cash total if no breakdown was posted.
            $denomInput = $request->input('denom');
            if (is_array($denomInput)) {
                $openingCashDenoms = [];
                $denomTotal = 0.0;
                foreach ([100, 50, 20, 10, 5, 1] as $face) {
                    $qty = max(0, (int) ($denomInput[$face] ?? 0));
                    $openingCashDenoms[$face] = $qty;
                    $denomTotal += $face * $qty;
                }
                $openingCash = round($denomTotal, 2);
            } else {
                $openingCash = round((float) $request->input('opening_cash', 0), 2);
            }
            $request->session()->put('pos_duty_opening_cash', $openingCash);
            $request->session()->put('pos_duty_opening_cash_denoms', $openingCashDenoms);
            $request->session()->put('pos_duty_opening_cash_at', now()->toIso8601String());
        } else {
            $request->session()->forget(['pos_duty_opening_cash', 'pos_duty_opening_cash_denoms', 'pos_duty_opening_cash_at']);
        }

        $this->businessUtil->activityLog(
            auth()->user(),
            'pos_duty',
            null,
            ['duty' => $duty, 'location_id' => $locationId, 'opening_cash' => $openingCash, 'opening_cash_denoms' => $openingCashDenoms],
            false,
            $business_id
        );

        $intended = $request->input('intended', action('SellPosController@create'));
        // Manager skips the register (Sarah 10/13): straight into the ERP
        // unless they were headed somewhere other than the POS screen.
        if ($duty === 'manager' && (!is_string($intended) || rtrim((string) parse_url($intended, PHP_URL_PATH), '/') === rtrim((string) parse_url(action('SellPosController@create'), PHP_URL_PATH), '/'))) {
            return redirect('/home');
        }
        if (!is_string($intended)) {
            return redirect()->action('SellPosController@create');
        }
        $parsed = @parse_url($intended);
        if (!empty($parsed['host']) && strcasecmp($parsed['host'], $request->getHost()) !== 0) {
            return redirect()->action('SellPosController@create');
        }

        return redirect()->to($intended);
    }

    /**
     * Map orphan Clover payments → ERP user: prefer last pos_duty=cashier at
     * the same store before the charge; otherwise fall back to login events.
     *
     * @param  \Illuminate\Support\Collection  $unclaimed_clover_payments
     * @return array{0: array<int,int>, 1: array<int,string>}
     */
    protected function inferOrphanCloverCashierMaps(int $business_id, $unclaimed_clover_payments): array
    {
        if ($unclaimed_clover_payments->isEmpty()) {
            return [[], []];
        }

        $earliestPaidAt = $unclaimed_clover_payments->min('paid_at');
        $latestPaidAt = $unclaimed_clover_payments->max('paid_at');
        $from = \Carbon\Carbon::parse($earliestPaidAt)->subHours(48);
        $to = \Carbon\Carbon::parse($latestPaidAt)->addMinutes(10);

        $activities = \Spatie\Activitylog\Models\Activity::where('business_id', $business_id)
            ->whereIn('description', ['login', 'pos_duty'])
            ->whereNotNull('causer_id')
            ->where('created_at', '>=', $from)
            ->where('created_at', '<=', $to)
            ->orderBy('created_at')
            ->get(['causer_id', 'created_at', 'description', 'properties']);

        $dutyByUser = [];
        foreach ($activities as $act) {
            if ($act->description !== 'pos_duty') {
                continue;
            }
            $uid = (int) $act->causer_id;
            $duty = null;
            $locId = null;
            $props = $act->properties;
            if ($props instanceof \Illuminate\Support\Collection) {
                $duty = $props->get('duty');
                $locId = $props->get('location_id');
            } elseif (is_array($props)) {
                $duty = $props['duty'] ?? null;
                $locId = $props['location_id'] ?? null;
            }
            // Sarah 2026-05-12: track EVERY pos_duty event, not just
            // cashier/shipping/inventory. A "pricing" or "admin" event
            // is what transitions a user OUT of cashier role — filtering
            // those out makes a cashier-duty event "sticky" forever for
            // a user who later switched to pricing (the bug that pinned
            // Zella's 11am cashier-duty on 9:51pm Pico orphans even
            // though she did pricing all afternoon).
            if (!is_string($duty) || $duty === '') {
                continue;
            }
            $t = strtotime((string) $act->created_at);
            $dutyByUser[$uid][] = [
                't' => $t,
                'duty' => $duty,
                'location_id' => $locId !== null && $locId !== '' ? (int) $locId : null,
            ];
        }

        // Sarah 2026-05-12: drop the login fallback. It was attributing
        // orphan charges to anyone who'd logged into the ERP in the past
        // 12 hours, which conflates "looked at a dashboard" with "was
        // running the register" — pinned a 7:02pm Hollywood orphan on
        // Jonathan Hedvat (who was viewing this very page, not cashiering)
        // and pinned a 7:02pm orphan on Manolo Osorio whose only duty
        // event today was his morning shift. "ERP session unknown" is a
        // more honest answer than the wrong name.
        $cashier_for_orphan = [];

        // Sarah 2026-05-13: 8-hour staleness cap (one full shift, was 4hr).
        // The original 4-hr cap was over-conservative for cashiers who set
        // pos_duty=cashier once at shift-start and worked through — Luis
        // setting duty at 1:30pm and getting "cashier unknown" on a 6:09pm
        // orphan is exactly that. Safe to widen now because the duty-tracker
        // sees ALL pos_duty events (previous commit), so a duty CHANGE
        // (e.g. Zella → pricing in the afternoon) correctly overrides her
        // earlier cashier event without us relying on the time cap alone.
        $maxDutyGapSeconds = 8 * 3600;

        foreach ($unclaimed_clover_payments as $cp) {
            $cpTs = strtotime((string) $cp->paid_at);
            $cpLoc = $cp->location_id !== null ? (int) $cp->location_id : null;

            $bestUid = null;
            $bestGap = PHP_INT_MAX;

            foreach ($dutyByUser as $uid => $events) {
                $roleAtCharge = null;
                $lastChangeTs = null;
                foreach ($events as $ev) {
                    if ($ev['t'] > $cpTs) {
                        break;
                    }
                    if ($cpLoc !== null && $cpLoc !== 0 && $ev['location_id'] !== null
                        && (int) $ev['location_id'] !== $cpLoc) {
                        continue;
                    }
                    $roleAtCharge = $ev['duty'];
                    $lastChangeTs = $ev['t'];
                }
                // Manager runs the register like a cashier (Sarah 10/13), so
                // their Clover charges are attributed (and commissioned) the same.
                if (!\App\Services\TimeClockService::isRegisterDuty($roleAtCharge) || $lastChangeTs === null) {
                    continue;
                }
                $gap = $cpTs - $lastChangeTs;
                // Skip stale duty events — see comment above.
                if ($gap < 0 || $gap > $maxDutyGapSeconds) {
                    continue;
                }
                if ($gap < $bestGap) {
                    $bestGap = $gap;
                    $bestUid = $uid;
                }
            }

            if ($bestUid !== null) {
                $cashier_for_orphan[$cp->id] = $bestUid;
            }
        }

        // Sarah 2026-11-16: the time clock beats the POS login. On 11/13 the
        // Pico computer was still logged in as Andy (who was at Hollywood),
        // so Pico Clover charges got pinned on him while Zak was clocked in
        // at Pico. If exactly one person was clocked in at the charge's store
        // at that moment, that's who to ask. Fails silently.
        try {
            if (\Schema::hasTable('time_clock_punches')) {
                $punches = DB::table('time_clock_punches')
                    ->whereNull('voided_at')
                    ->whereNotNull('location_id')
                    ->where('clock_in_at', '<=', $to->toDateTimeString())
                    ->where(function ($q) use ($from) {
                        $q->whereNull('clock_out_at')->orWhere('clock_out_at', '>=', $from->toDateTimeString());
                    })
                    ->get(['user_id', 'location_id', 'clock_in_at', 'clock_out_at']);
                foreach ($unclaimed_clover_payments as $cp) {
                    $cpLoc = $cp->location_id !== null ? (int) $cp->location_id : 0;
                    if (!$cpLoc) {
                        continue;
                    }
                    // clover_payments.paid_at is stored in LA time on most
                    // rows and UTC on some; try as stored, then as UTC.
                    $raw = (string) $cp->paid_at;
                    $tries = [strtotime($raw), strtotime($raw . ' UTC')];
                    foreach ($tries as $ts) {
                        $on = [];
                        foreach ($punches as $p) {
                            if ((int) $p->location_id !== $cpLoc) {
                                continue;
                            }
                            $in = strtotime((string) $p->clock_in_at);
                            $out = $p->clock_out_at ? strtotime((string) $p->clock_out_at) : PHP_INT_MAX;
                            if ($ts >= $in && $ts <= $out) {
                                $on[(int) $p->user_id] = true;
                            }
                        }
                        if (count($on) === 1) {
                            $cashier_for_orphan[$cp->id] = (int) array_key_first($on);
                            break;
                        }
                        if (count($on) > 1) {
                            break; // more than one person on: leave the POS-based guess
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('orphan cashier time-clock pass failed: ' . $e->getMessage());
        }

        $cashierNameById = [];
        $cashierIds = array_values(array_unique($cashier_for_orphan));
        if (!empty($cashierIds)) {
            $userRows = User::whereIn('id', $cashierIds)
                ->select('id', 'surname', 'first_name', 'last_name')
                ->get();
            foreach ($userRows as $u) {
                $name = trim(($u->surname ?? '') . ' ' . ($u->first_name ?? '') . ' ' . ($u->last_name ?? ''));
                $cashierNameById[$u->id] = $name !== '' ? preg_replace('/\s+/', ' ', $name) : ('User #' . $u->id);
            }
        }

        return [$cashier_for_orphan, $cashierNameById];
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if (!auth()->user()->can('sell.view') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        $business_locations = BusinessLocation::forDropdown($business_id, false);
        $customers = Contact::customersDropdown($business_id, false);
      
        // only_active_login=true: POS list dropdown hides terminated / login-disabled users
        $sales_representative = User::forDropdown($business_id, false, false, true, false, true);
        
        $is_cmsn_agent_enabled = request()->session()->get('business.sales_cmsn_agnt');
        $commission_agents = [];
        if (!empty($is_cmsn_agent_enabled)) {
            $commission_agents = User::forDropdown($business_id, false, true, true);
        }

        $is_tables_enabled = $this->transactionUtil->isModuleEnabled('tables');
        $is_service_staff_enabled = $this->transactionUtil->isModuleEnabled('service_staff');

        //Service staff filter
        $service_staffs = null;
        if ($is_service_staff_enabled) {
            $service_staffs = $this->productUtil->serviceStaffDropdown($business_id);
        }

        $is_types_service_enabled = $this->moduleUtil->isModuleEnabled('types_of_service');

        $shipping_statuses = $this->transactionUtil->shipping_statuses();

        // Category + subcategory dropdowns for filtering the POS sales list.
        // Subcategories are formatted "Parent > Child" since names alone can
        // collide across parents (e.g. "Sealed Vinyl" under multiple genres).
        $categories = Category::forDropdown($business_id, 'product');
        $sub_categories = \DB::table('categories')
            ->where('categories.business_id', $business_id)
            ->where('categories.category_type', 'product')
            ->where('categories.parent_id', '>', 0)
            ->leftJoin('categories as parents', 'categories.parent_id', '=', 'parents.id')
            ->orderBy('parents.name', 'asc')
            ->orderBy('categories.name', 'asc')
            ->select('categories.id', \DB::raw("CONCAT(COALESCE(parents.name, '?'), ' > ', categories.name) as display_name"))
            ->pluck('display_name', 'categories.id');

        return view('sale_pos.index')->with(compact('business_locations', 'customers', 'sales_representative', 'is_cmsn_agent_enabled', 'commission_agents', 'service_staffs', 'is_tables_enabled', 'is_service_staff_enabled', 'is_types_service_enabled', 'shipping_statuses', 'categories', 'sub_categories'));
    }

    /**
     * Recent Sales Feed — most recent sells with line items expanded inline.
     * No per-sale clicking required; each sale renders every product sold.
     */
    public function recentSalesFeed(Request $request)
    {
        if (!auth()->user()->can('sell.view') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $request->session()->get('user.business_id');
        $limit = (int) $request->get('limit', 30);
        $location_id = $request->get('location_id');
        $created_by = $request->get('created_by');
        // Sarah 2026-05-05: when the EOD reconciliation page deep-links
        // here for a single cashier-day ("View Manolo's sales"), pass
        // start_date / end_date / hide_orphans so the feed scopes to that
        // window and suppresses the global Clover-orphan rows that have
        // nothing to do with the filtered cashier.
        $start_date = $request->get('start_date');
        $end_date   = $request->get('end_date');
        $hide_orphans = (bool) $request->get('hide_orphans');

        // Sarah 2026-05-12: by-day mode. ?date=YYYY-MM-DD scopes everything
        // (sales feed, Clover pool, totals banner) to one calendar day in
        // LA. Default is today. Drives prev/next-day nav in the view.
        $tz = 'America/Los_Angeles';
        $todayLa = \Carbon\Carbon::now($tz);
        $dateStr = $request->get('date');
        if (!$dateStr || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $dateStr)) {
            $dateStr = $todayLa->format('Y-m-d');
        }
        $dayMode = true; // page is always day-scoped now
        // Day-mode overrides start_date/end_date when those weren't already set.
        if (empty($start_date)) $start_date = $dateStr;
        if (empty($end_date))   $end_date   = $dateStr;
        $currentDate = \Carbon\Carbon::parse($dateStr, $tz);
        $prev_date = $currentDate->copy()->subDay()->format('Y-m-d');
        $next_date = $currentDate->copy()->addDay()->format('Y-m-d');
        $is_today = $currentDate->isSameDay($todayLa);
        $allow_next = $currentDate->lt($todayLa->copy()->startOfDay());
        $day_label = $currentDate->format('l, F j, Y');

        // Sarah 2026-05-13: monthly view for reviewers (Sabina). ?month=YYYY-MM
        // overrides day mode and scopes the feed to the full calendar month
        // in LA. Per-transaction listings + Clover-match logic stay the same;
        // only the date window and nav change. Default day-mode flow is
        // untouched so live POS reconciliation isn't affected.
        $is_month_mode = false;
        $month_label = null;
        $prev_month = null;
        $next_month = null;
        $allow_next_month = false;
        $monthStr = $request->get('month');
        if ($monthStr && preg_match('/^\d{4}-\d{2}$/', (string) $monthStr)) {
            $monthCarbon = \Carbon\Carbon::createFromFormat('Y-m-d', $monthStr . '-01', $tz);
            if ($monthCarbon !== false) {
                $is_month_mode = true;
                $monthStart = $monthCarbon->copy()->startOfMonth();
                $monthEnd   = $monthCarbon->copy()->endOfMonth();
                $start_date = $monthStart->format('Y-m-d');
                $end_date   = $monthEnd->format('Y-m-d');
                $month_label = $monthCarbon->format('F Y');
                $day_label   = $month_label; // copy spots reading $day_label flow through
                $prev_month = $monthCarbon->copy()->subMonthNoOverflow()->format('Y-m');
                $next_month = $monthCarbon->copy()->addMonthNoOverflow()->format('Y-m');
                $allow_next_month = $monthCarbon->copy()->startOfMonth()
                    ->lt($todayLa->copy()->startOfMonth());
                // Reviewer view — no live auto-refresh, no day nav semantics.
                $is_today = false;
                $allow_next = false;
            }
        }
        // Discrepancy filter — '', 'mismatch', 'no_clover', 'no_erp', 'any'.
        // Applied *after* the Clover match runs (since both sides need to be
        // paired before we can know which sales are discrepant), so when a
        // filter is active we widen the DB pool and trim down post-match.
        $discrepancy = $request->get('discrepancy', '');
        $allowedDiscrepancies = ['', 'mismatch', 'no_clover', 'no_erp', 'any'];
        if (!in_array($discrepancy, $allowedDiscrepancies, true)) $discrepancy = '';

        $business_locations = BusinessLocation::forDropdown($business_id, false);
        // Employee picker: only currently-active staff with login allowed —
        // ex-employees (allow_login=0) shouldn't clutter the cashier filter.
        $employees = User::forDropdown($business_id, false, false, true, false, true);

        // Day-mode: fetch all sales for the date. Safety cap at 2000 so a
        // monster Whatnot day can't blow up the eager-load. (Previously the
        // page was limit-paginated; day-mode supersedes that for clarity —
        // Sarah wants the full day's transactions, both stores, side-by-side.)
        // Month-mode bumps the cap so a full calendar month doesn't get
        // silently truncated; reviewer flow accepts the heavier render.
        $fetchLimit = $is_month_mode ? 20000 : 2000;

        // Exclude historical xlsx imports — they're backfilled "Legacy Historical Item"
        // rows with old transaction_dates that were drowning out actual recent POS sales.
        $sales = Transaction::where('transactions.business_id', $business_id)
            ->where('transactions.type', 'sell')
            ->where('transactions.status', 'final')
            ->whereNull('transactions.import_source')
            // Sarah 2026-05-13: exclude Whatnot livestream sales so the
            // matcher / per-store counts stop disagreeing with the day
            // totals banner (which already excludes Whatnot via the
            // erpRowsToday query). Whatnot doesn't go through Clover and
            // gets its own banner row, so leaking it into $sales just
            // inflates "ERP only" counts and per-store column totals.
            ->where(function ($q) { $q->where('transactions.is_whatnot', 0)->orWhereNull('transactions.is_whatnot'); })
            ->when($location_id, fn($q) => $q->where('transactions.location_id', $location_id))
            ->when($created_by, fn($q) => $q->where('transactions.created_by', $created_by))
            ->when($start_date, fn($q) => $q->whereDate('transactions.transaction_date', '>=', $start_date))
            ->when($end_date,   fn($q) => $q->whereDate('transactions.transaction_date', '<=', $end_date))
            ->with([
                'sell_lines' => fn($q) => $q->whereNull('parent_sell_line_id'),
                'sell_lines.product',
                'sell_lines.product.category',
                'sell_lines.product.sub_category',
                'sell_lines.variations',
                'sell_lines.variations.product_variation',
                'contact',
                'location',
                'sales_person',
                'payment_lines',
            ])
            ->orderByDesc('transaction_date')
            ->limit($fetchLimit)
            ->get();

        // Pull Clover-side charge totals for these sales by matching each
        // visible transaction directly to a Clover payment on amount + time.
        //
        // IMPORTANT context (Sarah, 2026-04-28): the Nivessa POS workflow
        // currently has cashiers ring up EVERY sale as 'cash' tender in the
        // ERP — even when the customer pays with a card — because choosing
        // 'card' triggers a credit-card form they don't want, and Clover
        // doesn't auto-pull the amount from the ERP yet (Sohaib is building
        // that sync separately). The cashier rings cash in the ERP, then
        // manually types the same dollar amount into the Clover terminal.
        //
        // Consequence: filtering on tp.method excludes nearly every real
        // card sale. So we DON'T filter by method — we just ask "is there
        // a Clover payment with the same dollar amount within ±5 minutes
        // of this ERP sale?". If yes, the customer paid with a card; show
        // ERP / Clover columns. If no, it was probably actual cash; show
        // only the ERP total. This is precisely what makes the feature
        // valuable until the upstream sync lands — it surfaces which "cash"
        // sales actually ran a card.
        $clover_by_transaction = [];
        $cpRows = collect();
        $unclaimed_clover_payments = collect();
        $unclaimed_clover_payments_all = collect();
        $matchedCpByTx = [];
        $claimedCpKeys = [];
        $orphan_duplicate_of = [];
        $erp_only_pair_candidates = [];

        if ($sales->isNotEmpty()) {
            $minDate = $sales->min('transaction_date');
            $maxDate = $sales->max('transaction_date');

            // Sarah 2026-05-15: load manual matches first so the cpRows
            // query below can include any manually-paired Clover row
            // even when its paid_at falls outside the sale-window ±1 day
            // envelope. Without this, a backfill ring (today's ERP sale
            // paired to a 2-day-old Clover swipe via "Or pair to ERP
            // invoice #") keeps rendering as MISSING because the 5/13
            // cp never lands in cpRows — so the manual-match loop has
            // nothing to claim and the page falls through to MISSING.
            $manualMatches = self::loadCloverManualMatches((int) $business_id);
            $manualCpIds = array_keys($manualMatches);

            $cpRows = \App\CloverPayment::where('business_id', $business_id)
                ->where('result', 'SUCCESS')
                ->where(function ($q) use ($minDate, $maxDate, $manualCpIds) {
                    $q->where(function ($q2) use ($minDate, $maxDate) {
                        $q2->where('paid_at', '>=', \Carbon\Carbon::parse($minDate)->subDay())
                           ->where('paid_at', '<=', \Carbon\Carbon::parse($maxDate)->addDay());
                    });
                    if (!empty($manualCpIds)) {
                        $q->orWhereIn('id', $manualCpIds);
                    }
                })
                ->orderBy('paid_at')
                ->get();

            // Match: same store + same dollar amount (±$0.01 tolerance).
            //
            // No date/time filter on candidacy — Clover often stamps swipes
            // with the next morning's batch-settlement time (last night's
            // 10pm sale becomes a 04-28 10:00am paid_at), so any time-bucket
            // rule misses the bulk of pairs. We rely on the cpRows query
            // window (sales window ±1 day) to bound things instead, and use
            // closest-time-to-the-ERP-sale as a tiebreaker among multiple
            // same-amount candidates.
            //
            // The ±$0.01 amount tolerance covers tax-rounding cases where
            // ERP final_total = $32.92 but the cashier typed $32.93 into
            // Clover — a real, repeated pattern in the data we're seeing.
            //
            // location_id scoping (only when the Clover row has one) keeps
            // Hollywood sales from cross-pairing to Pico totals.
            //
            // Greedy 1-to-1, sales newest-first.
            //
            // Always compare money in integer cents — PHP float math turns
            // (2.20 - 2.19) into 0.010000000000000231, which fails a naive
            // `> 0.01` tolerance check and silently kills tax-rounding pairs
            // (#17667 was the smoking gun: $2.19 ERP / $2.20 Clover, exact
            // 1¢ delta, but the float comparator rejected it).
            $toCents = function ($x) { return (int) round(((float) $x) * 100); };

            // Match against ALL ERP sales in the window, not just the
            // cashier-filtered $sales. A Clover charge that paired to a
            // different cashier's sale is NOT an orphan — it's just paired
            // elsewhere. If we ran the match against $sales while a cashier
            // filter was active, every cross-cashier pair would falsely
            // surface as "Clover charge with no ERP match" in the orphan
            // list, which is wrong.
            //
            // Lightweight query — no eager loads — since we only need
            // (id, final_total, transaction_date, location_id) to match.
            // When no cashier filter is active this still costs one extra
            // query but is bounded by the same time window cpRows uses.
            // Sarah 2026-05-12: don't apply the URL location filter here.
            // Same logic as the cashier filter above — a Pico Clover swipe
            // pairs to a Pico ERP sale, and shouldn't surface as an orphan
            // just because the user is viewing Hollywood. The view-side
            // $sales is still location-scoped, so on-page ERP rows stay
            // correct; only the orphan determination becomes accurate.
            $matchSales = Transaction::where('business_id', $business_id)
                ->where('type', 'sell')
                ->where('status', 'final')
                ->whereNull('import_source')
                ->where('transaction_date', '>=', \Carbon\Carbon::parse($minDate)->subDay())
                ->where('transaction_date', '<=', \Carbon\Carbon::parse($maxDate)->addDay())
                ->orderByDesc('transaction_date')
                ->get(['id', 'invoice_no', 'final_total', 'transaction_date', 'location_id']);

            // Store-credit-adjusted expectation (see advanceCentsByTx): match
            // Clover against final_total minus any store-credit (advance) line,
            // i.e. the amount that actually hit the card. (Mica, 2026-06-30.)
            $advCentsMatch = self::advanceCentsByTx($matchSales->pluck('id')->all());

            // Match tolerance: ±5¢ amount + ±12hr time. Sarah 2026-05-08:
            // the 30-min cap was the dominant source of false orphans —
            // Clover batch-settles overnight, so a sale rung at 11:50pm
            // gets a paid_at of 4-5am the next morning. The cpRows query
            // is already bounded to ±1 day around the ERP window, so the
            // 12hr cap is the right outer envelope.
            //
            // Matching strategy: enumerate ALL viable (sale, clover) pairs,
            // sort by score (amount-cents × 1000 + time-seconds), then claim
            // in score order. This is globally optimal — avoids the false
            // orphan case where the previous greedy newest-first ERP loop
            // had ERP B claim its best Clover early, blocking ERP A from
            // its only viable pair.
            // Sarah 2026-05-13: auto-pair tolerance ±20¢. Tight enough to
            // avoid false pairs across customers buying similar-priced
            // items at the same minute. Catches bag-fee gaps (12¢) and
            // tax-rounding (1-5¢). Anything wider — \$1.10 typos,
            // wrong-store pairs, etc. — should go through manual match
            // (see manual_erp_transaction_id on clover_payments). Pairs
            // >5¢ off still tag as "mismatch" in the view.
            $matchAmountCents = 20;
            $matchTimeWindow  = 43200;

            // Sarah 2026-05-13: honor manual matches BEFORE auto-match.
            // Manual links live in storage/app/clover-manual-matches-*.json
            // (no DB column — Sarah doesn't run migrations). A Clover
            // row appearing in the map claims its ERP sale unconditionally,
            // bypassing amount/time/store checks. $manualMatches is loaded
            // above (before the cpRows query) so cross-day manual pairs
            // get included in cpRows regardless of paid_at.
            foreach ($cpRows as $key => $cp) {
                $manualTxId = $manualMatches[(int) $cp->id] ?? null;
                if ($manualTxId) {
                    $claimedCpKeys[$key] = true;
                    $matchedCpByTx[(int) $manualTxId][] = $cp;
                }
            }

            // Index Clover rows by amount-cents so the candidate scan
            // visits only the ±5¢ neighborhood, not every Clover row.
            // Manually-claimed rows are filtered out so they don't also
            // get considered by the auto-matcher.
            // Index each Clover row under BOTH its gross amount AND its
            // net-of-tax amount. Hollywood rings sticker PRE-TAX in ERP and
            // Clover adds tax on top (see buildCloverBuckets' $useNet), so a
            // pre-tax ERP total pairs to the Clover NET, while Pico (tax-
            // inclusive, tax_cents≈0) still pairs on gross. Indexing both means
            // the candidate scan finds the swipe on whichever basis matches —
            // never removes a working gross match, only adds net ones.
            // (Mica, 2026-06-30 — #22447: ERP card $40.70 vs Clover $44.67 gross
            // / $40.70 net.)
            $cpByCents = [];
            foreach ($cpRows as $key => $cp) {
                if (isset($claimedCpKeys[$key])) continue;
                $grossC = $toCents($cp->amount);
                $cpByCents[$grossC][] = $key;
                $taxC = (int) ($cp->tax_cents ?? 0);
                if ($taxC > 0) {
                    $netC = $grossC - $taxC;
                    if ($netC !== $grossC) { $cpByCents[$netC][] = $key; }
                }
            }

            // Pre-compute LA-correct epochs for every Clover row once.
            // paid_at strings in the DB are in config('app.timezone') —
            // strtotime() would interpret them as PHP-default-TZ (LA),
            // which silently subtracts 12.5h on Kolkata-stored values and
            // blows the ±12h match window, surfacing every charge as a
            // Clover-only orphan. (Sarah 2026-05-11.)
            $cpTsByKey = [];
            foreach ($cpRows as $key => $cp) {
                $cpTsByKey[$key] = self::parseCloverPaidAtLa($cp)->getTimestamp();
            }

            $candidates = [];
            foreach ($matchSales as $sale) {
                $erTs    = strtotime((string) $sale->transaction_date);
                $erCents = max(0, $toCents($sale->final_total) - (int) ($advCentsMatch[(int) $sale->id] ?? 0));
                $erLoc   = (int) $sale->location_id;
                for ($d = -$matchAmountCents; $d <= $matchAmountCents; $d++) {
                    foreach (($cpByCents[$erCents + $d] ?? []) as $key) {
                        $cp = $cpRows[$key];
                        // Sarah 2026-05-11: require explicit same-store
                        // match. Allowing null cp.location_id to pair
                        // across any store was false-pairing Pico
                        // orphans to Hollywood cash test rings.
                        if ((int) ($cp->location_id ?? 0) !== $erLoc) continue;
                        $timeDelta = abs(($cpTsByKey[$key] ?? 0) - $erTs);
                        if ($timeDelta > $matchTimeWindow) continue;
                        // Sarah 2026-05-13: in month mode, force pairings
                        // to stay within the same LA calendar day (or the
                        // next morning for batch-settlement carryover).
                        // Daily view doesn't need this because its data
                        // pool is already scoped to one day; month mode
                        // was letting greedy matching cross day boundaries
                        // and orphaning correct same-day pairs.
                        if (isset($is_month_mode) && $is_month_mode) {
                            $saleDay = date('Y-m-d', $erTs);
                            $cpDay   = date('Y-m-d', (int) ($cpTsByKey[$key] ?? 0));
                            if ($saleDay !== $cpDay) {
                                $dayDiff = strtotime($cpDay) - strtotime($saleDay);
                                if ($dayDiff <= 0 || $dayDiff > 86400) continue;
                            }
                        }
                        $candidates[] = [
                            'sale_id' => $sale->id,
                            'cp_key'  => $key,
                            'score'   => abs($d) * 1000 + $timeDelta,
                        ];
                    }
                }
            }
            usort($candidates, fn($a, $b) => $a['score'] <=> $b['score']);
            // Sarah 2026-05-13: seed $claimedSaleIds with any sale IDs
            // already manually paired above, so the auto-matcher won't
            // try to re-pair them with another Clover charge.
            $claimedSaleIds = [];
            foreach ($matchedCpByTx as $manualTxId => $_) {
                $claimedSaleIds[$manualTxId] = true;
            }
            foreach ($candidates as $c) {
                if (isset($claimedCpKeys[$c['cp_key']])) continue;
                if (isset($claimedSaleIds[$c['sale_id']])) continue;
                $claimedCpKeys[$c['cp_key']]    = true;
                $claimedSaleIds[$c['sale_id']]  = true;
                $matchedCpByTx[$c['sale_id']][] = $cpRows[$c['cp_key']];
            }

            // Sarah 2026-07-02: split-payment second pass. A single ERP sale
            // paid across TWO Clover swipes (customer split the tab over two
            // cards, or a re-swipe after a decline) never matches the single-
            // charge greedy pass above — no one charge equals final_total — so
            // it surfaces as "MISSING / not in Clover" even though both halves
            // are sitting on the terminal. For each still-unmatched sale that
            // ERP records as a card split (≥2 card payment lines), look for a
            // PAIR of unclaimed Clover charges at the same store, within the
            // time window, whose combined amount hits the expected card total
            // (±5¢, gross or net-of-tax — same basis the view reconciles on).
            // Gating on a genuine ERP card split + requiring the pair to sum to
            // the exact total keeps this from false-pairing two unrelated
            // customers. 3+ way splits stay MISSING for manual match.
            $splitCardCount = self::cardLineCountByTx($matchSales->pluck('id')->all());
            foreach ($matchSales as $sale) {
                $sid = (int) $sale->id;
                if (isset($claimedSaleIds[$sid])) continue;
                if ((int) ($splitCardCount[$sid] ?? 0) < 2) continue;

                $erLoc   = (int) $sale->location_id;
                $erTs    = strtotime((string) $sale->transaction_date);
                $erCents = max(0, $toCents($sale->final_total) - (int) ($advCentsMatch[$sid] ?? 0));

                // Unclaimed Clover charges for this sale's store within the
                // match window — the only pool a valid split pair can come from.
                $pool = [];
                foreach ($cpRows as $key => $cp) {
                    if (isset($claimedCpKeys[$key])) continue;
                    if ((int) ($cp->location_id ?? 0) !== $erLoc) continue;
                    if (abs(($cpTsByKey[$key] ?? 0) - $erTs) > $matchTimeWindow) continue;
                    $pool[] = $key;
                }
                if (count($pool) < 2) continue;

                // Find the pair whose gross- or net-sum is closest to the
                // expected card total; accept only within ±5¢.
                $bestPair = null;
                $bestGap  = 6;
                for ($i = 0; $i < count($pool); $i++) {
                    $ki = $pool[$i];
                    $ci = $cpRows[$ki];
                    $grossI = $toCents($ci->amount);
                    $netI   = $grossI - (int) ($ci->tax_cents ?? 0);
                    for ($j = $i + 1; $j < count($pool); $j++) {
                        $kj = $pool[$j];
                        $cj = $cpRows[$kj];
                        $grossJ = $toCents($cj->amount);
                        $netJ   = $grossJ - (int) ($cj->tax_cents ?? 0);
                        $gap = min(
                            abs(($grossI + $grossJ) - $erCents),
                            abs(($netI + $netJ) - $erCents)
                        );
                        if ($gap < $bestGap) {
                            $bestGap  = $gap;
                            $bestPair = [$ki, $kj];
                        }
                    }
                }
                if ($bestPair === null) continue;

                foreach ($bestPair as $key) {
                    $claimedCpKeys[$key] = true;
                    $matchedCpByTx[$sid][] = $cpRows[$key];
                }
                $claimedSaleIds[$sid] = true;
            }

            // Aggregate Clover data per matched transaction. Clover's
            // payment.amount is what the cashier typed in (the charge);
            // taxAmount is informational about that amount; tipAmount is
            // separate (added on the terminal at signing).
            foreach ($matchedCpByTx as $txId => $payments) {
                $payments = collect($payments);
                $amount = (int) $payments->sum('amount_cents');
                $tip    = (int) $payments->sum('tip_cents');
                $tax    = (int) $payments->sum('tax_cents');
                $cards = $payments->map(function ($p) {
                    $brand = $p->card_type ? strtoupper($p->card_type) : '';
                    $last4 = $p->card_last4 ? '••' . $p->card_last4 : '';
                    return trim($brand . ' ' . $last4);
                })->filter()->unique()->values()->all();

                // Sarah 2026-05-13 (Sabina ask): surface Clover transaction
                // IDs on the paired-row so the recent feed is reconcilable
                // back to the source payment without needing the orphan
                // panel. One ERP sale can have multiple Clover payments
                // (split / re-auth), so this is an array.
                $clover_ids = $payments->pluck('clover_payment_id')
                    ->filter()->unique()->values()->all();

                $clover_by_transaction[$txId] = [
                    'amount_cents'       => $amount,
                    'tip_cents'          => $tip,
                    'tax_cents'          => $tax,
                    'total_cents'        => $amount + $tip,
                    'cards'              => $cards,
                    'clover_payment_ids' => $clover_ids,
                ];
            }

            // Clover charges that didn't pair to ANY ERP sale in the window —
            // charges visible on the terminal (the customer paid) with no
            // corresponding ring-up. The most concerning kind of reconcile
            // gap: real money came in, but inventory wasn't decremented and
            // the Z-out won't reflect it.
            $unclaimed_clover_payments = $cpRows->reject(function ($cp, $key) use ($claimedCpKeys) {
                return isset($claimedCpKeys[$key]);
            });

            // Sarah 2026-05-13 #2: pre-day-filter copy used by the
            // cross-day probable-pair detector below. When a cashier
            // rings a card on Clover and forgets the ERP entry until
            // the next morning, the Clover orphan is on yesterday's
            // page but the ERP-only sale is on today's. Both pages
            // need to see the other side's orphan to surface the
            // pairing — the day-filtered list further down hides them.
            $unclaimed_clover_payments_all = $unclaimed_clover_payments->values();

            // Sarah 2026-05-13: diagnostic — Clover's API sometimes returns
            // multiple payment records for one logical sale (auth + capture,
            // tip-adjustment, void-on-original, etc.), each with a unique
            // clover_payment_id. When that happens, ONE of them pairs to the
            // ERP ring (1-to-1 match) and the OTHER falls out as a "Clover
            // only" orphan even though it's the same money. Build a lookup
            // of paired-Clover order_ids so the orphan card can flag "this
            // shares clover_order_id with #INVOICE — likely sync duplicate".
            $paired_order_id_to_tx = [];
            foreach ($matchedCpByTx as $txId => $payments) {
                foreach ($payments as $p) {
                    $oid = $p->clover_order_id ?? null;
                    if (!empty($oid)) {
                        $paired_order_id_to_tx[$oid] = $txId;
                    }
                }
            }
            // Tag each orphan with a flag if its clover_order_id matches a
            // paired charge — surfaces the sync-duplicate pattern.
            $orphan_duplicate_of = [];
            foreach ($unclaimed_clover_payments as $cp) {
                $oid = $cp->clover_order_id ?? null;
                if (!empty($oid) && isset($paired_order_id_to_tx[$oid])) {
                    $orphan_duplicate_of[$cp->id] = $paired_order_id_to_tx[$oid];
                }
            }
            // Sarah 2026-05-12: when a store filter is active, only show
            // orphans tied to that store. Other-store orphans (and NULL-
            // location historical rows from the old top-level merchant
            // sync) belong on the all-locations view, not Hollywood's.
            if ($location_id) {
                $unclaimed_clover_payments = $unclaimed_clover_payments->filter(function ($cp) use ($location_id) {
                    return (int) ($cp->location_id ?? 0) === (int) $location_id;
                });
            }
            // Sarah 2026-05-12: orphan list MUST be filtered to charges
            // whose actual LA-day equals the viewed date. cpRows above
            // is intentionally fetched at sales-window ±1 day (to catch
            // overnight batch-settlement pairing). Without this filter,
            // yesterday's unpaired Clover charges leak into today's
            // "Clover-only" list, exploding the orphan count for no
            // reason. Use createdTime when available (canonical UTC) so
            // mis-stored paid_at TZ can't confuse the day boundary.
            // Use the current filter window (single day in day mode, full
            // month in month mode) so orphan filtering doesn't truncate
            // when the user is reviewing a longer range.
            $dayStartTs = \Carbon\Carbon::parse($start_date, $tz)->startOfDay()->getTimestamp();
            $dayEndTs   = \Carbon\Carbon::parse($end_date,   $tz)->endOfDay()->getTimestamp();
            $unclaimed_clover_payments = $unclaimed_clover_payments->filter(function ($cp) use ($dayStartTs, $dayEndTs) {
                try {
                    $ts = self::parseCloverPaidAtLa($cp)->getTimestamp();
                    return $ts >= $dayStartTs && $ts <= $dayEndTs;
                } catch (\Throwable $e) {
                    return false;
                }
            });
            $unclaimed_clover_payments = $unclaimed_clover_payments->values();
        }

        // Per-orphan diagnostic: for each unclaimed Clover charge, find ERP
        // sales within ±1 hour at any amount (Sarah 2026-05-09: anything
        // beyond an hour is just a different sale that happens to share an
        // amount — useless noise). Within that 1-hour window, sort by
        // closest amount delta, then time. If nothing within the window,
        // the orphan is a genuine missing ring-up.
        $orphan_near_matches = [];
        if (isset($matchSales) && $unclaimed_clover_payments->isNotEmpty()) {
            $toCentsDiag = function ($x) { return (int) round(((float) $x) * 100); };
            foreach ($unclaimed_clover_payments as $cp) {
                $cpCents = $toCentsDiag($cp->amount);
                // LA-correct epoch — see TZ note above on the matcher.
                $cpTs    = self::parseCloverPaidAtLa($cp)->getTimestamp();
                $cpLoc   = $cp->location_id !== null ? (int) $cp->location_id : null;
                $rows = [];
                foreach ($matchSales as $sale) {
                    if (isset($claimedSaleIds[$sale->id])) continue; // unmatched only
                    $erTs = strtotime((string) $sale->transaction_date);
                    $timeDelta = abs($erTs - $cpTs);
                    $erCents = $toCentsDiag($sale->final_total);
                    $amtDelta = abs($erCents - $cpCents);
                    $erLoc = $sale->location_id !== null ? (int) $sale->location_id : null;
                    // ±1 hour by default. Late-entry catch-up: a cashier
                    // who rung a card on Clover but forgot the ERP at
                    // the time will key it in hours or days later. Allow
                    // the window to stretch up to ±7 days when the
                    // amount is within ±50¢ at the same store — handles
                    // the case where the ERP entry is missing tax
                    // (Henry, 2026-05-13).
                    $sameStore = ($cpLoc === null || $erLoc === null || $cpLoc === $erLoc);
                    $isLateCandidate = $sameStore && $amtDelta <= 50 && $timeDelta <= 7 * 86400;
                    if ($timeDelta > 3600 && !$isLateCandidate) continue;
                    $why = [];
                    if ($amtDelta > 5) $why[] = '$' . number_format($amtDelta / 100, 2) . ' off';
                    if ($cpLoc !== null && $erLoc !== null && $cpLoc !== $erLoc) $why[] = 'wrong store';
                    if ($timeDelta > 3600) {
                        $why[] = $timeDelta >= 86400
                            ? 'late entry · ' . round($timeDelta / 86400, 1) . 'd later'
                            : 'late entry · ' . round($timeDelta / 3600, 1) . 'h later';
                    }
                    $rows[] = [
                        'tx_id'       => $sale->id,
                        'invoice_no'  => $sale->invoice_no,
                        'amount'      => round((float) $sale->final_total, 2),
                        'ts'          => (string) $sale->transaction_date,
                        'loc_id'      => $erLoc,
                        'amt_delta'   => $amtDelta,
                        'time_delta'  => $timeDelta,
                        'why'         => $why ? implode(' · ', $why) : 'WOULD MATCH',
                    ];
                }
                usort($rows, function ($a, $b) {
                    return $a['amt_delta'] <=> $b['amt_delta']
                        ?: $a['time_delta'] <=> $b['time_delta'];
                });
                $orphan_near_matches[$cp->clover_payment_id] = array_slice($rows, 0, 3);
            }
        }
        // Suppress the orphan list when this is a per-cashier deep-link
        // (Sarah 2026-05-05): the orphans aren't tied to any cashier, so
        // showing them inside a Manolo-filtered view leaks Henry's swipes
        // into Manolo's feed.
        if ($hide_orphans) {
            $unclaimed_clover_payments = collect();
        }

        // Sarah 2026-05-13: cross-store probable-pair detector. For every
        // ERP-only sale (no Clover match), scan ALL unmatched Clover
        // charges across stores for ones within ±$3 and ±60 min and
        // surface them inline as "probable pair: this Clover orphan IS
        // likely your match, just at the wrong store / wrong amount by
        // X". Answers Sarah's "do any of those 5+5 match?" directly.
        $erp_only_pair_candidates = [];
        // Use the pre-day-filter unclaimed list so a today-rung ERP
        // sale can surface yesterday's Clover orphan as a candidate.
        $crossDayPool = $unclaimed_clover_payments_all ?? $unclaimed_clover_payments;
        if (isset($matchSales) && $crossDayPool->isNotEmpty()) {
            $toCentsCand = function ($x) { return (int) round(((float) $x) * 100); };
            foreach ($sales as $sale) {
                // Only ERP-only sales — those that didn't pair.
                if (isset($clover_by_transaction[$sale->id])) continue;
                $erTs = strtotime((string) $sale->transaction_date);
                $erCents = $toCentsCand($sale->final_total);
                $erLoc = (int) $sale->location_id;
                $cands = [];
                foreach ($crossDayPool as $cp) {
                    $cpCents = $toCentsCand($cp->amount);
                    if (abs($cpCents - $erCents) > 300) continue; // ±$3
                    try {
                        $cpTs = self::parseCloverPaidAtLa($cp)->getTimestamp();
                    } catch (\Throwable $e) {
                        continue;
                    }
                    $timeDelta = abs($cpTs - $erTs);
                    $cpLoc = $cp->location_id !== null ? (int) $cp->location_id : null;
                    // ±1hr default; allow ±7d when amount is within ±50¢
                    // and same store — covers Henry-style late catch-up
                    // entries (Clover rung on day N, ERP keyed on N+1).
                    $sameStore = ($cpLoc === null || $cpLoc === $erLoc);
                    $isLateCandidate = $sameStore && abs($cpCents - $erCents) <= 50 && $timeDelta <= 7 * 86400;
                    if ($timeDelta > 3600 && !$isLateCandidate) continue;
                    $why = [];
                    if (abs($cpCents - $erCents) > 0) {
                        $why[] = '$' . number_format(abs($cpCents - $erCents) / 100, 2) . ' off';
                    }
                    if ($cpLoc !== null && $cpLoc !== $erLoc) {
                        $why[] = 'wrong store (' . ($business_locations[$cpLoc] ?? ('loc ' . $cpLoc)) . ')';
                    }
                    if ($timeDelta > 3600) {
                        $why[] = $timeDelta >= 86400
                            ? 'late entry · ' . round($timeDelta / 86400, 1) . 'd later'
                            : 'late entry · ' . round($timeDelta / 3600, 1) . 'h later';
                    }
                    $cands[] = [
                        'cp_id'      => $cp->clover_payment_id,
                        'cp_db_id'   => $cp->id,  // DB primary key, used by manual-match POST
                        'amount'     => round((float) $cp->amount, 2),
                        'ts'         => $cpTs,
                        'loc_id'     => $cpLoc,
                        'amt_delta'  => abs($cpCents - $erCents),
                        'time_delta' => $timeDelta,
                        'why'        => empty($why) ? 'LIKELY MATCH' : implode(' · ', $why),
                    ];
                }
                if (!empty($cands)) {
                    usort($cands, function ($a, $b) {
                        return $a['amt_delta'] <=> $b['amt_delta']
                            ?: $a['time_delta'] <=> $b['time_delta'];
                    });
                    $erp_only_pair_candidates[$sale->id] = array_slice($cands, 0, 3);
                }
            }
        }

        // Sarah 2026-05-12: grace period. Cashiers often run the card on
        // Clover FIRST and ring the ERP sale a minute or two later —
        // especially during a rush. A Clover charge that lands and gets
        // flagged "orphan" 30 seconds later is just slow data entry, not
        // a real reconcile gap. Hold orphans dated within the last 10 min
        // out of the alarm count and tag them "pending" in the feed; they
        // promote to real orphans automatically if no ERP ring lands by
        // then. Only applied when viewing today (past-day pending makes
        // no sense — the day is over, anything still unmatched is real).
        $GRACE_MINUTES = 10;
        $pending_clover_payments = collect();
        if ($is_today && $unclaimed_clover_payments->isNotEmpty()) {
            $graceCutoff = \Carbon\Carbon::now($tz)->subMinutes($GRACE_MINUTES);
            [$pending_clover_payments, $unclaimed_clover_payments] = $unclaimed_clover_payments
                ->partition(function ($cp) use ($graceCutoff) {
                    try {
                        return self::parseCloverPaidAtLa($cp)->gt($graceCutoff);
                    } catch (\Throwable $e) {
                        return false;
                    }
                });
            $unclaimed_clover_payments = $unclaimed_clover_payments->values();
            $pending_clover_payments = $pending_clover_payments->values();
        }

        // Orphan Clover → ERP user: prefer activity_log pos_duty=cashier at
        // this store before the charge; else login heuristic (Sarah 2026-05).
        [$cashier_for_orphan, $cashierNameById] = $this->inferOrphanCloverCashierMaps(
            (int) $business_id,
            $unclaimed_clover_payments
        );

        // Debug mode: ?debug_clover=1 — show why unmatched ERP sales didn't
        // pair, AND list the unclaimed Clover payments (the other half of
        // the reconciliation gap). Most useful for spot-checking whether
        // a "no Clover" sale was actually cash or a sync miss.
        $clover_debug = null;
        if ($request->get('debug_clover') && $sales->isNotEmpty()) {
            $matchedTxIds = array_keys($clover_by_transaction);
            $matchedCpIds = [];
            foreach ($matchedCpByTx as $payments) {
                foreach ($payments as $p) { $matchedCpIds[$p->id] = true; }
            }

            $unclaimedSales = [];
            foreach ($sales as $sale) {
                if (in_array($sale->id, $matchedTxIds)) continue;
                $erAmt = round((float) $sale->final_total, 2);
                $erCents = $toCents($sale->final_total);
                $erLoc = $sale->location_id;

                // Show same-amount-or-close candidates from the entire
                // window (no date filter), annotated with reasons they
                // didn't match. Cent-based comparison so we agree with
                // the matcher exactly — no float-precision drift.
                $candidates = [];
                foreach ($cpRows as $cp) {
                    $cpCents = $toCents($cp->amount);
                    $cpAmt = round((float) $cp->amount, 2);
                    $amountMatch = abs($cpCents - $erCents) <= 1;
                    $why = [];
                    if (!$amountMatch) $why[] = 'amount Δ$' . number_format(abs($cpCents - $erCents) / 100, 2);
                    if ($cp->location_id !== null && (int) $cp->location_id !== (int) $erLoc) {
                        $why[] = 'wrong store (loc ' . $cp->location_id . ')';
                    }
                    if (isset($matchedCpIds[$cp->id])) $why[] = 'already claimed';
                    $candidates[] = [
                        'amount' => $cpAmt,
                        'paid_at' => self::formatCloverPaidAt($cp),
                        'card' => trim(($cp->card_type ?? '') . ' ' . ($cp->card_last4 ? '••' . $cp->card_last4 : '')),
                        'loc_id' => $cp->location_id,
                        'why' => $why ? implode(', ', $why) : 'WOULD MATCH',
                        'amount_match' => $amountMatch ? 1 : 0,
                        '_cents' => $cpCents,
                    ];
                }
                usort($candidates, function ($a, $b) use ($erCents) {
                    if ($b['amount_match'] !== $a['amount_match']) return $b['amount_match'] - $a['amount_match'];
                    return abs($a['_cents'] - $erCents) <=> abs($b['_cents'] - $erCents);
                });

                $unclaimedSales[] = [
                    'tx_id' => $sale->id,
                    'invoice_no' => $sale->invoice_no,
                    'amount' => $erAmt,
                    'ts' => (string) $sale->transaction_date,
                    'loc_id' => $erLoc,
                    'closest_clover' => array_slice($candidates, 0, 3),
                ];
            }

            // Show the unclaimed Clover payments — these are charges that
            // happened on Clover but don't pair to any visible ERP sale.
            // Useful for spotting "Clover charged but no ERP sale exists".
            $unclaimedCloverList = [];
            foreach ($cpRows as $cp) {
                if (isset($matchedCpIds[$cp->id])) continue;
                $unclaimedCloverList[] = [
                    'amount' => round((float) $cp->amount, 2),
                    'paid_at' => self::formatCloverPaidAt($cp),
                    'loc_id' => $cp->location_id,
                    'card' => trim(($cp->card_type ?? '') . ' ' . ($cp->card_last4 ? '••' . $cp->card_last4 : '')),
                ];
            }
            // Newest-first so today's data shows up first.
            usort($unclaimedCloverList, fn($a, $b) => strcmp($b['paid_at'], $a['paid_at']));

            $clover_debug = [
                'sale_count'           => $sales->count(),
                'clover_payment_count' => $cpRows->count(),
                'matched_tx_count'     => count($clover_by_transaction),
                'clover_window_min'    => (string) $cpRows->min('paid_at'),
                'clover_window_max'    => (string) $cpRows->max('paid_at'),
                'unclaimed_sales'      => array_slice($unclaimedSales, 0, 10),
                'unclaimed_clover'     => array_slice($unclaimedCloverList, 0, 20),
            ];
        }

        // Pre-filter discrepancy counts (across the wider pool we just scanned)
        // so the UI can show a "5 mismatches · 12 ERP-only · 3 Clover-only"
        // summary regardless of which filter the user has on. Always computed
        // in cents.
        // Sarah 2026-07-03: a paired Clover swipe within 15¢ of the ERP
        // total counts as reconciled — bag fees + tax rounding routinely
        // drift a few cents and shouldn't nag. Only gaps OVER 15¢ tag as
        // a real "mismatch". (Was >5¢.)
        $mismatchToleranceCents = 15;
        $toCentsSummary = function ($x) { return (int) round(((float) $x) * 100); };
        // Store-credit-adjusted Clover expectation per visible sale: compare
        // Clover against (final_total − store credit), the amount that actually
        // hit the card. Without this, a store-credit sale that now pairs
        // correctly would flip to a false "mismatch". (Mica, 2026-06-30.)
        $advCentsView = self::advanceCentsByTx($sales->pluck('id')->all());
        $clover_expected_cents = [];
        foreach ($sales as $sale) {
            $clover_expected_cents[$sale->id] = max(0, $toCentsSummary($sale->final_total) - (int) ($advCentsView[(int) $sale->id] ?? 0));
        }

        // Sarah 2026-07-02: nivessa.com web orders that Nick rings into POS to
        // decrement inventory. They're paid online (Stripe on the website),
        // never on the Clover terminal — so the absence of a Clover pair is
        // EXPECTED, not a missed cashier entry. Left unflagged they show as
        // "⚠ MISSING / not in Clover" and throw off the reconciliation.
        // Detect by the explicit 'web' channel tag, the "Website Customer"
        // contact, or a "Website order …" note, and exclude from the
        // no_clover / mismatch counts + render them as "paid online".
        // Sarah 2026-07-06: Discogs / eBay orders that Nick rings into POS are
        // finalized off-register (tender 'other', the deliberate off-drawer
        // bucket) and paid on the marketplace, never on the Clover terminal -
        // just like a nivessa.com web order. Left unflagged they render as
        // "MISSING / not in Clover". Detect them by the off-register channel
        // (discogs/ebay), a "Web order ..." note, OR a sale whose only tender
        // is 'other' (Clover only ever holds card swipes, so a pure-'other'
        // ring can never have a Clover pair). Reason tags the label below:
        // 'web' -> "website - paid online", 'offreg' -> "off-register".
        $web_paid_ids = [];
        $web_paid_reason = [];
        foreach ($sales as $sale) {
            $chan  = strtolower(trim((string) ($sale->channel ?? '')));
            $cname = strtolower(trim((string) optional($sale->contact)->name));
            $note  = strtolower(trim((string) ($sale->staff_note ?? $sale->additional_notes ?? '')));
            $methods = $sale->payment_lines->pluck('method')->filter()->unique()->values();
            $allOther = $methods->isNotEmpty() && $methods->reject(fn($m) => $m === 'other')->isEmpty();

            $isWeb = $chan === 'web'
                || $cname === 'website customer'
                || strpos($note, 'website order') === 0;
            $isOffreg = in_array($chan, ['discogs', 'ebay', 'prepaid_pickup'], true)
                || strpos($note, 'web order') === 0
                || strpos($note, 'discogs order') === 0
                || strpos($note, 'ebay order') === 0
                || $allOther;

            // Paid by Zelle / Venmo (alone or with store credit): the money is in
            // our Zelle/Venmo account, so there is no Clover charge to find.
            $isP2p = $methods->intersect(['custom_pay_3', 'custom_pay_4'])->isNotEmpty()
                && $methods->diff(['custom_pay_3', 'custom_pay_4', 'advance', 'other'])->isEmpty();

            if ($isWeb || $isOffreg || $isP2p) {
                $web_paid_ids[$sale->id] = true;
                $web_paid_reason[$sale->id] = $isWeb ? 'web' : ($isP2p ? 'p2p' : 'offreg');
            }
        }
        // A paired Clover swipe reconciles if the expected (card) amount is
        // within tolerance of EITHER its gross OR its net-of-tax value — HW is
        // pre-tax (net), Pico is gross. Shared with the filter + view below.
        $cloverGapCents = function ($info, $expectedCents) {
            $gross = (int) ($info['amount_cents'] ?? 0);
            $net   = $gross - (int) ($info['tax_cents'] ?? 0);
            return min(abs($gross - $expectedCents), abs($net - $expectedCents));
        };
        // Rows Sarah has hand-acknowledged as reconciled — excluded from the
        // discrepancy counts + filter below so they stop nagging. (JSON
        // sidecar; toggled from the feed via cloverMarkReconciled.)
        $clover_reconciled = self::loadCloverReconciled((int) $business_id);

        $mismatch_count = 0;
        $no_clover_count = 0;
        foreach ($sales as $sale) {
            if (isset($clover_reconciled[$sale->id])) continue;
            // Web orders are paid online, never on Clover — not a gap.
            if (isset($web_paid_ids[$sale->id])) continue;
            $info = $clover_by_transaction[$sale->id] ?? null;
            $expectedCents = $clover_expected_cents[$sale->id] ?? $toCentsSummary($sale->final_total);
            if ($info === null) {
                // Fully covered by store credit → nothing was due on Clover,
                // so the absence of a Clover entry is expected, not a gap.
                if ($expectedCents > 0) {
                    $no_clover_count++;
                }
            } elseif ($cloverGapCents($info, $expectedCents) > $mismatchToleranceCents) {
                $mismatch_count++;
            }
        }
        $no_erp_count = $unclaimed_clover_payments->count();
        // Sarah 2026-05-12: break orphans down by location-id presence so
        // the UI can show "X null-loc · Y at <store>" — null-loc orphans
        // are historical rows from the old top-level merchant sync that
        // can be backfilled, while real-store orphans are reconcile gaps.
        $orphan_by_loc = [];
        $orphan_null_loc = 0;
        // Sarah 2026-05-13: also bucket by refund-vs-sale and by result so
        // the monthly review can see how many of the orphan count is
        // actually noise (refunds match sell_returns not sells; non-SUCCESS
        // rows are voids/test charges) vs genuine missed cashier entries.
        $orphan_refund_count = 0;
        $orphan_voided_count = 0;
        $orphan_real_count = 0;
        foreach ($unclaimed_clover_payments as $cp) {
            if ($cp->location_id === null || (int) $cp->location_id === 0) {
                $orphan_null_loc++;
            } else {
                $lid = (int) $cp->location_id;
                $orphan_by_loc[$lid] = ($orphan_by_loc[$lid] ?? 0) + 1;
            }
            $amt = (float) ($cp->amount ?? 0);
            $res = (string) ($cp->result ?? '');
            if ($amt < 0) {
                $orphan_refund_count++;
            } elseif ($res !== '' && $res !== 'SUCCESS' && $res !== 'APPROVED') {
                $orphan_voided_count++;
            } else {
                $orphan_real_count++;
            }
        }
        $scanned_count = $sales->count();

        // Sarah 2026-05-13: "is it the sync or the matcher?" diagnostic.
        // For each orphan Clover charge, look for an unmatched ERP sale at
        // the same store within ±$2 amount and ±60min time. A high count
        // here means the matcher's ±$0.20/±12h thresholds are dropping
        // legitimate pairs (matcher problem); a low count means the
        // orphans really have no ERP counterpart (sync or workflow).
        // Also detect (amount, paid_at minute, card_last4) clusters — those
        // are the signature of true sync-side duplicates.
        $orphan_nearmatch_count = 0;
        $orphan_dup_cluster_count = 0;
        $orphan_dup_cluster_rows = 0;
        if ($is_month_mode && $unclaimed_clover_payments->isNotEmpty()) {
            $erpOnlyRows = [];
            foreach ($sales as $sale) {
                if (isset($clover_by_transaction[$sale->id])) continue;
                $erpOnlyRows[] = [
                    'cents' => (int) round((float) $sale->final_total * 100),
                    'loc'   => (int) ($sale->location_id ?? 0),
                    'ts'    => @strtotime((string) $sale->transaction_date) ?: 0,
                ];
            }
            $clusterMap = [];
            foreach ($unclaimed_clover_payments as $cp) {
                $cpCents = (int) round((float) ($cp->amount ?? 0) * 100);
                $cpLoc = (int) ($cp->location_id ?? 0);
                $cpTs = 0;
                $cpMinute = 'unknown';
                try {
                    $laTs = self::parseCloverPaidAtLa($cp);
                    $cpTs = $laTs->getTimestamp();
                    $cpMinute = $laTs->format('Y-m-d H:i');
                } catch (\Throwable $e) { /* skip */ }
                foreach ($erpOnlyRows as $e) {
                    if ($e['loc'] !== $cpLoc) continue;
                    if (abs($e['cents'] - $cpCents) > 200) continue;
                    if ($cpTs && abs($e['ts'] - $cpTs) > 3600) continue;
                    $orphan_nearmatch_count++;
                    break;
                }
                $clusterKey = $cpCents . '|' . $cpMinute . '|' . ((string) ($cp->card_last4 ?? ''));
                $clusterMap[$clusterKey] = ($clusterMap[$clusterKey] ?? 0) + 1;
            }
            foreach ($clusterMap as $key => $n) {
                if ($n >= 2) {
                    $orphan_dup_cluster_count++;
                    $orphan_dup_cluster_rows += $n;
                }
            }
        }

        // Website orders picked up and paid on Clover, by store - taken
        // before any discrepancy filter trims $sales (see banner below).
        $web_pickup_cents_by_loc = [];
        foreach ($sales as $wSale) {
            if (!isset($web_paid_ids[$wSale->id]) || !isset($clover_by_transaction[$wSale->id])) continue;
            $wLoc = (int) ($wSale->location_id ?? 0);
            $web_pickup_cents_by_loc[$wLoc] = ($web_pickup_cents_by_loc[$wLoc] ?? ['cents' => 0, 'n' => 0]);
            $web_pickup_cents_by_loc[$wLoc]['cents'] += (int) ($clover_by_transaction[$wSale->id]['amount_cents'] ?? 0);
            $web_pickup_cents_by_loc[$wLoc]['n']++;
        }

        if ($discrepancy === 'no_erp') {
            // Special case: user wants ONLY orphan Clover charges. Hide all
            // ERP rows; the view will render the unclaimed Clover list.
            $sales = collect();
        } elseif ($discrepancy !== '') {
            $sales = $sales->filter(function ($sale) use ($clover_by_transaction, $discrepancy, $toCentsSummary, $clover_expected_cents, $cloverGapCents, $clover_reconciled, $web_paid_ids, $mismatchToleranceCents) {
                // Hand-acknowledged rows never appear under a discrepancy filter.
                if (isset($clover_reconciled[$sale->id])) return false;
                // Web orders are paid online, never on Clover — never a discrepancy.
                $isWeb = isset($web_paid_ids[$sale->id]);
                $info = $clover_by_transaction[$sale->id] ?? null;
                $expectedCents = $clover_expected_cents[$sale->id] ?? $toCentsSummary($sale->final_total);
                // Fully store-credit-covered sales have nothing due on Clover —
                // don't treat their (expected) absence as a no_clover gap.
                $isNoClover = !$isWeb && $info === null && $expectedCents > 0;
                $isMismatch = !$isWeb && $info !== null && $cloverGapCents($info, $expectedCents) > $mismatchToleranceCents;
                if ($discrepancy === 'mismatch')   return $isMismatch;
                if ($discrepancy === 'no_clover')  return $isNoClover;
                if ($discrepancy === 'any')        return $isMismatch || $isNoClover;
                return true;
            })->take($limit)->values();
        }

        // The view interleaves orphan Clover payments with ERP sales for
        // discrepancy '' / 'any' / 'no_erp' modes. 'mismatch' and 'no_clover'
        // are explicitly ERP-side filters, so suppress orphan Clover there.
        $show_clover_only = in_array($discrepancy, ['', 'any', 'no_erp'], true);

        // Day totals — split by store (Pico vs Hollywood) since aggregating
        // across them hides per-store gaps. Scoped to the chosen day
        // (`?date=YYYY-MM-DD`, defaulting to today) so prev/next-day nav
        // recomputes the banner against the selected day.
        $todayStr = $dateStr;

        // Sarah 2026-05-13: per-store totals are sourced from the shared
        // dayByStoreTotals() helper so the Clover EOD Reconciliation
        // report reuses the same numbers — "i want the recent feed to be
        // the source of truth". Helper handles the gross-vs-gross math,
        // Whatnot split, and TZ-correct Clover row pull for the date
        // range. See helper docblock for the ERP / Clover inclusion rules.
        $totals = self::dayByStoreTotals(
            (int) $business_id,
            $start_date,
            $end_date,
            !empty($location_id) ? (int) $location_id : null,
            $business_locations
        );
        $today_by_store = $totals['by_store'];
        // Website orders picked up and paid on Clover (Pico #31308, 9/27):
        // the helper leaves web orders out of ERP as "paid online", but the
        // Clover charge is in the Clover total - count it on the ERP side too
        // so a fully matched day shows no difference.
        foreach ($today_by_store as $wk => &$wS) {
            $adj = $web_pickup_cents_by_loc[(int) ($wS['location_id'] ?? 0)] ?? null;
            if (!$adj) continue;
            $wS['erp_net'] = round($wS['erp_net'] + $adj['cents'] / 100, 2);
            $wS['erp_count'] += $adj['n'];
            $dG = $wS['clover'] - $wS['erp_net'];
            $dN = ($wS['clover'] - ($wS['clover_tax'] ?? 0)) - $wS['erp_net'];
            $net = ($wS['clover_tax'] ?? 0) > 1.00 && abs($dN) < abs($dG) && abs($dG) >= 0.8 * ($wS['clover_tax'] ?? 0);
            $wS['diff'] = round($net ? $dN : $dG, 2);
            $wS['diff_basis'] = $net ? 'pre-tax' : 'gross';
            $wS['diff_gross'] = round($dG, 2);
            $wS['diff_pretax'] = round($dN, 2);
        }
        unset($wS);

        // Backwards-compat aggregates (kept for any old blade refs).
        $erp_today_total      = array_sum(array_column($today_by_store, 'erp_net'));
        $erp_today_count      = array_sum(array_column($today_by_store, 'erp_count'));
        $erp_today_card_total = $erp_today_total;
        $erp_today_cash_total = 0.0;
        $erp_today_other_total = 0.0;
        $clover_today_total = array_sum(array_column($today_by_store, 'clover'));
        $clover_today_count = array_sum(array_column($today_by_store, 'clover_count'));

        // TZ diagnostic — append ?tz_debug=1 when the today bucket is
        // mysteriously wide and we need to see how paid_at strings are
        // stored vs what config('app.timezone') reports.
        $tz_debug = null;
        if ($request->get('tz_debug')) {
            $appTz       = config('app.timezone') ?: 'America/Los_Angeles';
            $startLaDbg  = \Carbon\Carbon::parse($start_date, 'America/Los_Angeles')->startOfDay();
            $endLaDbg    = \Carbon\Carbon::parse($end_date,   'America/Los_Angeles')->endOfDay();
            $startInIst  = $startLaDbg->copy()->setTimezone(self::CLOVER_PAID_AT_STORED_TZ)->format('Y-m-d H:i:s');
            $endInIst    = $endLaDbg->copy()->setTimezone(self::CLOVER_PAID_AT_STORED_TZ)->format('Y-m-d H:i:s');
            $sampleRows = \DB::table('clover_payments')
                ->where('business_id', $business_id)
                ->orderByDesc('paid_at')
                ->limit(8)
                ->get(['paid_at', 'paid_on', 'amount', 'location_id', 'raw_payload']);
            $samples = [];
            foreach ($sampleRows as $sr) {
                $raw  = $sr->paid_at;
                $createdMs = null;
                if ($sr->raw_payload) {
                    $j = json_decode($sr->raw_payload, true);
                    if (is_array($j) && isset($j['createdTime'])) {
                        $createdMs = (int) $j['createdTime'];
                    }
                }
                $samples[] = [
                    'paid_at_raw' => (string) $raw,
                    'paid_on_raw' => (string) $sr->paid_on,
                    'amount'      => $sr->amount,
                    'loc_id'      => $sr->location_id,
                    'createdMs'   => $createdMs,
                    'createdUtc'  => $createdMs ? \Carbon\Carbon::createFromTimestampMs($createdMs, 'UTC')->format('Y-m-d H:i:s') . ' UTC' : null,
                    'createdLa'   => $createdMs ? \Carbon\Carbon::createFromTimestampMs($createdMs, 'UTC')->setTimezone('America/Los_Angeles')->format('Y-m-d H:i:s') . ' LA' : null,
                    'parsedAsAppTz' => \Carbon\Carbon::parse((string) $raw, $appTz)->setTimezone('America/Los_Angeles')->format('Y-m-d H:i:s') . ' LA',
                ];
            }
            $tz_debug = [
                'app_tz'             => config('app.timezone'),
                'php_default_tz'     => date_default_timezone_get(),
                'now_la'             => \Carbon\Carbon::now('America/Los_Angeles')->format('Y-m-d H:i:s'),
                'now_in_app_tz'      => \Carbon\Carbon::now($appTz)->format('Y-m-d H:i:s'),
                'today_filter_start' => $startInIst,
                'today_filter_end'   => $endInIst,
                'today_bucket_count' => $clover_today_count,
                'samples'            => $samples,
            ];
        }

        // Sarah 2026-05-12: per-store grouping for the 2-column day-mode
        // layout. Each store's column shows its ERP sales (post-discrepancy
        // filter) plus its unclaimed Clover orphans, sorted oldest-first
        // (chronological top-to-bottom — easier to read down a day).
        $sales_by_store = [];
        $orphans_by_store = [];
        $pending_by_store = [];
        foreach ($business_locations as $lid => $lname) {
            $sales_by_store[$lid]   = collect();
            $orphans_by_store[$lid] = collect();
            $pending_by_store[$lid] = collect();
        }
        // Catch-all bucket for rows whose location_id doesn't map to a known
        // active location (e.g. closed stores, NULL-location Clover rows).
        $sales_by_store[0]   = $sales_by_store[0]   ?? collect();
        $orphans_by_store[0] = $orphans_by_store[0] ?? collect();
        $pending_by_store[0] = $pending_by_store[0] ?? collect();
        foreach ($sales as $sale) {
            $k = (int) ($sale->location_id ?? 0);
            if (!isset($sales_by_store[$k])) $sales_by_store[$k] = collect();
            $sales_by_store[$k]->push($sale);
        }
        foreach ($unclaimed_clover_payments as $cp) {
            $k = (int) ($cp->location_id ?? 0);
            if (!isset($orphans_by_store[$k])) $orphans_by_store[$k] = collect();
            $orphans_by_store[$k]->push($cp);
        }
        foreach ($pending_clover_payments as $cp) {
            $k = (int) ($cp->location_id ?? 0);
            if (!isset($pending_by_store[$k])) $pending_by_store[$k] = collect();
            $pending_by_store[$k]->push($cp);
        }
        // Per-store pending Clover totals — the view subtracts these from
        // the Diff before deciding whether to fire the "⚠ OFF BY" alarm.
        // Cashiers running the card before ringing the ERP sale shouldn't
        // trip a red banner for the 10-min grace window.
        $pending_amount_by_store = [];
        $pending_count_by_store = [];
        foreach ($pending_clover_payments as $cp) {
            $k = (int) ($cp->location_id ?? 0);
            $pending_amount_by_store[$k] = ($pending_amount_by_store[$k] ?? 0) + (float) $cp->amount;
            $pending_count_by_store[$k]  = ($pending_count_by_store[$k] ?? 0) + 1;
        }
        // Order matters for the view's left-to-right layout. Use the same
        // store ordering today_by_store uses (Pico-then-Hollywood when
        // they're the active stores, alphabetical otherwise, NULL bucket
        // last).
        $store_order = array_keys($today_by_store);
        foreach (array_keys($sales_by_store) as $k) {
            if (!in_array($k, $store_order, true)) $store_order[] = $k;
        }

        // Sarah 2026-05-14: pull saved reconciliation notes for the
        // visible rows so the view can render them inline next to
        // MISMATCH / NO-ERP / NO-CLOVER chips. Stored as JSON in
        // storage/app/clover-explanations/{business_id}.json — same
        // pattern as cloverManualMatch — so no migration is needed.
        // Most recent note wins per ("type:tx:cp") key.
        $clover_explanations = self::loadCloverExplanations($business_id);

        // Sarah 2026-05-13: per-cashier daily reconciliation cards. Was on
        // /reports/clover-eod-reconciliation; moved here so cash drawer +
        // card check + mark-reconciled live on the same screen Sarah's
        // already watching for live POS. Single-day only — month-mode
        // reviewers don't need the per-cashier sign-off flow.
        //
        // Wrapped in try/catch: this page is live POS-facing and a fault
        // in the reconciliation helpers must NOT break the feed itself.
        // (Sarah's POS stability rule — prefer soft warnings over hard
        // failures here.)
        // Sarah 2026-05-13: per-cashier reconciliation is admin-only
        // (Sarah / Jon / Fatteen) — same gate the old EOD report used so
        // cashiers don't see theft signals about themselves on the feed
        // they're working from.
        $employee_breakdown_by_day = [];
        $reconciliations = [];
        // Sarah 2026-07-03: the tender fix (cash↔card) is locked to Sarah /
        // Jon / Fatteen even among admins — it rewrites paid payment rows.
        $can_fix_payment_method = self::canFixPaymentMethod();
        // Reconciliation view (guide + per-cashier cards) = admins OR the named
        // reconcilers. Jon's account isn't flagged with the Admin# role, so the
        // is_admin check alone was hiding the whole section from him.
        $can_see_reconciliation = $this->businessUtil->is_admin(auth()->user()) || $can_fix_payment_method;
        if ($can_see_reconciliation && !$is_month_mode) {
            try {
                $card_methods = [
                    'clover', 'card', 'credit_card', 'credit_sale',
                    'custom_pay_1', 'custom_pay_2', // 3 = Zelle, 4 = Venmo: never on Clover
                    'custom_pay_5', 'custom_pay_6', 'custom_pay_7',
                ];
                // Auto-fallback to "all methods" when nothing in the day uses
                // a recognised card method (matches the EOD page's behaviour).
                $peek = \DB::table('transaction_payments as tp')
                    ->join('transactions as t', 'tp.transaction_id', '=', 't.id')
                    ->where('t.business_id', $business_id)
                    ->where('t.type', 'sell')
                    ->where('t.status', 'final')
                    ->whereDate('t.transaction_date', '>=', $start_date)
                    ->whereDate('t.transaction_date', '<=', $end_date)
                    ->when($location_id, fn($q) => $q->where('t.location_id', $location_id))
                    ->distinct()->pluck('tp.method')->map(fn($m) => (string) $m)->all();
                $used_all_methods = empty(array_intersect($peek, $card_methods)) && !empty($peek);

                $reports = app(\App\Http\Controllers\ReportController::class);
                $employee_breakdown_by_day = $reports->cloverEodEmployeeBreakdownRange(
                    $business_id, $start_date, $end_date, $location_id, $card_methods, $used_all_methods
                );
                $reconciliations = $reports->loadReconciliations($business_id, $start_date, $end_date);
            } catch (\Throwable $e) {
                \Log::warning('recent_feed: per-cashier reconciliation failed', ['err' => $e->getMessage()]);
                $employee_breakdown_by_day = [];
                $reconciliations = [];
            }
        }

        // Sarah 2026-05-13: surface registers that were left open. Manolo
        // opened with $1,028 this morning but never closed before Henry
        // opened on top — that means Manolo's closing cash + safe drop
        // were never recorded. We want the page to scream so a manager
        // can close the abandoned shift and reconcile. Stale =
        //   (a) opened before today LA — overnight carry, OR
        //   (b) another cashier has since opened on top at same location.
        //
        // Filter to CURRENT staff only (status=active AND allow_login=1).
        // Ex-employees with stale opens from months/years ago are noise —
        // nobody is going back to close those, and they were drowning out
        // the actually-actionable rows from today's cashiers.
        // Sarah 2026-05-13: sweep >12h abandoned shifts BEFORE we read
        // open registers, so anything that aged past the auto-close
        // threshold drops out of the banner naturally. System-only
        // close — no human-typed closing amount (theft surface).
        try {
            app(\App\Utils\CashRegisterUtil::class)
                ->autoCloseStaleOpenRegisters($business_id, 12);
        } catch (\Throwable $e) {
            \Log::warning('recent_feed: autoCloseStaleOpenRegisters failed: ' . $e->getMessage());
        }

        $stale_open_registers = [];
        try {
            $todayStartLa = \Carbon\Carbon::now($tz)->startOfDay();
            $openRegs = \App\CashRegister::where('business_id', $business_id)
                ->where('status', 'open')
                ->orderBy('id', 'desc')
                ->get();
            if ($openRegs->isNotEmpty()) {
                $uIds = $openRegs->pluck('user_id')->unique()->all();
                $uMap = User::whereIn('id', $uIds)
                    ->where('business_id', $business_id)
                    ->where('status', 'active')
                    ->where('allow_login', 1)
                    ->whereNull('deleted_at')
                    ->select('id', 'surname', 'first_name', 'last_name')
                    ->get()->keyBy('id');
                $locIds = $openRegs->pluck('location_id')->unique()->filter()->all();
                $locMap = !empty($locIds)
                    ? BusinessLocation::whereIn('id', $locIds)->pluck('name', 'id')
                    : collect();
                foreach ($openRegs as $r) {
                    // Skip ex-employees — current staff only.
                    if (!$uMap->has($r->user_id)) continue;
                    $created = \Carbon\Carbon::parse($r->created_at);
                    // Sarah 2026-05-13: only overnight carries warrant the
                    // banner. "Opened on top at same location" is normal at
                    // Nivessa (multiple cashiers all day) and the warning
                    // was just noise — drop that trigger entirely.
                    $isOvernight = $created->copy()->setTimezone($tz)->lt($todayStartLa);
                    if (!$isOvernight) continue;
                    $u = $uMap->get($r->user_id);
                    $name = trim(($u->surname ?? '') . ' ' . ($u->first_name ?? '') . ' ' . ($u->last_name ?? ''));
                    $name = preg_replace('/\s+/', ' ', $name) ?: ('User #' . $r->user_id);
                    $stale_open_registers[] = [
                        'id'             => $r->id,
                        'cashier'        => $name,
                        'location'       => $locMap[$r->location_id] ?? 'Unknown location',
                        'opened_at'      => $created->copy()->setTimezone($tz)->format('M j, g:i A'),
                        'reason'         => 'overnight',
                        'auto_close_at'  => $created->copy()->addHours(12)
                            ->setTimezone($tz)->format('M j, g:i A'),
                    ];
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('stale_open_registers detection failed: ' . $e->getMessage());
        }

        // Sarah 2026-05-13: also surface registers that were auto-closed
        // in the last 7 days WITHOUT a counted closing amount. The shift
        // ended but reconciliation is incomplete (we don't know what was
        // actually in the drawer). Lets Sarah catch up on missed counts
        // without re-opening the registers (which would be a theft risk).
        try {
            $cutoff7d = \Carbon\Carbon::now()->subDays(7)->format('Y-m-d H:i:s');
            $autoClosed = \App\CashRegister::where('business_id', $business_id)
                ->where('status', 'close')
                ->whereNotNull('closed_at')
                ->where('closed_at', '>=', $cutoff7d)
                ->whereNull('closing_amount')
                ->where('closing_note', 'like', '%Auto-closed by system%')
                ->orderBy('closed_at', 'desc')
                ->limit(20)
                ->get();
            if ($autoClosed->isNotEmpty()) {
                $aUserIds = $autoClosed->pluck('user_id')->unique()->all();
                $aUserMap = User::whereIn('id', $aUserIds)
                    ->select('id', 'surname', 'first_name', 'last_name')
                    ->get()->keyBy('id');
                $aLocIds = $autoClosed->pluck('location_id')->unique()->filter()->all();
                $aLocMap = !empty($aLocIds)
                    ? BusinessLocation::whereIn('id', $aLocIds)->pluck('name', 'id')
                    : collect();
                foreach ($autoClosed as $r) {
                    $u = $aUserMap->get($r->user_id);
                    $name = $u
                        ? trim(($u->surname ?? '') . ' ' . ($u->first_name ?? '') . ' ' . ($u->last_name ?? ''))
                        : ('User #' . $r->user_id);
                    $name = preg_replace('/\s+/', ' ', $name) ?: ('User #' . $r->user_id);
                    $stale_open_registers[] = [
                        'id'             => $r->id,
                        'cashier'        => $name,
                        'location'       => $aLocMap[$r->location_id] ?? 'Unknown location',
                        'opened_at'      => \Carbon\Carbon::parse($r->created_at)
                            ->setTimezone($tz)->format('M j, g:i A'),
                        'closed_at'      => \Carbon\Carbon::parse($r->closed_at)
                            ->setTimezone($tz)->format('M j, g:i A'),
                        'reason'         => 'auto_closed',
                        'auto_close_at'  => null,
                    ];
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('auto_closed detection failed: ' . $e->getMessage());
        }

        return view('sale_pos.recent_feed')->with(compact('sales', 'business_locations', 'employees', 'limit', 'location_id', 'created_by', 'discrepancy', 'mismatch_count', 'no_clover_count', 'no_erp_count', 'clover_expected_cents', 'web_paid_ids', 'web_paid_reason', 'orphan_by_loc', 'orphan_null_loc', 'orphan_refund_count', 'orphan_voided_count', 'orphan_real_count', 'orphan_nearmatch_count', 'orphan_dup_cluster_count', 'orphan_dup_cluster_rows', 'scanned_count', 'clover_by_transaction', 'unclaimed_clover_payments', 'pending_clover_payments', 'show_clover_only', 'cashier_for_orphan', 'cashierNameById', 'clover_debug', 'orphan_near_matches', 'erp_today_total', 'erp_today_count', 'erp_today_card_total', 'erp_today_cash_total', 'erp_today_other_total', 'clover_today_total', 'clover_today_count', 'today_by_store', 'tz_debug', 'dateStr', 'day_label', 'prev_date', 'next_date', 'is_today', 'allow_next', 'dayMode', 'is_month_mode', 'month_label', 'prev_month', 'next_month', 'allow_next_month', 'monthStr', 'sales_by_store', 'orphans_by_store', 'pending_by_store', 'pending_amount_by_store', 'pending_count_by_store', 'store_order', 'orphan_duplicate_of', 'erp_only_pair_candidates', 'clover_explanations', 'employee_breakdown_by_day', 'reconciliations', 'stale_open_registers', 'clover_reconciled', 'can_see_reconciliation', 'can_fix_payment_method'));
    }

    /**
     * Lightweight JSON feed of the last ~30 minutes of rung-up line items
     * at a location. Used by /pos/create to surface a "recently rung up"
     * panel and to flag duplicate entries (e.g. cashier rings the same
     * record twice because they didn't see it was already sold).
     *
     * Wrapped in try/catch and returns an empty list on any failure — the
     * POS sell flow must never break because this side-channel is degraded.
     */

    /**
     * Sarah 2026-05-13: live Clover-API diagnostic. For a given date +
     * location + amount, query (a) our local clover_payments DB and
     * (b) the Clover API live, and show the union side-by-side. Lets
     * Sarah verify whether an "ERP-only" sale that should have had a
     * Clover entry actually does have one Clover-side that our sync
     * missed, or whether the cashier truly never entered it.
     *
     * Params (?date=YYYY-MM-DD&location_id=N&amount=58.17[&window=60])
     *   date       — LA-day to search (default today)
     *   location_id — ERP location (1=Pico, 2=Hollywood, etc.; required)
     *   amount     — dollar amount (e.g. 58.17); matched ±$3
     *   window     — minutes around the day to scan (default whole day)
     */
    public function cloverLiveCheck(Request $request)
    {
        if (!auth()->user()->can('sell.view') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $request->session()->get('user.business_id');
        $tz = 'America/Los_Angeles';

        $date = $request->get('date');
        if (!$date || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = \Carbon\Carbon::now($tz)->format('Y-m-d');
        }
        $locationId = (int) $request->get('location_id', 0);
        $amountStr = (string) $request->get('amount', '');
        $amount = is_numeric($amountStr) ? (float) $amountStr : null;
        $tolDollars = 3.0;

        $business_locations = BusinessLocation::forDropdown($business_id, false);
        $locName = $locationId && isset($business_locations[$locationId])
            ? $business_locations[$locationId]
            : ('loc ' . $locationId);

        // (a) Our DB — match by amount within ±$3 on the requested date.
        $dbRows = [];
        if ($amount !== null) {
            $minAmt = $amount - $tolDollars;
            $maxAmt = $amount + $tolDollars;
            $startLa = \Carbon\Carbon::parse($date, $tz)->startOfDay();
            $endLa   = \Carbon\Carbon::parse($date, $tz)->endOfDay();
            $startIst = $startLa->copy()->setTimezone(self::CLOVER_PAID_AT_STORED_TZ)->format('Y-m-d H:i:s');
            $endIst   = $endLa->copy()->setTimezone(self::CLOVER_PAID_AT_STORED_TZ)->format('Y-m-d H:i:s');
            $rows = \App\CloverPayment::where('business_id', $business_id)
                ->whereBetween('amount', [$minAmt, $maxAmt])
                ->where(function ($q) use ($startIst, $endIst, $startLa, $endLa) {
                    $q->whereBetween('paid_at', [$startIst, $endIst])
                      ->orWhereBetween('paid_at', [$startLa->format('Y-m-d H:i:s'), $endLa->format('Y-m-d H:i:s')]);
                })
                ->when($locationId, fn($q) => $q->where(function ($q) use ($locationId) {
                    $q->where('location_id', $locationId)->orWhereNull('location_id');
                }))
                ->orderBy('paid_at')
                ->get();
            foreach ($rows as $r) {
                $la = self::parseCloverPaidAtLa($r);
                if (!$la->between($startLa, $endLa)) continue;
                $dbRows[] = [
                    'clover_payment_id' => $r->clover_payment_id,
                    'amount'    => round((float) $r->amount, 2),
                    'paid_at'   => $la->format('Y-m-d H:i:s') . ' LA',
                    'location'  => $r->location_id ? ($business_locations[$r->location_id] ?? ('loc ' . $r->location_id)) : '— (null)',
                    'result'    => $r->result,
                    'card'      => trim(($r->card_type ?? '') . ' ' . ($r->card_last4 ? '••' . $r->card_last4 : '')),
                    'employee'  => $r->employee_name,
                    'order_id'  => $r->clover_order_id,
                ];
            }
        }

        // (b) Live Clover API for the day. Pulls every payment that day,
        // filter PHP-side by amount range.
        $liveRows = [];
        $liveError = null;
        $liveScopesQueried = [];
        try {
            $clover = new \App\Services\CloverService($business_id);
            if (!$clover->isConfigured()) {
                $liveError = 'Clover API not configured.';
            } else {
                $scopes = $clover->getConfiguredScopes();
                if ($locationId && in_array($locationId, $scopes, true)) {
                    $scopes = [$locationId]; // narrow to requested store's scope if configured per-location
                }
                foreach ($scopes as $scopeLocId) {
                    $scoped = new \App\Services\CloverService($business_id);
                    if ($scopeLocId !== null) $scoped->forLocation($scopeLocId);
                    $liveScopesQueried[] = $scopeLocId === null ? '(top-level)' : ($business_locations[$scopeLocId] ?? ('loc ' . $scopeLocId));
                    $result = $scoped->getPayments($date, $date);
                    if (empty($result['success'])) {
                        $liveError = ($liveError ? $liveError . ' / ' : '') . ($result['msg'] ?? 'unknown error');
                        continue;
                    }
                    foreach ($result['payments'] ?? [] as $p) {
                        $pAmt = ((int) ($p['amount'] ?? 0)) / 100;
                        if ($amount !== null && abs($pAmt - $amount) > $tolDollars) continue;
                        $createdMs = $p['createdTime'] ?? 0;
                        $createdLa = $createdMs
                            ? \Carbon\Carbon::createFromTimestampMs($createdMs, 'UTC')->setTimezone($tz)->format('Y-m-d H:i:s') . ' LA'
                            : '(no createdTime)';
                        $card = trim(($p['cardTransaction']['cardType'] ?? '') . ' ' . (isset($p['cardTransaction']['last4']) ? '••' . $p['cardTransaction']['last4'] : ''));
                        $emp = $p['employee']['name'] ?? ($p['employee']['nickname'] ?? null);
                        $liveRows[] = [
                            'clover_payment_id' => $p['id'] ?? null,
                            'amount'    => $pAmt,
                            'paid_at'   => $createdLa,
                            'scope'     => $scopeLocId === null ? '(top-level)' : ($business_locations[$scopeLocId] ?? ('loc ' . $scopeLocId)),
                            'result'    => $p['result'] ?? null,
                            'voided'    => !empty($p['voided']),
                            'refunded'  => !empty($p['refunded']),
                            'tender'    => $p['tender']['labelKey'] ?? ($p['tender']['label'] ?? null),
                            'card'      => $card,
                            'employee'  => $emp,
                            'order_id'  => $p['order']['id'] ?? null,
                            'tip_cents' => (int) ($p['tipAmount'] ?? 0),
                            'tax_cents' => (int) ($p['taxAmount'] ?? 0),
                        ];
                    }
                }
            }
        } catch (\Throwable $e) {
            $liveError = 'Exception: ' . $e->getMessage();
        }

        return view('sale_pos.clover_live_check')->with(compact(
            'date', 'locationId', 'locName', 'amount', 'tolDollars',
            'dbRows', 'liveRows', 'liveError', 'liveScopesQueried',
            'business_locations'
        ));
    }

    /**
     * Sarah 2026-05-13: on-demand Clover sync trigger from the recent-feed
     * page. The cron runs every 5 min during business hours but charges
     * that happened in the last 5 min still aren't in our DB yet — when
     * Sarah's actively reconciling she wants the latest data NOW, not in
     * a few minutes. POST to this endpoint, the controller fires the same
     * `clover:sync-payments` artisan command (today only, both stores),
     * waits for it, then returns. View shows a flash-style success/error.
     */
    public function cloverSyncNow(Request $request)
    {
        if (!auth()->user()->can('sell.view') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        $back = $request->headers->get('referer') ?: route('pos.recentFeed');
        try {
            // Sync today only (default range = yesterday + today, fine).
            // withoutOverlapping not needed here because Sarah's hitting it
            // by hand; the cron's lock is separate.
            \Artisan::call('clover:sync-payments');
            $output = trim(\Artisan::output());
            return redirect($back)->with('status', '✓ Clover sync ran: ' . $output);
        } catch (\Throwable $e) {
            return redirect($back)->with('error', 'Clover sync failed: ' . $e->getMessage());
        }
    }

    /**
     * POST /pos/{transaction_id}/email-receipt
     *
     * Cashier asks "want a receipt emailed to you?" after a sale; this fires
     * the itemized email through the website's shared mailbox (same on-brand
     * template as order confirmations). Independent of the print receipt —
     * doesn't touch anything on the sell-finalize path, so a failure here
     * can never turn a completed sale into an error for the cashier.
     */
    public function emailReceipt(Request $request, $transaction_id)
    {
        if (!auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        $email = trim((string) $request->input('email'));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['success' => false, 'msg' => 'Enter a valid email address.']);
        }

        $business_id = $request->session()->get('user.business_id');
        $transaction = Transaction::where('business_id', $business_id)
            ->where('id', $transaction_id)
            ->where('type', 'sell')
            ->first();
        if (!$transaction) {
            return response()->json(['success' => false, 'msg' => 'Sale not found.']);
        }

        try {
            $base = $this->buildReceiptPayloadBase($transaction);
            if ($base === null) {
                return response()->json(['success' => false, 'msg' => 'No items on this sale.']);
            }

            $sent = $this->pushReceiptEmail(array_merge(['to' => $email], $base));

            if (!$sent) {
                return response()->json(['success' => false, 'msg' => 'Could not send — try again.']);
            }

            // Best-effort: give the walk-in an ERP customer record so this sale
            // (and future ones) show up on their history — never lets a linking
            // failure turn a successful email send into an error response.
            try {
                $this->linkOrCreateReceiptContact($transaction, $email, $business_id);
            } catch (\Throwable $e) {
                \Log::warning('emailReceipt: contact link/create failed for sale #' . $transaction_id . ': ' . $e->getMessage());
            }

            return response()->json(['success' => true, 'msg' => 'Receipt emailed.']);
        } catch (\Throwable $e) {
            \Log::warning('emailReceipt failed for sale #' . $transaction_id . ': ' . $e->getMessage());
            return response()->json(['success' => false, 'msg' => 'Could not send — try again.']);
        }
    }

    /**
     * POST /pos/{transaction_id}/text-receipt
     *
     * Same cashier opt-in flow as emailReceipt, but texted. The ERP sends
     * it directly through the store's own Quo (OpenPhone) line — the same
     * API key and per-store numbers the Communications Hub replies and
     * want-match texts already use — as a short itemized summary plus a
     * link to the public receipt page (/invoice/{token}).
     *
     * The website bridge (erpReceipt.controller.js) used to do the sending
     * with its own copy of the OpenPhone credentials, which the ERP can
     * neither see nor verify, and texts quietly stopped arriving. It is now
     * only a fallback for when the ERP has no Quo key at all.
     */
    public function textReceipt(Request $request, $transaction_id)
    {
        if (!auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        $phone = preg_replace('/[^\d+]/', '', (string) $request->input('phone'));
        if (strlen(preg_replace('/\D/', '', $phone)) < 10) {
            return response()->json(['success' => false, 'msg' => 'Enter a valid phone number.']);
        }

        $business_id = $request->session()->get('user.business_id');
        $transaction = Transaction::where('business_id', $business_id)
            ->where('id', $transaction_id)
            ->where('type', 'sell')
            ->first();
        if (!$transaction) {
            return response()->json(['success' => false, 'msg' => 'Sale not found.']);
        }

        try {
            $base = $this->buildReceiptPayloadBase($transaction);
            if ($base === null) {
                return response()->json(['success' => false, 'msg' => 'No items on this sale.']);
            }

            $quo = $this->sendReceiptTextViaQuo($transaction, $phone, $base);
            $sent = !empty($quo['success']);

            // A Quo timeout or server error may still have delivered the
            // text, so never fall back to the website send then: that
            // would give the customer two receipts in different wording.
            if (!$sent && !empty($quo['uncertain'])) {
                return response()->json([
                    'success' => false,
                    'msg' => 'The text may still go through. Check with the customer before sending again.',
                ]);
            }

            if (!$sent) {
                $sent = $this->pushReceiptText(array_merge(['to' => $phone], $base));
            }

            if (!$sent) {
                // Surface the real reason instead of a blind "try again" —
                // the cashier can't fix it, but the admin reading the toast
                // over their shoulder can (bad Quo key, blocked number…).
                $why = trim((string) ($quo['msg'] ?? ''));
                return response()->json([
                    'success' => false,
                    'msg' => 'Could not send' . ($why !== '' ? ': ' . $why : ' — try again.'),
                ]);
            }

            return response()->json(['success' => true, 'msg' => 'Receipt texted.']);
        } catch (\Throwable $e) {
            \Log::warning('textReceipt failed for sale #' . $transaction_id . ': ' . $e->getMessage());
            return response()->json(['success' => false, 'msg' => 'Could not send: ' . $e->getMessage()]);
        }
    }

    /**
     * Text the receipt from the ERP's own Quo line for the store that rang
     * the sale (Pico or Hollywood — same mapping SendPendingAssignmentTexts
     * uses). Never throws for a Quo refusal: returns ['success' => bool,
     * 'msg' => string] so the caller can fall back and show the reason.
     */
    private function sendReceiptTextViaQuo($transaction, string $phone, array $base): array
    {
        $sms = new \App\Services\OpenPhoneService();
        if ($sms->apiKey() === '') {
            \Log::info('textReceipt: no Quo API key on the ERP, falling back to the website bridge for sale #' . $transaction->id);
            return ['success' => false, 'msg' => 'Quo API key is not set on the ERP (Communications Hub → Quo Settings).'];
        }

        $isPico = stripos((string) ($base['storeLocation'] ?? ''), 'pico') !== false;
        $from = array_search($isPico ? 'phone_1' : 'phone_2', \App\Communication::QUO_NUMBERS, true);
        if ($from === false) {
            return ['success' => false, 'msg' => 'No Quo line configured for this store.'];
        }

        // Link to the nivessa.com receipt page (Sarah, 2026-10-21): the ERP
        // invoice page showed "Walk-In Customer", a wrong zip and a Print
        // button. Falls back to the ERP link only if the website is down.
        $link = null;
        try {
            $resp = \App\Services\WebsiteBridge::erp('POST', '/receipts/link', $base, 10);
            if (!empty($resp['success']) && !empty($resp['link'])) {
                $link = (string) $resp['link'];
            }
        } catch (\Throwable $e) {
            $link = null;
        }
        if ($link === null) {
            $link = $this->transactionUtil->getInvoiceUrl($transaction->id, $transaction->business_id);
        }
        $message = $this->buildReceiptTextMessage($base, $link);

        $result = $sms->sendFrom((string) $from, $phone, $message);
        if (empty($result['success'])) {
            $why = (string) ($result['msg'] ?? 'unknown error');
            // Only a definite refusal (bad key, 4xx, couldn't connect) is
            // safe to retry through the website; treat anything else as
            // possibly sent.
            $uncertain = array_key_exists('uncertain', $result) ? (bool) $result['uncertain'] : true;
            \Log::warning('textReceipt: Quo send failed for sale #' . $transaction->id . ($uncertain ? ' (may have sent)' : '') . ': ' . $why);
            return ['success' => false, 'msg' => $why, 'uncertain' => $uncertain];
        }

        return ['success' => true, 'msg' => 'sent'];
    }

    /**
     * The SMS body: store, receipt no + date, up to six item lines, totals,
     * and the receipt link. Kept short so it stays a few segments even on
     * a big sale.
     */
    private function buildReceiptTextMessage(array $base, string $link): string
    {
        // Short text (Sarah, 2026-10-21); the items are on the receipt page.
        $isPico = stripos((string) ($base['storeLocation'] ?? ''), 'pico') !== false;
        $store = $isPico ? 'Nivessa on Pico' : 'Nivessa Hollywood';
        $first = trim(explode(' ', trim((string) ($base['customerName'] ?? '')))[0] ?? '');
        $hi = ($first !== '' && strtolower($first) !== 'there') ? 'Hi ' . $first . '!' : 'Hi!';
        return $hi . ' Thank you for shopping with us at ' . $store . ".\n\n"
            . 'Your total today was $' . number_format((float) ($base['total'] ?? 0), 2)
            . ". Here's your full receipt: " . $link;
    }

    /**
     * Shared sale → receipt-payload shape used by both emailReceipt and
     * textReceipt. Returns null when the sale has no real line items.
     */
    private function buildReceiptPayloadBase($transaction): ?array
    {
        $lines = $transaction->sell_lines()->with('product')->get();
        $items = [];
        $lineSubtotal = 0.0;
        foreach ($lines as $line) {
            $qty = (float) ($line->quantity ?? 0) - (float) ($line->quantity_returned ?? 0);
            if ($qty <= 0) {
                continue;
            }
            // Pre-tax price (after any line discount), so the item lines add
            // up to Subtotal and Tax is shown once, like the email receipt.
            $unitPrice = (float) ($line->unit_price ?? $line->unit_price_inc_tax ?? 0);
            // Album photo for the email receipt (Sarah, 2026-10-21). Full URLs
            // (Discogs covers) as-is, uploaded images through /uploads/img.
            $image = null;
            try {
                $img = !empty($line->product) ? trim((string) $line->product->image) : '';
                if ($img !== '') {
                    $image = preg_match('#^https?://#i', $img) ? $img : asset('/uploads/img/' . rawurlencode($img));
                }
            } catch (\Throwable $e) {
                $image = null;
            }
            $items[] = [
                'name' => TransactionUtil::receiptLineName(
                    !empty($line->product) ? $line->product->name : (trim((string) ($line->product_name ?? '')) !== '' ? $line->product_name : 'Item'),
                    !empty($line->product->artist) ? $line->product->artist : ($line->product_artist ?? '')
                ),
                'quantity' => $qty,
                'price' => $unitPrice,
                'image' => $image,
            ];
            $lineSubtotal += round($unitPrice * $qty, 2);
        }
        if (empty($items)) {
            return null;
        }
        $lineSubtotal = round($lineSubtotal, 2);

        $discountDollar = 0.0;
        if (!empty($transaction->discount_amount)) {
            $discountDollar = $transaction->discount_type === 'percentage'
                ? round(((float) $transaction->total_before_tax) * ((float) $transaction->discount_amount) / 100, 2)
                : (float) $transaction->discount_amount;
        }

        // Card-tender list mirrors cardLineCountByTx above — same
        // definition of "card" used by the Clover reconciliation report.
        $card_methods = [
            'clover', 'card', 'credit_card', 'credit_sale',
            'custom_pay_1', 'custom_pay_2', // 3 = Zelle, 4 = Venmo: never on Clover
            'custom_pay_5', 'custom_pay_6', 'custom_pay_7',
        ];
        $labels = [];
        foreach ($transaction->payment_lines()->pluck('method') as $m) {
            if ($m === 'advance') {
                $labels[] = 'Store Credit';
            } elseif ($m === 'custom_pay_3') {
                $labels[] = 'Zelle';
            } elseif ($m === 'custom_pay_4') {
                $labels[] = 'Venmo';
            } elseif (in_array($m, $card_methods)) {
                $labels[] = 'Card';
            } else {
                $labels[] = ucfirst((string) $m);
            }
        }
        $paymentMethod = implode(' + ', array_values(array_unique($labels))) ?: 'Card';

        $customer = $transaction->contact;
        $customerName = (!empty($customer) && !empty($customer->first_name)) ? $customer->first_name : 'there';

        $saleDate = \Carbon\Carbon::parse($transaction->transaction_date)
            ->timezone('America/Los_Angeles')
            ->format('F j, Y \a\t g:i A');

        $storeLocation = strtolower((string) optional($transaction->location)->name);

        return [
            'customerName' => $customerName,
            'receiptNo' => $transaction->invoice_no,
            'saleDate' => $saleDate,
            'storeLocation' => $storeLocation,
            'paymentMethod' => $paymentMethod,
            'items' => $items,
            // Subtotal is the sum of the pre-tax item lines above, and Tax is
            // whatever the total charged on top of that (line tax plus order
            // tax), so Subtotal - Discount + Tax = Total on the receipt.
            'subtotal' => $lineSubtotal,
            'discount' => $discountDollar,
            'tax' => $this->receiptTaxFromLines($transaction, $lineSubtotal, $discountDollar),
            'total' => (float) $transaction->final_total,
        ];
    }

    /**
     * Tax the receipt shows: the total minus the pre-tax lines (after
     * discount), shipping and round-off. Capped at the stored order tax
     * plus any per-line tax so an unrelated gap never shows up as tax.
     */
    private function receiptTaxFromLines($transaction, float $lineSubtotal, $discountDollar)
    {
        $lineTax = 0.0;
        foreach ($transaction->sell_lines as $line) {
            $qty = (float) ($line->quantity ?? 0) - (float) ($line->quantity_returned ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $lineTax += max(0, (float) ($line->unit_price_inc_tax ?? 0) - (float) ($line->unit_price ?? 0)) * $qty;
        }
        $charged = (float) $transaction->final_total
            - ($lineSubtotal - (float) $discountDollar)
            - (float) ($transaction->shipping_charges ?? 0)
            - (float) ($transaction->round_off_amount ?? 0);
        $cap = (float) $transaction->tax_amount + $lineTax;
        return round(max(0, min($cap, $charged)), 2);
    }

    private function receiptTaxCharged($transaction, $discountDollar)
    {
        $stored = (float) $transaction->tax_amount;
        $charged = (float) $transaction->final_total
            - ((float) $transaction->total_before_tax - (float) $discountDollar)
            - (float) ($transaction->shipping_charges ?? 0)
            - (float) ($transaction->round_off_amount ?? 0);
        return round(max(0, min($stored, $charged)), 2);
    }

    /**
     * If this sale was rung on the default walk-in contact (or has no
     * contact at all), turn the email the cashier just sent a receipt to
     * into a real customer record — so the sale, and any future ones, show
     * up on that customer's history instead of vanishing into the walk-in
     * bucket. Matches an existing customer by email first so repeat walk-ins
     * never get duplicate contacts; only creates a new one when nothing
     * matches. A contact already linked (and not the walk-in default) is
     * left alone.
     */
    private function linkOrCreateReceiptContact($transaction, string $email, $business_id): void
    {
        $existingContact = $transaction->contact;
        $isWalkIn = empty($existingContact) || !empty($existingContact->is_default);
        if (!$isWalkIn) {
            return;
        }

        $normalizedEmail = strtolower(trim($email));

        $matched = Contact::where('business_id', $business_id)
            ->whereIn('type', ['customer', 'both'])
            ->where('is_default', 0)
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->first();

        if (!$matched) {
            $localPart = strtok($normalizedEmail, '@') ?: 'Customer';
            $input = [
                'type' => 'customer',
                'first_name' => ucfirst($localPart),
                'email' => $email,
                'mobile' => '',
                'business_id' => $business_id,
                'created_by' => auth()->user()->id,
            ];
            $input['name'] = $input['first_name'];

            $result = $this->contactUtil->createNewContact($input);
            $matched = !empty($result['success']) ? $result['data'] : null;
        }

        if ($matched && (int) $transaction->contact_id !== (int) $matched->id) {
            $transaction->contact_id = $matched->id;
            $transaction->save();
        }
    }

    /**
     * POST the receipt payload to the website's ERP bridge (/api/v1/erp/receipts/email).
     * Key/base resolution mirrors NivessaStockNotifier EXACTLY: config, then
     * .env, then the .env file off disk (cache-proof — config() alone comes
     * back empty when config:cache predates the key landing in .env, which
     * is the hand-managed prod .env's normal state), then the UI-set key in
     * storage/app/events-bridge.json. Synchronous (unlike the stock push)
     * since the cashier is waiting on a success/fail toast for this one.
     */
    private function pushReceiptEmail(array $payload): bool
    {
        return $this->pushToErpBridge('/erp/receipts/email', $payload, 'emailReceipt');
    }

    /**
     * POST the receipt payload to the website's ERP bridge (/api/v1/erp/receipts/text).
     * Same bridge, same key resolution as the email push — just a different path.
     */
    private function pushReceiptText(array $payload): bool
    {
        return $this->pushToErpBridge('/erp/receipts/text', $payload, 'textReceipt');
    }

    private function pushToErpBridge(string $path, array $payload, string $logTag): bool
    {
        $base = trim((string) config('constants.nivessa_api'));
        if ($base === '') {
            $base = trim((string) env('NIVESSA_API', ''));
        }
        if ($base === '') {
            $base = 'https://nivessa.com/api/v1';
        }
        $base = rtrim($base, '/');

        $key = trim((string) config('constants.erp_api_key'));
        if ($key === '') {
            $key = trim((string) env('ERP_API_KEY', ''));
        }
        if ($key === '') {
            $key = $this->readErpKeyFromDisk();
        }
        if ($key === '') {
            $key = $this->readErpKeyFromStore();
        }
        if ($base === '' || $key === '') {
            \Log::warning($logTag . ': website base/key not configured.');
            return false;
        }

        $ch = curl_init($base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_HTTPHEADER     => [
                'Accept: application/json',
                'Content-Type: application/json',
                'x-erp-key: ' . $key,
            ],
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($code < 200 || $code >= 300) {
            \Log::warning($logTag . ' push failed: HTTP ' . $code . ($err ? " curl_err={$err}" : '') . ' body=' . substr((string) $resp, 0, 300));
            return false;
        }
        return true;
    }

    /** Cache-proof .env read — copy of NivessaStockNotifier::readKeyFromDisk. */
    private function readErpKeyFromDisk(): string
    {
        try {
            $path = base_path('.env');
            if (!is_readable($path)) {
                return '';
            }
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if (strpos(ltrim($line), 'ERP_API_KEY=') === 0) {
                    return trim(trim(substr(ltrim($line), strlen('ERP_API_KEY='))), "\"'");
                }
            }
        } catch (\Throwable $e) {
            // fall through
        }
        return '';
    }

    /** UI-set key fallback — copy of NivessaStockNotifier::readKeyFromStore. */
    private function readErpKeyFromStore(): string
    {
        try {
            $path = storage_path('app/events-bridge.json');
            if (!is_file($path)) {
                return '';
            }
            $j = json_decode((string) file_get_contents($path), true);
            return is_array($j) ? trim((string) ($j['erpApiKey'] ?? '')) : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Manual Clover↔ERP pair overrides are stored as a JSON file in
     * storage/ instead of a DB column — Sarah doesn't run migrations
     * on the ERP server (they've broken prod before). Shape:
     *   { "<clover_payment_db_id>": <transaction_id>, ... }
     */
    protected static function cloverManualMatchPath(int $business_id): string
    {
        return storage_path('app/clover-manual-matches-' . $business_id . '.json');
    }

    /** [cp_db_id => transaction_id]; missing file returns empty. */
    public static function loadCloverManualMatches(int $business_id): array
    {
        $path = self::cloverManualMatchPath($business_id);
        if (!is_file($path)) return [];
        try {
            $json = json_decode((string) file_get_contents($path), true);
            if (!is_array($json)) return [];
            $out = [];
            foreach ($json as $k => $v) { $out[(int) $k] = (int) $v; }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Store-credit portion (in integer cents) per transaction id.
     *
     * A sale paid partly with store credit records an `advance` payment line
     * for the credit and only charges the REMAINDER to the card on Clover.
     * Both Clover reconciliation matchers key off final_total, so these sales
     * never paired to their (smaller) Clover swipe and surfaced as "ERP card
     * sale not on Clover" — confusing cashiers and inflating the EOD gap.
     * Callers subtract this from final_total to get the amount that actually
     * hit Clover. (Mica, 2026-06-30.)
     *
     * Returns [transaction_id => advance_cents]; transactions with no store
     * credit are simply absent (treat as 0).
     */
    public static function advanceCentsByTx(array $txIds): array
    {
        $map = [];
        $txIds = array_values(array_unique(array_filter(array_map('intval', $txIds))));
        if (empty($txIds)) return $map;
        try {
            $rows = \App\TransactionPayment::whereIn('transaction_id', $txIds)
                // Zelle (custom_pay_3) and Venmo (custom_pay_4) never hit Clover either.
                ->whereIn('method', ['advance', 'custom_pay_3', 'custom_pay_4'])
                ->groupBy('transaction_id')
                ->selectRaw('transaction_id, SUM(amount) as adv')
                ->get();
            foreach ($rows as $r) {
                $map[(int) $r->transaction_id] = (int) round(((float) $r->adv) * 100);
            }
        } catch (\Throwable $e) {
            // Never let a reconciliation helper break the POS / feed — fall
            // back to "no store credit" (current behaviour).
            \Log::warning('advanceCentsByTx failed: ' . $e->getMessage());
        }
        return $map;
    }

    /**
     * Count of card-tender payment lines per transaction — used to detect
     * ERP-recorded card splits (a sale paid across two card swipes) so the
     * Clover matcher can pair it to multiple charges instead of flagging it
     * MISSING. Only card methods count; cash / store-credit (advance) lines
     * are ignored. Transactions with fewer than one card line are absent.
     * (Sarah 2026-07-02.)
     *
     * Returns [transaction_id => card_line_count].
     */
    public static function cardLineCountByTx(array $txIds): array
    {
        $map = [];
        $txIds = array_values(array_unique(array_filter(array_map('intval', $txIds))));
        if (empty($txIds)) return $map;
        // Same card-tender list the reconciliation/EOD pages use.
        $card_methods = [
            'clover', 'card', 'credit_card', 'credit_sale',
            'custom_pay_1', 'custom_pay_2', // 3 = Zelle, 4 = Venmo: never on Clover
            'custom_pay_5', 'custom_pay_6', 'custom_pay_7',
        ];
        try {
            $rows = \App\TransactionPayment::whereIn('transaction_id', $txIds)
                ->whereIn('method', $card_methods)
                ->groupBy('transaction_id')
                ->selectRaw('transaction_id, COUNT(*) as n')
                ->get();
            foreach ($rows as $r) {
                $map[(int) $r->transaction_id] = (int) $r->n;
            }
        } catch (\Throwable $e) {
            // Never let a reconciliation helper break the POS / feed.
            \Log::warning('cardLineCountByTx failed: ' . $e->getMessage());
        }
        return $map;
    }

    public static function saveCloverManualMatches(int $business_id, array $map): void
    {
        $path = self::cloverManualMatchPath($business_id);
        $dir = dirname($path);
        if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
        $tmp = $path . '.tmp';
        file_put_contents($tmp, json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        @rename($tmp, $path);
    }

    /**
     * Manually link a Clover payment to an ERP transaction. The matcher
     * honors this link first, before automatic pairing. Auto-match
     * tolerance stays tight (±20¢); anything wider goes here. Persisted
     * to a JSON file in storage/ — no DB migration required.
     */
    public function cloverManualMatch(Request $request)
    {
        if (!auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        $cpId = (int) $request->input('clover_payment_id');
        $txId = (int) $request->input('transaction_id');
        $invoiceNo = trim((string) $request->input('invoice_no', ''));
        $back = $request->headers->get('referer') ?: route('pos.recentFeed');

        $business_id = (int) $request->session()->get('user.business_id');

        // Allow callers to identify the ERP sale by invoice_no (the human
        // number visible on the recent_feed card) when transaction_id
        // isn't handy. Used by the "Or pair to ERP invoice #" input on
        // Clover-only orphan cards (Sarah 2026-05-15 — needed to pair
        // Fatteen's backfill ring across days).
        if (!$txId && $invoiceNo !== '') {
            $found = Transaction::where('business_id', $business_id)
                ->where('invoice_no', $invoiceNo)
                ->first(['id']);
            if ($found) {
                $txId = (int) $found->id;
            }
        }

        if (!$cpId || !$txId) {
            $hint = $invoiceNo !== '' ? (' (no ERP sale found with invoice #' . $invoiceNo . ')') : '';
            return redirect($back)->with('error', 'Manual match requires a Clover payment and an ERP transaction (or invoice #).' . $hint);
        }

        $cp = \App\CloverPayment::where('id', $cpId)->where('business_id', $business_id)->first();
        $tx = Transaction::where('id', $txId)->where('business_id', $business_id)->first();
        if (!$cp || !$tx) {
            return redirect($back)->with('error', 'Clover payment or ERP transaction not found.');
        }

        $map = self::loadCloverManualMatches($business_id);
        $map[$cpId] = $txId;
        self::saveCloverManualMatches($business_id, $map);

        return redirect($back)->with('status', '✓ Manually paired Clover ' . $cp->clover_payment_id . ' with ERP #' . $tx->invoice_no . '.');
    }

    /**
     * One-click: create an ERP ring from a Clover-only orphan and pair
     * them. Used when the cashier never finalized the ERP side (or rang
     * it as a sales_order hold the auto-pairer can't see).
     *
     * Defaults the channel to 'discogs' because that's the canonical use
     * case Sarah called out 2026-05-15 (Manolo's $73.15 Hollywood swipe).
     * Sale is backdated to the Clover swipe time, located at the Clover
     * store, attributed to the Clover-pin holder when we can resolve
     * them — falls back to the admin invoking the action.
     */
    public function createRingFromOrphan(Request $request)
    {
        if (!auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = (int) $request->session()->get('user.business_id');
        $back = $request->headers->get('referer') ?: route('pos.recentFeed');

        $cpId = (int) $request->input('clover_payment_id', 0);
        $channel = strtolower((string) $request->input('channel', 'discogs'));
        $itemName = trim((string) $request->input('item_name', ''));
        if ($itemName === '') $itemName = ucfirst($channel) . ' catalogue — pickup';

        $allowed = ['in_store', 'discogs', 'whatnot', 'ebay'];
        if (!in_array($channel, $allowed, true)) {
            return redirect($back)->with('error', 'Unsupported channel: ' . $channel);
        }
        if ($cpId <= 0) {
            return redirect($back)->with('error', 'Missing clover_payment_id.');
        }

        $cp = \App\CloverPayment::where('id', $cpId)
            ->where('business_id', $business_id)
            ->first();
        if (!$cp) {
            return redirect($back)->with('error', 'Clover payment not found.');
        }

        $map = self::loadCloverManualMatches($business_id);
        if (isset($map[$cp->id])) {
            return redirect($back)->with('status', '✓ Already paired with ERP transaction ' . (int) $map[$cp->id] . '.');
        }

        $locationId = (int) ($cp->location_id ?: 0);
        if ($locationId <= 0) {
            $locationId = (int) ($request->session()->get('user.business_location_id', 0) ?: 0);
        }
        if ($locationId <= 0) {
            return redirect($back)->with('error', 'Could not resolve a location for the new ring.');
        }

        $walkIn = \App\Contact::where('business_id', $business_id)
            ->where('name', 'like', 'Walk-In%')
            ->select('id')->first();
        if (!$walkIn) {
            return redirect($back)->with('error', 'No Walk-In Customer contact found.');
        }

        $userId = (int) auth()->id();
        if (!empty($cp->employee_name)) {
            $parts = preg_split('/\s+/', trim((string) $cp->employee_name));
            if ($parts && !empty($parts[0])) {
                $u = User::where('first_name', 'like', $parts[0] . '%')->select('id')->first();
                if ($u) $userId = (int) $u->id;
            }
        }

        $finalTotal = (float) $cp->amount;
        $tax = round(((int) ($cp->tax_cents ?? 0)) / 100, 2);
        $preTax = round($finalTotal - $tax, 2);
        if ($preTax < 0) $preTax = $finalTotal;

        $when = \Carbon\Carbon::parse($cp->paid_at);
        $now = \Carbon\Carbon::now();

        $invoiceNo = (string) ((int) (DB::table('transactions')
            ->where('business_id', $business_id)
            ->where('type', 'sell')
            ->whereRaw("invoice_no REGEXP '^[0-9]+$'")
            ->max(DB::raw('CAST(invoice_no AS UNSIGNED)')) ?? 0) + 1);

        $snapshotKey = 'ring-from-clover-' . $now->format('Y-m-d_His') . '-cp' . $cp->id;
        \Illuminate\Support\Facades\Storage::disk('local')->put(
            "admin-snapshots/{$snapshotKey}.json",
            json_encode([
                'timestamp' => $now->toDateTimeString(),
                'action' => 'ring-from-clover',
                'business_id' => $business_id,
                'clover_payment_id' => $cp->clover_payment_id,
                'clover_payment_db_id' => $cp->id,
                'channel' => $channel,
                'invoice_no' => $invoiceNo,
                'final_total' => $finalTotal,
            ], JSON_PRETTY_PRINT)
        );

        $txId = null;
        DB::transaction(function () use ($business_id, $locationId, $walkIn, $userId, $invoiceNo, $when, $now, $preTax, $tax, $finalTotal, $channel, $itemName, $cp, &$txId) {
            $txId = DB::table('transactions')->insertGetId([
                'business_id' => $business_id,
                'location_id' => $locationId,
                'type' => 'sell',
                'status' => 'final',
                'payment_status' => 'paid',
                'sub_status' => null,
                'contact_id' => (int) $walkIn->id,
                'invoice_no' => $invoiceNo,
                'ref_no' => '',
                'transaction_date' => $when->format('Y-m-d H:i:s'),
                'total_before_tax' => $preTax,
                'tax_amount' => $tax,
                'discount_amount' => 0,
                'final_total' => $finalTotal,
                'created_by' => $userId,
                'channel' => $channel,
                'additional_notes' => 'Auto-created from Clover-only orphan ' . ($cp->clover_payment_id ?? '?') . ' via /pos/ring-from-clover.',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('transaction_sell_lines')->insert([
                'transaction_id' => $txId,
                'product_id' => null,
                'variation_id' => null,
                'product_name' => mb_substr($itemName, 0, 191),
                'product_artist' => null,
                'quantity' => 1,
                'unit_price' => $preTax,
                'unit_price_before_discount' => $preTax,
                'unit_price_inc_tax' => $finalTotal,
                'item_tax' => $tax,
                'tax_id' => null,
                'line_discount_type' => null,
                'line_discount_amount' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('transaction_payments')->insert([
                'business_id' => $business_id,
                'transaction_id' => $txId,
                'amount' => $finalTotal,
                'method' => 'card',
                'paid_on' => $when->format('Y-m-d H:i:s'),
                'created_by' => $userId,
                'payment_for' => (int) $walkIn->id,
                'note' => 'Auto-pay from Clover ' . ($cp->clover_payment_id ?? ''),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });

        $map = self::loadCloverManualMatches($business_id);
        $map[$cp->id] = $txId;
        self::saveCloverManualMatches($business_id, $map);

        return redirect($back)->with('status', '✓ Created ERP ring #' . $invoiceNo . ' (channel=' . $channel . ', $' . number_format($finalTotal, 2) . ') and paired with Clover ' . ($cp->clover_payment_id ?? '?') . '. Undo at /admin/admin-action-history.');
    }

    /** Clear a manual Clover ↔ ERP link. */
    public function cloverManualUnmatch(Request $request)
    {
        if (!auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        $cpId = (int) $request->input('clover_payment_id');
        $back = $request->headers->get('referer') ?: route('pos.recentFeed');

        $business_id = (int) $request->session()->get('user.business_id');
        $map = self::loadCloverManualMatches($business_id);
        if (!isset($map[$cpId])) {
            return redirect($back)->with('error', 'No manual pairing recorded for that Clover row.');
        }
        unset($map[$cpId]);
        self::saveCloverManualMatches($business_id, $map);

        return redirect($back)->with('status', '✓ Cleared manual pairing.');
    }

    /**
     * Per-transaction "reconciled" acknowledgement for the recent feed's
     * discrepancy filter. Sometimes a MISSING / mismatch row is a known,
     * explained gap (e.g. the cashier ran a different amount, a refund, a
     * hand-checked entry) that Sarah has already squared away — she just
     * wants it to stop showing up under the discrepancy filter. This stores
     * a flat list of acknowledged transaction ids in a JSON sidecar (the
     * cloverManualMatch pattern — no migration). Reconciled rows are dropped
     * from the discrepancy counts + filtered views but still render (with a
     * green "Reconciled" badge) in the default all-sales view.
     */
    protected static function cloverReconciledPath(int $business_id): string
    {
        return storage_path('app/clover-reconciled-' . $business_id . '.json');
    }

    /** [transaction_id => true]; missing file returns empty. */
    public static function loadCloverReconciled(int $business_id): array
    {
        $path = self::cloverReconciledPath($business_id);
        if (!is_file($path)) return [];
        try {
            $json = json_decode((string) file_get_contents($path), true);
            if (!is_array($json)) return [];
            $out = [];
            foreach ($json as $txId) { $out[(int) $txId] = true; }
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** Persist the reconciled set as a flat list of transaction ids. */
    public static function saveCloverReconciled(int $business_id, array $set): void
    {
        $path = self::cloverReconciledPath($business_id);
        $dir = dirname($path);
        if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
        $ids = array_values(array_unique(array_map('intval', array_keys($set))));
        $tmp = $path . '.tmp';
        file_put_contents($tmp, json_encode($ids, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        @rename($tmp, $path);
    }

    /**
     * Toggle a sale's reconciled flag from the recent-feed discrepancy view.
     * Admin-only (same gate as the other reconciliation controls). Idempotent
     * and reversible — clicking again reopens the row as a discrepancy.
     */
    public function cloverMarkReconciled(Request $request)
    {
        if (!$this->businessUtil->is_admin(auth()->user())) {
            abort(403, 'Unauthorized action.');
        }

        $txId = (int) $request->input('transaction_id');
        $back = $request->headers->get('referer') ?: route('pos.recentFeed');
        if ($txId <= 0) {
            return redirect($back)->with('error', 'No sale specified.');
        }

        $business_id = (int) $request->session()->get('user.business_id');
        $set = self::loadCloverReconciled($business_id);
        if (isset($set[$txId])) {
            unset($set[$txId]);
            self::saveCloverReconciled($business_id, $set);
            return redirect($back)->with('status', 'Reopened #' . $txId . ' as a discrepancy.');
        }
        $set[$txId] = true;
        self::saveCloverReconciled($business_id, $set);
        return redirect($back)->with('status', '✓ Marked #' . $txId . ' reconciled.');
    }

    /** Path of the JSON file holding all reconciliation notes for a business. */
    protected static function cloverExplanationsPath(int $business_id): string
    {
        return 'clover-explanations/' . $business_id . '.json';
    }

    /**
     * Load reconciliation notes as a ("type:tx:cp" → note-as-object) map
     * matching the shape the recent_feed view expects. Most recent wins.
     * Returns [] if the file doesn't exist yet so the view stays clean.
     */
    public static function loadCloverExplanations(int $business_id): array
    {
        $path = self::cloverExplanationsPath($business_id);
        if (!\Illuminate\Support\Facades\Storage::disk('local')->exists($path)) {
            return [];
        }
        try {
            $raw = \Illuminate\Support\Facades\Storage::disk('local')->get($path);
            $rows = json_decode($raw, true);
            if (!is_array($rows)) return [];
        } catch (\Throwable $e) {
            return [];
        }

        // The on-disk format is a list ordered oldest-first. Reduce to a
        // (type:tx:cp → most-recent) map so the view's lookups stay O(1).
        $map = [];
        foreach ($rows as $r) {
            $type = (string) ($r['discrepancy_type'] ?? '');
            $tx = (int) ($r['transaction_id'] ?? 0);
            $cp = (int) ($r['clover_payment_id'] ?? 0);
            if ($type === '' || ($tx <= 0 && $cp <= 0)) continue;
            $key = $type . ':' . $tx . ':' . $cp;
            $map[$key] = (object) $r; // overwrite — latest wins
        }
        return $map;
    }

    /** Append a note row to the JSON store. Atomic via Storage::put. */
    public static function appendCloverExplanation(int $business_id, array $row): void
    {
        $path = self::cloverExplanationsPath($business_id);
        $rows = [];
        if (\Illuminate\Support\Facades\Storage::disk('local')->exists($path)) {
            try {
                $raw = \Illuminate\Support\Facades\Storage::disk('local')->get($path);
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) $rows = $decoded;
            } catch (\Throwable $e) {
                $rows = [];
            }
        }
        $rows[] = $row;
        \Illuminate\Support\Facades\Storage::disk('local')->put($path, json_encode($rows, JSON_PRETTY_PRINT));
    }

    /**
     * Save a cashier / admin note explaining a Clover ↔ ERP reconciliation
     * row. discrepancy_type corresponds to the chip-keys the recent_feed
     * view already builds in $clover_explanations:
     *
     *   no_erp     → Clover-only orphan (transaction_id null, cp_id set)
     *   mismatch   → paired but amount differs (transaction_id set, cp_id 0)
     *   no_clover  → ERP-only sale, no Clover swipe (transaction_id set, cp_id 0)
     *
     * source is stamped 'register_reconciliation' when the note comes from
     * the daily reconcile sweep so the UI can chip those notes separately
     * from in-the-moment cashier explanations on the live POS feed.
     *
     * Stored as JSON (storage/app/clover-explanations/{business_id}.json)
     * because Sarah doesn't run migrations on a per-PR basis.
     */
    public function mismatchExplain(Request $request)
    {
        if (!auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = (int) $request->session()->get('user.business_id');
        $back = $request->headers->get('referer') ?: route('pos.recentFeed');

        $discrepancyType = (string) $request->input('discrepancy_type', '');
        $reason = trim((string) $request->input('reason', ''));
        $txId = (int) $request->input('transaction_id', 0);
        $cpId = (int) $request->input('clover_payment_id', 0);
        $source = (string) $request->input('source', 'register_reconciliation');

        if (!in_array($discrepancyType, ['no_erp', 'mismatch', 'no_clover'], true)) {
            return redirect($back)->with('error', 'Unknown discrepancy type.');
        }
        if ($reason === '') {
            return redirect($back)->with('error', 'Reason is required.');
        }
        if ($txId <= 0 && $cpId <= 0) {
            return redirect($back)->with('error', 'Need either a transaction or a Clover payment to attach the note to.');
        }
        if (!in_array($source, ['register_reconciliation', 'pos_feed'], true)) {
            $source = 'register_reconciliation';
        }

        // Validate the references belong to this business — guards against
        // a hand-crafted POST attaching a note to someone else's row.
        if ($txId > 0) {
            $exists = Transaction::where('id', $txId)
                ->where('business_id', $business_id)
                ->exists();
            if (!$exists) {
                return redirect($back)->with('error', 'ERP transaction not found.');
            }
        }
        if ($cpId > 0) {
            $exists = \App\CloverPayment::where('id', $cpId)
                ->where('business_id', $business_id)
                ->exists();
            if (!$exists) {
                return redirect($back)->with('error', 'Clover payment not found.');
            }
        }

        self::appendCloverExplanation($business_id, [
            'business_id' => $business_id,
            'transaction_id' => $txId > 0 ? $txId : null,
            'clover_payment_id' => $cpId > 0 ? $cpId : null,
            'discrepancy_type' => $discrepancyType,
            'reason' => $reason,
            'source' => $source,
            'explained_by' => (int) auth()->id() ?: null,
            'created_at' => \Carbon\Carbon::now()->toDateTimeString(),
        ]);

        $chip = $source === 'register_reconciliation' ? 'register reconciliation note' : 'note';
        return redirect($back)->with('status', '✓ Saved ' . $chip . '.');
    }

    /**
     * Stub: the route exists ahead of the feature so the link in the nav
     * doesn't 404. Returns to the recent feed for now. Sarah will flesh
     * out the dedicated pending-mismatch queue view later.
     */
    public function mismatchPending(Request $request)
    {
        return redirect()->route('pos.recentFeed');
    }

    /**
     * Override the payment method on a single transaction's payment record
     * (typically CARD → CASH or CASH → CARD when a cashier rang the wrong
     * tender). Snapshots BEFORE state to admin-snapshots/ first so the
     * change is visible at /admin/admin-action-history with an Undo
     * button — Sarah's snapshot rule after the 2026-04-27 wipe.
     *
     * Scoped to a single payment per call so it's safe to expose inline
     * next to a reconciliation row. The drawer-side accounting picks up
     * the new method on the next cashier shift roll-up.
     */
    /**
     * Who may flip a sale's tender (cash↔card) on the recent feed.
     * Sarah 2026-07-03: narrower than the admin reconciliation view —
     * only Sarah, Jon, or Fatteen, because it rewrites paid payment
     * rows and nulls card refs. Fatteen's ERP account is "Nerdy
     * Solutions"; Jon is "Jonathan Hedvat".
     */
    public static function canFixPaymentMethod(): bool
    {
        $u = auth()->user();
        if (!$u) {
            return false;
        }
        $first = strtolower(trim((string) $u->first_name));
        $full  = strtolower(trim($u->first_name . ' ' . $u->last_name));
        $email = strtolower(trim((string) ($u->email ?? '')));

        $isFatteen = strpos($full, 'fatteen') !== false || strpos($full, 'nerdy') !== false;
        $isJon     = $first === 'jonathan' || $first === 'jon';
        $isSarah   = $first === 'sarah' || $email === 'sarah@nivessa.com';

        return $isFatteen || $isJon || $isSarah;
    }

    /**
     * Record a card sale that was partly paid with store credit (cashier
     * deducted the credit on Clover but rang the full total as card in the
     * ERP). Moves $credit off the card line onto an `advance` (store credit)
     * line so the feed expects final_total - credit on Clover. Does NOT touch
     * any customer balance (the sale may be on Walk-In). Snapshot + undo via
     * /admin/admin-action-history (action 'store-credit-split').
     */
    public function splitStoreCredit(Request $request)
    {
        if (!self::canFixPaymentMethod()) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = (int) $request->session()->get('user.business_id');
        $back = $request->headers->get('referer') ?: route('pos.recentFeed');

        $txId = (int) $request->input('transaction_id', 0);
        $credit = round((float) $request->input('store_credit', 0), 2);
        $reason = trim((string) $request->input('reason', ''));

        $tx = Transaction::where('id', $txId)->where('business_id', $business_id)->where('type', 'sell')->first();
        if (!$tx) {
            return redirect($back)->with('error', 'ERP transaction not found.');
        }
        if ($credit <= 0 || $credit >= (float) $tx->final_total) {
            return redirect($back)->with('error', 'Store credit must be more than $0 and less than the sale total.');
        }
        $payments = \App\TransactionPayment::where('transaction_id', $txId)->get();
        if ($payments->contains(fn($p) => $p->method === 'advance')) {
            return redirect($back)->with('error', '#' . $tx->invoice_no . ' already has a store credit line.');
        }
        $cardMethods = ['card', 'clover', 'credit_card', 'custom_pay_1', 'custom_pay_2', 'custom_pay_5', 'custom_pay_6', 'custom_pay_7'];
        $cardLine = $payments->first(fn($p) => in_array(strtolower((string) $p->method), $cardMethods, true));
        if (!$cardLine || (float) $cardLine->amount <= $credit) {
            return redirect($back)->with('error', 'Need one card payment line larger than the store credit amount.');
        }

        $now = \Carbon\Carbon::now();
        $oldAmount = (float) $cardLine->amount;
        $newAmount = round($oldAmount - $credit, 2);

        $advance = $cardLine->replicate();
        $advance->method = 'advance';
        $advance->amount = $credit;
        $advance->card_transaction_number = null;
        $advance->card_number = null;
        $advance->card_type = null;
        $advance->account_id = null;
        $advance->payment_ref_no = null;
        $advance->note = 'Store credit (split from card by admin)' . ($reason !== '' ? ': ' . $reason : '');
        $advance->created_by = auth()->id() ?: $cardLine->created_by;
        $advance->save();

        \App\TransactionPayment::where('id', $cardLine->id)->update(['amount' => $newAmount, 'updated_at' => $now]);

        $snapshotKey = 'store-credit-split-' . $now->format('Y-m-d_His') . '-tx' . $txId;
        \Illuminate\Support\Facades\Storage::disk('local')->put(
            "admin-snapshots/{$snapshotKey}.json",
            json_encode([
                'timestamp' => $now->toDateTimeString(),
                'action' => 'store-credit-split',
                'business_id' => $business_id,
                'transaction_id' => $txId,
                'invoice_no' => $tx->invoice_no,
                'reason' => $reason !== '' ? $reason : null,
                'explained_by' => (int) auth()->id() ?: null,
                'rows' => [[
                    'card_payment_id' => $cardLine->id,
                    'old_amount' => $oldAmount,
                    'new_amount' => $newAmount,
                    'advance_payment_id' => $advance->id,
                    'credit' => $credit,
                ]],
            ], JSON_PRETTY_PRINT)
        );

        return redirect($back)->with('status', '✓ #' . $tx->invoice_no . ': $' . number_format($credit, 2) . ' store credit + $' . number_format($newAmount, 2) . ' card. Snapshot saved, undo at /admin/admin-action-history.');
    }

    /**
     * Void a duplicate ring without deleting it: status -> draft (drops out
     * of sales/reports) and puts the stock back. Only for sales with no
     * payments recorded. Snapshot + undo via /admin/admin-action-history
     * (action 'void-duplicate-sale').
     */
    public function voidDuplicateSale(Request $request)
    {
        if (!self::canFixPaymentMethod()) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = (int) $request->session()->get('user.business_id');
        $back = $request->headers->get('referer') ?: route('pos.recentFeed');

        $txId = (int) $request->input('transaction_id', 0);
        $reason = trim((string) $request->input('reason', ''));

        $tx = Transaction::where('id', $txId)->where('business_id', $business_id)->where('type', 'sell')->first();
        if (!$tx || $tx->status !== 'final') {
            return redirect($back)->with('error', 'Sale not found or not final.');
        }
        $paid = (float) \App\TransactionPayment::where('transaction_id', $txId)->sum('amount');
        if ($paid > 0) {
            return redirect($back)->with('error', '#' . $tx->invoice_no . ' has payments recorded. Only unpaid duplicates can be voided here.');
        }

        $lines = \App\TransactionSellLine::where('transaction_id', $txId)->get(['id', 'product_id', 'variation_id', 'quantity']);
        $now = \Carbon\Carbon::now();
        $snapshotKey = 'void-duplicate-sale-' . $now->format('Y-m-d_His') . '-tx' . $txId;
        \Illuminate\Support\Facades\Storage::disk('local')->put(
            "admin-snapshots/{$snapshotKey}.json",
            json_encode([
                'timestamp' => $now->toDateTimeString(),
                'action' => 'void-duplicate-sale',
                'business_id' => $business_id,
                'transaction_id' => $txId,
                'invoice_no' => $tx->invoice_no,
                'location_id' => $tx->location_id,
                'reason' => $reason !== '' ? $reason : null,
                'explained_by' => (int) auth()->id() ?: null,
                'rows' => [[
                    'transaction_id' => $txId,
                    'old_status' => $tx->status,
                    'old_payment_status' => $tx->payment_status,
                    'lines' => $lines->map(fn($l) => ['product_id' => $l->product_id, 'variation_id' => $l->variation_id, 'quantity' => (float) $l->quantity])->all(),
                ]],
            ], JSON_PRETTY_PRINT)
        );

        DB::beginTransaction();
        try {
            Transaction::where('id', $txId)->update([
                'status' => 'draft',
                'additional_notes' => trim(($tx->additional_notes ?? '') . "\nVoided as duplicate by admin " . $now->toDateString() . ($reason !== '' ? ': ' . $reason : '')),
            ]);
            foreach ($lines as $l) {
                if (!empty($l->product_id) && !empty($l->variation_id) && (float) $l->quantity > 0) {
                    $this->productUtil->updateProductQuantity($tx->location_id, $l->product_id, $l->variation_id, (float) $l->quantity, 0, null, false);
                }
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error('voidDuplicateSale failed: ' . $e->getMessage());
            return redirect($back)->with('error', 'Void failed: ' . $e->getMessage());
        }
        \App\Services\BasementEvents::saleChanged($business_id, $txId);

        return redirect($back)->with('status', '✓ #' . $tx->invoice_no . ' voided as duplicate (set to draft, stock restored). Snapshot saved, undo at /admin/admin-action-history.');
    }

    /**
     * Admin: move a sale rung under the wrong store to the right one.
     * Sarah 2026-09-28: Jon rang 4 Hollywood sales with the POS set to Pico.
     * Stock goes back at the old store and comes out at the new one (stock-
     * tracked lines only). Snapshot for undo at /admin/admin-action-history.
     */
    public function moveSaleLocation(Request $request)
    {
        if (!self::canFixPaymentMethod()) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = (int) $request->session()->get('user.business_id');
        $back = $request->headers->get('referer') ?: route('pos.recentFeed');

        $txId = (int) $request->input('transaction_id', 0);
        $newLoc = (int) $request->input('new_location_id', 0);
        $reason = trim((string) $request->input('reason', ''));

        $tx = Transaction::where('id', $txId)->where('business_id', $business_id)->where('type', 'sell')->first();
        if (!$tx) {
            return redirect($back)->with('error', 'Sale not found.');
        }
        $loc = \App\BusinessLocation::where('business_id', $business_id)->where('id', $newLoc)->first();
        if (!$loc) {
            return redirect($back)->with('error', 'Store not found.');
        }
        $oldLoc = (int) $tx->location_id;
        if ($oldLoc === $newLoc) {
            return redirect($back)->with('error', '#' . $tx->invoice_no . ' is already at ' . $loc->name . '.');
        }

        $lines = \App\TransactionSellLine::where('transaction_id', $txId)->get(['id', 'product_id', 'variation_id', 'quantity']);
        $moveStock = $tx->status === 'final';
        $now = \Carbon\Carbon::now();
        $snapshotKey = 'move-sale-location-' . $now->format('Y-m-d_His') . '-tx' . $txId;
        \Illuminate\Support\Facades\Storage::disk('local')->put(
            "admin-snapshots/{$snapshotKey}.json",
            json_encode([
                'timestamp' => $now->toDateTimeString(),
                'action' => 'move-sale-location',
                'business_id' => $business_id,
                'transaction_id' => $txId,
                'invoice_no' => $tx->invoice_no,
                'reason' => $reason !== '' ? $reason : null,
                'changed_by' => (int) auth()->id() ?: null,
                'rows' => [[
                    'transaction_id' => $txId,
                    'old_location_id' => $oldLoc,
                    'new_location_id' => $newLoc,
                    'moved_stock' => $moveStock,
                    'lines' => $lines->map(fn($l) => ['product_id' => $l->product_id, 'variation_id' => $l->variation_id, 'quantity' => (float) $l->quantity])->all(),
                ]],
            ], JSON_PRETTY_PRINT)
        );

        DB::beginTransaction();
        try {
            Transaction::where('id', $txId)->update(['location_id' => $newLoc]);
            if ($moveStock) {
                foreach ($lines as $l) {
                    if (!empty($l->product_id) && !empty($l->variation_id) && (float) $l->quantity > 0) {
                        $this->productUtil->updateProductQuantity($oldLoc, $l->product_id, $l->variation_id, (float) $l->quantity, 0, null, false);
                        $this->productUtil->updateProductQuantity($newLoc, $l->product_id, $l->variation_id, 0, (float) $l->quantity, null, false);
                    }
                }
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error('moveSaleLocation failed: ' . $e->getMessage());
            return redirect($back)->with('error', 'Move failed: ' . $e->getMessage());
        }

        return redirect($back)->with('status', '#' . $tx->invoice_no . ' moved to ' . $loc->name . '. Snapshot saved, undo at /admin/admin-action-history.');
    }

    public function overridePaymentMethod(Request $request)
    {
        if (!self::canFixPaymentMethod()) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = (int) $request->session()->get('user.business_id');
        $back = $request->headers->get('referer') ?: route('pos.recentFeed');

        $txId = (int) $request->input('transaction_id', 0);
        $newMethod = strtolower((string) $request->input('method', ''));
        $reason = trim((string) $request->input('reason', ''));

        $allowed = ['cash', 'card'];
        if (!in_array($newMethod, $allowed, true)) {
            return redirect($back)->with('error', 'Unsupported payment method override.');
        }
        if ($txId <= 0) {
            return redirect($back)->with('error', 'Missing transaction id.');
        }

        $tx = Transaction::where('id', $txId)
            ->where('business_id', $business_id)
            ->first();
        if (!$tx) {
            return redirect($back)->with('error', 'ERP transaction not found.');
        }

        $payments = \App\TransactionPayment::where('transaction_id', $txId)
            ->get(['id', 'method', 'amount', 'card_transaction_number']);
        if ($payments->isEmpty()) {
            return redirect($back)->with('error', 'No payment rows on that transaction to override.');
        }

        // Skip work + skip snapshot if every row is already on the target
        // method — keeps the admin-history feed clean of no-op entries
        // when Sarah accidentally clicks twice.
        $needsChange = $payments->contains(fn($p) => strtolower((string) $p->method) !== $newMethod);
        if (!$needsChange) {
            return redirect($back)->with('status', '✓ Payment method already ' . strtoupper($newMethod) . ' — nothing to change.');
        }

        $now = \Carbon\Carbon::now();
        $snapshotRows = $payments->map(function ($p) use ($newMethod, $txId) {
            return [
                'transaction_payment_id' => $p->id,
                'transaction_id' => $txId,
                'old_method' => $p->method,
                'new_method' => $newMethod,
                'amount' => (float) $p->amount,
                'card_transaction_number' => $p->card_transaction_number,
            ];
        })->all();

        $snapshotKey = 'payment-method-override-' . $now->format('Y-m-d_His') . '-tx' . $txId;
        \Illuminate\Support\Facades\Storage::disk('local')->put(
            "admin-snapshots/{$snapshotKey}.json",
            json_encode([
                'timestamp' => $now->toDateTimeString(),
                'action' => 'payment-method-override',
                'business_id' => $business_id,
                'transaction_id' => $txId,
                'invoice_no' => $tx->invoice_no,
                'new_method' => $newMethod,
                'reason' => $reason !== '' ? $reason : null,
                'explained_by' => (int) auth()->id() ?: null,
                'rows' => $snapshotRows,
            ], JSON_PRETTY_PRINT)
        );

        $updated = 0;
        foreach ($payments as $p) {
            if (strtolower((string) $p->method) === $newMethod) continue;
            // Card transaction numbers are nonsense once the method
            // becomes cash; null them out to keep reports honest.
            $patch = ['method' => $newMethod, 'updated_at' => $now];
            if ($newMethod === 'cash') {
                $patch['card_transaction_number'] = null;
            }
            $count = \App\TransactionPayment::where('id', $p->id)->update($patch);
            $updated += $count;
        }

        // Drop a register-reconciliation note alongside so the audit
        // surface on recent_feed shows WHY the override happened — Sarah
        // asked for every reconciliation edit to be visibly labelled.
        if ($reason !== '') {
            try {
                self::appendCloverExplanation($business_id, [
                    'business_id' => $business_id,
                    'transaction_id' => $txId,
                    'clover_payment_id' => null,
                    'discrepancy_type' => 'no_clover',
                    'reason' => 'Payment method overridden → ' . strtoupper($newMethod) . '. ' . $reason,
                    'source' => 'register_reconciliation',
                    'explained_by' => (int) auth()->id() ?: null,
                    'created_at' => $now->toDateTimeString(),
                ]);
            } catch (\Throwable $e) {
                // Don't fail the override if note logging fails.
            }
        }

        return redirect($back)->with('status', '✓ Payment method on #' . $tx->invoice_no . ' set to ' . strtoupper($newMethod) . ' (' . $updated . ' payment row' . ($updated === 1 ? '' : 's') . ' updated). Snapshot saved — undo at /admin/admin-action-history.');
    }

    /**
     * Reset transaction_date on a single sale so backfilled Clover-only
     * rings (rung in ERP today but referring to a charge from days ago)
     * can be moved onto the correct business day. Snapshots old date to
     * admin-snapshots/ before writing — same audit pattern as the cash↔
     * card override above (Sarah's snapshot rule).
     */
    public function backdateSale(Request $request)
    {
        if (!auth()->user()->can('sell.update')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = (int) $request->session()->get('user.business_id');
        $back = $request->headers->get('referer') ?: route('pos.recentFeed');

        $txId = (int) $request->input('transaction_id', 0);
        $newDateRaw = trim((string) $request->input('new_transaction_date', ''));
        $reason = trim((string) $request->input('reason', ''));

        if ($txId <= 0 || $newDateRaw === '') {
            return redirect($back)->with('error', 'Missing transaction or date.');
        }

        try {
            $newDate = \Carbon\Carbon::parse($newDateRaw);
        } catch (\Throwable $e) {
            return redirect($back)->with('error', 'Could not parse date: ' . $newDateRaw);
        }

        $tx = Transaction::where('id', $txId)
            ->where('business_id', $business_id)
            ->first();
        if (!$tx) {
            return redirect($back)->with('error', 'ERP transaction not found.');
        }

        $oldDate = (string) $tx->transaction_date;
        $now = \Carbon\Carbon::now();

        $snapshotKey = 'sale-backdate-' . $now->format('Y-m-d_His') . '-tx' . $txId;
        \Illuminate\Support\Facades\Storage::disk('local')->put(
            "admin-snapshots/{$snapshotKey}.json",
            json_encode([
                'timestamp' => $now->toDateTimeString(),
                'action' => 'sale-backdate',
                'business_id' => $business_id,
                'transaction_id' => $txId,
                'invoice_no' => $tx->invoice_no,
                'old_transaction_date' => $oldDate,
                'new_transaction_date' => $newDate->toDateTimeString(),
                'reason' => $reason !== '' ? $reason : null,
                'changed_by' => (int) auth()->id() ?: null,
            ], JSON_PRETTY_PRINT)
        );

        $tx->transaction_date = $newDate->toDateTimeString();
        $tx->save();

        // Drop a register-reconciliation note so the audit chip surfaces
        // on recent_feed next to the sale.
        try {
            self::appendCloverExplanation($business_id, [
                'business_id' => $business_id,
                'transaction_id' => $txId,
                'clover_payment_id' => null,
                'discrepancy_type' => 'no_clover',
                'reason' => 'Sale backdated: ' . $oldDate . ' → ' . $newDate->toDateTimeString() . ($reason !== '' ? ('. ' . $reason) : ''),
                'source' => 'register_reconciliation',
                'explained_by' => (int) auth()->id() ?: null,
                'created_at' => $now->toDateTimeString(),
            ]);
        } catch (\Throwable $e) {
            // Don't fail the backdate if note logging fails.
        }

        return redirect($back)->with('status', '✓ #' . $tx->invoice_no . ' moved to ' . $newDate->format('M j · g:i a') . '. Snapshot saved — undo at /admin/admin-action-history.');
    }

    /**
     * Real-time "Clover charged something you haven't rung yet" feed for
     * the POS create page. Polled every ~30s. Returns *today's* Clover
     * payments (LA business day) that don't have a corresponding ERP
     * sell at the same location + amount.
     *
     * Sarah 2026-05-15 (Luis's idea): persistent until rung — the banner
     * stays up for every unmatched Clover swipe today, not just the last
     * 5 min, so a cashier walking away mid-shift doesn't make the nag
     * disappear without the ring going in.
     */
    public function cloverOrphansRecent(Request $request)
    {
        try {
            if (!auth()->user()->can('sell.create') && !auth()->user()->can('sell.view')) {
                return response()->json(['orphans' => []]);
            }

            $business_id = (int) $request->session()->get('user.business_id');
            $location_id = $request->get('location_id');

            // Sarah 2026-05-15: scope ERP-side errors (ERP-only sales +
            // mismatches) to the LOGGED-IN cashier so Henry doesn't see
            // Clyde's mistakes nagging him on his own POS screen. Admins
            // (Sarah / Jon / Fatteen) keep the global view for auditing.
            //
            // Jon 2026-05-17: Clover-only orphans now use STRICT per-
            // cashier scoping — employee_name first-name MUST match the
            // logged-in user's first name. Admins do not get a global
            // view here; these are operational "ring me now" todos, not
            // audit items. Blank employee_name → no match → hidden from
            // POS; morning EOD reconciliation catches anything still
            // unrung at day-end.
            $userId = (int) auth()->id();
            $isAdmin = $this->businessUtil->is_admin(auth()->user());
            $userFirst = strtolower(trim((string) (auth()->user()->first_name ?? '')));
            $orphanFirstName = function ($full) {
                $full = trim((string) $full);
                if ($full === '') return '';
                $parts = preg_split('/\s+/', $full);
                return strtolower($parts[0] ?? '');
            };

            // Scope: today in the business timezone. Persistent until the
            // ring goes in OR the day rolls over (morning reconciliation
            // catches anything still unrung at midnight).
            $tz = config('app.timezone') ?: 'America/Los_Angeles';
            $since = \Carbon\Carbon::now($tz)->startOfDay()->setTimezone(config('app.timezone'));

            // Sarah 2026-05-15: 5-min grace period. A sale rung 30s ago
            // hasn't had time for the cashier to enter the other side
            // (Clover swipe or ERP ring). Nagging within the grace
            // window creates flicker — chip appears, cashier rings the
            // other side, chip disappears on the next poll. Cleaner UX
            // to just stay silent for the first 5 min.
            $graceSeconds = 300;
            $graceCutoff  = \Carbon\Carbon::now()->subSeconds($graceSeconds);

            // Sarah 2026-05-15: matcher rewrite. Old logic ran three
            // independent loops (orphan / erp_orphan / mismatch) that
            // each picked the FIRST same-amount Clover row without
            // tracking who'd claimed what. Result: the same Clover
            // swipe got "paired" to multiple ERP sales (inflating the
            // mismatch count), and the same ERP sale showed up as
            // BOTH an orphan AND a mismatch (e.g. #18773 $51.19
            // appeared as "ERP not on Clover" AND "ERP $51.19 ·
            // Clover $48.28" on 2026-05-15). Also: no manual-match
            // honoring, no Whatnot/import filter, no refund/void
            // exclusion — all sources of phantom alerts.
            //
            // New approach mirrors recentSalesFeed's matcher:
            //   1. Drop manual matches (already reconciled).
            //   2. Pass 1 — greedy 1-to-1 EXACT pair (±1¢, same loc).
            //   3. Pass 2 — pair unclaimed ERP to unclaimed Clover
            //      within ±$5 (closest in time wins) → mismatch.
            //   4. Remaining unclaimed → real orphans.
            $cpQuery = \App\CloverPayment::where('business_id', $business_id)
                ->where('paid_at', '>=', $since)
                ->where('result', 'SUCCESS')   // skip voided/declined
                ->where('amount', '>', 0)      // skip refunds
                ->orderByDesc('paid_at')
                ->limit(200);
            // No location filter here: Pass 1b needs the other store's swipes
            // to catch wrong-store rings. Clover-only orphans are still
            // scoped to this location below.
            $cps = $cpQuery->get(['id', 'clover_payment_id', 'clover_order_id', 'amount', 'tax_cents', 'paid_at', 'location_id', 'card_type', 'card_last4', 'employee_name']);

            // ERP card sells to pair against. Half-day buffer so a Clover
            // swipe rung as a same-amount ERP sale a couple hours earlier
            // still pairs. Mirror recentSalesFeed's exclusions: drop
            // historical xlsx imports + Whatnot livestream sales (those
            // don't go through Clover and would falsely become orphans).
            $erpWindowStart = (clone $since)->subHours(12);
            $erpCardSells = Transaction::where('business_id', $business_id)
                ->where('type', 'sell')
                ->where('status', 'final')
                ->whereNull('import_source')
                ->where(function ($q) { $q->where('is_whatnot', 0)->orWhereNull('is_whatnot'); })
                // Sarah 2026-09-28: off-register / paid-online sales (web,
                // Discogs, eBay, Nick's shipments tendered all 'other') never
                // touch Clover. The EOD feed already excludes them; the POS
                // nag didn't, so Nick's shipment rings nagged Pico as "not on
                // Clover". Same filter as the recent-feed summary.
                ->whereRaw("LOWER(COALESCE(channel, '')) NOT IN ('web', 'discogs', 'ebay', 'prepaid_pickup')")
                ->whereNotExists(function ($sub) {
                    $sub->selectRaw('1')->from('contacts as oc')
                        ->whereColumn('oc.id', 'transactions.contact_id')
                        ->whereRaw("LOWER(TRIM(oc.name)) = 'website customer'");
                })
                ->where(function ($q) {
                    $q->whereNull('additional_notes')
                      ->orWhere(function ($q2) {
                          $q2->where('additional_notes', 'not like', 'Website order%')
                             ->where('additional_notes', 'not like', 'Web order%')
                             ->where('additional_notes', 'not like', 'Discogs order%')
                             ->where('additional_notes', 'not like', 'eBay order%');
                      });
                })
                ->where(function ($q) {
                    $q->whereExists(function ($sub) {
                        $sub->selectRaw('1')->from('transaction_payments as tp')
                            ->whereColumn('tp.transaction_id', 'transactions.id')
                            ->whereNotIn('tp.method', ['other', 'custom_pay_3', 'custom_pay_4']);
                    })->orWhereNotExists(function ($sub) {
                        $sub->selectRaw('1')->from('transaction_payments as tp2')
                            ->whereColumn('tp2.transaction_id', 'transactions.id');
                    });
                })
                ->where('transaction_date', '>=', $erpWindowStart)
                ->when($location_id, fn($q) => $q->where('location_id', (int) $location_id))
                ->when(!$isAdmin, fn($q) => $q->where('created_by', $userId))
                ->get(['id', 'invoice_no', 'location_id', 'final_total', 'transaction_date', 'created_by']);

            $manual = self::loadCloverManualMatches($business_id);
            $existingNotes = self::loadCloverExplanations($business_id);

            // Store-credit-adjusted expectation: a sale paid partly with store
            // credit only charges the remainder to the card on Clover. Match on
            // that remainder, not final_total, so these don't false-flag as
            // "ERP card sale not on Clover". (Mica, 2026-06-30.)
            $advCents = self::advanceCentsByTx($erpCardSells->pluck('id')->all());
            $expectedCardCents = function ($tx) use ($advCents) {
                return max(0, (int) round(((float) $tx->final_total) * 100) - (int) ($advCents[(int) $tx->id] ?? 0));
            };

            // Pre-mark manually-matched Clover rows + their ERP rows.
            $claimedCp = []; // [cp_id => true]
            $claimedTx = []; // [tx_id => true]
            foreach ($manual as $cpId => $txId) {
                $claimedCp[(int) $cpId] = true;
                $claimedTx[(int) $txId] = true;
            }

            // Helper: are these the same location? (Clover with NULL
            // location matches any ERP location — online-checkout style.)
            $sameLoc = function ($cp, $tx) {
                if (!$cp->location_id) return true;
                return (int) $cp->location_id === (int) $tx->location_id;
            };

            // Pass 1 — clean 1-to-1 pairing. For each Clover (newest
            // first), claim the unclaimed ERP same-loc within the tax
            // slop below, closest in time. Closest-time tiebreaker
            // matches the recentSalesFeed matcher's rule.
            //
            // Sarah 2026-07-03: ±1¢ was too tight. ERP and Clover compute
            // sales tax slightly differently (per-line vs per-total
            // rounding), so a real pair routinely drifts 2-3¢ apart even
            // when the customer's grand total is identical. At ±1¢ that
            // drift fell through to Pass 2 and nagged the cashier as a
            // "mismatch" — or, if the closest Clover row got claimed
            // elsewhere, surfaced as "ERP card sale not on Clover" for a
            // sale that WAS run on Clover. Align to the ±5¢ the EOD
            // reconciliation report already treats as a clean match
            // (recent_feed's mismatch threshold). Bag-fee gaps (12¢) stay
            // above this and are still handled by Pass 2's bag-fee logic.
            $taxSlopCents = 5;
            $cpTs = [];
            foreach ($cps as $cp) {
                $cpTs[$cp->id] = strtotime((string) $cp->paid_at);
            }
            $txTs = [];
            foreach ($erpCardSells as $tx) {
                $txTs[$tx->id] = strtotime((string) $tx->transaction_date);
            }
            $exactPairTxByCp = []; // [cp_id => tx_id]
            $exactPairCpByTx = []; // [tx_id => cp_id]
            foreach ($cps as $cp) {
                if (isset($claimedCp[$cp->id])) continue;
                $cpCents = (int) round($cp->amount * 100);
                // Net-of-tax alternative: HW rings pre-tax, Clover adds tax on
                // top, so the ERP card amount pairs to the Clover NET. Pico
                // (tax-inclusive, tax≈0) still pairs on gross. (Mica, 2026-06-30.)
                $cpNetCents = $cpCents - (int) ($cp->tax_cents ?? 0);
                $bestTx = null;
                $bestGap = PHP_INT_MAX;
                foreach ($erpCardSells as $tx) {
                    if (isset($claimedTx[$tx->id])) continue;
                    if (!$sameLoc($cp, $tx)) continue;
                    $txCents = $expectedCardCents($tx);
                    if (abs($cpCents - $txCents) > $taxSlopCents && abs($cpNetCents - $txCents) > $taxSlopCents) continue;
                    $gap = abs(($cpTs[$cp->id] ?? 0) - ($txTs[$tx->id] ?? 0));
                    if ($gap < $bestGap) { $bestGap = $gap; $bestTx = $tx; }
                }
                if ($bestTx) {
                    $claimedCp[$cp->id] = true;
                    $claimedTx[$bestTx->id] = true;
                    $exactPairTxByCp[$cp->id] = $bestTx->id;
                    $exactPairCpByTx[$bestTx->id] = $cp->id;
                }
            }

            // Pass 1b — wrong-store exact pairs. Sarah 2026-09-28: sales rung
            // in ERP under the wrong location (e.g. logged in with Pico as the
            // default while swiping the Hollywood terminal) matched Clover to
            // the cent within a minute but nagged as "not on Clover". The
            // money IS on Clover, so pair them here; the EOD feed still shows
            // them as "wrong store" for cleanup. Tight 15-min window so an
            // unrelated same-amount swipe at the other store can't claim it.
            foreach ($cps as $cp) {
                if (isset($claimedCp[$cp->id])) continue;
                $cpCents = (int) round($cp->amount * 100);
                $cpNetCents = $cpCents - (int) ($cp->tax_cents ?? 0);
                $bestTx = null;
                $bestGap = 900;
                foreach ($erpCardSells as $tx) {
                    if (isset($claimedTx[$tx->id])) continue;
                    $txCents = $expectedCardCents($tx);
                    if (abs($cpCents - $txCents) > $taxSlopCents && abs($cpNetCents - $txCents) > $taxSlopCents) continue;
                    $gap = abs(($cpTs[$cp->id] ?? 0) - ($txTs[$tx->id] ?? 0));
                    if ($gap <= $bestGap) { $bestGap = $gap; $bestTx = $tx; }
                }
                if ($bestTx) {
                    $claimedCp[$cp->id] = true;
                    $claimedTx[$bestTx->id] = true;
                }
            }

            // Pass 1c - split payments. Sarah 2026-09-28: Alec ran #31407
            // ($29.63) as two Clover charges ($9.88 + $19.76). Pair an
            // unclaimed ERP sale with two unclaimed same-store Clover charges
            // within 10 min of it whose sum is within the tax slop.
            foreach ($erpCardSells as $tx) {
                if (isset($claimedTx[$tx->id])) continue;
                $txCents = $expectedCardCents($tx);
                $txT = $txTs[$tx->id] ?? 0;
                $near = [];
                foreach ($cps as $cp) {
                    if (isset($claimedCp[$cp->id]) || !$sameLoc($cp, $tx)) continue;
                    if (abs(($cpTs[$cp->id] ?? 0) - $txT) > 600) continue;
                    $near[] = $cp;
                }
                $done = false;
                for ($i = 0; $i < count($near) && !$done; $i++) {
                    for ($j = $i + 1; $j < count($near) && !$done; $j++) {
                        $sum = (int) round($near[$i]->amount * 100) + (int) round($near[$j]->amount * 100);
                        if (abs($sum - $txCents) <= $taxSlopCents) {
                            $claimedTx[$tx->id] = true;
                            $claimedCp[$near[$i]->id] = true;
                            $claimedCp[$near[$j]->id] = true;
                            $done = true;
                        }
                    }
                }
            }

            // Pass 2 — MISMATCH pairing. For each unclaimed ERP card
            // sell, find the unclaimed Clover same-loc within ±$5 but
            // >1¢, closest in time. 1-to-1 so one Clover row can't
            // "explain" multiple ERP rows.
            //
            // Sarah 2026-05-15: bag-fee gap suppression. Per memory
            // (project_clover_erp_sync.md): small-cent deltas at Nivessa
            // are almost always the cashier ringing the bag fee in ERP
            // but not adding it on Clover — NOT a cashier-typo bug.
            // Skip mismatches whose diff is a near-exact multiple of
            // the bag price (1–5 bags, ±2¢ slop). Andy and other careful
            // cashiers were getting nagged for the known bag-fee gap.
            $bagPrice = 0.12; // Nivessa default per memory
            try {
                $bizDetails = $this->businessUtil->getDetails($business_id);
                $posSet = !empty($bizDetails->pos_settings) ? json_decode($bizDetails->pos_settings, true) : [];
                if (is_array($posSet) && !empty($posSet['plastic_bag_price'])) {
                    $bagPrice = (float) $posSet['plastic_bag_price'];
                }
            } catch (\Throwable $e) { /* keep default */ }
            $bagPriceCents = (int) round($bagPrice * 100);
            $isBagFeeGap = function ($deltaCents) use ($bagPriceCents) {
                if ($bagPriceCents <= 0) return false;
                for ($n = 1; $n <= 5; $n++) {
                    if (abs($deltaCents - ($n * $bagPriceCents)) <= 2) return true;
                }
                return false;
            };

            $mismatches = [];
            $graceCutoffTs = $graceCutoff->getTimestamp();
            foreach ($erpCardSells as $tx) {
                if (isset($claimedTx[$tx->id])) continue;
                // Grace period: skip ERP sales rung in the last 5 min —
                // the matching Clover swipe could still be in flight.
                if (($txTs[$tx->id] ?? 0) > $graceCutoffTs) continue;
                $txCents = $expectedCardCents($tx);
                $bestCp = null;
                $bestGap = PHP_INT_MAX;
                foreach ($cps as $cp) {
                    if (isset($claimedCp[$cp->id])) continue;
                    if (!$sameLoc($cp, $tx)) continue;
                    $cpCents = (int) round($cp->amount * 100);
                    // Gross vs net-of-tax (HW pre-tax) — whichever is closer.
                    $cpNetCents = $cpCents - (int) ($cp->tax_cents ?? 0);
                    $delta = min(abs($cpCents - $txCents), abs($cpNetCents - $txCents));
                    // Below the tax slop is a clean pair, not a mismatch —
                    // keep this lower bound in step with Pass 1 so a 2-3¢
                    // tax-rounding drift never nags the cashier. (Sarah
                    // 2026-07-03.)
                    if ($delta <= $taxSlopCents || $delta > 500) continue;
                    $gap = abs(($cpTs[$cp->id] ?? 0) - ($txTs[$tx->id] ?? 0));
                    // Time-proximity guard: don't claim a Clover swipe
                    // from a totally different hour as a "mismatch" for
                    // this sale — that's noise, not a typo. 90-minute
                    // window covers normal cashier-typo lag.
                    if ($gap > 5400) continue;
                    if ($gap < $bestGap) { $bestGap = $gap; $bestCp = $cp; }
                }
                if (!$bestCp) continue;

                // Known bag-fee gap (ERP rang the bag, Clover didn't).
                // Claim the pair so neither side leaks into orphans, but
                // don't surface it as a cashier-error mismatch. Use the closer
                // of gross / net-of-tax so the HW tax-on-top isn't mistaken for
                // a bag-fee-sized gap.
                $bestCpCents = (int) round($bestCp->amount * 100);
                $bestCpNetCents = $bestCpCents - (int) ($bestCp->tax_cents ?? 0);
                $bestDelta = min(abs($bestCpCents - $txCents), abs($bestCpNetCents - $txCents));
                if ($isBagFeeGap($bestDelta)) {
                    $claimedTx[$tx->id] = true;
                    $claimedCp[$bestCp->id] = true;
                    continue;
                }

                // Skip if cashier already left an explanation for this tx.
                $key = 'mismatch:' . (int) $tx->id . ':0';
                if (isset($existingNotes[$key])) {
                    $claimedTx[$tx->id] = true;
                    $claimedCp[$bestCp->id] = true;
                    continue;
                }

                $claimedTx[$tx->id] = true;
                $claimedCp[$bestCp->id] = true;

                $locName = ($tx->location_id && \App\BusinessLocation::where('id', $tx->location_id)->exists())
                    ? \App\BusinessLocation::where('id', $tx->location_id)->value('name')
                    : null;

                $mismatches[] = [
                    'tx_id'         => (int) $tx->id,
                    'invoice_no'    => $tx->invoice_no,
                    'erp_total'     => (float) $tx->final_total,
                    'clover_total'  => (float) $bestCp->amount,
                    'diff'          => round(((float) $bestCp->amount) - ((float) $tx->final_total), 2),
                    'age_seconds'   => max(0, \Carbon\Carbon::now()->diffInSeconds(\Carbon\Carbon::parse($tx->transaction_date))),
                    'location_id'   => (int) ($tx->location_id ?? 0) ?: null,
                    'location_name' => $locName,
                ];
            }

            // Remaining unclaimed Clover swipes → real orphans (card
            // charged, no ERP ring). Cap age at start-of-day; older rows
            // belong to yesterday's reconciliation, not today's nag.
            $orphans = [];
            foreach ($cps as $cp) {
                if (isset($claimedCp[$cp->id])) continue;
                if (!empty($location_id) && $cp->location_id && (int) $cp->location_id !== (int) $location_id) continue;
                // Only nag for today's swipes — the 12hr ERP buffer above
                // can pull in late-night Clover rows we don't want to
                // surface on the morning shift's POS.
                $cpStartTs = $cpTs[$cp->id] ?? 0;
                if ($cpStartTs && $cpStartTs < $since->getTimestamp()) continue;
                // Grace period: cashier may still be entering the ERP ring.
                if ($cpStartTs > $graceCutoffTs) continue;

                // Per-cashier scoping (Jon 2026-05-17): strict first-name
                // match against Clover employee_name. Admins included.
                // Blank/unattributed swipes are hidden from POS; the EOD
                // reconciliation report still surfaces them at day-end.
                $cpFirst = $orphanFirstName($cp->employee_name);
                if ($userFirst === '' || $cpFirst !== $userFirst) continue;

                $locName = ($cp->location_id && \App\BusinessLocation::where('id', $cp->location_id)->exists())
                    ? \App\BusinessLocation::where('id', $cp->location_id)->value('name')
                    : null;

                $orphans[] = [
                    'id'                => (int) $cp->id,
                    'clover_payment_id' => $cp->clover_payment_id,
                    'clover_order_id'   => $cp->clover_order_id,
                    'amount'            => (float) $cp->amount,
                    'pre_tax'           => round(((float) $cp->amount) - ((int) ($cp->tax_cents ?? 0)) / 100, 2),
                    'tax'               => round(((int) ($cp->tax_cents ?? 0)) / 100, 2),
                    'paid_at'           => \Carbon\Carbon::parse($cp->paid_at)->setTimezone(config('app.timezone'))->format('g:i:s a'),
                    'paid_at_iso'       => \Carbon\Carbon::parse($cp->paid_at)->toIso8601String(),
                    'age_seconds'       => max(0, \Carbon\Carbon::now()->diffInSeconds(\Carbon\Carbon::parse($cp->paid_at))),
                    'location_id'       => (int) ($cp->location_id ?? 0) ?: null,
                    'location_name'     => $locName,
                    'card_label'        => trim(($cp->card_type ? strtoupper($cp->card_type) : '') . ' ' . ($cp->card_last4 ? '••' . $cp->card_last4 : '')),
                    'employee_name'     => $cp->employee_name,
                ];
            }

            // Remaining unclaimed ERP card sells from TODAY → real ERP
            // orphans (sale rung, no Clover swipe). Skip the half-day
            // buffer rows; those were just there to absorb pairing.
            $erpOrphans = [];
            foreach ($erpCardSells as $tx) {
                if (isset($claimedTx[$tx->id])) continue;
                $txStartTs = $txTs[$tx->id] ?? 0;
                if ($txStartTs && $txStartTs < $since->getTimestamp()) continue;
                // Grace period: cashier may still be entering on Clover.
                if ($txStartTs > $graceCutoffTs) continue;
                // Fully covered by store credit — $0 hit the card, so there's
                // nothing to enter on Clover. Don't nag. (Mica, 2026-06-30.)
                if ($expectedCardCents($tx) <= 0) continue;

                $locName = ($tx->location_id && \App\BusinessLocation::where('id', $tx->location_id)->exists())
                    ? \App\BusinessLocation::where('id', $tx->location_id)->value('name')
                    : null;

                $erpOrphans[] = [
                    'kind'             => 'erp_orphan',
                    'tx_id'            => (int) $tx->id,
                    'invoice_no'       => $tx->invoice_no,
                    'amount'           => (float) $tx->final_total,
                    'transaction_date' => \Carbon\Carbon::parse($tx->transaction_date)->setTimezone(config('app.timezone'))->format('g:i:s a'),
                    'age_seconds'      => max(0, \Carbon\Carbon::now()->diffInSeconds(\Carbon\Carbon::parse($tx->transaction_date))),
                    'location_id'      => (int) ($tx->location_id ?? 0) ?: null,
                    'location_name'    => $locName,
                ];
            }

            return response()->json([
                'orphans'      => $orphans,       // Clover-only — card swiped, no ERP ring
                'erp_orphans'  => $erpOrphans,    // ERP-only card sale — no Clover swipe
                'mismatches'   => $mismatches,    // Paired but totals differ > $0.01
            ]);
        } catch (\Throwable $e) {
            \Log::warning('cloverOrphansRecent failed: ' . $e->getMessage());
            return response()->json(['orphans' => [], 'erp_orphans' => [], 'mismatches' => [], 'error' => $e->getMessage()]);
        }
    }

    public function recentRings(Request $request)
    {
        try {
            if (!auth()->user()->can('sell.create') && !auth()->user()->can('sell.view')) {
                return response()->json(['rings' => []]);
            }

            $business_id = $request->session()->get('user.business_id');
            $location_id = $request->get('location_id');
            $minutes = (int) $request->get('minutes', 30);
            if ($minutes < 5)  { $minutes = 5; }
            if ($minutes > 180){ $minutes = 180; }

            $since = \Carbon\Carbon::now()->subMinutes($minutes);

            $tx = Transaction::where('business_id', $business_id)
                ->where('type', 'sell')
                ->whereIn('status', ['final', 'draft'])
                ->whereNull('import_source')
                ->where('transaction_date', '>=', $since)
                ->when($location_id, fn($q) => $q->where('location_id', $location_id))
                ->orderByDesc('transaction_date')
                ->limit(50)
                ->get(['id', 'invoice_no', 'transaction_date', 'created_by', 'location_id']);

            if ($tx->isEmpty()) {
                return response()->json(['rings' => []]);
            }

            $txIds = $tx->pluck('id')->all();
            $userIds = $tx->pluck('created_by')->filter()->unique()->all();

            $userNameById = [];
            if (!empty($userIds)) {
                $users = User::whereIn('id', $userIds)
                    ->select('id', 'surname', 'first_name', 'last_name')
                    ->get();
                foreach ($users as $u) {
                    $name = trim(($u->surname ?? '') . ' ' . ($u->first_name ?? '') . ' ' . ($u->last_name ?? ''));
                    $userNameById[$u->id] = $name !== '' ? preg_replace('/\s+/', ' ', $name) : ('User #' . $u->id);
                }
            }

            $lines = TransactionSellLine::whereIn('transaction_id', $txIds)
                ->with(['product:id,name,sku,artist', 'variations:id,name,sub_sku,product_id'])
                ->get(['id', 'transaction_id', 'product_id', 'variation_id', 'product_name', 'product_artist', 'quantity', 'unit_price_inc_tax', 'unit_price']);

            $txById = $tx->keyBy('id');

            $rings = [];
            foreach ($lines as $line) {
                $t = $txById[$line->transaction_id] ?? null;
                if (!$t) { continue; }

                $product = $line->product;
                $variation = $line->variations;

                // Resolve a display name. Quick-add presets (Water, Soda,
                // bag fees, etc.) come through the "manual product" path —
                // no real Product row, but `product_name` is stored on the
                // sell line itself. Real product sales eager-load Product +
                // Variation; manual sales fall through to product_name.
                $name = $product ? ($product->name ?? '') : '';
                if ($variation && !empty($variation->name) && $variation->name !== 'DUMMY') {
                    $name = trim($name . ' — ' . $variation->name);
                }
                if ($name === '' && !empty($line->product_name)) {
                    $name = $line->product_name;
                }
                if ($name === '') { $name = 'Item'; }

                // Skip bag fees — they're charged on every sale, would dominate
                // the widget, and a "you just rang up a Bag Fee" warning is
                // useless noise for cashiers.
                if (stripos($name, 'bag fee') !== false) { continue; }

                // Resolve artist: real products store it on Product.artist,
                // manual rows store it on the sell line itself.
                $artist = '';
                if ($product && !empty($product->artist) && is_string($product->artist)) {
                    $artist = $product->artist;
                } elseif (!empty($line->product_artist)) {
                    $artist = $line->product_artist;
                }

                $unitPrice = $line->unit_price_inc_tax !== null
                    ? (float) $line->unit_price_inc_tax
                    : (float) $line->unit_price;

                $rings[] = [
                    'tx_id'         => (int) $t->id,
                    'invoice_no'    => $t->invoice_no,
                    'ts'            => (string) $t->transaction_date,
                    'ts_unix'       => strtotime((string) $t->transaction_date),
                    'variation_id'  => $line->variation_id ? (int) $line->variation_id : null,
                    'product_id'    => $line->product_id ? (int) $line->product_id : null,
                    'product_name'  => $name,
                    'artist'        => $artist,
                    'sku'           => $variation->sub_sku ?? ($product->sku ?? ''),
                    'quantity'      => (float) $line->quantity,
                    'unit_price'    => round($unitPrice, 2),
                    'cashier_name'  => $userNameById[$t->created_by] ?? null,
                    'created_by'    => $t->created_by ? (int) $t->created_by : null,
                    'location_id'   => (int) $t->location_id,
                ];
            }

            // Newest first
            usort($rings, fn($a, $b) => $b['ts_unix'] <=> $a['ts_unix']);

            return response()->json([
                'rings'    => $rings,
                'now_unix' => time(),
            ]);
        } catch (\Throwable $e) {
            \Log::warning('recentRings failed: ' . $e->getMessage());
            return response()->json(['rings' => []]);
        }
    }

    /**
     * Export the same data shown on /pos/recent-feed as a CSV — one row per
     * sold line item, with sale-level and Clover reconciliation columns
     * repeated so each row is self-contained for sorting/filtering in Excel.
     *
     * Self-contained query (does not share helper with recentSalesFeed) so
     * any future change to the page's matching logic can't break POS.
     */
    public function recentSalesFeedExport(Request $request)
    {
        if (!auth()->user()->can('sell.view') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $request->session()->get('user.business_id');
        // Allow a higher cap for exports than the page's 100-row dropdown.
        $limit = min((int) $request->get('limit', 30), 1000);
        $location_id = $request->get('location_id');
        $created_by = $request->get('created_by');
        $discrepancy = $request->get('discrepancy', '');
        if (!in_array($discrepancy, ['', 'mismatch', 'no_clover', 'no_erp', 'any'], true)) $discrepancy = '';

        // Sarah 2026-05-13: scope export by date/month the same way the
        // page does so an export from the monthly view returns the
        // month, not all-time. Accepts ?date= (single day), ?month=
        // (YYYY-MM), or explicit ?start_date=/?end_date=.
        $start_date = $request->get('start_date');
        $end_date   = $request->get('end_date');
        $dateStr    = $request->get('date');
        $monthStr   = $request->get('month');
        if ($monthStr && preg_match('/^\d{4}-\d{2}$/', (string) $monthStr)) {
            $tz = 'America/Los_Angeles';
            $m  = \Carbon\Carbon::createFromFormat('Y-m-d', $monthStr . '-01', $tz);
            if ($m !== false) {
                $start_date = $start_date ?: $m->copy()->startOfMonth()->format('Y-m-d');
                $end_date   = $end_date   ?: $m->copy()->endOfMonth()->format('Y-m-d');
            }
        } elseif ($dateStr && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $dateStr)) {
            $start_date = $start_date ?: $dateStr;
            $end_date   = $end_date   ?: $dateStr;
        }
        // Same widening trick the page uses: when filtering for rare
        // discrepancies, scan a bigger pool then trim post-match. Capped
        // higher than the page since exports often want the long tail.
        // Sarah 2026-05-13: when month-scoped, bump the cap so a full
        // calendar month doesn't get silently truncated to the latest
        // ~1000 rows. 30k covers the busiest store-month plus headroom.
        // Sarah 2026-07-23: any explicit date scope (single day OR month)
        // must export the FULL scope, not the page's $limit (default 30).
        // The page shows the whole day (2000 cap) but the export was still
        // capping single-day fetches at $limit, so a busy day silently
        // exported only its newest ~30 sales. Only the unscoped "recent N"
        // export (no date/month at all) still honors $limit.
        $isDateScoped  = !empty($start_date) && !empty($end_date);
        $isMonthScoped = $isDateScoped && $start_date !== $end_date;
        if ($isMonthScoped) {
            $fetchLimit = 30000;
        } elseif ($isDateScoped) {
            // Single-day scope — mirror the page's 2000-row day cap.
            $fetchLimit = 2000;
        } else {
            $fetchLimit = $discrepancy ? min(max($limit, 50) * 20, 2000) : $limit;
        }

        $sales = Transaction::where('transactions.business_id', $business_id)
            ->where('transactions.type', 'sell')
            ->where('transactions.status', 'final')
            ->whereNull('transactions.import_source')
            // Sarah 2026-05-13: exclude Whatnot livestream sales so the
            // matcher / per-store counts stop disagreeing with the day
            // totals banner (which already excludes Whatnot via the
            // erpRowsToday query). Whatnot doesn't go through Clover and
            // gets its own banner row, so leaking it into $sales just
            // inflates "ERP only" counts and per-store column totals.
            ->where(function ($q) { $q->where('transactions.is_whatnot', 0)->orWhereNull('transactions.is_whatnot'); })
            ->when($location_id, fn($q) => $q->where('transactions.location_id', $location_id))
            ->when($created_by, fn($q) => $q->where('transactions.created_by', $created_by))
            ->when($start_date, fn($q) => $q->whereDate('transactions.transaction_date', '>=', $start_date))
            ->when($end_date,   fn($q) => $q->whereDate('transactions.transaction_date', '<=', $end_date))
            ->with([
                'sell_lines' => fn($q) => $q->whereNull('parent_sell_line_id'),
                'sell_lines.product',
                'sell_lines.product.category',
                'sell_lines.product.sub_category',
                'contact',
                'location',
                'sales_person',
            ])
            ->orderByDesc('transaction_date')
            ->limit($fetchLimit)
            ->get();

        // Match Clover charges using the same heuristic as the page render:
        // same store + same amount (±$0.01) + closest-time tiebreaker, no
        // tender-method or cashier-name filter. Kept inline rather than
        // shared so a future change to the page's matching can't risk POS.
        $clover_by_transaction = [];
        $unclaimed_clover_payments = collect();
        $business_locations = BusinessLocation::forDropdown($business_id, false);
        if ($sales->isNotEmpty()) {
            $minDate = $sales->min('transaction_date');
            $maxDate = $sales->max('transaction_date');

            // Same cross-day manual-match fix as recentSalesFeed
            // (Sarah 2026-05-15): include manually-paired Clover rows
            // regardless of paid_at so the export matches what the page
            // shows.
            $manualMatches = self::loadCloverManualMatches((int) $business_id);
            $manualCpIds = array_keys($manualMatches);

            $cpRows = \App\CloverPayment::where('business_id', $business_id)
                ->where('result', 'SUCCESS')
                ->where(function ($q) use ($minDate, $maxDate, $manualCpIds) {
                    $q->where(function ($q2) use ($minDate, $maxDate) {
                        $q2->where('paid_at', '>=', \Carbon\Carbon::parse($minDate)->subDay())
                           ->where('paid_at', '<=', \Carbon\Carbon::parse($maxDate)->addDay());
                    });
                    if (!empty($manualCpIds)) {
                        $q->orWhereIn('id', $manualCpIds);
                    }
                })
                ->orderBy('paid_at')
                ->get();

            // Integer-cent comparison — matches the page render exactly.
            // Float math drops 1¢-rounding pairs (e.g. $2.19 ↔ $2.20).
            $toCents = function ($x) { return (int) round(((float) $x) * 100); };

            // Match against ALL ERP sales in the window (no cashier filter,
            // no location filter) for accurate orphan-Clover determination.
            // See recentSalesFeed for the why.
            $matchSales = Transaction::where('business_id', $business_id)
                ->where('type', 'sell')
                ->where('status', 'final')
                ->whereNull('import_source')
                ->where('transaction_date', '>=', \Carbon\Carbon::parse($minDate)->subDay())
                ->where('transaction_date', '<=', \Carbon\Carbon::parse($maxDate)->addDay())
                ->orderByDesc('transaction_date')
                ->get(['id', 'final_total', 'transaction_date', 'location_id']);

            // Store-credit-adjusted expectation (see advanceCentsByTx): match
            // Clover against the card portion, not final_total. (Mica, 2026-06-30.)
            $advCentsMatch = self::advanceCentsByTx($matchSales->pluck('id')->all());

            $claimedCpKeys = [];
            $matchedCpByTx = [];
            // Match tolerance: ±5¢ amount + ±12hr time. Sarah 2026-05-08:
            // the 30-min cap was the dominant source of false orphans —
            // Clover batch-settles overnight, so a sale rung at 11:50pm
            // gets a paid_at of 4-5am the next morning. The cpRows query
            // is already bounded to ±1 day around the ERP window, so the
            // 12hr cap is the right outer envelope.
            //
            // Matching strategy: enumerate ALL viable (sale, clover) pairs,
            // sort by score (amount-cents × 1000 + time-seconds), then claim
            // in score order. This is globally optimal — avoids the false
            // orphan case where the previous greedy newest-first ERP loop
            // had ERP B claim its best Clover early, blocking ERP A from
            // its only viable pair.
            // Sarah 2026-05-13: auto-pair tolerance ±20¢. Tight enough to
            // avoid false pairs across customers buying similar-priced
            // items at the same minute. Catches bag-fee gaps (12¢) and
            // tax-rounding (1-5¢). Anything wider — \$1.10 typos,
            // wrong-store pairs, etc. — should go through manual match
            // (see manual_erp_transaction_id on clover_payments). Pairs
            // >5¢ off still tag as "mismatch" in the view.
            $matchAmountCents = 20;
            $matchTimeWindow  = 43200;

            // Sarah 2026-05-13: honor manual matches BEFORE auto-match.
            // Manual links live in storage/app/clover-manual-matches-*.json
            // (no DB column — Sarah doesn't run migrations). A Clover
            // row appearing in the map claims its ERP sale unconditionally,
            // bypassing amount/time/store checks. $manualMatches is loaded
            // above (before the cpRows query) so cross-day manual pairs
            // get included in cpRows regardless of paid_at.
            foreach ($cpRows as $key => $cp) {
                $manualTxId = $manualMatches[(int) $cp->id] ?? null;
                if ($manualTxId) {
                    $claimedCpKeys[$key] = true;
                    $matchedCpByTx[(int) $manualTxId][] = $cp;
                }
            }

            // Index Clover rows by amount-cents so the candidate scan
            // visits only the ±5¢ neighborhood, not every Clover row.
            // Manually-claimed rows are filtered out so they don't also
            // get considered by the auto-matcher.
            // Index each Clover row under BOTH its gross amount AND its
            // net-of-tax amount. Hollywood rings sticker PRE-TAX in ERP and
            // Clover adds tax on top (see buildCloverBuckets' $useNet), so a
            // pre-tax ERP total pairs to the Clover NET, while Pico (tax-
            // inclusive, tax_cents≈0) still pairs on gross. Indexing both means
            // the candidate scan finds the swipe on whichever basis matches —
            // never removes a working gross match, only adds net ones.
            // (Mica, 2026-06-30 — #22447: ERP card $40.70 vs Clover $44.67 gross
            // / $40.70 net.)
            $cpByCents = [];
            foreach ($cpRows as $key => $cp) {
                if (isset($claimedCpKeys[$key])) continue;
                $grossC = $toCents($cp->amount);
                $cpByCents[$grossC][] = $key;
                $taxC = (int) ($cp->tax_cents ?? 0);
                if ($taxC > 0) {
                    $netC = $grossC - $taxC;
                    if ($netC !== $grossC) { $cpByCents[$netC][] = $key; }
                }
            }

            // Pre-compute LA-correct epochs for every Clover row once.
            // paid_at strings in the DB are in config('app.timezone') —
            // strtotime() would interpret them as PHP-default-TZ (LA),
            // which silently subtracts 12.5h on Kolkata-stored values and
            // blows the ±12h match window, surfacing every charge as a
            // Clover-only orphan. (Sarah 2026-05-11.)
            $cpTsByKey = [];
            foreach ($cpRows as $key => $cp) {
                $cpTsByKey[$key] = self::parseCloverPaidAtLa($cp)->getTimestamp();
            }

            $candidates = [];
            foreach ($matchSales as $sale) {
                $erTs    = strtotime((string) $sale->transaction_date);
                $erCents = max(0, $toCents($sale->final_total) - (int) ($advCentsMatch[(int) $sale->id] ?? 0));
                $erLoc   = (int) $sale->location_id;
                for ($d = -$matchAmountCents; $d <= $matchAmountCents; $d++) {
                    foreach (($cpByCents[$erCents + $d] ?? []) as $key) {
                        $cp = $cpRows[$key];
                        // Sarah 2026-05-11: require explicit same-store
                        // match. Allowing null cp.location_id to pair
                        // across any store was false-pairing Pico
                        // orphans to Hollywood cash test rings.
                        if ((int) ($cp->location_id ?? 0) !== $erLoc) continue;
                        $timeDelta = abs(($cpTsByKey[$key] ?? 0) - $erTs);
                        if ($timeDelta > $matchTimeWindow) continue;
                        // Sarah 2026-05-13: in month mode, force pairings
                        // to stay within the same LA calendar day (or the
                        // next morning for batch-settlement carryover).
                        // Daily view doesn't need this because its data
                        // pool is already scoped to one day; month mode
                        // was letting greedy matching cross day boundaries
                        // and orphaning correct same-day pairs.
                        if (isset($is_month_mode) && $is_month_mode) {
                            $saleDay = date('Y-m-d', $erTs);
                            $cpDay   = date('Y-m-d', (int) ($cpTsByKey[$key] ?? 0));
                            if ($saleDay !== $cpDay) {
                                $dayDiff = strtotime($cpDay) - strtotime($saleDay);
                                if ($dayDiff <= 0 || $dayDiff > 86400) continue;
                            }
                        }
                        $candidates[] = [
                            'sale_id' => $sale->id,
                            'cp_key'  => $key,
                            'score'   => abs($d) * 1000 + $timeDelta,
                        ];
                    }
                }
            }
            usort($candidates, fn($a, $b) => $a['score'] <=> $b['score']);
            // Sarah 2026-05-13: seed $claimedSaleIds with any sale IDs
            // already manually paired above, so the auto-matcher won't
            // try to re-pair them with another Clover charge.
            $claimedSaleIds = [];
            foreach ($matchedCpByTx as $manualTxId => $_) {
                $claimedSaleIds[$manualTxId] = true;
            }
            foreach ($candidates as $c) {
                if (isset($claimedCpKeys[$c['cp_key']])) continue;
                if (isset($claimedSaleIds[$c['sale_id']])) continue;
                $claimedCpKeys[$c['cp_key']]    = true;
                $claimedSaleIds[$c['sale_id']]  = true;
                $matchedCpByTx[$c['sale_id']][] = $cpRows[$c['cp_key']];
            }

            // Split-payment second pass — mirror of recentSalesFeed so the CSV
            // reconciles split sales (two Clover swipes on one ERP ring) the
            // same way the page does. See the page's block for the rationale.
            $splitCardCount = self::cardLineCountByTx($matchSales->pluck('id')->all());
            foreach ($matchSales as $sale) {
                $sid = (int) $sale->id;
                if (isset($claimedSaleIds[$sid])) continue;
                if ((int) ($splitCardCount[$sid] ?? 0) < 2) continue;

                $erLoc   = (int) $sale->location_id;
                $erTs    = strtotime((string) $sale->transaction_date);
                $erCents = max(0, $toCents($sale->final_total) - (int) ($advCentsMatch[$sid] ?? 0));

                $pool = [];
                foreach ($cpRows as $key => $cp) {
                    if (isset($claimedCpKeys[$key])) continue;
                    if ((int) ($cp->location_id ?? 0) !== $erLoc) continue;
                    if (abs(($cpTsByKey[$key] ?? 0) - $erTs) > $matchTimeWindow) continue;
                    $pool[] = $key;
                }
                if (count($pool) < 2) continue;

                $bestPair = null;
                $bestGap  = 6;
                for ($i = 0; $i < count($pool); $i++) {
                    $ki = $pool[$i];
                    $ci = $cpRows[$ki];
                    $grossI = $toCents($ci->amount);
                    $netI   = $grossI - (int) ($ci->tax_cents ?? 0);
                    for ($j = $i + 1; $j < count($pool); $j++) {
                        $kj = $pool[$j];
                        $cj = $cpRows[$kj];
                        $grossJ = $toCents($cj->amount);
                        $netJ   = $grossJ - (int) ($cj->tax_cents ?? 0);
                        $gap = min(
                            abs(($grossI + $grossJ) - $erCents),
                            abs(($netI + $netJ) - $erCents)
                        );
                        if ($gap < $bestGap) {
                            $bestGap  = $gap;
                            $bestPair = [$ki, $kj];
                        }
                    }
                }
                if ($bestPair === null) continue;

                foreach ($bestPair as $key) {
                    $claimedCpKeys[$key] = true;
                    $matchedCpByTx[$sid][] = $cpRows[$key];
                }
                $claimedSaleIds[$sid] = true;
            }

            foreach ($matchedCpByTx as $txId => $payments) {
                $payments = collect($payments);
                $clover_by_transaction[$txId] = [
                    'amount_cents' => (int) $payments->sum('amount_cents'),
                    'tip_cents'    => (int) $payments->sum('tip_cents'),
                    'tax_cents'    => (int) $payments->sum('tax_cents'),
                    'cards'        => $payments->map(function ($p) {
                        $brand = $p->card_type ? strtoupper($p->card_type) : '';
                        $last4 = $p->card_last4 ? '****' . $p->card_last4 : '';
                        return trim($brand . ' ' . $last4);
                    })->filter()->unique()->values()->all(),
                ];
            }

            $unclaimed_clover_payments = $cpRows->reject(function ($cp, $key) use ($claimedCpKeys) {
                return isset($claimedCpKeys[$key]);
            })->values();
        }

        [$cashier_for_orphan, $cashierNameById] = $this->inferOrphanCloverCashierMaps(
            (int) $business_id,
            $unclaimed_clover_payments
        );

        if ($discrepancy === 'no_erp') {
            $sales = collect();
        } elseif ($discrepancy !== '') {
            $toCentsFilter = function ($x) { return (int) round(((float) $x) * 100); };
            // Store-credit-adjusted expectation: compare Clover to the card
            // portion (final_total − store credit), not the full total.
            $advCentsExport = self::advanceCentsByTx($sales->pluck('id')->all());
            $sales = $sales->filter(function ($sale) use ($clover_by_transaction, $discrepancy, $toCentsFilter, $advCentsExport) {
                $info = $clover_by_transaction[$sale->id] ?? null;
                $expectedCents = max(0, $toCentsFilter($sale->final_total) - (int) ($advCentsExport[(int) $sale->id] ?? 0));
                $isNoClover = $info === null && $expectedCents > 0;
                // Compare against gross OR net-of-tax (HW pre-tax), whichever fits.
                $gapCents = $info === null ? PHP_INT_MAX : min(
                    abs((int) $info['amount_cents'] - $expectedCents),
                    abs(((int) $info['amount_cents'] - (int) ($info['tax_cents'] ?? 0)) - $expectedCents)
                );
                // Sarah 2026-07-03: within 15¢ = reconciled (bag fee / tax dust).
                $isMismatch = $info !== null && $gapCents > 15;
                if ($discrepancy === 'mismatch')   return $isMismatch;
                if ($discrepancy === 'no_clover')  return $isNoClover;
                if ($discrepancy === 'any')        return $isMismatch || $isNoClover;
                return true;
            })->values();
            // Sarah 2026-07-23: only cap the unscoped "recent N" export.
            // A date/month-scoped export must return every discrepant sale in
            // the window, not just the newest $limit of them.
            if (!$isDateScoped) {
                $sales = $sales->take($limit)->values();
            }
        }

        // Mirror the page: include orphan Clover charges in the export when
        // the filter doesn't explicitly exclude them. 'mismatch' and
        // 'no_clover' are ERP-side filters, so suppress orphans there.
        $includeOrphanClover = in_array($discrepancy, ['', 'any', 'no_erp'], true);
        $orphanCloverForExport = $includeOrphanClover ? $unclaimed_clover_payments : collect();

        $filename = 'recent-sales-feed-' . date('Y-m-d_His') . '.csv';
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ];

        // Store-credit-adjusted Clover expectation per exported sale (see the
        // page matcher). Used for the clover_mismatch column so store-credit
        // and HW pre-tax sales don't read as bogus mismatches.
        $advCentsCsv = self::advanceCentsByTx($sales->pluck('id')->all());

        return response()->stream(function () use ($sales, $clover_by_transaction, $orphanCloverForExport, $business_locations, $cashier_for_orphan, $cashierNameById, $advCentsCsv) {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'date', 'time', 'invoice_no', 'store', 'customer', 'cashier',
                'item', 'artist', 'product_name', 'category', 'sub_category', 'is_manual',
                'qty', 'unit_price', 'line_discount', 'line_total',
                'sale_total_erp', 'sale_discount', 'payment_status',
                'clover_charged', 'clover_tax', 'clover_tip', 'clover_cards', 'clover_mismatch',
            ]);

            foreach ($sales as $sale) {
                $dt = \Carbon\Carbon::parse($sale->transaction_date);
                $customer = optional($sale->contact)->name ?: 'Walk-In Customer';
                $store = optional($sale->location)->name ?: '';
                $cashier = optional($sale->sales_person)->user_full_name;
                $cashier = $cashier ? trim($cashier) : '';
                if ($cashier === '') {
                    $cashier = trim((string) (optional($sale->sales_person)->username ?? ''));
                }
                $saleTotal = (float) $sale->final_total;
                $saleDiscount = (float) ($sale->discount_amount ?? 0);

                $cloverInfo = $clover_by_transaction[$sale->id] ?? null;
                $cloverCharged = $cloverInfo ? number_format($cloverInfo['amount_cents'] / 100, 2, '.', '') : '';
                $cloverTax = $cloverInfo && $cloverInfo['tax_cents'] > 0 ? number_format($cloverInfo['tax_cents'] / 100, 2, '.', '') : '';
                $cloverTip = $cloverInfo && $cloverInfo['tip_cents'] > 0 ? number_format($cloverInfo['tip_cents'] / 100, 2, '.', '') : '';
                $cloverCards = $cloverInfo ? implode(' / ', $cloverInfo['cards']) : '';
                $cloverMismatch = '';
                if ($cloverInfo) {
                    // Integer-cent comparison — same basis as the page matcher:
                    // expected = final_total − store credit, compared to gross OR
                    // net-of-tax (HW pre-tax), whichever is closer.
                    $expectedCents = max(0, (int) round($saleTotal * 100) - (int) ($advCentsCsv[(int) $sale->id] ?? 0));
                    $grossCents = (int) $cloverInfo['amount_cents'];
                    $netCents   = $grossCents - (int) ($cloverInfo['tax_cents'] ?? 0);
                    $gap = min(abs($grossCents - $expectedCents), abs($netCents - $expectedCents));
                    $cloverMismatch = $gap > 1 ? 'yes' : 'no';
                }

                $lines = $sale->sell_lines;
                if ($lines->isEmpty()) {
                    fputcsv($out, [
                        $dt->format('Y-m-d'), $dt->format('H:i:s'), $sale->invoice_no,
                        $store, $customer, $cashier,
                        '(no items)', '', '', '', '', '',
                        '', '', '', '',
                        number_format($saleTotal, 2, '.', ''),
                        number_format($saleDiscount, 2, '.', ''),
                        ucfirst(str_replace('_', ' ', $sale->payment_status ?? '')),
                        $cloverCharged, $cloverTax, $cloverTip, $cloverCards, $cloverMismatch,
                    ]);
                    continue;
                }

                foreach ($lines as $line) {
                    $product = $line->product;
                    $baseName = $product->name ?? ($line->product_name ?? 'Manual item');
                    $artist = null;
                    if ($product && !empty($product->artist) && is_string($product->artist)) {
                        $artist = $product->artist;
                    } elseif (!empty($line->product_artist)) {
                        $artist = $line->product_artist;
                    }
                    $item = $artist ? ($artist . ' - ' . $baseName) : $baseName;
                    $isManual = empty($product);
                    $catName = optional($product)->category->name ?? '';
                    $subCatName = optional($product)->sub_category->name ?? '';
                    $qty = (float) $line->quantity;
                    $unit = (float) ($line->unit_price_inc_tax ?: $line->unit_price);
                    $lineDisc = 0;
                    if (!empty($line->line_discount_amount)) {
                        $lineDisc = $line->line_discount_type === 'percentage'
                            ? ($unit * $line->line_discount_amount / 100)
                            : (float) $line->line_discount_amount;
                    }
                    $lineTotal = ($unit - $lineDisc) * $qty;

                    fputcsv($out, [
                        $dt->format('Y-m-d'), $dt->format('H:i:s'), $sale->invoice_no,
                        $store, $customer, $cashier,
                        $item, $artist ?: '', $baseName, $catName, $subCatName, $isManual ? 'yes' : 'no',
                        rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.'),
                        number_format($unit, 2, '.', ''),
                        number_format($lineDisc, 2, '.', ''),
                        number_format($lineTotal, 2, '.', ''),
                        number_format($saleTotal, 2, '.', ''),
                        number_format($saleDiscount, 2, '.', ''),
                        ucfirst(str_replace('_', ' ', $sale->payment_status ?? '')),
                        $cloverCharged, $cloverTax, $cloverTip, $cloverCards, $cloverMismatch,
                    ]);
                }
            }

            // Orphan Clover charges — Clover terminal payments that didn't
            // pair to any ERP sale. Each one gets a single self-contained
            // row with sale-side columns blank and clover_mismatch='orphan'
            // so Sarah can sort/filter to them in Excel.
            foreach ($orphanCloverForExport as $cp) {
                $cpDt = \Carbon\Carbon::parse($cp->paid_at);
                $cpStore = $cp->location_id && isset($business_locations[$cp->location_id])
                    ? $business_locations[$cp->location_id]
                    : '';
                $cpAmount = (float) $cp->amount;
                $cpAmountStr = number_format($cpAmount, 2, '.', '');
                $cpTax = (int) ($cp->tax_cents ?? 0);
                $cpTip = (int) ($cp->tip_cents ?? 0);
                $cpBrand = $cp->card_type ? strtoupper($cp->card_type) : '';
                $cpLast4 = $cp->card_last4 ? '****' . $cp->card_last4 : '';
                $cpCardLabel = trim($cpBrand . ' ' . $cpLast4);
                $cpInvoice = !empty($cp->clover_payment_id) ? ('CLOVER:' . $cp->clover_payment_id) : ('CLOVER:#' . $cp->id);
                $cpCashierId = $cashier_for_orphan[$cp->id] ?? null;
                $cpCashier = $cpCashierId ? (($cashierNameById[$cpCashierId] ?? '') . ' (logged in)') : '';

                fputcsv($out, [
                    $cpDt->format('Y-m-d'), $cpDt->format('H:i:s'), $cpInvoice,
                    $cpStore, '', $cpCashier,
                    '(Clover charge — no ERP sale)', '', '', '', '', '',
                    '', '', '', $cpAmountStr,
                    '',
                    '',
                    'clover orphan',
                    $cpAmountStr,
                    $cpTax > 0 ? number_format($cpTax / 100, 2, '.', '') : '',
                    $cpTip > 0 ? number_format($cpTip / 100, 2, '.', '') : '',
                    $cpCardLabel,
                    'orphan',
                ]);
            }

            fclose($out);
        }, 200, $headers);
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function create()
    {
        $business_id = request()->session()->get('user.business_id');

        if (!(auth()->user()->can('superadmin') || auth()->user()->can('sell.create') || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module') && auth()->user()->can('repair.create')))) {
            abort(403, 'Unauthorized action.');
        }

        //Check if subscribed or not, then check for users quota
        if (!$this->moduleUtil->isSubscribed($business_id)) {
            return $this->moduleUtil->expiredResponse(action('HomeController@index'));
        } elseif (!$this->moduleUtil->isQuotaAvailable('invoices', $business_id)) {
            return $this->moduleUtil->quotaExpiredResponse('invoices', $business_id, action('SellPosController@index'));
        }
        
        //like:repair
        $sub_type = request()->get('sub_type');

        // Auto-close stale cash registers (no activity for 6+ hours) before checking for open register.
        // This helps ensure users are prompted for cash in hand again when they return after a long gap.
        try {
            $this->cashRegisterUtil->autoCloseInactiveRegisters(6);
        } catch (\Exception $e) {
            \Log::error('Auto close cash registers failed: ' . $e->getMessage());
        }

        // Sarah 2026-05-13: handover-confirm gate. If this cashier's shift
        // was auto-closed when the next cashier took over the drawer,
        // route them to the confirm screen. They can't ring sales until
        // they acknowledge the handover + explain why they didn't close.
        // closing_amount stays locked (the next cashier's count is
        // authoritative — this cashier wasn't there to count).
        try {
            $handover = \App\CashRegister::where('business_id', $business_id)
                ->where('user_id', auth()->user()->id)
                ->where('status', 'close')
                ->where('closing_note', 'like', \App\Http\Controllers\HandoverConfirmController::MARKER . '%')
                ->orderBy('id', 'desc')
                ->first();
            if ($handover) {
                return redirect('/cash-register/handover-confirm/' . $handover->id);
            }
        } catch (\Throwable $e) {
            \Log::warning('handover-confirm gate failed: ' . $e->getMessage());
        }

        // Sarah 2026-05-13: force-close gate for the cashier's OWN prior-day
        // open shift (no handover happened — they just left and nobody
        // took over). They hit the regular close form on next login and
        // can't ring sales until they record their closing count + safe
        // drop themselves.
        try {
            $todayStartUtc = \Carbon\Carbon::now('America/Los_Angeles')->startOfDay()->copy()->setTimezone(config('app.timezone'));
            $priorShift = \App\CashRegister::where('business_id', $business_id)
                ->where('user_id', auth()->user()->id)
                ->where('status', 'open')
                ->where('created_at', '<', $todayStartUtc->toDateTimeString())
                ->orderBy('id', 'desc')
                ->first();
            if ($priorShift) {
                // Sarah 2026-06-21: don't force a midnight cash count on an
                // ACTIVE overnight shift. Night cashiers (e.g. Willy, 7:30pm–1am+)
                // open before midnight and keep ringing past it — the calendar
                // date rolling over shouldn't make them count the drawer
                // mid-shift. Only treat a prior-day open register as abandoned
                // (and force the close) when it's actually gone idle; a shift
                // with recent activity is live, so let them keep ringing on it.
                // Truly abandoned prior-day shifts are still swept by
                // autoCloseInactiveRegisters(6) / autoCloseStaleOpenRegisters(12).
                $lastActivity = $this->cashRegisterUtil->getLastActivityAt($priorShift);
                $isLiveOvernight = $lastActivity->greaterThan(\Carbon::now()->subHours(6));
                if (!$isLiveOvernight) {
                    $opened = \Carbon::parse($priorShift->created_at)
                        ->setTimezone('America/Los_Angeles')->format('M j, g:i A');
                    return redirect('/cash-register/close-register/' . $priorShift->id)
                        ->with('status', [
                            'success' => 0,
                            'msg' => "You didn't close your shift from {$opened}. Count the drawer and record the closing cash + safe drop before starting a new shift.",
                        ]);
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('prior-shift-close gate failed: ' . $e->getMessage());
        }

        // Nivessa: only the Cashier duty runs a register. Anyone who picked a
        // non-cashier duty (Warehouse / Discogs / Admin) — or who holds a
        // non-cashier role — proceeds without being forced to open a register
        // / count the drawer. They can still use the POS for lookups & rings.
        $non_cashier_roles = ['Admin', 'Discogs', 'Warehouse'];
        $user_roles = array_map(function ($role) {
            return explode('#', $role)[0];
        }, auth()->user()->getRoleNames()->toArray());
        $skip_register = !\App\Services\TimeClockService::isRegisterDuty(session('pos_duty'))
            || count(array_intersect($non_cashier_roles, $user_roles)) > 0;

        // Manager duty (Sarah 10/13) skips the drawer count, so with no open
        // register a Manager is sent to switch to Cashier instead of opening
        // one here. Same rule as before: no register, no ringing. If a cashier
        // already has a drawer open at the manager's store, countOpenedRegister
        // counts it and the manager rings on that drawer, no count needed.
        if (!$skip_register && session('pos_duty') === 'manager' && $this->cashRegisterUtil->countOpenedRegister() == 0) {
            return redirect()->action('SellPosController@managerNeedsRegister');
        }

        //Check if there is a open register, if no then redirect to Create Register screen.
        if (!$skip_register && $this->cashRegisterUtil->countOpenedRegister() == 0) {
            return redirect()->action('CashRegisterController@create', ['sub_type' => $sub_type]);
        }

        $register_details = $this->cashRegisterUtil->getCurrentCashRegister(auth()->user()->id)
            ?: $this->cashRegisterUtil->sharedStoreRegisterForManager();
        view()->share('cross_store_msg', $this->crossStoreRingMessage(request()));

        $walk_in_customer = $this->contactUtil->getWalkInCustomer($business_id);
        $walk_in_display_name = 'Ask for phone # to look up rewards account';
        
        $business_details = $this->businessUtil->getDetails($business_id);
        $taxes = TaxRate::forBusinessDropdown($business_id, true, true);

        $payment_lines[] = $this->dummyPaymentLine;

        $default_location = !empty($register_details) && !empty($register_details->location_id) ? BusinessLocation::findOrFail($register_details->location_id) : null;

        $business_locations = BusinessLocation::forDropdown($business_id, false, true);
        $bl_attributes = $business_locations['attributes'];
        $business_locations = $business_locations['locations'];

        //set first location as default locaton
        if (empty($default_location)) {
            foreach ($business_locations as $id => $name) {
                $default_location = BusinessLocation::findOrFail($id);
                break;
            }
        }

        $payment_types = $this->productUtil->payment_types(null, true, $business_id);
        
        // Add Clover payment option if configured
        $cloverService = new \App\Services\CloverService();
        if ($cloverService->isConfigured()) {
            $payment_types['clover'] = 'Clover';
        }

        //Shortcuts
        $shortcuts = json_decode($business_details->keyboard_shortcuts, true);
        $pos_settings = empty($business_details->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business_details->pos_settings, true);
        
        $commsn_agnt_setting = $business_details->sales_cmsn_agnt;
        $commission_agent = [];
        if ($commsn_agnt_setting == 'user') {
            $commission_agent = User::forDropdown($business_id, false);
        } elseif ($commsn_agnt_setting == 'cmsn_agnt') {
            $commission_agent = User::saleCommissionAgentsDropdown($business_id, false);
        }

        //If brands, category are enabled then send else false.
        $categories = (request()->session()->get('business.enable_category') == 1) ? Category::catAndSubCategories($business_id) : false;
        $categoriesForDropdown = Category::forDropdown($business_id, 'product');
        $brands = (request()->session()->get('business.enable_brand') == 1) ? Brands::forDropdown($business_id)
                    ->prepend(__('lang_v1.all_brands'), 'all') : false;

        $change_return = $this->dummyPaymentLine;

        $types = Contact::getContactTypes();
        $customer_groups = CustomerGroup::forDropdown($business_id);

        //Accounts
        $accounts = [];
        if ($this->moduleUtil->isModuleEnabled('account')) {
            $accounts = Account::forDropdown($business_id, true, false, true);
        }
        
        //Selling Price Group Dropdown
        $price_groups = SellingPriceGroup::forDropdown($business_id);

        $default_price_group_id = !empty($default_location->selling_price_group_id) && array_key_exists($default_location->selling_price_group_id, $price_groups) ? $default_location->selling_price_group_id : null;

        //Types of service
        $types_of_service = [];
        if ($this->moduleUtil->isModuleEnabled('types_of_service')) {
            $types_of_service = TypesOfService::forDropdown($business_id);
        }

        $shipping_statuses = $this->transactionUtil->shipping_statuses();

        $default_datetime = $this->businessUtil->format_date('now', true);

        $featured_products = !empty($default_location) ? $default_location->getFeaturedProducts() : [];

        //pos screen view from module
        $pos_module_data = $this->moduleUtil->getModuleData('get_pos_screen_view', ['sub_type' => $sub_type, 'job_sheet_id' => request()->get('job_sheet_id')]);
        $invoice_layouts = InvoiceLayout::forDropdown($business_id);

        $invoice_schemes = InvoiceScheme::forDropdown($business_id);
        $default_invoice_schemes = InvoiceScheme::getDefault($business_id);

        $edit_discount = auth()->user()->can('edit_product_discount_from_pos_screen');
        $edit_price = auth()->user()->can('edit_product_price_from_pos_screen');

        //Added check because $users is of no use if enable_contact_assign if false
        $users = config('constants.enable_contact_assign') ? User::forDropdown($business_id, false, false, false, true) : [];

        // Active percentage discounts matching preset names (Senior, Military, Student, Senior Citizens, Archer promo) for POS discount modal
        $discount_presets = Discount::where('business_id', $business_id)
            ->where('is_active', 1)
            ->where('discount_type', 'percentage')
            ->whereIn('name', ['Senior Discount', 'Military Discount', 'Student Discount', 'Senior Citizens Discount', 'Archer Promo'])
            ->get(['id', 'name', 'discount_type', 'discount_amount']);

        $manual_item_price_rules = ManualItemPriceRule::where('business_id', $business_id)
            ->where('is_active', 1)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['label', 'keywords', 'price', 'category_id', 'sub_category_id', 'artist']);

        return view('sale_pos.create')
            ->with(compact(
                'edit_discount',
                'edit_price',
                'business_locations',
                'bl_attributes',
                'business_details',
                'taxes',
                'payment_types',
                'walk_in_customer',
                'walk_in_display_name',
                'payment_lines',
                'default_location',
                'shortcuts',
                'commission_agent',
                'categories',
                'brands',
                'pos_settings',
                'change_return',
                'types',
                'customer_groups',
                'accounts',
                'price_groups',
                'types_of_service',
                'default_price_group_id',
                'shipping_statuses',
                'default_datetime',
                'featured_products',
                'sub_type',
                'pos_module_data',
                'invoice_schemes',
                'default_invoice_schemes',
                'invoice_layouts',
                'users',
                'categoriesForDropdown',
                'discount_presets',
                'manual_item_price_rules'
            ));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\Response
     */
    /**
     * Message to show when this computer is at one store (known store
     * network) but the sale would go to the other store's register. Null
     * when fine or unknown. Never throws, so the POS can't break on it.
     */
    protected function crossStoreRingMessage(Request $request): ?string
    {
        try {
            $business_id = (int) $request->session()->get('user.business_id');
            $ip = \App\Services\TimeClockService::clientIp($request);
            $here = \App\Services\TimeClockService::resolveStore($business_id, $ip, []);
            if (($here['verify'] ?? '') !== 'ip' || empty($here['location_id'])) {
                return null;
            }
            $hereId = (int) $here['location_id'];
            $register = $this->cashRegisterUtil->registerForCurrentUserPayments();
            $saleLoc = (int) (!empty($register->location_id) ? $register->location_id : $request->input('location_id'));
            $stores = \App\Services\TimeClockService::stores($business_id);
            if (!$saleLoc || $saleLoc === $hereId || !isset($stores[$saleLoc])) {
                return null;
            }
            $user = auth()->user();
            \Log::warning("POS cross-store ring blocked: user {$user->id} ip {$ip} at store {$hereId}, sale store {$saleLoc}");
            return 'This ' . $stores[$hereId]['name'] . ' computer is still logged in as '
                . trim($user->first_name . ' ' . $user->last_name) . ', who has the ' . $stores[$saleLoc]['name']
                . ' register open. Log out, then log in with your own name.';
        } catch (\Throwable $e) {
            \Log::warning('crossStoreRingMessage failed: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Customer paid cash and said "keep the change". The extra stays in the
     * drawer as store money, so log it as cash on this sale's register
     * (keeps the drawer count right at close) and note it on the sale.
     * Sale total, tax and revenue are not changed. Never blocks the sale.
     */
    private function recordKeptChange($transaction, $payments, $kept_change)
    {
        try {
            $amount = round((float) $this->transactionUtil->num_uf($kept_change ?? 0), 2);
            if ($amount <= 0 || $amount > 100) {
                return;
            }
            foreach ((array) $payments as $payment) {
                if (!is_array($payment) || (isset($payment['is_return']) && $payment['is_return'] == 1)) {
                    continue;
                }
                if ((float) $this->transactionUtil->num_uf($payment['amount'] ?? 0) != 0 && ($payment['method'] ?? '') !== 'cash') {
                    return; // only an all-cash sale can have kept change
                }
            }
            $register = $this->cashRegisterUtil->registerForCurrentUserPayments();
            if (!empty($register)) {
                $register->cash_register_transactions()->save(new \App\CashRegisterTransaction([
                    'amount' => $amount,
                    'pay_method' => 'cash',
                    'type' => 'credit',
                    'transaction_type' => 'sell',
                    'transaction_id' => $transaction->id,
                ]));
            }
            $note = 'Customer kept the change: $' . number_format($amount, 2) . ' (store money, in the drawer)';
            $transaction->staff_note = trim(($transaction->staff_note ? $transaction->staff_note . ' | ' : '') . $note);
            $transaction->save();
        } catch (\Throwable $e) {
            \Log::warning('kept change record failed: ' . $e->getMessage());
        }
    }

    public function store(Request $request)
    {
        if (!auth()->user()->can('sell.create') && !auth()->user()->can('direct_sell.access') && !auth()->user()->can('so.create') ) {
            abort(403, 'Unauthorized action.');
        }

        $is_direct_sale = false;
        if (!empty($request->input('is_direct_sale'))) {
            $is_direct_sale = true;
        }
        $pos_submit_token_claimed = null;

        // Nivessa: only the Cashier duty runs a register. A non-cashier duty
        // (Warehouse / Discogs / Admin) — or a non-cashier role — doesn't block
        // the ring on an open drawer. Mirrors the skip_register exemption in
        // create() — without this, the sale POST gets redirected to the register
        // screen and silently fails (AJAX expects JSON, gets a 302 to HTML).
        $non_cashier_roles = ['Admin', 'Discogs', 'Warehouse'];
        $user_roles = array_map(function ($role) {
            return explode('#', $role)[0];
        }, auth()->user()->getRoleNames()->toArray());
        $skip_register = !\App\Services\TimeClockService::isRegisterDuty(session('pos_duty'))
            || count(array_intersect($non_cashier_roles, $user_roles)) > 0;

        //Check if there is a open register, if no then redirect to Create Register screen.
        if (!$is_direct_sale && !$skip_register && session('pos_duty') === 'manager' && $this->cashRegisterUtil->countOpenedRegister() == 0) {
            $msg = 'To ring sales, switch to Cashier and count the drawer.';
            if ($request->ajax() || $request->expectsJson()) {
                return response()->json(['success' => 0, 'msg' => $msg]);
            }
            return redirect()->action('SellPosController@managerNeedsRegister');
        }
        if (!$is_direct_sale && !$skip_register && $this->cashRegisterUtil->countOpenedRegister() == 0) {
            return redirect()->action('CashRegisterController@create');
        }

        // Sarah 2026-11-16: on 11/13 the Pico computer was still signed in as
        // Andy from his Thursday close, so Pico sales went into his Hollywood
        // register. Refuse a sale when this computer is on one store's network
        // and the register (or chosen store) belongs to the other store.
        if (!$is_direct_sale) {
            $cross = $this->crossStoreRingMessage($request);
            if ($cross !== null) {
                return response()->json(['success' => 0, 'msg' => $cross]);
            }
        }

        try {
            $input = $request->except('_token');

            $input['is_quotation'] = 0;
            //status is send as quotation from Add sales screen.
            if ($input['status'] == 'quotation') {
                $input['status'] = 'draft';
                $input['is_quotation'] = 1;
                $input['sub_status'] = 'quotation';
            } else if ($input['status'] == 'proforma') {
                $input['status'] = 'draft';
                $input['sub_status'] = 'proforma';
            }

            // Sarah 2026-08-06: Discogs and Whatnot sales are tax-exempt at
            // the register — those platforms collect/remit sales tax on their
            // own, so the POS must never add store sales tax on top. Null the
            // order tax rate here, before calculateInvoiceTotal() runs, so the
            // sale is stored with tax_id null / tax_amount 0 and a tax-free
            // final total. pos.js zeroes the on-screen tax to match; this
            // server-side guard is the authoritative source of truth.
            if (in_array($input['channel'] ?? null, ['discogs', 'whatnot'], true) || !empty($input['is_whatnot'])) {
                $input['tax_rate_id'] = null;
            }

            //Add change return
            $change_return = $this->dummyPaymentLine;
            if (!empty($input['payment']['change_return'])) {
                $change_return = $input['payment']['change_return'];
                unset($input['payment']['change_return']);
            }
            
            //Check Customer credit limit
            $is_credit_limit_exeeded = $this->transactionUtil->isCustomerCreditLimitExeeded($input);

            if ($is_credit_limit_exeeded !== false) {
                $credit_limit_amount = $this->transactionUtil->num_f($is_credit_limit_exeeded, true);
                $output = [
                    'success' => 0,
                    'msg' => __('lang_v1.cutomer_credit_limit_exeeded', ['credit_limit' => $credit_limit_amount])
                ];

                if (!$is_direct_sale) {
                    return $output;
                } else {
                    return redirect()
                        ->action('SellController@index')
                        ->with('status', $output);
                }
            }

            if (!empty($input['products'])) {
                $business_id = $request->session()->get('user.business_id');

                //Check if subscribed or not, then check for users quota
                if (!$this->moduleUtil->isSubscribed($business_id)) {
                    return $this->moduleUtil->expiredResponse();
                } elseif (!$this->moduleUtil->isQuotaAvailable('invoices', $business_id)) {
                    return $this->moduleUtil->quotaExpiredResponse('invoices', $business_id, action('SellPosController@index'));
                }
        
                $user_id = $request->session()->get('user.id');

                $discount = [
                    'discount_type' => $input['discount_type'],
                    'discount_amount' => $input['discount_amount']
                ];

                $invoice_total = $this->productUtil->calculateInvoiceTotal($input['products'], $input['tax_rate_id'], $discount);

                // Cart-vs-saved check (2026-11-08, receipt #35045): if the
                // screen total is more than the items that actually reached
                // the server, a cart row was lost on the way (two rows sharing
                // a products[N] index). Logged, never blocks the sale.
                try {
                    $postedTotal = (float) $this->transactionUtil->num_uf($input['final_total'] ?? 0);
                    $extras = (float) $this->transactionUtil->num_uf($input['shipping_charges'] ?? 0)
                        + (float) $this->transactionUtil->num_uf($input['packing_charge'] ?? 0)
                        + (float) $this->transactionUtil->num_uf($input['round_off_amount'] ?? 0);
                    $gap = round($postedTotal - ((float) $invoice_total['final_total'] + $extras), 2);
                    if ($gap > 0.50) {
                        \Log::warning('POS cart/saved total mismatch', [
                            'gap' => $gap,
                            'posted_final_total' => $postedTotal,
                            'computed_total' => (float) $invoice_total['final_total'],
                            'row_count' => count($input['products']),
                            'location_id' => $input['location_id'] ?? null,
                            'user_id' => $request->session()->get('user.id'),
                        ]);
                    }
                } catch (\Throwable $e) {
                    // never block a sale on this check
                }

                // Duplicate-ring guard (Sarah 2026-07-03): if this cashier
                // already rang an identical-total FINAL sale at this location
                // in the last 60s and hasn't confirmed, ask "you just rang
                // this — ring it again?" instead of silently making a second
                // one. Soft confirm, NOT a block: two customers can each buy
                // the same $6 record within a minute, so the cashier can
                // always say yes. The front-end resubmits with dup_ok=1.
                try {
                    if (!$is_direct_sale
                        && ($input['status'] ?? '') === 'final'
                        && empty($request->input('dup_ok'))) {
                        $dup_cents = (int) round(((float) $invoice_total['final_total']) * 100);
                        $dup_tx = Transaction::where('business_id', $business_id)
                            ->where('type', 'sell')
                            ->where('status', 'final')
                            ->where('created_by', $user_id)
                            ->where('location_id', $input['location_id'])
                            ->where('created_at', '>=', \Carbon\Carbon::now()->subSeconds(60))
                            ->whereRaw('ROUND(final_total * 100) = ?', [$dup_cents])
                            ->orderByDesc('id')
                            ->first(['id']);
                        if ($dup_tx) {
                            // Pull the item names off the sale they just rang so
                            // the cashier can recognize the possible duplicate.
                            $dup_names = \DB::table('transaction_sell_lines as tsl')
                                ->leftJoin('products as p', 'p.id', '=', 'tsl.product_id')
                                ->where('tsl.transaction_id', $dup_tx->id)
                                ->orderBy('tsl.id')
                                ->pluck('p.name')
                                ->filter()
                                ->values()
                                ->all();
                            $dup_items = '';
                            if (!empty($dup_names)) {
                                $dup_items = implode(', ', array_slice($dup_names, 0, 4))
                                    . (count($dup_names) > 4 ? ', …' : '');
                            }
                            $dup_amt = $this->transactionUtil->num_f($invoice_total['final_total'], true);
                            $dup_msg = $dup_items !== ''
                                ? ('You just rang this less than a minute ago: ' . $dup_items
                                    . ' (' . $dup_amt . '). Ring it again?')
                                : ('You just rang an identical sale (' . $dup_amt
                                    . ') less than a minute ago. Ring it again?');
                            return [
                                'success' => 0,
                                'duplicate_confirm' => 1,
                                'msg' => $dup_msg,
                            ];
                        }
                    }
                } catch (\Throwable $e) {
                    // Guard must never block a sale — log and continue.
                    \Log::warning('POS duplicate-ring guard skipped: ' . $e->getMessage());
                }

                // One cart = one sale (Sarah 2026-11-24): claim this cart's
                // submit token before saving. A second Cash/Card click or a
                // retry of the same cart gets "already saved" instead of a
                // second sale (extra stock off, extra points, credit spent
                // twice). See App\Services\PosSubmitGuard.
                if (!$is_direct_sale && ($input['status'] ?? '') === 'final') {
                    $claim = \App\Services\PosSubmitGuard::claim($request->input('pos_submit_token'), $business_id, $user_id);
                    if (is_object($claim)) {
                        return \App\Services\PosSubmitGuard::duplicateResponse($claim);
                    }
                    if ($claim === true) {
                        $pos_submit_token_claimed = $request->input('pos_submit_token');
                    }
                }

                DB::beginTransaction();

                if (empty($request->input('transaction_date'))) {
                    $input['transaction_date'] =  \Carbon::now();
                } else {
                    $input['transaction_date'] = $this->productUtil->uf_date($request->input('transaction_date'), true);
                }

                if ($is_direct_sale) {
                    $input['is_direct_sale'] = 1;
                }

                // Set commission agent
                $input['commission_agent'] = !empty($request->input('commission_agent')) ? $request->input('commission_agent') : null;
                $commsn_agnt_setting = $request->session()->get('business.sales_cmsn_agnt');
                if ($commsn_agnt_setting == 'logged_in_user') {
                    $input['commission_agent'] = $user_id;
                }

                if (isset($input['exchange_rate']) && $this->transactionUtil->num_uf($input['exchange_rate']) == 0) {
                    $input['exchange_rate'] = 1;
                }

                //Customer group details
                $contact_id = $request->get('contact_id', null);
                $cg = $this->contactUtil->getCustomerGroup($business_id, $contact_id);
                $input['customer_group_id'] = (empty($cg) || empty($cg->id)) ? null : $cg->id;
                
                // Note: Employee discount is now applied manually via button in POS
                // Removed automatic application to allow manual control

                //set selling price group id
                $price_group_id = $request->has('price_group') ? $request->input('price_group') : null;

                //If default price group for the location exists
                $price_group_id = $price_group_id == 0 && $request->has('default_price_group') ? $request->input('default_price_group') : $price_group_id;

                $input['is_suspend'] = isset($input['is_suspend']) && 1 == $input['is_suspend']  ? 1 : 0;
                if ($input['is_suspend']) {
                    $input['sale_note'] = !empty($input['additional_notes']) ? $input['additional_notes'] : null;
                }

                //Generate reference number
                if (!empty($input['is_recurring'])) {
                    //Update reference count
                    $ref_count = $this->transactionUtil->setAndGetReferenceCount('subscription');
                    $input['subscription_no'] = $this->transactionUtil->generateReferenceNumber('subscription', $ref_count);
                }

                if (!empty($request->input('invoice_scheme_id'))) {
                    $input['invoice_scheme_id'] = $request->input('invoice_scheme_id');
                }

                //Types of service
                if ($this->moduleUtil->isModuleEnabled('types_of_service')) {
                    $input['types_of_service_id'] = $request->input('types_of_service_id');
                    $price_group_id = !empty($request->input('types_of_service_price_group')) ? $request->input('types_of_service_price_group') : $price_group_id;
                    $input['packing_charge'] = !empty($request->input('packing_charge')) ?
                    $this->transactionUtil->num_uf($request->input('packing_charge')) : 0;
                    $input['packing_charge_type'] = $request->input('packing_charge_type');
                    $input['service_custom_field_1'] = !empty($request->input('service_custom_field_1')) ?
                    $request->input('service_custom_field_1') : null;
                    $input['service_custom_field_2'] = !empty($request->input('service_custom_field_2')) ?
                    $request->input('service_custom_field_2') : null;
                    $input['service_custom_field_3'] = !empty($request->input('service_custom_field_3')) ?
                    $request->input('service_custom_field_3') : null;
                    $input['service_custom_field_4'] = !empty($request->input('service_custom_field_4')) ?
                    $request->input('service_custom_field_4') : null;
                    $input['service_custom_field_5'] = !empty($request->input('service_custom_field_5')) ?
                    $request->input('service_custom_field_5') : null;
                    $input['service_custom_field_6'] = !empty($request->input('service_custom_field_6')) ?
                    $request->input('service_custom_field_6') : null;
                }

                if ($request->input('additional_expense_value_1') != '') {
                    $input['additional_expense_key_1'] = $request->input('additional_expense_key_1');
                    $input['additional_expense_value_1'] = $request->input('additional_expense_value_1');
                }

                if ($request->input('additional_expense_value_2') != '') {
                    $input['additional_expense_key_2'] = $request->input('additional_expense_key_2');
                    $input['additional_expense_value_2'] = $request->input('additional_expense_value_2');
                }

                if ($request->input('additional_expense_value_3') != '') {
                    $input['additional_expense_key_3'] = $request->input('additional_expense_key_3');
                    $input['additional_expense_value_3'] = $request->input('additional_expense_value_3');
                }

                if ($request->input('additional_expense_value_4') != '') {
                    $input['additional_expense_key_4'] = $request->input('additional_expense_key_4');
                    $input['additional_expense_value_4'] = $request->input('additional_expense_value_4');
                }

                $input['selling_price_group_id'] = $price_group_id;

                if ($this->transactionUtil->isModuleEnabled('tables')) {
                    $input['res_table_id'] = request()->get('res_table_id');
                }
                if ($this->transactionUtil->isModuleEnabled('service_staff')) {
                    $input['res_waiter_id'] = request()->get('res_waiter_id');
                }

                //upload document
                $input['document'] = $this->transactionUtil->uploadFile($request, 'sell_document', 'documents');

                $transaction = $this->transactionUtil->createSellTransaction($business_id, $input, $invoice_total, $user_id);

                //Upload Shipping documents
                Media::uploadMedia($business_id, $transaction, $request, 'shipping_documents', false, 'shipping_document');

                $this->transactionUtil->createOrUpdateSellLines($transaction, $input['products'], $input['location_id']);
                
                $change_return['amount'] = $input['change_return'] ?? 0;
                $change_return['is_return'] = 1;

                $input['payment'][] = $change_return;

                $is_credit_sale = isset($input['is_credit_sale']) && $input['is_credit_sale'] == 1 ? true : false;

                if (!$transaction->is_suspend && !empty($input['payment']) && !$is_credit_sale) {
                    $this->transactionUtil->createOrUpdatePaymentLines($transaction, $input['payment']);
                }

                // Store credit applied without advance payment line (e.g. user clicked "Use Store Credit" then "Cash")
                $store_credit_used = $this->transactionUtil->num_uf($request->input('store_credit_used_amount', 0));
                if ($store_credit_used > 0 && !empty($contact_id)) {
                    $has_advance = false;
                    foreach ($input['payment'] ?? [] as $p) {
                        if (!empty($p['is_return'])) {
                            continue;
                        }
                        if (!empty($p['method']) && $p['method'] == 'advance') {
                            $has_advance = true;
                            break;
                        }
                    }
                    if (!$has_advance) {
                        $contact = \App\Contact::find($contact_id);
                        if ($contact) {
                            $this->transactionUtil->updateContactBalance($contact, $store_credit_used, 'deduct');

                            // Structured redemption row so this spend is auditable
                            // per customer + per employee (previously it only lowered
                            // the balance with no linked record). Idempotent per sale
                            // so re-saving/editing a sale doesn't double-count.
                            try {
                                if (\Illuminate\Support\Facades\Schema::hasTable('store_credit_logs')
                                    && \Illuminate\Support\Facades\Schema::hasColumn('store_credit_logs', 'transaction_id')) {
                                    \App\StoreCreditLog::where('transaction_id', (int) $transaction->id)
                                        ->where('source', 'redeem')->delete();
                                    \App\StoreCreditLog::create([
                                        'business_id' => (int) $contact->business_id,
                                        'contact_id' => (int) $contact->id,
                                        'user_id' => auth()->id(),
                                        'source' => 'redeem',
                                        'amount' => -1 * (float) $store_credit_used,
                                        'balance_after' => (float) $contact->balance,
                                        'reason' => 'store credit used on sale ' . ($transaction->invoice_no ?? ('#' . $transaction->id)),
                                        'transaction_id' => (int) $transaction->id,
                                    ]);
                                }
                            } catch (\Exception $e) {
                                \Log::warning('store_credit_logs redeem write failed: ' . $e->getMessage());
                            }
                        }
                    }
                }

                // Check for final and do some processing.
                if ($input['status'] == 'final') {
                    // Send payment to Clover if Clover payment method is used
                    if (!empty($input['payment'])) {
                        foreach ($input['payment'] as $payment) {
                            if (!empty($payment['method']) && $payment['method'] == 'clover' && !empty($payment['amount'])) {
                                try {
                                    $cloverService = new \App\Services\CloverService();
                                    if ($cloverService->isConfigured()) {
                                        $cloverResult = $cloverService->sendPayment($payment['amount'], $transaction->invoice_no ?? 'TEMP-' . $transaction->id);
                                        if (!$cloverResult['success']) {
                                            \Log::warning('Clover payment failed: ' . ($cloverResult['msg'] ?? 'Unknown error'));
                                        }
                                    }
                                } catch (\Exception $e) {
                                    \Log::error('Clover payment error: ' . $e->getMessage());
                                }
                            }
                        }
                    }
                    
                    // Update customer loyalty information
                    if (!empty($input['contact_id'])) {
                        $this->updateCustomerLoyalty($input['contact_id'], $business_id, $transaction->final_total);

                        // Sarah 2026-07-17: cumulative store-credit reward. The
                        // service recomputes this customer's running qualifying
                        // spend from their sales (this one included — already
                        // persisted above) and grants any newly-earned bracket.
                        // Store credit used is subtracted inside the service.
                        $this->grantSpendReward($transaction);
                    }
                    
                    // Update product sale dates
                    $this->updateProductSaleDates($transaction);
                    
                    // Update product stock
                    $oversell_adjusted = 0; // # of lines floored at 0 (sold over count)
                    foreach ($input['products'] as $product) {
                        if ($product['product_id'] == 'manual') {
                            continue;
                        }

                        $decrease_qty = $this->productUtil->num_uf($product['quantity']);

                        if (!empty($product['base_unit_multiplier'])) {
                            $decrease_qty = $decrease_qty * $product['base_unit_multiplier'];
                        }

                        if ($product['enable_stock']) {
                            $this->productUtil->decreaseProductQuantity(
                                $product['product_id'],
                                $product['variation_id'],
                                $input['location_id'],
                                $decrease_qty
                            );
                        }

                        $variation_location_d = VariationLocationDetails::where('variation_id', $product['variation_id'])
                            ->where('product_id', $product['product_id'])
                            ->where('location_id', $input['location_id'])
                            ->first();

                        // Sarah 2026-07-06: never let a checkout leave stock
                        // negative. If we just sold more than the system counted
                        // (physical copies not all in the system), floor at 0 and
                        // log that inventory was auto-adjusted at checkout, so the
                        // discrepancy is recorded rather than shown as a misleading
                        // negative. Guarded so it can never break the sell flow.
                        if ($product['enable_stock'] && !empty($variation_location_d) && $variation_location_d->qty_available < 0) {
                            try {
                                $over_by = abs((float) $variation_location_d->qty_available);
                                $variation_location_d->qty_available = 0;
                                $variation_location_d->save();
                                $oversell_adjusted++;
                                \Illuminate\Support\Facades\Storage::disk('local')->append(
                                    'oversell-adjustments-' . \Carbon\Carbon::now()->format('Y-m') . '.jsonl',
                                    json_encode([
                                        'at' => \Carbon\Carbon::now()->toDateTimeString(),
                                        'invoice_no' => $transaction->invoice_no ?? null,
                                        'transaction_id' => $transaction->id ?? null,
                                        'location_id' => $input['location_id'],
                                        'product_id' => $product['product_id'],
                                        'variation_id' => $product['variation_id'],
                                        'sold_over_by' => $over_by,
                                        'cashier_id' => auth()->id(),
                                    ])
                                );
                            } catch (\Throwable $e) {
                                \Log::warning('oversell floor/log failed: ' . $e->getMessage());
                            }
                        }

                        // var_dump($variation_location_d);die;
                        if (!$product['enable_stock'] && (empty($variation_location_d) || $variation_location_d == 0)) {
                            $this->productUtil->updateProductQuantity2(
                                $input['location_id'],
                                $product['product_id'],
                                $product['variation_id'],
                                $decrease_qty,
                                0,
                                null,
                                false
                            );
                        }

                        if ($product['product_type'] == 'combo') {
                            //Decrease quantity of combo as well.
                            $this->productUtil->decreaseProductQuantityCombo(
                                $product['combo'],
                                $input['location_id']
                            );
                        }
                    }

                    // Surface the checkout stock auto-adjustment on the sale
                    // itself (staff note) so it's visible, not just in the log.
                    if ($oversell_adjusted > 0) {
                        try {
                            $adj_note = 'Stock auto-adjusted at checkout: ' . $oversell_adjusted . ' item(s) sold over the system count (floored to 0).';
                            $transaction->staff_note = trim(($transaction->staff_note ? $transaction->staff_note . ' | ' : '') . $adj_note);
                            $transaction->save();
                        } catch (\Throwable $e) {
                            \Log::warning('oversell staff_note failed: ' . $e->getMessage());
                        }
                    }

                    // Add payments to Cash Register
                    if (!$is_direct_sale && !$transaction->is_suspend && !empty($input['payment']) && !$is_credit_sale) {
                        $this->cashRegisterUtil->addSellPayments($transaction, $input['payment']);
                        $this->recordKeptChange($transaction, $input['payment'], $request->input('kept_change'));
                    }

                    // Update payment status
                    $payment_status = $this->transactionUtil->updatePaymentStatus($transaction->id, $transaction->final_total);

                    $transaction->payment_status = $payment_status;

                    if ($request->session()->get('business.enable_rp') == 1 && !empty($input['contact_id'])) {
                        $redeemed = !empty($input['rp_redeemed']) ? $input['rp_redeemed'] : 0;
                        $this->transactionUtil->updateCustomerRewardPoints($input['contact_id'], $transaction->rp_earned, 0, $redeemed);
                    }

                    // Allocate the quantity from purchase and add mapping of
                    // Purchase & sell lines in
                    // Transaction_sell_lines_purchase_lines table
                    $business_details = $this->businessUtil->getDetails($business_id);
                    $pos_settings = empty($business_details->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business_details->pos_settings, true);

                    $business = [
                        'id' => $business_id,
                        'accounting_method' => $request->session()->get('business.accounting_method'),
                        'location_id' => $input['location_id'],
                        'pos_settings' => $pos_settings
                    ];

                    $this->transactionUtil->mapPurchaseSell($business, $transaction->sell_lines, 'purchase');

                    // Consignment: if any sold line is a consigned record,
                    // accrue the artist's % cut into the payable ledger.
                    // Guarded so a consignment hiccup can never break a sale.
                    try {
                        \App\Http\Controllers\ConsignmentController::settleSale($business_id, $transaction);
                    } catch (\Throwable $e) {
                        \Log::error('Consignment settle hook failed: ' . $e->getMessage());
                    }

                    //Auto send notification
                    $whatsapp_link = $this->notificationUtil->autoSendNotification($business_id, 'new_sale', $transaction, $transaction->contact);
                }

                if (!empty($transaction->sales_order_ids)) {
                    $this->transactionUtil->updateSalesOrderStatus($transaction->sales_order_ids);
                }

                $this->moduleUtil->getModuleData('after_sale_saved', ['transaction' => $transaction, 'input' => $input]);

                Media::uploadMedia($business_id, $transaction, $request, 'documents');

                $this->transactionUtil->activityLog($transaction, 'added');

                // Capture any line where the cashier rang a price different from
                // the variation's sticker price. Cashier-edit-price is enabled
                // for all roles now (no managers on the floor); this audit log
                // lets Sarah eyeball the overrides at /admin/pos-overrides.
                try {
                    $this->logPosPriceOverrides($transaction, $input['products'] ?? []);
                } catch (\Exception $e) {
                    \Log::warning('pos_price_override_log_failed: ' . $e->getMessage());
                }

                // Gift card sold at the register: activate the card (code the
                // cashier typed from the code sheet) for the amount rung up.
                try {
                    $this->activateSoldGiftCards($transaction, $input['products'] ?? []);
                } catch (\Exception $e) {
                    \Log::warning('pos_gift_card_activate_failed: ' . $e->getMessage());
                }

                // Store the tax this sale actually charged. The default
                // order-tax math applies the rate to tax-exempt lines too
                // (gift cards, bag fee), which inflated the tax report.
                try {
                    $discountForTax = 0.0;
                    if (!empty($transaction->discount_amount)) {
                        $discountForTax = $transaction->discount_type === 'percentage'
                            ? round(((float) $transaction->total_before_tax) * ((float) $transaction->discount_amount) / 100, 2)
                            : (float) $transaction->discount_amount;
                    }
                    $taxCharged = $this->receiptTaxCharged($transaction, $discountForTax);
                    if ((float) $transaction->tax_amount - $taxCharged > 0.005) {
                        $transaction->tax_amount = $taxCharged;
                        $transaction->save();
                    }
                } catch (\Exception $e) {
                    \Log::warning('pos_tax_amount_correct_failed: ' . $e->getMessage());
                }

                // Paid with a gift card: take the amount off the card.
                try {
                    $this->redeemGiftCardPayments($transaction, $input['payment'] ?? []);
                } catch (\Exception $e) {
                    \Log::warning('pos_gift_card_redeem_failed: ' . $e->getMessage());
                }

                DB::commit();

                if ($pos_submit_token_claimed !== null) {
                    \App\Services\PosSubmitGuard::markSaved($pos_submit_token_claimed, $transaction->id);
                    $pos_submit_token_claimed = null;
                }

                // Time clock (Sarah 2026-10-13): the network a finalized sale
                // is rung from is the store's; learn it for the clock's store
                // check. Cache-throttled, never throws, never blocks the sale.
                try {
                    if (($transaction->status ?? '') === 'final' && empty($is_direct_sale)) {
                        \App\Services\TimeClockService::notePosIp($request, $transaction->location_id, $request->session()->get('user.id'));
                    }
                } catch (\Throwable $e) {
                    \Log::info('time clock pos ip note failed: ' . $e->getMessage());
                }

                // Paid with a nivessa.com gift card: the sale is committed, so
                // take the money off the card on the website. If the website
                // can't be reached, giftcards:settle-online retries it.
                $gift_card_warning = '';
                try {
                    $gift_card_warning = \App\Services\OnlineGiftCards::settleSale((int) $transaction->id);
                } catch (\Throwable $e) {
                    \Log::warning('pos_online_gift_card_settle_failed: ' . $e->getMessage());
                }

                // Basement event on this sale: hold the slot on nivessa.com and
                // put it on the Events page. basement:sync retries failures.
                $basement_note = '';
                try {
                    $basement_note = \App\Services\BasementEvents::saleSaved($transaction, $input['products'] ?? []);
                } catch (\Throwable $e) {
                    \Log::warning('pos_basement_event_failed: ' . $e->getMessage());
                }

                // Nivessa (real-time stock): the sale is committed, so push its
                // stock changes to nivessa.com now — the storefront updates in
                // seconds instead of on the website's nightly POS stock sync.
                // Fire-and-forget with a short timeout; a slow/down website never
                // blocks the register, and the nightly sync is the backstop if a
                // push is missed. Only FINAL sells push (drafts don't move stock).
                try {
                    (new \App\Services\NivessaStockNotifier())->notifySale($transaction);
                } catch (\Throwable $e) {
                    \Log::info('nivessa_stock_push_failed (store): ' . $e->getMessage());
                }

                // Nivessa (Jon 2026-07-03): the sale is COMMITTED now.
                // Everything below — receipt render, print redirect,
                // whatsapp link — is post-commit garnish. Previously a
                // throw in any of it (e.g. a Blade render error in
                // receiptContent) fell into the shared catch() below and
                // returned success:0, so the cashier saw "something went
                // wrong" on a sale that had ALREADY saved, refreshed, and
                // re-rang it — creating a duplicate ERP sale that then
                // reads as "ERP card sale not on Clover". Guard it so a
                // post-commit failure never reports the sale as failed.
                $output = ['success' => 1, 'msg' => trans("sale.pos_sale_added"), 'receipt' => ''];
                try {
                    if ($request->input('is_save_and_print') == 1) {
                        $url = $this->transactionUtil->getInvoiceUrl($transaction->id, $business_id);
                        return redirect()->to($url . '?print_on_load=true');
                    }

                    $msg = trans("sale.pos_sale_added");
                    $receipt = '';
                    $invoice_layout_id = $request->input('invoice_layout_id');
                    $print_invoice = false;

                    if (!$is_direct_sale) {
                        if ($input['status'] == 'draft') {
                            $msg = trans("sale.draft_added");

                            if ($input['is_quotation'] == 1) {
                                $msg = trans("lang_v1.quotation_added");
                                $print_invoice = true;
                            }
                        } elseif ($input['status'] == 'final') {
                            $print_invoice = true;
                        }
                    }

                    if ($transaction->is_suspend == 1 && empty($pos_settings['print_on_suspend'])) {
                        $print_invoice = false;
                    }

                    if (!auth()->user()->can("print_invoice")) {
                        $print_invoice = false;
                    }

                    if ($print_invoice) {
                        $receipt = $this->receiptContent($business_id, $input['location_id'], $transaction->id, null, false, true, $invoice_layout_id);
                    }

                    if ($gift_card_warning !== '') {
                        $msg .= ' ' . $gift_card_warning;
                    }
                    if ($basement_note !== '') {
                        $msg .= ' ' . $basement_note;
                    }
                    $output = ['success' => 1, 'msg' => $msg, 'receipt' => $receipt ];
                    $output['transaction_id'] = $transaction->id ?? null;
                    // The default Walk-In Customer contact isn't a real customer —
                    // don't pre-fill its stored email/mobile into the receipt
                    // prompt, or every anonymous walk-in sale shows the same
                    // number/address as if it belonged to that customer.
                    $receiptContact = optional($transaction->contact);
                    $isWalkInContact = (bool) $receiptContact->is_default;
                    $output['customer_email'] = $isWalkInContact ? null : $receiptContact->email;
                    $output['customer_phone'] = $isWalkInContact ? null : $receiptContact->mobile;

                    if (!empty($whatsapp_link)) {
                        $output['whatsapp_link'] = $whatsapp_link;
                    }
                } catch (\Throwable $post) {
                    // Sale is saved; just couldn't build the receipt/print.
                    // Return success so the cashier does NOT re-ring.
                    \Log::warning('POS post-commit step failed (sale #' . ($transaction->id ?? '?') . ' already saved): ' . $post->getMessage());
                }
            } else {
                $output = [
                    'success' => 0,
                    'msg' => trans("messages.something_went_wrong")
                ];
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            if ($pos_submit_token_claimed !== null) {
                \App\Services\PosSubmitGuard::release($pos_submit_token_claimed);
            }
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            $msg = trans("messages.something_went_wrong");
                
            if (get_class($e) == \App\Exceptions\PurchaseSellMismatch::class) {
                $msg = $e->getMessage();
            }
            if (get_class($e) == \App\Exceptions\AdvanceBalanceNotAvailable::class) {
                $msg = $e->getMessage();
            }

            $output = [
                'success' => 0,
                'msg' => $msg,
                'error_details' => $e->getMessage(),
                'error_file' => $e->getFile(),
                'error_line' => $e->getLine()
            ];
        }

        if (!$is_direct_sale) {
            return $output;
        } else {
            if ($input['status'] == 'draft') {
                if (isset($input['is_quotation']) && $input['is_quotation'] == 1) {
                    return redirect()
                        ->action('SellController@getQuotations')
                        ->with('status', $output);
                } else {
                    return redirect()
                        ->action('SellController@getDrafts')
                        ->with('status', $output);
                }
            } elseif ($input['status'] == 'quotation') {
                return redirect()
                    ->action('SellController@getQuotations')
                    ->with('status', $output);
            } elseif (isset($input['type']) && $input['type'] == 'sales_order') {
                return redirect()
                    ->action('SalesOrderController@index')
                    ->with('status', $output);
            } else {
                if (!empty($input['sub_type']) && $input['sub_type'] == 'repair') {
                    $redirect_url = $input['print_label'] == 1 ? action('\Modules\Repair\Http\Controllers\RepairController@printLabel', [$transaction->id]) : action('\Modules\Repair\Http\Controllers\RepairController@index');
                    return redirect($redirect_url)
                        ->with('status', $output);
                }
                return redirect()
                    ->action('SellController@index')
                    ->with('status', $output);
            }
        }
    }

    /**
     * Returns the content for the receipt
     *
     * @param  int  $business_id
     * @param  int  $location_id
     * @param  int  $transaction_id
     * @param string $printer_type = null
     *
     * @return array
     */
    private function receiptContent(
        $business_id,
        $location_id,
        $transaction_id,
        $printer_type = null,
        $is_package_slip = false,
        $from_pos_screen = true,
        $invoice_layout_id = null
    ) { 
        $output = ['is_enabled' => false,
                    'print_type' => 'browser',
                    'html_content' => null,
                    'printer_config' => [],
                    'data' => []
                ];


        $business_details = $this->businessUtil->getDetails($business_id);
        $location_details = BusinessLocation::find($location_id);
        
        if ($from_pos_screen && $location_details->print_receipt_on_invoice != 1) {
            return $output;
        }
        //Check if printing of invoice is enabled or not.
        //If enabled, get print type.
        $output['is_enabled'] = false;

        $invoice_layout_id = !empty($invoice_layout_id) ? $invoice_layout_id : $location_details->invoice_layout_id;
        $invoice_layout = $this->businessUtil->invoiceLayout($business_id, $invoice_layout_id);

        //Check if printer setting is provided.
        $receipt_printer_type = is_null($printer_type) ? $location_details->receipt_printer_type : $printer_type;

        $receipt_details = $this->transactionUtil->getReceiptDetails($transaction_id, $location_id, $invoice_layout, $business_details, $location_details, $receipt_printer_type);

        $currency_details = [
            'symbol' => $business_details->currency_symbol,
            'thousand_separator' => $business_details->thousand_separator,
            'decimal_separator' => $business_details->decimal_separator,
        ];
        $receipt_details->currency = $currency_details;
        
        if ($is_package_slip) {
            $output['html_content'] = view('sale_pos.receipts.packing_slip', compact('receipt_details'))->render();
            return $output;
        }

        $output['print_title'] = $receipt_details->invoice_no;
        //If print type browser - return the content, printer - return printer config data, and invoice format config
        if ($receipt_printer_type == 'printer') {
            $output['print_type'] = 'printer';
            $output['printer_config'] = $this->businessUtil->printerConfig($business_id, $location_details->printer_id);
            $output['data'] = $receipt_details;
        } else {
            $layout = !empty($receipt_details->design) ? 'sale_pos.receipts.' . $receipt_details->design : 'sale_pos.receipts.classic';

            $output['html_content'] = view($layout, compact('receipt_details'))->render();
        }
        
        return $output;
    }

    /**
     * Display the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function show($id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function edit($id)
    {
        $business_id = request()->session()->get('user.business_id');

        if (!(auth()->user()->can('superadmin') || auth()->user()->can('sell.update') || ($this->moduleUtil->hasThePermissionInSubscription($business_id, 'repair_module') && auth()->user()->can('repair.update')))) {
            abort(403, 'Unauthorized action.');
        }

        //Check if the transaction can be edited or not.
        $edit_days = request()->session()->get('business.transaction_edit_days');
        if (!$this->transactionUtil->canBeEdited($id, $edit_days)) {
            return back()
                ->with('status', ['success' => 0,
                    'msg' => __('messages.transaction_edit_not_allowed', ['days' => $edit_days])]);
        }

        //Check if there is a open register, if no then redirect to Create Register screen.
        if ($this->cashRegisterUtil->countOpenedRegister() == 0) {
            return redirect()->action('CashRegisterController@create');
        }
        
        //Check if return exist then not allowed
        if ($this->transactionUtil->isReturnExist($id)) {
            return back()->with('status', ['success' => 0,
                    'msg' => __('lang_v1.return_exist')]);
        }

        $walk_in_customer = $this->contactUtil->getWalkInCustomer($business_id);
        $walk_in_display_name = 'Ask for phone # to look up rewards account';
        
        $business_details = $this->businessUtil->getDetails($business_id);

        $taxes = TaxRate::forBusinessDropdown($business_id, true, true);

        $transaction = Transaction::where('business_id', $business_id)
                            ->where('type', 'sell')
                            ->with(['price_group', 'types_of_service'])
                            ->findorfail($id);

        $location_id = $transaction->location_id;
        $business_location = BusinessLocation::find($location_id);
        $payment_types = $this->productUtil->payment_types($business_location, true);
        
        // Add Clover payment option if configured
        $cloverService = new \App\Services\CloverService();
        if ($cloverService->isConfigured()) {
            $payment_types['clover'] = 'Clover';
        }
        $location_printer_type = $business_location->receipt_printer_type;
        $sell_details = TransactionSellLine::
                        join(
                            'products AS p',
                            'transaction_sell_lines.product_id',
                            '=',
                            'p.id'
                        )
                        ->join(
                            'variations AS variations',
                            'transaction_sell_lines.variation_id',
                            '=',
                            'variations.id'
                        )
                        ->join(
                            'product_variations AS pv',
                            'variations.product_variation_id',
                            '=',
                            'pv.id'
                        )
                        ->leftjoin('variation_location_details AS vld', function ($join) use ($location_id) {
                            $join->on('variations.id', '=', 'vld.variation_id')
                                ->where('vld.location_id', '=', $location_id);
                        })
                        ->leftjoin('units', 'units.id', '=', 'p.unit_id')
                        ->leftjoin('units as u', 'p.secondary_unit_id', '=', 'u.id')
                        ->where('transaction_sell_lines.transaction_id', $id)
                        ->with(['warranties'])
                        ->select(
                            DB::raw("IF(pv.is_dummy = 0, CONCAT(p.name, ' (', pv.name, ':',variations.name, ')'), p.name) AS product_name"),
                            'p.id as product_id',
                            'p.enable_stock',
                            'p.name as product_actual_name',
                            'p.type as product_type',
                            'pv.name as product_variation_name',
                            'pv.is_dummy as is_dummy',
                            'variations.name as variation_name',
                            'variations.sub_sku',
                            'p.barcode_type',
                            'p.enable_sr_no',
                            'variations.id as variation_id',
                            'units.short_name as unit',
                            'units.allow_decimal as unit_allow_decimal',
                            'u.short_name as second_unit',
                            'transaction_sell_lines.secondary_unit_quantity',
                            'transaction_sell_lines.tax_id as tax_id',
                            'transaction_sell_lines.item_tax as item_tax',
                            'transaction_sell_lines.unit_price as default_sell_price',
                            'transaction_sell_lines.unit_price_before_discount as unit_price_before_discount',
                            'transaction_sell_lines.unit_price_inc_tax as sell_price_inc_tax',
                            'transaction_sell_lines.id as transaction_sell_lines_id',
                            'transaction_sell_lines.id',
                            'transaction_sell_lines.quantity as quantity_ordered',
                            'transaction_sell_lines.sell_line_note as sell_line_note',
                            'transaction_sell_lines.parent_sell_line_id',
                            'transaction_sell_lines.lot_no_line_id',
                            'transaction_sell_lines.line_discount_type',
                            'transaction_sell_lines.line_discount_amount',
                            'transaction_sell_lines.res_service_staff_id',
                            'units.id as unit_id',
                            'transaction_sell_lines.sub_unit_id',
                            DB::raw('vld.qty_available + transaction_sell_lines.quantity AS qty_available')
                        )
                        ->get();
        if (!empty($sell_details)) {
            foreach ($sell_details as $key => $value) {

                //If modifier or combo sell line then unset
                if (!empty($sell_details[$key]->parent_sell_line_id)) {
                    unset($sell_details[$key]);
                } else {
                    if ($transaction->status != 'final') {
                        $actual_qty_avlbl = $value->qty_available - $value->quantity_ordered;
                        $sell_details[$key]->qty_available = $actual_qty_avlbl;
                        $value->qty_available = $actual_qty_avlbl;
                    }

                    $sell_details[$key]->formatted_qty_available = $this->productUtil->num_f($value->qty_available, false, null, true);

                    //Add available lot numbers for dropdown to sell lines
                    $lot_numbers = [];
                    if (request()->session()->get('business.enable_lot_number') == 1 || request()->session()->get('business.enable_product_expiry') == 1) {
                        $lot_number_obj = $this->transactionUtil->getLotNumbersFromVariation($value->variation_id, $business_id, $location_id);
                        foreach ($lot_number_obj as $lot_number) {
                            //If lot number is selected added ordered quantity to lot quantity available
                            if ($value->lot_no_line_id == $lot_number->purchase_line_id) {
                                $lot_number->qty_available += $value->quantity_ordered;
                            }

                            $lot_number->qty_formated = $this->productUtil->num_f($lot_number->qty_available);
                            $lot_numbers[] = $lot_number;
                        }
                    }
                    $sell_details[$key]->lot_numbers = $lot_numbers;
                    
                    if (!empty($value->sub_unit_id)) {
                        $value = $this->productUtil->changeSellLineUnit($business_id, $value);
                        $sell_details[$key] = $value;
                    }

                    $sell_details[$key]->formatted_qty_available = $this->productUtil->num_f($value->qty_available, false, null, true);

                    if ($this->transactionUtil->isModuleEnabled('modifiers')) {
                        //Add modifier details to sel line details
                        $sell_line_modifiers = TransactionSellLine::where('parent_sell_line_id', $sell_details[$key]->transaction_sell_lines_id)
                            ->where('children_type', 'modifier')
                            ->get();
                        $modifiers_ids = [];
                        if (count($sell_line_modifiers) > 0) {
                            $sell_details[$key]->modifiers = $sell_line_modifiers;
                            foreach ($sell_line_modifiers as $sell_line_modifier) {
                                $modifiers_ids[] = $sell_line_modifier->variation_id;
                            }
                        }
                        $sell_details[$key]->modifiers_ids = $modifiers_ids;

                        //add product modifier sets for edit
                        $this_product = Product::find($sell_details[$key]->product_id);
                        if (count($this_product->modifier_sets) > 0) {
                            $sell_details[$key]->product_ms = $this_product->modifier_sets;
                        }
                    }

                    //Get details of combo items
                    if ($sell_details[$key]->product_type == 'combo') {
                        $sell_line_combos = TransactionSellLine::where('parent_sell_line_id', $sell_details[$key]->transaction_sell_lines_id)
                            ->where('children_type', 'combo')
                            ->get()
                            ->toArray();
                        if (!empty($sell_line_combos)) {
                            $sell_details[$key]->combo_products = $sell_line_combos;
                        }

                        //calculate quantity available if combo product
                        $combo_variations = [];
                        foreach ($sell_line_combos as $combo_line) {
                            $combo_variations[] = [
                                'variation_id' => $combo_line['variation_id'],
                                'quantity' => $combo_line['quantity'] / $sell_details[$key]->quantity_ordered,
                                'unit_id' => null
                            ];
                        }
                        $sell_details[$key]->qty_available =
                        $this->productUtil->calculateComboQuantity($location_id, $combo_variations);
                        
                        if ($transaction->status == 'final') {
                            $sell_details[$key]->qty_available = $sell_details[$key]->qty_available + $sell_details[$key]->quantity_ordered;
                        }
                        
                        $sell_details[$key]->formatted_qty_available = $this->productUtil->num_f($sell_details[$key]->qty_available, false, null, true);
                    }
                }
            }
        }

        $featured_products = $business_location->getFeaturedProducts();

        $payment_lines = $this->transactionUtil->getPaymentDetails($id);
        //If no payment lines found then add dummy payment line.
        if (empty($payment_lines)) {
            $payment_lines[] = $this->dummyPaymentLine;
        }

        $shortcuts = json_decode($business_details->keyboard_shortcuts, true);
        $pos_settings = empty($business_details->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business_details->pos_settings, true);

        $commsn_agnt_setting = $business_details->sales_cmsn_agnt;
        $commission_agent = [];
        if ($commsn_agnt_setting == 'user') {
            $commission_agent = User::forDropdown($business_id, false);
        } elseif ($commsn_agnt_setting == 'cmsn_agnt') {
            $commission_agent = User::saleCommissionAgentsDropdown($business_id, false);
        }

        //If brands, category are enabled then send else false.
        $categories = (request()->session()->get('business.enable_category') == 1) ? Category::catAndSubCategories($business_id) : false;
        $brands = (request()->session()->get('business.enable_brand') == 1) ? Brands::forDropdown($business_id)
                    ->prepend(__('lang_v1.all_brands'), 'all') : false;

        $change_return = $this->dummyPaymentLine;

        $types = [];
        if (auth()->user()->can('supplier.create')) {
            $types['supplier'] = __('report.supplier');
        }
        if (auth()->user()->can('customer.create')) {
            $types['customer'] = __('report.customer');
        }
        if (auth()->user()->can('supplier.create') && auth()->user()->can('customer.create')) {
            $types['both'] = __('lang_v1.both_supplier_customer');
        }
        $customer_groups = CustomerGroup::forDropdown($business_id);

        //Accounts
        $accounts = [];
        if ($this->moduleUtil->isModuleEnabled('account')) {
            $accounts = Account::forDropdown($business_id, true, false, true);
        }

        $waiters = [];
        if ($this->productUtil->isModuleEnabled('service_staff') && !empty($pos_settings['inline_service_staff'])) {
            $waiters_enabled = true;
            $waiters = $this->productUtil->serviceStaffDropdown($business_id);
        }
        $redeem_details = [];
        if (request()->session()->get('business.enable_rp') == 1) {
            $redeem_details = $this->transactionUtil->getRewardRedeemDetails($business_id, $transaction->contact_id);

            $redeem_details['points'] += $transaction->rp_redeemed;
            $redeem_details['points'] -= $transaction->rp_earned;
        }

        $edit_discount = auth()->user()->can('edit_product_discount_from_pos_screen');
        $edit_price = auth()->user()->can('edit_product_price_from_pos_screen');
        $shipping_statuses = $this->transactionUtil->shipping_statuses();

        $warranties = $this->__getwarranties();
        $sub_type = request()->get('sub_type');

        //pos screen view from module
        $pos_module_data = $this->moduleUtil->getModuleData('get_pos_screen_view', ['sub_type' => $sub_type]);

        $invoice_schemes = [];
        $default_invoice_schemes = null;

        if ($transaction->status == 'draft') {
            $invoice_schemes = InvoiceScheme::forDropdown($business_id);
            $default_invoice_schemes = InvoiceScheme::getDefault($business_id);
        }

        $invoice_layouts = InvoiceLayout::forDropdown($business_id);

        $customer_due = $this->transactionUtil->getContactDue($transaction->contact_id, $transaction->business_id, true);

        $customer_due = $customer_due != 0 ? $this->transactionUtil->num_f($customer_due, true) : '';

        //Added check because $users is of no use if enable_contact_assign if false
        $users = config('constants.enable_contact_assign') ? User::forDropdown($business_id, false, false, false, true) : [];

        return view('sale_pos.edit')
            ->with(compact('business_details', 'taxes', 'payment_types', 'walk_in_customer', 'walk_in_display_name', 'sell_details', 'transaction', 'payment_lines', 'location_printer_type', 'shortcuts', 'commission_agent', 'categories', 'pos_settings', 'change_return', 'types', 'customer_groups', 'brands', 'accounts', 'waiters', 'redeem_details', 'edit_price', 'edit_discount', 'shipping_statuses', 'warranties', 'sub_type', 'pos_module_data', 'invoice_schemes', 'default_invoice_schemes', 'invoice_layouts', 'featured_products', 'customer_due', 'users'));
    }

    /**
     * Update the specified resource in storage.
     * TODO: Add edit log.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function update(Request $request, $id)
    {
        if (!auth()->user()->can('sell.update') && !auth()->user()->can('direct_sell.access') && !auth()->user()->can('so.update')) {
            abort(403, 'Unauthorized action.');
        }
        
        try {
            $input = $request->except('_token');

            //status is send as quotation from edit sales screen.
            $input['is_quotation'] = 0;
            if ($input['status'] == 'quotation') {
                $input['status'] = 'draft';
                $input['is_quotation'] = 1;
                $input['sub_status'] = 'quotation';
            } else if ($input['status'] == 'proforma') {
                $input['status'] = 'draft';
                $input['sub_status'] = 'proforma';
                $input['is_quotation'] = 0;
            } else {
                $input['sub_status'] = null;
                $input['is_quotation'] = 0;
            }

            // Sarah 2026-08-06: Discogs/Whatnot sales are tax-exempt at the
            // register (see store()) — keep an edited sale tax-free too, so
            // re-saving a Discogs/Whatnot ticket doesn't reintroduce sales
            // tax. Authoritative guard; pos.js zeroes the display to match.
            if (in_array($input['channel'] ?? null, ['discogs', 'whatnot'], true) || !empty($input['is_whatnot'])) {
                $input['tax_rate_id'] = null;
            }

            $is_direct_sale = false;
            if (!empty($input['products'])) {
                //Get transaction value before updating.
                $transaction_before = Transaction::find($id);
                $status_before =  $transaction_before->status;
                $rp_earned_before = $transaction_before->rp_earned;
                $rp_redeemed_before = $transaction_before->rp_redeemed;

                if ($transaction_before->is_direct_sale == 1) {
                    $is_direct_sale = true;
                }

                $sales_order_ids = $transaction_before->sales_order_ids ?? [];

                //Add change return
                $change_return = $this->dummyPaymentLine;
                if (!empty($input['payment']['change_return'])) {
                    $change_return = $input['payment']['change_return'];
                    unset($input['payment']['change_return']);
                }

                //Check Customer credit limit
                $is_credit_limit_exeeded = $transaction_before->type == 'sell' ? $this->transactionUtil->isCustomerCreditLimitExeeded($input, $id) : false;

                if ($is_credit_limit_exeeded !== false) {
                    $credit_limit_amount = $this->transactionUtil->num_f($is_credit_limit_exeeded, true);
                    $output = ['success' => 0,
                                'msg' => __('lang_v1.cutomer_credit_limit_exeeded', ['credit_limit' => $credit_limit_amount])
                            ];
                    if (!$is_direct_sale) {
                        return $output;
                    } else {
                        return redirect()
                            ->action('SellController@index')
                            ->with('status', $output);
                    }
                }

                //Check if there is a open register, if no then redirect to Create Register screen.
                if (!$is_direct_sale && $this->cashRegisterUtil->countOpenedRegister() == 0) {
                    return redirect()->action('CashRegisterController@create');
                }

                $business_id = $request->session()->get('user.business_id');
                $user_id = $request->session()->get('user.id');
                $commsn_agnt_setting = $request->session()->get('business.sales_cmsn_agnt');

                $discount = ['discount_type' => $input['discount_type'],
                                'discount_amount' => $input['discount_amount']
                            ];
                $invoice_total = $this->productUtil->calculateInvoiceTotal($input['products'], $input['tax_rate_id'], $discount);

                if (!empty($request->input('transaction_date'))) {
                    $input['transaction_date'] = $this->productUtil->uf_date($request->input('transaction_date'), true);
                }

                $input['commission_agent'] = !empty($request->input('commission_agent')) ? $request->input('commission_agent') : null;
                if ($commsn_agnt_setting == 'logged_in_user') {
                    $input['commission_agent'] = $user_id;
                }

                if (isset($input['exchange_rate']) && $this->transactionUtil->num_uf($input['exchange_rate']) == 0) {
                    $input['exchange_rate'] = 1;
                }

                //Customer group details
                $contact_id = $request->get('contact_id', null);
                $cg = $this->contactUtil->getCustomerGroup($business_id, $contact_id);
                $input['customer_group_id'] = (empty($cg) || empty($cg->id)) ? null : $cg->id;
                
                //set selling price group id
                $price_group_id = $request->has('price_group') ? $request->input('price_group') : null;

                $input['is_suspend'] = isset($input['is_suspend']) && 1 == $input['is_suspend']  ? 1 : 0;
                if ($input['is_suspend']) {
                    $input['sale_note'] = !empty($input['additional_notes']) ? $input['additional_notes'] : null;
                }

                if ($status_before == 'draft' && !empty($request->input('invoice_scheme_id'))) {
                    $input['invoice_scheme_id'] = $request->input('invoice_scheme_id');
                }

                //Types of service
                if ($this->moduleUtil->isModuleEnabled('types_of_service')) {
                    $input['types_of_service_id'] = $request->input('types_of_service_id');
                    $price_group_id = !empty($request->input('types_of_service_price_group')) ? $request->input('types_of_service_price_group') : $price_group_id;
                    $input['packing_charge'] = !empty($request->input('packing_charge')) ?
                    $this->transactionUtil->num_uf($request->input('packing_charge')) : 0;
                    $input['packing_charge_type'] = $request->input('packing_charge_type');
                    $input['service_custom_field_1'] = !empty($request->input('service_custom_field_1')) ?
                    $request->input('service_custom_field_1') : null;
                    $input['service_custom_field_2'] = !empty($request->input('service_custom_field_2')) ?
                    $request->input('service_custom_field_2') : null;
                    $input['service_custom_field_3'] = !empty($request->input('service_custom_field_3')) ?
                    $request->input('service_custom_field_3') : null;
                    $input['service_custom_field_4'] = !empty($request->input('service_custom_field_4')) ?
                    $request->input('service_custom_field_4') : null;
                    $input['service_custom_field_5'] = !empty($request->input('service_custom_field_5')) ?
                    $request->input('service_custom_field_5') : null;
                    $input['service_custom_field_6'] = !empty($request->input('service_custom_field_6')) ?
                    $request->input('service_custom_field_6') : null;
                }

                $input['selling_price_group_id'] = $price_group_id;

                if ($this->transactionUtil->isModuleEnabled('tables')) {
                    $input['res_table_id'] = request()->get('res_table_id');
                }
                if ($this->transactionUtil->isModuleEnabled('service_staff')) {
                    $input['res_waiter_id'] = request()->get('res_waiter_id');
                }

                //upload document
                $document_name = $this->transactionUtil->uploadFile($request, 'sell_document', 'documents');
                if (!empty($document_name)) {
                    $input['document'] = $document_name;
                }

                if ($request->input('additional_expense_value_1') != '') {
                    $input['additional_expense_key_1'] = $request->input('additional_expense_key_1');
                    $input['additional_expense_value_1'] = $request->input('additional_expense_value_1');
                }

                if ($request->input('additional_expense_value_2') != '') {
                    $input['additional_expense_key_2'] = $request->input('additional_expense_key_2');
                    $input['additional_expense_value_2'] = $request->input('additional_expense_value_2');
                }

                if ($request->input('additional_expense_value_3') != '') {
                    $input['additional_expense_key_3'] = $request->input('additional_expense_key_3');
                    $input['additional_expense_value_3'] = $request->input('additional_expense_value_3');
                }

                if ($request->input('additional_expense_value_4') != '') {
                    $input['additional_expense_key_4'] = $request->input('additional_expense_key_4');
                    $input['additional_expense_value_4'] = $request->input('additional_expense_value_4');
                }

                //Begin transaction
                DB::beginTransaction();

                $transaction = $this->transactionUtil->updateSellTransaction($id, $business_id, $input, $invoice_total, $user_id);

                //Update Sell lines
                $deleted_lines = $this->transactionUtil->createOrUpdateSellLines($transaction, $input['products'], $input['location_id'], true, $status_before);

                //Update update lines
                $is_credit_sale = isset($input['is_credit_sale']) && $input['is_credit_sale'] == 1 ? true : false;

                $new_sales_order_ids = $transaction->sales_order_ids ?? [];
                $sales_order_ids =array_unique(array_merge($sales_order_ids, $new_sales_order_ids));
                
                if (!empty($sales_order_ids)) {
                    $this->transactionUtil->updateSalesOrderStatus($sales_order_ids);
                }

                if (!$transaction->is_suspend && !$is_credit_sale) {
                    //Add change return
                    $change_return['amount'] = $input['change_return'] ?? 0;
                    $change_return['is_return'] = 1;
                    if (!empty($input['change_return_id'])) {
                        $change_return['payment_id'] = $input['change_return_id'];
                    }
                    $input['payment'][] = $change_return;

                    if (!$is_direct_sale || auth()->user()->can('sell.payments')) {
                        $this->transactionUtil->createOrUpdatePaymentLines($transaction, $input['payment']);

                        //Update cash register
                        if (!$is_direct_sale) {
                            $this->cashRegisterUtil->updateSellPayments($status_before, $transaction, $input['payment']);
                        }
                    }
                }

                if ($request->session()->get('business.enable_rp') == 1) {
                    $this->transactionUtil->updateCustomerRewardPoints($contact_id, $transaction->rp_earned, $rp_earned_before, $transaction->rp_redeemed, $rp_redeemed_before);
                }
                
                Media::uploadMedia($business_id, $transaction, $request, 'shipping_documents', false, 'shipping_document');

                if ($transaction->type == 'sell') {
                    
                    //Update payment status
                    $payment_status = $this->transactionUtil->updatePaymentStatus($transaction->id, $transaction->final_total);
                    $transaction->payment_status = $payment_status;

                    //Update product stock
                    $this->productUtil->adjustProductStockForInvoice($status_before, $transaction, $input);

                    //Allocate the quantity from purchase and add mapping of
                    //purchase & sell lines in
                    //transaction_sell_lines_purchase_lines table
                    $business_details = $this->businessUtil->getDetails($business_id);
                    $pos_settings = empty($business_details->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business_details->pos_settings, true);

                    $business = ['id' => $business_id,
                                    'accounting_method' => $request->session()->get('business.accounting_method'),
                                    'location_id' => $input['location_id'],
                                    'pos_settings' => $pos_settings
                                ];
                    $this->transactionUtil->adjustMappingPurchaseSell($status_before, $transaction, $business, $deleted_lines);

                    //Auto send notification
                    $whatsapp_link = $this->notificationUtil->autoSendNotification($business_id, 'new_sale', $transaction, $transaction->contact);
                }
                
                $log_properties = [];
                if (isset($input['repair_completed_on'])) {
                    $completed_on = !empty($input['repair_completed_on']) ? $this->transactionUtil->uf_date($input['repair_completed_on'], true) : null;
                    if ($transaction->repair_completed_on != $completed_on) {
                        $log_properties['completed_on_from'] = $transaction->repair_completed_on;
                        $log_properties['completed_on_to'] = $completed_on;
                    }
                }

                $this->moduleUtil->getModuleData('after_sale_saved', ['transaction' => $transaction, 'input' => $input]);

                Media::uploadMedia($business_id, $transaction, $request, 'documents');

                $this->transactionUtil->activityLog($transaction, 'edited', $transaction_before);

                DB::commit();

                // Nivessa (real-time stock): a sale edit can change stock — push
                // the current lines to nivessa.com so the storefront reflects it
                // in seconds. Fire-and-forget; nightly sync is the backstop.
                try {
                    (new \App\Services\NivessaStockNotifier())->notifySale($transaction);
                } catch (\Throwable $e) {
                    \Log::info('nivessa_stock_push_failed (update): ' . $e->getMessage());
                }

                if ($request->input('is_save_and_print') == 1) {
                    $url = $this->transactionUtil->getInvoiceUrl($id, $business_id);
                    return redirect()->to($url . '?print_on_load=true');
                }
                    
                $msg = __('lang_v1.updated_success');
                $receipt = '';
                $can_print_invoice = auth()->user()->can("print_invoice");
                $invoice_layout_id = $request->input('invoice_layout_id');

                if ($input['status'] == 'draft' && $input['is_quotation'] == 0) {
                    $msg = trans("sale.draft_added");
                } elseif ($input['status'] == 'draft' && $input['is_quotation'] == 1) {
                    $msg = trans("lang_v1.quotation_updated");
                    if (!$is_direct_sale && $can_print_invoice) {
                        $receipt = $this->receiptContent($business_id, $input['location_id'], $transaction->id, null, false, true, $invoice_layout_id);
                    } else {
                        $receipt = '';
                    }
                } elseif ($input['status'] == 'final') {
                    $msg = trans("sale.pos_sale_updated");
                    if (!$is_direct_sale && $can_print_invoice) {
                        $receipt = $this->receiptContent($business_id, $input['location_id'], $transaction->id, null, false, true, $invoice_layout_id);
                    } else {
                        $receipt = '';
                    }
                }

                $output = ['success' => 1, 'msg' => $msg, 'receipt' => $receipt ];
                $output['transaction_id'] = $transaction->id ?? null;
                // Same Walk-In Customer guard as the finalize path above — its
                // stored email/mobile isn't a real customer's info.
                $receiptContact = optional($transaction->contact);
                $isWalkInContact = (bool) $receiptContact->is_default;
                $output['customer_email'] = $isWalkInContact ? null : $receiptContact->email;
                $output['customer_phone'] = $isWalkInContact ? null : $receiptContact->mobile;

                if (!empty($whatsapp_link)) {
                    $output['whatsapp_link'] = $whatsapp_link;
                }
            } else {
                $output = ['success' => 0,
                            'msg' => trans("messages.something_went_wrong")
                        ];
            }
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            $output = ['success' => 0,
                            'msg' => __('messages.something_went_wrong')
                        ];
        }

        if (!$is_direct_sale) {
            return $output;
        } else {
            if ($input['status'] == 'draft') {
                if (isset($input['is_quotation']) && $input['is_quotation'] == 1) {
                    return redirect()
                        ->action('SellController@getQuotations')
                        ->with('status', $output);
                } else {
                    return redirect()
                        ->action('SellController@getDrafts')
                        ->with('status', $output);
                }
            } else {
                if (!empty($transaction->sub_type) && $transaction->sub_type == 'repair') {
                    return redirect()
                        ->action('\Modules\Repair\Http\Controllers\RepairController@index')
                        ->with('status', $output);
                }

                if ($transaction->type == 'sales_order') {
                    return redirect()
                    ->action('SalesOrderController@index')
                    ->with('status', $output);
                }

                return redirect()
                    ->action('SellController@index')
                    ->with('status', $output);
            }
        }
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function destroy($id)
    {
        if (!auth()->user()->can('sell.delete') && !auth()->user()->can('direct_sell.delete') && !auth()->user()->can('so.delete')) {
            abort(403, 'Unauthorized action.');
        }

        if (request()->ajax()) {
            try {
                $business_id = request()->session()->get('user.business_id');
                //Begin transaction
                DB::beginTransaction();

                $output = $this->transactionUtil->deleteSale($business_id, $id);
                
                DB::commit();
                \App\Services\BasementEvents::saleChanged((int) $business_id, (int) $id);
            } catch (\Exception $e) {
                DB::rollBack();
                \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());

                // Fallback: attempt a simplified/forced delete so the user can still
                // remove the problematic POS sale, even if the detailed cleanup fails.
                try {
                    $transaction = Transaction::where('business_id', $business_id)
                        ->where('id', $id)
                        ->first();

                    if ($transaction) {
                        $transaction->delete();
                    }

                    $output = [
                        'success' => true,
                        'msg' => trans('lang_v1.sale_delete_success'),
                    ];
                } catch (\Exception $inner) {
                    \Log::emergency("Forced delete failed. File:" . $inner->getFile(). "Line:" . $inner->getLine(). "Message:" . $inner->getMessage());

                $output['success'] = false;

                    $exceptionMessage = trim($inner->getMessage() ?? $e->getMessage() ?? '');
                    if (!empty($exceptionMessage)) {
                        $output['msg'] = $exceptionMessage;
                    } else {
                $output['msg'] = trans("messages.something_went_wrong");
                    }
                }
            }

            return $output;
        }
    }

    public function getSalesOrderLines()
    {
        $business_id = request()->session()->get('user.business_id');
        $sales_order_id = request()->input('sales_order_id');
        $row_count = request()->get('product_row');
        $row_count = $row_count + 1;

        $sales_order = Transaction::where('business_id', $business_id)
                                ->where('type', 'sales_order')
                                ->with(['sell_lines'])
                                ->find($sales_order_id);

        $html = '<table>';

        if (!empty($sales_order)) {
            foreach ($sales_order->sell_lines as $sell_line) {
                $quantity = $sell_line->quantity - $sell_line->so_quantity_invoiced;
                $sell_line->qty_available = $quantity;
                $sell_line->formatted_qty_available = $this->transactionUtil->num_f($quantity);
                $sell_line_row = $this->getSellLineRow($sell_line->variation_id, $sales_order->location_id, $quantity, $row_count, true, $sell_line);
                $html .= $sell_line_row['html_content'];
                $row_count++;
            }
        }
        $html .= '</table>';
        return [
            'html' => $html,
            'sales_order' => $sales_order
        ];
    }

    private function getSellLineRow($variation_id, $location_id, $quantity, $row_count, $is_direct_sell, $so_line = null)
    {
        $business_id = request()->session()->get('user.business_id');
        $business_details = $this->businessUtil->getDetails($business_id);
        //Check for weighing scale barcode
        $weighing_barcode = request()->get('weighing_scale_barcode');

        $pos_settings = empty($business_details->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business_details->pos_settings, true);

        $check_qty = !empty($pos_settings['allow_overselling']) ? false : true;

        $is_sales_order = request()->has('is_sales_order') && request()->input('is_sales_order') == 'true' ? true : false;

        if ($is_sales_order || !empty($so_line)) {
            $check_qty = false;
        }

        if (request()->input('disable_qty_alert') === 'true') {
            $pos_settings['allow_overselling'] = true;
        }

        $product = $this->productUtil->getDetailsFromVariation($variation_id, $business_id, $location_id, $check_qty);

        if (!isset($product->quantity_ordered)) {
            $product->quantity_ordered = $quantity;
        }

        // Surface the product's Category / Sub-category in the cart row so the
        // associate can confirm at a glance that the item they scanned/clicked
        // is the right one. getDetailsFromVariation already carries category_id;
        // resolve the names here (and the sub-category, which it doesn't select).
        $product->category_name = null;
        $product->sub_category_name = null;
        if (!empty($product->category_id)) {
            $product->category_name = Category::where('id', $product->category_id)->value('name');
        }
        $sub_category_id = Product::where('id', $product->product_id)->value('sub_category_id');
        if (!empty($sub_category_id)) {
            $product->sub_category_name = Category::where('id', $sub_category_id)->value('name');
        }

        $product->secondary_unit_quantity = !isset($product->secondary_unit_quantity) ? 0 : $product->secondary_unit_quantity;

        $product->formatted_qty_available = $this->productUtil->num_f($product->qty_available, false, null, true);

        $sub_units = $this->productUtil->getSubUnits($business_id, $product->unit_id, false, $product->product_id);

        //Get customer group and change the price accordingly
        $customer_id = request()->get('customer_id', null);
        $cg = $this->contactUtil->getCustomerGroup($business_id, $customer_id);
        $percent = (empty($cg) || empty($cg->amount) || $cg->price_calculation_type != 'percentage') ? 0 : $cg->amount;
        $product->default_sell_price = $product->default_sell_price + ($percent * $product->default_sell_price / 100);
        $product->sell_price_inc_tax = $product->sell_price_inc_tax + ($percent * $product->sell_price_inc_tax / 100);

        // Check if product is tax exempt FIRST - this must override any existing tax_id
            $productModel = Product::find($product->product_id);
        if ($productModel && $productModel->isTaxExempt()) {
            // Product is tax exempt (explicit flag or drinks/snacks category)
            $product->tax_id = null;
            if (!empty($product->sell_price_inc_tax) && $product->sell_price_inc_tax > 0) {
                $product->sell_price_inc_tax = $product->default_sell_price;
            }
        } else {
            // Product is NOT tax exempt
            // If product doesn't have a tax set, apply default tax
            if (empty($product->tax_id) || $product->tax_id == 0 || $product->tax_id == '') {
                // Try location default tax first, then business default tax
                $location = BusinessLocation::find($location_id);
                $default_tax = null;
                if ($location && !empty($location->default_sales_tax)) {
                    $default_tax = $location->default_sales_tax;
                } elseif (!empty($business_details->default_sales_tax)) {
                    $default_tax = $business_details->default_sales_tax;
                }
                if ($default_tax) {
                    $product->tax_id = $default_tax;
                }
            }
        }

        $tax_dropdown = TaxRate::forBusinessDropdown($business_id, true, true);

        $enabled_modules = $this->transactionUtil->allModulesEnabled();

        //Get lot number dropdown if enabled
        $lot_numbers = [];
        if (request()->session()->get('business.enable_lot_number') == 1 || request()->session()->get('business.enable_product_expiry') == 1) {
            $lot_number_obj = $this->transactionUtil->getLotNumbersFromVariation($variation_id, $business_id, $location_id, true);
            foreach ($lot_number_obj as $lot_number) {
                $lot_number->qty_formated = $this->productUtil->num_f($lot_number->qty_available);
                $lot_numbers[] = $lot_number;
            }
        }
        $product->lot_numbers = $lot_numbers;

        $purchase_line_id = request()->get('purchase_line_id');

        $price_group = request()->input('price_group');
        if (!empty($price_group)) {
            $variation_group_prices = $this->productUtil->getVariationGroupPrice($variation_id, $price_group, $product->tax_id);
            
            if (!empty($variation_group_prices['price_inc_tax'])) {
                $product->sell_price_inc_tax = $variation_group_prices['price_inc_tax'];
                $product->default_sell_price = $variation_group_prices['price_exc_tax'];
            }
        }

        $warranties = $this->__getwarranties();

        $output['success'] = true;
        $output['enable_sr_no'] = $product->enable_sr_no;

        $waiters = [];
        if ($this->productUtil->isModuleEnabled('service_staff') && !empty($pos_settings['inline_service_staff'])) {
            $waiters_enabled = true;
            $waiters = $this->productUtil->serviceStaffDropdown($business_id, $location_id);
        }

        $last_sell_line = null;
        if ($is_direct_sell) {
            $last_sell_line = $this->getLastSellLineForCustomer($variation_id, $customer_id, $location_id);
        }

        if (request()->get('type') == 'sell-return') {
            $output['html_content'] =  view('sell_return.partials.product_row')
                        ->with(compact('product', 'row_count', 'tax_dropdown', 'enabled_modules', 'sub_units'))
                        ->render();
        } else {
            $is_cg = !empty($cg->id) ? true : false;
            
            $discount = $this->productUtil->getProductDiscount($product, $business_id, $location_id, $is_cg, $price_group, $variation_id);
            
            if ($is_direct_sell) {
                $edit_discount = auth()->user()->can('edit_product_discount_from_sale_screen');
                $edit_price = auth()->user()->can('edit_product_price_from_sale_screen');
            } else {
                $edit_discount = auth()->user()->can('edit_product_discount_from_pos_screen');
                $edit_price = auth()->user()->can('edit_product_price_from_pos_screen');
            }

            $output['html_content'] =  view('sale_pos.product_row')
                        ->with(compact('product', 'row_count', 'tax_dropdown', 'enabled_modules', 'pos_settings', 'sub_units', 'discount', 'waiters', 'edit_discount', 'edit_price', 'purchase_line_id', 'warranties', 'quantity', 'is_direct_sell', 'so_line', 'is_sales_order', 'last_sell_line'))
                        ->render();
        }

        return $output;
    }

    private function getManualSellLineRow($productName, $artist, $category_id, $sub_category_id, $price, $rowCount = null)
    {
        $rowCount = $rowCount ?? (request()->get('product_row', 0) + 1);
        
        $category = Category::find($category_id);
        $subCategory = Category::find($sub_category_id);

        return [
            'success' => true,
            'html_content' => view('sale_pos.manual_product_row', compact('productName', 'artist', 'category_id', 'category', 'sub_category_id', 'subCategory', 'price', 'rowCount'))->render()
        ];
    }

    /**
     * Finds last sell line of a variation for the customer for a location
     *
     */
    private function getLastSellLineForCustomer($variation_id, $customer_id, $location_id)
    {
        $sell_line = TransactionSellLine::join('transactions as t', 't.id', '=', 'transaction_sell_lines.transaction_id')
                            ->where('t.location_id', $location_id)
                            ->where('t.contact_id', $customer_id)
                            ->where('t.type', 'sell')
                            ->where('t.status', 'final')
                            ->where('transaction_sell_lines.variation_id', $variation_id)
                            ->orderBy('t.transaction_date', 'desc')
                            ->select('transaction_sell_lines.*')
                            ->first();

        return $sell_line;
    }

    /**
     * Returns the HTML row for a product in POS
     *
     * @param  int  $variation_id
     * @param  int  $location_id
     * @return \Illuminate\Http\Response
     */
    public function getProductRow($variation_id, $location_id)
    {
        $output = [];

        try {
            $row_count = request()->get('product_row');
            $row_count = $row_count + 1;
            $quantity = request()->get('quantity', 1);
            $weighing_barcode = request()->get('weighing_scale_barcode', null);

            $is_direct_sell = false;
            if (request()->get('is_direct_sell') == 'true') {
                $is_direct_sell = true;
            }

            if ($variation_id == 'null' && !empty($weighing_barcode)) {
                $product_details = $this->__parseWeighingBarcode($weighing_barcode);
                if ($product_details['success']) {
                    $variation_id = $product_details['variation_id'];
                    $quantity = $product_details['qty'];
                } else {
                    $output['success'] = false;
                    $output['msg'] = $product_details['msg'];
                    return $output;
                }
            }

            $output = $this->getSellLineRow($variation_id, $location_id, $quantity, $row_count, $is_direct_sell);

            // If the cashier ringing this up is also the one who barcoded
            // (created) the product in their own ERP login, congratulate them:
            // they get credit for the record and the commission on the sale.
            if (!empty($output['success'])) {
                $creator = Variation::where('variations.id', $variation_id)
                    ->join('products as p', 'p.id', '=', 'variations.product_id')
                    ->value('p.created_by');
                if (!empty($creator) && (int) $creator === (int) auth()->id()) {
                    $output['barcoded_by_you'] = true;
                    $output['barcoder_name'] = auth()->user()->first_name;
                }

                // Held copy (/holds): warn only, never block the sale.
                try {
                    $hold = \App\Services\ProductHolds::activeHold((int) request()->session()->get('user.business_id'), (int) $variation_id, (int) $location_id);
                    if ($hold) {
                        $output['hold_warning'] = 'On hold for ' . $hold->held_for_name . ' until '
                            . \Carbon\Carbon::parse($hold->hold_until)->format('m/d/y')
                            . '. Release the hold before selling to someone else.';
                    }
                } catch (\Throwable $holdErr) {
                    // a hold lookup must never stop a row from being added
                }
            }

            if ($this->transactionUtil->isModuleEnabled('modifiers')  && !$is_direct_sell) {
                $variation = Variation::find($variation_id);
                $business_id = request()->session()->get('user.business_id');
                $this_product = Product::where('business_id', $business_id)
                                        ->with(['modifier_sets'])
                                        ->find($variation->product_id);
                if (count($this_product->modifier_sets) > 0) {
                    $product_ms = $this_product->modifier_sets;
                    $output['html_modifier'] =  view('restaurant.product_modifier_set.modifier_for_product')
                    ->with(compact('product_ms', 'row_count'))->render();
                }
            }
        } catch (\Exception $e) {
            $output['success'] = false;

            // Inspect stock before picking a user-facing message. The catch
            // used to default to "item out of stock" for EVERY exception,
            // which lied to the cashier when the real cause was a tax /
            // modifier / pricing crash. Sarah saw "out of stock" toasts on
            // items that were clearly in the system — that was this branch.
            $on_hand = null;
            $variation = null;
            try {
                $variation = \App\Variation::with('product')->find($variation_id);
                if ($variation && $variation->product && (int) $variation->product->enable_stock === 1) {
                    $vld = \App\VariationLocationDetails::where('variation_id', $variation->id)
                        ->where('location_id', $location_id)
                        ->first();
                    $on_hand = $vld ? (float) $vld->qty_available : 0;
                    if ($on_hand <= 0) {
                        // Genuinely zero on hand → quick-receive path.
                        $output['msg'] = __('lang_v1.item_out_of_stock');
                        $output['is_out_of_stock'] = true;
                        $output['variation_id'] = $variation->id;
                        $output['product_name'] = $variation->product->name;
                        $output['artist'] = $variation->product->artist ?? null;
                        $output['sub_sku'] = $variation->sub_sku;
                        $output['selling_price'] = (float) ($variation->sell_price_inc_tax ?: $variation->default_sell_price);
                    }
                }
            } catch (\Exception $inner) {
                // best-effort enrichment; never let it mask the original error
            }

            if (!isset($output['is_out_of_stock'])) {
                // On-hand is positive (or stock is disabled) — the crash is
                // something else. Don't mis-label as OOS; tell the cashier
                // to retry or add manually.
                $output['msg'] = 'Could not add this item — try again, or add it as a manual line. (Admin: see logs.)';
            }

            // Always log enough detail to diagnose later. Sarah doesn't SSH,
            // so the emergency line + on-hand + ids land in the file log she
            // can pull from /admin if needed.
            \Log::emergency(sprintf(
                'POS getProductRow exception: variation_id=%s location_id=%s on_hand=%s file=%s line=%s msg=%s',
                $variation_id,
                $location_id,
                $on_hand === null ? 'unknown' : $on_hand,
                $e->getFile(),
                $e->getLine(),
                $e->getMessage()
            ));
        }

        return $output;
    }

    /**
     * Returns the HTML row for a product in POS
     *
     * @param  int  $variation_id
     * @param  int  $location_id
     * @return \Illuminate\Http\Response
     */
    public function getManualProductRow()
    {
        $output = [];

        try {
            $row_count = request()->get('product_row');
            $row_count = $row_count + 1;
            $quantity = request()->get('quantity', 1);
            $productName = request()->get('name');
            $artist = request()->get('artist');
            $categoryId = request()->get('category_id');
            $subCategoryId = request()->get('sub_category_id');
            $price = request()->get('price');
            
            // Validate required fields
            if (empty($productName)) {
                $output['success'] = false;
                $output['msg'] = __('lang_v1.product_name_required');
                return $output;
            }
            
            if (empty($categoryId)) {
                $output['success'] = false;
                $output['msg'] = __('product.category') . ' ' . __('lang_v1.is_required');
                return $output;
            }
            
            if (empty($subCategoryId)) {
                $output['success'] = false;
                $output['msg'] = __('lang_v1.sub_category') . ' ' . __('lang_v1.is_required');
                return $output;
            }
            
            if (empty($price) || $price <= 0) {
                $output['success'] = false;
                $output['msg'] = __('lang_v1.valid_price_required');
                return $output;
            }
            
            $output = $this->getManualSellLineRow($productName, $artist, $categoryId, $subCategoryId, $price, $row_count);
        } catch (\Exception $e) {
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());

            $output['success'] = false;
            $output['error_details'] = "File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage();
            $output['msg'] = __('lang_v1.item_out_of_stock');
        }

        return $output;
    }

    /**
     * Returns the HTML rows for multiple manual products in POS
     *
     * @return \Illuminate\Http\Response
     */
    /**
     * Get bag fee charge row
     *
     * @return \Illuminate\Http\Response
     */
    public function getPlasticBagRow()
    {
        $business_id = request()->session()->get('user.business_id');
        $business = Business::findOrFail($business_id);
        $pos_settings = empty($business->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business->pos_settings, true);
        
        // Check if bag fee charge is enabled
        if (empty($pos_settings['enable_plastic_bag_charge'])) {
            return response()->json([
                'success' => false,
                'msg' => 'Bag fee charge is not enabled. Please enable it in Business Settings > POS Settings.'
            ]);
        }
        
        $plastic_bag_price = $pos_settings['plastic_bag_price'] ?? 0.10;
        $row_count = request()->get('product_row', 0);
        
        // Get default tax rate for the location (bag fee should be tax-exempt)
        $location_id = request()->get('location_id');
        $default_tax = null;
        // Bag fee is tax-exempt, so we don't apply default tax
        
        // Get tax dropdown
        $tax_dropdown = TaxRate::forBusinessDropdown($business_id, true, true);
        
        // Bag fee doesn't need category/subcategory - pass null
        $productName = 'Bag Fee';
        $artist = '';
        $category = null;
        $subCategory = null;
        $category_id = null;
        $sub_category_id = null;
        $price = $plastic_bag_price;
        $rowCount = $row_count;
        
        $result = [
            'success' => true,
            'html_content' => view('sale_pos.manual_product_row', compact('productName', 'artist', 'category_id', 'category', 'sub_category_id', 'subCategory', 'price', 'rowCount', 'tax_dropdown', 'default_tax'))
                ->render()
        ];
        
        return response()->json($result);
    }

    public function getManualProductRows()
    {
        $output = [];

        try {
            $products = request()->get('products', []);
            $row_count = request()->get('product_row', 0);
            
            
            if (empty($products)) {
                $output['success'] = false;
                $output['msg'] = 'No products provided';
                return $output;
            }

            $htmlRows = [];
            
            // Default category fallback: the POS Quick Add tiles (Soda / Candy /
            // Sticker / …) hit this endpoint without a category — cashiers
            // shouldn't have to categorize a can of soda on every sale. Resolve
            // the first product-category once outside the loop so every row in
            // the batch reuses it.
            $businessId = request()->session()->get('user.business_id');
            $manualLocName = (string) \App\BusinessLocation::where('business_id', $businessId)->where('id', (int) request()->get('location_id'))->value('name');
            $isPicoLocation = stripos($manualLocName, 'pico') !== false;
            $defaultCategoryId = null;
            $defaultSubCategoryId = null;
            if ($businessId) {
                $defaultCat = \App\Category::where('business_id', $businessId)
                                           ->where('category_type', 'product')
                                           ->where('parent_id', 0)
                                           ->orderBy('id', 'asc')
                                           ->first();
                if ($defaultCat) {
                    $defaultCategoryId = $defaultCat->id;
                    $defaultSubCat = \App\Category::where('business_id', $businessId)
                                                  ->where('parent_id', $defaultCat->id)
                                                  ->orderBy('id', 'asc')
                                                  ->first();
                    $defaultSubCategoryId = $defaultSubCat->id ?? null;
                }
            }

            foreach ($products as $index => $product) {
                $current_row_count = $row_count + $index + 1;

                $productName = $product['name'] ?? '';
                $artist = $product['artist'] ?? '';
                $categoryId = $product['category_id'] ?? '';
                $subCategoryId = $product['sub_category_id'] ?? '';
                $categoryName = trim((string) ($product['category_name'] ?? ''));
                $price = $product['price'] ?? 0;

                // Prefer the caller's declared category name (Quick Add tiles
                // post 'Snacks & Drinks' / 'Swag'). Look up an existing
                // top-level Category with that exact name; create it on the
                // fly if it doesn't exist. This stops new Quick Add items
                // from landing in whatever happens to be the first category
                // alphabetically (e.g. 'Children's CDs'), which is what was
                // happening for Sarah's snacks/drinks / swag before this.
                if (empty($categoryId) && $categoryName !== '' && $businessId) {
                    $byName = \App\Category::where('business_id', $businessId)
                        ->where('category_type', 'product')
                        ->where('parent_id', 0)
                        ->whereRaw('LOWER(name) = ?', [mb_strtolower($categoryName)])
                        ->first();
                    if (!$byName) {
                        $byName = \App\Category::create([
                            'business_id' => $businessId,
                            'name' => $categoryName,
                            'category_type' => 'product',
                            'parent_id' => 0,
                            'created_by' => request()->session()->get('user.id'),
                        ]);
                    }
                    $categoryId = $byName->id;
                }

                // No silent fallback — if neither a category_id nor a resolvable
                // category_name was provided, the row gets rejected below so the
                // cashier picks one (Vinyl / CD / Cassette / etc.) instead of
                // having items dumped into whichever category sorts first.

                // Validate required fields
                $productName = trim((string) $productName);
                $trimmedArtist = trim((string) $artist);
                $hasArtist = $trimmedArtist !== '';
                if ($productName === '') {
                    $output['success'] = false;
                    $output['msg'] = __('lang_v1.product_name_required') . ' (Row ' . ($index + 1) . ')';
                    return $output;
                }

                // Artist field supplies the context the description checks are
                // trying to enforce (e.g. ADELE — 19), so skip the length/digits
                // gates when an artist is filled in.
                if (!$hasArtist && mb_strlen($productName) < 3) {
                    $output['success'] = false;
                    $output['msg'] = 'Please describe the item in a few more words, e.g. "Airheads candy" (Row ' . ($index + 1) . ')';
                    return $output;
                }

                // Nudge cashiers toward a real description rather than a placeholder.
                $genericNames = [
                    'manual', 'manual item', 'manual items', 'item', 'items',
                    'misc', 'miscellaneous', 'misc item', 'n/a', 'na', 'none',
                    'test', 'thing', 'stuff', 'product', 'unknown', '-', '--', '...'
                ];
                if (in_array(mb_strtolower($productName), $genericNames, true)) {
                    $output['success'] = false;
                    $output['msg'] = 'Please describe what was sold — e.g. "Airheads candy" instead of "' . $productName . '" (Row ' . ($index + 1) . ')';
                    return $output;
                }

                // Records, CDs, tapes and movies: the cashier picks why it has
                // no scan (Sarah 10/23: tens of thousands of items have no
                // barcode, so manual must always work). A name match in the ERP
                // no longer blocks; "has a barcode, it did not scan" rows go to
                // /reports/barcode-misses so broken barcodes get fixed.
                // Pico is exempt (Sarah 10/22): most Pico stock is not in the ERP yet.
                $catLabel = (string) \App\Category::where('id', (int) $categoryId)->value('name');
                if (!$isPicoLocation && preg_match('/vinyl|\\bcds?\\b|cassette|7"|45 rpm|dvd|blu|vhs|laser|8 track/i', $catLabel) && stripos($catLabel, 'clearance') === false) {
                    $reason = trim((string) ($product['reason'] ?? ''));
                    if (mb_strlen($reason) < 5) {
                        $output['success'] = false;
                        $output['msg'] = 'Records, CDs, tapes and movies: pick "No barcode" or "Has a barcode, did not scan" under the name (Row ' . ($index + 1) . ').';
                        return $output;
                    }
                    // In the ERP with stock here: ring the real listing so stock
                    // goes down (Sarah 10/23: a listening party selling sealed
                    // vinyl must update inventory). The POS shows the matches as
                    // one-tap buttons; "None of these" sends not_in_erp=1.
                    $found = [];
                    $matches = [];
                    $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($productName . ' ' . $trimmedArtist)), function ($w) { return mb_strlen($w) >= 3; }));
                    if ($words && $businessId) {
                        try {
                            $q = \DB::table('products as p')->join('variation_location_details as v', 'v.product_id', '=', 'p.id')
                                ->join('variations as va', 'va.id', '=', 'v.variation_id')
                                ->where('p.business_id', $businessId)->where('p.is_inactive', 0)->where('p.category_id', (int) $categoryId)->where('v.qty_available', '>', 0)
                                ->whereNull('va.deleted_at');
                            if ((int) request()->get('location_id')) {
                                $q->where('v.location_id', (int) request()->get('location_id'));
                            }
                            foreach (array_slice($words, 0, 4) as $w) {
                                $q->where(function ($x) use ($w) { $x->whereRaw('LOWER(p.name) LIKE ?', ['%' . $w . '%'])->orWhereRaw('LOWER(p.artist) LIKE ?', ['%' . $w . '%']); });
                            }
                            $matches = $q->select('va.id as variation_id', 'p.name', 'p.artist', 'va.sell_price_inc_tax as price', 'v.qty_available as qty')
                                ->orderBy('p.name')->limit(5)->get()->map(function ($m) {
                                    return ['variation_id' => (int) $m->variation_id, 'name' => $m->name, 'artist' => (string) $m->artist, 'price' => round((float) $m->price, 2), 'qty' => (int) $m->qty];
                                })->all();
                            $found = array_values(array_unique(array_map(function ($m) { return $m['name']; }, $matches)));
                        } catch (\Throwable $e) {
                            $matches = [];
                            $found = [];
                        }
                    }
                    if ($matches && empty($product['not_in_erp'])) {
                        $output['success'] = false;
                        $output['erp_matches'] = $matches;
                        $output['erp_match_row'] = $index;
                        $output['msg'] = 'This is in the ERP. Tap the right one so stock goes down (Row ' . ($index + 1) . ').';
                        return $output;
                    }
                    try {
                        if (\Schema::hasTable('barcode_scan_misses')) {
                            \DB::table('barcode_scan_misses')->insert([
                                'business_id' => (int) $businessId,
                                'location_id' => (int) request()->get('location_id') ?: null,
                                'user_id' => request()->session()->get('user.id'),
                                'product_name' => mb_substr($productName, 0, 190),
                                'artist' => mb_substr($trimmedArtist, 0, 190),
                                'category_name' => mb_substr($catLabel, 0, 190),
                                'price' => (float) $price,
                                'reason' => mb_substr($reason . (!empty($product['not_in_erp']) && $found ? ' (said none of the ERP matches)' : ''), 0, 190),
                                'erp_matches' => $found ? mb_substr(implode(' | ', $found), 0, 1000) : null,
                                'created_at' => now(),
                            ]);
                        }
                    } catch (\Throwable $e) {
                        \Log::warning('barcode_scan_misses insert failed: ' . $e->getMessage());
                    }
                    \Log::info('Manual music sale: ' . $productName . ' / ' . $trimmedArtist . ' / ' . $catLabel . ' / reason: ' . $reason . ' / user ' . request()->session()->get('user.id'));
                }

                if (!$hasArtist && preg_match('/^[\d\W_]+$/u', $productName)) {
                    $output['success'] = false;
                    $output['msg'] = 'Please add a short description with words, e.g. "Soda can" (Row ' . ($index + 1) . ')';
                    return $output;
                }

                if (empty($categoryId)) {
                    $output['success'] = false;
                    $output['msg'] = __('product.category') . ' ' . __('lang_v1.is_required') . ' (Row ' . ($index + 1) . ')';
                    return $output;
                }

                // sub_category_id intentionally NOT required — some categories
                // have no children, and the view handles null gracefully.

                if (empty($price) || $price <= 0) {
                    $output['success'] = false;
                    $output['msg'] = __('lang_v1.valid_price_required') . ' (Row ' . ($index + 1) . ')';
                    return $output;
                }
                
                $productOutput = $this->getManualSellLineRow($productName, $artist, $categoryId, $subCategoryId, $price, $current_row_count);
                
                if ($productOutput['success']) {
                    $htmlRows[] = $productOutput['html_content'];
                }
            }
            
            if (!empty($htmlRows)) {
                $output['success'] = true;
                $output['html_content'] = $htmlRows;
                $output['msg'] = count($htmlRows) . ' product(s) added successfully';
            } else {
                $output['success'] = false;
                $output['msg'] = 'No valid products to add';
            }
            
        } catch (\Exception $e) {
            $output['success'] = false;
            $output['error_details'] = "File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage();
            $output['msg'] = 'Error adding products';
        }

        return $output;
    }

    /**
     * Returns the HTML row for a payment in POS
     *
     * @param  \Illuminate\Http\Request $request
     * @return \Illuminate\Http\Response
     */
    public function getPaymentRow(Request $request)
    {
        $business_id = request()->session()->get('user.business_id');
        
        $row_index = $request->input('row_index');
        $location_id = $request->input('location_id');
        $removable = true;
        $payment_types = $this->productUtil->payment_types($location_id, true);
        
        // Add Clover payment option if configured
        $cloverService = new \App\Services\CloverService();
        if ($cloverService->isConfigured()) {
            $payment_types['clover'] = 'Clover';
        }

        $payment_line = $this->dummyPaymentLine;

        //Accounts
        $accounts = [];
        if ($this->moduleUtil->isModuleEnabled('account')) {
            $accounts = Account::forDropdown($business_id, true, false, true);
        }

        return view('sale_pos.partials.payment_row')
            ->with(compact('payment_types', 'row_index', 'removable', 'payment_line', 'accounts'));
    }

    /**
     * Returns recent transactions
     *
     * @param  \Illuminate\Http\Request $request
     * @return \Illuminate\Http\Response
     */
    public function getRecentTransactions(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $user_id = $request->session()->get('user.id');
        $transaction_status = $request->get('status');

        $register = $this->cashRegisterUtil->getCurrentCashRegister($user_id);

        $query = Transaction::where('business_id', $business_id)
                        ->where('transactions.created_by', $user_id)
                        ->where('transactions.type', 'sell')
                        ->where('is_direct_sale', 0);

        if ($transaction_status == 'final') {
            //Commented as credit sales not showing
            // if (!empty($register->id)) {
            //     $query->leftjoin('cash_register_transactions as crt', 'transactions.id', '=', 'crt.transaction_id')
            //     ->where('crt.cash_register_id', $register->id);
            // }
        }

        if ($transaction_status == 'quotation') {
            $query->where('transactions.status', 'draft')
                ->where('sub_status', 'quotation');
        } elseif ($transaction_status == 'draft') {
            $query->where('transactions.status', 'draft')
                ->whereNull('sub_status');
        } else {
            $query->where('transactions.status', $transaction_status);
        }

        $transaction_sub_type = $request->get('transaction_sub_type');
        if (!empty($transaction_sub_type)) {
            $query->where('transactions.sub_type', $transaction_sub_type);
        } else {
            $query->where('transactions.sub_type', null);
        }

        $transactions = $query->orderBy('transactions.created_at', 'desc')
                            ->groupBy('transactions.id')
                            ->select('transactions.*')
                            ->with(['contact', 'table'])
                            ->limit(10)
                            ->get();

        return view('sale_pos.partials.recent_transactions')
            ->with(compact('transactions', 'transaction_sub_type'));
    }

    /**
     * Prints invoice for sell
     *
     * @param  \Illuminate\Http\Request $request
     * @return \Illuminate\Http\Response
     */
    public function printInvoice(Request $request, $transaction_id)
    {
        if (request()->ajax()) {
            try {
                $output = ['success' => 0,
                        'msg' => trans("messages.something_went_wrong")
                        ];

                $business_id = $request->session()->get('user.business_id');
            
                $transaction = Transaction::where('business_id', $business_id)
                                ->where('id', $transaction_id)
                                ->with(['location'])
                                ->first();

                if (empty($transaction)) {
                    return $output;
                }

                $printer_type = 'browser';
                if (!empty(request()->input('check_location')) && request()->input('check_location') == true) {
                    $printer_type = $transaction->location->receipt_printer_type;
                }

                $is_package_slip = !empty($request->input('package_slip')) ? true : false;
                $invoice_layout_id = $transaction->is_direct_sale ? $transaction->location->sale_invoice_layout_id : null;
                $receipt = $this->receiptContent($business_id, $transaction->location_id, $transaction_id, $printer_type, $is_package_slip, false, $invoice_layout_id);

                if (!empty($receipt)) {
                    $output = ['success' => 1, 'receipt' => $receipt];
                }
            } catch (\Exception $e) {
                \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
                
                $output = ['success' => 0,
                        'msg' => trans("messages.something_went_wrong")
                        ];
            }

            return $output;
        }
    }

    /**
     * Gives suggetion for product based on category
     *
     * @param  \Illuminate\Http\Request $request
     * @return \Illuminate\Http\Response
     */
    public function getProductSuggestion(Request $request)
    {
        if ($request->ajax()) {
            $category_id = $request->get('category_id');
            $brand_id = $request->get('brand_id');
            $location_id = $request->get('location_id');
            $term = $request->get('term');

            $check_qty = false;
            $business_id = $request->session()->get('user.business_id');
            $business = $request->session()->get('business');
            $pos_settings = empty($business->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business->pos_settings, true);

            $products = Variation::join('products as p', 'variations.product_id', '=', 'p.id')
                ->join('product_locations as pl', 'pl.product_id', '=', 'p.id')
                ->leftjoin(
                    'variation_location_details AS VLD',
                    function ($join) use ($location_id) {
                        $join->on('variations.id', '=', 'VLD.variation_id');

                        //Include Location
                        if (!empty($location_id)) {
                            $join->where(function ($query) use ($location_id) {
                                $query->where('VLD.location_id', '=', $location_id);
                                //Check null to show products even if no quantity is available in a location.
                                //TODO: Maybe add a settings to show product not available at a location or not.
                                $query->orWhereNull('VLD.location_id');
                            });
                            ;
                        }
                    }
                )
                        ->where('p.business_id', $business_id)
                        ->where('p.type', '!=', 'modifier')
                        ->where('p.is_inactive', 0)
                        ->where('p.not_for_selling', 0)
                        //Hide products not available in the selected location
                        ->where(function ($q) use ($location_id) {
                            $q->where('pl.location_id', $location_id);
                        });

            //Include search
            if (!empty($term)) {
                // Cashiers type what's on the sticker ("Artist - Title"), but the
                // catalog stores records two ways: Discogs imports keep the artist
                // in a separate column (name = "Artist - Title"), while legacy
                // records leave artist empty and bake it into the name as
                // "Title / Artist". A single contiguous LIKE misses both whenever
                // the typed word order or separator differs from how the record
                // was stored, so the item "doesn't come up" and the cashier rings
                // it in manually. Tokenize the term and require every word to
                // appear somewhere in the name or artist, so word order and
                // punctuation no longer matter. A full SKU/sub_sku still matches
                // as a whole so barcode scans keep working.
                $tokens = preg_split('/[^\p{L}\p{N}]+/u', $term, -1, PREG_SPLIT_NO_EMPTY);
                if (empty($tokens)) {
                    $tokens = [$term];
                }

                $products->where(function ($query) use ($term, $tokens) {
                    $query->where(function ($q) use ($tokens) {
                        foreach ($tokens as $tok) {
                            $q->where(function ($qq) use ($tok) {
                                $qq->where('p.name', 'like', '%' . $tok . '%')
                                   ->orWhere('p.artist', 'like', '%' . $tok . '%');
                            });
                        }
                    });
                    $query->orWhere('sku', 'like', '%' . $term . '%');
                    $query->orWhere('sub_sku', 'like', '%' . $term . '%');
                });
            }

            //Include check for quantity
            if ($check_qty) {
                $products->where('VLD.qty_available', '>', 0);
            }
            
            if (!empty($category_id) && ($category_id != 'all')) {
                $products->where(function ($query) use ($category_id) {
                    $query->where('p.category_id', $category_id);
                    $query->orWhere('p.sub_category_id', $category_id);
                });
            }
            if (!empty($brand_id) && ($brand_id != 'all')) {
                $products->where('p.brand_id', $brand_id);
            }

            if (!empty($request->get('is_enabled_stock'))) {
                $is_enabled_stock = 0;
                if ($request->get('is_enabled_stock') == 'product') {
                    $is_enabled_stock = 1;
                }

                $products->where('p.enable_stock', $is_enabled_stock);
            }

            if (!empty($request->get('repair_model_id'))) {
                $products->where('p.repair_model_id', $request->get('repair_model_id'));
            }

            $products = $products->select(
                'p.id as product_id',
                'p.name',
                'p.artist',
                'p.type',
                'p.enable_stock',
                'p.image as product_image',
                'variations.id',
                'variations.name as variation',
                'VLD.qty_available',
                'variations.default_sell_price as selling_price',
                'variations.sub_sku'
            )
            ->with(['media', 'group_prices'])
            ->orderBy('p.name', 'asc')
            ->paginate(50);

            $price_groups = SellingPriceGroup::where('business_id', $business_id)->active()->pluck('name', 'id');

            $allowed_group_prices = [];
            foreach ($price_groups as $key => $value) {
                if (auth()->user()->can('selling_price_group.' . $key)) {
                    $allowed_group_prices[$key] = $value;
                }
            }

            $show_prices = !empty($pos_settings['show_pricing_on_product_sugesstion']);

            return view('sale_pos.partials.product_list')
                    ->with(compact('products', 'allowed_group_prices', 'show_prices'));
        }
    }

    /**
     * "You may also like" — given the products currently in the cart, returns
     * other in-stock titles by the same artist(s) so a cashier can suggest
     * them at checkout. This is a soft upsell hint: it must NEVER break the
     * POS, so every failure path returns an empty list rather than an error.
     */
    public function getPosRecommendations(Request $request)
    {
        try {
            $business_id = $request->session()->get('user.business_id');
            $location_id = $request->get('location_id');

            // Only numeric product ids — quick-add / manual / gift-card rows
            // carry non-numeric ids and have no artist to match on.
            $product_ids = array_values(array_unique(array_filter(
                array_map('intval', (array) $request->get('product_ids', []))
            )));

            if (empty($product_ids) || empty($location_id)) {
                return response()->json(['success' => true, 'recommendations' => []]);
            }

            // Artists already in the cart drive the suggestions. The catalog
            // stores artist two ways: Discogs imports fill the `artist` column
            // (name = "Artist - Title"), while legacy records leave it empty
            // and bake the artist into the name as "Title / Artist". Handle
            // both so suggestions work regardless of how a record was added.
            $artists = [];
            $cart_products = Product::whereIn('id', $product_ids)->get(['name', 'artist']);
            foreach ($cart_products as $p) {
                $a = trim((string) $p->artist);
                if ($a === '' && strpos((string) $p->name, ' / ') !== false) {
                    $parts = explode(' / ', (string) $p->name);
                    $a = trim((string) end($parts));
                }
                if ($a !== '') {
                    $artists[mb_strtolower($a)] = $a; // case-insensitive dedupe
                }
            }
            $artists = array_values($artists);

            if (empty($artists)) {
                return response()->json(['success' => true, 'recommendations' => []]);
            }

            // Normalized album titles already in the cart, so we never suggest a
            // record the customer is already buying (a second copy carries a
            // different product id, so the id-based exclusion below misses it).
            $cart_titles = [];
            foreach ($cart_products as $p) {
                $t = $this->normalizeRecTitle((string) $p->name, $artists);
                if (mb_strlen($t) >= 5) {
                    $cart_titles[] = $t;
                }
            }

            $rows = Variation::join('products as p', 'variations.product_id', '=', 'p.id')
                ->join('product_locations as pl', 'pl.product_id', '=', 'p.id')
                ->leftjoin('categories as c', 'c.id', '=', 'p.category_id')
                ->leftjoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
                ->leftjoin('variation_location_details AS VLD', function ($join) use ($location_id) {
                    $join->on('variations.id', '=', 'VLD.variation_id')
                         ->where('VLD.location_id', '=', $location_id);
                })
                ->where('p.business_id', $business_id)
                ->where('p.type', '!=', 'modifier')
                ->where('p.is_inactive', 0)
                ->where('p.not_for_selling', 0)
                ->where('pl.location_id', $location_id)
                // Match either storage convention: the artist column (Discogs)
                // or the "... / Artist" name suffix (legacy records).
                ->where(function ($q) use ($artists) {
                    $q->whereIn('p.artist', $artists);
                    foreach ($artists as $a) {
                        $esc = addcslashes($a, '\\%_');
                        $q->orWhere('p.name', 'like', '% / ' . $esc . '%');
                    }
                })
                ->whereNotIn('p.id', $product_ids)
                ->where('VLD.qty_available', '>', 0)
                ->select(
                    'p.id as product_id',
                    'p.name as product_name',
                    'p.artist',
                    'variations.id as variation_id',
                    'variations.sub_sku',
                    'variations.default_sell_price as selling_price',
                    'VLD.qty_available',
                    'p.created_at as added_at',
                    'c.name as category_name',
                    'sc.name as sub_category_name'
                )
                // Newest arrivals first (prefer new releases). Pull extra so we
                // can drop cart-duplicate titles and still have a few to show.
                ->orderBy('p.created_at', 'desc')
                ->limit(18)
                ->get();

            $cart_tokens = $this->posCartFormatTokens($product_ids);
            $cards = [];
            foreach ($rows as $r) {
                // Skip a record whose title is already in the cart.
                $t = $this->normalizeRecTitle((string) $r->product_name, $artists);
                if (mb_strlen($t) >= 5) {
                    $dupe = false;
                    foreach ($cart_titles as $ct) {
                        if (strpos($t, $ct) !== false || strpos($ct, $t) !== false) {
                            $dupe = true;
                            break;
                        }
                    }
                    if ($dupe) {
                        continue;
                    }
                }
                $cards[] = $this->posRecCard($r);
            }

            // Vinyl-buyer-first, then take six.
            $recommendations = array_slice($this->posOrderByFormat($cards, $cart_tokens), 0, 6);

            // TEMP DIAGNOSTIC (remove): trace where same-artist recs go empty.
            \Log::info('RECDIAG same-artist', [
                'ids' => $product_ids, 'loc' => $location_id,
                'artists' => $artists, 'raw_rows' => count($rows),
                'final' => count($recommendations),
            ]);

            return response()->json(['success' => true, 'recommendations' => $recommendations]);
        } catch (\Exception $e) {
            \Log::error('POS recommendations failed: ' . $e->getMessage());

            return response()->json(['success' => true, 'recommendations' => []]);
        }
    }

    /**
     * Resolve the artist for a set of products, handling both catalog
     * conventions: the `artist` column (Discogs imports) and the legacy
     * "Title / Artist" name suffix. Returns a de-duped list of artist strings.
     */
    private function resolveArtistKeys($products)
    {
        $artists = [];
        foreach ($products as $p) {
            $a = trim((string) $p->artist);
            if ($a === '' && strpos((string) $p->name, ' / ') !== false) {
                $parts = explode(' / ', (string) $p->name);
                $a = trim((string) end($parts));
            }
            if ($a !== '') {
                $artists[mb_strtolower($a)] = $a;
            }
        }

        return array_values($artists);
    }

    /**
     * Normalize an album title for cart-duplicate matching: drop the artist
     * name(s) and all punctuation/spacing so two catalog spellings of the same
     * record (e.g. "James Taylor - Mud Slide Slim" vs "James Taylor (2) – Mud
     * Slide Slim") collapse to the same comparable string.
     */
    private function normalizeRecTitle($name, $artists)
    {
        $t = mb_strtolower((string) $name);
        foreach ($artists as $a) {
            $a = mb_strtolower((string) $a);
            if ($a !== '') {
                $t = str_replace($a, ' ', $t);
            }
        }

        return preg_replace('/[^a-z0-9]+/', '', $t);
    }

    /**
     * Normalize an artist name for matching: lowercase, trim, and drop the
     * Discogs disambiguator suffix ("Green Day (2)" -> "green day", "Nirvana*").
     */
    private function normArtistName($a)
    {
        $a = mb_strtolower(trim((string) $a));
        $a = preg_replace('/\s*\(\d+\)\s*$/', '', $a); // Discogs " (2)"
        $a = rtrim($a, " *");

        return trim($a);
    }

    /**
     * Collapse a category/format label to a coarse token so a vinyl buyer is
     * steered toward vinyl, not CDs. Unknown formats keep their raw text.
     */
    private function posFormatToken($name)
    {
        $n = mb_strtolower((string) $name);
        if (strpos($n, 'vinyl') !== false || strpos($n, ' lp') !== false || strpos($n, 'lp ') !== false
            || strpos($n, '45') !== false || strpos($n, '7"') !== false || strpos($n, '12"') !== false) {
            return 'vinyl';
        }
        if (strpos($n, 'cd') !== false) {
            return 'cd';
        }
        if (strpos($n, 'cassette') !== false || strpos($n, 'tape') !== false) {
            return 'cassette';
        }

        return trim($n);
    }

    /**
     * Build a recommendation card payload, including the product's format (from
     * its category) and a "new" flag for records added in the last 30 days.
     * Expects category_name / sub_category_name / added_at on the row.
     */
    private function posRecCard($r)
    {
        $cat = trim((string) ($r->category_name ?? ''));
        $sub = trim((string) ($r->sub_category_name ?? ''));
        $format = $cat !== '' ? $cat : $sub;

        $is_new = false;
        if (!empty($r->added_at)) {
            try {
                $is_new = \Carbon\Carbon::parse($r->added_at)
                    ->greaterThan(\Carbon\Carbon::now()->subDays(30));
            } catch (\Exception $e) {
                $is_new = false;
            }
        }

        return [
            'variation_id'  => $r->variation_id,
            'product_id'    => $r->product_id,
            'artist'        => $r->artist,
            'product_name'  => $r->product_name,
            'sub_sku'       => $r->sub_sku,
            'selling_price' => (float) $r->selling_price,
            'qty_available' => (float) $r->qty_available,
            'format'        => $format,
            'is_new'        => $is_new,
        ];
    }

    /**
     * Stable-sort cards so ones matching a format already in the cart come
     * first (vinyl buyer sees vinyl first), without dropping the others.
     */
    private function posOrderByFormat($cards, $cart_tokens)
    {
        if (empty($cart_tokens)) {
            return $cards;
        }
        $match = [];
        $other = [];
        foreach ($cards as $c) {
            $tok = $this->posFormatToken($c['format']);
            if ($tok !== '' && isset($cart_tokens[$tok])) {
                $match[] = $c;
            } else {
                $other[] = $c;
            }
        }

        return array_merge($match, $other);
    }

    /**
     * The format token(s) present in the current cart, for format-aware ranking.
     */
    private function posCartFormatTokens($product_ids)
    {
        $tokens = [];
        try {
            $rows = DB::table('products as p')
                ->leftjoin('categories as c', 'c.id', '=', 'p.category_id')
                ->leftjoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
                ->whereIn('p.id', $product_ids)
                ->select('c.name as category_name', 'sc.name as sub_category_name')
                ->get();
            foreach ($rows as $row) {
                $tok = $this->posFormatToken(trim(($row->category_name ?? '') . ' ' . ($row->sub_category_name ?? '')));
                if ($tok !== '') {
                    $tokens[$tok] = true;
                }
            }
        } catch (\Exception $e) {
            // Non-fatal: format ranking is a nicety, not required.
        }

        return $tokens;
    }

    /**
     * Curated "artists you may also like" map, keyed by normalized artist name.
     */
    private function loadSimilarArtistsMap()
    {
        $map = [];
        try {
            $raw = config('pos_similar_artists', []);
            if (is_array($raw)) {
                foreach ($raw as $k => $v) {
                    if (is_array($v)) {
                        $map[$this->normArtistName($k)] = $v;
                    }
                }
            }
        } catch (\Exception $e) {
            return [];
        }

        return $map;
    }

    /**
     * "Artists you may also like" — surfaces OTHER in-stock artists a customer
     * may enjoy based on the cart. The curated similar-artist map
     * (config/pos_similar_artists.php) is the PRIMARY source: record-store
     * baskets are mostly single-item, so internal co-purchase data is too sparse
     * to drive cross-artist recs on its own. The store's own legacy_artist
     * co-purchase history fills any remaining slots as a fallback. Each card
     * carries the product's format (vinyl/CD) and a "New" flag, and vinyl-buyer
     * carts see vinyl first. Fails soft (empty list) so it can never disrupt POS.
     */
    public function getPosRelatedArtists(Request $request)
    {
        try {
            $business_id = $request->session()->get('user.business_id');
            $location_id = $request->get('location_id');

            $product_ids = array_values(array_unique(array_filter(
                array_map('intval', (array) $request->get('product_ids', []))
            )));

            if (empty($product_ids) || empty($location_id)) {
                return response()->json(['success' => true, 'recommendations' => []]);
            }

            $artists = $this->resolveArtistKeys(
                Product::whereIn('id', $product_ids)->get(['name', 'artist'])
            );

            if (empty($artists)) {
                return response()->json(['success' => true, 'recommendations' => []]);
            }

            // Normalized cart artists — never suggest an artist already in cart.
            $cart_norm = [];
            foreach ($artists as $a) {
                $cart_norm[$this->normArtistName($a)] = true;
            }

            // --- Candidate artists, in priority order ----------------------
            // $candidates: normalized name => true, insertion order = priority.
            $candidates = [];

            // PRIMARY — the curated "you may also like" map.
            $map = $this->loadSimilarArtistsMap();
            foreach ($artists as $a) {
                $key = $this->normArtistName($a);
                if (empty($map[$key])) {
                    continue;
                }
                foreach ($map[$key] as $sim) {
                    $n = $this->normArtistName($sim);
                    if ($n !== '' && !isset($cart_norm[$n])) {
                        $candidates[$n] = true;
                    }
                }
            }

            // FALLBACK — co-purchase fill from the store's own sales history.
            // legacy_artist covers the 70k+ imported lines; the 2+ distinct
            // basket bar keeps one eclectic basket from promoting an unrelated
            // artist. Wrapped so a query hiccup can't blank the curated recs.
            try {
                $lower_artists = array_map('mb_strtolower', $artists);

                $seed_product_ids = Product::where('business_id', $business_id)
                    ->where(function ($q) use ($artists) {
                        $q->whereIn('artist', $artists);
                        foreach ($artists as $a) {
                            $q->orWhere('name', 'like', '% / ' . addcslashes($a, '\\%_') . '%');
                        }
                    })
                    ->limit(300)
                    ->pluck('id')
                    ->all();

                $coArtistExpr = "LOWER(TRIM(CASE "
                    . "WHEN tsl.legacy_artist IS NOT NULL AND tsl.legacy_artist <> '' THEN tsl.legacy_artist "
                    . "WHEN p.artist IS NOT NULL AND p.artist <> '' THEN p.artist "
                    . "ELSE SUBSTRING_INDEX(p.name, ' / ', -1) END))";

                $artist_ph = implode(',', array_fill(0, count($lower_artists), '?'));
                $artist_counts = DB::table('transaction_sell_lines as seed')
                    ->join('transactions as t', 't.id', '=', 'seed.transaction_id')
                    ->join('transaction_sell_lines as tsl', 'tsl.transaction_id', '=', 'seed.transaction_id')
                    ->leftjoin('products as p', 'p.id', '=', 'tsl.product_id')
                    ->where('t.business_id', $business_id)
                    ->where('t.type', 'sell')
                    ->where('t.status', 'final')
                    ->where(function ($q) use ($artist_ph, $lower_artists, $seed_product_ids) {
                        $q->whereRaw('LOWER(seed.legacy_artist) IN (' . $artist_ph . ')', $lower_artists);
                        if (!empty($seed_product_ids)) {
                            $q->orWhereIn('seed.product_id', $seed_product_ids);
                        }
                    })
                    ->whereRaw($coArtistExpr . ' NOT IN (' . $artist_ph . ')', $lower_artists)
                    ->select(
                        DB::raw($coArtistExpr . ' as artist_key'),
                        DB::raw('COUNT(DISTINCT seed.transaction_id) as basket_count')
                    )
                    ->groupByRaw($coArtistExpr)
                    ->havingRaw('COUNT(DISTINCT seed.transaction_id) >= 2')
                    ->orderByDesc('basket_count')
                    ->limit(20)
                    ->get();

                foreach ($artist_counts as $ac) {
                    $n = $this->normArtistName($ac->artist_key);
                    if ($n !== '' && !isset($cart_norm[$n]) && !isset($candidates[$n])) {
                        $candidates[$n] = true;
                    }
                }
            } catch (\Exception $e) {
                // Optional fill; the curated map already drives the panel.
            }

            if (empty($candidates)) {
                return response()->json(['success' => true, 'recommendations' => []]);
            }

            $candidate_list = array_keys($candidates);
            $rank = array_flip($candidate_list);

            // Match candidates to in-stock titles. Resolve a product's artist the
            // two ways the catalog stores it (artist column, else "Title / Artist"
            // suffix), joined to categories for format.
            $artistKeyExpr = "LOWER(TRIM(CASE WHEN p.artist IS NOT NULL AND p.artist <> '' "
                . "THEN p.artist ELSE SUBSTRING_INDEX(p.name, ' / ', -1) END))";

            $placeholders = implode(',', array_fill(0, count($candidate_list), '?'));
            $stock = DB::table('products as p')
                ->join('variations', 'variations.product_id', '=', 'p.id')
                ->join('product_locations as pl', 'pl.product_id', '=', 'p.id')
                ->leftjoin('variation_location_details AS VLD', function ($join) use ($location_id) {
                    $join->on('variations.id', '=', 'VLD.variation_id')
                         ->where('VLD.location_id', '=', $location_id);
                })
                ->leftjoin('categories as c', 'c.id', '=', 'p.category_id')
                ->leftjoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
                ->where('p.business_id', $business_id)
                ->where('p.type', '!=', 'modifier')
                ->where('p.is_inactive', 0)
                ->where('p.not_for_selling', 0)
                ->where('pl.location_id', $location_id)
                ->where('VLD.qty_available', '>', 0)
                ->whereNotIn('p.id', $product_ids)
                ->whereRaw($artistKeyExpr . ' IN (' . $placeholders . ')', $candidate_list)
                ->select(
                    'p.id as product_id',
                    'p.name as product_name',
                    'p.artist',
                    'variations.id as variation_id',
                    'variations.sub_sku',
                    'variations.default_sell_price as selling_price',
                    'VLD.qty_available',
                    'p.created_at as added_at',
                    'c.name as category_name',
                    'sc.name as sub_category_name',
                    DB::raw($artistKeyExpr . ' as artist_key')
                )
                ->orderBy('p.created_at', 'desc')
                ->limit(400)
                ->get();

            // One card per candidate artist (newest title wins — already sorted
            // desc), ordered by candidate priority (curated map first).
            $by_artist = [];
            foreach ($stock as $r) {
                $n = $this->normArtistName($r->artist_key);
                if ($n === '' || !isset($rank[$n]) || isset($by_artist[$n])) {
                    continue;
                }
                $by_artist[$n] = $r;
            }
            uksort($by_artist, function ($a, $b) use ($rank) {
                return ($rank[$a] ?? 999) <=> ($rank[$b] ?? 999);
            });

            $cards = [];
            foreach ($by_artist as $r) {
                $cards[] = $this->posRecCard($r);
            }

            // Vinyl-buyer carts see vinyl first; cap at six suggestions.
            $cart_tokens = $this->posCartFormatTokens($product_ids);
            $recommendations = array_slice(
                $this->posOrderByFormat($cards, $cart_tokens), 0, 6
            );

            // TEMP DIAGNOSTIC (remove): trace where related-artist recs go empty.
            \Log::info('RECDIAG related', [
                'ids' => $product_ids, 'loc' => $location_id,
                'artists' => $artists, 'candidates' => count($candidate_list),
                'stock_rows' => count($stock), 'final' => count($recommendations),
            ]);

            return response()->json(['success' => true, 'recommendations' => $recommendations]);
        } catch (\Exception $e) {
            \Log::error('POS related-artists failed: ' . $e->getMessage());

            return response()->json(['success' => true, 'recommendations' => []]);
        }
    }

    /**
     * "Other artists in the same genre" — uses the genre tags captured on the
     * historical sales import (transaction_sell_lines.legacy_genre / legacy_artist):
     * find the genre(s) the cart's artist(s) sell in, then surface OTHER in-stock
     * artists who sell in those same genres. Fails soft so it can never disrupt
     * the POS.
     */
    public function getPosGenreArtists(Request $request)
    {
        try {
            $business_id = $request->session()->get('user.business_id');
            $location_id = $request->get('location_id');

            $product_ids = array_values(array_unique(array_filter(
                array_map('intval', (array) $request->get('product_ids', []))
            )));

            if (empty($product_ids) || empty($location_id)) {
                return response()->json(['success' => true, 'recommendations' => []]);
            }

            $artists = $this->resolveArtistKeys(
                Product::whereIn('id', $product_ids)->get(['name', 'artist'])
            );
            if (empty($artists)) {
                return response()->json(['success' => true, 'recommendations' => []]);
            }
            $lower_artists = array_map('mb_strtolower', $artists);

            // Catalog items by the cart's artist(s) — lets us also match legacy
            // sell lines that linked to a real product rather than just raw text.
            $seed_product_ids = Product::where('business_id', $business_id)
                ->where(function ($q) use ($artists) {
                    $q->whereIn('artist', $artists);
                    foreach ($artists as $a) {
                        $q->orWhere('name', 'like', '% / ' . addcslashes($a, '\\%_') . '%');
                    }
                })
                ->limit(300)
                ->pluck('id')
                ->all();

            // Step A — the genre(s) the cart's artist(s) have sold under.
            $artist_ph = implode(',', array_fill(0, count($lower_artists), '?'));
            $genres = DB::table('transaction_sell_lines')
                ->whereNotNull('legacy_genre')
                ->where('legacy_genre', '<>', '')
                ->where(function ($q) use ($artist_ph, $lower_artists, $seed_product_ids) {
                    $q->whereRaw('LOWER(legacy_artist) IN (' . $artist_ph . ')', $lower_artists);
                    if (!empty($seed_product_ids)) {
                        $q->orWhereIn('product_id', $seed_product_ids);
                    }
                })
                ->distinct()
                ->limit(20)
                ->pluck('legacy_genre')
                ->all();

            if (empty($genres)) {
                return response()->json(['success' => true, 'recommendations' => []]);
            }

            // Step B — other artists who sell in those same genres, by volume.
            $genre_ph = implode(',', array_fill(0, count($genres), '?'));
            $cand = DB::table('transaction_sell_lines')
                ->whereNotNull('legacy_artist')
                ->where('legacy_artist', '<>', '')
                ->whereIn('legacy_genre', $genres)
                ->whereRaw('LOWER(legacy_artist) NOT IN (' . $artist_ph . ')', $lower_artists)
                ->select(DB::raw('LOWER(legacy_artist) as artist_key'), DB::raw('COUNT(*) as c'))
                ->groupBy(DB::raw('LOWER(legacy_artist)'))
                ->orderByDesc('c')
                ->limit(80)
                ->get();

            $artist_keys = [];
            foreach ($cand as $row) {
                $k = trim((string) $row->artist_key);
                if ($k !== '') {
                    $artist_keys[] = $k;
                }
            }
            if (empty($artist_keys)) {
                return response()->json(['success' => true, 'recommendations' => []]);
            }

            // Step C — one in-stock title per candidate artist, newest first.
            $artistKeyExpr = "LOWER(TRIM(CASE WHEN p.artist IS NOT NULL AND p.artist <> '' "
                . "THEN p.artist ELSE SUBSTRING_INDEX(p.name, ' / ', -1) END))";
            $keys_ph = implode(',', array_fill(0, count($artist_keys), '?'));
            $stock = DB::table('products as p')
                ->join('variations', 'variations.product_id', '=', 'p.id')
                ->join('product_locations as pl', 'pl.product_id', '=', 'p.id')
                ->leftjoin('variation_location_details AS VLD', function ($join) use ($location_id) {
                    $join->on('variations.id', '=', 'VLD.variation_id')
                         ->where('VLD.location_id', '=', $location_id);
                })
                ->where('p.business_id', $business_id)
                ->where('p.type', '!=', 'modifier')
                ->where('p.is_inactive', 0)
                ->where('p.not_for_selling', 0)
                ->where('pl.location_id', $location_id)
                ->where('VLD.qty_available', '>', 0)
                ->whereNotIn('p.id', $seed_product_ids)
                ->whereNotIn('p.id', $product_ids)
                ->whereRaw($artistKeyExpr . ' IN (' . $keys_ph . ')', $artist_keys)
                ->select(
                    'p.id as product_id',
                    'p.name as product_name',
                    'p.artist',
                    'variations.id as variation_id',
                    'variations.sub_sku',
                    'variations.default_sell_price as selling_price',
                    'VLD.qty_available',
                    'p.created_at',
                    DB::raw($artistKeyExpr . ' as artist_key')
                )
                ->orderBy('p.created_at', 'desc')
                ->get();

            // One card per artist, ordered by how strongly they sell in-genre.
            $rank = array_flip($artist_keys);
            $by_artist = [];
            foreach ($stock as $r) {
                $k = trim((string) $r->artist_key);
                if ($k === '' || isset($by_artist[$k])) {
                    continue;
                }
                $by_artist[$k] = $r;
            }
            uasort($by_artist, function ($a, $b) use ($rank) {
                return ($rank[$a->artist_key] ?? 999) <=> ($rank[$b->artist_key] ?? 999);
            });

            $recommendations = [];
            foreach ($by_artist as $r) {
                $recommendations[] = [
                    'variation_id'  => $r->variation_id,
                    'product_id'    => $r->product_id,
                    'artist'        => $r->artist,
                    'product_name'  => $r->product_name,
                    'sub_sku'       => $r->sub_sku,
                    'selling_price' => (float) $r->selling_price,
                    'qty_available' => (float) $r->qty_available,
                ];
                if (count($recommendations) >= 8) {
                    break;
                }
            }

            return response()->json(['success' => true, 'recommendations' => $recommendations]);
        } catch (\Exception $e) {
            \Log::error('POS genre-artists failed: ' . $e->getMessage());

            return response()->json(['success' => true, 'recommendations' => []]);
        }
    }

    /**
     * "New arrivals" — recently added IN-STOCK records by OTHER artists (the
     * cart's own artists are covered by the same-artist panel). Honest discovery
     * the cashier can pitch as "just got these in", rather than a guessed
     * similar-artist match. Records only (snacks/merch have no artist token).
     * Fails soft so it can never disrupt the POS.
     */
    public function getPosNewArrivals(Request $request)
    {
        try {
            $business_id = $request->session()->get('user.business_id');
            $location_id = $request->get('location_id');

            $product_ids = array_values(array_unique(array_filter(
                array_map('intval', (array) $request->get('product_ids', []))
            )));

            if (empty($product_ids) || empty($location_id)) {
                return response()->json(['success' => true, 'recommendations' => []]);
            }

            $artists = $this->resolveArtistKeys(
                Product::whereIn('id', $product_ids)->get(['name', 'artist'])
            );

            $rows = Variation::join('products as p', 'variations.product_id', '=', 'p.id')
                ->join('product_locations as pl', 'pl.product_id', '=', 'p.id')
                ->leftjoin('variation_location_details AS VLD', function ($join) use ($location_id) {
                    $join->on('variations.id', '=', 'VLD.variation_id')
                         ->where('VLD.location_id', '=', $location_id);
                })
                ->where('p.business_id', $business_id)
                ->where('p.type', '!=', 'modifier')
                ->where('p.is_inactive', 0)
                ->where('p.not_for_selling', 0)
                ->where('pl.location_id', $location_id)
                ->where('VLD.qty_available', '>', 0)
                ->whereNotIn('p.id', $product_ids)
                // Records only: an artist token in the column or the name.
                ->where(function ($q) {
                    $q->where('p.artist', '<>', '')
                      ->orWhere('p.name', 'like', '% / %')
                      ->orWhere('p.name', 'like', '% - %');
                })
                ->select(
                    'p.id as product_id',
                    'p.name as product_name',
                    'p.artist',
                    'variations.id as variation_id',
                    'variations.sub_sku',
                    'variations.default_sell_price as selling_price',
                    'VLD.qty_available',
                    'p.created_at'
                )
                ->orderBy('p.created_at', 'desc')
                ->limit(60)
                ->get();

            // Skip the cart's own artist(s) and show one card per artist so the
            // list is varied rather than five new records by one act.
            $cart_artist_keys = array_map('mb_strtolower', $artists);
            $seen = [];
            $recommendations = [];
            foreach ($rows as $r) {
                $key = $this->resolveArtistKeys([$r]);
                $key = !empty($key) ? mb_strtolower($key[0]) : ('p' . $r->product_id);
                if (in_array($key, $cart_artist_keys, true) || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $recommendations[] = [
                    'variation_id'  => $r->variation_id,
                    'product_id'    => $r->product_id,
                    'artist'        => $r->artist,
                    'product_name'  => $r->product_name,
                    'sub_sku'       => $r->sub_sku,
                    'selling_price' => (float) $r->selling_price,
                    'qty_available' => (float) $r->qty_available,
                ];
                if (count($recommendations) >= 4) {
                    break;
                }
            }

            return response()->json(['success' => true, 'recommendations' => $recommendations]);
        } catch (\Exception $e) {
            \Log::error('POS new-arrivals failed: ' . $e->getMessage());

            return response()->json(['success' => true, 'recommendations' => []]);
        }
    }

    /**
     * Shows invoice url.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function showInvoiceUrl($id)
    {
        // if (!auth()->user()->can('sell.update')) {
        //     abort(403, 'Unauthorized action.');
        // }

        if (request()->ajax()) {
            $business_id = request()->session()->get('user.business_id');
            $transaction = Transaction::where('business_id', $business_id)
                                   ->findorfail($id);
            $url = $this->transactionUtil->getInvoiceUrl($id, $business_id);

            return view('sale_pos.partials.invoice_url_modal')
                    ->with(compact('transaction', 'url'));
        }
    }

    /**
     * Shows invoice to guest user.
     *
     * @param  string  $token
     * @return \Illuminate\Http\Response
     */
    public function showInvoice($token)
    {
        $transaction = Transaction::where('invoice_token', $token)->with(['business', 'location'])->first();

        if (!empty($transaction)) {
            $invoice_layout_id = $transaction->is_direct_sale ? $transaction->location->sale_invoice_layout_id : null;

            $receipt = $this->receiptContent($transaction->business_id, $transaction->location_id, $transaction->id, 'browser', false, false, $invoice_layout_id);
            $pos_settings = empty($transaction->business->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($transaction->business->pos_settings, true);
            $payment_link = '';
            if(!empty($pos_settings['enable_payment_link']) && $transaction->payment_status != 'paid'){
                $payment_link = $this->transactionUtil->getInvoicePaymentLink($transaction->id, $transaction->business_id);
            }
            
            $title = $transaction->business->name . ' | ' . $transaction->invoice_no;
            return view('sale_pos.partials.show_invoice')
                    ->with(compact('receipt', 'title', 'payment_link'));
        } else {
            die(__("messages.something_went_wrong"));
        }
    }

    /**
     * Allows payment for the invoice by guest user.
     *
     * @param  string  $token
     * @return \Illuminate\Http\Response
     */
    public function invoicePayment($token)
    {
        $transaction = Transaction::where('invoice_token', $token)->with(['business', 'contact', 'location'])->first();
        $business = $transaction->business;
        $business_details = $this->businessUtil->getDetails($business->id);
        $pos_settings = empty($business->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business->pos_settings, true);

        if (!empty($transaction) && $transaction->status == 'final' && !empty($pos_settings['enable_payment_link'])) {

            $title = $transaction->business->name . ' | ' . $transaction->invoice_no;
            $paid_amount = $this->transactionUtil->getTotalPaid($transaction->id);
            $total_payable = $transaction->final_total - $paid_amount;

            $total_payable_formatted = $this->transactionUtil->num_f($total_payable, true, $business_details);
            $date_formatted = $this->transactionUtil->format_date($transaction->transaction_date, true, $business_details);
            $total_amount = $this->transactionUtil->num_f($transaction->final_total, true, $business_details);
            $total_paid = $this->transactionUtil->num_f($paid_amount, true, $business_details);

            return view('sale_pos.partials.guest_payment_form')
                    ->with(compact('transaction', 'title', 'pos_settings', 'total_payable', 'total_payable_formatted', 'date_formatted', 'total_amount', 'total_paid', 'business_details'));
        } else {
            die(__("messages.something_went_wrong"));
        }
    }

    public function pay_razorpay($transaction, $total_payable, $request)
    {
        $pos_settings = empty($transaction->business->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($transaction->business->pos_settings, true);

        $razorpay_payment_id = $request->razorpay_payment_id;
        $razorpay_api = new Api($pos_settings['razor_pay_key_id'], $pos_settings['razor_pay_key_secret']);
        $payment = $razorpay_api->payment->fetch($razorpay_payment_id)->capture(['amount'=> $total_payable*100]); // Captures a payment

        if (empty($payment->error_code)) {
            return $payment->id;
        } else {
            $error_description = $payment->error_description;

            \Log::emergency($payment->error_description);
            throw new \Exception($error_description);
        }
    }

    public function pay_stripe($transaction, $total_payable, $request) {

        $pos_settings = empty($transaction->business->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($transaction->business->pos_settings, true);

        Stripe::setApiKey($pos_settings['stripe_secret_key']);

        $metadata = ['stripe_email' => $request->stripeEmail];

        $business_details = $this->businessUtil->getDetails($transaction->business->id);
        
        $charge = Charge::create([
            'amount'   => $total_payable*100,
            'currency' => strtolower($business_details->currency_code),
            "source" => $request->stripeToken,
            'metadata' => $metadata
        ]);

        return $charge->id;

    }

    public function confirmPayment($id, Request $request)
    {
        try {
            $transaction = Transaction::with(['business'])->find($id);

            $transaction_before = $transaction->replicate();

            $payment_link = $this->transactionUtil->getInvoicePaymentLink($transaction->id, $transaction->business_id);

            $paid_amount = $this->transactionUtil->getTotalPaid($transaction->id);
            $total_payable = $transaction->final_total - $paid_amount;

            if (!in_array($request->gateway, ['razorpay', 'stripe'], true)) {
                abort(400);
            }
            $pay_function = 'pay_' . $request->gateway;

            $payment_id = $this->$pay_function($transaction, $total_payable, $request);

            if (!empty($payment_id)) {
                DB::beginTransaction();
                $ref_count = $this->transactionUtil->setAndGetReferenceCount('sell_payment', $transaction->business_id);
                $payment_ref_no = $this->transactionUtil->generateReferenceNumber('sell_payment', $ref_count, $transaction->business_id);

                $data = [
                    'paid_on' => \Carbon::now()->toDateTimeString(),
                    'transaction_id' => $transaction->id,
                    'amount' => $total_payable,
                    'payment_for' => $transaction->contact_id,
                    'method' => 'cash',
                    'note' => $payment_id,
                    'paid_through_link' => 1,
                    'gateway' => $request->gateway,
                    'business_id' => $transaction->business_id,
                    'payment_ref_no' => $payment_ref_no
                ];

                $tp = TransactionPayment::create($data);

                $payment_status = $this->transactionUtil->updatePaymentStatus($transaction->id, $transaction->final_total);
                $transaction->payment_status = $payment_status;

                $this->transactionUtil->activityLog($transaction, 'payment_edited', $transaction_before);
                DB::commit();

                $output = [
                    'success' => 1,
                    'msg' => __('purchase.payment_added_success')
                ];

            } else {
                $output = [
                    'success' => 0,
                    'msg' =>  __('messages.something_went_wrong')
                ];
            }
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            $output = [
                    'success' => 0,
                    'msg' =>  __('messages.something_went_wrong')
                ];
        }

        return redirect($payment_link)->with('status', $output);
    }

    /**
     * Display a listing of the recurring invoices.
     *
     * @return \Illuminate\Http\Response
     */
    public function listSubscriptions()
    {
        if (!auth()->user()->can('sell.view') && !auth()->user()->can('direct_sell.access')) {
            abort(403, 'Unauthorized action.');
        }

        if (request()->ajax()) {
            $business_id = request()->session()->get('user.business_id');

            $sells = Transaction::leftJoin('contacts', 'transactions.contact_id', '=', 'contacts.id')
                ->leftJoin('transaction_payments as tp', 'transactions.id', '=', 'tp.transaction_id')
                ->join(
                    'business_locations AS bl',
                    'transactions.location_id',
                    '=',
                    'bl.id'
                )
                ->where('transactions.business_id', $business_id)
                ->where('transactions.type', 'sell')
                ->where('transactions.status', 'final')
                ->where('transactions.is_recurring', 1)
                ->select(
                    'transactions.id',
                    'transactions.transaction_date',
                    'transactions.is_direct_sale',
                    'transactions.invoice_no',
                    'contacts.name',
                    'transactions.subscription_no',
                    'bl.name as business_location',
                    'transactions.recur_parent_id',
                    'transactions.recur_stopped_on',
                    'transactions.is_recurring',
                    'transactions.recur_interval',
                    'transactions.recur_interval_type',
                    'transactions.recur_repetitions',
                    'transactions.subscription_repeat_on'
                )->with(['subscription_invoices']);



            $permitted_locations = auth()->user()->permitted_locations();
            if ($permitted_locations != 'all') {
                $sells->whereIn('transactions.location_id', $permitted_locations);
            }

            if (!empty(request()->start_date) && !empty(request()->end_date)) {
                $start = request()->start_date;
                $end =  request()->end_date;
                $sells->whereDate('transactions.transaction_date', '>=', $start)
                            ->whereDate('transactions.transaction_date', '<=', $end);
            }
            if (!empty(request()->contact_id)) {
                $sells->where('transactions.contact_id', request()->contact_id);
            }
            $datatable = Datatables::of($sells)
                ->addColumn(
                    'action',
                    function ($row) {
                        $html = '' ;

                        if ($row->is_recurring == 1 && auth()->user()->can("sell.update")) {
                            $link_text = !empty($row->recur_stopped_on) ? __('lang_v1.start_subscription') : __('lang_v1.stop_subscription');
                            $link_class = !empty($row->recur_stopped_on) ? 'btn-success' : 'btn-danger';

                            $html .= '<a href="' . action('SellPosController@toggleRecurringInvoices', [$row->id]) . '" class="toggle_recurring_invoice btn btn-xs ' . $link_class . '"><i class="fa fa-power-off"></i> ' . $link_text . '</a>';

                            if ($row->is_direct_sale == 0) {
                                $html .= '<a target="_blank" class="btn btn-xs btn-primary" href="' . action('SellPosController@edit', [$row->id]) . '"><i class="glyphicon glyphicon-edit"></i> ' . __("messages.edit") . '</a>';
                            } else {
                                $html .= '<a target="_blank" class="btn btn-xs btn-primary" href="' . action('SellController@edit', [$row->id]) . '"><i class="glyphicon glyphicon-edit"></i> ' . __("messages.edit") . '</a>';
                            }

                            if (auth()->user()->can("direct_sell.delete") || auth()->user()->can("sell.delete")) {
                                $html .= '&nbsp;<a href="' . action('SellPosController@destroy', [$row->id]) . '" class="delete-sale btn btn-xs btn-danger"><i class="fas fa-trash"></i> ' . __("messages.delete") . '</a>';
                            }
                        }

                        return $html;
                    }
                )
                ->removeColumn('id')
                ->editColumn('transaction_date', '{{@format_date($transaction_date)}}')
                ->editColumn('recur_interval', function ($row) {
                    $type = $row->recur_interval == 1 ? Str::singular(__('lang_v1.' . $row->recur_interval_type)) : __('lang_v1.' . $row->recur_interval_type);
                    $recur_interval = $row->recur_interval . $type;

                    if ($row->recur_interval_type == 'months' && !empty($row->subscription_repeat_on)) {
                        $recur_interval .= '<br><small class="text-muted">' . 
                        __('lang_v1.repeat_on') . ': ' . str_ordinal($row->subscription_repeat_on) ;
                    }
                    return $recur_interval;
                })
                ->editColumn('recur_repetitions', function ($row) {
                    return !empty($row->recur_repetitions) ? $row->recur_repetitions : '-';
                })
                ->addColumn('subscription_invoices', function ($row) {
                    $invoices = [];
                    if (!empty($row->subscription_invoices)) {
                        $invoices = $row->subscription_invoices->pluck('invoice_no')->toArray();
                    }

                    $html = '';
                    $count = 0;
                    if (!empty($invoices)) {
                        $imploded_invoices = '<span class="label bg-info">' . implode('</span>, <span class="label bg-info">', $invoices) . '</span>';
                        $count = count($invoices);
                        $html .= '<small>' . $imploded_invoices . '</small>';
                    }
                    if ($count > 0) {
                        $html .= '<br><small class="text-muted">' .
                    __('sale.total') . ': ' . $count . '</small>';
                    }

                    return $html;
                })
                ->addColumn('last_generated', function ($row) {
                    if (!empty($row->subscription_invoices)) {
                        $last_generated_date = $row->subscription_invoices->max('created_at');
                    }
                    return !empty($last_generated_date) ? $last_generated_date->diffForHumans() : '';
                })
                ->addColumn('upcoming_invoice', function ($row) {
                    if (empty($row->recur_stopped_on)) {
                        $last_generated = !empty(count($row->subscription_invoices)) ? \Carbon::parse($row->subscription_invoices->max('transaction_date')) : \Carbon::parse($row->transaction_date);
                        $last_generated_string = $last_generated->format('Y-m-d');
                        $last_generated = \Carbon::parse($last_generated_string);

                        if ($row->recur_interval_type == 'days') {
                            $upcoming_invoice = $last_generated->addDays($row->recur_interval);
                        } elseif ($row->recur_interval_type == 'months') {
                            if (!empty($row->subscription_repeat_on)) {
                                $last_generated_string = $last_generated->format('Y-m');
                                $last_generated = \Carbon::parse($last_generated_string . '-' . $row->subscription_repeat_on);
                            }

                            $upcoming_invoice = $last_generated->addMonths($row->recur_interval);
                        } elseif ($row->recur_interval_type == 'years') {
                            $upcoming_invoice = $last_generated->addYears($row->recur_interval);
                        }
                    }
                    return !empty($upcoming_invoice) ? $this->transactionUtil->format_date($upcoming_invoice) : '';
                })
                ->rawColumns(['action', 'subscription_invoices', 'recur_interval'])
                ->make(true);
                
            return $datatable;
        }
        return view('sale_pos.subscriptions');
    }

    /**
     * Starts or stops a recurring invoice.
     *
     * @param  int  $id
     * @return \Illuminate\Http\Response
     */
    public function toggleRecurringInvoices($id)
    {
        if (!auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');
            $transaction = Transaction::where('business_id', $business_id)
                            ->where('type', 'sell')
                            ->where('is_recurring', 1)
                            ->findorfail($id);

            if (empty($transaction->recur_stopped_on)) {
                $transaction->recur_stopped_on = \Carbon::now();
            } else {
                $transaction->recur_stopped_on = null;
            }
            $transaction->save();

            $output = ['success' => 1,
                    'msg' => trans("lang_v1.updated_success")
                ];
        } catch (\Exception $e) {
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            
            $output = ['success' => 0,
                            'msg' => trans("messages.something_went_wrong")
                        ];
        }

        return $output;
    }

    public function getRewardDetails(Request $request)
    {
        if ($request->session()->get('business.enable_rp') != 1) {
            return '';
        }

        $business_id = request()->session()->get('user.business_id');
        
        $customer_id = $request->input('customer_id');

        $redeem_details = $this->transactionUtil->getRewardRedeemDetails($business_id, $customer_id);
        
        return json_encode($redeem_details);
    }

    public function placeOrdersApi(Request $request)
    {
        try {
            $api_token = $request->header('API-TOKEN');
            $api_settings = $this->moduleUtil->getApiSettings($api_token);

            $business_id = $api_settings->business_id;
            $location_id = $api_settings->location_id;

            $input = $request->only(['products', 'customer_id', 'addresses']);

            //check if all stocks are available
            $variation_ids = [];
            foreach ($input['products'] as $product_data) {
                $variation_ids[] = $product_data['variation_id'];
            }

            $variations_details = $this->getVariationsDetails($business_id, $location_id, $variation_ids);
            $is_valid = true;
            $error_messages = [];
            $sell_lines = [];
            $final_total = 0;
            foreach ($variations_details as $variation_details) {
                if ($variation_details->product->enable_stock == 1) {
                    if (empty($variation_details->variation_location_details[0]) || $variation_details->variation_location_details[0]->qty_available < $input['products'][$variation_details->id]['quantity']) {
                        $is_valid = false;
                        $error_messages[] = 'Only ' . $variation_details->variation_location_details[0]->qty_available . ' ' . $variation_details->product->unit->short_name . ' of '. $input['products'][$variation_details->id]['product_name'] . ' available';
                    }
                }

                //Create product line array
                $sell_lines[] = [
                    'product_id' => $variation_details->product->id,
                    'unit_price_before_discount' => $variation_details->unit_price_inc_tax,
                    'unit_price' => $variation_details->unit_price_inc_tax,
                    'unit_price_inc_tax' => $variation_details->unit_price_inc_tax,
                    'variation_id' => $variation_details->id,
                    'quantity' => $input['products'][$variation_details->id]['quantity'],
                    'item_tax' => 0,
                    'enable_stock' => $variation_details->product->enable_stock,
                    'tax_id' => null,
                ];

                $final_total += ($input['products'][$variation_details->id]['quantity'] * $variation_details->unit_price_inc_tax);
            }

            if (!$is_valid) {
                return $this->respond([
                    'success' => false,
                    'error_messages' => $error_messages
                ]);
            }

            $business = Business::find($business_id);
            $user_id = $business->owner_id;

            $business_data = [
                'id' => $business_id,
                'accounting_method' => $business->accounting_method,
                'location_id' => $location_id
            ];

            $customer = Contact::where('business_id', $business_id)
                            ->whereIn('type', ['customer', 'both'])
                            ->find($input['customer_id']);

            $order_data = [
                'business_id' => $business_id,
                'location_id' => $location_id,
                'contact_id' => $input['customer_id'],
                'final_total' => $final_total,
                'created_by' => $user_id,
                'status' => 'final',
                'payment_status' => 'due',
                'additional_notes' => '',
                'transaction_date' => \Carbon::now(),
                'customer_group_id' => $customer->customer_group_id,
                'tax_rate_id' => null,
                'sale_note' => null,
                'commission_agent' => null,
                'order_addresses' => json_encode($input['addresses']),
                'products' => $sell_lines,
                'is_created_from_api' => 1,
                'discount_type' => 'fixed',
                'discount_amount' => 0
            ];

            $invoice_total = [
                'total_before_tax' => $final_total,
                'tax' => 0,
            ];

            DB::beginTransaction();

            $transaction = $this->transactionUtil->createSellTransaction($business_id, $order_data, $invoice_total, $user_id, false);

            //Create sell lines
            $this->transactionUtil->createOrUpdateSellLines($transaction, $order_data['products'], $order_data['location_id'], false, null, [], false);

            //update product stock
            foreach ($order_data['products'] as $product) {
                if ($product['enable_stock']) {
                    $this->productUtil->decreaseProductQuantity(
                        $product['product_id'],
                        $product['variation_id'],
                        $order_data['location_id'],
                        $product['quantity']
                    );
                }
            }

            $this->transactionUtil->mapPurchaseSell($business_data, $transaction->sell_lines, 'purchase');
            //Auto send notification
            $this->notificationUtil->autoSendNotification($business_id, 'new_sale', $transaction, $transaction->contact);

            DB::commit();

            $receipt = $this->receiptContent($business_id, $transaction->location_id, $transaction->id);

            $output = [
                'success' => 1,
                'transaction' => $transaction,
                'receipt' => $receipt
            ];
        } catch (\Exception $e) {
            DB::rollBack();

            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            $msg = trans("messages.something_went_wrong");
                
            if (get_class($e) == \App\Exceptions\PurchaseSellMismatch::class) {
                $msg = $e->getMessage();
            }

            if (get_class($e) == \App\Exceptions\AdvanceBalanceNotAvailable::class) {
                $msg = $e->getMessage();
            }

            $output = ['success' => 0,
                        'error_messages' => [$msg]
                    ];
        }

        return $this->respond($output);
    }

    private function getVariationsDetails($business_id, $location_id, $variation_ids)
    {
        $variation_details = Variation::whereIn('id', $variation_ids)
                            ->with([
                                'product' => function ($q) use ($business_id) {
                                    $q->where('business_id', $business_id);
                                },
                                'product.unit',
                                'variation_location_details' => function ($q) use ($location_id) {
                                    $q->where('location_id', $location_id);
                                }
                            ])->get();

        return $variation_details;
    }

    public function getTypesOfServiceDetails(Request $request)
    {
        $location_id = $request->input('location_id');
        $types_of_service_id = $request->input('types_of_service_id');

        $business_id = $request->session()->get('user.business_id');

        $types_of_service = TypesOfService::where('business_id', $business_id)
                                        ->where('id', $types_of_service_id)
                                        ->first();

        $price_group_id = !empty($types_of_service->location_price_group[$location_id])
                ? $types_of_service->location_price_group[$location_id] : '';
        $price_group_name = '';
        
        if (!empty($price_group_id)) {
            $price_group = SellingPriceGroup::find($price_group_id);
            $price_group_name = $price_group->name;
        }

        $modal_html = view('types_of_service.pos_form_modal')
                    ->with(compact('types_of_service'))->render();

        return $this->respond([
                'price_group_id' => $price_group_id,
                'packing_charge' => $types_of_service->packing_charge,
                'packing_charge_type' => $types_of_service->packing_charge_type,
                'modal_html' => $modal_html,
                'price_group_name' => $price_group_name
            ]);
    }

    private function __getwarranties()
    {
        $business_id = session()->get('user.business_id');
        $common_settings = session()->get('business.common_settings');
        $is_warranty_enabled = !empty($common_settings['enable_product_warranty']) ? true : false;
        $warranties = $is_warranty_enabled ? Warranty::forDropdown($business_id) : [];
        return $warranties;
    }

    /**
     * Parse the weighing barcode.
     *
     * @return array
     */
    private function __parseWeighingBarcode($scale_barcode)
    {
        $business_id = session()->get('user.business_id');

        $scale_setting = session()->get('business.weighing_scale_setting');

        $error_msg = trans("messages.something_went_wrong");

        //Check for prefix.
        if ((strlen($scale_setting['label_prefix']) == 0) || Str::startsWith($scale_barcode, $scale_setting['label_prefix'])) {
            $scale_barcode = substr($scale_barcode, strlen($scale_setting['label_prefix']));

            //Get product sku, trim left side 0
            $sku = ltrim(substr($scale_barcode, 0, $scale_setting['product_sku_length']+1), '0');

            //Get quantity integer
            $qty_int = substr($scale_barcode, $scale_setting['product_sku_length']+1, $scale_setting['qty_length']+1);

            //Get quantity decimal
            $qty_decimal = '0.' . substr($scale_barcode, $scale_setting['product_sku_length'] + $scale_setting['qty_length'] + 2, $scale_setting['qty_length_decimal']+1);

            $qty = (float)$qty_int + (float)$qty_decimal;

            //Find the variation id
            $result = $this->productUtil->filterProduct($business_id, $sku, null, false, null, [], ['sub_sku'], false, 'exact')->first();

            if (!empty($result)) {
                return ['variation_id' => $result->variation_id,
                        'qty' => $qty,
                        'success' => true
                    ];
            } else {
                $error_msg = trans("lang_v1.sku_not_match", ['sku' => $sku]);
            }
        } else {
            $error_msg = trans("lang_v1.prefix_did_not_match");
        }

        return [
                'success' => false,
                'msg' => $error_msg
            ];
    }

    public function getFeaturedProducts($id)
    {
        $location = BusinessLocation::findOrFail($id);
        $featured_products = $location->getFeaturedProducts();

        if (!empty($featured_products)) {
            return view('sale_pos.partials.featured_products')->with(compact('featured_products'));
        } else {
            return '';
        }
    }

    /**
     * Converts drafts and quotations to invoice
     *
     */
    public function convertToInvoice($id)
    {
        if (!auth()->user()->can('sell.create') && !auth()->user()->can('direct_sell.access')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');

            $transaction = Transaction::with(['sell_lines', 
                            'sell_lines.product', 
                            'sell_lines.variations', 
                            'contact'])
                            ->where('business_id', $business_id)
                            ->where('status', 'draft')
                            ->findOrFail($id);

            $transaction_before = $transaction->replicate();
            $is_direct_sale = $transaction->is_direct_sale;
            //Check Customer credit limit
            $data = [
                'final_total' => $transaction->final_total,
                'contact_id' => $transaction->contact_id,
                'status' => 'final'
            ];
            $is_credit_limit_exeeded = $this->transactionUtil->isCustomerCreditLimitExeeded($data, $id);

            if ($is_credit_limit_exeeded !== false) {
                $credit_limit_amount = $this->transactionUtil->num_f($is_credit_limit_exeeded, true);
                $output = ['success' => 0,
                            'msg' => __('lang_v1.cutomer_credit_limit_exeeded', ['credit_limit' => $credit_limit_amount])
                        ];
                return redirect()
                        ->back()
                        ->with('status', $output);
            }

            DB::beginTransaction();
            //Check if there is a open register, if no then redirect to Create Register screen.
            if (!$is_direct_sale && $this->cashRegisterUtil->countOpenedRegister() == 0) {
                return redirect()->action('CashRegisterController@create');
            }

            $invoice_no = $this->transactionUtil->getInvoiceNumber($business_id, 'final', $transaction->location_id);

            $transaction->invoice_no = $invoice_no;
            $transaction->transaction_date = \Carbon::now();
            $transaction->status = 'final';
            $transaction->sub_status = null;
            $transaction->is_quotation = 0;
            $transaction->save();

            // Update product sale dates
            $this->updateProductSaleDates($transaction);

            //update product stock
            foreach ($transaction->sell_lines as $sell_line) {
                $decrease_qty = $sell_line->quantity;

                if ($sell_line->product->enable_stock == 1) {
                    $this->productUtil->decreaseProductQuantity(
                        $sell_line->product_id,
                        $sell_line->variation_id,
                        $transaction->location_id,
                        $decrease_qty
                    );
                }

                if ($sell_line->product->type == 'combo') {
                    //Decrease quantity of combo as well.
                    $combo_variations = $sell_line->variations->combo_variations;

                    foreach($combo_variations as $key => $value) {
                        $base_unit_multiplier = 1;

                        if(!empty($value['unit_id'])) {
                            $unit = Unit::find($value['unit_id']);
                            $base_unit_multiplier = !empty($unit->base_unit_multiplier) ? $unit->base_unit_multiplier : $base_unit_multiplier;

                        } 

                        $combo_variations[$key]['product_id'] = $sell_line->product_id;
                        $combo_variations[$key]['product_id'] = $sell_line->product_id;
                        $combo_variations[$key]['quantity'] = $value['quantity'] * $decrease_qty * $base_unit_multiplier;
                    }
                    $this->productUtil
                        ->decreaseProductQuantityCombo(
                            $combo_variations,
                            $transaction->location_id
                        );
                }
            }

            //Update payment status
            $this->transactionUtil->updatePaymentStatus($transaction->id, $transaction->final_total);

            $business_details = $this->businessUtil->getDetails($business_id);
            $pos_settings = empty($business_details->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($business_details->pos_settings, true);

            $business = ['id' => $business_id,
                            'accounting_method' => request()->session()->get('business.accounting_method'),
                            'location_id' => $transaction->location_id,
                            'pos_settings' => $pos_settings
                        ];

            try {
                $this->transactionUtil->mapPurchaseSell($business, $transaction->sell_lines, 'purchase');
            } catch (\Exception $e) {
                \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
                $msg = trans("messages.something_went_wrong");
                    
                if (get_class($e) == \App\Exceptions\PurchaseSellMismatch::class) {
                    $msg = $e->getMessage();
                }

                if (get_class($e) == \App\Exceptions\AdvanceBalanceNotAvailable::class) {
                    $msg = $e->getMessage();
                }

                $output = ['success' => 0,
                                'msg' => $msg
                            ];

                return redirect()
                    ->action('SellController@index')
                    ->with('status', $output);
            }
            

            //Auto send notification
            $this->notificationUtil->autoSendNotification($business_id, 'new_sale', $transaction, $transaction->contact);

            $this->transactionUtil->activityLog($transaction, 'edited', $transaction_before);

            DB::commit();

            $output = ['success' => 1, 'msg' => __('lang_v1.converted_to_invoice_successfully', ['invoice_no' => $transaction->invoice_no])];

        } catch (Exception $e) {
            DB::rollBack();
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            $msg = trans("messages.something_went_wrong");
                
            if (get_class($e) == \App\Exceptions\PurchaseSellMismatch::class) {
                $msg = $e->getMessage();
            }

            if (get_class($e) == \App\Exceptions\AdvanceBalanceNotAvailable::class) {
                $msg = $e->getMessage();
            }

            $output = ['success' => 0,
                            'msg' => $msg
                        ];
        }

        return redirect()
                ->action('SellController@index')
                ->with('status', $output);
    }

    /**
     * Converts drafts and quotations to invoice
     *
     */
    public function convertToProforma($id)
    {
        if (!auth()->user()->can('sell.create') && !auth()->user()->can('direct_sell.access')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');

            $transaction = Transaction::where('business_id', $business_id)
                            ->where('status', 'draft')
                            ->findOrFail($id);

            $transaction_before = $transaction->replicate();

            $transaction->sub_status = 'proforma';
            $transaction->save();
            
            $this->transactionUtil->activityLog($transaction, 'edited', $transaction_before);
            
            $output = ['success' => 1, 'msg' => __('lang_v1.converted_to_proforma_successfully')];

        } catch (Exception $e) {
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());

            $output = ['success' => 0,
                            'msg' => trans("messages.something_went_wrong")
                        ];
        }

        return $output;
    }

     /**
     * download pdf for given transaction
     *
     */
    public function downloadPdf($id)
    {   
        if (!(config('constants.enable_download_pdf') && auth()->user()->can("print_invoice"))) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        $receipt_contents = $this->transactionUtil->getPdfContentsForGivenTransaction($business_id, $id);
        $receipt_details = $receipt_contents['receipt_details'];
        $location_details = $receipt_contents['location_details'];
        $is_email_attachment = false;
        
        $blade_file = 'download_pdf';
        if (!empty($receipt_details->is_export)) {
            $blade_file = 'download_export_pdf';
        }
        
        //Generate pdf
        $body = view('sale_pos.receipts.'.$blade_file)
                    ->with(compact('receipt_details', 'location_details', 'is_email_attachment'))
                    ->render();

        $mpdf = new \Mpdf\Mpdf(['tempDir' => public_path('uploads/temp'), 
                    'mode' => 'utf-8', 
                    'autoScriptToLang' => true,
                    'autoLangToFont' => true,
                    'autoVietnamese' => true,
                    'autoArabic' => true,
                    'margin_top' => 8,
                    'margin_bottom' => 8,
                    'format' => 'A4'
                ]);

        $mpdf->useSubstitutions=true;
        $mpdf->SetWatermarkText($receipt_details->business_name, 0.1);
        $mpdf->showWatermarkText = true;
        $mpdf->SetTitle('INVOICE-'.$receipt_details->invoice_no.'.pdf');
        $mpdf->WriteHTML($body);
        $mpdf->Output('INVOICE-'.$receipt_details->invoice_no.'.pdf', 'I');
    }

    /**
     * download pdf for given quotation
     *
     */
    public function downloadQuotationPdf($id)
    {
        if (!(config('constants.enable_download_pdf'))) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $sub_status = !empty(request()->input('sub_status')) ? request()->input('sub_status') : '';
        $receipt_contents = $this->transactionUtil->getPdfContentsForGivenTransaction($business_id, $id);
        $receipt_details = $receipt_contents['receipt_details'];
        $location_details = $receipt_contents['location_details'];

        //Generate pdf
        $body = view('sale_pos.receipts.download_quotation_pdf')
                    ->with(compact('receipt_details', 'location_details', 'sub_status'))
                    ->render();
        $pdf_name = (!empty($sub_status) && $sub_status == 'proforma') ? __('lang_v1.proforma_invoice') : 'QUOTATION';
        $mpdf = new \Mpdf\Mpdf(['tempDir' => public_path('uploads/temp'), 
                    'mode' => 'utf-8', 
                    'autoScriptToLang' => true,
                    'autoLangToFont' => true,
                    'autoVietnamese' => true,
                    'autoArabic' => true,
                    'margin_top' => 8,
                    'margin_bottom' => 8,
                    'format' => 'A4'
                ]);

        $mpdf->useSubstitutions=true;
        $mpdf->SetWatermarkText($receipt_details->business_name, 0.1);
        $mpdf->showWatermarkText = true;
        $mpdf->SetTitle($pdf_name.'-'.$receipt_details->invoice_no.'.pdf');
        $mpdf->WriteHTML($body);
        $mpdf->Output($pdf_name.'-'.$receipt_details->invoice_no.'.pdf', 'I');
    }

     /**
     * download pdf for given shipment
     *
     */
    public function downloadPackingListPdf($id)
    {
        if (!(config('constants.enable_download_pdf'))) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        $receipt_contents = $this->transactionUtil->getPdfContentsForGivenTransaction($business_id, $id);
        $receipt_details = $receipt_contents['receipt_details'];
        $location_details = $receipt_contents['location_details'];

        //Generate pdf
        $body = view('sale_pos.receipts.download_packing_list_pdf')
                    ->with(compact('receipt_details', 'location_details'))
                    ->render();

        $mpdf = new \Mpdf\Mpdf(['tempDir' => public_path('uploads/temp'), 
                    'mode' => 'utf-8', 
                    'autoScriptToLang' => true,
                    'autoLangToFont' => true,
                    'autoVietnamese' => true,
                    'autoArabic' => true,
                    'margin_top' => 8,
                    'margin_bottom' => 8,
                    'format' => 'A4'
                ]);

        $mpdf->useSubstitutions=true;
        $mpdf->SetWatermarkText($receipt_details->business_name, 0.1);
        $mpdf->showWatermarkText = true;
        $mpdf->SetTitle('PACKINGSLIP-'.$receipt_details->invoice_no.'.pdf');
        $mpdf->WriteHTML($body);
        $mpdf->Output('PACKINGSLIP-'.$receipt_details->invoice_no.'.pdf', 'I');
    }

    /**
     * Export POS sales to CSV
     *
     * @return \Illuminate\Http\Response
     */
    public function exportPosSalesCsv()
    {
        // Check permissions
        if (!auth()->user()->can('sell.view') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        
        $filters = [
            'start_date' => request()->input('start_date'),
            'end_date' => request()->input('end_date'),
            'is_direct_sale' => request()->input('is_direct_sale'),
            'location_id' => request()->input('location_id'),
            'customer_id' => request()->input('customer_id'),
            'payment_status' => request()->input('payment_status'),
        ];
        
        $filename = 'pos_sales_items_' . date('Y-m-d_His') . '.csv';
        
        return Excel::download(new \App\Exports\PosSalesExport($filters), $filename, \Maatwebsite\Excel\Excel::CSV);
    }

    /**
     * Export POS sales to Excel
     *
     * @return \Illuminate\Http\Response
     */
    public function exportPosSalesExcel()
    {
        // Check permissions
        if (!auth()->user()->can('sell.view') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        
        $filters = [
            'start_date' => request()->input('start_date'),
            'end_date' => request()->input('end_date'),
            'is_direct_sale' => request()->input('is_direct_sale'),
            'location_id' => request()->input('location_id'),
            'customer_id' => request()->input('customer_id'),
            'payment_status' => request()->input('payment_status'),
        ];
        
        $filename = 'pos_sales_items_' . date('Y-m-d_His') . '.xlsx';
        
        return Excel::download(new \App\Exports\PosSalesExport($filters), $filename, \Maatwebsite\Excel\Excel::XLSX);
    }

    /**
     * Get customer account information for POS
     *
     * @return \Illuminate\Http\Response
     */
    public function getCustomerAccountInfo()
    {
        $business_id = request()->session()->get('user.business_id');
        $contact_id = request()->get('contact_id');

        if (empty($contact_id)) {
            return response()->json([
                'success' => false,
                'msg' => 'Contact ID is required'
            ]);
        }

        $contact = Contact::where('business_id', $business_id)
            ->where('id', $contact_id)
            ->first();

        if (!$contact) {
            return response()->json([
                'success' => false,
                'msg' => 'Contact not found'
            ]);
        }

        // Get gift cards (handle if table doesn't exist)
        $gift_cards = collect([]);
        try {
            if (Schema::hasTable('gift_cards')) {
        $gift_cards = GiftCard::where('business_id', $business_id)
            ->where('contact_id', $contact_id)
            ->where('status', 'active')
            ->where('balance', '>', 0)
            ->get()
            ->map(function($card) {
                return [
                    'card_number' => $card->card_number,
                    'balance' => $card->balance,
                    'expiry_date' => $card->expiry_date ? $this->businessUtil->format_date($card->expiry_date, false) : null,
                ];
            });
            }
        } catch (\Exception $e) {
            \Log::warning('Gift cards table not available: ' . $e->getMessage());
            $gift_cards = collect([]);
        }

        // Get all purchase history. withCount avoids N+1 on sell_lines; the UI
        // only shows item_count and never the per-line data, so skip loading lines.
        $all_purchases = Transaction::where('business_id', $business_id)
            ->where('contact_id', $contact_id)
            ->where('type', 'sell')
            ->where('status', 'final')
            ->withCount('sell_lines')
            ->orderBy('transaction_date', 'desc')
            ->get(['id', 'invoice_no', 'transaction_date', 'final_total', 'payment_status'])
            ->map(function($transaction) {
                return [
                    'id' => $transaction->id,
                    'invoice_no' => $transaction->invoice_no,
                    'date' => $this->businessUtil->format_date($transaction->transaction_date, false),
                    'date_raw' => $transaction->transaction_date,
                    'total' => $transaction->final_total,
                    'payment_status' => $transaction->payment_status,
                    'items' => [],
                    'item_count' => $transaction->sell_lines_count,
                ];
            });

        // Get recent purchases (last 10) for summary
        $recent_purchases = $all_purchases->take(10);

        // Single query for lifetime total + last purchase date (was two full scans).
        $summary = Transaction::where('business_id', $business_id)
            ->where('contact_id', $contact_id)
            ->where('type', 'sell')
            ->where('status', 'final')
            ->selectRaw('COALESCE(SUM(final_total), 0) as lifetime_total, MAX(transaction_date) as last_date')
            ->first();

        $lifetime_purchases = $summary->lifetime_total ?? 0;
        $last_purchase_date = $summary->last_date ?? null;

        if (Schema::hasColumn('contacts', 'lifetime_purchases')) {
            if ($contact->lifetime_purchases != $lifetime_purchases) {
                $contact->lifetime_purchases = $lifetime_purchases;
                $contact->save();
            }
        }

        if ($last_purchase_date && Schema::hasColumn('contacts', 'last_purchase_date')) {
            if (!$contact->last_purchase_date || $contact->last_purchase_date != $last_purchase_date) {
                $contact->last_purchase_date = $last_purchase_date;
                $contact->save();
            }
        }

        // Get reward points if enabled (use loyalty_points if available, otherwise 0)
        $reward_points = 0;
        if (Schema::hasColumn('contacts', 'loyalty_points')) {
        $reward_points = $contact->loyalty_points ?? 0;
        } elseif (Schema::hasColumn('contacts', 'total_rp')) {
            $reward_points = $contact->total_rp ?? 0;
        }

        // Get pending preorders (handle if table doesn't exist)
        $preorders = collect([]);
        try {
            if (Schema::hasTable('preorders')) {
                $preorders_query = \App\Preorder::where('business_id', $business_id)
            ->where('contact_id', $contact_id)
            ->where('status', 'pending')
                    ->with(['product', 'variation'])
                    ->orderBy('order_date', 'desc');
                
                // Debug: Log the query
                \Log::info('Preorders query for contact ' . $contact_id . ': ' . $preorders_query->toSql());
                
                $preorders = $preorders_query->get();
                
                // Debug: Log count
                \Log::info('Preorders found: ' . $preorders->count());
                
                $preorders = $preorders->map(function($preorder) {
                return [
                    'id' => $preorder->id,
                        'product_name' => $preorder->product ? $preorder->product->name : 'N/A',
                        'artist' => $preorder->product ? ($preorder->product->artist ?? '') : '',
                        'sub_sku' => $preorder->variation ? ($preorder->variation->sub_sku ?? 'N/A') : 'N/A',
                    'quantity' => $preorder->quantity,
                    'order_date' => $this->businessUtil->format_date($preorder->order_date, false),
                    'expected_date' => $preorder->expected_date ? $this->businessUtil->format_date($preorder->expected_date, false) : null,
                    'notes' => $preorder->notes,
                ];
            });
            } else {
                \Log::warning('Preorders table does not exist');
            }
        } catch (\Exception $e) {
            \Log::error('Error fetching preorders: ' . $e->getMessage() . ' | Trace: ' . $e->getTraceAsString());
            $preorders = collect([]);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'contact' => [
                    'id' => $contact->id,
                    'name' => $contact->name,
                    'balance' => $contact->balance ?? 0,
                    'lifetime_purchases' => $lifetime_purchases,
                    'loyalty_points' => Schema::hasColumn('contacts', 'loyalty_points') ? ($contact->loyalty_points ?? 0) : 0,
                    'loyalty_tier' => Schema::hasColumn('contacts', 'loyalty_tier') ? ($contact->loyalty_tier ?? 'Bronze') : 'Bronze',
                    'last_purchase_date' => (Schema::hasColumn('contacts', 'last_purchase_date') && $contact->last_purchase_date) ? $this->businessUtil->format_date($contact->last_purchase_date, false) : null,
                    'reward_points' => $reward_points,
                ],
                'gift_cards' => $gift_cards,
                'preorders' => $preorders->values()->all(), // Convert collection to array
                'recent_purchases' => $recent_purchases,
                'all_purchases' => $all_purchases,
                'total_purchases_count' => $all_purchases->count(),
                'total_gift_card_balance' => $gift_cards->sum('balance'),
            ]
        ]);
    }

    /**
     * Lookup gift card by card number
     *
     * @return \Illuminate\Http\Response
     */
    public function lookupGiftCard()
    {
        $business_id = request()->session()->get('user.business_id');
        $card_number = trim((string) request()->get('card_number'));

        if (empty($card_number)) {
            return response()->json([
                'success' => false,
                'msg' => 'Card number is required'
            ]);
        }

        $gift_card = GiftCard::where('business_id', $business_id)
            ->where('card_number', $card_number)
            ->first();

        if (!$gift_card) {
            // Not sold in store: it may be a nivessa.com gift card, whose
            // balance lives on the website (Sarah, 2026-12-23).
            return response()->json(\App\Services\OnlineGiftCards::lookup($card_number));
        }

        if (!$gift_card->isValid()) {
            return response()->json([
                'success' => false,
                'msg' => 'Gift card is not valid (expired, inactive, or has no balance)'
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'card_number' => $gift_card->card_number,
                'balance' => $gift_card->balance,
                'expiry_date' => $gift_card->expiry_date ? $this->businessUtil->format_date($gift_card->expiry_date, false) : null,
                'contact_name' => $gift_card->contact ? $gift_card->contact->name : null,
            ]
        ]);
    }

    /**
     * Update customer loyalty information after a purchase
     */
    private function updateCustomerLoyalty($contact_id, $business_id, $final_total)
    {
        try {
            $contact = Contact::where('business_id', $business_id)
                ->where('id', $contact_id)
                ->first();

            if (!$contact || $contact->is_default == 1) {
                return; // Skip walk-in customers
            }

            // Calculate lifetime purchases
            $lifetime_purchases = Transaction::where('business_id', $business_id)
                ->where('contact_id', $contact_id)
                ->where('type', 'sell')
                ->where('status', 'final')
                ->sum('final_total');

            // Update lifetime purchases
            $contact->lifetime_purchases = $lifetime_purchases;

            // Get last purchase date
            $last_purchase = Transaction::where('business_id', $business_id)
                ->where('contact_id', $contact_id)
                ->where('type', 'sell')
                ->where('status', 'final')
                ->orderBy('transaction_date', 'desc')
                ->first();

            if ($last_purchase) {
                $contact->last_purchase_date = $last_purchase->transaction_date;
            }

            // Store(s) shopped + visit count — stored here (not computed live
            // via a JOIN on the Customers page) for the same reason
            // lifetime_purchases is stored: recalculating this per-sale for
            // one contact's own history is cheap; recomputing it for every
            // contact on every page load was not (5-7s per Customers load).
            $shopStats = DB::table('transactions')
                ->leftJoin('business_locations', 'business_locations.id', '=', 'transactions.location_id')
                ->where('transactions.business_id', $business_id)
                ->where('transactions.contact_id', $contact_id)
                ->where('transactions.type', 'sell')
                ->where('transactions.status', 'final')
                ->selectRaw("GROUP_CONCAT(DISTINCT business_locations.name ORDER BY business_locations.name SEPARATOR ', ') as shop_locations, COUNT(DISTINCT transactions.id) as visit_count")
                ->first();
            $contact->shop_locations = $shopStats->shop_locations ?? null;
            $contact->visit_count = (int) ($shopStats->visit_count ?? 0);

            // Determine loyalty tier based on lifetime purchases
            $tier = LoyaltyTier::getTierForPurchaseAmount($business_id, $lifetime_purchases);
            $old_tier = $contact->loyalty_tier;
            
            if ($tier) {
                $contact->loyalty_tier = $tier->name;
            } else {
                // Default to lowest tier if no tier found
                $contact->loyalty_tier = 'Bronze';
            }

            // Sync loyalty_points with total_rp (reward points)
            // loyalty_points should match total_rp for consistency
            if (!empty($contact->total_rp)) {
                $contact->loyalty_points = (int)$contact->total_rp;
            }

            $contact->save();

            // Log tier upgrade if it happened
            if ($old_tier != $contact->loyalty_tier && !empty($old_tier)) {
                \Log::info("Customer {$contact_id} upgraded from {$old_tier} to {$contact->loyalty_tier}");
            }
        } catch (\Exception $e) {
            \Log::error("Error updating customer loyalty: " . $e->getMessage());
        }
    }

    /**
     * Sarah 2026-07-17: automatic CUMULATIVE store-credit loyalty reward.
     *
     * Delegates to SpendRewardService, which recomputes the customer's running
     * qualifying pre-tax spend — across all their sales since the program start
     * date, minus any store credit used — and grants one reward per newly-
     * crossed bracket ($5 per $100 by default; all editable in Settings →
     * Store Credit Rewards). Walk-in customers are skipped, and because the
     * total is recomputed from the transactions table each time, a re-saved
     * sale can't double-credit. This sale is already persisted (transaction +
     * payment + redeem rows) by the time we get here, so it's counted.
     *
     * @param  \App\Transaction  $transaction  the finalized sell
     */
    private function grantSpendReward($transaction)
    {
        try {
            $contact = Contact::find($transaction->contact_id);
            if (!$contact) {
                return;
            }
            app(\App\Services\SpendRewardService::class)->applyForContact($contact, $transaction);
        } catch (\Exception $e) {
            \Log::error('Error granting spend reward: ' . $e->getMessage());
        }
    }

    /**
     * Update product sale dates when a sale is finalized
     */
    private function updateProductSaleDates($transaction)
    {
        try {
            $sale_date = \Carbon\Carbon::parse($transaction->transaction_date)->format('Y-m-d');
            
            // Get unique product IDs from sell lines (exclude null/zero IDs which are manual products)
            // product_id is an integer column in transaction_sell_lines
            $product_ids = \App\TransactionSellLine::where('transaction_id', $transaction->id)
                ->whereNotNull('product_id')
                ->where('product_id', '>', 0)
                ->distinct()
                ->pluck('product_id')
                ->toArray();

            if (empty($product_ids)) {
                return;
            }

            // Update last_sale_date for all products sold
            \App\Product::whereIn('id', $product_ids)
                ->update(['last_sale_date' => $sale_date]);
                
        } catch (\Exception $e) {
            \Log::error("Error updating product sale dates: " . $e->getMessage());
        }
    }

    // Compare each line's cashier-entered price against the variation's
    // sticker price; write an override row for every line that differs by
    // more than a cent. Manual products (no product_id) skip — there's no
    // baseline to compare against. Quoted at /admin/pos-overrides.
    // Creates a GiftCard for each Gift Card line (sub_sku GIFTCARD) that
    // carries the code the cashier entered. Never throws into the sale: a
    // duplicate or missing code is logged and the card can be added by hand
    // at /gift-cards.
    private function activateSoldGiftCards($transaction, array $postedProducts = [])
    {
        if ($transaction->status !== 'final' || !Schema::hasTable('gift_cards')) {
            return;
        }
        $giftCardVariationIds = \DB::table('variations')->where('sub_sku', 'GIFTCARD')->pluck('id')->all();
        if (empty($giftCardVariationIds)) {
            return;
        }
        foreach ($postedProducts as $p) {
            if (!in_array($p['variation_id'] ?? null, $giftCardVariationIds)) {
                continue;
            }
            $code = strtoupper(trim((string) ($p['gift_card_code'] ?? '')));
            if ($code === '') {
                \Log::warning('pos_gift_card_no_code', ['transaction_id' => $transaction->id]);
                continue;
            }
            $price = $this->transactionUtil->num_uf($p['unit_price_inc_tax'] ?? 0);
            $qty = $this->transactionUtil->num_uf($p['quantity'] ?? 1) ?: 1;
            $amount = round($price * $qty, 2);
            if ($amount <= 0) {
                continue;
            }
            // withTrashed: deleted cards keep their code (unique index), so
            // a deleted code can't be reused either.
            $exists = GiftCard::withTrashed()->where('business_id', $transaction->business_id)->where('card_number', $code)->exists();
            if ($exists) {
                // Taken since the register showed it (two registers, same
                // second). Keep the sale; the card needs a new code by hand.
                \Log::warning('pos_gift_card_duplicate_code', ['code' => $code, 'transaction_id' => $transaction->id]);
                continue;
            }
            $contactId = $transaction->contact_id;
            $isWalkIn = \App\Contact::where('id', $contactId)->value('is_default');
            // Promo days (config bucks_promos.gift_card_bonus_days): the
            // free bonus is loaded on top of what the customer paid.
            $bonus = GiftCard::promoBonusFor($amount);
            $notes = 'Sold at the register, invoice ' . $transaction->invoice_no;
            if ($bonus > 0) {
                $notes .= '. Paid $' . number_format($amount, 2) . ' + $' . number_format($bonus, 2) . ' free promo bonus';
            }
            GiftCard::create([
                'business_id' => $transaction->business_id,
                'card_number' => $code,
                'contact_id' => $isWalkIn ? null : $contactId,
                'initial_value' => $amount + $bonus,
                'balance' => $amount + $bonus,
                'expiry_date' => null,
                'status' => 'active',
                'notes' => $notes,
                'created_by' => auth()->user()->id ?? $transaction->created_by,
            ]);
        }
    }

    // Deducts each "Gift Card" payment (custom_pay_2) from the card whose
    // code the register put in that payment's Transaction No. box. Row-locks
    // the card like the website's charge endpoint so a web order and a
    // register sale can't spend the same balance. Never throws into the sale.
    private function redeemGiftCardPayments($transaction, array $payments = [])
    {
        if ($transaction->status !== 'final' || !Schema::hasTable('gift_cards')) {
            return;
        }
        foreach ($payments as $pay) {
            if (($pay['method'] ?? '') !== 'custom_pay_2') {
                continue;
            }
            $code = strtoupper(trim((string) ($pay['transaction_no_2'] ?? '')));
            $amount = round($this->transactionUtil->num_uf($pay['amount'] ?? 0), 2);
            if ($code === '' || $amount <= 0) {
                \Log::warning('pos_gift_card_payment_no_code', ['transaction_id' => $transaction->id]);
                continue;
            }
            \DB::transaction(function () use ($transaction, $code, $amount) {
                $card = GiftCard::where('business_id', $transaction->business_id)
                    ->where('card_number', $code)
                    ->lockForUpdate()
                    ->first();
                if (!$card) {
                    // Online (nivessa.com) card: OnlineGiftCards::settleSale
                    // takes the money off it once this sale is committed.
                    return;
                }
                $charge = min($amount, (float) $card->balance);
                if ($charge < $amount) {
                    \Log::warning('pos_gift_card_payment_short', ['code' => $code, 'wanted' => $amount, 'had' => $card->balance, 'transaction_id' => $transaction->id]);
                }
                $card->balance = round((float) $card->balance - $charge, 2);
                if ($card->balance <= 0) {
                    $card->balance = 0;
                    $card->status = 'used';
                }
                $stamp = now()->toDateTimeString();
                $card->notes = trim(($card->notes ?? '') . "\n[{$stamp}] used {$charge} at the register, invoice {$transaction->invoice_no}");
                $card->save();
            });
        }
    }

    private function logPosPriceOverrides($transaction, array $postedProducts = [])
    {
        $businessId = $transaction->business_id;
        $locationId = $transaction->location_id;
        $userId = auth()->user()->id ?? null;

        // Pull ALL sell lines for this transaction (including manual / no
        // product_id ones). Two paths log a row:
        //   1) Cashier filled the modal reason (deliberate override) — always
        //      log, regardless of whether the product has a catalog baseline
        //      or whether the sticker matches the sold price.
        //   2) Catalog product whose sold price differs from the variation
        //      sticker by ≥ 1 cent — log even if reason is empty (covers any
        //      pre-modal flow / inline edits we still want to audit).
        $lines = \App\TransactionSellLine::where('transaction_id', $transaction->id)
            ->whereNull('parent_sell_line_id')
            ->get();

        // Gift cards are sold at whatever amount the customer loads, so a
        // price different from the $1 catalog price is expected, not an override.
        $giftCardVariationIds = \DB::table('variations')->where('sub_sku', 'GIFTCARD')->pluck('id')->all();
        if (!empty($giftCardVariationIds)) {
            $lines = $lines->reject(function ($line) use ($giftCardVariationIds) {
                return in_array($line->variation_id, $giftCardVariationIds);
            })->values();
        }

        if ($lines->isEmpty()) {
            return;
        }

        $variationIds = $lines->pluck('variation_id')->filter()->unique()->values();
        $productIds = $lines->pluck('product_id')->filter()->unique()->values();

        $variationPrices = $variationIds->isNotEmpty()
            ? \DB::table('variations')->whereIn('id', $variationIds)->pluck('sell_price_inc_tax', 'id')
            : collect();

        $products = $productIds->isNotEmpty()
            ? \App\Product::whereIn('id', $productIds)->get(['id', 'name', 'artist'])->keyBy('id')
            : collect();

        // Build lookups keyed by (product_id, variation_id) from the posted
        // form. Posted array is positional, so we ALSO keep flat lists so
        // manual lines (which lack a real product_id) can still pair up by
        // row order. Posted manual rows pass product_id="manual" + a real
        // product_name/product_artist — capture both so the audit shows the
        // cashier-entered name instead of "(unnamed)".
        $reasonByKey = [];
        $stickerByKey = [];
        $reasonsFlat = [];
        $stickersFlat = [];
        $manualNamesFlat = [];
        foreach ($postedProducts as $idx => $p) {
            $r = trim((string) ($p['price_override_reason'] ?? ''));
            if ($r === '') {
                continue;
            }
            $reasonsFlat[] = $r;
            $postedSticker = $p['price_override_sticker'] ?? '';
            $stickersFlat[] = is_numeric($postedSticker) ? (float) $postedSticker : null;
            $manualNamesFlat[] = [
                'name' => trim((string) ($p['product_name'] ?? '')),
                'artist' => trim((string) ($p['product_artist'] ?? '')),
            ];
            $pid = $p['product_id'] ?? null;
            $vid = $p['variation_id'] ?? null;
            if ($pid && $vid && is_numeric($pid) && is_numeric($vid)) {
                $reasonByKey[$pid . ':' . $vid] = $r;
                if (is_numeric($postedSticker)) {
                    $stickerByKey[$pid . ':' . $vid] = (float) $postedSticker;
                }
            }
        }

        $rows = [];
        $now = now();
        $tableHasReason = \Schema::hasColumn('pos_price_overrides', 'reason');

        foreach ($lines as $line) {
            $sysPrice = isset($variationPrices[$line->variation_id])
                ? (float) $variationPrices[$line->variation_id] : 0;
            $soldPrice = (float) $line->unit_price_inc_tax;

            // Pick the reason: keyed lookup first (most precise), then fall
            // back to FIFO consumption of the flat list — a cashier can't
            // produce more reasons than they have edited lines.
            $reason = null;
            $manualName = null;
            $postedSticker = null;
            if ($line->product_id && $line->variation_id) {
                $reason = $reasonByKey[$line->product_id . ':' . $line->variation_id] ?? null;
                $postedSticker = $stickerByKey[$line->product_id . ':' . $line->variation_id] ?? null;
            }
            if ($reason === null && !empty($reasonsFlat)) {
                $reason = array_shift($reasonsFlat);
                $postedSticker = array_shift($stickersFlat);
                $manualName = array_shift($manualNamesFlat);
            }

            // If we have no catalog baseline, fall back to the sticker the
            // modal captured (the value the cashier SAW when they opened the
            // modal). Manual / quick-add lines hit this path.
            if ($sysPrice <= 0 && $postedSticker !== null && $postedSticker > 0) {
                $sysPrice = $postedSticker;
            }

            $hasReason = $reason !== null && $reason !== '';
            $diff = $sysPrice > 0 ? ($soldPrice - $sysPrice) : 0;
            $hasDiff = $sysPrice > 0 && abs($diff) >= 0.01;

            // Log if either: (a) cashier filled the reason via the modal, or
            // (b) catalog product was sold for a different price than sticker.
            // Skip otherwise — no signal worth recording.
            if (!$hasReason && !$hasDiff) {
                continue;
            }

            $product = $line->product_id ? ($products[$line->product_id] ?? null) : null;
            $name = $product ? (string) $product->name : ($manualName['name'] ?? '');
            $artist = $product && isset($product->artist) ? (string) $product->artist : ($manualName['artist'] ?? '');

            $row = [
                'business_id' => $businessId,
                'business_location_id' => $locationId,
                'transaction_id' => $transaction->id,
                'transaction_sell_line_id' => $line->id,
                'product_id' => $line->product_id ?: null,
                'variation_id' => $line->variation_id ?: null,
                'product_name' => $name !== '' ? mb_substr($name, 0, 191) : null,
                'artist' => $artist !== '' ? mb_substr($artist, 0, 191) : null,
                'system_price' => round($sysPrice, 4),
                'sold_price' => round($soldPrice, 4),
                'diff' => round($diff, 4),
                'user_id' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if ($tableHasReason) {
                $row['reason'] = $reason ? mb_substr($reason, 0, 1000) : null;
            }
            $rows[] = $row;
        }

        if (!empty($rows)) {
            \DB::table('pos_price_overrides')->insert($rows);
        }
    }

    /**
     * Send payment to Clover device
     *
     * @param int $id Transaction ID
     * @return \Illuminate\Http\JsonResponse
     */
    public function sendToClover($id)
    {
        try {
            $cloverService = new \App\Services\CloverService();
            
            if (!$cloverService->isConfigured()) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Clover API credentials not configured.'
                ]);
            }

            $transaction = Transaction::findOrFail($id);
            
            if ($transaction->type !== 'sell' || $transaction->status !== 'final') {
                return response()->json([
                    'success' => false,
                    'msg' => 'Transaction must be a finalized sale.'
                ]);
            }

            $result = $cloverService->sendPayment($transaction->final_total, $transaction->invoice_no);

            return response()->json($result);
        } catch (\Exception $e) {
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'msg' => 'Error: ' . $e->getMessage()
            ]);
        }
    }

    /**
     * Get Clover payment status
     *
     * @param string $paymentId
     * @return \Illuminate\Http\JsonResponse
     */
    public function getCloverPaymentStatus($paymentId)
    {
        try {
            $cloverService = new \App\Services\CloverService();
            
            if (!$cloverService->isConfigured()) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Clover API credentials not configured.'
                ]);
            }

            $result = $cloverService->getPaymentStatus($paymentId);

            return response()->json($result);
        } catch (\Exception $e) {
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            
            return response()->json([
                'success' => false,
                'msg' => 'Error: ' . $e->getMessage()
            ]);
        }
    }

    /**
     * Export manually added products from POS
     *
     * @return \Illuminate\Http\Response
     */
    public function exportManualProducts(Request $request)
    {
        // Check permissions
        if (!auth()->user()->can('sell.view') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        
        $filename = 'manual_products_' . date('Y-m-d_His') . '.csv';
        
        return Excel::download(new \App\Exports\ManualProductsExport(), $filename, \Maatwebsite\Excel\Excel::CSV);
    }
}
