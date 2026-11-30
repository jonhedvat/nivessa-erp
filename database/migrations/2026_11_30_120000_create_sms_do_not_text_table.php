<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Numbers that asked us to stop texting. OpenPhoneService::sendFrom() refuses
// them. 11/29: (937) 409-3327 was typed for two walk-ins (BFC-001511 aatifa,
// BFC-001512 lance) at Pico, got both quote texts, and asked to be removed.
// Their number is also taken off those buys and any contact (old values are
// written to the log so nothing is lost).
class CreateSmsDoNotTextTable extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('sms_do_not_text')) {
            Schema::create('sms_do_not_text', function (Blueprint $table) {
                $table->increments('id');
                $table->string('phone_digits', 10)->unique();
                $table->string('reason')->nullable();
                $table->timestamps();
            });
        }

        $digits = '9374093327';
        DB::table('sms_do_not_text')->updateOrInsert(
            ['phone_digits' => $digits],
            ['reason' => 'Asked to be removed 11/29 (got BFC-001511/1512 texts typed with a wrong number)', 'created_at' => now(), 'updated_at' => now()]
        );

        $norm = function ($col) {
            return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE($col,''),' ',''),'-',''),'(',''),')',''),'.',''),'+','')";
        };
        $offers = DB::table('buy_customer_offers')->whereRaw($norm('seller_phone') . ' LIKE ?', ['%' . $digits])->get(['id', 'seller_phone']);
        $contacts = DB::table('contacts')->whereRaw($norm('mobile') . ' LIKE ?', ['%' . $digits])->get(['id', 'name', 'mobile']);
        \Log::info('sms_do_not_text: clearing ' . $digits, ['offers' => $offers->toArray(), 'contacts' => $contacts->toArray()]);
        if ($offers->count()) {
            DB::table('buy_customer_offers')->whereIn('id', $offers->pluck('id'))->update(['seller_phone' => null]);
        }
        if ($contacts->count()) {
            DB::table('contacts')->whereIn('id', $contacts->pluck('id'))->update(['mobile' => '']);
        }
    }

    public function down()
    {
        Schema::dropIfExists('sms_do_not_text');
    }
}
