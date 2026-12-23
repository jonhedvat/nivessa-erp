<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * nivessa.com gift cards used at a store register (Sarah, 2026-12-23).
 *
 * Cards sold in store live in our gift_cards table. Cards bought online live
 * on the website, which owns their balance. The register checks ours first,
 * then asks the website (lookup). Once the sale is committed, settleSale()
 * takes the money off the online card. The website charges a sale only once
 * ("pos-<sale id>"), so retrying is always safe.
 */
class OnlineGiftCards
{
    /** Sales before this went live are left alone (nobody could use one). */
    const SINCE = '2026-12-23 15:45:00';

    /** Same shape as SellPosController::lookupGiftCard's answer. */
    public static function lookup(string $code): array
    {
        $r = WebsiteBridge::erp('POST', '/gift-cards/lookup', ['code' => $code], 6);
        if (!empty($r['success'])) {
            return [
                'success' => true,
                'data' => [
                    'card_number' => $r['code'] ?? $code,
                    'balance' => (float) ($r['balance'] ?? 0),
                    'expiry_date' => null,
                    'contact_name' => 'nivessa.com card',
                ],
            ];
        }
        if (in_array($r['error'] ?? '', ['not_found', 'store_credit', 'no_balance'], true)) {
            return ['success' => false, 'msg' => $r['message'] ?? 'Gift card not found'];
        }
        // Not the same as "not found": the card may be fine.
        Log::warning('online_gift_card_lookup_failed', ['message' => $r['message'] ?? '', 'http' => $r['_http'] ?? null]);
        return ['success' => false, 'msg' => 'Not an in-store card, and nivessa.com could not be reached to check online cards. Try again.'];
    }

    /**
     * Charge every online gift card used on a committed sale.
     * Returns a note for the cashier, or '' when all is well.
     */
    public static function settleSale(int $transactionId): string
    {
        $sale = DB::table('transactions')->where('id', $transactionId)
            ->where('type', 'sell')->where('status', 'final')
            ->first(['id', 'business_id', 'invoice_no']);
        if (!$sale) {
            return '';
        }
        $totals = [];
        $payments = DB::table('transaction_payments')->where('transaction_id', $transactionId)
            ->where('method', 'custom_pay_2')->where('is_return', 0)
            ->get(['transaction_no', 'amount']);
        foreach ($payments as $p) {
            $code = strtoupper(trim((string) $p->transaction_no));
            if ($code !== '' && (float) $p->amount > 0) {
                $totals[$code] = round(($totals[$code] ?? 0) + (float) $p->amount, 2);
            }
        }

        $notes = [];
        foreach ($totals as $code => $amount) {
            $code = (string) $code; // an all-digit code becomes an int key
            $doneKey = "online_gc_settled:{$transactionId}:{$code}";
            if (Cache::has($doneKey)) {
                continue;
            }
            $inStore = DB::table('gift_cards')->where('business_id', $sale->business_id)
                ->where('card_number', $code)->whereNull('deleted_at')->exists();
            if ($inStore) {
                continue; // SellPosController::redeemGiftCardPayments handled it
            }
            $r = WebsiteBridge::erp('POST', '/gift-cards/charge', [
                'code' => $code,
                'amount' => $amount,
                'ref' => 'pos-' . $transactionId,
            ], 6);
            $log = ['code' => $code, 'amount' => $amount, 'transaction_id' => $transactionId, 'invoice_no' => $sale->invoice_no];

            if (!empty($r['success'])) {
                Cache::put($doneKey, 1, now()->addDays(3));
                $charged = round((float) ($r['charged'] ?? 0), 2);
                Log::info('online_gift_card_charged', $log + ['charged' => $charged, 'remaining' => $r['remaining'] ?? null]);
                if ($charged + 0.005 < $amount) {
                    Log::warning('online_gift_card_short', $log + ['charged' => $charged]);
                    $notes[] = "Gift card {$code} only had $" . number_format($charged, 2) . ' of the $' . number_format($amount, 2) . ' used. Tell a manager.';
                }
            } elseif (in_array($r['error'] ?? '', ['not_found', 'store_credit', 'bad_request'], true)) {
                // The website answered and it will never work: stop retrying.
                Cache::put($doneKey, 1, now()->addDays(3));
                Log::warning('online_gift_card_refused', $log + ['error' => $r['error']]);
                $notes[] = "Gift card {$code} was not charged: " . ($r['message'] ?? $r['error']) . ' Tell a manager.';
            } else {
                Log::warning('online_gift_card_charge_failed_will_retry', $log + ['message' => $r['message'] ?? '']);
            }
        }
        return implode(' ', $notes);
    }

    /** Recent sales paid with a gift card, for the retry command. */
    public static function recentSaleIds(): array
    {
        $from = max(self::SINCE, now()->subDays(2)->toDateTimeString());
        return DB::table('transaction_payments as tp')
            ->join('transactions as t', 't.id', '=', 'tp.transaction_id')
            ->where('tp.method', 'custom_pay_2')
            ->where('tp.is_return', 0)
            ->whereNotNull('tp.transaction_no')->where('tp.transaction_no', '!=', '')
            ->where('tp.created_at', '>=', $from)
            ->where('t.type', 'sell')->where('t.status', 'final')
            ->distinct()->pluck('t.id')->map(function ($id) { return (int) $id; })->all();
    }
}
