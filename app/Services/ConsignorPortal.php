<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Consignor (supplier) portal (Sarah 2026-11-28).
 *
 * Suppliers who leave goods with us on consignment (first one: Simon Guindi's
 * shirts, taken in 11/26 as a normal purchase from his supplier contact) get
 * their own username + password at /consignor. They see which of their items
 * sold, which are still in the store, and what we owe them.
 *
 * Their goods = every purchase line on a purchase from their supplier contact
 * dated on/after `since`. Payout per unit sold comes from price tiers keyed on
 * the item's sticker price (e.g. $35 -> $20, $45 -> $30), regardless of any
 * register discount. Owed = earned - deductions - payouts recorded by staff.
 *
 * Accounts + payouts live in a JSON file in storage/ (no migration), like the
 * record consignment ledger. These logins are NOT ERP users: they can only
 * see this one page.
 *
 * storage/app/consignor-portal.json:
 *   { "accounts": { "simon": {
 *       "username", "password_hash", "name", "business_id", "contact_id",
 *       "since": "2026-11-26", "tiers": [{"price":35,"payout":20}, ...],
 *       "payouts": [{"date","amount","note","by"}],
 *       "deductions": [{"date","amount","note"}],   // e.g. postage, comes off what we owe
 *       "excluded_products": [170478],              // items removed from their page
 *       "created_at" } } }
 */
class ConsignorPortal
{
    public static function path(): string
    {
        return storage_path('app/consignor-portal.json');
    }

    public static function load(): array
    {
        $p = self::path();
        if (!is_file($p)) {
            return ['accounts' => []];
        }
        $j = json_decode((string) @file_get_contents($p), true);
        if (!is_array($j) || !isset($j['accounts']) || !is_array($j['accounts'])) {
            return ['accounts' => []];
        }
        return $j;
    }

    public static function save(array $data): void
    {
        $p = self::path();
        if (is_file($p)) {
            $dir = storage_path('app/admin-snapshots');
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @copy($p, $dir . '/consignor-portal-' . date('Ymd-His') . '.json');
        }
        $tmp = $p . '.tmp';
        file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        @rename($tmp, $p);
    }

    public static function account(string $username): ?array
    {
        $data = self::load();
        $key = strtolower(trim($username));
        return $data['accounts'][$key] ?? null;
    }

