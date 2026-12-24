<?php

namespace App\Services;

use App\Category;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Weekly Reorder: one store + one format (sealed vinyl or sealed CD) ->
 * what to order from AMS/RedEye this week, by genre.
 *
 * Replaces the spreadsheet Jon and Clarissa rebuilt ~15 times since Aug 25
 * (Jon's "Inventory Ordering: What Jon Asks For", 2026-10-07). Every rule in
 * that doc lives here: sold since last order, ABC/XYZ-weighted cover,
 * core "check bins" titles, overdue titles, bought-once fast sellers, used
 * titles worth buying sealed, skip walk-in/manual items, bin counts next to
 * order qty, and the order just placed counted as "on order".
 *
 * State (bin counts, orders marked placed, settings) is a JSON sidecar like
 * AmsPurchaseOrders, so nothing touches ERP stock and no migration is needed.
 */
class ReorderService
{
    const DEFAULT_SETTINGS = [
        'cover_months_vinyl' => 1.0,   // vinyl ordered less often: ~1 month of cover
        'cover_months_cd'    => 0.5,   // CDs ordered weekly: ~half a month
        'cover_months_cassette' => 3.0, // Clarissa's cassette sheet keeps 3 months
        'cover_weeks_comics' => 4,     // comics + magazines ordered about monthly
        'abc_factor'         => ['A' => 1.25, 'B' => 1.0, 'C' => 0.75],
        'xyz_factor'         => ['X' => 1.0, 'Y' => 0.9, 'Z' => 0.75],
        'pace_weight_recent' => 0.4,   // 40% last 10 days, 60% this year's monthly avg
        'bought_once_days'   => 90,    // bought once + sold within this -> reorder 1
        'used_fast_days'     => 45,    // used sold within this of purchase -> buy sealed
        'used_min_price'     => 15,    // or used sold for at least this
        'blank_count'        => 'sold', // sold | erp | zero
        'max_line_qty'       => 10,
        'core_min_qty'       => 2,     // proven sellers: never plan on just 1 copy (Sarah 11/2)
        'count_fresh_days'   => 21,    // a bin count older than this is ignored
    ];

    protected $inv;
    protected $abc;

    public function __construct(InventoryCheckService $inv, AbcImportService $abc)
    {
        $this->inv = $inv;
        $this->abc = $abc;
    }

    // ---------------------------------------------------------------- state

    protected function path(int $business_id): string
    {
        return storage_path('app/reorder-' . $business_id . '.json');
    }

    public function loadState(int $business_id): array
    {
        $state = [];
        $path = $this->path($business_id);
        if (is_file($path)) {
            $json = json_decode((string) file_get_contents($path), true);
            $state = is_array($json) ? $json : [];
        }
        $state['counts'] = $state['counts'] ?? [];
        $state['orders'] = $state['orders'] ?? [];
        $state['settings'] = array_replace_recursive(self::DEFAULT_SETTINGS, $state['settings'] ?? []);
        return $state;
    }

    protected function saveState(int $business_id, array $state): void
    {
        $path = $this->path($business_id);
        if (!is_dir(dirname($path))) {
            @mkdir(dirname($path), 0775, true);
        }
        $tmp = $path . '.tmp';
        file_put_contents($tmp, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        @rename($tmp, $path);
    }

    /** Record a bin count (null clears it). Keyed by location + product. */
    public function saveCount(int $business_id, int $locationId, int $productId, ?int $qty, string $by, array $alsoClear = [], array $extra = []): void
    {
        // One count at a time: two people saving together used to be able to drop each other's count.
        $lock = @fopen($this->path($business_id) . '.lock', 'c');
        if ($lock) flock($lock, LOCK_EX);
        $state = $this->loadState($business_id);
        // A merged album row is counted once: drop counts on its other copies.
        foreach ($alsoClear as $other) {
            if ((int) $other !== $productId) unset($state['counts'][$locationId . ':' . (int) $other]);
        }
        $key = $locationId . ':' . $productId;
        if ($qty === null) {
            unset($state['counts'][$key]);
        } else {
            // $extra: where it was counted (shelf-count bin label + key), so a later scan in another bin can warn.
            // Last time a copy was confirmed on the shelf (Jon 12/10): kept when a later count says 0.
            $prev = $state['counts'][$key] ?? [];
            $lastHere = $qty > 0 ? ['at' => now()->toDateTimeString(), 'by' => $by, 'bin' => (string) ($extra['bin'] ?? '')]
                : ($prev['last_here'] ?? ((int) ($prev['qty'] ?? 0) > 0 && !empty($prev['at']) ? ['at' => $prev['at'], 'by' => (string) ($prev['by'] ?? ''), 'bin' => (string) ($prev['bin'] ?? '')] : null));
            $state['counts'][$key] = array_merge($extra, ['qty' => max(0, $qty), 'at' => now()->toDateTimeString(), 'by' => $by], $lastHere ? ['last_here' => $lastHere] : []);
        }
        $this->saveState($business_id, $state);
        if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    }

    /**
     * Load a counted sheet (columns upc, qty) for one store. Matches each UPC
     * to the product whose SKU carries it. Returns [matched, unmatched rows].
     */
    public function importCounts(int $business_id, int $locationId, array $pairs, string $countedAt, string $by): array
    {
        $state = $this->loadState($business_id);
        $byUpc = [];
        $skus = DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('p.business_id', $business_id)->whereNull('v.deleted_at')
            ->where('v.sub_sku', 'regexp', '[0-9]{11,14}')
            ->select('v.product_id', 'v.sub_sku')->get();
        foreach ($skus as $r) {
            foreach (preg_split('/[\s,;|\/]+/', (string) $r->sub_sku) as $tok) {
                if (preg_match('/^\d{11,14}$/', $tok)) $byUpc[ltrim($tok, '0')][] = (int) $r->product_id;
            }
        }
        $matched = 0;
        $unmatched = [];
        foreach ($pairs as $p) {
            $u = ltrim(preg_replace('/\D+/', '', (string) $p['upc']), '0');
            $pids = $u !== '' ? array_unique($byUpc[$u] ?? []) : [];
            if (empty($pids)) { $unmatched[] = $p; continue; }
            foreach ($pids as $pid) {
                $state['counts'][$locationId . ':' . $pid] = ['qty' => max(0, (int) $p['qty']), 'at' => $countedAt, 'by' => $by];
            }
            $matched++;
        }
        $this->saveState($business_id, $state);
        return [$matched, $unmatched];
    }

    /**
     * Make the ERP match a bin count (Sarah 10/9: "make it update the erp
     * stock"). Same as Products > Set Current Stock: consolidates duplicate
     * stock rows, logs "stock_changed before -> after" to the activity log,
     * and pushes the new quantity to the website. Only for a single product
     * with one variation: a row that combines several ERP entries for an
     * album is left alone, since those can be different pressings.
     *
     * @return array{updated:bool, before:?float, after:?int, note:string}
     */
    public function applyCountToErp(int $business_id, int $locationId, int $productId, int $qty): array
    {
        $product = \App\Product::where('business_id', $business_id)->where('id', $productId)->first();
        if (!$product) return ['updated' => false, 'before' => null, 'after' => null, 'note' => 'product not found'];
        if (empty($product->enable_stock)) return ['updated' => false, 'before' => null, 'after' => null, 'note' => 'stock tracking is off for this product'];
        $variations = \App\Variation::where('product_id', $productId)->whereNull('deleted_at')->get();
        if ($variations->count() !== 1) return ['updated' => false, 'before' => null, 'after' => null, 'note' => 'product has several variations'];
        $variation = $variations->first();
        $qty = max(0, $qty);

        $before = 0.0;
        DB::beginTransaction();
        try {
            $existing = \App\VariationLocationDetails::where('variation_id', $variation->id)
                ->where('location_id', $locationId)->orderBy('id')->get();
            $before = (float) $existing->sum('qty_available');
            if ((int) round($before) === $qty) {
                DB::rollBack();
                // Still push: a first count puts older store stock back on the website.
                try { (new NivessaStockNotifier())->push([$productId]); } catch (\Throwable $e) {}
                return ['updated' => false, 'before' => $before, 'after' => $qty, 'note' => 'already matches'];
            }
            if ($existing->count() > 1) {
                \App\VariationLocationDetails::where('variation_id', $variation->id)->where('location_id', $locationId)
                    ->where('id', '!=', $existing->first()->id)->delete();
            }
            \App\VariationLocationDetails::updateOrCreate(
                ['variation_id' => $variation->id, 'location_id' => $locationId],
                ['product_id' => $productId, 'product_variation_id' => $variation->product_variation_id, 'qty_available' => $qty]
            );
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            \Illuminate\Support\Facades\Log::error('Reorder count -> ERP stock failed: ' . $e->getMessage());
            return ['updated' => false, 'before' => $before, 'after' => null, 'note' => 'could not save'];
        }

        // Undo (Sarah 10/14: "make sure we are not overwriting any important
        // information"): every count that changes stock is added to one undo
        // record per person per day in Admin Action History.
        try {
            $disk = \Illuminate\Support\Facades\Storage::disk('local');
            $uid = (int) (auth()->id() ?? 0);
            $key = 'admin-snapshots/shelf-count-' . now()->format('Y-m-d') . '_000000-u' . $uid . '.json';
            $snap = $disk->exists($key) ? (json_decode($disk->get($key), true) ?: []) : [
                'timestamp' => now()->format('Y-m-d_His'), 'action' => 'shelf-count', 'user_id' => $uid, 'business_id' => $business_id,
                'source_name' => 'Shelf counts by ' . (auth()->user()->first_name ?? '?') . ' on ' . now()->format('n/j'), 'target_name' => 'stock', 'rows' => [],
            ];
            $snap['rows'][] = ['variation_id' => (int) $variation->id, 'product_id' => $productId, 'location_id' => $locationId, 'old' => $before, 'new' => $qty, 'name' => $product->name];
            $snap['target_name'] = count($snap['rows']) . ' stock count(s)';
            $disk->put($key, json_encode($snap));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Shelf count undo snapshot failed: ' . $e->getMessage());
        }

        // Last updated at / by on the products list = this count and its counter.
        DB::table('products')->where('id', $productId)->update(['updated_at' => now()]);

        // Missing list (Sarah 10/14, theft): a count lower than the ERP is
        // logged with units, cost, who counted and when.
        if ($qty < $before) {
            try { $this->logMissing($business_id, $locationId, $product, $variation, $before - $qty); } catch (\Throwable $e) {}
        }
        \Cache::forget('products_index_updated_by:' . $business_id);

        $loc = \App\BusinessLocation::find($locationId);
        try {
            $log = activity()->performedOn($product)->causedBy(auth()->user())
                ->withProperties(['update_note' => $product->name . ' - Weekly Reorder bin count: '
                    . ($loc ? $loc->name : 'location ' . $locationId) . ': ' . $before . ' -> ' . $qty])
                ->log('stock_changed');
            $log->business_id = $business_id;
            $log->save();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Reorder count log failed: ' . $e->getMessage());
        }
        try {
            (new NivessaStockNotifier())->push([$productId]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Reorder count website push failed: ' . $e->getMessage());
        }
        return ['updated' => true, 'before' => $before, 'after' => $qty, 'note' => ''];
    }

    protected function missingPath(int $business_id): string
    {
        return storage_path('app/shelf-missing-' . $business_id . '.json');
    }

    public function loadMissing(int $business_id): array
    {
        $j = json_decode((string) @file_get_contents($this->missingPath($business_id)), true);
        return is_array($j) ? $j : [];
    }

    protected function logMissing(int $business_id, int $locationId, $product, $variation, float $units): void
    {
        $cat = DB::table('categories')->whereIn('id', array_filter([$product->category_id, $product->sub_category_id]))->pluck('name', 'id')->all();
        $rows = $this->loadMissing($business_id);
        $rows[] = [
            'at' => now()->toDateTimeString(), 'by' => auth()->user()->first_name ?? '',
            'location_id' => $locationId, 'product_id' => (int) $product->id, 'name' => $product->name, 'artist' => $product->artist,
            'format' => $cat[$product->category_id] ?? null, 'genre' => $cat[$product->sub_category_id] ?? null,
            'units' => $units, 'unit_cost' => round((float) $variation->default_purchase_price, 2),
        ];
        file_put_contents($this->missingPath($business_id), json_encode($rows));
    }

    /** Mark this week's order as placed. Lines: [{product_id, upc, qty, title}]. */
    public function markOrdered(int $business_id, int $locationId, string $format, array $lines, string $by, string $note = '', ?string $at = null): array
    {
        $state = $this->loadState($business_id);
        $order = [
            'id' => substr(md5(uniqid('', true)), 0, 10),
            'location_id' => $locationId,
            'format' => $format,
            'at' => $at ?: now()->toDateTimeString(),
            'by' => $by,
            'note' => $note,
            'lines' => array_values($lines),
        ];
        $state['orders'][] = $order;
        $this->saveState($business_id, $state);
        return $order;
    }

    /**
     * Record a distributor order found automatically (AMS web orders), split
     * by format. Skips a format when someone already clicked Mark as ordered
     * for that store + format within a day of it (no double "on the way").
     * $lines: [{upc, qty, title}]. Returns how many orders were recorded.
     */
    public function recordAutoOrder(int $business_id, int $locationId, string $key, string $at, string $note, array $lines, string $supplier = 'AMS'): int
    {
        $state = $this->loadState($business_id);
        if (!empty($state['auto_orders'][$key])) return 0;

        // UPC -> [product_id, format] for sealed music.
        $fmtOf = [];
        foreach (['vinyl', 'cd', 'cassette'] as $f) {
            foreach (array_keys($this->categoryIds($business_id, 'sealed', $f)) as $cid) $fmtOf[$cid] = $f;
        }
        $byUpc = [];
        $byShort = [];
        foreach (DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('p.business_id', $business_id)->whereNull('v.deleted_at')
            ->whereIn('p.category_id', array_keys($fmtOf) ?: [0])
            ->where('v.sub_sku', 'regexp', '[0-9]{11,14}')
            ->select('p.id', 'p.category_id', 'v.sub_sku')->get() as $r) {
            foreach (preg_split('/[\s,;|\/]+/', (string) $r->sub_sku) as $tok) {
                if (preg_match('/^\d{11,14}$/', $tok)) {
                    $byUpc[ltrim($tok, '0')] = [(int) $r->id, $fmtOf[$r->category_id]];
                    // Alliance shows barcodes without the last (check) digit.
                    $byShort[ltrim(substr($tok, 0, -1), '0')] = [(int) $r->id, $fmtOf[$r->category_id]];
                }
            }
        }
        $groups = [];
        foreach ($lines as $l) {
            $u = ltrim(preg_replace('/\D+/', '', (string) $l['upc']), '0');
            if ($u === '' || (int) $l['qty'] < 1) continue;
            [$pid, $fmt] = $byUpc[$u] ?? ($byShort[$u] ?? [null, null]);
            if (!$fmt) continue; // not sealed music we carry yet
            $groups[$fmt][] = ['product_id' => $pid, 'upc' => $u, 'title' => mb_substr((string) $l['title'], 0, 200), 'qty' => (int) $l['qty'], 'supplier' => $supplier];
        }
        $n = 0;
        $atC = Carbon::parse($at);
        foreach ($groups as $fmt => $glines) {
            $clicked = false;
            foreach ($this->ordersFor($business_id, $locationId, $fmt) as $o) {
                if (abs(Carbon::parse($o['at'])->diffInHours($atC, false)) <= 24 && strpos((string) ($o['by'] ?? ''), 'Auto') !== 0) $clicked = true;
            }
            if ($clicked) continue;
            $this->markOrdered($business_id, $locationId, $fmt, $glines, 'Auto (' . $supplier . ')', $note, $at);
            $n++;
        }
        $state = $this->loadState($business_id);
        $state['auto_orders'][$key] = now()->toDateTimeString();
        $this->saveState($business_id, $state);
        return $n;
    }

    public function deleteOrder(int $business_id, string $orderId): void
    {
        $state = $this->loadState($business_id);
        $state['orders'] = array_values(array_filter($state['orders'], function ($o) use ($orderId) {
            return ($o['id'] ?? '') !== $orderId;
        }));
        $this->saveState($business_id, $state);
    }

    public function saveSettings(int $business_id, array $settings): void
    {
        $state = $this->loadState($business_id);
        $state['settings'] = array_replace_recursive(self::DEFAULT_SETTINGS, $state['settings'], $settings);
        $this->saveState($business_id, $state);
    }

    public function ordersFor(int $business_id, int $locationId, string $format): array
    {
        $state = $this->loadState($business_id);
        $out = array_values(array_filter($state['orders'], function ($o) use ($locationId, $format) {
            return (int) $o['location_id'] === $locationId && $o['format'] === $format;
        }));
        usort($out, function ($a, $b) { return strcmp($b['at'], $a['at']); });
        return $out;
    }

    // ---------------------------------------------------------------- build

    /**
     * Product categories for one condition + format. Names vary ("Sealed
     * Vinyl", "Vinyl - Sealed", "CD (Sealed)", "Sealed LP"), so match words.
     */
    public function categoryIds(int $business_id, string $condition, string $format): array
    {
        $fmt = $format === 'cd' ? '/\bcds?\b|compact disc/i'
            : ($format === 'cassette' ? '/cassette|\btapes?\b/i' : '/vinyl|\blps?\b/i');
        $out = [];
        foreach (Category::where('business_id', $business_id)->where('category_type', 'product')->get(['id', 'name']) as $c) {
            if (stripos($c->name, $condition) !== false && preg_match($fmt, $c->name) && ($format === 'cassette' || stripos($c->name, 'cassette') === false)) {
                $out[(int) $c->id] = $c->name;
            }
        }
        return $out;
    }

    /**
     * @param string $format 'vinyl' | 'cd' | 'cassette'
     * @param string|null $since override "last order" date (Y-m-d)
     */
    /** Backtest: pretend it's this date (no bin counts, no logged orders). */
    protected $asOf = null;
    public $blankOverride = null;
    /** Reasons that also get auto-ordered when the ERP shows none left. */
    public $autoExtra = [];
    protected $format = 'vinyl';

    protected function now(): Carbon
    {
        return $this->asOf ? $this->asOf->copy()->setTime(23, 59, 59) : Carbon::now();
    }

    /** Section count mode: also list every in-stock title in this genre (Sarah 10/13). */
    public $countSection = null;

    public function build(int $business_id, int $locationId, string $format, ?string $since = null, ?string $asOf = null): array
    {
        $this->asOf = $asOf ? Carbon::parse($asOf)->startOfDay() : null;
        $state = $this->loadState($business_id);
        if ($this->asOf) {
            $state['counts'] = [];
            $state['orders'] = [];
        }
        if ($this->blankOverride) $state['settings']['blank_count'] = $this->blankOverride;
        $s = $state['settings'];
        $label = $format === 'cd' ? 'CD' : ($format === 'cassette' ? 'Cassette' : 'Vinyl');
        $this->format = $format;
        $sealedNames = $this->categoryIds($business_id, 'sealed', $format);
        $usedNames = $this->categoryIds($business_id, 'used', $format);
        $sealedCats = array_keys($sealedNames);
        $usedCats = array_keys($usedNames);
        $today = $this->asOf ? $this->asOf->copy() : Carbon::today();
        $yearStart = $today->copy()->startOfYear();
        $monthsElapsed = max(1.0, $yearStart->diffInDays($today) / 30.4);

        // Last order: the newest order marked placed here, else the newest
        // distributor purchase for this store + format, else 7 days ago.
        $orders = $this->asOf ? [] : $this->ordersFor($business_id, $locationId, $format);
        $lastOrder = $orders[0] ?? null;
        $sinceSource = 'order marked placed on this page';
        if ($since) {
            $sinceDate = Carbon::parse($since)->startOfDay();
            $sinceSource = 'picked by hand';
        } elseif ($lastOrder) {
            $sinceDate = Carbon::parse($lastOrder['at']);
        } else {
            $last = $this->lastDistributorPurchase($business_id, $locationId, $sealedCats);
            if ($last) {
                $sinceDate = Carbon::parse($last);
                $sinceSource = 'last distributor purchase in the ERP';
            } else {
                $sinceDate = $today->copy()->subDays(7);
                $sinceSource = 'default, 7 days ago';
            }
        }

        // ---- sales by product per day, this year, sealed, this store
        $daily = DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->join('variations as v', 'v.id', '=', 'tsl.variation_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('t.business_id', $business_id)
            ->where('t.type', 'sell')->where('t.status', 'final')
            ->where('t.location_id', $locationId)
            ->whereIn('p.category_id', $sealedCats ?: [0])
            ->where('t.transaction_date', '>=', $yearStart->toDateTimeString())
            ->where('t.transaction_date', '<=', $this->now()->toDateTimeString())
            ->groupBy('p.id', DB::raw('DATE(t.transaction_date)'))
            ->select('p.id as pid', DB::raw('DATE(t.transaction_date) as d'), DB::raw('MAX(t.transaction_date) as last_at'),
                DB::raw('SUM(tsl.quantity - tsl.quantity_returned) as qty'))
            ->get();

        $agg = [];
        $tenAgo = $today->copy()->subDays(10)->toDateString();
        foreach ($daily as $r) {
            $q = (float) $r->qty;
            if ($q <= 0) continue;
            $pid = (int) $r->pid;
            $a = $agg[$pid] ?? ['ytd' => 0, 'd10' => 0, 'since' => 0, 'months' => [], 'dates' => [], 'last' => null];
            $a['ytd'] += $q;
            if ($r->d >= $tenAgo) $a['d10'] += $q;
            if ($r->last_at >= $sinceDate->toDateTimeString()) $a['since'] += $q;
            $a['months'][substr($r->d, 0, 7)] = true;
            $a['dates'][] = $r->d;
            $a['daily'][$r->d] = ($a['daily'][$r->d] ?? 0) + $q;
            if ($a['last'] === null || $r->d > $a['last']) $a['last'] = $r->d;
            $agg[$pid] = $a;
        }

        // Manual items: sales rung at the register with a typed-in name instead
        // of a scanned product. Count them toward the matching album when we
        // have it; otherwise list them so they still get reordered (Sarah 10/13).
        $manualUnmatched = [];
        $manual = DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->where('t.business_id', $business_id)->where('t.type', 'sell')->where('t.status', 'final')
            ->where('t.location_id', $locationId)
            ->where('t.transaction_date', '>=', $yearStart->toDateTimeString())
            ->where('t.transaction_date', '<=', $this->now()->toDateTimeString())
            ->where(function ($w) { $w->whereNull('tsl.product_id')->orWhere('tsl.product_id', 0); })
            ->whereNotNull('tsl.product_name')
            ->whereIn('tsl.category_id', $sealedCats ?: [0])
            ->groupBy('tsl.product_name', 'tsl.product_artist', DB::raw('DATE(t.transaction_date)'))
            ->select('tsl.product_name as name', 'tsl.product_artist as artist', DB::raw('DATE(t.transaction_date) as d'),
                DB::raw('MAX(t.transaction_date) as last_at'), DB::raw('SUM(tsl.quantity - tsl.quantity_returned) as qty'))
            ->get();
        if ($manual->count()) {
            $keyToPid = [];
            foreach (DB::table('products')->where('business_id', $business_id)->whereIn('category_id', $sealedCats ?: [0])
                ->select('id', 'name', 'product_custom_field1 as artist')->get() as $p) {
                foreach ([$this->albumKey($p->artist, $p->name), $this->albumKey(null, $p->name)] as $k) {
                    if ($k !== '' && strpos($k, '|') > 0 && !isset($keyToPid[$k])) $keyToPid[$k] = (int) $p->id;
                }
            }
            foreach ($manual as $r) {
                $q = (float) $r->qty;
                if ($q <= 0) continue;
                $k1 = $this->albumKey($r->artist, $r->name);
                $k2 = $this->albumKey(null, $r->name);
                $pid = $keyToPid[$k1] ?? ($keyToPid[$k2] ?? null);
                $isSince = $r->last_at >= $sinceDate->toDateTimeString();
                if ($pid) {
                    $a = $agg[$pid] ?? ['ytd' => 0, 'd10' => 0, 'since' => 0, 'months' => [], 'dates' => [], 'last' => null];
                } else {
                    $mk = $k1 !== '' ? $k1 : mb_strtolower(trim($r->name));
                    $a = $manualUnmatched[$mk] ?? ['ytd' => 0, 'd10' => 0, 'since' => 0, 'months' => [], 'dates' => [], 'last' => null,
                        'name' => trim((string) $r->name), 'artist' => trim((string) $r->artist)];
                }
                $a['ytd'] += $q;
                if ($r->d >= $tenAgo) $a['d10'] += $q;
                if ($isSince) $a['since'] += $q;
                $a['months'][substr($r->d, 0, 7)] = true;
                $a['dates'][] = $r->d;
                $a['daily'][$r->d] = ($a['daily'][$r->d] ?? 0) + $q;
                if ($a['last'] === null || $r->d > $a['last']) $a['last'] = $r->d;
                if ($pid) $agg[$pid] = $a; else $manualUnmatched[$mk] = $a;
            }
        }

        $abcData = $this->abc->load() ?: [];
        $locClass = $abcData['location_map'][$locationId] ?? $abcData['location_map'][(string) $locationId] ?? [];
        $abcxyz = $this->abc->loadAbcXyzMap();

        // Last year's sales here, and this year's sales at the other store(s):
        // Jon reorders from both (backtest 10/8: ~45 last-year titles and ~30
        // Pico vinyl titles per order that this store hadn't sold this year).
        $lastYear = $this->soldByProduct($business_id, $sealedCats, function ($q) use ($locationId, $yearStart) {
            $q->where('t.location_id', $locationId)
                ->where('t.transaction_date', '>=', $yearStart->copy()->subYear()->toDateTimeString())
                ->where('t.transaction_date', '<', $yearStart->toDateTimeString());
        });
        $otherStore = $this->soldByProduct($business_id, $sealedCats, function ($q) use ($locationId, $yearStart) {
            $q->where('t.location_id', '!=', $locationId)
                ->where('t.transaction_date', '>=', $yearStart->toDateTimeString())
                ->where('t.transaction_date', '<=', $this->now()->toDateTimeString());
        });

        // Candidates: anything sold this year + every A-grade sealed title here
        // + 2+ sold here last year + 2+ sold at the other store this year.
        $pids = array_keys($agg);
        foreach ($lastYear as $pid => $q) if ($q >= 2) $pids[] = $pid;
        foreach ($otherStore as $pid => $q) if ($q >= 2) $pids[] = $pid;
        // Counting a whole section: every title the ERP thinks is in those bins,
        // not just what sold, so missing/stolen/misfiled copies show up.
        if ($this->countSection) {
            $want = $this->genre($this->countSection);
            $subIds = [];
            foreach (Category::where('business_id', $business_id)->get(['id', 'name']) as $c) {
                if ($this->genre($c->name) === $want) $subIds[] = (int) $c->id;
            }
            $q = DB::table('products as p')
                ->join('variations as v', 'v.product_id', '=', 'p.id')
                ->join('variation_location_details as vld', 'vld.variation_id', '=', 'v.id')
                ->where('p.business_id', $business_id)->whereIn('p.category_id', $sealedCats ?: [0])
                ->where('vld.location_id', $locationId)->where('vld.qty_available', '>', 0);
            if ($want === 'No genre') {
                $q->where(function ($w) { $w->whereNull('p.sub_category_id')->orWhere('p.sub_category_id', 0); });
            } else {
                $q->whereIn('p.sub_category_id', $subIds ?: [0]);
            }
            foreach ($q->distinct()->pluck('p.id') as $pid) $pids[] = (int) $pid;
        }
        foreach ($locClass as $pid => $cls) {
            if ($cls === 'A') $pids[] = (int) $pid;
        }
        $pids = array_values(array_unique(array_map('intval', $pids)));

        $meta = $this->productMeta($business_id, $pids, $sealedCats);
        $pids = array_keys($meta); // drops A-grades that aren't sealed $label
        $erpStock = $this->stockByProduct($business_id, $locationId, $pids);
        $sellDays = $this->daysToSell($business_id, $locationId, $pids);
        $onOrder = $this->asOf ? [] : $this->onOrder($business_id, $locationId, $format, $orders, $pids, $state);

        // One row per album, like Clarissa's sheet: the same title is often
        // in the ERP several times (manual entry, alternate cover, typo).
        // Pool their sales, stock and orders under the copy with a barcode
        // that sells best, so a title isn't under-ordered across 3 rows.
        $byKey = [];
        foreach ($pids as $pid) {
            $k = $this->albumKey($meta[$pid]->artist, $meta[$pid]->name);
            $byKey[$k === '' ? 'pid:' . $pid : $k][] = $pid;
        }
        // Rows with no artist join the one keyed album with that title.
        $byTitle = [];
        foreach (array_keys($byKey) as $k) {
            if (strpos($k, '|') !== false && strpos($k, '|') > 0) $byTitle[substr($k, strpos($k, '|'))][] = $k;
        }
        foreach (array_keys($byKey) as $k) {
            if (strpos($k, '|') === 0 && count($byTitle[$k] ?? []) === 1) {
                $byKey[$byTitle[$k][0]] = array_merge($byKey[$byTitle[$k][0]], $byKey[$k]);
                unset($byKey[$k]);
            }
        }
        $rank = ['A' => 3, 'B' => 2, 'C' => 1];
        $members = [];
        foreach ($byKey as $group) {
            usort($group, function ($x, $y) use ($meta, $agg) {
                return [!empty($meta[$y]->upc), $agg[$y]['ytd'] ?? 0] <=> [!empty($meta[$x]->upc), $agg[$x]['ytd'] ?? 0];
            });
            $primary = $group[0];
            $members[$primary] = $group;
            $ly = 0; $os = 0;
            foreach ($group as $g) { $ly += $lastYear[$g] ?? 0; $os += $otherStore[$g] ?? 0; }
            $lastYear[$primary] = $ly;
            $otherStore[$primary] = $os;
            if (count($group) === 1) continue;
            $m = ['ytd' => 0, 'd10' => 0, 'since' => 0, 'months' => [], 'dates' => [], 'last' => null, 'daily' => []];
            $sd = ['sum' => 0, 'n' => 0, 'sold' => 0, 'purchased' => 0];
            foreach ($group as $g) {
                $a = $agg[$g] ?? null;
                if ($a) {
                    foreach (['ytd', 'd10', 'since'] as $f) $m[$f] += $a[$f];
                    $m['months'] += $a['months'];
                    foreach ($a['daily'] ?? [] as $d => $q) $m['daily'][$d] = ($m['daily'][$d] ?? 0) + $q;
                    if ($a['last'] && $a['last'] > $m['last']) $m['last'] = $a['last'];
                }
                if ($g !== $primary) {
                    $erpStock[$primary] = ($erpStock[$primary] ?? 0) + ($erpStock[$g] ?? 0);
                    $onOrder[$primary] = ($onOrder[$primary] ?? 0) + ($onOrder[$g] ?? 0);
                    $cg = $locClass[$g] ?? '';
                    if (($rank[$cg] ?? 0) > ($rank[$locClass[$primary] ?? ''] ?? 0)) {
                        $locClass[$primary] = $cg;
                        $abcxyz[$primary] = $abcxyz[$g] ?? ($abcxyz[$primary] ?? '');
                    }
                }
                if (isset($sellDays[$g])) {
                    if ($sellDays[$g]['avg'] !== null) {
                        $sd['sum'] += $sellDays[$g]['avg'] * $sellDays[$g]['sold'];
                        $sd['n'] += $sellDays[$g]['sold'];
                    }
                    $sd['sold'] += $sellDays[$g]['sold'];
                    $sd['purchased'] += $sellDays[$g]['purchased'];
                }
            }
            $m['dates'] = array_keys($m['daily']);
            $agg[$primary] = $m;
            $sellDays[$primary] = ['avg' => $sd['n'] ? round($sd['sum'] / $sd['n']) : null, 'sold' => $sd['sold'], 'purchased' => $sd['purchased']];
        }
        $pids = array_keys($members);

        $cover = (float) ($s['cover_months_' . $format] ?? $s['cover_months_vinyl']);
        $rows = [];
        foreach ($pids as $pid) {
            $m = $meta[$pid];
            $a = $agg[$pid] ?? ['ytd' => 0, 'd10' => 0, 'since' => 0, 'months' => [], 'dates' => [], 'last' => null];
            $abcCls = $locClass[$pid] ?? $locClass[(string) $pid] ?? '';
            $xyz = substr($abcxyz[$pid] ?? '', 1, 1);
            $grade = $abcCls . $xyz;

            // A hot 10 days raises the pace; a quiet 10 days (often because it
            // was sold out) never drops it below this year's monthly average.
            $monthly = max($a['ytd'] / $monthsElapsed, $s['pace_weight_recent'] * ($a['d10'] / 10 * 30)
                + (1 - $s['pace_weight_recent']) * ($a['ytd'] / $monthsElapsed));
            // Sold out (Sarah 10/15): with none here and no sale in the last
            // 10 days, the empty weeks aren't slow sales. Pace = this year's
            // sales over the months up to the last sale.
            $cnt = $state['counts'][$locationId . ':' . $pid] ?? null;
            $haveNow = $cnt && Carbon::parse($cnt['at'])->gt(Carbon::now()->subDays((int) $s['count_fresh_days'])) ? (int) $cnt['qty'] : (int) ($erpStock[$pid] ?? 0);
            if ($haveNow <= 0 && $a['last'] && $a['last'] < $tenAgo) {
                $monthly = max($monthly, $a['ytd'] / max(1.0, $yearStart->diffInDays(Carbon::parse($a['last'])) / 30.4));
            }
            $factor = ($s['abc_factor'][$abcCls] ?? 1.0) * ($s['xyz_factor'][$xyz] ?? 1.0);
            $suggested = (int) ceil(round($monthly * $cover * $factor, 2));
            $isCore = $grade === 'AX' || ($a['ytd'] >= 5 && count($a['months']) >= 3) || $a['ytd'] >= 8;
            if ($suggested < 1 && ($a['ytd'] > 0 || $isCore)) $suggested = 1;
            // One copy of a proven seller = an empty bin after the first sale
            // until the next order lands (Bieber/Beyonce, Sarah 11/2).
            if ($isCore) $suggested = max($suggested, (int) $s['core_min_qty']);
            $suggested = min($suggested, (int) $s['max_line_qty']);

            // Overdue: no sale for longer than max(14 days, 2x its usual gap).
            $gap = null;
            $dates = $a['dates'];
            sort($dates);
            if (count($dates) >= 2) {
                $gap = Carbon::parse($dates[0])->diffInDays(Carbon::parse(end($dates))) / (count($dates) - 1);
            }
            $daysSinceSale = $a['last'] ? Carbon::parse($a['last'])->diffInDays($today) : null;
            $overdue = $isCore && $daysSinceSale !== null && $daysSinceSale > max(14, 2 * ($gap ?? 7));

            $sd = $sellDays[$pid] ?? null;
            $boughtOnceFast = $sd && $sd['purchased'] <= 1 && $sd['sold'] >= 1
                && $sd['avg'] !== null && $sd['avg'] < $s['bought_once_days'];

            $why = [];
            if ($a['since'] > 0) $why[] = 'sold';
            if ($isCore && $a['since'] == 0) $why[] = 'core';
            if ($overdue) $why[] = 'overdue';
            if ($boughtOnceFast) $why[] = 'once';
            $ly = (float) ($lastYear[$pid] ?? 0);
            $os = (float) ($otherStore[$pid] ?? 0);
            if ($a['ytd'] == 0 && $ly >= 2) $why[] = 'lastyear';
            if ($a['ytd'] == 0 && $os >= 2) $why[] = 'otherstore';
            if (empty($why)) $why[] = 'other';
            if ($suggested < 1 && ($ly >= 2 || $os >= 2)) $suggested = 1;

            $cost = (float) ($m->cost ?? 0);
            $cantOrder = null;
            if ($cost > 0 && $cost < 0.5) $cantOrder = 'walk-in buy';
            elseif (!$m->upc) $cantOrder = 'no barcode';

            $rows[] = $this->finishRow([
                'product_id' => $pid,
                'product_ids' => $members[$pid],
                'merged' => count($members[$pid]) > 1 ? array_values(array_unique(array_map(function ($g) use ($meta) { return $meta[$g]->name; }, $members[$pid]))) : [],
                'genre' => $this->genre($m->genre),
                'artist' => $m->artist,
                'title' => $m->name,
                'upc' => $m->upc,
                'sku' => $m->sku,
                'grade' => $grade,
                'why' => $why,
                'sold_since' => $a['since'],
                'sold_10d' => $a['d10'],
                'sold_ytd' => $a['ytd'],
                'months_sold' => count($a['months']),
                'sold_last_year' => $ly,
                'sold_other_store' => $os,
                'avg_days_to_sell' => $sd['avg'] ?? null,
                'last_sold' => $a['last'],
                'days_since_sale' => $daysSinceSale,
                'erp_stock' => $erpStock[$pid] ?? 0,
                'on_order' => $onOrder[$pid] ?? 0,
                'suggested' => $suggested,
                'core' => $isCore,
                'cant_order' => $cantOrder,
                'erp_cost' => $cost ?: null,
                'used_note' => null,
                'daily' => $a['daily'] ?? [],
            ], $business_id, $locationId, $state, $m->category_name);
        }

        // ---- manual-item titles we have no product for: still reorder what sold
        foreach ($manualUnmatched as $m) {
            if ($m['since'] <= 0 && $m['ytd'] < 2) continue;
            $sug = max(1, (int) ceil(($m['ytd'] / $monthsElapsed) * $cover));
            $rows[] = $this->finishRow([
                'product_id' => null,
                'product_ids' => [],
                'genre' => 'No genre',
                'artist' => $m['artist'],
                'title' => $m['name'],
                'upc' => null, 'sku' => null, 'grade' => '',
                'why' => $m['since'] > 0 ? ['sold'] : ['other'],
                'sold_since' => $m['since'], 'sold_10d' => $m['d10'], 'sold_ytd' => $m['ytd'], 'months_sold' => count($m['months']),
                'sold_last_year' => 0, 'sold_other_store' => 0,
                'avg_days_to_sell' => null, 'last_sold' => $m['last'],
                'days_since_sale' => $m['last'] ? Carbon::parse($m['last'])->diffInDays($today) : null,
                'erp_stock' => 0, 'on_order' => 0, 'suggested' => min($sug, (int) $s['max_line_qty']),
                'cant_order' => 'not at a distributor',
                'erp_cost' => null,
                'used_note' => 'Rung as a manual item, no product in the ERP',
                'daily' => [],
            ], $business_id, $locationId, $state, 'Sealed ' . $label);
        }

        // ---- used titles selling fast -> buy sealed (title level)
        foreach ($this->usedToSealed($business_id, $locationId, $usedCats, $s, $meta, $rows, $format) as $u) {
            $rows[] = $this->finishRow($u, $business_id, $locationId, $state, 'Sealed ' . $label);
        }

        usort($rows, function ($x, $y) {
            return [$x['genre'], mb_strtolower($x['artist'] ?: $x['title']), mb_strtolower($x['title'])]
                <=> [$y['genre'], mb_strtolower($y['artist'] ?: $y['title']), mb_strtolower($y['title'])];
        });

        return [
            'rows' => $rows,
            'since' => $sinceDate,
            'since_source' => $sinceSource,
            'orders' => array_slice($orders, 0, 8),
            'settings' => $s,
            'abc_loaded' => !empty($locClass),
            'categories' => array_merge(array_values($sealedNames), array_values($usedNames)),
        ];
    }

    /**
     * Everything that isn't sealed vinyl/CD/cassette (apparel, toys, cards,
     * books, DVDs, posters, used music...): per category, what sold in the
     * last 90 days, what the ERP thinks is on hand, and whether that stock
     * looks believable. Plus each category's top sellers.
     */
    /** Comic series, same families as Clarissa's 10/12 order sheet. First match wins. */
    const COMIC_FAMILIES = [
        // DC series Clarissa asked for on 10/14 (popular or several issues).
        // Listed first so they win over the wider Batman / Justice League groups.
        'Cosmic Boy' => 'cosmic boy',
        'COPS' => '\\bcops\\b',
        'Creature Commandos' => 'creature commandos',
        'Demon Knights' => 'demon knights',
        'Final Crisis' => 'final crisis',
        'The Fury of Firestorm' => 'firestorm',
        'Green Arrow' => 'green arrow',
        'Infinity Inc.' => 'infinity,? inc',
        'Kobalt' => 'kobalt',
        'Outlaws' => 'outlaws',
        'Peacemaker' => 'peacemaker',
        'Primal Force' => 'primal force',
        'The Ray' => '\\bthe ray\\b',
        'Secret Six' => 'secret six',
        'The Shadow' => '\\bthe shadow\\b',
        'Teen Titans' => 'teen titans',
        'Year of the Villain' => 'year of the villain',
        'Young Heroes In Love' => 'young heroes in love',
        // Image / indie series and publishers (Clarissa 10/14).
        'WildCATS' => 'wild ?c\\.?a\\.?t\\.?s',
        'Cyberforce' => 'cyber ?force',
        'Deathblow' => 'deathblow',
        'G.I. Joe' => 'g\\.? ?i\\.? joe',
        'Virgin Comics' => 'virgin comics',
        'Vault Comics' => 'vault comics',
        'Valiant Comics' => 'valiant',
        'Dark Horse' => 'dark horse|hellboy',
        'Eclipse Comics' => 'eclipse comics',
        'Spider-Man' => 'spider|venom|carnage|miles morales',
        'Batman' => 'batman|joker|gotham|robin|harley quinn|nightwing|catwoman',
        'Superman' => 'superman|action comics|supergirl',
        'X-Men' => 'x-men|xmen|x men|uncanny|beast|cyclops|storm|mutant',
        'Wolverine' => 'wolverine|logan',
        'Hulk' => 'hulk',
        'Avengers & solo heroes' => 'avengers|captain america|iron man|thor\b|black panther|hawkeye|black widow|ant-man|captain marvel|moon knight|black knight',
        'Deadpool' => 'deadpool',
        'Daredevil' => 'daredevil',
        'Punisher' => 'punisher',
        'Fantastic Four' => 'fantastic four',
        'Doom' => '\bdoom\b',
        'Silver Surfer / What If' => 'silver surfer|galactus|what if',
        'Ghost Rider' => 'ghost rider',
        'Werewolf by Night' => 'werewolf',
        'Conan' => 'conan',
        'Flash' => 'flash',
        'Justice League / DC' => 'justice league|aquaman|bloodsport|creature commandos|\bdc\b|teen titans|suicide squad',
        'Wonder Woman' => 'wonder ?woman',
        'Green Lantern' => 'green lantern',
        'Sandman / Vertigo' => 'sandman|vertigo|animal man|deadman|ragman|hellblazer|swamp thing',
        'Spawn' => 'spawn|violator',
        'Star Wars' => 'star wars|aphra|empire strikes',
        'Star Trek' => 'star trek',
        'Godzilla' => 'godzilla',
        'Cartoon & kids' => 'looney|sonic|spongebob|bongo|simpsons|archie|scooby',
        'Predator / Aliens' => 'predator|alien',
        'Pokemon' => 'pokemon|pikachu',
        'Manga' => 'manga|naruto|shonen|devilman|one piece|dragon ball|jojo|berserk|chainsaw',
        // Count-only rows (nothing in the ERP matches these by name).
        'DC - Other' => '^\\b$',
        'Image - Other' => '^\\b$',
    ];

    const MAGAZINE_FAMILIES = [
        'Playboy' => 'playboy',
        'Rolling Stone' => 'rolling stone',
        'Mad' => '\bmad\b',
        'National Geographic' => 'national geographic|nat geo',
        'Sports Illustrated' => 'sports illustrated',
        'Time / Life' => '\btime\b|\blife\b',
        // Magazines Clarissa counts on their own (10/14); before Music magazines so they win.
        'Rock City' => 'rock city',
        'Skratch' => 'skratch',
        'Pulse' => '\\bpulse\\b',
        'Downbeat' => 'down ?beat',
        'People' => '\\bpeople\\b',
        'XXL' => '\\bxxl\\b',
        'Ebony' => 'ebony',
        'Jet' => '\\bjet\\b',
        'Entertainment Weekly' => 'entertainment',
        "Men's Journal" => "men'?s journal",
        'Variety' => '\\bvariety\\b',
        'Mojo / Uncut' => '\\bmojo\\b|\\buncut\\b',
        'Spin' => '\\bspin\\b',
        'BAM' => '\\bbam\\b',
        'Music magazines' => 'spin|billboard|kerrang|guitar|mojo|creem|vibe|the source|xxl|rap pages',
    ];

    protected function familyOf(string $name, array $families): ?string
    {
        $n = mb_strtolower($name);
        foreach ($families as $fam => $re) {
            if (preg_match('/' . $re . '/u', $n)) return $fam;
        }
        return null;
    }

    /**
     * Comics + magazines by series (Sarah 10/13: put Clarissa's comics/mags
     * order sheet on the reorder page). Comics live mostly in "Books" and are
     * rung under loose names ("spiderman comic"), so group by name keywords.
     * A Books item counts as a comic only if it matches a series, says
     * "comic", or has an issue number (#12).
     */
    public function comicsAndMagazines(int $business_id, int $locationId, ?float $coverWeeks = null): array
    {
        $coverWeeks = $coverWeeks ?? (float) $this->loadState($business_id)['settings']['cover_weeks_comics'];
        $cats = Category::where('business_id', $business_id)->where('category_type', 'product')->where('parent_id', 0)
            ->where(function ($q) { $q->where('name', 'like', '%book%')->orWhere('name', 'like', '%comic%')->orWhere('name', 'like', '%magazine%'); })
            ->pluck('name', 'id')->all();
        if (empty($cats)) return ['comics' => [], 'magazines' => []];
        $days = 90;
        $start = Carbon::now()->subDays($days)->toDateTimeString();

        $allCats = Category::where('business_id', $business_id)->pluck('name', 'id')->all();
        $classify = function ($name, $catName, $subName = '') {
            $isMag = stripos($catName, 'magazine') !== false || stripos($subName, 'magazine') !== false;
            if ($isMag) return ['magazines', $this->familyOf($name, self::MAGAZINE_FAMILIES) ?: 'Other magazines'];
            $fam = $this->familyOf($name, self::COMIC_FAMILIES);
            if ($fam) return ['comics', $fam];
            if (stripos($catName, 'comic') !== false || stripos($subName, 'comic') !== false || preg_match('/comic|#\s*\d/i', $name)) return ['comics', 'Other comics'];
            return [null, null]; // a regular book
        };

        $out = ['comics' => [], 'magazines' => []];
        $bump = function ($type, $fam) use (&$out) {
            if (!isset($out[$type][$fam])) {
                $out[$type][$fam] = ['family' => $fam, 'sold' => 0, 'revenue' => 0, 'stock' => 0, 'titles' => [], 'last' => null];
            }
        };

        $sales = DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->join('variations as v', 'v.id', '=', 'tsl.variation_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('t.business_id', $business_id)->where('t.type', 'sell')->where('t.status', 'final')
            ->where('t.location_id', $locationId)->where('t.transaction_date', '>=', $start)
            ->whereIn('p.category_id', array_keys($cats))
            ->groupBy('p.id')
            ->select('p.name', 'p.category_id', 'p.sub_category_id', DB::raw('SUM(tsl.quantity - tsl.quantity_returned) as qty'),
                DB::raw('SUM((tsl.quantity - tsl.quantity_returned) * tsl.unit_price_inc_tax) as rev'), DB::raw('MAX(t.transaction_date) as last_at'))
            ->get();
        // Manual items rung at the register (no product, name typed in): about
        // half of comic sales (Clarissa's 10/12 sheet: 44 of 82 Spider-Man).
        $sales = $sales->concat($this->manualLines($business_id, $locationId, array_keys($cats), $start, false));
        foreach ($sales as $r) {
            [$type, $fam] = $classify((string) $r->name, $cats[$r->category_id] ?? '', $allCats[$r->sub_category_id] ?? '');
            if (!$type || (float) $r->qty <= 0) continue;
            $bump($type, $fam);
            $f = &$out[$type][$fam];
            $f['sold'] += (float) $r->qty;
            $f['revenue'] += (float) $r->rev;
            $f['titles'][trim((string) $r->name)] = ($f['titles'][trim((string) $r->name)] ?? 0) + (float) $r->qty;
            if ($r->last_at > $f['last']) $f['last'] = $r->last_at;
            unset($f);
        }

        // This year: total sold, $, and the days things sold on (for speed).
        $ytd = DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->join('variations as v', 'v.id', '=', 'tsl.variation_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('t.business_id', $business_id)->where('t.type', 'sell')->where('t.status', 'final')
            ->where('t.location_id', $locationId)->where('t.transaction_date', '>=', Carbon::now()->startOfYear()->toDateTimeString())
            ->whereIn('p.category_id', array_keys($cats))
            ->groupBy('p.id', DB::raw('DATE(t.transaction_date)'))
            ->select('p.name', 'p.category_id', 'p.sub_category_id', DB::raw('DATE(t.transaction_date) as d'),
                DB::raw('SUM(tsl.quantity - tsl.quantity_returned) as qty'),
                DB::raw('SUM((tsl.quantity - tsl.quantity_returned) * tsl.unit_price_inc_tax) as rev'))
            ->get();
        $ytd = $ytd->concat($this->manualLines($business_id, $locationId, array_keys($cats), Carbon::now()->startOfYear()->toDateTimeString(), true));
        $dates = [];
        foreach ($ytd as $r) {
            [$type, $fam] = $classify((string) $r->name, $cats[$r->category_id] ?? '', $allCats[$r->sub_category_id] ?? '');
            if (!$type || (float) $r->qty <= 0) continue;
            $bump($type, $fam);
            $out[$type][$fam]['sold_ytd'] = ($out[$type][$fam]['sold_ytd'] ?? 0) + (float) $r->qty;
            if (!empty($r->manual)) $out[$type][$fam]['manual_ytd'] = ($out[$type][$fam]['manual_ytd'] ?? 0) + (float) $r->qty;
            $out[$type][$fam]['revenue_ytd'] = ($out[$type][$fam]['revenue_ytd'] ?? 0) + (float) $r->rev;
            $dates[$type][$fam][$r->d] = ($dates[$type][$fam][$r->d] ?? 0) + (float) $r->qty;
            if ($r->d > ($out[$type][$fam]['last'] ?? '')) $out[$type][$fam]['last'] = $r->d;
        }

        // Days to sell (bought -> sold) and cost, for scanned items: Clarissa's
        // sheet sets Fast / Staple / Mid from this.
        $dts = DB::table('transaction_sell_lines_purchase_lines as tslp')
            ->join('transaction_sell_lines as sl', 'sl.id', '=', 'tslp.sell_line_id')
            ->join('transactions as sale', 'sale.id', '=', 'sl.transaction_id')
            ->join('purchase_lines as pl', 'pl.id', '=', 'tslp.purchase_line_id')
            ->join('transactions as pur', 'pur.id', '=', 'pl.transaction_id')
            ->join('variations as v', 'v.id', '=', 'sl.variation_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('sale.business_id', $business_id)->where('sale.type', 'sell')->where('sale.status', 'final')
            ->where('sale.location_id', $locationId)->where('sale.transaction_date', '>=', Carbon::now()->startOfYear()->toDateTimeString())
            ->whereIn('p.category_id', array_keys($cats))
            ->select('p.name', 'p.category_id', 'p.sub_category_id', 'pl.purchase_price', 'tslp.quantity',
                DB::raw('GREATEST(DATEDIFF(sale.transaction_date, pur.transaction_date), 0) as days'))
            ->get();
        $dtsAcc = [];
        foreach ($dts as $r) {
            [$type, $fam] = $classify((string) $r->name, $cats[$r->category_id] ?? '', $allCats[$r->sub_category_id] ?? '');
            if (!$type || (float) $r->quantity <= 0) continue;
            $q = (float) $r->quantity;
            $a = $dtsAcc[$type][$fam] ?? ['q' => 0, 'days' => 0, 'cost' => 0, 'min' => null, 'max' => null];
            $a['q'] += $q;
            $a['days'] += $q * (int) $r->days;
            $a['cost'] += $q * (float) $r->purchase_price;
            $a['min'] = $a['min'] === null ? (int) $r->days : min($a['min'], (int) $r->days);
            $a['max'] = $a['max'] === null ? (int) $r->days : max($a['max'], (int) $r->days);
            $dtsAcc[$type][$fam] = $a;
        }

        $stock = DB::table('variation_location_details as vld')
            ->join('variations as v', 'v.id', '=', 'vld.variation_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('vld.location_id', $locationId)->where('vld.qty_available', '>', 0)
            ->where('p.business_id', $business_id)->whereIn('p.category_id', array_keys($cats))
            ->groupBy('p.id')
            ->select('p.name', 'p.category_id', 'p.sub_category_id', DB::raw('SUM(vld.qty_available) as q'))
            ->get();
        foreach ($stock as $r) {
            [$type, $fam] = $classify((string) $r->name, $cats[$r->category_id] ?? '', $allCats[$r->sub_category_id] ?? '');
            if (!$type) continue;
            $bump($type, $fam);
            $out[$type][$fam]['stock'] += (int) round((float) $r->q);
        }

        // Every series gets a row even with nothing in the ERP yet, so
        // Clarissa can type a count for a new series (Sarah 10/14).
        foreach (array_keys(self::COMIC_FAMILIES) as $fam) $bump('comics', $fam);
        foreach (array_keys(self::MAGAZINE_FAMILIES) as $fam) $bump('magazines', $fam);

        $state = $this->loadState($business_id);
        foreach ($out as $type => &$fams) {
            foreach ($fams as $fam => &$f) {
                $f['sold_ytd'] = $f['sold_ytd'] ?? 0;
                // Pace = the faster of the last 90 days and this year so far
                // (Sarah 10/14: comics went a long time between orders, so
                // empty bins made the last 90 days look slow).
                $c = $state['family_counts'][$locationId][$type . ':' . $fam] ?? null;
                $f['count'] = $c ? (int) $c['qty'] : null;
                $f['count_at'] = $c['at'] ?? null;
                $have = $f['count'] !== null ? $f['count'] : $f['stock'];
                $lo = $state['last_orders'][$locationId]['comics:' . $type . ':' . $fam]['date'] ?? null;
                $f['last_order'] = $lo;
                $f['daily'] = $dates[$type][$fam] ?? [];
                $f['sold_since'] = null;
                if ($lo) {
                    $f['sold_since'] = 0;
                    foreach ($f['daily'] as $d => $q) if ($d >= $lo) $f['sold_since'] += $q;
                }
                // Sold out (Sarah 10/15: "if something says 0, we might have
                // sold out a long time ago"): nothing to sell after the last
                // sale, so measure the pace only up to it.
                $lastSale = $f['last'] ? substr($f['last'], 0, 10) : null;
                $f['sold_out'] = $have <= 0 && $lastSale !== null;
                $until = $f['sold_out'] ? Carbon::parse($lastSale) : Carbon::today();
                $weeks90 = max(1, Carbon::now()->subDays($days)->startOfDay()->diffInDays($until, false) / 7);
                $weeksYtd = max(1, Carbon::now()->startOfYear()->diffInDays($until, false) / 7);
                $paces = [$f['sold'] / $weeks90, $f['sold_ytd'] / $weeksYtd];
                // Sold since Last Ordered, until it ran out.
                if ($f['sold_out'] && $lo && $lastSale > $lo) {
                    $paces[] = $f['sold_since'] / max(1, Carbon::parse($lo)->diffInDays(Carbon::parse($lastSale)) / 7);
                }
                $f['per_week'] = round(max($paces), 1);
                $f['revenue_ytd'] = $f['revenue_ytd'] ?? 0;
                // Speed like Clarissa's sheet: average days between sales this year.
                $d = array_keys($dates[$type][$fam] ?? []);
                sort($d);
                $f['days_between'] = count($d) >= 2
                    ? round(Carbon::parse($d[0])->diffInDays(Carbon::parse(end($d))) / (count($d) - 1), 1) : null;
                $dd = $dtsAcc[$type][$fam] ?? null;
                $f['scanned'] = $dd ? $dd['q'] : 0;
                $f['manual_ytd'] = $f['manual_ytd'] ?? 0;
                $f['days_to_sell'] = $dd && $dd['q'] > 0 ? round($dd['days'] / $dd['q'], 1) : null;
                $f['fastest'] = $dd['min'] ?? null;
                $f['slowest'] = $dd['max'] ?? null;
                $f['avg_cost'] = $dd && $dd['q'] > 0 ? round($dd['cost'] / $dd['q'], 2) : null;
                // Speed the way Clarissa's sheet does it: average days from bought to sold.
                $basis = $f['days_to_sell'] ?? $f['days_between'];
                $f['speed'] = $basis === null ? 'No data' : ($basis <= 15 ? 'Fast' : ($basis <= 50 ? 'Staple' : 'Mid'));
                $f['days_since'] = $f['last'] ? Carbon::parse($f['last'])->diffInDays(Carbon::today()) : null;
                $f['avg_price'] = $f['sold'] > 0 ? round($f['revenue'] / $f['sold'], 2) : null;
                // Enough to last until the next order ("We order every N weeks").
                $f['target'] = (int) ceil(round($f['per_week'] * $coverWeeks, 2));
                $f['order'] = max(0, $f['target'] - $have);
                arsort($f['titles']);
                $f['examples'] = implode('; ', array_slice(array_keys($f['titles']), 0, 4));
                unset($f['titles']);
            }
            unset($f);
            uasort($fams, function ($a, $b) { return $b['sold'] <=> $a['sold']; });
            $fams = array_values($fams);
        }
        unset($fams);
        return $out;
    }

    /** Manual sell lines (no product) in these categories, shaped like the product rows. */
    protected function manualLines(int $business_id, int $locationId, array $catIds, string $start, bool $byDay)
    {
        $q = DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->where('t.business_id', $business_id)->where('t.type', 'sell')->where('t.status', 'final')
            ->where('t.location_id', $locationId)->where('t.transaction_date', '>=', $start)
            ->where(function ($w) { $w->whereNull('tsl.product_id')->orWhere('tsl.product_id', 0); })
            ->whereNotNull('tsl.product_name')
            ->whereIn('tsl.category_id', $catIds ?: [0]);
        $sel = [DB::raw('1 as manual'), 'tsl.product_name as name', 'tsl.category_id', 'tsl.sub_category_id',
            DB::raw('SUM(tsl.quantity - tsl.quantity_returned) as qty'),
            DB::raw('SUM((tsl.quantity - tsl.quantity_returned) * tsl.unit_price_inc_tax) as rev')];
        if ($byDay) {
            $q->groupBy('tsl.product_name', 'tsl.category_id', 'tsl.sub_category_id', DB::raw('DATE(t.transaction_date)'));
            $sel[] = DB::raw('DATE(t.transaction_date) as d');
        } else {
            $q->groupBy('tsl.product_name', 'tsl.category_id', 'tsl.sub_category_id');
            $sel[] = DB::raw('MAX(t.transaction_date) as last_at');
        }
        return $q->select($sel)->get();
    }

    /** Website stock rule cutoff (see WebsiteStockRule). */
    public function saveWebsiteTrustedFrom(int $business_id, string $from): void
    {
        $state = $this->loadState($business_id);
        $state['website_trusted_from'] = $from;
        $this->saveState($business_id, $state);
    }

    public function saveFamilyCount(int $business_id, int $locationId, string $key, ?int $qty, string $by): void
    {
        $state = $this->loadState($business_id);
        if ($qty === null) {
            unset($state['family_counts'][$locationId][$key]);
        } else {
            $state['family_counts'][$locationId][$key] = ['qty' => max(0, $qty), 'at' => now()->toDateTimeString(), 'by' => $by];
        }
        $this->saveState($business_id, $state);
    }

    /**
     * "Last ordered" typed on a row (Sarah 10/15): that row counts sales from
     * this date instead of the page-wide last order. Key is per format, e.g.
     * vinyl:p123 or comics:comics:Batman. Null clears it.
     */
    public function saveLastOrder(int $business_id, int $locationId, string $key, ?string $date, string $by): void
    {
        $state = $this->loadState($business_id);
        if ($date === null) {
            unset($state['last_orders'][$locationId][$key]);
        } else {
            $state['last_orders'][$locationId][$key] = ['date' => $date, 'at' => now()->toDateTimeString(), 'by' => $by];
        }
        $this->saveState($business_id, $state);
    }

    /** "Submit count" on the comics page: who finished the count and when. */
    public function submitFamilyCount(int $business_id, int $locationId, string $by, int $n): array
    {
        $state = $this->loadState($business_id);
        $rec = ['at' => now()->toDateTimeString(), 'by' => $by, 'counted' => $n];
        $state['family_submits'][$locationId][] = $rec;
        $this->saveState($business_id, $state);
        return $rec;
    }

    public function otherAreas(int $business_id, int $locationId): array
    {
        $start = Carbon::now()->subDays(90)->toDateTimeString();
        $sealedMusic = array_keys($this->categoryIds($business_id, 'sealed', 'vinyl')
            + $this->categoryIds($business_id, 'sealed', 'cd') + $this->categoryIds($business_id, 'sealed', 'cassette'));
        $cats = Category::where('business_id', $business_id)->where('category_type', 'product')
            ->where('parent_id', 0)->whereNotIn('id', $sealedMusic ?: [0])->pluck('name', 'id')->all();
        if (empty($cats)) return [];

        $sales = DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->join('variations as v', 'v.id', '=', 'tsl.variation_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('t.business_id', $business_id)->where('t.type', 'sell')->where('t.status', 'final')
            ->where('t.location_id', $locationId)
            ->where('t.transaction_date', '>=', $start)
            ->whereIn('p.category_id', array_keys($cats))
            ->groupBy('p.id')
            ->select('p.id', 'p.category_id', 'p.name', 'p.product_custom_field1 as artist', DB::raw('MIN(v.sub_sku) as sku'),
                DB::raw('SUM(tsl.quantity - tsl.quantity_returned) as qty'),
                DB::raw('SUM((tsl.quantity - tsl.quantity_returned) * tsl.unit_price_inc_tax) as rev'),
                DB::raw('MAX(t.transaction_date) as last_at'))
            ->get();
        $stock = DB::table('variation_location_details as vld')
            ->join('variations as v', 'v.id', '=', 'vld.variation_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('vld.location_id', $locationId)
            ->where('p.business_id', $business_id)
            ->whereIn('p.category_id', array_keys($cats))
            ->groupBy('p.category_id')
            ->select('p.category_id', DB::raw('SUM(GREATEST(vld.qty_available,0)) as q'),
                DB::raw('SUM(CASE WHEN vld.qty_available > 0 THEN 1 ELSE 0 END) as titles'))
            ->get()->keyBy('category_id');
        $pidStock = [];
        $pids = $sales->pluck('id')->all();
        foreach (array_chunk($pids, 2000) as $chunk) {
            foreach (DB::table('variation_location_details as vld')->join('variations as v', 'v.id', '=', 'vld.variation_id')
                ->where('vld.location_id', $locationId)->whereIn('v.product_id', $chunk)
                ->groupBy('v.product_id')->select('v.product_id', DB::raw('SUM(vld.qty_available) as q'))->get() as $r) {
                $pidStock[(int) $r->product_id] = (int) round((float) $r->q);
            }
        }

        // Who we last bought each seller from (any store), to know where to reorder.
        $lastBuy = [];
        foreach (array_chunk($pids, 1000) as $chunk) {
            $rows = DB::table('purchase_lines as pl')
                ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
                ->join('variations as v', 'v.id', '=', 'pl.variation_id')
                ->leftJoin('contacts as c', 'c.id', '=', 't.contact_id')
                ->where('t.business_id', $business_id)->where('t.type', 'purchase')
                ->whereIn('v.product_id', $chunk)
                ->orderBy('t.transaction_date')
                ->select('v.product_id', 't.transaction_date', 't.ref_no', 't.id as tid', 'pl.purchase_price', 'pl.quantity',
                    'c.name', 'c.supplier_business_name')
                ->get();
            foreach ($rows as $r) {
                $lastBuy[(int) $r->product_id] = $r; // ordered by date: last one wins
            }
        }

        $out = [];
        foreach ($cats as $cid => $name) {
            $lines = $sales->where('category_id', $cid);
            $sold = (float) $lines->sum('qty');
            $onHand = (int) round((float) ($stock[$cid]->q ?? 0));
            if ($sold <= 0 && $onHand <= 0) continue;
            $weekly = $sold / 13;
            $weeks = $weekly > 0 ? $onHand / $weekly : null;
            $isUsed = stripos($name, 'used') !== false;
            if ($onHand >= 50 && ($weeks === null || $weeks > 104)) {
                $flag = ['wrong', 'Stock looks wrong: more than 2 years of sales on hand. Spot check it.'];
            } elseif ($sold > 0 && $weeks !== null && $weeks < 4) {
                $flag = ['low', 'Running low: under 4 weeks left.'];
            } else {
                $flag = ['ok', ''];
            }
            $top = [];
            foreach ($lines->sortByDesc('qty')->take(15) as $l) {
                $have = $pidStock[(int) $l->id] ?? 0;
                $top[] = [
                    'name' => trim(($l->artist ? $l->artist . ' / ' : '') . $l->name),
                    'sku' => $l->sku,
                    'sold' => (float) $l->qty,
                    'stock' => $have,
                    'last' => substr($l->last_at, 0, 10),
                    'restock' => !$isUsed && $have <= 0,
                    'supplier' => isset($lastBuy[(int) $l->id]) ? trim($lastBuy[(int) $l->id]->supplier_business_name ?: $lastBuy[(int) $l->id]->name) : null,
                    'supplier_cost' => isset($lastBuy[(int) $l->id]) ? round((float) $lastBuy[(int) $l->id]->purchase_price, 2) : null,
                    'supplier_qty' => isset($lastBuy[(int) $l->id]) ? (float) $lastBuy[(int) $l->id]->quantity : null,
                    'supplier_date' => isset($lastBuy[(int) $l->id]) ? substr($lastBuy[(int) $l->id]->transaction_date, 0, 10) : null,
                    'purchase_id' => isset($lastBuy[(int) $l->id]) ? (int) $lastBuy[(int) $l->id]->tid : null,
                ];
            }
            $out[] = [
                'name' => $name,
                'sold' => $sold,
                'revenue' => (float) $lines->sum('rev'),
                'on_hand' => $onHand,
                'titles_in_stock' => (int) ($stock[$cid]->titles ?? 0),
                'weeks' => $weeks,
                'flag' => $flag,
                'used' => $isUsed,
                'top' => $top,
            ];
        }
        usort($out, function ($a, $b) { return $b['revenue'] <=> $a['revenue']; });

        // Most popular new items anywhere in the store (stickers, pins, toys,
        // cards, shirts...), so nothing that sells a lot quietly runs out.
        $usedCatIds = [];
        foreach ($cats as $cid => $name) {
            if (stripos($name, 'used') !== false) $usedCatIds[] = $cid;
        }
        $popular = [];
        foreach ($sales->whereNotIn('category_id', $usedCatIds)->sortByDesc('qty')->take(30) as $l) {
            $have = $pidStock[(int) $l->id] ?? 0;
            $weekly = (float) $l->qty / 13;
            $lb = $lastBuy[(int) $l->id] ?? null;
            $generic = preg_match('/^\d{1,4}$/', (string) $l->sku) && $have > 200;
            $popular[] = [
                'name' => trim(($l->artist ? $l->artist . ' / ' : '') . $l->name),
                'area' => $cats[$l->category_id] ?? '',
                'sold' => (float) $l->qty,
                'revenue' => (float) $l->rev,
                'stock' => $have,
                'weeks' => $weekly > 0 ? $have / $weekly : null,
                'generic' => $generic,
                'supplier' => $lb ? trim($lb->supplier_business_name ?: $lb->name) : null,
                'supplier_cost' => $lb ? round((float) $lb->purchase_price, 2) : null,
                'purchase_id' => $lb ? (int) $lb->tid : null,
            ];
        }

        // Used stock can't be reordered, so say which genres to buy more of
        // when people sell us collections: sold in 90 days vs what's left.
        $usedGenres = [];
        if (!empty($usedCatIds)) {
            $gs = DB::table('transaction_sell_lines as tsl')
                ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
                ->join('variations as v', 'v.id', '=', 'tsl.variation_id')
                ->join('products as p', 'p.id', '=', 'v.product_id')
                ->leftJoin('categories as sub', 'sub.id', '=', 'p.sub_category_id')
                ->where('t.business_id', $business_id)->where('t.type', 'sell')->where('t.status', 'final')
                ->where('t.location_id', $locationId)->where('t.transaction_date', '>=', $start)
                ->whereIn('p.category_id', $usedCatIds)
                ->groupBy('p.category_id', 'sub.name')
                ->select('p.category_id', 'sub.name as genre', DB::raw('SUM(tsl.quantity - tsl.quantity_returned) as qty'),
                    DB::raw('SUM((tsl.quantity - tsl.quantity_returned) * tsl.unit_price_inc_tax) as rev'))
                ->get();
            $gStock = DB::table('variation_location_details as vld')
                ->join('variations as v', 'v.id', '=', 'vld.variation_id')
                ->join('products as p', 'p.id', '=', 'v.product_id')
                ->leftJoin('categories as sub', 'sub.id', '=', 'p.sub_category_id')
                ->where('vld.location_id', $locationId)->where('vld.qty_available', '>', 0)
                ->whereIn('p.category_id', $usedCatIds)
                ->groupBy('p.category_id', 'sub.name')
                ->select('p.category_id', 'sub.name as genre', DB::raw('SUM(vld.qty_available) as q'))
                ->get();
            $stockMap = [];
            foreach ($gStock as $r) {
                $k = $r->category_id . '|' . $this->genre($r->genre);
                $stockMap[$k] = ($stockMap[$k] ?? 0) + (int) $r->q;
            }
            $merged = [];
            foreach ($gs as $r) {
                $k = $r->category_id . '|' . $this->genre($r->genre);
                $merged[$k] = $merged[$k] ?? ['area' => $cats[$r->category_id], 'genre' => $this->genre($r->genre), 'sold' => 0, 'revenue' => 0];
                $merged[$k]['sold'] += (float) $r->qty;
                $merged[$k]['revenue'] += (float) $r->rev;
            }
            foreach ($merged as $k => $g) {
                if ($g['sold'] < 5) continue;
                $have = $stockMap[$k] ?? 0;
                $g['stock'] = $have;
                $g['weeks'] = $have / ($g['sold'] / 13);
                $usedGenres[] = $g;
            }
            usort($usedGenres, function ($a, $b) { return $a['weeks'] <=> $b['weeks']; });
        }

        return ['areas' => $out, 'popular' => $popular, 'used_genres' => $usedGenres];
    }

    /** Bin count, order qty and distributor price for one row. */
    protected function finishRow(array $r, int $business_id, int $locationId, array $state, ?string $categoryName): array
    {
        $s = $state['settings'];
        $count = null;
        $countAt = null;
        $countRaw = null;
        foreach ($r['product_ids'] ?? [] as $cpid) {
            $c = $state['counts'][$locationId . ':' . $cpid] ?? null;
            if ($c && Carbon::parse($c['at'])->gt(Carbon::now()->subDays((int) $s['count_fresh_days']))) {
                // Copies sold after the count have left the bin.
                $countRaw = (int) $countRaw + (int) $c['qty'];
                $soldAfter = 0;
                foreach ($r['daily'] ?? [] as $d => $q) {
                    if ($d > substr($c['at'], 0, 10)) $soldAfter += $q;
                }
                $count = max(0, (int) $countRaw - (int) $soldAfter);
                $countAt = max((string) $countAt, $c['at']);
            }
        }
        // "Last ordered" typed on this row: sold since that date instead.
        $r['last_order'] = null;
        $lo = !$this->asOf && $r['product_id'] ? ($state['last_orders'][$locationId][$this->format . ':p' . $r['product_id']]['date'] ?? null) : null;
        $r['sold_since_default'] = $r['sold_since'];
        if ($lo) {
            $r['last_order'] = $lo;
            $r['sold_since'] = 0;
            foreach ($r['daily'] ?? [] as $d => $q) if ($d >= $lo) $r['sold_since'] += $q;
        }
        $r['daily_sales'] = $r['daily'] ?? [];
        unset($r['daily']);
        $r['count'] = $count;
        $r['count_raw'] = $countRaw;
        $r['count_at'] = $countAt;

        $r['order_qty'] = $this->orderQty($r, $s['blank_count']);
        if ($r['cant_order']) $r['order_qty'] = 0;

        $prices = $this->inv->allSupplierPrices($business_id, $r['artist'], $r['title'], $categoryName, $r['upc'] ?: $r['sku']);
        $best = null;
        $ams = null;
        foreach ($prices as $p) {
            if (($p['supplier_key'] ?? '') === 'ams' && $ams === null) $ams = $p;
            if ($best === null && ($p['in_stock'] ?? null) !== false) $best = $p;
        }
        $best = $best ?: ($prices[0] ?? null);
        $r['best_in_stock'] = $best ? ($best['in_stock'] ?? null) : null;
        $r['best_checked'] = $best ? substr((string) ($best['checked_at'] ?? ''), 0, 10) : null;
        // Every other distributor's price, cheapest first, for side-by-side checking.
        $r['other_prices'] = [];
        foreach ($prices as $p) {
            if ($best && $p === $best) continue;
            $r['other_prices'][] = [
                'supplier' => $p['supplier_label'] ?? $p['supplier_key'],
                'cost' => round((float) $p['cost'], 2),
                'in_stock' => $p['in_stock'] ?? null,
                'checked' => substr((string) ($p['checked_at'] ?? ''), 0, 10),
            ];
        }
        $r['best_supplier'] = $best ? ($best['supplier_label'] ?? $best['supplier_key']) : null;
        $r['best_cost'] = $best ? round((float) $best['cost'], 2) : null;
        $r['ams_cost'] = $ams ? round((float) $ams['cost'], 2) : null;
        $r['supplier_upc'] = $r['upc'] ?: ($best['upc'] ?? ($ams['upc'] ?? null));
        // Never stocked sealed, but a distributor carries it (matched by
        // artist + title): orderable after all.
        if ($r['cant_order'] === 'not at a distributor' && $best && $r['supplier_upc']) {
            $r['cant_order'] = null;
            $r['order_qty'] = $this->orderQty($r, $s['blank_count']);
        }
        if (!$r['upc'] && $r['supplier_upc'] && $r['cant_order'] === 'no barcode') {
            $r['cant_order'] = null;
            $r['order_qty'] = $this->orderQty($r, $s['blank_count']);
        }
        return $r;
    }

    /**
     * Order Qty = Suggested - In stock - On order, never below 0.
     * No bin count: 'sold' orders back what sold since the last order,
     * 'erp' trusts ERP stock, 'zero' assumes the bin is empty.
     */
    public function orderQty(array $r, string $blankMode): int
    {
        $sug = (int) $r['suggested'];
        if ($r['count'] !== null) {
            return max(0, $sug - (int) $r['count'] - (int) $r['on_order']);
        }
        if ($blankMode === 'erp') {
            return max(0, $sug - max(0, (int) $r['erp_stock']) - (int) $r['on_order']);
        }
        if ($blankMode === 'zero') {
            return max(0, $sug - (int) $r['on_order']);
        }
        // 'sold': replace what left the bin, never more than the target.
        // Only what actually sold. "Bought once", "sells used" and sold-out
        // titles are listed to look at, not auto-ordered: tested against
        // Jon's last 3 orders (Sep 24 - Oct 7) he bought ~3% of those.
        $base = (int) $r['sold_since'];
        // Proven sellers: top the bin up to the target from ERP stock too, so
        // a title that's sitting at 1 copy gets built back up, not just replaced.
        if (!empty($r['core'])) {
            $base = max($base, $sug - max(0, (int) $r['erp_stock']) - (int) $r['on_order']);
        }
        // Used copies selling fast -> buy 1 sealed when we have none. The one
        // extra rule Jon agreed with in the backtest (~40% vs ~3-7% for others).
        if ($base === 0 && in_array('used', $r['why'], true) && (int) $r['erp_stock'] <= 0 && (int) $r['on_order'] === 0) {
            $base = 1;
        }
        if ($base === 0 && $this->autoExtra && (int) $r['erp_stock'] <= 0 && (int) $r['on_order'] === 0
            && array_intersect($this->autoExtra, $r['why'])) {
            $base = max(1, $sug);
        }
        return max(0, min($base, max($sug, 1)));
    }

    // ---------------------------------------------------------------- data

    /** Units sold per product in sealed categories, with an extra where-clause. */
    protected function soldByProduct(int $business_id, array $cats, callable $scope): array
    {
        if (empty($cats)) return [];
        $q = DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->join('variations as v', 'v.id', '=', 'tsl.variation_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('t.business_id', $business_id)->where('t.type', 'sell')->where('t.status', 'final')
            ->whereIn('p.category_id', $cats);
        $scope($q);
        $out = [];
        foreach ($q->groupBy('p.id')->select('p.id', DB::raw('SUM(tsl.quantity - tsl.quantity_returned) as q'))->get() as $r) {
            if ((float) $r->q > 0) $out[(int) $r->id] = (float) $r->q;
        }
        return $out;
    }

    protected function productMeta(int $business_id, array $pids, array $sealedCats): array
    {
        if (empty($pids)) return [];
        $out = [];
        foreach (array_chunk($pids, 2000) as $chunk) {
            $rows = DB::table('products as p')
                ->leftJoin('variations as v', function ($j) { $j->on('v.product_id', '=', 'p.id')->whereNull('v.deleted_at'); })
                ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
                ->leftJoin('categories as sub', 'sub.id', '=', 'p.sub_category_id')
                ->where('p.business_id', $business_id)
                ->whereIn('p.id', $chunk)
                ->whereIn('p.category_id', $sealedCats ?: [0])
                ->groupBy('p.id')
                ->select('p.id', 'p.name', 'p.product_custom_field1 as artist', 'c.name as category_name',
                    'sub.name as genre', DB::raw('MIN(v.sub_sku) as sku'), DB::raw('MAX(v.default_purchase_price) as cost'))
                ->get();
            foreach ($rows as $r) {
                $r->upc = $this->upcFrom($r->sku);
                if (preg_match('#^https?://#i', (string) $r->artist)) $r->artist = null; // image URL saved in the artist field
                $out[(int) $r->id] = $r;
            }
        }
        return $out;
    }

    /** First 11-14 digit token in a SKU: a real UPC/EAN, not a catalog #. */
    public function upcFrom(?string $sku): ?string
    {
        foreach (preg_split('/[\s,;|\/]+/', (string) $sku) as $tok) {
            if (preg_match('/^\d{11,14}$/', $tok)) return $tok;
        }
        return null;
    }

    protected function genre(?string $g): string
    {
        $g = trim((string) $g);
        return $g === '' ? 'No genre' : mb_convert_case(mb_strtolower($g), MB_CASE_TITLE);
    }

    protected function stockByProduct(int $business_id, int $locationId, array $pids): array
    {
        if (empty($pids)) return [];
        $out = [];
        foreach (array_chunk($pids, 2000) as $chunk) {
            foreach (DB::table('variation_location_details as vld')
                ->join('variations as v', 'v.id', '=', 'vld.variation_id')
                ->where('vld.location_id', $locationId)
                ->whereIn('v.product_id', $chunk)
                ->groupBy('v.product_id')
                ->select('v.product_id', DB::raw('SUM(vld.qty_available) as q'))
                ->get() as $r) {
                $out[(int) $r->product_id] = (int) round((float) $r->q);
            }
        }
        return $out;
    }

    /**
     * Days to sell = purchase date -> sale date (not how recently it sold),
     * plus how many copies were ever bought here, for "bought once".
     */
    protected function daysToSell(int $business_id, int $locationId, array $pids): array
    {
        if (empty($pids)) return [];
        $out = [];
        foreach (array_chunk($pids, 1500) as $chunk) {
            $rows = DB::table('transaction_sell_lines_purchase_lines as tslp')
                ->join('purchase_lines as pl', 'pl.id', '=', 'tslp.purchase_line_id')
                ->join('transactions as pur', 'pur.id', '=', 'pl.transaction_id')
                ->join('variations as v', 'v.id', '=', 'pl.variation_id')
                ->join('transaction_sell_lines as sl', 'sl.id', '=', 'tslp.sell_line_id')
                ->join('transactions as sale', 'sale.id', '=', 'sl.transaction_id')
                ->where('pur.business_id', $business_id)
                ->where('pur.location_id', $locationId)
                ->where('pur.type', 'purchase')
                ->whereIn('v.product_id', $chunk)
                ->groupBy('v.product_id')
                ->select('v.product_id',
                    DB::raw('AVG(GREATEST(DATEDIFF(sale.transaction_date, pur.transaction_date),0)) as avg_days'),
                    DB::raw('SUM(tslp.quantity) as sold'))
                ->get();
            foreach ($rows as $r) {
                $out[(int) $r->product_id] = ['avg' => round((float) $r->avg_days), 'sold' => (float) $r->sold, 'purchased' => 0];
            }
            foreach (DB::table('purchase_lines as pl')
                ->join('transactions as pur', 'pur.id', '=', 'pl.transaction_id')
                ->join('variations as v', 'v.id', '=', 'pl.variation_id')
                ->where('pur.business_id', $business_id)
                ->where('pur.location_id', $locationId)
                ->where('pur.type', 'purchase')
                ->whereIn('v.product_id', $chunk)
                ->groupBy('v.product_id')
                ->select('v.product_id', DB::raw('SUM(pl.quantity) as q'))
                ->get() as $r) {
                $pid = (int) $r->product_id;
                $out[$pid] = $out[$pid] ?? ['avg' => null, 'sold' => 0, 'purchased' => 0];
                $out[$pid]['purchased'] = (float) $r->q;
            }
        }
        return $out;
    }

    /**
     * Units on the way: lines of orders marked placed on this page in the
     * last 21 days, plus ERP purchases still in "ordered"/"pending" status
     * (how Alliance orders are logged) from the last 45 days.
     *
     * The same AMS shipment shows up twice (auto-logged order here, then its
     * invoice as an "ordered" ERP purchase a day later), so an ERP line that
     * follows a page order for the same title within a week counts once.
     * Lines placed well before a fresh bin count already arrived and got
     * counted, even if the ERP purchase was never marked received
     * (Bieber Journals: 6 "on order", 2 real, Sarah 11/2).
     */
    protected function onOrder(int $business_id, int $locationId, string $format, array $orders, array $pids, array $state = []): array
    {
        $page = [];
        $cut = Carbon::now()->subDays(21);
        foreach ($orders as $i => $o) {
            // The newest order is the "since" boundary: its lines are already
            // replacing what sold before it, so they count as on order.
            if (Carbon::parse($o['at'])->lt($cut)) continue;
            foreach ($o['lines'] as $l) {
                $pid = (int) ($l['product_id'] ?? 0);
                if ($pid) $page[$pid][] = ['at' => Carbon::parse($o['at']), 'qty' => (int) $l['qty']];
            }
        }
        $erp = [];
        if (!empty($pids)) {
            foreach (array_chunk($pids, 2000) as $chunk) {
                foreach (DB::table('purchase_lines as pl')
                    ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
                    ->join('variations as v', 'v.id', '=', 'pl.variation_id')
                    ->where('t.business_id', $business_id)
                    ->where('t.location_id', $locationId)
                    ->where('t.type', 'purchase')
                    ->whereIn('t.status', ['ordered', 'pending'])
                    ->where('t.transaction_date', '>=', Carbon::now()->subDays(45)->toDateTimeString())
                    ->whereIn('v.product_id', $chunk)
                    ->groupBy('v.product_id', 't.id', 't.transaction_date')
                    ->select('v.product_id', 't.transaction_date', DB::raw('SUM(pl.quantity) as q'))
                    ->get() as $r) {
                    $erp[(int) $r->product_id][] = ['at' => Carbon::parse($r->transaction_date), 'qty' => (int) $r->q];
                }
            }
        }
        $fresh = Carbon::now()->subDays((int) ($state['settings']['count_fresh_days'] ?? 21));
        $out = [];
        foreach (array_unique(array_merge(array_keys($page), array_keys($erp))) as $pid) {
            $c = $state['counts'][$locationId . ':' . $pid] ?? null;
            $countAt = $c && Carbon::parse($c['at'])->gt($fresh) ? Carbon::parse($c['at'])->subDays(3) : null;
            $keep = function ($l) use ($countAt) { return !$countAt || $l['at']->gte($countAt); };
            $p = array_values(array_filter($page[$pid] ?? [], $keep));
            $used = [];
            $n = 0;
            foreach (array_filter($erp[$pid] ?? [], $keep) as $e) {
                $match = null;
                foreach ($p as $j => $pl) {
                    if (empty($used[$j]) && $pl['at']->lte($e['at']->copy()->addDay()) && $pl['at']->gte($e['at']->copy()->subDays(7))) { $match = $j; break; }
                }
                if ($match === null) { $n += $e['qty']; continue; }
                $used[$match] = true;
                $n += max($e['qty'], $p[$match]['qty']);
            }
            foreach ($p as $j => $pl) if (empty($used[$j])) $n += $pl['qty'];
            if ($n > 0) $out[$pid] = $n;
        }
        return $out;
    }

    protected function lastDistributorPurchase(int $business_id, int $locationId, array $sealedCats): ?string
    {
        if (empty($sealedCats)) return null;
        $rows = DB::table('transactions as t')
            ->join('contacts as c', 'c.id', '=', 't.contact_id')
            ->where('t.business_id', $business_id)
            ->where('t.location_id', $locationId)
            ->where('t.type', 'purchase')
            ->where('t.transaction_date', '>=', $this->now()->subDays(30)->toDateTimeString())
            ->where('t.transaction_date', '<=', $this->now()->toDateTimeString())
            ->whereExists(function ($q) use ($sealedCats) {
                $q->select(DB::raw(1))->from('purchase_lines as pl')
                    ->join('variations as v', 'v.id', '=', 'pl.variation_id')
                    ->join('products as p', 'p.id', '=', 'v.product_id')
                    ->whereColumn('pl.transaction_id', 't.id')
                    ->whereIn('p.category_id', $sealedCats);
            })
            ->orderByDesc('t.transaction_date')
            ->select('t.transaction_date', 'c.name', 'c.supplier_business_name')
            ->limit(40)->get();
        foreach ($rows as $r) {
            if (preg_match('/\b(ams|all media|alliance|red ?eye|secretly|matador|monostereo)\b/i', $r->name . ' ' . $r->supplier_business_name)) {
                return $r->transaction_date;
            }
        }
        return null;
    }

    /**
     * Used copies that sold fast (within N days of purchase), 2+ in 10 days,
     * or for $15+ in the last 45 days. Matched at album level to a sealed
     * product we carry, or to a distributor feed row when we've never
     * stocked it sealed. Existing rows just get tagged.
     */
    protected function usedToSealed(int $business_id, int $locationId, array $usedCats, array $s, array $meta, array &$rows, string $format): array
    {
        if (empty($usedCats)) return [];
        $start = $this->now()->subDays(45)->toDateTimeString();
        $lines = DB::table('transaction_sell_lines as sl')
            ->join('transactions as sale', 'sale.id', '=', 'sl.transaction_id')
            ->join('variations as v', 'v.id', '=', 'sl.variation_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->leftJoin('categories as sub', 'sub.id', '=', 'p.sub_category_id')
            ->leftJoin('transaction_sell_lines_purchase_lines as tslp', 'tslp.sell_line_id', '=', 'sl.id')
            ->leftJoin('purchase_lines as pl', 'pl.id', '=', 'tslp.purchase_line_id')
            ->leftJoin('transactions as pur', 'pur.id', '=', 'pl.transaction_id')
            ->where('sale.business_id', $business_id)
            ->where('sale.type', 'sell')->where('sale.status', 'final')
            ->where('sale.location_id', $locationId)
            ->whereIn('p.category_id', $usedCats)
            ->where('sale.transaction_date', '>=', $start)
            ->where('sale.transaction_date', '<=', $this->now()->toDateTimeString())
            ->select('p.id as pid', 'p.name', 'p.product_custom_field1 as artist', 'sub.name as genre', 'sale.transaction_date as sold_at',
                'sl.unit_price_inc_tax as price', 'pur.transaction_date as bought_at')
            ->get();

        $byKey = [];
        $tenAgo = $this->now()->subDays(10)->toDateTimeString();
        foreach ($lines as $l) {
            if (preg_match('#^https?://#i', (string) $l->artist)) $l->artist = null; // image URL in the artist field
            $key = $this->albumKey($l->artist, $l->name);
            if ($key === '') continue;
            $g = $byKey[$key] ?? ['artist' => $l->artist, 'name' => $l->name, 'n' => 0, 'n10' => 0, 'fast' => 0, 'max_price' => 0, 'days' => [], 'pids' => [], 'genres' => []];
            $g['n']++;
            $g['pids'][$l->pid] = (int) $l->pid;
            if (trim((string) $l->genre) !== '') $g['genres'][] = trim($l->genre);
            if ($l->sold_at >= $tenAgo) $g['n10']++;
            $g['max_price'] = max($g['max_price'], (float) $l->price);
            if ($l->bought_at) {
                $d = max(0, Carbon::parse($l->bought_at)->diffInDays(Carbon::parse($l->sold_at)));
                $g['days'][] = $d;
                if ($d <= $s['used_fast_days']) $g['fast']++;
            }
            $byKey[$key] = $g;
        }

        $sealedByKey = [];
        foreach ($rows as $i => $r) {
            $sealedByKey[$this->albumKey($r['artist'], $r['title'])] = $i;
        }

        $out = [];
        foreach ($byKey as $key => $g) {
            if (!($g['fast'] > 0 || $g['n10'] >= 2 || $g['max_price'] >= $s['used_min_price'])) continue;
            $why = 'Used sold ' . $g['n'] . 'x in 45 days'
                . ($g['days'] ? ', ' . (int) round(array_sum($g['days']) / count($g['days'])) . ' days to sell' : '')
                . ($g['max_price'] >= $s['used_min_price'] ? ', up to $' . number_format($g['max_price'], 2) : '');
            if (isset($sealedByKey[$key])) {
                $i = $sealedByKey[$key];
                if (!in_array('used', $rows[$i]['why'], true)) {
                    $rows[$i]['why'][] = 'used';
                    $rows[$i]['used_note'] = $why;
                    if (!$rows[$i]['cant_order'] && $rows[$i]['count'] === null) {
                        $rows[$i]['order_qty'] = max($rows[$i]['order_qty'], $this->orderQty($rows[$i], $s['blank_count']));
                    }

                }
                continue;
            }
            // Genre = what the used copies are filed under; the genre
            // dropdown edits those used products (no sealed product yet).
            $usedGenre = null;
            if ($g['genres']) {
                $tally = array_count_values($g['genres']);
                arsort($tally);
                $usedGenre = key($tally);
            }
            $out[] = [
                'product_id' => null,
                'genre_ids' => array_values($g['pids']),
                'genre' => $this->genre($usedGenre),
                'artist' => $g['artist'],
                'title' => $g['name'],
                'upc' => null,
                'sku' => null,
                'grade' => '',
                'why' => ['used'],
                'sold_since' => 0, 'sold_10d' => 0, 'sold_ytd' => 0, 'months_sold' => 0, 'sold_last_year' => 0, 'sold_other_store' => 0,
                'avg_days_to_sell' => null, 'last_sold' => null, 'days_since_sale' => null,
                'erp_stock' => 0, 'on_order' => 0,
                'suggested' => max(1, min(3, (int) $g['n10'])),
                'cant_order' => 'not at a distributor',
                'erp_cost' => null,
                'used_note' => $why . ' (never stocked sealed)',
            ];
        }
        return $out;
    }

    /** Album-level key: artist + title, no format/edition/punctuation noise. */
    public function albumKey(?string $artist, ?string $name): string
    {
        $name = (string) $name;
        $artist = trim((string) $artist);
        foreach ([' / ', ' - ', ' – '] as $sep) {
            $pos = mb_strpos($name, $sep);
            if ($pos !== false) {
                if ($artist === '') $artist = mb_substr($name, 0, $pos);
                $name = mb_substr($name, $pos + mb_strlen($sep));
                break;
            }
        }
        $norm = function ($x) {
            $x = mb_strtolower($x);
            $x = preg_replace('/[\(\[].*?[\)\]]/u', ' ', $x);
            $x = preg_replace('/\b(lp|2lp|3lp|cd|2cd|vinyl|colou?red|deluxe|edition|remaster(ed)?|the|and|explicit|x)\b/u', ' ', $x);
            $x = preg_replace('/[^a-z0-9]+/u', ' ', $x);
            return trim(preg_replace('/\s+/', ' ', $x));
        };
        $toks = array_filter(explode(' ', $norm($artist)));
        sort($toks);
        $a = implode(' ', $toks);
        if (in_array($a, ['various', 'various artists', 'artists various', 'soundtrack', 'unknown'], true)) $a = 'various';
        $t = $norm($name);
        return $t === '' ? '' : $a . '|' . $t;
    }
}
