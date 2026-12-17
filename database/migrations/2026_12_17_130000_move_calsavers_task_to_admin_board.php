<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Sarah 12/17/26: the CalSavers / QuickBooks employees task is admin work,
// not a store task. Move it to the new Admin Tasks board (store = 'admin').
class MoveCalsaversTaskToAdminBoard extends Migration
{
    public function up()
    {
        if (Schema::hasTable('weekly_tasks')) {
            DB::table('weekly_tasks')->where('title', 'like', '%CalSavers%')->update(['store' => 'admin']);
        }
    }

    public function down()
    {
    }
}
