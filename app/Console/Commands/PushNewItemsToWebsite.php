<?php

namespace App\Console\Commands;

use App\Services\DiscogsErpListings;
use App\Services\NivessaStockNotifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Anything added in the ERP goes live on nivessa.com by itself (Sarah
 * 2026-12-24). Runs every minute and sends the website:
 *  - products created, or stock received (purchase / opening stock), in the
 *    last day, whatever screen added them (Mass Add, buy form, invoices...)
 *  - new Discogs listings the ERP made: kallax copies show on the shop as
 *    their Discogs listing, which used to wait for the nightly scan.
 *
 * A small state file remembers what was already sent, so each addition goes
 * out once, plus one repeat 10 minutes later (the website works through what
 * it accepted in memory, so a restart there can lose some; a repeat of
 * something it has changes nothing). A send it did not accept is retried
 * next minute.
 */
class PushNewItemsToWebsite extends Command
{
    protected $signature = 'nivessa:push-new-items {--dry : List what would be sent, send nothing} {--max=60}';
    protected $description = 'Send newly added products, stock and Discogs listings to nivessa.com.';

    const REPEAT_AFTER = 600; // seconds

    public function handle()
    {
        $now = time();
        $file = storage_path('app/nivessa-push-new.json');
        $state = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        $state = is_array($state) ? $state : [];
        $sent = (array) ($state['products'] ?? []);
        $sentListings = array_map(function ($s) {
            return is_array($s) ? $s : ['at' => (int) $s, 'n' => 1];
        }, (array) ($state['listings'] ?? []));
        $since = now()->subDay()->toDateTimeString();
        $max = max(1, (int) $this->option('max'));

        // Received units per product: a new purchase, or one marked received
        // later, changes the number and sends the product again.
        $received = DB::table('transactions as t')
            ->join('purchase_lines as pl', 'pl.transaction_id', '=', 't.id')
            ->whereIn('t.type', ['purchase', 'opening_stock'])
            ->where('t.status', 'received')
            ->where('t.updated_at', '>=', $since)
            ->groupBy('pl.product_id')
            ->selectRaw('pl.product_id, MAX(pl.id) as last_line, SUM(pl.quantity) as units')
            ->get();
        $want = [];
        foreach (DB::table('products')->where('created_at', '>=', $since)->where('type', '!=', 'modifier')->pluck('id') as $id) {
            $want[(int) $id] = 'new';
        }
        foreach ($received as $r) {
            $want[(int) $r->product_id] = $r->last_line . ':' . (float) $r->units;
        }

        // Copies that sit only in Discogs Warehouse show on the shop as their
        // Discogs listing, never as the ERP product. Leave them out: the
        // website matches by catalog number, so sending one could overwrite
        // another copy's listing.
        foreach (array_chunk(array_keys($want), 1000) as $ids) {
            $dwOnly = DB::table('variation_location_details as vld')
                ->join('business_locations as bl', 'bl.id', '=', 'vld.location_id')
                ->whereIn('vld.product_id', $ids)
                ->where('vld.qty_available', '>', 0)
                ->groupBy('vld.product_id')
                ->havingRaw("SUM(CASE WHEN bl.name LIKE '%Discogs%' THEN 0 ELSE 1 END) = 0")
                ->pluck('vld.product_id');
            foreach ($dwOnly as $id) {
                unset($want[(int) $id]);
            }
        }

        $todo = [];
        foreach ($want as $id => $sig) {
            $s = $sent[$id] ?? null;
            if (($s['sig'] ?? null) !== $sig || (($s['n'] ?? 1) < 2 && $s['at'] < $now - self::REPEAT_AFTER)) {
                $todo[$id] = $sig;
            }
        }
        ksort($todo);
        $todo = array_slice($todo, 0, $max, true);

        $listings = [];
        if (DiscogsErpListings::ensureTable()) {
            $rows = DB::table(DiscogsErpListings::TABLE . ' as l')
                ->join('products as p', 'p.id', '=', 'l.product_id')
                ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
                ->where('l.status', 'live')
                ->where('l.created_at', '>=', $since)
                ->orderBy('l.id')
                ->get(['l.listing_id', 'p.name', 'p.artist', 'p.discogs_release_id', 'p.product_custom_field1', 'p.listing_location', 'c.name as category']);
            foreach ($rows as $l) {
                $s = $sentListings[$l->listing_id] ?? null;
                $done = $s && (($s['n'] ?? 1) >= 2 || ($s['at'] ?? 0) >= $now - self::REPEAT_AFTER);
                if ($done || count($listings) >= 20) {
                    continue;
                }
                $img = trim((string) $l->product_custom_field1);
                $listings[] = [
                    'listing_id' => (string) $l->listing_id,
                    'release_id' => $l->discogs_release_id,
                    'name' => $l->name,
                    'artist' => $l->artist,
                    'image' => strpos($img, 'https://') === 0 ? $img : null,
                    'format' => trim(explode(' - ', (string) $l->category)[0]) ?: null,
                    'location' => $l->listing_location,
                ];
            }
        }

        if ($this->option('dry')) {
            $this->info(count($todo) . ' product(s) to send: ' . implode(', ', array_slice(array_keys($todo), 0, 40)));
            $this->info(count($listings) . ' Discogs listing(s) to send: ' . json_encode($listings));
            return 0;
        }

        $notifier = new NivessaStockNotifier();
        $restocked = array_keys(array_filter($todo, function ($sig, $id) use ($sent) { return $sig !== 'new' && ($sent[$id]['sig'] ?? null) !== $sig; }, ARRAY_FILTER_USE_BOTH));
        // Small groups: the website takes 5 or fewer straight away and queues
        // bigger batches one at a time.
        foreach (array_chunk($todo, count($todo) > 20 ? 50 : 5, true) as $chunk) {
            if (!$notifier->pushProductChanged(array_keys($chunk))) {
                break;
            }
            foreach ($chunk as $id => $sig) {
                $sent[$id] = ['sig' => $sig, 'at' => $now, 'n' => ($sent[$id]['sig'] ?? null) === $sig ? 2 : 1];
            }
        }
        // Restocks of older products: the plain stock push also gets past the
        // website's 48h "just sold online" guard. Kept to small batches.
        if ($restocked && count($restocked) <= 10) {
            $old = DB::table('products')->whereIn('id', $restocked)->where('created_at', '<', $since)->pluck('id')->all();
            if ($old) {
                $notifier->push($old);
            }
        }
        if ($listings && $notifier->pushDiscogsListings($listings)) {
            foreach ($listings as $l) {
                $sentListings[$l['listing_id']] = ['at' => $now, 'n' => isset($sentListings[$l['listing_id']]) ? 2 : 1];
            }
        }

        // Older than the look-back window can never match again.
        $sent = array_filter($sent, function ($s) use ($now) { return ($s['at'] ?? 0) > $now - 3 * 86400; });
        $sentListings = array_filter($sentListings, function ($s) use ($now) { return ($s['at'] ?? 0) > $now - 3 * 86400; });
        file_put_contents($file, json_encode(['products' => $sent, 'listings' => $sentListings]), LOCK_EX);
        if ($todo || $listings) {
            $this->info('Sent ' . count($todo) . ' product(s), ' . count($listings) . ' Discogs listing(s).');
        }
        return 0;
    }
}
