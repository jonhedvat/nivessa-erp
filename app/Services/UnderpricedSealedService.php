<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Underpriced sealed report (2026-12-15): in-stock SEALED items at Pico and
 * Hollywood whose shelf price is under what the ERP's own stored signals say
 * it should be. Read-only: no prices are changed, no live API calls are made.
 *
 * Signals (each one a rule; a row is flagged when any rule fires):
 *  - sales:   our own store sales of the same product / barcode (sealed only,
 *             last 365 days, 3+ sales): price under 85% of the median sold
 *             price, AND the last 3 sales were at least 10% over today's price
 *             (so a price someone lowered on purpose that keeps selling is not
 *             flagged). Suggest = the median sold price.
 *  - distributor: cheapest current wholesale cost for the same barcode + format
 *             in the distributor price feeds (AMS, Alliance, Secretly, Redeye,
 *             Matador, Monostereo, Deejay): price under cost x 1.20.
 *             Suggest = cost x 1.40 (our typical sealed markup is 1.6x LP /
 *             1.8x CD, so 1.4x is the low end).
 *  - paid:    the last purchase invoice for this product (2 years) cost more
 *             than the shelf price. Suggest = paid x 1.25, capped at the
 *             distributor suggestion when a distributor carries it.
 *  - discogs: the overnight Discogs scan (diag-bin-underpriced) or a Mass Add
 *             Discogs lookup still in cache: realistic Discogs value 30%+ over
 *             our price. Realistic = cheapest copy listed when 3+ are for sale,
 *             else 70% of Discogs' Mint suggestion.
 *  - floor:   (opt-in) sealed CDs under the $12 sealed-CD floor from Mass Add.
 * Every rule also needs the suggested price to be $3+ over today's price.
 */
class UnderpricedSealedService
{
    const SALES_DAYS = 365;
    const SALES_MIN = 3;
    const SALES_RATIO = 0.85;
    const RECENT_RATIO = 1.10;
    const FEED_FLAG_X = 1.20;
    const FEED_SUGGEST_X = 1.40;
    const PAID_SUGGEST_X = 1.25;
    const DISCOGS_RATIO = 1.30;
    const MIN_GAP = 3.00;
    const CD_FLOOR = 12.00;

    /** Pico / Hollywood location ids => short label. */
    public function storeLocations(int $business_id): array
    {
        $out = [];
        foreach (DB::table('business_locations')->where('business_id', $business_id)
            ->where(function ($q) { $q->where('name', 'like', '%pico%')->orWhere('name', 'like', '%hollywood%'); })
            ->orderBy('id')->get(['id', 'name']) as $l) {
            $out[(int) $l->id] = stripos($l->name, 'pico') !== false ? 'Pico' : 'Hollywood';
        }
        return $out;
    }

    /** Live sealed categories id => name (deleted ones skipped). */
    public function sealedCategories(int $business_id): array
    {
        return DB::table('categories')->where('business_id', $business_id)
            ->where('name', 'like', '%seal%')->whereNull('deleted_at')
            ->where('parent_id', 0)->orderBy('name')->pluck('name', 'id')->all();
    }

    /** Cached flagged rows (20 min); $fresh recomputes. */
    public function rows(int $business_id, bool $fresh = false): array
    {
        $key = 'underpriced-sealed:v1:' . $business_id;
        if (!$fresh) {
            $c = Cache::get($key);
            if (is_array($c)) {
                return $c;
            }
        }
        $data = $this->compute($business_id);
        Cache::put($key, $data, now()->addMinutes(20));
        return $data;
    }

    protected static function upcs($s): array
    {
        $o = [];
        foreach (preg_split('/[,\s;|]+/', (string) $s) as $t) {
            $d = preg_replace('/\D+/', '', $t);
            if (strlen($d) >= 11 && strlen($d) <= 14) {
                $n = ltrim($d, '0');
                if ($n !== '') $o[$n] = true;
            }
        }
        return array_keys($o);
    }

    protected static function family($cat): ?string
    {
        $c = strtolower((string) $cat);
        if (strpos($c, 'vinyl') !== false) return 'lp';
        if (strpos($c, 'cd') !== false) return 'cd';
        if (strpos($c, 'cass') !== false) return 'cassette';
        return null;
    }

    protected static function median(array $a): float
    {
        sort($a);
        $c = count($a);
        return $c % 2 ? (float) $a[intdiv($c, 2)] : round(($a[$c / 2 - 1] + $a[$c / 2]) / 2, 2);
    }

