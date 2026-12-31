<?php

namespace App\Http\Controllers;

use App\BusinessLocation;

use App\Charts\CommonChart;
use App\Currency;
use App\Transaction;
use App\Services\GamificationService;
use App\Utils\BusinessUtil;

use App\Utils\ModuleUtil;
use App\Utils\TransactionUtil;
use App\VariationLocationDetails;
use Datatables;
use DB;
use Illuminate\Http\Request;
use App\Utils\Util;
use App\Utils\RestaurantUtil;
use App\User;
use Illuminate\Notifications\DatabaseNotification;
use App\Media;

class HomeController extends Controller
{
    /**
     * All Utils instance.
     *
     */
    protected $businessUtil;
    protected $transactionUtil;
    protected $moduleUtil;
    protected $commonUtil;
    protected $restUtil;

    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct(
        BusinessUtil $businessUtil,
        TransactionUtil $transactionUtil,
        ModuleUtil $moduleUtil,
        Util $commonUtil,
        RestaurantUtil $restUtil
    ) {
        $this->businessUtil = $businessUtil;
        $this->transactionUtil = $transactionUtil;
        $this->moduleUtil = $moduleUtil;
        $this->commonUtil = $commonUtil;
        $this->restUtil = $restUtil;
    }

    /**
     * Show the application dashboard.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        $business_id = request()->session()->get('user.business_id');

        $is_admin = $this->businessUtil->is_admin(auth()->user());

        if (!auth()->user()->can('dashboard.data')) {
            return view('home.index');
        }

        $fy = $this->businessUtil->getCurrentFinancialYear($business_id);

        $currency = Currency::where('id', request()->session()->get('business.currency_id'))->first();
        //ensure start date starts from at least 30 days before to get sells last 30 days
        $least_30_days = \Carbon::parse($fy['start'])->subDays(30)->format('Y-m-d');

        //get all sells
        // Cached briefly: this whole-year scan is ~1s and identical for every
        // employee, and /home was timing out (502) from re-running it per visit.
        $sells_this_fy = $this->homeCache("home:sells_fy:{$business_id}:{$least_30_days}:" . date('Y-m-d'), 1800, function () use ($business_id, $least_30_days, $fy) {
            return $this->transactionUtil->getSellsCurrentFy($business_id, $least_30_days, $fy['end']);
        });
        
        $all_locations = BusinessLocation::forDropdown($business_id)->toArray();

        //Chart for sells last 30 days
        $labels = [];
        $all_sell_values = [];
        $dates = [];
        for ($i = 29; $i >= 0; $i--) {
            $date = \Carbon::now()->subDays($i)->format('Y-m-d');
            $dates[] = $date;

            $labels[] = date('j M Y', strtotime($date));

            $total_sell_on_date = $sells_this_fy->where('date', $date)->sum('total_sells');

            if (!empty($total_sell_on_date)) {
                $all_sell_values[] = (float) $total_sell_on_date;
            } else {
                $all_sell_values[] = 0;
            }
        }

        //Group sells by location
        $location_sells = [];
        foreach ($all_locations as $loc_id => $loc_name) {
            $values = [];
            foreach ($dates as $date) {
                $total_sell_on_date_location = $sells_this_fy->where('date', $date)->where('location_id', $loc_id)->sum('total_sells');
                
                if (!empty($total_sell_on_date_location)) {
                    $values[] = (float) $total_sell_on_date_location;
                } else {
                    $values[] = 0;
                }
            }
            $location_sells[$loc_id]['loc_label'] = $loc_name;
            $location_sells[$loc_id]['values'] = $values;
        }

        $sells_chart_1 = new CommonChart;

        $sells_chart_1->labels($labels)
                        ->options($this->__chartOptions(__(
                            'home.total_sells',
                            ['currency' => $currency->code]
                            )));

        if (!empty($location_sells)) {
            foreach ($location_sells as $location_sell) {
                $sells_chart_1->dataset($location_sell['loc_label'], 'line', $location_sell['values']);
            }
        }

        if (count($all_locations) > 1) {
            $sells_chart_1->dataset(__('report.all_locations'), 'line', $all_sell_values);
        }

        $labels = [];
        $values = [];
        $date = strtotime($fy['start']);
        $last   = date('m-Y', strtotime($fy['end']));
        $fy_months = [];
        do {
            $month_year = date('m-Y', $date);
            $fy_months[] = $month_year;

            $labels[] = \Carbon::createFromFormat('m-Y', $month_year)
                            ->format('M-Y');
            $date = strtotime('+1 month', $date);

            $total_sell_in_month_year = $sells_this_fy->where('yearmonth', $month_year)->sum('total_sells');

            if (!empty($total_sell_in_month_year)) {
                $values[] = (float) $total_sell_in_month_year;
            } else {
                $values[] = 0;
            }
        } while ($month_year != $last);

        $fy_sells_by_location_data = [];

        foreach ($all_locations as $loc_id => $loc_name) {
            $values_data = [];
            foreach ($fy_months as $month) {
                $total_sell_in_month_year_location = $sells_this_fy->where('yearmonth', $month)->where('location_id', $loc_id)->sum('total_sells');
                
                if (!empty($total_sell_in_month_year_location)) {
                    $values_data[] = (float) $total_sell_in_month_year_location;
                } else {
                    $values_data[] = 0;
                }
            }
            $fy_sells_by_location_data[$loc_id]['loc_label'] = $loc_name;
            $fy_sells_by_location_data[$loc_id]['values'] = $values_data;
        }

        $sells_chart_2 = new CommonChart;
        $sells_chart_2->labels($labels)
                    ->options($this->__chartOptions(__(
                        'home.total_sells',
                        ['currency' => $currency->code]
                            )));
        if (!empty($fy_sells_by_location_data)) {
            foreach ($fy_sells_by_location_data as $location_sell) {
                $sells_chart_2->dataset($location_sell['loc_label'], 'line', $location_sell['values']);
            }
        }
        if (count($all_locations) > 1) {
            $sells_chart_2->dataset(__('report.all_locations'), 'line', $values);
        }

        //Get Dashboard widgets from module
        $module_widgets = $this->moduleUtil->getModuleData('dashboard_widget');

        $widgets = [];

        foreach ($module_widgets as $widget_array) {
            if (!empty($widget_array['position'])) {
                $widgets[$widget_array['position']][] = $widget_array['widget'];
            }
        }

        $common_settings = !empty(session('business.common_settings')) ? session('business.common_settings') : [];

        // ==========================================================
        // Nivessa employee dashboard cards
        // ==========================================================
        $since_30 = \Carbon::now()->subDays(30)->toDateTimeString();
        $since_7  = \Carbon::now()->subDays(7)->toDateTimeString();

        // Top categories per store (last 30 days, by revenue). Split by
        // genre (sub_category) × condition/format (category) so rows read like
        // "Rock · Sealed Vinyl" and "Rock · Used Vinyl" rather than just "Sealed Vinyl".
        $top_categories_by_location = [];
        $cat_rows = \DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 'tsl.transaction_id', '=', 't.id')
            ->join('products as p', 'tsl.product_id', '=', 'p.id')
            ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
            ->leftJoin('categories as sc', 'p.sub_category_id', '=', 'sc.id')
            ->leftJoin('business_locations as bl', 't.location_id', '=', 'bl.id')
            ->where('t.business_id', $business_id)
            ->where('t.type', 'sell')
            ->where('t.status', 'final')
            ->whereNull('t.import_source')
            ->where('t.transaction_date', '>=', $since_30)
            ->selectRaw("t.location_id, bl.name as location_name,
                COALESCE(c.name, '(uncategorized)') as category,
                COALESCE(sc.name, '') as genre,
                SUM(tsl.quantity) as qty,
                SUM(tsl.quantity * tsl.unit_price_inc_tax) as revenue")
            ->groupBy('t.location_id', 'bl.name', 'c.name', 'sc.name')
            ->orderByDesc('revenue')
            ->get();
        foreach ($cat_rows as $r) {
            $loc = $r->location_name ?: 'Unknown';
            // Build a display label combining genre + category
            $r->category = $r->genre !== ''
                ? $r->genre . ' · ' . $r->category
                : $r->category;
            if (!isset($top_categories_by_location[$loc])) {
                $top_categories_by_location[$loc] = [];
            }
            if (count($top_categories_by_location[$loc]) < 8) {
                $top_categories_by_location[$loc][] = $r;
            }
        }

        // What's selling — by format (LP, CD, cassette, DVD, magazine, etc.) last 30 days
        $top_formats = \DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 'tsl.transaction_id', '=', 't.id')
            ->join('products as p', 'tsl.product_id', '=', 'p.id')
            ->where('t.business_id', $business_id)
            ->where('t.type', 'sell')
            ->where('t.status', 'final')
            ->whereNull('t.import_source')
            ->where('t.transaction_date', '>=', $since_30)
            ->whereNotNull('p.format')
            ->where('p.format', '!=', '')
            ->selectRaw("p.format,
                SUM(tsl.quantity) as qty,
                SUM(tsl.quantity * tsl.unit_price_inc_tax) as revenue")
            ->groupBy('p.format')
            ->orderByDesc('revenue')
            ->limit(10)
            ->get();

        // Collections bought / what we bought — recent purchase transactions
        $recent_purchases = \DB::table('transactions as t')
            ->leftJoin('contacts as c', 't.contact_id', '=', 'c.id')
            ->leftJoin('business_locations as bl', 't.location_id', '=', 'bl.id')
            ->leftJoin('users as u', 't.created_by', '=', 'u.id')
            ->where('t.business_id', $business_id)
            ->whereIn('t.type', ['purchase', 'opening_stock', 'purchase_transfer'])
            ->where('t.transaction_date', '>=', $since_30)
            ->selectRaw("t.id, t.ref_no, t.transaction_date, t.final_total, t.type,
                bl.name as location_name,
                COALESCE(CONCAT(c.first_name, ' ', COALESCE(c.last_name, '')), c.name, c.supplier_business_name, '(unknown)') as supplier,
                CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) as employee")
            ->orderByDesc('t.transaction_date')
            ->limit(10)
            ->get();

        // Last 15 items sold
        $last_sold_items = \DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 'tsl.transaction_id', '=', 't.id')
            ->join('products as p', 'tsl.product_id', '=', 'p.id')
            ->leftJoin('business_locations as bl', 't.location_id', '=', 'bl.id')
            ->leftJoin('users as u', 't.created_by', '=', 'u.id')
            ->where('t.business_id', $business_id)
            ->where('t.type', 'sell')
            ->where('t.status', 'final')
            ->whereNull('t.import_source')
            ->selectRaw("t.transaction_date, t.invoice_no,
                p.name, p.artist, p.format,
                tsl.quantity, tsl.unit_price_inc_tax,
                bl.name as location_name,
                CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) as employee")
            ->orderByDesc('t.transaction_date')
            ->limit(15)
            ->get();

        // Rewards / customer accounts created today (per creator / employee).
        // NOTE: contacts table has no location_id column, so grouping is
        // per-employee (created_by). True per-store attribution would need a
        // schema change to track which store a customer was created at.
        $today_start = \Carbon::today()->toDateTimeString();
        $today_end = \Carbon::today()->endOfDay()->toDateTimeString();
        // Exclude contacts created by imports (store-credit xlsx, etc.) — they
        // shouldn't count toward today's in-store rewards-signup goal.
        $rewards_today = \DB::table('contacts as c')
            ->leftJoin('users as u', 'c.created_by', '=', 'u.id')
            ->where('c.business_id', $business_id)
            ->whereIn('c.type', ['customer', 'both'])
            ->whereNull('c.import_source')
            ->whereBetween('c.created_at', [$today_start, $today_end])
            ->selectRaw("c.created_by,
                CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) as employee,
                COUNT(*) as cnt")
            ->groupBy('c.created_by', 'u.first_name', 'u.last_name')
            ->orderByDesc('cnt')
            ->get();
        $rewards_today_total = (int) $rewards_today->sum('cnt');

        // ---- Personal productivity for the logged-in user (today) ----
        $me_id = auth()->user()->id;
        $my_priced_today = (int) \DB::table('products')
            ->where('business_id', $business_id)
            ->where('created_by', $me_id)
            ->whereBetween('created_at', [$today_start, $today_end])
            ->count();

        $my_pos_items_today = (int) \DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 'tsl.transaction_id', '=', 't.id')
            ->where('t.business_id', $business_id)
            ->where('t.type', 'sell')
            ->whereNull('t.import_source')
            ->where('t.created_by', $me_id)
            ->whereBetween('t.transaction_date', [$today_start, $today_end])
            ->count();

        $my_pos_tx_today = (int) \DB::table('transactions')
            ->where('business_id', $business_id)
            ->where('type', 'sell')
            ->where('status', 'final')
            ->whereNull('import_source')
            ->where('created_by', $me_id)
            ->whereBetween('transaction_date', [$today_start, $today_end])
            ->count();

        // ---- Earnings widget (2% of USED items sold from products I barcoded) ----
        // Sarah, 2026-05-15: each employee earns 2% of the sale value of items
        // they personally barcoded/priced. USED only — sealed vinyl / sealed CD /
        // sealed cassette / new equipment categories are excluded. Counts forward
        // from rollout (2026-05-15) so we don't backfill commission on legacy
        // inventory.
        $earnings_rollout = '2026-05-15 00:00:00';
        $earnings_two_weeks_start = \Carbon::today()->subDays(13)->toDateTimeString();

        // Category names that DO NOT count toward earnings. Anything else is
        // treated as "used" (Used Vinyl/CD/Cassettes, 7"/45, 8 track, VHS,
        // DVD/Blu Ray, Laser Disc, Movies, Magazines, Books & Magazines, etc.).
        $excludedCategoryPatterns = ['%sealed%', '%new vinyl%', '%new cd%', '%new cassette%'];
        $excludedCategoryNames = [
            'audio gear', 'record players', 'record player',
            'trading cards', 'apparel', 'clothing', 'video games',
            'gift items', 'toys', 'accessories & novelties',
            'acessories & novelties', 'pictures & posters',
        ];

        $earningsQueryFor = function ($from, $to) use (
            $business_id, $me_id, $earnings_rollout,
            $excludedCategoryPatterns, $excludedCategoryNames
        ) {
            return (float) \DB::table('transaction_sell_lines as tsl')
                ->join('transactions as t', 'tsl.transaction_id', '=', 't.id')
                ->join('products as p', 'tsl.product_id', '=', 'p.id')
                ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
                ->leftJoin('categories as sc', 'p.sub_category_id', '=', 'sc.id')
                ->where('t.business_id', $business_id)
                ->where('t.type', 'sell')
                ->where('t.status', 'final')
                ->whereNull('t.import_source')
                ->whereBetween('t.transaction_date', [$from, $to])
                ->where('p.created_by', $me_id)
                ->where('p.created_at', '>=', $earnings_rollout)
                ->where(function ($q) use ($excludedCategoryPatterns, $excludedCategoryNames) {
                    foreach ($excludedCategoryPatterns as $pat) {
                        $q->where(\DB::raw('LOWER(c.name)'), 'NOT LIKE', $pat)
                          ->where(\DB::raw('LOWER(COALESCE(sc.name, \'\'))'), 'NOT LIKE', $pat);
                    }
                    $q->whereNotIn(\DB::raw('LOWER(TRIM(c.name))'), $excludedCategoryNames)
                      ->whereNotIn(\DB::raw('LOWER(TRIM(COALESCE(sc.name, \'\')))'), $excludedCategoryNames);
                })
                ->sum(\DB::raw('tsl.quantity * tsl.unit_price_inc_tax * ' . \App\Support\PayRates::listingSql()));
        };

        $my_earnings_today = round($earningsQueryFor($today_start, $today_end), 2);
        $my_earnings_2wk = round($earningsQueryFor($earnings_two_weeks_start, $today_end), 2);

        // ---- Sales portion of commission: the sales-goal bonus ----
        // 2% (4% on the peak-hour share) of what each person rings over their
        // day's hour-based target, live since 2026-06-15. Pulled from the same
        // engine as /my-earnings so the home widget reconciles with it. One
        // per-day pass covers both "today" and the 2-week total; the window is
        // clamped to the live date since no bonus accrues before it.
        $sales_bonus_live_date = '2026-06-15 00:00:00';
        $bonus_window_start = max($earnings_two_weeks_start, $sales_bonus_live_date);
        $today_key = \Carbon::today()->format('Y-m-d');
        $my_sales_bonus_today = 0.0;
        $my_sales_bonus_2wk = 0.0;
        $sales_bonus_live = \Carbon::now()->gte(\Carbon::parse($sales_bonus_live_date));
        try {
            $de = app(\App\Http\Controllers\ReportController::class)
                ->buildDailyEarnings($business_id, $bonus_window_start, $today_end, $me_id);
            $sales_bonus_live = (bool) ($de['live'] ?? $sales_bonus_live);
            foreach ($de['days'] as $date => $list) {
                foreach ($list as $r) {
                    if ((int) $r['user_id'] !== (int) $me_id) { continue; }
                    $my_sales_bonus_2wk += $r['sales_bonus'];
                    if ($date === $today_key) { $my_sales_bonus_today += $r['sales_bonus']; }
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('home earnings sales bonus failed: ' . $e->getMessage());
        }
        $my_sales_bonus_today = round($my_sales_bonus_today, 2);
        $my_sales_bonus_2wk = round($my_sales_bonus_2wk, 2);

        // Count of USED products this user barcoded in the same window. Same
        // category exclusions as the earnings query — so the count is the
        // actual eligible workload that's driving the dollar number.
        $usedBarcodedQueryFor = function ($from, $to) use (
            $business_id, $me_id, $earnings_rollout,
            $excludedCategoryPatterns, $excludedCategoryNames
        ) {
            return (int) \DB::table('products as p')
                ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
                ->leftJoin('categories as sc', 'p.sub_category_id', '=', 'sc.id')
                ->where('p.business_id', $business_id)
                ->where('p.created_by', $me_id)
                ->where('p.created_at', '>=', $earnings_rollout)
                ->whereBetween('p.created_at', [$from, $to])
                ->where(function ($q) use ($excludedCategoryPatterns, $excludedCategoryNames) {
                    foreach ($excludedCategoryPatterns as $pat) {
                        $q->where(\DB::raw('LOWER(c.name)'), 'NOT LIKE', $pat)
                          ->where(\DB::raw('LOWER(COALESCE(sc.name, \'\'))'), 'NOT LIKE', $pat);
                    }
                    $q->whereNotIn(\DB::raw('LOWER(TRIM(c.name))'), $excludedCategoryNames)
                      ->whereNotIn(\DB::raw('LOWER(TRIM(COALESCE(sc.name, \'\')))'), $excludedCategoryNames);
                })
                ->count('p.id');
        };

        $my_used_barcoded_today = $usedBarcodedQueryFor($today_start, $today_end);
        $my_used_barcoded_2wk = $usedBarcodedQueryFor($earnings_two_weeks_start, $today_end);

        // Program-to-date leaderboard — used items each employee has barcoded
        // SINCE rollout (2026-05-15) and the commission they've earned on those
        // that sold. Eligibility starts today: every column on this table is
        // gated by p.created_at >= rollout so "items barcoded" and "items sold"
        // refer to the same set of products. OWNER-ONLY (Jon).
        $last_month_label = 'since ' . \Carbon::parse($earnings_rollout)->format('M j');
        $used_barcoded_last_month = collect();

        if (auth()->user()->first_name === 'Jon') {
        $barcoded_since_rollout = \DB::table('products as p')
            ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
            ->leftJoin('categories as sc', 'p.sub_category_id', '=', 'sc.id')
            ->leftJoin('users as u', 'p.created_by', '=', 'u.id')
            ->where('p.business_id', $business_id)
            ->whereNotNull('p.created_by')
            ->where('p.created_at', '>=', $earnings_rollout)
            ->where(function ($q) use ($excludedCategoryPatterns, $excludedCategoryNames) {
                foreach ($excludedCategoryPatterns as $pat) {
                    $q->where(\DB::raw('LOWER(c.name)'), 'NOT LIKE', $pat)
                      ->where(\DB::raw('LOWER(COALESCE(sc.name, \'\'))'), 'NOT LIKE', $pat);
                }
                $q->whereNotIn(\DB::raw('LOWER(TRIM(c.name))'), $excludedCategoryNames)
                  ->whereNotIn(\DB::raw('LOWER(TRIM(COALESCE(sc.name, \'\')))'), $excludedCategoryNames);
            })
            ->selectRaw("p.created_by,
                CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) as employee,
                COUNT(*) as cnt")
            ->groupBy('p.created_by', 'u.first_name', 'u.last_name')
            ->get();

        // Sales of those rollout-barcoded products that have closed since
        // rollout. Same rollout gate on p.created_at, plus the transaction
        // must be a finalized sell.
        $sales_since_rollout = \DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 'tsl.transaction_id', '=', 't.id')
            ->join('products as p', 'tsl.product_id', '=', 'p.id')
            ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
            ->leftJoin('categories as sc', 'p.sub_category_id', '=', 'sc.id')
            ->where('t.business_id', $business_id)
            ->where('t.type', 'sell')
            ->where('t.status', 'final')
            ->whereNull('t.import_source')
            ->where('t.transaction_date', '>=', $earnings_rollout)
            ->whereNotNull('p.created_by')
            ->where('p.created_at', '>=', $earnings_rollout)
            ->where(function ($q) use ($excludedCategoryPatterns, $excludedCategoryNames) {
                foreach ($excludedCategoryPatterns as $pat) {
                    $q->where(\DB::raw('LOWER(c.name)'), 'NOT LIKE', $pat)
                      ->where(\DB::raw('LOWER(COALESCE(sc.name, \'\'))'), 'NOT LIKE', $pat);
                }
                $q->whereNotIn(\DB::raw('LOWER(TRIM(c.name))'), $excludedCategoryNames)
                  ->whereNotIn(\DB::raw('LOWER(TRIM(COALESCE(sc.name, \'\')))'), $excludedCategoryNames);
            })
            ->selectRaw("p.created_by,
                SUM(tsl.quantity * tsl.unit_price_inc_tax) as gross,
                SUM(tsl.quantity * tsl.unit_price_inc_tax * " . \App\Support\PayRates::listingSql() . ") as commission,
                SUM(tsl.quantity) as items_sold")
            ->groupBy('p.created_by')
            ->get()
            ->keyBy('created_by');

        $used_barcoded_last_month = $barcoded_since_rollout->map(function ($row) use ($sales_since_rollout) {
            $e = $sales_since_rollout->get($row->created_by);
            $row->gross = $e ? (float) $e->gross : 0.0;
            $row->items_sold = $e ? (int) $e->items_sold : 0;
            $row->earnings = round($e ? (float) $e->commission : 0.0, 2);
            return $row;
        })->sortByDesc('earnings')->sortByDesc('cnt')->values();
        }

        // ---- YoY + MoM progress stats (business-wide) ----
        $now = \Carbon::now();
        $mtd_start = $now->copy()->startOfMonth()->toDateString();
        $mtd_end = $now->copy()->toDateString();
        $last_month_same_start = $now->copy()->subMonthNoOverflow()->startOfMonth()->toDateString();
        $last_month_same_end = $now->copy()->subMonthNoOverflow()->toDateString();
        $ytd_start = $now->copy()->startOfYear()->toDateString();
        $last_year_same_start = $now->copy()->subYear()->startOfYear()->toDateString();
        $last_year_same_end = $now->copy()->subYear()->toDateString();

        // Resolve Hollywood / Pico location IDs so the All-Stores MTD/YTD cards
        // can toggle between combined, Hollywood-only, and Pico-only views
        // (Sarah 2026-04-22: wanted to see per-store breakdown).
        $sales_locs = \DB::table('business_locations')
            ->where('business_id', $business_id)->get();
        $sales_findLoc = function ($needle) use ($sales_locs) {
            foreach ($sales_locs as $l) {
                if (stripos($l->name, $needle) !== false) return $l;
            }
            return null;
        };
        $sales_loc_hollywood = $sales_findLoc('hollywood');
        $sales_loc_pico      = $sales_findLoc('pico');

        $sumSells = function ($start, $end, $location_id = null) use ($business_id) {
            $q = \DB::table('transactions')
                ->where('business_id', $business_id)
                ->where('type', 'sell')
                ->where('status', 'final')
                ->whereNull('import_source')
                ->where('transaction_date', '>=', $start . ' 00:00:00')
                ->where('transaction_date', '<=', $end . ' 23:59:59');
            if (!is_null($location_id)) {
                $q->where('location_id', $location_id);
            }
            return (float) $q->sum('final_total');
        };

        $sales_scope_defs = [
            ['key' => 'all',       'label' => 'Hollywood + Pico', 'loc_id' => null],
        ];
        if ($sales_loc_hollywood) {
            $sales_scope_defs[] = ['key' => 'hollywood', 'label' => $sales_loc_hollywood->name, 'loc_id' => $sales_loc_hollywood->id];
        }
        if ($sales_loc_pico) {
            $sales_scope_defs[] = ['key' => 'pico', 'label' => $sales_loc_pico->name, 'loc_id' => $sales_loc_pico->id];
        }

        $sales_scope = $this->homeCache("home:sales_scope:{$business_id}:{$mtd_end}", 900, function () use ($sales_scope_defs, $sumSells, $mtd_start, $mtd_end, $last_month_same_start, $last_month_same_end, $ytd_start, $last_year_same_start, $last_year_same_end) {
        $sales_scope = [];
        foreach ($sales_scope_defs as $def) {
            $mtd = $sumSells($mtd_start, $mtd_end, $def['loc_id']);
            $lm  = $sumSells($last_month_same_start, $last_month_same_end, $def['loc_id']);
            $ytd = $sumSells($ytd_start, $mtd_end, $def['loc_id']);
            $ly  = $sumSells($last_year_same_start, $last_year_same_end, $def['loc_id']);
            $sales_scope[$def['key']] = [
                'label'   => $def['label'],
                'mtd'     => $mtd,
                'lm'      => $lm,
                'ytd'     => $ytd,
                'ly'      => $ly,
                'mom_pct' => $lm > 0 ? (($mtd - $lm) / $lm) * 100 : null,
                'yoy_pct' => $ly > 0 ? (($ytd - $ly) / $ly) * 100 : null,
            ];
        }
        return $sales_scope;
        });
        $sales_scope_keys = array_column($sales_scope_defs, 'key');

        // ---- Personal month-over-month achievement ----
        $my_countSellLines = function ($start, $end) use ($business_id, $me_id) {
            return (int) \DB::table('transaction_sell_lines as tsl')
                ->join('transactions as t', 'tsl.transaction_id', '=', 't.id')
                ->where('t.business_id', $business_id)
                ->where('t.type', 'sell')
                ->whereNull('t.import_source')
                ->where('t.created_by', $me_id)
                ->where('t.transaction_date', '>=', $start . ' 00:00:00')
                ->where('t.transaction_date', '<=', $end . ' 23:59:59')
                ->count();
        };
        $my_countPriced = function ($start, $end) use ($business_id, $me_id) {
            return (int) \DB::table('products')
                ->where('business_id', $business_id)
                ->where('created_by', $me_id)
                ->where('created_at', '>=', $start . ' 00:00:00')
                ->where('created_at', '<=', $end . ' 23:59:59')
                ->count();
        };
        $my_mtd_rung = $my_countSellLines($mtd_start, $mtd_end);
        $my_lm_rung = $my_countSellLines($last_month_same_start, $last_month_same_end);
        $my_mtd_priced = $my_countPriced($mtd_start, $mtd_end);
        $my_lm_priced = $my_countPriced($last_month_same_start, $last_month_same_end);
        $my_rung_pct = $my_lm_rung > 0 ? (($my_mtd_rung - $my_lm_rung) / $my_lm_rung) * 100 : null;
        $my_priced_pct = $my_lm_priced > 0 ? (($my_mtd_priced - $my_lm_priced) / $my_lm_priced) * 100 : null;

        // ==========================================================
        // Top Sellers by Store (genres / artists / records) module
        // Windowed rollup with trend vs previous window. Only the
        // default range is precomputed here for every [store × dim]
        // combo (same pattern as before); switching the range dropdown
        // fetches the other 5 ranges on demand via /home/top-sellers-range
        // (getTopSellersRange() below) — precomputing all 6 up front
        // would 6x the store×dim×curr/prev queries on every home load.
        // ==========================================================
        $ts_ranges = $this->dashboardRangeDefs();
        $ts_default_range = '4w';
        $ts_range_def = collect($ts_ranges)->firstWhere('key', $ts_default_range);
        [$ts_curr_start, $ts_curr_end, $ts_prev_start, $ts_prev_end] = $this->tsWindowFor($ts_range_def);

        // Physical locations were resolved earlier (see $sales_loc_* / $sales_locs
        // above); reuse them here so the ts tabs stay in sync with the MTD/YTD
        // cards.
        $ts_stores = $this->tsStoreDefs($business_id, $sales_locs);

        // Build the rollups for every [store × dimension] at the default range
        $ts_data = $this->homeCache("home:ts_data:{$business_id}:{$ts_default_range}:" . \Carbon::today()->toDateString(), 1800, function () use ($ts_stores, $business_id, $ts_curr_start, $ts_curr_end, $ts_prev_start, $ts_prev_end) {
            $ts_data = [];
            foreach ($ts_stores as $s) {
                foreach (['genres', 'artists', 'records'] as $dim) {
                    $ts_data[$s['key']][$dim] = $this->tsBuildRows($business_id, $s['filter'], $dim, $ts_curr_start, $ts_curr_end, $ts_prev_start, $ts_prev_end);
                }
            }
            return $ts_data;
        });

        // Auto-insight: biggest riser in the first store's genres list
        $ts_insight = null;
        if (!empty($ts_stores) && isset($ts_data[$ts_stores[0]['key']]['genres'])) {
            $first_store_genres = $ts_data[$ts_stores[0]['key']]['genres'];
            $risers = $first_store_genres->filter(function ($r) { return !is_null($r->trend_pct) && $r->trend_pct >= 10; })->sortByDesc('trend_pct')->values();
            if ($risers->count() >= 2) {
                $ts_insight = $risers[0]->label . ' and ' . $risers[1]->label . ' are heating up — good time to face those sections out.';
            } elseif ($risers->count() === 1) {
                $ts_insight = $risers[0]->label . ' is heating up (+' . number_format($risers[0]->trend_pct, 0) . '%) — good time to face it out.';
            }
        }

        // ==========================================================
        // Fastest Selling Genres — turnover speed per genre × category.
        // Only the default view (3 months, both stores, all categories)
        // is rendered here; every other range / custom dates / store /
        // category combo is fetched via getFastestSellingGenres (AJAX).
        // Scope reuses $sales_scope_defs from the MTD/YTD cards.
        // ==========================================================
        $fsg_ranges = $this->fsgRangeDefs();
        $fsg_default_range = '3mo';
        $fsg_scope_defs = array_map(function ($d) {
            return ['key' => $d['key'], 'label' => $d['label']];
        }, $sales_scope_defs);
        $fsg_categories = \App\Category::forDropdown($business_id, 'product');
        $fsg_rows = $this->homeCache("home:fsg_rows:{$business_id}:{$fsg_default_range}:" . \Carbon::today()->toDateString(), 3600, function () use ($business_id, $fsg_ranges, $fsg_default_range) {
            return $this->fsgBuildRows(
                $business_id,
                null,
                $fsg_ranges[$fsg_default_range]['start']->toDateTimeString(),
                \Carbon::now()->endOfDay()->toDateTimeString()
            );
        });

        // ==========================================================
        // Nick-style personal progress dashboard
        // Per-employee $/hr today, vs 30-day avg, 7-day streak, goals
        // ==========================================================
        $now2 = \Carbon::now();
        $tz  = null; // use server tz
        $today_start_p = $now2->copy()->startOfDay();
        $today_end_p   = $now2->copy()->endOfDay();

        // Hours worked in a window for the logged-in user
        $hoursForMe = function ($start, $end) use ($business_id, $me_id) {
            $row = \DB::table('cash_registers')
                ->where('business_id', $business_id)
                ->where('user_id', $me_id)
                ->where('created_at', '<=', $end)
                ->where(function ($q) use ($start) {
                    $q->where('closed_at', '>=', $start)->orWhereNull('closed_at');
                })
                ->selectRaw("COALESCE(SUM(
                    TIMESTAMPDIFF(SECOND, GREATEST(created_at, ?), LEAST(COALESCE(closed_at, NOW()), ?))
                ) / 3600.0, 0) as hrs")
                ->addBinding([$start, $end], 'select')
                ->value('hrs');
            return (float) ($row ?? 0);
        };
        $revForMe = function ($start, $end) use ($business_id, $me_id) {
            return (float) \DB::table('transactions')
                ->where('business_id', $business_id)
                ->where('type', 'sell')
                ->where('status', 'final')
                ->whereNull('import_source')
                ->where(function ($q) { $q->where('is_whatnot', 0)->orWhereNull('is_whatnot'); })
                ->where('created_by', $me_id)
                ->whereBetween('transaction_date', [$start, $end])
                ->sum('final_total');
        };

        // Today
        $my_today_hrs = $hoursForMe($today_start_p->toDateTimeString(), $today_end_p->toDateTimeString());
        $my_today_rev = $revForMe($today_start_p->toDateTimeString(), $today_end_p->toDateTimeString());
        $my_today_rph = $my_today_hrs >= 0.25 ? $my_today_rev / $my_today_hrs : null;

        // Last 30 days (rolling) average $/hr
        $p30_start = $now2->copy()->subDays(29)->startOfDay()->toDateTimeString();
        $p30_end   = $now2->copy()->endOfDay()->toDateTimeString();
        $p30_hrs = $hoursForMe($p30_start, $p30_end);
        $p30_rev = $revForMe($p30_start, $p30_end);
        $my_30d_rph_avg = $p30_hrs >= 0.25 ? $p30_rev / $p30_hrs : null;

        $my_vs_30d_pct = (!is_null($my_today_rph) && !is_null($my_30d_rph_avg) && $my_30d_rph_avg > 0)
            ? (($my_today_rph - $my_30d_rph_avg) / $my_30d_rph_avg) * 100
            : null;

        // 7-day streak — compute $/hr per day for the last 7 days ending today
        $my_7day = [];
        $my_7day_best_rph = 0;
        $my_7day_best_day = null;
        for ($i = 6; $i >= 0; $i--) {
            $d = $now2->copy()->subDays($i);
            $ds = $d->copy()->startOfDay()->toDateTimeString();
            $de = $d->copy()->endOfDay()->toDateTimeString();
            $h  = $hoursForMe($ds, $de);
            $r  = $revForMe($ds, $de);
            $rph = $h >= 0.25 ? $r / $h : null;
            $entry = (object) [
                'day'     => $d->format('D'),
                'date'    => $d->format('Y-m-d'),
                'is_today' => $i === 0,
                'rph'     => $rph,
                'above_avg' => !is_null($rph) && !is_null($my_30d_rph_avg) && $rph > $my_30d_rph_avg,
            ];
            $my_7day[] = $entry;
            if (!is_null($rph) && $rph > $my_7day_best_rph) {
                $my_7day_best_rph = $rph;
                $my_7day_best_day = $d->format('D');
            }
        }
        $my_streak_above = collect($my_7day)->filter(function ($e) { return $e->above_avg; })->count();
        // Normalized bar heights
        $my_7day_max_rph = max(1, collect($my_7day)->max(function ($e) { return $e->rph ?? 0; }));
        foreach ($my_7day as $e) {
            $e->bar_pct = $e->rph ? max(20, min(100, ($e->rph / $my_7day_max_rph) * 100)) : 18;
        }
        $my_beat_gap = !is_null($my_today_rph) ? max(0, $my_7day_best_rph - $my_today_rph) : $my_7day_best_rph;

        // Daily goals (hardcoded for MVP — could become configurable later).
        // Jon 2026-05-07: bumped priced-today from 10 → 75 to match the new
        // shift-panel floor (20/hr × ~4hr shift = 80). The shift panel is the
        // primary signal; this card stays as a day-level reinforcement.
        $goal_priced_today = 75;
        $goal_rewards_today = 3;
        $rewards_me_today = (int) \DB::table('contacts')
            ->where('business_id', $business_id)
            ->whereIn('type', ['customer', 'both'])
            ->whereNull('import_source')
            ->where('created_by', $me_id)
            ->whereBetween('created_at', [$today_start, $today_end])
            ->count();

        // "Nice sales today" — your top 4 line items today
        $my_top_today = \DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 'tsl.transaction_id', '=', 't.id')
            ->join('products as p', 'tsl.product_id', '=', 'p.id')
            ->where('t.business_id', $business_id)
            ->where('t.type', 'sell')
            ->where('t.status', 'final')
            ->whereNull('t.import_source')
            ->where(function ($q) { $q->where('t.is_whatnot', 0)->orWhereNull('t.is_whatnot'); })
            ->where('t.created_by', $me_id)
            ->whereBetween('t.transaction_date', [$today_start, $today_end])
            ->selectRaw("p.artist, p.name, p.format, tsl.unit_price_inc_tax as price")
            ->orderByDesc('tsl.unit_price_inc_tax')
            ->limit(4)
            ->get();
        $my_today_items_total = (int) \DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 'tsl.transaction_id', '=', 't.id')
            ->where('t.business_id', $business_id)
            ->where('t.type', 'sell')
            ->where('t.status', 'final')
            ->whereNull('t.import_source')
            ->where(function ($q) { $q->where('t.is_whatnot', 0)->orWhereNull('t.is_whatnot'); })
            ->where('t.created_by', $me_id)
            ->whereBetween('t.transaction_date', [$today_start, $today_end])
            ->count();

        // Whatnot orders I rang up today — informational, does NOT count toward goal/RPH.
        // Whatnot sales belong to Golden's livestream; cashiers just key the orders in.
        $my_today_whatnot = \DB::table('transactions')
            ->where('business_id', $business_id)
            ->where('type', 'sell')
            ->where('status', 'final')
            ->whereNull('import_source')
            ->where('is_whatnot', 1)
            ->where('created_by', $me_id)
            ->whereBetween('transaction_date', [$today_start, $today_end])
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(final_total), 0) as total')
            ->first();
        $my_today_whatnot_count = (int) ($my_today_whatnot->cnt ?? 0);
        $my_today_whatnot_total = (float) ($my_today_whatnot->total ?? 0);

        // Team goal for my current location today — average same-day-of-week revenue over the last 12 weeks.
        // Prefer the logged-in user's own assigned location so multi-store staff
        // see their store's goal, not whichever location has the lowest id.
        $permitted_loc_ids = auth()->user()->permitted_locations();
        // Sarah 2026-11-16: Andy (both stores) rang Hollywood on 11/13 but the
        // tally showed Pico, the lowest location id. Use the store of the
        // register he is working first (open one, else his latest today).
        $my_default_loc_id = \DB::table('cash_registers')
            ->where('user_id', $me_id)
            ->where(function ($q) use ($today_start) {
                $q->where('status', 'open')->orWhere('created_at', '>=', $today_start);
            })
            ->orderByRaw("status = 'open' DESC")
            ->orderByDesc('created_at')
            ->value('location_id');
        if (!$my_default_loc_id && is_array($permitted_loc_ids) && !empty($permitted_loc_ids)) {
            $my_default_loc_id = \DB::table('business_locations')
                ->where('business_id', $business_id)
                ->whereIn('id', $permitted_loc_ids)
                ->orderBy('id')
                ->value('id');
        }
        if (!$my_default_loc_id) {
            $my_default_loc_id = \DB::table('business_locations')
                ->where('business_id', $business_id)
                ->orderBy('id')
                ->value('id');
        }
        $team_location_name = \DB::table('business_locations')
            ->where('id', $my_default_loc_id)->value('name');
        $team_today_rev = (float) \DB::table('transactions')
            ->where('business_id', $business_id)
            ->where('type', 'sell')
            ->where('status', 'final')
            ->whereNull('import_source')
            ->where(function ($q) { $q->where('is_whatnot', 0)->orWhereNull('is_whatnot'); })
            ->where('location_id', $my_default_loc_id)
            ->whereBetween('transaction_date', [$today_start, $today_end])
            ->sum('final_total');

        // Same day of week (1=Sunday..7=Saturday in MySQL DAYOFWEEK) over the last 12 weeks,
        // excluding today, to set a realistic per-store daily goal.
        $dow_lookback_start = \Carbon::now()->subWeeks(12)->startOfDay()->toDateTimeString();
        $dow_lookback_end   = \Carbon::now()->subDay()->endOfDay()->toDateTimeString();
        $dow_today          = (int) \Carbon::now()->dayOfWeekIso; // 1=Mon..7=Sun
        // Convert ISO (Mon=1..Sun=7) to MySQL DAYOFWEEK (Sun=1..Sat=7)
        $dow_mysql = $dow_today === 7 ? 1 : $dow_today + 1;

        $dow_daily_totals = \DB::table('transactions')
            ->where('business_id', $business_id)
            ->where('type', 'sell')
            ->where('status', 'final')
            ->whereNull('import_source')
            ->where(function ($q) { $q->where('is_whatnot', 0)->orWhereNull('is_whatnot'); })
            ->where('location_id', $my_default_loc_id)
            ->whereBetween('transaction_date', [$dow_lookback_start, $dow_lookback_end])
            ->whereNotIn(\DB::raw('DATE(transaction_date)'), \App\Http\Controllers\ReportController::RSD_NO_BONUS_DATES)
            ->whereRaw('DAYOFWEEK(transaction_date) = ?', [$dow_mysql])
            ->selectRaw('DATE(transaction_date) as d, SUM(final_total) as rev')
            ->groupBy('d')
            ->pluck('rev')
            ->map(fn($v) => (float) $v)
            ->filter(fn($v) => $v > 0) // ignore closed days
            ->values();

        if ($dow_daily_totals->count() > 0) {
            $avg = $dow_daily_totals->avg();
            // Round to nearest $100 for a clean display
            $team_goal = max(100, (int) (round($avg / 100) * 100));
        } else {
            $team_goal = 5000; // fallback for stores with no history on this DOW
        }

        // Pace: compare today's rev to where same-DOW history says we "should" be by now,
        // so the progress bar isn't measured against a 10-hour goal with 5 hours left.
        $hourly_rev = \DB::table('transactions')
            ->where('business_id', $business_id)
            ->where('type', 'sell')
            ->where('status', 'final')
            ->whereNull('import_source')
            ->where(function ($q) { $q->where('is_whatnot', 0)->orWhereNull('is_whatnot'); })
            ->where('location_id', $my_default_loc_id)
            ->whereBetween('transaction_date', [$dow_lookback_start, $dow_lookback_end])
            ->whereNotIn(\DB::raw('DATE(transaction_date)'), \App\Http\Controllers\ReportController::RSD_NO_BONUS_DATES)
            ->whereRaw('DAYOFWEEK(transaction_date) = ?', [$dow_mysql])
            ->selectRaw('HOUR(transaction_date) as h, SUM(final_total) as rev')
            ->groupBy('h')
            ->pluck('rev', 'h')
            ->toArray();

        $hourly_total = array_sum($hourly_rev);
        $now = \Carbon::now();
        if ($hourly_total > 0) {
            $cum = 0.0;
            for ($h = 0; $h < $now->hour; $h++) {
                $cum += (float) ($hourly_rev[$h] ?? 0);
            }
            // Partial credit for the current hour based on minutes elapsed
            $cum += (float) ($hourly_rev[$now->hour] ?? 0) * ($now->minute / 60.0);
            $pace_fraction = min(1.0, $cum / $hourly_total);
        } else {
            // No hourly history → fall back to linear fraction of the day
            $pace_fraction = ($now->hour + $now->minute / 60.0) / 24.0;
        }

        $team_goal_so_far = (int) round($team_goal * $pace_fraction);
        // % against pace-so-far (uncapped so overachievement shows), with a separate capped bar width
        $team_pct = $team_goal_so_far > 0
            ? ($team_today_rev / $team_goal_so_far) * 100
            : ($team_today_rev > 0 ? 100 : 0);
        $team_bar_width = max(0, min(100, $team_pct));

        $me_first_name = auth()->user()->first_name ?? 'there';

        // Daily tasks due today for this employee's store — shown at the
        // very top of the dashboard (manager ask, 2026-09-14: "daily tasks
        // should be above everything"). Wrapped in try/catch — the
        // dashboard MUST never break because of this.
        $my_due_today_tasks = [];
        try {
            $my_store = \App\Http\Controllers\OpeningChecklistController::defaultStoreForUser();
            $my_due_today_tasks = \App\Http\Controllers\TaskController::dueTodayForStore($business_id, $my_store, $me_id)
                ->map(function ($t) {
                    return [
                        'id' => $t->id,
                        'title' => $t->title,
                        'priority' => $t->priority,
                        'status' => $t->status,
                    ];
                })->values()->all();
        } catch (\Throwable $ex) {
            \Log::warning('home my_due_today_tasks failed: ' . $ex->getMessage());
        }

        // ---- Leaderboard top 3 this week (reuses ReportController logic) ----
        $week_start = \Carbon::now()->startOfWeek()->toDateTimeString();
        $week_end = \Carbon::now()->endOfDay()->toDateTimeString();
        $leaderboard_top3 = app(\App\Http\Controllers\ReportController::class)
            ->buildLeaderboardRows($business_id, $week_start, $week_end, 3);

        // ---- Active high-priority customer wants (from customer_wants table) ----
        $active_wants = [];
        $active_wants_count = 0;
        if (\Schema::hasTable('customer_wants')) {
            $active_wants = \DB::table('customer_wants as cw')
                ->leftJoin('contacts as c', 'cw.contact_id', '=', 'c.id')
                ->leftJoin('business_locations as bl', 'cw.location_id', '=', 'bl.id')
                ->where('cw.business_id', $business_id)
                ->where('cw.status', 'active')
                ->selectRaw("cw.id, cw.artist, cw.title, cw.format, cw.priority, cw.phone, cw.notes,
                    CONCAT(COALESCE(c.first_name, ''), ' ', COALESCE(c.last_name, '')) as customer,
                    bl.name as location_name, cw.created_at")
                ->orderByRaw("FIELD(cw.priority, 'high', 'normal', 'low')")
                ->orderByDesc('cw.created_at')
                ->limit(10)
                ->get();
            $active_wants_count = (int) \DB::table('customer_wants')
                ->where('business_id', $business_id)
                ->where('status', 'active')
                ->count();
        }

        // ---- Revenue generated from items YOU barcoded/priced ----
        // Sums the sell-line revenue on products created by the logged-in user.
        $my_priced_revenue_q = \DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 'tsl.transaction_id', '=', 't.id')
            ->join('products as p', 'tsl.product_id', '=', 'p.id')
            ->where('t.business_id', $business_id)
            ->where('t.type', 'sell')
            ->where('t.status', 'final')
            ->whereNull('t.import_source')
            ->where('p.created_by', $me_id);

        $my_priced_rev_mtd = (float) (clone $my_priced_revenue_q)
            ->where('t.transaction_date', '>=', $mtd_start . ' 00:00:00')
            ->where('t.transaction_date', '<=', $mtd_end . ' 23:59:59')
            ->selectRaw('COALESCE(SUM(tsl.quantity * tsl.unit_price_inc_tax), 0) as rev')
            ->value('rev');

        $my_priced_rev_lm = (float) (clone $my_priced_revenue_q)
            ->where('t.transaction_date', '>=', $last_month_same_start . ' 00:00:00')
            ->where('t.transaction_date', '<=', $last_month_same_end . ' 23:59:59')
            ->selectRaw('COALESCE(SUM(tsl.quantity * tsl.unit_price_inc_tax), 0) as rev')
            ->value('rev');

        $my_priced_rev_lifetime = (float) \Cache::remember("home:priced_rev_life:{$business_id}:{$me_id}", 1800, function () use ($my_priced_revenue_q) {
            return (float) (clone $my_priced_revenue_q)
                ->selectRaw('COALESCE(SUM(tsl.quantity * tsl.unit_price_inc_tax), 0) as rev')
                ->value('rev');
        });

        $my_priced_rev_pct = $my_priced_rev_lm > 0 ? (($my_priced_rev_mtd - $my_priced_rev_lm) / $my_priced_rev_lm) * 100 : null;

        // ---- Average $ per transaction per employee (this month) ----
        $avg_per_employee = \DB::table('transactions as t')
            ->leftJoin('users as u', 't.created_by', '=', 'u.id')
            ->where('t.business_id', $business_id)
            ->where('t.type', 'sell')
            ->where('t.status', 'final')
            ->whereNull('t.import_source')
            ->where('t.transaction_date', '>=', $mtd_start . ' 00:00:00')
            ->where('t.transaction_date', '<=', $mtd_end . ' 23:59:59')
            ->selectRaw("t.created_by,
                CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) as employee,
                COUNT(*) as tx_count,
                COALESCE(SUM(t.final_total), 0) as total,
                COALESCE(AVG(t.final_total), 0) as avg_tx")
            ->groupBy('t.created_by', 'u.first_name', 'u.last_name')
            ->havingRaw('COUNT(*) >= 3')
            ->orderByDesc('avg_tx')
            ->limit(15)
            ->get();

        // Most expensive items sold in the last 7 days (by unit price)
        $top_expensive_items = \DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 'tsl.transaction_id', '=', 't.id')
            ->join('products as p', 'tsl.product_id', '=', 'p.id')
            ->leftJoin('business_locations as bl', 't.location_id', '=', 'bl.id')
            ->where('t.business_id', $business_id)
            ->where('t.type', 'sell')
            ->where('t.status', 'final')
            ->whereNull('t.import_source')
            ->where('t.transaction_date', '>=', $since_7)
            ->selectRaw("t.transaction_date,
                p.name, p.artist, p.format,
                tsl.quantity, tsl.unit_price_inc_tax,
                (tsl.quantity * tsl.unit_price_inc_tax) as line_total,
                bl.name as location_name")
            ->orderByDesc('tsl.unit_price_inc_tax')
            ->limit(10)
            ->get();

        // The store sections this person is on (Sarah 2026-12-07): how each
        // is selling and what it needs. Set by managers on the Manager Dashboard.
        $my_sections = [];
        try {
            $my_sections = \App\Http\Controllers\ManagerCheckinController::sectionsFor($business_id, auth()->id());
        } catch (\Throwable $e) {
            \Log::warning('Home my sections failed: ' . $e->getMessage());
        }

        return view('home.index', compact(
            'my_sections',
            'sells_chart_1', 'sells_chart_2', 'widgets', 'all_locations', 'common_settings', 'is_admin',
            'top_categories_by_location', 'top_formats', 'recent_purchases',
            'last_sold_items', 'top_expensive_items',
            'rewards_today', 'rewards_today_total',
            'my_priced_today', 'my_pos_items_today', 'my_pos_tx_today',
            'my_earnings_today', 'my_earnings_2wk',
            'my_sales_bonus_today', 'my_sales_bonus_2wk', 'sales_bonus_live',
            'my_used_barcoded_today', 'my_used_barcoded_2wk',
            'used_barcoded_last_month', 'last_month_label',
            'sales_scope', 'sales_scope_keys',
            'my_mtd_rung', 'my_lm_rung', 'my_rung_pct',
            'my_mtd_priced', 'my_lm_priced', 'my_priced_pct',
            'avg_per_employee',
            'my_priced_rev_mtd', 'my_priced_rev_lm', 'my_priced_rev_lifetime', 'my_priced_rev_pct',
            'active_wants', 'active_wants_count',
            'leaderboard_top3',
            // Personal progress dashboard
            'me_first_name', 'my_due_today_tasks',
            'my_today_hrs', 'my_today_rev', 'my_today_rph',
            'my_30d_rph_avg', 'my_vs_30d_pct',
            'my_7day', 'my_streak_above', 'my_7day_best_rph', 'my_7day_best_day', 'my_beat_gap',
            'goal_priced_today', 'goal_rewards_today', 'rewards_me_today',
            'my_top_today', 'my_today_items_total',
            'my_today_whatnot_count', 'my_today_whatnot_total',
            'team_location_name', 'team_today_rev', 'team_goal', 'team_pct',
            'team_goal_so_far', 'team_bar_width',
            // Top sellers by store module
            'ts_stores', 'ts_data', 'ts_insight', 'ts_ranges', 'ts_default_range',
            // Fastest selling genres module
            'fsg_rows', 'fsg_scope_defs', 'fsg_categories', 'fsg_ranges', 'fsg_default_range'
        ));
    }

    /**
     * Shared time-range menu for the home-dashboard rollup modules (top
     * sellers, fastest selling genres). Freshly computed from "now" on
     * every call — nothing here carries mutated Carbon state across
     * requests.
     */
    /**
     * Cache wrapper for the store-wide /home sections (identical for every
     * employee). The home:warm-cache scheduled command sets
     * home.cache_refresh=true to rebuild these every few minutes, so visitors
     * always read a warm cache instead of paying the ~10s rebuild.
     */
    private function homeCache($key, $ttl, \Closure $build)
    {
        if (config('home.cache_refresh')) {
            $value = $build();
            \Cache::put($key, $value, $ttl);
            return $value;
        }
        return \Cache::remember($key, $ttl, $build);
    }

