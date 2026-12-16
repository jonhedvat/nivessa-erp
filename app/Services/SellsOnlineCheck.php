<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Mass Add "Sells better online" warning (Jon 2026-12-15): staff price things
 * into a store that never sell there but do sell on Discogs.
 *
 * For a row headed to Pico / Hollywood (Discogs box not ticked), same artist
 * and same format family (Vinyl / CD / Cassette), last 12 months:
 *   store sold   = in-store sales at that store (channel in_store / prepaid pickup)
 *   Discogs sold = channel 'discogs' sales anywhere (most are on the "Discogs Sale"
 *                  placeholder product; artist + format come from the Discogs
 *                  description "Artist - Title (LP, Album)")
 * Warns only when ALL hold, per destination store:
 *   - Discogs sold >= DISCOGS_MIN, and >= RATIO x store sold
 *   - store sold <= STORE_MAX
 *   - the store really had the artist in that format: >= EXPOSURE_MIN copies
 *     that sat there at least EXPOSURE_DAYS inside the window (a store that
 *     never stocked the artist hasn't shown it can't sell it).
 * Non-music categories, gift cards, Various Artists and rows with no artist
 * never warn. Sealed new releases have no Discogs sales history, so they don't
 * either. Sales indexes are built once and cached; each batch adds one stock
 * query for the few rows that pass the sales test. Read-only.
 */
class SellsOnlineCheck
{
    const WINDOW_DAYS = 365;
    const DISCOGS_MIN = 3;
    const RATIO = 4;
    const STORE_MAX = 2;
    const EXPOSURE_MIN = 2;
    const EXPOSURE_DAYS = 90;
    const CACHE_HOURS = 6;
    const CACHE_VER = 'v1';

    const SKIP_ARTISTS = ['various', 'various artists', 'va', 'v a', 'unknown', 'unknown artist', 'no artist', 'soundtrack', 'original soundtrack', 'ost', 'n a', 'na'];

    protected $businessId;
    protected $storeOf = null;

    public function __construct($businessId)
    {
        $this->businessId = (int) $businessId;
    }