    public function compute(int $business_id): array
    {
        @ini_set('memory_limit', '1024M');
        $locs = $this->storeLocations($business_id);
        $cats = $this->sealedCategories($business_id);
        if (!$locs || !$cats) {
            return ['rows' => [], 'computed_at' => now()->toDateTimeString(), 'checked' => 0];
        }
        $locIds = array_keys($locs);
        $catIds = array_keys($cats);

        $stock = DB::table('variation_location_details as vld')
            ->join('products as p', 'p.id', '=', 'vld.product_id')
            ->join('variations as v', 'v.id', '=', 'vld.variation_id')
            ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
            ->where('p.business_id', $business_id)
            ->whereIn('vld.location_id', $locIds)
            ->whereIn('p.category_id', $catIds)
            ->where('vld.qty_available', '>', 0)
            ->where('p.is_inactive', 0)
            ->whereNull('v.deleted_at')
            ->where('v.sell_price_inc_tax', '>', 0)
            ->get(['p.id as pid', 'v.id as vid', 'p.name', 'p.artist', 'p.sku', 'v.sub_sku', 'p.category_id',
                'p.discogs_release_id as rid', 'sc.name as sub', 'vld.location_id as loc',
                'vld.qty_available as qty', 'v.sell_price_inc_tax as price']);
        if ($stock->isEmpty()) {
            return ['rows' => [], 'computed_at' => now()->toDateTimeString(), 'checked' => 0];
        }
        $pids = $stock->pluck('pid')->unique()->values()->all();

        // Our own store sales of sealed items, last 365 days, by product and barcode.
        $byPid = [];
        $byUpc = [];
        DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->join('products as p', 'p.id', '=', 'tsl.product_id')
            ->where('t.business_id', $business_id)
            ->where('t.type', 'sell')->where('t.status', 'final')
            ->whereIn('t.location_id', $locIds)
            ->whereIn('p.category_id', $catIds)
            ->whereNull('tsl.parent_sell_line_id')
            ->where('tsl.unit_price_inc_tax', '>', 0)
            ->where('t.transaction_date', '>=', now()->subDays(self::SALES_DAYS))
            ->select('tsl.id', 'tsl.product_id as pid', 'p.sku', 'tsl.unit_price_inc_tax as pr', 't.transaction_date as d')
            ->orderBy('tsl.id')
            ->chunk(5000, function ($ls) use (&$byPid, &$byUpc) {
                foreach ($ls as $s) {
                    $e = [(float) $s->pr, (string) $s->d];
                    $byPid[$s->pid][$s->id] = $e;
                    foreach (self::upcs($s->sku) as $u) {
                        $byUpc[$u][$s->id] = $e;
                    }
                }
            });

        // Last purchase invoice cost per product (2 years).
        $paid = [];
        foreach (array_chunk($pids, 2000) as $chunk) {
            foreach (DB::table('purchase_lines as pl')
                ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
                ->leftJoin('contacts as ct', 'ct.id', '=', 't.contact_id')
                ->where('t.business_id', $business_id)->where('t.type', 'purchase')
                ->whereIn('pl.product_id', $chunk)
                ->where('t.transaction_date', '>=', now()->subYears(2))
                ->orderBy('t.transaction_date')->orderBy('pl.id')
                ->get(['pl.product_id as pid', 'pl.purchase_price_inc_tax as c', 't.transaction_date as d', 't.ref_no',
                    DB::raw("COALESCE(NULLIF(ct.supplier_business_name, ''), ct.name) as sup")]) as $x) {
                $paid[$x->pid] = $x; // ordered by date: last one wins
            }
        }

        // Distributor feeds, by barcode.
        $ica = app(InventoryCheckService::class);
        $feed = [];
        try {
            foreach ($ica->allFeedListings($business_id) as $e) {
                $u = ltrim((string) preg_replace('/\D+/', '', (string) ($e['upc'] ?? '')), '0');
                if ($u !== '' && ($e['cost'] ?? 0) > 0) {
                    $feed[$u][] = $e;
                }
            }
        } catch (\Throwable $ex) {
            \Log::warning('underpriced-sealed feeds: ' . $ex->getMessage());
        }

        // Overnight Discogs scan hits (store label + SKU).
        $scan = [];
        $hf = storage_path('app/diag_bin_hits.tsv');
        if (is_file($hf)) {
            $scanDate = date('Y-m-d', filemtime($hf));
            foreach (file($hf, FILE_IGNORE_NEW_LINES) as $ln) {
                $p = explode("\t", $ln);
                if (count($p) < 15) continue;
                $kv = [];
                foreach (array_slice($p, 7) as $f) {
                    if (strpos($f, '=') !== false) { [$k, $v] = explode('=', $f, 2); $kv[$k] = $v; }
                }
                $store = $p[0] === 'Pico' ? 'Pico' : 'Hollywood';
                $scan[$store . '|' . trim($p[1])] = $kv + ['_date' => $scanDate];
            }
        }

        $fileUnder = null;
        try { $fileUnder = app(ArtistGenreLookup::class); } catch (\Throwable $ex) { $fileUnder = null; }

        $out = [];
        foreach ($stock as $r) {
            $price = round((float) $r->price, 2);
            $store = $locs[(int) $r->loc] ?? '';
            $catName = $cats[(int) $r->category_id] ?? '';
            $fam = self::family($catName);
            $codes = self::upcs($r->sku . ' ' . $r->sub_sku);
            $hits = [];

            // 1) Our own sales.
            $set = $byPid[$r->pid] ?? [];
            foreach (self::upcs($r->sku) as $u) {
                $set += ($byUpc[$u] ?? []);
            }
            if (count($set) >= self::SALES_MIN) {
                $list = array_values($set);
                usort($list, function ($a, $b) { return strcmp($b[1], $a[1]); });
                $med = self::median(array_column($list, 0));
                $recent = self::median(array_column(array_slice($list, 0, 3), 0));
                if ($price < $med * self::SALES_RATIO && $recent >= $price * self::RECENT_RATIO && $med - $price >= self::MIN_GAP) {
                    $hits[] = ['rule' => 'sales', 'suggest' => $med,
                        'why' => sprintf('Sold %d times in our stores in the last year, median $%s; last 3 sold for median $%s (last sale %s at $%s)',
                            count($list), number_format($med, 2), number_format($recent, 2), substr($list[0][1], 0, 10), number_format($list[0][0], 2))];
                }
            }

            // 2) Distributor wholesale, same barcode + format.
            $best = null;
            foreach ($codes as $u) {
                foreach ($feed[$u] ?? [] as $e) {
                    $ef = !empty($e['format']) ? $ica->formatFamily((string) $e['format']) : null;
                    if ($ef && $fam && $ef !== $fam) continue;
                    if ($best === null || $e['cost'] < $best['cost']) $best = $e;
                }
            }
            if ($best) {
                $cost = (float) $best['cost'];
                $sug = ceil($cost * self::FEED_SUGGEST_X);
                if ($price < $cost * self::FEED_FLAG_X && $sug - $price >= self::MIN_GAP) {
                    $hits[] = ['rule' => 'distributor', 'suggest' => $sug,
                        'why' => sprintf('%s wholesale cost $%s (checked %s); our price is %s%% %s cost',
                            $best['supplier_label'] ?? $best['supplier_key'], number_format($cost, 2),
                            !empty($best['checked_at']) ? substr((string) $best['checked_at'], 0, 10) : 'n/a',
                            number_format(abs($price / $cost - 1) * 100, 0), $price >= $cost ? 'over' : 'under')];
                }
            }

            // 3) We paid more than the price. When a distributor sells it today,
            // its current cost is the better yardstick (one pricey invoice for a
            // $63-wholesale box set shouldn't push us to $123), so cap there.
            $x = $paid[$r->pid] ?? null;
            if ($x && (float) $x->c > 0 && $price < (float) $x->c) {
                $sug = ceil((float) $x->c * self::PAID_SUGGEST_X);
                if ($best) {
                    $sug = min($sug, ceil((float) $best['cost'] * self::FEED_SUGGEST_X));
                }
                if ($sug - $price >= self::MIN_GAP) {
                    $hits[] = ['rule' => 'paid', 'suggest' => $sug,
                        'why' => sprintf('We paid $%s on %s (%s%s)', number_format((float) $x->c, 2), substr($x->d, 0, 10),
                            trim((string) $x->sup) ?: 'purchase', $x->ref_no ? ', ' . $x->ref_no : '')];
                }
            }

            // 4) Discogs (overnight scan, else a Mass Add lookup still cached).
            $dg = null;
            $sk = $scan[$store . '|' . trim((string) $r->sku)] ?? null;
            if ($sk && is_numeric($sk['mkt'] ?? null)) {
                $dg = ['value' => (float) $sk['mkt'], 'lowest' => is_numeric($sk['dlow'] ?? null) ? (float) $sk['dlow'] : null,
                    'for_sale' => (int) ($sk['dfs'] ?? 0), 'src' => 'Discogs scan ' . $sk['_date']];
            } elseif ((int) $r->rid > 0) {
                $c = Cache::get('massadd-guard-dg3:' . (int) $r->rid);
                if (is_array($c) && !empty($c['grades']['Mint (M)'])) {
                    $v = (float) $c['grades']['Mint (M)'];
                    if (!empty($c['lowest'])) $v = min($v, round($c['lowest'] * 3, 2));
                    $dg = ['value' => $v, 'lowest' => $c['lowest'] ?? null, 'for_sale' => (int) ($c['for_sale'] ?? 0), 'src' => 'Discogs lookup'];
                }
            }
            if ($dg) {
                $real = ($dg['lowest'] && $dg['for_sale'] >= 3 && $dg['lowest'] <= $dg['value'] * 2) ? $dg['lowest'] : round($dg['value'] * 0.7, 2);
                $sug = ceil($real);
                if ($real >= $price * self::DISCOGS_RATIO && $sug - $price >= self::MIN_GAP) {
                    $hits[] = ['rule' => 'discogs', 'suggest' => $sug,
                        'why' => sprintf('%s: Mint value $%s, %d for sale%s', $dg['src'], number_format($dg['value'], 2), $dg['for_sale'],
                            $dg['lowest'] ? ' from $' . number_format($dg['lowest'], 2) : '')];
                }
            }

            // 5) Sealed CD floor (opt-in on the page).
            if ($fam === 'cd' && $price < self::CD_FLOOR) {
                $hits[] = ['rule' => 'floor', 'suggest' => self::CD_FLOOR,
                    'why' => 'Under the $12 sealed-CD floor (Mass Add minimum since 11/19)'];
            }

            if (!$hits) continue;
            $section = trim((string) $r->sub);
            if ($fileUnder && trim((string) $r->artist) !== '') {
                try {
                    $fu = $fileUnder->fileUnderFor($r->artist);
                    if ($fu && strcasecmp($fu, $section) !== 0) $section = trim($section . ($section !== '' ? ' / ' : '') . 'file under ' . $fu);
                } catch (\Throwable $ex) {
                }
            }
            $out[] = [
                'product_id' => (int) $r->pid,
                'store' => $store,
                'location_id' => (int) $r->loc,
                'category_id' => (int) $r->category_id,
                'category' => $catName,
                'section' => $section,
                'artist' => (string) $r->artist,
                'name' => (string) $r->name,
                'sku' => (string) ($r->sub_sku ?: $r->sku),
                'qty' => (float) $r->qty,
                'price' => $price,
                'hits' => $hits,
            ];
        }
        return ['rows' => $out, 'computed_at' => now()->toDateTimeString(), 'checked' => $stock->count()];
    }

