<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Removes the one "Test note" saved on the "test test" contact (322) on 11/30
// while checking the new Add Note box.
class RemoveTestNoteOnTestContact extends Migration
{
    public function up()
    {
        DB::table('document_and_notes')->where('notable_id', 322)->where('notable_type', 'App\\Contact')
            ->where('heading', 'Test note')->whereDate('created_at', '2026-11-30')->delete();
    }

    public function down()
    {
    }
}
