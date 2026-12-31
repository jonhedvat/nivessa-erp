<?php

namespace App\Http\Controllers;

use App\Utils\BusinessUtil;
use Illuminate\Http\Request;
use DB;

class ReportsHubController extends Controller
{
    protected $businessUtil;

    public function __construct(BusinessUtil $businessUtil)
    {
        $this->businessUtil = $businessUtil;
    }

    /**
     * Canonical catalog of every report surfaced in the ERP, grouped into
     * functional sections. Each entry: key (unique, stable), name, icon,
     * description, action (Controller@method), and visible-to-whom guard.
     *
     * Keeping this as a static array for now — later could be moved to a
     * DB table so admins can hide/reorder without a code push.
     */
    public static function catalog()
    {
        return [
            'sales' => [
                'title' => 'Sales & Revenue',
                'icon'  => 'fa-chart-line',
                'reports' => [
                    ['key' => 'lfl-sales',             'name' => 'Like-for-Like Sales',   'icon' => 'fa-calendar-check',     'action' => 'ReportController@lflSalesReport',            'desc' => 'Pick any day or range — all stores vs the same weekday last year, $ and % change, CSV export.', 'admin_only' => true],
                    ['key' => 'revenue-drivers',       'name' => 'Revenue Drivers',       'icon' => 'fa-bullseye',           'action' => 'ReportController@revenueDrivers',            'desc' => 'Revenue = Traffic x Conversion x AOV + product mix. Fills in what the ERP can measure, flags what is not tracked yet.', 'admin_only' => true],
                    ['key' => 'sales-by-hour',         'name' => 'Sales by Hour',         'icon' => 'fa-clock',              'action' => 'ReportController@salesByHour',                'desc' => 'Revenue by hour of day x day of week, any date range, per store or all stores.', 'admin_only' => true],
                    ['key' => 'profit-loss',           'name' => 'Profit / Loss Report',  'icon' => 'fa-balance-scale',      'action' => 'ReportController@getProfitLoss',              'desc' => 'Full P&L by date range.', 'admin_only' => true],
                    ['key' => 'sale-report',           'name' => 'Product Sell Report',   'icon' => 'fa-receipt',            'action' => 'ReportController@saleReport',                 'desc' => 'Revenue by product.', 'admin_only' => true],
                    ['key' => 'sales-by-item',         'name' => 'Sales by Item (Cost & Margin)', 'icon' => 'fa-tags',       'action' => 'ReportController@salesByItemCostMargin',      'desc' => 'Sell report with cost + margin.', 'admin_only' => true],
                    ['key' => 'sales-rep',             'name' => 'Sales Representative Report', 'icon' => 'fa-user-tie',     'action' => 'ReportController@getSalesRepresentativeReport','desc' => 'Sales by sales rep.', 'admin_only' => true],
                    ['key' => 'sell-payment',          'name' => 'Sell Payment Report',   'icon' => 'fa-money-check',        'action' => 'ReportController@sellPaymentReport',          'desc' => 'Payments against sells.', 'admin_only' => true],
                    ['key' => 'purchase-sell',         'name' => 'Purchase & Sale',       'icon' => 'fa-exchange-alt',       'action' => 'ReportController@getPurchaseSell',            'desc' => 'Purchase vs sell summary.', 'admin_only' => true],
                    ['key' => 'archer-performance',    'name' => 'Archer x Nivessa Performance', 'icon' => 'fa-video',        'action' => 'ReportController@archerPerformance',          'desc' => 'IG follower growth + reach, and website orders before vs during his campaign.', 'admin_only' => true],
                ],
            ],
            'inventory' => [
                'title' => 'Inventory',
                'icon'  => 'fa-warehouse',
                'reports' => [
                    ['key' => 'reorder',               'name' => 'Weekly Reorder',        'icon' => 'fa-redo',               'action' => 'ReorderController@index',                     'desc' => 'This week\'s AMS/RedEye order per store and format, by genre. Enter bin counts, export, paste into AMS.'],
                    ['key' => 'inventory-check-assistant', 'name' => 'Inventory Check Assistant', 'icon' => 'fa-magic',          'action' => 'InventoryCheckController@index',              'desc' => 'Unified reorder: most sold, fast sellers, empty tabs + AMS export.'],
                    ['key' => 'pos-requests',          'name' => 'POS Requests',          'icon' => 'fa-search-minus',       'action' => 'PosSearchRequestController@index',            'desc' => 'Searches at the register that came back empty — what customers asked for that we don\'t carry.'],
                    ['key' => 'stock-report',          'name' => 'Stock Report',          'icon' => 'fa-boxes',              'action' => 'ReportController@getStockReport',             'desc' => 'Stock on hand by location.'],
                    ['key' => 'stock-details',         'name' => 'Stock Details',         'icon' => 'fa-box-open',           'action' => 'ReportController@getStockDetails',            'desc' => 'Line-level stock details.'],
                    ['key' => 'stock-adjustment',      'name' => 'Stock Adjustment Report', 'icon' => 'fa-sliders-h',        'action' => 'ReportController@getStockAdjustmentReport',   'desc' => 'Stock adjustments history.'],
                    ['key' => 'stock-by-sell-price',   'name' => 'Stock by Sell Price',   'icon' => 'fa-dollar-sign',        'action' => 'ReportController@getStockBySellingPrice',     'desc' => 'Stock valued at selling price.'],
                    ['key' => 'inventory-aging',       'name' => 'Inventory Aging Summary','icon' => 'fa-hourglass-half',    'action' => 'ReportController@inventoryAgingSummary',      'desc' => 'Aging buckets of inventory.'],
                    ['key' => 'inventory-valuation-detail',  'name' => 'Inventory Valuation Detail',  'icon' => 'fa-coins', 'action' => 'ReportController@inventoryValuationDetail',  'desc' => 'Line-level valuation.'],
                    ['key' => 'inventory-valuation-summary', 'name' => 'Inventory Valuation Summary', 'icon' => 'fa-chart-pie','action' => 'ReportController@inventoryValuationSummary', 'desc' => 'Totals by category/brand.'],
                    ['key' => 'abc-inventory',         'name' => 'Markdown List', 'icon' => 'fa-tags',  'action' => 'ReportController@abcInventoryClassification', 'desc' => 'Slow movers to mark down 30% to clear, by genre and store.'],
                    ['key' => 'abc-import',            'name' => 'ABC Import',            'icon' => 'fa-upload',             'action' => 'AbcImportController@index',                   'desc' => 'Upload monthly sales-based ABC CSV.'],
                    ['key' => 'landed-cost-summary',   'name' => 'Landed Cost Summary',   'icon' => 'fa-shipping-fast',      'action' => 'ReportController@landedCostSummary',          'desc' => 'Landed cost rollup.'],
                    ['key' => 'stock-expiry',          'name' => 'Stock Expiry',          'icon' => 'fa-calendar-times',     'action' => 'ReportController@getStockExpiryReport',       'desc' => 'Items nearing expiry.'],
                    ['key' => 'dead-stock',            'name' => 'Dead Stock',            'icon' => 'fa-snowflake',          'action' => 'ReportController@deadStockReport',            'desc' => 'Items on hand that haven\'t sold in X days.'],
                    ['key' => 'old-stock-plan',        'name' => 'Old Stock Plan',        'icon' => 'fa-hourglass-end',      'action' => 'OldStockPlanController@index',                'desc' => '6+ months unsold by section per store: put online, mark down, bargain bin.'],
                    ['key' => 'selling-below-cost',    'name' => 'Selling Below Cost',    'icon' => 'fa-arrow-down',         'action' => 'ReportController@sellingBelowCostReport',     'desc' => 'Items whose sell price is currently below what we paid.'],
                    ['key' => 'underpriced-sealed',    'name' => 'Underpriced Sealed',    'icon' => 'fa-tag',                'action' => 'UnderpricedSealedReportController@index',     'desc' => 'In-stock sealed items at Pico + Hollywood priced under our own sales, distributor cost, what we paid or Discogs. Suggested price, $ gap, CSV + print to walk the floor.', 'admin_only' => true],
                ],
            ],
            'products' => [
                'title' => 'Products',
                'icon'  => 'fa-compact-disc',
                'reports' => [
                    ['key' => 'item-transaction-history', 'name' => 'Item Transaction History', 'icon' => 'fa-history',       'action' => 'ReportController@itemTransactionHistory',     'desc' => 'All movement for a single item.'],
                    ['key' => 'items-report',          'name' => 'Items Report',          'icon' => 'fa-list-alt',           'action' => 'ReportController@itemsReport',                'desc' => 'Item-level report.'],
                    ['key' => 'trending-products',     'name' => 'Trending Products',     'icon' => 'fa-fire',               'action' => 'ReportController@getTrendingProducts',        'desc' => 'What\'s moving.'],
                    ['key' => 'product-purchase',      'name' => 'Product Purchase Report','icon' => 'fa-shopping-cart',     'action' => 'ReportController@getproductPurchaseReport',   'desc' => 'Purchase by product.'],
                    ['key' => 'purchases-by-item-vendor', 'name' => 'Purchases by Item/Vendor', 'icon' => 'fa-truck-loading',  'action' => 'ReportController@purchasesByItemVendor',      'desc' => 'Purchases grouped by vendor.'],
                    ['key' => 'po-vs-received',        'name' => 'PO vs Received',        'icon' => 'fa-check-double',       'action' => 'ReportController@purchaseOrderVsReceived',    'desc' => 'POs against received quantities.'],
                    ['key' => 'category-report',       'name' => 'Category Sales Report', 'icon' => 'fa-tags',               'action' => 'ReportController@categorySalesReport',        'desc' => 'Sales by category.', 'admin_only' => true],
                ],
            ],
            'reconciliation' => [
                'title' => 'Reconciliation & Channels',
                'icon'  => 'fa-balance-scale',
                'reports' => [
                    ['key' => 'clover-eod',            'name' => 'Daily Cash Reconciliation', 'icon' => 'fa-balance-scale',  'action' => 'SellPosController@recentSalesFeed',            'desc' => 'Per-cashier reconciliation lives on the live feed now — ERP vs Clover + drawer math + ✓ sign-off.', 'admin_only' => true],
                    ['key' => 'whatnot-seller',        'name' => 'Whatnot',               'icon' => 'fa-tv',                 'action' => 'WhatnotSellerController@dashboard',           'desc' => "Golden's Whatnot sales, pricing vs sticker, and pay.", 'admin_only' => true],
                    ['key' => 'sales-by-channel',      'name' => 'Sales by Channel',      'icon' => 'fa-stream',             'action' => 'ReportController@salesByChannel',             'desc' => 'Revenue + gross profit per location & channel.', 'admin_only' => true],
                    ['key' => 'channel-profit',        'name' => 'Profit by Channel',     'icon' => 'fa-chart-bar',          'action' => 'ChannelProfitController@index',               'desc' => 'Stores vs website vs Discogs vs Whatnot by month: COGS, margin, fees, Whatnot per show.', 'admin_only' => true],
                    ['key' => 'discogs-sales',         'name' => 'Discogs Sales',         'icon' => 'fa-record-vinyl',       'action' => 'ReportController@discogsReport',              'desc' => 'Discogs revenue, profit, daily + top items.', 'admin_only' => true],
                    ['key' => 'ebay-sales',            'name' => 'eBay Sales',            'icon' => 'fa-gavel',              'action' => 'ReportController@ebayReport',                 'desc' => 'eBay revenue, profit, daily + top items.', 'admin_only' => true],
                    ['key' => 'register-report',       'name' => 'Register Report',       'icon' => 'fa-cash-register',      'action' => 'ReportController@getRegisterReport',          'desc' => 'Register activity + close-outs.', 'admin_only' => true],
                    ['key' => 'cash-deposits',         'name' => 'Cash Deposits',         'icon' => 'fa-envelope',           'action' => 'CashDepositsReportController@index',          'desc' => 'Safe-drop log — deposit # + cashier, time, amount per envelope.', 'admin_only' => true],
                    ['key' => 'tax-report',            'name' => 'Tax Report',            'icon' => 'fa-percent',            'action' => 'ReportController@getTaxReport',               'desc' => 'Tax collected summary.', 'admin_only' => true],
                    ['key' => 'tax-details',           'name' => 'Tax Details',           'icon' => 'fa-file-invoice',       'action' => 'ReportController@getTaxDetails',              'desc' => 'Tax line-level detail.', 'admin_only' => true],
                ],
            ],
            'people' => [
                'title' => 'People',
                'icon'  => 'fa-users',
                'reports' => [
                    ['key' => 'employee-leaderboard',  'name' => 'Daily Store Dashboard',  'icon' => 'fa-trophy',             'action' => 'ReportController@employeeLeaderboard',        'desc' => 'Live store KPIs (revenue vs goal, LFL, tx, ATV) plus staff ranked by $ / hour.', 'admin_only' => true],
                    ['key' => 'payroll',               'name' => 'Payroll Calculator',    'icon' => 'fa-calculator',         'action' => 'PayrollController@index',                    'desc' => 'Bi-weekly pay run: time clock (or Clover) hours + CA overtime + late flags vs Sling + sales & listing commission + QuickBooks entry.', 'admin_only' => true],
                    ['key' => 'pay-change-signatures', 'name' => 'Pay Change Signatures', 'icon' => 'fa-file-signature',     'action' => 'StaffNoticeController@index',                'desc' => 'Who has e-signed the commission change message, and when.', 'admin_only' => true],
                    ['key' => 'timecards',             'name' => 'Timecards',             'icon' => 'fa-user-clock',         'action' => 'TimeClockController@timecards',               'desc' => 'Phone time clock punches: hours by person, missing clock-outs, punches not verified at the store, fix a punch with a reason, CSV.', 'admin_only' => true],
                    ['key' => 'time-clock-settings',   'name' => 'Time Clock Settings',   'icon' => 'fa-mobile-alt',         'action' => 'TimeClockController@settingsPage',            'desc' => 'Staff PINs, remembered phones, store location + Wi-Fi for the /clock page, QR codes to print.', 'admin_only' => true],
                    ['key' => 'employee-productivity', 'name' => 'Employee Productivity', 'icon' => 'fa-user-clock',         'action' => 'ReportController@productEntryProductivity',   'desc' => 'Products priced + purchases entered.'],
                    ['key' => 'employee-listing',      'name' => 'Employee Listing Report', 'icon' => 'fa-tags',             'action' => 'EmployeeListingReportController@index',       'desc' => 'Per store: what each employee listed by category / sub-category — item count, $ value, and total.'],
                    ['key' => 'revenue-by-employee-barcoding', 'name' => 'Revenue by Employee (Barcoded)', 'icon' => 'fa-barcode', 'action' => 'ReportController@revenueByEmployeeBarcoding', 'desc' => 'Items each employee barcoded that sold + the revenue they generated.'],
                    ['key' => 'help-searches',         'name' => 'Handbook Searches',     'icon' => 'fa-search',             'action' => 'HelpReportController@index',                  'desc' => 'What employees look up in the handbook + zero-result queries.', 'admin_only' => true],
                    ['key' => 'erp-searches',          'name' => 'Search ERP Searches',   'icon' => 'fa-search',             'action' => 'HelpReportController@erpSearches',            'desc' => 'What people type in the Search ERP box, how often, and what they opened.', 'admin_only' => true],
                    ['key' => 'customer-wants',        'name' => 'Customer Wants',        'icon' => 'fa-heart',              'action' => 'CustomerWantController@index',                'desc' => 'Call-me-when-it-comes-in list.'],
                    ['key' => 'customer-groups',       'name' => 'Customer Groups Report','icon' => 'fa-users-cog',          'action' => 'ReportController@getCustomerGroup',           'desc' => 'Sales by customer group.', 'admin_only' => true],
                    ['key' => 'supplier-customer',     'name' => 'Supplier & Customer Report', 'icon' => 'fa-handshake',     'action' => 'ReportController@getCustomerSuppliers',       'desc' => 'Supplier + customer rollup.'],
                    ['key' => 'store-credit-log',      'name' => 'Store Credit Log',      'icon' => 'fa-wallet',             'action' => 'StoreCreditLogController@index',             'desc' => 'Every store credit issued to customers, by employee — flags credits given without a buy-from-customer purchase form.', 'admin_only' => true],
                ],
            ],
            'operations' => [
                'title' => 'Operations',
                'icon'  => 'fa-tools',
                'reports' => [
                    ['key' => 'cash-flow',             'name' => 'Cash Flow',             'icon' => 'fa-university',         'action' => 'ReportController@cashFlowReport',             'desc' => 'Live bank balances + QB cash flow statement.', 'admin_only' => true],
                    ['key' => 'expense-report',        'name' => 'Expense Report',        'icon' => 'fa-receipt',            'action' => 'ReportController@getExpenseReport',           'desc' => 'Expenses by category.'],
                    ['key' => 'purchase-payment',      'name' => 'Purchase Payment Report', 'icon' => 'fa-hand-holding-usd', 'action' => 'ReportController@purchasePaymentReport',      'desc' => 'Payments against purchases.'],
                    ['key' => 'activity-log',          'name' => 'Activity Log',          'icon' => 'fa-stream',             'action' => 'ReportController@activityLog',                'desc' => 'System activity audit trail.'],
                    ['key' => 'outside-logins',        'name' => 'Outside-Store Logins',  'icon' => 'fa-map-marker-alt',     'action' => 'ReportController@outsideLoginsReport',        'desc' => 'Logins from IPs the stores don\'t normally use — possible off-site or unauthorized access.', 'admin_only' => true],
                ],
            ],
        ];
    }

