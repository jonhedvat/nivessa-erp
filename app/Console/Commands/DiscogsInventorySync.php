<?php

namespace App\Console\Commands;

use App\Http\Controllers\DiscogsInventoryImportController;
use App\Services\DiscogsReleaseImportMapper;
use App\Services\DiscogsService;
use Illuminate\Console\Command;

/**
 * Discogs -> ERP inventory sync (Jon 12/14: "I thought it's all synced"). Records
 * listed straight on Discogs never reached the ERP unless someone ran the import
 * page by hand, so they were missing from the kallax pages and the camera.
 *
 * Walks every For Sale listing (newest first) and creates the ERP product for any
 * listing the ERP doesn't have yet, the same way the admin import page does
 * (Discogs Warehouse location, DG-{listing id} SKU, kallax from the Discogs
 * location). Skips listings already in the ERP: DG- SKUs, ERP Discogs-button
 * listings, products.discogs_listing_id. Never edits or deletes anything.
 *
 *   php artisan nivessa:discogs-inventory-sync            # dry run: counts + samples
 *   php artisan nivessa:discogs-inventory-sync --commit
 */
class DiscogsInventorySync extends Command
{
    protected $signature = 'nivessa:discogs-inventory-sync
                            {--business=1 : business_id}
                            {--user=1 : user id recorded as creator}
                            {--username=nivessa : Discogs seller account if the identity call fails}
                            {--max-pages=0 : stop after this many pages (0 = all)}
                            {--commit : actually create the products (default: dry run)}';

    protected $description = 'Create ERP products for Discogs For Sale listings the ERP does not have yet.';

    public function handle()
    {
        @ini_set('memory_limit', '1024M');
        $businessId = (int) $this->option('business');
        $userId = (int) $this->option('user');
        $commit = (bool) $this->option('commit');
        $maxPages = max(0, (int) $this->option('max-pages'));

        $svc = new DiscogsService($businessId);
        if (!$svc->isConfigured()) { $this->error('Discogs token not configured.'); return 1; }
        // The identity call can be rate limited too: retry, then fall back to the store account.
        $username = '';
        for ($try = 0; $try < 4 && $username === ''; $try++) {
            $username = $svc->identityUsername();
            if ($username === '') sleep(20);
        }
        if ($username === '') $username = (string) $this->option('username');
        if ($username === '') { $this->error('Could not read the Discogs username for this token.'); return 1; }

        $ctl = app(DiscogsInventoryImportController::class);
        $known = $ctl->loadImportedListingIdsFromDb();
        $this->line('Discogs user ' . $username . '; ERP already has ' . count($known) . ' listings.');

        $locationId = $commit ? $ctl->ensureLocationByName($businessId, 'Discogs Warehouse', $userId) : 0;
        $mapper = new DiscogsReleaseImportMapper();
        $page = 1; $pages = 1; $seen = 0; $missing = 0; $created = 0; $failed = 0; $samples = [];
        do {
            $resp = null;
            // The Discogs account is shared with the website syncs: wait out a busy minute instead of stopping.
            for ($try = 0; $try < 12; $try++) {
                $resp = $svc->fetchInventoryPage($username, $page, 100, 'For Sale');
                if (empty($resp['error'])) break;
                if ($try === 0 || $try % 4 === 3) $this->warn("page {$page}: " . $resp['error'] . ' (waiting)');
                sleep(!empty($resp['retry']) ? 65 : 10);
            }
            if (!empty($resp['error'])) { $this->error("Stopped at page {$page}: " . $resp['error']); break; }
            $pages = (int) ($resp['pagination']['pages'] ?? $pages);
            foreach ((array) ($resp['listings'] ?? []) as $row) {
                $seen++;
                $lid = (int) ($row['id'] ?? 0);
                if ($lid <= 0 || isset($known[$lid])) continue;
                $missing++;
                if (count($samples) < 15) $samples[] = $lid . ' | ' . ($row['release']['description'] ?? '') . ' | ' . ($row['location'] ?? '') . ' | $' . ($row['price']['value'] ?? '');
                if (!$commit) continue;
                try {
                    if ($ctl->createProductFromListing($businessId, $userId, $locationId, $row, $mapper, false)) { $created++; $known[$lid] = true; }
                } catch (\Throwable $e) {
                    $failed++;
                    \Log::warning('Discogs inventory sync row failed', ['listing_id' => $lid, 'error' => $e->getMessage()]);
                }
            }
            if ($page % 25 === 0) $this->line("page {$page}/{$pages}: seen {$seen}, missing {$missing}, created {$created}");
            $page++;
            usleep(2000000); // Discogs: ~60 requests a minute, shared with other syncs
        } while ($page <= $pages && (!$maxPages || $page <= $maxPages));

        $this->line('');
        $this->info("Listings seen: {$seen}. Not in the ERP: {$missing}. Created: {$created}. Failed: {$failed}." . ($commit ? '' : ' (dry run, nothing written)'));
        foreach ($samples as $s) $this->line('  ' . $s);
        return 0;
    }
}
