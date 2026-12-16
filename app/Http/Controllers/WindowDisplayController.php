<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Window Display (idea from Jai, 2026-12-15): tells staff exactly what goes
 * in each store's window and on the walls, picked from sales data so it's
 * not anyone's personal taste.
 *
 * Per store: the best-selling SEALED VINYL titles at that store over the
 * last 3 weeks that are in stock at that store right now. The top 12 go in
 * the window, the next 12 on the walls. (Now per store: see WINDOWS.) Plus a smaller row of top-selling
 * CDs (sealed + used) in stock, since CDs go in the window too.
 *
 * Read-only. Staff see only their own store (same rule as Tasks:
 * OpeningChecklistController::storesForUser).
 */
class WindowDisplayController extends Controller
{
    const DAYS = 21;
    const WINDOW_COUNT = 12;
    const WALL_COUNT = 12;
    const CD_COUNT = 8;
    const CACHE_SECONDS = 900;

    /** Window displays per store, 12 sealed vinyl each (Sarah 2026-12-15). Pico has none yet. */
    const WINDOWS = ['hollywood' => 2, 'pico' => 0];

    const CAT_VINYL_SEALED = [55];
    const CAT_CD = [11, 175]; // CD - Sealed, CD - Used

    public function index(Request $request)
    {
        $business_id = (int) $request->session()->get('user.business_id');
        $stores = OpeningChecklistController::storesForUser();
        $store = strtolower((string) $request->input('store', ''));
        if (!isset($stores[$store])) {
            $default = OpeningChecklistController::defaultStoreForUser();
            $store = isset($stores[$default]) ? $default : array_key_first($stores);
        }

        $data = self::build($business_id, $store);

        return view('window_display.index', [
            'stores' => $stores,
            'store' => $store,
            'storeLabel' => $stores[$store],
            'data' => $data,
            'days' => self::DAYS,
            'sections' => self::sections($store),
            'noWindowNote' => self::windowsFor($store) === 0 ? $stores[$store] . ' has no window display yet.' : null,
        ]);
    }

    public static function windowsFor($store)
    {
        return (int) (self::WINDOWS[$store] ?? 0);
    }

    /** Sections in page order: Window 1..N (12 each), Walls (next 12), CDs. */
    public static function sections($store)
    {
        $n = self::windowsFor($store);
        $out = [];
        for ($w = 1; $w <= $n; $w++) {
            $out[] = ['key' => 'window' . $w, 'title' => ($n > 1 ? 'Window ' . $w : 'Window') . ': sealed vinyl', 'hint' => 'Put these in ' . ($n > 1 ? 'window ' . $w : 'the window') . ', the first one in the most visible spot. If a title is already there, leave it.', 'small' => false, 'offset' => ($w - 1) * self::WINDOW_COUNT];
        }
        $out[] = ['key' => 'walls', 'title' => 'Walls: sealed vinyl', 'hint' => 'Face these out on the walls.', 'small' => false, 'offset' => $n * self::WINDOW_COUNT];
        $out[] = $n > 0
            ? ['key' => 'cds', 'title' => 'Window: CDs', 'hint' => 'Best-selling CDs (sealed and used) in stock. Add these to the windows too.', 'small' => true, 'offset' => 0]
            : ['key' => 'cds', 'title' => 'CDs', 'hint' => 'Best-selling CDs (sealed and used) in stock. Face these out.', 'small' => true, 'offset' => 0];
        return $out;
    }

    /** Location id for 'pico' / 'hollywood' (name match, like StoreSections). */
    public static function locationId($business_id, $store)
    {
        foreach (DB::table('business_locations')->where('business_id', $business_id)->get(['id', 'name']) as $l) {
            if (stripos($l->name, $store) !== false) {
                return (int) $l->id;
            }
        }
        return null;
    }

    /**
     * ['window1' => [...], 'window2' => [...] (one per window), 'walls' => [...], 'cds' => [...], 'built_at' => ...]
     * Each row: name, artist, sold, qty, section, bin, image, sku, format.
     */
    public static function build($business_id, $store)
    {
        $loc = self::locationId($business_id, $store);
        $n = self::windowsFor($store);
        if (!$loc) {
            return ['walls' => [], 'cds' => [], 'built_at' => now()->format('M j, g:ia')];
        }
        return Cache::remember('window_display:v2:' . $business_id . ':' . $loc . ':' . $n . ':' . date('Ymd'), self::CACHE_SECONDS, function () use ($business_id, $loc, $n) {
            $vinyl = self::topInStock($business_id, $loc, self::CAT_VINYL_SEALED, $n * self::WINDOW_COUNT + self::WALL_COUNT);
            $out = [];
            for ($w = 1; $w <= $n; $w++) {
                $out['window' . $w] = array_slice($vinyl, ($w - 1) * self::WINDOW_COUNT, self::WINDOW_COUNT);
            }
            $out['walls'] = array_slice($vinyl, $n * self::WINDOW_COUNT, self::WALL_COUNT);
            $out['cds'] = self::topInStock($business_id, $loc, self::CAT_CD, self::CD_COUNT);
            $out['built_at'] = now()->format('M j, g:ia');
            return $out;
        });
    }

