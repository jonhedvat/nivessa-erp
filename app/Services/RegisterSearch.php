<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Fast matching for the register's product search (Sarah 2026-12-24: "its
 * taking much longer now"). Finds the matching ids first from products and
 * variations alone (~0.3s), so stock, categories and prices are only looked up
 * for what is shown. Joining everything before matching took ~1.4s per search.
 *
 * Same matches as ProductUtil::filterProduct with name + sku + artist: every
 * word in the title or artist, or the whole term in a SKU, or the product id.
 */
class RegisterSearch
{
    /** Most rows the register shows for one search; in stock first. */
    const LIMIT = 200;

    /** Above this many matches chainwide, pick the best LIMIT before fetching details. */
    const BROAD = 1500;

    /** Variation ids of active, for-sale products matching the term. */
    public static function variationIds(int $businessId, string $term): array
    {
        $words = array_values(array_filter(explode(' ', $term), function ($w) { return $w !== ''; }));
        if (!$words) return [];
        $sql = [];
        $bind = [$businessId];
        foreach ($words as $w) {
            $sql[] = '(name like ? or artist like ?)';
            array_push($bind, '%' . $w . '%', '%' . $w . '%');
        }
        $match = '(' . implode(' and ', $sql) . ') or artist like ? or sku like ?';
        array_push($bind, '%' . $term . '%', '%' . $term . '%');
        if (ctype_digit($term)) {
            $match .= ' or id = ?';
            $bind[] = (int) $term;
        }
        // One table at a time: joined, MySQL walks all variations first (~1.5s).
        // Nearly every product is this business's, so a straight read beats its index.
        $products = array_column(DB::select("select id from products use index (primary)
            where business_id = ? and is_inactive = 0 and not_for_selling = 0 and type != 'modifier' and ($match)", $bind), 'id');
        $ids = [];
        foreach (array_chunk($products, 5000) as $ch) {
            foreach (DB::select('select id from variations where deleted_at is null and product_id in (' . implode(',', array_map('intval', $ch)) . ')') as $r) $ids[(int) $r->id] = true;
        }
        $bySku = array_diff(array_column(DB::select('select id from variations where sub_sku like ?', ['%' . $term . '%']), 'id'), array_keys($ids));
        foreach (array_chunk($bySku, 5000) as $ch) {
            foreach (DB::select("select v.id from variations v join products p on p.id = v.product_id
                where v.id in (" . implode(',', array_map('intval', $ch)) . ") and v.deleted_at is null
                and p.business_id = ? and p.is_inactive = 0 and p.not_for_selling = 0 and p.type != 'modifier'", [$businessId]) as $r) $ids[(int) $r->id] = true;
        }
        return array_keys($ids);
    }

    /** The ids to fetch for one store: all of them, or for a broad search the best LIMIT. */
    public static function forStore(int $businessId, string $term, int $locationId): array
    {
        $ids = self::variationIds($businessId, $term);
        if (count($ids) <= self::BROAD) return $ids;
        $match = array_flip($ids);
        $keep = [];
        // An exact SKU or product id always stays.
        foreach (DB::table('variations')->where('sub_sku', $term)->pluck('id') as $id) if (isset($match[$id])) $keep[(int) $id] = true;
        if (ctype_digit($term)) foreach (DB::table('variations')->where('product_id', (int) $term)->pluck('id') as $id) if (isset($match[$id])) $keep[(int) $id] = true;
        foreach (self::inStock([$locationId]) as $r) {
            if (count($keep) >= self::LIMIT) break;
            if (isset($match[$r->variation_id])) $keep[(int) $r->variation_id] = true;
        }
        if (count($keep) < self::LIMIT) {
            foreach (DB::table('product_locations as pl')->join('variations as v', 'v.product_id', '=', 'pl.product_id')
                ->where('pl.location_id', $locationId)->pluck('v.id') as $id) {
                if (count($keep) >= self::LIMIT) break;
                if (isset($match[$id])) $keep[(int) $id] = true;
            }
        }
        return array_keys($keep);
    }

    /** First LIMIT rows (most stock first), never dropping an exact SKU or product id. */
    public static function cap($rows, string $term)
    {
        if (count($rows) <= self::LIMIT) return $rows;
        list($exact, $rest) = $rows->partition(function ($r) use ($term) {
            return strcasecmp((string) $r->sub_sku, $term) === 0 || (string) $r->product_id === $term;
        });
        return $exact->concat($rest)->take(self::LIMIT)->values();
    }

    /** Matching stock at the given stores, most copies first: rows of variation_id, location_id, qty_available. */
    public static function stockAt(int $businessId, string $term, array $locationIds, int $limit): array
    {
        $match = array_flip(self::variationIds($businessId, $term));
        if (!$match) return [];
        $out = [];
        foreach (self::inStock($locationIds) as $r) {
            if (!isset($match[$r->variation_id])) continue;
            $out[] = $r;
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    protected static function inStock(array $locationIds)
    {
        return DB::table('variation_location_details')->whereIn('location_id', $locationIds)->where('qty_available', '>', 0)
            ->orderByDesc('qty_available')->get(['variation_id', 'location_id', 'qty_available']);
    }
}
