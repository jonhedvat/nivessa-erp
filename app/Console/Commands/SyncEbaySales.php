<?php

namespace App\Console\Commands;

use App\Services\Ebay\EbayErpLink;
use App\Services\Ebay\EbayInventoryApiClient;
use App\Services\EbayService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Paid eBay orders for items listed with the ERP's eBay +List button become ERP
 * sales (channel 'ebay') on the real product at its ship-from store, and the copy
 * leaves ERP stock. Orders with no ERP-listed item are left alone (still rung in
 * by hand). Idempotent on (import_source='ebay', import_external_id=orderId), and
 * skips orders someone already rang in with an "eBay order <id>" note.
 *
 *   php artisan nivessa:sync-ebay-sales            # dry run, last 3 days
 *   php artisan nivessa:sync-ebay-sales --commit
 */
class SyncEbaySales extends Command
{
    protected $signature = 'nivessa:sync-ebay-sales
                            {--business=1 : business_id}
                            {--user=1 : created_by user_id}
                            {--days=3 : Orders created within this many days}
                            {--commit : Actually write (default: dry run)}';

    protected $description = 'Record eBay orders for ERP-listed items as ERP sales and take the copy out of stock.';

    public function handle()
    {
        $bid = (int) $this->option('business');
        $uid = (int) $this->option('user');
        $commit = (bool) $this->option('commit');
        $days = max(1, (int) $this->option('days'));
        $this->info($commit ? 'COMMIT mode' : 'DRY RUN (add --commit to write)');

        $svc = new EbayService($bid);
        if (!$svc->isConfigured() || !$svc->isSellerConnected()) {
            $this->error('eBay seller account not connected.');
            \Log::error('eBay sales sync: seller not connected');
            return 1;
        }
        $client = new EbayInventoryApiClient($bid, $svc);
        $contactId = DB::table('contacts')->where('business_id', $bid)->where('is_default', 1)->whereNull('deleted_at')->orderBy('id')->value('id')
            ?: DB::table('contacts')->where('business_id', $bid)->whereIn('type', ['customer', 'both'])->whereNull('deleted_at')->orderBy('id')->value('id');

        $after = now()->subDays($days)->utc()->format('Y-m-d\TH:i:s.000\Z');
        $before = now()->addMinutes(5)->utc()->format('Y-m-d\TH:i:s.000\Z');
        $tot = ['created' => 0, 'dup' => 0, 'not_erp' => 0, 'unpaid' => 0];

        for ($offset = 0, $i = 0; $i < 20; $i++) {
            $resp = $svc->fetchOrders($after, $before, $offset, 200);
            if (!empty($resp['error'])) {
                $msg = $resp['error'] . (isset($resp['body']) ? ' - ' . substr((string) $resp['body'], 0, 200) : '');
                $this->error('eBay fetch failed: ' . $msg);
                \Log::error('eBay sales sync FAILED: ' . $msg);
                return 1;
            }
            foreach (($resp['orders'] ?? []) as $o) {
                $this->handleOrder($o, $bid, $uid, $contactId, $client, $commit, $tot);
            }
            $offset += 200;
            if ($offset >= (int) ($resp['total'] ?? 0)) {
                break;
            }
        }

        $this->line(sprintf('eBay orders: created=%d already-in-ERP=%d not-ERP-listed=%d unpaid/cancelled=%d', $tot['created'], $tot['dup'], $tot['not_erp'], $tot['unpaid']));
        return 0;
    }

