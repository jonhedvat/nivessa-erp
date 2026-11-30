<?php

use App\Contact;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Adrianna Miller's number (contact 1310) was typed in for other walk-in
// sellers at Pico. Move buys whose BFC record clearly names someone else onto
// a new account for that seller and drop her number from those buys. Her own
// buy (BFC-000665) and the drafts named "a a" stay. Only touches rows still on 1310.
class MoveWalkinBuysOffAdriannaMiller extends Migration
{
    public function up()
    {
        $from = 1310;
        $offerIds = [1070, 1195, 1235, 1282, 1286, 1332, 1281, 1246, 1209];

        foreach ($offerIds as $oid) {
            $offer = DB::table('buy_customer_offers')->where('id', $oid)->first();
            if (!$offer) {
                continue;
            }
            $first = trim((string) $offer->seller_first_name);
            $last = trim((string) $offer->seller_last_name);
            if (stripos($first . ' ' . $last, 'adrianna') !== false) {
                continue;
            }
            $update = [];
            if (preg_replace('/\D/', '', (string) $offer->seller_phone) === '3109067252') {
                $update['seller_phone'] = null;
            }
            $newId = null;
            if ((int) $offer->contact_id === $from) {
                $name = trim($first . ' ' . $last) ?: ('Walk-in Seller BFC-' . str_pad($oid, 6, '0', STR_PAD_LEFT));
                $newId = Contact::create([
                    'business_id'    => $offer->business_id,
                    'type'           => 'both',
                    'name'           => $name,
                    'first_name'     => $first ?: null,
                    'last_name'      => $last ?: null,
                    'mobile'         => 0,
                    'email'          => $offer->seller_email ?: null,
                    'created_by'     => $offer->created_by ?? 1,
                    'contact_status' => 'active',
                ])->id;
                $update['contact_id'] = $newId;
            }
            if ($update) {
                DB::table('buy_customer_offers')->where('id', $oid)->update($update);
            }
            $moved = 0;
            if ($newId && !empty($offer->accepted_purchase_id)) {
                $moved = DB::table('transactions')->where('id', $offer->accepted_purchase_id)
                    ->where('contact_id', $from)->update(['contact_id' => $newId]);
            }
            \Log::info('move-off-adrianna: BFC ' . $oid . ' -> ' . ($newId ?: 'no contact change') . ' purchase moved=' . $moved);
        }
    }

    public function down()
    {
    }
}
