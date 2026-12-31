<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// Listing (barcoding) commissions owed to staff.
//
// Mirrors the EXACT commission employees already see on the Employee
// Leaderboard (ReportController::barcodingCommissionByUser): a person earns
// 2% of the sale value (quantity × unit_price_inc_tax) of every item THEY
// listed/barcoded (products.created_by) that has since SOLD on a final sell,
// as long as the product was listed on/after the 2026-05-15 rollout and isn't
// in an excluded category (sealed/new stock, gear, apparel, etc.). Keeping the
// formula identical here means this payables view agrees with what each
// employee was shown they earned.
//
// "Paid" is tracked here, not in the DB (Sarah doesn't run migrations): each
// payout snapshots the exact sell-line ids it covered to
// storage/app/listing-commission-payouts.json. Owed = qualifying sold lines not
// in any payout, so marking paid never double-counts and a payout can be undone.
class ListingCommissionController extends Controller
{
    const PAYOUTS_FILE = 'listing-commission-payouts.json';
    const SALES_PAYOUTS_FILE = 'sales-commission-payouts.json';
    const FREEZE_FILE = 'commission-freeze.json';
    const DEFAULT_FROM = '2026-05-15';
    const SALES_BONUS_FROM = '2026-06-15'; // sales-goal bonus go-live (matches leaderboard)
    // Commission rates live in App\Support\PayRates, by sale date.
    const PARTY_NET_PRETAX = '(tsl.quantity - COALESCE(tsl.quantity_returned, 0)) * (tsl.unit_price_inc_tax - COALESCE(tsl.item_tax, 0))';
    const PARTY_DEFAULT_PERCENT = 3.0; // Sarah 2026-11-12: 3% of party-window sales when guests checked in
    const PARTY_DEFAULT_FROM = '18:00'; // 6 PM, matches the from_h/to_h defaults above
    const PARTY_MIN_CHECKINS = 5; // fewer checked-in guests = not a party, no bonus
    const PARTY_CARRY_FROM = '2026-11-01'; // unpaid parties from here on stay owed until paid (Sarah 11/12: not 10/18)

    // Category exclusions copied verbatim from barcodingCommissionByUser so the
    // owed numbers match the leaderboard exactly.
    private $excludedCategoryPatterns = ['%sealed%', '%new vinyl%', '%new cd%', '%new cassette%'];
    private $excludedCategoryNames = [
        'audio gear', 'record players', 'record player',
        'trading cards', 'apparel', 'clothing', 'video games',
        'gift items', 'toys', 'accessories & novelties',
        'acessories & novelties', 'pictures & posters',
    ];

    // Staff temporarily away and told not to accrue commission while gone
    // (Sarah 2026-08-20, confirmed multiple times): sales after this date
    // don't count until she says they're back. Keyed by lowercase first name,
    // same matching style as the exclusion lists below. Update/remove an entry
    // when someone returns.
    private $commissionCutoffByFirstName = [
        'clark' => '2026-07-16', // traveling, out until further notice
        'clyde' => '2026-08-12', // left last minute for a month
        'mica'  => '2026-08-12', // last day
        'zella' => '2026-08-06', // time off 8/8-8/21, only worked 8/6 this period
        'willy' => '2026-10-18', // on leave from 10/19, no commission while out (Sarah 11/25)
        'davis' => '2026-11-15', // last day 11/15/26 (Sarah 11/25)
    ];

    // Owners / back-office + departed non-floor accounts that don't get paid
    // listing commission (mirrors the Employee Leaderboard roster). Owner
    // accounts are also the creator-of-record for bulk/imported listings, so
    // leaving them in inflates counts (e.g. Jon showed 48k listed items).
    // 'henry' left the company (Sarah 2026-06-02). Excluded by first name.
    // 'insha' does not get listing commission (Sarah 2026-07-09).
    // 'jennifer' and 'ece' are not working here right now, so they're hidden and
    // earn no commission while out (Sarah 2026-07-09). Ece is expected back —
    // when she returns, remove 'ece' from this list to re-enable her.
    private $excludedOwnerFirstNames = ['jon', 'jonathan', 'sarah', 'sohaib', 'fatteen', 'henry', 'insha', 'jennifer', 'ece'];

    // Fatteen's ERP account is named "Nerdy Solutions", so the first-name list
    // above misses it. Also drop any account whose full name contains these.
    private $excludedNameContains = ['nerdy'];

    // True if a display name belongs to an excluded person (owner/back-office or
    // someone not currently working here). Matches the same first-name and
    // name-contains rules the SQL uses, so a person dropped from the queries also
    // can't slip back in through the sales-bonus / payout-ledger merge.
    private function isExcludedName($name)
    {
        $name = strtolower(trim((string) $name));
        if ($name === '') { return false; }
        $first = explode(' ', $name)[0];
        if (in_array($first, $this->excludedOwnerFirstNames, true)) { return true; }
        foreach ($this->excludedNameContains as $needle) {
            if (strpos($name, $needle) !== false) { return true; }
        }
        return false;
    }

