<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Golden's Whatnot sales (Sarah 2026-10-23).
 *
 * Golden sells our stock on his Whatnot livestream and hands in a handwritten
 * commission sheet every 2 months. Store staff often forget to ring his sales
 * into the ERP, so items stay on the website and we can't see how far below
 * sticker he sold them. He gets a private link (no ERP login, he must not see
 * the rest of the business) where he looks items up by artist/title (barcodes
 * are often faded), marks them sold at the Whatnot price, and sees only his
 * own sales and commission. Owners see every Whatnot sale vs sticker on
 * /reports/whatnot-seller.
 *
 * Settings live in a JSON file (no migration needed), same as the time clock.
 */
class WhatnotSeller
{
    const SETTINGS_FILE = 'whatnot-seller/settings.json';
    const NOTE_TAG = 'WHATNOT-SELLER';
    const HOURS_FILE = 'whatnot-seller/hours.json';
    const ORDERS_FILE = 'whatnot-seller/whatnot-orders.json';
    const STREAMS_FILE = 'whatnot-seller/streams.json';
    const RECEIPTS_FILE = 'whatnot-seller/video-receipts.json';

    public static function settings(): array
    {
        $s = [];
        try {
            if (Storage::disk('local')->exists(self::SETTINGS_FILE)) {
                $s = json_decode(Storage::disk('local')->get(self::SETTINGS_FILE), true) ?: [];
            }
        } catch (\Throwable $e) {
            $s = [];
        }
        return array_merge([
            'business_id'        => null,
            'token'              => null,
            'seller_name'        => 'Golden',
            'user_id'            => null,   // ERP user the sales are credited to (optional)
            'per_item'           => 0.50,   // Sarah 10/23: $0.50 per item sold
            'hourly_rate'        => 18,     // plus $18/hour on stream
            'premium_pct'        => 10,     // sold more than 10% over sticker...
            'premium_per_item'   => 0.65,   // ...pays 65 cents instead (Sarah 10/23)
            'premium_start'      => '2026-10-26', // the 65 cents starts next week
            // Last payment Jon made (Venmo 10/15, $438.80 = 24h01m x $18 + $5
            // tips for 9/28-10/10; no per-item pay before that).
            'paid_thru'          => '2026-10-10',
            'last_paid_on'       => '2026-10-15',
            'last_paid_amount'   => 438.80,
            'min_pct_of_sticker' => 90,     // Jon allows $1 off per $10 (10%); lower = flagged
            'min_days_in_store'  => 30,     // items newer than this stay in the store
            'allow_rsd'          => false,  // Jon + Sarah 11/30: RSD titles never go on Whatnot
            'paid_through'       => null,   // Y-m-d, last day already paid out
        ], $s);
    }

