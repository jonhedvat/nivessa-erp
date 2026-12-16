<?php

namespace App\Console\Commands;

use App\Services\DiscogsInventorySyncService;
use App\Services\DiscogsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Discogs Warehouse count = what is really listed on Discogs (Sarah 2026-12-16:
 * the ERP showed ~1,800 more copies than Discogs had for sale, because the
 * inventory sync only ever adds listings and never takes away ones that sold
 * or were removed on Discogs).
 *
 * 1. Reads EVERY listing on the Discogs account (For Sale, Draft, Violation).
 *    If any page fails, it stops and changes nothing.
 * 2. For each Discogs Warehouse product in stock that is tied to Discogs
 *    listings (DG-{id} SKU, saved listing id, ERP Discogs-button listings):
 *    its count becomes the number of those listings still on Discogs.
 *    Draft / Violation listings count as still there (the record is on the shelf).
 * 3. Products with no Discogs listing tied to them are only counted, never changed.
 *
 * Every change is saved to a snapshot file first; --undo=<file> puts it back.
 *
 *   php artisan nivessa:discogs-warehouse-reconcile              # dry run
 *   php artisan nivessa:discogs-warehouse-reconcile --commit
 *   php artisan nivessa:discogs-warehouse-reconcile --undo=storage/app/discogs-reconcile/....json
 */
class DiscogsWarehouseReconcile extends Command
{
    protected $signature = 'nivessa:discogs-warehouse-reconcile
                            {--business=1 : business_id}
                            {--commit : Actually change stock (default: dry run)}
                            {--max-changes=4000 : Refuse to commit more changes than this}
                            {--undo= : Restore the counts saved in this snapshot file}';
    protected $description = 'Make Discogs Warehouse stock match the listings that are really on Discogs.';

