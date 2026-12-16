<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Old stock aging plan (Jon 2026-12-15), the "Aging plan" tab of Dead Stock.
 *
 * Per store, every in-stock item that has sat 6+ months, grouped by section
 * (Category > Sub-category) and put in an action bucket:
 *   6+ months idle  -> put it online (Discogs)
 *   9+ months idle  -> mark it down
 *   12+ months idle -> bargain bin
 * "Idle" = days since the later of its last sale at this store and the last
 * time stock of it arrived at this store (purchase, opening stock or
 * transfer in), so a title that just got restocked doesn't count as old.
 * Never sold and no arrival record -> product created date.
 *
 * Report only: nothing here changes stock or prices. Open to staff like
 * Dead Stock (item level, no sales totals).
 */
class OldStockPlanController extends Controller
{
    const CACHE_MINUTES = 30;

    public static $buckets = [
        'bargain' => ['label' => '12+ months: bargain bin', 'short' => 'Bargain bin', 'min' => 365],
        'markdown' => ['label' => '9-12 months: mark down', 'short' => 'Mark down', 'min' => 270],
        'online' => ['label' => '6-9 months: put online (Discogs)', 'short' => 'Put online', 'min' => 180],
    ];

    public static function bucketFor(int $days)
    {
        foreach (self::$buckets as $k => $b) {
            if ($days >= $b['min']) return $k;
        }
        return null;
    }

    public static function stores(int $business_id): array
    {
        $out = [];
        foreach (DB::table('business_locations')->where('business_id', $business_id)->orderBy('id')->get(['id', 'name']) as $l) {
            $n = strtolower($l->name);
            if (strpos($n, 'pico') !== false || strpos($n, 'hollywood') !== false) {
                $out[(int) $l->id] = ucfirst($l->name);
            }
        }
        return $out;
    }