    private function handleOrder(array $o, $bid, $uid, $contactId, EbayInventoryApiClient $client, $commit, array &$tot)
    {
        $oid = (string) ($o['orderId'] ?? '');
        $pay = (string) ($o['orderPaymentStatus'] ?? '');
        $cancel = (string) ($o['cancelStatus']['cancelState'] ?? '');
        if ($oid === '' || !in_array($pay, ['PAID', 'PARTIALLY_REFUNDED'], true) || $cancel === 'CANCELED') {
            $tot['unpaid']++;
            return;
        }

        $lines = [];
        $anyErp = false;
        foreach (($o['lineItems'] ?? []) as $li) {
            $link = EbayErpLink::bySkuOrItem($bid, $li['sku'] ?? '', $li['legacyItemId'] ?? null);
            $qty = max(1, (int) ($li['quantity'] ?? 1));
            $cost = (float) ($li['lineItemCost']['value'] ?? ($li['total']['value'] ?? 0));
            $lines[] = ['link' => $link, 'qty' => $qty, 'unit' => round($cost / $qty, 4), 'title' => (string) ($li['title'] ?? 'eBay item'), 'sku' => (string) ($li['sku'] ?? '')];
            $anyErp = $anyErp || (bool) $link;
        }
        if (!$anyErp) {
            $tot['not_erp']++;
            return;
        }

        $exists = DB::table('transactions')->where('business_id', $bid)->where(function ($q) use ($oid) {
            $q->where(function ($q2) use ($oid) {
                $q2->where('import_source', 'ebay')->where('import_external_id', $oid);
            })->orWhere('additional_notes', 'like', '%eBay order ' . $oid . '%')
              ->orWhere('additional_notes', 'like', '%ebay order #' . $oid . '%');
        })->exists();
        if ($exists) {
            $tot['dup']++;
            return;
        }

        // Ship-from store = the eBay offer's location (picked in the List popup).
        $locId = null;
        $binNotes = [];
        foreach ($lines as &$ln) {
            if (!$ln['link']) {
                continue;
            }
            $offer = $client->getOfferBySku($ln['sku'] !== '' ? $ln['sku'] : EbayErpLink::skuFor($ln['link']->product_id));
            $ln['loc'] = (is_array($offer) && !empty($offer['merchantLocationKey'])) ? $client->erpLocationForKey($offer['merchantLocationKey']) : null;
            if (!$ln['loc']) {
                $ln['loc'] = (int) DB::table('variation_location_details')->where('variation_id', $ln['link']->variation_id)
                    ->orderByDesc('qty_available')->value('location_id');
            }
            $locId = $locId ?: $ln['loc'];
            $binNotes[] = trim(($ln['link']->bin !== '' ? 'bin ' . $ln['link']->bin : 'no bin') . ' (' . mb_substr(trim(($ln['link']->artist ? $ln['link']->artist . ' - ' : '') . $ln['link']->name), 0, 60) . ')');
        }
        unset($ln);
        $locId = $locId ?: (int) DB::table('business_locations')->where('business_id', $bid)->orderBy('id')->value('id');
        $locName = (string) DB::table('business_locations')->where('id', $locId)->value('name');

        $total = (float) ($o['pricingSummary']['total']['value'] ?? 0);
        $buyer = (string) ($o['buyer']['username'] ?? '');
        $note = 'eBay order ' . $oid . ($buyer !== '' ? ' · buyer: ' . $buyer : '') . ' · ship from ' . $locName . ' · ' . implode('; ', $binNotes);
        $date = !empty($o['creationDate']) ? \Carbon\Carbon::parse($o['creationDate'])->setTimezone(config('app.timezone')) : now();

        $this->line(($commit ? 'RECORD ' : 'WOULD RECORD ') . $note . ' · $' . number_format($total, 2));
        $tot['created']++;
        if (!$commit) {
            return;
        }

        DB::beginTransaction();
        try {
            $txId = DB::table('transactions')->insertGetId([
                'business_id' => $bid, 'type' => 'sell', 'status' => 'final', 'payment_status' => 'paid',
                'contact_id' => $contactId, 'location_id' => $locId,
                'channel' => 'ebay', 'source' => 'ebay',
                'transaction_date' => $date->format('Y-m-d H:i:s'),
                'total_before_tax' => round($total, 4), 'tax_amount' => 0, 'discount_amount' => 0,
                'final_total' => round($total, 4),
                'additional_notes' => mb_substr($note, 0, 1000),
                'created_by' => $uid,
                'import_source' => 'ebay', 'import_external_id' => $oid,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            [$phProd, $phVar] = $this->placeholder($bid, $uid);
            foreach ($lines as $ln) {
                $prod = $ln['link'] ? (int) $ln['link']->product_id : $phProd;
                $var = $ln['link'] ? (int) $ln['link']->variation_id : $phVar;
                if ($ln['link']) {
                    DB::table('variation_location_details')
                        ->where('variation_id', $var)->where('location_id', $ln['loc'] ?: $locId)
                        ->where('qty_available', '>=', $ln['qty'])
                        ->decrement('qty_available', $ln['qty']);
                }
                DB::table('transaction_sell_lines')->insert([
                    'transaction_id' => $txId, 'product_id' => $prod, 'variation_id' => $var,
                    'quantity' => $ln['qty'], 'unit_price' => $ln['unit'], 'unit_price_inc_tax' => $ln['unit'], 'item_tax' => 0,
                    'import_source' => 'ebay', 'import_external_id' => $oid,
                    'legacy_title' => mb_substr($ln['title'], 0, 250),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('transaction_payments')->insert([
                'transaction_id' => $txId, 'business_id' => $bid, 'amount' => round($total, 4), 'method' => 'other',
                'paid_on' => $date->format('Y-m-d H:i:s'), 'created_by' => $uid, 'payment_for' => $contactId,
                'note' => mb_substr($note, 0, 250), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->error('write failed for eBay order ' . $oid . ': ' . $e->getMessage());
            \Log::error('eBay sales sync write failed ' . $oid . ': ' . $e->getMessage());
        }
    }

    private function placeholder($bid, $uid)
    {
        $pid = DB::table('products')->where('business_id', $bid)->where('name', 'eBay Sale')->value('id');
        if (!$pid) {
            $pid = DB::table('products')->insertGetId([
                'business_id' => $bid, 'name' => 'eBay Sale', 'type' => 'single', 'sku' => 'NIV-EBAY-SALE',
                'created_by' => $uid, 'enable_stock' => 0, 'is_inactive' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $vid = DB::table('variations')->where('product_id', $pid)->orderBy('id')->value('id');
        if (!$vid) {
            $pv = DB::table('product_variations')->insertGetId(['product_id' => $pid, 'name' => 'DUMMY', 'is_dummy' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $vid = DB::table('variations')->insertGetId([
                'product_id' => $pid, 'product_variation_id' => $pv, 'name' => 'DUMMY', 'sub_sku' => 'NIV-EBAY-SALE-0',
                'default_purchase_price' => 0, 'dpp_inc_tax' => 0, 'profit_percent' => 0, 'default_sell_price' => 0, 'sell_price_inc_tax' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        return [$pid, $vid];
    }
}