    public static function saveSettings(array $s): void
    {
        Storage::disk('local')->put(self::SETTINGS_FILE, json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    public static function tokenValid($token): bool
    {
        $s = self::settings();
        return !empty($s['token']) && is_string($token) && hash_equals($s['token'], $token);
    }

    public static function now(): Carbon
    {
        return Carbon::now('America/Los_Angeles');
    }

    /**
     * In-stock items matching an artist/title/barcode search, with the rule
     * checks Golden sees before he puts something on the stream.
     */
    public static function search(int $businessId, string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return [];
        }
        $words = array_slice(array_filter(preg_split('/\s+/', mb_strtolower($q))), 0, 6);
        $s = self::settings();

        $match = function ($w) use ($q, $words) {
            $w->where('v.sub_sku', $q)->orWhere('p.sku', $q)
              ->orWhere(function ($ww) use ($words) {
                  foreach ($words as $word) {
                      $like = '%' . $word . '%';
                      $ww->where(function ($x) use ($like) {
                          $x->whereRaw('LOWER(p.name) LIKE ?', [$like])
                            ->orWhereRaw("LOWER(COALESCE(p.artist,'')) LIKE ?", [$like]);
                      });
                  }
              });
        };

        $rows = DB::table('products as p')
            ->join('variations as v', 'v.product_id', '=', 'p.id')
            ->join('variation_location_details as vld', 'vld.variation_id', '=', 'v.id')
            ->join('business_locations as bl', 'bl.id', '=', 'vld.location_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.business_id', $businessId)
            ->whereNull('v.deleted_at')
            ->where('vld.qty_available', '>', 0)
            ->where($match)
            ->orderByDesc('p.id')
            ->limit(40)
            ->get([
                'p.id as product_id', 'v.id as variation_id', 'p.name', 'p.artist', 'p.sku', 'v.sub_sku',
                'p.created_at', 'v.sell_price_inc_tax as price', 'vld.qty_available as qty',
                'vld.location_id', 'bl.name as location_name', 'c.name as category',
            ]);

        $rsdIds = [];
        try {
            $rsdIds = array_flip(\App\Http\Controllers\RsdOrderController::rsdProductIds($businessId));
        } catch (\Throwable $e) {
            \Log::warning('whatnot-seller rsd ids: ' . $e->getMessage());
        }
        $rsdBlocked = empty($s['allow_rsd']);

        $out = [];
        foreach ($rows as $r) {
            $days = $r->created_at ? Carbon::parse($r->created_at)->diffInDays(self::now()) : null;
            $tooNew = $days !== null && $days < (int) $s['min_days_in_store'];
            $isRsd = isset($rsdIds[(int) $r->product_id]);
            $out[] = [
                'product_id'    => (int) $r->product_id,
                'variation_id'  => (int) $r->variation_id,
                'location_id'   => (int) $r->location_id,
                'title'         => self::displayName($r->name, $r->artist),
                'category'      => (string) $r->category,
                'sku'           => (string) ($r->sub_sku ?: $r->sku),
                'price'         => round((float) $r->price, 2),
                'floor'         => round((float) $r->price * (float) $s['min_pct_of_sticker'] / 100, 2),
                'qty'           => (float) $r->qty,
                'store'         => (string) $r->location_name,
                'added'         => $r->created_at ? Carbon::parse($r->created_at)->format('m/d/y') : '',
                'too_new'       => $tooNew,
                'ok_after'      => ($tooNew && $r->created_at) ? Carbon::parse($r->created_at)->addDays((int) $s['min_days_in_store'])->format('m/d/y') : '',
                'rsd'           => $isRsd && $rsdBlocked,
                'sold'          => null,
            ];
        }

        // Copies with no stock left that sold in the last 60 days (website,
        // Discogs, store). The record can still be on the shelf waiting to be
        // shipped, so Golden must see it is taken before it goes on a stream.
        $inStockVars = array_flip(array_column($out, 'variation_id'));
        $since = self::now()->copy()->subDays(60)->format('Y-m-d H:i:s');
        $soldRows = DB::table('products as p')
            ->join('variations as v', 'v.product_id', '=', 'p.id')
            ->join('transaction_sell_lines as l', 'l.variation_id', '=', 'v.id')
            ->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->leftJoin('contacts as ct', 'ct.id', '=', 't.contact_id')
            ->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')
            ->where('p.business_id', $businessId)
            ->whereNull('v.deleted_at')
            ->where('t.type', 'sell')->where('t.status', 'final')
            ->where('t.transaction_date', '>=', $since)
            ->where($match)
            ->orderByDesc('t.transaction_date')
            ->limit(60)
            ->get([
                'p.id as product_id', 'v.id as variation_id', 'p.name', 'p.artist',
                't.transaction_date', 't.channel', 't.staff_note', 't.additional_notes', 'ct.name as contact_name',
                'bl.name as location_name',
            ]);
        $seen = [];
        foreach ($soldRows as $r) {
            $vid = (int) $r->variation_id;
            if (isset($inStockVars[$vid]) || isset($seen[$vid])) continue;
            $seen[$vid] = true;
            $left = (float) DB::table('variation_location_details')->where('variation_id', $vid)->sum('qty_available');
            if ($left > 0) continue;
            $out[] = [
                'product_id'   => (int) $r->product_id,
                'variation_id' => $vid,
                'location_id'  => 0,
                'title'        => self::displayName($r->name, $r->artist),
                'store'        => (string) $r->location_name,
                'rsd'          => isset($rsdIds[(int) $r->product_id]) && $rsdBlocked,
                'sold'         => [
                    'where' => self::soldWhere($r),
                    'date'  => Carbon::parse($r->transaction_date)->format('m/d/y'),
                ],
            ];
            if (count($seen) >= 15) break;
        }
        return $out;
    }

    /** Plain words for where a sale came from, for Golden's red SOLD note. */
    public static function soldWhere($t): string
    {
        $chan = strtolower(trim((string) ($t->channel ?? '')));
        $note = strtolower(ltrim((string) ($t->staff_note ?? '') . ' ' . (string) ($t->additional_notes ?? '')));
        if ($chan === 'web' || $chan === 'prepaid_pickup' || strtolower((string) ($t->contact_name ?? '')) === 'website customer' || strpos($note, 'website order') !== false) {
            return 'on nivessa.com';
        }
        if ($chan === 'discogs') return 'on Discogs';
        if ($chan === 'ebay') return 'on eBay';
        if ($chan === 'whatnot' || strpos((string) ($t->staff_note ?? ''), self::NOTE_TAG) === 0) return 'on Whatnot';
        return 'in the store';
    }

    public static function displayName($name, $artist): string
    {
        $name = trim((string) $name);
        $artist = trim((string) $artist);
        if ($artist !== '' && stripos($name, $artist) === false) {
            return $artist . ' - ' . $name;
        }
        return $name;
    }

    /**
     * Every Whatnot item sold (line level) in the window, with sticker, % of
     * sticker, how long it was in the store, and who put it in the ERP. The
     * monthly-statement rows (no line items) are left out on purpose.
     */
    public static function soldLines(int $businessId, string $from, string $to): array
    {
        $s = self::settings();
        $rows = DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->leftJoin('products as p', 'p.id', '=', 'tsl.product_id')
            ->leftJoin('variations as v', 'v.id', '=', 'tsl.variation_id')
            ->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')
            ->leftJoin('users as u', 'u.id', '=', 't.created_by')
            ->where('t.business_id', $businessId)
            ->where('t.type', 'sell')
            ->where('t.status', 'final')
            ->where('t.is_whatnot', 1)
            ->whereNull('tsl.parent_sell_line_id')
            ->whereDate('t.transaction_date', '>=', $from)
            ->whereDate('t.transaction_date', '<=', $to)
            ->orderByDesc('t.transaction_date')
            ->get([
                't.id as transaction_id', 't.invoice_no', 't.transaction_date', 't.staff_note', 'tsl.id as line_id',
                'bl.name as store', 'u.first_name as entered_by',
                'tsl.product_id', 'tsl.product_name as manual_name', 'tsl.quantity', 'tsl.quantity_returned',
                'tsl.unit_price_inc_tax', 'tsl.unit_price_before_discount', 'tsl.sell_line_note',
                'p.name', 'p.artist', 'p.created_at as product_created_at',
                'v.sell_price_inc_tax as sticker_now', 'v.default_purchase_price as cost',
            ]);

        $wnPrice = self::whatnotPriceByProduct($businessId);
        $rsdIds = [];
        try {
            $rsdIds = array_flip(\App\Http\Controllers\RsdOrderController::rsdProductIds($businessId));
        } catch (\Throwable $e) {
            \Log::warning('whatnot-seller rsd ids: ' . $e->getMessage());
        }
        $receiptPrice = [];
        $receiptCoupon = [];
        $inStack = [];
        foreach (self::receiptMatches($businessId) as $m) {
            if ($m['match']) { $receiptPrice[$m['match']['id']] = (float) $m['price']; $receiptCoupon[$m['match']['id']] = (float) $m['coupon']; }
            foreach ((array) $m['stack'] as $c) { $inStack[$c['id']] = $m['order']; }
        }
        $out = [];
        foreach ($rows as $r) {
            $qty = (float) $r->quantity - (float) $r->quantity_returned;
            if ($qty <= 0) {
                continue;
            }
            // Bag fees ride along on some POS rings; they aren't items he sold.
            if (preg_match('/\bbag fee\b/i', (string) ($r->product_id ? $r->name : $r->manual_name))) {
                continue;
            }
            $sold = (float) $r->unit_price_inc_tax;
            $fromWhatnot = false;
            // Staff ring Whatnot sales at the sticker; if Whatnot's report has
            // this item (by SKU), use what it really sold for.
            if ($r->product_id && isset($wnPrice[(int) $r->product_id]) && strpos((string) $r->staff_note, self::NOTE_TAG) !== 0) {
                $sold = (float) $wnPrice[(int) $r->product_id];
                $fromWhatnot = true;
            } elseif (isset($receiptPrice[(int) $r->line_id]) && strpos((string) $r->staff_note, self::NOTE_TAG) !== 0) {
                $sold = $receiptPrice[(int) $r->line_id];
                $fromWhatnot = true;
            }
            $sticker = $r->product_id ? (float) $r->sticker_now : null;
            $pct = ($sticker && $sticker > 0) ? round($sold / $sticker * 100) : null;
            $days = $r->product_created_at ? Carbon::parse($r->product_created_at)->diffInDays(Carbon::parse($r->transaction_date)) : null;
            $flags = [];
            if ($pct !== null && $pct < (int) $s['min_pct_of_sticker']) {
                $flags[] = 'Sold at ' . $pct . '% of sticker';
            } elseif ($sticker && $sold < $sticker - 0.009) {
                $flags[] = 'Under sticker by $' . number_format($sticker - $sold, 2);
            }
            if ($days === 0) {
                $flags[] = 'Added to ERP the day it sold';
            } elseif ($days !== null && $days < (int) $s['min_days_in_store']) {
                $flags[] = 'Only ' . $days . ' day' . ($days === 1 ? '' : 's') . ' in store';
            }
            if ($r->cost !== null && (float) $r->cost > 0 && $sold < (float) $r->cost) {
                $flags[] = 'Below our cost';
            }
            if ($r->product_id && isset($rsdIds[(int) $r->product_id]) && empty($s['allow_rsd'])) {
                $flags[] = 'RSD title (not allowed on Whatnot)';
            }
            if (!$r->product_id) {
                $flags[] = 'Not linked to a product';
            }
            $out[] = [
                'transaction_id' => (int) $r->transaction_id,
                'invoice_no'     => (string) $r->invoice_no,
                'date'           => Carbon::parse($r->transaction_date)->format('m/d/y'),
                'date_raw'       => Carbon::parse($r->transaction_date)->format('Y-m-d'),
                'title'          => $r->product_id ? self::displayName($r->name, $r->artist) : (string) ($r->manual_name ?: 'Item'),
                'store'          => (string) $r->store,
                'qty'            => $qty,
                'sold'           => round($sold, 2),
                'sticker'        => $sticker !== null ? round($sticker, 2) : null,
                'pct'            => $pct,
                'days_in_store'  => $days,
                'cost'           => $r->cost !== null ? round((float) $r->cost, 2) : null,
                'by_golden'      => strpos((string) $r->staff_note, self::NOTE_TAG) === 0,
                // True when 'sold' is the real Whatnot price (he marked it,
                // or it came from Whatnot), not just the sticker staff rang.
                'stack'          => $inStack[(int) $r->line_id] ?? null,
                'coupon'         => $receiptCoupon[(int) $r->line_id] ?? 0.0,
                'real'           => $fromWhatnot || strpos((string) $r->staff_note, self::NOTE_TAG) === 0 || strpos((string) $r->staff_note, 'WHATNOT-IMPORT') === 0,
                'entered_by'     => strpos((string) $r->staff_note, self::NOTE_TAG) === 0 ? $s['seller_name'] : (strpos((string) $r->staff_note, 'WHATNOT-IMPORT') === 0 ? 'Whatnot report' : (string) $r->entered_by),
                'note'           => trim((string) $r->sell_line_note . ''),
                'flags'          => $flags,
            ];
        }
        return $out;
    }

    /** Whatnot monthly statement totals typed in at /whatnot/import-statement. */
    public static function statementTotals(int $businessId, string $from, string $to): array
    {
        return DB::table('transactions')
            ->where('business_id', $businessId)
            ->where('type', 'sell')
            ->where('ref_no', 'like', 'WNS-%-REVENUE')
            ->whereDate('transaction_date', '>=', $from)
            ->whereDate('transaction_date', '<=', $to)
            ->orderBy('transaction_date')
            ->get(['transaction_date', 'final_total'])
            ->map(function ($r) {
                return ['month' => Carbon::parse($r->transaction_date)->format('Y-m'), 'total' => (float) $r->final_total];
            })->all();
    }

    /** Shows Golden logged: [{id, date (Y-m-d), hours, note, logged_at}]. */
    public static function hours(): array
    {
        try {
            if (Storage::disk('local')->exists(self::HOURS_FILE)) {
                return json_decode(Storage::disk('local')->get(self::HOURS_FILE), true) ?: [];
            }
        } catch (\Throwable $e) {
        }
        return [];
    }

    public static function saveHours(array $rows): void
    {
        usort($rows, function ($a, $b) { return strcmp($b['date'], $a['date']); });
        Storage::disk('local')->put(self::HOURS_FILE, json_encode(array_values($rows), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /** Whatnot show times: {key: {start: 'Y-m-d H:i' (LA), minutes}}. */
    public static function streams(): array
    {
        try {
            if (Storage::disk('local')->exists(self::STREAMS_FILE)) {
                return json_decode(Storage::disk('local')->get(self::STREAMS_FILE), true) ?: [];
            }
        } catch (\Throwable $e) {
        }
        return [];
    }

    /**
     * His paid hours are the Whatnot stream length (Sarah 2026-10-23), so this
     * lists the shows in the window as {date, hours, note}.
     */
    public static function hoursBetween(string $from, string $to): array
    {
        $out = [];
        foreach (self::streams() as $st) {
            $date = substr($st['start'], 0, 10);
            if ($date < $from || $date > $to) {
                continue;
            }
            $out[] = [
                'date' => $date,
                'hours' => round($st['minutes'] / 60, 2),
                'minutes' => (int) $st['minutes'],
                'url' => !empty($st['id']) ? 'https://www.whatnot.com/dashboard/analytics/shows/' . $st['id'] : null,
                'note' => 'Whatnot show ' . Carbon::parse($st['start'])->format('g:ia') . ', ' . intdiv($st['minutes'], 60) . 'h ' . str_pad($st['minutes'] % 60, 2, '0', STR_PAD_LEFT) . 'm',
            ];
        }
        usort($out, function ($a, $b) { return strcmp($b['date'], $a['date']); });
        return $out;
    }

    /** Tips buyers left on his shows (from the Whatnot reports), passed to him. */
    public static function tipsBetween(string $from, string $to): float
    {
        $t = 0.0;
        foreach (self::whatnotOrders() as $o) {
            if ($o['type'] === 'TIP' && $o['date'] >= $from && $o['date'] <= $to) {
                $t += (float) $o['earned'];
            }
        }
        return round($t, 2);
    }

    /** Everything he's owed for a window: items, show hours, tips. */
    public static function owed(int $businessId, string $from, string $to): array
    {
        $lines = self::soldLines($businessId, $from, $to);
        $shows = self::hoursBetween($from, $to);
        $minutes = array_sum(array_column($shows, 'minutes'));
        $pay = self::pay($lines, round($minutes / 60, 4), self::itemsSold($lines, $from, $to));
        $pay['minutes'] = $minutes;
        $pay['tips'] = self::tipsBetween($from, $to);
        $pay['total'] = round($pay['total'] + $pay['tips'], 2);
        $pay['shows'] = count($shows);
        return $pay;
    }

    public static function hoursLabel(int $minutes): string
    {
        return intdiv($minutes, 60) . 'h ' . str_pad($minutes % 60, 2, '0', STR_PAD_LEFT) . 'm';
    }

    /** True when a line sold more than premium_pct over its sticker. */
    public static function isPremium(array $l): bool
    {
        $s = self::settings();
        $pct = $s['premium_pct'];
        if ($s['premium_start'] && ($l['date_raw'] ?? '') < $s['premium_start']) {
            return false;
        }
        return $pct !== null && $pct !== '' && !empty($l['sticker']) && $l['sold'] > $l['sticker'] * (1 + (float) $pct / 100) + 0.0001;
    }

    /** What one sold line pays him. */
    public static function linePay(array $l): float
    {
        $s = self::settings();
        return round($l['qty'] * (float) (self::isPremium($l) ? $s['premium_per_item'] : $s['per_item']), 2);
    }

    /** $0.50 per item, $0.65 per premium item, + $18 per hour (Sarah 2026-10-23). */
    public static function pay(array $lines, float $hours, ?int $itemsOverride = null): array
    {
        $s = self::settings();
        $items = 0; $premium = 0;
        foreach ($lines as $l) {
            $items += $l['qty'];
            if (self::isPremium($l)) {
                $premium += $l['qty'];
            }
        }
        if ($itemsOverride !== null) {
            $items = $itemsOverride;
            $premium = min($premium, $items);
        }
        $itemPay = round(($items - $premium) * (float) $s['per_item'] + $premium * (float) $s['premium_per_item'], 2);
        $hourPay = round($hours * (float) $s['hourly_rate'], 2);
        return ['items' => $items, 'premium_items' => $premium, 'hours' => $hours, 'item_pay' => $itemPay, 'hour_pay' => $hourPay, 'total' => round($itemPay + $hourPay, 2)];
    }

    /** Rows imported from Whatnot's weekly order report CSVs, keyed by ledger id. */
    public static function whatnotOrders(): array
    {
        try {
            if (Storage::disk('local')->exists(self::ORDERS_FILE)) {
                return json_decode(Storage::disk('local')->get(self::ORDERS_FILE), true) ?: [];
            }
        } catch (\Throwable $e) {
        }
        return [];
    }

    /**
     * Parse one weekly order report CSV (Seller Hub > Finances > Statements &
     * Reports) and merge it in. Re-importing the same week changes nothing.
     * Returns [added, skipped].
     */
    public static function importWhatnotCsv(string $path): array
    {
        $fh = fopen($path, 'r');
        if (!$fh) {
            return [0, 0];
        }
        $head = fgetcsv($fh);
        if ($head && in_array('RECORD', $head, true) && in_array('ORDER_ID', $head, true)) {
            $all = self::receipts(); $added = 0; $skipped = 0;
            while (($row = fgetcsv($fh)) !== false) {
                if (count($row) !== count($head)) { continue; }
                $r = array_combine($head, $row);
                $id = preg_replace('/[^0-9]/', '', (string) $r['ORDER_ID']);
                if ($id === '') { continue; }
                isset($all[$id]) ? $skipped++ : $added++;
                $all[$id] = [
                    'order' => $id,
                    'date' => (string) ($r['PLACED_DATE'] ?? ''),
                    'price' => (float) preg_replace('/[^0-9.]/', '', (string) ($r['PRICE'] ?? '')),
                    'record' => trim((string) ($r['RECORD'] ?? '')),
                    'sticker_seen' => trim((string) ($r['STICKER_SEEN'] ?? '')),
                ];
            }
            fclose($fh);
            Storage::disk('local')->put(self::RECEIPTS_FILE, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            return [$added, $skipped];
        }
        if ($head && in_array('STREAM_START_LA', $head, true)) {
            $all = self::streams(); $added = 0; $skipped = 0;
            while (($row = fgetcsv($fh)) !== false) {
                if (count($row) !== count($head)) { continue; }
                $r = array_combine($head, $row);
                $start = Carbon::parse($r['STREAM_START_LA'])->format('Y-m-d H:i');
                if (isset($all[$start])) { $skipped++; }
                else { $added++; }
                $all[$start] = ['start' => $start, 'minutes' => (int) $r['MINUTES'], 'id' => preg_replace('/[^a-f0-9-]/', '', (string) ($r['SHOW_ID'] ?? ''))];
            }
            fclose($fh);
            Storage::disk('local')->put(self::STREAMS_FILE, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return [$added, $skipped];
        }
        if (!$head || !in_array('ORDER_ID', $head, true) || !in_array('ORIGINAL_ITEM_PRICE', $head, true)) {
            fclose($fh);
            throw new \RuntimeException('That is not a Whatnot weekly order report.');
        }
        $all = self::whatnotOrders();
        $added = 0; $skipped = 0;
        while (($row = fgetcsv($fh)) !== false) {
            if (count($row) !== count($head)) {
                continue;
            }
            $r = array_combine($head, $row);
            $key = ($r['LEDGER_TRANSACTION_ID'] ?? '') ?: (($r['ORDER_ID'] ?? '') . '-' . ($r['TRANSACTION_TYPE'] ?? ''));
            if (isset($all[$key])) {
                // Re-import fills in fields older imports didn't keep.
                if (($r['COUPON_COST'] ?? '') !== '') { $all[$key]['coupon'] = abs((float) $r['COUPON_COST']); }
                if (($r['POST_COUPON_PRICE'] ?? '') !== '') { $all[$key]['post'] = (float) $r['POST_COUPON_PRICE']; }
                $skipped++;
                continue;
            }
            $placed = ($r['ORDER_PLACED_AT_UTC'] ?? '') ?: ($r['TRANSACTION_COMPLETED_AT_UTC'] ?? '');
            $all[$key] = [
                'type'    => ($r['TRANSACTION_TYPE'] ?? ''),
                'order'   => ($r['ORDER_ID'] ?? ''),
                'date'    => $placed ? Carbon::parse($placed, 'UTC')->setTimezone('America/Los_Angeles')->format('Y-m-d') : '',
                'title'   => ($r['LISTING_TITLE'] ?? ''),
                'show'    => trim(($r['LIVESTREAM_TITLE'] ?? '')),
                'qty'     => (float) (($r['QUANTITY_SOLD'] ?? '') ?: 0),
                'price'   => (float) (($r['ORIGINAL_ITEM_PRICE'] ?? '') ?: 0),
                'paid'    => (float) (($r['BUYER_PAID'] ?? '') ?: 0),
                'earned'  => (float) (($r['TRANSACTION_AMOUNT'] ?? '') ?: 0),
                'buyer'   => ($r['BUYER_NAME'] ?? ''),
                'sku'     => trim(($r['SKU'] ?? '')),
                // Rewards Club coupon (our own loyalty discount) taken off his
                // winning price; 'price' stays the winning price.
                'coupon'  => abs((float) (($r['COUPON_COST'] ?? '') ?: 0)),
                'post'    => (($r['POST_COUPON_PRICE'] ?? '') !== '') ? (float) $r['POST_COUPON_PRICE'] : null,
                'placed'  => $placed ? Carbon::parse($placed, 'UTC')->setTimezone('America/Los_Angeles')->format('Y-m-d H:i:s') : '',
            ];
            $added++;
        }
        fclose($fh);
        Storage::disk('local')->put(self::ORDERS_FILE, json_encode($all, JSON_UNESCAPED_SLASHES));
        return [$added, $skipped];
    }

    /**
     * Day by day: what Whatnot says sold (count + real prices) vs what's in
     * the ERP (count + sticker). If Whatnot's total is lower than the ERP
     * sticker total for the same items, he sold under sticker that day.
     */
    public static function dailyCheck(array $erpLines, string $from, string $to): array
    {
        $days = [];
        foreach (self::whatnotOrders() as $o) {
            if ($o['date'] < $from || $o['date'] > $to) {
                continue;
            }
            $sign = 0;
            if ($o['type'] === 'ORDER_EARNINGS') { $sign = 1; }
            elseif (stripos($o['type'], 'REFUND') !== false) { $sign = -1; }
            if (!$sign) {
                continue;
            }
            $d = &$days[$o['date']];
            $d['wn_items'] = ($d['wn_items'] ?? 0) + $sign * max(1, $o['qty']);
            $d['wn_total'] = ($d['wn_total'] ?? 0) + $sign * $o['price'];
            $d['shows'][$o['show']] = true;
            unset($d);
        }
        foreach ($erpLines as $l) {
            $d = &$days[$l['date_raw']];
            $d['erp_items'] = ($d['erp_items'] ?? 0) + $l['qty'];
            $d['erp_total'] = ($d['erp_total'] ?? 0) + ($l['sticker'] ?? $l['sold']) * $l['qty'];
            unset($d);
        }
        krsort($days);
        $out = [];
        foreach ($days as $date => $d) {
            $out[] = [
                'date'      => Carbon::parse($date)->format('m/d/y'),
                'wn_items'  => isset($d['wn_items']) ? (int) $d['wn_items'] : null,
                'wn_total'  => isset($d['wn_total']) ? round($d['wn_total'], 2) : null,
                'erp_items' => (int) ($d['erp_items'] ?? 0),
                'erp_total' => round($d['erp_total'] ?? 0, 2),
                'shows'     => implode(', ', array_keys($d['shows'] ?? [])),
            ];
        }
        return $out;
    }

    public static function whatnotImportedRange(): ?array
    {
        $dates = array_filter(array_column(self::whatnotOrders(), 'date'));
        return $dates ? [min($dates), max($dates)] : null;
    }

    public static function saveWhatnotOrders(array $all): void
    {
        Storage::disk('local')->put(self::ORDERS_FILE, json_encode($all, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Whatnot sales that carry our barcode in Whatnot's SKU field, matched to
     * the ERP item: real Whatnot price vs sticker, and whether the ERP already
     * has it as sold. status: marked | ready | no_stock | not_found.
     */
    public static function skuMatches(int $businessId, string $from, string $to): array
    {
        $out = [];
        foreach (self::whatnotOrders() as $key => $o) {
            if ($o['type'] !== 'ORDER_EARNINGS' || empty($o['sku']) || $o['date'] < $from || $o['date'] > $to) {
                continue;
            }
            $v = DB::table('variations as v')
                ->join('products as p', 'p.id', '=', 'v.product_id')
                ->where('p.business_id', $businessId)
                ->whereNull('v.deleted_at')
                ->where(function ($q) use ($o) { $q->where('v.sub_sku', $o['sku'])->orWhere('p.sku', $o['sku']); })
                ->first(['v.id as variation_id', 'p.id as product_id', 'p.name', 'p.artist', 'p.type', 'p.enable_stock', 'v.sell_price_inc_tax']);
            $row = [
                'key' => $key, 'date' => $o['date'], 'order' => $o['order'], 'sku' => $o['sku'],
                'price' => (float) $o['price'], 'title' => $o['title'], 'sticker' => null, 'status' => 'not_found',
                'product_id' => null, 'variation_id' => null, 'location_id' => null, 'placed' => $o['placed'] ?? '',
            ];
            if ($v) {
                $row['title'] = self::displayName($v->name, $v->artist);
                $row['sticker'] = round((float) $v->sell_price_inc_tax, 2);
                $row['product_id'] = (int) $v->product_id;
                $row['variation_id'] = (int) $v->variation_id;
                $row['product_type'] = $v->type ?: 'single';
                $row['enable_stock'] = (int) $v->enable_stock;
                $marked = !empty($o['erp_tx']) || DB::table('transaction_sell_lines as tsl')
                    ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
                    ->where('t.business_id', $businessId)->where('t.type', 'sell')->where('t.status', 'final')
                    ->where('t.is_whatnot', 1)->where('tsl.product_id', $v->product_id)->exists();
                if ($marked) {
                    $row['status'] = 'marked';
                } else {
                    $loc = DB::table('variation_location_details')->where('variation_id', $v->variation_id)
                        ->where('qty_available', '>', 0)->orderByDesc('qty_available')->value('location_id');
                    $row['status'] = $loc ? 'ready' : 'no_stock';
                    $row['location_id'] = $loc ? (int) $loc : null;
                }
            }
            $out[] = $row;
        }
        usort($out, function ($a, $b) { return strcmp($b['date'], $a['date']); });
        return $out;
    }

    /** product_id => real Whatnot price, from SKU-tagged Whatnot report rows. */
    public static function whatnotPriceByProduct(int $businessId): array
    {
        $skus = [];
        foreach (self::whatnotOrders() as $o) {
            if ($o['type'] === 'ORDER_EARNINGS' && !empty($o['sku'])) {
                $skus[$o['sku']] = (float) $o['price'];
            }
        }
        if (!$skus) {
            return [];
        }
        $map = [];
        $rows = DB::table('variations as v')->join('products as p', 'p.id', '=', 'v.product_id')
            ->where('p.business_id', $businessId)
            ->where(function ($q) use ($skus) { $q->whereIn('v.sub_sku', array_keys($skus))->orWhereIn('p.sku', array_keys($skus)); })
            ->get(['p.id', 'p.sku', 'v.sub_sku']);
        foreach ($rows as $r) {
            $price = $skus[$r->sub_sku] ?? ($skus[$r->sku] ?? null);
            if ($price !== null) {
                $map[(int) $r->id] = $price;
            }
        }
        return $map;
    }

    /** Records read off Whatnot video receipts: {order_id: {order, date, price, record, sticker_seen}}. */
    public static function receipts(): array
    {
        try {
            if (Storage::disk('local')->exists(self::RECEIPTS_FILE)) {
                return json_decode(Storage::disk('local')->get(self::RECEIPTS_FILE), true) ?: [];
            }
        } catch (\Throwable $e) {
        }
        return [];
    }

    private static function words(string $t): array
    {
        $t = mb_strtolower(preg_replace('/\([^)]*\)/', ' ', $t));
        $w = preg_split('/[^a-z0-9]+/u', $t, -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_unique(array_filter($w, function ($x) {
            return strlen($x) > 1 && !in_array($x, ['the', 'and', 'of', 'lp', 'vinyl', 'used', 'new', 'a'], true);
        })));
    }

    /**
     * Match each video receipt to the Whatnot item rung in the ERP within a
     * couple of days of the order, by the words in the title. Each ERP line is
     * used once. Returns rows with the matched sell line (or none).
     */
    public static function receiptMatches(int $businessId): array
    {
        $receipts = self::receipts();
        if (!$receipts) {
            return [];
        }
        $dates = array_filter(array_column($receipts, 'date'));
        $from = Carbon::parse(min($dates))->subDays(1)->format('Y-m-d');
        $to = Carbon::parse(max($dates))->addDays(3)->format('Y-m-d');
        $lines = DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->leftJoin('products as p', 'p.id', '=', 'tsl.product_id')
            ->leftJoin('variations as v', 'v.id', '=', 'tsl.variation_id')
            ->where('t.business_id', $businessId)->where('t.type', 'sell')->where('t.status', 'final')->where('t.is_whatnot', 1)
            ->whereDate('t.transaction_date', '>=', $from)->whereDate('t.transaction_date', '<=', $to)
            ->get(['tsl.id', 'tsl.product_id', 'tsl.product_name', 't.id as transaction_id', 't.transaction_date', 'p.name', 'p.artist', 'v.sell_price_inc_tax as sticker']);
        $pool = [];
        foreach ($lines as $l) {
            $title = $l->product_id ? self::displayName($l->name, $l->artist) : (string) $l->product_name;
            $pool[] = ['id' => $l->id, 'product_id' => $l->product_id ? (int) $l->product_id : null, 'transaction_id' => (int) $l->transaction_id,
                'date' => substr($l->transaction_date, 0, 10), 'title' => $title, 'words' => self::words($title),
                'sticker' => $l->product_id ? round((float) $l->sticker, 2) : null, 'used' => false];
        }
        // Best pairs first, so "Soundgarden - Badmotorfinger" can't take the
        // "Superunknown" ring just because it was looked at first.
        $pairs = [];
        $rlist = array_values($receipts);
        foreach ($rlist as $ri => $r) {
            $rw = self::words($r['record']);
            // Unreadable ones, and lots (several records for one price), can't be
            // compared to a single sticker.
            if (!$rw || stripos($r['record'], 'unknown') !== false || preg_match('/\blot\b/i', $r['record'])) { continue; }
            $last = Carbon::parse($r['date'])->addDays(3)->format('Y-m-d');
            foreach ($pool as $k => $c) {
                if (!$c['words'] || $c['date'] < $r['date'] || $c['date'] > $last) { continue; }
                $hit = count(array_intersect($rw, $c['words']));
                if (!$hit) { continue; }
                $score = $hit / max(1, min(count($rw), count($c['words'])));
                // prefer full-title agreement, then same-day rings
                $score += $hit / max(count($rw), count($c['words'])) * 0.5 + ($c['date'] === $r['date'] ? 0.01 : 0);
                $pairs[] = [$score, $ri, $k];
            }
        }
        usort($pairs, function ($x, $y) { return $y[0] <=> $x[0]; });
        $taken = []; $usedR = [];
        foreach ($pairs as [$score, $ri, $k]) {
            if (isset($usedR[$ri]) || isset($taken[$k]) || $score < 0.75) { continue; }
            $usedR[$ri] = [$k, $score]; $taken[$k] = true;
        }
        // Stacks: one Whatnot sale for several records. Give each stack the
        // rings whose titles it names, then (when it's the only stack that day
        // and nothing else that day is unread) the day's leftover rings.
        $isStack = function ($r) { return (bool) preg_match('/\blot\b/i', $r['record']); };
        $stackRings = [];
        $spairs = [];
        foreach ($rlist as $ri => $r) {
            if (!$isStack($r)) { continue; }
            $stackRings[$ri] = [];
            $rw = self::words(preg_replace('/\b(lot|may|be|another|record|records|behind|more|others|several|stand|fanned|out|front|one|cover|white|red|maybe|unclear|it|on|with|has|is|are|other|lps|jazz|drawn|figures|next|to)\b/i', ' ', $r['record']));
            if (!$rw) { continue; }
            $last = Carbon::parse($r['date'])->addDays(3)->format('Y-m-d');
            foreach ($pool as $k => $c) {
                if (isset($taken[$k]) || !$c['words'] || $c['date'] < $r['date'] || $c['date'] > $last) { continue; }
                $hit = count(array_intersect($rw, $c['words']));
                if ($hit) { $spairs[] = [$hit + ($c['date'] === $r['date'] ? 0.01 : 0), $ri, $k]; }
            }
        }
        usort($spairs, function ($x, $y) { return $y[0] <=> $x[0]; });
        foreach ($spairs as [$sc, $ri, $k]) {
            if (isset($taken[$k])) { continue; }
            $taken[$k] = true; $stackRings[$ri][] = $k;
        }
        $byDay = [];
        foreach ($rlist as $ri => $r) {
            $byDay[$r['date']]['stacks'] = $byDay[$r['date']]['stacks'] ?? [];
            $byDay[$r['date']]['unread'] = $byDay[$r['date']]['unread'] ?? 0;
            if ($isStack($r)) { $byDay[$r['date']]['stacks'][] = $ri; }
            elseif (!isset($usedR[$ri])) { $byDay[$r['date']]['unread']++; }
        }
        foreach ($byDay as $d => $info) {
            if (count($info['stacks']) !== 1 || $info['unread'] > 0) { continue; }
            foreach ($pool as $k => $c) {
                if (!isset($taken[$k]) && $c['date'] === $d) { $taken[$k] = true; $stackRings[$info['stacks'][0]][] = $k; }
            }
        }
        $coupons = self::couponByOrder();
        $out = [];
        foreach ($rlist as $ri => $r) {
            // Receipt price is after the coupon; his winning price adds it back.
            $r['coupon'] = $coupons[(string) $r['order']] ?? 0.0;
            $r['paid'] = (float) $r['price'];
            $r['price'] = round((float) $r['price'] + $r['coupon'], 2);
            $row = $r + ['match' => null, 'score' => 0, 'stack' => null];
            if (isset($usedR[$ri])) {
                $row['match'] = $pool[$usedR[$ri][0]];
                $row['score'] = round($usedR[$ri][1], 2);
            } elseif (isset($stackRings[$ri])) {
                $row['stack'] = array_map(function ($k) use ($pool) { return $pool[$k]; }, $stackRings[$ri]);
            }
            $out[] = $row;
        }
        usort($out, function ($a, $b) { return strcmp($b['date'] . $b['order'], $a['date'] . $a['order']); });
        return $out;
    }

    /**
     * Items he sold, counted from Whatnot (Sarah 10/25: pay per Whatnot sale,
     * not per record staff rang - a bundle is one sale). Per day: the Whatnot
     * report if loaded, else the video receipts, else the ERP rings.
     */
    public static function itemsSold(array $lines, string $from, string $to): int
    {
        $wn = [];
        foreach (self::whatnotOrders() as $o) {
            if ($o['date'] < $from || $o['date'] > $to) { continue; }
            if ($o['type'] === 'ORDER_EARNINGS') { $wn[$o['date']] = ($wn[$o['date']] ?? 0) + max(1, (int) $o['qty']); }
            elseif (stripos($o['type'], 'REFUND') !== false && $o['type'] === 'ORDER_REFUND') { $wn[$o['date']] = ($wn[$o['date']] ?? 0) - 1; }
        }
        $rc = [];
        foreach (self::receipts() as $r) {
            if ($r['date'] >= $from && $r['date'] <= $to) { $rc[$r['date']] = ($rc[$r['date']] ?? 0) + 1; }
        }
        $erp = [];
        foreach ($lines as $l) { $erp[$l['date_raw']] = ($erp[$l['date_raw']] ?? 0) + $l['qty']; }
        $days = array_unique(array_merge(array_keys($wn), array_keys($rc), array_keys($erp)));
        $n = 0;
        foreach ($days as $d) {
            $n += $wn[$d] ?? ($rc[$d] ?? ($erp[$d] ?? 0));
        }
        return (int) $n;
    }

    /** order id => coupon $ (Rewards Club) from the Whatnot reports. */
    public static function couponByOrder(): array
    {
        $m = [];
        foreach (self::whatnotOrders() as $o) {
            if ($o['type'] === 'ORDER_EARNINGS' && !empty($o['order'])) {
                $m[(string) $o['order']] = (float) ($o['coupon'] ?? 0);
            }
        }
        return $m;
    }
}
