<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
        //
    ];

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        /*
        $env = config('app.env');
        $email = config('mail.username');
        
        if ($env === 'live') {
            //Scheduling backup, specify the time when the backup will get cleaned & time when it will run.
            $schedule->command('backup:run')->dailyAt('23:50');

            //Schedule to create recurring invoices
            $schedule->command('pos:generateSubscriptionInvoices')->dailyAt('23:30');
            $schedule->command('pos:updateRewardPoints')->dailyAt('23:45');

            $schedule->command('pos:autoSendPaymentReminder')->dailyAt('8:00');
        }

        if ($env === 'demo' && !empty($email)) {
            //IMPORTANT NOTE: This command will delete all business details and create dummy business, run only in demo server.
            $schedule->command('pos:dummyBusiness')
                    ->cron('0 3 * * *')
                    ->emailOutputTo($email);
        }
        */

        // Keep the /home ("Go to the ERP") dashboard caches warm so nobody
        // waits on the ~10s rebuild (it used to 502 at ~24s uncached).
        $schedule->command('home:warm-cache')
            ->everyFiveMinutes()
            ->withoutOverlapping(10)
            ->runInBackground();

        // Website refunds/cancellations/shipping for Profit by Channel: one
        // small call a night after close, never on a page view.
        $schedule->command('channel-stats:pull')
            ->dailyAt('02:40')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(30);

        $schedule->command('stock:refresh-cache')
            ->dailyAt('00:15')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(180);

        // Daily DB backup for each business. Saves locally; optionally uploads
        // to Google Drive when nivessa.backup_google_drive is configured.
        $schedule->command('db:backup-daily')
            ->dailyAt('03:20')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(180);

        // Disk filled to 96% on 2026-09-02 (unbounded backup accumulation)
        // and caused site-wide connection timeouts before anyone noticed.
        // Check a few times a day and email if it's climbing again.
        $schedule->command('system:check-disk-space')
            ->cron('0 */4 * * *')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(10);

        // StreetPulse daily upload (runs at 2:00 AM to upload yesterday's data)
        $schedule->command('streetpulse:upload-daily')->dailyAt('02:00');

        // Weekly pull of Street Pulse + UMe Universal chart emails from
        // sarah@nivessa.com → chart_picks table, feeding the Inventory
        // Check Assistant. Wednesdays 08:15 PST: Street Pulse lands Tue
        // night, UMe arrives Monday — running Wed morning catches both.
        $schedule->command('charts:import-from-email')
            ->weeklyOn(3, '08:15')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(30);

        // Live-ish sync for the Communications Hub's email channel —
        // hello@ / orders@nivessa.com. IMAP has no push webhook, so this
        // polls; every 5 min is frequent enough to feel live without
        // hammering Gmail. No-ops instantly if no mailbox is configured.
        $schedule->command('communications:import-email')
            ->everyFiveMinutes()
            ->withoutOverlapping(5);

        // Instagram DMs straight from the Graph API with the saved Page token
        // (Sarah 11/17: the webhook never delivered anything). No-ops if no token.
        $schedule->call(function () {
            \App\Http\Controllers\InstagramWebhookController::importConversations();
        })->name('instagram-dm-import')->everyMinute()->withoutOverlapping(5);

        // Kallax Not here / found again: Discogs listing off / back on sale, retried while Discogs is busy (Jon 12/14).
        // Steps aside while staff list/add on Discogs (discogs-interactive-until), Sarah 12/16.
        $schedule->command('nivessa:kallax-discogs-status --commit')->everyMinute()->skip(function () { return (int) \Cache::get('discogs-interactive-until', 0) > time(); })->withoutOverlapping(10);

        // Anything added in the ERP goes live on nivessa.com within about a minute (Sarah 12/24).
        $schedule->command('nivessa:push-new-items')->everyMinute()->withoutOverlapping(10);

        // A price changed in the ERP updates nivessa.com and our Discogs listing (Sarah 12/24).
        $schedule->command('nivessa:push-price-changes')->everyMinute()->withoutOverlapping(10);

        // Discogs buyer messages + website contact messages into the Hub.
        $schedule->call(function () {
            \App\Services\HubImportService::discogs();
            \App\Services\HubImportService::website();
        })->name('hub-discogs-website-import')->everyFiveMinutes()->withoutOverlapping(5); // was every minute (Sarah 12/16: lighten background load)

        // Distributor invoices -> ERP purchases with no one uploading them:
        // AMS portal (both accounts) + Alliance e-invoice emails, every 3
        // hours 7am-7pm PT (Sarah 10/20). Each run only downloads invoices it
        // hasn't seen; problems post to Slack and show on the invoice audit.
        $schedule->command('distributor-invoices:pull')
            ->cron('0 7,10,13,16,19 * * *')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(25);

        // Apple Music Top 100 refresh — daily at 09:00 PST. Public RSS
        // feed, no credentials, always safe to run. Feeds the same
        // chart_picks table with source=apple_music_top.
        $schedule->command('charts:import-apple-music')
            ->dailyAt('09:00')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(15);

        // Per-supplier price fetch (AMS / Secretly / Beggars / Redeye /
        // VP) — Mondays 06:00 PST so prices are fresh before Sarah does
        // the Wednesday ordering pass. Each fetcher skips itself if its
        // .env credentials aren't set, so this is safe to ship before
        // every supplier is wired up. Sarah 2026-05-21.
        // 2026-10-08 (Sarah: "prices change daily"): every night 11pm PT,
        // after close, alongside the nightly browser pulls.
        $schedule->command('supplier-prices:fetch all --full')
            ->days([0, 3])->at('23:00') // Sun + Wed nights, so Clarissa (Mon-Fri) has fresh prices
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(120);

        // "Backfill now" trigger — the ICA page drops a request flag file
        // (queueSupplierBackfill) so Sarah can force a full-catalog pull
        // without waiting for Monday and without SSH. This command picks it
        // up within a few minutes and runs the full pull with no web-request
        // timeout. runInBackground so a multi-minute pull never blocks
        // schedule:run; it no-ops instantly when no flag is present.
        $schedule->command('supplier-prices:backfill-if-requested')
            ->everyFiveMinutes()
            ->withoutOverlapping(120)
            ->runInBackground();

        // Channel Sales Sync → store nivessa.com web orders + space rentals
        // (nivessa:sync-web-sales) and Discogs marketplace orders
        // (nivessa:sync-discogs-sales) as ERP transactions. Daily 06:00 PST.
        // 14-day look-back re-walks recent orders; idempotent on
        // (import_source, import_external_id) so re-runs upsert without
        // duplicating. Same buttons live at /admin/channel-sales-sync for
        // manual/backfill runs. Sarah 2026-06-19.
        // Daily shipping summary to #shipping + Sarah's DM, 15 min after
        // Nick's Sling shift ends (9 AM on his days off); his End Shift
        // posts it sooner. Reads sling_shifts only; the website posts once
        // per day (Sarah, 2026-10-12).
        // Hollywood-bin records stocked at Pico -> Hollywood, before Pico
        // pulls go out (Sarah, 2026-10-16).
        // Past-due employee holds go back on sale before opening (Sarah, 2026-11-16).
        $schedule->command('holds:auto-release-employee')
            ->dailyAt('07:00')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(10);

        $schedule->command('bin:move-to-hollywood')
            ->dailyAt('07:30')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(30);

        // Morning pull list per store, tagging whoever clocks in first (Sarah, 2026-10-19).
        $schedule->command('pulls:morning-post')
            ->everyFiveMinutes()
            ->between('5:00', '13:00')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(10);

        $schedule->command('shipping:summary-watch')
            ->everyFiveMinutes()
            ->between('8:55', '23:59')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(10);

        $schedule->command('nivessa:sync-web-sales --days=14 --commit')
            ->dailyAt('06:00')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(30);
        $schedule->command('nivessa:sync-discogs-sales --days=14 --commit')
            ->dailyAt('06:00')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(30);
        // Every 10 min: a paid Discogs order for a copy listed with the ERP
        // button leaves ERP stock right away, then any ERP listing with no copy
        // left behind it goes to Draft on Discogs (Sarah 2026-12-03). Paused
        // around the 06:00 full run so the two never import the same order.
        $schedule->command('nivessa:sync-discogs-sales --days=3 --commit --linked-only')
            ->skip(function () { return (int) \Cache::get('discogs-interactive-until', 0) > time(); })
            ->everyTenMinutes()
            ->timezone('America/Los_Angeles')
            ->unlessBetween('05:55', '06:30')
            ->withoutOverlapping(30);
        $schedule->command('nivessa:discogs-erp-listings --commit')
            ->skip(function () { return (int) \Cache::get('discogs-interactive-until', 0) > time(); })
            ->everyTenMinutes()
            ->withoutOverlapping(30);
        // Used records linked to Discogs keep their copy only in Discogs Warehouse,
        // never a store copy too (Jon 12/15: MC Breed / Bongripper showed 2 of 1 record).
        $schedule->command('nivessa:discogs-linked-to-warehouse --commit')
            ->everyTenMinutes()
            ->withoutOverlapping(20);
        // eBay: orders for items listed with the ERP +List button become ERP
        // sales (copy leaves stock), then eBay quantity follows ERP stock so an
        // item sold in a store/online can't sell again on eBay (12/3).
        $schedule->command('nivessa:sync-ebay-sales --days=3 --commit')
            ->everyTenMinutes()
            ->withoutOverlapping(20);
        $schedule->command('nivessa:ebay-stock-sync --commit')
            ->everyTenMinutes()
            ->withoutOverlapping(20);
        // Cancelled / refunded / refund-pending on /website-orders shows on
        // the ERP sale too (Sarah, 2026-10-29).
        // "What people asked for" on Order for this Week: rebuild before opening
        // and mid-afternoon so nobody ordering waits on it (Sarah 2026-12-21).
        $schedule->call(function () {
            foreach ([30, 60] as $days) {
                try {
                    app(\App\Services\SearchDemandService::class)->get(1, $days, true);
                } catch (\Throwable $e) {
                    \Log::warning('search demand warm failed: ' . $e->getMessage());
                }
            }
            try {
                app(\App\Services\WishlistDemandService::class)->get(1, true);
            } catch (\Throwable $e) {
                \Log::warning('wishlist demand warm failed: ' . $e->getMessage());
            }
        })->name('warm-search-demand')->twiceDaily(7, 15)->timezone('America/Los_Angeles')->withoutOverlapping(30);

        // Keep the sales-bonus totals warm so My Earnings and the Commissions
        // page don't recompute every employee's bonus since June on each visit.
        $schedule->call(function () {
            try {
                $rc = app(\App\Http\Controllers\ReportController::class);
                foreach (\DB::table('business')->pluck('id') as $bid) {
                    $to = \Carbon::now()->toDateString();
                    \Cache::put('sales_bonus_by_user_v1_' . $bid . '_2026-06-15_' . $to, $rc->salesBonusByUserFresh($bid, '2026-06-15', $to), 600);
                    $rc->userSalesBonusAll($bid, '2026-06-15 00:00:00', \Carbon::now()->toDateTimeString(), true);
                    $rc->buildDailyEarningsAllCached($bid, \App\Http\Controllers\EmployeeEarningsController::DEFAULT_FROM . ' 00:00:00', \Carbon::now()->toDateTimeString(), true);
                }
            } catch (\Throwable $e) {
                \Log::warning('sales bonus warm failed: ' . $e->getMessage());
            }
        })->name('warm-sales-bonus')->everyFiveMinutes()->between('9:00', '22:00')->timezone('America/Los_Angeles')->withoutOverlapping(10); // store hours only (Sarah 12/16)

        $schedule->command('website-orders:sync-erp-status')
            ->everyTenMinutes()
            ->withoutOverlapping(15);

        // Auto-apply the listening-party / double-staffed-floor commission split
        // so it's ready on the Commissions page each morning — paying stays a
        // manual "Mark paid". Runs after the sales syncs so the day's data is in.
        $schedule->command('commissions:apply-party-splits --days=10')
            ->dailyAt('06:30')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(30);

        // ABC-XYZ recalculation from ERP sales — replaces Sabina's manual
        // monthly analyzer-CSV upload at /admin/abc-import (Sarah 2026-08-19:
        // "fully replace sabina"). Runs 1st of the month at 07:00 PST, after
        // the daily web/Discogs sales syncs, so the just-completed month's
        // data is in before the window (Jan through last full month) locks it in.
        $schedule->command('abc:recalculate-from-sales')
            ->monthlyOn(1, '07:00')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(120);

        // ~58,800 products were eligible at launch (2026-08-19). Originally ran
        // 13 of every 15 min at ~54 req/min — that alone used ~87% of Discogs'
        // shared ~60 req/min account-wide budget nearly around the clock,
        // starving the website's own Discogs calls (order sync every 30s,
        // stock sync, image/artist backfill, the release-rematch sweep) of any
        // headroom and causing their constant 429s/stalls (2026-08-20). Cut to
        // 6 of every 15 min so this makes steady progress without crowding out
        // time-sensitive live-commerce syncs. Once caught up this exits fast
        // (nothing eligible) and just tops up newly Discogs-linked products as
        // they're added. Manual catch-up also available at
        // /admin/discogs-street-dates if you want to push it faster still.
        // Discogs barcodes for sealed items, read-only lookups between the
        // street-date runs; Sarah applies them at /products/sealed-barcodes (2026-10-19).
        // Turned off 2026-10-19 (Sarah said no); /products/sealed-barcodes still works by hand.

        $schedule->command('discogs:backfill-street-dates --minutes=6 --commit')
            ->skip(function () { return (int) \Cache::get('discogs-interactive-until', 0) > time(); })
            ->everyFifteenMinutes()
            ->timezone('America/Los_Angeles')
            ->unlessBetween('09:00', '23:00') // overnight only (Sarah 12/16)
            ->withoutOverlapping(20);

        // QuickBooks → ERP expense sync. Runs every 30 min so Sabina's QB
        // edits land in the ERP expense report without a manual import. The
        // 14-day window is intentional — late posts and reconcile edits in
        // QB sometimes change rows after their date, so we re-sync the
        // recent past every tick and rely on ref_no idempotency. Once a day
        // at 03:15 PST we widen to 60 days as a safety net.
        // Weekly Reorder: AMS orders mark themselves as ordered (Sarah 10/13).
        $schedule->command('reorder:sync-email-orders')
            ->dailyAt('22:40')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(25);
        $schedule->command('reorder:sync-ams-orders')
            ->dailyAt('22:30')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(25);

        $schedule->command('quickbooks:sync-expenses --days=14')
            ->cron('0 */2 * * *') // was every 30 min (Sarah 12/16)
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(25);
        $schedule->command('quickbooks:sync-expenses --days=60')
            ->dailyAt('03:15')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(60);

        // Clover → ERP payment sync. Sarah 2026-05-13: tightened from
        // every 30 min to every 5 min during business hours. 30 min was
        // creating a "missing in Clover" alarm on the recon page for any
        // charge that happened in the current half-hour window — Sarah
        // would look at a 9:57am Clover charge on the dashboard, see it
        // flagged as missing on our report, and waste time investigating
        // when really the sync just hadn't caught up. Every 5 min keeps
        // the lag tight enough that "missing" actually means missing.
        // Still uses the default --days=2 window so a brief outage
        // re-fetches yesterday + today and upserts.
        $schedule->command('clover:sync-payments')
            ->cron('*/5 10-23 * * *')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(25);
        $schedule->command('clover:sync-payments --days=2')
            ->dailyAt('02:30')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(50);

        // Full bidirectional Clover ↔ ERP sync (items, orders, customers
        // pulls + dirty-product/contact pushes). Every 15 min during business
        // hours + a --days=2 rewalk at 02:45 PST as the safety net. Webhooks
        // trigger intra-tick syncs via /webhooks/clover when configured.
        $schedule->command('clover:sync')
            ->cron('*/15 10-23 * * *')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(30);
        $schedule->command('clover:sync --days=2')
            ->dailyAt('02:45')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(90);

        // Clover → ERP rewards / lifetime-spend sync. Walks every contact
        // linked to a Clover customer and refreshes their loyalty_points,
        // lifetime_purchases, and last_purchase_date from Clover (read-only).
        // Runs at 03:00 PST after the overnight payment sync has settled.
        $schedule->command('clover:sync-customer-rewards')
            ->dailyAt('03:00')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(90);

        // Sling → ERP shift sync. Pulls last week + next month of scheduled
        // shifts into sling_shifts so the ERP has its own roster of who
        // worked when, independent of Sling availability. Daily at 03:30
        // PST (after Clover overnight reconciliation has settled).
        $schedule->command('sling:sync-shifts')
            ->dailyAt('03:30')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(60);

        // Same-day schedule changes (shift moved after 03:30) reach the
        // time clock within 15 minutes: today + tomorrow, during the day.
        $schedule->command('sling:sync-shifts --past-days=0 --future-days=1')
            ->everyFifteenMinutes()
            ->between('6:00', '22:00')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(10);

        // Task/project assignment texts — queued at creation, sent here a
        // few minutes before the assignee's next Sling shift starts (see
        // SendPendingAssignmentTexts). No live API calls, just reads
        // sling_shifts, so every-5-minutes is cheap.
        // Monday 7am: the weekly window display task at each store goes to
        // whoever opens that store (Manolo when he's on in the morning).
        // After the 6am Sling refresh; texts still wait for store open.
        $schedule->command('window-display:assign-openers')
            ->weeklyOn(1, '7:00')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(10);

        $schedule->command('notify:pending-assignment-texts')
            ->everyFiveMinutes()
            ->withoutOverlapping(5);

        // nivessa.com gift cards used at the register: retry any the website
        // couldn't be reached for when the sale was rung.
        $schedule->command('giftcards:settle-online')
            ->everyFiveMinutes()
            ->withoutOverlapping(10);

        // Basement events sold at the register: retry website holds, and take
        // events down when their sale was voided or refunded.
        $schedule->command('basement:sync')
            ->everyFiveMinutes()
            ->withoutOverlapping(10);

        // Text RSVP guests the giveaway check-in link when an event starts
        // (SendEventCheckinTexts). Sends once per guest per event.
        $schedule->command('events:send-checkin-texts')
            ->everyFiveMinutes()
            ->withoutOverlapping(10);

        // Event RSVPs -> Contacts. Links each RSVP/+guest to an existing
        // customer by email/mobile, or creates a new customer contact, so
        // anyone who's ever RSVPed shows up in Contacts > Customers search.
        // 03:45 PST — after the other overnight syncs, before the store opens.
        $schedule->command('events:import-rsvps-as-contacts --commit')
            ->dailyAt('03:45')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(120);

        // Customer wants — scan recently-added products against open wants
        // and notify the customer when we find a match. Runs at 4 PM PST so
        // the team's morning pricing push gets a same-day check-in, and the
        // --days=2 window stays forgiving enough to catch anything that
        // slipped past yesterday's run.
        $schedule->command('wants:scan-matches --commit --days=2')
            ->dailyAt('16:00')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(50);

        // Yesterday's register reconciliation flags -> #register-reconciliation
        // Slack (Clover vs ERP gaps, drawer short/over, uncounted registers,
        // each with the cashier to ask). 8am PST, after the 02:30 Clover
        // re-sync. No-op until the webhook is set at /register-recon.
        $schedule->command('register-recon:post')
            ->dailyAt('08:00')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(30);

        // Card prices for the website buy quote (Sarah 11/17): Pokemon /
        // Magic / Yu-Gi-Oh! from free public price lists, Monday 4 AM.
        // Missing product photos -> distributor cover by barcode (Sarah 11/30/26).
        // 4:10 AM, before the website's 4:30 product sync picks up new images.
        $schedule->command('products:distributor-covers')
            ->dailyAt('04:10')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(60);

        $schedule->command('collectibles:import')
            ->weeklyOn(1, '04:00')
            ->timezone('America/Los_Angeles')
            ->withoutOverlapping(120);
    }

    /**
     * Register the Closure based commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');
        require base_path('routes/console.php');
    }
}
