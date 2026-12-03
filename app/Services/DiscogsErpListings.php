<?php

namespace App\Services;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Links the ERP's Discogs button to Discogs both ways (Sarah 2026-12-03).
 *
 * One row per Discogs listing the ERP created (Discogs = one copy per
 * listing), only for copies the ERP moved into Discogs Warehouse:
 *  - a Discogs order for that listing takes the copy out of ERP stock
 *    (SyncDiscogsSales rings it up on the real product), and
 *  - when the product has fewer copies left in the ERP than live listings
 *    (sold in a store or on the website), the extra listings go to Draft on
 *    Discogs so they can't sell twice (nivessa:discogs-erp-listings).
 *
 * status: live | sold | unlisted (we set it to Draft) | gone (sold/removed
 * on Discogs some other way)
 */
class DiscogsErpListings
{
    const TABLE = 'discogs_erp_listings';

    protected static $ready = null;

    public static function ensureTable()
    {
        if (self::$ready !== null) {
            return self::$ready;
        }
        try {
            if (!Schema::hasTable(self::TABLE)) {
                Schema::create(self::TABLE, function (Blueprint $t) {
                    $t->bigIncrements('id');
                    $t->unsignedInteger('business_id');
                    $t->unsignedInteger('product_id');
                    $t->unsignedInteger('variation_id');
                    $t->unsignedInteger('location_id')->nullable();
                    $t->string('listing_id', 32)->unique();
                    $t->string('status', 16)->default('live');
                    $t->string('discogs_order_id', 32)->nullable();
                    $t->string('note', 255)->nullable();
                    $t->timestamps();
                    $t->index(['status', 'variation_id']);
                });
            }
            self::$ready = true;
        } catch (\Throwable $e) {
            \Log::warning('discogs_erp_listings table unavailable: ' . $e->getMessage());
            self::$ready = false;
        }
        return self::$ready;
    }

    /** Save new listings made by the ERP button (copies moved to $locationId). */
    public static function record($businessId, $productId, $variationId, $locationId, array $listingIds)
    {
        if (!self::ensureTable()) {
            return;
        }
        foreach (array_filter(array_map('strval', $listingIds)) as $lid) {
            if (DB::table(self::TABLE)->where('listing_id', $lid)->exists()) {
                continue;
            }
            DB::table(self::TABLE)->insert([
                'business_id' => (int) $businessId,
                'product_id' => (int) $productId,
                'variation_id' => (int) $variationId,
                'location_id' => $locationId ? (int) $locationId : null,
                'listing_id' => $lid,
                'status' => 'live',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Pick up listings made before this table existed, from the stock
     * transfer notes the Discogs button writes:
     * "Listed on Discogs (listing 123, 456) — location: ...".
     */
    public static function backfill($businessId)
    {
        if (!self::ensureTable()) {
            return 0;
        }
        $added = 0;
        $rows = DB::table('transactions as t')
            ->join('transaction_sell_lines as tsl', 'tsl.transaction_id', '=', 't.id')
            ->where('t.business_id', $businessId)
            ->where('t.type', 'sell_transfer')
            ->where('t.created_at', '>=', '2026-12-01')
            ->where('t.additional_notes', 'like', 'Listed on Discogs (listing %')
            ->select('t.id', 't.additional_notes', 'tsl.product_id', 'tsl.variation_id')
            ->get();
        if ($rows->isEmpty()) {
            return 0;
        }
        $discogsLoc = DB::table('business_locations')->where('business_id', $businessId)
            ->where('name', 'like', '%Discogs%')->orderBy('id')->value('id');
        foreach ($rows as $r) {
            if (!preg_match('/^Listed on Discogs \(listing ([0-9, ]+)\)/', (string) $r->additional_notes, $m)) {
                continue;
            }
            $ids = array_filter(array_map('trim', explode(',', $m[1])));
            $before = DB::table(self::TABLE)->whereIn('listing_id', $ids)->count();
            self::record($businessId, $r->product_id, $r->variation_id, $discogsLoc, $ids);
            $added += count($ids) - $before;
        }
        return $added;
    }

    /** The live tracked row for a Discogs listing id, or null. */
    public static function liveRow($listingId)
    {
        if ($listingId === null || $listingId === '' || !self::ensureTable()) {
            return null;
        }
        return DB::table(self::TABLE)->where('listing_id', (string) $listingId)->where('status', 'live')->first();
    }

    public static function mark($listingId, $status, $orderId = null, $note = null)
    {
        if (!self::ensureTable()) {
            return;
        }
        $set = ['status' => $status, 'updated_at' => now()];
        if ($orderId !== null) $set['discogs_order_id'] = (string) $orderId;
        if ($note !== null) $set['note'] = mb_substr((string) $note, 0, 255);
        DB::table(self::TABLE)->where('listing_id', (string) $listingId)->update($set);
    }
}
