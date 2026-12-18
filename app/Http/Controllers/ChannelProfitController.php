<?php

namespace App\Http\Controllers;

use App\Services\WhatnotSeller;
use App\Utils\BusinessUtil;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Profit by channel (Jon 2026-12-15): Pico store, Hollywood store, website,
 * Discogs, Whatnot - month by month for the last 6 months, so the owner can
 * see which channel actually makes money and whether Whatnot is worth more
 * streamers.
 *
 * Everything is read from ERP tables (sell lines), not live APIs, so every
 * channel is measured the same way. Revenue = line price x net qty, before
 * tax. COGS = cost from the purchase-line mapping (FIFO) where the sale has
 * one, else the variation's default purchase price. Revenue with no known
 * cost gets the same cost ratio as the rest of that channel+month (an
 * estimate). Discogs Warehouse sales are booked on one placeholder product,
 * so Discogs COGS is estimated with the cost ratio of used items sold in
 * the stores. Fees: booked Clover fees split between the stores by revenue; Whatnot fees come
 * from Whatnot's own payout report where it has them; Discogs and web fees
 * are standard-rate estimates. Whatnot host pay = booked "Whatnot Host
 * Commission" expenses. Admin-only.
 */
class ChannelProfitController extends Controller
{
    const MONTHS = 6;
    const CACHE_MINUTES = 30;

    // Standard-rate fee estimates (used only where nothing is recorded).
    const DISCOGS_FEE_PCT = 0.09;     // Discogs selling fee
    const CARD_FEE_PCT = 0.029;       // card processing (Discogs Payments / web checkout)
    const CARD_FEE_FIXED = 0.30;      // per order
    const WHATNOT_FEE_PCT = 0.109;    // 8% commission + 2.9% processing (if no payout data)
    const WHATNOT_FEE_FIXED = 0.30;

    public static $channels = [
        'pico'      => 'Pico store',
        'hollywood' => 'Hollywood store',
        'web'       => 'Website (nivessa.com)',
        'discogs'   => 'Discogs',
        'whatnot'   => 'Whatnot',
        'rental'    => 'Space rentals',
        'other'     => 'Other',
    ];

    protected $businessUtil;

    public function __construct(BusinessUtil $businessUtil)
    {
        $this->businessUtil = $businessUtil;
    }

