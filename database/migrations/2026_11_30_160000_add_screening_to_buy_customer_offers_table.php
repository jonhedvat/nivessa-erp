<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Buy form "before you price it" questions (Sarah 11/30): selling today or just
// curious, other offers, their number. See BuyFromCustomerController::ensureScreeningColumns().
class AddScreeningToBuyCustomerOffersTable extends Migration
{
    public function up()
    {
        Schema::table('buy_customer_offers', function (Blueprint $table) {
            if (!Schema::hasColumn('buy_customer_offers', 'screen_intent')) {
                $table->string('screen_intent', 16)->nullable();
                $table->string('screen_other_offer', 8)->nullable();
                $table->decimal('screen_other_amount', 10, 2)->nullable();
                $table->string('screen_other_where', 80)->nullable();
                $table->decimal('screen_asking', 10, 2)->nullable();
            }
        });
    }

    public function down()
    {
        Schema::table('buy_customer_offers', function (Blueprint $table) {
            foreach (['screen_intent', 'screen_other_offer', 'screen_other_amount', 'screen_other_where', 'screen_asking'] as $c) {
                if (Schema::hasColumn('buy_customer_offers', $c)) {
                    $table->dropColumn($c);
                }
            }
        });
    }
}
