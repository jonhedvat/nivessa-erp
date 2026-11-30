<?php

namespace App\Console\Commands;

use App\Services\DistributorCovers;
use App\Services\DistributorInvoiceIntake;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// Nightly: give products with a barcode SKU and no photo the distributor's cover
// (AMS jacket image, public by barcode). Only fills empty images. New titles that
// still have no cover after a few days are posted to the invoice-alert Slack.
class FillDistributorCovers extends Command
{
    protected $signature = 'products:distributor-covers {--days=120 : products created in the last N days} {--limit=1500} {--dry : report only, change nothing} {--no-alert}';

    protected $description = 'Fill missing product photos with the distributor cover (by barcode)';

    public function handle()
    {
        $days = (int) $this->option('days');
        $ids = DB::table('products')
            ->where(function ($q) { $q->whereNull('image')->orWhere('image', ''); })
            ->whereRaw("sku REGEXP '^[0-9]{12,13}$'")
            ->where('created_at', '>=', now()->subDays($days))
            ->orderByDesc('id')
            ->limit((int) $this->option('limit'))
            ->pluck('id')->map(function ($v) { return (int) $v; })->all();
        $dry = (bool) $this->option('dry');
        $res = DistributorCovers::fill($ids, $dry);
        $this->info(($dry ? '[dry] ' : '') . count($ids) . ' without a photo; filled ' . count($res['filled']) . ', AMS has none for ' . count($res['missing']) . '.');
        foreach (array_slice($res['filled'], 0, 20) as $f) $this->line('  + #' . $f['id'] . ' ' . $f['name']);

        // Alert on titles added 2-14 days ago that still have no cover anywhere.
        if (!$dry && !$this->option('no-alert')) {
            $stuck = DB::table('products')->whereIn('id', array_column($res['missing'], 'id'))
                ->whereBetween('created_at', [now()->subDays(14), now()->subDays(2)])
                ->orderByDesc('id')->limit(15)->pluck('name')->all();
            if ($stuck) {
                $text = 'Product photos: ' . count($stuck) . ' new title(s) still have no cover (AMS has no image for them):' . "\n- " . implode("\n- ", $stuck);
                if (!DistributorInvoiceIntake::slack($text)) $this->warn('No Slack webhook set; not posted: ' . $text);
            }
        }
        return 0;
    }
}