    /** Excludes RSD titles (no structured flag in the ERP, matched by name like ZeroStockRulesController), gift cards, bag fees, placeholders. */
    private static function excludeJunk($q)
    {
        return $q->where('p.is_inactive', 0)->where('p.not_for_selling', 0)
            ->where('p.name', 'NOT LIKE', '%RSD%')
            ->where('p.name', 'NOT LIKE', '%Record Store Day%')
            ->where('p.name', 'NOT LIKE', '%gift card%')
            ->where('p.name', 'NOT LIKE', '%giftcard%')
            ->where('p.name', 'NOT LIKE', '%bag fee%')
            ->where('p.name', 'NOT LIKE', '%placeholder%')
            ->where('p.name', 'NOT LIKE', '%Discogs Sale%')
            ->where('p.name', 'NOT LIKE', '%Website Sale%')
            ->where(function ($w) {
                $w->whereNull('p.sku')->orWhere('p.sku', 'NOT LIKE', 'NIV-%');
            });
    }

    public static function topInStock($business_id, $loc, array $categoryIds, $limit)
    {
        $since = Carbon::now()->subDays(self::DAYS)->toDateTimeString();
        $net = 'tsl.quantity - COALESCE(tsl.quantity_returned, 0)';

        $sales = self::excludeJunk(DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->join('products as p', 'p.id', '=', 'tsl.product_id')
            ->where('t.business_id', $business_id)->where('t.type', 'sell')->where('t.status', 'final')
            ->where('t.location_id', $loc)->where('t.transaction_date', '>=', $since)
            ->whereIn('p.category_id', $categoryIds))
            ->groupBy('p.id')
            ->select('p.id', DB::raw("SUM($net) as sold"), DB::raw("SUM(($net) * COALESCE(tsl.unit_price_inc_tax, 0)) as amt"))
            ->havingRaw("SUM($net) > 0")
            ->get();
        if ($sales->isEmpty()) {
            return [];
        }
        $soldById = [];
        foreach ($sales as $s) {
            $soldById[(int) $s->id] = ['sold' => (float) $s->sold, 'amt' => (float) $s->amt];
        }

        $products = DB::table('products as p')
            ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->whereIn('p.id', array_keys($soldById))
            ->get(['p.id', 'p.name', 'p.artist', 'p.image', 'p.sku', 'p.bin_position', 'sc.name as genre', 'c.name as format']);

        // Group copies of the same title (twins / one row per condition)
        // so a title's sales across its product rows count together.
        $groups = [];
        foreach ($products as $p) {
            $artist = is_string($p->artist) ? trim($p->artist) : '';
            $key = strtolower(preg_replace('/[^a-z0-9]+/i', '', $artist . '|' . $p->name));
            if (!isset($groups[$key])) {
                $groups[$key] = ['name' => $p->name, 'artist' => $artist, 'sold' => 0.0, 'amt' => 0.0, 'qty' => 0.0, 'ids' => [],
                    'section' => $p->genre ?: '', 'bin' => '', 'image' => '', 'sku' => $p->sku, 'format' => $p->format ?: ''];
            }
            $g = &$groups[$key];
            $g['sold'] += $soldById[(int) $p->id]['sold'];
            $g['amt'] += $soldById[(int) $p->id]['amt'];
            $g['ids'][] = (int) $p->id;
            if ($g['image'] === '' && !empty($p->image)) {
                $g['image'] = preg_match('#^https?://#i', $p->image) ? $p->image : asset('/uploads/img/' . rawurlencode($p->image));
            }
            if ($g['section'] === '' && $p->genre) {
                $g['section'] = $p->genre;
            }
            if ($g['bin'] === '' && !empty($p->bin_position)) {
                $g['bin'] = (string) $p->bin_position;
            }
            unset($g);
        }

        // On hand at this store, summed over the title's product rows.
        $allIds = [];
        foreach ($groups as $g) {
            $allIds = array_merge($allIds, $g['ids']);
        }
        $qtyById = DB::table('variation_location_details')
            ->where('location_id', $loc)->whereIn('product_id', $allIds)
            ->groupBy('product_id')
            ->select('product_id', DB::raw('SUM(qty_available) as q'))
            ->pluck('q', 'product_id')->all();
        foreach ($groups as $k => $g) {
            $q = 0.0;
            foreach ($g['ids'] as $id) {
                $q += (float) ($qtyById[$id] ?? 0);
            }
            $groups[$k]['qty'] = $q;
        }

        $rows = array_values(array_filter($groups, function ($g) {
            return $g['qty'] > 0;
        }));
        usort($rows, function ($a, $b) {
            return [$b['sold'], $b['amt'], $b['qty']] <=> [$a['sold'], $a['amt'], $a['qty']];
        });

        return array_map(function ($g) {
            $g['sold'] = (int) round($g['sold']);
            $g['qty'] = (int) round($g['qty']);
            unset($g['ids'], $g['amt']);
            return $g;
        }, array_slice($rows, 0, $limit));
    }
}
