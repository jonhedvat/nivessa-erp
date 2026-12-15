<?php

namespace App\Console\Commands;

use App\Http\Controllers\BinMoveController;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * A used record linked to Discogs lives at its kallax in Discogs Warehouse,
 * never in a store as well (Jon 2026-12-15: MC Breed and Bongripper showed
 * one copy in a store and one in Discogs Warehouse when there was only ever
 * one record).
 *
 * Used categories only, where one product is one physical copy. Sealed titles
 * with many copies (e.g. 27x an RSD title) keep their real store copies.
 *
 * Linked = a live ERP-button listing, a DG-{id} SKU (Discogs inventory import)
 * or a saved Discogs listing id with status "listed".
 *  - Nothing in Discogs Warehouse yet: the store copy is moved there with a
 *    normal stock transfer (shows in Stock Transfers).
 *  - Already a copy in Discogs Warehouse: the store copy is the same record
 *    counted twice (a stale count, a double-saved purchase), so it is set to 0
 *    and logged on the product.
 *
 *   php artisan nivessa:discogs-linked-to-warehouse            # dry run
 *   php artisan nivessa:discogs-linked-to-warehouse --commit
 */
class DiscogsLinkedToWarehouse extends Command
{
    protected $signature = 'nivessa:discogs-linked-to-warehouse
                            {--business=1 : business_id}
                            {--commit : Actually change stock (default: dry run)}
                            {--limit=500 : Most products per run}';

    protected $description = 'Used records linked to Discogs: store copy goes to Discogs Warehouse (no copy in both).';

    public function handle()
    {
        $businessId = (int) $this->option('business');
        $commit = (bool) $this->option('commit');
        $dg = DB::table('business_locations')->where('business_id', $businessId)->where('name', 'like', '%Discogs%')->orderBy('id')->first(['id', 'name']);
        if (!$dg) { $this->error('No Discogs Warehouse location.'); return 1; }
        $locName = DB::table('business_locations')->where('business_id', $businessId)->pluck('name', 'id')->all();

        $usedCats = DB::table('categories')->where('business_id', $businessId)->where('parent_id', 0)->whereNull('deleted_at')
            ->where('name', 'like', '%used%')->pluck('id')->map(function ($x) { return (int) $x; })->all();
        if (!$usedCats) { $this->info('No used categories.'); return 0; }

        // Store copies of used products.
        $rows = DB::table('variation_location_details as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('p.business_id', $businessId)->where('p.is_inactive', 0)->where('p.enable_stock', 1)
            ->whereIn('p.category_id', $usedCats)->where('v.location_id', '!=', $dg->id)->where('v.qty_available', '>', 0)
            ->get(['p.id', 'p.name', 'p.artist', 'p.listing_location', 'p.discogs_listing_id', 'p.listing_status', 'v.variation_id', 'v.location_id', 'v.qty_available']);
        if ($rows->isEmpty()) { $this->info('Nothing in stores.'); return 0; }
        $ids = $rows->pluck('id')->unique()->values()->all();

        $linked = [];
        foreach (array_chunk($ids, 2000) as $ch) {
            foreach (DB::table('variations')->whereIn('product_id', $ch)->whereNull('deleted_at')->where('sub_sku', 'like', 'DG-%')->pluck('product_id') as $pid) $linked[(int) $pid] = 'DG sku';
            if (\Schema::hasTable('discogs_erp_listings')) {
                foreach (DB::table('discogs_erp_listings')->whereIn('product_id', $ch)->where('status', 'live')->pluck('product_id') as $pid) $linked[(int) $pid] = 'ERP listing';
            }
        }
        foreach ($rows as $r) {
            if (!isset($linked[(int) $r->id]) && preg_match('/^\d+$/', (string) $r->discogs_listing_id) && strtolower((string) $r->listing_status) === 'listed') $linked[(int) $r->id] = 'listing id';
        }

        $wh = [];
        foreach (array_chunk(array_keys($linked), 2000) as $ch) {
            foreach (DB::table('variation_location_details')->where('location_id', $dg->id)->whereIn('product_id', $ch)
                ->groupBy('product_id')->select('product_id', DB::raw('SUM(qty_available) q'))->get() as $w) $wh[(int) $w->product_id] = (float) $w->q;
        }

        $moved = 0; $zeroed = 0; $n = 0;
        foreach ($rows as $r) {
            $pid = (int) $r->id;
            if (!isset($linked[$pid])) continue;
            if (++$n > (int) $this->option('limit')) break;
            $store = $locName[$r->location_id] ?? ('location ' . $r->location_id);
            $qty = (float) $r->qty_available;
            $label = trim(($r->artist ? $r->artist . ' - ' : '') . $r->name) . ' (p' . $pid . ', ' . $linked[$pid] . ', kallax ' . ($r->listing_location ?: '-') . ')';
            $inWh = $wh[$pid] ?? 0;
            if ($inWh < 1) {
                // Not in Discogs Warehouse yet: move one copy there (used = one record).
                $this->line(($commit ? 'MOVE ' : 'would MOVE ') . "{$label}: {$store} {$qty} -> " . ($qty - 1) . ", {$dg->name} 0 -> 1");
                if ($commit) {
                    try {
                        $price = (float) DB::table('variations')->where('id', $r->variation_id)->value('default_purchase_price');
                        DB::transaction(function () use ($businessId, $r, $dg, $pid, $price) {
                            app(BinMoveController::class)->transfer($businessId, (int) $r->location_id, (int) $dg->id,
                                [['product_id' => $pid, 'variation_id' => (int) $r->variation_id, 'qty' => 1, 'price' => $price]],
                                'Linked to Discogs: copy lives at its kallax' . ($r->listing_location ? ' (' . $r->listing_location . ')' : '') . ', not in the store', 1);
                        });
                        $wh[$pid] = 1;
                        $moved++;
                        try { (new \App\Services\NivessaStockNotifier())->push([$pid]); } catch (\Throwable $e) {}
                    } catch (\Throwable $e) {
                        $this->error("  move failed: " . $e->getMessage());
                    }
                }
                continue;
            }
            // Already in Discogs Warehouse: the store copy is the same record counted twice.
            $this->line(($commit ? 'ZERO ' : 'would ZERO ') . "{$label}: {$store} {$qty} -> 0 ({$dg->name} has {$inWh})");
            if ($commit) {
                DB::table('variation_location_details')->where('variation_id', $r->variation_id)->where('location_id', $r->location_id)->update(['qty_available' => 0, 'updated_at' => now()]);
                try {
                    $p = \App\Product::find($pid);
                    activity()->performedOn($p)->withProperties(['update_note' => $p->name . ' - linked to Discogs, the copy is in ' . $dg->name
                        . ($r->listing_location ? ' (' . $r->listing_location . ')' : '') . ': ' . $store . ': ' . $qty . ' -> 0'])->log('stock_changed');
                } catch (\Throwable $e) {}
                try { (new \App\Services\NivessaStockNotifier())->push([$pid]); } catch (\Throwable $e) {}
                $zeroed++;
            }
        }
        $this->info(($commit ? '' : '[dry run] ') . "linked used products in stores: " . count(array_intersect_key($linked, array_flip($ids))) . ", moved {$moved}, zeroed {$zeroed}");
        return 0;
    }
}