    public function index(Request $request)
    {
        // Fixed to the program start. "Owed" = everything unpaid since 2026-05-15,
        // which is exactly what each employee sees on My Earnings (paid items
        // already drop off, so there's no need to filter by "since last
        // payment" — the unpaid list IS what's left). An adjustable date only
        // made this page disagree with the employee view (Sarah 2026-06-21).
        $from = self::DEFAULT_FROM;
        $businessId = $request->session()->get('user.business_id');

        // Whole-page cache (Sarah 2026-11-12: page took ~60s and 502'd). Busts
        // the moment any payout/freeze/party ledger changes (file times are in
        // the key), otherwise refreshes every 15 minutes. ?fresh=1 forces a rebuild.
        $pageKey = $this->commissionsPageKey($businessId, $request);
        $lastGoodKey = $this->commissionsPageKey($businessId, $request, false);
        if (!$request->input('timing') && !$request->input('fresh') && !$request->input('cachetest')) {
            $cachedPage = \Cache::get($pageKey);
            if (!$cachedPage && ($cachedPage = \Cache::get($lastGoodKey))) {
                // Same ledgers, just older than 15 min: show it now and rebuild
                // after the response is sent, so nobody waits ~30s.
                $rebuild = $request->duplicate(array_merge($request->query(), ['fresh' => 1]));
                $rebuild->setLaravelSession($request->session());
                app()->terminating(function () use ($rebuild) {
                    try { $this->index($rebuild); } catch (\Throwable $e) { \Log::warning('commissions rebuild failed: ' . $e->getMessage()); }
                });
            }
            if ($cachedPage) {
                return response()->view('admin.listing_commissions', $cachedPage)
                    ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
                    ->header('Pragma', 'no-cache');
            }
        }

        $paid = $this->loadPayouts();
        $paidLineIds = $this->paidLineIds($paid);
        $paidSet = array_flip($paidLineIds);

        // Actual dollars paid to each person (from the payout ledger) — this is
        // the real money paid, NOT scoped to the listing date, so it always
        // reflects what you actually handed them.
        $paidByUser = [];
        foreach ($paid as $pp) {
            $uid = (int) ($pp['user_id'] ?? 0);
            if ($uid > 0) { $paidByUser[$uid] = ($paidByUser[$uid] ?? 0) + (float) ($pp['amount'] ?? 0); }
        }

        // ALL qualifying sold lines (paid + unpaid) for the window so Earned
        // and Owed both move with the date. At the default May-15 window,
        // Earned = Paid + Owed reconciles with the Leaderboard / My Earnings.
        $__t = microtime(true); $__timing = []; $__mark = function ($n) use (&$__t, &$__timing) { $__timing[$n] = round(microtime(true) - $__t, 2); $__t = microtime(true); };
        $lines = $this->ownedSoldLines($businessId, $from, []);
        $listedTotals = $this->listedTotalsByUser($businessId, $from);

        $people = [];
        foreach ($lines as $row) {
            $uid = $row->user_id;
            if (!isset($people[$uid])) {
                $lt = $listedTotals->get($uid);
                $people[$uid] = (object) [
                    'user_id'      => $uid,
                    'name'         => $this->personName($row),
                    'listed_count' => (int) ($lt->listed_count ?? 0),
                    'listed_value' => (float) ($lt->listed_value ?? 0),
                    'sold_count'   => 0,
                    'sale_total'   => 0.0,
                    'earned'       => 0.0,
                    'paid'         => round($paidByUser[$uid] ?? 0, 2),
                    'owed'         => 0.0,
                    'count'        => 0, // unpaid sold lines (what Mark paid covers)
                ];
            }
            $amt = (float) $row->sale_amount;
            $comm = $amt * \App\Support\PayRates::listing($row->transaction_date);
            $people[$uid]->sold_count++;
            $people[$uid]->sale_total += $amt;
            $people[$uid]->earned += $comm;
            if (!isset($paidSet[(int) $row->line_id])) {
                $people[$uid]->owed += $comm;
                $people[$uid]->count++;
            }
        }
        // Sales-goal bonus per employee (cumulative since it went live
        // 2026-06-15), now with its own payout ledger so sales commission can be
        // marked paid just like listing. Earned reuses the exact leaderboard
        // math, so it reconciles with the Employee Leaderboard to the penny.
        $__mark('lines');
        $salesSummary = $this->salesSummaryByUser($businessId);

        // Make sure people who earned a sales bonus but have no listing lines
        // still appear on the page.
        $byId = [];
        foreach ($people as $p) { $byId[(int) $p->user_id] = $p; }
        foreach ($salesSummary as $uid => $s) {
            $uid = (int) $uid;
            if (!isset($byId[$uid])) {
                $u = DB::table('users')->where('id', $uid)->first();
                $byId[$uid] = (object) [
                    'user_id' => $uid,
                    'name'    => $u ? (trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->surname ?? ('User #' . $uid))) : ('User #' . $uid),
                    'listed_count' => 0, 'listed_value' => 0.0, 'sold_count' => 0,
                    'sale_total' => 0.0, 'earned' => 0.0, 'paid' => 0.0, 'owed' => 0.0, 'count' => 0,
                ];
            }
        }
        $__mark('sales_summary');
        $stores = $this->primaryStoreByUser($businessId);
        $partyAdj = $this->partySplitAdjustmentsByUser();
        $partyPaidManual = $this->manualPartyEarnedByUser();
        $periodSales = $this->periodSalesOwedByUser($businessId, $salesSummary);
        // Make sure a floor helper who only shows up via a party split (no listing
        // and no raw sales bonus of their own) still appears on the page.
        foreach ($partyAdj as $uid => $amt) {
            $uid = (int) $uid;
            if (!isset($byId[$uid])) {
                $u = DB::table('users')->where('id', $uid)->first();
                $byId[$uid] = (object) [
                    'user_id' => $uid,
                    'name'    => $u ? (trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->surname ?? ('User #' . $uid))) : ('User #' . $uid),
                    'listed_count' => 0, 'listed_value' => 0.0, 'sold_count' => 0,
                    'sale_total' => 0.0, 'earned' => 0.0, 'paid' => 0.0, 'owed' => 0.0, 'count' => 0,
                ];
            }
        }
        foreach ($byId as $uid => $p) {
            $p->store = $stores[(int) $uid] ?? '';
            $s = $salesSummary->get($uid);
            $p->sales_earned   = $s ? (float) $s->earned   : 0.0;
            // Listening-party split: shift the sales bonus by the applied
            // redistribution (helpers +, cashiers -). Sums to zero store-wide, so
            // total payout is unchanged — it just moves each party's bonus onto
            // the floor helper who earned it.
            $p->party_split = round($partyAdj[(int) $uid] ?? 0, 2);
            $p->party_paid = round($partyPaidManual[(int) $uid] ?? 0, 2);
            $p->sales_earned = round($p->sales_earned + $p->party_split, 2);
            $p->sales_paid     = $s ? (float) $s->paid     : 0.0;
            $p->sales_owed     = $s ? (float) $s->owed     : 0.0;
            $p->sales_goal     = $s ? (float) $s->goal     : 0.0;
            $p->sales_achieved = $s ? (float) $s->achieved : 0.0;
            // NET per type = earned minus paid (can go NEGATIVE = a credit from
            // an overpayment). Unlike the "owed" columns (which floor at 0), these
            // two always add up to Pay now, so every row reconciles.
            //
            // Party money gets special handling here (Sarah 2026-08-20): it should
            // bring sales owed DOWN like any payment, but never by itself push
            // someone into "overpaid/credit" — Andy/Zak went negative the moment
            // their $7.67 party payment landed on an already-small balance, which
            // reads as "overpaid" when really they're just settled. A genuine
            // overpayment unrelated to party (Davis, Clyde, Mica) should still show.
            // So: compute the non-party net first, let party zero it out (floor 0),
            // but if it was ALREADY negative before party, leave that real credit as-is.
            // PERIOD-BASED (2026-10-01): sales owed = this person's day-by-day
            // bonus for every day AFTER their last "settle sales" payout, through
            // today (same engine as /my-earnings/daily, so Sarah can audit it
            // there). Not a lifetime earned-minus-paid: that recompute drifted
            // every time old days re-targeted, and party payouts (which live in
            // the same ledger) were silently eating the next month's sales bonus.
            $p->sales_net = round((float) ($periodSales['owed'][(int) $uid] ?? 0), 2);
            $p->sales_period_from = $periodSales['from'][(int) $uid] ?? self::SALES_BONUS_FROM;
            $p->listing_net = round($p->earned - $p->paid, 2);
            // CREDITS stay separate (Sarah 2026-10-01: "keep all negative owed
            // amounts separate"). A lifetime overpayment - sales paid (party
            // payouts excluded) above sales earned, or listing paid above listing
            // earned - is shown in its own section below the pay table and is
            // NEVER netted against what's being paid now.
            // Sales credit is no longer shown (Sarah 10/29 "i do not trust this
            // small credit"): sales are paid per period, and recomputing old
            // paid days with today's targets made fake credits (Davis, Zak,
            // Jacob). Listing credit below is real (dollar ledger).
            $p->credit_sales   = 0.0;
            $p->credit_listing = round(min(0, $p->listing_net), 2);
            $p->credit_total   = round($p->credit_sales + $p->credit_listing, 2);
            $p->listing_net    = max(0, $p->listing_net);
            // Combined cumulative commission across both types.
            $p->total_comm     = round($p->earned + $p->sales_earned, 2);
            $p->total_paid_all = round($p->paid + $p->sales_paid, 2);
            // What you still owe = everything earned minus everything paid
            // (manual payments included). Goes NEGATIVE when you've overpaid —
            // that's a credit against their next commission.
            // Pay now MUST derive from sales_net + listing_net (already correctly
            // floored above), not a fresh earned-minus-paid — that raw version is
            // what let a party payment show as "overpaid" a second time here even
            // after sales_net itself was fixed (Sarah 2026-08-20).
            $p->total_owed_now = round($p->sales_net + $p->listing_net, 2);

            // Cross-cancel overpayment across buckets for DISPLAY (Sarah
            // 2026-08-06). A payment logged to the wrong bucket — e.g. listing
            // commission recorded as a sales payout — otherwise shows one column
            // deep negative and the other positive (Manolo: -$45 sales / +$54
            // listing). Net them so a RED number only appears when the person is
            // GENUINELY net-overpaid (total_owed_now < 0). Pay now is unchanged;
            // this only moves the split between the two columns.
            $sd = $p->sales_net; $ld = $p->listing_net;
            if ($sd < 0 && $ld > 0)     { $t = min(-$sd, $ld); $sd += $t; $ld -= $t; }
            elseif ($ld < 0 && $sd > 0) { $t = min(-$ld, $sd); $ld += $t; $sd -= $t; }
            $p->sales_disp   = round($sd, 2);
            $p->listing_disp = round($ld, 2);

            // Plain-English payroll memo, from the reallocated display split so it
            // matches the columns and always adds up to Pay now.
            $memo = [];
            if ($p->sales_disp > 0.004)      { $memo[] = 'Sales bonus $' . number_format($p->sales_disp, 2); }
            elseif ($p->sales_disp < -0.004) { $memo[] = 'Sales credit -$' . number_format(abs($p->sales_disp), 2); }
            if ($p->listing_disp > 0.004)      { $memo[] = 'Listing $' . number_format($p->listing_disp, 2); }
            elseif ($p->listing_disp < -0.004) { $memo[] = 'Listing credit -$' . number_format(abs($p->listing_disp), 2); }
            $p->payroll_memo = implode(' + ', $memo);
            if (count($memo) > 1 || $p->total_owed_now < -0.004) {
                $p->payroll_memo .= ' = ' . ($p->total_owed_now < -0.004
                    ? '-$' . number_format(abs($p->total_owed_now), 2) . ' credit'
                    : '$' . number_format($p->total_owed_now, 2));
            }
        }

        // Final safety net: drop excluded people no matter which path added them.
        // The listing query already excludes them, but the sales-bonus / payout
        // ledger merge above can re-add someone (e.g. Ece kept showing via an old
        // sales payout). Filtering by name here guarantees they never render.
        // Also drop people who don't work here (Sarah 10/29: "why are we showing
        // ppl who dont even work here"): login turned off (the offboarding flag)
        // or no clock-in and no sale rung in the last 45 days.
        $__mark('period_sales');
        $gone = $this->formerStaffIds($businessId, array_keys($byId));
        $people = collect($byId)->values()
            ->reject(function ($p) use ($gone) { return $this->isExcludedName($p->name) || isset($gone[(int) $p->user_id]); })
            ->sortByDesc('total_owed_now')->values();

        $history = collect($paid)->sortByDesc('marked_at')->values();
        $salesHistory = collect($this->loadSalesPayouts())->sortByDesc('marked_at')->values();

        // Sales-bonus-by-day lookup: pick ONE day (default today) plus an optional
        // person, to see just that day's sales-goal bonus per employee. Read-only —
        // reuses the exact leaderboard math (salesBonusByUser) scoped to a single
        // day, and never touches the cumulative owed/payout ledger above. Answers
        // "what's Andy's sales bonus for today" without paging through the roll-up.
        $bonusDay = $request->input('day');
        $bonusDay = (is_string($bonusDay) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $bonusDay))
            ? $bonusDay : now()->toDateString();
        $bonusPerson = trim((string) $request->input('person', ''));

        $dayRows = collect();
        try {
            $daily = app(\App\Http\Controllers\ReportController::class)
                ->salesBonusByUser($businessId, $bonusDay, $bonusDay);
            $rows = [];
            foreach ($daily as $uid => $s) {
                $uid = (int) $uid;
                $u = DB::table('users')->where('id', $uid)->first();
                $name = $u
                    ? (trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->surname ?? ('User #' . $uid)))
                    : ('User #' . $uid);
                $rows[] = (object) [
                    'user_id'  => $uid,
                    'name'     => $name,
                    'goal'     => (float) $s->goal,
                    'achieved' => (float) $s->achieved,
                    'bonus'    => (float) $s->bonus,
                ];
            }
            $dayRows = collect($rows);
        } catch (\Throwable $e) {
            \Log::warning('daily sales-bonus lookup failed: ' . $e->getMessage());
        }
        if ($bonusPerson !== '') {
            $needle = strtolower($bonusPerson);
            $dayRows = $dayRows->filter(function ($r) use ($needle) {
                return strpos(strtolower($r->name), $needle) !== false;
            })->values();
        }
        $dayRows = $dayRows->sortByDesc('bonus')->values();

        // Listening parties THIS PAYROLL pays (current month, plus last month
        // during the first week when the end-of-month run lands): unpaid share
        // per person, folded into Party owed AND Pay now, and settled by Mark
        // paid (Sarah 2026-10-01: "i marked it paid!!! thats the problem w this
        // dumb dash"). Anything older that was never recorded is listed below
        // the table for information only and never enters a total - old parties
        // were paid outside the ERP or deliberately dropped (Sarah 2026-09-30).
        $__mark('daily_bonus');
        [$partyStart, $partyEnd] = $this->payrollPartyWindow();
        $partyShares = $this->unpaidPartySharesByUser($businessId);
        $__mark('party_shares');
        $partyLocations = DB::table('business_locations')
            ->where('business_id', $businessId)->where('is_active', 1)
            ->orderBy('name')->pluck('name', 'id');
        $unpaidParties = $this->unpaidListeningParties($businessId, $partyLocations, $partyStart, $partyEnd);
        // The banner counts only parties somebody is still owed for. Shares paid
        // through "Record payment" carry the pay date, not the party's date, so
        // those parties (and $0 ones: solo or under the check-in minimum) kept
        // being announced as "not recorded" after they were settled.
        $partyStillOwed = [];
        foreach ($partyShares as $v) {
            foreach ($v['parties'] as $pt) {
                $partyStillOwed[$pt['date'] . '|' . $pt['store'] . '|' . $pt['event']] = true;
            }
        }
        $unpaidParties = array_values(array_filter($unpaidParties, function ($u) use ($partyStillOwed) {
            return isset($partyStillOwed[$u['date'] . '|' . (string) ($u['location_name'] ?: '') . '|' . (string) $u['name']]);
        }));
        $__mark('unpaid_parties');
        $olderUnpaid = [];
        foreach ($this->unpaidListeningParties($businessId, $partyLocations,
                    \Carbon::now()->subDays(120)->toDateString(), \Carbon::parse($partyStart)->subDay()->toDateString(), false) as $old) {
            $olderUnpaid[] = $old['name'] . ' - ' . ($old['location_name'] ?: '?') . ' - ' . \Carbon::parse($old['date'])->format('M j');
        }

        $__mark('older_parties');
        $peopleById = $people->keyBy('user_id');
        foreach ($partyShares as $uid => $v) {
            if ($peopleById->has($uid)) {
                $peopleById[$uid]->party_est_owed = round($v['amount'], 2);
                $peopleById[$uid]->party_est_note = array_column($v['parties'], 'label');
            } else {
                // Someone who only shows up via a party share (no other
                // listing/sales activity) still needs a row.
                $people->push((object) [
                    'user_id' => $uid, 'name' => $v['name'], 'store' => '',
                    'total_comm' => 0.0, 'total_paid_all' => 0.0,
                    'listed_count' => 0, 'earned' => 0.0, 'paid' => 0.0,
                    'sales_achieved' => 0.0, 'sales_goal' => 0.0, 'sales_earned' => 0.0, 'sales_paid' => 0.0,
                    'sales_disp' => 0.0, 'listing_disp' => 0.0, 'sales_net' => 0.0, 'listing_net' => 0.0,
                    'credit_sales' => 0.0, 'credit_listing' => 0.0, 'credit_total' => 0.0,
                    'total_owed_now' => 0.0, 'payroll_memo' => '',
                    'party_est_owed' => round($v['amount'], 2),
                    'party_est_note' => array_column($v['parties'], 'label'),
                ]);
            }
        }
        foreach ($people as $p) {
            if (!isset($p->party_est_owed)) { $p->party_est_owed = 0.0; }
            if (!isset($p->party_est_note)) { $p->party_est_note = []; }
            // Pay now = sales + listing + party. One number, one button.
            $p->pay_now = round($p->total_owed_now + $p->party_est_owed, 2);
            if ($p->party_est_owed > 0.004) {
                $p->payroll_memo = trim(($p->payroll_memo ? preg_replace('/ = .*$/', '', $p->payroll_memo) . ' + ' : '')
                    . 'Listening party $' . number_format($p->party_est_owed, 2))
                    . ' = $' . number_format($p->pay_now, 2);
            }
        }
        $people = $people->sortByDesc('pay_now')->values();

        // Never let a proxy/browser serve a stale copy of this page — the owed
        // numbers must always reflect the latest payouts, or a just-paid person
        // can appear to still owe money.
        $__mark('rest');
        if ($request->input('timing') && in_array((int) auth()->id(), [1, 8], true)) { return response()->json($__timing); }
        $pageData = [
            'bonus_day'    => $bonusDay,
            'bonus_person' => $bonusPerson,
            'day_rows'     => $dayRows,
            'from'        => $from,
            'rate_pct'    => \App\Support\PayRates::listing(now()->toDateString()) * 100,
            'people'      => $people,
            'history'     => $history,
            'sales_history' => $salesHistory,
            'total_owed'  => $people->sum('owed'),
            'total_earned'=> $people->sum('earned'),
            'total_paid_window' => $people->sum('paid'),
            'total_paid'  => $history->sum('amount'),
            'total_sales_earned' => $people->sum('sales_earned'),
            'total_sales_paid'   => $people->sum('sales_paid'),
            'total_sales_owed'   => $people->sum('sales_owed'),
            'total_sales_paid_all' => $salesHistory->sum('amount'),
            'total_commission'   => $people->sum('total_comm'),
            'total_paid_all'     => $people->sum('total_paid_all'),
            'total_owed_now'     => $people->sum('total_owed_now'),
            'sales_bonus_from'   => self::SALES_BONUS_FROM,
            'freeze'             => $this->loadFreeze(),
            'paid_groups'        => $this->groupPaidHistory($history, $salesHistory),
            'unpaid_parties'     => $unpaidParties,
            'older_unpaid_parties' => $olderUnpaid,
            'party_window'       => [$partyStart, $partyEnd],
            'total_pay_now'      => $people->sum('pay_now'),
            'credit_people'      => $people->filter(function ($p) { return ($p->credit_total ?? 0) < -0.004; })->sortBy('credit_total')->values(),
        ];
        $cacheErr = null;
        try { \Cache::put($pageKey, $pageData, 900); \Cache::put($lastGoodKey, $pageData, 86400); } catch (\Throwable $ce) { $cacheErr = $ce->getMessage(); \Log::warning('commissions page cache put failed: ' . $cacheErr); }
        if ($request->input('cachetest') && in_array((int) auth()->id(), [1, 8], true)) {
            $probe = [];
            foreach ($pageData as $k => $v) { try { serialize($v); } catch (\Throwable $se) { $probe[$k] = $se->getMessage(); } }
            return response()->json(['key' => $pageKey, 'put_error' => $cacheErr, 'has' => \Cache::has($pageKey), 'unserializable' => $probe]);
        }
        return response()->view('admin.listing_commissions', $pageData)->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
          ->header('Pragma', 'no-cache');
    }

    // Sales-goal bonus per user: earned (cumulative since go-live, from the
    // leaderboard math), paid (from the sales payout ledger), owed = earned −
    // paid. Keyed by user_id. Mirrors summaryByUser() for listing so both
    // commission types behave the same and reconcile across the two reports.
    public function salesSummaryByUser($businessId)
    {
        $earned = collect();
        try {
            $earned = app(\App\Http\Controllers\ReportController::class)
                ->salesBonusByUser($businessId, self::SALES_BONUS_FROM, now()->toDateString());
        } catch (\Throwable $e) {
            \Log::warning('salesSummaryByUser earned pull failed: ' . $e->getMessage());
        }

        // Sarah 2026-08-20, final word: party payments DO reduce sales owed —
        // one combined paid total, same as before any of today's party-column
        // work touched this function. Simple: pay a party bonus, owed goes down
        // by that much, same as any other payment.
        $paidByUser = [];
        foreach ($this->loadSalesPayouts() as $p) {
            $uid = (int) ($p['user_id'] ?? 0);
            if ($uid > 0) { $paidByUser[$uid] = ($paidByUser[$uid] ?? 0) + (float) ($p['amount'] ?? 0); }
        }

        $out = [];
        foreach (array_unique(array_merge(array_map('intval', $earned->keys()->all()), array_keys($paidByUser))) as $uid) {
            $uid = (int) $uid;
            $en = $earned->get($uid); // object {bonus, goal, achieved} or null
            $e  = round((float) ($en->bonus ?? 0), 2);
            $pd = round((float) ($paidByUser[$uid] ?? 0), 2);
            $out[$uid] = (object) [
                'earned'   => $e,
                'paid'     => $pd,
                'owed'     => round(max(0, $e - $pd), 2),
                'goal'     => round((float) ($en->goal ?? 0), 2),
                'achieved' => round((float) ($en->achieved ?? 0), 2),
            ];
        }
        return collect($out);
    }

    // One-click payout: marks BOTH the person's unpaid listing commission and
    // their unpaid sales commission paid in a single action (each still lands in
    // its own ledger so the histories/undo stay separate). Powers the single
    // "Mark paid" button on the page.
    public function markAllPaid(Request $request)
    {
        $from = $this->normalizeFrom($request->input('from'));
        $userId = (int) $request->input('user_id');
        $businessId = $request->session()->get('user.business_id');

        if ($userId <= 0) {
            return redirect('/admin/listing-commissions')
                ->with('status', ['success' => 0, 'msg' => 'Missing person.']);
        }

        $u = DB::table('users')->where('id', $userId)->first();
        $name = $u ? (trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->surname ?? ('User #' . $userId))) : ('User #' . $userId);

        // Record EXACTLY the net owed the page shows in Pay now (earned minus
        // paid, per type, with the listening-party split included). That way
        // paid == what was owed and the person settles to $0 — instead of the old
        // behaviour (line-based listing + floored sales, ignoring party/credits)
        // which recorded the wrong amount and drifted to a phantom overpayment.
        $listingEarned = 0.0;
        foreach ($this->ownedSoldLines($businessId, $from, [])->where('user_id', $userId) as $row) {
            $listingEarned += (float) $row->sale_amount * \App\Support\PayRates::listing($row->transaction_date);
        }
        $listingPaid = 0.0;
        foreach ($this->loadPayouts() as $p) {
            if ((int) ($p['user_id'] ?? 0) === $userId) { $listingPaid += (float) ($p['amount'] ?? 0); }
        }
        $listingNet = round($listingEarned - $listingPaid, 2);

        // Sales: this person's period bonus (days after their last settle, through
        // today) - exactly what the page shows in Sales owed.
        $periodSales = $this->periodSalesOwedByUser($businessId, null, $userId);
        $salesNet  = round((float) ($periodSales['owed'][$userId] ?? 0), 2);
        $salesFrom = $periodSales['from'][$userId] ?? self::SALES_BONUS_FROM;

        // Listening parties this payroll pays, this person's share - exactly what
        // the page shows in Party owed.
        $shares = $this->unpaidPartySharesByUser($businessId);
        $partyRows = $shares[$userId]['parties'] ?? [];
        $partyNet = round(array_sum(array_column($partyRows, 'amount')), 2);

        if (round($listingNet + $salesNet + $partyNet, 2) <= 0.005) {
            return redirect('/admin/listing-commissions')
                ->with('status', ['success' => 0, 'msg' => 'Nothing outstanding for that person (they\'re settled or in credit).']);
        }

        $now = now()->toDateString() . ' ' . now()->format('H:i:s');
        $today = now()->toDateString();
        $parts = []; $total = 0.0;

        if (abs($listingNet) > 0.005) {
            $lp = $this->loadPayouts();
            $lp[] = [
                'id' => bin2hex(random_bytes(8)), 'user_id' => $userId, 'name' => $name,
                'count' => 0, 'amount' => $listingNet, 'line_ids' => [], 'from_date' => $today, 'to_date' => $today,
                'manual' => true, 'note' => 'Payroll — settle listing', 'marked_by' => $request->session()->get('user.id'), 'marked_at' => $now,
            ];
            $this->savePayouts($lp);
            $parts[] = 'listing $' . number_format($listingNet, 2);
            $total += $listingNet;
        }
        if ($salesNet > 0.005) {
            $sp = $this->loadSalesPayouts();
            $sp[] = [
                'id' => bin2hex(random_bytes(8)), 'user_id' => $userId, 'name' => $name,
                'amount' => $salesNet, 'from_date' => $salesFrom, 'to_date' => $today,
                'manual' => true, 'note' => 'Payroll — settle sales ' . $salesFrom . ' to ' . $today,
                'marked_by' => $request->session()->get('user.id'), 'marked_at' => $now,
            ];
            $this->saveSalesPayouts($sp);
            $parts[] = 'sales $' . number_format($salesNet, 2);
            $total += $salesNet;
        }
        if ($partyNet > 0.005) {
            // Same ledger shape as /admin/party-bonus Pay, so the party stops
            // showing as unpaid everywhere and the history groups it as a party.
            $sp = $this->loadSalesPayouts();
            foreach ($partyRows as $pr) {
                if ((float) $pr['amount'] <= 0) { continue; }
                $sp[] = [
                    'id' => bin2hex(random_bytes(8)), 'user_id' => $userId, 'name' => $name,
                    'amount' => round((float) $pr['amount'], 2), 'from_date' => $pr['date'], 'to_date' => $pr['date'],
                    'manual' => true,
                    'note' => 'Listening party: ' . $pr['event'] . ' - ' . $pr['date'] . ($pr['store'] !== '' ? ' (' . $pr['store'] . ')' : ''),
                    'marked_by' => $request->session()->get('user.id'), 'marked_at' => $pr['date'] . ' 12:00:00',
                ];
            }
            $this->saveSalesPayouts($sp);
            $parts[] = 'listening party $' . number_format($partyNet, 2);
            $total += $partyNet;
        }

        return redirect('/admin/listing-commissions')->with('status', [
            'success' => 1,
            'msg'     => 'Marked paid for ' . $name . ': ' . implode(' + ', $parts) . ' = $' . number_format($total, 2) . '.',
        ]);
    }

    // Record a payment made by hand (e.g. cash) so the ledger matches what was
    // actually disbursed, even when the calculated figure had drifted by the time
    // you paid. Writes to the sales payout ledger (amount-based), so it reduces
    // what the person is shown as owed and appears in the paid history. Undoable
    // like any payout. Use it to true-up a payout to the real amount paid.
    public function recordPayment(Request $request)
    {
        $userId  = (int) $request->input('user_id');
        $note    = trim((string) $request->input('note', ''));
        // Listing + sales entered separately so split payments (e.g. Manolo's
        // 6/25) land in the right ledger. Legacy single "amount" falls into sales.
        $listing = round((float) $request->input('listing', 0), 2);
        $sales   = round((float) $request->input('sales', $request->input('amount', 0)), 2);
        // Listening party is its own field (Sarah 2026-08-28) rather than making
        // people type "Sales $" + a note that has to start with "Listening party"
        // to land in the right column. Still writes to the sales ledger — that's
        // what the Listening party column and the sales-owed floor both key off —
        // but the note prefix is forced here instead of left to hand-typed text.
        $party = round((float) $request->input('party', 0), 2);

        // Optional "date paid" so past payrolls can be logged on the day they
        // actually happened; blank = today.
        $paidOn = trim((string) $request->input('paid_on', ''));
        $isPastDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidOn);
        $dateField = $isPastDate ? $paidOn : now()->toDateString();
        $markedAt  = $isPastDate ? ($paidOn . ' 12:00:00') : now()->toDateTimeString();

        if ($userId <= 0 || ($listing == 0.0 && $sales == 0.0 && $party == 0.0)) {
            return redirect('/admin/listing-commissions')
                ->with('status', ['success' => 0, 'msg' => 'Pick a person and enter a listing, sales, or listening party amount.']);
        }

        $u = DB::table('users')->where('id', $userId)->first();
        $name = $u
            ? (trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->surname ?? ('User #' . $userId)))
            : ('User #' . $userId);
        $noteVal = $note !== '' ? $note : 'Manual payment recorded';

        if ($sales != 0.0) {
            $sp = $this->loadSalesPayouts();
            $sp[] = [
                'id' => bin2hex(random_bytes(8)), 'user_id' => $userId, 'name' => $name,
                'amount' => $sales, 'from_date' => $dateField, 'to_date' => $dateField,
                'manual' => true, 'note' => $noteVal,
                'marked_by' => $request->session()->get('user.id'), 'marked_at' => $markedAt,
            ];
            $this->saveSalesPayouts($sp);
        }
        if ($listing != 0.0) {
            $lp = $this->loadPayouts();
            $lp[] = [
                'id' => bin2hex(random_bytes(8)), 'user_id' => $userId, 'name' => $name,
                'count' => 0, 'amount' => $listing, 'line_ids' => [],
                'from_date' => $dateField, 'to_date' => $dateField,
                'manual' => true, 'note' => $noteVal,
                'marked_by' => $request->session()->get('user.id'), 'marked_at' => $markedAt,
            ];
            $this->savePayouts($lp);
        }
        if ($party != 0.0) {
            $partyNoteVal = 'Listening party' . ($note !== '' ? ' — ' . $note : ' — manual payment recorded');
            $sp = $this->loadSalesPayouts();
            $sp[] = [
                'id' => bin2hex(random_bytes(8)), 'user_id' => $userId, 'name' => $name,
                'amount' => $party, 'from_date' => $dateField, 'to_date' => $dateField,
                'manual' => true, 'note' => $partyNoteVal,
                'marked_by' => $request->session()->get('user.id'), 'marked_at' => $markedAt,
            ];
            $this->saveSalesPayouts($sp);
        }

        $parts = [];
        if ($listing != 0.0) { $parts[] = 'listing $' . number_format($listing, 2); }
        if ($sales != 0.0)   { $parts[] = 'sales $' . number_format($sales, 2); }
        if ($party != 0.0)   { $parts[] = 'listening party $' . number_format($party, 2); }

        return redirect('/admin/listing-commissions')->with('status', [
            'success' => 1,
            'msg'     => 'Recorded ' . implode(' + ', $parts) . ' paid to ' . $name . '.',
        ]);
    }

    // Listening Party Bonus calculator. Pick a date + time window + store + a
    // %, and it pulls the ACTUAL sales rung at that store during the window
    // (non-whatnot, final sells, pre-tax net of returns — the same revenue basis
    // as commissions), then splits (% of those sales) evenly among the staff who
    // worked the party. Purpose-built for the "2 people work a party, split a %
    // of what the store rang during it" model, which the hourly overage pool
    // handles badly. Read-only until you hit Pay; paying logs to the same
    // undoable sales payout ledger the Commissions page uses.
    public function partyBonus(Request $request)
    {
        $businessId = $request->session()->get('user.business_id');

        $locations = DB::table('business_locations')
            ->where('business_id', $businessId)->where('is_active', 1)
            ->orderBy('name')->pluck('name', 'id');

        // Current staff only: active AND able to log in (the ERP's definition of
        // a current employee), then drop owners/back-office/system/departed
        // accounts by name — the same exclusion the Commissions page uses, plus
        // known non-floor accounts (Nick=fulfillment, Viper, Guest, Fahrul left).
        $extraNonFloor = ['nick', 'viper', 'guest', 'fahrul', 'fatten'];
        $staff = DB::table('users')
            ->where('business_id', $businessId)
            ->where('status', 'active')
            ->where('allow_login', 1)
            ->orderBy('first_name')->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name', 'surname'])
            ->map(function ($u) {
                $u->label = trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->surname ?: ('User #' . $u->id));
                return $u;
            })
            ->reject(function ($u) use ($extraNonFloor) {
                if ($this->isExcludedName($u->label)) { return true; }
                $first = strtolower(trim(explode(' ', trim((string) $u->label))[0] ?? ''));
                return in_array($first, $extraNonFloor, true);
            })
            ->values();

        // Times come in as 12-hour parts (hour 1-12 / minute / AM-PM) so the UI is
        // always 12h; assemble them into 24h "HH:MM" for the query. Default the
        // window to 6:00 PM - 8:00 PM (the listening-party slot).
        $build12 = function ($h, $m, $ap) {
            if ($h === null || $h === '') { return ''; }
            $h = (int) $h; $m = (int) $m; $ap = strtoupper(trim((string) $ap));
            if ($h < 1 || $h > 12) { return ''; }
            $h24 = $ap === 'PM' ? ($h % 12) + 12 : ($h % 12);
            return sprintf('%02d:%02d', $h24, $m);
        };
        // Default to the 6-8 PM party slot whenever a time field is missing —
        // not just on a totally fresh page load — so a link that only sets
        // date/store/event (like the "unpaid parties" list below) still lands
        // on a valid window instead of an "enter a valid time" error.
        $fromH  = $request->input('from_h', 6);
        $fromM  = $request->input('from_m', '00');
        $fromAp = $request->input('from_ap', 'PM');
        $toH    = $request->input('to_h', 8);
        $toM    = $request->input('to_m', '00');
        $toAp   = $request->input('to_ap', 'PM');

        $date       = trim((string) $request->input('date', ''));
        $fromTime   = $build12($fromH, $fromM, $fromAp);
        $toTime     = $build12($toH, $toM, $toAp);
        $locationId = (int) $request->input('location_id');
        $percent    = (float) $request->input('percent', 0);
        $selected   = array_values(array_unique(array_filter(array_map('intval', (array) $request->input('staff', [])))));
        $eventName  = trim((string) $request->input('event_name', ''));

        // Which actual event(s) are on the books for this date, so the payout
        // note says "worked the Kendrick Lamar Listening Party" instead of a
        // bare date — pulled from the same events file the prep checklist and
        // website use. If there's exactly one event that day, pre-fill it.
        $dayEvents = [];
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            foreach (\App\Http\Controllers\EventsController::load($businessId)['items'] ?? [] as $it) {
                if (($it['date'] ?? '') === $date) { $dayEvents[] = (string) ($it['name'] ?? ''); }
            }
            $dayEvents = array_values(array_unique(array_filter($dayEvents)));
            if ($eventName === '' && count($dayEvents) === 1) { $eventName = $dayEvents[0]; }
        }

        // What everyone actually got paid for parties recently, so Sarah can
        // check party payouts against a payroll run without digging through the
        // full Commissions ledger. Defaults to the same trailing-14-days window
        // PayrollController defaults to when no explicit period is picked.
        $pStart = trim((string) $request->input('p_start', ''));
        $pEnd   = trim((string) $request->input('p_end', ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $pStart) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $pEnd)) {
            $pEnd   = \Carbon::now()->subDay()->toDateString();
            $pStart = \Carbon::now()->subDays(14)->toDateString();
        }
        $recentParty = [];
        foreach ($this->loadSalesPayouts() as $row) {
            $note = (string) ($row['note'] ?? '');
            if (stripos($note, 'Listening party') !== 0) { continue; }
            $pdate = substr((string) ($row['from_date'] ?? $row['marked_at'] ?? ''), 0, 10);
            if ($pdate === '' || $pdate < $pStart || $pdate > $pEnd) { continue; }
            $recentParty[] = [
                'name'   => (string) ($row['name'] ?? ('User #' . ($row['user_id'] ?? ''))),
                'amount' => round((float) ($row['amount'] ?? 0), 2),
                'date'   => $pdate,
                'note'   => $note,
            ];
        }
        usort($recentParty, function ($a, $b) { return strcmp($b['date'], $a['date']); });
        $recentPartyTotal = round(array_sum(array_column($recentParty, 'amount')), 2);
        $recentPartyByPerson = [];
        foreach ($recentParty as $r) {
            $recentPartyByPerson[$r['name']] = round(($recentPartyByPerson[$r['name']] ?? 0) + $r['amount'], 2);
        }
        arsort($recentPartyByPerson);

        // Parties on the calendar in this window with NO payout logged at all yet
        // — the worklist of what still needs a deliberate pass. Shared with the
        // Commissions page (index()) so it shows up there too.
        $unpaidParties = $this->unpaidListeningParties($businessId, $locations, $pStart, $pEnd);

        // Each staff member's actual Sling shift that day at this store, so Sarah
        // can see WHEN they came in before picking who gets a cut — not just a
        // bare checkbox list. Any shift type/position counts (not just the
        // "floor" positions shiftCommission cares about, since anyone on the
        // schedule that day could have worked the party). Flags whether the
        // shift overlaps the chosen party window so the picker can call that out.
        $shiftTimes = [];
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && $locationId > 0) {
            $shiftTimes = $this->partyDayShiftTimes($businessId, $date, $locationId, $locations[$locationId] ?? '', $fromTime, $toTime);
        }

        $result = null;
        $error  = null;
        $validWindow = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
            && preg_match('/^\d{1,2}:\d{2}$/', $fromTime)
            && preg_match('/^\d{1,2}:\d{2}$/', $toTime)
            && $locationId > 0;

        if ($request->has('date') && !$validWindow) {
            $error = 'Enter a valid date, start time, end time (HH:MM), and store.';
        } elseif ($validWindow) {
            $startC = \Carbon::parse($date . ' ' . $fromTime . ':00');
            $endC   = \Carbon::parse($date . ' ' . $toTime . ':59');
            if ($endC->lte($startC)) {
                $error = 'End time must be after start time.';
            } else {
                // Sales rung at this store during the window. transaction_date on
                // in-store POS sales is stored in store-local (LA) time, so a
                // local-clock window matches directly. Same revenue basis as the
                // leaderboard/commissions (pre-tax, net of returns, no Whatnot).
                $net_pretax = self::PARTY_NET_PRETAX;
                $sales = $this->windowSales($businessId, $locationId, $startC, $endC);

                // The actual sales that make up that total — one row per receipt,
                // so the number is fully auditable (time, cashier, amount).
                $txns = DB::table('transactions as t')
                    ->join('transaction_sell_lines as tsl', 'tsl.transaction_id', '=', 't.id')
                    ->leftJoin('users as u', 'u.id', '=', 't.created_by')
                    ->where('t.business_id', $businessId)
                    ->where('t.location_id', $locationId)
                    ->where('t.type', 'sell')->where('t.status', 'final')->whereNull('t.import_source')
                    ->where(function ($q) { $q->where('t.is_whatnot', 0)->orWhereNull('t.is_whatnot'); })
                    ->whereBetween('t.transaction_date', [$startC->toDateTimeString(), $endC->toDateTimeString()])
                    ->groupBy('t.id', 't.invoice_no', 't.transaction_date', 'u.first_name', 'u.last_name')
                    ->orderBy('t.transaction_date')
                    ->selectRaw('t.invoice_no, t.transaction_date, u.first_name, u.last_name, COALESCE(SUM(' . $net_pretax . '), 0) as net')
                    ->get();

                // No pool to split when only one person is checked — they're
                // already covered by their normal sales commission, and a
                // party bonus only exists to split the extra with whoever
                // else shared the floor (Sarah 2026-09-23).
                $solo = count($selected) <= 1;
                $pool = $solo ? 0.0 : round($sales * ($percent / 100), 2);
                $n = max(1, count($selected));
                $per = round($pool / $n, 2);

                $names = [];
                if (!empty($selected)) {
                    foreach (DB::table('users')->whereIn('id', $selected)->get(['id', 'first_name', 'last_name', 'surname']) as $u) {
                        $names[(int) $u->id] = trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->surname ?: ('User #' . $u->id));
                    }
                }
                $people = [];
                foreach ($selected as $uid) {
                    $people[] = [
                        'user_id' => $uid,
                        'name' => $names[$uid] ?? ('User #' . $uid),
                        'amount' => $per,
                        'shift' => $shiftTimes[$uid]['label'] ?? 'no shift on record',
                        'overlaps' => $shiftTimes[$uid]['overlaps'] ?? false,
                    ];
                }

                $result = [
                    'sales'         => $sales,
                    'percent'       => $percent,
                    'pool'          => $pool,
                    'per'           => $per,
                    'people'        => $people,
                    'solo'          => $solo,
                    'location_name' => $locations[$locationId] ?? ('Store #' . $locationId),
                    'window'        => $startC->format('g:i A') . ' - ' . $endC->format('g:i A'),
                ];
            }
        }

        return response()->view('admin.party_bonus', [
            'locations'   => $locations,
            'staff'       => $staff,
            'date'        => $date,
            'from_h'      => $fromH, 'from_m' => str_pad((string) (int) $fromM, 2, '0', STR_PAD_LEFT), 'from_ap' => strtoupper((string) $fromAp),
            'to_h'        => $toH,   'to_m'   => str_pad((string) (int) $toM,   2, '0', STR_PAD_LEFT), 'to_ap'   => strtoupper((string) $toAp),
            'location_id' => $locationId,
            'percent'     => $percent ?: '',
            'selected'    => $selected,
            'result'      => $result,
            'shift_times' => $shiftTimes,
            'event_name'  => $eventName,
            'day_events'  => $dayEvents,
            'p_start' => $pStart, 'p_end' => $pEnd,
            'recent_party' => $recentParty,
            'recent_party_total' => $recentPartyTotal,
            'recent_party_by_person' => $recentPartyByPerson,
            'unpaid_parties' => $unpaidParties,
            'error'       => $error,
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
          ->header('Pragma', 'no-cache');
    }

    // Net pre-tax sales rung at a store during a window. Shared by the manual
    // Calculate flow and the unpaid-parties auto-estimate below so they agree.
    private function windowSales($businessId, $locationId, \Carbon\Carbon $startC, \Carbon\Carbon $endC)
    {
        $sales = (float) DB::table('transactions as t')
            ->join('transaction_sell_lines as tsl', 'tsl.transaction_id', '=', 't.id')
            ->where('t.business_id', $businessId)
            ->where('t.location_id', $locationId)
            ->where('t.type', 'sell')->where('t.status', 'final')->whereNull('t.import_source')
            ->where(function ($q) { $q->where('t.is_whatnot', 0)->orWhereNull('t.is_whatnot'); })
            ->whereBetween('t.transaction_date', [$startC->toDateTimeString(), $endC->toDateTimeString()])
            ->sum(DB::raw(self::PARTY_NET_PRETAX));
        return round((float) $sales, 2);
    }

    // What the party's checked-in guests (and checked-in +1s) bought at this
    // store on the party date, matched to POS receipts by the customer's email
    // or phone. Whole day, since guests often shop before the start time.
    private function partyGuestSales($businessId, $locationId, $locKey, $date, $eventName, $eventId)
    {
        $out = ['sales' => 0.0, 'checked_in' => 0, 'buyers' => 0, 'ready' => false];
        try {
            $bridge = app(\App\Http\Controllers\EventsController::class)->partyBridgeRsvps($eventName, $eventId);
        } catch (\Throwable $e) {
            \Log::warning('party guest sales: bridge failed: ' . $e->getMessage());
            return $out;
        }
        if ($bridge === null) { return $out; }
        $out['ready'] = true;

        $emails = []; $phones = [];
        $add = function ($email, $phone) use (&$emails, &$phones, &$out) {
            $out['checked_in']++;
            $em = strtolower(trim((string) $email));
            if ($em !== '') { $emails[$em] = true; }
            $ph = substr(preg_replace('/\D/', '', (string) $phone), -10);
            if (strlen($ph) === 10) { $phones[$ph] = true; }
        };
        foreach ($bridge as $r) {
            $loc = (string) ($r['eventLocationKey'] ?? '');
            if ($loc !== '' && $loc !== $locKey) { continue; }
            if (!empty($r['checkedIn'])) { $add($r['email'] ?? '', $r['phone'] ?? ''); }
            foreach ((array) ($r['additionalGuests'] ?? []) as $g) {
                if (is_array($g) && !empty($g['checkedIn'])) { $add($g['email'] ?? '', $g['phone'] ?? ''); }
            }
        }
        if (empty($emails) && empty($phones)) { return $out; }

        $contactIds = [];
        $emailList = array_keys($emails);
        foreach (array_chunk($emailList, 200) as $chunk) {
            foreach (DB::table('contacts')->where('business_id', $businessId)
                ->whereIn(DB::raw('LOWER(TRIM(email))'), $chunk)->pluck('id') as $cid) { $contactIds[(int) $cid] = true; }
        }
        if (!empty($phones)) {
            $rows = DB::table('contacts')->where('business_id', $businessId)
                ->whereNotNull('mobile')->where('mobile', '!=', '')->get(['id', 'mobile']);
            foreach ($rows as $c) {
                $ph = substr(preg_replace('/\D/', '', (string) $c->mobile), -10);
                if (isset($phones[$ph])) { $contactIds[(int) $c->id] = true; }
            }
        }
        if (empty($contactIds)) { return $out; }

        $rows = DB::table('transactions as t')
            ->join('transaction_sell_lines as tsl', 'tsl.transaction_id', '=', 't.id')
            ->where('t.business_id', $businessId)
            ->where('t.location_id', $locationId)
            ->where('t.type', 'sell')->where('t.status', 'final')->whereNull('t.import_source')
            ->where(function ($q) { $q->where('t.is_whatnot', 0)->orWhereNull('t.is_whatnot'); })
            ->whereIn('t.contact_id', array_keys($contactIds))
            ->whereDate('t.transaction_date', $date)
            ->groupBy('t.contact_id')
            ->selectRaw('t.contact_id, COALESCE(SUM(' . self::PARTY_NET_PRETAX . '), 0) as net')
            ->get();
        foreach ($rows as $r) {
            $out['sales'] += (float) $r->net;
            if ((float) $r->net > 0) { $out['buyers']++; }
        }
        $out['sales'] = round($out['sales'], 2);
        return $out;
    }

    // The store's normal EXPECTED take for this exact window - the same
    // trailing-12-week (weekday x hour) rate ReportController's sales-bonus
    // goal already uses, prorated for whatever fraction of each hour the
    // window covers. Shown next to actual sales so Sarah can see whether the
    // party genuinely beat a normal night, not just how much rang up
    // (Sarah 2026-09-26).
    private function windowSalesGoal($businessId, $locationId, \Carbon\Carbon $startC, \Carbon\Carbon $endC)
    {
        $profile = app(\App\Http\Controllers\ReportController::class)->storeHourlyProfile($businessId, $locationId, 12);
        $rate = $profile['rate'] ?? [];
        $total = 0.0;
        $cursor = $startC->copy();
        while ($cursor->lt($endC)) {
            $slotEnd = $cursor->copy()->startOfHour()->addHour();
            $chunkEnd = $slotEnd->lt($endC) ? $slotEnd : $endC;
            $frac = $cursor->diffInSeconds($chunkEnd) / 3600.0;
            $key = ($cursor->dayOfWeek + 1) . '-' . $cursor->hour; // MySQL DAYOFWEEK convention, matches storeHourlyProfile
            $total += ($rate[$key] ?? 0) * $frac;
            $cursor = $chunkEnd;
        }
        return round($total, 2);
    }

    // Who actually rang a sale at this store during the window — real proof of
    // being on the floor, unlike a Sling schedule which still lists a no-show.
    // Keyed by user_id => name, in first-rung order.
    private function partyDayRingers($businessId, $locationId, \Carbon\Carbon $startC, \Carbon\Carbon $endC)
    {
        $rows = DB::table('transactions as t')
            ->leftJoin('users as u', 'u.id', '=', 't.created_by')
            ->where('t.business_id', $businessId)
            ->where('t.location_id', $locationId)
            ->where('t.type', 'sell')->where('t.status', 'final')->whereNull('t.import_source')
            ->where(function ($q) { $q->where('t.is_whatnot', 0)->orWhereNull('t.is_whatnot'); })
            ->whereBetween('t.transaction_date', [$startC->toDateTimeString(), $endC->toDateTimeString()])
            ->whereNotNull('t.created_by')
            ->groupBy('t.created_by', 'u.first_name', 'u.last_name', 'u.surname')
            ->orderByRaw('MIN(t.transaction_date)')
            ->selectRaw('t.created_by as uid, u.first_name, u.last_name, u.surname')
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $uid = (int) $r->uid;
            if ($uid <= 0) { continue; }
            $out[$uid] = trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')) ?: (($r->surname ?: '') ?: ('User #' . $uid));
        }
        return $out;
    }

    // Who was on a floor shift (Cashier / Event Lead / Floor Sales) at a store
    // during the window, from LIVE Sling — not the synced sling_shifts table,
    // which showed a shift (Abby, Miley's party) that live Sling never had
    // (Sarah 2026-09-25: "why don't u see that"). Validated against every
    // confirmed party this session (Beabadoobee HW/Pico, Orville, Miley, Beck)
    // and matched all 5 exactly, including two cases ring-data-only missed
    // (Michael on Beck, who never rang a sale; Abby correctly absent on Miley,
    // where the stale sync wrongly had her scheduled). Returns null if Sling
    // isn't configured, so the caller can fall back rather than show nothing.
    // Each date's shifts/groups/users are cached 10 minutes — one live pull is
    // several seconds (Sling has no bulk endpoint, SlingClient::shifts() makes
    // one call per staff member) and several parties can share a page load.
    // Everyone clocked in (ERP /clock) at this store at any point during the
    // party window, voided punches excluded. Returns null for dates before the
    // ERP time clock went live, so the caller falls back to Sling.
    const TIME_CLOCK_FROM = '2026-10-14';
    private function partyPunchStaff($businessId, $locationId, \Carbon\Carbon $startC, \Carbon\Carbon $endC)
    {
        if ($startC->toDateString() < self::TIME_CLOCK_FROM) { return null; }
        $rows = DB::table('time_clock_punches as p')
            ->join('users as u', 'u.id', '=', 'p.user_id')
            ->where('p.business_id', $businessId)
            ->where('p.location_id', $locationId)
            ->whereNull('p.voided_at')
            ->where('p.clock_in_at', '<', $endC->format('Y-m-d H:i:s'))
            // a forgotten clock-out from a morning shift shouldn't count
            ->where('p.clock_in_at', '>', $startC->copy()->subHours(12)->format('Y-m-d H:i:s'))
            ->where(function ($q) use ($startC) {
                $q->whereNull('p.clock_out_at')->orWhere('p.clock_out_at', '>', $startC->format('Y-m-d H:i:s'));
            })
            ->orderBy('p.clock_in_at')
            ->get(['p.user_id', 'u.first_name', 'u.last_name', 'u.surname']);
        $out = [];
        foreach ($rows as $r) {
            if (isset($out[$r->user_id])) { continue; }
            $out[$r->user_id] = trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')) ?: ($r->surname ?: ('User #' . $r->user_id));
        }
        return $out;
    }

    // Minutes each person was clocked in at this store inside the party
    // window (overlap only; an open punch counts to the end of the window).
    // uid => minutes, or null before the ERP time clock existed.
    private function partyPunchMinutes($businessId, $locationId, \Carbon\Carbon $startC, \Carbon\Carbon $endC)
    {
        if ($startC->toDateString() < self::TIME_CLOCK_FROM) { return null; }
        $rows = DB::table('time_clock_punches')
            ->where('business_id', $businessId)
            ->where('location_id', $locationId)
            ->whereNull('voided_at')
            ->where('clock_in_at', '<', $endC->format('Y-m-d H:i:s'))
            ->where('clock_in_at', '>', $startC->copy()->subHours(12)->format('Y-m-d H:i:s'))
            ->where(function ($q) use ($startC) {
                $q->whereNull('clock_out_at')->orWhere('clock_out_at', '>', $startC->format('Y-m-d H:i:s'));
            })
            ->get(['user_id', 'clock_in_at', 'clock_out_at']);
        $out = [];
        foreach ($rows as $r) {
            $in = \Carbon\Carbon::parse($r->clock_in_at);
            $outT = $r->clock_out_at ? \Carbon\Carbon::parse($r->clock_out_at) : $endC->copy();
            $a = $in->gt($startC) ? $in : $startC;
            $b = $outT->lt($endC) ? $outT : $endC;
            if ($b->gt($a)) {
                $out[(int) $r->user_id] = ($out[(int) $r->user_id] ?? 0) + $a->diffInSeconds($b) / 60;
            }
        }
        return $out;
    }

    private function livePartyFloorStaff($locationKey, $date, \Carbon\Carbon $startC, \Carbon\Carbon $endC)
    {
        $client = app(\App\Services\SlingClient::class);
        if (!$client->isConfigured()) { return null; }

        $groups = \Cache::remember('sling_groups_v1', 3600, function () use ($client) { return $client->groups(); });
        $locationNameById = []; $positionNameById = [];
        foreach ($groups as $g) {
            $gid = (string) ($g['id'] ?? '');
            if ($gid === '') { continue; }
            $gname = trim((string) ($g['name'] ?? ''));
            if ($gname === '') { continue; }
            $gtype = strtolower(trim((string) ($g['type'] ?? '')));
            if ($gtype === 'location') { $locationNameById[$gid] = $gname; }
            elseif ($gtype === 'position') { $positionNameById[$gid] = $gname; }
        }

        $slingUsers = \Cache::remember('sling_users_v1', 3600, function () use ($client) { return $client->users(); });
        $emailBySlingId = [];
        foreach ($slingUsers as $u) {
            $sid = (string) ($u['id'] ?? '');
            $email = isset($u['email']) ? strtolower(trim((string) $u['email'])) : null;
            if ($sid !== '' && $email) { $emailBySlingId[$sid] = $email; }
        }

        $erpUidByEmail = [];
        foreach (DB::table('users')->get(['id', 'email', 'username']) as $u) {
            if (!empty($u->email)) { $erpUidByEmail[strtolower(trim($u->email))] = $u->id; }
            if (!empty($u->username) && filter_var($u->username, FILTER_VALIDATE_EMAIL)) {
                $k = strtolower(trim($u->username));
                if (!isset($erpUidByEmail[$k])) { $erpUidByEmail[$k] = $u->id; }
            }
        }
        $overridesRaw = (string) (\App\System::getProperty('sling_user_overrides') ?? '');
        if ($overridesRaw !== '') {
            $overrides = json_decode($overridesRaw, true);
            if (is_array($overrides)) {
                foreach ($overrides as $oEmail => $oUid) { $erpUidByEmail[strtolower(trim((string) $oEmail))] = (int) $oUid; }
            }
        }

        // A COLD pull is genuinely slow - Sling has no bulk shifts endpoint,
        // SlingClient::shifts() makes one API call per staff member, timed at
        // ~9s/date (45s for a page with 5 pending dates). A date already in
        // the past can't change anymore in practice, so it's safe to cache
        // for a full day instead of 10 minutes - only TODAY's date (which
        // could still be edited in Sling right now) stays short-lived. This
        // turns "cold on every 10-min-stale page load" into "cold once per
        // day, per date" (Sarah 2026-09-25, "so many iterations" - this is
        // the perf pass after the correctness passes).
        $ttlMinutes = $date < \Carbon::today()->toDateString() ? 1440 : 10;
        // One org-wide calendar call per date (the per-user pull got rate-
        // limited into empty results). Only cache a successful, non-empty
        // pull - an empty/failed one used to be cached for a whole day and
        // showed "nobody had a floor shift" for every party that day.
        $cacheKey = 'sling_shifts_live_v2_' . $date;
        $shifts = \Cache::get($cacheKey);
        if (!is_array($shifts) || empty($shifts)) {
            $shifts = $client->orgShifts($date, $date);
            if ($shifts === null) { $shifts = $client->shifts($date, $date); }
            if (!empty($shifts)) { \Cache::put($cacheKey, $shifts, $ttlMinutes); }
        }

        $floorPos = ['cashier', 'event lead', 'floor sales'];
        $out = [];
        foreach ($shifts as $s) {
            if (!is_array($s) || \App\Services\SlingClient::isTimeOff($s)) { continue; }
            $posId = (string) ($s['position']['id'] ?? '');
            $pos = strtolower((string) ($s['position']['name'] ?? ($posId !== '' ? ($positionNameById[$posId] ?? '') : '')));
            $isFloor = false;
            foreach ($floorPos as $fp) { if (strpos($pos, $fp) !== false) { $isFloor = true; break; } }
            if (!$isFloor) { continue; }
            $locId = (string) ($s['location']['id'] ?? '');
            $loc = strtolower((string) ($s['location']['name'] ?? ($locId !== '' ? ($locationNameById[$locId] ?? '') : '')));
            if ($loc === '' || strpos($loc, $locationKey) === false) { continue; }
            $start = $s['dtstart'] ?? ($s['startDate'] ?? null);
            $end = $s['dtend'] ?? ($s['endDate'] ?? null);
            if (!$start) { continue; }
            $ss = \Carbon::parse($start);
            $se = $end ? \Carbon::parse($end) : $ss->copy()->endOfDay();
            if (!($ss->lt($endC) && $se->gt($startC))) { continue; } // must overlap the window
            $sid = (string) ($s['user']['id'] ?? ($s['userId'] ?? ''));
            if ($sid === '') { continue; }
            $email = $emailBySlingId[$sid] ?? null;
            $erpUid = $email ? ($erpUidByEmail[$email] ?? null) : null;
            if (!$erpUid || isset($out[$erpUid])) { continue; }
            $u = DB::table('users')->where('id', $erpUid)->first(['first_name', 'last_name', 'surname']);
            $out[$erpUid] = $u ? (trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->surname ?: ('User #' . $erpUid))) : ('User #' . $erpUid);
        }

        // The live pull came back with nobody for the Oct 18 and Nov 7 parties
        // even though the synced Sling table had Alec, Jacob and Manolo on
        // Cashier shifts during them (checked 2026-11-12). Never say "nobody
        // worked it" while the synced schedule shows floor staff: fall back
        // to the synced table (same floor positions, same window overlap).
        if (empty($out)) {
            $synced = \App\SlingShift::where('event_type', \App\SlingShift::TYPE_SHIFT)
                ->where('published', 1)->whereNotNull('erp_user_id')
                ->whereDate('dtstart', $date)->get();
            foreach ($synced as $s) {
                $pos = strtolower((string) ($s->position_name ?? ''));
                $isFloor = false;
                foreach ($floorPos as $fp) { if (strpos($pos, $fp) !== false) { $isFloor = true; break; } }
                if (!$isFloor) { continue; }
                $loc = strtolower((string) ($s->location_name ?? ''));
                if ($loc === '' || strpos($loc, $locationKey) === false) { continue; }
                $ss = \Carbon::parse($s->dtstart);
                $se = $s->dtend ? \Carbon::parse($s->dtend) : $ss->copy()->endOfDay();
                if (!($ss->lt($endC) && $se->gt($startC))) { continue; }
                $erpUid = (int) $s->erp_user_id;
                if (isset($out[$erpUid])) { continue; }
                $u = DB::table('users')->where('id', $erpUid)->first(['first_name', 'last_name', 'surname']);
                $out[$erpUid] = $u ? (trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->surname ?: ('User #' . $erpUid))) : ('User #' . $erpUid);
            }
        }
        return $out;
    }

    // Listening-party events in [$pStart, $pEnd] with no "Listening party"
    // payout logged yet, each with an auto-estimated split. Shared by the
    // party-bonus tool and the Commissions page notice — same criteria, one
    // place, so the two pages can't disagree about what's still unpaid.
    private $partyMemo = [];

    public function commissionsPageKey($businessId, $request = null, $withBucket = true)
    {
        $mt = [];
        foreach ([self::PAYOUTS_FILE, self::SALES_PAYOUTS_FILE, self::FREEZE_FILE, self::PARTY_SPLIT_FILE] as $f) {
            $mt[] = Storage::disk('local')->exists($f) ? Storage::disk('local')->lastModified($f) : 0;
        }
        $params = $request ? [$request->input('day'), $request->input('person')] : [null, null];
        return 'commissions_page_v1_' . $businessId . '_' . md5(json_encode([$mt, $params, $withBucket ? (int) floor(time() / 900) : 'last']));
    }

    // $withEstimates=false skips the payout math (Sling/time clock/sales per
    // party) for lists that only show names: the Commissions page's "older
    // parties" line spent ~35s computing payouts it never shows (2026-11-12).
    private function unpaidListeningParties($businessId, $locations, $pStart, $pEnd, $withEstimates = true)
    {
        $memoKey = $businessId . '|' . $pStart . '|' . $pEnd . '|' . ($withEstimates ? 1 : 0);
        if (isset($this->partyMemo[$memoKey])) { return $this->partyMemo[$memoKey]; }
        // Paid = a "Listening party" payout for that DATE AND STORE. It used to
        // be date only, so paying Hollywood's party also hid Pico's party on the
        // same night (Sarah 2026-11-12: parties kept going missing). Notes end
        // in "(store)"; an old note with no store still covers the whole date.
        $paidDates = [];      // date => true (legacy notes without a store)
        $paidDateStore = [];  // "date|store" => true
        foreach ($this->loadSalesPayouts() as $row) {
            $note = (string) ($row['note'] ?? '');
            if (stripos($note, 'Listening party') !== 0) { continue; }
            $pdate = substr((string) ($row['from_date'] ?? $row['marked_at'] ?? ''), 0, 10);
            if ($pdate === '') { continue; }
            if (preg_match('/\(([^()]+)\)\s*$/', $note, $mm)) {
                $paidDateStore[$pdate . '|' . strtolower(trim($mm[1]))] = true;
            } else {
                $paidDates[$pdate] = true;
            }
        }

        $unpaidParties = [];
        foreach (\App\Http\Controllers\EventsController::load($businessId)['items'] ?? [] as $it) {
            if (($it['eventType'] ?? '') !== 'listening_party') { continue; }
            $edate = (string) ($it['date'] ?? '');
            if ($edate === '' || $edate > $pEnd) { continue; }
            // Party bonuses only started 2026-07-10 (Sarah 2026-09-25: "we only
            // started listening party splits recently") — never flag anything
            // older as unpaid, even if the date range above is widened past it.
            if ($edate < max($pStart, self::PARTY_SPLIT_FROM)) { continue; }
            if (isset($paidDates[$edate])) { continue; }

            // "Basement events" (Sarah 2026-09-25) — private studio bookings
            // under one person's name, not a staffed floor party — never carry
            // a store location, unlike every real listening party. Skip them
            // entirely rather than listing them as something owed.
            $locArr = (array) ($it['location'] ?? []);
            if (empty($locArr)) { continue; }

            // A party can run at more than one store at once (Sarah 2026-09-23:
            // Beabadoobee had staff working it at both HW and Pico) — resolve
            // EVERY location key on the event, not just the first, so a
            // multi-store party gets one estimate row per store instead of
            // silently only covering one of them.
            $locIds = [];
            foreach ($locArr as $lk) {
                $lk = strtolower(trim((string) $lk));
                if ($lk === '') { continue; }
                foreach ($locations as $lid => $lname) {
                    if (strpos(strtolower($lname), $lk) !== false) { $locIds[$lid] = $lk; break; }
                }
            }
            if (empty($locIds)) { continue; } // location tag present but didn't resolve to a known store

            foreach ($locIds as $locId => $locKey) {
                $lname = strtolower((string) ($locations[$locId] ?? $locKey));
                if (isset($paidDateStore[$edate . '|' . $lname]) || isset($paidDateStore[$edate . '|' . $locKey])) { continue; }
                // Auto-estimate the split so this list is useful without
                // another click: the event's own posted start time against
                // Sarah's usual 4% rate, split among whoever had a live Sling
                // floor shift (Cashier/Event Lead/Floor Sales) overlapping
                // the window - see livePartyFloorStaff() for why LIVE Sling,
                // not the synced table or ring-data-only, is the trustworthy
                // signal (validated against every confirmed party this
                // session). Clearly labeled as an estimate.
                $estimate = null;
                if ($locId && $withEstimates) {
                    // Real duration scales with turnout (Sarah 2026-09-25):
                    // 1.5h by default, 2h if THAT STORE has 75+ RSVPs (a big
                    // draw runs long. Cutoff is 50, not Sarah's original 75 —
                    // Beabadoobee/Hollywood (60 attending, confirmed Manolo +
                    // Quenton both really worked it) kept falling on the wrong
                    // side of 75 and dropping Quenton every time, so the
                    // cutoff moved down to actually cover that real case
                    // (Sarah 2026-09-25: "why do u keep doing that"). RSVP
                    // count is live from the website bridge; falls back to 2h
                    // (the old safe default) if the bridge is unreachable,
                    // never 1.5h on a guess.
                    // Sarah 2026-11-12: always the first 1.5 hours of the party.
                    $durationMin = 90;

                    $winFrom = preg_match('/^\d{1,2}:\d{2}$/', (string) ($it['time'] ?? '')) ? $it['time'] : self::PARTY_DEFAULT_FROM;
                    $sC = \Carbon::parse($edate . ' ' . $winFrom . ':00');
                    $eC = $sC->copy()->addMinutes($durationMin);

                    // Sarah 2026-11-12: pay 3% of everything the register rang
                    // at this store during the party window, but ONLY if at
                    // least one guest checked in (no-shows still pay $0, the
                    // 10/31 concern). Matching guests to receipts paid $0 on
                    // every party because guests are rarely put on receipts.
                    $guest = $this->partyGuestSales($businessId, $locId, $locKey, $edate, (string) ($it['name'] ?? ''), $it['id'] ?? null);
                    // Sarah 2026-11-12: all party-window sales count, but only if
                    // guests actually came ("no one came!" - 10/18 had 1 check-in).
                    $tooFew = !empty($guest['ready']) && (int) ($guest['checked_in'] ?? 0) < self::PARTY_MIN_CHECKINS;
                    $sales = $tooFew ? 0.0 : $this->windowSales($businessId, $locId, $sC, $eC);
                    $salesGoal = $this->windowSalesGoal($businessId, $locId, $sC, $eC);
                    // Live Sling floor-position shift is the real signal
                    // (Sarah 2026-09-25) - falls back to who rang a sale only
                    // if Sling itself isn't reachable/configured, so the
                    // estimate never comes back empty.
                    // Sarah 2026-11-12: who worked a party = everyone actually
                    // CLOCKED IN at this store during the window (ERP time
                    // clock, any role, managers included). Sling was only the
                    // schedule and missed Luis on 11/7 ("1:1 Check In" shift).
                    // Sling is used only for dates before the clock existed.
                    $ringers = $this->partyPunchStaff($businessId, $locId, $sC, $eC);
                    if ($ringers === null) {
                        $ringers = $this->livePartyFloorStaff($locKey, $edate, $sC, $eC);
                    }
                    if ($ringers === null) {
                        $ringers = $this->partyDayRingers($businessId, $locId, $sC, $eC);
                    }

                    // A party bonus is for SPLITTING the extra with whoever
                    // shared the floor — one person working it solo already
                    // gets their normal sales commission, so there's nothing
                    // to split (Sarah 2026-09-23: "no pool if one person
                    // worked the party"). Only pool up when 2+ actually rang.
                    $solo = count($ringers) <= 1;
                    // Split the UNROUNDED pool, then round each share once
                    // (Miley 9/15: $725.71 x 4% / 2 = $14.514 -> $14.51 each,
                    // same as payroll). Rounding the pool first gave $14.52.
                    $n = max(1, count($ringers));
                    $rawPool = $solo ? 0.0 : $sales * (self::PARTY_DEFAULT_PERCENT / 100);
                    // Sarah 2026-11-25: split by how long each person was
                    // actually clocked in during the party window, not evenly
                    // (Luis left at 7:02 of a 6:00-7:30 party, Manolo stayed).
                    // Time-clock parties only; older ones keep the even split.
                    $mins = $this->partyPunchMinutes($businessId, $locId, $sC, $eC);
                    // Sarah 2026-11-25: a few minutes at the start or end
                    // doesn't count (Hudson left 3 min into GTA VI). Under 15
                    // minutes in the window = not part of the party (Sarah: 15).
                    if ($mins !== null) {
                        foreach ($ringers as $uid => $name) {
                            if (($mins[$uid] ?? 0) < 15) { unset($ringers[$uid]); }
                        }
                        $solo = count($ringers) <= 1;
                        $n = max(1, count($ringers));
                        $rawPool = $solo ? 0.0 : $sales * (self::PARTY_DEFAULT_PERCENT / 100);
                    }
                    $totMin = 0;
                    foreach ($ringers as $uid => $name) { $totMin += $mins[$uid] ?? 0; }
                    $weighted = $mins !== null && $totMin > 0;
                    $estStaff = [];
                    $pool = 0.0;
                    foreach ($ringers as $uid => $name) {
                        $m = $mins[$uid] ?? 0;
                        $amt = $weighted ? round($rawPool * $m / $totMin, 2) : round($rawPool / $n, 2);
                        $estStaff[] = ['uid' => $uid, 'name' => $name, 'amount' => $amt, 'minutes' => $weighted ? (int) round($m) : null];
                        $pool += $amt;
                    }
                    $pool = round($pool, 2);
                    $each = $n > 0 ? round($pool / $n, 2) : 0.0;
                    $estimate = [
                        'window' => $sC->format('g:i A') . ' - ' . $eC->format('g:i A'),
                        'percent' => self::PARTY_DEFAULT_PERCENT,
                        'sales' => $sales,
                        'sales_goal' => $salesGoal,
                        'checked_in' => $guest['checked_in'],
                        'buyers' => $guest['buyers'],
                        'guest_ready' => $guest['ready'],
                        'pool' => $pool,
                        'staff' => $estStaff,
                        'solo' => $solo,
                        'from_h' => (int) $sC->format('g'), 'from_m' => $sC->format('i'), 'from_ap' => $sC->format('A'),
                        'to_h'   => (int) $eC->format('g'), 'to_m'   => $eC->format('i'), 'to_ap'   => $eC->format('A'),
                    ];
                }

                $unpaidParties[] = [
                    'date' => $edate,
                    'name' => (string) ($it['name'] ?: 'Listening Party'),
                    'location_id' => $locId,
                    'location_name' => $locId ? $locations[$locId] : ucfirst($locKey),
                    'estimate' => $estimate,
                ];
            }
        }
        usort($unpaidParties, function ($a, $b) { return strcmp($b['date'], $a['date']); });
        $this->partyMemo[$memoKey] = $unpaidParties;
        return $unpaidParties;
    }

    // Real Sling shift times for everyone scheduled at this store on this date —
    // what to show next to each name on the party-bonus picker so "who worked
    // it" is backed by the actual clock, not memory. $winFrom/$winTo (HH:MM) mark
    // whether a shift overlaps the chosen party window.
    private function partyDayShiftTimes($businessId, $date, $locationId, $lname, $winFrom, $winTo)
    {
        $shifts = \App\SlingShift::where('event_type', \App\SlingShift::TYPE_SHIFT)
            ->where('published', 1)->whereNotNull('erp_user_id')
            ->whereDate('dtstart', $date)->get();

        $matchAll = DB::table('business_locations')->where('business_id', $businessId)->where('is_active', 1)->count() <= 1;
        $lkey = strtolower(trim((string) $lname));
        $lfirst = strtolower(trim(explode(' ', $lkey)[0] ?? ''));

        $winStart = ($winFrom !== '') ? \Carbon::parse($date . ' ' . $winFrom . ':00') : null;
        $winEnd   = ($winTo !== '')   ? \Carbon::parse($date . ' ' . $winTo . ':59')   : null;

        $out = [];
        foreach ($shifts as $s) {
            if (!$matchAll) {
                $sl = strtolower(trim((string) ($s->location_name ?? '')));
                $lm = ($sl !== '' && ($sl === $lkey || strpos($sl, $lkey) !== false || strpos($lkey, $sl) !== false || ($lfirst !== '' && strpos($sl, $lfirst) !== false)));
                if (!$lm) { continue; }
            }
            $uid = (int) $s->erp_user_id;
            $ss = \Carbon::parse($s->dtstart);
            $se = $s->dtend ? \Carbon::parse($s->dtend) : $ss->copy()->endOfDay();
            // A person can have more than one shift row that day (split shift) —
            // keep the one that overlaps the party window if there is one,
            // otherwise the first we see.
            $overlaps = $winStart && $winEnd && $ss->lt($winEnd) && $se->gt($winStart);
            if (isset($out[$uid]) && $out[$uid]['overlaps'] && !$overlaps) { continue; }
            $pos = trim((string) ($s->position_name ?? ''));
            $label = $ss->format('g:i A') . ' - ' . $se->format('g:i A') . ($pos !== '' ? ' (' . $pos . ')' : '');
            $out[$uid] = ['label' => $label, 'from' => $ss, 'overlaps' => $overlaps];
        }
        return $out;
    }

    // Log each party worker's share to the sales payout ledger, backdated to the
    // party date, so it shows as paid on the Commissions page and is undoable
    // there. Skips an entry already on the ledger for the same person+date+amount
    // so re-submitting the same party can't double-pay.
    public function partyBonusPay(Request $request)
    {
        $date  = trim((string) $request->input('date', ''));
        $store = trim((string) $request->input('location_name', ''));
        $event = trim((string) $request->input('event_name', ''));
        $uids  = (array) $request->input('user_id', []);
        $amts  = (array) $request->input('amount', []);

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return redirect('/admin/party-bonus')
                ->with('status', ['success' => 0, 'msg' => 'Missing party date.']);
        }

        $note = 'Listening party' . ($event !== '' ? ': ' . $event : '') . ' - ' . $date . ($store !== '' ? ' (' . $store . ')' : '');
        $sales = $this->loadSalesPayouts();

        $exists = function ($uid, $amount) use ($sales, $date) {
            foreach ($sales as $p) {
                $pdate = substr((string) ($p['from_date'] ?? $p['marked_at'] ?? ''), 0, 10);
                if ((int) ($p['user_id'] ?? 0) === $uid && $pdate === $date
                    && abs((float) ($p['amount'] ?? 0) - $amount) < 0.005) {
                    return true;
                }
            }
            return false;
        };

        $paid = 0; $skipped = 0; $total = 0.0;
        foreach ($uids as $i => $uidRaw) {
            $uid = (int) $uidRaw;
            $amount = round((float) ($amts[$i] ?? 0), 2);
            if ($uid <= 0 || $amount == 0.0) { continue; }
            if ($exists($uid, $amount)) { $skipped++; continue; }

            $u = DB::table('users')->where('id', $uid)->first();
            $name = $u ? (trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->surname ?? ('User #' . $uid))) : ('User #' . $uid);
            $sales[] = [
                'id' => bin2hex(random_bytes(8)), 'user_id' => $uid, 'name' => $name,
                'amount' => $amount, 'from_date' => $date, 'to_date' => $date,
                'manual' => true, 'note' => $note,
                'marked_by' => $request->session()->get('user.id'), 'marked_at' => $date . ' 12:00:00',
            ];
            $paid++; $total += $amount;
        }

        $this->saveSalesPayouts($sales);

        if ($paid === 0 && $skipped === 0) {
            return redirect('/admin/party-bonus')
                ->with('status', ['success' => 0, 'msg' => 'Nothing to pay — pick staff and an amount first.']);
        }
        $msg = 'Paid ' . $paid . ' ' . ($paid === 1 ? 'person' : 'people') . ' $' . number_format($total, 2) . ' for the ' . $note . '.';
        if ($skipped > 0) { $msg .= ' Skipped ' . $skipped . ' already on the ledger (no double-pay).'; }
        return redirect('/admin/party-bonus')->with('status', ['success' => 1, 'msg' => $msg]);
    }

    // Shift Commission report (read-only). Implements the exact store rule:
    //   * 2% of sales — the base, SPLIT among the floor staff sharing the one
    //     register (Front Desk / Event Lead / Sales Floor Lead) hour by hour.
    //   * +2% (=> 4%) on the amount each INDIVIDUAL rang OVER their own per-shift
    //     goal — individual, NOT split. Uses the ERP's own goal/achieved numbers
    //     (salesBonusByUser) so it agrees with what each employee sees.
    // Shows every input so it can be verified before anyone is paid.
    const SHIFT_BASE_RATE = 0.02;
    const SHIFT_GOAL_BONUS_RATE = 0.02;
    const PARTY_SPLIT_FROM = '2026-07-10';
    const PARTY_SPLIT_FILE = 'party-split-adjustments.json';
    private $floorPositions = ['front desk', 'event lead', 'floor sales', 'sales floor lead'];

    public function shiftCommission(Request $request)
    {
        $businessId = $request->session()->get('user.business_id');
        $locations = DB::table('business_locations')
            ->where('business_id', $businessId)->where('is_active', 1)
            ->orderBy('name')->pluck('name', 'id');

        $date = trim((string) $request->input('date', ''));
        $locationId = (int) $request->input('location_id');
        $result = null; $error = null;

        if ($request->has('date')) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $locationId <= 0) {
                $error = 'Pick a valid date and store.';
            } else {
                try {
                    $result = $this->computeShiftCommission($businessId, $date, $locationId, $locations[$locationId] ?? ('Store #' . $locationId));
                } catch (\Throwable $e) {
                    \Log::warning('shiftCommission failed: ' . $e->getMessage());
                    $error = 'Could not compute: ' . $e->getMessage();
                }
            }
        }

        return response()->view('admin.shift_commission', [
            'locations' => $locations, 'date' => $date, 'location_id' => $locationId,
            'result' => $result, 'error' => $error,
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
          ->header('Pragma', 'no-cache');
    }

    private function computeShiftCommission($businessId, $date, $locationId, $lname)
    {
        $start = $date . ' 00:00:00';
        $end   = $date . ' 23:59:59';
        $net = '(tsl.quantity - COALESCE(tsl.quantity_returned, 0)) * (tsl.unit_price_inc_tax - COALESCE(tsl.item_tax, 0))';

        // Every sell receipt at this store for the day, with its EXACT time and
        // who rang it — so sales are split by who was actually on the floor at
        // that minute (not rounded to the hour).
        $txns = DB::table('transactions as t')
            ->join('transaction_sell_lines as tsl', 'tsl.transaction_id', '=', 't.id')
            ->leftJoin('users as u', 'u.id', '=', 't.created_by')
            ->where('t.business_id', $businessId)->where('t.location_id', $locationId)
            ->where('t.type', 'sell')->where('t.status', 'final')->whereNull('t.import_source')
            ->where(function ($q) { $q->where('t.is_whatnot', 0)->orWhereNull('t.is_whatnot'); })
            ->whereBetween('t.transaction_date', [$start, $end])
            ->groupBy('t.id', 't.transaction_date', 't.created_by', 'u.first_name', 'u.last_name')
            ->orderBy('t.transaction_date')
            ->selectRaw("t.id, t.transaction_date, t.created_by as uid, u.first_name, u.last_name, COALESCE(SUM($net), 0) as net")
            ->get();

        $ownRung = [];  // uid => total rung that day
        $nameOf = [];
        foreach ($txns as $r) {
            $uid = (int) $r->uid;
            $ownRung[$uid] = ($ownRung[$uid] ?? 0) + (float) $r->net;
            if ($uid > 0) { $nameOf[$uid] = trim(($r->first_name ?? '') . ' ' . ($r->last_name ?? '')) ?: ('User #' . $uid); }
        }

        // Whitelisted floor shifts (Front Desk / Event Lead / Sales Floor Lead)
        // published in Sling for this store on this day, as exact time intervals.
        $shifts = \App\SlingShift::where('event_type', \App\SlingShift::TYPE_SHIFT)
            ->where('published', 1)->whereNotNull('erp_user_id')
            ->whereDate('dtstart', $date)->get();

        $matchAll = DB::table('business_locations')->where('business_id', $businessId)->where('is_active', 1)->count() <= 1;
        $lkey = strtolower(trim((string) $lname));
        $lfirst = strtolower(trim(explode(' ', $lkey)[0] ?? ''));

        $intervals = [];  // uid => [[startTs, endTs], ...]
        $shiftSpan = [];  // uid => ['from'=>, 'to'=>, 'pos'=>[]]
        foreach ($shifts as $s) {
            $pos = strtolower(trim((string) ($s->position_name ?? '')));
            $isFloor = false;
            foreach ($this->floorPositions as $fp) { if ($pos !== '' && strpos($pos, $fp) !== false) { $isFloor = true; break; } }
            if (!$isFloor) { continue; }
            if (!$matchAll) {
                $sl = strtolower(trim((string) ($s->location_name ?? '')));
                $lm = ($sl !== '' && ($sl === $lkey || strpos($sl, $lkey) !== false || strpos($lkey, $sl) !== false || ($lfirst !== '' && strpos($sl, $lfirst) !== false)));
                if (!$lm) { continue; }
            }
            $uid = (int) $s->erp_user_id;
            $nameOf[$uid] = ($nameOf[$uid] ?? '') ?: ($s->user_name ?: ('User #' . $uid));
            $ss = \Carbon::parse($s->dtstart);
            $se = $s->dtend ? \Carbon::parse($s->dtend) : $ss->copy()->endOfDay();
            $intervals[$uid][] = [$ss->timestamp, $se->timestamp];
            if (!isset($shiftSpan[$uid])) { $shiftSpan[$uid] = ['from' => $ss->copy(), 'to' => $se->copy(), 'pos' => []]; }
            if ($ss->lt($shiftSpan[$uid]['from'])) { $shiftSpan[$uid]['from'] = $ss->copy(); }
            if ($se->gt($shiftSpan[$uid]['to'])) { $shiftSpan[$uid]['to'] = $se->copy(); }
            $shiftSpan[$uid]['pos'][ucwords($pos)] = true;
        }

        // Goals + each cashier's ACTUAL per-cashier sales bonus, straight from the
        // ERP. We REDISTRIBUTE this exact bonus — never add to it — so the store
        // total is unchanged; the helper's share comes OUT of the cashier's.
        $goals = collect();
        $goalNote = null;
        try {
            $goals = app(\App\Http\Controllers\ReportController::class)->salesBonusByUser($businessId, $date, $date);
        } catch (\Throwable $e) {
            $goalNote = 'Bonus/goal numbers unavailable (' . $e->getMessage() . ').';
        }

        $presentAt = function ($ts) use ($intervals) {
            $on = [];
            foreach ($intervals as $uid => $ivs) {
                foreach ($ivs as $iv) { if ($ts >= $iv[0] && $ts < $iv[1]) { $on[] = $uid; break; } }
            }
            return $on;
        };

        // Walk each cashier's receipts in time order. The part of each sale ABOVE
        // their running goal is "overage" — the only thing the bonus is paid on.
        // Overage rung while 2+ share the floor is SPLIT among them; solo overage
        // stays the cashier's. Weights are in overage dollars.
        $byCashier = [];
        foreach ($txns as $r) { $byCashier[(int) $r->uid][] = $r; }

        $wSolo = []; $wParty = []; $cashierOverage = [];
        foreach ($byCashier as $cuid => $rows) {
            $g = $goals->get($cuid);
            $goal = $g ? (float) $g->goal : 0.0;
            $cum = 0.0;
            foreach ($rows as $r) {
                $net = (float) $r->net;
                if ($net <= 0) { $cum += $net; continue; }
                $cum += $net;
                $overage = $cum > $goal ? min($net, $cum - $goal) : 0.0;
                if ($overage <= 0) { continue; }
                $cashierOverage[$cuid] = ($cashierOverage[$cuid] ?? 0) + $overage;
                $present = $presentAt(\Carbon::parse($r->transaction_date)->timestamp);
                $ringerOn = in_array($cuid, $present, true);
                if ($ringerOn && count($present) > 1) {
                    // The person who rang it is on a floor shift alongside others —
                    // this is genuine shared-floor selling, so split it.
                    $each = $overage / count($present);
                    foreach ($present as $uid) { $wParty[$cuid][$uid] = ($wParty[$cuid][$uid] ?? 0) + $each; }
                } else {
                    // Ringer working solo — or still ringing after their own floor
                    // shift ended (a hand-off). Keep it theirs; never hand it to
                    // whoever else happens to be clocked in at that moment.
                    $wSolo[$cuid][$cuid] = ($wSolo[$cuid][$cuid] ?? 0) + $overage;
                }
            }
        }

        // Hand out each cashier's real bonus in those proportions. Sum over
        // everyone == the cashier's own bonus, so nothing is created or lost.
        $ownBonus = []; $partyBonus = [];
        foreach ($cashierOverage as $cuid => $tot) {
            $g = $goals->get($cuid);
            $B = $g ? (float) $g->bonus : 0.0;
            if ($tot <= 0 || $B <= 0) { continue; }
            foreach (($wSolo[$cuid] ?? []) as $uid => $wt)  { $ownBonus[$uid]   = ($ownBonus[$uid] ?? 0)   + $B * ($wt / $tot); }
            foreach (($wParty[$cuid] ?? []) as $uid => $wt) { $partyBonus[$uid] = ($partyBonus[$uid] ?? 0) + $B * ($wt / $tot); }
        }

        $people = [];
        $uids = array_unique(array_merge(array_keys($ownBonus), array_keys($partyBonus), array_keys($shiftSpan)));
        foreach ($uids as $uid) {
            $uid = (int) $uid;
            $own    = round($ownBonus[$uid] ?? 0, 2);
            $partyC = round($partyBonus[$uid] ?? 0, 2);
            $total  = round($own + $partyC, 2);
            if ($total <= 0 && !isset($shiftSpan[$uid])) { continue; }
            $g = $goals->get($uid);
            $span = $shiftSpan[$uid] ?? null;
            $people[] = [
                'uid' => $uid,
                'name' => $nameOf[$uid] ?? ('User #' . $uid),
                'shift' => $span ? ($span['from']->format('g:i A') . ' - ' . $span['to']->format('g:i A')) : '(no floor shift)',
                'positions' => $span ? implode(', ', array_keys($span['pos'])) : '',
                'own_rung' => round($ownRung[$uid] ?? 0, 2),
                'goal' => $g ? round((float) $g->goal, 2) : 0.0,
                'raw_bonus' => $g ? round((float) $g->bonus, 2) : 0.0, // their bonus BEFORE the party split
                'own_bonus' => $own,      // their solo-hours bonus (kept)
                'party_bonus' => $partyC, // their share of shared-hours bonus
                'total' => $total,        // what they actually get after the split
            ];
        }
        usort($people, function ($a, $b) { return $b['total'] <=> $a['total']; });

        return [
            'date' => $date, 'store' => $lname,
            'people' => $people, 'names' => $nameOf,
            'goal_note' => $goalNote,
            'store_sales' => round(array_sum($ownRung), 2),
            'total_bonus' => round(array_sum(array_map(function ($p) { return $p['total']; }, $people)), 2),
        ];
    }

    // Apply a day + store's listening-party split to payroll. Snapshots each
    // person's adjustment (their redistributed bonus minus their raw per-cashier
    // bonus) so the Commissions page shifts everyone's sales bonus: the cashier
    // drops by the helper's share, the helper gains it, the store total is
    // unchanged. Re-applying the same date+store replaces the prior snapshot.
    public function partySplitApply(Request $request)
    {
        $businessId = $request->session()->get('user.business_id');
        $date = trim((string) $request->input('date', ''));
        $locationId = (int) $request->input('location_id');
        $back = '/admin/shift-commission?date=' . urlencode($date) . '&location_id=' . $locationId;

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $locationId <= 0) {
            return redirect('/admin/shift-commission')->with('status', ['success' => 0, 'msg' => 'Pick a date and store first.']);
        }
        if (strcmp($date, self::PARTY_SPLIT_FROM) < 0) {
            return redirect($back)->with('status', ['success' => 0, 'msg' => 'The party split only applies from ' . self::PARTY_SPLIT_FROM . ' on.']);
        }

        $lname = DB::table('business_locations')->where('id', $locationId)->value('name') ?: ('Store #' . $locationId);
        try {
            $res = $this->computeShiftCommission($businessId, $date, $locationId, $lname);
        } catch (\Throwable $e) {
            return redirect($back)->with('status', ['success' => 0, 'msg' => 'Could not compute the split: ' . $e->getMessage()]);
        }

        $adj = []; $party = []; $detail = [];
        foreach ($res['people'] as $p) {
            $uid = (int) $p['uid'];
            $a = round($p['total'] - $p['raw_bonus'], 2);
            $pc = round($p['party_bonus'] ?? 0, 2);   // what they EARNED for the party (equal split)
            if (abs($a) < 0.005 && abs($pc) < 0.005) { continue; }
            if (abs($a) >= 0.005) { $adj[$uid] = $a; }
            if (abs($pc) >= 0.005) { $party[$uid] = $pc; }
            $detail[] = ['uid' => $uid, 'name' => $p['name'], 'raw' => $p['raw_bonus'], 'new' => $p['total'], 'adj' => $a, 'party_earned' => $pc];
        }

        $all = $this->loadPartySplits();
        $all[$date . '|' . $locationId] = [
            'date' => $date, 'location_id' => $locationId, 'store' => $lname,
            'applied_at' => now()->toDateTimeString(), 'applied_by' => $request->session()->get('user.id'),
            'adj' => $adj, 'party' => $party, 'detail' => $detail,
        ];
        $this->savePartySplits($all);

        return redirect($back)->with('status', [
            'success' => 1,
            'msg' => 'Applied the ' . $date . ' ' . $lname . ' party split to payroll — the Commissions page now reflects it (cashier down, helper up, total unchanged).',
        ]);
    }

    public function partySplitUndo(Request $request)
    {
        $date = trim((string) $request->input('date', ''));
        $locationId = (int) $request->input('location_id');
        $all = $this->loadPartySplits();
        $key = $date . '|' . $locationId;
        // Leave a tombstone so the nightly auto-apply won't just re-add it.
        $all[$key] = ['date' => $date, 'location_id' => $locationId, 'removed' => true,
            'removed_at' => now()->toDateTimeString(), 'adj' => [], 'party' => []];
        $this->savePartySplits($all);
        return redirect('/admin/shift-commission?date=' . urlencode($date) . '&location_id=' . $locationId)
            ->with('status', ['success' => 1, 'msg' => 'Removed that party split from payroll (it won\'t auto-re-add).']);
    }

    // Nightly automation: scan recent days for any store where two whitelisted
    // floor staff shared the register (a party / double-staffed peak), and apply
    // the split automatically — so nobody has to Calculate + Apply by hand.
    // Only PRE-FILLS the split; paying still requires a human "Mark paid". Skips
    // days already applied by hand and days removed by hand (tombstones).
    public function autoApplyPartySplits($businessId, $days = 10)
    {
        $start = \Carbon::parse(self::PARTY_SPLIT_FROM);
        $earliest = \Carbon::today()->subDays(max(1, (int) $days));
        if ($start->lt($earliest)) { $start = $earliest; }

        $locations = DB::table('business_locations')
            ->where('business_id', $businessId)->where('is_active', 1)->pluck('name', 'id');

        $partyDates = $this->partyDates();
        $all = $this->loadPartySplits();

        // Prune phantom auto-splits: a split may ONLY exist on a real party date.
        // Drop any auto entry on a non-party day (ordinary shared-floor selling
        // that was miscredited as a "listening party"); leave manual apply/removal
        // alone.
        foreach (array_keys($all) as $k) {
            $entry = $all[$k];
            if (!empty($entry['removed']) || empty($entry['auto'])) { continue; }
            $ed = $entry['date'] ?? (explode('|', (string) $k)[0]);
            if (!in_array($ed, $partyDates, true)) { unset($all[$k]); }
        }

        $applied = 0;
        for ($d = $start->copy(); $d->lte(\Carbon::today()); $d->addDay()) {
            $date = $d->toDateString();
            if (!in_array($date, $partyDates, true)) { continue; } // real party days only
            foreach ($locations as $lid => $lname) {
                $key = $date . '|' . (int) $lid;
                if (isset($all[$key]) && (!empty($all[$key]['removed']) || empty($all[$key]['auto']))) {
                    continue; // respect manual apply / manual removal
                }
                try {
                    $res = $this->computeShiftCommission($businessId, $date, (int) $lid, $lname);
                } catch (\Throwable $e) {
                    continue;
                }
                $adj = []; $party = [];
                foreach ($res['people'] as $p) {
                    $a = round($p['total'] - $p['raw_bonus'], 2);
                    $pc = round($p['party_bonus'] ?? 0, 2);
                    if (abs($a) >= 0.005) { $adj[(int) $p['uid']] = $a; }
                    if (abs($pc) >= 0.005) { $party[(int) $p['uid']] = $pc; }
                }
                if (empty($party)) {
                    // No shared-floor bonus that day — drop a stale auto entry.
                    if (isset($all[$key])) { unset($all[$key]); }
                    continue;
                }
                $all[$key] = [
                    'date' => $date, 'location_id' => (int) $lid, 'store' => $lname, 'auto' => true,
                    'applied_at' => \Carbon::now()->toDateTimeString(), 'adj' => $adj, 'party' => $party,
                ];
                $applied++;
            }
        }
        $this->savePartySplits($all);
        return $applied;
    }

    // Sum of all applied party-split adjustments per user (positive for helpers,
    // negative for cashiers; the total across everyone is zero). Read from a small
    // sidecar, so the Commissions page stays fast — no per-day recompute.
    // Auto listening-party split is DISABLED (Sarah 2026-08-06). It split ALL
    // shared-floor overage across the WHOLE day among everyone on shift, so it
    // credited people who never worked the party (Mica $1, Jacob $2, Luis,
    // Clyde). It has no notion of the party's time window or who attended, so it
    // can't be trusted. Listening-party bonuses are now paid DELIBERATELY through
    // /admin/party-bonus (pick the date, the party window, and exactly who worked
    // it). An empty list here means no auto split counts anywhere: the read
    // filters skip every entry and the nightly job prunes the file to empty.
    public function partyDates()
    {
        // Held EMPTY on purpose. Re-enabling the July dates (7/10, 7/18) restored the
        // auto-split EARNED side, but the actual payments for those parties don't
        // match the split (helpers came up owed, cashiers overpaid) - and some of
        // those same people were just paid at the no-split amounts in today's run.
        // Reconciling that needs the real payment records traced per party, done
        // deliberately, NOT a live toggle. Leave empty until that's worked through
        // with Sarah (2026-08-06).
        return [];
    }

    private function partySplitAdjustmentsByUser()
    {
        $partyDates = $this->partyDates();
        $out = [];
        foreach ($this->loadPartySplits() as $entry) {
            if (!in_array($entry['date'] ?? '', $partyDates, true)) { continue; }
            foreach (($entry['adj'] ?? []) as $uid => $amt) {
                $out[(int) $uid] = ($out[(int) $uid] ?? 0) + (float) $amt;
            }
        }
        return $out;
    }


    // Listening-party bonuses paid by hand via /admin/party-bonus are written to the
    // SALES payout ledger with a note starting "Listening party ...". Sum them per
    // user so the Commissions page can SHOW them in the Listening party column even
    // once they're paid (the column otherwise reads $0 owed and goes blank). Display
    // only - does not touch anyone's Pay now.
    // All-time (unscoped) party paid for ONE user — used by the sales-net floor
    // logic above, distinct from manualPartyEarnedByUser() which is windowed to
    // the last 14 days for the Listening party column display.
    // ---------------------------------------------------------------------
    // Period-based payroll math (2026-10-01). The page used to show sales owed
    // as a LIFETIME earned-minus-paid, which drifted whenever old days were
    // re-targeted, and party payouts (same ledger) ate the next month's sales
    // bonus. Now: sales owed = day-by-day bonus since the last settle; party is
    // its own bucket scoped to the payroll month; Mark paid settles all three.
    // ---------------------------------------------------------------------

    // Parties this payroll pays: the current month, plus last month while we're
    // still in its first week (the end-of-month run lands on the 1st-7th).
    public function payrollPartyWindow()
    {
        $today = \Carbon::now();
        // Every party not yet paid since 10/01/26 stays owed until it is paid,
        // instead of dropping off after its month (Sarah 2026-11-12: "this
        // happens every week"). Before 10/01 stays info-only: those were paid
        // outside the ERP or dropped (Sarah 2026-09-30).
        $start = \Carbon::parse(self::PARTY_CARRY_FROM);
        // Ends YESTERDAY: a party dated today hasn't happened / finished yet, so
        // it has no sales to split and must not appear under anyone (Sarah
        // 2026-10-01: "why the heck is michael getting remi wolf it didnt happen yet").
        return [$start->toDateString(), $today->copy()->subDay()->toDateString()];
    }

    // Unpaid party shares in the payroll window, per user:
    // uid => ['amount' => total, 'name' => ..., 'parties' => [['date','event','store','amount','label'], ...]]
    public function unpaidPartySharesByUser($businessId)
    {
        [$pStart, $pEnd] = $this->payrollPartyWindow();
        $locations = DB::table('business_locations')
            ->where('business_id', $businessId)->where('is_active', 1)
            ->orderBy('name')->pluck('name', 'id');
        $out = [];
        foreach ($this->unpaidListeningParties($businessId, $locations, $pStart, $pEnd) as $u) {
            foreach (($u['estimate']['staff'] ?? []) as $st) {
                $uid = (int) ($st['uid'] ?? 0);
                $amt = round((float) ($st['amount'] ?? 0), 2);
                if ($uid <= 0 || $amt <= 0) { continue; }
                if (!isset($out[$uid])) { $out[$uid] = ['amount' => 0.0, 'name' => $st['name'], 'parties' => []]; }
                $out[$uid]['amount'] = round($out[$uid]['amount'] + $amt, 2);
                $out[$uid]['parties'][] = [
                    'date'   => $u['date'],
                    'event'  => (string) $u['name'],
                    'store'  => (string) ($u['location_name'] ?: ''),
                    'amount' => $amt,
                    'label'  => $u['name'] . ' - ' . ($u['location_name'] ?: '?') . ' - '
                        . \Carbon::parse($u['date'])->format('M j') . ', ' . ($u['estimate']['window'] ?? '')
                        . ' - ' . (int) ($u['estimate']['checked_in'] ?? 0) . ' checked in, store rang $' . number_format($u['estimate']['sales'] ?? 0, 2),
                ];
            }
        }
        return $this->applyManualPartyCredits($businessId, $out, $pStart);
    }

    // A party share paid with "Record payment" (Listening party $) is logged on
    // the day it was paid, not on the party's date, so it never matched the
    // party and kept showing as owed every payroll (Andy's Remi Wolf $5.87,
    // paid 10/15). Those payments now count as a credit for that person and
    // clear their oldest unpaid shares first.
    private function applyManualPartyCredits($businessId, array $out, $pStart)
    {
        $partyDates = [];
        foreach (\App\Http\Controllers\EventsController::load($businessId)['items'] ?? [] as $it) {
            if (($it['eventType'] ?? '') === 'listening_party' && !empty($it['date'])) { $partyDates[(string) $it['date']] = true; }
        }
        $credit = [];
        foreach ($this->loadSalesPayouts() as $row) {
            if (stripos((string) ($row['note'] ?? ''), 'Listening party') !== 0) { continue; }
            $uid = (int) ($row['user_id'] ?? 0);
            $d = substr((string) ($row['from_date'] ?? $row['marked_at'] ?? ''), 0, 10);
            if ($uid <= 0 || $d === '' || isset($partyDates[$d]) || $d < $pStart) { continue; }
            $credit[$uid] = ($credit[$uid] ?? 0) + (float) ($row['amount'] ?? 0);
        }
        foreach ($credit as $uid => $c) {
            if (!isset($out[$uid]) || $c <= 0.004) { continue; }
            $parties = $out[$uid]['parties'];
            usort($parties, function ($a, $b) { return strcmp($a['date'], $b['date']); });
            $keep = [];
            foreach ($parties as $pt) {
                if ($c >= $pt['amount'] - 0.005) { $c -= $pt['amount']; continue; }
                if ($c > 0.004) { $pt['amount'] = round($pt['amount'] - $c, 2); $c = 0; }
                $keep[] = $pt;
            }
            if (empty($keep)) { unset($out[$uid]); continue; }
            $out[$uid]['parties'] = $keep;
            $out[$uid]['amount'] = round(array_sum(array_column($keep, 'amount')), 2);
        }
        return $out;
    }

    // Last day covered by a real sales settlement per user (party payouts
    // ignored - they are their own bucket). uid => 'Y-m-d'.
    private function lastSalesSettleByUser()
    {
        $out = [];
        foreach ($this->loadSalesPayouts() as $p) {
            if (stripos((string) ($p['note'] ?? ''), 'Listening party') === 0) { continue; }
            $uid = (int) ($p['user_id'] ?? 0);
            if ($uid <= 0) { continue; }
            $d = substr((string) ($p['to_date'] ?? $p['from_date'] ?? $p['marked_at'] ?? ''), 0, 10);
            if ($d === '') { continue; }
            if (!isset($out[$uid]) || $d > $out[$uid]) { $out[$uid] = $d; }
        }
        return $out;
    }

    // Sales bonus owed per user for the CURRENT period: day-by-day bonus for
    // every day after their last settle, through today (buildDailyEarnings is
    // the same engine /my-earnings/daily renders, so the two agree to the penny).
    // Returns ['owed' => uid => $, 'from' => uid => 'Y-m-d' (first unpaid day)].
    // $salesSummary (optional) tells us which users have ever earned anything,
    // so someone never settled is pulled from the program start.
    public function periodSalesOwedByUser($businessId, $salesSummary = null, $onlyUserId = null)
    {
        $settle = $this->lastSalesSettleByUser();
        $today = now()->toDateString();
        $report = app(\App\Http\Controllers\ReportController::class);

        $uids = [];
        if ($onlyUserId) {
            $uids = [(int) $onlyUserId];
        } else {
            if ($salesSummary === null) { $salesSummary = $this->salesSummaryByUser($businessId); }
            foreach ($salesSummary as $uid => $s) { if ((float) ($s->earned ?? 0) > 0) { $uids[] = (int) $uid; } }
            foreach ($settle as $uid => $d) { $uids[] = (int) $uid; }
            $uids = array_values(array_unique($uids));
        }

        $from = [];
        foreach ($uids as $uid) {
            $from[$uid] = isset($settle[$uid])
                ? \Carbon::parse($settle[$uid])->addDay()->toDateString()
                : self::SALES_BONUS_FROM;
        }

        $owed = [];
        if (empty($uids)) { return ['owed' => $owed, 'from' => $from]; }

        $sum = function ($data, $fromByUid) use (&$owed) {
            foreach (($data['days'] ?? []) as $date => $rows) {
                foreach ($rows as $r) {
                    $uid = (int) ($r['user_id'] ?? 0);
                    if ($uid <= 0 || !isset($fromByUid[$uid])) { continue; }
                    if (substr((string) $date, 0, 10) < $fromByUid[$uid]) { continue; }
                    $owed[$uid] = round(($owed[$uid] ?? 0) + (float) ($r['sales_bonus'] ?? 0), 2);
                }
            }
        };

        // One pull from the earliest SETTLED start covers everyone with a
        // settlement; anyone never settled (new hire) gets their own pull from
        // the program start so one person can't force a 4-month build for all.
        $settled = array_filter($from, function ($d, $uid) use ($settle) { return isset($settle[$uid]); }, ARRAY_FILTER_USE_BOTH);
        $never   = array_filter($from, function ($d, $uid) use ($settle) { return !isset($settle[$uid]); }, ARRAY_FILTER_USE_BOTH);
        if (!empty($settled)) {
            $minFrom = min($settled);
            if ($minFrom <= $today) {
                $data = $report->buildDailyEarnings($businessId, $minFrom . ' 00:00:00', $today . ' 23:59:59',
                    ($onlyUserId ?: null), true);
                $sum($data, $settled);
            }
        }
        foreach ($never as $uid => $d) {
            $data = $report->buildDailyEarnings($businessId, $d . ' 00:00:00', $today . ' 23:59:59', $uid, true);
            $sum($data, [$uid => $d]);
        }
        foreach ($uids as $uid) { if (!isset($owed[$uid])) { $owed[$uid] = 0.0; } }
        return ['owed' => $owed, 'from' => $from];
    }

    private function partyPaidAllTimeForUser($uid)
    {
        $total = 0.0;
        foreach ($this->loadSalesPayouts() as $p) {
            if ((int) ($p['user_id'] ?? 0) !== (int) $uid) { continue; }
            if (stripos((string) ($p['note'] ?? ''), 'Listening party') !== 0) { continue; }
            $total += (float) ($p['amount'] ?? 0);
        }
        return $total;
    }

    private function manualPartyEarnedByUser()
    {
        // Only the last 14 days (one pay period) — this column is meant to read
        // as "this payroll cycle's party money", not a growing all-time total
        // that drifts further from Pay now with every past party (Sarah 2026-08-20).
        $cutoff = \Carbon::now()->subDays(14)->toDateString();
        $out = [];
        foreach ($this->loadSalesPayouts() as $p) {
            if (stripos((string) ($p['note'] ?? ''), 'Listening party') !== 0) { continue; }
            $eventDate = (string) ($p['from_date'] ?? ($p['marked_at'] ?? ''));
            if ($eventDate !== '' && $eventDate < $cutoff) { continue; }
            $uid = (int) ($p['user_id'] ?? 0);
            if ($uid > 0) { $out[$uid] = ($out[$uid] ?? 0) + (float) ($p['amount'] ?? 0); }
        }
        return $out;
    }

    private function loadPartySplits()
    {
        if (!Storage::disk('local')->exists(self::PARTY_SPLIT_FILE)) { return []; }
        $d = json_decode(Storage::disk('local')->get(self::PARTY_SPLIT_FILE), true);
        return is_array($d) ? $d : [];
    }

    private function savePartySplits(array $d)
    {
        Storage::disk('local')->put(self::PARTY_SPLIT_FILE, json_encode($d, JSON_PRETTY_PRINT));
    }

    // Freeze a payroll run: snapshot everyone's CURRENT owed (listing + sales)
    // into a locked list you pay against, so the sales bonus can't drift under
    // you mid-payroll. Read-only reference — it does not touch the payout ledgers.
    public function freeze(Request $request)
    {
        $businessId = $request->session()->get('user.business_id');
        $from = self::DEFAULT_FROM;

        $paid = $this->loadPayouts();
        $paidSet = array_flip($this->paidLineIds($paid));

        $listing = [];
        $names = [];
        foreach ($this->ownedSoldLines($businessId, $from, []) as $row) {
            if (isset($paidSet[(int) $row->line_id])) { continue; }
            $uid = (int) $row->user_id;
            $listing[$uid] = ($listing[$uid] ?? 0) + (float) $row->sale_amount * \App\Support\PayRates::listing($row->transaction_date);
            $names[$uid] = $this->personName($row);
        }

        $sales = $this->salesSummaryByUser($businessId);

        $uids = array_unique(array_merge(array_keys($listing), array_map('intval', $sales->keys()->all())));
        $people = [];
        foreach ($uids as $uid) {
            $uid = (int) $uid;
            $name = $names[$uid] ?? null;
            if ($name === null) {
                $u = DB::table('users')->where('id', $uid)->first();
                $name = $u ? (trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->surname ?? ('User #' . $uid))) : ('User #' . $uid);
            }
            if ($this->isExcludedName($name)) { continue; }
            $lo = round($listing[$uid] ?? 0, 2);
            $s = $sales->get($uid);
            $so = $s ? round((float) $s->owed, 2) : 0.0;
            if ($lo <= 0 && $so <= 0) { continue; }
            $people[] = [
                'user_id' => $uid, 'name' => $name,
                'listing_owed' => $lo, 'sales_owed' => $so, 'total' => round($lo + $so, 2),
            ];
        }
        usort($people, function ($a, $b) { return $b['total'] <=> $a['total']; });

        $this->saveFreeze([
            'frozen_at' => now()->toDateTimeString(),
            'frozen_by' => $request->session()->get('user.id'),
            'people'    => $people,
        ]);

        return redirect('/admin/listing-commissions')->with('status', [
            'success' => 1,
            'msg'     => 'Payroll amounts frozen. Pay against the locked list — it will not move.',
        ]);
    }

    public function unfreeze(Request $request)
    {
        $this->clearFreeze();
        return redirect('/admin/listing-commissions')->with('status', [
            'success' => 1,
            'msg'     => 'Freeze cleared — the page is back to live amounts.',
        ]);
    }

    // Bulk-record a past payroll. Paste one person per line:
    //   Name, Listing $, Sales $   (comma OR tab separated)
    // Everything is stamped with the chosen date. Entries that already exist for
    // that person+date+amount are SKIPPED, so pasting a payroll that's partly on
    // the ledger can't double-count. Unmatched names are reported, never guessed.
    public function bulkRecord(Request $request)
    {
        $businessId = $request->session()->get('user.business_id');
        $date = trim((string) $request->input('date', ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return redirect('/admin/listing-commissions')
                ->with('status', ['success' => 0, 'msg' => 'Pick a valid payroll date first.']);
        }
        $raw = (string) $request->input('rows', '');
        $note = trim((string) $request->input('note', '')) ?: ('Payroll ' . $date);

        $candidates = DB::table('users')->where('business_id', $businessId)
            ->select('id', 'first_name', 'last_name', 'surname')->get();

        $matchUser = function ($name) use ($candidates) {
            $name = strtolower(trim($name));
            if ($name === '') { return null; }
            $tokens = preg_split('/\s+/', $name);
            $first = $tokens[0];
            $lastInit = isset($tokens[1]) ? substr($tokens[1], 0, 1) : null;
            $hits = [];
            foreach ($candidates as $c) {
                $cf = strtolower(trim($c->first_name ?? ''));
                if ($cf === '') { continue; }
                if ($cf === $first || strpos($cf, $first) === 0 || strpos($first, $cf) === 0) { $hits[] = $c; }
            }
            if (count($hits) === 1) { return $hits[0]; }
            if (count($hits) > 1 && $lastInit) {
                $narrow = array_values(array_filter($hits, function ($c) use ($lastInit) {
                    return strtolower(substr(trim($c->last_name ?? ''), 0, 1)) === $lastInit;
                }));
                if (count($narrow) === 1) { return $narrow[0]; }
            }
            return null;
        };

        $paid  = $this->loadPayouts();
        $sales = $this->loadSalesPayouts();

        $exists = function ($ledger, $uid, $amount) use ($date) {
            foreach ($ledger as $p) {
                $pdate = substr((string) ($p['from_date'] ?? $p['marked_at'] ?? ''), 0, 10);
                if ((int) ($p['user_id'] ?? 0) === $uid && $pdate === $date
                    && abs((float) ($p['amount'] ?? 0) - $amount) < 0.005) {
                    return true;
                }
            }
            return false;
        };

        $recorded = 0; $skipped = 0; $unmatched = [];
        $markedBy = $request->session()->get('user.id');
        $markedAt = $date . ' 12:00:00';

        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            $line = trim($line);
            if ($line === '') { continue; }
            $parts = preg_split('/\t|,/', $line);
            $parts = array_map('trim', $parts);
            $name = $parts[0] ?? '';
            if ($name === '') { continue; }
            $listing = isset($parts[1]) ? (float) preg_replace('/[^0-9.\-]/', '', $parts[1]) : 0.0;
            $salesAmt = isset($parts[2]) ? (float) preg_replace('/[^0-9.\-]/', '', $parts[2]) : 0.0;

            $u = $matchUser($name);
            if (!$u) { $unmatched[] = $name; continue; }
            $uid = (int) $u->id;
            $full = trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->surname ?? ('User #' . $uid));

            if ($listing > 0) {
                if ($exists($paid, $uid, round($listing, 2))) { $skipped++; }
                else {
                    $paid[] = [
                        'id' => bin2hex(random_bytes(8)), 'user_id' => $uid, 'name' => $full,
                        'count' => 0, 'amount' => round($listing, 2), 'line_ids' => [],
                        'from_date' => $date, 'to_date' => $date, 'manual' => true, 'note' => $note,
                        'marked_by' => $markedBy, 'marked_at' => $markedAt,
                    ];
                    $recorded++;
                }
            }
            if ($salesAmt > 0) {
                if ($exists($sales, $uid, round($salesAmt, 2))) { $skipped++; }
                else {
                    $sales[] = [
                        'id' => bin2hex(random_bytes(8)), 'user_id' => $uid, 'name' => $full,
                        'amount' => round($salesAmt, 2), 'from_date' => $date, 'to_date' => $date,
                        'manual' => true, 'note' => $note, 'marked_by' => $markedBy, 'marked_at' => $markedAt,
                    ];
                    $recorded++;
                }
            }
        }

        $this->savePayouts($paid);
        $this->saveSalesPayouts($sales);

        $msg = "Recorded {$recorded} entr" . ($recorded === 1 ? 'y' : 'ies') . " for {$date}.";
        if ($skipped > 0) { $msg .= " Skipped {$skipped} already on file (no double-count)."; }
        if (!empty($unmatched)) { $msg .= ' Could not match (nothing recorded for these — fix the name and re-paste): ' . implode(', ', array_unique($unmatched)) . '.'; }

        return redirect('/admin/listing-commissions')
            ->with('status', ['success' => empty($unmatched) ? 1 : 0, 'msg' => $msg]);
    }

    private function loadFreeze()
    {
        if (!Storage::disk('local')->exists(self::FREEZE_FILE)) { return null; }
        $data = json_decode(Storage::disk('local')->get(self::FREEZE_FILE), true);
        return is_array($data) ? $data : null;
    }

    private function saveFreeze(array $data)
    {
        Storage::disk('local')->put(self::FREEZE_FILE, json_encode($data, JSON_PRETTY_PRINT));
    }

    private function clearFreeze()
    {
        if (Storage::disk('local')->exists(self::FREEZE_FILE)) {
            Storage::disk('local')->delete(self::FREEZE_FILE);
        }
    }

    // Group both payout ledgers by payroll date, then by person, so the paid
    // history reads like the payroll sheet: one row per person per run with
    // Listing + Sales + Total (instead of a separate row per payout per type).
    private function groupPaidHistory($history, $salesHistory)
    {
        $rows = [];
        foreach ($history as $h) {
            $rows[] = ['kind' => 'listing', 'date' => substr((string) ($h['marked_at'] ?? ''), 0, 10),
                'uid' => (int) ($h['user_id'] ?? 0), 'name' => $h['name'] ?? ('User #' . ($h['user_id'] ?? '?')),
                'amount' => (float) ($h['amount'] ?? 0), 'items' => (int) ($h['count'] ?? 0),
                'id' => $h['id'] ?? '', 'route' => 'undo-payout', 'note' => ''];
        }
        foreach ($salesHistory as $h) {
            $manual = !empty($h['manual']);
            $rows[] = ['kind' => $manual ? 'manual' : 'sales', 'date' => substr((string) ($h['marked_at'] ?? ''), 0, 10),
                'uid' => (int) ($h['user_id'] ?? 0), 'name' => $h['name'] ?? ('User #' . ($h['user_id'] ?? '?')),
                'amount' => (float) ($h['amount'] ?? 0), 'items' => 0,
                'id' => $h['id'] ?? '', 'route' => 'undo-sales-payout', 'note' => $h['note'] ?? ''];
        }

        $byDate = [];
        foreach ($rows as $r) { $byDate[$r['date']][] = $r; }
        krsort($byDate);

        $groups = [];
        foreach ($byDate as $date => $drows) {
            $byUser = [];
            foreach ($drows as $r) {
                $uid = $r['uid'];
                if (!isset($byUser[$uid])) {
                    $byUser[$uid] = ['uid' => $uid, 'name' => $r['name'], 'listing' => 0.0, 'sales' => 0.0,
                        'party' => 0.0, 'items' => 0, 'undos' => [], 'notes' => []];
                }
                if ($r['kind'] === 'listing') {
                    $byUser[$uid]['listing'] += $r['amount'];
                    $byUser[$uid]['items'] += $r['items'];
                } elseif (stripos((string) ($r['note'] ?? ''), 'Listening party') === 0) {
                    // Party bonuses live in the sales ledger with a "Listening party" note;
                    // break them out into their own column so the payment record is clear.
                    $byUser[$uid]['party'] += $r['amount'];
                    if ($r['note'] !== '') { $byUser[$uid]['notes'][] = $r['note']; }
                } else {
                    $byUser[$uid]['sales'] += $r['amount'];
                    if ($r['note'] !== '') { $byUser[$uid]['notes'][] = $r['note']; }
                }
                if ($r['id'] !== '') {
                    $byUser[$uid]['undos'][] = ['id' => $r['id'], 'route' => $r['route'], 'label' => ucfirst($r['kind'])];
                }
            }
            $out = [];
            $dtotal = 0.0;
            foreach ($byUser as $u) {
                $u['listing'] = round($u['listing'], 2);
                $u['sales']   = round($u['sales'], 2);
                $u['party']   = round($u['party'], 2);
                // Total = actual cash paid out only (Sarah 2026-08-28: "that is not
                // my total that i just paid him"). A negative component is an
                // existing credit being applied, not money going out the door, so
                // it doesn't subtract from what was really disbursed this row.
                $u['total']   = round(max(0, $u['listing']) + max(0, $u['sales']) + max(0, $u['party']), 2);
                $dtotal += $u['total'];
                $out[] = $u;
            }
            usort($out, function ($a, $b) { return strcmp($a['name'], $b['name']); });
            $groups[] = ['date' => $date, 'total' => round($dtotal, 2), 'rows' => $out];
        }
        return $groups;
    }

    // Snapshot the person's currently-owed sales commission as a payout. Running
    // balance: owed always = cumulative earned − total paid, so marking paid
    // again only covers what's accrued since the last payout.
    public function markSalesPaid(Request $request)
    {
        $userId = (int) $request->input('user_id');
        $businessId = $request->session()->get('user.business_id');

        if ($userId <= 0) {
            return redirect('/admin/listing-commissions')
                ->with('status', ['success' => 0, 'msg' => 'Missing person.']);
        }

        $summary = $this->salesSummaryByUser($businessId)->get($userId);
        $owed = $summary ? (float) $summary->owed : 0.0;
        if ($owed <= 0) {
            return redirect('/admin/listing-commissions')
                ->with('status', ['success' => 0, 'msg' => 'No sales commission outstanding for that person.']);
        }

        $u = DB::table('users')->where('id', $userId)->first();
        $payouts = $this->loadSalesPayouts();
        $payouts[] = [
            'id'        => bin2hex(random_bytes(8)),
            'user_id'   => $userId,
            'name'      => $u ? (trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->surname ?? ('User #' . $userId))) : ('User #' . $userId),
            'amount'    => round($owed, 2),
            'from_date' => self::SALES_BONUS_FROM,
            'to_date'   => now()->toDateString(),
            'marked_by' => $request->session()->get('user.id'),
            'marked_at' => now()->toDateTimeString(),
        ];
        $this->saveSalesPayouts($payouts);

        return redirect('/admin/listing-commissions')->with('status', [
            'success' => 1,
            'msg'     => 'Marked $' . number_format($owed, 2) . ' sales commission paid for ' . ($u->first_name ?? 'that person') . '.',
        ]);
    }

    public function undoSalesPayout(Request $request)
    {
        $id = preg_replace('/[^a-f0-9]/', '', (string) $request->input('id'));
        $payouts = $this->loadSalesPayouts();
        $before = count($payouts);
        $payouts = array_values(array_filter($payouts, function ($p) use ($id) {
            return ($p['id'] ?? '') !== $id;
        }));
        if (count($payouts) === $before) {
            return redirect('/admin/listing-commissions')
                ->with('status', ['success' => 0, 'msg' => 'Sales payout not found.']);
        }
        $this->saveSalesPayouts($payouts);
        return redirect('/admin/listing-commissions')
            ->with('status', ['success' => 1, 'msg' => 'Sales payout undone — that commission is owed again.']);
    }

    private function loadSalesPayouts()
    {
        if (!Storage::disk('local')->exists(self::SALES_PAYOUTS_FILE)) {
            return [];
        }
        $data = json_decode(Storage::disk('local')->get(self::SALES_PAYOUTS_FILE), true);
        return is_array($data) ? $data : [];
    }

    private function saveSalesPayouts(array $payouts)
    {
        Storage::disk('local')->put(self::SALES_PAYOUTS_FILE, json_encode(array_values($payouts), JSON_PRETTY_PRINT));
    }

    public function markPaid(Request $request)
    {
        $from = $this->normalizeFrom($request->input('from'));
        $userId = (int) $request->input('user_id');
        $businessId = $request->session()->get('user.business_id');

        if ($userId <= 0) {
            return redirect($this->backUrl($from))
                ->with('status', ['success' => 0, 'msg' => 'Missing person.']);
        }

        $paid = $this->loadPayouts();
        $paidLineIds = $this->paidLineIds($paid);
        $lines = $this->ownedSoldLines($businessId, $from, $paidLineIds)
            ->where('user_id', $userId)
            ->values();

        if ($lines->isEmpty()) {
            return redirect($this->backUrl($from))
                ->with('status', ['success' => 0, 'msg' => 'Nothing outstanding for that person.']);
        }

        $amount = 0.0;
        $lineIds = [];
        foreach ($lines as $row) {
            $amount += (float) $row->sale_amount * \App\Support\PayRates::listing($row->transaction_date);
            $lineIds[] = (int) $row->line_id;
        }

        $paid[] = [
            'id'         => bin2hex(random_bytes(8)),
            'user_id'    => $userId,
            'name'       => $this->personName($lines->first()),
            'count'      => count($lineIds),
            'amount'     => round($amount, 2),
            'line_ids'   => $lineIds,
            'from_date'  => $from,
            'to_date'    => now()->toDateString(),
            'marked_by'  => $request->session()->get('user.id'),
            'marked_at'  => now()->toDateTimeString(),
        ];

        $this->savePayouts($paid);

        return redirect($this->backUrl($from))->with('status', [
            'success' => 1,
            'msg'     => 'Marked ' . count($lineIds) . ' sold item(s) paid — $' . number_format($amount, 2) . '.',
        ]);
    }

    public function undoPayout(Request $request)
    {
        $from = $this->normalizeFrom($request->input('from'));
        $id = preg_replace('/[^a-f0-9]/', '', (string) $request->input('id'));

        $paid = $this->loadPayouts();
        $before = count($paid);
        $paid = array_values(array_filter($paid, function ($p) use ($id) {
            return ($p['id'] ?? '') !== $id;
        }));

        if (count($paid) === $before) {
            return redirect($this->backUrl($from))
                ->with('status', ['success' => 0, 'msg' => 'Payout not found.']);
        }

        $this->savePayouts($paid);

        return redirect($this->backUrl($from))
            ->with('status', ['success' => 1, 'msg' => 'Payout undone — those sales are owed again.']);
    }

    // Listing owed exactly as the Commissions page's "Listing owed" / Pay now
    // computes it: everything earned on qualifying sold lines since the program
    // start minus every listing dollar paid (manual payments included), floored
    // at 0. summaryByUser's line-based "owed" ignores manual payments that carry
    // no line ids, so it overstated owed for anyone paid that way (Payroll page
    // showed Zak $374 vs $64 here, 2026-10-15). uid => ['owed','earned','paid'].
    public function listingNetByUser($businessId)
    {
        $paidByUser = [];
        foreach ($this->loadPayouts() as $pp) {
            $uid = (int) ($pp['user_id'] ?? 0);
            if ($uid > 0) { $paidByUser[$uid] = ($paidByUser[$uid] ?? 0) + (float) ($pp['amount'] ?? 0); }
        }
        $earned = [];
        foreach ($this->ownedSoldLines($businessId, self::DEFAULT_FROM, []) as $row) {
            $uid = (int) $row->user_id;
            $earned[$uid] = ($earned[$uid] ?? 0) + (float) $row->sale_amount * \App\Support\PayRates::listing($row->transaction_date);
        }
        $out = [];
        foreach (array_unique(array_merge(array_keys($earned), array_keys($paidByUser))) as $uid) {
            $e = round($earned[$uid] ?? 0, 2);
            $p = round($paidByUser[$uid] ?? 0, 2);
            $out[$uid] = ['owed' => max(0, round($e - $p, 2)), 'earned' => $e, 'paid' => $p];
        }
        return $out;
    }

    // Per-user listing-commission summary since $from, keyed by user_id:
    // owed (unpaid, current formula), paid (actual dollars from the payout
    // ledger), and earned = owed + paid. Reuses the exact same owed/paid
    // sources as the page above, so anything that renders this reconciles with
    // /admin/listing-commissions to the penny. Used by the Employee Leaderboard
    // so its listing numbers match this page (Sarah 2026-06-21).
    public function summaryByUser($businessId, $from = self::DEFAULT_FROM)
    {
        $from = $this->normalizeFrom($from);
        $paid = $this->loadPayouts();
        $paidLineIds = $this->paidLineIds($paid);

        $owedByUser = [];
        foreach ($this->ownedSoldLines($businessId, $from, $paidLineIds) as $row) {
            $uid = (int) $row->user_id;
            $owedByUser[$uid] = ($owedByUser[$uid] ?? 0) + (float) $row->sale_amount * \App\Support\PayRates::listing($row->transaction_date);
        }

        $paidByUser = [];
        foreach ($paid as $p) {
            $uid = (int) ($p['user_id'] ?? 0);
            if ($uid <= 0) { continue; }
            $paidByUser[$uid] = ($paidByUser[$uid] ?? 0) + (float) ($p['amount'] ?? 0);
        }

        $out = [];
        foreach (array_unique(array_merge(array_keys($owedByUser), array_keys($paidByUser))) as $uid) {
            $owed = round($owedByUser[$uid] ?? 0, 2);
            $pd   = round($paidByUser[$uid] ?? 0, 2);
            $out[$uid] = (object) ['owed' => $owed, 'paid' => $pd, 'earned' => round($owed + $pd, 2)];
        }
        return collect($out);
    }

    // Unpaid sold lines: one row per item sold (final sell) whose product was
    // listed on/after $from by the lister (products.created_by), excluding
    // sealed/new stock + non-vinyl categories, with the realized sale value and
    // excluding lines already covered by a payout. Filters mirror
    // ReportController::barcodingCommissionByUser exactly.
    private function ownedSoldLines($businessId, $from, array $paidLineIds)
    {
        $start = $from . ' 00:00:00';
        $end = now()->toDateTimeString();

        $q = DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 'tsl.transaction_id', '=', 't.id')
            ->join('products as p', 'tsl.product_id', '=', 'p.id')
            ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
            ->leftJoin('categories as sc', 'p.sub_category_id', '=', 'sc.id')
            ->join('users as u', 'u.id', '=', 'p.created_by')
            ->where('t.business_id', $businessId)
            ->where('t.type', 'sell')
            ->where('t.status', 'final')
            ->whereNull('t.import_source')
            ->whereBetween('t.transaction_date', [$start, $end])
            ->whereNotNull('p.created_by')
            ->where('p.created_at', '>=', $start)
            ->where(function ($qq) {
                foreach ($this->excludedCategoryPatterns as $pat) {
                    $qq->where(DB::raw('LOWER(c.name)'), 'NOT LIKE', $pat)
                       ->where(DB::raw('LOWER(COALESCE(sc.name, \'\'))'), 'NOT LIKE', $pat);
                }
                $qq->whereNotIn(DB::raw('LOWER(TRIM(c.name))'), $this->excludedCategoryNames)
                   ->whereNotIn(DB::raw('LOWER(TRIM(COALESCE(sc.name, \'\')))'), $this->excludedCategoryNames);
            })
            ->whereNotExists(function ($qq) {
                $this->excludeDeejaySourced($qq);
            });
        $this->excludeOwners($q);

        $rows = $q->select(
                'tsl.id as line_id',
                'p.created_by as user_id',
                'u.first_name',
                'u.last_name',
                'u.surname',
                't.transaction_date',
                // PRE-TAX, net of returns — the exact expression
                // barcodingCommissionByUser uses, so this page's owed matches
                // the Employee Leaderboard's listing pay to the penny. (Earlier
                // this used the tax-INCLUDED price, which over-stated the owed.)
                DB::raw('((tsl.quantity - COALESCE(tsl.quantity_returned, 0)) * (tsl.unit_price_inc_tax - COALESCE(tsl.item_tax, 0))) as sale_amount')
            )
            ->get();

        if (!empty($paidLineIds)) {
            $paidSet = array_flip($paidLineIds);
            $rows = $rows->reject(function ($r) use ($paidSet) {
                return isset($paidSet[$r->line_id]);
            })->values();
        }

        // Drop sales after a person's commission cutoff (someone away who
        // shouldn't accrue while gone) — the sale, not the original listing
        // date, is what matters since that's when the commission is earned.
        if (!empty($this->commissionCutoffByFirstName)) {
            $rows = $rows->reject(function ($r) {
                $first = strtolower(trim((string) ($r->first_name ?? '')));
                if (!isset($this->commissionCutoffByFirstName[$first])) { return false; }
                return substr((string) $r->transaction_date, 0, 10) > $this->commissionCutoffByFirstName[$first];
            })->values();
        }

        return $rows;
    }

    // Each person's home store = the business location where they've rung the
    // most final sell transactions (transactions.created_by). Purely a
    // display/sort aid on this page, keyed by user_id => store name. A back-room
    // lister who never rings sales shows no store (blank), which sorts last.
    private function primaryStoreByUser($businessId)
    {
        $rows = DB::table('transactions as t')
            ->join('business_locations as bl', 'bl.id', '=', 't.location_id')
            ->where('t.business_id', $businessId)
            ->where('t.type', 'sell')
            ->where('t.status', 'final')
            ->whereNull('t.import_source')
            ->whereNotNull('t.created_by')
            ->groupBy('t.created_by', 'bl.id', 'bl.name')
            ->selectRaw('t.created_by as user_id, bl.name as store, COUNT(*) as cnt')
            ->get();

        $best = [];
        foreach ($rows as $r) {
            $uid = (int) $r->user_id;
            $cnt = (int) $r->cnt;
            if (!isset($best[$uid]) || $cnt > $best[$uid]['cnt']) {
                $best[$uid] = ['store' => $r->store, 'cnt' => $cnt];
            }
        }
        $out = [];
        foreach ($best as $uid => $b) { $out[$uid] = $b['store']; }
        return $out;
    }

    // Items each person LISTED on/after $from (regardless of whether they've
    // sold), keyed by user_id. Same product + category filters as the
    // commission query so "listed" and "sold" describe the same eligible
    // universe; just no transaction join.
    private function listedTotalsByUser($businessId, $from)
    {
        $start = $from . ' 00:00:00';

        $q = DB::table('products as p')
            ->join('users as u', 'u.id', '=', 'p.created_by')
            ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
            ->leftJoin('categories as sc', 'p.sub_category_id', '=', 'sc.id')
            ->where('p.business_id', $businessId)
            ->whereNotNull('p.created_by')
            ->where('p.created_at', '>=', $start)
            ->where(function ($qq) {
                foreach ($this->excludedCategoryPatterns as $pat) {
                    $qq->where(DB::raw('LOWER(c.name)'), 'NOT LIKE', $pat)
                       ->where(DB::raw('LOWER(COALESCE(sc.name, \'\'))'), 'NOT LIKE', $pat);
                }
                $qq->whereNotIn(DB::raw('LOWER(TRIM(c.name))'), $this->excludedCategoryNames)
                   ->whereNotIn(DB::raw('LOWER(TRIM(COALESCE(sc.name, \'\')))'), $this->excludedCategoryNames);
            });
        $this->excludeOwners($q);

        return $q->selectRaw(
                'p.created_by as user_id, COUNT(*) as listed_count, '
                . 'COALESCE(SUM((SELECT MAX(v.sell_price_inc_tax) FROM variations v '
                . 'WHERE v.product_id = p.id AND v.deleted_at IS NULL)), 0) as listed_value'
            )
            ->groupBy('p.created_by')
            ->get()
            ->keyBy('user_id');
    }

    // user_id => true for anyone who no longer works here: login turned off,
    // or no time-clock punch and no final sale rung in the last 45 days.
    private function formerStaffIds($businessId, array $userIds)
    {
        $userIds = array_values(array_filter(array_map('intval', $userIds)));
        if (empty($userIds)) { return []; }
        $since = now()->subDays(45)->toDateTimeString();
        $active = [];
        try {
            foreach (DB::table('time_clock_punches')->whereIn('user_id', $userIds)->where('clock_in_at', '>=', $since)
                ->whereNull('voided_at')->distinct()->pluck('user_id') as $u) { $active[(int) $u] = true; }
        } catch (\Throwable $e) { \Log::warning('commissions active-staff punch check failed: ' . $e->getMessage()); }
        foreach (DB::table('transactions')->where('business_id', $businessId)->where('type', 'sell')->where('status', 'final')
            ->whereIn('created_by', $userIds)->where('transaction_date', '>=', $since)->distinct()->pluck('created_by') as $u) { $active[(int) $u] = true; }
        $gone = [];
        foreach (DB::table('users')->whereIn('id', $userIds)->get(['id', 'allow_login']) as $u) {
            if ((int) $u->allow_login === 0 || !isset($active[(int) $u->id])) { $gone[(int) $u->id] = true; }
        }
        return $gone;
    }

    // Drop owner/back-office accounts from a query that has joined `users as u`.
    private function excludeOwners($q)
    {
        $q->whereNotIn(DB::raw('LOWER(u.first_name)'), $this->excludedOwnerFirstNames);
        foreach ($this->excludedNameContains as $needle) {
            $q->whereRaw(
                "LOWER(TRIM(CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,''),' ',COALESCE(u.surname,'')))) NOT LIKE ?",
                ['%' . $needle . '%']
            );
        }
        return $q;
    }

    // Distributor-sourced NEW stock (e.g. deejay.de) doesn't earn listing
    // commission — the barcoder didn't research/price it, the distributor
    // did (Sarah 2026-09-03). Matches a product to any purchase line whose
    // transaction's supplier/contact name contains "deejay"/"dee jay"/
    // "dee-jay", regardless of what category the item ended up filed under.
    // Callers pass this into ->whereNotExists() against a query that has
    // `products as p` joined.
    private function excludeDeejaySourced($qq)
    {
        $qq->select(DB::raw(1))
            ->from('purchase_lines as pl')
            ->join('transactions as pt', 'pt.id', '=', 'pl.transaction_id')
            ->join('contacts as pc', 'pc.id', '=', 'pt.contact_id')
            ->whereColumn('pl.product_id', 'p.id')
            ->where('pt.type', 'purchase')
            ->where(function ($w) {
                $w->where(DB::raw('LOWER(pc.name)'), 'LIKE', '%dee jay%')
                  ->orWhere(DB::raw('LOWER(pc.name)'), 'LIKE', '%deejay%')
                  ->orWhere(DB::raw('LOWER(pc.name)'), 'LIKE', '%dee-jay%');
            });
    }

    private function personName($row)
    {
        $name = trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? ''));
        if ($name === '') {
            $name = trim($row->surname ?? '') ?: ('User #' . $row->user_id);
        }
        return $name;
    }

    private function paidLineIds(array $paid)
    {
        $ids = [];
        foreach ($paid as $p) {
            foreach (($p['line_ids'] ?? []) as $lid) {
                $ids[] = (int) $lid;
            }
        }
        return $ids;
    }

    private function loadPayouts()
    {
        if (!Storage::disk('local')->exists(self::PAYOUTS_FILE)) {
            return [];
        }
        $data = json_decode(Storage::disk('local')->get(self::PAYOUTS_FILE), true);
        return is_array($data) ? $data : [];
    }

    private function savePayouts(array $paid)
    {
        Storage::disk('local')->put(self::PAYOUTS_FILE, json_encode(array_values($paid), JSON_PRETTY_PRINT));
    }

    private function normalizeFrom($input)
    {
        $input = is_string($input) ? trim($input) : '';
        $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $input) ? $input : self::DEFAULT_FROM;
        // Commission doesn't exist before the 2026-05-15 rollout, and the
        // Leaderboard / My Earnings pages are fixed to it. Clamp so a date
        // earlier than the rollout can't pull in pre-rollout listings and make
        // this page disagree with the others (Sarah 2026-06-21).
        return strcmp($from, self::DEFAULT_FROM) < 0 ? self::DEFAULT_FROM : $from;
    }

    private function backUrl($from)
    {
        return '/admin/listing-commissions?from=' . urlencode($from);
    }
}
