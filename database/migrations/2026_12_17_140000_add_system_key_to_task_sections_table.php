<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Today / This week become real section rows (system_key daily|weekly) so
// every section, built-in or custom, can be dragged into any order.
class AddSystemKeyToTaskSectionsTable extends Migration
{
    public function up()
    {
        if (Schema::hasTable('task_sections') && !Schema::hasColumn('task_sections', 'system_key')) {
            Schema::table('task_sections', function (Blueprint $table) {
                $table->string('system_key', 20)->nullable()->after('store');
            });
        }
    }

    public function down()
    {
        if (Schema::hasTable('task_sections') && Schema::hasColumn('task_sections', 'system_key')) {
            Schema::table('task_sections', function (Blueprint $table) {
                $table->dropColumn('system_key');
            });
        }
    }
}
