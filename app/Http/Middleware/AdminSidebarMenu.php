<?php

namespace App\Http\Middleware;

use App\Utils\ModuleUtil;
use Closure;
use Menu;

class AdminSidebarMenu
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        if ($request->ajax()) {
            return $next($request);
        }

        Menu::create('admin-sidebar-menu', function ($menu) {
            $enabled_modules = !empty(session('business.enabled_modules')) ? session('business.enabled_modules') : [];

            $common_settings = !empty(session('business.common_settings')) ? session('business.common_settings') : [];
            $pos_settings = !empty(session('business.pos_settings')) ? json_decode(session('business.pos_settings'), true) : [];

            $is_admin = auth()->user()->hasRole('Admin#' . session('business.id')) ? true : false;
            //Home
            $menu->url(action('HomeController@index'), __('home.home'), ['icon' => 'fa fas fa-tachometer-alt', 'active' => request()->segment(1) == 'home'])->order(5);

            //End Shift — staff-facing, visible to everyone (non-cashiers like
            //Zella/Nick end their shift here; posts to #shift-notes).
            $menu->url(url('/shift-notes/end'), 'End Shift', ['icon' => 'fa fas fa-clock', 'active' => request()->segment(1) == 'shift-notes'])->order(6);

            //Bug Fixes: everyone reports bugs / fix requests and follows them;
            //admins approve fixes here (Sarah 2026-11-09).
            $menu->url(url('/bug-fixes'), 'Bug Fixes', ['icon' => 'fa fas fa-bug', 'active' => request()->segment(1) == 'bug-fixes'])->order(6);

            //Manager Dashboard: the two store managers (each locked to their own
            //store) plus admins/owners.
            if (\App\Http\Controllers\StoreManagerDashboardController::canView()) {
                $menu->url(url('/manager-dashboard'), 'Manager Dashboard', ['icon' => 'fa fas fa-chart-bar', 'active' => request()->segment(1) == 'manager-dashboard'])->order(6);
            }

            //Manager Check-ins: weekly 1:1 reports Jon reads. Pinned near the top
            //(order 6 skips usage re-sort) so it's never hard to find (Sarah 2026-11-23).
            if ($is_admin || \App\Http\Controllers\ManagerChecklistController::currentManagerKey()) {
                $menu->url(url('/manager-checkins'), 'Manager Check-ins', ['icon' => 'fa fas fa-comments', 'active' => request()->segment(1) == 'manager-checkins'])->order(6);
            }

            //Section Standards (first called Spot Checks): managers grade store sections, staff see their results.
            //Red number = results you haven't opened; yellow = sections a store
            //manager still has to check (Sarah 2026-12-31).
            $spotNew = \App\Utils\SpotChecks::unseenCount(session('user.business_id'), auth()->id());
            $spotStore = \App\Http\Controllers\StoreManagerDashboardController::managerStore();
            $spotDue = $spotStore ? \App\Utils\SpotChecks::dueCount(session('user.business_id'), $spotStore) : 0;
            $menu->url(
                url('/section-standards' . ($spotNew > 0 ? '/mine' : '')),
                'Section Standards'
                    . ($spotNew > 0 ? ' <span class="label label-danger js-spot-new">' . $spotNew . ' new</span>' : '')
                    . ($spotDue > 0 ? ' <span class="label label-warning">' . $spotDue . ' due</span>' : ''),
                ['icon' => 'fa fas fa-clipboard-check', 'active' => request()->segment(1) == 'section-standards']
            )->order(6);

            //EOS: leadership team only (admins + store managers).
            if ($is_admin || \App\Http\Controllers\ManagerChecklistController::currentManagerKey()) {
                $menu->url(url('/eos'), 'EOS', ['icon' => 'fa fas fa-compass', 'active' => request()->segment(1) == 'eos'])->order(7);
            }

            //Nivessa Intelligence: admin-only money/inventory signals across both stores.
            if ($is_admin) {
                $menu->url(url('/nivessa-intelligence'), 'Nivessa Intelligence', ['icon' => 'fa fas fa-lightbulb', 'active' => request()->segment(1) == 'nivessa-intelligence'])->order(7);
            }

            // Opening/Closing checklists are intentionally not in the sidebar —
            // they're reached via the dashboard prompt/links. Routes still live.

            //Orders dropdown — nivessa.com fulfillment console (Needs Action/
            //To Ship/Pickup/Completed/Archived, status changes, cancellation)
            //plus In Store Orders (walk-in item held for a customer, price
            //paid, notify when ready) and Customer Pickups (also linked under
            //Contacts — kept in both places since order-fulfillment staff and
            //customer-record staff both land on it from different angles).
            //Own gate so cashiers who actually do fulfillment (e.g. Nick) can
            //see it via sell.create without needing product.create's
            //product-management powers too.
            if (auth()->user()->can('product.create') || auth()->user()->can('sell.create')) {
                $menu->dropdown(
                    'Orders & Customer Pickups',
                    function ($sub) {
                        $sub->url(
                            route('website-orders.index'),
                            'Website Orders',
                            ['icon' => 'fa fas fa-globe', 'active' => request()->segment(1) == 'website-orders']
                        );
                        $sub->url(
                            action('InStoreOrderController@index'),
                            'In Store Orders',
                            ['icon' => 'fa fas fa-store', 'active' => request()->segment(1) == 'in-store-orders']
                        );
                        $sub->url(
                            action('CustomerPickupController@index'),
                            'Customer Pickups & Holds',
                            ['icon' => 'fa fas fa-hand-holding', 'active' => in_array(request()->segment(1), ['customer-pickups', 'holds'])]
                        );
                        // Moved from the website admin (Sarah, 2026-10-15).
                        $sub->url(route('wa.warehouse.packer'), 'Packer View', ['icon' => 'fa fas fa-dolly', 'active' => request()->is('website-admin/warehouse/packer*')]);
                        $sub->url(route('wa.warehouse.index'), 'Warehouse', ['icon' => 'fa fas fa-warehouse', 'active' => request()->segment(1) == 'website-admin' && !request()->is('website-admin/warehouse/packer*') && !request()->is('website-admin/rates*')]);
                        $sub->url(route('wa.inbox.returns'), 'Website Returns', ['icon' => 'fa fas fa-undo', 'active' => request()->segment(1) == 'website-returns']);
                        $sub->url(route('wa.tools.abandonedCarts'), 'Abandoned Carts', ['icon' => 'fa fas fa-shopping-cart', 'active' => request()->segment(1) == 'website-carts']);
                        $sub->url(route('wa.warehouse.rates'), 'Shipping Rates', ['icon' => 'fa fas fa-truck', 'active' => request()->is('website-admin/rates*')]);
                    },
                    ['icon' => 'fa fas fa-box']
                )->order(8);
            }

            //Communications Hub — log every inbound customer message across
            //phone (2 Quo lines), Instagram, WhatsApp, Facebook, TikTok, with
            //pending/resolved status and topic tags (shipping, stock, events,
            //careers, partnerships, unhappy customer, general). Same gate as
            //Orders & Customer Pickups above — any staff who talks to
            //customers should see this, not just managers.
            if (auth()->user()->can('product.create') || auth()->user()->can('sell.create')) {
                $menu->url(
                    action('CommunicationController@index'),
                    'Communications Hub',
                    ['icon' => 'fa fas fa-comments', 'active' => request()->segment(1) == 'communications']
                )->order(15);
            }

            //Website admin pages moved into the ERP (Sarah, 2026-10-15: "all
            //website admin functionality must be in the ERP"). They run the
            //website's own admin API through App\Services\WebsiteBridge.
            if (auth()->user()->can('product.create') || auth()->user()->can('sell.create')) {
                $seg = request()->segment(1);
                $menu->dropdown(
                    'Website Inbox',
                    function ($sub) use ($seg) {
                        $sub->url(route('wa.inbox.applications'), 'Job Applications', ['icon' => 'fa fas fa-id-badge', 'active' => request()->is('website-inbox/applications*')]);
                        $sub->url(route('wa.inbox.messages'), 'Contact Messages', ['icon' => 'fa fas fa-envelope', 'active' => request()->is('website-inbox/messages*')]);
                        $sub->url(route('wa.inbox.buy_sell'), 'Buy / Sell Queries', ['icon' => 'fa fas fa-handshake', 'active' => request()->is('website-inbox/buy-sell*')]);
                        $sub->url(route('wa.inbox.chats'), 'Chat Conversations', ['icon' => 'fa fas fa-comments', 'active' => request()->is('website-inbox/chats*')]);
                    },
                    ['icon' => 'fa fas fa-inbox']
                )->order(16);
                $menu->dropdown(
                    'Website Catalog',
                    function ($sub) {
                        $sub->url(route('wa.catalog.products'), 'Website Products', ['icon' => 'fa fas fa-box', 'active' => request()->is('website-catalog/products*')]);
                        $sub->url(route('wa.catalog.images'), 'Missing Images', ['icon' => 'fa fas fa-image', 'active' => request()->is('website-catalog/images*')]);
                        $sub->url(route('wa.catalog.metadata'), 'Product Metadata', ['icon' => 'fa fas fa-tags', 'active' => request()->is('website-catalog/metadata*')]);
                        $sub->url(route('wa.catalog.requests'), 'Stock Requests', ['icon' => 'fa fas fa-bell', 'active' => request()->is('website-catalog/stock-requests*')]);
                        $sub->url(route('wa.catalog.synced'), 'Synced Products', ['icon' => 'fa fas fa-sync', 'active' => request()->is('website-catalog/synced*')]);
                        $sub->url(route('wa.catalog.featured'), 'Featured Products', ['icon' => 'fa fas fa-star', 'active' => (request()->is('website-catalog/featured') || request()->is('website-catalog/featured/*'))]);
                        $sub->url(route('wa.catalog.records'), 'Featured Records', ['icon' => 'fa fas fa-compact-disc', 'active' => request()->is('website-catalog/featured-records*')]);
                        $sub->url(route('wa.catalog.categories'), 'Website Categories', ['icon' => 'fa fas fa-folder-open', 'active' => request()->is('website-catalog/categories*')]);
                        $sub->url(route('wa.catalog.collections'), 'Collections', ['icon' => 'fa fas fa-layer-group', 'active' => request()->is('website-catalog/collections*')]);
                        $sub->url(route('wa.catalog.giftcards'), 'Website Gift Cards', ['icon' => 'fa fas fa-gift', 'active' => request()->segment(1) == 'website-gift-cards']);
                    },
                    ['icon' => 'fa fas fa-globe']
                )->order(17);
                $isAdminUser = auth()->user()->hasRole('Admin#' . session('business.id'));
                $menu->dropdown(
                    'Website Content',
                    function ($sub) use ($isAdminUser) {
                        $sub->url(route('wa.content.newsletter'), 'Newsletters', ['icon' => 'fa fas fa-newspaper', 'active' => request()->is('website-content/newsletter*')]);
                        $sub->url(route('wa.content.emailSubscribers'), 'Email Subscribers', ['icon' => 'fa fas fa-envelope-open', 'active' => request()->is('website-content/email-subscribers*')]);
                        $sub->url(route('wa.content.subscriberList'), 'Subscriber List', ['icon' => 'fa fas fa-list', 'active' => request()->is('website-content/subscriber-list*')]);
                        $sub->url(route('wa.content.blog'), 'Blog', ['icon' => 'fa fas fa-pen-nib', 'active' => request()->is('website-content/blog*')]);
                        $sub->url(route('wa.content.pages'), 'Website Pages', ['icon' => 'fa fas fa-file-alt', 'active' => request()->is('website-content/pages*')]);
                        $sub->url(route('wa.content.seo'), 'SEO Manager', ['icon' => 'fa fas fa-search', 'active' => request()->is('website-content/seo*')]);
                        $sub->url(route('wa.content.mostSearched'), 'Most Searched', ['icon' => 'fa fas fa-chart-bar', 'active' => request()->is('website-content/most-searched*')]);
                        $sub->url(route('wa.content.bstOfferItems'), 'BST Offer Items', ['icon' => 'fa fas fa-tags', 'active' => request()->is('website-content/bst-offer*')]);
                        $sub->url(route('wa.content.bstSearchQueries'), 'Buy/Sell/Trade Searches', ['icon' => 'fa fas fa-search-dollar', 'active' => request()->is('website-content/bst-search*')]);
                        $sub->url(route('wa.content.sealedVelocity'), 'Sealed Velocity', ['icon' => 'fa fas fa-tachometer-alt', 'active' => request()->is('website-content/sealed-velocity*')]);
                        $sub->url(route('wa.content.users'), 'Website Customers', ['icon' => 'fa fas fa-users', 'active' => request()->segment(1) == 'website-users' && !request()->is('website-users/admins*')]);
                        if ($isAdminUser) {
                            $sub->url(route('wa.content.siteSettings'), 'Website Settings', ['icon' => 'fa fas fa-sliders-h', 'active' => request()->segment(1) == 'website-settings']);
                            $sub->url(route('wa.content.admins'), 'Website Admin Logins', ['icon' => 'fa fas fa-user-shield', 'active' => request()->is('website-users/admins*')]);
                        }
                    },
                    ['icon' => 'fa fas fa-pen']
                )->order(18);
                $menu->dropdown(
                    'Website Tools',
                    function ($sub) {
                        $sub->url(route('wa.tools.dashboard'), 'Website Dashboard', ['icon' => 'fa fas fa-tachometer-alt', 'active' => request()->is('website-tools/dashboard*')]);
                        $sub->url(route('wa.tools.syncDashboard'), 'Sync Dashboard', ['icon' => 'fa fas fa-heartbeat', 'active' => request()->is('website-tools/sync-dashboard*')]);
                        $sub->url(route('wa.tools.autoSync'), 'Website Auto Sync', ['icon' => 'fa fas fa-sync-alt', 'active' => request()->is('website-tools/auto-sync*')]);
                        $sub->url(route('wa.tools.posImageRefresh'), 'POS Image Refresh', ['icon' => 'fa fas fa-image', 'active' => request()->is('website-tools/pos-image*')]);
                        $sub->url(route('wa.tools.posArtistRefresh'), 'POS Artist Refresh', ['icon' => 'fa fas fa-microphone', 'active' => request()->is('website-tools/pos-artist*')]);
                        $sub->url(route('wa.tools.bulkDiscogsImport'), 'Bulk Discogs Import', ['icon' => 'fa fas fa-compact-disc', 'active' => request()->is('website-tools/bulk-discogs*')]);
                        $sub->url(route('wa.tools.backgroundImport'), 'Background Import', ['icon' => 'fa fas fa-tasks', 'active' => request()->is('website-tools/background*')]);
                        $sub->url(route('wa.tools.importStatus'), 'Website Import Status', ['icon' => 'fa fas fa-database', 'active' => request()->is('website-tools/import-status*')]);
                    },
                    ['icon' => 'fa fas fa-tools']
                )->order(19);
                $menu->dropdown(
                    'Record Store Directory',
                    function ($sub) {
                        $sub->url(route('wa.directory.stores'), 'Directory Stores', ['icon' => 'fa fas fa-store', 'active' => request()->is('website-directory/stores*')]);
                        $sub->url(route('wa.directory.submissions'), 'Store Submissions', ['icon' => 'fa fas fa-inbox', 'active' => request()->is('website-directory/submissions*')]);
                        $sub->url(route('wa.directory.claims'), 'Store Claims', ['icon' => 'fa fas fa-certificate', 'active' => request()->is('website-directory/claims*')]);
                        $sub->url(route('wa.directory.requests'), 'Store Location Requests', ['icon' => 'fa fas fa-map-marker-alt', 'active' => request()->is('website-directory/requests*')]);
                        $sub->url(route('wa.directory.searches'), 'Directory Searches', ['icon' => 'fa fas fa-search', 'active' => request()->is('website-directory/searches*')]);
                        $sub->url(route('wa.directory.artists'), 'Artist Submissions', ['icon' => 'fa fas fa-microphone', 'active' => request()->is('website-directory/artists*')]);
                        $sub->url(route('wa.directory.indexSubmissions'), 'Index Submissions', ['icon' => 'fa fas fa-book', 'active' => request()->is('website-directory/index*')]);
                    },
                    ['icon' => 'fa fas fa-map']
                )->order(20);
            }

            //Inventory: ONE link for counting shelves, the weekly order,
            //comics and the missing list (Sarah 10/14: "i want 1 link for
            //clarissa for everything"). Tabs on each page move between them.
            if (auth()->user()->can('product.create') || auth()->user()->can('sell.create')) {
                $menu->url(
                    url('/reports/shelf-count'),
                    'Inventory',
                    ['icon' => 'fa fas fa-clipboard-list', 'active' => request()->segment(1) == 'reports' && in_array(request()->segment(2), ['reorder', 'shelf-count', 'inventory-check-assistant'], true)]
                )->order(11);
            }

            //Email Lists: Brevo contacts saved in the ERP.
            if (auth()->user()->can('customer.view')) {
                $menu->url(
                    action('EmailListsController@index'),
                    'Email Lists',
                    ['icon' => 'fa fas fa-envelope-open-text', 'active' => request()->segment(1) == 'marketing' && request()->segment(2) == 'email-lists']
                )->order(15);
            }

            //RSD Order: per-store Record Store Day order from customer requests.
            if (auth()->user()->can('product.create') || auth()->user()->can('sell.create')) {
                $menu->url(
                    action('RsdOrderController@ordered'),
                    'RSD Order',
                    ['icon' => 'fa fas fa-compact-disc', 'active' => request()->segment(1) == 'reports' && request()->segment(2) == 'rsd-order']
                )->order(15);
            }

            // Window Display: data-picked window + wall titles per store (12/15).
            $menu->url(
                route('window-display'),
                'Window Display',
                ['icon' => 'fa fas fa-store', 'active' => request()->segment(1) == 'window-display']
            );

            //Tasks & Projects — team-wide daily + weekly tasks + longer-running
            //projects with contributor credit. Open to every employee, no
            //permission gate (mirrors Customer Wants' convention).
            //
            //Daily and weekly tasks used to be two separate nav links (each
            //pointing at /tasks with a different ?type=), which people kept
            //reading as two different lists/places. They're actually one
            //list with an optional type filter (TaskController@index), so
            //there's one "Tasks" link now — the type dropdown on the page
            //itself still lets you narrow to just Daily or just Weekly.
            $menu->dropdown(
                'Tasks & Projects',
                function ($sub) {
                    $sub->url(
                        route('tasks.my'),
                        'My Tasks',
                        ['icon' => 'fa fas fa-check-circle', 'active' => request()->segment(1) == 'tasks' && request()->segment(2) == 'my']
                    );
                    $sub->url(
                        route('tasks.index'),
                        'Tasks',
                        ['icon' => 'fa fas fa-calendar-day', 'active' => request()->segment(1) == 'tasks' && !in_array(request()->segment(2), ['projects', 'end-shift', 'team-progress', 'my'], true)]
                    );
                    // Standalone status-check prompt for anyone leaving —
                    // not just cashiers who close a register (that flow
                    // shows the same check automatically); warehouse/
                    // stock-only staff never see the POS screen at all, so
                    // this is the only place they'd get prompted.
                    $sub->url(
                        route('tasks.end-shift'),
                        'End Shift',
                        ['icon' => 'fa fas fa-door-open', 'active' => request()->segment(1) == 'tasks' && request()->segment(2) == 'end-shift']
                    );
                    if (\App\Http\Controllers\TeamProgressController::canView()) {
                        $sub->url(
                            route('tasks.team-progress'),
                            'Team Progress',
                            ['icon' => 'fa fas fa-chart-line', 'active' => request()->segment(1) == 'tasks' && request()->segment(2) == 'team-progress']
                        );
                    }
                    $sub->url(
                        route('projects.index'),
                        'Projects',
                        ['icon' => 'fa fas fa-project-diagram', 'active' => request()->segment(1) == 'tasks' && request()->segment(2) == 'projects']
                    );
                },
                ['icon' => 'fa fas fa-tasks']
            )->order(16);

            //Events dropdown — Events and the email copy editor grouped
            //together. Preorders (listening-party + in-store special orders)
            //now live on the Customer Pickups page under Contacts, so there's
            //one place for everything a customer is waiting on — no separate
            //link here anymore.
            if (auth()->user()->can('product.create')) {
                $menu->dropdown(
                    'Events',
                    function ($sub) {
                        $sub->url(
                            route('events.index'),
                            'Events',
                            ['icon' => 'fa fas fa-music', 'active' => request()->segment(1) == 'events']
                        );
                        $sub->url(
                            route('events.rsdRequests'),
                            'RSD Requests',
                            ['icon' => 'fa fas fa-compact-disc', 'active' => request()->segment(1) == 'rsd-requests']
                        );
                        $sub->url(
                            route('email-templates.index'),
                            'Email Templates',
                            ['icon' => 'fa fas fa-envelope', 'active' => request()->segment(1) == 'email-templates']
                        );
                        $sub->url(
                            route('push-notifications.index'),
                            'App Notifications',
                            ['icon' => 'fa fas fa-bell', 'active' => request()->segment(1) == 'push-notifications']
                        );
                        $sub->url(route('wa.directory.partyPrep'), 'Listening Party Prep', ['icon' => 'fa fas fa-clipboard-list', 'active' => request()->is('website-events/listening-party-prep*')]);
                        $sub->url(route('wa.directory.communityEvents'), 'Community Events', ['icon' => 'fa fas fa-users', 'active' => request()->is('website-events/community*')]);
                        $sub->url(route('wa.bookings.index'), 'Venue Bookings', ['icon' => 'fa fas fa-calendar-check', 'active' => request()->segment(1) == 'website-bookings' && !request()->is('website-bookings/calendar*') && !request()->is('website-bookings/add*') && !request()->is('website-bookings/venues*')]);
                        $sub->url(route('wa.bookings.calendar'), 'Bookings Calendar', ['icon' => 'fa fas fa-calendar', 'active' => request()->is('website-bookings/calendar*')]);
                        $sub->url(route('wa.bookings.add'), 'Add Missed Booking', ['icon' => 'fa fas fa-calendar-plus', 'active' => request()->is('website-bookings/add*')]);
                        $sub->url(route('wa.bookings.venues'), 'Manage Venues', ['icon' => 'fa fas fa-building', 'active' => request()->is('website-bookings/venues*')]);
                    },
                    ['icon' => 'fa fas fa-music']
                )->order(13);
            }

            //Discounts lives inside the Products dropdown below — no longer
            //duplicated as its own top-level link.

            //Storage + Receiving dropdown — Storage Locations and Receiving
            //grouped together. Deliberately ungated (not behind purchase.*): whoever
            //finds a box or works the receiving window needs these, not just
            //staff with purchase permissions. Kept out of the Purchases
            //dropdown for that reason, but grouped here instead of sitting
            //loose at top level.
            $menu->dropdown(
                'Storage + Receiving',
                function ($sub) {
                    $sub->url(
                        action('BuyFromCustomerController@storageLocations'),
                        'Storage Locations',
                        ['icon' => 'fa fas fa-boxes', 'active' => request()->segment(1) == 'buy-from-customer' && request()->segment(2) == 'storage-locations']
                    );
                    $sub->url(
                        action('ReceivingPackageController@index'),
                        'Receiving',
                        ['icon' => 'fa fas fa-dolly', 'active' => request()->segment(1) == 'receiving']
                    );
                },
                ['icon' => 'fa fas fa-boxes']
            )->order(12);

            //User Management (Users, Roles) now lives in the Admin Tools
            //dropdown at the bottom of the menu.

            //Contacts dropdown
            if (auth()->user()->can('supplier.view') || auth()->user()->can('customer.view') || auth()->user()->can('supplier.view_own') || auth()->user()->can('customer.view_own')) {
                $menu->dropdown(
                    __('contact.contacts'),
                    function ($sub) {
                        if (auth()->user()->can('supplier.view') || auth()->user()->can('supplier.view_own')) {
                            $sub->url(
                                action('ContactController@index', ['type' => 'supplier']),
                                __('report.supplier'),
                                ['icon' => 'fa fas fa-star', 'active' => request()->input('type') == 'supplier']
                            );
                        }
                        if (auth()->user()->can('customer.view') || auth()->user()->can('customer.view_own')) {
                            $sub->url(
                                action('ContactController@index', ['type' => 'customer']),
                                __('report.customer'),
                                ['icon' => 'fa fas fa-star', 'active' => request()->input('type') == 'customer']
                            );

                            if (auth()->user()->can('customer.update')) {
                                $sub->url(
                                    url('/admin/merge-customers'),
                                    'Merge Customers',
                                    ['icon' => 'fa fas fa-object-group', 'active' => request()->segment(1) == 'admin' && request()->segment(2) == 'merge-customers']
                                );
                            }

                            $sub->url(
                                action('CustomerWantController@index'),
                                'Customer Wants',
                                ['icon' => 'fa fas fa-hand-point-right', 'active' => request()->segment(1) == 'customer-wants']
                            );

                            if (auth()->user()->can('product.create') || auth()->user()->can('sell.create')) {
                                $sub->url(
                                    route('wa.wishlists'),
                                    'Wishlists',
                                    ['icon' => 'fa fas fa-heart', 'active' => request()->segment(1) == 'wishlists']
                                );
                            }

                            $sub->url(
                                action('CustomerPickupController@index'),
                                'Customer Pickups & Holds',
                                ['icon' => 'fa fas fa-box', 'active' => in_array(request()->segment(1), ['customer-pickups', 'holds'])]
                            );
                        }


                        if(!empty(env('GOOGLE_MAP_API_KEY'))) {
                            $sub->url(
                                action('ContactController@contactMap'),
                                __('lang_v1.map'),
                                ['icon' => 'fa fas fa-map-marker-alt', 'active' => request()->segment(1) == 'contacts' && request()->segment(2) == 'map']
                            );
                        }
                    },
                    ['icon' => 'fa fas fa-address-book', 'id' => "tour_step4"]
                )->order(14);
            }

            //Products dropdown
            if (auth()->user()->can('product.view') || auth()->user()->can('product.create') ||
                auth()->user()->can('brand.view') || auth()->user()->can('unit.view') ||
                auth()->user()->can('category.view') || auth()->user()->can('brand.create') ||
                auth()->user()->can('unit.create') || auth()->user()->can('category.create')) {
                $menu->dropdown(
                    __('sale.products'),
                    function ($sub) {
                        if (auth()->user()->can('product.view')) {
                            $sub->url(
                                action('ProductController@index'),
                                __('lang_v1.list_products'),
                                ['icon' => 'fa fas fa-list', 'active' => request()->segment(1) == 'products' && request()->segment(2) == '']
                            );
                        }
                        if (auth()->user()->can('product.view')) {
                            $sub->url(
                                url('/stock-lookup'),
                                'Do we have it?',
                                ['icon' => 'fa fas fa-search', 'active' => request()->segment(1) == 'stock-lookup']
                            );
                        }
                        if (auth()->user()->can('product.view') || auth()->user()->can('sell.create')) {
                            $sub->url(
                                url('/genre-bible'),
                                'Genre Bible',
                                ['icon' => 'fa fas fa-book', 'active' => request()->segment(1) == 'genre-bible']
                            );
                        }
                        if (auth()->user()->can('product.view') || auth()->user()->can('product.update')) {
                            $sub->url(
                                url('/store-or-discogs'),
                                'Store or Online?',
                                ['icon' => 'fa fas fa-balance-scale', 'active' => request()->segment(1) == 'store-or-discogs']
                            );
                        }
                        // Bulk store-to-store move; same permission as stock transfers (purchase.create).
                        // One entry for all of /transfers/*; Receive + Log are tabs on the page.
                        if (auth()->user()->can('purchase.create')) {
                            $sub->url(
                                url('/transfers/bulk'),
                                'Transfers',
                                ['icon' => 'fa fas fa-exchange-alt', 'active' => request()->segment(1) == 'transfers']
                            );
                        }
                        if (auth()->user()->can('product.update')) {
                            $sub->url(
                                url('/markdowns'),
                                'Markdowns',
                                ['icon' => 'fa fas fa-tags', 'active' => request()->segment(1) == 'markdowns']
                            );
                        }
                        if (auth()->user()->can('product.create')) {
                            $sub->url(
                                action('ProductController@create'),
                                __('product.add_product'),
                                ['icon' => 'fa fas fa-plus-circle', 'active' => request()->segment(1) == 'products' && request()->segment(2) == 'create']
                            );
                        }

                        // Add new Mass Products menu item
                        // Add new Mass Products menu item
                        $sub->url(
                            route('product.massCreate'),
                            __('lang_v1.mass_add_products'),
                            ['icon' => 'fa fas fa-layer-group', 'active' => \Route::currentRouteName() == 'product.massCreate']
                        );

                        if (auth()->user()->can('product.view')) {
                            $sub->url(
                                action('LabelsController@show'),
                                __('barcode.print_labels'),
                                ['icon' => 'fa fas fa-barcode', 'active' => request()->segment(1) == 'labels' && request()->segment(2) == 'show']
                            );
                        }
                        if (auth()->user()->can('product.create')) {
                            $sub->url(
                                action('VariationTemplateController@index'),
                                __('product.variations'),
                                ['icon' => 'fa fas fa-circle', 'active' => request()->segment(1) == 'variation-templates']
                            );
//                            $sub->url(
//                                action('ImportProductsController@index'),
//                                __('product.import_products'),
//                                ['icon' => 'fa fas fa-download', 'active' => request()->segment(1) == 'import-products']
//                            );
                        }
                        if (auth()->user()->can('product.create')) {
                            $sub->url(
                                route('consignment.index'),
                                'Consignment',
                                ['icon' => 'fa fas fa-handshake', 'active' => request()->segment(1) == 'consignment' && request()->segment(2) != 'suppliers']
                            );
                        }
                        if (auth()->user()->hasRole('Admin#' . session('user.business_id'))) {
                            $sub->url(
                                route('consignment.suppliers'),
                                'Consignor logins',
                                ['icon' => 'fa fas fa-user-tag', 'active' => request()->segment(1) == 'consignment' && request()->segment(2) == 'suppliers']
                            );
                        }
                        if (auth()->user()->can('product.opening_stock')) {
//                            $sub->url(
//                                action('ImportOpeningStockController@index'),
//                                __('lang_v1.import_opening_stock'),
//                                ['icon' => 'fa fas fa-download', 'active' => request()->segment(1) == 'import-opening-stock']
//                            );
                        }
                        if (auth()->user()->can('product.create')) {
//                            $sub->url(
//                                action('SellingPriceGroupController@index'),
//                                __('lang_v1.selling_price_group'),
//                                ['icon' => 'fa fas fa-circle', 'active' => request()->segment(1) == 'selling-price-group']
//                            );
                        }
                        if (auth()->user()->can('unit.view') || auth()->user()->can('unit.create')) {
//                            $sub->url(
//                                action('UnitController@index'),
//                                __('unit.units'),
//                                ['icon' => 'fa fas fa-balance-scale', 'active' => request()->segment(1) == 'units']
//                            );
                        }
                        if (auth()->user()->can('category.view') || auth()->user()->can('category.create')) {
                            $sub->url(
                                action('TaxonomyController@index') . '?type=product',
                                __('category.categories'),
                                ['icon' => 'fa fas fa-tags', 'active' => request()->segment(1) == 'taxonomies' && request()->get('type') == 'product']
                            );
                        }
                        if (auth()->user()->can('brand.view') || auth()->user()->can('brand.create')) {
                            $sub->url(
                                action('BrandController@index'),
                                __('brand.brands'),
                                ['icon' => 'fa fas fa-gem', 'active' => request()->segment(1) == 'brands']
                            );
                        }
                        // Merge Duplicates, Name Cleanup, Orphaned Stock Cleanup and the
                        // two Rules pages moved to the Admin Tools dropdown.
                        if (auth()->user()->can('discount.access')) {
                            $sub->url(
                                action('DiscountController@index'),
                                __('lang_v1.discounts'),
                                ['icon' => 'fa fas fa-percent', 'active' => request()->segment(1) == 'discounts']
                            );
                        }

//                        $sub->url(
//                            action('WarrantyController@index'),
//                            __('lang_v1.warranties'),
//                            ['icon' => 'fa fas fa-shield-alt', 'active' => request()->segment(1) == 'warranties']
//                        );
                    },
                    ['icon' => 'fa fas fa-cubes', 'id' => 'tour_step5']
                )->order(9);
            }

            //Purchase dropdown
            if (in_array('purchases', $enabled_modules) && (auth()->user()->can('purchase.view') || auth()->user()->can('purchase.create') || auth()->user()->can('purchase.update'))) {
                $menu->dropdown(
                    __('purchase.purchases'),
                    function ($sub) use ($common_settings) {
                        if (!empty($common_settings['enable_purchase_order']) && (auth()->user()->can('purchase_order.view_all') || auth()->user()->can('purchase_order.view_own')) ) {
                            $sub->url(
                                action('PurchaseOrderController@index'),
                                __('lang_v1.purchase_order'),
                                ['icon' => 'fa fas fa-list', 'active' => request()->segment(1) == 'purchase-order']
                            );
                        }
                        if (auth()->user()->can('purchase_order.create') || auth()->user()->can('purchase.create')) {
                            $sub->url(
                                action('AmsInvoiceImportController@index'),
                                'Import AMS Invoice',
                                ['icon' => 'fa fas fa-file-pdf-o', 'active' => request()->segment(2) == 'ams-invoice-import']
                            );
                            $sub->url(
                                action('AmsInvoiceImportController@allianceIndex'),
                                'Import Alliance Invoice',
                                ['icon' => 'fa fas fa-file-pdf-o', 'active' => request()->segment(2) == 'alliance-invoice-import']
                            );
                            $sub->url(
                                action('AmsInvoiceImportController@vinylfutureIndex'),
                                'Import Vinyl Future Invoice',
                                ['icon' => 'fa fas fa-file-pdf-o', 'active' => request()->segment(2) == 'vinylfuture-invoice-import']
                            );
                            $sub->url(
                                action('AmsInvoiceImportController@matadorIndex'),
                                'Import Matador Invoice',
                                ['icon' => 'fa fas fa-file-pdf-o', 'active' => request()->segment(2) == 'matador-invoice-import']
                            );
                            $sub->url(
                                action('AmsInvoiceImportController@posterswholesaleIndex'),
                                'Import PostersWholesale Invoice',
                                ['icon' => 'fa fas fa-clipboard', 'active' => request()->segment(2) == 'posterswholesale-invoice-import']
                            );
                            $sub->url(
                                action('DistributorInvoiceAuditController@index'),
                                'Distributor Invoice Audit',
                                ['icon' => 'fa fas fa-check-square-o', 'active' => request()->segment(2) == 'distributor-invoice-audit']
                            );
                        }
                        if (auth()->user()->can('purchase.view') || auth()->user()->can('view_own_purchase')) {
                            $sub->url(
                                action('PurchaseController@index'),
                                __('purchase.list_purchase'),
                                ['icon' => 'fa fas fa-list', 'active' => request()->segment(1) == 'purchases' && request()->segment(2) == null]
                            );
                        }
                        if (auth()->user()->can('purchase.create')) {
                            $sub->url(
                                action('PurchaseController@create'),
                                __('purchase.add_purchase'),
                                ['icon' => 'fa fas fa-plus-circle', 'active' => request()->segment(1) == 'purchases' && request()->segment(2) == 'create']
                            );
                        }
                        if (auth()->user()->can('purchase.update')) {
                            $sub->url(
                                action('PurchaseReturnController@index'),
                                __('lang_v1.list_purchase_return'),
                                ['icon' => 'fa fas fa-undo', 'active' => request()->segment(1) == 'purchase-return']
                            );
                        }
                        if (auth()->user()->can('purchase.create')) {
                            $sub->url(
                                route('buy-from-customer.create'),
                                'Buy from Customer',
                                ['icon' => 'fa fas fa-calculator', 'active' => request()->segment(1) == 'buy-from-customer']
                            );
                            $sub->url(
                                url('/sell-quotes'),
                                'Website Sell Quotes',
                                ['icon' => 'fa fas fa-globe', 'active' => request()->segment(1) == 'sell-quotes']
                            );
                        }
                        if (auth()->user()->can('product.update')) {
                            $sub->url(
                                url('/price-new-buys'),
                                'Price New Buys',
                                ['icon' => 'fa fas fa-tag', 'active' => request()->segment(1) == 'price-new-buys']
                            );
                        }
                    },
                    ['icon' => 'fa fas fa-arrow-circle-down', 'id' => 'tour_step6']
                )->order(10);
            }
            //Sell dropdown
            if ($is_admin || auth()->user()->hasAnyPermission(['sell.view', 'sell.create', 'direct_sell.access', 'view_own_sell_only', 'view_commission_agent_sell', 'access_shipping', 'access_own_shipping', 'access_commission_agent_shipping', 'access_sell_return', 'direct_sell.view', 'direct_sell.update', 'access_own_sell_return']) ) {
                $menu->dropdown(
                    __('sale.sale'),
                    function ($sub) use ($enabled_modules, $is_admin, $pos_settings) {
                        if (!empty($pos_settings['enable_sales_order']) && ($is_admin ||auth()->user()->hasAnyPermission(['so.view_own', 'so.view_all', 'so.create'])) ) {
                            $sub->url(
                                action('SalesOrderController@index'),
                                __('lang_v1.sales_order'),
                                ['icon' => 'fa fas fa-plus-circle', 'active' => request()->segment(1) == 'sales-order']
                            );
                        }



                        if (auth()->user()->can('sell.create')) {
                            if (in_array('pos_sale', $enabled_modules)) {
                                if (auth()->user()->can('sell.view')) {
                                    $sub->url(
                                        action('SellPosController@index'),
                                        __('sale.list_pos'),
                                        ['icon' => 'fa fas fa-list', 'active' => request()->segment(1) == 'pos' && request()->segment(2) == null]
                                    );
                                }

                                // Recent Sales Feed is open to anyone with sell.create — Sarah
                                // wants every cashier to see what others have rung up, not
                                // just users with full sell.view.
                                $sub->url(
                                    action('SellPosController@recentSalesFeed'),
                                    'Recent Sales Feed',
                                    ['icon' => 'fa fas fa-stream', 'active' => request()->segment(1) == 'pos' && request()->segment(2) == 'recent-feed']
                                );

                                $sub->url(
                                    action('SellPosController@create'),
                                    __('sale.pos_sale'),
                                    ['icon' => 'fa fas fa-plus-circle', 'active' => request()->segment(1) == 'pos' && request()->segment(2) == 'create']
                                );
                            }
                        }

                        if (in_array('add_sale', $enabled_modules) && auth()->user()->can('direct_sell.access')) {
                            $sub->url(
                                action('SellController@create', ['status' => 'draft']),
                                __('lang_v1.add_draft'),
                                ['icon' => 'fa fas fa-plus-circle', 'active' => request()->get('status') == 'draft']
                            );
                        }
                        if (in_array('add_sale', $enabled_modules) && ( $is_admin ||auth()->user()->hasAnyPermission(['draft.view_all', 'draft.view_own'])) ) {
                            $sub->url(
                                action('SellController@getDrafts'),
                                __('lang_v1.list_drafts'),
                                ['icon' => 'fa fas fa-pen-square', 'active' => request()->segment(1) == 'sells' && request()->segment(2) == 'drafts']
                            );
                        }
                        if (in_array('add_sale', $enabled_modules) && auth()->user()->can('direct_sell.access')) {
                            $sub->url(
                                action('SellController@create', ['status' => 'quotation']),
                                __('lang_v1.add_quotation'),
                                ['icon' => 'fa fas fa-plus-circle', 'active' => request()->get('status') == 'quotation']
                            );
                        }
                        if (in_array('add_sale', $enabled_modules) && ( $is_admin || auth()->user()->hasAnyPermission(['quotation.view_all', 'quotation.view_own'])) ) {
                            $sub->url(
                                action('SellController@getQuotations'),
                                __('lang_v1.list_quotations'),
                                ['icon' => 'fa fas fa-pen-square', 'active' => request()->segment(1) == 'sells' && request()->segment(2) == 'quotations']
                            );
                        }

                        if (auth()->user()->can('access_sell_return') || auth()->user()->can('access_own_sell_return')) {
                            $sub->url(
                                action('SellReturnController@index'),
                                __('lang_v1.list_sell_return'),
                                ['icon' => 'fa fas fa-undo', 'active' => request()->segment(1) == 'sell-return' && request()->segment(2) == null]
                            );
                        }


                    },
                    ['icon' => 'fa fas fa-arrow-circle-up', 'id' => 'tour_step7']
                )->order(7);
            }

            //Stock transfer dropdown
//            if (in_array('stock_transfers', $enabled_modules) && (auth()->user()->can('purchase.view') || auth()->user()->can('purchase.create'))) {
//                $menu->dropdown(
//                    __('lang_v1.stock_transfers'),
//                    function ($sub) {
//                        if (auth()->user()->can('purchase.view')) {
//                            $sub->url(
//                                action('StockTransferController@index'),
//                                __('lang_v1.list_stock_transfers'),
//                                ['icon' => 'fa fas fa-list', 'active' => request()->segment(1) == 'stock-transfers' && request()->segment(2) == null]
//                            );
//                        }
//                        if (auth()->user()->can('purchase.create')) {
//                            $sub->url(
//                                action('StockTransferController@create'),
//                                __('lang_v1.add_stock_transfer'),
//                                ['icon' => 'fa fas fa-plus-circle', 'active' => request()->segment(1) == 'stock-transfers' && request()->segment(2) == 'create']
//                            );
//                        }
//                    },
//                    ['icon' => 'fa fas fa-truck']
//                )->order(35);
//            }

            //stock adjustment dropdown
//            if (in_array('stock_adjustment', $enabled_modules) && (auth()->user()->can('purchase.view') || auth()->user()->can('purchase.create'))) {
//                $menu->dropdown(
//                    __('stock_adjustment.stock_adjustment'),
//                    function ($sub) {
//                        if (auth()->user()->can('purchase.view')) {
//                            $sub->url(
//                                action('StockAdjustmentController@index'),
//                                __('stock_adjustment.list'),
//                                ['icon' => 'fa fas fa-list', 'active' => request()->segment(1) == 'stock-adjustments' && request()->segment(2) == null]
//                            );
//                        }
//                        if (auth()->user()->can('purchase.create')) {
//                            $sub->url(
//                                action('StockAdjustmentController@create'),
//                                __('stock_adjustment.add'),
//                                ['icon' => 'fa fas fa-plus-circle', 'active' => request()->segment(1) == 'stock-adjustments' && request()->segment(2) == 'create']
//                            );
//                        }
//                    },
//                    ['icon' => 'fa fas fa-database']
//                )->order(40);
//            }

            //Expense dropdown
//            if (in_array('expenses', $enabled_modules) && (auth()->user()->can('all_expense.access') || auth()->user()->can('view_own_expense'))) {
//                $menu->dropdown(
//                    __('expense.expenses'),
//                    function ($sub) {
//                        $sub->url(
//                            action('ExpenseController@index'),
//                            __('lang_v1.list_expenses'),
//                            ['icon' => 'fa fas fa-list', 'active' => request()->segment(1) == 'expenses' && request()->segment(2) == null]
//                        );
//
//                        if (auth()->user()->can('expense.add')) {
//                            $sub->url(
//                                action('ExpenseController@create'),
//                                __('expense.add_expense'),
//                                ['icon' => 'fa fas fa-plus-circle', 'active' => request()->segment(1) == 'expenses' && request()->segment(2) == 'create']
//                            );
//                        }
//
//                        if (auth()->user()->can('expense.add') || auth()->user()->can('expense.edit')) {
//                            $sub->url(
//                                action('ExpenseCategoryController@index'),
//                                __('expense.expense_categories'),
//                                ['icon' => 'fa fas fa-circle', 'active' => request()->segment(1) == 'expense-categories']
//                            );
//                        }
//                    },
//                    ['icon' => 'fa fas fa-minus-circle']
//                )->order(45);
//            }
            //Accounts dropdown
            if (auth()->user()->can('account.access') && in_array('account', $enabled_modules)) {
                $menu->dropdown(
                    __('lang_v1.payment_accounts'),
                    function ($sub) {
                        $sub->url(
                            action('AccountController@index'),
                            __('account.list_accounts'),
                            ['icon' => 'fa fas fa-list', 'active' => request()->segment(1) == 'account' && request()->segment(2) == 'account']
                        );
                        $sub->url(
                            action('AccountReportsController@balanceSheet'),
                            __('account.balance_sheet'),
                            ['icon' => 'fa fas fa-book', 'active' => request()->segment(1) == 'account' && request()->segment(2) == 'balance-sheet']
                        );
                        $sub->url(
                            action('AccountReportsController@trialBalance'),
                            __('account.trial_balance'),
                            ['icon' => 'fa fas fa-balance-scale', 'active' => request()->segment(1) == 'account' && request()->segment(2) == 'trial-balance']
                        );
                        $sub->url(
                            action('AccountController@cashFlow'),
                            __('lang_v1.cash_flow'),
                            ['icon' => 'fa fas fa-exchange-alt', 'active' => request()->segment(1) == 'account' && request()->segment(2) == 'cash-flow']
                        );
                        $sub->url(
                            action('AccountReportsController@paymentAccountReport'),
                            __('account.payment_account_report'),
                            ['icon' => 'fa fas fa-file-alt', 'active' => request()->segment(1) == 'account' && request()->segment(2) == 'payment-account-report']
                        );
                    },
                    ['icon' => 'fa fas fa-money-check-alt']
                )->order(50);
            }

            //Reports — single link to the hub (/reports). The hub lists every
            //report grouped by section with per-user favorites, replacing the
            //old dropdown whose header wasn't clickable.
            //
            //Visible to every authenticated staff member. The hub itself
            //hides admin-only entries (Profit/Loss, Tax, Sales Rep, etc.)
            //via the `admin_only` flag on the catalog — see ReportsHubController.
            //Sarah 2026-04-28: "everyone needs access to all reports EXCEPT
            //for aggregated sales that is admin only."
            $menu->url(
                action('ReportsHubController@index'),
                __('report.reports'),
                ['icon' => 'fa fas fa-chart-bar', 'id' => 'tour_step8', 'active' => request()->segment(1) == 'reports']
            )->order(17);

            // Inventory Check (budget + distributor prices) is now a tab inside
            // the one Inventory link above, not its own sidebar item.

            $menu->url(url('/training'), 'Training', ['icon' => 'fa fas fa-graduation-cap', 'active' => request()->segment(1) == 'training'])->order(20);

            $menu->url(
                action('HelpController@index'),
                'Help & Handbook',
                ['icon' => 'fa fas fa-life-ring', 'active' => request()->segment(1) == 'help']
            )->order(20);

            //Supplies & requests. "Request a Supply" is open to every staff
            //member; the manage views are admin-only (business_settings.access).
            //Badge on "Request a Supply" = the user's requests a manager has
            //updated (ordered/received) that they haven't seen yet.
            $unseen = \App\Http\Controllers\SupplyRequestController::unseenCountFor(auth()->id());
            $badge = $unseen > 0 ? ' <span class="label label-warning">' . $unseen . '</span>' : '';
            $menu->dropdown(
                'Supplies' . $badge,
                function ($sub) use ($badge) {
                    $sub->url(
                        action('SupplyRequestController@myRequests'),
                        'Request a Supply' . $badge,
                        ['icon' => 'fa fas fa-hand-paper', 'active' => request()->segment(1) == 'supply-requests']
                    );
                    if (auth()->user()->can('business_settings.access')) {
                        $sub->url(
                            action('SupplyRequestController@admin'),
                            'Manage Requests',
                            ['icon' => 'fa fas fa-clipboard-list', 'active' => request()->segment(1) == 'admin' && request()->segment(2) == 'supply-requests']
                        );
                        $sub->url(
                            action('SuppliesController@index'),
                            'Stock Levels',
                            ['icon' => 'fa fas fa-boxes', 'active' => request()->segment(1) == 'admin' && request()->segment(2) == 'supplies']
                        );
                    }
                },
                ['icon' => 'fa fas fa-truck-loading']
            )->order(18);

            //Sourcing — demand-driven merchandise categories (toys, comics,
            //cards, etc.). Visible to every authenticated staff member, same
            //as Reports/Inventory Check above; editing priority/buy price
            //is gated inside SourcingController by 'sourcing.manage'.
            $menu->url(
                action('SourcingController@index'),
                'Sourcing',
                ['icon' => 'fa fas fa-search-dollar', 'active' => request()->segment(1) == 'sourcing']
            )->order(19);


            //Admin Tools — one dropdown at the bottom for the set-and-forget
            //admin pages, so the daily menu stays short (Sarah 2026-10-07:
            //"make it very very simple", consolidate, don't delete). Every
            //link keeps the exact permission gate it had in its old spot.
            $user = auth()->user();
            $is_owner = strtolower(trim((string) $user->first_name)) === 'jonathan'
                && strtolower(trim((string) $user->last_name)) === 'hedvat';
            $admin_links = [];
            if ($user->can('user.view')) {
                $admin_links[] = [action('ManageUserController@index'), __('user.users'), 'fa fas fa-user', request()->segment(1) == 'users'];
            }
            if ($user->can('roles.view')) {
                $admin_links[] = [action('RoleController@index'), __('user.roles'), 'fa fas fa-briefcase', request()->segment(1) == 'roles'];
            }
            // The old Settings dropdown (Business Settings) is commented out below,
            // which left the settings page with no link; Buy Margins lives there.
            if ($user->can('business_settings.access')) {
                $admin_links[] = [action('BusinessController@getBusinessSettings'), __('business.business_settings'), 'fa fas fa-cogs', request()->segment(1) == 'business' && request()->segment(2) == 'settings'];
                $admin_links[] = [action('BusinessController@getBusinessSettings') . '#buy-margins', 'Buy Margins', 'fa fas fa-percent', false];
            }
            if ($user->can('product.create')) {
                $admin_links[] = [route('manual-item-price-rules.index'), 'Manual Item Price Rules', 'fa fas fa-dollar-sign', request()->segment(1) == 'settings' && request()->segment(2) == 'manual-item-price-rules'];
                $admin_links[] = [route('product-entry-rules.index'), 'Product Entry Rules', 'fa fas fa-magic', request()->segment(1) == 'settings' && request()->segment(2) == 'product-entry-rules'];
            }
            if ($user->can('product.update')) {
                $admin_links[] = [url('/products/genre-fix'), 'Genre Fix', 'fa fas fa-tags', request()->segment(1) == 'products' && request()->segment(2) == 'genre-fix'];
                $admin_links[] = [url('/products/format-check'), 'Format Check (CD vs LP)', 'fa fas fa-compact-disc', request()->segment(1) == 'products' && request()->segment(2) == 'format-check'];
            }
            if ($is_owner) {
                $admin_links[] = [route('products.merge.index'), 'Merge Duplicates', 'fa fas fa-object-group', request()->segment(1) == 'products' && request()->segment(2) == 'merge'];
                $admin_links[] = [route('products.name.index'), 'Name Cleanup', 'fa fas fa-font', request()->segment(1) == 'products' && request()->segment(2) == 'name-cleanup'];
                $admin_links[] = [route('products.orphanedStockCleanup'), 'Orphaned Stock Cleanup', 'fa fas fa-eraser', request()->segment(1) == 'admin' && request()->segment(2) == 'orphaned-stock-cleanup'];
            }
            if ($user->can('backup')) {
                $admin_links[] = [action('BackUpController@index'), __('lang_v1.backup'), 'fa fas fa-hdd', request()->segment(1) == 'backup'];
            }
            if ($user->can('manage_modules')) {
                $admin_links[] = [action('Install\ModulesController@index'), __('lang_v1.modules'), 'fa fas fa-plug', request()->segment(1) == 'manage-modules'];
            }
            if (!empty($admin_links)) {
                $menu->dropdown(
                    'Admin Tools',
                    function ($sub) use ($admin_links) {
                        foreach ($admin_links as $l) {
                            $sub->url($l[0], $l[1], ['icon' => $l[2], 'active' => $l[3]]);
                        }
                    },
                    ['icon' => 'fa fas fa-tools']
                )->order(40);
            }

            //Booking menu
            if (in_array('booking', $enabled_modules) && (auth()->user()->can('crud_all_bookings') || auth()->user()->can('crud_own_bookings'))) {
                $menu->url(action('Restaurant\BookingController@index'), __('restaurant.bookings'), ['icon' => 'fas fa fa-calendar-check', 'active' => request()->segment(1) == 'bookings'])->order(65);
            }

            //Kitchen menu
            if (in_array('kitchen', $enabled_modules)) {
                $menu->url(action('Restaurant\KitchenController@index'), __('restaurant.kitchen'), ['icon' => 'fa fas fa-fire', 'active' => request()->segment(1) == 'modules' && request()->segment(2) == 'kitchen'])->order(70);
            }

            //Service Staff menu
            if (in_array('service_staff', $enabled_modules)) {
                $menu->url(action('Restaurant\OrderController@index'), __('restaurant.orders'), ['icon' => 'fa fas fa-list-alt', 'active' => request()->segment(1) == 'modules' && request()->segment(2) == 'orders'])->order(75);
            }

            //Notification template menu
//            if (auth()->user()->can('send_notifications')) {
//                $menu->url(action('NotificationTemplateController@index'), __('lang_v1.notification_templates'), ['icon' => 'fa fas fa-envelope', 'active' => request()->segment(1) == 'notification-templates'])->order(80);
//            }

            //Settings Dropdown
            if (auth()->user()->can('business_settings.access') ||
                auth()->user()->can('barcode_settings.access') ||
                auth()->user()->can('invoice_settings.access') ||
                auth()->user()->can('tax_rate.view') ||
                auth()->user()->can('tax_rate.create') ||
                auth()->user()->can('access_package_subscriptions')) {
//                $menu->dropdown(
//                    __('business.settings'),
//                    function ($sub) use ($enabled_modules) {
//                        if (auth()->user()->can('business_settings.access')) {
//                            $sub->url(
//                                action('BusinessController@getBusinessSettings'),
//                                __('business.business_settings'),
//                                ['icon' => 'fa fas fa-cogs', 'active' => request()->segment(1) == 'business', 'id' => "tour_step2"]
//                            );
//                            $sub->url(
//                                action('BusinessLocationController@index'),
//                                __('business.business_locations'),
//                                ['icon' => 'fa fas fa-map-marker', 'active' => request()->segment(1) == 'business-location']
//                            );
//                        }
//                        if (auth()->user()->can('invoice_settings.access')) {
//                            $sub->url(
//                                action('InvoiceSchemeController@index'),
//                                __('invoice.invoice_settings'),
//                                ['icon' => 'fa fas fa-file', 'active' => in_array(request()->segment(1), ['invoice-schemes', 'invoice-layouts'])]
//                            );
//                        }
//                        if (auth()->user()->can('barcode_settings.access')) {
//                            $sub->url(
//                                action('BarcodeController@index'),
//                                __('barcode.barcode_settings'),
//                                ['icon' => 'fa fas fa-barcode', 'active' => request()->segment(1) == 'barcodes']
//                            );
//                        }
//                        if (auth()->user()->can('access_printers')) {
//                            $sub->url(
//                                action('PrinterController@index'),
//                                __('printer.receipt_printers'),
//                                ['icon' => 'fa fas fa-share-alt', 'active' => request()->segment(1) == 'printers']
//                            );
//                        }
//
//                        if (auth()->user()->can('tax_rate.view') || auth()->user()->can('tax_rate.create')) {
//                            $sub->url(
//                                action('TaxRateController@index'),
//                                __('tax_rate.tax_rates'),
//                                ['icon' => 'fa fas fa-bolt', 'active' => request()->segment(1) == 'tax-rates']
//                            );
//                        }
//
//                        if (in_array('tables', $enabled_modules) && auth()->user()->can('access_tables')) {
//                            $sub->url(
//                                action('Restaurant\TableController@index'),
//                                __('restaurant.tables'),
//                                ['icon' => 'fa fas fa-table', 'active' => request()->segment(1) == 'modules' && request()->segment(2) == 'tables']
//                            );
//                        }
//
//                        if (in_array('modifiers', $enabled_modules) && (auth()->user()->can('product.view') || auth()->user()->can('product.create'))) {
//                            $sub->url(
//                                action('Restaurant\ModifierSetsController@index'),
//                                __('restaurant.modifiers'),
//                                ['icon' => 'fa fas fa-pizza-slice', 'active' => request()->segment(1) == 'modules' && request()->segment(2) == 'modifiers']
//                            );
//                        }
//
//                        if (in_array('types_of_service', $enabled_modules) && auth()->user()->can('access_types_of_service')) {
//                            $sub->url(
//                                action('TypesOfServiceController@index'),
//                                __('lang_v1.types_of_service'),
//                                ['icon' => 'fa fas fa-user-circle', 'active' => request()->segment(1) == 'types-of-service']
//                            );
//                        }
//                    },
//                    ['icon' => 'fa fas fa-cog', 'id' => 'tour_step3']
//                )->order(85);
            }
        });
        
        //Add menus from modules
        $moduleUtil = new ModuleUtil;
        $moduleUtil->getModuleData('modifyAdminMenu');

        // Record this page visit and sort the menu most-used first.
        \App\Utils\NavUsage::record($request);
        \App\Utils\NavUsage::applyOrder(Menu::instance('admin-sidebar-menu'));

        return $next($request);
    }
}