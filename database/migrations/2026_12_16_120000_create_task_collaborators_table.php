<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task collaborators, like Asana (Sarah 2026-12-16): people who follow a
 * task and help, without owning it. Owners stay in task_assignees.
 */
class CreateTaskCollaboratorsTable extends Migration
{
    public function up()
    {
        if (Schema::hasTable('task_collaborators')) {
            return;
        }
        Schema::create('task_collaborators', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('task_id')->index();
            $table->unsignedInteger('user_id')->index();
            $table->timestamps();
            $table->unique(['task_id', 'user_id']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('task_collaborators');
    }
}
