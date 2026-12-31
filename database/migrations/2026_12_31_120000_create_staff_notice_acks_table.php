<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who e-signed a staff pop-up, and when (Sarah 2026-12-31). */
class CreateStaffNoticeAcksTable extends Migration
{
    public function up()
    {
        if (Schema::hasTable('staff_notice_acks')) {
            return;
        }
        Schema::create('staff_notice_acks', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('user_id');
            $table->string('notice_key', 60);
            $table->string('signature', 120);
            $table->dateTime('acknowledged_at');
            $table->unique(['user_id', 'notice_key']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('staff_notice_acks');
    }
}
