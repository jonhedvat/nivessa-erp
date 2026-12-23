<?php

namespace App\Console\Commands;

use App\Services\OnlineGiftCards;
use Illuminate\Console\Command;

/**
 * Safety net for nivessa.com gift cards used at the register: charges any
 * sale the website couldn't be reached for when it was rung. The website
 * charges each sale once, so running this often is harmless.
 */
class SettleOnlineGiftCards extends Command
{
    protected $signature = 'giftcards:settle-online {--dry : List the sales that would be checked, charge nothing}';

    protected $description = 'Charge nivessa.com gift cards used on recent register sales';

    public function handle()
    {
        $ids = OnlineGiftCards::recentSaleIds();
        if ($this->option('dry')) {
            $this->info(count($ids) . ' gift card sale(s): ' . implode(', ', $ids));
            return 0;
        }
        foreach ($ids as $id) {
            try {
                $note = OnlineGiftCards::settleSale($id);
                if ($note !== '') {
                    $this->warn("sale {$id}: {$note}");
                }
            } catch (\Throwable $e) {
                \Log::warning("giftcards:settle-online sale {$id}: " . $e->getMessage());
            }
        }
        return 0;
    }
}
