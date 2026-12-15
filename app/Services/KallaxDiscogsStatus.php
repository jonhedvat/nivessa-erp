<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kallax "Not here" / found again -> the Discogs listing off sale / back on sale
 * (Jon 12/14). The website's own call for this sent Discogs only {status}, which
 * Discogs refuses (an edit needs release, condition and price), so records saved
 * as Not here stayed For Sale. The ERP now does it with the full listing.
 *
 * Off sale = Draft (kept on Discogs with photos, price, notes; never deleted).
 * Each change is queued, tried right away, and retried every minute while
 * Discogs is busy (the shared token gets 429s).
 */
class KallaxDiscogsStatus
{
    const TABLE = 'kallax_discogs_queue';
    const MAX_TRIES = 30;

    public static function ensureTable(): bool
    {
        try {
            if (!Schema::hasTable(self::TABLE)) {
                Schema::create(self::TABLE, function ($t) {
                    $t->increments('id');
                    $t->unsignedInteger('business_id');
                    $t->unsignedInteger('product_id')->index();
                    $t->string('want', 20);
                    $t->string('status', 20)->default('pending')->index();
                    $t->unsignedInteger('tries')->default(0);
                    $t->text('result')->nullable();
                    $t->timestamps();
                });
            }
            return true;
        } catch (\Throwable $e) {
            \Log::warning('KallaxDiscogsStatus table: ' . $e->getMessage());
            return false;
        }
    }

    /** $want: 'Draft' (off sale) or 'For Sale'. Replaces any pending change for the product. */
    public static function enqueue(int $business_id, int $productId, string $want): void
    {
        if (!self::ensureTable()) return;
        DB::table(self::TABLE)->where('product_id', $productId)->where('status', 'pending')->update(['status' => 'replaced', 'updated_at' => now()]);
        DB::table(self::TABLE)->insert(['business_id' => $business_id, 'product_id' => $productId, 'want' => $want, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** True if the ERP took this product's listing off sale and it hasn't been put back. */
    public static function wasDrafted(int $productId): bool
    {
        if (!self::ensureTable()) return false;
        $last = DB::table(self::TABLE)->where('product_id', $productId)->whereIn('status', ['done', 'pending'])->orderBy('id', 'desc')->value('want');
        return $last === 'Draft';
    }

    /** Discogs listings behind a product: DG-{id} SKU, the saved listing id, ERP-button listings. */
    public static function listingIds(int $productId): array
    {
        $lids = [];
        foreach (DB::table('variations')->where('product_id', $productId)->whereNull('deleted_at')->where('sub_sku', 'like', 'DG-%')->pluck('sub_sku') as $s) {
            if (preg_match('/^DG-(\d+)$/', (string) $s, $m)) $lids[] = $m[1];
        }
        if (Schema::hasColumn('products', 'discogs_listing_id')) {
            $l = DB::table('products')->where('id', $productId)->value('discogs_listing_id');
            if (preg_match('/^\d+$/', (string) $l)) $lids[] = (string) $l;
        }
        if (Schema::hasTable('discogs_erp_listings')) {
            foreach (DB::table('discogs_erp_listings')->where('product_id', $productId)->whereIn('status', ['live', 'unlisted'])->pluck('listing_id') as $l) $lids[] = (string) $l;
        }
        return array_values(array_unique($lids));
    }

    /**
     * Work the queue (only $onlyProduct when given). Stops at the first 429 and leaves
     * the rest for the next run. Returns [done, failed, left].
     */
    public static function process(int $business_id, int $maxCalls = 40, ?int $onlyProduct = null): array
    {
        if (!self::ensureTable()) return [0, 0, 0];
        $q = DB::table(self::TABLE)->where('business_id', $business_id)->where('status', 'pending')->orderBy('id');
        if ($onlyProduct) $q->where('product_id', $onlyProduct);
        $rows = $q->limit(200)->get();
        if ($rows->isEmpty()) return [0, 0, 0];
        $svc = new DiscogsService($business_id);
        if (!$svc->isConfigured()) return [0, 0, $rows->count()];
        $calls = 0; $done = 0; $failed = 0;
        foreach ($rows as $r) {
            if ($calls >= $maxCalls) break;
            // Only take a listing off sale while the ERP still has no copy, and only put it back while it has one.
            $qty = (float) DB::table('variation_location_details')->where('product_id', $r->product_id)->sum('qty_available');
            if (($r->want === 'Draft' && $qty > 0) || ($r->want === 'For Sale' && $qty <= 0)) {
                DB::table(self::TABLE)->where('id', $r->id)->update(['status' => 'skipped', 'result' => 'ERP stock is ' . $qty . ' now', 'updated_at' => now()]);
                continue;
            }
            $notes = []; $busy = false; $bad = false;
            foreach (self::listingIds((int) $r->product_id) as $lid) {
                $calls++;
                [$code, $listing] = $svc->getListing($lid);
                if ($code === 429) { $busy = true; break; }
                if ($code === 404) { $notes[] = $lid . ' gone'; continue; }
                if ($code !== 200 || !is_array($listing)) { $bad = true; $notes[] = $lid . ' http ' . $code; continue; }
                $st = (string) ($listing['status'] ?? '');
                if ($st === $r->want) { $notes[] = $lid . ' already ' . $st; continue; }
                if ($st === 'Sold' || ($r->want === 'Draft' && $st !== 'For Sale') || ($r->want === 'For Sale' && !in_array($st, ['Draft', 'Expired'], true))) { $notes[] = $lid . ' left ' . $st; continue; }
                $calls++;
                [$ok, $c2, $body] = $svc->setListingStatus($lid, $listing, $r->want);
                if ($c2 === 429) { $busy = true; break; }
                if ($ok) $notes[] = $lid . ' ' . $st . ' -> ' . $r->want;
                else { $bad = true; $notes[] = $lid . ' refused ' . $c2 . ' ' . mb_substr((string) (is_array($body) ? ($body['message'] ?? '') : ''), 0, 120); }
            }
            $tries = (int) $r->tries + 1;
            if ($busy || ($bad && $tries < self::MAX_TRIES)) {
                DB::table(self::TABLE)->where('id', $r->id)->update(['tries' => $tries, 'result' => ($busy ? 'Discogs busy; ' : '') . implode('; ', $notes), 'updated_at' => now()]);
                if ($busy) break;
                continue;
            }
            DB::table(self::TABLE)->where('id', $r->id)->update(['status' => $bad ? 'failed' : 'done', 'tries' => $tries, 'result' => $notes ? implode('; ', $notes) : 'no Discogs listing', 'updated_at' => now()]);
            $bad ? $failed++ : $done++;
        }
        $left = DB::table(self::TABLE)->where('business_id', $business_id)->where('status', 'pending')->count();
        return [$done, $failed, $left];
    }
}
