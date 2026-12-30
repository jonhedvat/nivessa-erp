<?php

namespace App\Http\Controllers;

use App\Brands;
use App\Business;
use App\BusinessLocation;
use App\Category;
use App\Media;
use App\ManualItemPriceRule;
use App\Product;
use App\ProductVariation;
use App\PurchaseLine;
use App\SellingPriceGroup;
use App\TaxRate;
use App\TransactionSellLine;
use App\Unit;
use App\Utils\ModuleUtil;
use App\Utils\ProductUtil;
use App\Variation;
use App\VariationGroupPrice;
use App\VariationLocationDetails;
use App\VariationTemplate;
use App\Warranty;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Milon\Barcode\DNS1D;
use Illuminate\Support\Str;
use Mpdf\Mpdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Yajra\DataTables\Facades\DataTables;
use App\Exports\ProductsExport;
use App\Services\DiscogsService;
use App\Services\ArtistTitleAutocompleteService;
use App\Transaction;
use Excel;
use ZipArchive;
use Illuminate\Support\Facades\Validator;
use App\Services\EbayService;

class ProductController extends Controller
{
    /** 7" / 45s minimum shelf price (Sarah 2026-11-17; $3 -> $5: under $5 sold ~10% vs ~17% at $5-6). */
    const SEVEN_INCH_MIN_PRICE = 5.00;
    const SEVEN_INCH_CATEGORY = '/7"|7 inch|45 ?rpm|\\b45s\\b/i';

    /** Media grades staff can pick, in Discogs' wording (plus Sealed). */
    const MEDIA_GRADES = ['Sealed', 'Mint (M)', 'Near Mint (NM or M-)', 'Very Good Plus (VG+)', 'Very Good (VG)', 'Good Plus (G+)', 'Good (G)', 'Fair (F)', 'Poor (P)'];

    /**
     * Sarah 2026-12-02: when the ERP raises a price to what our store sells it
     * for, scale it by the copy's record + jacket grade. Our sold copies are
     * counted as VG+ (1.0); worse copies get less, NM / Mint records more
     * (Sarah 2026-12-02, high-grade Isaac Hayes). Ungraded counts as VG+.
     */
    const MEDIA_GRADE_FACTOR = ['M' => 1.4, 'NM' => 1.25, 'VG+' => 1.0, 'VG' => 0.75, 'G+' => 0.55, 'G' => 0.45, 'F' => 0.25, 'P' => 0.2];
    const SLEEVE_GRADE_FACTOR = ['M' => 1.0, 'NM' => 1.0, 'VG+' => 1.0, 'VG' => 0.9, 'G+' => 0.8, 'G' => 0.75, 'F' => 0.65, 'P' => 0.6, 'GENERIC' => 0.75, 'NOCOVER' => 0.6];

    /** "Very Good Plus (VG+)" / "vg+" / "Near Mint (NM or M-)" / "No Cover" -> "VG+" / "VG+" / "NM" / "NOCOVER"; '' when unknown. */
    public static function gradeCode($grade)
    {
        $g = strtoupper(trim((string) $grade));
        if ($g === '') return '';
        if (strpos($g, 'SEAL') !== false) return 'SEALED';
        if (strpos($g, 'GENERIC') !== false) return 'GENERIC';
        if (preg_match('/NO\s*COVER|NOCOVER/', $g)) return 'NOCOVER';
        if (preg_match('/\(([^)]*)\)/', $g, $m)) $g = trim($m[1]);
        if (preg_match('/^(NM|M-)\b/', $g) || strpos($g, 'NEAR MINT') !== false) return 'NM';
        if (preg_match('/^(M|MINT)$/', $g)) return 'M';
        if (preg_match('/^VG\s*\+$|^VERY GOOD PLUS$/', $g)) return 'VG+';
        if (preg_match('/^VG$|^VERY GOOD$/', $g)) return 'VG';
        if (preg_match('/^G\s*\+$|^GOOD PLUS$/', $g)) return 'G+';
        if (preg_match('/^G$|^GOOD$/', $g)) return 'G';
        if (preg_match('/^F$|^FAIR$/', $g)) return 'F';
        if (preg_match('/^P$|^POOR$/', $g)) return 'P';
        return '';
    }

    /** Staff graded the record VG+ / NM / Mint (not sealed, not blank). */
    public static function gradeSkipsLowestCap($grade)
    {
        return in_array(self::gradeCode($grade), ['VG+', 'NM', 'M'], true);
    }

    /** Discogs grade estimates above this are always capped at 3x the cheapest copy listed. */
    const DISCOGS_CAP_ALL_GRADES_OVER = 100;

    /**
     * Discogs' estimate for a grade, held to 3x the cheapest copy listed.
     * VG+ / NM / Mint copies skip the cap up to $100 (Hot Buttered Soul VG+
     * $30.99, not $5.97). Over $100 every grade is capped (Sarah 2026-12-24:
     * The Goonies NM came out at $361 with 15 for sale from $49.99).
     */
    public static function capDiscogsValue($val, $lowest, $grade)
    {
        if ($val === null || !($lowest > 0)) {
            return $val;
        }
        if (self::gradeSkipsLowestCap($grade) && $val <= self::DISCOGS_CAP_ALL_GRADES_OVER) {
            return $val;
        }
        return min($val, round($lowest * 3, 2));
    }

    /** Price multiplier for a copy's media + sleeve grade vs a VG+ copy (1.0 = no change). */
    public static function gradePriceFactor($media, $sleeve = null)
    {
        $m = self::MEDIA_GRADE_FACTOR[self::gradeCode($media)] ?? 1.0;
        $s = self::SLEEVE_GRADE_FACTOR[self::gradeCode($sleeve)] ?? 1.0;
        return round($m * $s, 4);
    }

    /** Short label for notes: "VG record, G+ sleeve"; "" when the grade doesn't change the price. */
    /** Short grade for display: "VG+", or the raw text if it isn't a Discogs grade. */
    public static function gradeShort($grade)
    {
        $raw = trim((string) $grade);
        if ($raw === '') return '';
        $code = self::gradeCode($raw);
        if ($code === 'NOCOVER') return 'No cover';
        if ($code === 'GENERIC') return 'Generic';
        if ($code === 'SEALED') return 'Sealed';
        return $code !== '' ? $code : $raw;
    }

    /** "Media VG+ · Sleeve VG" label for product lists/modals; '' when ungraded. */
    public static function gradeBadgeHtml($media, $sleeve = null)
    {
        $m = self::gradeShort($media);
        $s = self::gradeShort($sleeve);
        if ($m === '' && $s === '') return '';
        $parts = [];
        if ($m !== '') $parts[] = 'Media <b>' . e($m) . '</b>';
        if ($s !== '') $parts[] = 'Sleeve <b>' . e($s) . '</b>';
        return '<span class="label" style="background:#eef2ff;color:#3730a3;font-weight:normal;font-size:11px;white-space:nowrap;">'
            . implode(' &middot; ', $parts) . '</span>';
    }

    public static function gradeLabel($media, $sleeve = null)
    {
        $parts = [];
        $mc = self::gradeCode($media);
        $sc = self::gradeCode($sleeve);
        if ($mc !== '' && (self::MEDIA_GRADE_FACTOR[$mc] ?? 1.0) != 1.0) $parts[] = $mc . ' record';
        if ($sc !== '' && (self::SLEEVE_GRADE_FACTOR[$sc] ?? 1.0) < 1.0) {
            $parts[] = $sc === 'GENERIC' ? 'generic sleeve' : ($sc === 'NOCOVER' ? 'no cover' : $sc . ' sleeve');
        }
        return implode(', ', $parts);
    }

    // Sarah 2026-11-17: minimum price per "Category > Subcategory" for Mass
    // Add (Discogs rows + eBay/AI Bulk Entry). From diag-price-floor.yml:
    // items priced under these sold no better in 90 days (usually worse), so
    // anything lower is raised to the floor. "Category > *" = every sub.
    // Keys are compared lowercased with everything but letters/digits removed.
    const CATEGORY_PRICE_FLOORS = [
        'DVD > Horror' => 8, 'DVD > Action/Adventure' => 10, 'DVD > Comedy' => 8,
        'DVD > Drama' => 8, 'DVD > Thriller' => 8,
        'VHS > *' => 8,
        'Vinyl - Used > Rock' => 10, 'Vinyl - Used > Jazz' => 10, 'Vinyl - Used > R&B, Soul & Funk' => 8,
        'Vinyl - Used > Hip Hop LPs' => 10, 'Vinyl - Used > Electronic/Dance' => 6, 'Vinyl - Used > Pop' => 10,
        'Vinyl - Used > Folk' => 10, 'Vinyl - Used > Classical' => 10, 'Vinyl - Used > Blues' => 10,
        'Vinyl - Used > Country' => 10, 'Vinyl - Used > Latin' => 5,
        'CD - Used > Rock' => 6, 'CD - Used > Hip-Hop' => 8, 'CD - Used > Pop' => 8,
        'CD - Used > R&B, Soul, and Funk' => 8, 'CD - Used > Electronic/Dance' => 8, 'CD - Used > Soundtracks' => 8,
        'Cassettes - Used > Rock' => 10,
        'Books > Comic Books' => 5,
        // Sarah 2026-11-19: every sealed CD is at least $12. Sealed vinyl: no floor.
        'CD - Sealed > *' => 12,
    ];