    /** "35:20,45:30" -> [['price'=>35,'payout'=>20], ...] */
    public static function parseTiers(string $s): array
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', trim($s)) as $pair) {
            if (!preg_match('/^\$?(\d+(?:\.\d+)?)\s*[:=]\s*\$?(\d+(?:\.\d+)?)$/', $pair, $m)) {
                continue;
            }
            $out[] = ['price' => (float) $m[1], 'payout' => (float) $m[2]];
        }
        usort($out, function ($a, $b) { return $a['price'] <=> $b['price']; });
        return $out;
    }

    public static function tiersText(array $tiers): string
    {
        return implode(', ', array_map(function ($t) {
            return '$' . self::n($t['price']) . ' → $' . self::n($t['payout']);
        }, $tiers));
    }

    public static function n($v): string
    {
        return rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
    }

    /** Payout for one unit with this sticker: exact tier, else the nearest tier's ratio. */
    public static function payoutFor(float $sticker, array $tiers): float
    {
        if (empty($tiers)) {
            return 0.0;
        }
        $best = null;
        foreach ($tiers as $t) {
            if (abs($t['price'] - $sticker) < 0.01) {
                return (float) $t['payout'];
            }
            if ($best === null || abs($t['price'] - $sticker) < abs($best['price'] - $sticker)) {
                $best = $t;
            }
        }
        if ($best['price'] <= 0) {
            return 0.0;
        }
        return round($sticker * $best['payout'] / $best['price'], 2);
    }

    /**
     * Everything the portal page shows for one account.
     * Returns items (one row per product), sold lines, totals.
     */
    public static function report(array $acct): array
    {
        $biz = (int) $acct['business_id'];
        $since = $acct['since'] . ' 00:00:00';
        $tiers = $acct['tiers'] ?? [];

        $lines = DB::table('purchase_lines as pl')
            ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
            ->join('products as p', 'p.id', '=', 'pl.product_id')
            ->join('variations as v', 'v.id', '=', 'pl.variation_id')
            ->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')
            ->where('t.business_id', $biz)
            ->where('t.type', 'purchase')
            ->where('t.contact_id', (int) $acct['contact_id'])
            ->where('t.transaction_date', '>=', $since)
            ->whereNotIn('pl.product_id', array_map('intval', $acct['excluded_products'] ?? []))
            ->orderBy('pl.id')
            ->get(['pl.product_id', 'pl.variation_id', 'pl.quantity', 'p.name', 'p.sku',
                'v.sell_price_inc_tax', 't.transaction_date', 'bl.name as store']);

        $items = [];
        foreach ($lines as $l) {
            $pid = (int) $l->product_id;
            if (!isset($items[$pid])) {
                $sticker = round((float) $l->sell_price_inc_tax, 2);
                $items[$pid] = [
                    'product_id' => $pid,
                    'name'       => $l->name,
                    'sku'        => $l->sku,
                    'sticker'    => $sticker,
                    'payout'     => self::payoutFor($sticker, $tiers),
                    'taken_in'   => 0,
                    'sold'       => 0,
                    'in_store'   => 0,
                    'intake'     => substr($l->transaction_date, 0, 10),
                    'store'      => $l->store,
                ];
            }
            $items[$pid]['taken_in'] += (int) round((float) $l->quantity);
        }

        $sales = [];
        if ($items) {
            $pids = array_keys($items);
            $rows = DB::table('transaction_sell_lines as l')
                ->join('transactions as t', 't.id', '=', 'l.transaction_id')
                ->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')
                ->where('t.business_id', $biz)
                ->where('t.type', 'sell')
                ->where('t.status', 'final')
                ->whereNull('l.parent_sell_line_id')
                ->whereIn('l.product_id', $pids)
                ->where('t.transaction_date', '>=', $since)
                ->orderBy('t.transaction_date')
                ->get(['l.product_id', 'l.quantity', 'l.quantity_returned', 't.transaction_date', 'bl.name as store']);
            foreach ($rows as $r) {
                $q = (int) round((float) $r->quantity - (float) ($r->quantity_returned ?? 0));
                if ($q <= 0) {
                    continue;
                }
                $it = &$items[(int) $r->product_id];
                $it['sold'] += $q;
                $sales[] = [
                    'date'    => $r->transaction_date,
                    'name'    => $it['name'],
                    'sku'     => $it['sku'],
                    'qty'     => $q,
                    'sticker' => $it['sticker'],
                    'payout'  => round($it['payout'] * $q, 2),
                    'store'   => $r->store,
                ];
                unset($it);
            }

            $stock = DB::table('variation_location_details')
                ->whereIn('product_id', $pids)
                ->groupBy('product_id')
                ->select('product_id', DB::raw('SUM(qty_available) as q'))
                ->pluck('q', 'product_id');
            foreach ($items as $pid => &$it) {
                $it['in_store'] = max(0, (int) round((float) ($stock[$pid] ?? 0)));
            }
            unset($it);
        }

        $earned = round(array_sum(array_column($sales, 'payout')), 2);
        $paid = round(array_sum(array_map(function ($p) { return (float) $p['amount']; }, $acct['payouts'] ?? [])), 2);
        $deducted = round(array_sum(array_map(function ($p) { return (float) $p['amount']; }, $acct['deductions'] ?? [])), 2);

        return [
            'items'      => array_values($items),
            'sales'      => array_reverse($sales), // newest first
            'taken_in'   => array_sum(array_column($items, 'taken_in')),
            'sold_units' => array_sum(array_column($sales, 'qty')),
            'in_store'   => array_sum(array_column($items, 'in_store')),
            'sales_total'=> round(array_sum(array_map(function ($s) { return $s['sticker'] * $s['qty']; }, $sales)), 2),
            'earned'     => $earned,
            'paid'       => $paid,
            'deducted'   => $deducted,
            'owed'       => round($earned - $deducted - $paid, 2),
        ];
    }
}
