<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Asana-style custom sections on the All / Hollywood / Pico task lists.
// A task with task_section_id shows in that section instead of Today / This week.
class CreateTaskSectionsTable extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('task_sections')) {
            Schema::create('task_sections', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('business_id')->index();
                $table->string('name', 120);
                $table->string('store', 20)->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->unsignedInteger('created_by')->nullable();
                $table->timestamps();
            });
        }
        if (Schema::hasTable('weekly_tasks') && !Schema::hasColumn('weekly_tasks', 'task_section_id')) {
            Schema::table('weekly_tasks', function (Blueprint $table) {
                $table->unsignedInteger('task_section_id')->nullable()->index();
            });
        }
    }

    public function down()
    {
        if (Schema::hasTable('weekly_tasks') && Schema::hasColumn('weekly_tasks', 'task_section_id')) {
            Schema::table('weekly_tasks', function (Blueprint $table) {
                $table->dropColumn('task_section_id');
            });
        }
        Schema::dropIfExists('task_sections');
    }
}
