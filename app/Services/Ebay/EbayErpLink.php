<?php

namespace App\Services\Ebay;

use Illuminate\Support\Facades\DB;

/**
 * Links between eBay and ERP for items listed with the ERP's eBay +List button.
 * SKU = variation sub_sku (else product sku, else NIV-<product id>), see
 * EbayProductListingMapper::resolveSku.
 */
class EbayErpLink
{
    /** @return object|null {product_id, variation_id, name, artist, bin} */
    public static function bySkuOrItem($businessId, $sku, $legacyItemId = null)
    {
        $base = function () use ($businessId) {
            return DB::table('products as p')
                ->join('variations as v', 'v.product_id', '=', 'p.id')
                ->where('p.business_id', $businessId)
                ->whereNotNull('p.ebay_listing_id')->where('p.ebay_listing_id', '!=', '')
                ->select('p.id as product_id', 'v.id as variation_id', 'p.name', 'p.artist',
                    DB::raw("COALESCE(NULLIF(TRIM(p.bin_position), ''), TRIM(p.listing_location), '') as bin"))
                ->orderBy('v.id');
        };
        $sku = trim((string) $sku);
        if ($sku !== '') {
            $hit = $base()->where('v.sub_sku', $sku)->first()
                ?: $base()->where('p.sku', $sku)->first();
            if (!$hit && preg_match('/^NIV-(\d+)$/', $sku, $m)) {
                $hit = $base()->where('p.id', (int) $m[1])->first();
            }
            if ($hit) {
                return $hit;
            }
        }
        if ($legacyItemId) {
            return $base()->where('p.ebay_listing_id', (string) $legacyItemId)->first();
        }
        return null;
    }

    /** The SKU the +List button used for a product. */
    public static function skuFor($productId)
    {
        $v = DB::table('variations')->where('product_id', $productId)->orderBy('id')->value('sub_sku');
        if (!empty($v)) {
            return $v;
        }
        $p = DB::table('products')->where('id', $productId)->value('sku');
        return !empty($p) ? $p : 'NIV-' . $productId;
    }
}
