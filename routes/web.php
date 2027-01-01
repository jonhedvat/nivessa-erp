<?php

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

// install_r.php (installer + /install/update) removed 11/15/26: public routes could run
// migrate:fresh on production. Installs/migrations run via scripts/deploy.sh only.

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SellPosController;


// Public events feed for nivessa.com (no auth). Off the /api/ path because
// nginx hijacks /api/*. The website reads listening-party / event detail
// from here — the ERP is the source of truth.
Route::get('/events-feed.json', 'EventsController@publicFeed');
Route::get('/rsd-ordered.json', 'RsdOrderController@publicOrdered');
Route::get('/rsd-stock.csv', 'RsdOrderController@publicStock');
// Website's own Discogs jobs (same server IP = same 60/min Discogs limit) wait
// while staff are in Mass Add / listing. Only says "busy until" (Jon 12/17).
Route::get('/discogs-busy.json', function () {
    $u = (int) \Cache::get('discogs-interactive-until', 0);
    return response()->json(['busy' => $u > time(), 'until' => $u]);
});
// Per-store "pays more / pays less" genres for nivessa.com /buy-sell-trade pages.
Route::get('/buy-premiums.json', [\App\Http\Controllers\Api\NivessaBuyPremiumsController::class, 'publicFeed']);
// Used-vinyl titles + typical sold price for the nivessa.com /vinyl-worth value database.
Route::get('/vinyl-worth.json', [\App\Http\Controllers\Api\NivessaVinylWorthController::class, 'publicFeed']);
// Artist genre overrides (how we actually file each sheet artist) for the nivessa.com /genre-bible page.
Route::get('/genre-bible.json', [\App\Http\Controllers\Api\NivessaGenreBibleController::class, 'publicFeed']);
// Texted order links: public preview page (signed), then on to the order.
Route::get('/o/{id}/{sig}', 'WebsiteOrdersController@sharePreview')->name('website-orders.share');
// Short form (Sarah 10/22 "shorten these urls"): /o/100103-ab12cd
Route::get('/o/{code}', 'WebsiteOrdersController@sharePreviewShort')->where('code', '[0-9]+-[a-f0-9]{6}')->middleware('throttle:20,1');
Route::get('/products-feed.json', [\App\Http\Controllers\Api\NivessaProductsFeedController::class, 'publicFeed']);
// A-class product ids (sales-based ABC import) for the nivessa.com New Arrivals ordering.
Route::get('/abc-a-products.json', [\App\Http\Controllers\Api\NivessaProductsFeedController::class, 'abcAProducts']);
// New/sealed product ids so the site can badge best sellers on new stock only.
Route::get('/new-products.json', [\App\Http\Controllers\Api\NivessaProductsFeedController::class, 'newProducts']);
Route::get('/new-products-breakdown.json', [\App\Http\Controllers\Api\NivessaProductsFeedController::class, 'newProductsBreakdown']);
// Product id -> created_at, keyset-paginated, for fast posCreatedAt backfill on nivessa.com.
Route::get('/product-created-dates/{after}.json', [\App\Http\Controllers\Api\NivessaProductsFeedController::class, 'productCreatedDates']);
// Search products by name -> price, for matching website listings to ERP pricing.
Route::get('/product-price-search/{query}.json', [\App\Http\Controllers\Api\NivessaProductsFeedController::class, 'productPriceSearch']);


Route::middleware(['setData'])->group(function () {
    Route::get('/', function () {
        return view('welcome');
    });


    // No public sign-up (Sarah, 2026-11-16): bots used it to make their own
    // "business" and log in. Staff logins are added from Users.
    Auth::routes(['register' => false]);

    Route::get('/business/register', function () { return redirect('/login'); })->name('business.getRegister');
    Route::post('/business/register', function () { abort(404); })->name('business.postRegister');
    Route::post('/business/register/check-username', function () { abort(404); })->name('business.postCheckUsername');
    Route::post('/business/register/check-email', function () { abort(404); })->name('business.postCheckEmail');

    Route::get('/invoice/{token}', 'SellPosController@showInvoice')
        ->name('show_invoice');
    Route::get('/quote/{token}', 'SellPosController@showInvoice')
        ->name('show_quote');

    Route::get('/pay/{token}', 'SellPosController@invoicePayment')
        ->name('invoice_payment');
    Route::post('/confirm-payment/{id}', 'SellPosController@confirmPayment')
        ->name('confirm_payment');

    Route::get('/business/quickbooks/callback', 'QuickBooksController@callback')->name('business.quickbooks.callback');
    Route::get('/business/clover/callback', 'CloverController@callback')->name('business.clover.callback');

    // Clover webhook — signature-verified in the controller. Must be outside
    // the auth group (Clover calls us) and outside CSRF (see VerifyCsrfToken::$except).
    Route::post('/webhooks/clover', 'CloverController@webhook')->name('clover.webhook');

    // eBay Marketplace Account Deletion — GET challenge + POST notifications (no CSRF).
    Route::match(['get', 'post'], '/webhooks/ebay/marketplace-account-deletion', 'EbayMarketplaceDeletionController@handle')
        ->name('ebay.marketplace_deletion');

    // Bug queue API for the ERP bugs routine (Sarah 2026-11-09). Bearer =
    // a GitHub token with push access to the ERP repo, checked in
    // BugQueueController. Outside auth + CSRF.
    Route::get('/bug-queue/api/pending', 'BugQueueController@apiPending')->middleware('throttle:60,1');
    Route::get('/bug-queue/api/fix-now', 'BugQueueController@apiFixNow')->middleware('throttle:60,1');
    Route::get('/bug-queue/api/{id}/screenshot', 'BugQueueController@apiScreenshot')->where('id', '[0-9]+')->middleware('throttle:120,1');
    Route::post('/bug-queue/api/report', 'BugQueueController@apiReport')->middleware('throttle:60,1');
    Route::post('/bug-queue/api/digest', 'BugQueueController@apiDigest')->middleware('throttle:10,1');
    Route::post('/bug-queue/api/{id}/update', 'BugQueueController@apiUpdate')->where('id', '[0-9]+')->middleware('throttle:60,1');

    // Quo (phone) webhook — signature-verified in the controller. Must be
    // outside the auth group (Quo calls us) and outside CSRF (see
    // VerifyCsrfToken::$except). Logs message.received/call.missed straight
    // into the Communications Hub.
    Route::post('/webhooks/quo', 'QuoWebhookController@webhook')->name('quo.webhook');

    // Browser-run supplier price pull (WebAMI bookmarklet). Token-auth +
    // CORS for webami.aent.com, outside auth + CSRF. See SupplierHarvestController.
    Route::options('/supplier-harvest/{any}', 'SupplierHarvestController@preflight')->where('any', '.*');
    Route::get('/supplier-harvest/upcs', 'SupplierHarvestController@upcs');
    Route::get('/supplier-harvest/redeye-ids', 'SupplierHarvestController@redeyeIds');
    Route::post('/supplier-harvest/upload/{supplier}', 'SupplierHarvestController@upload');

    // Website "Get a Quote" (nivessa.com Sell Your Stuff). Public, CORS, no
    // CSRF (VerifyCsrfToken except list), throttled per IP. See SellQuoteController.
    Route::options('/sell-quote/{any}', 'SellQuoteController@preflight')->where('any', '.*');
    // Live per-item prices: the form calls this ~1/sec while someone edits.
    Route::post('/sell-quote/estimate', 'SellQuoteController@estimate')->middleware('throttle:150,1');
    // Card name suggestions while the seller types (Sarah 11/17).
    Route::get('/sell-quote/card-search', 'SellQuoteController@cardSearch')->middleware('throttle:240,1');
    Route::get('/sell-quote/artist-search', 'SellQuoteController@artistSearch')->middleware('throttle:240,1');
    Route::middleware('throttle:60,1')->group(function () {
        Route::get('/sell-quote/options', 'SellQuoteController@options');
        Route::post('/sell-quote/start', 'SellQuoteController@start');
        Route::post('/sell-quote/track', 'SellQuoteController@track');
        Route::get('/sell-quote/search', 'SellQuoteController@search');
        Route::get('/sell-quote/release-value', 'SellQuoteController@releaseValue');
        Route::get('/sell-quote/discogs-collection', 'SellQuoteController@discogsCollection')->middleware('throttle:10,1');
        Route::post('/sell-quote/{token}/price', 'SellQuoteController@price')->where('token', '[A-Za-z0-9]{32}');
        Route::post('/sell-quote/{token}/store', 'SellQuoteController@chooseStore')->where('token', '[A-Za-z0-9]{32}');
        Route::get('/sell-quote/{token}', 'SellQuoteController@show')->where('token', '[A-Za-z0-9]{32}');
    });

    // Instagram DM webhook — signature-verified in the controller. GET is
    // Meta's one-time verification handshake; POST is the actual message
    // delivery. Both outside auth (Meta calls us) and outside CSRF.
    Route::get('/webhooks/instagram', 'InstagramWebhookController@verify')->name('instagram.verify');
    Route::post('/webhooks/instagram', 'InstagramWebhookController@webhook')->name('instagram.webhook');

    // Over-limit buy approval from Luis's / Zak's phone. No login: the secret
    // in the texted link is the auth (see BuyApprovalController).
    Route::get('/buy-approval/{token}', 'BuyApprovalController@show')->name('buy-approval.show');
    Route::post('/buy-approval/{token}', 'BuyApprovalController@decide')->middleware('throttle:30,1')->name('buy-approval.decide');
    Route::get('/buy-approval/{token}/photo/{n}', 'BuyApprovalController@photo')->name('buy-approval.photo');

    // Time clock (Sarah 2026-10-13): Clover's Shifts app is gone. Staff clock
    // in at /clock with no ERP login: phones are remembered after a one-time
    // name + PIN, store computers ask for name + PIN every time. Admin pages
    // are in the auth group (/reports/timecards, /time-clock/settings).
    Route::get('/clock', 'PhoneClockController@page');
    Route::get('/clock/state', 'PhoneClockController@state');
    Route::get('/clock/manifest.webmanifest', 'PhoneClockController@manifest');
    // PIN guessing is limited in TimeClockService (per network, plus caps
    // across everyone off the store networks); throttle is per connection.
    Route::post('/clock/pin', 'PhoneClockController@pin')->middleware('throttle:30,1');
    Route::post('/clock/computer', 'PhoneClockController@kiosk')->middleware('throttle:30,1');
    Route::post('/clock/punch', 'PhoneClockController@punch')->middleware('throttle:30,1');
    Route::post('/clock/change-pin', 'PhoneClockController@changePin')->middleware('throttle:30,1');
    // One-time store setup link (owner makes it on Time clock settings).
    Route::get('/clock/setup/{token}', 'PhoneClockController@setupPage')->where('token', '[a-f0-9]{48}');
    Route::post('/clock/setup/{token}', 'PhoneClockController@setupUse')->where('token', '[a-f0-9]{48}')->middleware('throttle:10,1');

    // Golden's Whatnot page (Sarah 2026-10-23): no ERP login, the secret link
    // is the auth. He marks Whatnot sales; owners see /reports/whatnot-seller.
    Route::get('/whatnot-seller/{token}', 'WhatnotSellerController@page')->where('token', '[a-f0-9]{48}');
    Route::get('/whatnot-seller/{token}/search', 'WhatnotSellerController@search')->where('token', '[a-f0-9]{48}')->middleware('throttle:120,1');
    Route::get('/whatnot-seller/{token}/statement', 'WhatnotSellerController@publicStatement')->where('token', '[a-f0-9]{48}');
    Route::post('/whatnot-seller/{token}/sell', 'WhatnotSellerController@sell')->where('token', '[a-f0-9]{48}')->middleware('throttle:20,1');

    // Consignor portal (Sarah 2026-11-28): suppliers like Simon Guindi log in
    // with their own username + password (not ERP users) to see what sold and
    // what we owe them. Staff side is /consignment/suppliers.
    Route::get('/consignor', 'ConsignorPortalController@page');
    Route::post('/consignor/login', 'ConsignorPortalController@login')->middleware('throttle:10,1');
    Route::post('/consignor/logout', 'ConsignorPortalController@logout');
});

