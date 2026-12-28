<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

/**
 * Top 150 selling artists per store (Sarah 2026-12-28), linked from Training:
 * over $70 and not on this list = list it on Discogs instead of the floor.
 *
 * Copies of music sold at each store in the last 12 months, returns taken off.
 * Whatnot and website orders are left out, because they are not floor sales.
 * Artist names are folded the same way Store or Online? does it.
 * Read-only, recounted once a day.
 */
class TopArtistsController extends StoreOrDiscogsController
{
    const TOP = 150;

    public function index(Request $request)
    {
        if (!$this->allowed() && !auth()->user()->can('sell.create')) { abort(403); }
        $business_id = $request->session()->get('user.business_id');
        $stores = \Cache::remember('top_artists_v2_' . $business_id, now()->addHours(24), function () use ($business_id) {
            return $this->topByStore($business_id);
        });

        return view('products.top_artists', ['stores' => $stores, 'top' => self::TOP]);
    }

    protected function topByStore($business_id)
    {
        $storeOf = [];
        foreach (\DB::table('business_locations')->where('business_id', $business_id)->pluck('name', 'id') as $id => $name) {
            $n = mb_strtolower((string) $name);
            if (strpos($n, 'hollywood') !== false) { $storeOf[(int) $id] = 'Hollywood'; }
            elseif (strpos($n, 'pico') !== false) { $storeOf[(int) $id] = 'Pico'; }
        }
        $music = \DB::table('categories')->where('business_id', $business_id)->pluck('name', 'id')
            ->filter(function ($name) { return (bool) preg_match(self::MUSIC_CATEGORY, (string) $name); })->keys()->all();

        $rows = \DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->join('products as p', 'p.id', '=', 'tsl.product_id')
            ->where('t.business_id', $business_id)->where('t.type', 'sell')->where('t.status', 'final')
            ->where('t.transaction_date', '>=', now()->subYear()->toDateTimeString())
            ->whereIn('t.location_id', array_keys($storeOf))
            ->whereIn('p.category_id', $music)
            ->where(function ($q) { $q->where('t.is_whatnot', 0)->orWhereNull('t.is_whatnot'); })
            ->where(function ($q) { $q->whereNull('t.additional_notes')->orWhere('t.additional_notes', 'not like', 'Website order%'); })
            ->whereNotNull('p.artist')->where('p.artist', '!=', '')
            ->groupBy('t.location_id', 'p.artist')
            ->get(['t.location_id', 'p.artist', \DB::raw('SUM(tsl.quantity - COALESCE(tsl.quantity_returned, 0)) as qty')]);

        $out = ['Hollywood' => [], 'Pico' => []];
        $known = [];
        foreach ($rows as $r) { $known[$this->norm($r->artist)] = true; }
        foreach ($rows as $r) {
            $k = $this->norm($r->artist);
            // "Jackson, Michael" is the same artist as "Michael Jackson".
            if (substr_count((string) $r->artist, ',') === 1) {
                [$last, $first] = explode(',', (string) $r->artist);
                $flip = $this->norm(trim($first) . ' ' . trim($last));
                if (isset($known[$flip])) { $k = $flip; }
            }
            if ((float) $r->qty <= 0 || $k === '' || preg_match('/^(n a|na|none|unknown|various|various artists|va|soundtrack|misc)$/', $k)) { continue; }
            $s = $storeOf[(int) $r->location_id];
            $out[$s][$k]['qty'] = ($out[$s][$k]['qty'] ?? 0) + (float) $r->qty;
            // Show the spelling that sold the most copies.
            if ((float) $r->qty > ($out[$s][$k]['best'] ?? 0)) {
                $out[$s][$k]['best'] = (float) $r->qty;
                $out[$s][$k]['name'] = trim((string) $r->artist);
            }
        }
        foreach ($out as $s => $list) {
            usort($list, function ($a, $b) { return $b['qty'] <=> $a['qty'] ?: strcasecmp($a['name'], $b['name']); });
            $out[$s] = array_map(function ($a) { return ['name' => $a['name'], 'qty' => (int) $a['qty']]; }, array_slice($list, 0, self::TOP));
        }

        return $out;
    }
}
