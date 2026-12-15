<?php

namespace App\Console\Commands;

use App\Services\KallaxDiscogsStatus;
use App\Services\ReorderService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Works the kallax Discogs queue (Not here -> Draft, found -> For Sale).
 *   php artisan nivessa:kallax-discogs-status --commit
 *   php artisan nivessa:kallax-discogs-status --backfill --commit   # queue every Not here still at 0
 */
class KallaxDiscogsStatusRun extends Command
{
    protected $signature = 'nivessa:kallax-discogs-status {--business=1} {--backfill : Queue Draft for every kallax Not here record still at 0} {--commit} {--max=40}';
    protected $description = 'Kallax Not here / found: take Discogs listings off sale or put them back.';

    public function handle()
    {
        $b = (int) $this->option('business');
        if ($this->option('backfill')) {
            $n = 0;
            foreach (app(ReorderService::class)->loadState($b)['counts'] as $key => $c) {
                if ((int) ($c['qty'] ?? 1) !== 0 || strpos((string) ($c['bin_key'] ?? ''), 'kallax|') !== 0) continue;
                $pid = (int) explode(':', $key)[1];
                if ((float) DB::table('variation_location_details')->where('product_id', $pid)->sum('qty_available') > 0) continue;
                if (!KallaxDiscogsStatus::listingIds($pid)) continue;
                $n++;
                $this->line("queue Draft: product {$pid} ({$c['bin_key']} {$c['at']})");
                if ($this->option('commit') && !KallaxDiscogsStatus::wasDrafted($pid)) KallaxDiscogsStatus::enqueue($b, $pid, 'Draft');
            }
            $this->info("{$n} Not here record(s) with a Discogs listing" . ($this->option('commit') ? ' queued.' : ' (dry run).'));
        }
        if (!$this->option('commit')) return 0;
        [$done, $failed, $left] = KallaxDiscogsStatus::process($b, (int) $this->option('max'));
        if ($done || $failed || $this->option('backfill')) $this->info("Done {$done}, failed {$failed}, still waiting {$left}.");
        return 0;
    }
}
