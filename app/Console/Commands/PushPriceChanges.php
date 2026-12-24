<?php

namespace App\Console\Commands;

use App\Services\DiscogsService;
use App\Services\KallaxDiscogsStatus;
use App\Services\NivessaStockNotifier;
use Illuminate\Console\Command;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A price changed in the ERP reaches nivessa.com by itself (Sarah 2026-12-24:
 * Evann McIntosh - Mojo went from $75 to $35 here, the site kept $75).
 *
 * Compares every price with the last one sent, so it doesn't matter which
 * screen changed it (edit, bulk edit, Mass Add, markdowns, invoices, undo...).
 *  - Store items: the website re-reads the product from the ERP.
 *  - Items listed on Discogs: the shop shows the Discogs listing, and the
 *    nightly scan copies Discogs' price. So the price is changed on Discogs
 *    first, then on the website.
 *
 * Only a change made here is ever sent. Prices that already differed between
 * the ERP and Discogs when this started, or were changed on Discogs, are left alone.
 */
class PushPriceChanges extends Command
{
    protected $signature = 'nivessa:push-price-changes
                            {--business=1 : business_id}
                            {--dry : List what would be sent, send nothing}
                            {--max-discogs=10 : Most Discogs-listed products per run (shared rate limit)}
                            {--resend= : Send this product id\'s current price again}';

    protected $description = 'Send prices changed in the ERP to nivessa.com and to our Discogs listings.';

    const TABLE = 'variation_price_sent';
    const MAX_TRIES = 5;

    public function handle()
    {
        $businessId = (int) $this->option('business');
        $dry = (bool) $this->option('dry');

        if (!Schema::hasTable(self::TABLE)) {
            if ($dry) {
                $this->info('No saved prices yet; the first real run saves them and sends nothing.');
                return 0;
            }
            Schema::create(self::TABLE, function (Blueprint $t) {
                $t->unsignedInteger('variation_id')->primary();
                $t->decimal('price', 22, 4)->default(0);
                $t->unsignedTinyInteger('tries')->default(0);
                $t->timestamp('sent_at')->nullable();
            });
        }

        // New items start from the price they were added with
        // (nivessa:push-new-items puts those on the website).
        if (!$dry) {
            $t = self::TABLE;
            DB::insert("INSERT IGNORE INTO {$t} (variation_id, price, sent_at)
                SELECT v.id, COALESCE(v.sell_price_inc_tax, 0), NOW()
                FROM variations v LEFT JOIN {$t} s ON s.variation_id = v.id
                WHERE s.variation_id IS NULL AND v.deleted_at IS NULL");
        }

        $resend = (int) $this->option('resend');
        if ($resend > 0 && !$dry) {
            DB::table(self::TABLE)
                ->whereIn('variation_id', DB::table('variations')->where('product_id', $resend)->pluck('id'))
                ->update(['price' => -1, 'tries' => 0]);
        }

        $changed = DB::table('variations as v')
            ->join(self::TABLE . ' as s', 's.variation_id', '=', 'v.id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('p.business_id', $businessId)
            ->where('p.type', '!=', 'modifier')
            ->whereNull('v.deleted_at')
            ->whereRaw('ABS(COALESCE(v.sell_price_inc_tax, 0) - s.price) >= 0.005')
            ->orderBy('s.tries')
            ->orderBy('v.id')
            ->limit(500)
            ->get(['v.id', 'v.product_id', 'p.name', 's.price as old_price', DB::raw('COALESCE(v.sell_price_inc_tax, 0) as price')]);
        if ($changed->isEmpty()) {
            return 0;
        }

        $byProduct = $changed->groupBy('product_id');
        // Copies only in Discogs Warehouse show on the shop as their Discogs
        // listing, never as the ERP product.
        $warehouseOnly = DB::table('variation_location_details as vld')
            ->join('business_locations as bl', 'bl.id', '=', 'vld.location_id')
            ->whereIn('vld.product_id', $byProduct->keys()->all())
            ->where('vld.qty_available', '>', 0)
            ->groupBy('vld.product_id')
            ->havingRaw("SUM(CASE WHEN bl.name LIKE '%Discogs%' THEN 0 ELSE 1 END) = 0")
            ->pluck('vld.product_id')
            ->flip();

        $store = [];
        $listed = [];
        foreach ($byProduct as $pid => $rows) {
            $lids = KallaxDiscogsStatus::listingIds((int) $pid);
            // A single-price product only: which of several prices belongs to
            // a listing can't be told apart.
            if ($lids && $rows->count() === 1 && (float) $rows->first()->price > 0) {
                $listed[(int) $pid] = $lids;
            } else {
                $store[] = (int) $pid;
            }
        }

        if ($dry) {
            foreach ($byProduct as $pid => $rows) {
                foreach ($rows as $r) {
                    $this->line("#{$pid} {$r->name}: " . (float) $r->old_price . ' -> ' . (float) $r->price
                        . (isset($listed[(int) $pid]) ? ' | Discogs ' . implode(', ', $listed[(int) $pid]) : ''));
                }
            }
            return 0;
        }

        $notifier = new NivessaStockNotifier();

        $sent = 0;
        foreach (array_chunk($store, count($store) > 20 ? 50 : 5) as $ids) {
            $push = array_values(array_filter($ids, function ($id) use ($warehouseOnly) { return !isset($warehouseOnly[$id]); }));
            if ($push && !$notifier->pushProductChanged($push)) {
                break; // website not answering: next minute tries again
            }
            foreach ($ids as $id) $this->markSent($byProduct[$id]);
            $sent += count($ids);
        }

        $done = $listed ? $this->sendListed($businessId, $listed, $byProduct, $warehouseOnly, $notifier) : 0;
        $this->info("Sent {$sent} store price(s), {$done} of " . count($listed) . ' Discogs-listed price(s).');
        return 0;
    }

    /** Discogs first, then the website. Whatever is left goes next minute. */
    protected function sendListed($businessId, array $listed, $byProduct, $warehouseOnly, NivessaStockNotifier $notifier)
    {
        // Staff listing on Discogs right now get the shared rate limit.
        if ((int) \Cache::get('discogs-interactive-until', 0) > time()) {
            return 0;
        }
        $svc = new DiscogsService($businessId);
        if (!$svc->isConfigured()) {
            return 0;
        }
        $done = 0;
        foreach (array_slice($listed, 0, max(1, (int) $this->option('max-discogs')), true) as $pid => $lids) {
            $row = $byProduct[$pid]->first();
            $price = round((float) $row->price, 2);
            $forSite = [];
            $error = null;
            foreach ($lids as $lid) {
                [$code, $listing] = $svc->getListing($lid);
                if ($code === 429) return $done;
                if ($code === 404) continue;
                if ($code !== 200 || !is_array($listing)) { $error = "listing {$lid}: read HTTP {$code}"; continue; }
                $status = (string) ($listing['status'] ?? '');
                if (!in_array($status, ['For Sale', 'Draft', 'Expired'], true)) continue; // sold
                if (data_get($listing, 'price.currency', 'USD') !== 'USD') { $error = "listing {$lid}: not in USD"; continue; }
                $was = (float) data_get($listing, 'price.value');
                if (abs($was - $price) >= 0.005) {
                    [$ok, $code2, $data] = $svc->setListingPrice($lid, $listing, $price);
                    if ($code2 === 429) return $done;
                    if (!$ok) {
                        $error = "listing {$lid}: HTTP {$code2} " . (is_array($data) ? ($data['message'] ?? '') : '');
                        continue;
                    }
                    \Log::info("Price change: Discogs listing {$lid} ({$row->name}) {$was} -> {$price}");
                    $this->line("{$row->name}: Discogs listing {$lid} {$was} -> {$price}");
                }
                if ($status === 'For Sale') {
                    $forSite[] = ['listing_id' => (string) $lid, 'price' => $price];
                }
            }
            if ($forSite && !$notifier->pushDiscogsListings($forSite)) {
                $error = $error ?: 'website did not answer';
            }
            if (!isset($warehouseOnly[$pid]) && !$notifier->pushProductChanged([$pid])) {
                $error = $error ?: 'website did not answer';
            }
            if ($error === null) {
                $this->markSent($byProduct[$pid]);
                $done++;
                continue;
            }
            $tries = (int) DB::table(self::TABLE)->where('variation_id', $row->id)->value('tries') + 1;
            \Log::warning("Price change for product {$pid} not fully sent (try {$tries}): {$error}");
            $this->warn("{$row->name}: {$error} (try {$tries})");
            if ($tries >= self::MAX_TRIES) {
                $this->markSent($byProduct[$pid]);
            } else {
                DB::table(self::TABLE)->where('variation_id', $row->id)->update(['tries' => $tries]);
            }
        }
        return $done;
    }

    /** Remember the price that was read, so a newer edit still counts as a change. */
    protected function markSent($rows)
    {
        foreach ($rows as $r) {
            DB::table(self::TABLE)->where('variation_id', $r->id)
                ->update(['price' => $r->price, 'tries' => 0, 'sent_at' => now()]);
        }
    }
}