//Routes for authenticated users only
Route::middleware(['setData', 'auth', 'SetSessionData', 'language', 'timezone', 'AdminSidebarMenu', 'CheckUserLogin'])->group(function () {

    Route::get('testing-report', [ReportController::class, 'testingReport']);

    Route::get('/sign-in-as-user/{id}', 'ManageUserController@signInAsUser')->name('sign-in-as-user');

    Route::get('/home', 'HomeController@index')->name('home');
    Route::get('/home/get-totals', 'HomeController@getTotals');
    Route::get('/home/product-stock-alert', 'HomeController@getProductStockAlert');
    Route::get('/home/purchase-payment-dues', 'HomeController@getPurchasePaymentDues');
    Route::get('/home/sales-payment-dues', 'HomeController@getSalesPaymentDues');
    Route::get('/home/shift-progress', 'HomeController@getShiftProgress')->name('home.shiftProgress');
    // "What's hot right now" — recompute one [store x dim x range] combo
    // for a non-default time range picked in the dashboard dropdown.
    Route::get('/home/top-sellers-range', 'HomeController@getTopSellersRange')->name('home.topSellersRange');
    // "Fastest selling genres" — rows for one [store × range/custom dates × category] combo.
    Route::get('/home/fastest-selling-genres', 'HomeController@getFastestSellingGenres')->name('home.fastestSellingGenres');
    // Drill-down: items sold (with days to sell) or in stock for one genre × category row.
    Route::get('/home/fastest-selling-genres/items', 'HomeController@getFastestSellingGenreItems')->name('home.fastestSellingGenreItems');
    // Live trading-day KPIs (revenue vs target, LFL, tx count, ATV) consumed by
    // the Daily Store Dashboard (leaderboard) strip. The standalone page was
    // retired; only the JSON endpoint remains.
    Route::get('/store-performance/data', 'StorePerformanceController@data')->name('store-performance.data');
    Route::post('/attach-medias-to-model', 'HomeController@attachMediasToGivenModel')->name('attach.medias.to.model');
    Route::get('/calendar', 'HomeController@getCalendar')->name('calendar');
    
    Route::post('/test-email', 'BusinessController@testEmailConfiguration');
    Route::post('/test-sms', 'BusinessController@testSmsConfiguration');
    Route::post('/business/test-streetpulse-connection', 'BusinessController@testStreetpulseConnection');
    Route::post('/business/sync-streetpulse', 'BusinessController@syncStreetpulse');
    Route::get('/business/quickbooks/connect', 'QuickBooksController@connect')->name('business.quickbooks.connect');
    Route::post('/business/quickbooks/disconnect', 'QuickBooksController@disconnect')->name('business.quickbooks.disconnect');
    Route::post('/business/quickbooks/test-connection', 'QuickBooksController@testConnection')->name('business.quickbooks.testConnection');
    Route::post('/business/quickbooks/sync-sale', 'QuickBooksController@syncSale')->name('business.quickbooks.syncSale');
    Route::get('/business/quickbooks/dashboard', 'QuickBooksController@dashboard')->name('business.quickbooks.dashboard');
    Route::get('/business/quickbooks/transactions', 'QuickBooksController@transactionList')->name('business.quickbooks.transactions');
    Route::post('/business/quickbooks/backfill', 'QuickBooksController@backfill')->name('business.quickbooks.backfill');
    Route::post('/business/quickbooks/sync-expenses', 'QuickBooksController@syncExpenses')->name('business.quickbooks.syncExpenses');
    
    // Clover Customer Import
    Route::post('/business/test-clover-connection', 'CloverController@testConnection');
    Route::post('/business/clover/test-app-setup', 'CloverController@testAppSetup')->name('business.clover.test-app-setup');
    Route::get('/business/preview-clover-customers', 'CloverController@previewCustomers');
    Route::post('/business/import-clover-customers', 'CloverController@importCustomers');
    Route::get('/business/clover/connect', 'CloverController@connect')->name('business.clover.connect');
    Route::post('/business/sync-clover-rewards', 'CloverController@syncRewards')->name('clover.sync-rewards');
    Route::post('/business/clover/sync-now', 'CloverController@syncNow')->name('clover.sync-now');
    Route::get('/business/clover/sync-status', 'CloverController@syncStatus')->name('clover.sync-status');
    Route::get('/reports/clover-eod/debug-transaction/{id}', 'ReportController@cloverEodDebugTransaction')->name('reports.clover-eod.debug');
    Route::post('/reports/clover-eod/recategorize-channel', 'ReportController@cloverEodRecategorizeChannel')->name('reports.clover-eod.recategorize');
    Route::post('/reports/clover-eod/mark-reconciled', 'ReportController@cloverEodMarkReconciled')->name('reports.clover-eod.reconciled');
    Route::post('/reports/clover-eod/save-notes', 'ReportController@cloverEodSaveNotes')->name('reports.clover-eod.notes');
    Route::get('/clover/shift-summary', 'CloverController@shiftSummary')->name('clover.shift-summary');
    Route::get('/cash-register/clover-unrung', 'ShiftCloverCheckController@check');
    
    Route::get('/business/settings', 'BusinessController@getBusinessSettings')->name('business.getBusinessSettings');
    Route::post('/business/update', 'BusinessController@postBusinessSettings')->name('business.postBusinessSettings');
    Route::post('/business/update-artists', 'BusinessController@updateArtistNames')->name('business.updateArtistNames');
    Route::get('/business/database-backup', 'DatabaseBackupController@index')->name('business.database-backup.index');
    Route::post('/business/database-backup', 'DatabaseBackupController@store')->name('business.database-backup.store');
    Route::get('/business/database-backup/download/{file}', 'DatabaseBackupController@download')
        ->where('file', '[A-Za-z0-9_\-\.]+')
        ->name('business.database-backup.download');
    Route::get('/user/profile', 'UserController@getProfile')->name('user.getProfile');
    Route::post('/user/update', 'UserController@updateProfile')->name('user.updateProfile');
    Route::post('/user/update-password', 'UserController@updatePassword')->name('user.updatePassword');

    Route::resource('brands', 'BrandController');
    
    //Route::resource('payment-account', 'PaymentAccountController');

    Route::resource('tax-rates', 'TaxRateController');

    Route::resource('units', 'UnitController');

    Route::resource('ledger-discount', 'LedgerDiscountController', ['only' => [
        'edit', 'destroy', 'store', 'update'
    ]]);

    Route::post('check-mobile', 'ContactController@checkMobile');
    Route::get('/get-contact-due/{contact_id}', 'ContactController@getContactDue');
    Route::get('/contacts/payments/{contact_id}', 'ContactController@getContactPayments');
    Route::get('/contacts/map', 'ContactController@contactMap');
    Route::get('/contacts/update-status/{id}', 'ContactController@updateStatus');
    Route::get('/contacts/stock-report/{supplier_id}', 'ContactController@getSupplierStockReport');
    Route::get('/contacts/ledger', 'ContactController@getLedger');
    Route::post('/contacts/send-ledger', 'ContactController@sendLedger');
    Route::get('/contacts/import', 'ContactController@getImportContacts')->name('contacts.import');
    Route::post('/contacts/import', 'ContactController@postImportContacts');
    Route::post('/contacts/check-contacts-id', 'ContactController@checkContactId');
    Route::get('/contacts/customers', 'ContactController@getCustomers');
    Route::post('/contacts/{id}/avatar', 'ContactController@updateAvatar');
    Route::post('/contacts/{id}/genres', 'ContactController@updateGenres');
    Route::post('/contacts/{id}/store-credit', 'ContactController@updateStoreCredit');
    Route::post('/contacts/{id}/adjust-credit', 'ContactController@adjustStoreCredit')->name('contacts.adjustCredit');
    Route::get('/contacts/campaigns', 'ContactCampaignController@index');
    Route::post('/contacts/campaigns/send', 'ContactCampaignController@send');
    Route::post('/contacts/import-rsvp-contacts', 'ContactController@importRsvpContacts')->name('contacts.import-rsvp-contacts');
    Route::post('/contacts/{id}/text', 'ContactController@textCustomer')->name('contacts.text');
    // Clean URLs for the two contact types — ContactController@index is
    // shared and keys off ?type=, so these just inject it and hand off.
    // The page's own AJAX/search calls still hit /contacts under the hood;
    // only the address bar changes.
    Route::get('/customers', function () {
        request()->merge(['type' => 'customer']);
        return app(\App\Http\Controllers\ContactController::class)->index();
    })->name('customers.index');
    Route::get('/suppliers', function () {
        request()->merge(['type' => 'supplier']);
        return app(\App\Http\Controllers\ContactController::class)->index();
    })->name('suppliers.index');
    // Customer asked us to delete their account (website + ERP) — see CustomerAccountDeleteController.
    Route::get('/contacts/{id}/delete-account-preview', 'CustomerAccountDeleteController@preview');
    Route::post('/contacts/{id}/delete-account', 'CustomerAccountDeleteController@destroy');
    // Merge two records of the same customer (customer page + /admin/merge-customers).
    Route::get('/contacts/{id}/merge-candidates', 'CustomerMergeController@candidates');
    Route::post('/contacts/merge-selected', 'CustomerMergeController@mergeSelected');
    Route::resource('contacts', 'ContactController');
    
    // Gift Cards
    Route::get('/gift-cards/next-code', 'GiftCardController@nextCode');
    Route::resource('gift-cards', 'GiftCardController');

    // Coupons — discount codes for nivessa.com checkout
    Route::resource('coupons', 'CouponController');

    // Preorders
    Route::resource('preorders', 'PreorderController');
    Route::get('/preorders/customer/{contact_id}', 'PreorderController@getCustomerPreorders');
    Route::post('/preorders/{id}/fulfill', 'PreorderController@fulfill');

    // Training: interactive modules plus every written guide, all signed-in staff.
    // Content in App\Training\Modules; results in storage training-progress/ (no DB).
    Route::get('/training', 'TrainingController@index')->name('training.index');
    Route::get('/training/team', 'TrainingController@team')->name('training.team');
    Route::post('/training/team/shipping/{id}', 'TrainingController@setShipping')->name('training.shipping')->where('id', '[0-9]+');
    Route::get('/training/{slug}', 'TrainingController@show')->name('training.show')->where('slug', '[a-z0-9\\-]+');
    Route::post('/training/{slug}/complete', 'TrainingController@complete')->name('training.complete')->where('slug', '[a-z0-9\\-]+');

    // Help / Handbook (catalog-based, no DB)
    Route::get('/help', 'HelpController@index')->name('help.index');
    Route::get('/help/{slug}', 'HelpController@show')->name('help.show')->where('slug', '[a-z0-9\\-]+');
    Route::get('/reports/help-searches', 'HelpReportController@index')->name('reports.help-searches');
    Route::get('/reports/erp-searches', 'HelpReportController@erpSearches')->name('reports.erp-searches');

    // POS Requests — product searches at the register that returned nothing.
    Route::get('/reports/pos-requests', 'PosSearchRequestController@index')->name('reports.pos-requests');
    Route::get('/reports/pos-requests/catalog-check', 'PosSearchRequestController@catalogCheck')->name('reports.pos-requests.catalog-check');

    // Customer Pickups
    Route::resource('customer-pickups', 'CustomerPickupController');
    Route::get('/customer-pickups/customer/{contact_id}', 'CustomerPickupController@getCustomerPickups');
    Route::get('/customer-pickups/for-contact/{contact_id}', 'CustomerPickupController@forContact');
    Route::post('/customer-pickups/{id}/mark-picked-up', 'CustomerPickupController@markPickedUp');
    Route::post('/customer-pickups/{id}/mark-arrived', 'CustomerPickupController@markArrived');
    Route::post('/customer-pickups/{id}/put-back', 'CustomerPickupController@markPutBack');
    Route::post('/customer-pickups/{id}/shelved', 'CustomerPickupController@markShelved');
    // Records/CDs/tapes/movies rung up with no barcode (Sarah, 2026-10-23).
    Route::get('/reports/barcode-misses', 'BarcodeMissController@index');
    // Customer / employee holds (Jon, 2026-10-23): hold bin, off the website.
    Route::get('/holds', 'HoldController@index');
    Route::get('/holds/lookup', 'HoldController@lookup');
    Route::post('/holds', 'HoldController@store');
    Route::post('/holds/from-pos', 'HoldController@fromPos');
    Route::post('/holds/{id}/release', 'HoldController@release');
    Route::post('/holds/{id}/sold', 'HoldController@sold');
    Route::post('/holds/{id}/extend', 'HoldController@extend');

    // In Store Orders — quick walk-in log: customer name, item, price paid,
    // paid/unpaid, notify when ready. Free-text customer, not tied to the
    // Contact/Product catalog like Customer Pickups is.
    Route::resource('in-store-orders', 'InStoreOrderController')->except(['show']);
    Route::post('/in-store-orders/{id}/notify', 'InStoreOrderController@notify');
    Route::post('/in-store-orders/{id}/mark-complete', 'InStoreOrderController@markComplete');

    // Communications Hub — log + track every inbound customer message across
    // phone (2 Quo lines), Instagram, WhatsApp, Facebook, TikTok. Manual log
    // for now, no live API/webhook wired to those platforms yet.
    Route::resource('communications', 'CommunicationController')->except(['show', 'create']);
    Route::get('/communications-stats', 'CommunicationController@stats');
    Route::get('/communications/{id}/thread', 'CommunicationController@thread');
    Route::post('/communications/hub-import', 'CommunicationController@hubImportNow');
    Route::post('/communications/{id}/send-reply', 'CommunicationController@sendReply');
    Route::post('/communications/{id}/mark-resolved', 'CommunicationController@markResolved');
    Route::post('/communications/{id}/mark-pending', 'CommunicationController@markPending');
    Route::post('/communications/{id}/assign', 'CommunicationController@assign');

    // Admin-only: paste the Quo webhook signing key (stored in a gitignored
    // file, same pattern as the shift-notes Slack webhook — Sarah has no
    // SSH access to the server .env).
    Route::get('/communications/quo-settings', 'QuoWebhookController@settings')->name('quo.settings');
    Route::post('/communications/quo-settings', 'QuoWebhookController@saveSettings')->name('quo.settings.save');
    Route::post('/communications/quo-api-key', 'QuoWebhookController@saveApiKey')->name('quo.api_key.save');
    Route::post('/communications/quo-import', 'QuoWebhookController@importRecent')->name('quo.import');

    // Admin-only: paste a Google App Password for hello@ / orders@ so the
    // Hub can poll their mail via IMAP — same gitignored-file pattern as
    // the Quo key above.
    Route::get('/communications/email-settings', 'CommunicationController@emailSettings')->name('email.settings');
    Route::post('/communications/email-settings', 'CommunicationController@saveEmailAccount')->name('email.settings.save');
    Route::post('/communications/email-import', 'CommunicationController@importEmailNow')->name('email.import');

    // Admin-only: paste the Instagram app secret / verify token / page
    // access token — same gitignored-file pattern as Quo/email above.
    Route::get('/communications/instagram-settings', 'InstagramWebhookController@settings')->name('instagram.settings');
    Route::post('/communications/instagram-settings', 'InstagramWebhookController@saveSettings')->name('instagram.settings.save');
    Route::post('/communications/instagram-import', 'InstagramWebhookController@importNow')->name('instagram.import');

    // Admin-only: paste the TikTok Login Kit client key/secret + OAuth
    // tokens — powers live follower/likes/video counts on the Archer report.
    Route::get('/communications/tiktok-settings', 'TiktokAuthController@settings')->name('tiktok.settings');
    Route::post('/communications/tiktok-settings', 'TiktokAuthController@saveSettings')->name('tiktok.settings.save');

    // Admin-only: paste the Facebook Page ID + Page access token — powers
    // the live follower count on the Archer report.
    Route::get('/communications/facebook-settings', 'FacebookAuthController@settings')->name('facebook.settings');
    Route::post('/communications/facebook-settings', 'FacebookAuthController@saveSettings')->name('facebook.settings.save');

    // Receiving — log incoming packages (mail/box/bag/retail delivery/listening
    // event), their contents, and price/shelve them.
    Route::get('/receiving/in-progress', 'ReceivingPackageController@inProgressQueue')->name('receiving.in-progress');
    Route::get('/receiving/purchase-orders/search', 'ReceivingPackageController@searchPurchaseOrders')->name('receiving.search-purchase-orders');
    Route::resource('receiving', 'ReceivingPackageController');
    Route::post('/receiving/{id}/close', 'ReceivingPackageController@close')->name('receiving.close');
    Route::post('/receiving/{id}/bin-location', 'ReceivingPackageController@updateBin')->name('receiving.update-bin');
    Route::post('/receiving/{id}/items', 'ReceivingPackageController@addItem')->name('receiving.items.add');
    Route::put('/receiving/{id}/items/{itemId}', 'ReceivingPackageController@updateItem')->name('receiving.items.update');
    Route::post('/receiving/{id}/items/{itemId}/mark-priced', 'ReceivingPackageController@markPriced')->name('receiving.items.mark-priced');

    // Loyalty Tiers
    Route::resource('loyalty-tiers', 'LoyaltyTierController');

    Route::get('taxonomies-ajax-index-page', 'TaxonomyController@getTaxonomyIndexPage');
    Route::post('taxonomies/{id}/merge', 'TaxonomyController@merge')->name('taxonomy.merge');
    Route::resource('taxonomies', 'TaxonomyController');

    Route::resource('variation-templates', 'VariationTemplateController');

    Route::get('/products/download-excel', 'ProductController@downloadExcel');

    Route::get('/products/stock-history/{id}', 'ProductController@productStockHistory');
    Route::get('/delete-media/{media_id}', 'ProductController@deleteMedia');
    Route::post('/products/mass-deactivate', 'ProductController@massDeactivate');
    Route::get('/products/activate/{id}', 'ProductController@activate');
    Route::get('/products/view-product-group-price/{id}', 'ProductController@viewGroupPrice');
    Route::get('/products/add-selling-prices/{id}', 'ProductController@addSellingPrices');
    Route::post('/products/save-selling-prices', 'ProductController@saveSellingPrices');
    Route::post('/products/mass-delete', 'ProductController@massDestroy');
    Route::get('/products/view/{id}', 'ProductController@view');
    Route::get('/products/list', 'ProductController@getProducts');
    Route::get('/products/list-no-variation', 'ProductController@getProductsWithoutVariations');
    Route::post('/products/bulk-edit', 'ProductController@bulkEdit');
    Route::post('/products/bulk-update', 'ProductController@bulkUpdate');
    Route::post('/products/{id}/list-to-ebay', 'EbayListingController@list');
    Route::get('/products/{id}/ebay-preflight', 'EbayListingController@preflight');
    Route::get('/products/{id}/ebay-photo-candidates', 'EbayListingController@photoCandidates');
    Route::post('/products/{id}/ebay-photo', 'EbayListingController@usePhoto');
    Route::get('/ebay/listing-readiness', 'EbayListingController@readiness');
    Route::post('/products/{id}/list-to-discogs', 'ProductController@listToDiscogs');
    Route::post('/products/bulk-list-to-ebay', 'EbayListingController@bulkList');
    Route::post('/products/bulk-list-to-discogs', 'ProductController@bulkListToDiscogs');
    Route::post('/products/sync-discogs-listings', 'ProductController@syncDiscogsListings');
    Route::post('/products/bulk-update-location', 'ProductController@updateProductLocation');
    Route::get('/products/get-product-to-edit/{product_id}', 'ProductController@getProductToEdit');
    
    Route::post('/products/get_sub_categories', 'ProductController@getSubCategories');
    Route::post('/products/get_sub_categories', [ProductController::class, 'getSubCategories'])->name('product.get_sub_categories');
    Route::get('/products/autocomplete-suggestions', 'ProductController@autocompleteSuggestions')->name('products.autocompleteSuggestions');
    Route::get('/products/export-artists-titles', 'ProductController@exportArtistsAndTitles')->name('products.exportArtistsTitles');

    Route::get('/products/get_sub_units', 'ProductController@getSubUnits');
    Route::post('/products/product_form_part', 'ProductController@getProductVariationFormPart');
    Route::post('/products/get_product_variation_row', 'ProductController@getProductVariationRow');
    Route::post('/products/get_variation_template', 'ProductController@getVariationTemplate');
    Route::get('/products/get_variation_value_row', 'ProductController@getVariationValueRow');
    Route::post('/products/check_product_sku', 'ProductController@checkProductSku');
    Route::post('/products/check-duplicate', 'ProductController@checkDuplicate')->name('products.checkDuplicate');
    Route::post('/products/validate_variation_skus', 'ProductController@validateVaritionSkus'); //validates multiple skus at once
    Route::get('/products/quick_add', 'ProductController@quickAdd');
    Route::post('/products/save_quick_product', 'ProductController@saveQuickProduct');
    Route::get('/product/mass-create', [ProductController::class, 'massCreate'])->name('product.massCreate');
    Route::post('/product/mass-create/ai-price', [\App\Http\Controllers\MassAddAiPriceController::class, 'price'])->name('product.massCreate.aiPrice');
    Route::get('/product/mass-create/row', [ProductController::class, 'getMassProductRow'])->name('product.getMassProductRow');
    Route::get('/product/mass-create/buy-lookup', [ProductController::class, 'massCreateBuyLookup'])->name('product.massCreate.buyLookup');
    Route::get('/product/mass-create/get-products', [ProductController::class, 'massProductGetProducts'])->name('product.massCreate.getProduct');
    Route::get('/product/mass-create/get-product-price-recommendation', [ProductController::class, 'getProductPriceRecommendation']);
    Route::get('/product/mass-create/get-discogs-prices', [ProductController::class, 'getDiscogsPrices']);
    Route::get('/product/mass-create/fetch-discogs-release/{releaseId}', [ProductController::class, 'fetchDiscogsReleaseForMassCreate'])
        ->name('product.massCreate.fetchDiscogsRelease');
    Route::post('/product/mass-create/past-sales-lookup', [ProductController::class, 'lookupPastSalesBulk'])
        ->name('product.massCreate.pastSalesLookup');
    Route::get('/product/mass-create/buy-price-estimate', [ProductController::class, 'massCreateBuyPriceEstimate'])
        ->name('product.massCreate.buyPriceEstimate');
    Route::post('/product/mass-create/price-guard', [ProductController::class, 'massCreatePriceGuard'])
        ->name('product.massCreate.priceGuard');
    Route::post('/product/mass-create/sells-online', [\App\Http\Controllers\MassAddSellsOnlineController::class, 'check'])
        ->name('product.massCreate.sellsOnline');
    Route::get('/product/mass-create/resolve-artist-category', [ProductController::class, 'resolveArtistCategoryForMassCreate'])
        ->name('product.massCreate.resolveArtistCategory');
    Route::post('/product/mass-store', [ProductController::class, 'massStore'])->name('product.massStore');
    Route::post('/product/{id}/discogs-release-id', [ProductController::class, 'setDiscogsReleaseId'])
        ->name('product.setDiscogsReleaseId');
    Route::post('/products/bulk-send-to-purchase', [ProductController::class, 'bulkSendToPurchase'])->name('products.bulkSendToPurchase');
    Route::get('/products/get-combo-product-entry-row', 'ProductController@getComboProductEntryRow');
    Route::post('/products/toggle-woocommerce-sync', 'ProductController@toggleWooCommerceSync');
    Route::get('/products/bulk-update-categories', 'ProductController@bulkCategoryUpdatePage');
    Route::post('/products/bulk-update-categories', 'ProductController@bulkUpdateCategories');
    Route::get('/products/export-uncategorized', 'ProductController@exportUncategorized');
    Route::get('/products/import-sold-items', 'ProductController@importSoldItems')->name('products.importSoldItems');
    Route::post('/products/process-import-sold-items', 'ProductController@processImportSoldItems')->name('products.processImportSoldItems');
    Route::post('/products/process-import-sold-items-from-file', 'ProductController@processImportSoldItemsFromFile')->name('products.processImportSoldItemsFromFile');
    Route::post('/products/{id}/set-current-stock', 'ProductController@setCurrentStock')->name('products.setCurrentStock');
    Route::get('/products/{id}/set-current-stock-quick', 'ProductController@setCurrentStockQuickPage')->name('products.setCurrentStockQuick');
    // One-click zero stock, everywhere, instantly (ERP + website). Snapshot +
    // undo via /admin/admin-action-history ('zero-single-product-stock').
    Route::post('/products/{id}/zero-stock', 'ProductController@zeroStock')->name('products.zeroStock');
    Route::get('/admin/duplicate-stock-rows-scope', 'ProductController@duplicateStockRowsScope')->name('products.duplicateStockRowsScope');
    Route::post('/admin/backfill-orphaned-location-stock', 'ProductController@backfillOrphanedLocationStock')->name('products.backfillOrphanedLocationStock');
    Route::get('/admin/orphaned-stock-cleanup', 'ProductController@orphanedStockCleanupPage')->name('products.orphanedStockCleanup');
    Route::get('/admin/sku-correction', 'ProductController@skuCorrectionPage')->name('products.skuCorrection');
    Route::post('/admin/sku-correction/apply', 'ProductController@applySkuCorrection')->name('products.applySkuCorrection');

    // Zero-stock rules: named groups of products (RETIRED: prefix, Kanye
    // Graduation vinyl/cassette, ...) get Current Stock set to 0. Snapshot +
    // undo via /admin/admin-action-history ('zero-retired-stock').
    Route::get('/admin/zero-stock-rules', 'ZeroStockRulesController@index');
    Route::post('/admin/zero-stock-rules/run', 'ZeroStockRulesController@run')->middleware('admin.only');

    // Bootleg vendor (Adam Mayes) catalog match: fuzzy-matches his uploaded
    // price list against real inventory, Sarah checks off actual bootleg
    // copies to zero. Snapshot + undo via admin-action-history
    // ('zero-bootleg-stock').
    Route::get('/admin/bootleg-vendor-match', 'BootlegVendorMatchController@index');
    Route::post('/admin/bootleg-vendor-match/apply', 'BootlegVendorMatchController@apply')->middleware('admin.only');

    // Owner-only merge-duplicates tool. Declared BEFORE the products resource
    // so "products/merge" isn't swallowed by the {product} show route.
    Route::get('/products/merge', 'ProductMergeController@index')->name('products.merge.index');
    Route::get('/products/legacy-cleanup', 'LegacyListingController@index');
    Route::get('/products/review-2024', 'LegacyListingController@review2024');
    Route::get('/products/review-2024/data', 'LegacyListingController@review2024Data');
    Route::post('/products/review-2024/retire-below-cost', 'LegacyListingController@retireBelowCost2024');
    Route::get('/price-new-buys', 'PriceBuysController@index');
    Route::get('/stock-lookup', 'StockLookupController@index');
    Route::get('/genre-bible', 'GenreBibleController@index');
    Route::post('/genre-bible/unify', 'GenreBibleController@unify');
    Route::post('/genre-bible/undo', 'GenreBibleController@undo');
    Route::post('/genre-bible/artist', 'GenreBibleController@addArtist');
    Route::post('/genre-bible/file-under', 'GenreBibleController@fileUnder');
    Route::post('/genre-bible/tab', 'GenreBibleController@tab');
    // Website sell quotes (staff side).
    Route::get('/sell-quotes', 'SellQuoteController@index');
    Route::get('/sell-quotes/lookup', 'SellQuoteController@lookup');
    Route::get('/sell-quotes/{id}', 'SellQuoteController@staffShow')->where('id', '[0-9]+');
    Route::post('/sell-quotes/{id}/start-buy', 'SellQuoteController@startBuy')->where('id', '[0-9]+');
    Route::get('/nivessa-intelligence', 'NivessaIntelligenceController@index');
    Route::get('/store-or-discogs', 'StoreOrDiscogsController@index');
    Route::get('/top-artists', 'TopArtistsController@index'); // top 150 per store, linked from Training
    Route::post('/store-or-discogs/check', 'StoreOrDiscogsController@check');
    Route::get('/store-or-discogs/unpriced-buys', 'StoreOrDiscogsController@unpricedBuys');
    Route::post('/store-or-discogs/value', 'StoreOrDiscogsController@value');
    Route::post('/store-or-discogs/releases', 'StoreOrDiscogsController@releases');
    Route::post('/store-or-discogs/release-value', 'StoreOrDiscogsController@releaseValue');
    Route::post('/store-or-discogs/release-grades', 'StoreOrDiscogsController@releaseGrades');
    Route::get('/products/fix-barcodes', 'BarcodeFixController@index');
    Route::get('/products/fix-barcodes/data', 'BarcodeFixController@data');
    Route::get('/products/fix-barcodes/scan', 'BarcodeFixController@scan');
    Route::get('/products/fix-barcodes/preview', 'BarcodeFixController@preview');
    Route::get('/products/old-listings-with-stock', 'BarcodeFixController@staleScan');
    Route::get('/products/old-listings-with-stock/preview', 'BarcodeFixController@oldPreview');
    Route::get('/products/same-barcode', 'BarcodeFixController@sameBarcode');
    // Read-only (Sarah 10/19, cancelled web orders "sold in store"): every
    // ERP sale of these products since a date, with store, time and who rang it.
    // Read-only (Sarah 10/19): raw website orders from the bridge, filtered
    // to cancelled/refunded, to look for a pattern in why they were cancelled.
    Route::get('/website-orders/cancelled-raw', function (\Illuminate\Http\Request $request) {
        $c = app(\App\Http\Controllers\WebsiteOrdersController::class);
        $resp = $c->bridgeGet('/erp/orders/console?limit=300&payment_status=all', 60);
        $all = $resp['data'] ?? [];
        $out = array_values(array_filter($all, function ($o) {
            if (($o['order_status'] ?? '') === 'cancelled' || ($o['payment_status'] ?? '') === 'refunded') return true;
            foreach (($o['items'] ?? []) as $it) if (!empty($it['cancelled'])) return true;
            return false;
        }));
        return response()->json(['total_orders' => count($all), 'cancelled' => $out]);
    });
    // Read-only: manual POS lines summary by store / cashier / category / name.
    Route::get('/products/manual-sales-summary', function (\Illuminate\Http\Request $request) {
        $biz = (int) $request->session()->get('user.business_id');
        $since = $request->query('since', '2026-09-01');
        $base = function () use ($biz, $since) {
            return \DB::table('transaction_sell_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
                ->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')->leftJoin('users as u', 'u.id', '=', 't.created_by')
                ->leftJoin('categories as c', 'c.id', '=', 'l.category_id')
                ->where('t.business_id', $biz)->where('t.type', 'sell')->where('t.status', 'final')->where('t.transaction_date', '>=', $since)
                ->where(function ($w) { $w->whereNull('l.product_id')->orWhere('l.product_id', 0); });
        };
        $all = \DB::table('transaction_sell_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')
            ->where('t.business_id', $biz)->where('t.type', 'sell')->where('t.status', 'final')->where('t.transaction_date', '>=', $since)
            ->groupBy('bl.name')->select('bl.name', \DB::raw('COUNT(*) as n'))->pluck('n', 'name');
        return response()->json([
            'since' => $since,
            'all_lines_by_store' => $all,
            'manual_by_store' => $base()->groupBy('bl.name')->select('bl.name', \DB::raw('COUNT(*) as n'), \DB::raw('SUM(l.unit_price_inc_tax * l.quantity) as dollars'))->get(),
            'manual_by_cashier' => $base()->groupBy('bl.name', 'u.first_name')->select('bl.name', 'u.first_name', \DB::raw('COUNT(*) as n'))->orderByDesc('n')->limit(30)->get(),
            'manual_by_category' => $base()->groupBy('c.name')->select('c.name', \DB::raw('COUNT(*) as n'))->orderByDesc('n')->limit(20)->get(),
            'by_category_store' => $base()->groupBy('c.name', 'bl.name')->select('c.name as cat', 'bl.name as store', \DB::raw('COUNT(*) as n'), \DB::raw('SUM(l.unit_price_inc_tax * l.quantity) as dollars'))->get(),
            'top_names' => $base()->groupBy('l.product_name')->select('l.product_name', \DB::raw('COUNT(*) as n'))->orderByDesc('n')->limit(25)->get(),
        ]);
    });
    // Read-only (Sarah 10/19 cancelled-orders dig): every stock movement of
    // these products (sales, purchases incl. opening stock, adjustments,
    // transfers) with date, type, store, qty, who + current stock + created.
    Route::post('/products/ledger', function (\Illuminate\Http\Request $request) {
        $biz = (int) $request->session()->get('user.business_id');
        $ids = array_slice(array_filter(array_map('intval', (array) $request->input('ids'))), 0, 400);
        $sales = \DB::table('transaction_sell_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')->leftJoin('users as u', 'u.id', '=', 't.created_by')
            ->where('t.business_id', $biz)->whereIn('l.product_id', $ids ?: [0])
            ->select('l.product_id', 't.type', 't.status', 't.transaction_date as d', 'bl.name as store', 'u.first_name as who', 'l.quantity as q', 't.import_source as src')->get();
        $buys = \DB::table('purchase_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')->leftJoin('users as u', 'u.id', '=', 't.created_by')
            ->where('t.business_id', $biz)->whereIn('l.product_id', $ids ?: [0])
            ->select('l.product_id', 't.type', 't.status', 't.transaction_date as d', 'bl.name as store', 'u.first_name as who', 'l.quantity as q', 't.ref_no')->get();
        $adj = \DB::table('stock_adjustment_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')->leftJoin('users as u', 'u.id', '=', 't.created_by')
            ->where('t.business_id', $biz)->whereIn('l.product_id', $ids ?: [0])
            ->select('l.product_id', 't.type', 't.adjustment_type', 't.transaction_date as d', 'bl.name as store', 'u.first_name as who', 'l.quantity as q')->get();
        $stock = \DB::table('variation_location_details as v')->leftJoin('business_locations as bl', 'bl.id', '=', 'v.location_id')
            ->whereIn('v.product_id', $ids ?: [0])->select('v.product_id', 'bl.name as store', 'v.qty_available as q', 'v.updated_at')->get();
        $prods = \DB::table('products as p')->leftJoin('categories as c', 'c.id', '=', 'p.category_id')->leftJoin('users as u', 'u.id', '=', 'p.created_by')
            ->whereIn('p.id', $ids ?: [0])->select('p.id', 'p.name', 'p.sku', 'c.name as cat', 'p.created_at', 'u.first_name as creator', 'p.is_inactive')->get()->keyBy('id');
        return response()->json(compact('sales', 'buys', 'adj', 'stock', 'prods'));
    });
    // Read-only dig (Sarah 10/19): each cancelled website item -> its ERP
    // product (posProductId read from the live product page) -> that
    // product's whole stock story before the order.
    Route::get('/website-orders/cancelled-dig', function (\Illuminate\Http\Request $request) {
        @set_time_limit(600);
        $biz = (int) $request->session()->get('user.business_id');
        $c = app(\App\Http\Controllers\WebsiteOrdersController::class);
        $all = ($c->bridgeGet('/erp/orders/console?limit=300&payment_status=all', 60)['data'] ?? []);
        $rows = [];
        foreach ($all as $o) {
            if (($o['order_status'] ?? '') !== 'cancelled') continue;
            foreach (($o['items'] ?? []) as $it) {
                $rows[] = ['order' => $o['orderNumber'] ?? null, 'ordered' => substr((string) ($o['createdAt'] ?? ''), 0, 19), 'cancelled' => substr((string) ($o['cancelled_at'] ?? ($o['updatedAt'] ?? '')), 0, 19),
                    'reason' => $o['cancel_reason'] ?? null, 'wid' => is_array($it['product_id'] ?? null) ? ($it['product_id']['_id'] ?? null) : ($it['product_id'] ?? null),
                    'pid' => is_array($it['product_id'] ?? null) && !empty($it['product_id']['posProductId']) ? (int) $it['product_id']['posProductId'] : null,
                    'preorder' => is_array($it['product_id'] ?? null) ? !empty($it['product_id']['isPreorder']) : null,
                    'wloc' => is_array($it['product_id'] ?? null) ? ($it['product_id']['location'] ?? null) : null,
                    'wtype' => is_array($it['product_id'] ?? null) ? ($it['product_id']['productType'] ?? null) : null, 'name' => trim(($it['product_artist'] ?? '') . ' - ' . ($it['product_name'] ?? '')), 'price' => $it['price'] ?? null, 'sku' => $it['product_sku'] ?? null];
            }
        }
        $cache = storage_path('app/cancel-dig-pos-v2.json');
        $map = is_file($cache) ? (json_decode((string) file_get_contents($cache), true) ?: []) : [];
        foreach ($rows as &$r) {
            if (!empty($r['pid'])) continue;
            $w = (string) $r['wid'];
            if (!preg_match('/^[a-f0-9]{24}$/', $w)) continue;
            if (!array_key_exists($w, $map)) {
                $ctx = stream_context_create(['http' => ['timeout' => 8, 'header' => "User-Agent: NivessaERP\r\n"]]);
                $h = @file_get_contents('https://nivessa.com/api/v1/product/single/' . $w, false, $ctx);
                $jj = $h ? json_decode($h, true) : null;
                $pd = $jj['data'] ?? ($jj['product'] ?? $jj);
                if (isset($pd[0]) && is_array($pd[0])) $pd = $pd[0];
                $pid = isset($pd['posProductId']) && (int) $pd['posProductId'] > 0 ? (int) $pd['posProductId'] : null;
                $src = $pd['source'] ?? ($h ? 'fetched' : 'fetch failed');
                $map[$w] = ['pid' => $pid, 'src' => $src];
            }
            $r['pid'] = $map[$w]['pid']; $r['src'] = $map[$w]['src'];
        }
        unset($r);
        @file_put_contents($cache, json_encode($map));
        $ids = array_values(array_unique(array_filter(array_column($rows, 'pid'))));
        $sales = \DB::table('transaction_sell_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')->leftJoin('users as u', 'u.id', '=', 't.created_by')
            ->where('t.business_id', $biz)->whereIn('l.product_id', $ids ?: [0])->where('t.type', 'sell')
            ->select('l.product_id', 't.status', 't.transaction_date as d', 'bl.name as store', 'u.first_name as who', 'l.quantity as q')->orderBy('t.transaction_date')->get()->groupBy('product_id');
        $buys = \DB::table('purchase_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')->leftJoin('users as u', 'u.id', '=', 't.created_by')
            ->where('t.business_id', $biz)->whereIn('l.product_id', $ids ?: [0])
            ->select('l.product_id', 't.type', 't.status', 't.transaction_date as d', 'bl.name as store', 'u.first_name as who', 'l.quantity as q')->orderBy('t.transaction_date')->get()->groupBy('product_id');
        $adj = \DB::table('stock_adjustment_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->leftJoin('users as u', 'u.id', '=', 't.created_by')
            ->where('t.business_id', $biz)->whereIn('l.product_id', $ids ?: [0])
            ->select('l.product_id', 't.transaction_date as d', 'u.first_name as who', 'l.quantity as q')->get()->groupBy('product_id');
        $prods = \DB::table('products as p')->leftJoin('categories as c', 'c.id', '=', 'p.category_id')->leftJoin('users as u', 'u.id', '=', 'p.created_by')
            ->whereIn('p.id', $ids ?: [0])->select('p.id', 'p.name', 'p.sku', 'c.name as cat', 'p.created_at', 'u.first_name as creator')->get()->keyBy('id');
        foreach ($rows as &$r) {
            $pid = $r['pid'] ?? null;
            $r['erp'] = $pid && isset($prods[$pid]) ? $prods[$pid] : null;
            $r['sales'] = $pid ? ($sales[$pid] ?? []) : [];
            $r['buys'] = $pid ? ($buys[$pid] ?? []) : [];
            $r['adj'] = $pid ? ($adj[$pid] ?? []) : [];
        }
        unset($r);
        return response()->json(['items' => $rows]);
    });
    // Read-only: activity log + returns for products (what changed their stock).
    Route::post('/products/stock-changes', function (\Illuminate\Http\Request $request) {
        $ids = array_slice(array_filter(array_map('intval', (array) $request->input('ids'))), 0, 300);
        $log = \DB::table('activity_log as a')->leftJoin('users as u', 'u.id', '=', 'a.causer_id')
            ->where('a.subject_type', 'App\\Product')->whereIn('a.subject_id', $ids ?: [0])
            ->select('a.subject_id as pid', 'a.description', 'a.properties', 'a.created_at', 'u.first_name as who')->orderBy('a.created_at')->get();
        $returns = \DB::table('transactions as t')->join('transaction_sell_lines as l', 'l.transaction_id', '=', 't.return_parent_id')
            ->where('t.type', 'sell_return')->whereIn('l.product_id', $ids ?: [0])
            ->select('l.product_id as pid', 't.transaction_date as d', 'l.quantity_returned as q')->get();
        $deletedSales = \DB::table('transaction_sell_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->whereIn('l.product_id', $ids ?: [0])->where('t.type', 'sell')->where('t.status', '!=', 'final')
            ->select('l.product_id as pid', 't.status', 't.transaction_date as d')->get();
        return response()->json(compact('log', 'returns', 'deletedSales'));
    });
    // Read-only (Sarah 10/19, website safety rule sizing): in-stock listings
    // split by whether they arrived or were shelf-counted in the last N days.
    Route::get('/products/stock-age', function (\Illuminate\Http\Request $request) {
        @set_time_limit(300);
        $biz = (int) $request->session()->get('user.business_id');
        $days = max(1, (int) $request->query('days', 90));
        $cut = now()->subDays($days)->toDateTimeString();
        $counted = [];
        foreach ((app(\App\Services\ReorderService::class)->loadState($biz)['counts'] ?? []) as $k => $c) {
            if (($c['at'] ?? '') >= $cut) $counted[(int) explode(':', $k)[1]] = true;
        }
        $lastIn = \DB::table('purchase_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->where('t.business_id', $biz)->groupBy('l.product_id')->select('l.product_id', \DB::raw('MAX(t.transaction_date) as d'))->pluck('d', 'product_id')->all();
        $out = [];
        foreach (\DB::table('products as p')->join('variation_location_details as v', 'v.product_id', '=', 'p.id')->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.business_id', $biz)->where('p.is_inactive', 0)->where('v.qty_available', '>', 0)
            ->leftJoin('business_locations as bl', 'bl.id', '=', 'v.location_id')
            ->groupBy('p.id', 'c.name', 'bl.name')->select('p.id', 'c.name as cat', 'bl.name as loc', \DB::raw('SUM(v.qty_available) as q'))->cursor() as $r) {
            $fresh = isset($counted[(int) $r->id]) || (($lastIn[$r->id] ?? '') >= $cut);
            $g = preg_match('/vinyl|\\bcds?\\b|cassette|7"|45/i', (string) $r->cat) ? ((stripos((string) $r->cat, 'used') !== false) ? 'used music' : 'new music') : 'other';
            $k = (stripos((string) $r->loc, 'warehouse') !== false ? 'warehouse' : 'stores') . ' | ' . $g . ' | ' . ($fresh ? 'recent' : 'older');
            $out[$k]['listings'] = ($out[$k]['listings'] ?? 0) + 1;
            $out[$k]['copies'] = ($out[$k]['copies'] ?? 0) + (float) $r->q;
        }
        ksort($out);
        return response()->json(['days' => $days, 'groups' => $out]);
    });
    // Website stock rule (Sarah + Jon 10/20): store copies only sell online
    // when counted or bought since the cutoff. GET = when purchase tracking
    // started (purchases per month) + what the rule hides. ?apply=1 pushes the
    // hidden products to the website so they come off now; ?from=YYYY-MM-DD
    // moves the cutoff.
    Route::get('/products/website-stock-rule', function (\Illuminate\Http\Request $request) {
        @set_time_limit(600);
        $biz = (int) $request->session()->get('user.business_id');
        if (!auth()->user() || !auth()->user()->can('product.update')) abort(403);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $request->query('from'))) {
            app(\App\Services\ReorderService::class)->saveWebsiteTrustedFrom($biz, $request->query('from') . ' 00:00:00');
        }
        $from = \App\Services\WebsiteStockRule::from($biz);
        if ($request->query('sample')) {
            $p = \App\Product::where('business_id', $biz)->where('id', (int) $request->query('sample'))
                ->with(['product_variations.variations.variation_location_details', 'category', 'product_locations'])->get();
            return \Modules\Connector\Transformers\ProductResource::collection($p);
        }
        try {
        $months = \DB::table('purchase_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->where('t.business_id', $biz)->groupBy('m', 't.type')
            ->select(\DB::raw("DATE_FORMAT(t.transaction_date, '%Y-%m') as m"), 't.type', \DB::raw('COUNT(DISTINCT t.id) as purchases'), \DB::raw('COUNT(*) as line_count'), \DB::raw('SUM(l.quantity) as units'))
            ->orderBy('m')->get();
        $locations = \DB::table('business_locations')->where('business_id', $biz)->pluck('name', 'id');
        $boughtSince = \DB::table('purchase_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->where('t.business_id', $biz)->where('t.type', 'purchase')->where('t.transaction_date', '>=', $from)->distinct()->pluck('l.product_id')->flip()->all();
        $counts = app(\App\Services\ReorderService::class)->loadState($biz)['counts'] ?? [];
        $groups = [];
        $hiddenIds = [];
        foreach (\DB::table('products as p')->join('variation_location_details as v', 'v.product_id', '=', 'p.id')->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->join('business_locations as bl', 'bl.id', '=', 'v.location_id')
            ->where('p.business_id', $biz)->where('p.is_inactive', 0)->where('v.qty_available', '>', 0)->where('bl.name', 'not like', '%warehouse%')
            ->groupBy('p.id', 'v.location_id', 'c.name', 'bl.name')->select('p.id', 'v.location_id', 'c.name as cat', 'bl.name as loc', \DB::raw('SUM(v.qty_available) as q'))->cursor() as $r) {
            if (preg_match('/comic|magazine/i', (string) $r->cat)) continue;
            $c = $counts[$r->location_id . ':' . $r->id] ?? null;
            $why = ($c && ($c['at'] ?? '') >= $from) ? 'counted' : (isset($boughtSince[$r->id]) ? 'bought since cutoff' : 'hidden');
            $g = stripos((string) $r->cat, 'used') !== false ? 'used' : 'new/other';
            $k = $r->loc . ' | ' . $g . ' | ' . $why;
            $groups[$k]['listings'] = ($groups[$k]['listings'] ?? 0) + 1;
            $groups[$k]['copies'] = ($groups[$k]['copies'] ?? 0) + (float) $r->q;
            if ($why === 'hidden') $hiddenIds[(int) $r->id] = true;
        }
        ksort($groups);
        $pushed = 0;
        if ($request->query('apply')) {
            // One push: the website refreshes the ids one by one, so the
            // ERP connector isn't hit by many parallel loops during store hours.
            (new \App\Services\NivessaStockNotifier())->push(array_keys($hiddenIds));
            $pushed = count($hiddenIds);
        }
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage(), 'line' => $e->getLine()], 500);
        }
        return response()->json(['cutoff' => $from, 'hidden_products' => count($hiddenIds), 'pushed_to_website' => $pushed, 'sample_hidden' => array_slice(array_keys($hiddenIds), 0, 5), 'store_stock' => $groups, 'locations' => $locations, 'purchases_by_month' => $months]);
    });
    // Read-only (Sarah 10/20): would the website stock rule have stopped the
    // recent web order problems (cancelled lines, Can't Find), and how many
    // good store sales would it have blocked? Judged as of each order's date.
    Route::get('/products/website-stock-rule/check', function (\Illuminate\Http\Request $request) {
        @set_time_limit(300);
        $biz = (int) $request->session()->get('user.business_id');
        $from = \App\Services\WebsiteStockRule::from($biz);
        $counts = app(\App\Services\ReorderService::class)->loadState($biz)['counts'] ?? [];
        $orders = app(\App\Http\Controllers\WebsiteOrdersController::class)->recentPaidOrders();
        $ids = [];
        foreach ($orders as $o) foreach (($o['items'] ?? []) as $it) { $pid = (int) ($it['product_id']['posProductId'] ?? 0); if ($pid) $ids[$pid] = true; }
        $ids = array_keys($ids);
        $stocked = [];
        foreach (\DB::table('variation_location_details as v')->join('business_locations as bl', 'bl.id', '=', 'v.location_id')->whereIn('v.product_id', $ids ?: [0])
            ->select('v.product_id', 'v.location_id', 'bl.name')->get() as $r) {
            $stocked[(int) $r->product_id][(int) $r->location_id] = (string) $r->name;
        }
        $buys = [];
        foreach (\DB::table('purchase_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->whereIn('l.product_id', $ids ?: [0])
            ->where('t.type', 'purchase')->where('t.transaction_date', '>=', $from)->select('l.product_id', 't.transaction_date')->get() as $r) {
            $buys[(int) $r->product_id][] = (string) $r->transaction_date;
        }
        $out = ['orders_checked' => count($orders), 'oldest_order' => null, 'problems' => [], 'good_store_sales' => ['kept' => 0, 'would_block' => 0], 'problem_items' => []];
        // Stock from before tracking (opening stock or a buy before the cutoff):
        // a later buy of the same album doesn't vouch for those older copies.
        $preStock = \DB::table('purchase_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->whereIn('l.product_id', $ids ?: [0])
            ->where(function ($q) use ($from) { $q->where('t.type', 'opening_stock')->orWhere('t.transaction_date', '<', $from); })
            ->distinct()->pluck('l.product_id')->flip()->all();
        $cats = \DB::table('products as p')->leftJoin('categories as c', 'c.id', '=', 'p.category_id')->whereIn('p.id', $ids ?: [0])->pluck('c.name', 'p.id')->all();
        $out['by_history'] = [];
        $out['orders_by_month'] = [];

        foreach ($orders as $o) {
            $at = date('Y-m-d H:i:s', strtotime($o['createdAt'] ?? 'now'));
            if (!$out['oldest_order'] || $at < $out['oldest_order']) $out['oldest_order'] = $at;
            $cantFind = [];
            foreach (($o['pick_progress']['lines'] ?? []) as $pl) if (($pl['status'] ?? '') === "Can't Find") $cantFind[strtolower(trim((string) ($pl['name'] ?? '')))] = true;
            $orderCancelled = ($o['order_status'] ?? '') === 'cancelled';
            $orderHasProblem = $orderCancelled;
            foreach (($o['items'] ?? []) as $it) {
                if (!empty($it['is_gift_card'])) continue;
                $pid = (int) ($it['product_id']['posProductId'] ?? 0);
                $name = trim((string) ($it['product_id']['name'] ?? ($it['product_name'] ?? '')));
                $problem = !empty($it['cancelled']) || $orderCancelled ? 'cancelled' : (isset($cantFind[strtolower($name)]) ? "can't find" : null);
                $locs = $pid ? ($stocked[$pid] ?? []) : [];
                $storeLocs = array_filter($locs, function ($n) { return stripos($n, 'warehouse') === false; });
                if (!$pid || !$locs) $src = 'discogs/other';
                elseif (!$storeLocs) $src = 'warehouse';
                else $src = 'store';
                $verdict = null;
                if ($src === 'store') {
                    if (preg_match('/comic|magazine/i', (string) ($cats[$pid] ?? ''))) $verdict = 'kept (comic/magazine)';
                    else {
                        $ok = false;
                        foreach ($storeLocs as $lid => $n) { $c = $counts[$lid . ':' . $pid]['at'] ?? ''; if ($c >= $from && $c <= $at) $ok = true; }
                        foreach ($buys[$pid] ?? [] as $d) if ($d <= $at) $ok = true;
                        $verdict = $ok ? 'kept' : 'would hide';
                    }
                }
                if ($problem) $orderHasProblem = true;
                if ($src === 'store') {
                    $bought = false;
                    foreach ($buys[$pid] ?? [] as $d) if ($d <= $at) $bought = true;
                    $h = !$bought ? 'old only' : (isset($preStock[$pid]) ? 'old + bought since' : 'bought since only');
                    $h .= stripos((string) ($cats[$pid] ?? ''), 'used') !== false ? ' | used' : ' | new';
                    $out['by_history'][$h][$problem ? 'problems' : 'fine'] = ($out['by_history'][$h][$problem ? 'problems' : 'fine'] ?? 0) + 1;
                }
                if ($problem) {
                    $k = $problem . ' | ' . $src . ($verdict ? ' | ' . $verdict : '');
                    $out['problems'][$k] = ($out['problems'][$k] ?? 0) + 1;
                    $out['problem_items'][] = ['order' => $o['orderId'] ?? ($o['_id'] ?? ''), 'date' => substr($at, 0, 10), 'item' => $name, 'cat' => $cats[$pid] ?? null, 'problem' => $problem, 'source' => $src, 'rule' => $verdict, 'reason' => $o['cancel_reason'] ?? null];
                } elseif ($src === 'store') {
                    $out['good_store_sales'][$verdict === 'would hide' ? 'would_block' : 'kept']++;
                }
            }
            $m = substr($at, 0, 7);
            $out['orders_by_month'][$m]['orders'] = ($out['orders_by_month'][$m]['orders'] ?? 0) + 1;
            if ($orderHasProblem) $out['orders_by_month'][$m]['with_cancel_or_cant_find'] = ($out['orders_by_month'][$m]['with_cancel_or_cant_find'] ?? 0) + 1;
        }
        foreach ($out['by_history'] as &$h) { $t = ($h['problems'] ?? 0) + ($h['fine'] ?? 0); $h['problem_rate'] = $t ? round(100 * ($h['problems'] ?? 0) / $t) . '%' : null; }
        unset($h);
        ksort($out['by_history']);
        ksort($out['orders_by_month']);
        ksort($out['problems']);
        return response()->json($out);
    });
    // Read-only: website sales last N days split by used/sealed and by how
    // old the copy was when it sold (what a website age rule would block).
    Route::get('/products/web-sales-age', function (\Illuminate\Http\Request $request) {
        $biz = (int) $request->session()->get('user.business_id');
        $since = now()->subDays((int) $request->query('days', 90))->toDateTimeString();
        $webUser = (int) \DB::table('users')->where('business_id', $biz)->whereRaw("LOWER(first_name)='jonathan' AND LOWER(last_name)='hedvat'")->value('id');
        $rows = \DB::table('transaction_sell_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->leftJoin('products as p', 'p.id', '=', 'l.product_id')->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('t.business_id', $biz)->where('t.type', 'sell')->where('t.status', 'final')->where('t.created_by', $webUser)->where('t.transaction_date', '>=', $since)
            ->whereNotNull('l.product_id')
            ->select('l.product_id', 't.transaction_date as d', 'c.name as cat', 'l.unit_price_inc_tax as price', 'l.quantity as q')->get();
        $ids = $rows->pluck('product_id')->unique()->all();
        $buys = \DB::table('purchase_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->whereIn('l.product_id', $ids ?: [0])
            ->select('l.product_id', 't.transaction_date as d')->get()->groupBy('product_id');
        $out = [];
        foreach ($rows as $r) {
            $prior = collect($buys[$r->product_id] ?? [])->filter(function ($b) use ($r) { return $b->d < $r->d; })->max('d');
            $old = !$prior || strtotime($r->d) - strtotime($prior) > 90 * 86400;
            $g = stripos((string) $r->cat, 'used') !== false ? 'used' : (stripos((string) $r->cat, 'sealed') !== false ? 'sealed' : 'other');
            $k = $g . ' | ' . ($old ? 'copy older than 3 months' : 'copy newer');
            $out[$k]['items'] = ($out[$k]['items'] ?? 0) + (float) $r->q;
            $out[$k]['dollars'] = round(($out[$k]['dollars'] ?? 0) + $r->price * $r->q, 2);
        }
        ksort($out);
        return response()->json($out);
    });
    // Read-only: manual (no product) POS lines whose typed name contains a word.
    Route::get('/products/manual-sales', function (\Illuminate\Http\Request $request) {
        $biz = (int) $request->session()->get('user.business_id');
        $q = mb_strtolower(trim((string) $request->query('q')));
        $rows = \DB::table('transaction_sell_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')->leftJoin('users as u', 'u.id', '=', 't.created_by')
            ->where('t.business_id', $biz)->where('t.type', 'sell')->where(function ($w) { $w->whereNull('l.product_id')->orWhere('l.product_id', 0); })
            ->whereRaw('LOWER(l.product_name) LIKE ?', ['%' . $q . '%'])
            ->where('t.transaction_date', '>=', $request->query('since', '2026-09-01'))
            ->select('l.product_name', 't.transaction_date', 'bl.name as store', \DB::raw("CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,'')) as who"), 'l.unit_price_inc_tax')
            ->orderBy('t.transaction_date')->limit(50)->get();
        $count = \DB::table('transaction_sell_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->where('t.business_id', $biz)->where('t.type', 'sell')->where('t.status', 'final')->where(function ($w) { $w->whereNull('l.product_id')->orWhere('l.product_id', 0); })
            ->where('t.transaction_date', '>=', $request->query('since', '2026-09-01'))->count();
        return response()->json(['rows' => $rows, 'all_manual_lines_since' => $count]);
    });
    Route::get('/products/sales-of', function (\Illuminate\Http\Request $request) {
        $biz = (int) $request->session()->get('user.business_id');
        $ids = array_filter(array_map('intval', explode(',', (string) $request->query('ids'))));
        $rows = \DB::table('transaction_sell_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')->leftJoin('users as u', 'u.id', '=', 't.created_by')
            ->where('t.business_id', $biz)->whereIn('l.product_id', $ids ?: [0])->where('t.type', 'sell')
            ->where('t.transaction_date', '>=', $request->query('since', '2026-09-01'))
            ->select('l.product_id', 't.id', 't.transaction_date', 't.created_at', 't.status', 't.import_source', 'bl.name as store', \DB::raw("CONCAT(COALESCE(u.first_name,''),' ',COALESCE(u.last_name,'')) as who"), 'l.quantity')
            ->orderBy('t.transaction_date')->get();
        $stock = \DB::table('products')->whereIn('id', $ids ?: [0])->select('id', 'name', 'created_at')->get()->keyBy('id');
        return response()->json(['sales' => $rows, 'products' => $stock]);
    });
    Route::match(['get', 'post'], '/products/fix-barcodes/restock', 'BarcodeFixController@restock');
    Route::post('/products/fix-barcodes/{id}/save', 'BarcodeFixController@save');
    Route::post('/products/fix-barcodes/{id}/merge', 'BarcodeFixController@merge');
    Route::post('/products/fix-barcodes/{id}/skip', 'BarcodeFixController@skip');
    Route::post('/products/fix-barcodes/{id}/set-stock', 'BarcodeFixController@setStock');
    Route::get('/stock-lookup/data', 'StockLookupController@data');
    Route::get('/reports/supplier-price-pulls', function () {
        $u = auth()->user();
        if (!$u || strtolower(trim((string) $u->first_name)) !== 'jonathan' || strtolower(trim((string) $u->last_name)) !== 'hedvat') { abort(403, 'Owner-only.'); }
        $token = \App\Http\Controllers\SupplierHarvestController::tokenFor((int) request()->session()->get('user.business_id'));
        $priceChanges = app(\App\Services\InventoryCheckService::class)->loadSupplierPriceChanges((int) request()->session()->get('user.business_id'));
        $sinceBaseline = app(\App\Services\InventoryCheckService::class)->supplierChangesSinceBaseline((int) request()->session()->get('user.business_id'));
        return view('report.supplier_pulls', compact('token', 'priceChanges', 'sinceBaseline'));
    });
    Route::get('/reports/alliance-price-pull', function () {
        $u = auth()->user();
        if (!$u || strtolower(trim((string) $u->first_name)) !== 'jonathan' || strtolower(trim((string) $u->last_name)) !== 'hedvat') { abort(403, 'Owner-only.'); }
        $token = \App\Http\Controllers\SupplierHarvestController::tokenFor((int) request()->session()->get('user.business_id'));
        return view('report.alliance_pull', compact('token'));
    });
    Route::get('/price-new-buys/data', 'PriceBuysController@data');
    Route::post('/price-new-buys/{id}/save', 'PriceBuysController@save');
    Route::post('/price-new-buys/{id}/missing', 'PriceBuysController@missing');
    Route::post('/products/legacy-cleanup/scan', 'LegacyListingController@scan');
    Route::post('/products/legacy-cleanup/apply', 'LegacyListingController@apply');
    Route::post('/products/legacy-cleanup/bfc-scan', 'LegacyListingController@bfcScan');
    Route::post('/products/legacy-cleanup/bfc-apply', 'LegacyListingController@bfcApply');
    Route::post('/products/merge/preview', 'ProductMergeController@preview')->name('products.merge.preview');
    Route::post('/products/merge/scan', 'ProductMergeController@scan')->name('products.merge.scan');
    Route::get('/products/merge/name-duplicates', 'ProductMergeController@nameDupScan')->name('products.merge.name-duplicates');
    Route::get('/products/merge/scan-export', 'ProductMergeController@scanExport')->name('products.merge.scan-export');
    Route::post('/products/merge/bulk', 'ProductMergeController@bulk')->name('products.merge.bulk');
    Route::post('/products/merge/selected', 'ProductMergeController@mergeSelected')->name('products.merge.selected');
    Route::post('/products/merge', 'ProductMergeController@merge')->name('products.merge');

    // Owner-only "ARTIST - TITLE" name cleanup. Before the products resource.
    Route::get('/products/name-cleanup', 'ProductNameController@index')->name('products.name.index');
    Route::post('/products/name-cleanup/scan', 'ProductNameController@scan')->name('products.name.scan');
    Route::post('/products/name-cleanup/apply', 'ProductNameController@apply')->name('products.name.apply');
    Route::post('/products/name-cleanup/quote-scan', 'ProductNameController@quoteScan')->name('products.quote.scan');
    Route::post('/products/name-cleanup/quote-apply', 'ProductNameController@quoteApply')->name('products.quote.apply');
    Route::post('/products/name-cleanup/discogs-scan', 'ProductNameController@discogsScan')->name('products.name.discogs.scan');
    Route::post('/products/name-cleanup/discogs-rebuild', 'ProductNameController@discogsRebuild')->name('products.name.discogs.rebuild');
    // Owner-only: backfill blank/"N/A" artist on music formats from the name.
    Route::post('/products/name-cleanup/artist-scan', 'ProductNameController@artistScan')->name('products.artist.scan');
    Route::post('/products/name-cleanup/artist-apply', 'ProductNameController@artistApply')->name('products.artist.apply');
    // Owner-only: write explicit hand-entered artists for flagged products.
    Route::post('/products/name-cleanup/artist-manual-apply', 'ProductNameController@artistManualApply')->name('products.artist.manual');
    // Owner-only: fill the artist COLUMN from Discogs (blank-artist products with
    // a release id), sealed vinyl first.
    Route::post('/products/name-cleanup/discogs-artist-scan', 'ProductNameController@discogsArtistScan')->name('products.artist.discogs.scan');
    Route::post('/products/name-cleanup/discogs-artist-fill', 'ProductNameController@discogsArtistFill')->name('products.artist.discogs');
    // Owner-only: fill the genre COLUMN from Discogs (blank-genre products with
    // a release id), sealed vinyl first. Same shape as the artist fill above.
    Route::post('/products/name-cleanup/discogs-genre-scan', 'ProductNameController@discogsGenreScan')->name('products.genre.discogs.scan');
    Route::post('/products/name-cleanup/discogs-genre-fill', 'ProductNameController@discogsGenreFill')->name('products.genre.discogs');
    Route::match(['get', 'post'], '/products/name-cleanup/artist-genre-fill', 'ProductNameController@artistGenreFill');
    Route::post('/products/name-cleanup/poster-genre-scan', 'ProductNameController@posterGenreScan')->name('products.genre.poster.scan');
    Route::post('/products/name-cleanup/poster-genre-apply', 'ProductNameController@posterGenreApply')->name('products.genre.poster.apply');
    Route::post('/products/name-cleanup/standard-scan', 'ProductNameController@standardScan')->name('products.name.standard.scan');
    Route::post('/products/name-cleanup/discogs-link-scan', 'ProductNameController@discogsLinkScan');
    Route::get('/products/name-cleanup/format-stats', 'ProductNameController@nameFormatStats');
    Route::post('/products/name-cleanup/discogs-link-run', 'ProductNameController@discogsLinkRun');
    Route::post('/products/name-cleanup/standard-apply', 'ProductNameController@standardApply')->name('products.name.standard.apply');
    // Owner-only, read-only: tally which Discogs genres/styles don't match any
    // existing sub-category, so Sarah can see what's missing from her taxonomy.
    Route::post('/products/name-cleanup/discogs-genre-unmatched', 'ProductNameController@discogsGenreUnmatchedScan')->name('products.genre.discogs.unmatched');

    // Owner-only one-click fix: assign blank-genre audio gear (players,
    // boomboxes, turntables) to an "Audio Gear" category. Before the resource.
    Route::get('/products/fix-audio-gear', 'AudioGearFixController@apply')->name('products.fix-audio-gear');

    // Genre Fix (Sarah 10/21): catalog-wide wrong/missing genre fixes, undoable.
    Route::get('/products/genre-fix', 'GenreFixController@index');
    Route::get('/products/format-check', 'FormatCheckController@index');
    Route::post('/products/format-check/apply', 'FormatCheckController@apply');
    Route::post('/products/genre-fix/apply', 'GenreFixController@apply');
    Route::post('/products/genre-fix/set-artist', 'GenreFixController@setArtist');
    Route::post('/products/genre-fix/save', 'GenreFixController@saveRecords');
    Route::get('/products/sealed-barcodes', 'SealedBarcodeController@index');
    Route::post('/products/sealed-barcodes/apply', 'SealedBarcodeController@apply');
    Route::post('/products/sealed-barcodes/scan', 'SealedBarcodeController@scanNow');
    Route::resource('products', 'ProductController');

    Route::post('/import-purchase-products', 'PurchaseController@importPurchaseProducts');
    Route::post('/purchases/update-status', 'PurchaseController@updateStatus');
    Route::get('/purchases/get_products', 'PurchaseController@getProducts');
    Route::get('/purchases/get_suppliers', 'PurchaseController@getSuppliers');
    Route::post('/purchases/get_purchase_entry_row', 'PurchaseController@getPurchaseEntryRow');
    Route::post('/purchases/check_ref_number', 'PurchaseController@checkRefNumber');
    Route::post('/purchases/duplicate-check', 'PurchaseController@duplicateCheck');
    // Jon 2026-10-23: Beta is the default buy form; the old one is "Original".
    Route::get('/buy-from-customer', 'BuyFromCustomerController@createBeta')->name('buy-from-customer.create');
    Route::get('/buy-from-customer/calculate', 'BuyFromCustomerController@createBeta');
    Route::get('/buy-from-customer/original', 'BuyFromCustomerController@createOriginal')->name('buy-from-customer.original');
    Route::post('/buy-from-customer/calculate', 'BuyFromCustomerController@calculate')->name('buy-from-customer.calculate');
    // Beta buy form: pays more on fast sellers, less on overstocked bulk / huge lots.
    // Old Beta links / bookmarks land on the default page (now Beta).
    Route::get('/buy-from-customer/beta', 'BuyFromCustomerController@betaMoved')->name('buy-from-customer.beta');
    Route::get('/buy-from-customer/beta/calculate', 'BuyFromCustomerController@betaMoved');
    Route::post('/buy-from-customer/beta/calculate', 'BuyFromCustomerController@calculateBeta')->name('buy-from-customer.beta.calculate');
    Route::get('/buy-from-customer/beta/demand', 'BuyFromCustomerController@betaDemand')->name('buy-from-customer.beta.demand');
    Route::get('/buy-from-customer/scan-lookup', 'BuyFromCustomerController@scanLookup')->name('buy-from-customer.scan-lookup');
    Route::get('/buy-from-customer/seller-lookup', 'BuyFromCustomerController@sellerLookup')->name('buy-from-customer.seller-lookup');
    Route::get('/buy-from-customer/discogs-median', 'BuyFromCustomerController@discogsMedian')->name('buy-from-customer.discogs-median');
    Route::get('/buy-from-customer/signed-ebay-value', 'BuyFromCustomerController@signedEbayValue')->name('buy-from-customer.signed-ebay-value');
    Route::post('/buy-from-customer/autosave', 'BuyFromCustomerController@autosave')->name('buy-from-customer.autosave');
    Route::post('/buy-from-customer/dropoff-text', 'BuyFromCustomerController@dropoffText')->name('buy-from-customer.dropoff-text');
    Route::post('/buy-from-customer', 'BuyFromCustomerController@store')->name('buy-from-customer.store');
    Route::post('/buy-from-customer/accept', 'BuyFromCustomerController@accept')->name('buy-from-customer.accept');
    Route::post('/buy-from-customer/reject', 'BuyFromCustomerController@reject')->name('buy-from-customer.reject');
    Route::post('/buy-from-customer/request-approval', 'BuyApprovalController@requestApproval')->name('buy-from-customer.request-approval');
    Route::get('/buy-from-customer/approval-status/{rid}', 'BuyApprovalController@status')->name('buy-from-customer.approval-status');
    Route::get('/buy-from-customer/history', 'BuyFromCustomerController@history')->name('buy-from-customer.history');
    Route::get('/buy-from-customer/results', 'BuyFromCustomerController@results')->name('buy-from-customer.results');
    Route::get('/buy-from-customer/storage-locations', 'BuyFromCustomerController@storageLocations')->name('buy-from-customer.storage-locations');
    Route::get('/buy-from-customer/{id}/edit', 'BuyFromCustomerController@edit')->name('buy-from-customer.edit');
    Route::get('/buy-from-customer/{id}/intake-sheet', 'BuyFromCustomerController@intakeSheet')->name('buy-from-customer.intake-sheet');
    Route::post('/buy-from-customer/{id}/storage-location', 'BuyFromCustomerController@updateStorageLocation')->name('buy-from-customer.storage-location.update');
    Route::post('/buy-from-customer/{id}/processing-status', 'BuyFromCustomerController@updateProcessingStatus')->name('buy-from-customer.processing-status.update');
    Route::post('/buy-from-customer/{id}/send-receipt', 'BuyFromCustomerController@sendSellerReceipt')->name('buy-from-customer.send-receipt');
    Route::post('/buy-from-customer/{id}/delete','BuyFromCustomerController@destroy')->name('buy-from-customer.destroy');
    Route::resource('purchases', 'PurchaseController')->except(['show']);

    Route::get('/toggle-subscription/{id}', 'SellPosController@toggleRecurringInvoices');
    Route::post('/sells/pos/get-types-of-service-details', 'SellPosController@getTypesOfServiceDetails');
    Route::get('/sells/subscriptions', 'SellPosController@listSubscriptions');
    Route::get('/sells/duplicate/{id}', 'SellController@duplicateSell');
    Route::get('/sells/drafts', 'SellController@getDrafts');
    Route::get('/sells/convert-to-draft/{id}', 'SellPosController@convertToInvoice');
    Route::get('/sells/convert-to-proforma/{id}', 'SellPosController@convertToProforma');
    Route::get('/sells/quotations', 'SellController@getQuotations');
    Route::get('/sells/draft-dt', 'SellController@getDraftDatables');
    Route::resource('sells', 'SellController')->except(['show']);

    // Itemized sales report (Sabina/accountant view) — one row per product
    // sold, with cost + margin per line. Same filters as /sells.
    Route::get('/sales-itemized', 'SellController@itemized')->name('sales.itemized');

    Route::get('/import-sales', 'ImportSalesController@index');
    Route::post('/import-sales/preview', 'ImportSalesController@preview');
    Route::post('/import-sales', 'ImportSalesController@import');
    Route::post('/revert-sale-import/{batch}', 'ImportSalesController@revertSaleImport');

    Route::post('/sells/pos/log-empty-search', 'PosSearchRequestController@logEmptySearch')->name('pos.log-empty-search');

    Route::get('/sells/pos/get_product_row/{variation_id}/{location_id}', 'SellPosController@getProductRow');
    Route::post('/sells/pos/get_manual_product_row', [SellPosController::class, 'getManualProductRow']);
    Route::post('/sells/pos/get_manual_product_rows', [SellPosController::class, 'getManualProductRows']);
    Route::post('/sells/pos/basement-event/check', 'BasementEventController@check');
    Route::post('/sells/pos/basement-event/photo', 'BasementEventController@photo');
    Route::post('/sells/pos/get_plastic_bag_row', [SellPosController::class, 'getPlasticBagRow']);
    Route::get('/sells/pos/get-customer-account-info', [SellPosController::class, 'getCustomerAccountInfo']);
    Route::get('/sells/pos/customer-credit-history/{contact_id}', 'StoreCreditLogController@contactHistory');
    Route::get('/sells/pos/lookup-gift-card', [SellPosController::class, 'lookupGiftCard']);
    Route::get('/sells/pos/get-customer-preorders/{contact_id}', 'PreorderController@getCustomerPreorders');
    Route::post('/sells/pos/get_payment_row', 'SellPosController@getPaymentRow');
    Route::post('/sells/pos/send-to-clover/{id}', 'SellPosController@sendToClover');
    Route::get('/sells/pos/clover-status/{payment_id}', 'SellPosController@getCloverPaymentStatus');
    Route::post('/sells/pos/get-reward-details', 'SellPosController@getRewardDetails');
    Route::get('/sells/pos/get-recent-transactions', 'SellPosController@getRecentTransactions');
    Route::get('/sells/pos/get-product-suggestion', 'SellPosController@getProductSuggestion');
    Route::get('/sells/pos/get-featured-products/{location_id}', 'SellPosController@getFeaturedProducts');
    Route::get('/sells/pos/get-recommendations', 'SellPosController@getPosRecommendations');
    Route::get('/sells/pos/get-related-artists', 'SellPosController@getPosRelatedArtists');
    Route::get('/settings/manual-item-price-rules', 'ManualItemPriceRuleController@index')->name('manual-item-price-rules.index');
    Route::post('/settings/manual-item-price-rules', 'ManualItemPriceRuleController@store')->name('manual-item-price-rules.store');
    Route::put('/settings/manual-item-price-rules/{id}', 'ManualItemPriceRuleController@update')->name('manual-item-price-rules.update');
    Route::delete('/settings/manual-item-price-rules/{id}', 'ManualItemPriceRuleController@destroy')->name('manual-item-price-rules.destroy');
    Route::get('/settings/product-entry-rules', 'ProductEntryRuleController@index')->name('product-entry-rules.index');
    Route::post('/settings/product-entry-rules', 'ProductEntryRuleController@store')->name('product-entry-rules.store');
    Route::put('/settings/product-entry-rules/{id}', 'ProductEntryRuleController@update')->name('product-entry-rules.update');
    Route::delete('/settings/product-entry-rules/{id}', 'ProductEntryRuleController@destroy')->name('product-entry-rules.destroy');
    Route::get('/settings/product-entry-rules/resolve', 'ProductEntryRuleController@resolve')->name('product-entry-rules.resolve');
    Route::get('/reset-mapping', 'SellController@resetMapping');

    // POS duty (cashier / shipping / inventory) — must be outside pos.duty
    // middleware so staff can reach the picker itself.
    Route::get('/pos/select-duty', 'SellPosController@selectPosDuty')->name('pos.selectDuty');
    Route::post('/pos/duty', 'SellPosController@savePosDuty')->name('pos.setDuty');
    Route::get('/pos/manager-register', 'SellPosController@managerNeedsRegister')->name('pos.managerNeedsRegister');

    // Export routes must be defined BEFORE resource route to avoid conflicts
    Route::middleware(['pos.duty'])->group(function () {
        Route::get('/pos/export-csv', 'SellPosController@exportPosSalesCsv')->name('pos.exportCsv');
        Route::get('/pos/export-excel', 'SellPosController@exportPosSalesExcel')->name('pos.exportExcel');
        Route::get('/pos/export-manual-products', 'SellPosController@exportManualProducts')->name('pos.exportManualProducts');

        Route::get('/pos/recent-feed', 'SellPosController@recentSalesFeed')->name('pos.recentFeed');
        Route::get('/pos/recent-feed/export', 'SellPosController@recentSalesFeedExport')->name('pos.recentFeedExport');
        Route::get('/pos/clover-live-check', 'SellPosController@cloverLiveCheck')->name('pos.cloverLiveCheck');
        Route::post('/pos/clover-sync-now', 'SellPosController@cloverSyncNow')->name('pos.cloverSyncNow');
        Route::post('/pos/clover-manual-match', 'SellPosController@cloverManualMatch')->name('pos.cloverManualMatch');
        Route::post('/pos/clover-manual-unmatch', 'SellPosController@cloverManualUnmatch')->name('pos.cloverManualUnmatch');
        Route::post('/pos/clover-mark-reconciled', 'SellPosController@cloverMarkReconciled')->name('pos.cloverMarkReconciled');
        Route::post('/pos/ring-from-clover', 'SellPosController@createRingFromOrphan')->name('pos.ringFromClover');
        Route::get('/pos/mismatch-pending', 'SellPosController@mismatchPending')->name('pos.mismatchPending');
        Route::post('/pos/mismatch-explain', 'SellPosController@mismatchExplain')->name('pos.mismatchExplain');
        Route::post('/pos/override-payment-method', 'SellPosController@overridePaymentMethod')->name('pos.overridePaymentMethod');
        Route::post('/pos/sale-backdate', 'SellPosController@backdateSale')->name('pos.backdateSale');
        Route::post('/pos/sale-store-credit-split', 'SellPosController@splitStoreCredit')->name('pos.splitStoreCredit');
        Route::post('/pos/sale-void-duplicate', 'SellPosController@voidDuplicateSale')->name('pos.voidDuplicateSale');
        Route::post('/pos/sale-move-location', 'SellPosController@moveSaleLocation')->name('pos.moveSaleLocation');
        Route::post('/pos/{transaction_id}/email-receipt', 'SellPosController@emailReceipt')->name('pos.emailReceipt');
        Route::post('/pos/{transaction_id}/text-receipt', 'SellPosController@textReceipt')->name('pos.textReceipt');

        Route::resource('pos', 'SellPosController');
    });

    Route::get('/sells/pos/recent-rings', 'SellPosController@recentRings')->name('pos.recentRings');

    // Luis's nag: Clover swipes in the last 5 min with no matching ERP
    // ring at the same store. Powers the sticky orphan panel on /pos.
    Route::get('/sells/pos/clover-orphans-recent', 'SellPosController@cloverOrphansRecent')->name('pos.cloverOrphansRecent');

    // Consignment inventory: take in records on consignment, sell through
    // POS, track the artist's % split owed. Payable ledger is a JSON
    // sidecar in storage/ — no migration (cloverManualMatch pattern).
    Route::get('/consignment', 'ConsignmentController@index')->name('consignment.index');
    Route::post('/consignment', 'ConsignmentController@store')->name('consignment.store');
    Route::post('/consignment/mark-paid', 'ConsignmentController@markPaid')->name('consignment.markPaid');
    Route::get('/consignment/suppliers', 'ConsignorPortalController@admin')->name('consignment.suppliers');
    Route::post('/consignment/suppliers', 'ConsignorPortalController@adminSave');
    Route::post('/consignment/suppliers/payout', 'ConsignorPortalController@adminPayout');

    // Events / Listening Parties — ERP is the source of truth; data lives in
    // a JSON sidecar (storage/app/events-{business_id}.json), website reads it.
    Route::get('/events', 'EventsController@index')->name('events.index');
    // Preorders across all events + in-store special orders now live on the
    // Customer Pickups page — redirect the old standalone URL there.
    Route::get('/events-preorders', function (\Illuminate\Http\Request $request) {
        $params = $request->input('status') === 'all' ? ['preorder_status' => 'all'] : [];
        return redirect()->action('CustomerPickupController@index', $params);
    })->name('events.preordersOverview');
    // Per-event sales summary for the accountant: attendees + preorder interest
    // + day-of on-the-spot POS sales of the featured record (units + revenue).
    Route::get('/events-sales-report', 'EventsController@salesReport')->name('events.salesReport');
    // RSD "what should we order" requests from the website's RSD landing page.
    Route::get('/rsd-requests', 'EventsController@rsdRequests')->name('events.rsdRequests');
    Route::get('/events-sales-report/export', 'EventsController@salesReportExport')->name('events.salesReportExport');
    Route::post('/events-preorders/event/{preorderId}/pickup', 'EventsController@overviewMarkEventPickedUp')->name('events.overviewEventPickup');
    Route::post('/events-preorders/event/{preorderId}/ready', 'EventsController@overviewMarkEventReady')->name('events.overviewEventReady');
    Route::post('/events-preorders/event/{preorderId}/remind', 'EventsController@overviewRemindEvent')->name('events.overviewEventRemind');
    Route::post('/events-preorders/event/{preorderId}/giveaway', 'EventsController@overviewEventGiveaway')->name('events.overviewEventGiveaway');
    Route::post('/events-preorders/event/{preorderId}/paid', 'EventsController@overviewMarkEventPaid')->name('events.overviewEventPaid');
    Route::post('/events-preorders/event/{preorderId}/source', 'EventsController@overviewSetEventSource')->name('events.overviewEventSource');
    Route::post('/events-preorders/special/{id}/pickup', 'EventsController@overviewMarkSpecialPickedUp')->name('events.overviewSpecialPickup');
    Route::post('/events', 'EventsController@store')->name('events.store');
    Route::get('/events/{id}/edit', 'EventsController@edit')->name('events.edit');
    Route::post('/events/{id}', 'EventsController@update')->name('events.update');
    Route::post('/events/{id}/prep', 'EventsController@updatePrep')->name('events.prep');
    // Typable per-store order notes on the "What to order" list (what was
    // ordered + tracking number). Stored on the event JSON, no migration.
    Route::post('/events/{id}/order-notes', 'EventsController@orderNotesSave')->name('events.orderNotes');
    Route::post('/events/{id}/delete', 'EventsController@destroy')->name('events.destroy');
    Route::post('/events-import', 'EventsController@import')->name('events.import');
    // Set the website bridge key from the UI (stored in storage/app, not .env)
    Route::post('/events-bridge-key', 'EventsController@bridgeKeySave')->name('events.bridgeKey');
    // One-time: strip sub-location (e.g. "Stage") from listening parties
    Route::post('/events-tidy-locations', 'EventsController@tidyLocations')->name('events.tidyLocations');
    // One-time: load 6/23 distributor orders into the per-store ordered matrix
    Route::post('/events-seed-orders', 'EventsController@seedOrders')->name('events.seedOrders');
    // RSVP + preorder management (records live on nivessa.com, reached via bridge)
    Route::get('/events/{id}/checkin-texts-preview', 'EventsController@checkinTextsPreview')->name('events.checkinTextsPreview');
    Route::get('/events/{id}/giveaway-pool', 'EventsController@giveawayPool')->name('events.giveawayPool');
    Route::post('/events/{id}/rsvps', 'EventsController@rsvpAdd')->name('events.rsvpAdd');
    Route::post('/events/{id}/rsvps/{rsvpId}/check-in', 'EventsController@rsvpCheckIn')->name('events.rsvpCheckIn');
    Route::post('/events/{id}/rsvps/{rsvpId}/guests/{guestIndex}/check-in', 'EventsController@rsvpGuestCheckIn')->name('events.rsvpGuestCheckIn');
    Route::post('/events/{id}/preorders', 'EventsController@preorderAdd')->name('events.preorderAdd');
    Route::post('/events/{id}/preorders/{preorderId}/status', 'EventsController@preorderStatus')->name('events.preorderStatus');

    // Website order fulfillment console — moved here from nivessa.com's
    // /admin/orders (see WebsiteOrdersController). Started as cancellation
    // only (the website admin's old generic status dropdown had no reason
    // field); grew into the full Needs Action/To Ship/Pickup/Completed
    // console so fulfillment can live entirely in the ERP.
    // Website admin pages moved into the ERP (Sarah, 2026-10-15), one file
    // per area under routes/website_admin/. They call the website through
    // App\Services\WebsiteBridge.
    foreach (glob(base_path('routes/website_admin/*.php')) as $websiteAdminRoutes) {
        require $websiteAdminRoutes;
    }
    Route::get('/website-orders', 'WebsiteOrdersController@index')->name('website-orders.index');
    Route::get('/website-orders/morning-pulls-preview', 'WebsiteOrdersController@morningPullsPreview')->name('website-orders.morningPullsPreview');
    Route::get('/website-orders/shipping-summary-preview', 'WebsiteOrdersController@shippingSummaryPreview')->name('website-orders.shippingSummaryPreview');
    Route::get('/website-orders/pick-route', 'WebsiteOrdersController@pickRoute')->name('website-orders.pickRoute');
    Route::get('/website-orders/next', 'WebsiteOrdersController@nextOrder')->name('website-orders.next');
    Route::get('/website-orders/all', 'WebsiteOrdersController@allOrders')->name('website-orders.all');
    Route::get('/website-orders/messages', 'OrderMessagesController@index')->name('website-orders.messages');
    Route::get('/website-orders/messages/count', 'OrderMessagesController@count')->name('website-orders.messages.count');
    Route::get('/website-orders/messages/{id}', 'OrderMessagesController@show')->name('website-orders.messages.show')->where('id', '[a-fA-F0-9]{24}');
    Route::post('/website-orders/messages/{id}', 'OrderMessagesController@send')->name('website-orders.messages.send')->where('id', '[a-fA-F0-9]{24}')->middleware('throttle:40,1');
    Route::post('/website-orders/messages/{id}/done', 'OrderMessagesController@done')->name('website-orders.messages.done')->where('id', '[a-fA-F0-9]{24}')->middleware('throttle:40,1');
    Route::get('/website-orders/bin-check', 'WebsiteOrdersController@binCheck')->name('website-orders.binCheck');
    Route::post('/website-orders/bin-check/apply', 'WebsiteOrdersController@binCheckApply')->name('website-orders.binCheckApply');
    Route::post('/website-orders/bin-check/unknown-fix', 'WebsiteOrdersController@binUnknownFix')->name('website-orders.binUnknownFix');
    Route::post('/website-orders/bin-check/unknown-erp-fix', 'WebsiteOrdersController@binUnknownErpFix')->name('website-orders.binUnknownErpFix');
    Route::post('/website-orders/bin-check/move', 'BinMoveController@move')->name('website-orders.binMove');
    Route::post('/website-orders/bin-check/undo', 'BinMoveController@undo')->name('website-orders.binMoveUndo');
    Route::post('/website-orders/bin-check/run-daily', 'BinMoveController@runDaily')->name('website-orders.binRunDaily');
    Route::post('/website-orders/notes', 'WebsiteOrdersController@saveNotes')->name('website-orders.saveNotes');
    // Order-changing buttons: max 40 a minute per login (Sarah, 2026-11-16).
    // A bot flipped 49 orders in minutes; staff never click this fast.
    Route::post('/website-orders/discogs/{id}/ship', 'WebsiteOrdersController@shipDiscogs')->name('website-orders.shipDiscogs')->middleware('throttle:40,1');
    Route::post('/website-orders/{id}/cancel', 'WebsiteOrdersController@cancel')->name('website-orders.cancel')->middleware('throttle:40,1');
    Route::get('/website-orders/{id}/partial-refund', 'WebsiteOrdersController@partialRefundOptions')->name('website-orders.partialRefundOptions')->where('id', '[a-fA-F0-9]{24}');
    Route::post('/website-orders/{id}/partial-refund', 'WebsiteOrdersController@partialRefund')->name('website-orders.partialRefund')->where('id', '[a-fA-F0-9]{24}')->middleware('throttle:40,1');
    Route::post('/website-orders/{id}/status', 'WebsiteOrdersController@updateStatus')->name('website-orders.updateStatus')->middleware('throttle:40,1');
    Route::post('/website-orders/{id}/hw-check', 'WebsiteOrdersController@hwCheck')->name('website-orders.hwCheck');
    Route::post('/website-orders/{id}/archive', 'WebsiteOrdersController@archive')->name('website-orders.archive')->middleware('throttle:40,1');
    Route::post('/website-orders/{id}/note', 'WebsiteOrdersController@saveOrderNote')->name('website-orders.saveOrderNote');
    Route::post('/website-orders/{id}/decision', 'WebsiteOrdersController@sendToDecision')->name('website-orders.sendToDecision');
    Route::post('/website-orders/{id}/extra-payment', 'WebsiteOrdersController@extraPayment')->name('website-orders.extraPayment')->middleware('throttle:40,1');
    Route::post('/website-orders/{id}/shipping-paid', 'WebsiteOrdersController@shippingPaid')->name('website-orders.shippingPaid')->middleware('throttle:40,1');
    Route::post('/website-orders/{id}/fulfillment', 'WebsiteOrdersController@saveFulfillment')->name('website-orders.saveFulfillment')->middleware('throttle:40,1');
    Route::post('/website-orders/{id}/item-store', 'WebsiteOrdersController@itemStore')->name('website-orders.itemStore')->middleware('throttle:40,1');
    Route::get('/website-orders/substitute-search', 'WebsiteOrdersController@substituteSearch')->name('website-orders.substituteSearch');
    Route::post('/website-orders/{id}/items/{itemId}/substitute', 'WebsiteOrdersController@substitute')->name('website-orders.substitute')->middleware('throttle:40,1');
    Route::post('/website-orders/{id}/items/{itemId}/price', 'WebsiteOrdersController@itemPrice')->name('website-orders.itemPrice')->middleware('throttle:40,1');
    Route::post('/website-orders/{id}/remind', 'WebsiteOrdersController@remind')->name('website-orders.remind')->middleware('throttle:40,1');
    Route::post('/website-orders/pick/{orderId}/{itemId}', 'WebsiteOrdersController@pick')->name('website-orders.pick');
    Route::post('/website-orders/not-here/{orderId}/{itemId}', 'WebsiteOrdersController@notHere')->name('website-orders.notHere');

    // Customer email copy editor — moved here from nivessa.com's
    // /admin/email-templates so the ERP is the only place admin tooling
    // lives (see EmailTemplatesController).
    // App Notifications: web push to customers who saved the nivessa.com app.
    Route::get('/push-notifications', 'PushNotificationsController@index')->name('push-notifications.index');
    Route::post('/push-notifications/send', 'PushNotificationsController@send')->name('push-notifications.send');
    Route::get('/email-templates', 'EmailTemplatesController@index')->name('email-templates.index');
    Route::post('/email-templates/{key}', 'EmailTemplatesController@update')->name('email-templates.update');
    Route::post('/email-templates/{key}/reset', 'EmailTemplatesController@reset')->name('email-templates.reset');
    Route::post('/email-templates/{key}/preview', 'EmailTemplatesController@preview')->name('email-templates.preview');
    Route::post('/email-templates/{key}/send-test', 'EmailTemplatesController@sendTest')->name('email-templates.sendTest');

    Route::resource('roles', 'RoleController');

    // Duplicate email/username checks for the Add/Edit user forms. The old
    // /business/register/check-* URLs were turned off with public sign-up on
    // 11/16, which left these forms stuck on a pending check (Update did nothing).
    Route::post('/users/check-email', 'ManageUserController@checkEmail')->name('users.check-email');
    Route::post('/users/check-username', 'ManageUserController@checkUsername')->name('users.check-username');
    Route::resource('users', 'ManageUserController');
    Route::put('/users/{id}/account-info', 'ManageUserController@updateAccountInfo')->name('users.update-account-info');

    Route::resource('group-taxes', 'GroupTaxController');

    Route::get('/barcodes/set_default/{id}', 'BarcodeController@setDefault');
    Route::resource('barcodes', 'BarcodeController');

    //Invoice schemes..
    Route::get('/invoice-schemes/set_default/{id}', 'InvoiceSchemeController@setDefault');
    Route::resource('invoice-schemes', 'InvoiceSchemeController');

    //Print Labels
    Route::get('/labels/show', 'LabelsController@show')->name('labels.show');;
    Route::get('/labels/add-product-row', 'LabelsController@addProductRow');
    Route::match(['get', 'post'], '/labels/preview', 'LabelsController@preview');

    //Reports...
    Route::get('/reports/get-stock-by-sell-price', 'ReportController@getStockBySellingPrice');
    Route::get('/reports/category-sales-report', 'ReportController@categorySalesReport');
    Route::get('/reports/purchase-report', 'ReportController@purchaseReport');
    Route::get('/reports/purchase-report/summary', 'ReportController@purchaseReportSummary')->name('reports.purchase-report.summary');
    Route::get('/reports/purchase-report/export', 'ReportController@purchaseReportExport')->name('reports.purchase-report.export');
    Route::get('/reports/purchase-report/walkin-history', 'ReportController@purchaseReportWalkinHistory')->name('reports.purchase-report.walkin-history');
    Route::get('/reports/sale-report', 'ReportController@saleReport');
    Route::get('/reports/lfl-sales', 'ReportController@lflSalesReport')->name('reports.lfl-sales');
    // Owner-only: save the daily Clover sales export the LFL report reads (2026-11-12).
    Route::post('/admin/clover-daily/import', 'ReportController@cloverDailyImport')->middleware('admin.only');
    Route::post('/reports/lfl-sales/hours', 'ReportController@lflSaveStoreHours')->name('reports.lfl-sales.hours');
    Route::get('/reports/revenue-drivers', 'ReportController@revenueDrivers')->name('reports.revenue-drivers');
    Route::get('/reports/sales-by-hour', 'ReportController@salesByHour')->name('reports.sales-by-hour');
    Route::get('/reports/service-staff-report', 'ReportController@getServiceStaffReport');
    Route::get('/reports/service-staff-line-orders', 'ReportController@serviceStaffLineOrders');
    Route::get('/reports/table-report', 'ReportController@getTableReport');
    Route::get('/reports/profit-loss', 'ReportController@getProfitLoss');
    Route::get('/reports/purchase-sell', 'ReportController@getPurchaseSell');
    Route::get('/reports/customer-supplier', 'ReportController@getCustomerSuppliers');
    Route::get('/reports/stock-report', 'ReportController@getStockReport');
    Route::get('/reports/stock-details', 'ReportController@getStockDetails');
    Route::get('/reports/tax-report', 'ReportController@getTaxReport');
    Route::get('/reports/tax-details', 'ReportController@getTaxDetails');
    Route::get('/reports/trending-products', 'ReportController@getTrendingProducts');
    Route::get('/reports/expense-report', 'ReportController@getExpenseReport');
    Route::get('/reports/stock-adjustment-report', 'ReportController@getStockAdjustmentReport');
    Route::get('/reports/register-report', 'ReportController@getRegisterReport');
    Route::get('/reports/cash-deposits', 'CashDepositsReportController@index');
    Route::get('/reports/employee-listing', 'EmployeeListingReportController@index');
    Route::get('/reports/sales-representative-report', 'ReportController@getSalesRepresentativeReport');
    Route::get('/reports/sales-representative-total-expense', 'ReportController@getSalesRepresentativeTotalExpense');
    Route::get('/reports/sales-representative-total-sell', 'ReportController@getSalesRepresentativeTotalSell');
    Route::get('/reports/sales-representative-total-commission', 'ReportController@getSalesRepresentativeTotalCommission');
    Route::get('/reports/stock-expiry', 'ReportController@getStockExpiryReport');
    Route::get('/reports/stock-expiry-edit-modal/{purchase_line_id}', 'ReportController@getStockExpiryReportEditModal');
    Route::post('/reports/stock-expiry-update', 'ReportController@updateStockExpiryReport')->name('updateStockExpiryReport');
    Route::get('/reports/customer-group', 'ReportController@getCustomerGroup');
    Route::get('/reports/product-purchase-report', 'ReportController@getproductPurchaseReport');
    Route::get('/reports/in-store-buys-data', 'ReportController@getInStoreBuysData');
    Route::get('/reports/product-sell-grouped-by', 'ReportController@productSellReportBy');
    Route::get('/reports/product-sell-report', 'ReportController@getproductSellReport');
    Route::get('/reports/product-sell-report-with-purchase', 'ReportController@getproductSellReportWithPurchase');
    Route::get('/reports/product-sell-grouped-report', 'ReportController@getproductSellGroupedReport');
    Route::get('/reports/lot-report', 'ReportController@getLotReport');
    Route::get('/reports/purchase-payment-report', 'ReportController@purchasePaymentReport');
    Route::get('/reports/sell-payment-report', 'ReportController@sellPaymentReport');
    Route::get('/reports/product-stock-details', 'ReportController@productStockDetails');
    Route::get('/reports/adjust-product-stock', 'ReportController@adjustProductStock');
    Route::get('/reports/get-profit/{by?}', 'ReportController@getProfit');
    Route::get('/reports/items-report', 'ReportController@itemsReport');
    Route::get('/reports/items-report/export', 'ReportController@itemsReportExport')->name('reports.items-report.export');
    Route::get('/reports/inventory-check-assistant', 'InventoryCheckController@index');
    // Weekly Reorder (Jon's spreadsheet process as one page, Sarah 2026-10-08)
    Route::get('/reports/reorder', 'ReorderController@index');
    // Pull lists for big customer orders: checkbox + note per record (Sarah, 2026-12-01)
    Route::get('/pull-lists', 'PullListController@index');
    Route::post('/pull-lists', 'PullListController@store');
    Route::get('/pull-lists/{slug}', 'PullListController@show')->where('slug', '[a-z0-9-]+');
    Route::get('/pull-lists/{slug}/suggest', 'PullListController@suggest')->where('slug', '[a-z0-9-]+');
    Route::get('/reports/shelf-count', 'ShelfCountController@index');
    Route::get('/reports/shelf-count/bin', 'ShelfCountController@bin');
    Route::get('/reports/shelf-count/lookup', 'ShelfCountController@lookup');
    Route::post('/reports/shelf-count/progress', 'ShelfCountController@progress');
    Route::post('/reports/shelf-count/finish', 'ShelfCountController@finish');
    Route::post('/reports/shelf-count/genre', 'ShelfCountController@setGenre');
    Route::post('/reports/shelf-count/name', 'ShelfCountController@setName');
    Route::get('/reports/shelf-count/barcode-info', 'ShelfCountController@barcodeInfo');
    Route::post('/reports/shelf-count/quick-add', 'ShelfCountController@quickAdd');
    Route::get('/reports/shelf-count/missing', 'ShelfCountController@missing');
    Route::get('/reports/shelf-count/photos', 'ShelfCountController@photos');
    Route::get('/reports/shelf-count/kallax', 'ShelfCountController@kallax');
    Route::post('/reports/shelf-count/kallax/move', 'ShelfCountController@kallaxMove');
    Route::post('/reports/shelf-count/to-discogs', 'ShelfCountController@toDiscogs');
    Route::post('/reports/shelf-count/kallax/photo', 'ShelfCountController@kallaxPhoto');
    Route::post('/reports/shelf-count/kallax/sync', 'ShelfCountController@kallaxSync');
    Route::get('/reports/shelf-count/find', 'ShelfCountController@find');
    Route::post('/reports/shelf-count/wrong-photo', 'ShelfCountController@wrongPhoto');
    Route::get('/reports/shelf-count/poster-search', 'ShelfCountController@posterSearch');
    Route::post('/reports/shelf-count/set-photo', 'ShelfCountController@setPhoto');
    Route::get('/reports/rsd-order', 'RsdOrderController@index');
    Route::get('/reports/rsd-order/ordered', 'RsdOrderController@ordered');
    Route::get('/reports/store-credit-audit', 'StoreCreditAuditController@index');
    Route::get('/marketing/email-lists', 'EmailListsController@index');
    Route::post('/marketing/email-lists/key', 'EmailListsController@saveKey');
    Route::match(['get', 'post'], '/marketing/email-lists/pull', 'EmailListsController@pull');
    Route::get('/marketing/email-lists/csv', 'EmailListsController@csv');
    Route::post('/marketing/email-lists/push-batch', 'EmailListsController@pushBatch');
    Route::post('/marketing/email-lists/check-batches', 'EmailListsController@checkBatches');
    Route::post('/marketing/email-lists/refill-batches', 'EmailListsController@refillBatches');
    Route::post('/reports/rsd-order/qty', 'RsdOrderController@saveQty');
    Route::post('/reports/rsd-order/ordered', 'RsdOrderController@markOrdered');
    Route::post('/reports/rsd-order/requests', 'RsdOrderController@pasteRequests');
    Route::post('/reports/rsd-order/request', 'RsdOrderController@saveRequest');
    Route::post('/reports/rsd-order/add', 'RsdOrderController@addRequest');
    Route::post('/reports/rsd-order/prices', 'RsdOrderController@savePrices');
    Route::get('/reports/rsd-order/la-regulars', 'RsdOrderController@laRegulars');
    Route::get('/reports/reorder/csv', 'ReorderController@csv');
    Route::get('/reports/reorder/backtest', 'ReorderController@backtest');
    Route::post('/reports/reorder/count', 'ReorderController@saveCount');
    Route::match(['get', 'post'], '/reports/reorder/backfill-combined-counts', 'ReorderController@backfillCombinedCounts');
    Route::post('/reports/reorder/family-count', 'ReorderController@saveFamilyCount');
    Route::post('/reports/reorder/family-submit', 'ReorderController@submitFamilyCount');
    Route::post('/reports/reorder/last-order', 'ReorderController@saveLastOrder');
    Route::post('/reports/reorder/order-every', 'ReorderController@saveOrderEvery');
    Route::match(['get', 'post'], '/reports/reorder/apply-imported-count', 'ReorderController@applyImportedCount');
    // Read-only (Sarah 10/14, Jon: "CD order was 66% less than usual"): past
    // sealed-CD distributor purchases at a store, per purchase, vs the orders
    // marked on the Weekly Reorder page.
    Route::get('/reports/reorder/cd-order-history', function (\Illuminate\Http\Request $request) {
        $biz = (int) $request->session()->get('user.business_id');
        $loc = (int) $request->input('location_id', 2);
        $rows = \DB::table('purchase_lines as pl')->join('transactions as t', 't.id', '=', 'pl.transaction_id')
            ->join('products as p', 'p.id', '=', 'pl.product_id')->join('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('contacts as ct', 'ct.id', '=', 't.contact_id')
            ->where('t.business_id', $biz)->where('t.location_id', $loc)->where('t.type', 'purchase')
            ->whereRaw("LOWER(c.name) LIKE '%cd%' AND LOWER(c.name) LIKE '%sealed%'")
            ->where('t.transaction_date', '>=', now()->subDays(150))
            ->groupBy('t.id', 't.transaction_date', 't.ref_no', 'ct.name', 'ct.supplier_business_name')
            ->select('t.id', \DB::raw('DATE(t.transaction_date) as d'), 't.ref_no', \DB::raw('COALESCE(ct.supplier_business_name, ct.name) as supplier'),
                \DB::raw('COUNT(DISTINCT pl.product_id) as titles'), \DB::raw('SUM(pl.quantity) as copies'))
            ->orderBy('d')->get();
        $state = app(\App\Services\ReorderService::class)->loadState($biz);
        $marked = array_values(array_map(function ($o) {
            return ['at' => $o['at'] ?? null, 'format' => $o['format'] ?? null, 'loc' => $o['location_id'] ?? null, 'titles' => count($o['lines'] ?? []), 'copies' => array_sum(array_column($o['lines'] ?? [], 'qty'))];
        }, $state['orders'] ?? []));
        return response()->json(['purchases' => $rows, 'marked_on_page' => $marked]);
    });
    Route::post('/reports/reorder/genre', 'ReorderController@saveGenre');
    Route::post('/reports/reorder/auto-order', 'ReorderController@autoOrder');
    // Run the AMS auto "Mark as ordered" check now (admins), shows what it did.
    Route::get('/reports/reorder/sync-ams', function () {
        abort_unless(auth()->user()->can('business_settings.access'), 403);
        \Artisan::call('reorder:sync-ams-orders');
        $out = \Artisan::output();
        \Artisan::call('reorder:sync-email-orders', ['--days' => 7]);
        return response('<pre>' . e($out . \Artisan::output()) . '</pre>');
    });
    Route::post('/reports/reorder/import-counts', 'ReorderController@importCounts');
    Route::post('/reports/reorder/ordered', 'ReorderController@markOrdered');
    Route::post('/reports/reorder/list-copied', 'ReorderController@listCopied');
    Route::post('/reports/reorder/orders/{id}/delete', 'ReorderController@deleteOrder');
    Route::post('/reports/reorder/settings', 'ReorderController@saveSettings');
    Route::get('/reports/inventory-check-assistant/data', 'InventoryCheckController@data');
    Route::get('/reports/inventory-check-assistant/buckets', 'InventoryCheckController@buckets');
    Route::get('/reports/inventory-check-assistant/events-bucket', 'InventoryCheckController@eventsBucket');
    Route::get('/reports/inventory-check-assistant/secondary-buckets', 'InventoryCheckController@secondaryBuckets');
    Route::get('/reports/inventory-check-assistant/abc-restock-bucket', 'InventoryCheckController@abcRestockBucket');
    Route::get('/reports/inventory-check-assistant/seasonal-bucket', 'InventoryCheckController@seasonalBucket');
    Route::get('/reports/inventory-check-assistant/accessories-bucket', 'InventoryCheckController@accessoriesBucket');
    Route::get('/reports/inventory-check-assistant/frozen-inventory-bucket', 'InventoryCheckController@frozenInventoryBucket');
    Route::post('/reports/inventory-check-assistant/frozen-stock-update', 'InventoryCheckController@frozenStockUpdate');
    Route::get('/reports/inventory-check-assistant/search-demand', 'InventoryCheckController@searchDemand');
    Route::get('/reports/reorder/wishlists', 'InventoryCheckController@wishlistDemand');
    Route::get('/reports/inventory-check-assistant/manager-picks-bucket', 'InventoryCheckController@managerPicksBucket');
    Route::get('/reports/inventory-check-assistant/ume-spotlights-bucket', 'InventoryCheckController@umeSpotlightsBucket');
    Route::get('/reports/inventory-check-assistant/supplier-diagnostics', 'InventoryCheckController@supplierDiagnostics');
    Route::get('/reports/inventory-check-assistant/supplier-coverage', 'InventoryCheckController@supplierCoverage');
    // Shelf counts (Weekly Reorder bin counts) vs ERP stock (Sarah 10/9:
    // "clarissa does it, we did it today"). ERP at count time = stock now
    // + what that store sold since the count. Read-only.
    Route::get('/reports/count-vs-erp', function (\Illuminate\Http\Request $request) {
        $biz = (int) $request->session()->get('user.business_id');
        $since = (string) $request->query('since', now()->toDateString());
        $state = app(\App\Services\ReorderService::class)->loadState($biz);
        $locNames = \DB::table('business_locations')->where('business_id', $biz)->pluck('name', 'id')->all();
        $rows = []; $by = [];
        foreach ($state['counts'] as $key => $c) {
            if (substr((string) ($c['at'] ?? ''), 0, 10) < $since) continue;
            [$loc, $pid] = array_map('intval', explode(':', $key));
            $now = (float) \DB::table('variation_location_details')->where('product_id', $pid)->where('location_id', $loc)->sum('qty_available');
            $sold = (float) \DB::table('transaction_sell_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
                ->where('t.type', 'sell')->where('t.status', 'final')->where('t.location_id', $loc)->where('l.product_id', $pid)
                ->where('t.transaction_date', '>=', $c['at'])->sum('l.quantity');
            $erp = $now + $sold;
            $name = \DB::table('products')->where('id', $pid)->value('name');
            $rows[] = ['store' => $locNames[$loc] ?? $loc, 'product_id' => $pid, 'name' => $name, 'counted' => (int) $c['qty'], 'erp' => $erp, 'diff' => $erp - (int) $c['qty'], 'at' => $c['at'], 'by' => $c['by'] ?? null];
            $by[$c['by'] ?? '?'] = ($by[$c['by'] ?? '?'] ?? 0) + 1;
        }
        $n = count($rows);
        $right = count(array_filter($rows, function ($r) { return abs($r['diff']) < 0.01; }));
        $high = array_filter($rows, function ($r) { return $r['diff'] > 0; });
        usort($rows, function ($a, $b) { return abs($b['diff']) <=> abs($a['diff']); });
        return response()->json(['since' => $since, 'counted' => $n, 'erp_right' => $right, 'erp_right_pct' => $n ? round(100 * $right / $n) : null,
            'erp_too_high' => count($high), 'extra_copies_in_erp' => array_sum(array_column($high, 'diff')),
            'erp_too_low' => $n - $right - count($high), 'counted_by' => $by, 'biggest' => array_slice($rows, 0, 25)]);
    });
    // Which distributor is cheapest (Sarah 10/8): same barcode, head to head.
    Route::get('/reports/inventory-check-assistant/supplier-compare', function (\Illuminate\Http\Request $request) {
        $biz = (int) $request->session()->get('user.business_id');
        @ini_set('memory_limit', '1024M');
        $ica = app(\App\Services\InventoryCheckService::class);
        $ours = [];
        \DB::table('products')->where('business_id', $biz)->where('is_inactive', 0)
            ->whereRaw("sku REGEXP '^[0-9 -]{8,16}$'")->orderBy('id')->select('id', 'sku')
            ->chunk(10000, function ($rows) use (&$ours, $ica) { foreach ($rows as $r) $ours[$ica->upcKey($r->sku)] = true; });
        $by = []; $labels = [];
        foreach ($ica->knownSuppliers() as $key => $meta) {
            $feed = $ica->loadSupplierFeed($biz, $key);
            foreach ((array) ($feed['rows'] ?? []) as $r) {
                $u = $ica->upcKey($r['upc'] ?? ''); $c = (float) ($r['cost'] ?? 0);
                if ($u === '' || $c <= 0) continue;
                if (!isset($by[$u][$key]) || $c < $by[$u][$key]) $by[$u][$key] = $c;
                $labels[$key] = $meta['label'] ?? $key;
            }
        }
        $stat = [];
        foreach ($by as $u => $s) {
            if (count($s) < 2) continue;
            $min = min($s); $carried = isset($ours[$u]);
            foreach ($s as $k => $c) {
                foreach ([$carried ? 'ours' : null, 'all'] as $scope) {
                    if (!$scope) continue;
                    $x = &$stat[$scope][$k];
                    $x['shared'] = ($x['shared'] ?? 0) + 1;
                    if ($c <= $min + 0.005) $x['cheapest'] = ($x['cheapest'] ?? 0) + 1;
                    $x['over'] = ($x['over'] ?? 0) + ($c - $min);
                    unset($x);
                }
            }
        }
        $out = [];
        foreach ($stat as $scope => $rows) {
            foreach ($rows as $k => $x) {
                $out[$scope][] = ['supplier' => $labels[$k], 'titles_shared' => $x['shared'], 'cheapest_pct' => round(100 * ($x['cheapest'] ?? 0) / $x['shared']), 'avg_above_cheapest' => round($x['over'] / $x['shared'], 2)];
            }
            usort($out[$scope], function ($a, $b) { return $b['cheapest_pct'] <=> $a['cheapest_pct']; });
        }
        return response()->json($out);
    });
    Route::get('/reports/inventory-check-assistant/supplier-backfill', 'InventoryCheckController@queueSupplierBackfill');
    Route::get('/reports/inventory-check-assistant/supplier-feeds', 'InventoryCheckController@listSupplierFeeds');
    Route::post('/reports/inventory-check-assistant/supplier-feeds', 'InventoryCheckController@uploadSupplierFeed');
    Route::post('/reports/inventory-check-assistant/supplier-feeds/remove', 'InventoryCheckController@removeSupplierListings');
    Route::post('/reports/inventory-check-assistant/supplier-auto-fetch', 'InventoryCheckController@runSupplierAutoFetch');
    Route::post('/reports/inventory-check-assistant/supplier-credentials', 'InventoryCheckController@saveSupplierCredentials');
    Route::get('/reports/inventory-check-assistant/supplier-credentials/{key}', 'InventoryCheckController@getSupplierCredentialsStatus');
    Route::post('/reports/inventory-check-assistant/manual-budget-entry', 'InventoryCheckController@addManualBudgetEntry');
    Route::delete('/reports/inventory-check-assistant/manual-budget-entry/{id}', 'InventoryCheckController@deleteManualBudgetEntry');
    Route::get('/reports/inventory-check-assistant/wizard-progress', 'InventoryCheckController@wizardProgress');
    Route::post('/reports/inventory-check-assistant/wizard-progress', 'InventoryCheckController@setWizardProgress');
    Route::get('/reports/inventory-check-assistant/manager-picks', 'InventoryCheckController@listManagerPicks');
    Route::post('/reports/inventory-check-assistant/manager-picks', 'InventoryCheckController@addManagerPick');
    Route::post('/reports/inventory-check-assistant/manager-picks/{id}/dismiss', 'InventoryCheckController@dismissManagerPick');
    Route::get('/reports/inventory-check-assistant/export', 'InventoryCheckController@export');
    Route::post('/reports/inventory-check-assistant/chart-import', 'InventoryCheckController@importChart');
    Route::get('/reports/inventory-check-assistant/chart-latest/{source}', 'InventoryCheckController@latestChart');
    Route::post('/reports/inventory-check-assistant/customer-want/{id}/fulfill', 'InventoryCheckController@fulfillCustomerWant');
    Route::post('/reports/inventory-check-assistant/run-email-import', 'InventoryCheckController@runEmailImport');
    Route::post('/reports/inventory-check-assistant/run-apple-music', 'InventoryCheckController@runAppleMusicImport');
    Route::get('/reports/inventory-check-assistant/notes', 'InventoryCheckController@listNotes');
    Route::post('/reports/inventory-check-assistant/notes', 'InventoryCheckController@storeNote');
    Route::delete('/reports/inventory-check-assistant/notes/{id}', 'InventoryCheckController@destroyNote');
    Route::get('/reports/inventory-check-assistant/sessions', 'InventoryCheckController@listSessions');
    Route::post('/reports/inventory-check-assistant/sessions', 'InventoryCheckController@storeSession');
    Route::put('/reports/inventory-check-assistant/sessions/{id}', 'InventoryCheckController@updateSession');
    Route::delete('/reports/inventory-check-assistant/sessions/{id}', 'InventoryCheckController@destroySession');
    Route::get('/reports/get-stock-value', 'ReportController@getStockValue');
    Route::get('/reports/inventory-valuation-summary', 'ReportController@inventoryValuationSummary');
    Route::get('/reports/inventory-valuation-detail', 'ReportController@inventoryValuationDetail');
    Route::get('/reports/sales-by-item-cost-margin', 'ReportController@salesByItemCostMargin');
    Route::get('/reports/purchases-by-item-vendor', 'ReportController@purchasesByItemVendor');
    Route::get('/reports/abc-inventory-classification', 'ReportController@abcInventoryClassification');
    Route::get('/reports/abc-full-report', 'ReportController@abcFullReport');
    Route::get('/reports/inventory-aging-summary', 'ReportController@inventoryAgingSummary');
    Route::get('/reports/landed-cost-summary', 'ReportController@landedCostSummary');
    Route::get('/reports/purchase-order-vs-received', 'ReportController@purchaseOrderVsReceived');
    Route::get('/reports/item-transaction-history', 'ReportController@itemTransactionHistory');
    Route::get('/reports/product-entry-productivity', 'ReportController@productEntryProductivity');
    Route::get('/reports/revenue-by-employee-barcoding', 'ReportController@revenueByEmployeeBarcoding')->name('reports.revenue-by-employee-barcoding');
    Route::get('/reports/revenue-by-employee-barcoding/{user_id}', 'ReportController@revenueByEmployeeBarcodingDetail')->name('reports.revenue-by-employee-barcoding.detail');
    Route::get('/reports/dead-stock', 'ReportController@deadStockReport');
    Route::get('/reports/dead-stock/aging-plan', 'OldStockPlanController@index');
    Route::get('/reports/selling-below-cost', 'ReportController@sellingBelowCostReport');
    Route::get('/reports/underpriced-sealed', 'UnderpricedSealedReportController@index')->name('reports.underpriced-sealed');
    // One Whatnot report (Sarah 10/25): the old Whatnot Sales page now opens
    // the Whatnot Seller report.
    Route::get('/reports/whatnot', 'WhatnotSellerController@legacyReport');
    Route::get('/reports/whatnot-seller', 'WhatnotSellerController@dashboard');
    Route::post('/reports/whatnot-seller/settings', 'WhatnotSellerController@saveSettings');
    Route::get('/reports/whatnot-seller/statement', 'WhatnotSellerController@statement');
    Route::post('/reports/whatnot-seller/import', 'WhatnotSellerController@importCsv');
    Route::post('/reports/whatnot-seller/import-sku-sales', 'WhatnotSellerController@importSkuSales');
    Route::get('/whatnot/import-statement', 'ImportWhatnotStatementController@index')->name('whatnot.import-statement');
    Route::post('/whatnot/import-statement', 'ImportWhatnotStatementController@store');
    Route::get('/reports/sales-by-channel', 'ReportController@salesByChannel');
    Route::get('/reports/channel-profit', 'ChannelProfitController@index');
    Route::get('/reports/cogs-audit', 'CogsAuditController@index');
    Route::get('/reports/archer-performance', 'ReportController@archerPerformance');
    Route::get('/reports/archer-performance/filtered', 'ReportController@archerPerformanceFiltered')->name('reports.archer-performance.filtered');
    Route::get('/reports/discogs', 'ReportController@discogsReport');
    Route::get('/reports/ebay', 'ReportController@ebayReport');
    Route::get('/reports/cash-flow', 'ReportController@cashFlowReport');
    Route::get('/accounting', 'ReportController@accountingHub')->name('accounting.hub');
    Route::post('/reports/cash-flow/budget', 'ReportController@uploadCashFlowBudget');
    Route::get('/admin/qb-balance-fix', 'QbBalanceFixController@index');
    Route::post('/admin/qb-balance-fix', 'QbBalanceFixController@apply')->middleware('admin.only');

    // Store-credit reconciliation dashboard: compares ERP vs website backend
    // balances by customer email and lets admins resolve legacy mismatches.
    // One-time move of old web sales off throwaway Website Customer contacts.
    Route::get('/admin/web-order-contacts', 'WebOrderContactsController@index');
    Route::post('/admin/web-order-contacts/apply', 'WebOrderContactsController@apply')->middleware('admin.only');

    Route::get('/admin/store-credit-sync', 'StoreCreditSyncController@index');
    Route::post('/admin/store-credit-sync/reconcile', 'StoreCreditSyncController@reconcile')->middleware('admin.only');

    // Audit log of store credit issued by employees. Parses the full
    // balance_notes history and flags credits given WITHOUT a purchase form.
    Route::get('/admin/store-credit-log', 'StoreCreditLogController@index');
    Route::get('/admin/merge-customers', 'CustomerMergeController@index');
    Route::post('/admin/merge-customers/run', 'CustomerMergeController@merge')->middleware('admin.only');
    Route::post('/admin/merge-customers/undo', 'CustomerMergeController@undo')->middleware('admin.only');

    // eBay seller OAuth — required to read /sell/fulfillment/v1/order.
    // Tokens land in business.api_settings.ebay_seller (no migration).
    Route::get('/admin/ebay-seller', 'EbaySellerAuthController@index');
    Route::get('/admin/ebay-seller/connect', 'EbaySellerAuthController@connect');
    Route::get('/admin/ebay-seller/callback', 'EbaySellerAuthController@callback');
    Route::post('/admin/ebay-seller/disconnect', 'EbaySellerAuthController@disconnect')->middleware('admin.only');
    Route::get('/admin/ebay-seller/inventory-location/check', 'EbaySellerAuthController@checkInventoryLocation');
    Route::post('/admin/ebay-seller/inventory-location/create', 'EbaySellerAuthController@createInventoryLocation');

    // Sling (getsling.com) connection — provides "Hours Worked" on the
    // Employee Productivity report. Sling free has no API keys, so we use
    // the email/password -> token exchange Sling support recommends.
    Route::get('/admin/sling/login', 'SlingController@loginForm');
    Route::post('/admin/sling/login', 'SlingController@login')->middleware('admin.only');
    Route::post('/admin/sling/save-token', 'SlingController@saveToken')->middleware('admin.only');
    Route::post('/admin/sling/save-curl', 'SlingController@saveFromCurl')->middleware('admin.only');
    Route::post('/admin/sling/test', 'SlingController@testConnection')->middleware('admin.only');
    Route::post('/admin/sling/disconnect', 'SlingController@disconnect')->middleware('admin.only');
    Route::get('/admin/sling/shifts', 'SlingController@shiftsIndex');
    Route::post('/admin/sling/shifts/sync', 'SlingController@syncShifts')->middleware('admin.only');
    Route::post('/admin/sling/shifts/setup', 'SlingController@setupTable')->middleware('admin.only');
    Route::get('/admin/sling/shifts/diagnose', 'SlingController@diagnoseShifts');
    Route::get('/admin/sling/shifts/{id}/debug', 'SlingController@debugShift');
    Route::post('/admin/sling/shifts/{id}/map-user', 'SlingController@mapShiftUser');
    Route::post('/admin/sling/shifts/{id}/clear-mapping', 'SlingController@clearShiftUserMapping')->middleware('admin.only');
    // The old "Clover vs ERP" rollup is superseded by the EOD reconciliation
    // page — same data, better structure (shift cards with drawer math).
    // Redirect preserves any bookmarks pointing at the old URL.
    Route::redirect('/reports/clover-vs-erp', '/reports/clover-eod-reconciliation');
    Route::get('/reports/clover-eod-reconciliation', 'ReportController@cloverEodReconciliation')->name('reports.clover-eod');
    Route::redirect('/reports/clover-reconciliation', '/reports/clover-eod-reconciliation');
    Route::post('/reports/clover-eod-reconciliation/sync-now', 'ReportController@cloverEodSyncNow')->name('reports.clover-eod.sync');
    Route::get('/reports/employee-leaderboard', 'ReportController@employeeLeaderboard');
    Route::get('/reports/employee-leaderboard/listed-items', 'ReportController@employeeLeaderboardListedItems');

    // Employee self-service: each logged-in staff member sees only their own
    // listing commission (earned / paid out / still owed) + productivity stats.
    // Same formula + payout ledger as /admin/listing-commissions.
    Route::get('/my-earnings', 'EmployeeEarningsController@index');
    // Admin overview: every employee's day-by-day sales + commission earned.
    Route::get('/my-earnings/daily', 'EmployeeEarningsController@daily');
    // Itemized list of everything a person listed (sold status + commission).
    // Self by default; admins may pass ?user_id= to view a specific employee.
    Route::get('/my-earnings/items', 'EmployeeEarningsController@items');
    Route::get('/reports/shift-targets', 'ReportController@shiftTargets');
    // Per-person "why is my goal this?" breakdown — each worked hour valued at
    // the store's historical take for that slot. Linked from a name on the
    // Shift Targets list.
    Route::get('/reports/shift-targets/breakdown', 'ReportController@shiftTargetBreakdown');
    // SHADOW / PROJECTION: current per-cashier sales bonus vs a proposed
    // Sling-pooled model (store overage split by Sling hours). Pays no one.
    Route::get('/reports/sling-pooled-bonus', 'ReportController@slingPooledBonus');

    // Reports hub — organized index of all reports with per-user favorites
    Route::get('/reports', 'ReportsHubController@index')->name('reports.hub');
    Route::post('/reports/favorite', 'ReportsHubController@toggleFavorite')->name('reports.favorite');

    // Customer Wants (call-me-when-it-comes-in list)
    Route::get('/customer-wants', 'CustomerWantController@index')->name('customer-wants.index');
    Route::get('/customer-wants/create', 'CustomerWantController@create')->name('customer-wants.create');
    Route::post('/customer-wants', 'CustomerWantController@store')->name('customer-wants.store');
    Route::get('/customer-wants/{id}/edit', 'CustomerWantController@edit')->name('customer-wants.edit');
    Route::put('/customer-wants/{id}', 'CustomerWantController@update')->name('customer-wants.update');
    Route::post('/customer-wants/{id}/fulfill', 'CustomerWantController@fulfill')->name('customer-wants.fulfill');
    Route::delete('/customer-wants/{id}', 'CustomerWantController@destroy')->name('customer-wants.destroy');

    // POS-facing endpoints — JSON, used by the customer-wants sidebar widget
    // that renders on /pos/create when a rewards account is loaded.
    Route::get('/customer-wants/for-contact/{contactId}', 'CustomerWantController@forContact')->name('customer-wants.for-contact');
    Route::post('/customer-wants/from-pos', 'CustomerWantController@storeFromPos')->name('customer-wants.from-pos');
    Route::post('/customer-wants/{id}/fulfill-ajax', 'CustomerWantController@fulfillAjax')->name('customer-wants.fulfill-ajax');

    // Tasks & Projects — team-wide weekly tasks + longer-running projects
    // with contributor credit. See TaskController/ProjectController.
    Route::get('/tasks', 'TaskController@index')->name('tasks.index');
    Route::get('/tasks/end-shift', 'TaskController@endShift')->name('tasks.end-shift');
    // My Tasks: Asana-style personal list (everyone).
    Route::get('/tasks/my', 'MyTasksController@index')->name('tasks.my');
    // Team Progress: read-only owner/past-due/wins view on top of Tasks (admins only).
    Route::get('/tasks/team-progress', 'TeamProgressController@index')->name('tasks.team-progress');
    Route::get('/window-display', 'WindowDisplayController@index')->name('window-display');
    Route::post('/window-display/not-here', 'WindowDisplayController@notHere');
    Route::get('/tasks/staff-phones', 'StaffPhonesController@index')->name('staff-phones.index');
    Route::post('/tasks/staff-phones', 'StaffPhonesController@save')->name('staff-phones.save');
    Route::get('/tasks/start-shift', 'TaskController@startShift')->name('tasks.start-shift');
    Route::post('/tasks/start-shift', 'TaskController@postStartShiftAck')->name('tasks.start-shift.ack');
    Route::get('/tasks/shift-checkins', 'TaskController@shiftCheckins')->name('tasks.shift-checkins');
    Route::get('/tasks/create', 'TaskController@create')->name('tasks.create');
    Route::post('/tasks/sections', 'TaskSectionController@store')->name('task-sections.store');
    Route::post('/tasks/sections/reorder', 'TaskSectionController@reorder')->name('task-sections.reorder');
    Route::put('/tasks/sections/{id}', 'TaskSectionController@update')->name('task-sections.update');
    Route::delete('/tasks/sections/{id}', 'TaskSectionController@destroy')->name('task-sections.destroy');
    Route::post('/tasks/{id}/section', 'TaskSectionController@moveTask')->name('task-sections.move');
    Route::post('/tasks', 'TaskController@store')->name('tasks.store');
    Route::get('/tasks/{id}/edit', 'TaskController@edit')->name('tasks.edit');
    Route::put('/tasks/{id}', 'TaskController@update')->name('tasks.update');
    Route::post('/tasks/{id}/status', 'TaskController@updateStatus')->name('tasks.update-status');
    Route::post('/tasks/{id}/notes', 'TaskController@addNote')->name('tasks.add-note');
    Route::post('/tasks/{id}/change-run/{step}', 'TaskController@changeRun')->name('tasks.change-run');
    Route::get('/change-run', 'TaskController@changeRunPage')->name('change-run');
    Route::post('/change-run/request', 'TaskController@changeRunRequest')->name('change-run.request');
    Route::delete('/tasks/{id}', 'TaskController@destroy')->name('tasks.destroy');

    // Sourcing — categories we actively hunt for (toys, comics, cards, etc.)
    // rather than reorder from a supplier. Shared across both stores. See
    // SourcingController.
    Route::get('/sourcing', 'SourcingController@index')->name('sourcing.index');
    Route::post('/sourcing/{category}/priority', 'SourcingController@updatePriority')->name('sourcing.update-priority');
    Route::post('/sourcing/{category}/target-price', 'SourcingController@updateTargetPrice')->name('sourcing.update-target-price');
    Route::post('/sourcing/{category}/ideas', 'SourcingController@storeIdea')->name('sourcing.store-idea');
    Route::delete('/sourcing/ideas/{id}', 'SourcingController@destroyIdea')->name('sourcing.destroy-idea');

    Route::get('/tasks/projects', 'ProjectController@index')->name('projects.index');
    Route::get('/tasks/projects/create', 'ProjectController@create')->name('projects.create');
    Route::post('/tasks/projects', 'ProjectController@store')->name('projects.store');
    Route::get('/tasks/projects/{id}/edit', 'ProjectController@edit')->name('projects.edit');
    Route::put('/tasks/projects/{id}', 'ProjectController@update')->name('projects.update');
    Route::post('/tasks/projects/{id}/status', 'ProjectController@updateStatus')->name('projects.update-status');
    Route::post('/tasks/projects/{id}/join', 'ProjectController@join')->name('projects.join');
    Route::delete('/tasks/projects/{id}/contributors/{userId}', 'ProjectController@removeContributor')->name('projects.contributors.remove');
    Route::delete('/tasks/projects/{id}', 'ProjectController@destroy')->name('projects.destroy');

    // Customer Wants list ("call me when X comes in")
    Route::get('/customer-wants', 'CustomerWantController@index')->name('customer_wants.index');
    Route::get('/customer-wants/create', 'CustomerWantController@create')->name('customer_wants.create');
    Route::post('/customer-wants', 'CustomerWantController@store')->name('customer_wants.store');
    Route::get('/customer-wants/{id}/edit', 'CustomerWantController@edit')->name('customer_wants.edit');
    Route::put('/customer-wants/{id}', 'CustomerWantController@update')->name('customer_wants.update');
    Route::post('/customer-wants/{id}/fulfill', 'CustomerWantController@fulfill')->name('customer_wants.fulfill');
    Route::delete('/customer-wants/{id}', 'CustomerWantController@destroy')->name('customer_wants.destroy');

    Route::get('business-location/activate-deactivate/{location_id}', 'BusinessLocationController@activateDeactivateLocation');

    //Business Location Settings...
    Route::prefix('business-location/{location_id}')->name('location.')->group(function () {
        Route::get('settings', 'LocationSettingsController@index')->name('settings');
        Route::post('settings', 'LocationSettingsController@updateSettings')->name('settings_update');
    });

    // Third-party integration credentials that live on the website, not the
    // ERP — forwarded through the ERP<->website bridge (see IntegrationSettingsController).
    Route::get('integration-settings/openphone', 'IntegrationSettingsController@openPhoneEdit')->name('integration-settings.openphone');
    Route::post('integration-settings/openphone', 'IntegrationSettingsController@openPhoneSave')->name('integration-settings.openphone.save');

    //Business Locations...
    Route::post('business-location/check-location-id', 'BusinessLocationController@checkLocationId');
    Route::resource('business-location', 'BusinessLocationController');

    //Invoice layouts..
    Route::resource('invoice-layouts', 'InvoiceLayoutController');

    Route::post('get-expense-sub-categories', 'ExpenseCategoryController@getSubCategories');

    //Expense Categories...
    Route::resource('expense-categories', 'ExpenseCategoryController');

    //Expenses...
    Route::get('/expenses/import-qb', 'ImportQbExpenseController@index');
    Route::post('/expenses/import-qb', 'ImportQbExpenseController@store');
    Route::resource('expenses', 'ExpenseController');

    //Transaction payments...
    // Route::get('/payments/opening-balance/{contact_id}', 'TransactionPaymentController@getOpeningBalancePayments');
    Route::get('/payments/show-child-payments/{payment_id}', 'TransactionPaymentController@showChildPayments');
    Route::get('/payments/view-payment/{payment_id}', 'TransactionPaymentController@viewPayment');
    Route::get('/payments/add_payment/{transaction_id}', 'TransactionPaymentController@addPayment');
    Route::get('/payments/pay-contact-due/{contact_id}', 'TransactionPaymentController@getPayContactDue');
    Route::post('/payments/pay-contact-due', 'TransactionPaymentController@postPayContactDue');
    Route::resource('payments', 'TransactionPaymentController');

    //Printers...
    Route::resource('printers', 'PrinterController');

    Route::get('/stock-adjustments/remove-expired-stock/{purchase_line_id}', 'StockAdjustmentController@removeExpiredStock');
    Route::post('/stock-adjustments/get_product_row', 'StockAdjustmentController@getProductRow');
    Route::resource('stock-adjustments', 'StockAdjustmentController');

    Route::get('/cash-register/register-details', 'CashRegisterController@getRegisterDetails');
    Route::get('/cash-register/close-register/{id?}', 'CashRegisterController@getCloseRegister');
    Route::post('/cash-register/close-register', 'CashRegisterController@postCloseRegister');
    // Admin-only: paste the #shift-notes Slack webhook (stored in a
    // gitignored server file, not in git).
    Route::get('/shift-notes/settings', 'CashRegisterController@shiftNotesSettings');
    Route::post('/shift-notes/settings', 'CashRegisterController@saveShiftNotesSettings');
    // Admin-only preview of the auto shift summary — never touches the POS
    // close modal, so it's safe to view without risking the close flow.
    Route::get('/shift-notes/preview', 'CashRegisterController@shiftNotesPreview');
    // Admin-only: daily register reconciliation flags -> Slack. Preview any
    // day, set the #register-reconciliation webhook, post on demand.
    // Bug Fixes queue (Sarah 2026-11-09): staff report bugs/fix requests
    // from any page, admins approve the routine's fix PRs here.
    Route::get('/bug-fixes', 'BugQueueController@index');
    Route::post('/bug-fixes/report', 'BugQueueController@report');
    Route::get('/bug-fixes/{id}/screenshot', 'BugQueueController@screenshot')->where('id', '[0-9]+');
    Route::post('/bug-fixes/{id}/answer', 'BugQueueController@answer')->where('id', '[0-9]+');
    Route::post('/bug-fixes/{id}/approve', 'BugQueueController@approve')->where('id', '[0-9]+');
    Route::post('/bug-fixes/{id}/send-back', 'BugQueueController@sendBack')->where('id', '[0-9]+');
    Route::post('/bug-fixes/{id}/wont-fix', 'BugQueueController@wontFix')->where('id', '[0-9]+');
    Route::post('/bug-fixes/{id}/reopen', 'BugQueueController@reopen')->where('id', '[0-9]+');
    Route::post('/bug-fixes/{id}/fix-now', 'BugQueueController@fixNow')->where('id', '[0-9]+');

    Route::get('/reports/margin-check', 'MarginCheckController@index');
    Route::get('/register-recon', 'RegisterReconController@index');
    Route::post('/register-recon/settings', 'RegisterReconController@saveSettings');
    Route::post('/register-recon/post', 'RegisterReconController@postNow');
    Route::post('/register-recon/missed-drop', 'RegisterReconController@logMissedDrop');
    Route::post('/register-recon/explain-drawer', 'RegisterReconController@explainDrawer');
    Route::post('/register-recon/day-note', 'RegisterReconController@saveDayNote');
    // Staff-facing "End Shift" for non-cashier roles (pricing/listing like
    // Zella, fulfillment like Nick) who don't close a register. Standalone
    // page — never touches the POS close flow.
    Route::get('/shift-notes/end', 'CashRegisterController@endShiftForm');
    Route::post('/shift-notes/end', 'CashRegisterController@endShift');
    // Handover confirm screen — the prior cashier acknowledges that the
    // next cashier opened with a fresh count of their drawer. Locked
    // closing_amount + required reason field. Sarah 2026-05-13.
    Route::get('/cash-register/handover-confirm/{id}', 'HandoverConfirmController@show');
    Route::post('/cash-register/handover-confirm/{id}', 'HandoverConfirmController@confirm');

    Route::resource('cash-register', 'CashRegisterController');

    //Import products
    Route::get('/import-products', 'ImportProductsController@index');
    Route::post('/import-products/store', 'ImportProductsController@store');

    //Sales Commission Agent
    Route::resource('sales-commission-agents', 'SalesCommissionAgentController');

    //Stock Transfer
    Route::get('stock-transfers/print/{id}', 'StockTransferController@printInvoice');
    Route::post('stock-transfers/update-status/{id}', 'StockTransferController@updateStatus');
    Route::resource('stock-transfers', 'StockTransferController');

    // Bulk Transfer: paste/scan a list of ids or SKUs and move them to another store.
    Route::get('/transfers/bulk', 'BulkTransferController@index');
    Route::post('/transfers/bulk/preview', 'BulkTransferController@preview');
    Route::get('/transfers/bulk/search', 'BulkTransferController@search');
    Route::post('/transfers/bulk', 'BulkTransferController@store');
    Route::get('/transfers/slip/{id}', 'TransferReceiptController@slip');
    Route::get('/transfers/labels/{id}', 'TransferReceiptController@labels');
    Route::get('/transfers/receive', 'TransferReceiptController@receive');
    Route::post('/transfers/receive/{id}/found', 'TransferReceiptController@found');
    Route::post('/transfers/receive/{id}', 'TransferReceiptController@confirm');
    Route::get('/transfers/log', 'TransferReceiptController@log');

    // Markdowns: age + cost-floor price cuts (Sarah 2026-10-26).
    Route::get('/markdowns', 'MarkdownController@index');
    Route::post('/markdowns/apply', 'MarkdownController@apply');
    Route::post('/markdowns/rules', 'MarkdownController@saveRules');
    
    Route::get('/opening-stock/add/{product_id}', 'OpeningStockController@add');
    Route::post('/opening-stock/save', 'OpeningStockController@save');

    //Customer Groups
    Route::resource('customer-group', 'CustomerGroupController');

    //Import opening stock
    Route::get('/import-opening-stock', 'ImportOpeningStockController@index');
    Route::post('/import-opening-stock/store', 'ImportOpeningStockController@store');

    //Sell return
    Route::get('validate-invoice-to-return/{invoice_no}', 'SellReturnController@validateInvoiceToReturn');
    Route::resource('sell-return', 'SellReturnController');
    Route::get('sell-return/get-product-row', 'SellReturnController@getProductRow');
    Route::get('/sell-return/print/{id}', 'SellReturnController@printInvoice');
    Route::get('/sell-return/add/{id}', 'SellReturnController@add');
    
    //Backup
    Route::get('backup/download/{file_name}', 'BackUpController@download');
    Route::get('backup/delete/{file_name}', 'BackUpController@delete');
    Route::resource('backup', 'BackUpController', ['only' => [
        'index', 'create', 'store'
    ]]);

    Route::get('selling-price-group/activate-deactivate/{id}', 'SellingPriceGroupController@activateDeactivate');
    Route::get('export-selling-price-group', 'SellingPriceGroupController@export');
    Route::post('import-selling-price-group', 'SellingPriceGroupController@import');

    Route::resource('selling-price-group', 'SellingPriceGroupController');

    Route::resource('notification-templates', 'NotificationTemplateController')->only(['index', 'store']);
    Route::get('notification/get-template/{transaction_id}/{template_for}', 'NotificationController@getTemplate');
    Route::post('notification/send', 'NotificationController@send');

    Route::post('/purchase-return/update', 'CombinedPurchaseReturnController@update');
    Route::get('/purchase-return/edit/{id}', 'CombinedPurchaseReturnController@edit');
    Route::post('/purchase-return/save', 'CombinedPurchaseReturnController@save');
    Route::post('/purchase-return/get_product_row', 'CombinedPurchaseReturnController@getProductRow');
    Route::get('/purchase-return/create', 'CombinedPurchaseReturnController@create');
    Route::get('/purchase-return/add/{id}', 'PurchaseReturnController@add');
    Route::resource('/purchase-return', 'PurchaseReturnController', ['except' => ['create']]);

    Route::get('/discount/activate/{id}', 'DiscountController@activate');
    Route::post('/discount/mass-deactivate', 'DiscountController@massDeactivate');
    Route::resource('discount', 'DiscountController');

    Route::group(['prefix' => 'account'], function () {
        Route::resource('/account', 'AccountController');
        Route::get('/fund-transfer/{id}', 'AccountController@getFundTransfer');
        Route::post('/fund-transfer', 'AccountController@postFundTransfer');
        Route::get('/deposit/{id}', 'AccountController@getDeposit');
        Route::post('/deposit', 'AccountController@postDeposit');
        Route::get('/close/{id}', 'AccountController@close');
        Route::get('/activate/{id}', 'AccountController@activate');
        Route::get('/delete-account-transaction/{id}', 'AccountController@destroyAccountTransaction');
        Route::get('/edit-account-transaction/{id}', 'AccountController@editAccountTransaction');
        Route::post('/update-account-transaction/{id}', 'AccountController@updateAccountTransaction');
        Route::get('/get-account-balance/{id}', 'AccountController@getAccountBalance');
        Route::get('/balance-sheet', 'AccountReportsController@balanceSheet');
        Route::get('/trial-balance', 'AccountReportsController@trialBalance');
        Route::get('/payment-account-report', 'AccountReportsController@paymentAccountReport');
        Route::get('/link-account/{id}', 'AccountReportsController@getLinkAccount');
        Route::post('/link-account', 'AccountReportsController@postLinkAccount');
        Route::get('/cash-flow', 'AccountController@cashFlow');
    });
    
    Route::resource('account-types', 'AccountTypeController');

    //Restaurant module
    Route::group(['prefix' => 'modules'], function () {
        Route::resource('tables', 'Restaurant\TableController');
        Route::resource('modifiers', 'Restaurant\ModifierSetsController');

        //Map modifier to products
        Route::get('/product-modifiers/{id}/edit', 'Restaurant\ProductModifierSetController@edit');
        Route::post('/product-modifiers/{id}/update', 'Restaurant\ProductModifierSetController@update');
        Route::get('/product-modifiers/product-row/{product_id}', 'Restaurant\ProductModifierSetController@product_row');

        Route::get('/add-selected-modifiers', 'Restaurant\ProductModifierSetController@add_selected_modifiers');

        Route::get('/kitchen', 'Restaurant\KitchenController@index');
        Route::get('/kitchen/mark-as-cooked/{id}', 'Restaurant\KitchenController@markAsCooked');
        Route::post('/refresh-orders-list', 'Restaurant\KitchenController@refreshOrdersList');
        Route::post('/refresh-line-orders-list', 'Restaurant\KitchenController@refreshLineOrdersList');

        Route::get('/orders', 'Restaurant\OrderController@index');
        Route::get('/orders/mark-as-served/{id}', 'Restaurant\OrderController@markAsServed');
        Route::get('/data/get-pos-details', 'Restaurant\DataController@getPosDetails');
        Route::get('/orders/mark-line-order-as-served/{id}', 'Restaurant\OrderController@markLineOrderAsServed');
        Route::get('/print-line-order', 'Restaurant\OrderController@printLineOrder');
    });

    Route::get('bookings/get-todays-bookings', 'Restaurant\BookingController@getTodaysBookings');
    Route::resource('bookings', 'Restaurant\BookingController');
    
    Route::resource('types-of-service', 'TypesOfServiceController');
    Route::get('sells/edit-shipping/{id}', 'SellController@editShipping');
    Route::put('sells/update-shipping/{id}', 'SellController@updateShipping');
    Route::get('shipments', 'SellController@shipments');

    Route::post('upload-module', 'Install\ModulesController@uploadModule');
    Route::resource('manage-modules', 'Install\ModulesController')
        ->only(['index', 'destroy', 'update']);
    Route::resource('warranties', 'WarrantyController');

    Route::resource('dashboard-configurator', 'DashboardConfiguratorController')
    ->only(['edit', 'update']);

    Route::get('view-media/{model_id}', 'SellController@viewMedia');

    //common controller for document & note
    Route::get('get-document-note-page', 'DocumentAndNoteController@getDocAndNoteIndexPage');
    Route::post('post-document-upload', 'DocumentAndNoteController@postMedia');
    Route::resource('note-documents', 'DocumentAndNoteController');
    Route::resource('purchase-order', 'PurchaseOrderController');
    Route::get('get-purchase-orders/{contact_id}', 'PurchaseOrderController@getPurchaseOrders');
    Route::get('get-purchase-order-lines/{purchase_order_id}', 'PurchaseController@getPurchaseOrderLines');
    Route::get('edit-purchase-orders/{id}/status', 'PurchaseOrderController@getEditPurchaseOrderStatus');
    Route::put('update-purchase-orders/{id}/status', 'PurchaseOrderController@postEditPurchaseOrderStatus');
    Route::resource('sales-order', 'SalesOrderController')->only(['index']);
    Route::get('get-sales-orders/{customer_id}', 'SalesOrderController@getSalesOrders');
    Route::get('get-sales-order-lines', 'SellPosController@getSalesOrderLines');
    Route::get('edit-sales-orders/{id}/status', 'SalesOrderController@getEditSalesOrderStatus');
    Route::put('update-sales-orders/{id}/status', 'SalesOrderController@postEditSalesOrderStatus');
    Route::get('reports/activity-log', 'ReportController@activityLog');
    Route::get('reports/outside-logins', 'ReportController@outsideLoginsReport');
    Route::get('user-location/{latlng}', 'HomeController@getUserLocation');

    // Browser-based runner for the Nivessa Backend xlsx imports.
    // Sarah has no SSH; this page uploads the xlsx and streams artisan output back.
    Route::get('/admin/nivessa-backend-import', 'NivessaBackendImportController@index');
    Route::post('/admin/nivessa-backend-import/chunk', 'NivessaBackendImportController@chunk')->middleware('admin.only');
    Route::post('/admin/nivessa-backend-import/run', 'NivessaBackendImportController@run')->middleware('admin.only');

    // Channel Sales Sync — pull nivessa.com web orders + space rentals and
    // Discogs marketplace orders into ERP transactions (ERP = source of truth).
    // Dry-run/commit, streams artisan output. No SSH needed.
    Route::get('/admin/channel-sales-sync', 'ChannelSalesSyncController@index');
    Route::post('/admin/channel-sales-sync/web', 'ChannelSalesSyncController@runWeb')->middleware('admin.only');
    Route::post('/admin/channel-sales-sync/discogs', 'ChannelSalesSyncController@runDiscogs')->middleware('admin.only');
    Route::post('/admin/channel-sales-sync/webhook', 'ChannelSalesSyncController@saveWebhook')->middleware('admin.only');

    // ABC import — externally-computed sales-based classification overrides
    // the live inventory-value ABC used in ICA + ABC report.
    Route::get('/admin/abc-import', 'AbcImportController@index');
    Route::post('/admin/abc-import/preview', 'AbcImportController@preview');
    Route::post('/admin/abc-import/recalculate', 'AbcImportController@recalculate')->middleware('admin.only');
    Route::post('/admin/abc-import/save', 'AbcImportController@save')->middleware('admin.only');
    Route::post('/admin/abc-import/clear', 'AbcImportController@clear')->middleware('admin.only');

    // Discogs street-date backfill — fills New Releases' street date field
    // from the linked Discogs release, only where it's currently blank.
    Route::get('/admin/discogs-street-dates', 'DiscogsStreetDateController@index');
    Route::post('/admin/discogs-street-dates/run', 'DiscogsStreetDateController@run')->middleware('admin.only');

    // Sarah 2026-05-15 — Discogs inventory bulk import. Browser drives the
    // 60-req/min rate limit by serializing one page per AJAX call, snapshots
    // to storage/app/discogs-inventory-snapshots/{id}/listings.ndjson, then
    // bulk-inserts one ERP product per listing into a dedicated location.
    Route::get('/admin/discogs-import-inventory', 'DiscogsInventoryImportController@index');
    Route::post('/admin/discogs-import-inventory/snapshot-start', 'DiscogsInventoryImportController@snapshotStart');
    Route::post('/admin/discogs-import-inventory/snapshot-page', 'DiscogsInventoryImportController@snapshotPage');
    Route::post('/admin/discogs-import-inventory/status', 'DiscogsInventoryImportController@status');
    Route::post('/admin/discogs-import-inventory/preview', 'DiscogsInventoryImportController@preview');
    Route::post('/admin/discogs-import-inventory/apply', 'DiscogsInventoryImportController@apply')->middleware('admin.only');
    Route::get('/admin/discogs-import-inventory/dupes/{snapshotId}', 'DiscogsInventoryImportController@downloadDupes');
    Route::post('/admin/discogs-import-inventory/cleanup-duplicates', 'DiscogsInventoryImportController@cleanupDuplicates')->middleware('admin.only');
    Route::post('/admin/discogs-import-inventory/reconcile-csv', 'DiscogsInventoryImportController@reconcileCsv')->middleware('admin.only');
    Route::post('/admin/discogs-import-inventory/toggle-visibility', 'DiscogsInventoryImportController@toggleVisibility');
    Route::get('/admin/discogs-import-inventory/roles', 'DiscogsInventoryImportController@rolesForLocation');
    Route::post('/admin/discogs-import-inventory/set-pos-access', 'DiscogsInventoryImportController@setPosAccess');
    Route::post('/admin/discogs-import-inventory/backfill-categories', 'DiscogsInventoryImportController@backfillCategories')->middleware('admin.only');
    Route::post('/admin/discogs-import-inventory/warehouse-sealed-cost', 'DiscogsInventoryImportController@warehouseSealedCost')->middleware('admin.only');
    Route::get('/admin/inventory-value-by-location', 'DiscogsInventoryImportController@inventoryValueByLocation');
    Route::post('/admin/discogs-import-inventory/warehouse-sealed-cost-restore', 'DiscogsInventoryImportController@warehouseSealedCostRestoreEntered')->middleware('admin.only');

    // Flat-rate cost price rules (accountant punch list). Backfills missing
    // default_purchase_price on variations by category. Preview then Apply.
    Route::get('/admin/cost-price-rules', 'CostPriceRulesController@index');
    Route::post('/admin/cost-price-rules/run', 'CostPriceRulesController@run')->middleware('admin.only');

    // Per-employee Pico/Hollywood assignment for Tasks visibility (location
    // permissions can't tell most staff apart — see TaskStoreAssignmentsController).
    Route::get('/admin/task-store-assignments', 'TaskStoreAssignmentsController@index')->name('task-store-assignments.index');
    Route::post('/admin/task-store-assignments/save', 'TaskStoreAssignmentsController@save')->name('task-store-assignments.save');

    // Help assistant key config (self-serve, no SSH / .env editing needed).
    Route::get('/admin/help-assistant', 'HelpAssistantSettingsController@index')->name('help-assistant.settings');
    Route::post('/admin/help-assistant/save', 'HelpAssistantSettingsController@save')->middleware('admin.only');
    Route::get('/admin/help-assistant/questions', 'HelpAssistantController@questions')->name('help-assistant.questions');
    Route::get('/admin/help-knowledge', 'HelpKnowledgeController@index')->name('help-knowledge.index');
    Route::post('/admin/help-knowledge', 'HelpKnowledgeController@save');
    Route::post('/admin/help-knowledge/delete', 'HelpKnowledgeController@delete')->middleware('admin.only');

    // Consumable supplies tracker (waters, bags, paper, sleeves). The help
    // assistant reads this to answer "are we low on X / when's the next shipment".
    Route::get('/admin/supplies', 'SuppliesController@index')->name('supplies.index');
    Route::post('/admin/supplies/save', 'SuppliesController@save');

    // Supply requests. Any staff member can submit + see their own requests
    // (status / ordered date / ETA / tracking). Managers mark ordered and add
    // tracking from the /admin view. JSON-backed (storage/app/supply_requests.json).
    Route::get('/supply-requests', 'SupplyRequestController@myRequests')->name('supply-requests.my');
    Route::post('/supply-requests', 'SupplyRequestController@submit')->name('supply-requests.submit');
    Route::get('/admin/supply-requests', 'SupplyRequestController@admin')->name('supply-requests.admin');
    Route::post('/admin/supply-requests/update', 'SupplyRequestController@update')->name('supply-requests.update');

    // Morning opening checklist. Staff-facing: the opening person checks each
    // item off and submits; we log who opened, when, and what was left undone.
    // JSON-backed (storage/app/opening_checklist.json).
    Route::get('/opening-checklist', 'OpeningChecklistController@index')->name('opening-checklist.index');
    Route::post('/opening-checklist', 'OpeningChecklistController@complete')->name('opening-checklist.complete');

    // Evening closing checklist (mirror of the opening one).
    Route::get('/closing-checklist', 'ClosingChecklistController@index')->name('closing-checklist.index');
    Route::post('/closing-checklist', 'ClosingChecklistController@complete')->name('closing-checklist.complete');

    // Onboarding / Offboarding checklists (HR). Admin + Fatteen only — gated in
    // the controller. JSON-backed (storage/app/employee_checklist.json).
    Route::get('/employee-checklist', 'EmployeeChecklistController@index')->name('employee-checklist.index');
    Route::post('/employee-checklist', 'EmployeeChecklistController@complete')->name('employee-checklist.complete');
    Route::post('/employee-checklist/send-offer', 'EmployeeChecklistController@sendOffer')->name('employee-checklist.send-offer');

    // Phone playbook — how to answer calls, triage them, and locate a record
    // across both stores. Read-only reference styled to match /pos/create.
    Route::get('/phone-playbook', 'PhonePlaybookController@index')->name('phone-playbook.index');

    // Fatteen's daily checklist. Recurring tasks that reset each day; auto-saves
    // per checkbox. Admin + Fatteen only — gated in the controller. JSON-backed
    // (storage/app/daily_checklist.json).
    Route::get('/daily-checklist', 'DailyChecklistController@index')->name('daily-checklist.index');
    Route::post('/daily-checklist/toggle', 'DailyChecklistController@toggle')->name('daily-checklist.toggle');
    Route::post('/daily-checklist/toggle-periodic', 'DailyChecklistController@togglePeriodic')->name('daily-checklist.toggle-periodic');
    Route::get('/fatteen-goals', 'DailyChecklistController@goalsPage')->name('fatteen-goals');
    Route::get('/open-items', 'DailyChecklistController@openItems')->name('open-items');
    Route::post('/open-items/act', 'DailyChecklistController@openItemsAct')->name('open-items.act');
    Route::post('/open-items/draft', 'DailyChecklistController@openItemsDraft')->name('open-items.draft');
    Route::post('/daily-checklist/wrapup', 'DailyChecklistController@saveWrapup')->name('daily-checklist.wrapup');
    Route::post('/daily-checklist/goals/log', 'DailyChecklistController@logGoal')->name('daily-checklist.goals.log');
    Route::post('/daily-checklist/goals/review', 'DailyChecklistController@reviewGoal')->name('daily-checklist.goals.review');
    Route::post('/daily-checklist/goals/metrics', 'DailyChecklistController@saveGoalMetrics')->name('daily-checklist.goals.metrics');

    // Manager Checklist: recurring duties for the two store managers (Zakary
    // at Pico, Luis at Hollywood) — daily/weekly/monthly items reset on their
    // own schedule; each manager only ever checks off their own. Fixed item
    // list lives in ManagerChecklistController; completion records live in
    // the manager_checklist_completions table (see migration
    // 2026_08_28_090000_create_manager_checklist_completions_table).
    Route::get('/manager-checklist', 'ManagerChecklistController@index')->name('manager-checklist.index');
    Route::post('/manager-checklist/toggle', 'ManagerChecklistController@toggle')->name('manager-checklist.toggle');
    // Owner/admin summary — both managers side by side, current period + last 7 days.
    Route::get('/admin/manager-checklists', 'ManagerChecklistController@adminSummary')->name('manager-checklist.admin');

    // Manager Check-ins: short report the managers fill out after each weekly
    // 1:1 (highlight, lowlight, ERP asks, ideas) so Jon sees every employee.
    // JSON sidecar storage/app/manager_checkins.json, no migration.
    // Pay on Clover (REST Pay Display) setup + POS endpoints
    Route::get('/admin/clover-pay', 'CloverPayController@index');
    Route::post('/admin/clover-pay/app', 'CloverPayController@saveApp')->middleware('admin.only');
    Route::post('/admin/clover-pay/location', 'CloverPayController@saveLocation')->middleware('admin.only');
    Route::get('/admin/clover-pay/connect', 'CloverPayController@connect');
    Route::post('/admin/clover-pay/ping', 'CloverPayController@ping');
    Route::get('/pos/clover-pay/status', 'CloverPayController@status');
    Route::post('/pos/clover-pay/pay', 'CloverPayController@pay');
    Route::post('/pos/clover-pay/recover', 'CloverPayController@recover');
    Route::post('/pos/clover-pay/cancel', 'CloverPayController@cancel');
    Route::get('/manager-checkins', 'ManagerCheckinController@index')->name('manager-checkins.index');
    Route::get('/manager-checkins/stats', 'ManagerCheckinController@stats')->name('manager-checkins.stats');
    Route::get('/manager-checkins/slack', 'ManagerCheckinController@slackPosts')->name('manager-checkins.slack');
    Route::post('/manager-checkins', 'ManagerCheckinController@store')->name('manager-checkins.store');
    Route::post('/manager-checkins/notes', 'ManagerCheckinController@saveNotes')->name('manager-checkins.notes');
    Route::post('/manager-checkins/one-on-one', 'ManagerCheckinController@saveOneOnOne')->name('manager-checkins.one-on-one');
    Route::post('/manager-checkins/updates', 'ManagerCheckinController@addUpdate')->name('manager-checkins.updates.add');
    Route::post('/manager-checkins/updates/delete', 'ManagerCheckinController@deleteUpdate')->name('manager-checkins.updates.delete');
    Route::post('/manager-checkins/delete', 'ManagerCheckinController@deleteCheckin')->name('manager-checkins.delete');

    // Manager Dashboard: Zakary sees Pico, Luis sees Hollywood (read-only).
    Route::get('/manager-dashboard', 'StoreManagerDashboardController@index')->name('manager-dashboard.index');
    Route::post('/manager-dashboard/sections', 'StoreManagerDashboardController@saveSection')->name('manager-dashboard.sections.save');
    Route::post('/manager-dashboard/sections/delete', 'StoreManagerDashboardController@deleteSection')->name('manager-dashboard.sections.delete');

    // Section Standards (first called Spot Checks): managers grade store
    // sections, staff see their results.
    Route::get('/section-standards', 'SpotCheckController@index');
    Route::get('/section-standards/mine', 'SpotCheckController@mine');
    Route::get('/section-standards/grade', 'SpotCheckController@grade');
    // The old address still saves, for pages that were open during the rename.
    foreach (['/section-standards', '/spot-checks'] as $base) {
        Route::post($base, 'SpotCheckController@store');
        Route::post($base . '/requirements', 'SpotCheckController@requirements');
        Route::post($base . '/schedule', 'SpotCheckController@schedule');
        Route::post($base . '/{id}/delete', 'SpotCheckController@destroy')->where('id', '[0-9]+');
    }
    Route::get('/spot-checks/{page?}', 'SpotCheckController@moved')->where('page', 'mine|grade');

    // EOS: V/TO, Accountability Chart, Rocks, Scorecard, Issues, To-dos and
    // the weekly L10 for the leadership team. JSON sidecar storage/app/eos.json.
    Route::get('/eos', 'EosController@index')->name('eos.index');
    Route::post('/eos', 'EosController@update')->name('eos.update');

    // The old Employee Tasks board was retired 2026-09-23 (never used: 0
    // completions). Its employee_tasks tables are left in place. Old links
    // and pinned favorites land on Tasks instead.
    Route::get('/employee-tasks', function () {
        return redirect()->route('tasks.index');
    });

    // Per-employee starred sidebar links. Each user can pin any left-menu link
    // (or a whole page, via a page's "Pin to my sidebar" button) to a personal
    // Favorites group at the top of the sidebar. Per-user JSON sidecar, no
    // migration; nobody else sees your stars. See SidebarFavoriteController.
    Route::post('/sidebar-favorites/toggle', 'SidebarFavoriteController@toggle')->name('sidebar-favorites.toggle');
    Route::get('/sidebar-usage', function () {
        abort_unless(auth()->user()->can('business_settings.access'), 403);
        $report = \App\Utils\NavUsage::report(\Menu::instance('admin-sidebar-menu'));
        $rows = collect($report['items'])->reject(function ($r) {
            return in_array($r['title'], ['Connector'], true);
        })->sortByDesc('score')->values()->all();
        return view('sidebar_usage', ['report' => $report, 'rows' => $rows, 'minDays' => \App\Utils\NavUsage::MIN_DAYS]);
    })->name('sidebar-usage');

    // Listing commissions owed to staff for items they listed. Derived live
    // from products.created_by + users.cmmsn_percent × sell price; "paid" is
    // tracked in storage/app/listing-commission-payouts.json (no migration).
    Route::post('/staff-notice/acknowledge', 'StaffNoticeController@acknowledge');
    Route::get('/admin/staff-notice', 'StaffNoticeController@index')->middleware('admin.only');
    Route::post('/admin/staff-notice/{userId}/clear', 'StaffNoticeController@clear')->middleware('admin.only');
    Route::get('/admin/listing-commissions', 'ListingCommissionController@index');
    Route::post('/admin/listing-commissions/mark-paid', 'ListingCommissionController@markPaid')->middleware('admin.only');
    Route::post('/admin/listing-commissions/undo-payout', 'ListingCommissionController@undoPayout')->middleware('admin.only');
    // Sales-goal bonus payouts (own ledger: storage/app/sales-commission-payouts.json).
    Route::post('/admin/listing-commissions/mark-sales-paid', 'ListingCommissionController@markSalesPaid')->middleware('admin.only');
    Route::post('/admin/listing-commissions/undo-sales-payout', 'ListingCommissionController@undoSalesPayout')->middleware('admin.only');
    // One-click: mark listing + sales commission paid together.
    Route::post('/admin/listing-commissions/mark-all-paid', 'ListingCommissionController@markAllPaid')->middleware('admin.only');
    // Record the exact amount actually handed to someone (e.g. cash), so the
    // ledger matches reality even if the calculated figure had drifted.
    Route::post('/admin/listing-commissions/record-payment', 'ListingCommissionController@recordPayment')->middleware('admin.only');
    // Freeze/unfreeze a payroll run: lock everyone's owed into a snapshot so the
    // numbers can't drift while you pay them.
    Route::post('/admin/listing-commissions/freeze', 'ListingCommissionController@freeze')->middleware('admin.only');
    Route::post('/admin/listing-commissions/unfreeze', 'ListingCommissionController@unfreeze')->middleware('admin.only');
    // Bulk-record a past payroll from pasted rows (name, listing, sales). Skips
    // anything already on the ledger so re-pasting can't double-count.
    Route::post('/admin/listing-commissions/bulk-record', 'ListingCommissionController@bulkRecord')->middleware('admin.only');
    // Listening Party Bonus: pick date + time window + store + %, pull that
    // window's sales, split the % among the staff who worked the party, and log
    // each person's share to the (undoable) sales payout ledger.
    // Store manager bonus (Sarah 2026-11-12, starts 12/1): Luis/Zak, 2% of
    // store growth vs last year if within labor budget. Owners + Fatteen see
    // all; each manager sees only his own store.
    Route::get('/admin/manager-bonus', 'ManagerBonusController@index');
    Route::post('/admin/manager-bonus/mark-paid', 'ManagerBonusController@markPaid')->middleware('admin.only');
    Route::post('/admin/manager-bonus/undo', 'ManagerBonusController@undo')->middleware('admin.only');
    Route::post('/admin/manager-bonus/plan', 'ManagerBonusController@savePlan')->middleware('admin.only');
    Route::get('/admin/party-bonus', 'ListingCommissionController@partyBonus');
    Route::post('/admin/party-bonus/pay', 'ListingCommissionController@partyBonusPay')->middleware('admin.only');
    // Shift Commission: per-shift commission for a date + store. 2% of sales
    // (split among floor staff sharing the one register), plus the individual
    // 2% over-goal bonus (not split), using the ERP's own goal numbers.
    Route::get('/admin/shift-commission', 'ListingCommissionController@shiftCommission');
    Route::post('/admin/shift-commission/apply', 'ListingCommissionController@partySplitApply')->middleware('admin.only');
    Route::post('/admin/shift-commission/undo', 'ListingCommissionController@partySplitUndo')->middleware('admin.only');

    // Payroll Calculator (admin-only). Hours from Clover clock in/out (pasted or
    // uploaded per pay period), OT via CA daily rule, late flags vs the Sling
    // schedule, plus live listing + sales commission, and a QuickBooks entry
    // panel. Config + hours live in storage/app/payroll/* (no migration).
    Route::get('/payroll', 'PayrollController@index');
    Route::get('/payroll/export.csv', 'PayrollController@exportCsv');
    Route::post('/payroll/import-hours', 'PayrollController@importHours');
    Route::post('/payroll/shift', 'PayrollController@saveShift');
    Route::post('/payroll/save-rates', 'PayrollController@saveRates');
    Route::post('/payroll/freelancer', 'PayrollController@saveFreelancer');
    Route::post('/payroll/freelancer/delete', 'PayrollController@deleteFreelancer');
    Route::post('/payroll/save-notes', 'PayrollController@saveNotes');
    Route::post('/payroll/hide', 'PayrollController@hide');
    Route::post('/payroll/unhide', 'PayrollController@unhide');
    Route::post('/payroll/save-run', 'PayrollController@saveRun');
    Route::post('/payroll/load-erp-hours', 'PayrollController@loadErpHours');
    Route::post('/payroll/commission-mode', 'PayrollController@saveCommissionMode');
    Route::post('/payroll/adjust', 'PayrollController@saveAdjustment');
    Route::post('/payroll/adjust/delete', 'PayrollController@deleteAdjustment');

    // Time clock admin (Sarah 2026-10-13), admin-only in the controller.
    Route::get('/reports/timecards', 'TimeClockController@timecards');
    Route::get('/reports/timecards/export.csv', 'TimeClockController@exportCsv');
    Route::post('/reports/timecards/save', 'TimeClockController@savePunch');
    Route::post('/reports/timecards/void', 'TimeClockController@voidPunch');
    Route::get('/time-clock/settings', 'TimeClockController@settingsPage');
    Route::post('/time-clock/settings/stores', 'TimeClockController@saveStores');
    Route::post('/time-clock/settings/allow-ip', 'TimeClockController@allowIp');
    Route::post('/time-clock/settings/pin', 'TimeClockController@setPin');
    Route::post('/time-clock/settings/pin/clear', 'TimeClockController@clearPin');
    Route::post('/time-clock/settings/pins/bulk', 'TimeClockController@bulkPins');
    Route::post('/time-clock/settings/revoke', 'TimeClockController@revokeDevice');
    Route::post('/time-clock/settings/setup-link', 'TimeClockController@setupLink');
    Route::post('/time-clock/settings/pins/slack', 'TimeClockController@slackPins');
    Route::post('/time-clock/settings/pins/slack-resend', 'TimeClockController@slackResend');
    Route::post('/time-clock/settings/slack-id', 'TimeClockController@saveSlackId');
    Route::post('/time-clock/settings/pos-managers', 'TimeClockController@savePosManagers');
    Route::post('/time-clock/settings/pos-backfill', 'TimeClockController@posBackfill');
    Route::get('/time-clock/qr', 'TimeClockController@qrSheet');

    // One-shot cleanup: historical xlsx import wrote some transactions with
    // future dates (typos / no-year rows defaulting to 2026). Rewrites them
    // to the 1st of the month encoded in the import source slug.
    Route::get('/admin/fix-imported-dates', 'FixImportedDatesController@index');
    Route::post('/admin/fix-imported-dates/run', 'FixImportedDatesController@run')->middleware('admin.only');

    // One-shot cleanup: re-parse the In Store New & Used Sales sheet from
    // the uploaded xlsx and rewrite each transaction_date to the actual
    // per-row Sold Date (col P) / Bought Date (col F). Snapshot + undo via
    // /admin/admin-action-history.
    Route::get('/admin/fix-in-store-sold-dates', 'FixInStoreSoldDatesController@index');
    Route::post('/admin/fix-in-store-sold-dates/run', 'FixInStoreSoldDatesController@run')->middleware('admin.only');

    // One-shot cleanup: website/Discogs sales pushed into the ERP before the
    // 2026-07-06 timezone fix stored transaction_date in UTC (showed ~7h ahead
    // on the recon feed). Sets each back to its correct local time (= created_at).
    // Snapshot + undo via /admin/admin-action-history (action 'fix-web-sync-times').
    Route::get('/admin/fix-web-sync-times', 'FixWebSyncTimesController@index');
    Route::post('/admin/fix-web-sync-times/run', 'FixWebSyncTimesController@run')->middleware('admin.only');

    // Per-row date editor for the leftover In Store transactions whose date
    // is still > CUTOFF after the bulk fix. Lists artist/title/amount so we
    // can pick the right date for each. Snapshot + undo via admin-action-history.
    Route::get('/admin/fix-stray-in-store-date', 'FixStrayInStoreDateController@index');
    Route::post('/admin/fix-stray-in-store-date/run', 'FixStrayInStoreDateController@run')->middleware('admin.only');

    // Store-mistag fixer — for ERP sales rung before the 2026-05-11 duty
    // picker landed, when HW sales sometimes got stored with Pico's
    // location_id (or vice versa). Matches ERP final_total + minute
    // against Clover charges at a different store; lets Sarah retag with
    // snapshot + undo.
    Route::get('/admin/store-mistag-fix', 'StoreMistagFixController@index');
    Route::post('/admin/store-mistag-fix/run', 'StoreMistagFixController@run')->middleware('admin.only');

    // Flip the channel on a single ERP sale (e.g. whatnot → discogs)
    // with snapshot to admin-snapshots. Manolo's Discogs-pickup case
    // 2026-05-15 was the trigger.
    Route::get('/admin/fix-channel', 'FixSaleChannelController@index');
    Route::post('/admin/fix-channel/apply', 'FixSaleChannelController@apply')->middleware('admin.only');

    // One-shot: apply Sarah's 2026-05-13 register reconciliation findings
    // (CARD→CASH on #18694, manual match #18696 ↔ Clover Interpol pair,
    // notes on #18680 exchange + Bonnie Raitt orphan). Snapshots to
    // /admin/admin-action-history.
    Route::get('/admin/apply-may-13-reconciliation', 'ApplyMay13ReconciliationController@index');
    Route::post('/admin/apply-may-13-reconciliation/run', 'ApplyMay13ReconciliationController@apply');

    // One-shot cleanup: clears future created_at / updated_at on products
    // (sync TZ drift wrote them). Snapshots the BEFORE state so it can be
    // undone via /admin/admin-action-history.
    Route::get('/admin/fix-future-product-dates', 'FixFutureProductDatesController@index');
    Route::post('/admin/fix-future-product-dates/run', 'FixFutureProductDatesController@run')->middleware('admin.only');

    // Read-only audit: per-day overlap between ERP-native and xlsx-imported
    // sells. Flags Sep 2025+ overlaps as likely duplicates (ERP was live).
    Route::get('/admin/import-duplicate-check', 'ImportDuplicateCheckController@index');

    // Lists products where exc-tax / inc-tax purchase prices disagree (legacy
    // tax-math artifact — Nivessa has resale cert so they should always match).
    // One-click aligns both columns to a chosen value.
    Route::get('/admin/purchase-price-mismatch', 'PurchasePriceMismatchController@index');
    Route::post('/admin/purchase-price-mismatch/run', 'PurchasePriceMismatchController@run')->middleware('admin.only');

    // One-time backfill for the 6 Slack-only cash buys on 2026-05-13.
    // Idempotent — already-filed entries are skipped on re-run.
    Route::get('/admin/backfill-cash-buys', 'BackfillCashBuysController@index');
    Route::post('/admin/backfill-cash-buys/run', 'BackfillCashBuysController@run')->middleware('admin.only');

    // Sister page: variations whose POS sticker (default_sell_price) is below
    // the price entered on the Add Purchase form (sell_price_inc_tax) — the
    // signature of the May 1, 2026 tax-deflation bug. Shows estimated lost
    // revenue and one-click backfills the sticker up to the entered price.
    Route::get('/admin/sell-price-mismatch', 'SellPriceMismatchController@index');
    Route::post('/admin/sell-price-mismatch/run', 'SellPriceMismatchController@run')->middleware('admin.only');

    // Recovery for variations whose cost was zeroed by the 2026-04-27 backfill.
    // Pulls the most recent purchase_lines entry per variation and copies it back.
    Route::get('/admin/recover-zeroed-costs', 'RecoverZeroedCostsController@index');
    Route::post('/admin/recover-zeroed-costs/run', 'RecoverZeroedCostsController@run')->middleware('admin.only');

    // CHOOSE-ROLE INSTALLER ROUTES TEMPORARILY REMOVED — caused outage 2026-04-29.
    // Controller files + view files preserved on disk for re-enable later.

    // One-shot installer for cash_registers.safe_drop_amount. Lets Sarah add
    // just this column without running every other pending migration —
    // `php artisan migrate --force` is high-risk because one bad migration
    // takes the site down. This installer is scope-limited and idempotent.
    Route::get('/admin/install-safe-drop-column', 'InstallSafeDropColumnController@index');
    Route::post('/admin/install-safe-drop-column/run', 'InstallSafeDropColumnController@run')->middleware('admin.only');

    // One-shot installer for the cash_deposits table — the per-deposit log
    // behind the post-it deposit numbers (Deposit #N) shown when a cashier
    // drops cash to the safe. Same scope-limited, idempotent pattern.
    Route::get('/admin/install-cash-deposits-table', 'InstallCashDepositsTableController@index');
    Route::post('/admin/install-cash-deposits-table/run', 'InstallCashDepositsTableController@run')->middleware('admin.only');

    // Set where each store's deposit numbering continues from — used when
    // physical deposits happened before the log existed (so #1/#2 were
    // never recorded and the counter should resume at #3, etc.).
    Route::get('/admin/deposit-number-tool', 'DepositNumberToolController@index');
    Route::post('/admin/deposit-number-tool/run', 'DepositNumberToolController@run')->middleware('admin.only');

    // Same pattern, different column. Adds clover_reconciliations.employee_key
    // + index cr_bdek so the per-cashier "Mark reconciled" + notes textarea
    // on the EOD reconciliation page can save. Sarah 2026-05-08: notes save
    // was failing because the run-migrations workflow couldn't SSH from
    // GitHub-runner IPs the server's firewall doesn't whitelist.
    Route::get('/admin/install-employee-key-column', 'InstallEmployeeKeyColumnController@index');
    Route::post('/admin/install-employee-key-column/run', 'InstallEmployeeKeyColumnController@run')->middleware('admin.only');

    // History of destructive admin backfills with one-click Undo. Every /admin/*
    // /run endpoint that mutates rows in bulk should write a snapshot here first.
    Route::get('/admin/admin-action-history', 'AdminActionHistoryController@index');
    Route::get('/admin/admin-action-history/artist-fills', 'AdminActionHistoryController@artistFills');
    Route::get('/admin/admin-action-history/view/{key}', 'AdminActionHistoryController@show');
    Route::post('/admin/admin-action-history/undo', 'AdminActionHistoryController@undo')->middleware('admin.only');

    // Re-ring Alec's 103-item Pico cash sale (6/20/26 7:23pm) that 500'd on the
    // old max_input_vars limit before the fix — no transaction was saved and no
    // stock moved. Preview resolves each barcode + shows stock; Apply snapshots
    // + creates the sale via the normal POS logic. Undoable via
    // admin-action-history (action 'ring-backfill' -> TransactionUtil::deleteSale).
    Route::get('/admin/ring-backfill', 'RingBackfillController@index');
    Route::post('/admin/ring-backfill/apply', 'RingBackfillController@apply')->middleware('admin.only');

    // Guarded bulk-apply of the legacy Nivessa store credit. Preview shows the
    // safe-to-credit contacts (zero balance, never credited); Apply snapshots
    // balances first and is undoable via admin-action-history
    // (action 'apply-legacy-store-credit'). Never touches anyone who already
    // has a balance — see /admin/store-credit-review.
    Route::get('/admin/apply-legacy-store-credit', 'ApplyLegacyStoreCreditController@preview');
    Route::post('/admin/apply-legacy-store-credit/run', 'ApplyLegacyStoreCreditController@apply')->middleware('admin.only');

    // Direct cost-update path for when the regular product-edit form is
    // misbehaving for a given user (see Fatteen 2026-05-14). Search → set
    // new cost → snapshot + write. Undoable via admin-action-history.
    Route::get('/admin/update-product-cost', 'UpdateProductCostController@index');
    Route::post('/admin/update-product-cost/run', 'UpdateProductCostController@run')->middleware('admin.only');

    // Reassign a day's sales + listings from one user to another when staff
    // rang up / listed under the wrong login. Preview with per-row checkboxes
    // → snapshot created_by → move. Undoable via admin-action-history
    // (action 'reassign-user-created-by').
    Route::get('/admin/reassign-user-activity', 'ReassignUserActivityController@index');
    Route::post('/admin/reassign-user-activity/run', 'ReassignUserActivityController@run')->middleware('admin.only');

    // Read-only diagnostic: finalized sell revenue by store x month x
    // import_source, to explain the LFL report's prior-year n/a cells.
    Route::get('/admin/lfl-data-coverage', 'LflDataCoverageController@index');

    // Move the historical importer's misfiled store-agnostic in-store sells
    // (defaulted to Hollywood pre-June-2024) to Pico, where they belong.
    // Preview + snapshot/undo via admin-action-history ('reassign-import-location').
    Route::get('/admin/move-import-location', 'MoveImportLocationController@index');
    Route::post('/admin/move-import-location/run', 'MoveImportLocationController@run')->middleware('admin.only');

    // Import the one parked historical sheet (Hollywood Aug 2024) whose broken
    // #REF! price header made the bulk importer skip it. Snapshot/undo via
    // admin-action-history ('nivessa-sheet-import').
    Route::get('/admin/import-aug2024-hollywood', 'ImportAug2024HollywoodController@index');
    Route::post('/admin/import-aug2024-hollywood/run', 'ImportAug2024HollywoodController@run');

    // Import all the historical sheets the bulk importer parked due to broken
    // price headers (Pico Apr/May 25, HW Jan 25, HW Nov 24, in-store Dec 23).
    // Snapshot/undo via admin-action-history ('nivessa-sheet-import').
    Route::get('/admin/import-parked-sheets', 'ImportParkedSheetsController@index');
    Route::get('/admin/baseline-breakdown', 'BaselineBreakdownController@index');
    Route::get('/admin/live-pos-timeline', 'LivePosTimelineController@index');
    Route::get('/admin/overlap-proof', 'OverlapProofController@index');
    Route::get('/admin/clover-recon-lfl', 'CloverReconLflController@index');
    Route::get('/admin/clover-gap-preview', 'CloverGapPreviewController@index');
    Route::get('/admin/clover-hw-breakdown', 'CloverHwBreakdownController@index');
    Route::post('/admin/import-parked-sheets/run', 'ImportParkedSheetsController@run')->middleware('admin.only');

    // Store-wide scan for duplicate label print runs (double-logged
    // labels_printed activity_log rows) that inflate "labeled" totals and
    // commission. Review + remove checked dupes; snapshot/undo via
    // admin-action-history (action 'remove-label-duplicates').
    Route::get('/admin/label-duplicates', 'LabelDuplicatesController@index');
    Route::post('/admin/label-duplicates/remove', 'LabelDuplicatesController@remove');

    // Diagnostic viewer for ProductController@update — captures every attempt
    // (cost fields, before/after, any exception) to storage/product-update-debug/
    // so we can see why saves silently fail.
    Route::get('/admin/product-update-debug', 'ProductUpdateDebugController@index');

    // Pinpoint the actual rows wiped by the 2026-04-27 backfill so Sohaib's
    // surgical restore from the 04-24 backup hits only the victims.
    Route::get('/admin/wipe-audit', 'WipeAuditController@index');
    Route::get('/admin/wipe-audit/csv', 'WipeAuditController@csv');

    // Audit log of cashier-edited prices at the POS. Inline price edit is
    // now enabled for cashiers (no managers on the floor) — this lets Sarah
    // scan overrides after the fact instead of approving each one.
    Route::get('/admin/pos-overrides', 'PosPriceOverrideController@index');
    Route::post('/admin/pos-overrides/setup', 'PosPriceOverrideController@setup');
    Route::post('/admin/pos-overrides/fix-sticker', 'PosPriceOverrideController@fixSticker');

    // Read-only audit log of manager-approved returns/exchanges. Returns now
    // require manager sign-off (gate lives in SellReturnController@store); this
    // surfaces who returned what, who approved it, and why.
    Route::get('/admin/return-approvals', 'ReturnApprovalController@index');

    // Cashier-side "quick receive at the till" + its audit log. When the
    // customer brings a record that the system says is out of stock, the
    // cashier confirms and we receive 1 unit at the current store, log it,
    // and add it to the sale. Same trust-but-audit pattern as price overrides.
    Route::get('/admin/pos-quick-receives', 'PosQuickReceiveController@index');
    Route::post('/admin/pos-quick-receives/setup', 'PosQuickReceiveController@setup');
    Route::post('/admin/pos-quick-receives/undo', 'PosQuickReceiveController@undo');
    Route::post('/sells/pos/quick-receive', 'PosQuickReceiveController@store');

    // AMS invoice importer: drop the AMS PDF, match UPCs, create a purchase order.
    Route::get('/admin/ams-invoice-import', 'AmsInvoiceImportController@index');
    Route::post('/admin/ams-invoice-import/preview', 'AmsInvoiceImportController@preview');
    Route::post('/admin/ams-invoice-import/apply', 'AmsInvoiceImportController@apply');
    Route::get('/admin/alliance-invoice-import', 'AmsInvoiceImportController@allianceIndex');
    Route::post('/admin/alliance-invoice-import/preview', 'AmsInvoiceImportController@alliancePreview');
    Route::post('/admin/alliance-invoice-import/apply', 'AmsInvoiceImportController@allianceApply');
    Route::get('/admin/vinylfuture-invoice-import', 'AmsInvoiceImportController@vinylfutureIndex');
    Route::post('/admin/vinylfuture-invoice-import/preview', 'AmsInvoiceImportController@vinylfuturePreview');
    Route::post('/admin/vinylfuture-invoice-import/apply', 'AmsInvoiceImportController@vinylfutureApply');
    Route::get('/admin/matador-invoice-import', 'AmsInvoiceImportController@matadorIndex');
    Route::post('/admin/matador-invoice-import/preview', 'AmsInvoiceImportController@matadorPreview');
    Route::post('/admin/matador-invoice-import/apply', 'AmsInvoiceImportController@matadorApply');
    Route::get('/admin/posterswholesale-invoice-import', 'AmsInvoiceImportController@posterswholesaleIndex');
    // Supplier site login shown on that page (encrypted on the server; never put it in this public repo).
    Route::post('/admin/posterswholesale-invoice-import/login', 'AmsInvoiceImportController@posterswholesaleLogin');
    Route::post('/admin/posterswholesale-invoice-import/login/save', 'AmsInvoiceImportController@posterswholesaleLoginSave')->middleware('admin.only');
    Route::post('/admin/posterswholesale-invoice-import/preview', 'AmsInvoiceImportController@posterswholesalePreview');
    Route::post('/admin/posterswholesale-invoice-import/apply', 'AmsInvoiceImportController@posterswholesaleApply');
    Route::post('/admin/redeye-invoice-import/preview', 'AmsInvoiceImportController@redeyePreview');
    Route::post('/admin/redeye-invoice-import/apply', 'AmsInvoiceImportController@redeyeApply');
    Route::post('/admin/redeye-invoice-import/auto', 'AmsInvoiceImportController@redeyeAuto');
    // Every distributor invoice vs. its ERP purchase, gaps flagged.
    Route::get('/reports/distributor-invoice-audit', 'DistributorInvoiceAuditController@index');
    Route::post('/reports/distributor-invoice-audit/register', 'DistributorInvoiceAuditController@register');
    Route::post('/reports/distributor-invoice-audit/run-intake', 'DistributorInvoiceAuditController@runIntake');
    Route::post('/reports/distributor-invoice-audit/intake-settings', 'DistributorInvoiceAuditController@intakeSettings');

    // Diagnose why a specific staff member can't open POS. Lists every staff
    // user with the four POS gates (status, allow_login, user_type,
    // sell.create) + open-register status. Hit /admin/staff-pos-access?user=luis
    // to highlight a row.
    Route::get('/admin/staff-pos-access', 'StaffPosAccessController@index');

    // Read-only diagnostic for cash-register openings. Each row shows what
    // got saved (initial credit + safe_drop_amount) AND what the cashier
    // typed in the duty-picker opening_cash field (pulled from activity_log).
    // A non-zero Δ flags rows where the prefill was overridden on
    // /cash-register/create. Built 2026-05-13 after Manolo's $1,028 open
    // didn't match his reported ~$600 count + $100 safe drop.
    Route::get('/admin/cash-register-debug', 'CashRegisterDebugController@index');

    // Force-close cash registers that cashiers left open. Per-row close +
    // bulk "close all >20h" button. Each close snapshots the row first so
    // it's undoable via /admin/admin-action-history (action
    // 'force-close-register'). Closing_amount defaults to initial_amount
    // and closing_note flags the row as admin-force-closed.
    Route::get('/admin/force-close-registers', 'ForceCloseRegisterController@index');
    Route::post('/admin/force-close-registers/close-one', 'ForceCloseRegisterController@closeOne');
    Route::post('/admin/force-close-registers/close-stale', 'ForceCloseRegisterController@closeStale');
    Route::post('/admin/force-close-registers/delete-one', 'ForceCloseRegisterController@deleteOne')->middleware('admin.only');
    // Reassign an open register to a different cashier (wrong-login shift,
    // e.g. Mica rang up on Manolo's account). Snapshots user_id first;
    // undoable via admin-action-history (action 'reassign-register-user').
    Route::post('/admin/force-close-registers/reassign-one', 'ForceCloseRegisterController@reassignOne')->middleware('admin.only');
    // Correct a register's opening count (cashier missed bills at open).
    // Snapshots the old initial amount; undo via admin-action-history
    // (action 'adjust-register-opening').
    Route::post('/admin/force-close-registers/adjust-opening', 'ForceCloseRegisterController@adjustOpening')->middleware('admin.only');

    // Companion to /admin/cost-price-rules: lists every category that still
    // has $0-cost products, lets Sarah enter a cost per category inline,
    // applies the lot in one go with snapshot-for-undo.
    Route::get('/admin/remainder-costs', 'RemainderCostsController@index');
    Route::post('/admin/remainder-costs/run', 'RemainderCostsController@run')->middleware('admin.only');

    // One-shot diagnostic: did the Nivessa Backend xlsx imports land on prod?
    // Hit /admin/nivessa-import-status in the browser to see row counts per table.
    Route::get('/admin/nivessa-import-status', function () {
        $salesLike = 'nivessa_backend_sales_%';

        $txCount = \DB::table('transactions')
            ->where('import_source', 'like', $salesLike)
            ->count();
        $txMin = \DB::table('transactions')
            ->where('import_source', 'like', $salesLike)
            ->min('transaction_date');
        $txMax = \DB::table('transactions')
            ->where('import_source', 'like', $salesLike)
            ->max('transaction_date');
        $txBySheet = \DB::table('transactions')
            ->where('import_source', 'like', $salesLike)
            ->selectRaw('import_source, COUNT(*) as row_count')
            ->groupBy('import_source')
            ->orderByDesc('row_count')
            ->get();

        $sellLineCount = \DB::table('transaction_sell_lines')
            ->where('import_source', 'like', $salesLike)
            ->count();

        $scBase = \DB::table('contacts')
            ->where('import_source', 'nivessa_backend_store_credit');
        $storeCreditContacts = (clone $scBase)->count();
        // "Applied" = an adjust-credit audit line was appended to balance_notes
        // (see ContactController@adjustStoreCredit). "Pending" = still only the
        // import marker with no apply line and a zero balance.
        $storeCreditApplied = (clone $scBase)
            ->where('balance_notes', 'like', '%store-credit +%')
            ->count();
        $storeCreditPending = (clone $scBase)
            ->where(function ($q) {
                $q->whereNull('balance_notes')
                  ->orWhere('balance_notes', 'not like', '%store-credit +%');
            })
            ->count();
        $storeCreditBalanceNow = (float) (clone $scBase)->sum('balance');

        $customerWants = \DB::table('customer_wants')
            ->where('import_source', 'nivessa_backend_customer_asks')
            ->count();

        return response()->json([
            'historical_sales' => [
                'transactions' => $txCount,
                'sell_lines' => $sellLineCount,
                'date_range' => [$txMin, $txMax],
                'sheets_imported' => $txBySheet->count(),
                'by_sheet' => $txBySheet,
            ],
            'store_credit' => [
                'contacts_tagged' => $storeCreditContacts,
                'applied' => $storeCreditApplied,
                'pending' => $storeCreditPending,
                'balance_now' => round($storeCreditBalanceNow, 2),
            ],
            'customer_asks' => [
                'customer_wants' => $customerWants,
            ],
        ], 200, [], JSON_PRETTY_PRINT);
    });

    // Read-only review of the legacy store-credit pending list: per contact,
    // CSV amount vs current balance, plus duplicate-contact detection (same
    // phone, other id) so credit already in the system under another record is
    // flagged before any apply. JSON + a CSV download to eyeball offline.
    Route::get('/admin/store-credit-review', 'ApplyLegacyStoreCreditController@review');
    Route::get('/admin/store-credit-review.csv', 'ApplyLegacyStoreCreditController@reviewCsv');
});


Route::middleware(['EcomApi'])->prefix('api/ecom')->group(function () {
    Route::get('products/{id?}', 'ProductController@getProductsApi');
    //Route::get('categories', 'CategoryController@getCategoriesApi');
    Route::get('brands', 'BrandController@getBrandsApi');
    Route::post('customers', 'ContactController@postCustomersApi');
    Route::get('settings', 'BusinessController@getEcomSettings');
    Route::get('variations', 'ProductController@getVariationsApi');
    Route::post('orders', 'SellPosController@placeOrdersApi');
});

//common route
Route::middleware(['auth'])->group(function () {
    Route::get('/logout', 'Auth\LoginController@logout')->name('logout');
});

// CHOOSE-ROLE PICKER ROUTES TEMPORARILY REMOVED — caused outage 2026-04-29.
// ChooseRoleController.php + auth/choose_role.blade.php preserved on disk.

Route::middleware(['setData', 'auth', 'SetSessionData', 'language', 'timezone'])->group(function () {
    Route::get('/load-more-notifications', 'HomeController@loadMoreNotifications');
    Route::get('/get-total-unread', 'HomeController@getTotalUnreadNotifications');
    Route::get('/purchases/print/{id}', 'PurchaseController@printInvoice');
    Route::get('/purchases/{id}', 'PurchaseController@show');
    Route::get('/download-purchase-order/{id}/pdf', 'PurchaseOrderController@downloadPdf')->name('purchaseOrder.downloadPdf');
    Route::get('/sells/{id}', 'SellController@show');
    Route::get('/sells/{transaction_id}/print', 'SellPosController@printInvoice')->name('sell.printInvoice');
    Route::get('/download-sells/{transaction_id}/pdf', 'SellPosController@downloadPdf')->name('sell.downloadPdf');
    Route::get('/download-quotation/{id}/pdf', 'SellPosController@downloadQuotationPdf')
        ->name('quotation.downloadPdf');
    Route::get('/download-packing-list/{id}/pdf', 'SellPosController@downloadPackingListPdf')
        ->name('packing.downloadPdf');
    Route::get('/sells/invoice-url/{id}', 'SellPosController@showInvoiceUrl');
    Route::get('/show-notification/{id}', 'HomeController@showNotification');
});


// Were public until 11/15/26 (audit): now staff login required.
Route::middleware(['setData', 'auth', 'SetSessionData'])->group(function () {
    Route::get('/download-barcode' , [\App\Http\Controllers\ProductController::class , 'downloadBarCode']);
    Route::get('/purchases-download-demo-excel', 'PurchaseController@downloadDemoExcel')->name('purchases.download-demo-excel');
    Route::post('store-purchase-excel', 'PurchaseController@importExcel')->name('purchases.store-excel');
    Route::get('/import-purchase-excel-file', 'PurchaseController@importExcelFile')->name('purchases.import-excel-file');
});

Route::post('updateStock' , [\App\Http\Controllers\ProductController::class , 'updateStock'])->middleware(['auth', 'CheckUserLogin']);

// In-ERP "Ask the ERP" help assistant (floating widget on every page).
Route::middleware(['setData', 'auth', 'SetSessionData'])->group(function () {
    Route::post('help-assistant/message', 'HelpAssistantController@message')->name('help-assistant.message');
    // Search ERP box (top of the sidebar).
    Route::post('/erp-search/pick', 'ErpSearchController@pick')->middleware('throttle:120,1');
    Route::post('/erp-search/guess', 'ErpSearchController@guess')->middleware('throttle:40,1');
    // Pull list Picked / Can't find / note saves: kept out of the AdminSidebarMenu group, which made each save take 10-18s.
    Route::post('/pull-lists/{slug}/save', 'PullListController@save')->where('slug', '[a-z0-9-]+');
});