    public function index(Request $request)
    {
        if (!$this->businessUtil->is_admin(auth()->user())) {
            abort(403, 'This report is admin-only.');
        }
        $business_id = (int) $request->session()->get('user.business_id');
        $fm = preg_match('/^\d{4}-\d{2}$/', (string) $request->get('from')) ? $request->get('from') : null;
        $tm = preg_match('/^\d{4}-\d{2}$/', (string) $request->get('to')) ? $request->get('to') : null;
        $key = 'channel_profit_v5_' . $business_id . '_' . date('Y-m-d') . '_' . $fm . '_' . $tm;
        if ($request->get('refresh')) {
            Cache::forget($key);
        }
        $d = Cache::remember($key, now()->addMinutes(self::CACHE_MINUTES), function () use ($business_id, $fm, $tm) {
            return self::compute($business_id, $fm, $tm);
        });

        if ($request->input('export') === 'csv') {
            return response()->streamDownload(function () use ($d) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['Month', 'Channel', 'Revenue (ex tax)', 'Orders', 'Units', 'Avg order', 'COGS', 'COGS estimated part', 'Gross profit', 'Margin %', 'Fees', 'Fees estimated?', 'Host pay', 'Profit after fees', 'Cost coverage %']);
                foreach ($d['months'] as $m) {
                    foreach ($d['rows'][$m] ?? [] as $ch => $r) {
                        fputcsv($out, [$m, self::$channels[$ch], round($r['revenue'], 2), $r['orders'], $r['units'], round($r['avg_order'], 2), round($r['cogs'], 2), round($r['cogs_est'], 2), round($r['gp'], 2), round($r['margin'], 1), round($r['fees'], 2), $r['fees_est'] ? 'estimate' : 'booked', round($r['host_pay'], 2), round($r['net'], 2), round($r['coverage'], 0)]);
                    }
                }
                fclose($out);
            }, 'channel-profit-' . date('Y-m-d') . '.csv', ['Content-Type' => 'text/csv']);
        }

        return view('report.channel_profit', ['d' => $d, 'labels' => self::$channels, 'stats' => ($stats = \App\Console\Commands\PullChannelStats::load()), 'ins' => self::insights($d, $stats)]);
    }

    /**
     * Website + Discogs item revenue per month from nivessa.com's order
     * records (GET /api/v1/order/channel-items, X-API-Key, read-only).
     * Returns [channel][Y-m] => revenue/orders/units/cancelled, or null if
     * the website can't be reached (the report then falls back to ERP sales).
     */
    public static function orderRecords(string $from, string $toExclusive)
    {
        $base = rtrim((string) config('nivessa.website_api_url', 'https://nivessa.com'), '/');
        $key = trim((string) config('nivessa.website_api_key'));
        if ($key === '') return null;
        try {
            $ch = curl_init($base . '/api/v1/order/channel-items?start_date=' . urlencode($from) . '&end_date=' . urlencode($toExclusive));
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 25,
                CURLOPT_HTTPHEADER => ['X-API-Key: ' . $key, 'Accept: application/json', 'User-Agent: NivessaERP/1.0'],
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $j = is_string($body) ? json_decode($body, true) : null;
            if ($code !== 200 || empty($j['success']) || !isset($j['rows'])) {
                \Log::warning('channel-profit order records: HTTP ' . $code . ' ' . substr((string) $body, 0, 200));
                return null;
            }
            $out = ['web' => [], 'discogs' => []];
            foreach ($j['rows'] as $r) {
                $out[$r['channel']][$r['month']] = [
                    'revenue' => (float) $r['revenue'], 'orders' => (int) $r['orders'], 'units' => (float) $r['units'],
                    'cancelled' => (float) ($r['cancelled'] ?? 0), 'cancelled_orders' => (int) ($r['cancelled_orders'] ?? 0),
                ];
            }
            return $out;
        } catch (\Throwable $e) {
            \Log::warning('channel-profit order records: ' . $e->getMessage());
            return null;
        }
    }

    /** All the numbers; static so a read-only diag can call it. */
    public static function compute(int $business_id, ?string $fromMonth = null, ?string $toMonth = null): array
    {
        $tz = 'America/Los_Angeles';
        $nowM = Carbon::now($tz)->startOfMonth();
        $end = $toMonth ? Carbon::createFromFormat('Y-m-d', $toMonth . '-01', $tz)->startOfMonth() : $nowM->copy();
        if ($end->gt($nowM)) $end = $nowM->copy();
        $start = $fromMonth ? Carbon::createFromFormat('Y-m-d', $fromMonth . '-01', $tz)->startOfMonth() : $end->copy()->subMonths(self::MONTHS - 1);
        if ($start->gt($end)) $start = $end->copy();
        if ($start->diffInMonths($end) > 23) $start = $end->copy()->subMonths(23);
        $from = $start->toDateString();
        $toEx = $end->copy()->addMonth()->toDateString();
        $months = [];
        for ($c = $start->copy(); $c->lte($end); $c->addMonth()) {
            $months[] = $c->format('Y-m');
        }

        $locs = DB::table('business_locations')->where('business_id', $business_id)->pluck('name', 'id')->all();
        $pico = 0; $hw = 0; $warehouse = 0;
        foreach ($locs as $id => $name) {
            $n = strtolower($name);
            if (!$pico && strpos($n, 'pico') !== false) $pico = (int) $id;
            if (!$hw && strpos($n, 'hollywood') !== false) $hw = (int) $id;
            if (!$warehouse && strpos($n, 'discogs') !== false) $warehouse = (int) $id;
        }

        // 'void' = ERP sales whose website / Discogs order was cancelled or
        // refunded (the order-status mirror sets web_order_status) but the
        // sale was never reversed. Left out of every channel.
        $bucket = "CASE
            WHEN t.web_order_status IN ('cancelled', 'refunded', 'refund_pending') AND (t.channel = 'discogs' OR t.source = 'discogs') THEN 'void_discogs'
            WHEN t.web_order_status IN ('cancelled', 'refunded', 'refund_pending') THEN 'void_web'
            WHEN t.is_whatnot = 1 OR t.channel = 'whatnot' THEN 'whatnot'
            WHEN t.channel = 'discogs' OR t.source = 'discogs' THEN 'discogs'
            WHEN t.source = 'nivessa_rental' THEN 'rental'
            WHEN t.source = 'nivessa_web' OR t.channel IN ('web', 'prepaid_pickup')
                 OR LOWER(CONCAT(COALESCE(t.staff_note, ''), ' ', COALESCE(t.additional_notes, ''))) LIKE '%website order%' THEN 'web'
            WHEN t.location_id = " . (int) $pico . " THEN 'pico'
            WHEN t.location_id = " . (int) $hw . " THEN 'hollywood'
            ELSE 'other' END";

        // One pass over the window's sell lines: revenue, units, cost where known.
        $sql = "SELECT b, m,
                COUNT(DISTINCT tid) orders,
                SUM(CASE WHEN is_fee = 0 THEN nq ELSE 0 END) units,
                SUM(nq * up) revenue,
                SUM(CASE WHEN uc IS NOT NULL THEN nq * up ELSE 0 END) rev_known,
                SUM(CASE WHEN uc IS NOT NULL THEN nq * uc ELSE 0 END) cogs_known
            FROM (
                SELECT $bucket b, DATE_FORMAT(t.transaction_date, '%Y-%m') m, t.id tid,
                    (l.quantity - COALESCE(l.quantity_returned, 0)) nq, l.unit_price up,
                    (COALESCE(p.name, l.product_name, '') LIKE '%bag fee%') is_fee,
                    COALESCE(
                        (SELECT SUM(x.quantity * pl.purchase_price) / NULLIF(SUM(x.quantity), 0)
                           FROM transaction_sell_lines_purchase_lines x
                           JOIN purchase_lines pl ON pl.id = x.purchase_line_id
                          WHERE x.sell_line_id = l.id),
                        NULLIF(v.default_purchase_price, 0)) uc
                FROM transaction_sell_lines l
                JOIN transactions t ON t.id = l.transaction_id
                LEFT JOIN variations v ON v.id = l.variation_id
                LEFT JOIN products p ON p.id = l.product_id
                WHERE t.business_id = ? AND t.type = 'sell' AND t.status = 'final'
                  AND t.transaction_date >= ? AND t.transaction_date < ? AND l.parent_sell_line_id IS NULL
            ) z GROUP BY b, m";
        $raw = DB::select($sql, [$business_id, $from, $toEx]);

        // Website + Discogs revenue, orders and units come from the website's
        // own order records (net of cancellations): the ERP copies of web
        // orders include duplicate bookings and cancelled orders, and Discogs
        // sales are booked on a placeholder. ERP rows stay only for the cost
        // ratio. ERP sales replaced this way are NOT added to store revenue.
        // Never calls the live website (Sarah 12/16/26: this report must not touch nivessa.com or anything sensitive). ERP sales only.
        $orderRec = null;
        $erpBooked = [];
        $byKey = [];
        foreach ($raw as $r) {
            $byKey[$r->b . '|' . $r->m] = $r;
            if (in_array($r->b, ['web', 'discogs', 'void_web', 'void_discogs'], true)) {
                $erpBooked[$r->m][$r->b] = ['revenue' => (float) $r->revenue, 'orders' => (int) $r->orders, 'units' => (float) $r->units];
            }
        }
        // Website + Discogs from the website's own order totals, saved once a
        // night by channel-stats:pull (no live call on a page view): item
        // gross minus cancelled/refunded orders. Units aren't in that file,
        // so units stay the ERP's booked count.
        $stats = \App\Console\Commands\PullChannelStats::load();
        if ($stats) {
            $orderRec = ['web' => [], 'discogs' => []];
            foreach (['web', 'discogs'] as $ch) {
                foreach ($stats[$ch] ?? [] as $m => $s) {
                    $orderRec[$ch][$m] = [
                        'revenue' => max(0, (float) ($s['gross'] ?? 0) - (float) ($s['cancelled_amt'] ?? 0)),
                        'orders' => max(0, (int) ($s['orders'] ?? 0) - (int) ($s['cancelled_orders'] ?? 0)),
                        'units' => (float) ($erpBooked[$m][$ch]['units'] ?? 0),
                    ];
                }
            }
            // Months older than the saved file fall back to ERP sales.
            foreach ($months as $m) {
                foreach (['web', 'discogs'] as $ch) {
                    if (!isset($orderRec[$ch][$m]) && isset($byKey[$ch . '|' . $m])) {
                        $e = $byKey[$ch . '|' . $m];
                        $orderRec[$ch][$m] = ['revenue' => (float) $e->revenue, 'orders' => (int) $e->orders, 'units' => (float) $e->units, 'erp' => true];
                    }
                }
            }
        }
        if ($orderRec !== null) {
            foreach ($months as $m) {
                foreach (['web', 'discogs'] as $ch) {
                    $rec = $orderRec[$ch][$m] ?? ['revenue' => 0, 'orders' => 0, 'units' => 0];
                    $r = $byKey[$ch . '|' . $m] ?? null;
                    $ratio = ($r && (float) $r->rev_known > 0) ? (float) $r->cogs_known / (float) $r->rev_known : null;
                    if (!$r) {
                        if ($rec['revenue'] <= 0) continue;
                        $r = (object) ['b' => $ch, 'm' => $m];
                        $raw[] = $r;
                    }
                    $r->revenue = $rec['revenue'];
                    $r->orders = $rec['orders'];
                    $r->units = $rec['units'];
                    $r->rev_known = 0;
                    $r->cogs_known = 0;
                    $r->from_orders = true;
                    if ($ch === 'web') $r->ratio = $ratio;
                }
            }
        }

        // Discogs Warehouse placeholder sales have no cost, and warehouse stock
        // mostly has no purchase price either (bulk buys), so use what used
        // records cost us in the stores: COGS / revenue on store sales of
        // used-category items that have a known cost, same window.
        $ur = DB::selectOne("SELECT SUM(nq * up) r, SUM(nq * uc) c FROM (
                SELECT (l.quantity - COALESCE(l.quantity_returned, 0)) nq, l.unit_price up,
                    COALESCE(
                        (SELECT SUM(x.quantity * pl.purchase_price) / NULLIF(SUM(x.quantity), 0)
                           FROM transaction_sell_lines_purchase_lines x
                           JOIN purchase_lines pl ON pl.id = x.purchase_line_id
                          WHERE x.sell_line_id = l.id),
                        NULLIF(v.default_purchase_price, 0)) uc
                FROM transaction_sell_lines l
                JOIN transactions t ON t.id = l.transaction_id
                JOIN products p ON p.id = l.product_id
                LEFT JOIN variations v ON v.id = l.variation_id
                LEFT JOIN categories c ON c.id = p.category_id
                LEFT JOIN categories sc ON sc.id = p.sub_category_id
                WHERE t.business_id = ? AND t.type = 'sell' AND t.status = 'final'
                  AND t.transaction_date >= ? AND t.transaction_date < ? AND l.parent_sell_line_id IS NULL
                  AND t.location_id IN (?, ?) AND t.channel = 'in_store' AND COALESCE(t.is_whatnot, 0) = 0
                  AND (c.name LIKE '%used%' OR sc.name LIKE '%used%')
            ) z WHERE uc IS NOT NULL", [$business_id, $from, $toEx, $pico, $hw]);
        $discogsRatio = ($ur && $ur->r > 0) ? (float) $ur->c / (float) $ur->r : null;

        // Booked expenses by month: Clover fees per store, Whatnot host pay, Whatnot fees.
        $exp = DB::select("SELECT DATE_FORMAT(t.transaction_date, '%Y-%m') m, t.location_id loc, LOWER(ec.name) cat, SUM(t.final_total) amt
              FROM transactions t JOIN expense_categories ec ON ec.id = t.expense_category_id
             WHERE t.business_id = ? AND t.type = 'expense' AND t.transaction_date >= ? AND t.transaction_date < ?
               AND (ec.name LIKE '%clover%' OR ec.name LIKE '%whatnot%')
             GROUP BY m, loc, cat", [$business_id, $from, $toEx]);
        $clover = []; $host = []; $wnFees = [];
        foreach ($exp as $e) {
            if (strpos($e->cat, 'clover') !== false) {
                $clover[$e->m][(int) $e->loc] = ($clover[$e->m][(int) $e->loc] ?? 0) + (float) $e->amt;
            } elseif (strpos($e->cat, 'host') !== false || strpos($e->cat, 'commission') !== false && strpos($e->cat, 'wage') !== false) {
                $host[$e->m] = ($host[$e->m] ?? 0) + (float) $e->amt;
            } elseif (strpos($e->cat, 'fee') !== false) {
                $wnFees[$e->m] = ($wnFees[$e->m] ?? 0) + (float) $e->amt;
            }
        }

        // Whatnot's own payout report (imported CSVs): item price vs what we got.
        $wnRate = []; $wnRateAll = [0.0, 0.0];
        try {
            foreach (WhatnotSeller::whatnotOrders() as $o) {
                if (($o['type'] ?? '') !== 'ORDER_EARNINGS' || (float) ($o['earned'] ?? 0) <= 0 || (float) ($o['price'] ?? 0) <= 0) continue;
                $mm = substr((string) $o['date'], 0, 7);
                $wnRate[$mm][0] = ($wnRate[$mm][0] ?? 0) + (float) $o['price'];
                $wnRate[$mm][1] = ($wnRate[$mm][1] ?? 0) + (float) $o['earned'];
                $wnRateAll[0] += (float) $o['price'];
                $wnRateAll[1] += (float) $o['earned'];
            }
        } catch (\Throwable $e) {
            \Log::warning('channel-profit whatnot orders: ' . $e->getMessage());
        }
        $wnMeasured = $wnRateAll[0] > 0 ? max(0, 1 - $wnRateAll[1] / $wnRateAll[0]) : null;

        // Whatnot shows (stream log imported from Whatnot).
        $streams = [];
        try {
            foreach (WhatnotSeller::streams() as $st) {
                $mm = substr((string) $st['start'], 0, 7);
                $streams[$mm]['n'] = ($streams[$mm]['n'] ?? 0) + 1;
                $streams[$mm]['min'] = ($streams[$mm]['min'] ?? 0) + (int) $st['minutes'];
            }
        } catch (\Throwable $e) {
            \Log::warning('channel-profit streams: ' . $e->getMessage());
        }

        $rows = [];
        $storeRev = [];
        foreach ($raw as $r) {
            if (in_array($r->b, ['pico', 'hollywood'], true)) $storeRev[$r->m][$r->b] = (float) $r->revenue;
        }
        foreach ($raw as $r) {
            $rev = (float) $r->revenue;
            $revKnown = (float) $r->rev_known;
            $cogsKnown = (float) $r->cogs_known;
            $revUnknown = max(0, $rev - $revKnown);
            if (strpos($r->b, 'void') === 0) continue;
            if ($r->b === 'discogs' && $discogsRatio !== null) {
                $ratio = $discogsRatio;
            } elseif (isset($r->ratio) && $r->ratio !== null) {
                $ratio = $r->ratio;
            } else {
                $ratio = $revKnown > 0 ? $cogsKnown / $revKnown : 0;
            }
            $cogsEst = $revUnknown * $ratio;
            $cogs = $cogsKnown + $cogsEst;
            $gp = $rev - $cogs;
            $orders = (int) $r->orders;

            $fees = 0.0; $feesEst = false; $feeNote = '';
            if ($r->b === 'pico' || $r->b === 'hollywood') {
                // Clover fees are mostly booked to one location, so split the
                // month's total between the stores by revenue.
                $cloverTotal = array_sum($clover[$r->m] ?? []);
                $tot = array_sum($storeRev[$r->m] ?? []);
                $fees = $tot > 0 ? $cloverTotal * $rev / $tot : 0;
                $feeNote = 'Clover fees (booked), split by store revenue';
            } elseif ($r->b === 'whatnot') {
                if (!empty($wnFees[$r->m])) {
                    $fees = $wnFees[$r->m]; $feeNote = 'Whatnot fees (booked)';
                } elseif (!empty($wnRate[$r->m][0])) {
                    $fees = $rev * max(0, 1 - $wnRate[$r->m][1] / $wnRate[$r->m][0]); $feesEst = true; $feeNote = "rate from that month's Whatnot payout report";
                } elseif ($wnMeasured !== null) {
                    $fees = $rev * $wnMeasured; $feesEst = true; $feeNote = 'rate from Whatnot payout report (' . round($wnMeasured * 100, 1) . '%)';
                } else {
                    $fees = $rev * self::WHATNOT_FEE_PCT + $orders * self::WHATNOT_FEE_FIXED; $feesEst = true; $feeNote = '8% + 2.9% + 30c standard';
                }
            } elseif ($r->b === 'discogs') {
                $fees = $rev * (self::DISCOGS_FEE_PCT + self::CARD_FEE_PCT) + $orders * self::CARD_FEE_FIXED; $feesEst = true; $feeNote = '9% Discogs + 2.9% + 30c payments';
            } elseif ($r->b === 'web') {
                $fees = $rev * self::CARD_FEE_PCT + $orders * self::CARD_FEE_FIXED; $feesEst = true; $feeNote = '2.9% + 30c card';
            }
            $hostPay = $r->b === 'whatnot' ? (float) ($host[$r->m] ?? 0) : 0.0;

            $rows[$r->m][$r->b] = [
                'revenue'   => $rev,
                'orders'    => $orders,
                'units'     => (float) $r->units,
                'avg_order' => $orders > 0 ? $rev / $orders : 0,
                'cogs'      => $cogs,
                'cogs_est'  => $cogsEst,
                'coverage'  => $rev > 0 ? 100 * $revKnown / $rev : 100,
                'gp'        => $gp,
                'margin'    => $rev > 0 ? 100 * $gp / $rev : 0,
                'fees'      => $fees,
                'fees_est'  => $feesEst,
                'fee_note'  => $feeNote,
                'host_pay'  => $hostPay,
                'net'       => $gp - $fees - $hostPay,
                'from_orders' => !empty($r->from_orders),
            ];
        }

        // Whatnot per-show numbers (only months with a stream log).
        $whatnot = [];
        foreach ($months as $m) {
            $r = $rows[$m]['whatnot'] ?? null;
            $s = $streams[$m] ?? null;
            $whatnot[$m] = [
                'shows'          => $s['n'] ?? null,
                'hours'          => $s ? round($s['min'] / 60, 1) : null,
                'rev_per_show'   => ($r && $s && $s['n']) ? $r['revenue'] / $s['n'] : null,
                'rev_per_hour'   => ($r && $s && $s['min']) ? $r['revenue'] / ($s['min'] / 60) : null,
                'net_per_hour'   => ($r && $s && $s['min']) ? $r['net'] / ($s['min'] / 60) : null,
            ];
        }

        // Channel totals for the window and the last 3 full months.
        $sum = function ($ms) use ($rows) {
            $t = [];
            foreach ($ms as $m) {
                foreach ($rows[$m] ?? [] as $ch => $r) {
                    foreach (['revenue', 'orders', 'units', 'cogs', 'cogs_est', 'gp', 'fees', 'host_pay', 'net'] as $k) {
                        $t[$ch][$k] = ($t[$ch][$k] ?? 0) + $r[$k];
                    }
                    $t[$ch]['fees_est'] = ($t[$ch]['fees_est'] ?? false) || $r['fees_est'];
                }
            }
            foreach ($t as $ch => &$x) {
                $x['margin'] = $x['revenue'] > 0 ? 100 * $x['gp'] / $x['revenue'] : 0;
                $x['avg_order'] = $x['orders'] > 0 ? $x['revenue'] / $x['orders'] : 0;
            }
            return $t;
        };
        $current = Carbon::now($tz)->format('Y-m');
        $full = array_values(array_filter($months, function ($m) use ($current) { return $m !== $current; }));
        $last3 = ($fromMonth || $toMonth) ? $full : array_slice($full, -3);
        if (!$last3) $last3 = $months;

        return [
            'months'          => $months,
            'current_month'   => $current,
            'rows'            => $rows,
            'whatnot'         => $whatnot,
            'total_all'       => $sum($months),
            'total_last3'     => $sum($last3),
            'last3'           => $last3,
            'filtered'        => (bool) ($fromMonth || $toMonth),
            'discogs_ratio'   => $discogsRatio,
            'order_records'   => $orderRec,
            'erp_booked'      => $erpBooked,
            'wn_fee_rate'     => $wnMeasured,
            'stream_months'   => array_keys($streams),
            'generated_at'    => now()->toDateTimeString(),
        ];
    }

    /** Good / needs attention as [headline, detail] pairs (good first, Sarah 12/16/26). */
    public static function insights(array $d, ?array $stats): array
    {
        $good = []; $bad = [];
        $mon = function ($m) { return Carbon::parse($m . '-01')->format('M'); };
        $usd = function ($v) { return '$' . number_format(round($v)); };
        $t3 = $d['total_last3'] ?? [];
        $l3 = $d['last3'] ?? [];
        $range = $l3 ? $mon($l3[0]) . '-' . $mon(end($l3)) : '';
        $nets = [];
        foreach (['hollywood', 'pico', 'web', 'discogs', 'whatnot'] as $c) if (isset($t3[$c])) $nets[$c] = $t3[$c]['net'];
        if ($nets && min($nets) > 0) $good[] = ['Every channel made money', $range . ', after fees.'];
        if (isset($t3['pico'], $t3['hollywood']) && $t3['pico']['margin'] > $t3['hollywood']['margin']) $good[] = ['Pico has the best margin', round($t3['pico']['margin']) . '% gross margin vs Hollywood ' . round($t3['hollywood']['margin']) . '%.'];

        if ($stats) {
            $full = array_values(array_filter($d['months'], function ($m) use ($d) { return $m !== $d['current_month']; }));
            $last = end($full); $prev = prev($full);
            $cur = $d['current_month'];
            $days = function ($r) { return !empty($r['ship_h_n']) ? $r['ship_h_sum'] / $r['ship_h_n'] / 24 : null; };
            $rate = function ($r) { return $r && $r['orders'] > 0 ? 100 * $r['cancelled_orders'] / $r['orders'] : null; };
            $dc = $stats['discogs'][$last] ?? null; $dp = $stats['discogs'][$prev] ?? null;
            $wc = $stats['web'][$cur] ?? null; $wl = $stats['web'][$last] ?? null;
            $trend = [];
            foreach ($d['months'] as $m) { $r = $stats['web'][$m] ?? null; if ($r && ($r['ship_h_n'] ?? 0) >= 2) $trend[$m] = $days($r); }
            if (count($trend) >= 3 && end($trend) < reset($trend)) {
                $s = []; foreach ($trend as $m => $v) $s[] = $mon($m) . ' ' . number_format($v, 1);
                $good[] = ['Website ships much faster', 'Days to ship: ' . implode(', ', $s) . '.'];
            }
            if ($dc && $days($dc) !== null && $days($dc) <= 3) $good[] = ['Discogs ships fast', number_format($days($dc), 1) . ' days on average in ' . $mon($last) . ', ' . round(100 * $dc['ship_2d'] / max(1, $dc['ship_h_n'])) . '% within 2 days.'];
            if ($wc && $wl && $wc['orders'] >= 10 && $rate($wc) < $rate($wl) / 2) $good[] = ['Website cancellations way down', round($rate($wc)) . '% in ' . $mon($cur) . ' so far (' . $wc['cancelled_orders'] . ' of ' . $wc['orders'] . ') vs ' . round($rate($wl)) . '% in ' . $mon($last) . '.'];
            if ($dc && $dp && $rate($dc) < $rate($dp)) $good[] = ['Discogs cancellations down', round($rate($dp)) . '% in ' . $mon($prev) . ' to ' . round($rate($dc)) . '% in ' . $mon($last) . '.'];

            if ($wl && $rate($wl) >= 20) $bad[] = ['Website cancelled ' . round($rate($wl)) . '% of ' . $mon($last) . ' orders', $wl['cancelled_orders'] . ' of ' . $wl['orders'] . ' orders (' . $usd($wl['cancelled_amt']) . '), plus ' . $usd($wl['refunded_amt']) . ' refunded.'];
            if ($dc && $rate($dc) >= 8) $bad[] = ['Discogs cancels ' . round($rate($dc)) . '% of orders', $dc['cancelled_orders'] . ' orders in ' . $mon($last) . ' (' . $usd($dc['cancelled_amt']) . ').'];
            $wo = []; foreach ($full as $m) if (isset($stats['web'][$m])) $wo[$m] = $stats['web'][$m]['orders'];
            if (count($wo) >= 3) { $a = array_slice($wo, -3, 1, true); $fa = reset($a); $fl = end($wo); if ($fl < $fa) $bad[] = ['Website orders slipping', $fa . ' in ' . $mon(key($a)) . ', ' . $fl . ' in ' . $mon($last) . '.']; }
        }
        if (isset($t3['discogs']) && $t3['discogs']['revenue'] > 0 && $t3['discogs']['cogs'] / $t3['discogs']['revenue'] < 0.15) $bad[] = ['Discogs profit is overstated', 'Warehouse records have no cost in the ERP, so cost is estimated at ' . round(100 * $t3['discogs']['cogs'] / $t3['discogs']['revenue']) . '% of sales.'];
        return ['good' => $good, 'bad' => $bad];
    }
}