    /**
     * $items: [{key, artist, category_id, location_ids: [], to_discogs, product_id}]
     * Returns [key => result]; result['warn'] true carries the evidence.
     */
    public function check(array $items)
    {
        $storeOf = $this->storeOf();
        $catFmt = $this->categoryFormats();
        $out = [];
        $cands = [];
        $discogsIdx = null;
        $storeIdx = null;

        foreach ($items as $it) {
            $key = (string) ($it['key'] ?? '');
            if ($key === '') continue;
            $res = ['warn' => false];
            $fmt = $catFmt[(int) ($it['category_id'] ?? 0)] ?? null;
            $akey = self::artistKey($it['artist'] ?? '');
            $stores = [];
            foreach ((array) ($it['location_ids'] ?? []) as $lid) {
                $s = $storeOf[(int) $lid] ?? null;
                if ($s === 'pico' || $s === 'hollywood') $stores[$s] = true;
            }
            if (!empty($it['to_discogs'])) { $res['skip'] = 'discogs'; }
            elseif (!empty($it['product_id'])) { $res['skip'] = 'existing'; }
            elseif (!$fmt) { $res['skip'] = 'not_music'; }
            elseif ($akey === '' || in_array($akey, self::SKIP_ARTISTS, true)) { $res['skip'] = 'no_artist'; }
            elseif (!$stores) { $res['skip'] = 'no_store'; }
            else {
                if ($discogsIdx === null) { $discogsIdx = $this->discogsIndex(); $storeIdx = $this->storeIndex(); }
                $k = $akey . '|' . $fmt;
                $dg = (int) ($discogsIdx[$k] ?? 0);
                $res += ['fmt' => $fmt, 'discogs_sold' => $dg, 'stores' => []];
                $pass = $dg >= self::DISCOGS_MIN;
                foreach (array_keys($stores) as $s) {
                    $sold = (int) ($storeIdx[$k][$s] ?? 0);
                    $res['stores'][$s] = ['sold' => $sold];
                    if ($sold > self::STORE_MAX || $sold * self::RATIO > $dg) $pass = false;
                }
                if ($pass) $cands[$key] = ['akey' => $akey, 'fmt' => $fmt, 'stores' => array_keys($stores)];
                else $res['skip'] = 'sales';
            }
            $out[$key] = $res;
        }

        if ($cands) {
            $exp = $this->exposure($cands, $catFmt);
            foreach ($cands as $key => $c) {
                $ok = true;
                foreach ($c['stores'] as $s) {
                    $e = $exp[$c['akey'] . '|' . $c['fmt']][$s] ?? ['copies' => 0, 'on_hand' => 0];
                    $out[$key]['stores'][$s] += $e;
                    if ($e['copies'] < self::EXPOSURE_MIN) $ok = false;
                }
                if ($ok) $out[$key]['warn'] = true;
                else $out[$key]['skip'] = 'never_stocked';
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------

    /** location id => pico | hollywood | discogs | other */
    public function storeOf()
    {
        if ($this->storeOf !== null) return $this->storeOf;
        $this->storeOf = [];
        foreach (DB::table('business_locations')->where('business_id', $this->businessId)->pluck('name', 'id') as $id => $name) {
            $n = mb_strtolower((string) $name);
            $this->storeOf[(int) $id] = strpos($n, 'hollywood') !== false ? 'hollywood'
                : (strpos($n, 'pico') !== false ? 'pico' : (strpos($n, 'discogs') !== false ? 'discogs' : 'other'));
        }
        return $this->storeOf;
    }

    /** category id (parent and sub) => Vinyl | CD | Cassette, music only. */
    public function categoryFormats()
    {
        return Cache::remember('sells-online:' . self::CACHE_VER . ':catfmt:' . $this->businessId, now()->addHours(self::CACHE_HOURS), function () {
            $rows = DB::table('categories')->where('business_id', $this->businessId)->where('category_type', 'product')
                ->get(['id', 'name', 'parent_id']);
            $parentFmt = [];
            foreach ($rows as $r) {
                if ((int) $r->parent_id === 0) $parentFmt[(int) $r->id] = self::formatOf($r->name);
            }
            $map = [];
            foreach ($rows as $r) {
                $f = (int) $r->parent_id === 0 ? ($parentFmt[(int) $r->id] ?? null) : ($parentFmt[(int) $r->parent_id] ?? null);
                if ($f) $map[(int) $r->id] = $f;
            }
            return $map;
        });
    }

    /** 'artistkey|fmt' => ['pico' => n, 'hollywood' => n], in-store sales, last 12 months. */
    public function storeIndex()
    {
        return Cache::remember('sells-online:' . self::CACHE_VER . ':store:' . $this->businessId, now()->addHours(self::CACHE_HOURS), function () {
            $storeOf = $this->storeOf();
            $locs = array_keys(array_filter($storeOf, function ($s) { return $s === 'pico' || $s === 'hollywood'; }));
            $catFmt = $this->categoryFormats();
            $idx = [];
            if (!$locs || !$catFmt) return $idx;
            $rows = DB::table('transaction_sell_lines as tsl')
                ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
                ->join('products as p', 'p.id', '=', 'tsl.product_id')
                ->where('t.business_id', $this->businessId)->where('t.type', 'sell')->where('t.status', 'final')
                ->whereRaw("COALESCE(t.channel, 'in_store') IN ('in_store', 'prepaid_pickup')")
                ->whereIn('t.location_id', $locs)
                ->where('t.transaction_date', '>=', now()->subDays(self::WINDOW_DAYS)->toDateTimeString())
                ->whereIn('p.category_id', array_keys($catFmt))
                ->groupBy('p.artist', 'p.name', 'p.category_id', 't.location_id')
                ->selectRaw('p.artist, p.name, p.category_id, t.location_id, SUM(tsl.quantity - COALESCE(tsl.quantity_returned, 0)) as qty')
                ->get();
            foreach ($rows as $r) {
                $q = (float) $r->qty;
                if ($q <= 0) continue;
                $a = self::productArtistKey($r->artist, $r->name);
                $f = $catFmt[(int) $r->category_id] ?? null;
                if ($a === '' || !$f) continue;
                $s = $storeOf[(int) $r->location_id];
                $idx[$a . '|' . $f][$s] = ($idx[$a . '|' . $f][$s] ?? 0) + $q;
            }
            return $idx;
        });
    }

    /** 'artistkey|fmt' => n, Discogs sales (channel discogs), last 12 months. */
    public function discogsIndex()
    {
        return Cache::remember('sells-online:' . self::CACHE_VER . ':discogs:' . $this->businessId, now()->addHours(self::CACHE_HOURS), function () {
            $catFmt = $this->categoryFormats();
            $rows = DB::table('transaction_sell_lines as tsl')
                ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
                ->leftJoin('products as p', 'p.id', '=', 'tsl.product_id')
                ->where('t.business_id', $this->businessId)->where('t.type', 'sell')->where('t.status', 'final')
                ->where('t.channel', 'discogs')
                ->where('t.transaction_date', '>=', now()->subDays(self::WINDOW_DAYS)->toDateTimeString())
                ->get(['p.sku', 'p.artist', 'p.name', 'p.category_id', 'tsl.legacy_title',
                    DB::raw('tsl.quantity - COALESCE(tsl.quantity_returned, 0) as qty')]);
            $idx = [];
            foreach ($rows as $r) {
                $q = (float) $r->qty;
                if ($q <= 0) continue;
                $title = trim((string) $r->legacy_title);
                if ($r->sku === 'NIV-DISCOGS-SALE' || ($title !== '' && trim((string) $r->artist) === '')) {
                    [$a, $f] = self::parseDiscogsDescription($title);
                } else {
                    $a = self::productArtistKey($r->artist, $r->name);
                    $f = $catFmt[(int) $r->category_id] ?? null;
                }
                if ($a === '' || !$f) continue;
                $idx[$a . '|' . $f] = ($idx[$a . '|' . $f] ?? 0) + $q;
            }
            return $idx;
        });
    }

    /**
     * Per candidate artist+format, per store: copies that sat on that store's
     * shelf EXPOSURE_DAYS+ inside the window (stock lots that came in 90+ days
     * ago and either arrived within the last 15 months or still have copies
     * left), and copies on hand there now.
     */
    public function exposure(array $cands, array $catFmt)
    {
        $out = [];
        $byFmt = [];
        foreach ($cands as $c) $byFmt[$c['fmt']][$c['akey']] = true;
        $storeOf = $this->storeOf();
        $locs = array_keys(array_filter($storeOf, function ($s) { return $s === 'pico' || $s === 'hollywood'; }));
        foreach ($byFmt as $fmt => $akeys) {
            $ck = 'sells-online:' . self::CACHE_VER . ':exp:' . $this->businessId . ':' . $fmt . ':' . md5(implode(',', array_keys($akeys)));
            $res = Cache::remember($ck, now()->addHours(self::CACHE_HOURS), function () use ($fmt, $akeys, $catFmt, $locs, $storeOf) {
                $catIds = array_keys(array_filter($catFmt, function ($f) use ($fmt) { return $f === $fmt; }));
                // One LIKE per artist on its longest word; very short names ("U2") go by exact name.
                $needles = [];
                $exact = [];
                foreach (array_keys($akeys) as $a) {
                    $w = explode(' ', $a);
                    usort($w, function ($x, $y) { return mb_strlen($y) <=> mb_strlen($x); });
                    if (mb_strlen($w[0]) >= 3) $needles[$w[0]] = true;
                    else { $exact[$a] = true; $exact['the ' . $a] = true; }
                }
                $products = DB::table('products')->where('business_id', $this->businessId)->whereIn('category_id', $catIds)
                    ->where(function ($q) use ($needles, $exact) {
                        if ($exact) $q->orWhereRaw('LOWER(TRIM(artist)) IN (' . implode(',', array_fill(0, count($exact), '?')) . ')', array_keys($exact));
                        foreach (array_keys($needles) as $n) {
                            $q->orWhereRaw('LOWER(artist) LIKE ?', ['%' . $n . '%'])
                              ->orWhere(function ($q2) use ($n) {
                                  $q2->where(function ($q3) { $q3->whereNull('artist')->orWhere('artist', ''); })
                                     ->whereRaw('LOWER(name) LIKE ?', ['%' . $n . '%']);
                              });
                        }
                    })->get(['id', 'artist', 'name', 'created_at']);
                $pidKey = [];
                $created = [];
                foreach ($products as $p) {
                    $a = self::productArtistKey($p->artist, $p->name);
                    if (isset($akeys[$a])) { $pidKey[(int) $p->id] = $a; $created[(int) $p->id] = (string) $p->created_at; }
                }
                $res = [];
                if (!$pidKey || !$locs) return $res;
                $oldBefore = now()->subDays(self::EXPOSURE_DAYS)->toDateTimeString();
                $windowFrom = now()->subDays(self::WINDOW_DAYS + self::EXPOSURE_DAYS)->toDateTimeString();
                foreach (array_chunk(array_keys($pidKey), 2000) as $chunk) {
                    $lots = DB::table('purchase_lines as pl')->join('transactions as t', 't.id', '=', 'pl.transaction_id')
                        ->whereIn('pl.product_id', $chunk)->whereIn('t.location_id', $locs)
                        ->whereIn('t.type', ['purchase', 'opening_stock', 'purchase_transfer'])
                        ->where('t.transaction_date', '<=', $oldBefore)
                        ->get(['pl.product_id', 't.location_id', 't.transaction_date', 'pl.quantity',
                            DB::raw('(pl.quantity - pl.quantity_sold - pl.quantity_adjusted - pl.quantity_returned) as left_qty')]);
                    foreach ($lots as $l) {
                        if ((string) $l->transaction_date < $windowFrom && (float) $l->left_qty <= 0) continue;
                        $s = $storeOf[(int) $l->location_id];
                        $a = $pidKey[(int) $l->product_id];
                        $res[$a][$s]['copies'] = ($res[$a][$s]['copies'] ?? 0) + max(0, (float) $l->quantity);
                    }
                    $stock = DB::table('variation_location_details')->whereIn('product_id', $chunk)->whereIn('location_id', $locs)
                        ->where('qty_available', '>', 0)->get(['product_id', 'location_id', 'qty_available']);
                    foreach ($stock as $v) {
                        $s = $storeOf[(int) $v->location_id];
                        $a = $pidKey[(int) $v->product_id];
                        $res[$a][$s]['on_hand'] = ($res[$a][$s]['on_hand'] ?? 0) + (float) $v->qty_available;
                        // Stock with no purchase lot (old imports): counts once the product is 90+ days old.
                        if ($created[(int) $v->product_id] !== '' && $created[(int) $v->product_id] <= $oldBefore) {
                            $res[$a][$s]['old_on_hand'] = ($res[$a][$s]['old_on_hand'] ?? 0) + (float) $v->qty_available;
                        }
                    }
                }
                return $res;
            });
            foreach ($res as $a => $byStore) {
                foreach ($byStore as $s => $e) {
                    $out[$a . '|' . $fmt][$s] = [
                        'copies' => (int) max($e['copies'] ?? 0, $e['old_on_hand'] ?? 0),
                        'on_hand' => (int) ($e['on_hand'] ?? 0),
                    ];
                }
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------

    public static function formatOf($s)
    {
        $s = mb_strtolower(trim((string) $s));
        if ($s === '' || strpos($s, 'gift') !== false || strpos($s, 'cover only') !== false) return null;
        if (preg_match('/vinyl|\blp\b|45 rpm|7"|12"|10"|\brecords?\b/', $s)) return 'Vinyl';
        if (preg_match('/\bcds?\b|compact disc/', $s)) return 'CD';
        if (preg_match('/cassette/', $s)) return 'Cassette';
        return null;
    }

    /** Discogs order line "Artist (2)* - Title (LP, Album)" => [artist key, format]. */
    public static function parseDiscogsDescription($d)
    {
        $d = trim((string) $d);
        if ($d === '') return ['', null];
        $parts = preg_split('/\s+[-\x{2013}]\s+/u', $d, 2);
        if (count($parts) < 2) return ['', null];
        $fmt = null;
        if (preg_match('/\(([^()]*)\)\s*$/u', $d, $m)) {
            $f = mb_strtolower($m[1]);
            if (preg_match('/\blp\b|\d+"|vinyl|flexi|\bshellac\b/', $f)) $fmt = 'Vinyl';
            elseif (preg_match('/\bcd\b|\bcdr\b|sacd|hdcd/', $f)) $fmt = 'CD';
            elseif (preg_match('/\bcass\b|cassette/', $f)) $fmt = 'Cassette';
        }
        return [self::artistKey($parts[0]), $fmt];
    }

    /** Product artist key; blank artist falls back to "ARTIST / TITLE" or "Artist - Title" names. */
    public static function productArtistKey($artist, $name)
    {
        $a = self::artistKey($artist);
        if ($a !== '') return $a;
        $parts = preg_split('/\s+(?:\/|-|\x{2013})\s+/u', trim((string) $name), 2);
        return count($parts) === 2 ? self::artistKey($parts[0]) : '';
    }

    public static function artistKey($s)
    {
        $s = mb_strtolower(trim((string) $s));
        $s = preg_replace('/\*+/u', '', $s);
        $s = preg_replace('/\s*\(\d+\)\s*/u', ' ', $s);
        $s = preg_replace('/,\s*the$/u', '', trim($s));
        $s = preg_replace('/^the\s+/u', '', $s);
        $s = str_replace('&', ' and ', $s);
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        if ($t !== false && $t !== '') $s = $t;
        $s = preg_replace('/[^a-z0-9]+/', ' ', $s);
        return trim(preg_replace('/\s+/', ' ', $s));
    }
}
