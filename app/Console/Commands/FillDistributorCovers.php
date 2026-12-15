<?php

namespace App\Console\Commands;

use App\Services\DistributorCovers;
use App\Services\DistributorInvoiceIntake;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// Nightly: give products with a barcode SKU and no photo the distributor's cover
// (AMS jacket image, public by barcode). Only fills empty images. New titles that
// still have no cover after a few days are posted to the invoice-alert Slack.
class FillDistributorCovers extends Command
{
    protected $signature = 'products:distributor-covers {--days=120 : products created in the last N days} {--limit=1500} {--dry : report only, change nothing} {--no-alert} {--fresh : retry barcodes that found nothing in the last 3 days}';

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
        DistributorCovers::$ignoreMissCache = (bool) $this->option('fresh');
        $res = DistributorCovers::fill($ids, $dry);
        $this->info(($dry ? '[dry] ' : '') . count($ids) . ' without a photo; filled ' . count($res['filled']) . ', AMS has none for ' . count($res['missing']) . '.');
        foreach (array_slice($res['filled'], 0, 50) as $f) $this->line('  + #' . $f['id'] . ' ' . $f['name'] . ' [' . ($f['source'] ?? 'AMS') . ']');

        if ($this->option('fresh') && !$dry) {
            DistributorInvoiceIntake::slack('Product photos: retry finished. Checked ' . count($ids) . ' product(s) with no photo, added ' . count($res['filled']) . ', still missing ' . count($res['missing']) . '.' . ($res['missing'] ? "\n- " . implode("\n- ", array_map(function ($m) { return $m['name'] . ' (' . $m['sku'] . ')'; }, array_slice($res['missing'], 0, 30))) : ''));
        }

        // Post covers taken from somewhere other than AMS so they can be checked.
        $other = array_values(array_filter($res['filled'], function ($f) { return ($f['source'] ?? 'AMS') !== 'AMS'; }));
        if (!$dry && $other && !$this->option('no-alert')) {
            $lines = array_map(function ($f) { return $f['name'] . ' (' . $f['source'] . ')'; }, array_slice($other, 0, 25));
            DistributorInvoiceIntake::slack('Product photos: added ' . count($other) . ' cover(s) AMS didn\'t have, matched by exact barcode and title:' . "\n- " . implode("\n- ", $lines));
        }

        // Alert on titles added 2-14 days ago that still have no cover anywhere.
        // Each product is posted once (not every night), one post per day even
        // if the job is started more than once.
        if (!$dry && !$this->option('no-alert')) {
            $rows = DB::table('products')->whereIn('id', array_column($res['missing'], 'id'))
                ->whereBetween('created_at', [now()->subDays(14), now()->subDays(2)])
                ->orderByDesc('id')->get(['id', 'name']);
            $rows = $rows->filter(function ($r) { return !Cache::has('distributor-covers:alerted:' . $r->id); });
            if ($rows->count() && Cache::add('distributor-covers:alert-day:' . now('America/Los_Angeles')->toDateString(), 1, now()->addHours(20))) {
                $counts = [];
                foreach ($rows as $r) $counts[$r->name] = ($counts[$r->name] ?? 0) + 1;
                $lines = [];
                foreach (array_slice($counts, 0, 15, true) as $n => $c) $lines[] = $n . ($c > 1 ? ' (' . $c . ' products with this name)' : '');
                $text = 'Product photos: ' . $rows->count() . ' new product(s) have no cover. No exact barcode match at AMS, Deezer, iTunes, MusicBrainz or Discogs, so please add a photo by hand:' . "\n- " . implode("\n- ", $lines);
                if (DistributorInvoiceIntake::slack($text)) {
                    foreach ($rows as $r) Cache::put('distributor-covers:alerted:' . $r->id, 1, now()->addDays(30));
                } else {
                    $this->warn('No Slack webhook set; not posted: ' . $text);
                }
            }
        }
        return 0;
    }
}
