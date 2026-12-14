<?php

namespace App\Console\Commands;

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
        $res = \App\Services\DiscogsInventorySyncService::run((int) $this->option('business'), (int) $this->option('user'), [
            'commit' => (bool) $this->option('commit'),
            'max_pages' => (int) $this->option('max-pages'),
            'username' => (string) $this->option('username'),
            'log' => function ($m) { $this->line($m); },
        ]);
        $this->line('');
        $this->info("Listings seen: {$res['seen']}. Not in the ERP: {$res['missing']}. Created: {$res['created']}. Failed: {$res['failed']}."
            . ($this->option('commit') ? '' : ' (dry run, nothing written)') . ($res['complete'] ? ' Full pass complete.' : ''));
        if ($res['error']) $this->error($res['error']);
        foreach ($res['samples'] as $s) $this->line('  ' . $s);
        return $res['error'] && !$res['seen'] ? 1 : 0;
    }
}