    private static function floorKey($s)
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower((string) $s));
    }

    /** Floor for a "Category > Subcategory" label (or cat + sub names), or null. */
    public static function categoryPriceFloor($cat, $sub = null)
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (self::CATEGORY_PRICE_FLOORS as $label => $floor) {
                $parts = array_map('trim', explode(' > ', $label, 2));
                $map[self::floorKey($parts[0]) . '|' . ($parts[1] === '*' ? '*' : self::floorKey($parts[1]))] = (float) $floor;
            }
        }
        if ($sub === null && strpos((string) $cat, ' > ') !== false) {
            [$cat, $sub] = array_map('trim', explode(' > ', $cat, 2));
        }
        $c = self::floorKey($cat);
        if ($c === '') return null;
        $s = self::floorKey($sub);
        return $map[$c . '|' . $s] ?? $map[$c . '|*'] ?? null;
    }

    /** Minimum price for a row: category floor, and $3 for 7"/45s. */
    public static function massAddMinPrice($cat, $sub = null)
    {
        $min = self::categoryPriceFloor($cat, $sub);
        if (preg_match(self::SEVEN_INCH_CATEGORY, trim($cat . ' ' . $sub))) {
            $min = max((float) $min, self::SEVEN_INCH_MIN_PRICE);
        }
        return $min ?: null;
    }
    // Sarah 2026-11-17: nothing for sale on Discogs = price at $1 per want
    // (Ariana Grande Positions deluxe went out at $175; 450 wants, 0 listed = $450).
    const SCARCE_PER_WANT = 1.00;
    const SCARCE_MIN_WANTS = 25;

    /**
     * All Utils instance.
     *
     */
    protected $productUtil;
    protected $moduleUtil;
    protected $transactionUtil;

    private $barcode_types;

    private EbayService $ebayService;
    private DiscogsService $discogsService;
    private ?DiscogsService $discogsServiceForRequest = null;

    /**
     * Constructor
     *
     * @param ProductUtils $product
     * @return void
     */
    public function __construct(ProductUtil $productUtil, ModuleUtil $moduleUtil, EbayService $ebayService, DiscogsService $discogsService)
    {
        $this->productUtil = $productUtil;
        $this->moduleUtil = $moduleUtil;
        $this->ebayService = $ebayService;
        $this->discogsService = $discogsService;

        //barcode types
        $this->barcode_types = $this->productUtil->barcode_types();
    }

    /**
     * DiscogsService bound to the current request's business.
     *
     * The constructor-injected instance resolves before the session business
     * is reliably available, so it can end up with no token and report
     * "Discogs API token not configured" even when the token is saved in
     * Business Settings > Integrations. Build it lazily instead.
     */
    private function discogs(): DiscogsService
    {
        if (empty($this->discogsServiceForRequest)) {
            $business_id = request()->session()->get('user.business_id')
                ?? (auth()->user()->business_id ?? null);
            $this->discogsServiceForRequest = new DiscogsService($business_id);
        }
        return $this->discogsServiceForRequest;
    }
    
    /**
     * Get business_id safely from session or user
     *
     * @return int
     */
    protected function getBusinessId()
    {
        // Use same pattern as other controllers (HomeController, SellPosController, etc.)
        return request()->session()->get('user.business_id');
    }
    
    /**
     * Get session value safely
     *
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    protected function getSessionValue($key, $default = null)
    {
        // Use same pattern as other controllers
        return request()->session()->get($key, $default);
    }

    /**
     * Display a listing of the resource.
     *
     * @return Response
     */
    public function index()
    {
        if (!auth()->user()->can('product.view') && !auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = $this->getBusinessId();
        $selling_price_group_count = SellingPriceGroup::countSellingPriceGroups($business_id);
        $is_woocommerce = $this->moduleUtil->isModuleInstalled('Woocommerce');

        if (request()->ajax()) {
            //Filter by location
            $location_id = request()->get('location_id', null);
            $permitted_locations = auth()->user()->permitted_locations();

            // Sarah 2026-05-18: cache the all-time sold-totals aggregate
            // for 5 minutes. The subquery used to materialize every row
            // of transaction_sell_lines on every filter click which was
            // tanking /products at 50k+ products. The cache is keyed per
            // business so it stays correct on multi-tenant; cashier sales
            // become visible after at most 5 min.
            $soldTotalsMap = \Cache::remember(
                'products_index_sold_totals:' . $business_id,
                300,
                function () use ($business_id) {
                    return DB::table('transaction_sell_lines as tsl')
                        ->join('transactions as t', 'tsl.transaction_id', '=', 't.id')
                        ->where('t.business_id', $business_id)
                        ->where('t.type', 'sell')
                        ->where('t.status', 'final')
                        ->select('tsl.product_id', DB::raw('SUM(tsl.quantity) as total_sold_qty'))
                        ->groupBy('tsl.product_id')
                        ->pluck('total_sold_qty', 'product_id')
                        ->toArray();
                }
            );

            // Map of product_id => name of the user who last edited it, read from
            // the latest activity_log row per product (logged in update()). Built
            // as a single grouped query rather than joined into the main query so
            // the 50k+ product list stays fast. Products never edited since this
            // shipped won't appear here and fall back to the creator below.
            //
            // Cached 5 min per business (same pattern/tradeoff as the sold-totals
            // aggregate above): this grouped scan of the whole activity_log ran on
            // EVERY filter click / page change / search keystroke and was a big
            // part of what made /products slow. A just-edited product's "updated
            // by" name now lags at most 5 min, which is fine for a display column.
            $updatedByMap = \Cache::remember(
                'products_index_updated_by:' . $business_id,
                300,
                function () {
                    $latestProductActivity = DB::table('activity_log')
                        ->select('subject_id', DB::raw('MAX(id) as max_id'))
                        ->where('subject_type', 'App\\Product')
                        ->whereNotNull('causer_id')
                        ->groupBy('subject_id');

                    return DB::table('activity_log as al')
                        ->joinSub($latestProductActivity, 'la', 'al.id', '=', 'la.max_id')
                        ->leftJoin('users as au', 'al.causer_id', '=', 'au.id')
                        ->select('al.subject_id', DB::raw("TRIM(CONCAT(COALESCE(au.first_name, ''), ' ', COALESCE(au.last_name, ''))) as updated_by_name"))
                        ->pluck('updated_by_name', 'subject_id')
                        ->toArray();
                }
            );

            // Sarah 2026-08-16: this query used to JOIN variations +
            // variation_location_details and GROUP BY products.id so it could
            // SUM/MIN/MAX stock and prices. At 140k products that made every
            // request — including every search keystroke — scan the whole
            // catalog three times: DataTables asks for an unfiltered count and
            // a filtered count, and yajra has to wrap a grouped query in
            // "select count(*) from (<the whole thing>)" for each. Searching
            // took 5-9s.
            //
            // The joins are now gone and the aggregates are scalar subselects
            // (below). That matters because MySQL only evaluates the select
            // list for rows that survive WHERE and LIMIT, so the subselects run
            // for the ~100 rows actually on screen instead of all 140k. Without
            // GROUP BY, both counts become a plain count over products.
            $query = Product::query()
                ->leftJoin('brands', 'products.brand_id', '=', 'brands.id')
                ->join('units', 'products.unit_id', '=', 'units.id')
                ->leftJoin('categories as c1', 'products.category_id', '=', 'c1.id')
                ->leftJoin('categories as c2', 'products.sub_category_id', '=', 'c2.id')
                ->leftJoin('tax_rates', 'products.tax', '=', 'tax_rates.id')
                ->leftJoin('users as u', 'products.created_by', '=', 'u.id')
                ->where('products.business_id', $business_id)
                ->where('products.type', '!=', 'modifier');
            // There is deliberately no "has a live variation" clause here.
            // The old query reached variations through an inner join, so it
            // implicitly hid products whose variations were all soft-deleted,
            // and this first shipped with a whereExists() to reproduce that.
            // That was a mistake: MySQL rewrote the EXISTS into a LooseScan
            // semi-join and made variations the driving table, scanning ~116k
            // rows and then filesorting them, which lost the index-ordered scan
            // on products(business_id, created_at) that ORDER BY needs. Same
            // query, measured on production: 2306ms with the clause, 3ms
            // without.
            //
            // Dropping it is safe because the set it excluded is empty — zero
            // products in this business have no live variation. Should one ever
            // appear it now shows up with blank price and stock rather than
            // vanishing from the list, which is the better failure anyway.

            // Stock is summed over the locations this user may see, narrowed
            // further when the list is filtered to one location — same rules the
            // old vld join encoded, just expressed inside the subselect.
            $locationNames = DB::table('business_locations')->where('business_id', $business_id)->pluck('name', 'id')->all();
            // Distributor prices per row, cheapest first, keyed by supplier.
            // $key given => that supplier's cell HTML instead.
            $supplierPriceCache = [];
            // Distributor costs only for people allowed to see costs (same
            // permission as Purchase Price); everyone else gets blank cells
            // and the columns are left out of their table (Sarah, 2026-10-20).
            $canSeeCost = auth()->user()->can('view_purchase_price');
            $supplierPricesFor = function ($row, $key = null) use (&$supplierPriceCache, $business_id, $canSeeCost) {
                if (!$canSeeCost) { return $key === null ? [] : ''; }
                $id = (int) $row->id;
                if (!array_key_exists($id, $supplierPriceCache)) {
                    try {
                        $list = app(\App\Services\InventoryCheckService::class)
                            ->allSupplierPrices($business_id, $row->artist ?? null, $row->product ?? null, $row->category ?? null, $row->sku ?? null);
                    } catch (\Throwable $e) { $list = []; }
                    $byKey = [];
                    foreach ($list as $p) {
                        if ((float) ($p['cost'] ?? 0) <= 0 || isset($byKey[$p['supplier_key']])) continue;
                        // Usable = not sold out at the supplier and checked in
                        // the last 3 days (Sarah 10/8: prices change daily).
                        $ts = !empty($p['checked_at']) ? strtotime((string) $p['checked_at']) : 0;
                        $p['_stale'] = !$ts || $ts < time() - 3 * 86400;
                        $p['_soldout'] = ($p['in_stock'] ?? null) === false;
                        $p['_asof'] = $ts ? date('n/j', $ts) : '?';
                        $byKey[$p['supplier_key']] = $p;
                    }
                    // Cheapest usable first; sold-out / stale ones after.
                    uasort($byKey, function ($a, $b) {
                        $ua = !$a['_stale'] && !$a['_soldout']; $ub = !$b['_stale'] && !$b['_soldout'];
                        return $ua !== $ub ? ($ua ? -1 : 1) : ((float) $a['cost'] <=> (float) $b['cost']);
                    });
                    $supplierPriceCache[$id] = $byKey;
                }
                $byKey = $supplierPriceCache[$id];
                if ($key === null) { return $byKey; }
                if (!isset($byKey[$key])) { return ''; }
                $p = $byKey[$key];
                $first = reset($byKey);
                $isBest = $first && $first['supplier_key'] === $p['supplier_key'] && !$p['_stale'] && !$p['_soldout'];
                $txt = '$' . number_format((float) $p['cost'], 2);
                if ($p['_soldout']) {
                    $html = '<span style="color:#9a9a9a;" title="Sold out at this supplier">' . $txt . ' <small>sold out</small></span>';
                } elseif ($p['_stale']) {
                    $html = '<span style="color:#9a9a9a;" title="Price last checked ' . e($p['_asof']) . '">' . $txt . ' <small>' . e($p['_asof']) . '</small></span>';
                } else {
                    $html = $isBest ? '<b style="color:#0b3d1a;">' . $txt . '</b>' : $txt;
                }
                return !empty($p['url']) ? '<a href="' . e($p['url']) . '" target="_blank" rel="noopener" style="color:inherit;">' . $html . '</a>' : $html;
            };
            // Per-store stock columns (Hollywood / Pico) next to the total.
            $hwLocIds = [];
            $picoLocIds = [];
            foreach ($locationNames as $locId => $locName) {
                $n = strtolower((string) $locName);
                if (strpos($n, 'hollywood') !== false) { $hwLocIds[] = (int) $locId; }
                if (strpos($n, 'pico') !== false) { $picoLocIds[] = (int) $locId; }
            }
            $stockAt = function ($row, array $locIds) {
                $sum = null;
                foreach (array_filter(explode('|', (string) ($row->stock_by_location ?? ''))) as $part) {
                    [$locId, $q] = array_pad(explode(':', $part, 2), 2, 0);
                    if (in_array((int) $locId, $locIds, true)) { $sum = ($sum ?? 0) + (float) $q; }
                }
                return $sum === null ? '--' : number_format((int) round($sum), 0);
            };

            // Warehouse spot under the Stock number ("Warehouse / HW Main Floor /
            // Bin pico66") when the record is in stock at Hollywood and its bin
            // is a warehouse bin in Warehouse Locations. Nearly every Hollywood
            // zone is the warehouse, not the floor (Sarah, 2026-10-16/20).
            $binMap = \Cache::get('products_index_bin_map');
            if (!is_array($binMap)) {
                $map = [];
                try {
                    $resp = \App\Services\WebsiteBridge::admin('GET', '/warehouse/locations?active=true', null, 10);
                    foreach (($resp['data'] ?? []) as $l) {
                        $c = strtolower(trim((string) ($l['discogs_code'] ?? '')));
                        $st = strtolower((string) ($l['store'] ?? ''));
                        if ($c !== '' && in_array($st, ['hollywood', 'warehouse'], true)) {
                            $map[$c] = trim((string) ($l['zone'] ?? ''));
                        }
                    }
                } catch (\Throwable $e) {
                    \Log::warning('products index bin map failed: ' . $e->getMessage());
                }
                // A failed fetch is retried next request instead of cached empty.
                if ($map) { \Cache::put('products_index_bin_map', $map, 600); }
                $binMap = $map;
            }
            $whLocIds = [];
            foreach ($locationNames as $locId => $locName) {
                $n = strtolower((string) $locName);
                // "Discogs Warehouse" counts: its records sit in the Hollywood
                // warehouse bins, and the bin map below decides the spot.
                if (strpos($n, 'hollywood') !== false || strpos($n, 'warehouse') !== false) {
                    $whLocIds[] = (int) $locId;
                }
            }
            // The record's bin when Warehouse Locations maps it to the
            // warehouse, else ''.
            $warehouseBin = function ($row) use ($binMap) {
                $bin = trim((string) ($row->bin_position ?? ''));
                if ($bin === '') { $bin = trim((string) ($row->listing_location ?? '')); }
                return $bin !== '' && array_key_exists(strtolower($bin), $binMap) ? $bin : '';
            };
            // Units in the warehouse: Hollywood / Warehouse stock of a record in
            // a warehouse bin, plus anything at a real (non-Discogs) Warehouse
            // location. null when the record has never been there.
            $warehouseQty = function ($row) use ($warehouseBin, $whLocIds, $locationNames) {
                $inBin = $warehouseBin($row) !== '';
                $qty = null;
                foreach (array_filter(explode('|', (string) ($row->stock_by_location ?? ''))) as $part) {
                    [$locId, $q] = array_pad(explode(':', $part, 2), 2, 0);
                    $n = strtolower((string) ($locationNames[(int) $locId] ?? ''));
                    $whLoc = strpos($n, 'warehouse') !== false && strpos($n, 'discogs') === false;
                    if ($whLoc || ($inBin && in_array((int) $locId, $whLocIds, true))) { $qty = ($qty ?? 0) + (float) $q; }
                }
                return $qty;
            };
            $warehouseSpot = function ($row) use ($binMap, $warehouseBin, $warehouseQty) {
                $bin = $warehouseBin($row);
                if ($bin === '' || ($warehouseQty($row) ?? 0) <= 0) { return ''; }
                $key = strtolower($bin);
                $zone = preg_replace('/^hollywood\b/i', 'HW', $binMap[$key]);
                return implode(' / ', array_filter(['Warehouse', $zone, 'Bin ' . $bin], fn($x) => $x !== ''));
            };
            // Where to find the record (Sarah, 2026-10-20): the warehouse bin
            // when it is in one, else the store plus its genre section (store
            // bins are laid out by category / sub-category). Only places with
            // stock on hand; the bin code is never hidden, Nick pulls by it.
            $findAt = function ($row, $inStockOnly = true) use (&$findAt, $binMap, $warehouseBin, $warehouseQty, $locationNames) {
                // Each spot is [big, small]: the bin code or genre section in
                // bold, the warehouse zone or format under it. No "Warehouse /"
                // prefixes, the Store Location column already says where
                // (Sarah, 2026-10-20: "make it very easy to read").
                $spots = [];
                $whBin = $warehouseBin($row);
                $whQty = $warehouseQty($row);
                if ($whBin !== '' && ($inStockOnly ? ($whQty ?? 0) > 0 : $whQty !== null)) {
                    $spots[] = [$whBin, preg_replace('/^hollywood\b/i', 'HW', $binMap[strtolower($whBin)])];
                }
                $bin = trim((string) ($row->bin_position ?? '')) ?: trim((string) ($row->listing_location ?? ''));
                $section = trim((string) ($row->sub_category ?? ''));
                $format = trim((string) ($row->category ?? ''));
                foreach (array_filter(explode('|', (string) ($row->stock_by_location ?? ''))) as $part) {
                    [$locId, $q] = array_pad(explode(':', $part, 2), 2, 0);
                    if ($inStockOnly && (float) $q <= 0) { continue; }
                    $n = strtolower((string) ($locationNames[(int) $locId] ?? ''));
                    if ($whBin !== '' && (strpos($n, 'hollywood') !== false || strpos($n, 'warehouse') !== false)) { continue; }
                    if ($bin !== '' && (strpos($n, 'discogs') !== false || strpos($n, 'warehouse') !== false)) {
                        $spot = [$bin, ''];
                    } elseif ($section !== '' || $format !== '') {
                        $spot = $section !== '' ? [$section, $format] : [$format, ''];
                    } else {
                        $spot = [$bin !== '' ? $bin : 'Spot not saved', ''];
                    }
                    if (!in_array($spot, $spots, true)) { $spots[] = $spot; }
                }
                if (!$spots) {
                    // Out of stock: where it last sat, in case the count is
                    // wrong and the record is still there (Sarah, 2026-10-20).
                    if (!$inStockOnly) { return '--'; }
                    $last = $findAt($row, false);
                    return $last === '--' ? '--'
                        : $last . '<div style="font-size:14px !important; color:#8A4B00; font-style:italic; white-space:nowrap;">Last spot, 0 in stock</div>';
                }
                return implode('', array_map(function ($sp) {
                    return '<div style="margin-bottom:6px; line-height:1.3; min-width:120px;"><div style="font-weight:700; font-size:20px !important; color:#1F1B16; white-space:nowrap;">' . e($sp[0]) . '</div>'
                        . ($sp[1] !== '' ? '<div style="font-size:16px !important; color:#1F1B16; white-space:nowrap;">' . e($sp[1]) . '</div>' : '') . '</div>';
                }, $spots));
            };

            $vld_scope = '';
            if ($permitted_locations != 'all') {
                $ids = array_filter(array_map('intval', (array) $permitted_locations));
                // No permitted locations at all => no visible stock, not "all stock".
                $vld_scope .= ' and vld.location_id in (' . ($ids ? implode(',', $ids) : '0') . ')';
            }
            if (!empty($location_id) && $location_id != 'none') {
                $vld_scope .= ' and vld.location_id = ' . (int) $location_id;
            }

            if (!empty($location_id) && $location_id != 'none') {
                if ($permitted_locations == 'all' || in_array($location_id, $permitted_locations)) {
                    $query->whereHas('product_locations', function ($query) use ($location_id) {
                        $query->where('product_locations.location_id', '=', $location_id);
                    });
                }
            } elseif ($location_id == 'none') {
                $query->doesntHave('product_locations');
            } else {
                if ($permitted_locations != 'all') {
                    $query->whereHas('product_locations', function ($query) use ($permitted_locations) {
                        $query->whereIn('product_locations.location_id', $permitted_locations);
                    });
                }
            }
            // Always eager-load: the "Business Locations" column implodes this
            // relation for every row, so without it the location-filtered
            // branches above lazy-loaded it once per row (100 extra queries a
            // page). sales_person and media were eager-loaded too but nothing
            // on this screen reads them — they only bloated the JSON payload.
            $query->with('product_locations');

            $products = $query->select(
                'products.id',
                'products.name as product',
                'products.type',
                'c1.name as category',
                'c2.name as sub_category',
                'units.actual_name as unit',
                'brands.name as brand',
                'products.artist',
                'tax_rates.name as tax',
                'products.sku',
                'products.image',
                'products.enable_stock',
                'products.is_inactive',
                'products.not_for_selling',
                'products.product_custom_field1',
                'products.product_custom_field2',
                'products.product_custom_field3',
                'products.created_by',
                'products.created_at',
                'products.updated_at',
                'products.product_custom_field4',
                'products.alert_quantity',
                'products.bin_position',
                'products.listing_location',
                'products.condition',
                'products.sleeve_condition',
                DB::raw("CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, '')) as created_by_name"),
                // Per-product aggregates, one correlated subselect each. These
                // replace the old variations/vld join + GROUP BY; MySQL runs
                // them only for the rows it actually returns.
                DB::raw('(select sum(vld.qty_available)
                            from variations v2
                            join variation_location_details vld on vld.variation_id = v2.id
                           where v2.product_id = products.id and v2.deleted_at is null' . $vld_scope . ') as current_stock'),
                // Per-store breakdown ("hollywood:1|pico:1") so a listing that
                // lives at both stores reads "Hollywood 1 / Pico 1" instead of
                // a bare total. Plain text so it survives export.
                DB::raw('(select group_concat(concat(vld.location_id, \':\', vld.qty_available) separator \'|\')
                            from variations v2
                            join variation_location_details vld on vld.variation_id = v2.id
                           where v2.product_id = products.id and v2.deleted_at is null' . $vld_scope . ') as stock_by_location'),
                DB::raw('(select max(v2.sell_price_inc_tax) from variations v2
                           where v2.product_id = products.id and v2.deleted_at is null) as max_price'),
                DB::raw('(select min(v2.sell_price_inc_tax) from variations v2
                           where v2.product_id = products.id and v2.deleted_at is null) as min_price'),
                DB::raw('(select max(v2.dpp_inc_tax) from variations v2
                           where v2.product_id = products.id and v2.deleted_at is null) as max_purchase_price'),
                DB::raw('(select min(v2.dpp_inc_tax) from variations v2
                           where v2.product_id = products.id and v2.deleted_at is null) as min_purchase_price'),
                // The variation id the "Add N stock and print label" actions act
                // on. The old grouped query picked an arbitrary one; pick the
                // lowest so it is at least stable between page loads.
                DB::raw('(select min(v2.id) from variations v2
                           where v2.product_id = products.id and v2.deleted_at is null) as vid'),
                // Real "last updated" — newest of products.updated_at and any
                // variation update for this product, ignoring values in the
                // future (corrupt rows from a sync with bad server time).
                DB::raw('GREATEST(
                    COALESCE(IF(products.updated_at > NOW(), NULL, products.updated_at), "1970-01-01"),
                    COALESCE((select max(IF(v2.updated_at > NOW(), NULL, v2.updated_at)) from variations v2
                               where v2.product_id = products.id and v2.deleted_at is null), "1970-01-01")
                ) as real_updated_at')
                );

            //if woocomerce enabled add field to query
            if ($is_woocommerce) {
                $products->addSelect('woocommerce_disable_sync');
            }

            // Pull the Discogs release id when available so the list can flag items
            // already on Discogs (column may not be migrated — guard the select).
            // Each Schema::hasColumn() is an information_schema round trip, so the
            // answers are cached for a day rather than re-asked on every keystroke.
            foreach (['discogs_release_id', 'ebay_listing_id', 'listing_status'] as $optional_column) {
                $has_column = \Cache::remember(
                    'products_has_column:' . $optional_column,
                    86400,
                    function () use ($optional_column) {
                        return \Schema::hasColumn('products', $optional_column) ? 1 : 0;
                    }
                );
                if ($has_column) {
                    $products->addSelect('products.' . $optional_column);
                }
            }

            $ebayService = new EbayService($this->getBusinessId());
            $ebayListingReady = $ebayService->isConfigured() && $ebayService->isSellerConnected();

            $type = request()->get('type', null);
            if (!empty($type)) {
                $products->where('products.type', $type);
            }

            $category_id = request()->get('category_id', null);
            if (!empty($category_id)) {
                $products->where('products.category_id', $category_id);
            }
            
            $sub_category_id = request()->get('sub_category_id', null);
            if (!empty($sub_category_id)) {
                $products->where('products.sub_category_id', $sub_category_id);
            }

            // any_category_id: match a category whether it's referenced as the
            // product's category_id (parent) OR sub_category_id (child). Used by
            // the Categories page count links so a merged category's products
            // show up regardless of which column they landed in.
            $any_category_id = request()->get('any_category_id', null);
            if (!empty($any_category_id)) {
                $products->where(function ($q) use ($any_category_id) {
                    $q->where('products.category_id', $any_category_id)
                      ->orWhere('products.sub_category_id', $any_category_id);
                });
            }

            // Filter for uncategorized products
            $uncategorized_only = request()->get('uncategorized_only', 0);
            if ($uncategorized_only == 1 || $uncategorized_only === '1' || $uncategorized_only === true) {
                $products->whereNull('products.category_id');
            }

            $brand_id = request()->get('brand_id', null);
            if (!empty($brand_id)) {
                $products->where('products.brand_id', $brand_id);
            }

            $unit_id = request()->get('unit_id', null);
            if (!empty($unit_id)) {
                $products->where('products.unit_id', $unit_id);
            }

            $tax_id = request()->get('tax_id', null);
            if (!empty($tax_id)) {
                $products->where('products.tax', $tax_id);
            }

            $active_state = request()->get('active_state', null);
            if ($active_state == 'active') {
                $products->Active();
            }
            if ($active_state == 'inactive') {
                $products->Inactive();
            }
            // In stock only: at least one unit at the stores this user can see
            // (or the picked Store Location), same scope as the Stock column.
            $stock_state = request()->get('stock_state', null);
            if ($stock_state == 'in_stock') {
                $products->whereRaw('exists (select 1 from variations v2
                            join variation_location_details vld on vld.variation_id = v2.id
                           where v2.product_id = products.id and v2.deleted_at is null
                             and vld.qty_available > 0' . $vld_scope . ')');
            }

            $not_for_selling = request()->get('not_for_selling', null);
            if ($not_for_selling == 'true') {
                $products->ProductNotForSales();
            }

            $woocommerce_enabled = request()->get('woocommerce_enabled', 0);
            if ($woocommerce_enabled == 1) {
                $products->where('products.woocommerce_disable_sync', 0);
            }

            if (!empty(request()->get('repair_model_id'))) {
                $products->where('products.repair_model_id', request()->get('repair_model_id'));
            }

            // Filter by created_by
            $created_by = request()->get('created_by', null);
            if (!empty($created_by)) {
                $products->where('products.created_by', $created_by);
            }

            // Filter by date range
            $start_date = request()->get('start_date', null);
            $end_date = request()->get('end_date', null);
            if (!empty($start_date)) {
                $products->whereDate('products.created_at', '>=', $start_date);
            }
            if (!empty($end_date)) {
                $products->whereDate('products.created_at', '<=', $end_date);
            }

            $ebayConfigured = $ebayService->isConfigured();
            $ebaySellerConnected = $ebayConfigured ? $ebayService->isSellerConnected() : false;
            $discogsConfigured = $this->discogs()->isConfigured();
            $discogsListedSet = self::getDiscogsListedReleaseSet();

            // "Showing x of N entries" — N is the row count for the current
            // filters, which does not change while someone types in the search
            // box. DataTables re-asks for it on every keystroke, so cache it for
            // a minute per filter combination and hand it to yajra; that skips
            // one of the two full counts each request does.
            $total_records = \Cache::remember(
                'products_index_total:' . $business_id . ':' . md5(json_encode([
                    $permitted_locations, $location_id, $type, $category_id, $sub_category_id,
                    $any_category_id, $uncategorized_only, $brand_id, $unit_id, $tax_id,
                    $active_state, $stock_state, $not_for_selling, $woocommerce_enabled, $created_by,
                    $start_date, $end_date, request()->get('repair_model_id'),
                ])),
                60,
                function () use ($products) {
                    return (clone $products)->count();
                }
            );

            $search_keyword = trim((string) request()->input('search.value'));

            // The global search, as a closure so the same predicate can be applied
            // to both the id lookup and the count below.
            //
            // yajra's built-in search is deliberately not used: it expands to
            // LOWER(col) LIKE ? across every column the front-end marks
            // searchable — including products.created_at and an EXISTS on
            // variations.sub_sku — once per whitespace-separated term.
            $apply_search = function ($query) use ($search_keyword) {
                if ($search_keyword === '') {
                    return $query;
                }

                // Every term must match somewhere (same AND-between-terms
                // behaviour as yajra's multi_term search, which is what makes
                // "miles davis" narrow rather than widen).
                foreach (preg_split('/\s+/', $search_keyword) as $term) {
                    if ($term === '') {
                        continue;
                    }
                    $like = '%' . $term . '%';
                    // MySQL's collation here is already case-insensitive, so
                    // plain LIKE matches what LOWER(col) LIKE did without
                    // running LOWER() over every row.
                    $query->where(function ($q) use ($term, $like) {
                        $q->where('products.name', 'like', $like)
                          ->orWhere('products.artist', 'like', $like)
                          ->orWhere('products.sku', 'like', $like)
                          ->orWhere('c1.name', 'like', $like)
                          ->orWhere('c2.name', 'like', $like)
                          ->orWhere('u.first_name', 'like', $like);

                        // A variation's sub_sku is the product's SKU plus a
                        // counter, so products.sku above already covers it —
                        // except for variations whose sub_sku was entered by
                        // hand. Only pay for that lookup when the term looks
                        // like a SKU (has a digit or a dash); a word like
                        // "beatles" cannot match a hand-typed sub_sku that
                        // the product's own SKU does not already match.
                        if (preg_match('/[0-9\-]/', $term)) {
                            $q->orWhereExists(function ($sub) use ($like) {
                                $sub->select(DB::raw(1))
                                    ->from('variations as vs')
                                    ->whereColumn('vs.product_id', 'products.id')
                                    ->whereNull('vs.deleted_at')
                                    ->where('vs.sub_sku', 'like', $like);
                            });
                        }
                    });
                }

                return $query;
            };

            // Which columns is DataTables asking us to sort by? Mirrors how yajra
            // resolves them: the column's "name" if the front-end set one, else
            // its "data" key.
            $requested_sorts = [];
            $request_columns = (array) request()->input('columns', []);
            foreach ((array) request()->input('order', []) as $order_entry) {
                $index = isset($order_entry['column']) ? (int) $order_entry['column'] : -1;
                if (!isset($request_columns[$index])) {
                    continue;
                }
                $column = $request_columns[$index];
                $name = !empty($column['name']) ? $column['name'] : ($column['data'] ?? null);
                if ($name) {
                    $requested_sorts[] = [
                        $name,
                        strtolower($order_entry['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc',
                    ];
                }
            }

            // Columns that are real columns on the query rather than SELECT
            // aliases, so a lean "ids only" query can reproduce the same ordering.
            $plain_sort_columns = [
                'products.artist', 'products.name', 'products.sku',
                'products.created_at', 'c1.name', 'c2.name', 'u.first_name',
            ];
            $page_length = (int) request()->input('length', 100);

            $two_phase = $page_length > 0;
            foreach ($requested_sorts as $sort) {
                // Last-updated (the default sort since 10/8) resolves its page
                // on products.updated_at so it stays on the fast path.
                if ($sort[0] === 'real_updated_at') { continue; }
                if (!in_array($sort[0], $plain_sort_columns, true)) {
                    $two_phase = false;
                    break;
                }
            }

            if ($two_phase) {
                // Two-phase read. Resolving the page with the full SELECT list is
                // what made this page slow: with seven correlated subselects in
                // the select list, MySQL costs the ORDER BY wrong, ignores
                // idx_products_business_created_at and filesorts the whole
                // business — which then evaluates every subselect for all ~141k
                // rows instead of the 100 on screen. Measured at 7333ms.
                //
                // So resolve the page's ids with a query too simple to get wrong
                // (1ms), then fetch the expensive columns for just those ids
                // (7ms). Unlike FORCE INDEX this needs no hint and stays correct
                // whichever column the list is sorted by; sorts on SELECT aliases
                // (price, stock, last-updated) fall back to the single-query path
                // above.
                $lean = (clone $products)->setEagerLoads([])->select('products.id');
                $apply_search($lean);
                foreach ($requested_sorts as $sort) {
                    if ($sort[0] === 'real_updated_at') {
                        // Future-dated rows (bad sync clock) sort last, not first.
                        $lean->orderByRaw('IF(products.updated_at > NOW(), NULL, products.updated_at) ' . ($sort[1] === 'desc' ? 'DESC' : 'ASC'));
                        continue;
                    }
                    $lean->orderBy($sort[0], $sort[1]);
                }
                $page_ids = $lean
                    ->offset(max(0, (int) request()->input('start', 0)))
                    ->limit($page_length)
                    ->pluck('products.id')
                    ->all();

                $filtered_records = $search_keyword === ''
                    ? $total_records
                    : (int) $apply_search((clone $products)->setEagerLoads([]))->count();

                // Must come after the clones above, which need the unrestricted
                // query to count against.
                $products->whereIn('products.id', $page_ids ?: [0]);

                $datatable = Datatables::of($products)
                    ->setTotalRecords($total_records)
                    ->setFilteredRecords($filtered_records)
                    ->skipPaging()
                    // Already reflected in the ids selected above. Still has to be
                    // registered so yajra does not fall back to its own search.
                    ->filter(function () {
                    });
            } else {
                $datatable = Datatables::of($products)->setTotalRecords($total_records);

                // ->filter() marks the query as filtered unconditionally, which
                // makes yajra run a second full count even when nobody typed
                // anything. With an empty box the filtered count is the total.
                if ($search_keyword === '') {
                    $datatable->setFilteredRecords($total_records);
                }

                $datatable->filter(function ($query) use ($apply_search) {
                    $apply_search($query);
                });
            }

            return $datatable
                ->addColumn(
                    'product_locations',
                    function ($row) {
                        // Store names are saved lowercase ("pico"); show them capitalized
                        return $row->product_locations->map(fn($l) => ucwords((string) $l->name))->implode(', ');
                    }
                )
                ->addColumn('total_sold', function ($q) use ($soldTotalsMap) {
                    $val = $soldTotalsMap[$q->id] ?? 0;
                    return number_format((int) round((float) $val), 0);
                })
                ->addColumn('updated_by_name', function ($row) use ($updatedByMap) {
                    $name = isset($updatedByMap[$row->id]) ? trim($updatedByMap[$row->id]) : '';
                    // No human edit is logged in activity_log. The "Last updated at"
                    // date comes from an automated touch (Discogs/stock sync, price
                    // recalc) that has no causer, so there is no real person to show.
                    // Never fall back to the creator — that's a separate column, and
                    // crediting the creator (often an ex-employee) as the updater is
                    // exactly the stale-name bug this avoids. Show "System" instead.
                    return $name !== '' ? $name : 'System';
                })
                ->editColumn('category', '{{$category}}')
                ->addColumn('subcategory', function ($row) {
                    return $row->sub_category ?? '';
                })
                ->editColumn('artist', function ($row) {
                    $artist = trim((string) ($row->artist ?? ''));
                    if ($artist !== '') {
                        return $row->artist;
                    }
                    // Missing artist: for music formats this is a data problem
                    // worth flagging as "N/A"; for non-music categories (trading
                    // cards, audio gear, DVD/Blu-Ray, toys, VHS, ...) there's no
                    // artist by nature, so show a neutral dash instead.
                    return self::isMusicCategoryName($row->category ?? '') ? 'N/A' : '-';
                })
                ->addColumn(
                    'action',
                    function ($row) use ($selling_price_group_count, $ebayConfigured, $ebaySellerConnected, $discogsConfigured) {
                        // Compact grey actions group: Labels button + dropdown
                        $html = '<div class="btn-group btn-group-xs">';

                        // Label icon (always visible)
                        $html .= '<a href="' . action('LabelsController@show') . '?product_id=' . $row->id . '" class="btn btn-default" data-toggle="tooltip" title="' . __('barcode.labels') . '"><i class="fa fa-tag"></i></a>';

                        // More dropdown (contains Edit, Delete, stock actions, etc.)
                        $html .= '<button type="button" class="btn btn-default dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                                    <i class="fa fa-ellipsis-v"></i>
                                  </button>';
                        $html .= '<ul class="dropdown-menu" role="menu">';
                        
                        // Edit product entry
                        if (
                            auth()->user()->can('product.update') ||
                            auth()->user()->can('product.opening_stock') ||
                            $this->productUtil->is_admin(auth()->user())
                        ) {
                            $html .= '<li><a href="' . action('ProductController@edit', [$row->id]) . '"><i class="fa fa-pencil"></i> ' . __("messages.edit") . '</a></li>';
                        }

                        // Delete and status actions
                        if (auth()->user()->can('product.delete')) {
                            $html .= '<li><a href="' . action('ProductController@destroy', [$row->id]) . '" class="delete-product"><i class="fa fa-trash"></i> ' . __("messages.delete") . '</a></li>';
                        }

                        if ($row->is_inactive == 1) {
                            $html .= '<li><a href="' . action('ProductController@activate', [$row->id]) . '" class="activate-product"><i class="fas fa-check-circle"></i> ' . __("lang_v1.reactivate") . '</a></li>';
                        }

                        // Marketplace listings — push this product as a live listing on Discogs / eBay.
                        // Endpoints are POST /products/{id}/list-to-{platform}; each takes the product's
                        // current price/stock/name and hands off to the platform-specific service.
                        if ($ebayConfigured || $discogsConfigured) {
                            $html .= '<li class="divider"></li>';
                        }
                        if ($discogsConfigured) {
                            $html .= '<li><a href="#" data-id="' . $row->id . '" class="list-to-discogs"><i class="fa fa-music"></i> List on Discogs</a></li>';
                        }
                        if ($ebayConfigured && $ebaySellerConnected && empty($row->ebay_listing_id)) {
                            $html .= '<li><a href="#" data-id="' . $row->id . '" class="list-to-ebay"><i class="fa fa-shopping-cart"></i> List on eBay</a></li>';
                        }

                        if ($row->enable_stock == 1 && auth()->user()->can('product.opening_stock')) {
                            $html .= '<li class="divider"></li>';
                            $html .= '<li><a href="#" data-href="' . action('OpeningStockController@add', ['product_id' => $row->id]) . '" class="add-opening-stock"><i class="fa fa-database"></i> ' . __("lang_v1.add_edit_opening_stock") . '</a></li>';
                            $html .= '<li><a href="#" onclick="openAddStock(this)" data-pr="'.$row->id.'"  data-stock="1" data-vr="'.$row->vid.'" class="add-stock"><i class="fa fa-database"></i>  Add 1 Stock and Print Label</a></li>';
                            $html .= '<li><a href="#" onclick="openAddStock(this)" data-pr="'.$row->id.'" data-vr="'.$row->vid.'" data-stock="2" class="add-stock"><i class="fa fa-database"></i>  Add 2 Stock and Print Label</a></li>';
                            $html .= '<li><a href="#" onclick="openAddStock(this)" data-pr="'.$row->id.'" data-vr="'.$row->vid.'"  data-stock="3" class="add-stock"><i class="fa fa-database"></i>  Add 3 Stock and Print Label</a></li>';
                            // Quick access: Set current stock (small dedicated page)
                            $html .= '<li class="divider"></li>';
                            $html .= '<li><a href="' . action('ProductController@setCurrentStockQuickPage', [$row->id]) . '"><i class="fa fa-balance-scale"></i> ' . __('product.set_current_stock') . '</a></li>';
                            // One-click: zero stock everywhere, instantly (ERP + website), no waiting on the nightly sync
                            $html .= '<li><a href="#" data-id="' . $row->id . '" class="zero-product-stock"><i class="fa fa-ban"></i> Zero Stock (Instant)</a></li>';
                        }

                        $html .= '</ul></div>';
                        return $html;
                    }
                )
                ->editColumn('product', function ($row) use ($is_woocommerce) {
                    $product = $row->is_inactive == 1 ? $row->product . ' <span class="label bg-gray">' . __("lang_v1.inactive") .'</span>' : $row->product;

                    $product = $row->not_for_selling == 1 ? $product . ' <span class="label bg-gray">' . __("lang_v1.not_for_selling") .
                        '</span>' : $product;
                    
                    if ($is_woocommerce && !$row->woocommerce_disable_sync) {
                        $product = $product .'<br><i class="fab fa-wordpress"></i>';
                    }

                    // Grade under the title so staff can tell copies apart
                    // without opening each one (Jon 2026-12-08).
                    $gradeBadge = self::gradeBadgeHtml($row->condition ?? null, $row->sleeve_condition ?? null);
                    if ($gradeBadge !== '') {
                        $product .= '<br>' . $gradeBadge;
                    }

                    return $product;
                })
                ->editColumn('image', function ($row) {
                    return '<div style="display: flex; width: 50px; height: 50px;"><img src="' . $row->image_url . '" alt="Product image" class="product-thumbnail-small"></div>';
                })
                ->editColumn('type', '@lang("lang_v1." . $type)')
                ->addColumn('mass_delete', function ($row) {
                    return  '<input type="checkbox" class="row-select" value="' . $row->id .'">' ;
                })
                ->editColumn('current_stock', function($row){
                    $qty = (float) $row->current_stock;
                    if ($qty !== 0.0 || $row->current_stock !== null) {
                        return number_format((int) round($qty), 0) . ' ' . $row->unit;
                    }
                    return '--';
                })
                ->addColumn('find_at', function ($row) use ($findAt) {
                    return $findAt($row);
                })
                ->addColumn('hw_stock', function ($row) use ($stockAt, $hwLocIds) {
                    return $stockAt($row, $hwLocIds);
                })
                ->addColumn('pico_stock', function ($row) use ($stockAt, $picoLocIds) {
                    return $stockAt($row, $picoLocIds);
                })
                ->addColumn('warehouse_stock', function ($row) use ($warehouseQty) {
                    $qty = $warehouseQty($row);
                    return $qty === null ? '--' : number_format((int) round($qty), 0);
                })
                ->addColumn(
                    'purchase_price',
                    '<div style="white-space: nowrap;">@format_currency($min_purchase_price) @if($max_purchase_price != $min_purchase_price && $type == "variable") -  @format_currency($max_purchase_price)@endif </div>'
                )
                ->addColumn(
                    'selling_price',
                    '<div style="white-space: nowrap;">@format_currency($min_price) @if($max_price != $min_price && $type == "variable") -  @format_currency($max_price)@endif </div>'
                )
                ->editColumn('updated_at', function($row) {
                    // Use the derived real_updated_at (newest of products + any
                    // variation update, future values discarded). Falls back to
                    // products.updated_at if real_updated_at is empty/sentinel.
                    $candidate = $row->real_updated_at ?? null;
                    $ts = $candidate ? strtotime($candidate) : 0;
                    if (!$ts || $ts <= strtotime('1971-01-01') || $ts > time()) {
                        // Last resort: products.updated_at if it's not future
                        $alt = strtotime($row->updated_at);
                        if ($alt && $alt <= time()) return date('m/d/Y h:i A', $alt);
                        return '—';
                    }
                    return date('m/d/Y h:i A', $ts);
                })
                ->addColumn('created_at', function ($row) {
                    $ts = strtotime($row->created_at);
                    if (!$ts || $ts > time()) {
                        return '—';
                    }
                    return date('m/d/Y h:i A', $ts);
                })
                ->addColumn('created_by_name', function ($row) {
                    return $row->created_by_name ?? '';
                })
                ->addColumn('discogs_id', function ($row) {
                    // Whether this product is linked to a Discogs release, and an
                    // inline affordance to set / change it (opens the modal in
                    // index.blade.php). e.stopPropagation keeps the row-click from
                    // navigating to the product view.
                    $rid = (int) ($row->discogs_release_id ?? 0);
                    if ($rid > 0) {
                        // Plain-text release id (click to change / re-import), with a
                        // small external link to open it on Discogs.
                        return '<a href="#" class="edit-discogs-id" data-id="' . $row->id . '" data-release-id="' . $rid . '" title="Change / re-import from Discogs" style="color:inherit;">'
                            . $rid . '</a> '
                            . '<a href="https://www.discogs.com/release/' . $rid . '" target="_blank" rel="noopener" onclick="event.stopPropagation();" title="Open on Discogs"><i class="fa fa-external-link"></i></a>';
                    }
                    return '<a href="#" class="edit-discogs-id" data-id="' . $row->id . '" data-release-id="" title="Add a Discogs release id">'
                        . '<span class="text-muted"><i class="fa fa-plus"></i> Add</span></a>';
                })
                ->addColumn('list_discogs', function ($row) use ($discogsListedSet) {
                    // Already on Discogs? Match the release id (preferred) or a numeric
                    // SKU token against the synced "For Sale" inventory, and show a badge
                    // instead of offering to list (which would create a duplicate).
                    if (!empty($discogsListedSet)) {
                        $rid = (int) ($row->discogs_release_id ?? 0);
                        $listed = $rid > 0 && isset($discogsListedSet[$rid]);
                        if (!$listed && !empty($row->sku)) {
                            foreach (explode(',', $row->sku) as $tok) {
                                $tok = trim($tok);
                                if ($tok !== '' && ctype_digit($tok) && isset($discogsListedSet[(int) $tok])) {
                                    $listed = true;
                                    break;
                                }
                            }
                        }
                        if ($listed) {
                            // Other copies can still be listed (one Discogs listing per copy).
                            return '<span class="label label-success" title="Found in your Discogs For Sale inventory"><i class="fa fa-check"></i> Listed</span>'
                                . ' <a href="#" data-id="' . $row->id . '" data-listed="1" class="btn btn-xs btn-default list-to-discogs" title="List another copy on Discogs"><i class="fa fa-music"></i> +1</a>';
                        }
                    }
                    return '<a href="#" data-id="' . $row->id . '" class="btn btn-xs btn-default list-to-discogs"><i class="fa fa-music"></i> Discogs</a>';
                })
                ->addColumn('list_ebay', function ($row) use ($ebayListingReady) {
                    if (!empty($row->ebay_listing_id)) {
                        return '<a href="https://www.ebay.com/itm/' . rawurlencode($row->ebay_listing_id) . '" target="_blank" rel="noopener" class="label label-success" title="Open on eBay (listing ' . e($row->ebay_listing_id) . ')">Listed ↗</a>';
                    }
                    if (!$ebayListingReady) {
                        return '<span class="btn btn-xs btn-default disabled" title="Connect eBay seller at /admin/ebay-seller first"><i class="fa fa-shopping-cart"></i> eBay</span>';
                    }
                    return '<a href="#" data-id="' . $row->id . '" class="btn btn-xs btn-default list-to-ebay"><i class="fa fa-shopping-cart"></i> List</a>';
                })
                ->addColumn('nivessa_url', function ($row) {
                    // The website's sku often differs from ours (POS-<id>, UPC, etc.),
                    // but every synced site product stores our product id as
                    // posProductId. nivessa.com resolves /products/erp-<id>/... by that
                    // and redirects to the real product URL.
                    $url = 'https://nivessa.com/products/erp-' . (int) $row->id . '/' . \Illuminate\Support\Str::slug($row->product ?? '');
                    return '<a href="' . $url . '" target="_blank" rel="noopener"><i class="fa fa-external-link"></i> View</a>';
                })
                // One column per distributor (Sarah 10/8: "show this more
                // clearly"), plus Best cost. Same matcher as before; looked up
                // once per row and shared by the columns.
                ->addColumn('best_cost', function ($row) use ($supplierPricesFor) {
                    $p = $supplierPricesFor($row);
                    $best = $p ? reset($p) : null;
                    if (!$best || $best['_stale'] || $best['_soldout']) {
                        return $p ? '<span class="text-muted" title="Only sold-out or out-of-date prices">none current</span>' : '<span class="text-muted">—</span>';
                    }
                    $margin = ((float) ($row->max_price ?? 0)) - (float) $best['cost'];
                    return '<div style="white-space:nowrap;font-weight:600;color:#0b3d1a;">$' . number_format((float) $best['cost'], 2)
                        . ' <span style="font-weight:400;color:#555;">' . e($best['supplier_label'] ?? $best['supplier_key']) . '</span></div>'
                        . ((float) ($row->max_price ?? 0) > 0 && stripos((string) ($row->category ?? ''), 'used') === false ? '<small style="color:' . ($margin < 0 ? '#B71C1C' : '#6B6155') . ';">margin $' . number_format($margin, 2) . '</small>' : '');
                })
                ->addColumn('dist_ams', function ($row) use ($supplierPricesFor) {
                    return $supplierPricesFor($row, 'ams');
                })
                ->addColumn('dist_alliance', function ($row) use ($supplierPricesFor) {
                    return $supplierPricesFor($row, 'alliance');
                })
                ->addColumn('dist_monostereo', function ($row) use ($supplierPricesFor) {
                    return $supplierPricesFor($row, 'monostereo');
                })
                ->addColumn('dist_redeye', function ($row) use ($supplierPricesFor) {
                    return $supplierPricesFor($row, 'redeye');
                })
                ->addColumn('dist_secretly', function ($row) use ($supplierPricesFor) {
                    return $supplierPricesFor($row, 'secretly');
                })
                ->addColumn('dist_matador', function ($row) use ($supplierPricesFor) {
                    return $supplierPricesFor($row, 'matador');
                })
                ->addColumn('dist_deejay', function ($row) use ($supplierPricesFor) {
                    return $supplierPricesFor($row, 'deejay');
                })
                ->addColumn('dist_amazon', function ($row) use ($supplierPricesFor) {
                    return $supplierPricesFor($row, 'amazon');
                })
                ->filterColumn('products.sku', function ($query, $keyword) {
                    $query->whereHas('variations', function($q) use($keyword){
                            $q->where('sub_sku', 'like', "%{$keyword}%");
                        })
                    ->orWhere('products.sku', 'like', "%{$keyword}%");
                })
                ->setRowAttr([
                    'data-href' => function ($row) {
                        if (auth()->user()->can("product.view")) {
                            return  action('ProductController@view', [$row->id]) ;
                        } else {
                            return '';
                        }
                    }])
                ->rawColumns(['action' , 'find_at', 'product_url', 'image', 'mass_delete', 'product', 'selling_price', 'purchase_price', 'category', 'subcategory', 'current_stock', 'discogs_id', 'list_discogs', 'list_ebay', 'nivessa_url', 'best_cost', 'dist_ams', 'dist_alliance', 'dist_monostereo', 'dist_redeye', 'dist_secretly', 'dist_matador', 'dist_deejay', 'dist_amazon'])
                ->make(true);
        }

        // Get rack settings safely from session
        $rack_enabled = $this->getSessionValue('business.enable_racks', false) || 
                        $this->getSessionValue('business.enable_row', false) || 
                        $this->getSessionValue('business.enable_position', false);

        $categories = Category::forDropdown($business_id, 'product');

        $brands = Brands::forDropdown($business_id);

        $units = Unit::forDropdown($business_id);

        $tax_dropdown = TaxRate::forBusinessDropdown($business_id, false);
        $taxes = $tax_dropdown['tax_rates'];

        $business_locations = BusinessLocation::forDropdown($business_id);
        $business_locations->prepend(__('lang_v1.none'), 'none');

        // Get users who have created products for the "Created By" filter
        $created_by_ids = Product::where('business_id', $business_id)
            ->whereNotNull('created_by')
            ->distinct()
            ->pluck('created_by')
            ->toArray();
        
        $users_who_created_products = \App\User::where('business_id', $business_id)
            ->whereIn('id', $created_by_ids)
            ->select('id', DB::raw("CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, '')) as full_name"))
            ->orderBy('first_name')
            ->pluck('full_name', 'id');
        $users_who_created_products->prepend(__('lang_v1.all'), '');

        if ($this->moduleUtil->isModuleInstalled('Manufacturing') && (auth()->user()->can('superadmin') || $this->moduleUtil->hasThePermissionInSubscription($business_id, 'manufacturing_module'))) {
            $show_manufacturing_data = true;
        } else {
            $show_manufacturing_data = false;
        }

        //list product screen filter from module
        $pos_module_data = $this->moduleUtil->getModuleData('get_filters_for_list_product_screen');

        $is_admin = $this->productUtil->is_admin(auth()->user());

        $ebayService = new EbayService($this->getBusinessId());
        $ebay_configured = $ebayService->isConfigured();
        $ebay_seller_connected = $ebay_configured ? $ebayService->isSellerConnected() : false;
        $ebay_listing_ready = $ebay_configured && $ebay_seller_connected;

        return view('product.index')
            ->with(compact(
                'rack_enabled',
                'categories',
                'brands',
                'units',
                'taxes',
                'business_locations',
                'show_manufacturing_data',
                'pos_module_data',
                'is_woocommerce',
                'is_admin',
                'users_who_created_products',
                'ebay_configured',
                'ebay_seller_connected',
                'ebay_listing_ready'
            ));
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return Response
     */
    public function create()
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $this->getBusinessId();

        //Check if subscribed or not, then check for products quota
        if (!$this->moduleUtil->isSubscribed($business_id)) {
            return $this->moduleUtil->expiredResponse();
        } elseif (!$this->moduleUtil->isQuotaAvailable('products', $business_id)) {
            return $this->moduleUtil->quotaExpiredResponse('products', $business_id, action('ProductController@index'));
        }

        $categories = Category::forDropdown($business_id, 'product');
        $category_combos = Category::flattenedProductCategoryCombos($business_id);

        $brands = Brands::forDropdown($business_id);
        $units = Unit::forDropdown($business_id, true);

        $tax_dropdown = TaxRate::forBusinessDropdown($business_id, true, true);
        $taxes = $tax_dropdown['tax_rates'];
        $tax_attributes = $tax_dropdown['attributes'];

        $barcode_types = $this->barcode_types;
        $barcode_default =  $this->productUtil->barcode_default();

        $default_profit_percent = $this->getSessionValue('business.default_profit_percent', 0);

        //Get all business locations
        $business_locations = BusinessLocation::forDropdown($business_id);

        //Duplicate product
        $duplicate_product = null;
        $rack_details = null;

        $sub_categories = [];
        if (!empty(request()->input('d'))) {
            $duplicate_product = Product::where('business_id', $business_id)->find(request()->input('d'));
            $duplicate_product->name .= ' (copy)';

            if (!empty($duplicate_product->category_id)) {
                $sub_categories = Category::where('business_id', $business_id)
                        ->where('parent_id', $duplicate_product->category_id)
                        ->pluck('name', 'id')
                        ->toArray();
            }

            //Rack details
            if (!empty($duplicate_product->id)) {
                $rack_details = $this->productUtil->getRackDetails($business_id, $duplicate_product->id);
            }
        }

        $selling_price_group_count = SellingPriceGroup::countSellingPriceGroups($business_id);

        $module_form_parts = $this->moduleUtil->getModuleData('product_form_part');
        $product_types = $this->product_types();

        $common_settings = $this->getSessionValue('business.common_settings', []);
        $warranties = Warranty::forDropdown($business_id);

        //product screen view from module
        $pos_module_data = $this->moduleUtil->getModuleData('get_product_screen_top_view');

        return view('product.create')
            ->with(compact(
                'categories',
                'category_combos',
                'brands',
                'units',
                'taxes',
                'barcode_types',
                'default_profit_percent',
                'tax_attributes',
                'barcode_default',
                'business_locations',
                'duplicate_product',
                'sub_categories',
                'rack_details',
                'selling_price_group_count',
                'module_form_parts',
                'product_types',
                'common_settings',
                'warranties',
                'pos_module_data'
            ));
    }

    private function product_types()
    {
        //Product types also includes modifier.
        return ['single' => __('lang_v1.single'),
                'variable' => __('lang_v1.variable'),
                'combo' => __('lang_v1.combo')
            ];
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return Response
     */
    public function store(Request $request)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }

        // Validate required fields
        $request->validate([
            'category_id' => 'required|integer|exists:categories,id',
            'sub_category_id' => 'required|integer|exists:categories,id',
            'single_dpp_inc_tax' => 'required|numeric|min:0.01',
        ], [
            'category_id.required' => __('product.category') . ' is required',
            'category_id.exists' => __('product.category') . ' is invalid',
            'sub_category_id.required' => __('product.sub_category') . ' is required',
            'sub_category_id.exists' => __('product.sub_category') . ' is invalid',
            'single_dpp_inc_tax.required' => 'Cost (what you paid) is required — type the amount you paid the supplier',
            'single_dpp_inc_tax.numeric' => 'Cost (what you paid) must be a number',
            'single_dpp_inc_tax.min' => 'Cost (what you paid) must be greater than $0',
        ]);

        // Sealed items must carry their real barcode as the SKU (Sarah 10/8).
        $sealedCat = (string) DB::table('categories')->where('id', (int) $request->input('category_id'))->value('name');
        if (stripos($sealedCat, 'sealed') !== false
            && !preg_match('/^[0-9]{8,14}$/', preg_replace('/[\s-]+/', '', (string) $request->input('sku')))) {
            $msg = 'Sealed items need the barcode as the SKU. Scan the barcode on the shrink wrap.';
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['success' => 0, 'msg' => $msg, 'errors' => ['sku' => [$msg]]], 422);
            }
            return redirect()->back()->withInput()->withErrors(['sku' => $msg])->with('status', ['success' => 0, 'msg' => $msg]);
        }

        try {
            $business_id = $this->getBusinessId();
            $form_fields = ['name', 'brand_id', 'artist', 'unit_id', 'category_id', 'tax', 'type', 'barcode_type', 'sku', 'alert_quantity', 'tax_type', 'tax_exempt', 'weight', 'product_custom_field1', 'product_custom_field2', 'product_custom_field3', 'product_custom_field4', 'product_description', 'sub_unit_ids', 'bin_position', 'listing_location', 'format'];

            $module_form_fields = $this->moduleUtil->getModuleFormField('product_form_fields');
            if (!empty($module_form_fields)) {
                $form_fields = array_merge($form_fields, $module_form_fields);
            }
            
            $product_details = $request->only($form_fields);
            $product_details['business_id'] = $business_id;
            $product_details['created_by'] = auth()->user()->id;

            $product_details['enable_stock'] = (!empty($request->input('enable_stock')) &&  $request->input('enable_stock') == 1) ? 1 : 0;
            $product_details['not_for_selling'] = (!empty($request->input('not_for_selling')) &&  $request->input('not_for_selling') == 1) ? 1 : 0;
            $product_details['tax_exempt'] = (!empty($request->input('tax_exempt')) &&  $request->input('tax_exempt') == 1) ? 1 : 0;

            // sub_category_id is now required, so it will always be set
            $product_details['sub_category_id'] = $request->input('sub_category_id');

            if (!empty($request->input('secondary_unit_id'))) {
                $product_details['secondary_unit_id'] = $request->input('secondary_unit_id') ;
            }

            if (empty($product_details['sku'])) {
                $product_details['sku'] = ' ';
            }

            if (!empty($product_details['alert_quantity'])) {
                $product_details['alert_quantity'] = $this->productUtil->num_uf($product_details['alert_quantity']);
            }

            $expiry_enabled = $request->session()->get('business.enable_product_expiry');
            if (!empty($request->input('expiry_period_type')) && !empty($request->input('expiry_period')) && !empty($expiry_enabled) && ($product_details['enable_stock'] == 1)) {
                $product_details['expiry_period_type'] = $request->input('expiry_period_type');
                $product_details['expiry_period'] = $this->productUtil->num_uf($request->input('expiry_period'));
            }

            if (!empty($request->input('enable_sr_no')) &&  $request->input('enable_sr_no') == 1) {
                $product_details['enable_sr_no'] = 1 ;
            }



            //upload document
            $product_details['image'] = $this->productUtil->uploadFile($request, 'image', config('constants.product_img_path'), 'image');
            $common_settings = $this->getSessionValue('business.common_settings', []);



            $product_details['warranty_id'] = !empty($request->input('warranty_id')) ? $request->input('warranty_id') : null;

            // Enforce the "ARTIST - TITLE" naming standard when a real artist
            // is present and a title can be worked out; otherwise leave as-is.
            $nameCanon = \App\Services\ProductNameNormalizer::canonical($product_details['artist'] ?? '', $product_details['name'] ?? '');
            if ($nameCanon['confident']) {
                $product_details['name'] = $nameCanon['name'];
                $product_details['artist'] = \App\Services\ProductNameNormalizer::properArtistCase($product_details['artist']);
            }

            // Block obvious duplicates before they land. The create form already
            // warns in real time; this is the server-side backstop for direct
            // posts / stale pages. Same barcode or same "ARTIST - TITLE" as an
            // existing active product -> send them back to add stock instead.
            $dupService = app(\App\Services\ProductDuplicateService::class);
            $conflict = $dupService->findConflict(
                $business_id,
                $product_details['name'] ?? '',
                $product_details['artist'] ?? '',
                $request->input('sku')
            );
            if (!empty($conflict)) {
                return redirect()->back()->withInput()->with('status', [
                    'success' => 0,
                    'msg' => $dupService->conflictMessage($conflict),
                ]);
            }

            DB::beginTransaction();



            $product = Product::create($product_details);

            if (empty(trim($request->input('sku')))) {
                $sku = $this->productUtil->generateProductSku($product->id);
                $product->sku = $sku;
                $product->save();
            }

            $product->product_custom_field1 = $request->product_custom_field1;
            $product->save();

            //Add product locations
            $product_locations = $request->input('product_locations');
            if (!empty($product_locations)) {
                $product->product_locations()->sync($product_locations);
            }
            
            if ($product->type == 'single') {
                $this->productUtil->createSingleProductVariation($product->id, $product->sku, $request->input('single_dpp'), $request->input('single_dpp_inc_tax'), $request->input('profit_percent'), $request->input('single_dsp'), $request->input('single_dsp_inc_tax'));
            } elseif ($product->type == 'variable') {
                if (!empty($request->input('product_variation'))) {
                    $input_variations = $request->input('product_variation');
                    $this->productUtil->createVariableProductVariations($product->id, $input_variations);
                }
            } elseif ($product->type == 'combo') {

                //Create combo_variations array by combining variation_id and quantity.
                $combo_variations = [];
                if (!empty($request->input('composition_variation_id'))) {
                    $composition_variation_id = $request->input('composition_variation_id');
                    $quantity = $request->input('quantity');
                    $unit = $request->input('unit');

                    foreach ($composition_variation_id as $key => $value) {
                        $combo_variations[] = [
                                'variation_id' => $value,
                                'quantity' => $this->productUtil->num_uf($quantity[$key]),
                                'unit_id' => $unit[$key]
                            ];
                    }
                }

                $this->productUtil->createSingleProductVariation($product->id, $product->sku, $request->input('item_level_purchase_price_total'), $request->input('purchase_price_inc_tax'), $request->input('profit_percent'), $request->input('selling_price'), $request->input('selling_price_inc_tax'), $combo_variations);
            }

            //Add product racks details.
            $product_racks = $request->get('product_racks', null);
            if (!empty($product_racks)) {
                $this->productUtil->addRackDetails($business_id, $product->id, $product_racks);
            }

            //Set Module fields
            if (!empty($request->input('has_module_data'))) {
                $this->moduleUtil->getModuleData('after_product_saved', ['product' => $product, 'request' => $request]);
            }

            Media::uploadMedia($product->business_id, $product, $request, 'product_brochure', true);


            DB::commit();

            // Real-time website push — a brand-new product (e.g. a preorder
            // SKU) used to sit invisible until the next scheduled POS import
            // pass. This creates it on nivessa.com within seconds instead.
            // Never let a website/network hiccup fail the product save.
            try {
                (new \App\Services\NivessaStockNotifier())->pushProductChanged([(int) $product->id]);
            } catch (\Throwable $pushEx) {
                \Log::warning('Product create website push failed: ' . $pushEx->getMessage());
            }

            $output = ['success' => 1,
                            'msg' => __('product.product_added_success')
                        ];
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            
            $output = ['success' => 0,
                            'msg' => __("messages.something_went_wrong")
                        ];
            return redirect('products')->with('status', $output);
        }

        if ($request->input('submit_type') == 'submit_n_add_opening_stock') {
            return redirect()->action(
                'OpeningStockController@add',
                ['product_id' => $product->id]
            );
        } elseif ($request->input('submit_type') == 'submit_n_add_selling_prices') {
            return redirect()->action(
                'ProductController@addSellingPrices',
                [$product->id]
            );
        } elseif ($request->input('submit_type') == 'save_n_add_another') {
            return redirect()->action(
                'ProductController@create'
            )->with('status', $output);
        }

        return redirect('products')->with('status', $output);
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Product  $product
     * @return Response
     */
    public function show($id)
    {
        if (!auth()->user()->can('product.view')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $this->getBusinessId();
        $details = $this->productUtil->getRackDetails($business_id, $id, true);

        return view('product.show')->with(compact('details'));
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @param  int  $id
     * @return Response
     */
    public function edit($id)
    {
        if (!auth()->user()->can('product.update')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $this->getBusinessId();
        $categories = Category::forDropdown($business_id, 'product');
        $category_combos = Category::flattenedProductCategoryCombos($business_id);
        $brands = Brands::forDropdown($business_id);
        
        $tax_dropdown = TaxRate::forBusinessDropdown($business_id, true, true);
        $taxes = $tax_dropdown['tax_rates'];
        $tax_attributes = $tax_dropdown['attributes'];

        $barcode_types = $this->barcode_types;
        
        $product = Product::where('business_id', $business_id)
                            ->with([
                                'product_locations',
                                'product_variations.variations.variation_location_details',
                            ])
                            ->where('id', $id)
                            ->firstOrFail();

        //Sub-category
        $sub_categories = [];
        $sub_categories = Category::where('business_id', $business_id)
                        ->where('parent_id', $product->category_id)
                        ->pluck('name', 'id')
                        ->toArray();
        $sub_categories = [ "" => "None"] + $sub_categories;
        
        $default_profit_percent = request()->session()->get('business.default_profit_percent');

        //Get units.
        $units = Unit::forDropdown($business_id, true);
        $sub_units = $this->productUtil->getSubUnits($business_id, $product->unit_id, true);
        
        //Get all business locations
        $business_locations = BusinessLocation::forDropdown($business_id);
        //Rack details
        $rack_details = $this->productUtil->getRackDetails($business_id, $id);

        $selling_price_group_count = SellingPriceGroup::countSellingPriceGroups($business_id);

        $module_form_parts = $this->moduleUtil->getModuleData('product_form_part');
        $product_types = $this->product_types();
        $common_settings = $this->getSessionValue('business.common_settings', []);
        $warranties = Warranty::forDropdown($business_id);

        //product screen view from module
        $pos_module_data = $this->moduleUtil->getModuleData('get_product_screen_top_view');

        $alert_quantity = !is_null($product->alert_quantity) ? $this->productUtil->num_f($product->alert_quantity, false, null, true) : null;

        return view('product.edit')
                ->with(compact(
                    'categories',
                    'category_combos',
                    'brands',
                    'units',
                    'sub_units',
                    'taxes',
                    'tax_attributes',
                    'barcode_types',
                    'product',
                    'sub_categories',
                    'default_profit_percent',
                    'business_locations',
                    'rack_details',
                    'selling_price_group_count',
                    'module_form_parts',
                    'product_types',
                    'common_settings',
                    'warranties',
                    'pos_module_data',
                    'alert_quantity'
                ));
    }

    /**
     * Set current stock (quantity on hand) for a product. This overwrites qty_available
     * per location/variation instead of adding like opening stock.
     *
     * @param  \Illuminate\Http\Request  $request  expects current_stock[location_id][variation_id] = quantity
     * @param  int  $id  product id
     * @return \Illuminate\Http\JsonResponse
     */
    /**
     * Record that the current logged-in user edited the given product(s), so the
     * products list "Last updated by" column can attribute the change to a real
     * person instead of falling back to "System". Mirrors the activity log written
     * in update(). No-ops when there is no authenticated user (console/background
     * jobs) so automated touches correctly stay "System". Never throws — a logging
     * failure must not break the surrounding save.
     *
     * @param int|int[] $productIds one product id or a list of ids
     */
    private function logProductEdited($productIds): void
    {
        $user = auth()->user();
        if (!$user) {
            return;
        }
        $ids = is_array($productIds) ? $productIds : [$productIds];
        foreach ($ids as $pid) {
            try {
                $product = Product::find($pid);
                if (!$product) {
                    continue;
                }
                $log = activity()
                    ->performedOn($product)
                    ->causedBy($user)
                    ->log('edited');
                $log->business_id = $product->business_id;
                $log->save();
            } catch (\Throwable $e) {
                \Log::warning('Product edit activity log failed: ' . $e->getMessage());
            }
        }
    }

    /**
     * Write a stock change to the activity log (Reports > Activity Log) so
     * manual counts and automatic resets are traceable per product.
     */
    private function logStockChange($product_id, $note)
    {
        try {
            $product = Product::find($product_id);
            if (!$product) {
                return;
            }
            $log = activity()
                ->performedOn($product)
                ->causedBy(auth()->user())
                ->withProperties(['update_note' => $product->name . ' - ' . $note])
                ->log('stock_changed');
            $log->business_id = $product->business_id;
            $log->save();
        } catch (\Throwable $e) {
            Log::warning('logStockChange failed for product ' . $product_id . ': ' . $e->getMessage());
        }
    }

    private function stockLocationName($location_id)
    {
        $location = BusinessLocation::find($location_id);
        return $location ? $location->name : ('location ' . $location_id);
    }

    public function setCurrentStock(Request $request, $id)
    {
        if (!auth()->user()->can('product.update')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $request->session()->get('user.business_id');
        $product = Product::where('business_id', $business_id)
            ->where('id', $id)
            ->with(['product_variations.variations', 'product_locations'])
            ->first();

        if (!$product) {
            return response()->json(['success' => false, 'msg' => __('product.product_not_found')], 404);
        }

        if (empty($product->enable_stock)) {
            return response()->json(['success' => false, 'msg' => __('product.manage_stock') . ' is disabled for this product.'], 422);
        }

        $valid_location_ids = $product->product_locations->pluck('id')->toArray();
        $valid_variation_ids = Variation::where('product_id', $product->id)->pluck('id')->toArray();

        $current_stock = $request->input('current_stock', []);
        if (!is_array($current_stock)) {
            return response()->json(['success' => false, 'msg' => 'Invalid request.'], 422);
        }

        $stock_changes = [];
        try {
            DB::beginTransaction();
            $updated_count = 0;

            foreach ($current_stock as $location_id => $variations) {
                $location_id = (int) $location_id;
                if (!in_array($location_id, $valid_location_ids)) {
                    continue;
                }
                if (!is_array($variations)) {
                    continue;
                }
                foreach ($variations as $variation_id => $qty) {
                    $variation_id = (int) $variation_id;
                    if (!in_array($variation_id, $valid_variation_ids)) {
                        continue;
                    }
                    $quantity = $this->productUtil->num_uf($qty);
                    if ($quantity < 0) {
                        $quantity = 0;
                    }

                    $variation = Variation::find($variation_id);
                    if (!$variation || (int) $variation->product_id !== (int) $product->id) {
                        continue;
                    }

                    // Some (variation_id, location_id) pairs have MORE THAN ONE
                    // stock row already (data corruption from somewhere upstream
                    // — under investigation). updateOrCreate() only ever touches
                    // the first one it finds, silently ignoring the rest, so the
                    // total (which sums ALL of them) never matches what was set
                    // here — e.g. total 57, this dialog only shows/edits a
                    // leftover "3" row, "set to 0" lands as 57-3=54, not 0.
                    // Consolidate onto one row every time this saves so the
                    // total is exactly what was typed, and duplicates self-heal
                    // as products get touched through this dialog.
                    $existing = VariationLocationDetails::where('variation_id', $variation_id)
                        ->where('location_id', $location_id)
                        ->orderBy('id')
                        ->get();
                    $stock_changes[] = $this->stockLocationName($location_id) . ': '
                        . (float) $existing->sum('qty_available') . ' -> ' . (float) $quantity;
                    if ($existing->count() > 1) {
                        $keep = $existing->first();
                        VariationLocationDetails::where('variation_id', $variation_id)
                            ->where('location_id', $location_id)
                            ->where('id', '!=', $keep->id)
                            ->delete();
                    }

                    VariationLocationDetails::updateOrCreate(
                        [
                            'variation_id'  => $variation_id,
                            'location_id'   => $location_id,
                        ],
                        [
                            'product_id'            => $product->id,
                            'product_variation_id'   => $variation->product_variation_id,
                            'qty_available'         => $quantity,
                        ]
                    );
                    $updated_count++;
                }
            }

            if ($updated_count === 0) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'msg'     => __('product.set_current_stock_no_values'),
                ], 422);
            }

            DB::commit();

            $this->logStockChange($product->id, 'Set Current Stock: ' . implode(', ', $stock_changes));

            // Real-time website push — this quick-stock action bypasses the
            // normal update() save path, so without this the site wouldn't
            // see the new quantity until the next scheduled POS sync pass.
            try {
                (new \App\Services\NivessaStockNotifier())->push([(int) $product->id]);
            } catch (\Throwable $pushEx) {
                Log::warning('Set current stock website push failed: ' . $pushEx->getMessage());
            }

            // Return saved values so frontend can update UI and user can verify response
            $saved_stock = [];
            foreach ($current_stock as $location_id => $variations) {
                $location_id = (int) $location_id;
                if (!in_array($location_id, $valid_location_ids) || !is_array($variations)) {
                    continue;
                }
                foreach ($variations as $variation_id => $qty) {
                    $variation_id = (int) $variation_id;
                    if (in_array($variation_id, $valid_variation_ids)) {
                        $saved_stock[$location_id][$variation_id] = max(0, $this->productUtil->num_uf($qty));
                    }
                }
            }

            return response()->json([
                'success' => true,
                'msg'     => __('product.current_stock_updated'),
                'updated_count' => $updated_count,
                'saved_stock' => $saved_stock,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Set current stock failed: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'msg'     => __('messages.something_went_wrong'),
            ], 500);
        }
    }

    /**
     * One-click: zero out a single product's stock across every
     * location/variation and push the change to the website immediately
     * (same NivessaStockNotifier path setCurrentStock uses), instead of
     * waiting on the nightly sync. Snapshots the before-quantities to
     * storage/app/admin-snapshots so it's reversible via
     * /admin/admin-action-history (action 'zero-single-product-stock').
     */
    public function zeroStock(Request $request, $id)
    {
        if (
            !auth()->user()->can('product.update') &&
            !auth()->user()->can('product.opening_stock') &&
            !$this->productUtil->is_admin(auth()->user())
        ) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $request->session()->get('user.business_id');
        $product = Product::where('business_id', $business_id)->where('id', $id)->first();

        if (!$product) {
            return response()->json(['success' => false, 'msg' => __('product.product_not_found')], 404);
        }

        if (empty($product->enable_stock)) {
            return response()->json(['success' => false, 'msg' => __('product.manage_stock') . ' is disabled for this product.'], 422);
        }

        $rows = DB::table('variation_location_details as vld')
            ->join('variations as v', 'v.id', '=', 'vld.variation_id')
            ->where('v.product_id', $product->id)
            ->where('vld.qty_available', '>', 0)
            ->select('vld.id', 'vld.qty_available')
            ->get();

        if ($rows->isEmpty()) {
            // Already 0 here — but the website may not know that yet (e.g. it
            // was zeroed by something that didn't push, or the push never
            // landed). Push anyway so this button doubles as "force this
            // product to re-sync to the website right now."
            try {
                (new \App\Services\NivessaStockNotifier())->push([(int) $product->id], true);
            } catch (\Throwable $pushEx) {
                Log::warning('Zero stock re-sync push failed for product ' . $id . ': ' . $pushEx->getMessage());
            }
            return response()->json(['success' => true, 'msg' => 'Stock was already 0 in the ERP — pushed a re-sync to the website.', 'zeroed' => 0]);
        }

        $snapshotRows = $rows->map(function ($r) {
            return ['id' => $r->id, 'qty_available' => $r->qty_available];
        })->all();

        try {
            DB::beginTransaction();
            foreach ($rows->pluck('id')->chunk(500) as $chunk) {
                DB::table('variation_location_details')
                    ->whereIn('id', $chunk->all())
                    ->update(['qty_available' => 0, 'updated_at' => now()]);
            }
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Zero stock failed for product ' . $id . ': ' . $e->getMessage());
            return response()->json(['success' => false, 'msg' => __('messages.something_went_wrong')], 500);
        }

        $this->logStockChange($product->id, 'Zero Stock: ' . $rows->sum('qty_available') . ' -> 0');

        $snapshotKey = 'zero-single-product-stock-' . now()->format('Y-m-d_His') . '-p' . $product->id;
        Storage::disk('local')->put(
            "admin-snapshots/{$snapshotKey}.json",
            json_encode([
                'timestamp'    => now()->toDateTimeString(),
                'action'       => 'zero-single-product-stock',
                'business_id'  => $business_id,
                'product_id'   => (int) $product->id,
                'product_name' => $product->name,
                'rows'         => $snapshotRows,
            ], JSON_PRETTY_PRINT)
        );

        try {
            (new \App\Services\NivessaStockNotifier())->push([(int) $product->id], true);
        } catch (\Throwable $pushEx) {
            Log::warning('Zero stock website push failed for product ' . $id . ': ' . $pushEx->getMessage());
        }

        return response()->json([
            'success'      => true,
            'msg'          => 'Stock zeroed for "' . $product->name . '" and pushed to the website instantly.',
            'zeroed'       => count($snapshotRows),
            'snapshot_key' => $snapshotKey,
        ]);
    }

    /**
     * Small standalone page to quickly set current stock from product list.
     *
     * @param \Illuminate\Http\Request $request
     * @param int $id
     * @return \Illuminate\Http\Response
     */
    public function setCurrentStockQuickPage(Request $request, $id)
    {
        if (
            !auth()->user()->can('product.update') &&
            !auth()->user()->can('product.opening_stock') &&
            !$this->productUtil->is_admin(auth()->user())
        ) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $request->session()->get('user.business_id');

        $product = Product::where('business_id', $business_id)
            ->where('id', $id)
            ->with([
                'product_locations',
                'product_variations.variations.variation_location_details',
            ])
            ->firstOrFail();

        if (empty($product->enable_stock)) {
            abort(404);
        }

        return view('product.set_current_stock_quick')
            ->with(compact('product'));
    }


    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $id
     * @return Response
     */
    public function update(Request $request, $id)
    {
        if (!auth()->user()->can('product.update')) {
            abort(403, 'Unauthorized action.');
        }

        // Diagnostic: capture what every save attempt looks like, in case the
        // cost edits keep silently rolling back. Drops one JSON file per
        // attempt into storage/product-update-debug/ — viewable via
        // /admin/product-update-debug. Trim once we know what's wrong.
        $__debugKey = now()->format('Ymd_His') . '_p' . $id . '_u' . (auth()->id() ?: 'anon');
        $__debugPayload = [
            'timestamp' => now()->toDateTimeString(),
            'product_id' => (int) $id,
            'user_id' => auth()->id(),
            'user_name' => auth()->user() ? trim((auth()->user()->first_name ?? '') . ' ' . (auth()->user()->last_name ?? '')) : null,
            'submit_type' => $request->input('submit_type'),
            'cost_fields' => [
                'single_variation_id' => $request->input('single_variation_id'),
                'single_dpp' => $request->input('single_dpp'),
                'single_dpp_inc_tax' => $request->input('single_dpp_inc_tax'),
                'single_dsp' => $request->input('single_dsp'),
                'single_dsp_inc_tax' => $request->input('single_dsp_inc_tax'),
                'profit_percent' => $request->input('profit_percent'),
            ],
            'identity_fields' => [
                'name' => $request->input('name'),
                'sku' => $request->input('sku'),
                'category_id' => $request->input('category_id'),
                'sub_category_id' => $request->input('sub_category_id'),
                'tax_type' => $request->input('tax_type'),
                'unit_id' => $request->input('unit_id'),
                'barcode_type' => $request->input('barcode_type'),
                'brand_id' => $request->input('brand_id'),
            ],
        ];

        // Validate required fields
        $request->validate([
            'category_id' => 'required|integer|exists:categories,id',
            'sub_category_id' => 'required|integer|exists:categories,id',
            'single_dpp_inc_tax' => 'required|numeric|min:0.01',
            'discogs_release_id' => ['nullable', 'regex:~/release/\d+|^\s*\[?r?\d+\]?\s*$~i'],
            'condition' => 'nullable|string|max:40',
            'sleeve_condition' => 'nullable|string|max:40',
        ], [
            'discogs_release_id.regex' => 'Discogs Release ID must be the number or the Discogs release link',
            'category_id.required' => __('product.category') . ' is required',
            'category_id.exists' => __('product.category') . ' is invalid',
            'sub_category_id.required' => __('product.sub_category') . ' is required',
            'sub_category_id.exists' => __('product.sub_category') . ' is invalid',
            'single_dpp_inc_tax.required' => 'Cost (what you paid) is required — type the amount you paid the supplier',
            'single_dpp_inc_tax.numeric' => 'Cost (what you paid) must be a number',
            'single_dpp_inc_tax.min' => 'Cost (what you paid) must be greater than $0',
        ]);

        try {
            $business_id = $request->session()->get('user.business_id');
            $product_details = $request->only(['name', 'brand_id', 'artist', 'unit_id', 'category_id', 'sub_category_id', 'tax', 'barcode_type', 'sku', 'alert_quantity', 'tax_type', 'weight', 'product_custom_field1', 'product_custom_field2', 'product_custom_field3', 'product_custom_field4', 'product_description', 'sub_unit_ids']);

            DB::beginTransaction();
            
            $product = Product::where('business_id', $business_id)
                                ->where('id', $id)
                                ->with(['product_variations'])
                                ->first();

            $module_form_fields = $this->moduleUtil->getModuleFormField('product_form_fields');
            if (!empty($module_form_fields)) {
                foreach ($module_form_fields as $column) {
                    $product->$column = $request->input($column);
                }
            }

            $product->brand_id = $product_details['brand_id'];
            $artistBefore = trim((string) $product->artist);
            // Same casing standard as the name: "DEFTONES" -> "Deftones".
            $product->artist = trim((string) ($product_details['artist'] ?? '')) !== ''
                ? \App\Services\ProductNameNormalizer::properArtistCase($product_details['artist'])
                : $product_details['artist'];
            // Enforce "ARTIST - TITLE" when a real artist + derivable title exist.
            $nameCanon = \App\Services\ProductNameNormalizer::canonical($product_details['artist'] ?? '', $product_details['name'] ?? '');
            $product->name = $nameCanon['confident'] ? $nameCanon['name'] : $product_details['name'];
            // unit_id + barcode_type are NOT NULL on the products table. The edit form
            // ships them as hidden inputs pre-populated from the row — but legacy
            // imports occasionally leave them blank, which then submits empty and
            // makes the whole save roll back. Keep the existing value if the form
            // didn't carry a new one.
            $product->unit_id = !empty($product_details['unit_id']) ? $product_details['unit_id'] : $product->unit_id;
            $product->category_id = $product_details['category_id'];
            $product->sub_category_id = $request->input('sub_category_id');
            $product->tax = 1;
            $product->barcode_type = !empty($product_details['barcode_type']) ? $product_details['barcode_type'] : ($product->barcode_type ?: 'C128');
            $product->sku = $product_details['sku'];
            $product->alert_quantity = null;
            // products.tax_type is enum('inclusive','exclusive') NOT NULL with no default.
            // The form's tax_type select is hidden via `.hide` for Nivessa (resale cert =
            // no price-tax math) and an empty submission would otherwise cause the whole
            // update to silently roll back. Default to whatever's already on the product,
            // else 'exclusive' — the value is unused in our tax flow anyway.
            $product->tax_type = !empty($product_details['tax_type'])
                ? $product_details['tax_type']
                : ($product->tax_type ?: 'exclusive');
            $product->tax_exempt = (!empty($request->input('tax_exempt')) && $request->input('tax_exempt') == 1) ? 1 : 0;
            $product->weight = $product_details['weight']??0;
            $product->product_description = $product_details['product_description'];

            if (!empty($request->input('enable_stock')) &&  $request->input('enable_stock') == 1) {
                $product->enable_stock = 1;
            } else {
                $product->enable_stock = 0;
            }


            $product->not_for_selling = (!empty($request->input('not_for_selling')) &&  $request->input('not_for_selling') == 1) ? 1 : 0;

            if (!empty($request->input('sub_category_id'))) {
                $product->sub_category_id = $request->input('sub_category_id');
            } else {
                $product->sub_category_id = null;
            }
            
            $expiry_enabled = $request->session()->get('business.enable_product_expiry');
            if (!empty($expiry_enabled)) {
                if (!empty($request->input('expiry_period_type')) && !empty($request->input('expiry_period')) && ($product->enable_stock == 1)) {
                    $product->expiry_period_type = $request->input('expiry_period_type');
                    $product->expiry_period = $this->productUtil->num_uf($request->input('expiry_period'));
                } else {
                    $product->expiry_period_type = null;
                    $product->expiry_period = null;
                }
            }

            if (!empty($request->input('enable_sr_no')) &&  $request->input('enable_sr_no') == 1) {
                $product->enable_sr_no = 1;
            } else {
                $product->enable_sr_no = 0;
            }

            //upload document
            $file_name = $this->productUtil->uploadFile($request, 'image', config('constants.product_img_path'), 'image');
            if (!empty($file_name)) {

                //If previous image found then remove
                if (!empty($product->image_path) && file_exists($product->image_path)) {
                    unlink($product->image_path);
                }
                
                $product->image = $file_name;
                //If product image is updated update woocommerce media id
                if (!empty($product->woocommerce_media_id)) {
                    $product->woocommerce_media_id = null;
                }
            }

            $product->product_custom_field1 = $request->input('product_custom_field1');
            $product->product_custom_field2 = $request->input('product_custom_field2');
            $product->product_custom_field3 = $request->input('product_custom_field3');
            $product->product_custom_field4 = $request->input('product_custom_field4');
            
            // Save bin_position, listing_location, and format
            $product->bin_position = $request->input('bin_position');
            $product->listing_location = $request->input('listing_location');
            $product->format = $request->input('format');

            // Record + sleeve grade. Only touched when the form sent them, so
            // other callers and ungraded categories keep what they have.
            foreach (['condition', 'sleeve_condition'] as $gradeField) {
                if ($request->has($gradeField)) {
                    $product->{$gradeField} = trim((string) $request->input($gradeField)) ?: null;
                }
            }

            // A changed release id is applied after the commit (Discogs lookup
            // + new cover). A photo uploaded in this same save wins over the cover.
            $newReleaseId = null;
            if ($request->has('discogs_release_id')) {
                $rawRelease = trim((string) $request->input('discogs_release_id'));
                $typedRelease = preg_match('~/release/(\d+)~i', $rawRelease, $rm) || preg_match('~(\d+)~', $rawRelease, $rm) ? (int) $rm[1] : 0;
                if ($typedRelease !== (int) $product->discogs_release_id) {
                    if (!empty($file_name) || $typedRelease < 1) {
                        $product->discogs_release_id = $typedRelease ?: null;
                    } else {
                        $newReleaseId = $typedRelease;
                    }
                }
            }

            $product->save();
            $product->touch();

            //Add product locations
            $product_locations = !empty($request->input('product_locations')) ?
                                $request->input('product_locations') : [];

            $permitted_locations = auth()->user()->permitted_locations();
            //If not assigned location exists don't remove it
            if ($permitted_locations != 'all') {
                $existing_product_locations = $product->product_locations()->pluck('id');

                foreach($existing_product_locations as $pl) {
                    if(!in_array($pl, $permitted_locations)) {
                        $product_locations[] = $pl;
                    }
                }
            }

            $this->clearStockForDroppedLocations($product, $product_locations);
            $product->product_locations()->sync($product_locations);

            if ($product->type == 'single') {
                $single_data = $request->only(['single_variation_id', 'single_dpp', 'single_dpp_inc_tax', 'single_dsp_inc_tax', 'profit_percent', 'single_dsp']);
                $variation = Variation::find($single_data['single_variation_id']);

                $variation->sub_sku = $product->sku;
                $variation->default_purchase_price = $this->productUtil->num_uf($single_data['single_dpp']);
                $variation->dpp_inc_tax = $this->productUtil->num_uf($single_data['single_dpp_inc_tax']);
                $variation->profit_percent = $this->productUtil->num_uf($single_data['profit_percent']);
                $variation->default_sell_price = $this->productUtil->num_uf($single_data['single_dsp']);
                $variation->sell_price_inc_tax = $this->productUtil->num_uf($single_data['single_dsp_inc_tax']);
                $variation->save();



                Media::uploadMedia($product->business_id, $variation, $request, 'variation_images');
            } elseif ($product->type == 'variable') {
                //Update existing variations
                $input_variations_edit = $request->get('product_variation_edit');
                if (!empty($input_variations_edit)) {
                    $this->productUtil->updateVariableProductVariations($product->id, $input_variations_edit);
                }

                //Add new variations created.
                $input_variations = $request->input('product_variation');
                if (!empty($input_variations)) {
                    $this->productUtil->createVariableProductVariations($product->id, $input_variations);
                }
            } elseif ($product->type == 'combo') {

                //Create combo_variations array by combining variation_id and quantity.
                $combo_variations = [];
                if (!empty($request->input('composition_variation_id'))) {
                    $composition_variation_id = $request->input('composition_variation_id');
                    $quantity = $request->input('quantity');
                    $unit = $request->input('unit');

                    foreach ($composition_variation_id as $key => $value) {
                        $combo_variations[] = [
                                'variation_id' => $value,
                                'quantity' => $quantity[$key],
                                'unit_id' => $unit[$key]
                            ];
                    }
                }

                $variation = Variation::find($request->input('combo_variation_id'));
                $variation->sub_sku = $product->sku;
                $variation->default_purchase_price = $this->productUtil->num_uf($request->input('item_level_purchase_price_total'));
                $variation->dpp_inc_tax = $this->productUtil->num_uf($request->input('purchase_price_inc_tax'));
                $variation->profit_percent = $this->productUtil->num_uf($request->input('profit_percent'));
                $variation->default_sell_price = $this->productUtil->num_uf($request->input('selling_price'));
                $variation->sell_price_inc_tax = $this->productUtil->num_uf($request->input('selling_price_inc_tax'));
                $variation->combo_variations = $combo_variations;
                $variation->save();
            }

            //Add product racks details.
            $product_racks = $request->get('product_racks', null);
            if (!empty($product_racks)) {
                $this->productUtil->addRackDetails($business_id, $product->id, $product_racks);
            }

            $product_racks_update = $request->get('product_racks_update', null);
            if (!empty($product_racks_update)) {
                $this->productUtil->updateRackDetails($business_id, $product->id, $product_racks_update);
            }

            //Set Module fields
            if (!empty($request->input('has_module_data'))) {
                $this->moduleUtil->getModuleData('after_product_saved', ['product' => $product, 'request' => $request]);
            }
            
            Media::uploadMedia($product->business_id, $product, $request, 'product_brochure', true);

            DB::commit();

            // Same as the products list's Discogs ID box: saves the id, brings in
            // that release's cover and refreshes the photo on nivessa.com.
            if ($newReleaseId) {
                try {
                    $request->merge(['release_id' => $newReleaseId]);
                    $this->setDiscogsReleaseId($request, $id);
                } catch (\Throwable $relEx) {
                    \Log::warning('Product update Discogs release failed: ' . $relEx->getMessage());
                }
            }

            // Real-time website push — same as the create path (see store()):
            // pushes the full edited record (name, price, category, custom
            // fields, ...) so an edit shows on nivessa.com within seconds
            // instead of on the next scheduled POS import pass. If the
            // product doesn't exist on the site yet, the website handler
            // creates it. Never let a website/network hiccup fail the save.
            try {
                // A hand-corrected artist must reach the website too, or the
                // listing keeps the old artist and its cover lookup (Janet
                // Jackson entered as Gary Numan showed Numan's cover, 11/5/26).
                $artistChanged = strcasecmp($artistBefore, trim((string) $product->artist)) !== 0
                    && trim((string) $product->artist) !== '';
                (new \App\Services\NivessaStockNotifier())->pushProductChanged([(int) $id], $artistChanged ? ['artist'] : []);
            } catch (\Throwable $pushEx) {
                \Log::warning('Product update website push failed: ' . $pushEx->getMessage());
            }

            // Record who last edited this product into the existing activity_log
            // table (no migration needed). The products list reads the latest
            // causer per product to show a "Last updated by" column. Never let a
            // logging failure roll back a successful save.
            try {
                $logActivity = activity()
                    ->performedOn($product)
                    ->causedBy(auth()->user())
                    ->log('edited');
                $logActivity->business_id = $business_id;
                $logActivity->save();
            } catch (\Throwable $logEx) {
                \Log::warning('Product edit activity log failed: ' . $logEx->getMessage());
            }

            // Diagnostic: also capture the AFTER state for cost columns so we
            // can confirm the variation row actually got the new value.
            if (isset($variation) && $variation && isset($variation->id)) {
                $after = DB::table('variations')->where('id', $variation->id)
                    ->select('default_purchase_price', 'dpp_inc_tax', 'default_sell_price', 'sell_price_inc_tax')
                    ->first();
                $__debugPayload['variation_after'] = $after ? (array) $after : null;
            }
            $__debugPayload['result'] = 'success';
            \Storage::disk('local')->put("product-update-debug/{$__debugKey}.json", json_encode($__debugPayload, JSON_PRETTY_PRINT));

            $output = ['success' => 1,
                            'msg' => __('product.product_updated_success')
                        ];
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());

            $__debugPayload['result'] = 'exception';
            $__debugPayload['exception'] = [
                'class' => get_class($e),
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ];
            \Storage::disk('local')->put("product-update-debug/{$__debugKey}.json", json_encode($__debugPayload, JSON_PRETTY_PRINT));

            $output = ['success' => 0,
                            'msg' => $e->getMessage()
                        ];
        }

        // AJAX clients (the edit page's Update button) just want the status —
        // skip the redirect-to-products-list round trip that takes seconds on
        // a large catalog.
        if ($request->ajax() || $request->wantsJson()) {
            return response()->json($output, $output['success'] ? 200 : 422);
        }

        if ($request->input('submit_type') == 'update_n_edit_opening_stock') {
            return redirect()->action(
                'OpeningStockController@add',
                ['product_id' => $product->id]
            );
        } elseif ($request->input('submit_type') == 'submit_n_add_selling_prices') {
            return redirect()->action(
                'ProductController@addSellingPrices',
                [$product->id]
            );
        } elseif ($request->input('submit_type') == 'save_n_add_another') {
            return redirect()->action(
                'ProductController@create'
            )->with('status', $output);
        }

        return redirect('products')->with('status', $output);
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Product  $product
     * @return Response
     */
    public function destroy($id)
    {
        if (!auth()->user()->can('product.delete')) {
            abort(403, 'Unauthorized action.');
        }

        if (request()->ajax()) {
            try {
                $business_id = request()->session()->get('user.business_id');

                $can_be_deleted = true;
                $error_msg = '';

                //Check if any purchase or transfer exists
                $count = PurchaseLine::join(
                    'transactions as T',
                    'purchase_lines.transaction_id',
                    '=',
                    'T.id'
                )
                                    ->whereIn('T.type', ['purchase'])
                                    ->where('T.business_id', $business_id)
                                    ->where('purchase_lines.product_id', $id)
                                    ->count();
                if ($count > 0) {
                    $can_be_deleted = false;
                    $error_msg = __('lang_v1.purchase_already_exist');
                } else {
                    //Check if any opening stock sold
                    $count = PurchaseLine::join(
                        'transactions as T',
                        'purchase_lines.transaction_id',
                        '=',
                        'T.id'
                     )
                                    ->where('T.type', 'opening_stock')
                                    ->where('T.business_id', $business_id)
                                    ->where('purchase_lines.product_id', $id)
                                    ->where('purchase_lines.quantity_sold', '>', 0)
                                    ->count();
                    if ($count > 0) {
                        $can_be_deleted = false;
                        $error_msg = __('lang_v1.opening_stock_sold');
                    } else {
                        //Check if any stock is adjusted
                        $count = PurchaseLine::join(
                            'transactions as T',
                            'purchase_lines.transaction_id',
                            '=',
                            'T.id'
                        )
                                    ->where('T.business_id', $business_id)
                                    ->where('purchase_lines.product_id', $id)
                                    ->where('purchase_lines.quantity_adjusted', '>', 0)
                                    ->count();
                        if ($count > 0) {
                            $can_be_deleted = false;
                            $error_msg = __('lang_v1.stock_adjusted');
                        }
                    }
                }

                $product = Product::where('id', $id)
                                ->where('business_id', $business_id)
                                ->with('variations')
                                ->first();
        
                //Check if product is added as an ingredient of any recipe
                if ($this->moduleUtil->isModuleInstalled('Manufacturing')) {
                    $variation_ids = $product->variations->pluck('id');

                    $exists_as_ingredient = \Modules\Manufacturing\Entities\MfgRecipeIngredient::whereIn('variation_id', $variation_ids)
                        ->exists();
                        if ($exists_as_ingredient) {
                            $can_be_deleted = false;
                            $error_msg = __('manufacturing::lang.added_as_ingredient');
                        }
                }

                if ($can_be_deleted) {
                    if (!empty($product)) {
                        DB::beginTransaction();
                        //Delete variation location details
                        VariationLocationDetails::where('product_id', $id)
                                                ->delete();
                        $product->delete();

                        DB::commit();
                    }

                    $output = ['success' => true,
                                'msg' => __("lang_v1.product_delete_success")
                            ];
                } else {
                    $output = ['success' => false,
                                'msg' => $error_msg
                            ];
                }
            } catch (\Exception $e) {
                DB::rollBack();
                \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
                
                $output = ['success' => false,
                                'msg' => __("messages.something_went_wrong")
                            ];
            }

            return $output;
        }
    }
    
    /**
     * Get subcategories list for a category.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return Response
     */
    public function getSubCategories(Request $request)
    {
        if (!empty($request->input('cat_id'))) {
            $category_id = $request->input('cat_id');
            $business_id = $request->session()->get('user.business_id');
            $sub_categories = Category::where('business_id', $business_id)
                        ->where('parent_id', $category_id)
                        ->select(['name', 'id'])
                        ->get();

            $html = '<option value="">None</option>';
            if (!empty($sub_categories)) {
                foreach ($sub_categories as $sub_category) {
                    $html .= '<option value="' . $sub_category->id .'">' .$sub_category->name . '</option>';
                }
            }
            echo $html;
            exit;
        }
    }

    /**
     * Get product form parts.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return Response
     */
    public function getProductVariationFormPart(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $business = Business::findorfail($business_id);
        $profit_percent = $business->default_profit_percent;

        $action = $request->input('action');
        if ($request->input('action') == "add") {
            if ($request->input('type') == 'single') {
                return view('product.partials.single_product_form_part')
                        ->with(['profit_percent' => $profit_percent]);
            } elseif ($request->input('type') == 'variable') {
                $variation_templates = VariationTemplate::where('business_id', $business_id)->pluck('name', 'id')->toArray();
                $variation_templates = [ "" => __('messages.please_select')] + $variation_templates;

                return view('product.partials.variable_product_form_part')
                        ->with(compact('variation_templates', 'profit_percent', 'action'));
            } elseif ($request->input('type') == 'combo') {
                return view('product.partials.combo_product_form_part')
                ->with(compact('profit_percent', 'action'));
            }
        } elseif ($request->input('action') == "edit" || $request->input('action') == "duplicate") {
            $product_id = $request->input('product_id');
            $action = $request->input('action');
            if ($request->input('type') == 'single') {
                $product_deatails = ProductVariation::where('product_id', $product_id)
                    ->with(['variations', 'variations.media'])
                    ->first();

                return view('product.partials.edit_single_product_form_part')
                            ->with(compact('product_deatails', 'action'));
            } elseif ($request->input('type') == 'variable') {
                $product_variations = ProductVariation::where('product_id', $product_id)
                        ->with(['variations', 'variations.media'])
                        ->get();
                return view('product.partials.variable_product_form_part')
                        ->with(compact('product_variations', 'profit_percent', 'action'));
            } elseif ($request->input('type') == 'combo') {
                $product_deatails = ProductVariation::where('product_id', $product_id)
                    ->with(['variations', 'variations.media'])
                    ->first();
                $combo_variations = $this->productUtil->__getComboProductDetails($product_deatails['variations'][0]->combo_variations, $business_id);

                $variation_id = $product_deatails['variations'][0]->id;
                $profit_percent = $product_deatails['variations'][0]->profit_percent;
                return view('product.partials.combo_product_form_part')
                ->with(compact('combo_variations', 'profit_percent', 'action', 'variation_id'));
            }
        }
    }
    
    /**
     * Get product form parts.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return Response
     */
    public function getVariationValueRow(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $business = Business::findorfail($business_id);
        $profit_percent = $business->default_profit_percent;

        $variation_index = $request->input('variation_row_index');
        $value_index = $request->input('value_index') + 1;

        $row_type = $request->input('row_type', 'add');

        return view('product.partials.variation_value_row')
                ->with(compact('profit_percent', 'variation_index', 'value_index', 'row_type'));
    }

    /**
     * Get product form parts.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return Response
     */
    public function getProductVariationRow(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $business = Business::findorfail($business_id);
        $profit_percent = $business->default_profit_percent;

        $variation_templates = VariationTemplate::where('business_id', $business_id)
                                                ->pluck('name', 'id')->toArray();
        $variation_templates = [ "" => __('messages.please_select')] + $variation_templates;

        $row_index = $request->input('row_index', 0);
        $action = $request->input('action');

        return view('product.partials.product_variation_row')
                    ->with(compact('variation_templates', 'row_index', 'action', 'profit_percent'));
    }

    /**
     * Get product form parts.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return Response
     */
    public function getVariationTemplate(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $business = Business::findorfail($business_id);
        $profit_percent = $business->default_profit_percent;

        $template = VariationTemplate::where('id', $request->input('template_id'))
                                                ->with(['values'])
                                                ->first();
        $row_index = $request->input('row_index');

        return view('product.partials.product_variation_template')
                    ->with(compact('template', 'row_index', 'profit_percent'));
    }

    /**
     * Return the view for combo product row
     *
     * @param  \Illuminate\Http\Request  $request
     * @return Response
     */
    public function getComboProductEntryRow(Request $request)
    {
        if (request()->ajax()) {
            $product_id = $request->input('product_id');
            $variation_id = $request->input('variation_id');
            $business_id = $request->session()->get('user.business_id');

            if (!empty($product_id)) {
                $product = Product::where('id', $product_id)
                        ->with(['unit'])
                        ->first();

                $query = Variation::where('product_id', $product_id)
                        ->with(['product_variation']);

                if ($variation_id !== '0') {
                    $query->where('id', $variation_id);
                }
                $variations =  $query->get();

                $sub_units = $this->productUtil->getSubUnits($business_id, $product['unit']->id);

                return view('product.partials.combo_product_entry_row')
                ->with(compact('product', 'variations', 'sub_units'));
            }
        }
    }

    /**
     * Retrieves products list.
     *
     * @param  string  $q
     * @param  boolean  $check_qty
     *
     * @return JSON
     */
    public function getProducts()
    {
        if (request()->ajax()) {
            $search_term = request()->input('term', '');
            $location_id = request()->input('location_id', null);
            $check_qty = request()->input('check_qty', false);
            $price_group_id = request()->input('price_group', null);
            $business_id = $this->getBusinessId();
            $not_for_selling = request()->get('not_for_selling', null);
            $price_group_id = request()->input('price_group', '');
            $product_types = request()->get('product_types', []);

            $search_fields = request()->get('search_fields', ['name', 'sku']);
            if (in_array('sku', $search_fields)) {
                $search_fields[] = 'sub_sku';
            }
            $search_fields[] = 'artist';

            // Register search (split=1) by title / artist / SKU: fast matching.
            $variation_ids = null;
            if (request()->input('split') && $location_id && trim($search_term) !== '' && $not_for_selling !== null && !(int) $not_for_selling
                && in_array('name', $search_fields) && in_array('sku', $search_fields)
                && !array_diff($search_fields, ['name', 'sku', 'sub_sku', 'artist'])) {
                $variation_ids = \App\Services\RegisterSearch::forStore((int) $business_id, trim($search_term), (int) $location_id);
            }

            $result = $this->productUtil->filterProduct($business_id, $search_term, $location_id, $not_for_selling, $price_group_id, $product_types, $search_fields, $check_qty, 'like', $variation_ids);
            if ($variation_ids !== null) $result = \App\Services\RegisterSearch::cap($result, trim($search_term));

            // Register search shows title and artist on their own lines.
            if (request()->input('split')) \App\Services\ArtistTitle::fill($result, (int) $business_id);

            return json_encode($result);
        }
    }

    /**
     * Retrieves products list without variation list
     *
     * @param  string  $q
     * @param  boolean  $check_qty
     *
     * @return JSON
     */
    public function getProductsWithoutVariations()
    {
        if (request()->ajax()) {
            $term = request()->input('term', '');
            //$location_id = request()->input('location_id', '');

            //$check_qty = request()->input('check_qty', false);

            $business_id = $this->getBusinessId();

            $products = Product::join('variations', 'products.id', '=', 'variations.product_id')
                ->where('products.business_id', $business_id)
                ->where('products.type', '!=', 'modifier');
                
            //Include search
            if (!empty($term)) {
                $products->where(function ($query) use ($term) {
                    $query->where('products.name', 'like', '%' . $term .'%');
                    $query->orWhere('sku', 'like', '%' . $term .'%');
                    $query->orWhere('sub_sku', 'like', '%' . $term .'%');
                });
            }

            //Include check for quantity
            // if($check_qty){
            //     $products->where('VLD.qty_available', '>', 0);
            // }
            
            $products = $products->groupBy('products.id')
                ->select(
                    'products.id as product_id',
                    'products.name',
                    'products.type',
                    'products.enable_stock',
                    'products.sku',
                    'products.id as id',
                    DB::raw('CONCAT(products.name, " - ", products.sku) as text')
                )
                    ->orderBy('products.name')
                    ->get();
            return json_encode($products);
        }
    }

    /**
     * Checks if product sku already exists.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return Response
     */
    public function checkProductSku(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $sku = $request->input('sku');
        $product_id = $request->input('product_id');

        //check in products table
        $query = Product::where('business_id', $business_id)
                        ->where('sku', $sku);
        if (!empty($product_id)) {
            $query->where('id', '!=', $product_id);
        }
        $count = $query->count();
        
        //check in variation table if $count = 0
        if ($count == 0) {
            $query2 = Variation::where('sub_sku', $sku)
                            ->join('products', 'variations.product_id', '=', 'products.id')
                            ->where('business_id', $business_id);

            if (!empty($product_id)) {
                $query2->where('product_id', '!=', $product_id);
            }

            if (!empty($request->input('variation_id'))) {
                $query2->where('variations.id', '!=', $request->input('variation_id'));
            }
            $count = $query2->count();
        }
        if ($count == 0) {
            echo "true";
            exit;
        } else {
            echo "false";
            exit;
        }
    }

    /**
     * Live duplicate check for the create form. Given the name/artist/barcode
     * being typed, returns whether it collides with an existing active product
     * (same barcode, or same canonical "ARTIST - TITLE") and a link to it so the
     * lister can add stock to the real product instead of making a duplicate.
     */
    public function checkDuplicate(Request $request, \App\Services\ProductDuplicateService $dupService)
    {
        $business_id = $request->session()->get('user.business_id');
        $conflict = $dupService->findConflict(
            $business_id,
            $request->input('name', ''),
            $request->input('artist', ''),
            $request->input('sku', ''),
            $request->input('product_id') ?: null
        );

        if (empty($conflict)) {
            return response()->json(['duplicate' => false]);
        }

        $p = $conflict['product'];
        return response()->json([
            'duplicate' => true,
            'type' => $conflict['type'],
            'msg' => $dupService->conflictMessage($conflict),
            'product' => [
                'id' => (int) $p->id,
                'name' => $p->name,
                'sku' => trim((string) $p->sku),
                'url' => action('ProductController@view', ['id' => $p->id]),
            ],
        ]);
    }

    /**
     * Validates multiple variation skus
     *
     */
    public function validateVaritionSkus(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $all_skus = $request->input('skus');

        $skus = [];
        foreach ($all_skus as $key => $value) {
            $skus[] = $value['sku'];
        }

        //check product table is sku present
        $product = Product::where('business_id', $business_id)
                        ->whereIn('sku', $skus)
                        ->first();

        if (!empty($product)) {
            return ['success' => 0, 'sku' => $product->sku];
        }

        foreach ($all_skus as $key => $value) {
            $query = Variation::where('sub_sku', $value['sku'])
                            ->join('products', 'variations.product_id', '=', 'products.id')
                            ->where('business_id', $business_id);

            if (!empty($value['variation_id'])) {
                $query->where('variations.id', '!=', $value['variation_id']);
            }
            $variation = $query->first();

            if (!empty($variation)) {
                return ['success' => 0, 'sku' => $variation->sub_sku];
            }
        }

        return ['success' => 1];
    }

    /**
     * Loads quick add product modal.
     *
     * @return Response
     */
    public function quickAdd()
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }

        $product_name = !empty(request()->input('product_name'))? request()->input('product_name') : '';

        $product_for = !empty(request()->input('product_for'))? request()->input('product_for') : null;

        $business_id = request()->session()->get('user.business_id');
        $categories = Category::forDropdown($business_id, 'product');
        $brands = Brands::forDropdown($business_id);
        $units = Unit::forDropdown($business_id, true);

        $tax_dropdown = TaxRate::forBusinessDropdown($business_id, true, true);
        $taxes = $tax_dropdown['tax_rates'];
        $tax_attributes = $tax_dropdown['attributes'];

        $barcode_types = $this->barcode_types;

        $default_profit_percent = Business::where('id', $business_id)->value('default_profit_percent');

        $locations = BusinessLocation::forDropdown($business_id);

        $enable_expiry = request()->session()->get('business.enable_product_expiry');
        $enable_lot = request()->session()->get('business.enable_lot_number');

        $module_form_parts = $this->moduleUtil->getModuleData('product_form_part');

        //Get all business locations
        $business_locations = BusinessLocation::forDropdown($business_id);

        $common_settings = $this->getSessionValue('business.common_settings', []);
        $warranties = Warranty::forDropdown($business_id);

        return view('product.partials.quick_add_product')
                ->with(compact('categories', 'brands', 'units', 'taxes', 'barcode_types', 'default_profit_percent', 'tax_attributes', 'product_name', 'locations', 'product_for', 'enable_expiry', 'enable_lot', 'module_form_parts', 'business_locations', 'common_settings', 'warranties'));
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return Response
     */
    public function saveQuickProduct(Request $request)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        
        try {
            $business_id = $request->session()->get('user.business_id');
            $form_fields = ['name', 'brand_id', 'unit_id', 'category_id', 'tax', 'barcode_type','tax_type', 'sku',
                'alert_quantity', 'type', 'sub_unit_ids', 'sub_category_id', 'weight', 'product_custom_field1', 'product_custom_field2', 'product_custom_field3', 'product_custom_field4', 'product_description'];

            $module_form_fields = $this->moduleUtil->getModuleData('product_form_fields');
            if (!empty($module_form_fields)) {
                foreach ($module_form_fields as $key => $value) {
                    if (!empty($value) && is_array($value)) {
                        $form_fields = array_merge($form_fields, $value);
                    }
                }
            }
            $product_details = $request->only($form_fields);
            
            $product_details['type'] = empty($product_details['type']) ? 'single' : $product_details['type'];
            $product_details['business_id'] = $business_id;
            $product_details['created_by'] = $request->session()->get('user.id');
            if (!empty($request->input('enable_stock')) &&  $request->input('enable_stock') == 1) {
                $product_details['enable_stock'] = 1 ;
                //TODO: Save total qty
                //$product_details['total_qty_available'] = 0;
            }
            if (!empty($request->input('not_for_selling')) &&  $request->input('not_for_selling') == 1) {
                $product_details['not_for_selling'] = 1 ;
            }
            if (empty($product_details['sku'])) {
                $product_details['sku'] = ' ';
            }

            if (!empty($product_details['alert_quantity'])) {
                $product_details['alert_quantity'] = $this->productUtil->num_uf($product_details['alert_quantity']);
            }

            $expiry_enabled = $request->session()->get('business.enable_product_expiry');
            if (!empty($request->input('expiry_period_type')) && !empty($request->input('expiry_period')) && !empty($expiry_enabled)) {
                $product_details['expiry_period_type'] = $request->input('expiry_period_type');
                $product_details['expiry_period'] = $this->productUtil->num_uf($request->input('expiry_period'));
            }
            
            if (!empty($request->input('enable_sr_no')) &&  $request->input('enable_sr_no') == 1) {
                $product_details['enable_sr_no'] = 1 ;
            }

            $product_details['warranty_id'] = !empty($request->input('warranty_id')) ? $request->input('warranty_id') : null;

            // Sealed items need the real barcode as the SKU here too (Sarah
            // 10/14: quick add was the one create path without the 10/8 rule).
            $quickCat = (string) DB::table('categories')->where('id', (int) ($product_details['category_id'] ?? 0))->value('name');
            if (stripos($quickCat, 'sealed') !== false
                && !preg_match('/^[0-9]{8,14}$/', preg_replace('/[\s-]+/', '', (string) $request->input('sku')))) {
                return ['success' => 0, 'msg' => 'Sealed items need the barcode as the SKU. Scan the barcode on the shrink wrap.'];
            }

            // Same duplicate guard as the full create form (barcode / name).
            $dupService = app(\App\Services\ProductDuplicateService::class);
            $conflict = $dupService->findConflict(
                $business_id,
                $product_details['name'] ?? '',
                $request->input('artist'),
                $request->input('sku')
            );
            if (!empty($conflict)) {
                // Alec 10/12: a sealed record already in the ERP was a dead
                // end here. Send back the existing listing so the POS can ring
                // it (and a purchase can add it) instead of just blocking.
                $existingVariation = $conflict['product']->variations()->whereNull('deleted_at')->first();
                return [
                    'success' => 0,
                    'msg' => $dupService->conflictMessage($conflict),
                    'existing_product_id' => $conflict['product']->id,
                    'existing_variation_id' => $existingVariation ? $existingVariation->id : null,
                    'existing_name' => $conflict['product']->name,
                ];
            }

            DB::beginTransaction();

            $product = Product::create($product_details);

            if (empty(trim($request->input('sku')))) {
                $sku = $this->productUtil->generateProductSku($product->id);
                $product->sku = $sku;
                $product->save();
            }

            $this->productUtil->createSingleProductVariation(
                $product->id,
                $product->sku,
                $request->input('single_dpp'),
                $request->input('single_dpp_inc_tax'),
                $request->input('profit_percent'),
                $request->input('single_dsp'),
                $request->input('single_dsp_inc_tax')
            );

            if ($product->enable_stock == 1 && !empty($request->input('opening_stock'))) {
                $user_id = $request->session()->get('user.id');

                $transaction_date = $request->session()->get("financial_year.start");
                $transaction_date = \Carbon::createFromFormat('Y-m-d', $transaction_date)->toDateTimeString();

                $this->productUtil->addSingleProductOpeningStock($business_id, $product, $request->input('opening_stock'), $transaction_date, $user_id);
            }

            //Add product locations
            $product_locations = $request->input('product_locations');
            if (!empty($product_locations)) {
                $product->product_locations()->sync($product_locations);
            }

            DB::commit();

            $output = ['success' => 1,
                            'msg' => __('product.product_added_success'),
                            'product' => $product,
                            'variation' => $product->variations->first(),
                            'locations' => $product_locations
                        ];
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            
            $output = ['success' => 0,
                            'msg' => __("messages.something_went_wrong")
                        ];
        }

        return $output;
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Product  $product
     * @return Response
     */
    public function view($id)
    {
        if (!auth()->user()->can('product.view')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');

            $product = Product::where('business_id', $business_id)
                        ->with(['brand', 'unit', 'category', 'sub_category', 'product_tax', 'variations', 'variations.product_variation', 'variations.group_prices', 'variations.media', 'product_locations', 'warranty', 'media'])
                        ->findOrFail($id);

            $price_groups = SellingPriceGroup::where('business_id', $business_id)->active()->pluck('name', 'id');

            $allowed_group_prices = [];
            foreach ($price_groups as $key => $value) {
                if (auth()->user()->can('selling_price_group.' . $key)) {
                    $allowed_group_prices[$key] = $value;
                }
            }

            $group_price_details = [];

            foreach ($product->variations as $variation) {
                foreach ($variation->group_prices as $group_price) {
                    $group_price_details[$variation->id][$group_price->price_group_id] = $group_price->price_inc_tax;
                }
            }

            $rack_details = $this->productUtil->getRackDetails($business_id, $id, true);

            $combo_variations = [];
            if ($product->type == 'combo') {
                $combo_variations = $this->productUtil->__getComboProductDetails($product['variations'][0]->combo_variations, $business_id);
            }

            return view('product.view-modal')->with(compact(
                'product',
                'rack_details',
                'allowed_group_prices',
                'group_price_details',
                'combo_variations'
            ));
        } catch (\Exception $e) {
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
        }
    }

    /**
     * Mass deletes products.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return Response
     */
    public function massDestroy(Request $request)
    {
        if (!auth()->user()->can('product.delete')) {
            abort(403, 'Unauthorized action.');
        }
        try {
            $purchase_exist = false;

            if (!empty($request->input('selected_rows'))) {
                $business_id = $request->session()->get('user.business_id');

                $selected_rows = explode(',', $request->input('selected_rows'));

                $products = Product::where('business_id', $business_id)
                                    ->whereIn('id', $selected_rows)
                                    ->with(['purchase_lines', 'variations'])
                                    ->get();
                $deletable_products = [];

                $is_mfg_installed = $this->moduleUtil->isModuleInstalled('Manufacturing');

                DB::beginTransaction();

                foreach ($products as $product) {
                    $can_be_deleted = true;
                    //Check if product is added as an ingredient of any recipe
                    if ($is_mfg_installed) {
                        $variation_ids = $product->variations->pluck('id');

                        $exists_as_ingredient = \Modules\Manufacturing\Entities\MfgRecipeIngredient::whereIn('variation_id', $variation_ids)
                            ->exists();
                        $can_be_deleted = !$exists_as_ingredient;
                    }

                    //Delete if no purchase found
                    if (empty($product->purchase_lines->toArray()) && $can_be_deleted) {
                        //Delete variation location details
                        VariationLocationDetails::where('product_id', $product->id)
                                                    ->delete();
                        $product->delete();
                    } else {
                        $purchase_exist = true;
                    }
                }

                DB::commit();
            }

            if (!$purchase_exist) {
                $output = ['success' => 1,
                            'msg' => __('lang_v1.deleted_success')
                        ];
            } else {
                $output = ['success' => 0,
                            'msg' => __('lang_v1.products_could_not_be_deleted')
                        ];
            }
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            
            $output = ['success' => 0,
                            'msg' => __("messages.something_went_wrong")
                        ];
        }

        return redirect()->back()->with(['status' => $output]);
    }

    /**
     * Bulk-send selected products to the Add Purchase form.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\RedirectResponse
     */
    public function bulkSendToPurchase(Request $request)
    {
        if (!auth()->user()->can('product.view') || !auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }

        $selected = $request->input('selected_products_for_purchase', '');
        if (empty($selected)) {
            return redirect()->back()->with([
                'status' => [
                    'success' => 0,
                    'msg' => __('lang_v1.no_row_selected'),
                ],
            ]);
        }

        $ids = array_filter(array_map('intval', explode(',', $selected)));
        if (empty($ids)) {
            return redirect()->back()->with([
                'status' => [
                    'success' => 0,
                    'msg' => __('lang_v1.no_row_selected'),
                ],
            ]);
        }

        // Build a simple comma-separated list for the purchase screen.
        $idString = implode(',', $ids);

        return redirect()->action('PurchaseController@create', ['from_products' => $idString]);
    }

    /**
     * Shows form to add selling price group prices for a product.
     *
     * @param  int  $id
     * @return Response
     */
    public function addSellingPrices($id)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $product = Product::where('business_id', $business_id)
                    ->with(['variations', 'variations.group_prices', 'variations.product_variation'])
                            ->findOrFail($id);

        $price_groups = SellingPriceGroup::where('business_id', $business_id)
                                            ->active()
                                            ->get();
        $variation_prices = [];
        foreach ($product->variations as $variation) {
            foreach ($variation->group_prices as $group_price) {
                $variation_prices[$variation->id][$group_price->price_group_id] = $group_price->price_inc_tax;
            }
        }
        return view('product.add-selling-prices')->with(compact('product', 'price_groups', 'variation_prices'));
    }

    /**
     * Saves selling price group prices for a product.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return Response
     */
    public function saveSellingPrices(Request $request)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = $request->session()->get('user.business_id');
            $product = Product::where('business_id', $business_id)
                            ->with(['variations'])
                            ->findOrFail($request->input('product_id'));
            DB::beginTransaction();
            foreach ($product->variations as $variation) {
                $variation_group_prices = [];
                foreach ($request->input('group_prices') as $key => $value) {
                    if (isset($value[$variation->id])) {
                        $variation_group_price =
                        VariationGroupPrice::where('variation_id', $variation->id)
                                            ->where('price_group_id', $key)
                                            ->first();
                        if (empty($variation_group_price)) {
                            $variation_group_price = new VariationGroupPrice([
                                    'variation_id' => $variation->id,
                                    'price_group_id' => $key
                                ]);
                        }

                        $variation_group_price->price_inc_tax = $this->productUtil->num_uf($value[$variation->id]);
                        $variation_group_prices[] = $variation_group_price;
                    }
                }

                if (!empty($variation_group_prices)) {
                    $variation->group_prices()->saveMany($variation_group_prices);
                }
            }
            //Update product updated_at timestamp
            $product->touch();

            DB::commit();
            $this->logProductEdited($product->id);
            $output = ['success' => 1,
                            'msg' => __("lang_v1.updated_success")
                        ];
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            
            $output = ['success' => 0,
                            'msg' => __("messages.something_went_wrong")
                        ];
        }

        if ($request->input('submit_type') == 'submit_n_add_opening_stock') {
            return redirect()->action(
                'OpeningStockController@add',
                ['product_id' => $product->id]
            );
        } elseif ($request->input('submit_type') == 'save_n_add_another') {
            return redirect()->action(
                'ProductController@create'
            )->with('status', $output);
        }

        return redirect('products')->with('status', $output);
    }

    public function viewGroupPrice($id)
    {
        if (!auth()->user()->can('product.view')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $this->getBusinessId();

        $product = Product::where('business_id', $business_id)
                            ->where('id', $id)
                            ->with(['variations', 'variations.product_variation', 'variations.group_prices'])
                            ->first();

        $price_groups = SellingPriceGroup::where('business_id', $business_id)->active()->pluck('name', 'id');

        $allowed_group_prices = [];
        foreach ($price_groups as $key => $value) {
            if (auth()->user()->can('selling_price_group.' . $key)) {
                $allowed_group_prices[$key] = $value;
            }
        }

        $group_price_details = [];

        foreach ($product->variations as $variation) {
            foreach ($variation->group_prices as $group_price) {
                $group_price_details[$variation->id][$group_price->price_group_id] = $group_price->price_inc_tax;
            }
        }

        return view('product.view-product-group-prices')->with(compact('product', 'allowed_group_prices', 'group_price_details'));
    }

    /**
     * Mass deactivates products.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return Response
     */
    public function massDeactivate(Request $request)
    {
        if (!auth()->user()->can('product.update')) {
            abort(403, 'Unauthorized action.');
        }
        try {
            if (!empty($request->input('selected_products'))) {
                $business_id = $request->session()->get('user.business_id');

                $selected_products = explode(',', $request->input('selected_products'));

                DB::beginTransaction();

                $products = Product::where('business_id', $business_id)
                                    ->whereIn('id', $selected_products)
                                    ->update(['is_inactive' => 1]);

                DB::commit();
                $this->logProductEdited($selected_products);
                // Take them off nivessa.com now, not at the nightly sync.
                try { (new \App\Services\NivessaStockNotifier())->push($selected_products); } catch (\Throwable $e) {}
            }

            $output = ['success' => 1,
                            'msg' => __('lang_v1.products_deactivated_success')
                        ];
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            
            $output = ['success' => 0,
                            'msg' => __("messages.something_went_wrong")
                        ];
        }

        return $output;
    }

    /**
     * Activates the specified resource from storage.
     *
     * @param  \App\Product  $product
     * @return Response
     */
    public function activate($id)
    {
        if (!auth()->user()->can('product.update')) {
            abort(403, 'Unauthorized action.');
        }

        if (request()->ajax()) {
            try {
                $business_id = request()->session()->get('user.business_id');
                $product = Product::where('id', $id)
                                ->where('business_id', $business_id)
                                ->update(['is_inactive' => 0]);

                $this->logProductEdited((int) $id);
                try { (new \App\Services\NivessaStockNotifier())->push([(int) $id]); } catch (\Throwable $e) {}

                $output = ['success' => true,
                                'msg' => __("lang_v1.updated_success")
                            ];
            } catch (\Exception $e) {
                \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
                
                $output = ['success' => false,
                                'msg' => __("messages.something_went_wrong")
                            ];
            }

            return $output;
        }
    }

    /**
     * Deletes a media file from storage and database.
     *
     * @param  int  $media_id
     * @return json
     */
    public function deleteMedia($media_id)
    {
        if (!auth()->user()->can('product.update')) {
            abort(403, 'Unauthorized action.');
        }

        if (request()->ajax()) {
            try {
                $business_id = request()->session()->get('user.business_id');

                // Extra product photos live on the variation; remember the
                // product so the website drops the photo too.
                $media = Media::where('business_id', $business_id)->find($media_id);
                $pushProductId = null;
                if ($media && $media->model_type === \App\Variation::class) {
                    $pushProductId = optional(\App\Variation::find($media->model_id))->product_id;
                }

                Media::deleteMedia($business_id, $media_id);

                if ($pushProductId) {
                    try {
                        (new \App\Services\NivessaStockNotifier())->pushProductChanged([(int) $pushProductId]);
                    } catch (\Throwable $pushEx) {
                        \Log::warning('Media delete website push failed: ' . $pushEx->getMessage());
                    }
                }

                $output = ['success' => true,
                                'msg' => __("lang_v1.file_deleted_successfully")
                            ];
            } catch (\Exception $e) {
                \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
                
                $output = ['success' => false,
                                'msg' => __("messages.something_went_wrong")
                            ];
            }

            return $output;
        }
    }

    public function getProductsApi($id = null)
    {
        try {
            $api_token = request()->header('API-TOKEN');
            $filter_string = request()->header('FILTERS');
            $order_by = request()->header('ORDER-BY');

            parse_str($filter_string, $filters);

            $api_settings = $this->moduleUtil->getApiSettings($api_token);
            
            $limit = !empty(request()->input('limit')) ? request()->input('limit') : 10;

            $location_id = $api_settings->location_id;
            
            $query = Product::where('business_id', $api_settings->business_id)
                            ->active()
                            ->with(['brand', 'unit', 'category', 'sub_category',
                                'product_variations', 'product_variations.variations', 'product_variations.variations.media',
                                'product_variations.variations.variation_location_details' => function ($q) use ($location_id) {
                                    $q->where('location_id', $location_id);
                                }]);

            if (!empty($filters['categories'])) {
                $query->whereIn('category_id', $filters['categories']);
            }

            if (!empty($filters['brands'])) {
                $query->whereIn('brand_id', $filters['brands']);
            }

            if (!empty($filters['category'])) {
                $query->where('category_id', $filters['category']);
            }

            if (!empty($filters['sub_category'])) {
                $query->where('sub_category_id', $filters['sub_category']);
            }

            if ($order_by == 'name') {
                $query->orderBy('name', 'asc');
            } elseif ($order_by == 'date') {
                $query->orderBy('created_at', 'desc');
            }

            if (empty($id)) {
                $products = $query->paginate($limit);
            } else {
                $products = $query->find($id);
            }
        } catch (\Exception $e) {
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            
            return $this->respondWentWrong($e);
        }

        return $this->respond($products);
    }

    public function getVariationsApi()
    {
        try {
            $api_token = request()->header('API-TOKEN');
            $variations_string = request()->header('VARIATIONS');

            if (is_numeric($variations_string)) {
                $variation_ids = intval($variations_string);
            } else {
                parse_str($variations_string, $variation_ids);
            }

            $api_settings = $this->moduleUtil->getApiSettings($api_token);
            $location_id = $api_settings->location_id;
            $business_id = $api_settings->business_id;

            $query = Variation::with([
                                'product_variation',
                                'product' => function ($q) use ($business_id) {
                                    $q->where('business_id', $business_id);
                                },
                                'product.unit',
                                'variation_location_details' => function ($q) use ($location_id) {
                                    $q->where('location_id', $location_id);
                                }
                            ]);

            $variations = is_array($variation_ids) ? $query->whereIn('id', $variation_ids)->get() : $query->where('id', $variation_ids)->first();
        } catch (\Exception $e) {
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            
            return $this->respondWentWrong($e);
        }

        return $this->respond($variations);
    }

    /**
     * Shows form to edit multiple products at once.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return Response
     */
    public function bulkEdit(Request $request)
    {
        if (!auth()->user()->can('product.update') && !$this->productUtil->is_admin(auth()->user())) {
            abort(403, 'Unauthorized action.');
        }

        $selected_products_string = $request->input('selected_products');
        if (!empty($selected_products_string)) {
            $selected_products = explode(',', $selected_products_string);
            $business_id = $request->session()->get('user.business_id');
           
            $products = Product::where('business_id', $business_id)
                                ->whereIn('id', $selected_products)
                                ->with(['variations', 'variations.product_variation', 'variations.group_prices', 'product_locations'])
                                ->get();

            $all_categories = Category::catAndSubCategories($business_id);

            $categories = [];
            $sub_categories = [];
            foreach ($all_categories as $category) {
                $categories[$category['id']] = $category['name'];

                if (!empty($category['sub_categories'])) {
                    foreach ($category['sub_categories'] as $sub_category) {
                        $sub_categories[$category['id']][$sub_category['id']] = $sub_category['name'];
                    }
                }
            }

            $brands = Brands::forDropdown($business_id);

            $tax_dropdown = TaxRate::forBusinessDropdown($business_id, true, true);
            $taxes = $tax_dropdown['tax_rates'];
            $tax_attributes = $tax_dropdown['attributes'];

            $price_groups = SellingPriceGroup::where('business_id', $business_id)->active()->pluck('name', 'id');
            $business_locations = BusinessLocation::forDropdown($business_id);

            return view('product.bulk-edit')->with(compact(
                'products',
                'categories',
                'brands',
                'taxes',
                'tax_attributes',
                'sub_categories',
                'price_groups',
                'business_locations'
            ));
        }
    }

    /**
     * Updates multiple products at once.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return Response
     */
    public function bulkUpdate(Request $request)
    {
        if (!auth()->user()->can('product.update') && !$this->productUtil->is_admin(auth()->user())) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $products = $request->input('products');
            $business_id = $request->session()->get('user.business_id');

            DB::beginTransaction();
            $edited_ids = [];
            foreach ($products as $id => $product_data) {
                $update_data = [
                    'category_id' => $product_data['category_id'],
                    'sub_category_id' => $product_data['sub_category_id'],
                    'brand_id' => $product_data['brand_id'],
                    'tax' => $product_data['tax'],
                ];

                //Update product
                $product = Product::where('business_id', $business_id)
                                ->findOrFail($id);
                $edited_ids[] = $product->id;

                $product->update($update_data);

                //Add product locations
                $product_locations = !empty($product_data['product_locations']) ?
                                    $product_data['product_locations'] : [];
                $this->clearStockForDroppedLocations($product, $product_locations);
                $product->product_locations()->sync($product_locations);

                $variations_data = [];

                //Format variations data
                foreach ($product_data['variations'] as $key => $value) {
                    $variation = Variation::where('product_id', $product->id)->findOrFail($key);
                    $variation->default_purchase_price = $this->productUtil->num_uf($value['default_purchase_price']);
                    $variation->dpp_inc_tax = $this->productUtil->num_uf($value['dpp_inc_tax']);
                    $variation->profit_percent = $this->productUtil->num_uf($value['profit_percent']);
                    $variation->default_sell_price = $this->productUtil->num_uf($value['default_sell_price']);
                    $variation->sell_price_inc_tax = $this->productUtil->num_uf($value['sell_price_inc_tax']);
                    $variations_data[] = $variation;

                    //Update price groups
                    if (!empty($value['group_prices'])) {
                        foreach ($value['group_prices'] as $k => $v) {
                            VariationGroupPrice::updateOrCreate(
                                ['price_group_id' => $k, 'variation_id' => $variation->id],
                                ['price_inc_tax' => $this->productUtil->num_uf($v)]
                            );
                        }
                    }
                }
                $product->variations()->saveMany($variations_data);
            }
            DB::commit();
            $this->logProductEdited($edited_ids);

            $output = ['success' => 1,
                            'msg' => __("lang_v1.updated_success")
                        ];
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            
            $output = ['success' => 0,
                            'msg' => __("messages.something_went_wrong")
                        ];
        }

        return redirect('products')->with('status', $output);
    }

    /**
     * Adds product row to edit in bulk edit product form
     *
     * @param  int  $product_id
     * @return Response
     */
    public function getProductToEdit($product_id)
    {
        if (!auth()->user()->can('product.update')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = request()->session()->get('user.business_id');
       
        $product = Product::where('business_id', $business_id)
                            ->with(['variations', 'variations.product_variation', 'variations.group_prices'])
                            ->findOrFail($product_id);
        
        // If AJAX request, return JSON with variations (for preorder form)
        if (request()->ajax() || request()->wantsJson()) {
            $variations = [];
            foreach ($product->variations as $variation) {
                $variation_name = $variation->name;
                if ($variation->sub_sku) {
                    $variation_name .= ' (' . $variation->sub_sku . ')';
                }
                $variations[$variation->id] = $variation_name;
            }
            
            return response()->json([
                'variations' => $variations
            ]);
        }
        
        // Otherwise, return view for bulk edit
        $all_categories = Category::catAndSubCategories($business_id);

        $categories = [];
        $sub_categories = [];
        foreach ($all_categories as $category) {
            $categories[$category['id']] = $category['name'];

            if (!empty($category['sub_categories'])) {
                foreach ($category['sub_categories'] as $sub_category) {
                    $sub_categories[$category['id']][$sub_category['id']] = $sub_category['name'];
                }
            }
        }

        $brands = Brands::forDropdown($business_id);

        $tax_dropdown = TaxRate::forBusinessDropdown($business_id, true, true);
        $taxes = $tax_dropdown['tax_rates'];
        $tax_attributes = $tax_dropdown['attributes'];

        $price_groups = SellingPriceGroup::where('business_id', $business_id)->active()->pluck('name', 'id');
        $business_locations = BusinessLocation::forDropdown($business_id);

        return view('product.partials.bulk_edit_product_row')->with(compact(
            'product',
            'categories',
            'brands',
            'taxes',
            'tax_attributes',
            'sub_categories',
            'price_groups',
            'business_locations'
        ));
    }

    /**
     * Gets the sub units for the given unit.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  int  $unit_id
     * @return Response
     */
    public function getSubUnits(Request $request)
    {
        if (!empty($request->input('unit_id'))) {
            $unit_id = $request->input('unit_id');
            $business_id = $request->session()->get('user.business_id');
            $sub_units = $this->productUtil->getSubUnits($business_id, $unit_id, true);

            //$html = '<option value="">' . __('lang_v1.all') . '</option>';
            $html = '';
            if (!empty($sub_units)) {
                foreach ($sub_units as $id => $sub_unit) {
                    $html .= '<option value="' . $id .'">' .$sub_unit['name'] . '</option>';
                }
            }

            return $html;
        }
    }

    public function updateProductLocation(Request $request)
    {
        if (!auth()->user()->can('product.update')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $selected_products = $request->input('products');
            $update_type = $request->input('update_type');
            $location_ids = $request->input('product_location');

            $business_id = $request->session()->get('user.business_id');

            $product_ids = explode(',', $selected_products);
           
            $products = Product::where('business_id', $business_id)
                                ->whereIn('id', $product_ids)
                                ->with(['product_locations'])
                                ->get();
            DB::beginTransaction();
            $removedStockSnapshot = [];
            foreach ($products as $product) {
                $product_locations = $product->product_locations->pluck('id')->toArray();

                if ($update_type == 'add') {
                    $product_locations = array_unique(array_merge($location_ids, $product_locations));
                    $product->product_locations()->sync($product_locations);
                } elseif ($update_type == 'remove') {
                    foreach ($product_locations as $key => $value) {
                        if (in_array($value, $location_ids)) {
                            unset($product_locations[$key]);
                        }
                    }
                    $product->product_locations()->sync($product_locations);

                    // Removing a location must also clear any stock still on
                    // record there — otherwise it becomes an orphaned row:
                    // invisible in the product edit page and "Set current
                    // stock" (both only loop the product's assigned
                    // locations) but still counted in current_stock. Found
                    // 1,114 of these (2,807 units) already accumulated from
                    // this exact gap; snapshot each before deleting so it's
                    // undoable, same as every other bulk action here.
                    $variationIds = Variation::where('product_id', $product->id)->pluck('id');
                    if ($variationIds->isNotEmpty() && !empty($location_ids)) {
                        $rowsToRemove = VariationLocationDetails::whereIn('variation_id', $variationIds)
                            ->whereIn('location_id', $location_ids)
                            ->get();
                        foreach ($rowsToRemove as $row) {
                            $removedStockSnapshot[] = [
                                'id' => (int) $row->id, 'product_id' => (int) $row->product_id,
                                'product_variation_id' => (int) $row->product_variation_id,
                                'variation_id' => (int) $row->variation_id, 'location_id' => (int) $row->location_id,
                                'qty_available' => (string) $row->qty_available,
                            ];
                        }
                        if ($rowsToRemove->isNotEmpty()) {
                            VariationLocationDetails::whereIn('id', $rowsToRemove->pluck('id'))->delete();
                        }
                    }
                }
            }
            if (!empty($removedStockSnapshot)) {
                $timestamp = now()->format('Y-m-d_His');
                \Storage::disk('local')->put(
                    "admin-snapshots/remove-location-stock-cleanup-{$timestamp}.json",
                    json_encode([
                        'timestamp' => $timestamp,
                        'action' => 'remove-location-stock-cleanup',
                        'user_id' => auth()->id(),
                        'business_id' => $business_id,
                        'source_name' => count($removedStockSnapshot) . ' stock row(s) cleared with their location',
                        'target_name' => 'variation_location_details',
                        'rows' => $removedStockSnapshot,
                    ], JSON_PRETTY_PRINT)
                );
            }
            DB::commit();
            $output = ['success' => 1,
                            'msg' => __("lang_v1.updated_success")
                        ];
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            
            $output = ['success' => 0,
                            'msg' => __("messages.something_went_wrong")
                        ];
        }

        return $output;
    }

    /**
     * Shared fix for the orphaned-stock bug (2026-08-31): whenever a
     * product's location list is synced and a location DROPS off it, its
     * stock row there must go with it — otherwise it becomes invisible
     * (product edit page / "Set current stock" both only loop the product's
     * CURRENT locations) while still summed into current_stock forever.
     * updateProductLocation() (bulk "Remove from location") already had its
     * own inline version of this; this is the same fix shared by the other
     * 3 places that call product_locations()->sync() and can drop a
     * location: update() (product edit save), bulkUpdate() (bulk-edit grid),
     * and massStore() (mass/Discogs add, existing-product branch). Call this
     * BEFORE sync() runs, since it needs the CURRENT location list to know
     * what's being dropped. No-ops (and writes nothing) if nothing's
     * actually being dropped, or the product has no stock there anyway.
     */
    protected function clearStockForDroppedLocations($product, array $newLocationIds)
    {
        $currentLocationIds = DB::table('product_locations')->where('product_id', $product->id)
            ->pluck('location_id')->map(function ($v) { return (int) $v; })->all();
        $newLocationIds = array_map('intval', $newLocationIds);
        $droppedLocationIds = array_diff($currentLocationIds, $newLocationIds);
        if (empty($droppedLocationIds)) { return; }

        $variationIds = Variation::where('product_id', $product->id)->pluck('id');
        if ($variationIds->isEmpty()) { return; }

        $rowsToRemove = VariationLocationDetails::whereIn('variation_id', $variationIds)
            ->whereIn('location_id', $droppedLocationIds)
            ->get();
        if ($rowsToRemove->isEmpty()) { return; }

        $snapshot = $rowsToRemove->map(function ($row) {
            return [
                'id' => (int) $row->id, 'product_id' => (int) $row->product_id,
                'product_variation_id' => (int) $row->product_variation_id,
                'variation_id' => (int) $row->variation_id, 'location_id' => (int) $row->location_id,
                'qty_available' => (string) $row->qty_available,
            ];
        })->all();

        $timestamp = now()->format('Y-m-d_His') . '_' . substr(uniqid(), -6);
        \Storage::disk('local')->put(
            "admin-snapshots/remove-location-stock-cleanup-{$timestamp}.json",
            json_encode([
                'timestamp' => $timestamp,
                'action' => 'remove-location-stock-cleanup',
                'user_id' => auth()->id(),
                'business_id' => $product->business_id,
                'source_name' => count($snapshot) . ' stock row(s) cleared with their location',
                'target_name' => 'variation_location_details',
                'rows' => $snapshot,
            ], JSON_PRETTY_PRINT)
        );
        VariationLocationDetails::whereIn('id', $rowsToRemove->pluck('id'))->delete();
    }

    public function productStockHistory($id)
    {
        if (!auth()->user()->can('product.view')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        if (request()->ajax()) {

            //for ajax call $id is variation id else it is product id
            $stock_details = $this->productUtil->getVariationStockDetails($business_id, $id, request()->input('location_id'));
            $stock_history = $this->productUtil->getVariationStockHistory($business_id, $id, request()->input('location_id'));

            //if mismach found update stock in variation location details
            if (isset($stock_history[0]) && (float)$stock_details['current_stock'] != (float)$stock_history[0]['stock']) {
                // Record it: this silently reset counts set by Zero Stock /
                // Set Current Stock (which write no ledger entry) with no trace.
                $healVariation = Variation::find($id);
                if ($healVariation) {
                    $this->logStockChange(
                        $healVariation->product_id,
                        'Stock History page reset stock at ' . $this->stockLocationName(request()->input('location_id')) . ': '
                            . (float) $stock_details['current_stock'] . ' -> ' . (float) $stock_history[0]['stock']
                    );
                }
                VariationLocationDetails::where('variation_id', 
                                            $id)
                                    ->where('location_id', request()->input('location_id'))
                                    ->update(['qty_available'=>$stock_history[0]['stock']]);
                $stock_details['current_stock'] = $stock_history[0]['stock'];
            }

            return view('product.stock_history_details')
                ->with(compact('stock_details', 'stock_history'));
        }
        
        $product = Product::where('business_id', $business_id)
                            ->with(['variations', 'variations.product_variation'])
                            ->findOrFail($id);
        
        //Get all business locations
        $business_locations = BusinessLocation::forDropdown($business_id);
        

        return view('product.stock_history')
                ->with(compact('product', 'business_locations'));
    }

    /**
     * Toggle WooComerce sync
     *
     * @param  \Illuminate\Http\Request  $request
     * @return Response
     */
    public function toggleWooCommerceSync(Request $request)
    {
        
        try {
            $selected_products = $request->input('woocommerce_products_sync');
            $woocommerce_disable_sync = $request->input('woocommerce_disable_sync');

            $business_id = $request->session()->get('user.business_id');
            $product_ids = explode(',', $selected_products);
            
            DB::beginTransaction();
                if ($this->moduleUtil->isModuleInstalled('Woocommerce')) {   
                    Product::where('business_id', $business_id)
                        ->whereIn('id', $product_ids)
                        ->update(['woocommerce_disable_sync' => $woocommerce_disable_sync]);
                }
            DB::commit();
            $output = [
                'success' => 1,
                'msg' => __("lang_v1.success")
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            
            $output = [
                'success' => 0,
                    'msg' => __("messages.something_went_wrong")
            ];
        }

        return $output;
    }

    /**
     * Function to download all products in xlsx format
     *
     */
    public function downloadExcel()
    {
        $is_admin = $this->productUtil->is_admin(auth()->user());
        if (!$is_admin) {
            abort(403, 'Unauthorized action.');
        }

        $filename = 'products-export-' . \Carbon::now()->format('Y-m-d') . '.xlsx';

        return Excel::download(new ProductsExport, $filename);
    }
    
    public function downloadBarCode(Request $request)
    {
        $ids = explode(',', $request->ids);
        $products = Product::whereIn('id', $ids)
            ->with('product_variations.variations')
            ->get();

        // Create a ZipArchive instance
        $zip = new ZipArchive();

        // Unique name for the zip file
        $zipFileName = 'barcodes_' . time() . '.zip';
        $zipFilePath = storage_path('app/public/' . $zipFileName);

        // Open the ZIP file for writing
        if ($zip->open($zipFilePath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === TRUE) {

            // Instance of DNS1D for barcode generation
            $barcodeGenerator = new DNS1D();

            // Path to the logo (make sure you've placed the logo image correctly)
            $logoPath = storage_path('app/public/logo.webp');  // Path to your logo

            // Loop through each product
            foreach ($products as $product) {

                // Loop through each product variation
                foreach ($product->product_variations as $productVariation) {
                    foreach ($productVariation->variations as $variation) {

                        // Create a new instance of Mpdf with the correct size from the provided PDF
                        $mpdf = new Mpdf([
                            'format' => [152.4, 101.6],  // Size in millimeters based on the provided PDF
                            'margin_left' => 5,
                            'margin_right' => 5,
                            'margin_top' => 5,
                            'margin_bottom' => 5,
                        ]);

                        // Start building the HTML content for the PDF
                        $html = '<div style="text-align:center;">';

                        // Add the logo
                        if (file_exists($logoPath)) {
                            $html .= '<img src="' . $logoPath . '" alt="logo" style="width:auto; height:60px; margin-bottom:10px;" /><br>';
                        }

                        // Add product name in larger, bold text to fit the space
                        $html .= '<h3 style="margin:0; font-size:24px; font-weight:bold;">' . htmlspecialchars($product->name) . '</h3>';
                        $html .= '<h3 style="margin:0; font-size:24px; font-weight:bold;">' . htmlspecialchars($product->price) . '</h3>';

                        // Add SKU and variation details in larger, centered text
                        $html .= '<h2 style="margin:5px 0 15px 0; font-size:18px;">Price: ' . htmlspecialchars($variation->sell_price_inc_tax) . '</h2>';
                        $html .= '<p style="margin:5px 0 15px 0; font-size:18px;">SKU: ' . htmlspecialchars($variation->sub_sku) . '</p>';
                        
                        // Add bin position if available
                        if (!empty($product->bin_position)) {
                            $html .= '<p style="margin:5px 0 15px 0; font-size:16px; font-weight:bold;">Bin: ' . htmlspecialchars($product->bin_position) . '</p>';
                        }

                        // Generate the barcode and scale it to fit the page proportionally
                        $barcode = $barcodeGenerator->getBarcodePNG($variation->sub_sku, 'C39', 3, 50);

                        // Add the barcode to the PDF using base64 encoding, stretched to fit better
                        $html .= '<img src="data:image/png;base64,' . $barcode . '" alt="barcode" style="width:auto; height:80px;" />';
                        $html .= '</div>';

                        // Write the HTML to the PDF
                        $mpdf->WriteHTML($html);

                        // Generate unique PDF file name for each variation
                        $pdfFileName = 'barcode_' . Str::slug($product->name . '_' . $variation->sub_sku) . '.pdf';

                        // Save the PDF to a temporary location
                        $pdfFilePath = storage_path('app/public/' . $pdfFileName);
                        $mpdf->Output($pdfFilePath, \Mpdf\Output\Destination::FILE);

                        // Add the PDF to the ZIP file
                        $zip->addFile($pdfFilePath, $pdfFileName);
                    }
                }
            }

            // Close the ZIP file
            $zip->close();

            // Return the ZIP file as a download
            return response()->download($zipFilePath)->deleteFileAfterSend(true);
        }

        // If the ZIP file could not be created, return an error response
        return response()->json(['error' => 'Could not create ZIP file'], 500);
    }

    public function updateStock(Request $request)
    {
        $this->productUtil->updateProductQuantity($request->location_id, $request->product_id, $request->variation_id, $request->stock);

        (new \App\Services\NivessaStockNotifier())->push([$request->product_id]);

        // This quick-stock-edit path used to write straight to
        // variation_location_details with no activity_log entry, so the
        // products list "Last updated by" column (sourced entirely from
        // activity_log — see ProductController@index) never reflected a
        // manual stock fix made here. It kept showing whoever/whatever made
        // the last FULL product edit — which could be a stale automated sync
        // from months earlier — even seconds after a person corrected the
        // count. Log it the same way the full edit form does.
        try {
            $product = Product::find($request->product_id);
            if ($product) {
                $logActivity = activity()
                    ->performedOn($product)
                    ->causedBy(auth()->user())
                    ->log('stock updated');
                $logActivity->business_id = $product->business_id;
                $logActivity->save();
            }
        } catch (\Throwable $logEx) {
            \Log::warning('updateStock activity log failed: ' . $logEx->getMessage());
        }

        // Real-time website push. Previously only POS register SALES fired
        // this (SellPosController → NivessaStockNotifier::notifySale) — a
        // manual correction made right here (like zeroing out a sold-through
        // item) sat on the website until the next scheduled POS stock sync
        // caught up. push() is documented as safe for exactly this ad-hoc
        // reuse: short timeouts, fire-and-forget, never blocks this request.
        try {
            (new \App\Services\NivessaStockNotifier())->push([(int) $request->product_id]);
        } catch (\Throwable $pushEx) {
            \Log::warning('updateStock website push failed: ' . $pushEx->getMessage());
        }
    }

    public function massCreate(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');

        $categories = Category::forDropdown($business_id, 'product');
        $category_combos = Category::flattenedProductCategoryCombos($business_id);
        $brands = Brands::forDropdown($business_id);
        $taxes = TaxRate::forBusinessDropdown($business_id, false)['tax_rates'];
        $business_locations = BusinessLocation::forDropdown($business_id);
        $units = Unit::forDropdown($business_id);

        $manual_item_price_rules = ManualItemPriceRule::where('business_id', $business_id)
            ->where('is_active', 1)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['label', 'keywords', 'price', 'category_id', 'sub_category_id', 'artist']);

        // Pre-select the operator's store (open register / sign-in store) in
        // Business Locations on every row, including bulk-Discogs adds.
        $current_pos_location_id = self::massAddDefaultLocationId($business_locations);
        $default_location = $current_pos_location_id ? [$current_pos_location_id] : [];

        // Default purchase price per category (Sarah's cost-price-rules table),
        // keyed by parent category id, so the row auto-fills the cost from the
        // chosen category — used vinyl 0.35, sealed vinyl 17, etc. — instead of
        // only handling Used Vinyl in the frontend. The id-map is the precise
        // fast path; $category_cost_rules is the alias list the frontend falls
        // back to when a category name doesn't exactly match the map (it then
        // matches the category LABEL by substring, like the old used-vinyl-only
        // code did).
        $category_cost_defaults = \App\Http\Controllers\CostPriceRulesController::defaultCostsByCategoryId($business_id);
        $category_cost_rules = \App\Http\Controllers\CostPriceRulesController::RULES;

        // Minimum price per category combo id ("catId_subId"), see CATEGORY_PRICE_FLOORS.
        $price_floors = [];
        foreach ($category_combos as $combo) {
            $min = self::massAddMinPrice($combo['label']);
            if ($min) $price_floors[$combo['id']] = $min;
        }

        return view('product.mass-create')->with(compact(
            'price_floors',
            'categories',
            'category_combos',
            'brands',
            'taxes',
            'business_locations',
            'units',
            'manual_item_price_rules',
            'current_pos_location_id',
            'default_location',
            'category_cost_defaults',
            'category_cost_rules'
        ));
    }


    /**
     * Lowercased category names that MUST carry an artist (music media only:
     * vinyl, CD, cassette, 45s). Aliases kept liberal so upstream renames
     * don't silently break the check. Non-music categories (trading cards,
     * audio gear, DVD/Blu-Ray, toys, VHS, ...) are intentionally absent.
     *
     * NOTE: kept for the mass-create artist-required validation only. For
     * deciding whether a category IS music (N/A display + artist backfill),
     * use isMusicCategoryName(), which keyword-matches the real ERP names
     * ("Vinyl - Sealed", "CD - Used", ...).
     */
    public static function musicArtistCategories()
    {
        return [
            // Vinyl
            'sealed vinyl', 'new vinyl', 'used vinyl',
            // CD
            'used cd', 'used cds', 'cds (used)',
            'sealed cd', 'cd (sealed)', 'new cd', 'new cds',
            // Cassette
            'cassettes', 'used cassette', 'used cassettes', 'cassettes (used)',
            'cassettes - sealed', 'sealed cassettes', 'new cassette', 'new cassettes',
            // 45s / 7"
            '7", 45 rpm', '7"', '45 rpm', '7 inch', 'used 45s', 'new 45s', '45s',
            // 8-track
            '8 track', '8-track', 'eight track',
        ];
    }

    /**
     * Does this category name denote a music format that should carry an artist?
     * The real ERP names are "{Format} - {Condition}" (e.g. "Vinyl - Sealed",
     * "CD - Used"), so this keyword-matches the format rather than relying on an
     * exact list. Non-music gear/media that happens to mention a format word
     * ("Record Players", "Cassette Deck", "CD Player", "DVD", "VHS") is excluded
     * first.
     */
    /**
     * Mass Add Record/Sleeve grade only applies to vinyl/CD/cassette/etc.
     * Takes a combo label ("Parent > Sub") and checks either half.
     */
    public static function isGradedCategoryLabel($label)
    {
        $parts = explode(' > ', (string) $label, 2);
        return self::isMusicCategoryName($parts[0])
            || (isset($parts[1]) && self::isMusicCategoryName($parts[1]));
    }

    public static function isMusicCategoryName($name)
    {
        $n = strtolower(trim((string) $name));
        if ($n === '') { return false; }

        // Exclude non-music first (gear, players, other media).
        $exclude = ['dvd', 'blu', 'vhs', 'laser', 'player', 'turntable', 'speaker',
            'headphone', 'earphone', 'cable', 'gear', 'cleaner', 'sleeve', 'stand',
            'needle', 'cartridge', 'stylus', ' amp', 'receiver', 'deck', 'card',
            'toy', 'book', 'magazine', 'poster', 'picture', 'apparel', 'clothing',
            'shirt', 'video game', 'gift', 'novelt', 'accessor', 'movie'];
        foreach ($exclude as $x) {
            if (strpos($n, $x) !== false) { return false; }
        }

        // Music-format keywords / patterns.
        if (strpos($n, 'vinyl') !== false) { return true; }
        if (strpos($n, 'cassette') !== false) { return true; }
        if (strpos($n, '8 track') !== false || strpos($n, '8-track') !== false || strpos($n, 'eight track') !== false) { return true; }
        if (preg_match('/\bcds?\b/', $n) || strpos($n, 'compact disc') !== false) { return true; }
        if (strpos($n, '45 rpm') !== false || preg_match('/(^|[^0-9])45s?\b/', $n)) { return true; }
        if (preg_match('/\b7\s*(?:inch|")/', $n)) { return true; }

        return false;
    }

    public function massStore(Request $request)
    {
        // Sarah 2026-12-11: 8 rows on the page, 5 products saved (rows sharing a
        // row number overwrote each other). If fewer rows arrive than the page
        // had, save nothing and say so, instead of quietly dropping items.
        $expectedRows = (int) $request->input('expected_rows', 0);
        $gotRows = is_array($request->input('products')) ? count($request->input('products')) : 0;
        if ($expectedRows > 0 && $gotRows < $expectedRows) {
            \Log::warning("mass-add rows lost: page had $expectedRows, server got $gotRows (user " . auth()->id() . ')');
            return response()->json([
                'success' => false,
                'rows_lost' => true,
                'msg' => "The page has $expectedRows items but only $gotRows reached the server, so nothing was saved (no items were skipped). Refresh the page and try again, or save fewer items at a time.",
            ]);
        }

        // Sarah 2026-12-11: a row whose hidden category id came through blank
        // still sends the dropdown it shows ("12_34" = category_subcategory).
        $comboFix = $request->input('products');
        if (is_array($comboFix)) {
            $changed = false;
            foreach ($comboFix as $k => $pi) {
                if (!is_array($pi)) continue;
                $combo = (string) ($pi['category_combo'] ?? '');
                if ((empty($pi['category_id']) || (int) $pi['category_id'] === 0) && preg_match('/^(\d+)_(\d+)$/', $combo, $m) && (int) $m[1] > 0) {
                    $comboFix[$k]['category_id'] = $m[1];
                    $comboFix[$k]['sub_category_id'] = (int) $m[2] > 0 ? $m[2] : ($pi['sub_category_id'] ?? null);
                    $changed = true;
                }
            }
            if ($changed) $request->merge(['products' => $comboFix]);
        }

        // Sarah 2026-11-17: 7" / 45s never go out under $3. The page raises
        // them already; this makes it stick even if the page is bypassed.
        $floorInput = $request->input('products');
        if (is_array($floorInput)) {
            $catIds = [];
            foreach ($floorInput as $pi) {
                foreach (['category_id', 'sub_category_id'] as $k) {
                    if (!empty($pi[$k])) $catIds[] = (int) $pi[$k];
                }
            }
            $catNames = $catIds ? \DB::table('categories')->whereIn('id', array_unique($catIds))->pluck('name', 'id')->all() : [];
            $changed = false;
            $raisedLog = [];
            foreach ($floorInput as $i => $pi) {
                $catName = $catNames[(int) ($pi['category_id'] ?? 0)] ?? '';
                $subName = $catNames[(int) ($pi['sub_category_id'] ?? 0)] ?? '';
                $pr = isset($pi['single_dsp_inc_tax']) && $pi['single_dsp_inc_tax'] !== '' ? (float) preg_replace('/[^0-9.]/', '', (string) $pi['single_dsp_inc_tax']) : null;
                // Category floors too (Sarah 2026-11-17); $X.99 under a floor counts as meeting it.
                $min = self::massAddMinPrice($catName, $subName);
                // Staff retyped a lower price after the page raised it (Sarah 2026-11-18): keep theirs.
                if (!empty($pi['floor_override'])) {
                    if ($pr !== null && $pr > 0 && $min && $pr < $min - 0.011) {
                        \Log::info('mass-add price floor overridden by user ' . auth()->id() . ': ' . ($pi['name'] ?? '?') . ' (' . $catName . ' > ' . $subName . ') kept $' . $pr . ' under $' . $min);
                    }
                    continue;
                }
                if ($pr !== null && $pr > 0 && $min && $pr < $min - 0.011) {
                    $floorInput[$i]['single_dsp_inc_tax'] = number_format($min, 2, '.', '');
                    $raisedLog[] = ($pi['name'] ?? '?') . ' (' . $catName . ' > ' . $subName . ') $' . $pr . '->$' . $min;
                    $changed = true;
                }
            }
            if ($changed) {
                $request->merge(['products' => $floorInput]);
                \Log::info('mass-add price floor raised for user ' . auth()->id() . ': ' . implode('; ', $raisedLog));
            }
        }

        // Rare items (almost none for sale on Discogs) used to be raised here for
        // non-admins. Now the price guard only nudges toward the suggested price;
        // anyone can keep theirs with a reason (Jon 2026-12-11).

        if ($request->filled('price_guard_reason')) {
            \Log::info('mass-add price guard override by user ' . auth()->id() . ': ' . mb_substr((string) $request->input('price_guard_reason'), 0, 1000));
        }
        // Валидация входящих данных
        $validator = Validator::make($request->all(), [
            'products' => 'required|array|min:1',
            'products.*.name' => 'required_without:products.*.id|string|max:255',
            'products.*.category_id' => 'nullable|integer|exists:categories,id',
            'products.*.single_dsp_inc_tax' => 'nullable|numeric|min:0',
            'products.*.business_locations' => 'required|array|min:1',
            'products.*.stock_locations.*.stock' => 'nullable|integer|min:0',
            // Artist is conditionally required for music-media categories only.
            // The check lives in the ->after() closure below so it can match on
            // the category NAME (sealed/used vinyl, CD, cassette, 45s) instead of
            // hardcoded category ids, which are not stable across environments.
        ], [
            'products.required' => 'At least one product is required',
            'products.array' => 'Products must be an array',
            'products.min' => 'At least one product is required',
            
            'products.*.name.required_without' => 'Product name is required when ID is not provided',
            
            'products.*.category_id.integer' => 'Category ID must be an integer',
            'products.*.category_id.exists' => 'Selected category does not exist',
            
            'products.*.single_dsp_inc_tax.numeric' => 'Selling Price must be a number',
            'products.*.single_dsp_inc_tax.min' => 'Selling Price cannot be negative',
            
            'products.*.business_locations.required' => 'Business locations are required',
            'products.*.business_locations.array' => 'Business locations must be an array',
            'products.*.business_locations.min' => 'At least one business location is required',
            
            'products.*.stock_locations.*.stock.integer' => 'Stock quantity must be an integer',
            'products.*.stock_locations.*.stock.min' => 'Stock quantity cannot be negative',
        ]);

        $validator->after(function ($validator) use ($request) {
            $productsInput = $request->input('products', []);

            // Resolve submitted category ids -> lowercased/trimmed names so the
            // artist requirement can be matched by category name. Mirrors the
            // name-based matching used in CostPriceRulesController.
            $categoryIds = [];
            foreach ($productsInput as $productInput) {
                $catId = $productInput['category_id'] ?? null;
                if ($catId !== null && $catId !== '') {
                    $categoryIds[$catId] = true;
                }
            }
            $categoryNames = [];
            $deletedCategoryIds = [];
            if (!empty($categoryIds)) {
                $rows = DB::table('categories')
                    ->whereIn('id', array_keys($categoryIds))
                    ->get(['id', 'name', 'deleted_at']);
                foreach ($rows as $row) {
                    $categoryNames[$row->id] = strtolower(trim((string) $row->name));
                    if ($row->deleted_at) $deletedCategoryIds[$row->id] = true;
                }
            }

            // Artist is required ONLY for music-media categories (see
            // musicArtistCategories()). Non-music categories (trading cards,
            // audio gear, DVD/Blu-Ray, toys, VHS, ...) never require one.
            $artistRequiredCategoryNames = self::musicArtistCategories();

            foreach ($productsInput as $index => $productInput) {
                $isExistingProduct = !empty($productInput['id']);
                $sellingPrice = $productInput['single_dsp_inc_tax'] ?? null;

                if (!$isExistingProduct && ($sellingPrice === null || $sellingPrice === '')) {
                    $validator->errors()->add(
                        "products.$index.single_dsp_inc_tax",
                        'Selling Price is required for new products'
                    );
                }

                $catId = $productInput['category_id'] ?? null;
                $catName = ($catId !== null && isset($categoryNames[$catId])) ? $categoryNames[$catId] : null;
                $artist = isset($productInput['artist']) ? trim((string) $productInput['artist']) : '';

                // Sarah 2026-11-19: new items saved with a blank category (~1 in 70 Mass Add
                // rows; 300+ in stock) dropped out of every category report and the pricer's
                // stats. A new item must have a category, and not a deleted one.
                if (!$isExistingProduct && ($catId === null || $catId === '' || (int) $catId === 0)) {
                    $validator->errors()->add(
                        "products.$index.category_id",
                        'Pick a category for this item'
                    );
                } elseif (!$isExistingProduct && isset($deletedCategoryIds[$catId])) {
                    $validator->errors()->add(
                        "products.$index.category_id",
                        'That category was deleted, pick another'
                    );
                }

                if ($catName !== null && in_array($catName, $artistRequiredCategoryNames, true) && $artist === '') {
                    $validator->errors()->add(
                        "products.$index.artist",
                        'Artist is required for this category'
                    );
                }

                // Discogs checkbox (Sarah 2026-12-11): a checked row must have a
                // Kallax # and a Discogs release, and be a new product.
                if (!empty($productInput['to_discogs'])) {
                    if ($isExistingProduct) {
                        $validator->errors()->add("products.$index.discogs_kallax", 'Already in the ERP: list it with the Discogs button on Products');
                    } elseif (trim((string) ($productInput['discogs_kallax'] ?? '')) === '') {
                        $validator->errors()->add("products.$index.discogs_kallax", 'Kallax # is required for Discogs items');
                    } elseif ((int) ($productInput['discogs_release_id'] ?? 0) <= 0) {
                        $validator->errors()->add("products.$index.discogs_kallax", 'No Discogs release on this row: add it through Bulk Discogs IDs');
                    } elseif (!BusinessLocation::where('business_id', request()->session()->get('user.business_id'))->where('name', 'like', '%Discogs%')->exists()) {
                        $validator->errors()->add("products.$index.discogs_kallax", 'No Discogs Warehouse location set up');
                    }
                }

                // Sealed items must carry their real barcode as the SKU
                // (Sarah 10/8): made-up SKUs can't be matched to distributor
                // prices or to duplicate listings.
                if (!$isExistingProduct && $catName !== null && stripos($catName, 'sealed') !== false
                    && !preg_match('/^[0-9]{8,14}$/', preg_replace('/[\s-]+/', '', (string) ($productInput['sku'] ?? '')))) {
                    $validator->errors()->add(
                        "products.$index.sku",
                        'Sealed items need the barcode as the SKU. Scan the barcode on the shrink wrap.'
                    );
                }
            }
        });

        if ($validator->fails()) {
            // Return field-specific validation errors in JSON format
            return response()->json([
                'success' => 0,
                'errors' => $validator->errors()->toArray()
            ], 422);
        }


        $products = $request->input('products');

        DB::beginTransaction();

        $businessId = $request->session()->get('user.business_id');
        $userId = $request->session()->get('user.id');
                
        $transactionDate = $request->session()->get("financial_year.start");
        $transactionDate = \Carbon::createFromFormat('Y-m-d', $transactionDate)->toDateTimeString();

        $createdProducts = [];
        $duplicatesSkipped = [];
        $priceChanged = [];
        $dupService = app(\App\Services\ProductDuplicateService::class);

        // Optional "Buy record #" from the top of Mass Add: new products get
        // tagged with the accepted buy (and the lot each row came from) so
        // Buy Results can follow them to their sales. Blank = old behavior.
        // A row whose lot isn't on that buy is just left untagged.
        $buyOffer = null;
        $buyLotCosts = [];
        $buyLotAddedBy = [];
        $canTagBuy = \Schema::hasColumn('products', 'buy_offer_line_id');
        $buyOfferId = \App\BuyCustomerOffer::idFromBuyRecordNumber($request->input('buy_offer_id'));
        if ($canTagBuy && $buyOfferId) {
            $buyOffer = \App\BuyCustomerOffer::with('lines')
                ->where('business_id', $businessId)
                ->where('status', 'accepted')
                ->find($buyOfferId);
            if ($buyOffer) {
                $buyLotCosts = $buyOffer->lineUnitCosts();
                // Sarah 11/25: paid in store credit = no cash out, so $0 cost.
                if ($buyOffer->payout_type === 'store_credit') {
                    $buyLotCosts = array_map(function () { return 0.0; }, $buyLotCosts);
                }
                // Lines someone else put on the draft before the buy's finisher
                // took it over: products from those lines are theirs. Everything
                // else keeps going to whoever is doing Mass Add, as before.
                foreach ($buyOffer->lines as $bl) {
                    $by = (int) ($bl->added_by ?? 0);
                    if ($by && $by !== (int) $buyOffer->created_by) {
                        $buyLotAddedBy[(int) $bl->id] = $by;
                    }
                }
            }
        }

        // Discogs checkbox rows (Sarah 2026-12-11) go to the Discogs Warehouse.
        $discogsLocId = (int) BusinessLocation::where('business_id', $businessId)
            ->where('name', 'like', '%Discogs%')->orderBy('id')->value('id');
        $toDiscogs = []; // product_id => kallax

        $currentRow = null;
        $currentName = null;
        try {
            foreach ($products as $index => $productData) {
                // Checked Discogs row: one copy, stocked in Discogs Warehouse,
                // with the Kallax # as its listing location (what the kallax
                // shelf count and the Discogs listing both read).
                $rowKallax = null;
                if (!empty($productData['to_discogs']) && empty($productData['id']) && $discogsLocId) {
                    $rowKallax = mb_substr(strtoupper(trim((string) ($productData['discogs_kallax'] ?? ''))), 0, 40);
                    $productData['business_locations'] = [$discogsLocId];
                    $productData['stock_locations'] = [$discogsLocId => ['stock' => 1]];
                }
                // Track the row we're on so the catch block can tell staff
                // exactly which product failed instead of a generic message.
                $currentRow = $index;
                $currentName = $productData['name'] ?? ('row ' . ($index + 1));
                // reset product
                $product = null;
                $productId = $productData['id'] ?? '';
                $variationId = $productData['variation_id'] ?? '';

                if (!empty($productData['id'])) {
                    $product = Product::where('id', $productId)->first();
                }

                // Duplicate-barcode guard — mass/Discogs add is a common source
                // of the same barcode getting entered as a second, independent
                // product row (a different staff member not realizing it's
                // already in the catalog). Same check as the single-product
                // create form (ProductDuplicateService), just applied per row
                // here. A hit skips creating that row instead of failing the
                // whole batch — the rest of the rows still go through.
                if (empty($product) && !empty($productData['sku'])) {
                    $conflict = $dupService->findConflict(
                        $businessId,
                        $productData['name'] ?? '',
                        $productData['artist'] ?? '',
                        $productData['sku']
                    );
                    if (!empty($conflict)) {
                        $existing = $conflict['product'];
                        $duplicatesSkipped[] = [
                            'row' => $index + 1,
                            'name' => $currentName,
                            'sku' => trim((string) $productData['sku']),
                            'existing_product_id' => (int) $existing->id,
                            'existing_product_name' => $existing->name,
                            'existing_product_url' => action('ProductController@view', ['id' => $existing->id]),
                        ];
                        continue;
                    }
                }
                // Обработка загрузки изображения
                $image = null;
                if (isset($productData['image']) && $request->hasFile("products.{$productData['image']}")) {
                    $image = $this->productUtil->uploadFile(
                        $request,
                        "products.{$productData['image']}",
                        config('constants.product_img_path'),
                        'image'
                    );
                }

                // Sarah 2026-07-05: bulk Discogs adds ship the release's primary
                // cover art in image_url. When the row has no hand-uploaded file,
                // pull that photo down into our own uploads folder so the product
                // view shows it — Discogs' image CDN 403s on hot-linking, and a
                // stored copy survives their URL churn. A failed fetch just leaves
                // the product without a photo; it never blocks the add.
                if (empty($image) && !empty($productData['image_url'])) {
                    $image = $this->downloadRemoteProductImage($productData['image_url']);
                }

                $sku = !empty($productData['sku']) ? $productData['sku'] : null;

                // create product if no product id provided
                if (empty($product)) {
                    $buyLotId = null;
                    if ($buyOffer) {
                        $rowLot = (int) ($productData['buy_offer_line_id'] ?? 0);
                        if ($rowLot && array_key_exists($rowLot, $buyLotCosts)) {
                            $buyLotId = $rowLot;
                            // Blank/zero cost on a lot row = what we paid for that lot.
                            if ((float) ($productData['single_dpp_inc_tax'] ?? 0) <= 0) {
                                $productData['single_dpp_inc_tax'] = $buyLotCosts[$rowLot];
                            }
                        }
                    }
                    // Создание нового продукта с учётом новых полей
                    $product = Product::create([
                        'name'                => $productData['name'],
                        'artist'              => $productData['artist'] ?? null,
                        'sku'                 => (!empty($productData['sku']) ? $productData['sku'] : 111),
                        'brand_id'            => null,
                        'category_id'         => !empty($productData['category_id']) ? $productData['category_id'] : null,
                        // Blank or 0 ("none") must be NULL — 0 violates the categories FK.
                        'sub_category_id'     => !empty($productData['sub_category_id']) ? $productData['sub_category_id'] : null,
                        'tax'                 => 1,
                        'tax_type'            => 'exclusive',
                        'alert_quantity'      => 1,
                        'business_id'         => $businessId,
                        'created_by'          => auth()->user()->id,
                        'added_via'           => 'mass_add',
                        'product_custom_field1' => $productData['image_url'] ?? null,
                        'image'               => $image,
                        'enable_stock'        => 1,
                        'product_description' => $productData['description'] ?? null,
                        'unit_id' => $productData['unit_id'] ?? 1,
                        'secondary_unit_id' => $productData['secondary_unit_id'] ?? 1,
                        'type' => $productData['type'] ?? 'single',
                    ]);

                    // Link the product back to its Discogs release so sales
                    // history / re-listing can find it later. The bulk-Discogs
                    // fetch supplies this per row. Column is optional across
                    // envs, so guard on its presence like the product list does.
                    if (!empty($productData['discogs_release_id'])
                        && \Schema::hasColumn('products', 'discogs_release_id')) {
                        $product->discogs_release_id = (int) $productData['discogs_release_id'];
                        $product->save();
                    }

                    if ($buyOffer) {
                        $product->buy_offer_id = $buyOffer->id;
                        $product->buy_offer_line_id = $buyLotId;
                        // Jon 11/29: a buy line added by one employee on a draft
                        // that someone else finished = that employee's product.
                        if ($buyLotId && !empty($buyLotAddedBy[$buyLotId])) {
                            $product->created_by = $buyLotAddedBy[$buyLotId];
                        }
                        $product->save();
                    }
                    // Record + sleeve grade from the row (Sarah, 2026-10-26)
                    // Non-music categories (DVD, toys, gear, ...) never carry a grade.
                    $gradeCatName = $product->category_id ? DB::table('categories')->where('id', $product->category_id)->value('name') : null;
                    $gradeSubName = $product->sub_category_id ? DB::table('categories')->where('id', $product->sub_category_id)->value('name') : null;
                    $gradeAllowed = !$product->category_id
                        || self::isMusicCategoryName($gradeCatName)
                        || ($gradeSubName !== null && self::isMusicCategoryName($gradeSubName));
                    if ($gradeAllowed && (!empty($productData['condition']) || !empty($productData['sleeve_condition']))
                        && \Schema::hasColumn('products', 'condition')) {
                        $product->condition = !empty($productData['condition']) ? mb_substr(trim($productData['condition']), 0, 40) : null;
                        $product->sleeve_condition = !empty($productData['sleeve_condition']) ? mb_substr(trim($productData['sleeve_condition']), 0, 40) : null;
                        $product->save();
                    }
                    // Генерация SKU, если поле пустое
                    if (empty(trim($productData['sku']))) {
                        $generatedSku = $this->productUtil->generateProductSku($product->id);
                        $product->sku = $generatedSku;
                        $product->save();
                    }

                    // Используйте SKU для создания вариации:
                    $sku = $product->sku;  // Теперь SKU определё

                    // Создание вариации для одиночного продукта
                    // single_dpp_inc_tax (purchase price) is not validated, so a
                    // row without it would otherwise feed null into the variation.
                    $purchasePrice = $productData['single_dpp_inc_tax'] ?? 0;
                    $this->productUtil->createSingleProductVariation(
                        $product->id,
                        $sku,
                        $purchasePrice,
                        $purchasePrice,
                        $productData['profit_percent'] ?? 0,
                        $productData['single_dsp_inc_tax'],
                        $productData['single_dsp_inc_tax']
                    );
                } else {
                    // Existing record picked on the row: the selling price typed
                    // there is the new price. It used to be ignored, so the old
                    // price stayed and the sticker printed it (Andy 10/23:
                    // typed $10, Style-Makers Of Jazz kept $20).
                    $newPrice = isset($productData['single_dsp_inc_tax']) ? $this->productUtil->num_uf($productData['single_dsp_inc_tax']) : 0;
                    $variation = !empty($variationId)
                        ? Variation::where('product_id', $product->id)->where('id', $variationId)->first()
                        : Variation::where('product_id', $product->id)->first();
                    if ($newPrice > 0 && $variation && abs((float) $variation->sell_price_inc_tax - $newPrice) >= 0.01) {
                        $oldPrice = (float) $variation->sell_price_inc_tax;
                        $variation->default_sell_price = $newPrice;
                        $variation->sell_price_inc_tax = $newPrice;
                        $variation->save();
                        $priceChanged[] = (int) $product->id;
                        try {
                            $log = activity()->performedOn($product)->causedBy(auth()->user())
                                ->withProperties(['update_note' => 'Price $' . number_format($oldPrice, 2) . ' -> $' . number_format($newPrice, 2) . ' on Mass Add'])
                                ->log('edited');
                            $log->business_id = $businessId;
                            $log->save();
                        } catch (\Throwable $logEx) {}
                    }
                }

                $this->clearStockForDroppedLocations($product, $productData['business_locations'] ?? []);
                $product->product_locations()->sync($productData['business_locations'] ?? []);

                foreach($product->product_locations as $loc) {
                    $openingStockInput = [];

                    $stock = $productData['stock_locations'][$loc->id]['stock'] ?? 0;

                    $transaction = Transaction::where('opening_stock_product_id', $product->id)
                                    ->where('type', 'opening_stock')
                                    ->where('business_id', $businessId)
                                    ->where('location_id', $loc->id)
                                    ->first();

                    if (empty($transaction)) {
                        if (empty($stock)) {
                            continue;
                        }
                        // No opening transaction exist, we create new one 
                        $openingStockInput[$loc->id] = [
                            'purchase_price' => $productData['single_dpp_inc_tax'] ?? 0,
                            'quantity' => $stock,
                            'exp_date' => '',
                            'lot_number' => ''
                        ];

                        $this->productUtil->addSingleProductOpeningStock($businessId, $product, $openingStockInput, $transactionDate, $userId);
                    } else {
                        // There is existing opening stock, update the stock
                        $pcLine = $transaction->purchase_lines()->where('product_id', $productId)->where('variation_id', $variationId)->first();
                        if (!empty($pcLine)) {
                            $difference = $stock - $pcLine->quantity;

                            $pcLine->quantity = $stock;
                            $pcLine->save();

                            $transaction->total_before_tax = $pcLine->purchase_price * $stock;
                            $transaction->final_total = $pcLine->purchase_price * $stock;
                            $transaction->save();

                            $this->productUtil->updateProductQuantity($loc->id, $productId, $variationId, $difference);
                        }
                    }
                }

                if ($rowKallax !== null && $rowKallax !== '') {
                    $product->listing_location = $rowKallax;
                    $product->save();
                    $toDiscogs[$product->id] = $rowKallax;
                }

                $createdProducts[] = $product->id;
            }

            DB::commit();

            // List the Discogs-checked rows now that they're saved with stock.
            $discogsResult = !empty($toDiscogs) ? $this->listMassAddOnDiscogs($businessId, $discogsLocId, $toDiscogs) : null;

            // New prices on existing records reach nivessa.com now.
            if (!empty($priceChanged)) {
                try { (new \App\Services\NivessaStockNotifier())->pushProductChanged($priceChanged); } catch (\Throwable $e) {}
            }

            $msg = 'Products were created successfully!';
            if (!empty($duplicatesSkipped)) {
                $msg .= ' ' . count($duplicatesSkipped) . ' row(s) skipped as duplicates — see warning below.';
            }
            $output = [
                'success' => 1,
                'msg' => $msg,
                'product_ids' => $createdProducts,
                'duplicates_skipped' => $duplicatesSkipped,
                'discogs' => $discogsResult,
                // Kallax rows already have their one copy in stock: the page
                // leaves them out of "send to add purchase" so they are not
                // counted twice (Sarah 2026-12-24).
                'stocked_product_ids' => array_map('intval', array_keys($toDiscogs)),
            ];
        } catch (\Exception $e) {
            DB::rollBack();
            $rowLabel = $currentRow !== null ? ('Row ' . ($currentRow + 1) . ' (' . $currentName . ')') : 'Unknown row';
            \Log::error('Mass product create failed on ' . $rowLabel . ': ' . $e->getMessage() . ' [' . $e->getFile() . ':' . $e->getLine() . ']');
            $output = [
                'success' => 0,
                'msg' => 'Something went wrong during creating the products',
                'error' => $rowLabel . ': ' . $e->getMessage(),
            ];
        }

        // Проверяем, если запрос AJAX, возвращаем JSON-ответ без редиректа
    if ($request->ajax()) {
        return response()->json($output);
    }

    // Для обычных запросов выполняем редирект как и было ранее
    if ($request->input('submit_type') == 'submit_n_add_opening_stock') {
        return redirect()->action(
            'OpeningStockController@add',
            ['product_id' => $product->id]
        );
    } elseif ($request->input('submit_type') == 'submit_n_add_selling_prices') {
        return redirect()->action(
            'ProductController@addSellingPrices',
            [$product->id]
        );
    } elseif ($request->input('submit_type') == 'save_n_add_another') {
        return redirect()->action(
            'ProductController@create'
        )->with('status', $output);
    }

    return redirect('products')->with('status', $output);

    }


    /**
     * Mass add Discogs checkbox (Sarah 2026-12-11): list each checked, just-saved
     * product on Discogs (one copy, Kallax # as the listing location) and link
     * the listing to the ERP copy in Discogs Warehouse, same as the Discogs
     * button does. A failed listing leaves the product saved and stocked; it is
     * reported back so staff can retry with the Discogs button on Products.
     *
     * @param  array  $toDiscogs  product_id => kallax
     */
    protected function listMassAddOnDiscogs($businessId, $discogsLocId, array $toDiscogs)
    {
        $out = ['listed' => [], 'failed' => []];
        if (!$this->discogs()->isConfigured()) {
            foreach ($toDiscogs as $pid => $k) {
                $out['failed'][] = ['product_id' => $pid, 'name' => Product::where('id', $pid)->value('name'), 'msg' => 'Discogs API token not configured'];
            }
            return $out;
        }
        @set_time_limit(max(120, 10 * count($toDiscogs)));
        foreach ($toDiscogs as $pid => $kallax) {
            $product = Product::with(['category', 'sub_category'])->find($pid);
            if (!$product) continue;
            try {
                $variation = $product->variations()->first();
                $media = trim((string) ($product->condition ?? ''));
                $sleeve = trim((string) ($product->sleeve_condition ?? ''));
                $catNames = strtolower(($product->category->name ?? '') . ' ' . ($product->sub_category->name ?? ''));
                $isSealed = $media === 'Sealed' || ($media === '' && strpos($catNames, 'sealed') !== false);
                $comments = trim((string) ($product->product_description ?? ''));
                if ($isSealed) $comments = trim('Sealed. ' . $comments);
                if ($isSealed) $media = 'Mint (M)';
                if ($sleeve === '' || $sleeve === 'Sealed') $sleeve = $isSealed ? 'Mint (M)' : 'Not Graded';

                $res = $this->discogs()->createListing([
                    'release_id' => (int) $product->discogs_release_id,
                    'price' => (float) ($variation->sell_price_inc_tax ?? $variation->default_sell_price ?? 0),
                    'status' => 'For Sale',
                    'condition' => $media !== '' ? $media : 'Not Graded',
                    'sleeve_condition' => $sleeve,
                    'comments' => mb_substr($comments, 0, 2000),
                    'allow_offers' => true,
                    'external_id' => $product->sku,
                    'location' => $kallax,
                ]);
                $lid = !empty($res['success']) ? ($res['listing_id'] ?? null) : null;
                if (\Schema::hasColumn('products', 'listing_status')) {
                    $product->listing_status = $lid ? 'listed' : 'error';
                }
                if ($lid && \Schema::hasColumn('products', 'discogs_listing_id')) {
                    $product->discogs_listing_id = $lid;
                }
                if ($product->isDirty()) $product->save();

                if ($lid) {
                    if ($variation) {
                        \App\Services\DiscogsErpListings::record($businessId, $product->id, $variation->id, $discogsLocId, [$lid]);
                    }
                    $out['listed'][] = ['product_id' => $pid, 'name' => $product->name, 'listing_id' => $lid, 'kallax' => $kallax];
                } else {
                    $out['failed'][] = ['product_id' => $pid, 'name' => $product->name, 'msg' => $res['msg'] ?? 'Discogs did not list it'];
                }
            } catch (\Throwable $e) {
                \Log::error('Mass add Discogs listing failed for product ' . $pid . ': ' . $e->getMessage());
                $out['failed'][] = ['product_id' => $pid, 'name' => $product->name, 'msg' => $e->getMessage()];
            }
        }
        return $out;
    }

    /**
     * Mass-add helper: download a remote product image (e.g. a Discogs release's
     * cover art) into the local product image folder and return the saved file
     * name for the products.image column. Returns null on any failure so a
     * broken, blocked, or non-image URL never aborts product creation — the
     * product is just left without a photo. Discogs' image CDN (i.discogs.com)
     * rejects requests without a real User-Agent, so we send the same one the
     * Discogs API calls use.
     *
     * @param  string|null  $url
     * @return string|null  saved file name, or null on failure
     */
    public function downloadRemoteProductImage($url)
    {
        // Mirror uploadFile(): no external fetches on the demo environment.
        if (config('app.env') == 'demo') {
            return null;
        }
        $url = trim((string) $url);
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return null;
        }

        try {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
            curl_setopt($ch, CURLOPT_TIMEOUT, 20);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'User-Agent: NivessaPlaylist/1.0 +https://playlist.nivessa.com',
                'Accept: image/*',
            ]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            $err  = curl_error($ch);
            curl_close($ch);

            $mime = strtolower(trim(explode(';', $type)[0]));
            if ($err || $code !== 200 || empty($body) || strpos($mime, 'image/') !== 0) {
                \Log::warning('mass-add image download failed for ' . $url
                    . ' (http ' . $code . ', type ' . $type . ($err ? ', ' . $err : '') . ')');
                return null;
            }

            $extMap = [
                'image/jpeg' => 'jpg',
                'image/jpg'  => 'jpg',
                'image/png'  => 'png',
                'image/gif'  => 'gif',
                'image/webp' => 'webp',
            ];
            $ext = $extMap[$mime] ?? 'jpg';

            // uniqid() guards against same-second collisions across rows.
            $new_name = time() . '_' . uniqid() . '.' . $ext;
            $dest = public_path() . '/uploads/' . config('constants.product_img_path') . '/' . $new_name;
            if (file_put_contents($dest, $body) === false) {
                return null;
            }

            return $new_name;
        } catch (\Throwable $e) {
            \Log::warning('mass-add image download error for ' . $url . ': ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Products list inline action: set / change / clear a product's Discogs
     * release id. On save (when a real id is given) we re-fetch the release and
     * import on a FILL-BLANKS basis — always refresh the cover art, and fill
     * category / subcategory / description only where the product currently has
     * none. Values staff already set are never overwritten. A failed Discogs
     * fetch still persists the id so the link isn't lost.
     */
    public function setDiscogsReleaseId(Request $request, $id)
    {
        if (!auth()->user()->can('product.update')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $request->session()->get('user.business_id');

        if (!\Schema::hasColumn('products', 'discogs_release_id')) {
            return response()->json([
                'success' => false,
                'msg' => 'Discogs release id is not available on this environment.',
            ]);
        }

        $product = Product::where('business_id', $business_id)->where('id', $id)->first();
        if (empty($product)) {
            return response()->json(['success' => false, 'msg' => 'Product not found.']);
        }

        $releaseId = (int) $request->input('release_id', 0);

        // Clearing the link.
        if ($releaseId < 1) {
            $product->discogs_release_id = null;
            $product->save();
            return response()->json([
                'success' => true,
                'msg' => 'Discogs release id cleared.',
                'release_id' => null,
                'imported' => [],
            ]);
        }

        $product->discogs_release_id = $releaseId;

        $imported = [];
        $label = null;
        try {
            $svc = new \App\Services\DiscogsService($business_id);
            $release = $svc->getReleaseById($releaseId);
            if (!empty($release['error'])) {
                // Keep the id even when the lookup fails — staff can retry.
                $product->save();
                return response()->json([
                    'success' => true,
                    'msg' => 'Saved release id ' . $releaseId . ', but Discogs lookup failed: ' . ($release['message'] ?? 'unknown error'),
                    'release_id' => $releaseId,
                    'imported' => [],
                ]);
            }

            $payload = $release['data'] ?? null;
            if ($payload && is_object($payload)) {
                $mapper = new \App\Services\DiscogsReleaseImportMapper();
                $mapped = $mapper->mapFromApiPayload($business_id, $payload, $releaseId);

                // Cover art: always refresh so the photo matches the new release.
                // Only replaces the stored image when the download succeeds.
                if (!empty($mapped['image_url'])) {
                    $newImage = $this->downloadRemoteProductImage($mapped['image_url']);
                    if (!empty($newImage)) {
                        $product->image = $newImage;
                        $product->product_custom_field1 = $mapped['image_url'];
                        $imported[] = 'cover art';
                    }
                }

                // Fill blanks only — never overwrite what staff already set.
                if (empty($product->category_id) && !empty($mapped['category_id'])) {
                    $product->category_id = $mapped['category_id'];
                    $product->sub_category_id = $mapped['sub_category_id'] ?? null;
                    $imported[] = 'category';
                }
                if (empty($product->product_description) && !empty($mapped['product_description'])) {
                    $product->product_description = $mapped['product_description'];
                    $imported[] = 'description';
                }

                $label = trim(
                    (!empty($mapped['artist']) ? $mapped['artist'] . ' - ' : '')
                    . ($mapped['title'] ?? '')
                );
            }
        } catch (\Throwable $e) {
            \Log::warning('set-discogs-release import failed for product ' . $id . ' / release ' . $releaseId . ': ' . $e->getMessage());
        }

        $product->save();

        // Push the fresh cover to nivessa.com right away (fire-and-forget) so the
        // website reflects the new Discogs image in seconds — instead of waiting
        // for the rolling POS backfill sweep to revisit this product (~1–2 days).
        $this->notifyWebsiteProductImageRefresh($product->id, $releaseId);

        return response()->json([
            'success' => true,
            'msg' => 'Saved release id ' . $releaseId . '.',
            'release_id' => $releaseId,
            'release_label' => $label !== '' ? $label : null,
            'imported' => $imported,
        ]);
    }

    /**
     * Fire-and-forget bridge call: ask nivessa.com to immediately re-pull this
     * product's cover from the POS API. Used after a Discogs-id edit downloads a
     * new cover, so the website updates in seconds rather than on the next
     * backfill pass. Reuses the existing key-gated ERP bridge (same base URL and
     * ERP_API_KEY as the events bridge). Never throws — the ERP save must not
     * depend on the website being reachable.
     */
    public function notifyWebsiteProductImageRefresh($posProductId, $releaseId = null): void
    {
        try {
            $posProductId = (int) $posProductId;
            if ($posProductId < 1) {
                return;
            }

            // Base URL — same resolution as the events bridge.
            $base = trim((string) config('constants.nivessa_api'));
            if ($base === '') {
                $base = trim((string) env('NIVESSA_API', ''));
            }
            if ($base === '') {
                $base = 'https://nivessa.com/api/v1';
            }
            $base = rtrim($base, '/');

            // Shared key — resolved EXACTLY like the events bridge: config, then
            // .env, then the .env file off disk (cache-proof), then the key set
            // from the ERP admin UI (storage/app/events-bridge.json). The box
            // .env is hand-managed, so on many deployments the key ONLY lives in
            // that store file — miss it and the ping silently sends nothing.
            $key = trim((string) config('constants.erp_api_key'));
            if ($key === '') {
                $key = trim((string) env('ERP_API_KEY', ''));
            }
            if ($key === '') {
                $key = $this->readErpApiKeyFromDisk();
            }
            if ($key === '') {
                $key = $this->readErpApiKeyFromStore();
            }
            if ($key === '') {
                \Log::info('notifyWebsiteProductImageRefresh: no ERP bridge key resolved for product ' . $posProductId . ' — skipping.');
                return; // bridge not configured — nothing to do
            }

            $payload = json_encode([
                'pos_product_id'     => $posProductId,
                'discogs_release_id' => $releaseId ? (int) $releaseId : null,
            ]);

            // wait=1 → the website runs the refresh synchronously and returns the
            // real result (updated / reason / new image url), which we log below.
            // Adds ~1–3s to the save but makes the whole chain diagnosable and
            // confirms the cover actually landed on the site.
            $ch = curl_init($base . '/erp/product-image-refresh?wait=1');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_HTTPHEADER     => [
                    'Accept: application/json',
                    'Content-Type: application/json',
                    'x-erp-key: ' . $key,
                ],
            ]);
            $resp = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_error($ch);
            curl_close($ch);

            \Log::info('notifyWebsiteProductImageRefresh product ' . $posProductId
                . ' release ' . ($releaseId ?: 'none') . ' → HTTP ' . $code
                . ($err ? (' curl_err=' . $err) : '')
                . ' body=' . substr((string) $resp, 0, 300));
        } catch (\Throwable $e) {
            \Log::info('notifyWebsiteProductImageRefresh failed for product ' . $posProductId . ': ' . $e->getMessage());
        }
    }

    /** Read ERP_API_KEY straight from the .env file (cache-proof fallback). */
    private function readErpApiKeyFromDisk(): string
    {
        try {
            $path = base_path('.env');
            if (!is_readable($path)) {
                return '';
            }
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if (strpos(ltrim($line), 'ERP_API_KEY=') === 0) {
                    $val = trim(substr(ltrim($line), strlen('ERP_API_KEY=')));
                    return trim($val, "\"'");
                }
            }
        } catch (\Throwable $e) {
            // fall through
        }
        return '';
    }

    /** Read the UI-set bridge key from storage (same file the events page writes). */
    private function readErpApiKeyFromStore(): string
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
     * Store a Mass Add row defaults to: the open register's store, else the
     * store picked at sign-in (POS duty), else the user's assigned store.
     */
    public static function massAddDefaultLocationId($business_locations)
    {
        $register = \App\CashRegister::where('user_id', auth()->id())->where('status', 'open')->first();
        foreach ([$register->location_id ?? null, session('pos_duty_location_id'), session('user.business_location_id')] as $id) {
            $id = (int) $id;
            if ($id && isset($business_locations[$id])) return $id;
        }
        return null;
    }

    public function getMassProductRow(Request $request)
    {
        $index = $request->get('index', 0);

        $business_id = $request->session()->get('user.business_id');

        $categories = Category::forDropdown($business_id, 'product');
        $category_combos = Category::flattenedProductCategoryCombos($business_id);

        $brands = Brands::forDropdown($business_id);

        $taxes = TaxRate::forBusinessDropdown($business_id, false)['tax_rates'];

        $business_locations = BusinessLocation::forDropdown($business_id);
        $default_location = array_filter([self::massAddDefaultLocationId($business_locations)]);

        return view('product.partials.mass_product_row')
            ->with(compact('index', 'categories', 'category_combos', 'brands', 'taxes', 'business_locations', 'default_location'))
            ->render();
    }

    /**
     * Mass Add "Buy record #" lookup: the accepted buy-from-customer offer and
     * its lots (offer lines), each with what we paid per unit and how many
     * products have been listed from it so far. Rows tagged with a lot carry
     * that cost and link back to the buy (see massStore / Buy Results).
     */
    public function massCreateBuyLookup(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $offerId = \App\BuyCustomerOffer::idFromBuyRecordNumber($request->input('buy'));
        $offer = $offerId ? \App\BuyCustomerOffer::with(['lines', 'contact', 'location'])
            ->where('business_id', $business_id)
            ->find($offerId) : null;

        if (empty($offer)) {
            return response()->json(['success' => 0, 'msg' => 'No buy record found with that number.']);
        }
        if ($offer->status !== 'accepted') {
            return response()->json(['success' => 0, 'msg' => $offer->buy_record_number . ' was never accepted (' . $offer->status . '), so there is nothing to list from it.']);
        }

        $listed = [];
        if (\Schema::hasColumn('products', 'buy_offer_line_id')) {
            $listed = DB::table('products')
                ->where('business_id', $business_id)
                ->where('buy_offer_id', $offer->id)
                ->whereNotNull('buy_offer_line_id')
                ->groupBy('buy_offer_line_id')
                ->selectRaw('buy_offer_line_id, COUNT(*) as n')
                ->pluck('n', 'buy_offer_line_id')
                ->all();
        }

        $labels = [];
        foreach (app(\App\Services\BuyOfferCalculatorService::class)->getRules()['item_types'] as $key => $cfg) {
            $labels[$key] = $cfg['label'];
        }
        $costs = $offer->lineUnitCosts();
        // Sarah 11/25: paid in store credit = no cash out, so rows cost $0.
        $paidInCredit = $offer->payout_type === 'store_credit';
        if ($paidInCredit) {
            $costs = array_map(function () { return 0.0; }, $costs);
        }

        // Lines that went straight onto a product we already carry (scanned
        // barcode matched at accept) are done — nothing to list.
        $carriedIds = [];
        $lineProductIds = $offer->lines->pluck('product_id')->filter()->all();
        if ($lineProductIds) {
            $carriedIds = DB::table('products')->whereIn('id', $lineProductIds)
                ->where(function ($q) { $q->whereNull('added_via')->orWhere('added_via', '!=', 'buy_from_customer'); })
                ->pluck('id')->map(function ($x) { return (int) $x; })->all();
        }
        $dupService = app(\App\Services\ProductDuplicateService::class);
        $scan = new \App\Services\BuyScanService();

        $addedByIds = $offer->lines->pluck('added_by')->filter()->unique()->all();
        $addedByNames = $addedByIds ? \App\User::whereIn('id', $addedByIds)->get()
            ->mapWithKeys(function ($u) { return [(int) $u->id => trim($u->first_name . ' ' . $u->last_name)]; })->all() : [];

        $lots = [];
        $carriedCount = 0;
        foreach ($offer->lines as $line) {
            if ((float) $line->quantity <= 0) {
                continue;
            }
            if (!empty($line->product_id) && in_array((int) $line->product_id, $carriedIds, true)) {
                $carriedCount += (float) $line->quantity;
                continue;
            }
            $upc = !empty($line->upc) ? (string) $line->upc : null;
            $releaseId = null;
            if (preg_match('#/release/(\d+)#', (string) $line->discogs_link, $m) || preg_match('#^\s*(\d+)\s*$#', (string) $line->discogs_link, $m)) {
                $releaseId = (int) $m[1];
            }
            $lots[] = [
                'id' => $line->id,
                'type' => $labels[$line->item_type] ?? $line->item_type,
                'title' => $line->title,
                // Scanned items are one-of-a-kind too: one row per copy.
                // Sarah 11/23: a line typed with its own title (one video game,
                // one book…) is a single item too, priced on the web in Mass Add.
                'individual' => $line->item_type === 'individual_vinyl' || $upc !== null || ($releaseId && (float) $line->quantity < 10)
                    || (trim((string) $line->title) !== '' && (float) $line->quantity == 1),
                'discogs_release_id' => $releaseId,
                'upc' => $upc,
                // Barcode already on another product (e.g. the sealed copy):
                // leave the SKU blank so the duplicate guard doesn't skip the row.
                'upc_taken' => $upc !== null && $dupService->findConflict($business_id, '', '', $upc) !== null,
                'format' => \App\Services\BuyScanService::formatOfItemType($line->item_type),
                // Category + subcategory for the new product (Jon 11/23), from the barcode.
                // No barcode: the bought type's category (Video Games, Books, Toys…).
                'category' => $upc !== null ? $scan->categoryForLine($business_id, $upc, $line->item_type, $line->condition_grade)
                    : ($releaseId ? null : $scan->categoryForItemType($business_id, $line->item_type, $line->condition_grade)),
                'grade' => $line->condition_grade,
                'condition' => self::buyGradeToMassAdd($line->condition_grade, $line->item_type),
                'qty' => (float) $line->quantity,
                'unit_cost' => $costs[$line->id] ?? 0,
                'listed' => (int) ($listed[$line->id] ?? 0),
                'added_by' => !empty($line->added_by) && (int) $line->added_by !== (int) $offer->created_by
                    ? ($addedByNames[(int) $line->added_by] ?? null) : null,
            ];
        }

        return response()->json([
            'success' => 1,
            'offer' => [
                'id' => $offer->id,
                'number' => $offer->buy_record_number,
                'seller' => optional($offer->contact)->name ?: $offer->seller_name,
                'accepted_at' => optional($offer->accepted_at)->format('M j, Y'),
                'store' => optional($offer->location)->name,
                'paid_in_credit' => $paidInCredit,
            ],
            'lots' => $lots,
            'carried' => $carriedCount,
        ]);
    }


    /**
     * Bulk lookup: for each parsed row in the /mass-create bulk-text preview,
     * report whether we've ever sold something similar before. Generic across
     * all product types — matches on exact SKU and fuzzy product name; does
     * not require Discogs metadata.
     */
    public function lookupPastSalesBulk(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $items = $request->input('items', []);

        if (!is_array($items) || empty($items)) {
            return response()->json(['success' => true, 'results' => []]);
        }

        $escLike = function (string $s): string {
            return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
        };

        $results = [];

        foreach ($items as $idx => $item) {
            $name = trim((string) ($item['name'] ?? ''));
            $sku  = trim((string) ($item['sku']  ?? ''));

            $hasName = mb_strlen($name) >= 3;
            $hasSku  = mb_strlen($sku)  >= 3;

            if (!$hasName && !$hasSku) {
                $results[$idx] = ['count' => 0, 'qty' => 0, 'last_sold' => null, 'samples' => []];
                continue;
            }

            // Lenient query: LEFT join products so legacy sell-lines (no
             // current product_id, only tsl.legacy_title) still count; no
             // parent_sell_line_id filter so combo children are included too.
            // We accept a little double-counting on combos in exchange for
            // never missing a "yes we sold this" signal.
            $likeName = $hasName ? '%' . $escLike($name) . '%' : null;

            $q = DB::table('transaction_sell_lines as tsl')
                ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
                ->leftJoin('products as p', 'p.id', '=', 'tsl.product_id')
                ->where('t.business_id', $business_id)
                ->where('t.type', 'sell')
                ->where('t.status', 'final');

            $q->where(function ($w) use ($hasName, $hasSku, $likeName, $sku) {
                if ($hasSku) {
                    $w->orWhere('p.sku', $sku);
                }
                if ($hasName) {
                    $w->orWhere('p.name', 'like', $likeName)
                      ->orWhere('tsl.legacy_title', 'like', $likeName)
                      ->orWhere('tsl.legacy_artist', 'like', $likeName);
                }
            });

            $agg = (clone $q)
                ->selectRaw(
                    'COUNT(*) as line_count, '
                    . 'COALESCE(SUM(tsl.quantity), 0) as qty_sum, '
                    . 'MAX(t.transaction_date) as last_sold'
                )
                ->first();

            $samples = [];
            if ($agg && (int) $agg->line_count > 0) {
                $samples = (clone $q)
                    ->select(
                        'p.id as product_id',
                        'p.name as product_name',
                        'p.sku as product_sku',
                        'tsl.legacy_title',
                        'tsl.legacy_artist'
                    )
                    ->distinct()
                    ->limit(3)
                    ->get()
                    ->map(function ($r) {
                        $name = $r->product_name ?: trim(
                            ($r->legacy_artist ? $r->legacy_artist . ' — ' : '') . ($r->legacy_title ?? '')
                        );
                        return [
                            'id'   => $r->product_id ? (int) $r->product_id : null,
                            'name' => (string) $name,
                            'sku'  => (string) ($r->product_sku ?? ''),
                        ];
                    })
                    ->all();
            }

            $results[$idx] = [
                'count'     => $agg ? (int) $agg->line_count : 0,
                'qty'       => $agg ? (int) $agg->qty_sum    : 0,
                'last_sold' => $agg && $agg->last_sold ? substr((string) $agg->last_sold, 0, 10) : null,
                'samples'   => $samples,
                'store_price' => ($agg && (int) $agg->line_count > 0) || !empty($item['discogs_release_id'])
                    ? $this->bulkEntryStorePriceCheck($business_id, $item)
                    : null,
            ];
        }

        return response()->json(['success' => true, 'results' => $results]);
    }

    /**
     * Sarah 2026-11-15: Bulk Product Entry prices usually come from ChatGPT/Claude.
     * If OUR store has consistently sold the same item for more than the pasted
     * price, suggest raising it to what we actually get.
     *
     * Strict match (unlike the fuzzy "Sold before?" count): exact SKU, or exact
     * product name (+ same artist when both sides have one), sealed must match
     * sealed. Legacy (pre-ERP) sell lines are skipped: they'd need a full scan.
     * Needs 3+ sales in the last 2 years with 75%+ of them above the pasted price;
     * the suggestion is the median of what we sold it for.
     */
    private function bulkEntryStorePriceCheck($business_id, array $item)
    {
        $name   = trim((string) ($item['name'] ?? ''));
        $sku    = trim((string) ($item['sku'] ?? ''));
        $artist = trim((string) ($item['artist'] ?? ''));
        $entered = (float) preg_replace('/[^0-9.]/', '', (string) ($item['price'] ?? ''));
        $releaseId = (int) ($item['discogs_release_id'] ?? 0);
        // Buy form: "Greatest Hits" with no artist on file isn't proof of this artist's sales.
        $strictArtist = !empty($item['strict_artist']);

        if (mb_strlen($name) < 3 && mb_strlen($sku) < 3 && $releaseId <= 0) {
            return null;
        }

        $hint = strtolower(implode(' ', [
            $item['category'] ?? '', $item['subcategory'] ?? '', $item['condition'] ?? '', $name,
        ]));
        $wantSealed = strpos($hint, 'seal') !== false;
        // Same format only for name matches (Sarah 2026-11-18): a CD titled
        // "Peter Gabriel" was raised to $20 off our "Peter Gabriel" VINYL sales.
        // "CD - Used > Rock" -> "CD - Used". Release-id / SKU matches skip this.
        $rowCat = trim(explode(' > ', (string) ($item['category'] ?? ''))[0]);

        // Resolve matching products first (indexed lookups), then their sales.
        // MySQL's default collation is case-insensitive, so plain = is fine.
        $pq = DB::table('products as p')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
            ->where('p.business_id', $business_id)
            ->where(function ($w) use ($sku, $name, $artist, $releaseId, $rowCat, $strictArtist) {
                if (mb_strlen($sku) >= 3) {
                    $w->orWhere('p.sku', $sku);
                }
                // Bulk Discogs IDs: same release = same item.
                if ($releaseId > 0) {
                    $w->orWhere('p.discogs_release_id', $releaseId);
                }
                if (mb_strlen($name) >= 3) {
                    $w->orWhere(function ($n) use ($name, $artist, $rowCat) {
                        $n->where('p.name', $name);
                        if ($rowCat !== '') {
                            $n->where('c.name', $rowCat);
                        }
                        if ($artist !== '' && $strictArtist) {
                            $n->where('p.artist', $artist);
                        } elseif ($artist !== '') {
                            $n->where(function ($a) use ($artist) {
                                $a->whereNull('p.artist')->orWhere('p.artist', '')->orWhere('p.artist', $artist);
                            });
                        }
                    });
                }
            });

        $sealedSql = "(COALESCE(c.name, '') LIKE '%seal%' OR COALESCE(sc.name, '') LIKE '%seal%')";
        $pq->whereRaw($wantSealed ? $sealedSql : "NOT $sealedSql");

        $productIds = $pq->limit(500)->pluck('p.id')->all();
        if (empty($productIds)) {
            return null;
        }

        $q = DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->whereIn('tsl.product_id', $productIds)
            ->where('t.business_id', $business_id)
            ->where('t.type', 'sell')
            ->where('t.status', 'final')
            ->whereNull('tsl.parent_sell_line_id')
            ->where('t.transaction_date', '>=', now()->subYears(2))
            ->where('tsl.unit_price_inc_tax', '>', 0);

        $sold = $q->leftJoin('products as sp', 'sp.id', '=', 'tsl.product_id')
            ->orderByDesc('t.transaction_date')
            ->limit(200)
            ->get(['tsl.unit_price_inc_tax as price', 'sp.condition as media', 'sp.sleeve_condition as sleeve']);

        $n = $sold->count();
        if ($n < 3) {
            return null;
        }
        $med = function (array $a) {
            sort($a);
            $c = count($a);
            return $c % 2 ? $a[intdiv($c, 2)] : round(($a[$c / 2 - 1] + $a[$c / 2]) / 2, 2);
        };
        $prices = $sold->map(function ($r) { return round((float) $r->price, 2); })->sort()->values()->all();
        $median = $med($prices);

        // Sarah 2026-12-02: use this copy's record + jacket grade. Each sale is first
        // brought to a VG+ price using the grade it was sold at (when we know it),
        // then scaled to this copy's grade. A VG record in a generic sleeve doesn't
        // get raised to what our VG+ copies sold for.
        $factor = self::gradePriceFactor($item['condition'] ?? '', $item['sleeve_condition'] ?? '');
        $adjusted = $sold->map(function ($r) use ($factor) {
            $f = self::gradePriceFactor($r->media, $r->sleeve);
            return round((float) $r->price / max($f, 0.2) * $factor, 2);
        })->sort()->values()->all();
        $adjMedian = $med($adjusted);
        // Lowered for grade: whole dollars like the shelf ($21.94 -> $22).
        if ($adjMedian != $median) $adjMedian = max(1, round($adjMedian));

        $out = ['sales' => $n, 'median' => $median, 'low' => $prices[0], 'high' => $prices[$n - 1], 'suggested' => null,
            'grade_factor' => $factor, 'grade' => self::gradeLabel($item['condition'] ?? '', $item['sleeve_condition'] ?? ''),
            'grade_median' => $adjMedian];

        if ($entered > 0) {
            $above = count(array_filter($adjusted, function ($p) use ($entered) { return $p > $entered; }));
            // "Consistently higher": 3/4 of sales above, and worth at least $1 / 10% more.
            if ($above / $n >= 0.75 && $adjMedian >= $entered + 1 && $adjMedian >= $entered * 1.10) {
                $out['suggested'] = $adjMedian;
                $out['above'] = $above;
            }
        }

        return $out;
    }


    /** ['title', 'artist'] of a Discogs release, cached 30 days. Null when Discogs doesn't answer. */
    public function releaseName($business_id, $releaseId)
    {
        $key = 'bfc-release-name:' . (int) $releaseId;
        $rel = \Cache::get($key);
        if (!$rel) {
            $d = (new \App\Utils\BusinessUtil())->getApiSettings($business_id)['discogs'] ?? [];
            $t = urlencode(trim((string) ($d['token'] ?? '')) ?: trim((string) ($d['user_token'] ?? '')));
            $res = (new \App\Services\DiscogsService($business_id))->callApi('https://api.discogs.com/releases/' . (int) $releaseId . '?token=' . $t);
            if (!empty($res['error']) || empty($res['data']->title)) return null;
            $rel = ['title' => (string) $res['data']->title, 'artist' => (string) ($res['data']->artists[0]->name ?? '')];
            \Cache::put($key, $rel, now()->addDays(30));
        }
        return $rel;
    }

    /**
     * Sarah 2026-12-24, buy form: what we usually sell this album for as a VG+
     * copy (3+ sales in 2 years), in the given category ("Vinyl - Used"), or null.
     * Matches the Discogs release, plus the same title + artist on any pressing.
     */
    public function usualSalePrice($business_id, $releaseId, $category)
    {
        $releaseId = (int) $releaseId;
        $check = function ($name, $artist) use ($business_id, $releaseId, $category) {
            $artist = trim(preg_replace('/\s*\(\d+\)$/', '', (string) $artist)); // Discogs "Nirvana (2)"
            return $this->bulkEntryStorePriceCheck($business_id, [
                'name' => $artist !== '' ? $name : '', 'artist' => $artist, 'strict_artist' => true,
                'discogs_release_id' => $releaseId, 'category' => $category, 'condition' => 'Very Good Plus (VG+)',
            ]);
        };
        // Names we already have this release under; no Discogs call needed.
        $best = null;
        $known = DB::table('products')->where('business_id', $business_id)->where('discogs_release_id', $releaseId)
            ->select('name', 'artist')->distinct()->limit(3)->get();
        foreach ($known as $k) {
            $r = $check($k->name, $k->artist);
            if ($r && (!$best || $r['sales'] > $best['sales'])) $best = $r;
        }
        if (!$best) {
            $rel = $this->releaseName($business_id, $releaseId);
            if (!$rel) return null;
            $best = $check($rel['title'], $rel['artist']);
        }
        return $best ? ['price' => round((float) $best['grade_median'], 2), 'sales' => (int) $best['sales']] : null;
    }

    /**
     * Sarah 2026-11-17: underpricing guard for every Mass Add save.
     * For each row, compare the typed price to what the item is worth:
     *   - Discogs (rows with a release id): the sales-based price suggestion
     *     for that row's media grade (Sealed = Mint), capped at 3x the
     *     cheapest copy listed (the suggestion runs high on common titles),
     *     plus the cheapest copy listed right now.
     *   - Our own sales: median of 3+ strict-match sales in 2 years.
     *   - eBay (rows with no Discogs id): median asking price x 0.8.
     * A row is flagged when the price is under 70% of the best of those
     * (and at least $3 under), or under 85% of the cheapest Discogs copy.
     * The page makes staff fix it or type a reason before saving.
     */
    /**
     * $1 per Discogs want when nobody is selling a copy (none listed and
     * 25+ wants). Not for beat-up copies (Good or worse).
     */
    public static function scarcePrice($forSale, $want, $grade = null, $lowest = null)
    {
        // 0-2 copies listed counts as scarce (Sarah 11/17: 1 for sale is just as rare).
        if ($forSale === null || (int) $forSale > 2 || (int) $want < self::SCARCE_MIN_WANTS) {
            return null;
        }
        if ($grade && preg_match('/^(Good|Fair|Poor)\b|\(G\)|\(F\)|\(P\)/i', $grade)) {
            return null;
        }
        $floor = (int) $want * self::SCARCE_PER_WANT;
        // With 1-2 listed, the cheapest copy is the market: floor = that copy,
        // but never above $1/want (2 copies at $99 with 762 wants = $99, not $762).
        if ((int) $forSale > 0) {
            if (!($lowest > 0)) {
                return null;
            }
            $floor = min($floor, (float) $lowest);
        }
        return round($floor, 2);
    }

    /**
     * Discogs numbers for one release (cached 3 days, shared with the price guard):
     * cheapest copy, copies for sale, wants and the per-grade price suggestions.
     * Null when Discogs fails (rate limit etc).
     */
    /**
     * Someone is waiting on Discogs in Mass Add: background Discogs backfills
     * (street dates) pause for the next 90s so staff get the shared ~60/min budget.
     */
    public static function markDiscogsInteractive()
    {
        \Cache::put('discogs-interactive-until', time() + 90, 120);
    }

    public function guardDiscogsData($business_id, $releaseId)
    {
        $key = 'massadd-guard-dg3:' . $releaseId;
        $dg = \Cache::get($key);
        if ($dg !== null) {
            return $dg;
        }
        try {
            $discogs = new \App\Services\DiscogsService($business_id);
            $d = (new \App\Utils\BusinessUtil())->getApiSettings($business_id)['discogs'] ?? [];
            $t = urlencode(trim((string) ($d['token'] ?? '')) ?: trim((string) ($d['user_token'] ?? '')));
            // Lowest/for-sale/wants usually came with the release fetch when the
            // row was added (fetchDiscogsReleaseForMassCreate), so only the
            // price-suggestions call is needed then.
            $low = \Cache::get('massadd-guard-low2:' . $releaseId);
            $st = $low ? ['data' => (object) [
                'lowest_price' => $low['lowest'],
                'num_for_sale' => $low['for_sale'],
                'community' => (object) ['want' => $low['want']],
            ]] : $discogs->callApi('https://api.discogs.com/releases/' . $releaseId . '?curr_abbr=USD&token=' . $t);
            $sg = $discogs->callApi('https://api.discogs.com/marketplace/price_suggestions/' . $releaseId . '?token=' . $t);
            if (!empty($st['error']) || !empty($sg['error'])) {
                return null;
            }
            $grades = [];
            foreach ((array) ($sg['data'] ?? []) as $label => $v) {
                if (is_object($v) && isset($v->value) && $v->value > 0) {
                    $grades[$label] = round((float) $v->value, 2);
                }
            }
            $stData = $st['data'] ?? null;
            $dg = [
                'lowest' => isset($stData->lowest_price) && is_numeric($stData->lowest_price) ? round((float) $stData->lowest_price, 2) : null,
                'for_sale' => isset($stData->num_for_sale) ? (int) $stData->num_for_sale : null,
                'want' => isset($stData->community->want) ? (int) $stData->community->want : null,
                'grades' => $grades,
            ];
            \Cache::put($key, $dg, now()->addDays(3));
            return $dg;
        } catch (\Throwable $e) {
            \Log::warning('mass-add Discogs data ' . $releaseId . ': ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Buy-from-customer grade ("VG+", "Near Mint"…) -> the Mass Add media grade
     * (Discogs wording). Sealed item types / Mint-sealed lines -> 'Sealed'.
     */
    public static function buyGradeToMassAdd($grade, $itemType = null)
    {
        $g = mb_strtolower(trim((string) $grade));
        if (strpos((string) $itemType, 'sealed') !== false || $g === 'sealed') {
            return 'Sealed';
        }
        $map = [
            'poor' => 'Poor (P)', 'fair' => 'Fair (F)', 'good' => 'Good (G)', 'good+' => 'Good Plus (G+)',
            'vg' => 'Very Good (VG)', 'vg+' => 'Very Good Plus (VG+)', 'near mint' => 'Near Mint (NM or M-)',
            'nm' => 'Near Mint (NM or M-)', 'mint' => 'Mint (M)',
        ];
        return $map[$g] ?? null;
    }

    /**
     * Sarah 2026-11-24: rows sent from a buy into Mass Add get a starting selling
     * price from Discogs for THAT copy's grade - Discogs' sales-based suggestion
     * for the grade (what copies in that condition go for), capped at 3x the
     * cheapest copy listed like the price guard. Nobody / 1-2 selling with lots
     * of wants: the scarcity floor. Rows without a release are priced on eBay +
     * the web by the Bulk Entry pricer instead.
     */
    public function massCreateBuyPriceEstimate(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $releaseId = (int) $request->input('release_id');
        if ($releaseId <= 0) {
            return response()->json(['success' => false]);
        }
        $cond = trim((string) $request->input('condition'));
        self::markDiscogsInteractive();
        $dg = $this->guardDiscogsData($business_id, $releaseId);
        if (!$dg) {
            return response()->json(['success' => false, 'msg' => 'Discogs did not answer']);
        }
        $label = $cond === 'Sealed' ? 'Mint (M)' : ($cond !== '' ? $cond : 'Very Good Plus (VG+)');
        $val = $dg['grades'][$label] ?? null;
        // Sarah 2026-12-02: the cheapest copy listed is usually a beat-up one, so the
        // 3x-cheapest cap only applies to VG and below / ungraded. A graded VG+/NM/M
        // copy keeps Discogs' value for its grade up to $100 (see capDiscogsValue).
        $val = self::capDiscogsValue($val, $dg['lowest'] ?? null, $cond);
        $note = $val !== null ? 'Discogs ' . ($cond === 'Sealed' ? 'sealed (Mint)' : $label) . ' ~$' . number_format($val, 2) : null;
        $scarce = self::scarcePrice($dg['for_sale'], $dg['want'] ?? null, $label, $dg['lowest'] ?? null);
        if ($scarce && $scarce > (float) $val) {
            $val = $scarce;
            $note = (int) $dg['for_sale'] . ' for sale on Discogs, ' . number_format((int) $dg['want']) . ' wants';
        }
        if (!($val > 0)) {
            return response()->json(['success' => false, 'msg' => 'No Discogs price for this grade']);
        }
        if ($dg['for_sale'] !== null) {
            $note .= ' · ' . (int) $dg['for_sale'] . ' for sale' . (!empty($dg['lowest']) ? ' from $' . number_format($dg['lowest'], 2) : '');
        }
        return response()->json([
            'success' => true,
            'price' => max(0.99, ceil($val) - 0.01),
            'note' => $note,
        ]);
    }

    public function massCreatePriceGuard(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $items = (array) $request->input('items', []);
        $out = [];
        $ebayBudget = 30; // uncached eBay calls per request
        $ebay = null;
        $discogsFails = 0; // after 2 failed lookups (rate limit), stop calling Discogs this request
        $isAdmin = auth()->check() && $this->productUtil->is_admin(auth()->user());

        foreach (array_slice($items, 0, 300) as $item) {
            $idx = (string) ($item['idx'] ?? '');
            $price = (float) preg_replace('/[^0-9.]/', '', (string) ($item['price'] ?? ''));
            if ($idx === '' || $price <= 0) {
                continue;
            }
            $releaseId = (int) ($item['discogs_release_id'] ?? 0);
            $cond = trim((string) ($item['condition'] ?? ''));
            $hint = strtolower(($item['category'] ?? '') . ' ' . $cond . ' ' . ($item['name'] ?? ''));
            $sealed = strpos($hint, 'seal') !== false;
            $refs = [];

            // Discogs
            $dg = null;
            $unchecked = false;
            if ($releaseId > 0) {
                if ($discogsFails >= 2 && \Cache::get('massadd-guard-dg3:' . $releaseId) === null) {
                    $unchecked = true;
                } else {
                    $dg = $this->guardDiscogsData($business_id, $releaseId);
                    if ($dg === null) {
                        $discogsFails++;
                        $unchecked = true;
                    }
                }
            }
            $discogsOut = null;
            if ($dg) {
                $label = $sealed ? 'Mint (M)' : ($cond !== '' && $cond !== 'Sealed' ? $cond : 'Very Good Plus (VG+)');
                $val = $dg['grades'][$label] ?? null;
                // Graded VG+/NM/M: 3x-cheapest-copy cap only over $100 (see capDiscogsValue).
                $val = self::capDiscogsValue($val, $dg['lowest'] ?? null, $cond);
                $discogsOut = [
                    'release_id' => $releaseId,
                    'grade' => $label,
                    'value' => $val,
                    'lowest' => $dg['lowest'],
                    'for_sale' => $dg['for_sale'],
                    'want' => $dg['want'] ?? null,
                    'scarce' => self::scarcePrice($dg['for_sale'], $dg['want'] ?? null, $label, $dg['lowest'] ?? null),
                ];
            }

            // Our own sales
            $store = null;
            try {
                $store = $this->bulkEntryStorePriceCheck($business_id, $item);
            } catch (\Throwable $e) {
                $store = null;
            }
            if ($store && !empty($store['median'])) {
                // Grade-adjusted (Sarah 2026-12-02): a VG copy is held to VG money.
                $refs['Our sales'] = (float) ($store['grade_median'] ?? $store['median']);
            }
            // 5+ of our own sales = we know what it gets here; Discogs' grade
            // value only counts when our track record is thin.
            $ownTrack = $store && (int) ($store['sales'] ?? 0) >= 5;
            // Sarah 2026-12-02: a VG+ / NM / Mint copy can be worth Discogs money even
            // when the copies we've sold were beat up (Hot Buttered Soul VG+ $50 vs our
            // $10 median). For high grades the Discogs value still counts toward
            // "Too high?", so a well-graded copy isn't talked down to beat-up prices.
            // Any staff-graded copy: "Too high?" also weighs Discogs' full (uncapped)
            // value for that grade, so it only warns when above both (VG copy at $25
            // with Discogs VG $21.45 is fine even if ours went for $8).
            $highRefs = [];
            $gradedLabel = $discogsOut['grade'] ?? null;
            if ($dg && $gradedLabel && self::gradeCode($item['condition'] ?? '') !== '' && !empty($dg['grades'][$gradedLabel])) {
                $highRefs['Discogs ' . $gradedLabel] = (float) $dg['grades'][$gradedLabel];
            }
            if (!empty($discogsOut['value']) && !$ownTrack) {
                $refs['Discogs ' . $discogsOut['grade']] = $discogsOut['value'];
            }
            if (!empty($discogsOut['scarce'])) {
                $refs[(int) $discogsOut['for_sale'] . ' for sale on Discogs, ' . number_format($discogsOut['want']) . ' wants'] = $discogsOut['scarce'];
            }

            // eBay, only when there's no Discogs release to go on
            $ebayOut = null;
            $name = trim((string) ($item['name'] ?? ''));
            if ($releaseId <= 0 && mb_strlen($name) >= 3) {
                $q = trim(($item['artist'] ?? '') . ' ' . $name);
                $catId = (int) ($item['category_id'] ?? 0);
                $key = 'massadd-guard-eb:' . $catId . ':' . md5(strtolower($q));
                $ebayOut = \Cache::get($key);
                if ($ebayOut === null && $ebayBudget > 0) {
                    $ebayBudget--;
                    try {
                        $ebay = $ebay ?: new \App\Services\EbayService($business_id);
                        if ($ebay->isConfigured()) {
                            $cat = $catId ? Category::find($catId) : null;
                            $ebayCat = trim(explode(',', (string) ($cat->ebay_category_ids ?? ''))[0]);
                            $found = $ebay->getProductPrice($q, null, $ebayCat !== '' ? $ebayCat : null);
                            if (!$found && $ebayCat !== '') {
                                $found = $ebay->getProductPrice($q);
                            }
                            $prices = array_values(array_filter(array_map(function ($i) { return (float) ($i['value'] ?? 0); }, (array) $found)));
                            sort($prices);
                            $n = count($prices);
                            $ebayOut = ['n' => $n, 'uri' => 'https://www.ebay.com/sch/i.html?_nkw=' . urlencode($q)];
                            if ($n >= 3) {
                                $ebayOut['median'] = round($n % 2 ? $prices[intdiv($n, 2)] : ($prices[$n / 2 - 1] + $prices[$n / 2]) / 2, 2);
                            }
                            \Cache::put($key, $ebayOut, now()->addDays(7));
                        }
                    } catch (\Throwable $e) {
                        $ebayBudget = 0; // eBay is down or slow: don't make Save wait on it for every row (Sarah 2026-11-22)
                        \Log::warning('mass-add price guard eBay "' . $q . '": ' . $e->getMessage());
                    }
                }
                // 5+ of our own sales beat eBay asking prices too.
                if (!empty($ebayOut['median']) && !$ownTrack) {
                    $refs['eBay asking x0.8'] = round($ebayOut['median'] * 0.8, 2);
                }
            }

            $reasons = [];
            $best = $refs ? max($refs) : 0;
            $bestSrc = $refs ? array_search($best, $refs) : null;
            if ($best > 0 && $price < $best * 0.70 && $best - $price >= 3) {
                $reasons[] = $bestSrc . ' ~$' . number_format($best, 2);
            }
            // Cheapest copy is only a real floor when several are listed and it
            // isn't one overpriced copy (lone $110 listing on a $15 record).
            $lowest = $discogsOut['lowest'] ?? null;
            $lowestReal = $lowest && (int) ($discogsOut['for_sale'] ?? 0) >= 3
                && (empty($discogsOut['value']) || $lowest <= $discogsOut['value'] * 2);
            if ($lowestReal && $price < $lowest * 0.85 && $lowest - $price >= 3) {
                $reasons[] = 'cheapest copy on Discogs is $' . number_format($lowest, 2);
                $best = max($best, $lowest);
            }

            // Way above market: over 2.5x the most generous signal and $15+ over.
            $high = false;
            $highSuggested = null;
            $allHigh = $refs + $highRefs;
            if (!$reasons && $allHigh) {
                $top = max($allHigh);
                if ($top > 0 && $price > $top * 2.5 && $price - $top >= 15) {
                    $high = true;
                    $reasons[] = array_search($top, $allHigh) . ' ~$' . number_format($top, 2);
                    $highSuggested = max(0.99, ceil($top * 1.25) - 0.01);
                }
            }
            $suggested = $high ? $highSuggested : ($reasons ? max(0.99, ceil($best) - 0.01) : null);
            $rowMin = self::massAddMinPrice((string) ($item['category'] ?? ''));
            if ($suggested !== null && $rowMin) {
                $suggested = max($suggested, $rowMin);
            }

            $scarceLow = !empty($discogsOut['scarce']) && $price < $discogsOut['scarce'] * 0.70;
            if ($scarceLow && !$reasons) {
                $reasons[] = (int) $discogsOut['for_sale'] . ' for sale on Discogs, ' . number_format($discogsOut['want']) . ' wants';
                $suggested = max(0.99, ceil($discogsOut['scarce']) - 0.01);
            }
            $out[$idx] = [
                'flag' => !empty($reasons) && !$high,
                // Rare: nudge toward suggested, but anyone can keep theirs with a reason.
                'rare' => $scarceLow && !$high,
                'high' => $high,
                'unchecked' => $unchecked,
                'reasons' => $reasons,
                'suggested' => $suggested,
                'discogs' => $discogsOut,
                'store' => $store ? ['median' => $store['median'], 'sales' => $store['sales']] : null,
                'ebay' => $ebayOut,
            ];
        }

        return response()->json(['success' => true, 'results' => $out]);
    }

    /**
     * Get Product on auto complete
     *
     * @return \Illuminate\Http\Response
     */
    public function massProductGetProducts()
    {
        if (request()->ajax()) {
            $term = request()->term;

            $check_enable_stock = true;
            if (isset(request()->check_enable_stock)) {
                $check_enable_stock = filter_var(request()->check_enable_stock, FILTER_VALIDATE_BOOLEAN);
            }

            $only_variations = false;
            if (isset(request()->only_variations)) {
                $only_variations = filter_var(request()->only_variations, FILTER_VALIDATE_BOOLEAN);
            }

            $term = trim((string) $term);
            if (empty($term) || strlen($term) < 3) {
                return json_encode([]);
            }

            $business_id = request()->session()->get('user.business_id');
            $q = Product::leftJoin(
                'variations',
                'products.id',
                '=',
                'variations.product_id'
            )->leftJoin(
                'categories',
                'products.category_id',
                '=',
                'categories.id'
            )
                ->where(function ($query) use ($term) {
                    // Split search term into words
                    $searchTerms = explode(' ', $term);
                    
                    $query->where(function($q) use ($searchTerms) {
                        foreach($searchTerms as $term) {
                            $q->where('products.name', 'like', '%' . $term . '%');
                        }
                    });
                    $query->orWhere('sku', 'like', '%' . $term .'%');
                    $query->orWhere('sub_sku', 'like', '%' . $term .'%');
                })
                ->active()
                ->where('products.business_id', $business_id)
                ->whereNull('variations.deleted_at')
                ->select(
                    DB::raw('MAX(products.id) as product_id'),
                    DB::raw('MAX(products.name) as name'),
                    DB::raw('MAX(products.type) as type'),
                    DB::raw('MAX(products.category_id) as category_id'),
                    DB::raw('MAX(products.sub_category_id) as sub_category_id'),
                    DB::raw('MAX(products.artist) as artist'),
                    'variations.id as variation_id',
                    'variations.name as variation',
                    'variations.sell_price_inc_tax as price',
                    'variations.dpp_inc_tax',
                    DB::raw('MAX(categories.name) as catname'),
                    'variations.sub_sku as sub_sku'
                )
                ->groupBy('variation_id');

            if ($check_enable_stock) {
                $q->where('enable_stock', 1);
            }
            if (!empty(request()->location_id)) {
                $q->ForLocation(request()->location_id);
            }
            // Keep autocomplete responses fast on large catalogs.
            $products = $q->limit(100)->get();
                
            $products_array = [];
            foreach ($products as $product) {
                $products_array[$product->product_id]['name'] = $product->name;
                $products_array[$product->product_id]['sku'] = $product->sub_sku;
                $products_array[$product->product_id]['type'] = $product->type;
                $products_array[$product->product_id]['price'] = $product->price;
                $products_array[$product->product_id]['catname'] = $product->catname;
                $products_array[$product->product_id]['category_id'] = $product->category_id;
                $products_array[$product->product_id]['sub_category_id'] = $product->sub_category_id;
                $products_array[$product->product_id]['artist'] = $product->artist ?? '';
                $products_array[$product->product_id]['variations'][] = [
                    'variation_id' => $product->variation_id,
                    'variation_name' => $product->variation,
                    'sub_sku' => $product->sub_sku,
                    'price' => $product->price,
                    'dpp_inc_tax' => $product->dpp_inc_tax,
                ];
            }

            $result = [];
            $i = 1;
            $no_of_records = $products->count();

            // Preload opening stock data in one query to avoid N+1 timeouts.
            $openingStockByProductVariation = [];
            $productIds = array_keys($products_array);
            if (!empty($productIds)) {
                $variationIds = [];
                foreach ($products_array as $productData) {
                    foreach ($productData['variations'] as $variationData) {
                        $variationIds[] = $variationData['variation_id'];
                    }
                }
                $variationIds = array_values(array_unique($variationIds));

                if (!empty($variationIds)) {
                    $openingStockRows = DB::table('transactions as t')
                        ->join('purchase_lines as pl', 't.id', '=', 'pl.transaction_id')
                        ->where('t.type', 'opening_stock')
                        ->where('t.business_id', $business_id)
                        ->whereIn('pl.product_id', $productIds)
                        ->whereIn('pl.variation_id', $variationIds)
                        ->select(
                            'pl.product_id',
                            'pl.variation_id',
                            't.location_id',
                            DB::raw('SUM(pl.quantity) as opening_stock_qty')
                        )
                        ->groupBy('pl.product_id', 'pl.variation_id', 't.location_id')
                        ->get();

                    foreach ($openingStockRows as $stockRow) {
                        $openingStockByProductVariation[$stockRow->product_id][$stockRow->variation_id][] = [
                            'id' => (int) $stockRow->location_id,
                            'opening_stock' => (float) $stockRow->opening_stock_qty,
                        ];
                    }
                }
            }
            if (!empty($products_array)) {
                foreach ($products_array as $key => $value) {
                    $product_id = $key;

                    if ($no_of_records > 1 && $value['type'] != 'single' && !$only_variations) {
                        $result[] = [ 'id' => $i,
                            'text' => $value['name'] . ' - ' . $value['sku']. ' - '.$value['price'].' - '. $value['catname'],
                            'variation_id' => 0,
                            'product_id' => $key
                        ];
                    }

                    $name = $value['name'];

                    foreach ($value['variations'] as $variation) {
                        $openingLocations = $openingStockByProductVariation[$product_id][$variation['variation_id']] ?? [];

                        $text = $name;

                        if ($value['type'] == 'variable') {
                            $text = $text . ' (' . $variation['variation_name'] . ')';
                        }

                        $i++;
                        $result[] = [ 'id' => $i,
                            'text' => $text . ' - ' . $variation['sub_sku']. ' - '.($variation['price'] ?? $value['price'] ?? '').' - '. $value['catname'],
                            'product_id' => $key,
                            'variation_id' => $variation['variation_id'],
                            'opening_locations' => $openingLocations,
                            'category_id' => $value['category_id'] ?? null,
                            'sub_category_id' => $value['sub_category_id'] ?? null,
                            'artist' => $value['artist'] ?? '',
                            'sub_sku' => $variation['sub_sku'] ?? '',
                            'sell_price_inc_tax' => $variation['price'] ?? null,
                            'dpp_inc_tax' => $variation['dpp_inc_tax'] ?? null,
                        ];
                    }
                    $i++;
                }
            }
            
            return json_encode($result);
        }
    }


    public function getProductPriceRecommendation(Request $request)
    {
        $query = $request->input('query') ?? '';
        $categoryId = $request->input('category_id') ?? '';
        $gtin = $request->input('gtin') ?? '';
        $rowIndex = $request->input('row_index') ?? '';

        if (empty($query)) {
            return response()->json([
                'error' => true,
                'message' => 'Query is required'
            ], 200);
        }

        $category = Category::find($categoryId);
        if (!empty($categoryId) && empty($category)) {
            return response()->json([
                'error' => true,
                'message' => 'Category not found'
            ], 200);
        }
        
        $ebayCategoryIds = $this->ebayService->getEbayCategoryIds($categoryId);
        $priceRecommendation = $this->ebayService->getPriceRecommendations($query, $gtin, implode(',', $ebayCategoryIds));

        if (!empty($category) && $category->use_discogs_api) {
            $discogsReleases = $this->discogs()->getRelease($query);

            $priceRecommendationDiscogs = $this->discogs()->searchProductPrice($query);
        }

        return response()->json([
            'error' => false,
            'price_recommendation' => $priceRecommendation,
            'discogs_release_nn' => $discogsReleases ?? [],
            'discogs_releases' => $discogsReleases['data'] ?? [],
            'discogs_price_recommendation_sub_categories' => $priceRecommendationDiscogs['sub_categories'] ?? [],
            'discogs_price_recommendation' => $priceRecommendationDiscogs['prices'] ?? [],
            'row_index' => $rowIndex
        ]);
    }

    /**
     * Mass-create helper: fetch a Discogs release by ID and return mapped
     * product fields (name, artist, category_id, sub_category_id, ...) for
     * the bulk-Discogs-IDs entry mode on /products/mass-create.
     *
     * Sarah 2026-05-06 — paste a list of Discogs release IDs, the frontend
     * calls this once per ID, then prepends a row with the returned data.
     */
    public function fetchDiscogsReleaseForMassCreate(Request $request, $releaseId)
    {
        $business_id = $request->session()->get('user.business_id');
        $id = (int) $releaseId;

        if ($id < 1) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid Discogs release id.',
            ]);
        }

        // Sarah 2026-05-06: instantiate DiscogsService with the explicit
        // business_id instead of relying on the injected (request-scoped)
        // instance. The injected one resolves at controller construction
        // time, before the session-business binding is reliable for AJAX
        // calls — leading to a spurious "Discogs API token not configured"
        // even when the token IS set in Business Settings.
        // Cache the release for a day so re-pasting the same ids (or retries
        // after a 429) don't spend Discogs' 60/min budget again.
        $cacheKey = 'massadd-release:' . $id;
        self::markDiscogsInteractive();
        $cachedPayload = \Cache::get($cacheKey);
        if ($cachedPayload) {
            $release = ['data' => $cachedPayload];
        } else {
            $svc = new \App\Services\DiscogsService($business_id);
            $release = $svc->getReleaseById($id);
            if (empty($release['error']) && !empty($release['data']) && is_object($release['data'])) {
                \Cache::put($cacheKey, $release['data'], now()->addDay());
            }
        }
        if (!empty($release['error'])) {
            return response()->json([
                'success' => false,
                'message' => $release['message'] ?? 'Discogs lookup failed.',
            ]);
        }

        $payload = $release['data'] ?? null;
        if (!$payload || !is_object($payload)) {
            return response()->json([
                'success' => false,
                'message' => 'Discogs returned no data for release ' . $id . '.',
            ]);
        }

        try {
            $mapper = new \App\Services\DiscogsReleaseImportMapper();
            $mapped = $mapper->mapFromApiPayload($business_id, $payload, $id);
        } catch (\Throwable $e) {
            \Log::error('mass-create Discogs map error for ' . $id . ': ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Mapper error: ' . $e->getMessage(),
            ]);
        }

        // Local sales history + current stock. Two lenses each (artist-wide vs
        // this title) so the UI can show both signals. Stock comes from the
        // denormalized product_stock_cache table — a stale cache is fine here,
        // it's refreshed periodically by RefreshProductStockCache.
        // Wrapped in try/catch so a slow/broken lookup never blocks row creation.
        $salesHistory = null;
        $stockOnHand  = null;
        try {
            $lookup = new \App\Services\DiscogsSalesLookupService();
            $salesHistory = $lookup->lookupSplit(
                $id,
                $mapped['artist'] ?? null,
                $mapped['title']  ?? null,
                (int) $business_id
            );
            // Detail rows are heavy and not used by the UI badge — drop them.
            foreach (['by_artist', 'by_title'] as $k) {
                if (is_array($salesHistory[$k] ?? null)) {
                    unset($salesHistory[$k]['rows']);
                }
            }
            $stockOnHand = $lookup->stockSplit(
                $id,
                $mapped['artist'] ?? null,
                $mapped['title']  ?? null,
                (int) $business_id
            );
        } catch (\Throwable $e) {
            \Log::warning('mass-create sales-history lookup failed for ' . $id . ': ' . $e->getMessage());
        }

        // Surface marketplace stats from the Discogs payload so the bulk-add
        // row can show Have/Want/lowest price alongside the sales history.
        if (isset($payload->lowest_price) || isset($payload->num_for_sale)) {
            \Cache::put('massadd-guard-low2:' . $id, [
                'lowest' => isset($payload->lowest_price) ? round((float) $payload->lowest_price, 2) : null,
                'for_sale' => isset($payload->num_for_sale) ? (int) $payload->num_for_sale : null,
                'want' => isset($payload->community->want) ? (int) $payload->community->want : null,
            ], now()->addDays(3));
        }
        $stats = [
            'have'         => $payload->community->have   ?? null,
            'want'         => $payload->community->want   ?? null,
            'lowest_price' => $payload->lowest_price      ?? null,
            'num_for_sale' => $payload->num_for_sale      ?? null,
        ];

        return response()->json([
            'success' => true,
            'cached' => (bool) $cachedPayload,
            'data' => [
                'name' => $mapped['name'] ?? null,
                'title' => $mapped['title'] ?? null,
                'artist' => $mapped['artist'] ?? null,
                'category_id' => $mapped['category_id'] ?? null,
                'sub_category_id' => $mapped['sub_category_id'] ?? null,
                'sku' => $mapped['sku'] ?? null,
                'product_description' => $mapped['product_description'] ?? null,
                'image_url' => $mapped['image_url'] ?? null,
                'discogs_release_id' => $mapped['discogs_release_id'] ?? $id,
                'warnings' => $mapped['warnings'] ?? [],
                'sales_history' => $salesHistory,
                'stock_on_hand' => $stockOnHand,
                'marketplace_stats' => $stats,
            ],
        ]);
    }

    /**
     * Mass-create helper: resolve a typed artist name to a category/subcategory
     * using the store's curated Artist→Bin list. Lets the Mass Add form
     * auto-fill the category when an operator types a known artist — same sheet
     * that overrides Discogs genres in the bulk-IDs flow.
     */
    public function resolveArtistCategoryForMassCreate(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $artist = trim((string) $request->input('artist', ''));
        if ($artist === '') {
            return response()->json(['success' => true, 'matched' => false]);
        }

        $mapper = new \App\Services\DiscogsReleaseImportMapper();
        $resolved = $mapper->resolveCategoryForArtist((int) $business_id, $artist);

        return response()->json([
            'success' => true,
            'matched' => $resolved['matched'],
            'bin' => $resolved['bin'],
            'category_id' => $resolved['category_id'],
            'sub_category_id' => $resolved['sub_category_id'],
        ]);
    }

    public function getDiscogsPrices(Request $request)
    {
        $releaseId = $request->input('release_id');
        $discogsPrices = $this->discogs()->getPriceSuggesions($releaseId);

        if($discogsPrices['error']) {
            return response()->json([
                'success' => false,
                'message' => $discogsPrices['message']
            ]);
        }

        $prices = [];
        foreach ($discogsPrices['data'] as $key => $price) {
            $prices[] = [
                'condition' => $key,
                'value' => number_format($price->value, 2),
                'currency' => $price->currency,
            ];
        }

        return response()->json([
            'success' => true,
            'prices' => $prices
        ]); 
    }

    public function searchDiscogsProductPrice(Request $request)
    {
        $query = $request->input('query');
        $discogsPrices = $this->discogs()->searchProductPrice($query);


        $discogsReleases = $this->discogs()->getRelease($query);
        dd($discogsPrices ?? [], $discogsReleases, 'testing');
        
    }

    public function searchDiscogsProductPrice2(Request $request)
    {
        $query = $request->input('query');
        $releases = $this->discogs()->getRelease($query);
        dd($releases);
    }

    /**
     * Bulk update categories for multiple products
     */
    public function bulkUpdateCategories(Request $request)
    {
        if (!auth()->user()->can('product.update')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');
            $product_ids = $request->input('product_ids', []);
            $category_id = $request->input('category_id');
            $sub_category_id = $request->input('sub_category_id');

            // Validate product_ids
            if (empty($product_ids) || !is_array($product_ids)) {
                return response()->json([
                    'success' => false,
                    'msg' => 'No products selected.'
                ]);
            }
            
            // Filter out any invalid IDs and convert to integers
            $product_ids = array_filter(array_map('intval', $product_ids), function($id) {
                return $id > 0;
            });
            
            if (empty($product_ids)) {
                return response()->json([
                    'success' => false,
                    'msg' => 'No valid product IDs provided.'
                ]);
            }

            // Validate category_id
            if (empty($category_id)) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Please select a category.'
                ]);
            }
            
            // Convert to integer
            $category_id = (int)$category_id;
            
            // Validate sub_category_id if provided
            if (!empty($sub_category_id)) {
                $sub_category_id = (int)$sub_category_id;
            } else {
                $sub_category_id = null;
            }

            // Verify products belong to the business
            $products = Product::where('business_id', $business_id)
                ->whereIn('id', $product_ids)
                ->get();

            if ($products->count() === 0) {
                return response()->json([
                    'success' => false,
                    'msg' => 'No valid products found.'
                ]);
            }

            // Prepare update data
            $updateData = [
                'category_id' => $category_id
            ];
            
            // Only update sub_category_id if provided and not empty
            if (!empty($sub_category_id)) {
                $updateData['sub_category_id'] = $sub_category_id;
            } else {
                $updateData['sub_category_id'] = null;
            }
            
            // Update categories
            $updated = Product::where('business_id', $business_id)
                ->whereIn('id', $product_ids)
                ->update($updateData);

            $this->logProductEdited($products->pluck('id')->toArray());

            return response()->json([
                'success' => true,
                'msg' => "Successfully updated {$updated} product(s)."
            ]);

        } catch (\Exception $e) {
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            return response()->json([
                'success' => false,
                'msg' => 'An error occurred while updating products.'
            ]);
        }
    }

    /**
     * Show bulk category update page
     */
    public function bulkCategoryUpdatePage(Request $request)
    {
        if (!auth()->user()->can('product.update')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $request->session()->get('user.business_id');
        $categories = Category::forDropdown($business_id, 'product');
        
        // Get product IDs from query string if provided
        $product_ids = $request->input('product_ids', []);
        if (is_string($product_ids)) {
            $product_ids = explode(',', $product_ids);
        }
        $product_ids = array_filter(array_map('intval', $product_ids), function($id) {
            return $id > 0;
        });

        return view('product.bulk-category-update')->with(compact('categories', 'product_ids'));
    }

    /**
     * Export uncategorized products to CSV
     */
    public function exportUncategorized()
    {
        if (!auth()->user()->can('product.view')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $business_id = request()->session()->get('user.business_id');
            
            $products = Product::where('business_id', $business_id)
                ->whereNull('category_id')
                ->select('id', 'name', 'sku', 'artist', 'format', 'bin_position')
                ->orderBy('name')
                ->get();

            $filename = 'uncategorized_products_' . date('Y-m-d_His') . '.csv';
            $headers = [
                'Content-Type' => 'text/csv',
                'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            ];

            $callback = function() use ($products) {
                $file = fopen('php://output', 'w');
                
                // Headers
                fputcsv($file, ['ID', 'Product Name', 'SKU', 'Artist', 'Format', 'Bin Position', 'Category', 'Subcategory']);
                
                // Data
                foreach ($products as $product) {
                    fputcsv($file, [
                        $product->id,
                        $product->name,
                        $product->sku,
                        $product->artist ?? '',
                        $product->format ?? '',
                        $product->bin_position ?? '',
                        '', // Category - to be filled
                        ''  // Subcategory - to be filled
                    ]);
                }
                
                fclose($file);
            };

            return response()->stream($callback, 200, $headers);

        } catch (\Exception $e) {
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to export uncategorized products.');
        }
    }

    /**
     * Show the import sold items form
     */
    public function importSoldItems()
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        
        // Get statistics about sold items
        $total_sold_items = TransactionSellLine::join('transactions', 'transaction_sell_lines.transaction_id', '=', 'transactions.id')
            ->where('transactions.business_id', $business_id)
            ->where('transactions.status', 'final')
            ->whereNull('transaction_sell_lines.parent_sell_line_id')
            ->count();

        $items_with_products = TransactionSellLine::join('transactions', 'transaction_sell_lines.transaction_id', '=', 'transactions.id')
            ->where('transactions.business_id', $business_id)
            ->where('transactions.status', 'final')
            ->whereNotNull('transaction_sell_lines.product_id')
            ->whereNull('transaction_sell_lines.parent_sell_line_id')
            ->distinct('transaction_sell_lines.product_id')
            ->count('transaction_sell_lines.product_id');

        $unique_products_count = Product::where('business_id', $business_id)->count();

        return view('product.import_sold_items', compact('total_sold_items', 'items_with_products', 'unique_products_count'));
    }

    /**
     * Process import of sold items as products
     */
    public function processImportSoldItems(Request $request)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $notAllowed = $this->productUtil->notAllowedInDemo();
            if (!empty($notAllowed)) {
                return $notAllowed;
            }

            // Set maximum execution time for large imports
            ini_set('max_execution_time', 0);
            ini_set('memory_limit', '512M');

            $business_id = $request->session()->get('user.business_id');
            $user_id = $request->session()->get('user.id');

            // Get filter options
            $limit = $request->input('limit', 50000); // Default to 50,000
            $min_sales_count = $request->input('min_sales_count', 1); // Only products sold at least X times
            $create_duplicates = $request->input('create_duplicates', false); // Whether to create products even if they exist

            DB::beginTransaction();

            // Get default category/subcategory (use first available if none specified)
            $default_category = Category::where('business_id', $business_id)
                ->where('parent_id', 0)
                ->first();
            
            $default_sub_category = Category::where('business_id', $business_id)
                ->where('parent_id', '!=', 0)
                ->first();

            if (!$default_category || !$default_sub_category) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Please create at least one category and sub-category before importing products.'
                ]);
            }

            // Extract unique products from transaction_sell_lines that have been sold
            // This extracts products that exist in the products table and creates new entries
            // for autocomplete suggestions (useful for ensuring they appear in purchase autocomplete)
            $sold_items_query = TransactionSellLine::join('transactions', 'transaction_sell_lines.transaction_id', '=', 'transactions.id')
                ->join('products', 'transaction_sell_lines.product_id', '=', 'products.id')
                ->where('transactions.business_id', $business_id)
                ->where('transactions.status', 'final')
                ->whereNotNull('transaction_sell_lines.product_id')
                ->whereNull('transaction_sell_lines.parent_sell_line_id')
                ->where('products.business_id', $business_id)
                ->select(
                    'products.id as original_product_id',
                    'products.name',
                    'products.sku',
                    'products.artist',
                    'products.category_id',
                    'products.sub_category_id',
                    'products.unit_id',
                    'products.format',
                    'products.bin_position',
                    DB::raw('COUNT(DISTINCT transaction_sell_lines.transaction_id) as sale_count'),
                    DB::raw('AVG(transaction_sell_lines.unit_price) as avg_price'),
                    DB::raw('MAX(transactions.transaction_date) as last_sale_date')
                )
                ->groupBy('products.id', 'products.name', 'products.sku', 'products.artist', 
                         'products.category_id', 'products.sub_category_id', 'products.unit_id',
                         'products.format', 'products.bin_position')
                ->havingRaw('COUNT(DISTINCT transaction_sell_lines.transaction_id) >= ?', [$min_sales_count])
                ->orderBy('sale_count', 'desc')
                ->limit($limit);

            $sold_items = $sold_items_query->get();

            $stats = [
                'total_found' => $sold_items->count(),
                'created' => 0,
                'skipped' => 0,
                'errors' => 0,
                'errors_list' => []
            ];

            // Default unit if product doesn't have one
            $default_unit = Unit::where('business_id', $business_id)->first();
            if (!$default_unit) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Please create at least one unit before importing products.'
                ]);
            }

            // Process in batches for better performance
            $batch_size = 500;
            $processed = 0;

            foreach ($sold_items->chunk($batch_size) as $batch) {
                foreach ($batch as $item) {
                    try {
                        // Check if product already exists (unless create_duplicates is true)
                        if (!$create_duplicates) {
                            $query = Product::where('business_id', $business_id)
                                ->where('name', $item->name);
                            
                            // Match by SKU if available, otherwise match by artist
                            if (!empty($item->sku) && trim($item->sku) != ' ') {
                                $query->where('sku', $item->sku);
                            } elseif (!empty($item->artist)) {
                                $query->where('artist', $item->artist);
                            }
                            
                            $existing_product = $query->first();

                            if ($existing_product) {
                                $stats['skipped']++;
                                continue;
                            }
                        }

                        // Create new product
                        $product_data = [
                            'business_id' => $business_id,
                            'name' => $item->name,
                            'sku' => !empty($item->sku) ? $item->sku : ' ',
                            'artist' => $item->artist ?? null,
                            'category_id' => $item->category_id ?? $default_category->id,
                            'sub_category_id' => $item->sub_category_id ?? $default_sub_category->id,
                            'unit_id' => $item->unit_id ?? $default_unit->id,
                            'type' => 'single',
                            'enable_stock' => 0, // Disable stock tracking for imported sold items
                            'not_for_selling' => 0,
                            'tax' => 1, // Default tax
                            'tax_type' => 'exclusive',
                            'created_by' => $user_id,
                            'format' => $item->format ?? null,
                            'bin_position' => $item->bin_position ?? null,
                        ];

                        $product = Product::create($product_data);

                        // Generate SKU if empty
                        if (empty(trim($product->sku)) || $product->sku == ' ') {
                            $sku = $this->productUtil->generateProductSku($product->id);
                            $product->sku = $sku;
                            $product->save();
                        }

                        // Create default variation
                        $this->productUtil->createSingleProductVariation(
                            $product->id, 
                            $product->sku, 
                            $item->avg_price ?? 0, // Purchase price
                            $item->avg_price ?? 0, // Purchase price inc tax
                            0, // Profit percent
                            $item->avg_price ?? 0, // Selling price
                            $item->avg_price ?? 0  // Selling price inc tax
                        );

                        $stats['created']++;
                        $processed++;

                    } catch (\Exception $e) {
                        $stats['errors']++;
                        $stats['errors_list'][] = "Error processing '{$item->name}': " . $e->getMessage();
                        \Log::error("Import Sold Items Error: " . $e->getMessage());
                    }
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'msg' => "Import completed successfully! Created: {$stats['created']}, Skipped: {$stats['skipped']}, Errors: {$stats['errors']}",
                'stats' => $stats
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            \Log::emergency("File:" . $e->getFile(). "Line:" . $e->getLine(). "Message:" . $e->getMessage());

            return response()->json([
                'success' => false,
                'msg' => 'Import failed: ' . $e->getMessage()
            ]);
        }
    }

    /**
     * Process import of sold items from uploaded CSV/Excel file
     */
    public function processImportSoldItemsFromFile(Request $request)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }

        try {
            $notAllowed = $this->productUtil->notAllowedInDemo();
            if (!empty($notAllowed)) {
                return $notAllowed;
            }

            // Validate file
            $request->validate([
                'import_file' => 'required|file|mimes:csv,xlsx,xls|max:51200', // 50MB max
            ]);

            // Set maximum execution time for large imports
            ini_set('max_execution_time', 0);
            ini_set('memory_limit', '512M');

            $business_id = $request->session()->get('user.business_id');
            $user_id = $request->session()->get('user.id');

            $min_sales_count = $request->input('file_min_sales_count', 1);
            $create_duplicates = $request->input('file_create_duplicates', false);

            $file = $request->file('import_file');
            $extension = $file->getClientOriginalExtension();

            DB::beginTransaction();

            // Get defaults
            $default_category = Category::where('business_id', $business_id)
                ->where('parent_id', 0)
                ->first();
            
            $default_sub_category = Category::where('business_id', $business_id)
                ->where('parent_id', '!=', 0)
                ->first();

            if (!$default_category || !$default_sub_category) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Please create at least one category and sub-category before importing products.'
                ]);
            }

            $default_unit = Unit::where('business_id', $business_id)->first();
            if (!$default_unit) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Please create at least one unit before importing products.'
                ]);
            }

            // Parse file
            $data = [];
            if ($extension == 'csv') {
                $data = $this->parseCsvFile($file);
            } else {
                $data = Excel::toArray([], $file);
                $data = $data[0] ?? []; // Get first sheet
            }

            if (empty($data) || count($data) < 2) {
                return response()->json([
                    'success' => false,
                    'msg' => 'File is empty or invalid. Please check the file format.'
                ]);
            }

            // Get header row
            $headers = array_map('strtolower', array_map('trim', $data[0]));
            $name_col = $this->findColumnIndex($headers, ['name', 'product name', 'title']);
            $sku_col = $this->findColumnIndex($headers, ['sku', 'sub_sku', 'product sku']);
            $artist_col = $this->findColumnIndex($headers, ['artist', 'artist name']);
            $category_col = $this->findColumnIndex($headers, ['category', 'cat']);
            $price_col = $this->findColumnIndex($headers, ['price', 'selling price', 'unit price']);

            if ($name_col === false) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Could not find "Name" column in file. Please ensure your file has a "Name" column.'
                ]);
            }

            $stats = [
                'total_found' => count($data) - 1, // Exclude header
                'created' => 0,
                'skipped' => 0,
                'errors' => 0,
                'errors_list' => []
            ];

            // Process rows (skip header)
            $batch_size = 500;
            $processed = 0;

            foreach (array_chunk(array_slice($data, 1), $batch_size) as $batch) {
                foreach ($batch as $row) {
                    try {
                        $name = trim($row[$name_col] ?? '');
                        if (empty($name)) {
                            $stats['skipped']++;
                            continue;
                        }

                        $sku = isset($sku_col) && isset($row[$sku_col]) ? trim($row[$sku_col]) : '';
                        $artist = isset($artist_col) && isset($row[$artist_col]) ? trim($row[$artist_col]) : '';
                        $price = isset($price_col) && isset($row[$price_col]) ? $this->transactionUtil->num_uf($row[$price_col]) : 0;

                        // Check for duplicates
                        if (!$create_duplicates) {
                            $query = Product::where('business_id', $business_id)
                                ->where('name', $name);
                            
                            if (!empty($sku)) {
                                $query->where('sku', $sku);
                            } elseif (!empty($artist)) {
                                $query->where('artist', $artist);
                            }
                            
                            $existing = $query->first();
                            if ($existing) {
                                $stats['skipped']++;
                                continue;
                            }
                        }

                        // Create product
                        $product_data = [
                            'business_id' => $business_id,
                            'name' => $name,
                            'sku' => !empty($sku) ? $sku : ' ',
                            'artist' => $artist ?: null,
                            'category_id' => $default_category->id,
                            'sub_category_id' => $default_sub_category->id,
                            'unit_id' => $default_unit->id,
                            'type' => 'single',
                            'enable_stock' => 0,
                            'not_for_selling' => 0,
                            'tax' => 1,
                            'tax_type' => 'exclusive',
                            'created_by' => $user_id,
                        ];

                        $product = Product::create($product_data);

                        // Generate SKU if empty
                        if (empty(trim($product->sku)) || $product->sku == ' ') {
                            $sku = $this->productUtil->generateProductSku($product->id);
                            $product->sku = $sku;
                            $product->save();
                        }

                        // Create variation with price
                        $this->productUtil->createSingleProductVariation(
                            $product->id,
                            $product->sku,
                            $price,
                            $price,
                            0,
                            $price,
                            $price
                        );

                        $stats['created']++;
                        $processed++;

                    } catch (\Exception $e) {
                        $stats['errors']++;
                        $stats['errors_list'][] = "Row " . ($processed + 1) . ": " . $e->getMessage();
                        \Log::error("Import File Error: " . $e->getMessage());
                    }
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'msg' => "Import completed successfully. Created {$stats['created']} products, skipped {$stats['skipped']} duplicates.",
                'stats' => $stats
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error("Import File Error: " . $e->getMessage());
            return response()->json([
                'success' => false,
                'msg' => 'Import error: ' . $e->getMessage()
            ]);
        }
    }

    /**
     * Parse CSV file
     */
    private function parseCsvFile($file)
    {
        $data = [];
        $handle = fopen($file->getRealPath(), 'r');
        
        if ($handle !== false) {
            while (($row = fgetcsv($handle, 1000, ',')) !== false) {
                $data[] = $row;
            }
            fclose($handle);
        }
        
        return $data;
    }

    /**
     * Find column index by possible names
     */
    private function findColumnIndex($headers, $possible_names)
    {
        foreach ($possible_names as $name) {
            $index = array_search($name, $headers);
            if ($index !== false) {
                return $index;
            }
        }
        return false;
    }

    /**
     * List a single product to Discogs
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function listToDiscogs($id)
    {
        // Background Discogs jobs (street dates, kallax status, sales/listing
        // syncs) share our ~60/min Discogs budget; tell them to step aside for
        // 3 min so the person listing isn't stuck on 429s (Sarah 2026-12-16).
        \Cache::put('discogs-interactive-until', time() + 180, 240);
        if (!$this->discogs()->isConfigured()) {
            return response()->json([
                'success' => false,
                'msg' => 'Discogs API token not configured. Please configure in Business Settings > Integrations.'
            ]);
        }

        try {
            $product = Product::findOrFail($id);

            // Anything the popup sent back (release ID, grades, location) is
            // saved onto the product first, then we check what's still missing.
            $req = request();
            if ($req->filled('discogs_release_id')) {
                $raw = trim((string) $req->input('discogs_release_id'));
                if (preg_match('~/release/(\d+)~', $raw, $m) || preg_match('~^\[?r?(\d+)\]?$~i', $raw, $m)) {
                    $product->discogs_release_id = (int) $m[1];
                }
            }
            foreach (['condition' => 'condition', 'sleeve_condition' => 'sleeve_condition', 'location' => 'listing_location'] as $in => $col) {
                if ($req->filled($in)) {
                    $product->{$col} = mb_substr(trim((string) $req->input($in)), 0, $col === 'listing_location' ? 255 : 40);
                }
            }
            if ($product->isDirty()) {
                $product->save();
            }

            // Use the product's own grade (stored in Discogs wording by mass
            // add). "Sealed" isn't a Discogs grade: list it as Mint + a note.
            $releaseId = $product->discogs_release_id ?? null;
            $media = trim((string) ($product->condition ?? ''));
            $sleeve = trim((string) ($product->sleeve_condition ?? ''));
            $location = trim((string) ($product->listing_location ?? '')) ?: trim((string) ($product->bin_position ?? ''));
            $catNames = strtolower(($product->category->name ?? '') . ' ' . ($product->sub_category->name ?? ''));
            $isSealed = $media === 'Sealed' || ($media === '' && strpos($catNames, 'sealed') !== false);

            // Which store's copy goes to Discogs (Sarah 2026-12-02): the copy is
            // moved out of that store into the Discogs Warehouse location, so
            // the stock column shows where every copy is. Staff pick the store
            // and type where the copy will sit; both are asked every time.
            $businessId = (int) $product->business_id;
            $variation = $product->variations()->first();
            $discogsLoc = BusinessLocation::where('business_id', $businessId)
                ->where('name', 'like', '%Discogs%')->orderBy('id')->first();
            $stores = [];
            if ($discogsLoc && $variation && $product->enable_stock) {
                $stores = DB::table('variation_location_details as vld')
                    ->join('business_locations as bl', 'bl.id', '=', 'vld.location_id')
                    ->where('vld.variation_id', $variation->id)
                    ->where('vld.location_id', '!=', $discogsLoc->id)
                    ->where('vld.qty_available', '>=', 1)
                    ->orderBy('bl.name')
                    ->select('bl.id', 'bl.name', 'vld.qty_available as qty')
                    ->get()
                    ->map(function ($r) { return ['id' => (int) $r->id, 'name' => $r->name, 'qty' => (float) $r->qty]; })
                    ->all();
            }
            $fromLocId = (int) $req->input('from_location_id', 0);
            $fromStore = null;
            foreach ($stores as $st) {
                if ($st['id'] === $fromLocId) { $fromStore = $st; }
            }

            // Default Discogs listing notes (buyers see these); the popup shows
            // them in a Notes box staff can edit (Sarah 2026-12-02).
            $defaultComments = trim((string) ($product->product_description ?? ''));
            if ($isSealed) {
                $defaultComments = trim('Sealed. ' . $defaultComments);
            }

            $missing = [];
            if (empty($releaseId)) $missing[] = 'discogs_release_id';
            if ($media === '' && !$isSealed) $missing[] = 'condition';
            if ($location === '') $missing[] = 'location';
            if (!empty($stores) && !$fromStore) $missing[] = 'store';
            // Always show the popup once before listing (Sarah 2026-12-03): a
            // wrong pressing saved on the product used to list silently with no
            // chance to change the release ID. The popup sends confirmed=1.
            if (!empty($missing) || empty($req->input('confirmed'))) {
                return response()->json([
                    'success' => false,
                    'needs_input' => true,
                    'missing' => $missing,
                    'product' => [
                        'name' => $product->name,
                        'sku' => $product->sku,
                        'discogs_release_id' => $releaseId,
                        'condition' => $media,
                        'sleeve_condition' => $sleeve,
                        'location' => $location,
                        'comments' => $defaultComments,
                        // Now -> after box in the popup (Jon 12/15): where the copy is today.
                        'bin' => trim((string) ($product->bin_position ?? '')),
                        'kallax' => trim((string) ($product->listing_location ?? '')),
                    ],
                    'stores' => $stores,
                    'discogs_location' => $discogsLoc->name ?? null,
                    // Copies already in Discogs Warehouse + live ERP listings: listing the same record again makes 2 copies.
                    'discogs_qty' => ($discogsLoc && $variation) ? (float) DB::table('variation_location_details')->where('variation_id', $variation->id)->where('location_id', $discogsLoc->id)->sum('qty_available') : 0,
                    'live_listings' => \Schema::hasTable('discogs_erp_listings') ? (int) DB::table('discogs_erp_listings')->where('product_id', $product->id)->where('status', 'live')->count() : 0,
                    'msg' => 'Missing ' . implode(', ', str_replace(['discogs_release_id', 'condition', 'store'], ['Discogs release ID', 'media grade', 'which store'], $missing)) . ' — fill it in and list again.'
                ]);
            }

            // Price lives on the variation, not the product row.
            $price = $variation->sell_price_inc_tax ?? $variation->default_sell_price ?? 0;

            $media = $isSealed ? 'Mint (M)' : $media;
            if ($sleeve === '' || $sleeve === 'Sealed') {
                $sleeve = $isSealed ? 'Mint (M)' : 'Not Graded';
            }
            // Notes typed in the popup win, even if cleared to empty.
            $comments = $req->has('notes')
                ? mb_substr(trim((string) $req->input('notes')), 0, 2000)
                : $defaultComments;

            $productData = [
                'release_id' => (int) $releaseId,
                'price' => (float) $price,
                'status' => 'For Sale',
                'condition' => $media,
                'sleeve_condition' => $sleeve,
                'comments' => $comments,
                'allow_offers' => true,
                'external_id' => $product->sku,
                'location' => $location
            ];

            // Discogs has no quantity on a listing: one listing = one copy. So a
            // qty of N creates N listings (Sarah 2026-12-02), capped at what the
            // picked store has, and moves that many copies to Discogs Warehouse.
            $qty = max(1, (int) $req->input('qty', 1));
            $qty = $fromStore ? min($qty, (int) floor($fromStore['qty'])) : 1;
            $qty = min($qty, 20);
            $listingIds = [];
            $failMsg = null;
            for ($i = 0; $i < $qty; $i++) {
                $result = $this->discogs()->createListing($productData);
                if (empty($result['success'])) {
                    $failMsg = $result['msg'] ?? 'Failed to list product to Discogs';
                    break;
                }
                $listingIds[] = $result['listing_id'] ?? null;
            }
            $listed = count($listingIds);

            if ($listed > 0) {
                // Persist listing info only if the optional tracking columns were
                // migrated on this DB — the products listing_status migration may
                // not have been run, and a missing column would otherwise turn a
                // successful Discogs listing into a confusing "Unknown column" error.
                $lastId = end($listingIds) ?: null;
                if (\Schema::hasColumn('products', 'discogs_listing_id')) {
                    $product->discogs_listing_id = $lastId;
                }
                if (\Schema::hasColumn('products', 'listing_status')) {
                    $product->listing_status = $lastId ? 'listed' : 'error';
                }
                $product->save();

                // Move the picked store's copies into Discogs Warehouse as a real
                // stock transfer (shows in Stock History / Stock Transfers).
                $msg = $listed === 1 ? 'Listed on Discogs.' : 'Listed ' . $listed . ' copies on Discogs.';
                if ($failMsg) {
                    $msg .= ' Stopped after ' . $listed . ' of ' . $qty . ': ' . $failMsg;
                }
                if ($fromStore && $discogsLoc && $variation) {
                    $copies = $listed === 1 ? '1 copy' : $listed . ' copies';
                    try {
                        $user = auth()->user();
                        $ids = array_filter($listingIds);
                        $note = 'Listed on Discogs' . ($ids ? ' (listing ' . implode(', ', $ids) . ')' : '')
                            . ' — location: ' . $location . ' — by ' . trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
                        DB::transaction(function () use ($businessId, $fromStore, $discogsLoc, $product, $variation, $note, $user, $listed) {
                            app(\App\Http\Controllers\BinMoveController::class)->transfer(
                                $businessId, $fromStore['id'], (int) $discogsLoc->id,
                                [['product_id' => $product->id, 'variation_id' => $variation->id, 'qty' => $listed,
                                  'price' => (float) ($variation->default_purchase_price ?? 0)]],
                                $note, (int) $user->id
                            );
                        });
                        $msg .= ' ' . $copies . ' moved from ' . $fromStore['name'] . ' to ' . $discogsLoc->name . ' (location: ' . $location . ').';
                        // Link each listing to this product: a Discogs sale takes the
                        // copy out of ERP stock, and selling out here takes the
                        // listing off Discogs (Sarah 2026-12-03).
                        try {
                            \App\Services\DiscogsErpListings::record($businessId, $product->id, $variation->id, (int) $discogsLoc->id, $listingIds);
                        } catch (\Throwable $e) {
                            \Log::error('Discogs listing link save failed for product ' . $product->id . ': ' . $e->getMessage());
                        }
                    } catch (\Throwable $e) {
                        \Log::error('Discogs list stock move failed for product ' . $product->id . ': ' . $e->getMessage());
                        $msg .= ' But moving ' . $copies . ' out of ' . $fromStore['name'] . ' failed — do a stock transfer to ' . $discogsLoc->name . ' by hand.';
                    }
                }

                return response()->json([
                    'success' => true,
                    'msg' => $msg,
                    'listing_id' => $lastId,
                    'listing_ids' => $listingIds,
                ]);
            } else {
                if (\Schema::hasColumn('products', 'listing_status')) {
                    $product->listing_status = 'error';
                    $product->save();
                }

                // Discogs 429 = our shared account's ~60/min budget is used up by
                // other ERP syncs. Tell the page so it waits a minute and retries
                // by itself instead of showing the raw error (Sarah 2026-12-16).
                $busy = $failMsg && (strpos($failMsg, '429') !== false || stripos($failMsg, 'too quickly') !== false);
                return response()->json([
                    'success' => false,
                    'rate_limited' => $busy,
                    'msg' => $busy ? 'Discogs is busy (too many requests this minute).' : ($failMsg ?? 'Failed to list product to Discogs')
                ]);
            }
        } catch (\Exception $e) {
            \Log::error('Discogs Listing Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'msg' => 'Error: ' . $e->getMessage()
            ]);
        }
    }

    /**
     * Where the "already on Discogs" release-id set is cached. Stored as a flat
     * JSON file (no migration) so the products list can flag listed items
     * without an API call per row.
     */
    private function discogsListedPath()
    {
        return storage_path('app/discogs-listed-releases.json');
    }

    /**
     * Read the cached set of Discogs release ids currently listed "For Sale".
     * Returns an array keyed by release id for O(1) lookups; empty on any error.
     */
    public static function getDiscogsListedReleaseSet()
    {
        static $set = null;
        if ($set !== null) {
            return $set;
        }
        $set = [];
        $path = storage_path('app/discogs-listed-releases.json');
        if (is_file($path)) {
            $data = json_decode((string) file_get_contents($path), true);
            if (!empty($data['release_ids']) && is_array($data['release_ids'])) {
                foreach ($data['release_ids'] as $rid) {
                    $rid = (int) $rid;
                    if ($rid > 0) {
                        $set[$rid] = true;
                    }
                }
            }
        }
        return $set;
    }

    /**
     * Sync the seller's live Discogs "For Sale" inventory into a local release-id
     * cache so the products list can show which items are already on Discogs and
     * avoid offering to list (and duplicate) them.
     *
     * Paged + resumable: each call fetches a budgeted number of pages and stores
     * progress, so a large inventory is covered across several clicks rather than
     * risking a request timeout. Returns done=true once all pages are fetched.
     */
    public function syncDiscogsListings(Request $request)
    {
        if (!$this->discogs()->isConfigured()) {
            return response()->json(['ok' => false, 'msg' => 'Discogs API token not configured. Add it in Business Settings > Integrations.']);
        }

        $path = $this->discogsListedPath();
        $state = [];
        if (is_file($path)) {
            $state = json_decode((string) file_get_contents($path), true) ?: [];
        }

        $username = trim((string) $request->input('username', ''));
        $restart  = filter_var($request->input('restart', false), FILTER_VALIDATE_BOOLEAN);
        if ($username === '') {
            $username = trim((string) ($state['username'] ?? ''));
        }
        if ($username === '') {
            return response()->json(['ok' => false, 'msg' => 'Discogs seller username is required.']);
        }

        // Reset progress when starting fresh or switching seller accounts.
        if ($restart || ($state['username'] ?? null) !== $username || empty($state['in_progress'])) {
            $state = [
                'username'    => $username,
                'release_ids' => [],
                'last_page'   => 0,
                'total_pages' => 1,
                'in_progress' => true,
                'started_at'  => now()->toDateTimeString(),
            ];
        }

        $releaseSet = [];
        foreach (($state['release_ids'] ?? []) as $rid) {
            $releaseSet[(int) $rid] = true;
        }

        $start = microtime(true);
        $pagesThisCall = 0;
        $page = (int) $state['last_page'];
        $totalPages = (int) ($state['total_pages'] ?? 1);

        do {
            $page++;
            $resp = $this->discogs()->fetchInventoryPage($username, $page, 100, 'For Sale');

            if (!empty($resp['error'])) {
                // Persist what we have and report the error (e.g. bad username, 429).
                $this->persistDiscogsState($path, $state, $releaseSet, $page - 1, $totalPages, true);
                return response()->json([
                    'ok'          => false,
                    'msg'         => $resp['error'],
                    'retry'       => !empty($resp['retry']),
                    'last_page'   => $page - 1,
                    'total_pages' => $totalPages,
                    'total'       => count($releaseSet),
                ]);
            }

            $totalPages = (int) ($resp['pagination']['pages'] ?? $totalPages);
            foreach (($resp['listings'] ?? []) as $listing) {
                $rid = (int) ($listing['release']['id'] ?? 0);
                if ($rid > 0) {
                    $releaseSet[$rid] = true;
                }
            }
            $pagesThisCall++;
        } while ($page < $totalPages && $pagesThisCall < 25 && (microtime(true) - $start) < 18);

        $done = $page >= $totalPages;
        $this->persistDiscogsState($path, $state, $releaseSet, $page, $totalPages, !$done);

        return response()->json([
            'ok'          => true,
            'done'        => $done,
            'last_page'   => $page,
            'total_pages' => $totalPages,
            'total'       => count($releaseSet),
        ]);
    }

    private function persistDiscogsState($path, $state, $releaseSet, $lastPage, $totalPages, $inProgress)
    {
        $state['username']    = $state['username'] ?? '';
        $state['release_ids'] = array_map('intval', array_keys($releaseSet));
        $state['last_page']   = (int) $lastPage;
        $state['total_pages'] = (int) $totalPages;
        $state['in_progress'] = (bool) $inProgress;
        if (!$inProgress) {
            $state['synced_at'] = now()->toDateTimeString();
        }
        file_put_contents($path, json_encode($state));
    }


    /**
     * Bulk list products to Discogs
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function bulkListToDiscogs(Request $request)
    {
        if (!$this->discogs()->isConfigured()) {
            return response()->json([
                'success' => false,
                'msg' => 'Discogs API token not configured.'
            ]);
        }

        $productIds = $request->input('product_ids', []);
        if (empty($productIds)) {
            return response()->json([
                'success' => false,
                'msg' => 'No products selected'
            ]);
        }

        $results = [];
        $successCount = 0;
        $errorCount = 0;

        // Bulk has no per-product popup: list with what's saved on each product.
        $request->merge(['confirmed' => 1]);

        foreach ($productIds as $productId) {
            $result = $this->listToDiscogs($productId);
            $results[] = [
                'product_id' => $productId,
                'success' => $result->getData()->success ?? false,
                'msg' => $result->getData()->msg ?? ''
            ];
            
            if ($result->getData()->success ?? false) {
                $successCount++;
            } else {
                $errorCount++;
            }
        }

        return response()->json([
            'success' => true,
            'msg' => "Listed {$successCount} products successfully. {$errorCount} failed.",
            'results' => $results
        ]);
    }

    /**
     * Autocomplete suggestions for artist/title fields.
     */
    public function autocompleteSuggestions(Request $request, ArtistTitleAutocompleteService $autocompleteService)
    {
        $business_id = request()->session()->get('user.business_id');
        $type = $request->input('type', 'artist');
        $q = $request->input('q', $request->input('term', ''));
        $limit = (int) $request->input('limit', 20);

        $suggestions = $autocompleteService->search($business_id, $type, $q, $limit);

        // jQuery UI autocomplete compatible format
        $response = array_map(function ($value) {
            return ['label' => $value, 'value' => $value];
        }, $suggestions);

        return response()->json($response);
    }

    /**
     * One-time export of distinct artists and titles from live DB.
     */
    public function exportArtistsAndTitles(ArtistTitleAutocompleteService $autocompleteService)
    {
        if (!auth()->user()->can('product.view')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');
        $data = $autocompleteService->exportDistinctValues($business_id);

        $filename = 'artists_titles_export_' . date('Ymd_His') . '.csv';
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ];

        $callback = function () use ($data) {
            $out = fopen('php://output', 'w');
            fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF)); // UTF-8 BOM
            fputcsv($out, ['type', 'value']);

            foreach ($data['artists'] as $artist) {
                fputcsv($out, ['artist', $artist]);
            }
            foreach ($data['titles'] as $title) {
                fputcsv($out, ['title', $title]);
            }
            fclose($out);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Read-only: how many (variation_id, location_id) pairs have MORE THAN
     * ONE stock row — the corruption behind the "Set current stock" bug
     * (2026-08-31): the dialog and its save only ever touch the FIRST such
     * row, so the real total (all rows summed) silently drifts from what was
     * typed. Every "Set current stock" save now consolidates duplicates for
     * that pair on the spot, so this count should trend toward 0 as affected
     * products get touched, but does nothing on its own — read-only.
     */
    public function duplicateStockRowsScope(Request $request)
    {
        $u = auth()->user();
        if (!$u || strtolower(trim((string) $u->first_name)) !== 'jonathan' || strtolower(trim((string) $u->last_name)) !== 'hedvat') {
            return response()->json(['success' => false, 'msg' => 'Owner-only.'], 403);
        }
        $business_id = $request->session()->get('user.business_id');

        // Optional: full row-by-row detail for ONE product, including stock
        // at a location the product isn't even assigned to (product_locations)
        // — those are invisible in the "Set current stock" dialog (it only
        // loops the product's own locations) but still counted in the list's
        // current_stock total, so they can silently inflate/hide stock with
        // no UI path to see or fix them.
        $productId = (int) $request->input('product_id', 0);
        if ($productId > 0) {
            $product = DB::table('products')->where('business_id', $business_id)->where('id', $productId)->first();
            if (!$product) {
                return response()->json(['success' => false, 'msg' => 'Product not found.'], 404);
            }
            $assignedLocIds = DB::table('product_locations')->where('product_id', $productId)->pluck('location_id')->map(function ($v) { return (int) $v; })->all();
            $locNames = DB::table('business_locations')->where('business_id', $business_id)->pluck('name', 'id');
            $rows = DB::table('variation_location_details as vld')
                ->join('variations as v', 'v.id', '=', 'vld.variation_id')
                ->where('v.product_id', $productId)
                ->whereNull('v.deleted_at')
                ->select('vld.id', 'vld.variation_id', 'vld.location_id', 'vld.qty_available', 'vld.updated_at')
                ->orderBy('vld.location_id')
                ->get()
                ->map(function ($r) use ($assignedLocIds, $locNames) {
                    return [
                        'vld_id' => (int) $r->id, 'variation_id' => (int) $r->variation_id,
                        'location_id' => (int) $r->location_id, 'location_name' => $locNames[(int) $r->location_id] ?? ('#' . $r->location_id),
                        'assigned_to_product' => in_array((int) $r->location_id, $assignedLocIds, true),
                        'qty_available' => (float) $r->qty_available, 'updated_at' => (string) $r->updated_at,
                    ];
                });
            return response()->json([
                'success' => true, 'product_id' => $productId, 'name' => $product->name,
                'sum_all_locations' => (float) $rows->sum('qty_available'),
                'sum_assigned_locations_only' => (float) $rows->where('assigned_to_product', true)->sum('qty_available'),
                'rows' => $rows,
            ]);
        }

        // Sarah's exact question: of the products that have an orphaned
        // (invisible) stock row, how many ALSO have a row at an actually-
        // assigned location sitting at exactly 0 — i.e. she zeroed it
        // through "Set current stock" like she intended, it just didn't
        // stick because of the orphan elsewhere. This is the precise count
        // of "I set this to 0 and it's not actually 0."
        if (filter_var($request->input('zeroed_but_not'), FILTER_VALIDATE_BOOLEAN)) {
            $orphanProductIds = DB::table('variation_location_details as vld')
                ->join('variations as v', 'v.id', '=', 'vld.variation_id')
                ->join('products as p', 'p.id', '=', 'v.product_id')
                ->where('p.business_id', $business_id)
                ->whereNull('v.deleted_at')
                ->where('vld.qty_available', '<>', 0)
                ->whereNotExists(function ($q) {
                    $q->select(DB::raw(1))->from('product_locations as pl')
                        ->whereColumn('pl.product_id', 'p.id')
                        ->whereColumn('pl.location_id', 'vld.location_id');
                })
                ->select('p.id')->distinct()->pluck('id');

            $matches = DB::table('variation_location_details as vld')
                ->join('variations as v', 'v.id', '=', 'vld.variation_id')
                ->join('products as p', 'p.id', '=', 'v.product_id')
                ->join('product_locations as pl', function ($j) {
                    $j->on('pl.product_id', '=', 'p.id')->on('pl.location_id', '=', 'vld.location_id');
                })
                ->whereIn('p.id', $orphanProductIds)
                ->whereNull('v.deleted_at')
                ->where('vld.qty_available', '=', 0)
                ->select('p.id as product_id', 'p.name', 'p.sku', 'vld.location_id', 'vld.updated_at')
                ->orderByDesc('vld.updated_at')
                ->get()
                ->unique('product_id');

            return response()->json([
                'success' => true,
                'orphan_product_count' => $orphanProductIds->count(),
                'zeroed_but_not_actually_zero_count' => $matches->count(),
                'sample' => $matches->take(100)->map(function ($r) {
                    return ['product_id' => (int) $r->product_id, 'name' => $r->name, 'sku' => $r->sku, 'zeroed_updated_at' => (string) $r->updated_at];
                }),
            ]);
        }

        // Catalog-wide: stock rows sitting at a location the product isn't
        // assigned to (product_locations) — invisible in the product edit
        // page and the "Set current stock" dialog (both only loop the
        // product's own locations), but still summed into current_stock.
        // Found via product 716 (Kanye West - Graduation): 54 units parked at
        // hollywood though the product is pico-only, untouched since 8/12.
        if (filter_var($request->input('orphans'), FILTER_VALIDATE_BOOLEAN)) {
            $base = function () use ($business_id) {
                return DB::table('variation_location_details as vld')
                    ->join('variations as v', 'v.id', '=', 'vld.variation_id')
                    ->join('products as p', 'p.id', '=', 'v.product_id')
                    ->where('p.business_id', $business_id)
                    ->whereNull('v.deleted_at')
                    ->where('vld.qty_available', '<>', 0)
                    ->whereNotExists(function ($q) {
                        $q->select(DB::raw(1))->from('product_locations as pl')
                            ->whereColumn('pl.product_id', 'p.id')
                            ->whereColumn('pl.location_id', 'vld.location_id');
                    });
            };

            $trueRowCount = (clone $base())->count();
            $trueQtyTotal = (clone $base())->sum('vld.qty_available');
            // Bucket by day so a recurring job (nightly sync, etc.) shows up as
            // repeated spikes rather than one big number.
            $byDay = (clone $base())
                ->select(DB::raw('DATE(vld.updated_at) as d'), DB::raw('COUNT(*) as n'), DB::raw('SUM(vld.qty_available) as qty'))
                ->groupBy(DB::raw('DATE(vld.updated_at)'))
                ->orderByDesc('d')
                ->limit(30)
                ->get();

            $orphans = $base()
                ->select('vld.id as vld_id', 'vld.location_id', 'vld.qty_available', 'vld.updated_at',
                    'p.id as product_id', 'p.name', 'p.sku', 'p.is_inactive')
                ->orderByDesc('vld.qty_available')
                ->limit(50)
                ->get();

            return response()->json([
                'success' => true,
                'orphan_row_count' => $trueRowCount,
                'orphan_qty_total' => (float) $trueQtyTotal,
                'by_day' => $byDay,
                'sample' => $orphans->map(function ($r) {
                    return [
                        'product_id' => (int) $r->product_id, 'name' => $r->name, 'sku' => $r->sku,
                        'is_inactive' => (int) $r->is_inactive, 'location_id' => (int) $r->location_id,
                        'qty_available' => (float) $r->qty_available, 'updated_at' => (string) $r->updated_at,
                    ];
                }),
            ]);
        }

        $dupes = DB::table('variation_location_details as vld')
            ->join('variations as v', 'v.id', '=', 'vld.variation_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('p.business_id', $business_id)
            ->whereNull('v.deleted_at')
            ->select('vld.variation_id', 'vld.location_id', 'p.id as product_id', 'p.name', 'p.sku',
                DB::raw('COUNT(*) as row_count'), DB::raw('SUM(vld.qty_available) as true_total'))
            ->groupBy('vld.variation_id', 'vld.location_id', 'p.id', 'p.name', 'p.sku')
            ->havingRaw('COUNT(*) > 1')
            ->orderByDesc('row_count')
            ->limit(500)
            ->get();

        return response()->json([
            'success' => true,
            'pair_count' => $dupes->count(),
            'sample' => $dupes->take(50)->map(function ($r) {
                return [
                    'product_id' => (int) $r->product_id, 'name' => $r->name, 'sku' => $r->sku,
                    'location_id' => (int) $r->location_id, 'row_count' => (int) $r->row_count,
                    'true_total' => (float) $r->true_total,
                ];
            }),
        ]);
    }

    /**
     * Owner-only page for correcting a product's SKU/barcode one at a time —
     * built for the case where a bulk-Discogs-add copied one release's
     * barcode onto several different albums (found 2026-09-01 across Taylor
     * Swift listings: Midnights/1989/Tortured Poets all sharing one SKU).
     * Not a merge — these are genuinely different products, the barcode
     * field itself was just wrong on some of them.
     */
    public function skuCorrectionPage(Request $request)
    {
        $u = auth()->user();
        if (!$u || strtolower(trim((string) $u->first_name)) !== 'jonathan' || strtolower(trim((string) $u->last_name)) !== 'hedvat') {
            abort(403, 'Owner-only.');
        }
        $business_id = $request->session()->get('user.business_id');
        // Look up by product id so the page can show name/current SKU before
        // Sarah confirms — never trust a typed id blind.
        $ids = array_filter(array_map('intval', explode(',', (string) $request->query('ids', ''))));
        $products = empty($ids) ? collect() : Product::where('business_id', $business_id)->whereIn('id', $ids)->get(['id', 'name', 'sku', 'artist']);
        return view('products.sku-correction', ['products' => $products]);
    }

    /**
     * Apply a single SKU correction. Snapshotted (old_sku/new_sku), undoable
     * at Admin Action History (action 'fix-wrong-barcode-sku'). Pushes the
     * corrected record to the website in real time (same as any other
     * product edit) so the wrong-barcode grouping stops showing there too.
     * Owner-only, POST.
     */
    public function applySkuCorrection(Request $request)
    {
        $u = auth()->user();
        if (!$u || strtolower(trim((string) $u->first_name)) !== 'jonathan' || strtolower(trim((string) $u->last_name)) !== 'hedvat') {
            return response()->json(['success' => false, 'msg' => 'Owner-only.'], 403);
        }
        $business_id = $request->session()->get('user.business_id');
        $productId = (int) $request->input('product_id');
        $newSku = trim((string) $request->input('new_sku'));

        if (!$productId || $newSku === '') {
            return response()->json(['success' => false, 'msg' => 'Product and new SKU are required.'], 422);
        }

        $product = Product::where('business_id', $business_id)->where('id', $productId)->first();
        if (!$product) {
            return response()->json(['success' => false, 'msg' => 'Product not found.'], 404);
        }
        $oldSku = trim((string) $product->sku);
        if ($oldSku === $newSku) {
            return response()->json(['success' => true, 'msg' => 'Already set to that SKU — nothing to do.']);
        }

        $timestamp = now()->format('Y-m-d_His');
        DB::beginTransaction();
        try {
            \Storage::disk('local')->put(
                "admin-snapshots/fix-wrong-barcode-sku-{$timestamp}.json",
                json_encode([
                    'timestamp' => $timestamp,
                    'action' => 'fix-wrong-barcode-sku',
                    'user_id' => auth()->id(),
                    'business_id' => $business_id,
                    'source_name' => $product->name,
                    'target_name' => 'products.sku',
                    'rows' => [['id' => (int) $product->id, 'old_sku' => $oldSku, 'new_sku' => $newSku]],
                ], JSON_PRETTY_PRINT)
            );
            $product->sku = $newSku;
            $product->save();
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error('applySkuCorrection failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'msg' => 'Save failed — nothing was changed.']);
        }

        try {
            (new \App\Services\NivessaStockNotifier())->pushProductChanged([(int) $product->id]);
        } catch (\Throwable $pushEx) {
            \Log::warning('SKU correction website push failed: ' . $pushEx->getMessage());
        }

        return response()->json([
            'success' => true,
            'msg' => "Updated \"{$product->name}\" SKU: {$oldSku} → {$newSku}. Undo at Admin Action History.",
        ]);
    }

    /**
     * Owner-only page with a button to run backfillOrphanedLocationStock().
     * The endpoint existed but had no UI to trigger it, so the 1,114-row
     * backlog (see backfillOrphanedLocationStock docblock) was never
     * actually cleaned up — leaving some products still showing in stock on
     * nivessa.com after being zeroed out in "Set current stock" here.
     */
    public function orphanedStockCleanupPage(Request $request)
    {
        $u = auth()->user();
        if (!$u || strtolower(trim((string) $u->first_name)) !== 'jonathan' || strtolower(trim((string) $u->last_name)) !== 'hedvat') {
            abort(403, 'Owner-only.');
        }
        return view('products.orphaned-stock-cleanup');
    }

    /**
     * Delete every EXISTING orphaned stock row (found by the ?orphans=1 scan
     * above) — root cause was updateProductLocation()'s "remove" path never
     * clearing stock when a location was unassigned, now fixed there. This
     * cleans up the backlog: 1,114 rows / 2,807 units as of 2026-08-31.
     * Snapshotted first, undoable at Admin Action History (same shape as the
     * forward fix's own snapshot, action 'orphaned-location-stock-backfill').
     * Owner-only, batched, POST.
     */
    public function backfillOrphanedLocationStock(Request $request)
    {
        $u = auth()->user();
        if (!$u || strtolower(trim((string) $u->first_name)) !== 'jonathan' || strtolower(trim((string) $u->last_name)) !== 'hedvat') {
            return response()->json(['success' => false, 'msg' => 'Owner-only.'], 403);
        }
        @set_time_limit(0);
        @ini_set('memory_limit', '512M');
        $business_id = $request->session()->get('user.business_id');

        $orphanRows = DB::table('variation_location_details as vld')
            ->join('variations as v', 'v.id', '=', 'vld.variation_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('p.business_id', $business_id)
            ->whereNull('v.deleted_at')
            ->where('vld.qty_available', '<>', 0)
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('product_locations as pl')
                    ->whereColumn('pl.product_id', 'p.id')
                    ->whereColumn('pl.location_id', 'vld.location_id');
            })
            ->select('vld.id', 'vld.product_id', 'vld.product_variation_id', 'vld.variation_id', 'vld.location_id', 'vld.qty_available')
            ->get();

        if ($orphanRows->isEmpty()) {
            return response()->json(['success' => true, 'removed' => 0, 'msg' => 'Nothing to clean up.']);
        }

        $snapshot = $orphanRows->map(function ($r) {
            return [
                'id' => (int) $r->id, 'product_id' => (int) $r->product_id, 'product_variation_id' => (int) $r->product_variation_id,
                'variation_id' => (int) $r->variation_id, 'location_id' => (int) $r->location_id, 'qty_available' => (string) $r->qty_available,
            ];
        })->all();

        $timestamp = now()->format('Y-m-d_His');
        DB::beginTransaction();
        try {
            \Storage::disk('local')->put(
                "admin-snapshots/orphaned-location-stock-backfill-{$timestamp}.json",
                json_encode([
                    'timestamp' => $timestamp,
                    'action' => 'orphaned-location-stock-backfill',
                    'user_id' => auth()->id(),
                    'business_id' => $business_id,
                    'source_name' => count($snapshot) . ' orphaned stock row(s)',
                    'target_name' => 'variation_location_details',
                    'rows' => $snapshot,
                ], JSON_PRETTY_PRINT)
            );
            foreach (array_chunk(array_column($snapshot, 'id'), 500) as $chunk) {
                DB::table('variation_location_details')->whereIn('id', $chunk)->delete();
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::emergency('backfillOrphanedLocationStock failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'msg' => 'Cleanup failed — nothing was changed.']);
        }

        return response()->json([
            'success' => true,
            'removed' => count($snapshot),
            'qty_total' => array_sum(array_map(function ($r) { return (float) $r['qty_available']; }, $snapshot)),
            'msg' => 'Removed ' . count($snapshot) . ' orphaned stock row(s). Undo at /admin/admin-action-history.',
        ]);
    }

}