    private function dashboardRangeDefs()
    {
        $now = \Carbon::now();
        return [
            ['key' => '2w',  'label' => '2 weeks',  'start' => $now->copy()->subWeeks(2)->startOfDay()],
            ['key' => '4w',  'label' => '4 weeks',  'start' => $now->copy()->subWeeks(4)->startOfDay()],
            ['key' => '2mo', 'label' => '2 months', 'start' => $now->copy()->subMonths(2)->startOfDay()],
            ['key' => '3mo', 'label' => '3 months', 'start' => $now->copy()->subMonths(3)->startOfDay()],
            ['key' => '6mo', 'label' => '6 months', 'start' => $now->copy()->subMonths(6)->startOfDay()],
            ['key' => '1y',  'label' => '1 year',   'start' => $now->copy()->subYear()->startOfDay()],
        ];
    }

    // "Genre" = sub_category (Rock, Pop, Hip Hop…); parent category is condition+format
    // (Sealed Vinyl, Used Vinyl, CD…). Render as "Rock · Sealed Vinyl" so the user can
    // distinguish Rock Sealed vs Rock Used.
    private function tsDimConfig()
    {
        return [
            'select' => [
                'genres'  => "CASE
                    WHEN sc.name IS NOT NULL AND c.name IS NOT NULL THEN CONCAT(sc.name, ' · ', c.name)
                    WHEN c.name IS NOT NULL THEN c.name
                    ELSE '(uncategorized)'
                END as label",
                'artists' => "COALESCE(NULLIF(p.artist, ''), '(unknown artist)') as label",
                'records' => "CONCAT(COALESCE(NULLIF(p.artist, ''), ''), CASE WHEN p.artist IS NOT NULL AND p.artist != '' THEN ' — ' ELSE '' END, p.name) as label",
            ],
            'group' => [
                'genres'  => ['sc.name', 'c.name'],
                'artists' => ['p.artist'],
                'records' => ['p.artist', 'p.name'],
            ],
        ];
    }

