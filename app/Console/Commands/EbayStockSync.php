<?php

namespace App\Console\Commands;

use App\Services\Ebay\EbayErpLink;
use App\Services\Ebay\EbayInventoryApiClient;
use App\Services\EbayService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Keeps eBay quantity = ERP stock at the ship-from store for items listed with
 * the ERP's eBay +List button. Sold in a store / on the website / counted out
 * -> eBay goes to 0 so it can't sell twice.
 *
 *   php artisan nivessa:ebay-stock-sync           # dry run
 *   php artisan nivessa:ebay-stock-sync --commit
 */
class EbayStockSync extends Command
{
    protected $signature = 'nivessa:ebay-stock-sync
                            {--business=1 : business_id}
                            {--commit : Actually change eBay (default: dry run)}
                            {--max=150 : Most eBay lookups per run}';

    protected $description = 'Push ERP stock to eBay quantity for ERP-listed items.';

    public function handle()
    {
        $bid = (int) $this->option('business');
        $commit = (bool) $this->option('commit');
        $budget = max(1, (int) $this->option('max'));
        $svc = new EbayService($bid);
        if (!$svc->isConfigured() || !$svc->isSellerConnected()) {
            $this->error('eBay seller account not connected.');
            return 1;
        }
        $client = new EbayInventoryApiClient($bid, $svc);

        $rows = DB::table('products')->where('business_id', $bid)
            ->whereNotNull('ebay_listing_id')->where('ebay_listing_id', '!=', '')
            ->where('listing_status', 'listed')
            ->orderBy('id')->get(['id', 'name']);
        $n = ['checked' => 0, 'same' => 0, 'changed' => 0, 'skipped' => 0, 'errors' => 0];

        foreach ($rows as $p) {
            $sku = EbayErpLink::skuFor($p->id);
            $varId = (int) DB::table('variations')->where('product_id', $p->id)->orderBy('id')->value('id');
            $cacheKey = 'ebay-offer:' . $sku;
            $offer = Cache::get($cacheKey);
            if (!$offer) {
                if ($budget-- <= 0) {
                    $n['skipped']++;
                    continue;
                }
                $offer = $client->getOfferBySku($sku);
                if (!is_array($offer) || isset($offer['error']) || empty($offer['offerId'])) {
                    $this->line("#{$p->id} {$sku}: no eBay offer" . (isset($offer['error']) ? ' (' . $offer['error'] . ')' : ''));
                    $n['errors']++;
                    continue;
                }
                $offer = ['offerId' => $offer['offerId'], 'loc' => $client->erpLocationForKey($offer['merchantLocationKey'] ?? ''), 'qty' => (int) ($offer['availableQuantity'] ?? 0), 'status' => $offer['status'] ?? ''];
                Cache::put($cacheKey, $offer, now()->addHours(6));
            }
            $n['checked']++;
            $q = DB::table('variation_location_details')->where('variation_id', $varId);
            if (!empty($offer['loc'])) {
                $q->where('location_id', $offer['loc']);
            }
            $erpQty = max(0, (int) $q->sum('qty_available'));
            if ($erpQty === (int) $offer['qty']) {
                $n['same']++;
                continue;
            }
            $this->line(($commit ? 'SET ' : 'WOULD SET ') . "#{$p->id} {$p->name}: eBay {$offer['qty']} -> {$erpQty}");
            if ($commit) {
                $r = $client->setQuantity($sku, $offer['offerId'], $erpQty);
                if ($r['success']) {
                    $offer['qty'] = $erpQty;
                    Cache::put($cacheKey, $offer, now()->addHours(6));
                    $n['changed']++;
                } else {
                    $this->error("  failed: {$r['msg']}");
                    \Log::warning("eBay stock sync #{$p->id}: {$r['msg']}");
                    Cache::forget($cacheKey);
                    $n['errors']++;
                }
            } else {
                $n['changed']++;
            }
        }
        $this->line(sprintf('eBay stock sync: listed=%d checked=%d same=%d %s=%d over-budget=%d errors=%d', count($rows), $n['checked'], $n['same'], $commit ? 'changed' : 'would-change', $n['changed'], $n['skipped'], $n['errors']));
        return 0;
    }
}
