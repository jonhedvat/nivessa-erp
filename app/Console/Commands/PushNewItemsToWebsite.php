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
 * out once; a send the website did not accept is retried next minute.
 */
class PushNewItemsToWebsite extends Command
{
    protected $signature = 'nivessa:push-new-items {--dry : List what would be sent, send nothing} {--max=60}';
    protected $description = 'Send newly added products, stock and Discogs listings to nivessa.com.';

    public function handle()
    {
        $file = storage_path('app/nivessa-push-new.json');
        $state = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        $state = is_array($state) ? $state : [];
        $sent = (array) ($state['products'] ?? []);
        $sentListings = (array) ($state['listings'] ?? []);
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

        $todo = [];
        foreach ($want as $id => $sig) {
            if (($sent[$id]['sig'] ?? null) !== $sig) {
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
                if (isset($sentListings[$l->listing_id]) || count($listings) >= 20) {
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
        $now = time();
        // Small groups: the website takes 5 or fewer straight away and queues
        // bigger batches one at a time.
        foreach (array_chunk($todo, count($todo) > 20 ? 50 : 5, true) as $chunk) {
            if (!$notifier->pushProductChanged(array_keys($chunk))) {
                break;
            }
            foreach ($chunk as $id => $sig) {
                $sent[$id] = ['sig' => $sig, 'at' => $now];
            }
        }
        // Restocks of older products: the plain stock push also gets past the
        // website's 48h "just sold online" guard. Kept to small batches.
        $restocked = array_keys(array_filter($todo, function ($sig) { return $sig !== 'new'; }));
        if ($restocked && count($restocked) <= 10) {
            $old = DB::table('products')->whereIn('id', $restocked)->where('created_at', '<', $since)->pluck('id')->all();
            if ($old) {
                $notifier->push($old);
            }
        }
        if ($listings && $notifier->pushDiscogsListings($listings)) {
            foreach ($listings as $l) {
                $sentListings[$l['listing_id']] = $now;
            }
        }

        // Older than the look-back window can never match again.
        $sent = array_filter($sent, function ($s) use ($now) { return ($s['at'] ?? 0) > $now - 3 * 86400; });
        $sentListings = array_filter($sentListings, function ($at) use ($now) { return $at > $now - 3 * 86400; });
        file_put_contents($file, json_encode(['products' => $sent, 'listings' => $sentListings]), LOCK_EX);
        if ($todo || $listings) {
            $this->info('Sent ' . count($todo) . ' product(s), ' . count($listings) . ' Discogs listing(s).');
        }
        return 0;
    }
}
