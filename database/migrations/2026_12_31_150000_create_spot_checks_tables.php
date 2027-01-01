<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Spot Checks: a manager's grades for one store section, and who was told (Sarah 2026-12-31). */
class CreateSpotChecksTables extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('spot_checks')) {
            Schema::create('spot_checks', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('business_id');
                $table->string('store', 20);
                $table->string('section_id', 40);
                $table->string('section_name', 80);
                $table->text('requirements')->nullable();
                $table->unsignedTinyInteger('cleanliness');
                $table->unsignedTinyInteger('alphabetization');
                $table->unsignedTinyInteger('tabs');
                $table->unsignedTinyInteger('browse');
                $table->boolean('barcoded');
                $table->string('fullness', 10);
                $table->text('notes')->nullable();
                $table->text('comment')->nullable();
                $table->unsignedInteger('checked_by');
                $table->timestamps();
                $table->softDeletes();
                $table->index(['business_id', 'store', 'section_id', 'created_at'], 'spot_checks_section_idx');
            });
        }
        if (!Schema::hasTable('spot_check_people')) {
            Schema::create('spot_check_people', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('spot_check_id');
                $table->unsignedInteger('user_id');
                $table->dateTime('seen_at')->nullable();
                $table->unique(['spot_check_id', 'user_id']);
                $table->index(['user_id', 'seen_at']);
            });
        }
    }

    public function down()
    {
        Schema::dropIfExists('spot_check_people');
        Schema::dropIfExists('spot_checks');
    }
}