    /** Flat list of all reports keyed by key, for quick lookups. */
    public static function catalogFlat()
    {
        $flat = [];
        foreach (self::catalog() as $section_key => $section) {
            foreach ($section['reports'] as $r) {
                $r['section'] = $section_key;
                $r['section_title'] = $section['title'];
                $flat[$r['key']] = $r;
            }
        }
        return $flat;
    }

    public function index(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $user_id = auth()->user()->id;

        // Favorites are the per-user sidebar pins (JSON sidecar, no migration) so
        // starring a report here also drops it into the left-menu FAVORITES group.
        // We match a report's resolved URL against the pinned URLs.
        $pinnedUrls = [];
        foreach (SidebarFavoriteController::forUser($business_id, $user_id) as $f) {
            if (!empty($f['url'])) {
                $pinnedUrls[$f['url']] = true;
            }
        }

        // Filter out admin_only entries for non-admins. Aggregated-sales /
        // revenue-rollup reports (Profit/Loss, Tax Report, Sales Rep, Whatnot,
        // Clover EOD, etc.) carry the flag — staff get every other report.
        // Sarah 2026-04-28: "everyone needs access to all reports EXCEPT for
        // aggregated sales that is admin only."
        $is_admin = $this->businessUtil->is_admin(auth()->user());
        $catalog = self::catalog();
        if (!$is_admin) {
            foreach ($catalog as $section_key => &$section) {
                $section['reports'] = array_values(array_filter(
                    $section['reports'],
                    function ($r) { return empty($r['admin_only']); }
                ));
            }
            unset($section);
            // Drop empty sections so we don't render empty headers.
            $catalog = array_filter($catalog, function ($s) { return !empty($s['reports']); });
        }
        $flat = self::catalogFlat();

        // Resolve each report's URL once so we can both mark stars (favorite_keys)
        // and build the Favorites section from the pinned-URL set.
        $keyByUrl = [];
        $favorite_keys = [];
        foreach ($flat as $k => $r) {
            try {
                $u = action($r['action']);
            } catch (\Throwable $e) {
                continue;
            }
            $keyByUrl[$u] = $k;
            if (!empty($pinnedUrls[$u])) {
                $favorite_keys[] = $k;
            }
        }

        // Build favorites list preserving the user's pin order; skip unknown OR
        // admin_only keys for non-admins so a previously-pinned admin report
        // doesn't render an unauthorized card.
        $favorites = [];
        foreach (array_keys($pinnedUrls) as $u) {
            if (!isset($keyByUrl[$u])) continue; // a pinned link that isn't a report
            $k = $keyByUrl[$u];
            if (!isset($flat[$k])) continue;
            if (!$is_admin && !empty($flat[$k]['admin_only'])) continue;
            $favorites[] = $flat[$k];
        }

        return view('report.reports_hub')->with(compact('catalog', 'favorites', 'favorite_keys'));
    }

    public function toggleFavorite(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $user_id = auth()->user()->id;
        $report_key = $request->input('report_key');

        if (empty($report_key) || !isset(self::catalogFlat()[$report_key])) {
            return response()->json(['ok' => false, 'msg' => 'Unknown report key'], 400);
        }
        if (!\Schema::hasTable('user_report_favorites')) {
            return response()->json(['ok' => false, 'msg' => 'Migration not yet run'], 500);
        }

        $existing = DB::table('user_report_favorites')
            ->where('user_id', $user_id)
            ->where('report_key', $report_key)
            ->first();

        if ($existing) {
            DB::table('user_report_favorites')->where('id', $existing->id)->delete();
            return response()->json(['ok' => true, 'favorited' => false]);
        }

        DB::table('user_report_favorites')->insert([
            'user_id' => $user_id,
            'business_id' => $business_id,
            'report_key' => $report_key,
            'sort_order' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        return response()->json(['ok' => true, 'favorited' => true]);
    }
}
