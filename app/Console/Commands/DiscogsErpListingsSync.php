<?php

namespace App\Console\Commands;

use App\Services\DiscogsErpListings;
use App\Services\DiscogsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Takes Discogs listings made with the ERP's Discogs button off sale once the
 * ERP has no copy left to back them (sold in a store, on the website, or
 * counted out), so the same record can't sell twice (Sarah 2026-12-03).
 *
 * For each product: live listings vs. copies in the ERP (all locations). If
 * there are more listings than copies, the newest extra listings are set to
 * Draft on Discogs (not deleted, can be put back on sale). A listing that
 * already sold or was removed on Discogs is just marked as such.
 *
 *   php artisan nivessa:discogs-erp-listings           # dry run
 *   php artisan nivessa:discogs-erp-listings --commit
 */
class DiscogsErpListingsSync extends Command
{
    protected $signature = 'nivessa:discogs-erp-listings
                            {--business=1 : business_id}
                            {--commit : Actually change Discogs (default: dry run)}
                            {--max=40 : Most Discogs calls per run (rate limit)}';

    protected $description = 'Draft Discogs listings made by the ERP once the ERP has no copy left for them.';

    public function handle()
    {
        $businessId = (int) $this->option('business');
        $commit = (bool) $this->option('commit');
        $budget = max(1, (int) $this->option('max'));

        if (!DiscogsErpListings::ensureTable()) {
            $this->error('discogs_erp_listings table unavailable.');
            return 1;
        }
        $added = DiscogsErpListings::backfill($businessId);
        if ($added) {
            $this->line("Backfilled {$added} listing(s) from Discogs-button stock transfers.");
        }

        $live = DB::table(DiscogsErpListings::TABLE . ' as l')
            ->join('products as p', 'p.id', '=', 'l.product_id')
            ->where('l.business_id', $businessId)
            ->where('l.status', 'live')
            ->where('p.enable_stock', 1)
            ->orderBy('l.id', 'desc')
            ->select('l.listing_id', 'l.variation_id', 'p.name')
            ->get()
            ->groupBy('variation_id');
        if ($live->isEmpty()) {
            $this->info('No live ERP Discogs listings.');
            return 0;
        }

        $qty = DB::table('variation_location_details')
            ->whereIn('variation_id', $live->keys()->all())
            ->groupBy('variation_id')
            ->select('variation_id', DB::raw('SUM(qty_available) as qty'))
            ->pluck('qty', 'variation_id');

        $svc = new DiscogsService($businessId);
        if (!$svc->isConfigured()) {
            $this->error('Discogs API token not configured.');
            return 1;
        }

        $drafted = 0;
        $checked = 0;
        foreach ($live as $variationId => $rows) {
            $copies = max(0, (int) floor((float) ($qty[$variationId] ?? 0)));
            $extra = $rows->count() - $copies;
            if ($extra <= 0) {
                continue;
            }
            // Newest listings first (rows are ordered id desc).
            foreach ($rows->take($extra) as $r) {
                if ($checked >= $budget) {
                    $this->line("Hit the {$budget}-call limit; the rest go next run.");
                    break 2;
                }
                $checked++;
                $this->line("{$r->name}: {$rows->count()} listing(s), {$copies} cop(ies) in ERP → listing {$r->listing_id}");
                [$code, $listing] = $svc->getListing($r->listing_id);
                if ($code === 404) {
                    if ($commit) DiscogsErpListings::mark($r->listing_id, 'gone', null, 'Not on Discogs anymore (removed)');
                    $this->line('   already removed on Discogs');
                    continue;
                }
                if ($code !== 200 || !is_array($listing)) {
                    $this->warn("   Discogs HTTP {$code}, try again next run");
                    continue;
                }
                $status = (string) ($listing['status'] ?? '');
                if ($status !== 'For Sale') {
                    if ($commit) DiscogsErpListings::mark($r->listing_id, $status === 'Sold' ? 'sold' : 'gone', null, 'Discogs status: ' . $status);
                    $this->line("   already {$status} on Discogs");
                    continue;
                }
                if (!$commit) {
                    $this->line('   would set to Draft (dry run)');
                    continue;
                }
                [$ok, $code2, $data] = $svc->draftListing($r->listing_id, $listing);
                if ($ok) {
                    DiscogsErpListings::mark($r->listing_id, 'unlisted', null,
                        'Set to Draft ' . now()->format('Y-m-d H:i') . ': no copy left in the ERP');
                    $drafted++;
                    $this->line('   set to Draft');
                } else {
                    $msg = is_array($data) ? ($data['message'] ?? '') : '';
                    \Log::warning("Discogs draft failed for listing {$r->listing_id}: HTTP {$code2} {$msg}");
                    $this->warn("   Draft failed: HTTP {$code2} {$msg}");
                }
            }
        }

        $this->info(($commit ? 'Done' : 'Dry run done') . ": {$drafted} listing(s) set to Draft, {$checked} checked on Discogs.");
        return 0;
    }
}
