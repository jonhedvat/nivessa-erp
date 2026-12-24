<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

/**
 * "Do we have it?" (Sarah 2026-10-08: "i should not have to see all this to
 * verify if i have an album in stock across 2 stores").
 * Search an album, get a total per format (Hollywood, Pico), then each item
 * with photo, title, artist, category, subcategory, format, bin and price
 * (Sarah 2026-12-24). Photos load after, from /reports/shelf-count/photos.
 * Read-only; any staff member who can see products can use it.
 */
class StockLookupController extends Controller
{
    public function index()
    {
        if (!auth()->user()->can('product.view') && !auth()->user()->can('sell.create')) { abort(403); }
        return view('products.stock_lookup');
    }

    public function data(Request $request)
    {
        if (!auth()->user()->can('product.view') && !auth()->user()->can('sell.create')) { abort(403); }
        $business_id = $request->session()->get('user.business_id');
        $q = trim((string) $request->query('q'));
        $words = array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($q)), function ($w) { return mb_strlen($w) >= 2; }));
        if (!$words) return response()->json(['groups' => []]);

        $locNames = \DB::table('business_locations')->where('business_id', $business_id)->pluck('name', 'id')->all();
        $query = \DB::table('products as p')
            ->join('variations as v', function ($j) { $j->on('v.product_id', '=', 'p.id')->whereNull('v.deleted_at'); })
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
            ->where('p.business_id', $business_id)->where('p.is_inactive', 0);
        foreach ($words as $w) {
            $query->where(function ($x) use ($w) {
                $like = '%' . $w . '%';
                $x->whereRaw('LOWER(p.name) LIKE ?', [$like])->orWhereRaw('LOWER(p.artist) LIKE ?', [$like])->orWhere('p.sku', 'like', $like);
            });
        }
        $rows = $query->groupBy('p.id')->limit(300)
            ->select('p.id', 'p.name', 'p.artist', 'p.sku', 'p.image', 'p.format', 'p.bin_position', \DB::raw('MAX(c.name) as cat'), \DB::raw('MAX(sc.name) as subcat'), \DB::raw('MAX(v.sell_price_inc_tax) as price'),
                \DB::raw("(select group_concat(concat(vld.location_id, ':', vld.qty_available) separator '|') from variation_location_details vld where vld.product_id = p.id) as stock"))
            ->get();

        $groups = [];
        foreach ($rows as $r) {
            $hw = 0; $pico = 0;
            foreach (array_filter(explode('|', (string) $r->stock)) as $part) {
                [$lid, $qty] = array_pad(explode(':', $part, 2), 2, 0);
                $n = mb_strtolower((string) ($locNames[(int) $lid] ?? ''));
                if (strpos($n, 'hollywood') !== false) $hw += max(0, (float) $qty);
                elseif (strpos($n, 'pico') !== false) $pico += max(0, (float) $qty);
            }
            $fmt = $r->cat ?: 'Other';
            if (!isset($groups[$fmt])) $groups[$fmt] = ['format' => $fmt, 'hw' => 0, 'pico' => 0, 'prices' => [], 'listings' => []];
            $groups[$fmt]['hw'] += $hw;
            $groups[$fmt]['pico'] += $pico;
            if (($hw + $pico) > 0 && (float) $r->price > 0) $groups[$fmt]['prices'][] = round((float) $r->price, 2);
            $groups[$fmt]['listings'][] = [
                'id' => (int) $r->id, 'name' => $r->name, 'artist' => trim((string) $r->artist), 'sku' => $r->sku,
                'category' => (string) $r->cat, 'subcategory' => (string) $r->subcat, 'format' => trim((string) $r->format), 'bin' => trim((string) $r->bin_position),
                'image' => $r->image ? (preg_match('#^https?://#i', $r->image) ? $r->image : asset('/uploads/img/' . rawurlencode($r->image))) : null,
                'hw' => $hw, 'pico' => $pico, 'price' => round((float) $r->price, 2),
            ];
        }
        foreach ($groups as &$g) {
            $g['prices'] = array_values(array_unique($g['prices']));
            sort($g['prices']);
            usort($g['listings'], function ($a, $b) { return ($b['hw'] + $b['pico']) <=> ($a['hw'] + $a['pico']); });
        }
        unset($g);
        $groups = array_values($groups);
        usort($groups, function ($a, $b) { return ($b['hw'] + $b['pico']) <=> ($a['hw'] + $a['pico']); });
        return response()->json(['groups' => $groups, 'listings' => count($rows)]);
    }

    /**
     * Register search, "Nivessa Stores Nearby" (Sarah 2026-12-24): what the
     * other store has in stock for the same search. Look-only, 30 rows.
     */
    public function nearby(Request $request)
    {
        if (!auth()->user()->can('product.view') && !auth()->user()->can('sell.create')) { abort(403); }
        $business_id = $request->session()->get('user.business_id');
        $term = trim((string) $request->query('term'));
        $words = array_values(array_filter(explode(' ', $term), function ($w) { return $w !== ''; }));
        $stores = [];
        foreach (\DB::table('business_locations')->where('business_id', $business_id)->pluck('name', 'id') as $id => $name) {
            if ((int) $id === (int) $request->query('location_id')) continue;
            foreach (['Hollywood', 'Pico'] as $store) {
                if (stripos((string) $name, $store) !== false) { $stores[(int) $id] = $store; break; }
            }
        }
        if (mb_strlen($term) < 2 || !$stores) return response()->json(['rows' => [], 'more' => false]);

        // Same matching as the register's own search (ProductUtil::filterProduct).
        $rows = \DB::table('variation_location_details as vld')
            ->join('variations as v', function ($j) { $j->on('v.id', '=', 'vld.variation_id')->whereNull('v.deleted_at'); })
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
            ->whereIn('vld.location_id', array_keys($stores))->where('vld.qty_available', '>', 0)
            ->where('p.business_id', $business_id)->where('p.is_inactive', 0)->where('p.not_for_selling', 0)
            ->where('p.type', '!=', 'modifier')->where('p.enable_stock', 1)
            ->where(function ($q) use ($words, $term) {
                $q->where(function ($all) use ($words) {
                    foreach ($words as $w) {
                        $all->where(function ($x) use ($w) {
                            $x->where('p.name', 'like', '%' . $w . '%')->orWhere('p.artist', 'like', '%' . $w . '%');
                        });
                    }
                })->orWhere('p.sku', 'like', '%' . $term . '%')->orWhere('v.sub_sku', 'like', '%' . $term . '%');
                if (ctype_digit($term)) $q->orWhere('p.id', (int) $term);
            })
            ->orderByDesc('vld.qty_available')->limit(31)
            ->get(['vld.location_id', 'vld.qty_available', 'p.name', 'p.artist', 'p.format', 'v.sub_sku', 'v.sell_price_inc_tax as price', 'c.name as category_name', 'sc.name as sub_category_name']);

        return response()->json([
            'rows' => $rows->take(30)->map(function ($r) use ($stores) {
                return ['store' => $stores[(int) $r->location_id], 'qty' => (float) $r->qty_available, 'price' => round((float) $r->price, 2),
                    'name' => $r->name, 'artist' => $r->artist, 'format' => $r->format, 'sub_sku' => $r->sub_sku,
                    'category_name' => $r->category_name, 'sub_category_name' => $r->sub_category_name];
            })->values(),
            'more' => $rows->count() > 30,
        ]);
    }
}
