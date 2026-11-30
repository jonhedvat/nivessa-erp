<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// The $5 apology credit to Tony Bee (contact 11332) on 11/30 was saved with the
// generic reason "Very unsatisfying experience". Say what actually happened.
class RewordTonyBeeApologyCredit extends Migration
{
    public function up()
    {
        $reason = 'Apology: Tony got our quote-ready texts for 9 walk-in buys that were not his (his number was autofilled on the buy form for other sellers, 11/2026)';
        $table = (new \App\StoreCreditLog)->getTable();
        DB::table($table)->where('contact_id', 11332)->where('amount', 5)
            ->where('reason', 'Very unsatisfying experience')->whereDate('created_at', '2026-11-30')
            ->update(['reason' => $reason]);
        $c = DB::table('contacts')->where('id', 11332)->first();
        if ($c && isset($c->balance_notes)) {
            $notes = preg_replace('/(store-credit \+\$5\.00 [^\n]*Reason: )Very unsatisfying experience/', '$1' . $reason, $c->balance_notes, 1);
            DB::table('contacts')->where('id', 11332)->update(['balance_notes' => $notes]);
        }
    }

    public function down()
    {
    }
}
