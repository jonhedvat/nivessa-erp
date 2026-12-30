<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Goes up by one when someone closes their register. Every login remembers
// the number it started with; a login with an older number is signed out.
class AddSessionEpochToUsersTable extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('users', 'session_epoch')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unsignedInteger('session_epoch')->default(0);
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('users', 'session_epoch')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('session_epoch');
            });
        }
    }
}
