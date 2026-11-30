<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Shorter reason on Tony Bee's (11332) 11/30 $5 credit.
class ShortenTonyBeeCreditReason extends Migration
{
    public function up()
    {
        $short = 'Sorry for texts meant for other sellers';
        $table = (new \App\StoreCreditLog)->getTable();
        DB::table($table)->where('contact_id', 11332)->where('reason', 'like', 'Apology: Tony got our quote-ready texts%')->update(['reason' => $short]);
        $c = DB::table('contacts')->where('id', 11332)->first();
        if ($c && isset($c->balance_notes)) {
            DB::table('contacts')->where('id', 11332)->update(['balance_notes' => preg_replace('/Apology: Tony got our quote-ready texts[^\n]*/', $short, $c->balance_notes)]);
        }
    }

    public function down()
    {
    }
}
