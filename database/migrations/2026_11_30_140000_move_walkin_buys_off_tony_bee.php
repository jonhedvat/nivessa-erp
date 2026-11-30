<?php

use App\Contact;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// 11/30: Tony Bee's number (contact 11332) was picked from browser autofill
// for walk-in sellers at Pico, so their buys landed on his account. Move the
// buys whose BFC record names a different seller onto a new account for that
// seller (no phone on file). Tony's own buy (BFC-001353) and the older buys
// with no BFC record stay on his account. Only touches rows still on 11332.
class MoveWalkinBuysOffTonyBee extends Migration
{
    public function up()
    {
        $tony = 11332;
        $offerIds = [1145, 1150, 1263, 1421, 1423, 1440, 1496, 1511, 1512];

        foreach ($offerIds as $oid) {
            $offer = DB::table('buy_customer_offers')->where('id', $oid)->first();
            if (!$offer || (int) $offer->contact_id !== $tony) {
                \Log::info('move-off-tony: skip offer ' . $oid . ' (not on 11332)');
                continue;
            }
            $first = trim((string) $offer->seller_first_name);
            $last = trim((string) $offer->seller_last_name);
            $name = trim($first . ' ' . $last) ?: ('Walk-in Seller BFC-' . str_pad($oid, 6, '0', STR_PAD_LEFT));

            $contact = Contact::create([
                'business_id'    => $offer->business_id,
                'type'           => 'both',
                'name'           => $name,
                'first_name'     => $first ?: null,
                'last_name'      => $last ?: null,
                'mobile'         => 0,
                'email'          => $offer->seller_email ?: null,
                'created_by'     => $offer->created_by ?? 1,
                'contact_status' => 'active',
            ]);

            DB::table('buy_customer_offers')->where('id', $oid)->update(['contact_id' => $contact->id]);
            $moved = 0;
            if (!empty($offer->accepted_purchase_id)) {
                $moved = DB::table('transactions')->where('id', $offer->accepted_purchase_id)
                    ->where('contact_id', $tony)->update(['contact_id' => $contact->id]);
            }
            \Log::info('move-off-tony: BFC ' . $oid . ' -> contact ' . $contact->id . ' (' . $name . '), purchase ' . ($offer->accepted_purchase_id ?? '-') . ' moved=' . $moved);
        }
    }

    public function down()
    {
    }
}