    public function handle()
    {
        @ini_set('memory_limit', '1024M');
        $businessId = (int) $this->option('business');
        if ($this->option('undo')) {
            return $this->undo((string) $this->option('undo'));
        }
        $commit = (bool) $this->option('commit');
        $dg = DB::table('business_locations')->where('business_id', $businessId)->where('name', 'like', '%Discogs%')->orderBy('id')->first(['id', 'name']);
        if (!$dg) { $this->error('No Discogs Warehouse location.'); return 1; }

        // 1. Every listing still on Discogs.
        $svc = new DiscogsService($businessId);
        if (!$svc->isConfigured()) { $this->error('Discogs token not configured.'); return 1; }
        $user = DiscogsInventorySyncService::username($svc, 'nivessa');
        $onDiscogs = [];
        foreach (['For Sale', 'Draft', 'Violation'] as $status) {
            $page = 1; $pages = 1; $n = 0;
            do {
                $resp = null;
                for ($try = 0; $try < 10; $try++) {
                    $resp = $svc->fetchInventoryPage($user, $page, 100, $status);
                    if (empty($resp['error'])) break;
                    sleep(!empty($resp['retry']) ? 65 : 5);
                }
                if (!empty($resp['error'])) {
                    $this->error("Stopped: {$status} page {$page}: {$resp['error']}. Nothing changed.");
                    return 1;
                }
                $pages = (int) ($resp['pagination']['pages'] ?? $pages);
                $expected = (int) ($resp['pagination']['items'] ?? 0);
                foreach ((array) ($resp['listings'] ?? []) as $row) {
                    $lid = (int) ($row['id'] ?? 0);
                    if ($lid > 0) { $onDiscogs[$lid] = $status; $n++; }
                }
                $page++;
                usleep(1100000);
            } while ($page <= $pages);
            $this->line("Discogs {$status}: read {$n} of {$expected}.");
            if ($n < $expected * 0.98) {
                $this->error("Read fewer {$status} listings than Discogs reports ({$n} of {$expected}). Nothing changed.");
                return 1;
            }
        }

        // 2. Discogs Warehouse products in stock and the listings tied to each.
        $rows = DB::table('variation_location_details as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('p.business_id', $businessId)->where('p.is_inactive', 0)
            ->where('v.location_id', $dg->id)->where('v.qty_available', '>', 0)
            ->get(['p.id', 'p.name', 'p.artist', 'p.listing_location', 'p.discogs_listing_id', 'v.variation_id', 'v.qty_available']);
        $ids = $rows->pluck('id')->unique()->values()->all();
        $tied = [];
        foreach ($rows as $r) {
            if (preg_match('/^\d+$/', (string) $r->discogs_listing_id)) $tied[(int) $r->id][(int) $r->discogs_listing_id] = true;
        }
        foreach (array_chunk($ids, 2000) as $ch) {
            foreach (DB::table('variations')->whereIn('product_id', $ch)->where('sub_sku', 'like', 'DG-%')->get(['product_id', 'sub_sku']) as $v) {
                if (preg_match('/^DG-(\d+)$/', (string) $v->sub_sku, $m)) $tied[(int) $v->product_id][(int) $m[1]] = true;
            }
            if (\Schema::hasTable('discogs_erp_listings')) {
                foreach (DB::table('discogs_erp_listings')->whereIn('product_id', $ch)->get(['product_id', 'listing_id']) as $l) {
                    if (preg_match('/^\d+$/', (string) $l->listing_id)) $tied[(int) $l->product_id][(int) $l->listing_id] = true;
                }
            }
        }

        // 3. New count = tied listings still on Discogs (never more than now).
        $changes = []; $untied = 0; $untiedCopies = 0; $ok = 0;
        foreach ($rows as $r) {
            $pid = (int) $r->id;
            $qty = (float) $r->qty_available;
            if (empty($tied[$pid])) { $untied++; $untiedCopies += $qty; continue; }
            $live = 0;
            foreach (array_keys($tied[$pid]) as $lid) if (isset($onDiscogs[$lid])) $live++;
            $new = min($qty, (float) $live);
            if ($new >= $qty) { $ok++; continue; }
            $changes[] = ['product_id' => $pid, 'variation_id' => (int) $r->variation_id, 'location_id' => (int) $dg->id,
                'old' => $qty, 'new' => $new, 'label' => trim(($r->artist ? $r->artist . ' - ' : '') . $r->name),
                'kallax' => (string) $r->listing_location, 'listings' => array_keys($tied[$pid])];
        }
        $removed = array_sum(array_map(function ($c) { return $c['old'] - $c['new']; }, $changes));
        $this->info("Warehouse products in stock: " . count($rows) . ". Match Discogs: {$ok}. To lower: " . count($changes)
            . " ({$removed} copies). No Discogs listing tied (left alone): {$untied} ({$untiedCopies} copies).");
        foreach (array_slice($changes, 0, 25) as $c) {
            $this->line("  p{$c['product_id']} {$c['label']} | kallax " . ($c['kallax'] ?: '-') . " | {$c['old']} -> {$c['new']} | listings " . implode(',', $c['listings']));
        }
        if (!$commit) { $this->line('[dry run] nothing changed.'); return 0; }
        if (count($changes) > (int) $this->option('max-changes')) {
            $this->error('More changes than --max-changes (' . $this->option('max-changes') . '). Nothing changed.');
            return 1;
        }
        if (!$changes) return 0;

        $dir = storage_path('app/discogs-reconcile');
        @mkdir($dir, 0775, true);
        $file = $dir . '/' . date('Ymd-His') . '.json';
        file_put_contents($file, json_encode($changes));
        $this->line("Snapshot: {$file}");
        $done = 0;
        foreach ($changes as $c) {
            DB::table('variation_location_details')->where('variation_id', $c['variation_id'])->where('location_id', $c['location_id'])
                ->update(['qty_available' => $c['new'], 'updated_at' => now()]);
            try {
                $p = \App\Product::find($c['product_id']);
                activity()->performedOn($p)->withProperties(['update_note' => $p->name . ' - ' . $dg->name . ': ' . $c['old'] . ' -> ' . $c['new']
                    . ' (its Discogs listing sold or was taken down)'])->log('stock_changed');
            } catch (\Throwable $e) {}
            $done++;
        }
        try { (new \App\Services\NivessaStockNotifier())->push(array_column($changes, 'product_id')); } catch (\Throwable $e) {}
        $this->info("Lowered {$done} products. Undo: php artisan nivessa:discogs-warehouse-reconcile --undo={$file}");
        return 0;
    }

    private function undo(string $file)
    {
        if (!is_file($file)) $file = storage_path('app/discogs-reconcile/' . basename($file));
        $changes = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (!is_array($changes)) { $this->error("No snapshot at {$file}"); return 1; }
        foreach ($changes as $c) {
            DB::table('variation_location_details')->where('variation_id', $c['variation_id'])->where('location_id', $c['location_id'])
                ->update(['qty_available' => $c['old'], 'updated_at' => now()]);
        }
        try { (new \App\Services\NivessaStockNotifier())->push(array_column($changes, 'product_id')); } catch (\Throwable $e) {}
        $this->info('Restored ' . count($changes) . ' products from ' . $file);
        return 0;
    }
}