    /**
     * Apply page filters + the floor toggle; adds suggested / gap / reasons and
     * sorts by $ gap (biggest first).
     */
    public static function present(array $rows, ?int $locationId, ?int $categoryId, bool $withFloor): array
    {
        $out = [];
        foreach ($rows as $r) {
            if ($locationId && $r['location_id'] !== $locationId) continue;
            if ($categoryId && $r['category_id'] !== $categoryId) continue;
            $hits = array_values(array_filter($r['hits'], function ($h) use ($withFloor) { return $withFloor || $h['rule'] !== 'floor'; }));
            if (!$hits) continue;
            $sug = max(array_column($hits, 'suggest'));
            $r['hits'] = $hits;
            $r['suggested'] = round($sug, 2);
            $r['gap'] = round($sug - $r['price'], 2);
            $r['total_gap'] = round($r['gap'] * max(1, $r['qty']), 2);
            $out[] = $r;
        }
        usort($out, function ($a, $b) { return $b['gap'] <=> $a['gap'] ?: $b['total_gap'] <=> $a['total_gap']; });
        // Who priced it (Sarah 12/16/26): whoever priced it at receiving, else who added it to the ERP.
        try {
            $pids = array_values(array_unique(array_filter(array_map(function ($r) { return (int) ($r['product_id'] ?? 0); }, $out))));
            $names = [];
            $who = [];
            if ($pids) {
                if (\Schema::hasTable('receiving_items')) {
                    foreach (\DB::table('receiving_items')->whereIn('product_id', $pids)->whereNotNull('priced_by')->orderBy('priced_at')->get(['product_id', 'priced_by', 'priced_at']) as $ri) $who[(int) $ri->product_id] = [(int) $ri->priced_by, false, $ri->priced_at];
                }
                foreach (\DB::table('products')->whereIn('id', $pids)->get(['id', 'created_by', 'created_at']) as $pr) if (!isset($who[(int) $pr->id]) && $pr->created_by) $who[(int) $pr->id] = [(int) $pr->created_by, true, $pr->created_at];
                $uids = array_values(array_unique(array_map(function ($w) { return $w[0]; }, $who)));
                foreach (\DB::table('users')->whereIn('id', $uids)->get(['id', 'first_name', 'last_name']) as $u) $names[(int) $u->id] = trim($u->first_name . ' ' . mb_substr((string) $u->last_name, 0, 1));
            }
            foreach ($out as &$o) {
                $w = $who[(int) ($o['product_id'] ?? 0)] ?? null;
                $o['priced_by'] = $w ? (($names[$w[0]] ?? 'Unknown') . ($w[1] ? ' (added it)' : '')) : '';
                $o['priced_at'] = ($w && !empty($w[2])) ? date('m/d/y', strtotime((string) $w[2])) : '';
            }
            unset($o);
        } catch (\Throwable $e) {}
        return $out;
    }
}