    /** Every 6+ month idle row at one store. Static so a read-only diag can call it. */
    public static function items(int $business_id, int $location_id): array
    {
        $rows = DB::table('variation_location_details as vld')
            ->join('variations as v', 'v.id', '=', 'vld.variation_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
            ->leftJoinSub(
                DB::table('product_racks')->where('location_id', $location_id)
                    ->groupBy('product_id')->selectRaw('product_id, MIN(rack) as rack, MIN(`row`) as `row`'),
                'pr', 'pr.product_id', '=', 'p.id'
            )
            ->where('p.business_id', $business_id)
            ->where('p.type', '!=', 'modifier')
            ->where('vld.location_id', $location_id)
            ->where('vld.qty_available', '>', 0)
            ->whereNull('v.deleted_at')
            ->get([
                'v.id as vid', 'p.id as pid', 'p.name', 'p.artist', 'v.sub_sku', 'p.created_at',
                'vld.qty_available as qty', 'v.sell_price_inc_tax as price', 'v.default_purchase_price as cost',
                'c.name as cat', 'sc.name as subcat', 'pr.rack', 'pr.row', 'p.bin_position',
            ]);

        $lastSale = [];
        foreach (DB::select("SELECT l.variation_id vid, MAX(t.transaction_date) d FROM transaction_sell_lines l
                JOIN transactions t ON t.id = l.transaction_id
                WHERE t.business_id = ? AND t.location_id = ? AND t.type = 'sell' AND t.status = 'final'
                GROUP BY l.variation_id", [$business_id, $location_id]) as $r) {
            $lastSale[(int) $r->vid] = $r->d;
        }
        $arrived = [];
        foreach (DB::select("SELECT pl.variation_id vid, MAX(t.transaction_date) d FROM purchase_lines pl
                JOIN transactions t ON t.id = pl.transaction_id
                WHERE t.business_id = ? AND t.location_id = ? AND t.type IN ('purchase', 'opening_stock', 'purchase_transfer')
                GROUP BY pl.variation_id", [$business_id, $location_id]) as $r) {
            $arrived[(int) $r->vid] = $r->d;
        }

        $today = Carbon::now('America/Los_Angeles')->startOfDay();
        $out = [];
        foreach ($rows as $r) {
            $sold = $lastSale[(int) $r->vid] ?? null;
            $in = $arrived[(int) $r->vid] ?? null;
            $since = max((string) $sold, (string) $in) ?: (string) $r->created_at;
            if ($since === '') continue;
            $days = Carbon::parse($since)->startOfDay()->diffInDays($today, false);
            $bucket = self::bucketFor((int) $days);
            if (!$bucket) continue;
            $bin = trim(implode(' ', array_filter([(string) $r->rack, (string) $r->row])));
            if ($bin === '') $bin = trim((string) $r->bin_position);
            $out[] = [
                'section' => trim(($r->cat ?: 'Uncategorized') . ($r->subcat ? ' › ' . $r->subcat : '')),
                'artist' => trim((string) $r->artist),
                'title' => trim((string) $r->name),
                'sku' => (string) $r->sub_sku,
                'bin' => $bin,
                'qty' => (float) $r->qty,
                'price' => round((float) $r->price, 2),
                'cost' => round((float) $r->cost, 2),
                'last_sold' => $sold ? substr($sold, 0, 10) : null,
                'arrived' => $in ? substr($in, 0, 10) : null,
                'days' => (int) $days,
                'bucket' => $bucket,
                'pid' => (int) $r->pid,
            ];
        }
        return $out;
    }

    public function index(Request $request)
    {
        $business_id = (int) $request->session()->get('user.business_id');
        $stores = self::stores($business_id);
        if (empty($stores)) abort(404);
        $location_id = (int) $request->input('location_id');
        if (!isset($stores[$location_id])) { reset($stores); $location_id = (int) key($stores); }

        $key = 'old_stock_plan_v1_' . $business_id . '_' . $location_id . '_' . date('Y-m-d');
        if ($request->get('refresh')) Cache::forget($key);
        $all = Cache::remember($key, now()->addMinutes(self::CACHE_MINUTES), function () use ($business_id, $location_id) {
            return ['items' => self::items($business_id, $location_id), 'at' => now()->toDateTimeString()];
        });
        $items = $all['items'];

        $bucket = array_key_exists($request->input('bucket'), self::$buckets) ? $request->input('bucket') : '';
        $section = (string) $request->input('section', '');
        $sort = $request->input('sort') === 'oldest' ? 'oldest' : 'shelf';

        // Totals per bucket and per section x bucket (whole store, before filters).
        $bucketTotals = [];
        foreach (self::$buckets as $k => $b) $bucketTotals[$k] = ['items' => 0, 'units' => 0, 'value' => 0.0, 'cost' => 0.0];
        $sections = [];
        foreach ($items as $it) {
            $v = $it['qty'] * $it['price'];
            $c = $it['qty'] * $it['cost'];
            $bucketTotals[$it['bucket']]['items']++;
            $bucketTotals[$it['bucket']]['units'] += $it['qty'];
            $bucketTotals[$it['bucket']]['value'] += $v;
            $bucketTotals[$it['bucket']]['cost'] += $c;
            if (!isset($sections[$it['section']])) {
                $sections[$it['section']] = ['units' => 0, 'value' => 0.0];
                foreach (self::$buckets as $k => $b) $sections[$it['section']][$k] = 0.0;
            }
            $sections[$it['section']]['units'] += $it['qty'];
            $sections[$it['section']]['value'] += $v;
            $sections[$it['section']][$it['bucket']] += $v;
        }
        ksort($sections, SORT_NATURAL | SORT_FLAG_CASE);

        $list = array_values(array_filter($items, function ($it) use ($bucket, $section) {
            return ($bucket === '' || $it['bucket'] === $bucket) && ($section === '' || $it['section'] === $section);
        }));
        usort($list, function ($a, $b) use ($sort) {
            $c = strnatcasecmp($a['section'], $b['section']);
            if ($c !== 0) return $c;
            if ($sort === 'oldest') return $b['days'] <=> $a['days'];
            return [$a['bin'], mb_strtolower($a['artist']), mb_strtolower($a['title'])] <=> [$b['bin'], mb_strtolower($b['artist']), mb_strtolower($b['title'])];
        });

        if ($request->input('export') === 'csv') {
            $name = 'old-stock-' . preg_replace('/[^a-z0-9]+/', '-', strtolower($stores[$location_id])) . '-' . date('Y-m-d') . '.csv';
            return response()->streamDownload(function () use ($list, $stores, $location_id) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['Store', 'Section', 'Bin', 'Artist', 'Title', 'SKU', 'Qty', 'Price', 'Value', 'Last sold here', 'Arrived here', 'Days idle', 'Action']);
                foreach ($list as $it) {
                    fputcsv($out, [$stores[$location_id], $it['section'], $it['bin'], $it['artist'], $it['title'], $it['sku'], $it['qty'], $it['price'], round($it['qty'] * $it['price'], 2), $it['last_sold'] ?: 'Never', $it['arrived'] ?: '', $it['days'], self::$buckets[$it['bucket']]['short']]);
                }
                fclose($out);
            }, $name, ['Content-Type' => 'text/csv']);
        }

        // The page lists items only for a section or bucket filter (a whole
        // store is ~10k+ rows); "all" shows everything for printing.
        $showAll = $request->input('show') === 'all';
        $showList = $showAll || $section !== '' || $bucket !== '';
        $limit = 3000;

        return view('report.old_stock_plan', [
            'stores' => $stores, 'location_id' => $location_id,
            'buckets' => self::$buckets, 'bucket' => $bucket, 'section' => $section, 'sort' => $sort,
            'bucketTotals' => $bucketTotals, 'sections' => $sections,
            'list' => $showList ? array_slice($list, 0, $showAll ? count($list) : $limit) : [],
            'listCount' => count($list), 'showList' => $showList, 'showAll' => $showAll, 'limit' => $limit,
            'generated_at' => $all['at'],
        ]);
    }
}