    private function tsRollupQuery($business_id, $location_filter, $dim, $start, $end)
    {
        $cfg = $this->tsDimConfig();
        $q = \DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 'tsl.transaction_id', '=', 't.id')
            ->join('products as p', 'tsl.product_id', '=', 'p.id')
            ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
            ->leftJoin('categories as sc', 'p.sub_category_id', '=', 'sc.id')
            ->where('t.business_id', $business_id)
            ->where('t.type', 'sell')
            ->where('t.status', 'final')
            ->whereNull('t.import_source')
            ->whereBetween('t.transaction_date', [$start, $end]);
        if ($location_filter === 'online') {
            $q->where('t.is_whatnot', 1);
        } elseif (!empty($location_filter)) {
            $q->where('t.location_id', $location_filter)
              ->where(function ($w) { $w->where('t.is_whatnot', 0)->orWhereNull('t.is_whatnot'); });
        }
        $q->selectRaw($cfg['select'][$dim] . ", SUM(tsl.quantity) as units, SUM(tsl.quantity * tsl.unit_price_inc_tax) as revenue")
          ->groupBy($cfg['group'][$dim])
          ->orderByDesc('revenue')
          ->limit(8);
        return $q->get()->keyBy('label');
    }

    private function tsBuildRows($business_id, $location_filter, $dim, $curr_start, $curr_end, $prev_start, $prev_end)
    {
        $curr = $this->tsRollupQuery($business_id, $location_filter, $dim, $curr_start, $curr_end);
        $prev = $this->tsRollupQuery($business_id, $location_filter, $dim, $prev_start, $prev_end);
        $top_rev = (float) ($curr->values()->first()->revenue ?? 1);
        return $curr->take(5)->values()->map(function ($r) use ($prev, $top_rev) {
            $prev_row = $prev->get($r->label);
            $prev_rev = $prev_row ? (float) $prev_row->revenue : 0;
            $pct = $prev_rev > 0 ? (((float)$r->revenue - $prev_rev) / $prev_rev) * 100 : null;
            $tag = 'steady'; $tag_emoji = '';
            if (!is_null($pct)) {
                if ($pct >= 20) { $tag = 'hot'; $tag_emoji = '🔥'; }
                elseif ($pct >= 5) { $tag = 'rising'; }
                elseif ($pct <= -5) { $tag = 'cooling'; }
            } elseif (!$prev_row && $r->revenue > 0) {
                $tag = 'new'; $tag_emoji = '✨';
            }
            return (object) [
                'label' => $r->label,
                'units' => (int) $r->units,
                'revenue' => (float) $r->revenue,
                'bar_pct' => $top_rev > 0 ? max(4, min(100, ((float)$r->revenue / $top_rev) * 100)) : 0,
                'trend_pct' => $pct,
                'tag' => $tag,
                'tag_emoji' => $tag_emoji,
            ];
        });
    }

    private function tsStoreDefs($business_id, $locs = null)
    {
        $locs = $locs ?? \DB::table('business_locations')->where('business_id', $business_id)->get();
        $findLoc = function ($needle) use ($locs) {
            foreach ($locs as $l) {
                if (stripos($l->name, $needle) !== false) return $l;
            }
            return null;
        };
        $loc_hollywood = $findLoc('hollywood');
        $loc_pico      = $findLoc('pico');

        $stores = [];
        if ($loc_hollywood) $stores[] = ['key' => 'hollywood', 'label' => $loc_hollywood->name, 'filter' => $loc_hollywood->id];
        if ($loc_pico)      $stores[] = ['key' => 'pico',      'label' => $loc_pico->name,      'filter' => $loc_pico->id];
        // Any other in-store locations we didn't match
        foreach ($locs as $l) {
            if (($loc_hollywood && $l->id === $loc_hollywood->id) || ($loc_pico && $l->id === $loc_pico->id)) continue;
            $stores[] = ['key' => 'loc'.$l->id, 'label' => $l->name, 'filter' => $l->id];
        }
        // Online channels. Whatnot rides the existing is_whatnot=1 flag.
        // Discogs + nivessa.com shown as disabled placeholders until each
        // channel has a way to tag its sales in the transactions table
        // (is_discogs / is_nivessa_online or similar) — wiring those up
        // is a prereq migration + import change, tracked as a follow-up.
        $stores[] = ['key' => 'whatnot', 'label' => 'Whatnot',      'filter' => 'online'];
        $stores[] = ['key' => 'discogs', 'label' => 'Discogs',      'filter' => '__placeholder__'];
        $stores[] = ['key' => 'nivessa', 'label' => 'nivessa.com',  'filter' => '__placeholder__'];
        return $stores;
    }

    /**
     * Curr/prev window pair for a dashboardRangeDefs() range entry —
     * prev spans the same number of days immediately preceding curr, so
     * tsBuildRows()'s % trend compares two like-for-like periods.
     */
    private function tsWindowFor(array $range)
    {
        $curr_start = $range['start']->copy();
        $curr_end   = \Carbon::now()->endOfDay();
        $days = $curr_start->copy()->startOfDay()->diffInDays($curr_end->copy()->startOfDay()) + 1;
        $prev_end   = $curr_start->copy()->subSecond();
        $prev_start = $curr_start->copy()->subDays($days)->startOfDay();
        return [
            $curr_start->toDateTimeString(), $curr_end->toDateTimeString(),
            $prev_start->toDateTimeString(), $prev_end->toDateTimeString(),
        ];
    }

    /**
     * AJAX: recompute "What's hot right now" for one [store × dim ×
     * range] combo. Only the default range (see $ts_default_range in
     * index()) is precomputed for every combo up front — the other 5
     * ranges would 6x the store×dim×curr/prev queries on every home
     * load, so they're fetched here one combo at a time and cached
     * client-side (see the fsgModule/tsModule JS in home/index.blade.php).
     */
    public function getTopSellersRange()
    {
        if (!request()->ajax()) {
            abort(404);
        }
        $business_id = request()->session()->get('user.business_id');
        $dim = request()->input('dim');
        $store_key = request()->input('store');
        $range_key = request()->input('range');

        if (!in_array($dim, ['genres', 'artists', 'records'], true)) {
            abort(422, 'Invalid dim');
        }

        $ranges = collect($this->dashboardRangeDefs())->keyBy('key');
        if (!$ranges->has($range_key)) {
            abort(422, 'Invalid range');
        }
        $range = $ranges->get($range_key);

        $stores = collect($this->tsStoreDefs($business_id))->keyBy('key');
        if (!$stores->has($store_key)) {
            abort(422, 'Invalid store');
        }
        $store = $stores->get($store_key);

        [$curr_start, $curr_end, $prev_start, $prev_end] = $this->tsWindowFor($range);
        $rows = $this->tsBuildRows($business_id, $store['filter'], $dim, $curr_start, $curr_end, $prev_start, $prev_end);

        return response()->json([
            'html' => view('home.partials._ts-rows', ['rows' => $rows, 'store' => $store])->render(),
        ]);
    }

    /**
     * "Fastest selling genres" — recompute rows for one store scope, date
     * window (preset range key or custom start/end) and optional parent
     * category, picked in the dashboard controls.
     */
    public function getFastestSellingGenres()
    {
        if (!request()->ajax()) {
            abort(404);
        }
        $business_id = request()->session()->get('user.business_id');
        [$location_id, $start, $end, $category_id] = $this->fsgRequestFilters($business_id);

        $rows = $this->fsgBuildRows(
            $business_id,
            $location_id,
            $start->toDateTimeString(),
            $end->toDateTimeString(),
            $category_id
        );

        return response()->json([
            'html' => view('home.partials._fsg-rows', ['rows' => $rows])->render(),
        ]);
    }

    /**
     * "Fastest selling genres" drill-down for one genre × category row:
     *   type=sold  — every unit sold in the window, with intake date, sale
     *                date and days to sell (same allocations the row's
     *                average is built from).
     *   type=stock — what's on hand now, with days on the shelf since the
     *                oldest purchase lot that still has units left.
     * Same store / window / category filters as getFastestSellingGenres.
     */
    public function getFastestSellingGenreItems()
    {
        if (!request()->ajax()) {
            abort(404);
        }
        $business_id = request()->session()->get('user.business_id');
        [$location_id, $start, $end, $category_id] = $this->fsgRequestFilters($business_id);

        $type = (string) request()->input('type');
        if (!in_array($type, ['sold', 'stock'], true)) {
            abort(422, 'Invalid type');
        }
        $genre = (string) request()->input('genre');
        $category = (string) request()->input('category', '');
        $limit = 1000;

        // Match rows exactly the way fsgBuildRows / fsgStockMap label them.
        $matchGroup = function ($q) use ($genre, $category, $category_id) {
            $q->whereRaw("COALESCE(NULLIF(sc.name, ''), '(uncategorized)') = ?", [$genre])
              ->whereRaw("COALESCE(NULLIF(c.name, ''), '') = ?", [$category]);
            if (!is_null($category_id)) {
                $q->where('p.category_id', $category_id);
            }
        };

        if ($type === 'sold') {
            $q = \DB::table('transaction_sell_lines_purchase_lines as tslp')
                ->join('purchase_lines as pl', 'pl.id', '=', 'tslp.purchase_line_id')
                ->join('transactions as purchase', 'purchase.id', '=', 'pl.transaction_id')
                ->join('transaction_sell_lines as tsl', 'tsl.id', '=', 'tslp.sell_line_id')
                ->join('transactions as sale', 'sale.id', '=', 'tsl.transaction_id')
                ->join('products as p', 'p.id', '=', 'tsl.product_id')
                ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
                ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
                ->leftJoin('business_locations as bl', 'bl.id', '=', 'sale.location_id')
                // "Listed by": whoever entered the purchase lot this unit
                // came from, falling back to whoever created the product.
                ->leftJoin('users as lu', 'lu.id', '=', \DB::raw('COALESCE(purchase.created_by, p.created_by)'))
                ->where('sale.business_id', $business_id)
                ->where('sale.type', 'sell')
                ->where('sale.status', 'final')
                ->whereNull('sale.import_source')
                ->whereBetween('sale.transaction_date', [$start->toDateTimeString(), $end->toDateTimeString()])
                ->whereNotNull('purchase.transaction_date')
                ->whereRaw('DATEDIFF(sale.transaction_date, purchase.transaction_date) >= 0');
            if (!is_null($location_id)) {
                $q->where('sale.location_id', $location_id);
            }
            $matchGroup($q);
            $total = (clone $q)->count();
            $items = $q->selectRaw("p.name, p.artist, p.sku,
                    purchase.transaction_date as intake_date,
                    sale.transaction_date as sale_date,
                    DATEDIFF(sale.transaction_date, purchase.transaction_date) as days,
                    tslp.quantity as qty,
                    tsl.unit_price_inc_tax as price,
                    pl.purchase_price_inc_tax as cost,
                    bl.name as location,
                    TRIM(CONCAT(COALESCE(lu.first_name, ''), ' ', COALESCE(lu.last_name, ''))) as listed_by")
                ->orderBy('days', 'asc')
                ->orderBy('sale.transaction_date', 'desc')
                ->limit($limit)
                ->get();
            // Per-item version of the row's "Profit / $1 / day": (sale − cost)
            // ÷ (cost × days held), same-day flips counted as 1 day.
            foreach ($items as $it) {
                $it->profit = ((float) $it->price - (float) $it->cost) * (float) $it->qty;
                $cost_days = (float) $it->cost * (float) $it->qty * max(1, (int) $it->days);
                $it->profit_per_dollar_day = $cost_days > 0 ? $it->profit / $cost_days : null;
            }
        } else {
            // Oldest purchase lot at this variation/location that still has
            // units left = how long the copy on the shelf has been sitting.
            $on_shelf_since = "(SELECT MIN(pt.transaction_date)
                    FROM purchase_lines as ppl
                    JOIN transactions as pt ON pt.id = ppl.transaction_id
                    WHERE ppl.variation_id = vld.variation_id
                      AND pt.location_id = vld.location_id
                      AND pt.type IN ('purchase', 'opening_stock', 'purchase_transfer')
                      AND (ppl.quantity - ppl.quantity_sold - ppl.quantity_adjusted - ppl.quantity_returned) > 0)";
            $q = \DB::table('variation_location_details as vld')
                ->join('products as p', 'p.id', '=', 'vld.product_id')
                ->join('variations as v', 'v.id', '=', 'vld.variation_id')
                ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
                ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
                ->leftJoin('business_locations as bl', 'bl.id', '=', 'vld.location_id')
                ->leftJoin('users as lu', 'lu.id', '=', 'p.created_by')
                ->where('p.business_id', $business_id)
                ->where('vld.qty_available', '>', 0);
            if (!is_null($location_id)) {
                $q->where('vld.location_id', $location_id);
            }
            $matchGroup($q);
            $total = (clone $q)->count();
            $items = $q->selectRaw("p.name, p.artist, p.sku,
                    vld.qty_available as qty,
                    v.sell_price_inc_tax as price,
                    bl.name as location,
                    TRIM(CONCAT(COALESCE(lu.first_name, ''), ' ', COALESCE(lu.last_name, ''))) as listed_by,
                    COALESCE({$on_shelf_since}, p.created_at) as intake_date")
                ->orderBy('intake_date', 'asc')
                ->limit($limit)
                ->get();
            $now = \Carbon::now();
            foreach ($items as $it) {
                $it->days = $it->intake_date ? \Carbon::parse($it->intake_date)->diffInDays($now) : null;
            }
        }

        return response()->json([
            'html' => view('home.partials._fsg-items', [
                'type'     => $type,
                'items'    => $items,
                'total'    => $total,
                'limit'    => $limit,
            ])->render(),
        ]);
    }

    /**
     * Shared request parsing for the fastest-selling-genres endpoints:
     * store scope, date window (preset key or custom start/end) and
     * optional parent category. Returns [location_id|null, start, end,
     * category_id|null].
     */
    private function fsgRequestFilters($business_id)
    {
        $scopes = collect($this->salesScopeDefs($business_id))->keyBy('key');
        $scope_key = (string) request()->input('scope', 'all');
        if (!$scopes->has($scope_key)) {
            abort(422, 'Invalid scope');
        }

        $range_key = (string) request()->input('range');
        if ($range_key === 'custom') {
            try {
                $start = \Carbon::createFromFormat('Y-m-d', (string) request()->input('start'))->startOfDay();
                $end   = \Carbon::createFromFormat('Y-m-d', (string) request()->input('end'))->endOfDay();
            } catch (\Exception $e) {
                abort(422, 'Invalid dates');
            }
            if ($start->gt($end)) {
                abort(422, 'Start date is after end date');
            }
        } else {
            $ranges = $this->fsgRangeDefs();
            if (!isset($ranges[$range_key])) {
                abort(422, 'Invalid range');
            }
            $start = $ranges[$range_key]['start'];
            $end   = \Carbon::now()->endOfDay();
        }

        $category_id = request()->input('category_id');
        if (!empty($category_id)) {
            $valid = \App\Category::where('business_id', $business_id)
                ->where('category_type', 'product')
                ->where('id', $category_id)
                ->exists();
            if (!$valid) {
                abort(422, 'Invalid category');
            }
        } else {
            $category_id = null;
        }

        return [$scopes->get($scope_key)['loc_id'], $start, $end, $category_id];
    }

    /**
     * Store scopes for the fastest-selling-genres endpoint. Mirrors the
     * $sales_scope_defs built inline in index() (combined / Hollywood / Pico).
     */
    private function salesScopeDefs($business_id)
    {
        $locs = \DB::table('business_locations')->where('business_id', $business_id)->get();
        $findLoc = function ($needle) use ($locs) {
            foreach ($locs as $l) {
                if (stripos($l->name, $needle) !== false) return $l;
            }
            return null;
        };
        $defs = [['key' => 'all', 'label' => 'Hollywood + Pico', 'loc_id' => null]];
        if ($loc = $findLoc('hollywood')) {
            $defs[] = ['key' => 'hollywood', 'label' => $loc->name, 'loc_id' => $loc->id];
        }
        if ($loc = $findLoc('pico')) {
            $defs[] = ['key' => 'pico', 'label' => $loc->name, 'loc_id' => $loc->id];
        }
        return $defs;
    }

    /**
     * Preset ranges for the fastest-selling-genres dropdown, keyed by key.
     * Kept separate from dashboardRangeDefs() so "What's hot" keeps its
     * own menu.
     */
    private function fsgRangeDefs()
    {
        $now = \Carbon::now();
        $defs = [
            ['key' => '1d',  'label' => '1 day',    'start' => $now->copy()->startOfDay()],
            ['key' => '1w',  'label' => '1 week',   'start' => $now->copy()->subWeek()->startOfDay()],
            ['key' => '2w',  'label' => '2 weeks',  'start' => $now->copy()->subWeeks(2)->startOfDay()],
            ['key' => '1mo', 'label' => '1 month',  'start' => $now->copy()->subMonth()->startOfDay()],
            ['key' => '3mo', 'label' => '3 months', 'start' => $now->copy()->subMonths(3)->startOfDay()],
            ['key' => '6mo', 'label' => '6 months', 'start' => $now->copy()->subMonths(6)->startOfDay()],
            ['key' => '1y',  'label' => '1 year',   'start' => $now->copy()->subYear()->startOfDay()],
            ['key' => '2y',  'label' => '2 years',  'start' => $now->copy()->subYears(2)->startOfDay()],
        ];
        return array_column($defs, null, 'key');
    }

    /**
     * Turnover speed per genre (sub_category) × parent category (Sealed
     * Vinyl, Used Vinyl, CD…): avg days from purchase/intake to sale.
     * ≥5 units sold required so a single quick flip doesn't put a thin
     * genre at the top.
     */
    private function fsgBuildRows($business_id, $location_id, $start, $end, $category_id = null)
    {
        $q = \DB::table('transaction_sell_lines_purchase_lines as tslp')
            ->join('purchase_lines as pl', 'pl.id', '=', 'tslp.purchase_line_id')
            ->join('transactions as purchase', 'purchase.id', '=', 'pl.transaction_id')
            ->join('transaction_sell_lines as tsl', 'tsl.id', '=', 'tslp.sell_line_id')
            ->join('transactions as sale', 'sale.id', '=', 'tsl.transaction_id')
            ->join('products as p', 'p.id', '=', 'tsl.product_id')
            ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('sale.business_id', $business_id)
            ->where('sale.type', 'sell')
            ->where('sale.status', 'final')
            ->whereNull('sale.import_source')
            ->whereBetween('sale.transaction_date', [$start, $end])
            ->whereNotNull('purchase.transaction_date')
            ->whereRaw('DATEDIFF(sale.transaction_date, purchase.transaction_date) >= 0');
        if (!is_null($location_id)) {
            $q->where('sale.location_id', $location_id);
        }
        if (!is_null($category_id)) {
            $q->where('p.category_id', $category_id);
        }
        // Per-category totals for the Turnover column, before the >=5 / top-200 cut.
        $catTotals = (clone $q)->selectRaw("NULLIF(c.name, '') as category, SUM(tslp.quantity) as units")
            ->groupBy('c.name')->pluck('units', 'category')->all();
        $rows = $q->selectRaw("COALESCE(NULLIF(sc.name, ''), '(uncategorized)') as genre,
                NULLIF(c.name, '') as category,
                MIN(sc.id) as sub_id,
                SUM(DATEDIFF(sale.transaction_date, purchase.transaction_date) * tslp.quantity) / NULLIF(SUM(tslp.quantity), 0) as avg_sell_days,
                SUM(tslp.quantity) as units,
                SUM(tslp.quantity * tsl.unit_price_inc_tax) as revenue,
                SUM(tslp.quantity * (tsl.unit_price_inc_tax - pl.purchase_price_inc_tax)) as gross_profit,
                SUM(tslp.quantity * pl.purchase_price_inc_tax) as cost,
                SUM(tslp.quantity * pl.purchase_price_inc_tax * GREATEST(DATEDIFF(sale.transaction_date, purchase.transaction_date), 1)) as cost_days")
            ->groupBy('sc.name', 'c.name')
            ->havingRaw('SUM(tslp.quantity) >= 5')
            ->orderBy('avg_sell_days', 'asc')
            ->limit(200)
            ->get();

        // Units currently on hand per genre × category (Clarissa 2026-09-25:
        // "how many are remaining in this genre"), same store scope.
        $stock = $this->fsgStockMap($business_id, $location_id, $category_id);

        // Bar pct = fastest / this, so fastest = 100% and a genre that
        // takes 2x as long shows a bar half as full. Floor avg_days at
        // 0.5 to keep the ratio finite for same-day flips.
        $min_days = (float) max(0.5, (float) ($rows->min('avg_sell_days') ?? 1));
        $catStock = [];
        foreach ($stock as $k => $qty) {
            $cat = substr($k, strrpos($k, '|') + 1);
            $catStock[$cat] = ($catStock[$cat] ?? 0) + (int) $qty;
        }
        // One store picked: what the Beta buy form pays for each genre there
        // (same BuyDemandService math, last 60 days at that store).
        $buyLevels = [];
        if (!is_null($location_id)) {
            try {
                $buyLevels = app(\App\Services\BuyDemandService::class)->levelsForStore($business_id, $location_id);
            } catch (\Throwable $e) {
                $buyLevels = [];
            }
        }
        return $rows->map(function ($r) use ($min_days, $stock, $catTotals, $catStock, $buyLevels, $location_id) {
            $r->in_stock = (int) ($stock[$r->genre . '|' . ($r->category ?? '')] ?? 0);
            // Turnover (Jon 2026-10-23): units sold ÷ in stock, over the same
            // for its whole category in this window and store scope. 1.0x =
            // average for the category; the buy form's bonus / cut uses this
            // (over 60 days at the buying store). Null = nothing on the shelf.
            $cu = (float) ($catTotals[$r->category] ?? 0);
            $cs = (float) ($catStock[$r->category ?? ''] ?? 0);
            $catTurn = $cs > 0 ? $cu / $cs : 0;
            $r->turnover = ($r->in_stock > 0 && $catTurn > 0) ? round(((float) $r->units / $r->in_stock) / $catTurn, 2) : null;
            $r->buy_level = null;
            if (!is_null($location_id)) {
                $bl = $buyLevels[(int) $r->sub_id] ?? null;
                $r->buy_level = $bl ? $bl['level'] : 'normal';
                $r->buy_label = \App\Services\BuyDemandService::levelLabel($r->buy_level);
                $r->buy_title = $bl ? sprintf('Beta buy form at this store: %d sold in last 60 days, %d in stock, %sx as fast as the rest of %s', $bl['sold'], $bl['on_hand'], $bl['speed'] === null ? '∞' : number_format($bl['speed'], 1), $r->category) : 'No sales or stock data for the buy form';
            }
            $days = max(0.5, (float) $r->avg_sell_days);
            $r->avg_sell_days = (float) $r->avg_sell_days;
            $r->units = (int) $r->units;
            $r->revenue = (float) $r->revenue;
            // Avg sale price per unit sold in this window.
            $r->avg_price = $r->units > 0 ? $r->revenue / $r->units : 0;
            // Profit per $1 invested per day = Σ(sale − cost) ÷ Σ(cost × days
            // held): each purchase dollar is weighted by how long it sat on
            // the shelf. Same-day flips count as 1 day. Null when there's no
            // recorded cost (e.g. every unit came in at $0).
            $r->gross_profit = (float) $r->gross_profit;
            $r->cost = (float) $r->cost;
            $r->profit_per_dollar_day = (float) $r->cost_days > 0 ? $r->gross_profit / (float) $r->cost_days : null;
            $r->bar_pct = max(6, min(100, ($min_days / $days) * 100));
            if ($r->avg_sell_days <= 7)       { $r->tag = 'blazing';  $r->tag_emoji = '🔥'; }
            elseif ($r->avg_sell_days <= 21)  { $r->tag = 'fast';     $r->tag_emoji = '⚡'; }
            elseif ($r->avg_sell_days <= 45)  { $r->tag = 'moderate'; $r->tag_emoji = ''; }
            else                              { $r->tag = 'slow';     $r->tag_emoji = ''; }
            return $r;
        });
    }

    /**
     * Units on hand keyed "genre|category", matching fsgBuildRows() rows.
     */
    private function fsgStockMap($business_id, $location_id, $category_id = null)
    {
        $q = \DB::table('variation_location_details as vld')
            ->join('products as p', 'p.id', '=', 'vld.product_id')
            ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.business_id', $business_id)
            ->where('vld.qty_available', '>', 0);
        if (!is_null($location_id)) {
            $q->where('vld.location_id', $location_id);
        }
        if (!is_null($category_id)) {
            $q->where('p.category_id', $category_id);
        }
        return $q->selectRaw("COALESCE(NULLIF(sc.name, ''), '(uncategorized)') as genre,
                COALESCE(NULLIF(c.name, ''), '') as category,
                SUM(vld.qty_available) as qty")
            ->groupBy('sc.name', 'c.name')
            ->get()
            ->reduce(function ($map, $r) {
                $k = $r->genre . '|' . $r->category;
                $map[$k] = ($map[$k] ?? 0) + (int) $r->qty;
                return $map;
            }, []);
    }

    public function getShiftProgress()
    {
        $businessId = (int) request()->session()->get('user.business_id');
        $panel = app(GamificationService::class)->buildPanel(auth()->user(), $businessId);
        return response()->json($panel)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate')
            ->header('Pragma', 'no-cache')
            ->header('Expires', '0');
    }

    /**
     * Retrieves purchase and sell details for a given time period.
     *
     * @return \Illuminate\Http\Response
     */
    public function getTotals()
    {
        if (request()->ajax()) {
            $start = request()->start;
            $end = request()->end;
            $location_id = request()->location_id;
            $business_id = request()->session()->get('user.business_id');

            $purchase_details = $this->transactionUtil->getPurchaseTotals($business_id, $start, $end, $location_id);

            $sell_details = $this->transactionUtil->getSellTotals($business_id, $start, $end, $location_id);

            $total_ledger_discount = $this->transactionUtil->getTotalLedgerDiscount($business_id, $start, $end);

            $purchase_details['purchase_due'] = $purchase_details['purchase_due'] - $total_ledger_discount['total_purchase_discount'];

            $transaction_types = [
                'purchase_return', 'sell_return', 'expense'
            ];

            $transaction_totals = $this->transactionUtil->getTransactionTotals(
                $business_id,
                $transaction_types,
                $start,
                $end,
                $location_id
            );

            $total_purchase_inc_tax = !empty($purchase_details['total_purchase_inc_tax']) ? $purchase_details['total_purchase_inc_tax'] : 0;
            $total_purchase_return_inc_tax = $transaction_totals['total_purchase_return_inc_tax'];

            $output = $purchase_details;
            $output['total_purchase'] = $total_purchase_inc_tax;
            $output['total_purchase_return'] = $total_purchase_return_inc_tax;

            $total_sell_inc_tax = !empty($sell_details['total_sell_inc_tax']) ? $sell_details['total_sell_inc_tax'] : 0;
            $total_sell_return_inc_tax = !empty($transaction_totals['total_sell_return_inc_tax']) ? $transaction_totals['total_sell_return_inc_tax'] : 0;

            $output['total_sell'] = $total_sell_inc_tax;
            $output['total_sell_return'] = $total_sell_return_inc_tax;

            $output['invoice_due'] = $sell_details['invoice_due'] - $total_ledger_discount['total_sell_discount'];
            $output['total_expense'] = $transaction_totals['total_expense'];

            //NET = TOTAL SALES - INVOICE DUE - EXPENSE
            $output['net'] = $output['total_sell'] - $output['invoice_due'] - $output['total_expense'];
            
            return $output;
        }
    }

    /**
     * Retrieves sell products whose available quntity is less than alert quntity.
     *
     * @return \Illuminate\Http\Response
     */
    public function getProductStockAlert()
    {
        if (request()->ajax()) {
            $business_id = request()->session()->get('user.business_id');

            $query = VariationLocationDetails::join(
                'product_variations as pv',
                'variation_location_details.product_variation_id',
                '=',
                'pv.id'
            )
                    ->join(
                        'variations as v',
                        'variation_location_details.variation_id',
                        '=',
                        'v.id'
                    )
                    ->join(
                        'products as p',
                        'variation_location_details.product_id',
                        '=',
                        'p.id'
                    )
                    ->leftjoin(
                        'business_locations as l',
                        'variation_location_details.location_id',
                        '=',
                        'l.id'
                    )
                    ->leftjoin('units as u', 'p.unit_id', '=', 'u.id')
                    ->where('p.business_id', $business_id)
                    ->where('p.enable_stock', 1)
                    ->where('p.is_inactive', 0)
                    ->whereNull('v.deleted_at')
                    ->whereNotNull('p.alert_quantity')
                    ->whereRaw('variation_location_details.qty_available <= p.alert_quantity');

            //Check for permitted locations of a user
            $permitted_locations = auth()->user()->permitted_locations();
            if ($permitted_locations != 'all') {
                $query->whereIn('variation_location_details.location_id', $permitted_locations);
            }

            if (!empty(request()->input('location_id'))) {
                $query->where('variation_location_details.location_id', request()->input('location_id'));
            }

            $products = $query->select(
                'p.name as product',
                'p.type',
                'p.sku',
                'pv.name as product_variation',
                'v.name as variation',
                'v.sub_sku',
                'l.name as location',
                'variation_location_details.qty_available as stock',
                'u.short_name as unit'
            )
                    ->groupBy('variation_location_details.id')
                    ->orderBy('stock', 'asc');

            return Datatables::of($products)
                ->editColumn('product', function ($row) {
                    if ($row->type == 'single') {
                        return $row->product . ' (' . $row->sku . ')';
                    } else {
                        return $row->product . ' - ' . $row->product_variation . ' - ' . $row->variation . ' (' . $row->sub_sku . ')';
                    }
                })
                ->editColumn('stock', function ($row) {
                    $stock = $row->stock ? $row->stock : 0 ;
                    return '<span data-is_quantity="true" class="display_currency" data-currency_symbol=false>'. (float)$stock . '</span> ' . $row->unit;
                })
                ->removeColumn('sku')
                ->removeColumn('sub_sku')
                ->removeColumn('unit')
                ->removeColumn('type')
                ->removeColumn('product_variation')
                ->removeColumn('variation')
                ->rawColumns([2])
                ->make(false);
        }
    }

    /**
     * Retrieves payment dues for the purchases.
     *
     * @return \Illuminate\Http\Response
     */
    public function getPurchasePaymentDues()
    {
        if (request()->ajax()) {
            $business_id = request()->session()->get('user.business_id');
            $today = \Carbon::now()->format("Y-m-d H:i:s");

            $query = Transaction::join(
                'contacts as c',
                'transactions.contact_id',
                '=',
                'c.id'
            )
                    ->leftJoin(
                        'transaction_payments as tp',
                        'transactions.id',
                        '=',
                        'tp.transaction_id'
                    )
                    ->where('transactions.business_id', $business_id)
                    ->where('transactions.type', 'purchase')
                    ->where('transactions.payment_status', '!=', 'paid')
                    ->whereRaw("DATEDIFF( DATE_ADD( transaction_date, INTERVAL IF(transactions.pay_term_type = 'days', transactions.pay_term_number, 30 * transactions.pay_term_number) DAY), '$today') <= 7");

            //Check for permitted locations of a user
            $permitted_locations = auth()->user()->permitted_locations();
            if ($permitted_locations != 'all') {
                $query->whereIn('transactions.location_id', $permitted_locations);
            }

            if (!empty(request()->input('location_id'))) {
                $query->where('transactions.location_id', request()->input('location_id'));
            }

            $dues =  $query->select(
                'transactions.id as id',
                'c.name as supplier',
                'c.supplier_business_name',
                'ref_no',
                'final_total',
                DB::raw('SUM(tp.amount) as total_paid')
            )
                        ->groupBy('transactions.id');

            return Datatables::of($dues)
                ->addColumn('due', function ($row) {
                    $total_paid = !empty($row->total_paid) ? $row->total_paid : 0;
                    $due = $row->final_total - $total_paid;
                    return '<span class="display_currency" data-currency_symbol="true">' .
                    $due . '</span>';
                })
                ->addColumn('action', '@can("purchase.create") <a href="{{action("TransactionPaymentController@addPayment", [$id])}}" class="btn btn-xs btn-success add_payment_modal"><i class="fas fa-money-bill-alt"></i> @lang("purchase.add_payment")</a> @endcan')
                ->removeColumn('supplier_business_name')
                ->editColumn('supplier', '@if(!empty($supplier_business_name)) {{$supplier_business_name}}, <br> @endif {{$supplier}}')
                ->editColumn('ref_no', function ($row) {
                    if (auth()->user()->can('purchase.view')) {
                        return  '<a href="#" data-href="' . action('PurchaseController@show', [$row->id]) . '"
                                    class="btn-modal" data-container=".view_modal">' . $row->ref_no . '</a>';
                    }
                    return $row->ref_no;
                })
                ->removeColumn('id')
                ->removeColumn('final_total')
                ->removeColumn('total_paid')
                ->rawColumns([0, 1, 2, 3])
                ->make(false);
        }
    }

    /**
     * Retrieves payment dues for the purchases.
     *
     * @return \Illuminate\Http\Response
     */
    public function getSalesPaymentDues()
    {
        if (request()->ajax()) {
            $business_id = request()->session()->get('user.business_id');
            $today = \Carbon::now()->format("Y-m-d H:i:s");

            $query = Transaction::join(
                'contacts as c',
                'transactions.contact_id',
                '=',
                'c.id'
            )
                    ->leftJoin(
                        'transaction_payments as tp',
                        'transactions.id',
                        '=',
                        'tp.transaction_id'
                    )
                    ->where('transactions.business_id', $business_id)
                    ->where('transactions.type', 'sell')
                    ->where('transactions.payment_status', '!=', 'paid')
                    ->whereNotNull('transactions.pay_term_number')
                    ->whereNotNull('transactions.pay_term_type')
                    ->whereRaw("DATEDIFF( DATE_ADD( transaction_date, INTERVAL IF(transactions.pay_term_type = 'days', transactions.pay_term_number, 30 * transactions.pay_term_number) DAY), '$today') <= 7");

            //Check for permitted locations of a user
            $permitted_locations = auth()->user()->permitted_locations();
            if ($permitted_locations != 'all') {
                $query->whereIn('transactions.location_id', $permitted_locations);
            }

            if (!empty(request()->input('location_id'))) {
                $query->where('transactions.location_id', request()->input('location_id'));
            }

            $dues =  $query->select(
                'transactions.id as id',
                'c.name as customer',
                'c.supplier_business_name',
                'transactions.invoice_no',
                'final_total',
                DB::raw('SUM(tp.amount) as total_paid')
            )
                        ->groupBy('transactions.id');

            return Datatables::of($dues)
                ->addColumn('due', function ($row) {
                    $total_paid = !empty($row->total_paid) ? $row->total_paid : 0;
                    $due = $row->final_total - $total_paid;
                    return '<span class="display_currency" data-currency_symbol="true">' .
                    $due . '</span>';
                })
                ->editColumn('invoice_no', function ($row) {
                    if (auth()->user()->can('sell.view')) {
                        return  '<a href="#" data-href="' . action('SellController@show', [$row->id]) . '"
                                    class="btn-modal" data-container=".view_modal">' . $row->invoice_no . '</a>';
                    }
                    return $row->invoice_no;
                })
                ->addColumn('action', '@if(auth()->user()->can("sell.create") || auth()->user()->can("direct_sell.access")) <a href="{{action("TransactionPaymentController@addPayment", [$id])}}" class="btn btn-xs btn-success add_payment_modal"><i class="fas fa-money-bill-alt"></i> @lang("purchase.add_payment")</a> @endif')
                ->editColumn('customer', '@if(!empty($supplier_business_name)) {{$supplier_business_name}}, <br> @endif {{$customer}}')
                ->removeColumn('supplier_business_name')
                ->removeColumn('id')
                ->removeColumn('final_total')
                ->removeColumn('total_paid')
                ->rawColumns([0, 1, 2, 3])
                ->make(false);
        }
    }

    public function loadMoreNotifications()
    {
        $notifications = auth()->user()->notifications()->orderBy('created_at', 'DESC')->paginate(10);

        if (request()->input('page') == 1) {
            auth()->user()->unreadNotifications->markAsRead();
        }
        $notifications_data = $this->commonUtil->parseNotifications($notifications);

        return view('layouts.partials.notification_list', compact('notifications_data'));
    }

    /**
     * Function to count total number of unread notifications
     *
     * @return json
     */
    public function getTotalUnreadNotifications()
    {
        $unread_notifications = auth()->user()->unreadNotifications;
        $total_unread = $unread_notifications->count();

        $notification_html = '';
        $modal_notifications = [];
        foreach ($unread_notifications as $unread_notification) {
            if (isset($data['show_popup'])) {
                $modal_notifications[] = $unread_notification;
                $unread_notification->markAsRead();
            }
        }
        if (!empty($modal_notifications)) {
            $notification_html = view('home.notification_modal')->with(['notifications' => $modal_notifications])->render();
        }

        return [
            'total_unread' => $total_unread,
            'notification_html' => $notification_html
        ];
    }

    private function __chartOptions($title)
    {
        return [
            'yAxis' => [
                    'title' => [
                        'text' => $title
                    ]
                ],
            'legend' => [
                'align' => 'right',
                'verticalAlign' => 'top',
                'floating' => true,
                'layout' => 'vertical'
            ],
        ];
    }

    public function getCalendar()
    {
        $business_id = request()->session()->get('user.business_id');
        $is_admin = $this->restUtil->is_admin(auth()->user(), $business_id);
        $is_superadmin = auth()->user()->can('superadmin');
        if (request()->ajax()) {
            $data = [
                'start_date' => request()->start,
                'end_date' => request()->end,
                'user_id' => ($is_admin || $is_superadmin) && !empty(request()->user_id) ? request()->user_id : auth()->user()->id,
                'location_id' => !empty(request()->location_id) ? request()->location_id : null,
                'business_id' => $business_id,
                'events' => request()->events ?? [],
                'color' => '#007FFF'
            ];
            $events = [];

            if (in_array('bookings', $data['events'])) {
                $events = $this->restUtil->getBookingsForCalendar($data);
            }
            
            $module_events = $this->moduleUtil->getModuleData('calendarEvents', $data);

            foreach ($module_events as $module_event) {
                $events = array_merge($events, $module_event);
            }  

            return $events;
        }

        $all_locations = BusinessLocation::forDropdown($business_id)->toArray();
        $users = [];
        if ($is_admin) {
            $users = User::forDropdown($business_id, false);
        }

        $event_types = [
            'bookings' => [
                'label' => __('restaurant.bookings'),
                'color' => '#007FFF'
            ]
        ];
        $module_event_types = $this->moduleUtil->getModuleData('eventTypes');
        foreach ($module_event_types as $module_event_type) {
            $event_types = array_merge($event_types, $module_event_type);
        }
        
        return view('home.calendar')->with(compact('all_locations', 'users', 'event_types'));
    }

    public function showNotification($id)
    {
        $notification = DatabaseNotification::find($id);

        $data = $notification->data;

        $notification->markAsRead();

        return view('home.notification_modal')->with([
                'notifications' => [$notification]
            ]);
    }

    public function attachMediasToGivenModel(Request $request)
    {   
        if ($request->ajax()) {
            try {
                
                $business_id = request()->session()->get('user.business_id');

                $model_id = $request->input('model_id');
                $model = $request->input('model_type');
                $model_media_type = $request->input('model_media_type');

                DB::beginTransaction();

                //find model to which medias are to be attached
                $model_to_be_attached = $model::where('business_id', $business_id)
                                        ->findOrFail($model_id);

                Media::uploadMedia($business_id, $model_to_be_attached, $request, 'file', false, $model_media_type);

                DB::commit();

                $output = [
                    'success' => true,
                    'msg' => __('lang_v1.success')
                ];
            } catch (Exception $e) {

                DB::rollBack();

                \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());

                $output = [
                    'success' => false,
                    'msg' => __('messages.something_went_wrong')
                ];
            }

            return $output;
        }
    }

    public function getUserLocation($latlng)
    {
        $latlng_array = explode(',', $latlng);

        $response = $this->moduleUtil->getLocationFromCoordinates($latlng_array[0], $latlng_array[1]);

        return ['address' => $response];
    }
}
