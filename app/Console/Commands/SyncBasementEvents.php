<?php

namespace App\Console\Commands;

use App\Services\BasementEvents;
use Illuminate\Console\Command;

/**
 * Safety net for basement rentals sold at the register: retries a website
 * hold that failed, and takes the event down if the sale was voided, edited
 * or refunded anywhere in the ERP.
 */
class SyncBasementEvents extends Command
{
    protected $signature = 'basement:sync';

    protected $description = 'Match basement events and website holds to their register sales';

    public function handle()
    {
        foreach (glob(storage_path('app/basement-rentals-*.json')) ?: [] as $file) {
            $businessId = (int) preg_replace('/\D/', '', basename($file));
            foreach (BasementEvents::upcomingSaleIds($businessId) as $saleId) {
                try {
                    $note = BasementEvents::reconcile($businessId, (int) $saleId);
                    if ($note !== '') {
                        $this->info("sale {$saleId}: {$note}");
                    }
                } catch (\Throwable $e) {
                    \Log::warning("basement:sync sale {$saleId}: " . $e->getMessage());
                }
            }
        }
        return 0;
    }
}
