<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

/**
 * Website order fulfillment console, moved into the ERP (Sarah, 2026-08-27
 * onward) so it can eventually replace nivessa.com's own /admin/orders.
 * Started as cancellation only (the website admin's old generic "Change
 * Status" dropdown had no required reason); grew into the full Needs
 * Action/To Ship/Pickup/Completed/Archived console mirroring
 * src/app/admin/orders/page.jsx on the website. Talks to the website's ERP
 * bridge (POST/GET /api/v1/erp/orders*) the same way EventsController talks
 * to the RSVP/preorder bridge — a small self-contained curl helper here
 * rather than sharing EventsController's, since that class is live day-of
 * event tooling and not worth the risk of touching for this.
 */
class WebsiteOrdersController extends Controller
{
    // Keep in sync with CANCEL_REASONS in server/controllers/erpOrderCancel.controller.js
    const REASONS = [
        'sold_in_store'   => 'Sold in store before online inventory updated',
        'sold_on_discogs' => 'Sold on Discogs before online inventory updated',
        'condition_issue' => "Condition issue we didn't catch",
        'other'           => 'Other (type a reason)',
    ];

    // Keep in sync with the status <select> on the website's order-status
    // modal (src/app/admin/orders/page.jsx).
    const STATUSES = [
        'processing'       => 'Processing',
        'ready_for_pickup' => 'Ready for Pickup',
        'picked_up'        => 'Picked Up',
        'shipped'          => 'Shipped',
        'email_sent'       => 'Email Sent',
        'delivered'        => 'Delivered',
        'cancelled'        => 'Cancelled',
        'flag'             => 'Flag',
    ];

    // Tab definitions — same rules as the TABS constant in
    // src/app/admin/orders/page.jsx. Archived is handled separately (it
    // matches by the `archived` flag, not by status). preorder_ship/
    // preorder_pickup mirror the website's carve-out: an order with any
    // not-yet-arrived item is pulled out of Needs Action/To Ship/Pickup
    // into its own bucket, since there's nothing to action until the
    // stock actually arrives (see matchesTab()).
    const TABS = [
        'needs_action'    => ['label' => 'Needs Action',      'statuses' => ['processing', 'flag', 'pending', ''], 'fulfillment' => null],
        'to_ship'         => ['label' => 'To Ship',           'statuses' => ['processing', 'pending', 'flag', ''],                     'fulfillment' => 'shipping'],
        'pickup'          => ['label' => 'Pickup',            'statuses' => ['processing', 'pending', 'flag', ''], 'fulfillment' => 'pickup'],
        // Pulled and waiting for the customer (Sarah, 2026-10-16)
        'ready_pickup'    => ['label' => 'Ready for Pickup',  'statuses' => ['ready_for_pickup'], 'fulfillment' => 'pickup'],
        // Every item picked, just needs packing and a label (Sarah, 2026-10-16)
        'ready_ship'      => ['label' => 'Ready to Ship',     'statuses' => ['processing', 'pending', 'flag', ''],                     'fulfillment' => 'shipping'],
        // An item marked Can't Find: decide refund or other fix (Sarah, 2026-10-19)
        'cant_find'       => ['label' => "Can't Find: Decide Refund", 'statuses' => ['processing', 'pending', 'flag', 'ready_for_pickup', ''], 'fulfillment' => null],
        // Ship + pickup preorders in one tab (Sarah, 2026-10-19: simplify)
        // Pico marked it Can't Find: Hollywood checks its bins before anyone decides a refund (Sarah, 2026-10-20)
        'recheck_hw'      => ['label' => 'Recheck in HW Bins', 'statuses' => ['processing', 'pending', 'flag', 'ready_for_pickup', ''], 'fulfillment' => null],
        // Any refund on the order: ERP cancel, item cancel, or straight in Stripe (Sarah, 2026-10-20)
        'refunded'        => ['label' => 'Refunded', 'statuses' => [], 'fulfillment' => null],
        // Discogs orders still unpaid-to-ship past 30 days: a manager checks each (Sarah, 2026-10-21)
        'discogs_old'     => ['label' => 'Old Discogs orders to check', 'statuses' => [], 'fulfillment' => null],
        'preorders'       => ['label' => 'Preorders', 'statuses' => ['processing', 'ready_for_pickup', 'flag', 'pending', ''], 'fulfillment' => null],
        'preorder_ship'   => ['label' => 'Preorder · To Ship', 'statuses' => ['processing', 'ready_for_pickup', 'flag', 'pending', ''], 'fulfillment' => 'shipping'],
        'preorder_pickup' => ['label' => 'Preorder · Pickup',  'statuses' => ['processing', 'ready_for_pickup', 'flag', 'pending', ''], 'fulfillment' => 'pickup'],
        'completed'       => ['label' => 'Completed',         'statuses' => ['shipped', 'picked_up', 'delivered', 'email_sent', 'cancelled'], 'fulfillment' => null],
    ];

    const PICKUP_SLA_WARN_HOURS = 24;
    const PICKUP_SLA_OVERDUE_HOURS = 48;

    /**
     * One order at a time for Nick (Sarah 2026-12-16: the Orders page is
     * overwhelming). Website orders first, oldest first, then Discogs. Reads
     * the same data as the Orders page; it never changes an order itself:
     * the buttons open the order on the Orders page, where packing, labels and
     * Can't find already work.
     */
    public function nextOrder(Request $request)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        $sub = Request::create('/website-orders', 'GET', ['tab' => 'to_ship']);
        $sub->setUserResolver(function () { return auth()->user(); });
        $view = $this->index($sub);
        $d = method_exists($view, 'getData') ? $view->getData() : [];
        $erp = $d['erpLocations'] ?? [];
        $queue = [];
        $web = array_values(array_filter((array) ($d['orders'] ?? []), fn($o) => !empty($o['items'])));
        usort($web, fn($a, $b) => strtotime($a['createdAt'] ?? '') <=> strtotime($b['createdAt'] ?? ''));
        foreach ($web as $o) {
            $addr = $o['shippingAddress'][0] ?? [];
            $lines = [];
            foreach ($o['items'] as $it) {
                if (!empty($it['cancelled']) || (empty($it['product_id']) && !empty($it['gift_card_amount'])) || ($it['is_gift_card'] ?? false) === true) continue;
                $pid = (int) ($it['product_id']['posProductId'] ?? 0);
                $lines[] = [
                    'img' => ($it['product_id']['image'] ?? null) ?: ($it['product_image'] ?? null),
                    'name' => $it['product_id']['name'] ?? ($it['product_name'] ?? 'Item'),
                    'artist' => ($it['product_id']['artist'] ?? null) ?: ($it['product_artist'] ?? null),
                    'format' => $it['product_id']['format'] ?? null,
                    'qty' => (int) ($it['quantity'] ?? 1),
                    'where' => empty($it['product_id']) ? '' : self::pullSpot($it, $erp[$pid] ?? null),
                ];
            }
            if (!$lines) continue;
            $queue[] = ['source' => 'Website', 'title' => 'Order #' . ($o['orderNumber'] ?? substr((string) ($o['_id'] ?? ''), -6)),
                'who' => trim(($o['display_name'] ?? (($addr['name'] ?? null) ?: ($o['user_id']['name'] ?? 'Guest'))) . (!empty($addr['city']) ? ', ' . $addr['city'] . ' ' . ($addr['state'] ?? '') : '')),
                'placed' => $o['createdAt'] ?? null, 'lines' => $lines,
                'open' => url('/website-orders?order=' . ($o['_id'] ?? ''))];
        }
        $dg = (array) ($d['discogsToShip'] ?? []);
        usort($dg, fn($a, $b) => strtotime($a['order_date'] ?? '') <=> strtotime($b['order_date'] ?? ''));
        $dgErp = self::erpLocations(array_map(fn($x) => ['items' => array_map(fn($it) => ['product_id' => ['posProductId' => $it['erp_product_id'] ?? null]], $x['items'] ?? [])], $dg));
        foreach ($dg as $o) {
            $lines = [];
            foreach (($o['items'] ?? []) as $it) {
                $pid = (int) ($it['erp_product_id'] ?? 0);
                $lines[] = ['img' => $it['image'] ?? null, 'name' => $it['name'] ?? 'Item', 'artist' => $it['artist'] ?? null, 'format' => $it['format'] ?? null,
                    'qty' => (int) ($it['quantity'] ?? 1),
                    'where' => self::pullSpot(['discogs_code' => $it['location'] ?? null, 'location' => ['zone' => (string) ($it['zone'] ?? '')], 'product_id' => ['posProductId' => $pid]], $pid ? ($dgErp[$pid] ?? null) : null)];
            }
            if (!$lines) continue;
            $queue[] = ['source' => 'Discogs', 'title' => 'Discogs order ' . ($o['id'] ?? ''), 'who' => (string) ($o['buyer'] ?? ''),
                'placed' => $o['order_date'] ?? null, 'lines' => $lines,
                'open' => url('/website-orders?tab=to_ship&q=' . urlencode((string) ($o['id'] ?? '')))];
        }
        $webCount = count(array_filter($queue, fn($q) => $q['source'] === 'Website'));
        $i = max(0, min((int) $request->query('n', 0), max(0, count($queue) - 1)));
        $tc = $d['tabCounts'] ?? [];
        return view('website-orders.next', [
            'order' => $queue[$i] ?? null, 'pos' => $i, 'total' => count($queue), 'webCount' => $webCount,
            'weekShipped' => (int) ($tc['week_shipped'] ?? 0), 'weekOpen' => (int) ($tc['week_open'] ?? 0),
            'bridgeError' => $d['bridgeError'] ?? false,
        ]);
    }

    public function index(Request $request)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        $this->loadBinMap();
        $activeTab = $request->query('tab', 'to_ship');
        if (!array_key_exists($activeTab, self::TABS) && !in_array($activeTab, ['archived', 'unsorted'], true)) {
            $activeTab = 'needs_action';
        }
        $statusFilter = (string) $request->query('status', '');
        // An order link (?order=) shows the order whatever its payment status (refunded too)
        $paymentStatusFilter = (string) $request->query('payment_status', (preg_match('/^[a-f0-9]{24}$/i', (string) $request->query('order', '')) || $activeTab === 'refunded') ? 'all' : 'completed');
        $search = trim((string) $request->query('q', ''));
        $dateFrom = (string) $request->query('from', '');
        $dateTo = (string) $request->query('to', '');
        // Pickup location filter, same as the website admin: hollywood, pico,
        // or unknown (pickup orders with no location saved).
        $locationFilter = (string) $request->query('location', '');
        // Filters used by the #shipping summary links (Sarah, 2026-10-13):
        // overdue=1 (5+ days old), only=website|discogs, shipped_since /
        // cancelled_since (ISO time of the previous summary post).
        $overdueOnly = $request->query('overdue') === '1';
        $onlySource = (string) $request->query('only', '');
        $shippedSince = strtotime((string) $request->query('shipped_since', '')) ?: 0;
        $cancelledSince = strtotime((string) $request->query('cancelled_since', '')) ?: 0;
        $overdueCutoff = time() - 5 * 86400;

        // payment_status is passed to the bridge itself (not just filtered
        // client-side after) so the 300-order window is filled with orders
        // that actually match, instead of getting crowded out by pending/
        // failed-payment orders and pushing real matches out of the window.
        // Archived orders only when the Archived tab is open: with them the
        // website took 74s and the page showed "Couldn't reach the website"
        // (12/16/26); without them it answers in ~5s.
        $wantArchived = $activeTab === 'archived';
        $resp = $this->cachedListGet('/erp/orders/console?limit=300' . ($wantArchived ? '&includeArchived=1' : '') . '&payment_status=' . urlencode($paymentStatusFilter), 25);
        $bridgeError = $resp === null || ($resp['success'] ?? true) === false;
        // Never a blank page (Sarah 12/16/26: "it shouldn't shut down the whole
        // system"): every good answer is kept, and when the website is slow or
        // down the page shows the last good list with a note instead of an error.
        $staleKey = 'wo_console_last_' . md5($paymentStatusFilter . '|' . (int) $wantArchived);
        $staleAt = null;
        if (!$bridgeError && is_array($resp['data'] ?? null)) {
            try { \Cache::put($staleKey, ['at' => time(), 'data' => $resp['data']], 6 * 3600); } catch (\Throwable $e) {}
        } elseif ($bridgeError) {
            $last = null;
            try { $last = \Cache::get($staleKey); } catch (\Throwable $e) {}
            if (is_array($last['data'] ?? null)) {
                $resp = ['success' => true, 'data' => $last['data']];
                $bridgeError = false;
                $staleAt = (int) $last['at'];
            }
        }
        $allOrders = $bridgeError ? [] : ($resp['data'] ?? []);
        // Orders sent to the decision step show whatever their payment status (Sarah, 2026-10-22)
        foreach ($allOrders as &$fo) {
            if (!empty($fo['erp_decision']) && $paymentStatusFilter !== 'all' && ($fo['payment_status'] ?? '') !== $paymentStatusFilter) {
                $fo['_payment_real'] = $fo['payment_status'] ?? '';
                $fo['payment_status'] = $paymentStatusFilter;
            }
        }
        unset($fo);
        self::$erpCache = self::erpLocations($allOrders);
        $bridgeErrorMessage = $bridgeError ? ($resp['message'] ?? 'Could not reach the website.') : null;

        // Link to one order (?order=<id>), e.g. pasted in Slack (Sarah, 2026-10-16):
        // open the tab it lives in and show just that order.
        $linkOrder = (string) $request->query('order', '');
        if (!preg_match('/^[a-f0-9]{24}$/i', $linkOrder)) $linkOrder = '';
        // Orders can never disappear (Sarah, 2026-10-21): a linked order outside
        // the newest-300 window (or archived) is fetched on its own.
        $linkedExtra = [];
        if ($linkOrder !== '' && !$bridgeError && !in_array($linkOrder, array_column($allOrders, '_id'), true)) {
            $one = $this->websiteApi('GET', '/erp/orders/console?order=' . $linkOrder);
            $linkedExtra = ($one['success'] ?? false) ? array_values(array_filter($one['data'] ?? [], fn($x) => ($x['_id'] ?? '') === $linkOrder)) : [];
        }
        // Search finds every order for that buyer/order number, any tab, status
        // or age, not just the loaded window (Sarah, 2026-10-21: Apurva's order
        // sat on Can't Find and a search on To Ship came back empty)
        $searchAll = $search !== '' && $linkOrder === '';
        if ($searchAll && !$bridgeError) {
            $found = $this->websiteApi('GET', '/erp/orders/console?q=' . urlencode($search), null, 20);
            $have = array_flip(array_column($allOrders, '_id'));
            foreach (($found['success'] ?? false) ? ($found['data'] ?? []) : [] as $fo) {
                if (!isset($have[$fo['_id'] ?? ''])) $linkedExtra[] = $fo;
            }
            self::$erpCache = self::erpLocations(array_merge($allOrders, $linkedExtra));
        }
        if ($linkOrder !== '') {
            foreach (array_merge($allOrders, $linkedExtra) as $lo) {
                if (($lo['_id'] ?? '') !== $linkOrder) continue;
                // Keep the normal Completed view (and counts) unless this order needs All
                if (($lo['payment_status'] ?? '') === 'completed' && !$request->has('payment_status')) $paymentStatusFilter = 'completed';
                foreach (array_merge(array_keys(self::TABS), ['archived']) as $t) {
                    // Skip Need to Pull when it has nothing left to pull there (Sarah, 2026-10-21)
                    if (self::matchesTab($lo, $t) && self::showsOnNeedToPull($lo, $t)) { $activeTab = $t; break; }
                }
                break;
            }
            $search = $linkOrder;
        }

        $tabCounts = ['needs_action' => 0, 'to_ship' => 0, 'pickup' => 0, 'ready_pickup' => 0, 'ready_ship' => 0, 'ready_ship_hw' => 0, 'ready_ship_pico' => 0, 'needs_action_hw' => 0, 'needs_action_pico' => 0, 'needs_action_warehouse' => 0, 'needs_action_hollywood' => 0, 'preorders' => 0, 'cant_find' => 0, 'recheck_hw' => 0, 'refunded' => 0, 'ready_pickup_hollywood' => 0, 'ready_pickup_pico' => 0, 'preorder_ship' => 0, 'preorder_pickup' => 0, 'completed' => 0, 'archived' => 0, 'pickup_overdue' => 0];
        foreach ($allOrders as $o) {
            // Mirror the website: its badge counts only ever see orders
            // already fetched for the active payment_status filter
            // (useGetAllOrdersQuery({payment_status})). This bridge pulls
            // every payment status in one shot, so the same filter has to
            // be applied here before counting, or the badges run way
            // ahead of what nivessa.com/admin/orders shows (pending/
            // failed/refunded orders were inflating every count).
            if ($paymentStatusFilter !== 'all' && ($o['payment_status'] ?? '') !== $paymentStatusFilter) {
                continue;
            }
            if (!empty($o['archived'])) {
                $tabCounts['archived']++;
                continue;
            }
            $status = $o['order_status'] ?? '';
            $fm = $o['fulfillment_method'] ?? null;
            if (self::isGiftCardOrder($o)) {
                $tabCounts['completed']++;
                continue;
            }
            if (in_array($status, self::TABS['completed']['statuses'], true)) $tabCounts['completed']++;
            if (self::matchesTab($o, 'cant_find')) $tabCounts['cant_find']++;
            if (self::matchesTab($o, 'recheck_hw')) $tabCounts['recheck_hw']++;
            if (self::isRefunded($o)) $tabCounts['refunded']++;

            // Preorder orders (any item not in stock yet) get their own
            // buckets — nothing for staff to action until the street date,
            // so they're excluded from Needs Action/To Ship/Pickup below.
            if (self::orderHasPreorderItem($o)) {
                if (in_array($status, self::TABS['preorders']['statuses'], true) && in_array($fm, ['shipping', 'pickup'], true)) $tabCounts['preorders']++;
                if ($fm === 'shipping' && in_array($status, self::TABS['preorder_ship']['statuses'], true)) {
                    $tabCounts['preorder_ship']++;
                }
                if ($fm === 'pickup' && in_array($status, self::TABS['preorder_pickup']['statuses'], true)) {
                    $tabCounts['preorder_pickup']++;
                }
                continue;
            }

            if (in_array($status, self::TABS['needs_action']['statuses'], true) && !($fm === 'shipping' && self::allPicked($o))) $tabCounts['needs_action']++;
            if ($fm === 'shipping' && in_array($status, self::TABS['to_ship']['statuses'], true)) {
                $tabCounts[self::allPicked($o) ? 'ready_ship' : 'to_ship']++;
                // ready_ship_{spot} is counted once per order further down (packSpot)
                if (self::allPicked($o)) $tabCounts['ready_ship_hw'] += self::shipStore($o) === 'pico' ? 0 : 1;
            }
            if ($fm === 'pickup' && $status === 'ready_for_pickup') {
                $tabCounts['ready_pickup']++;
                // Split by pickup store (Sarah, 2026-10-20)
                $tabCounts['ready_pickup_' . (($o['pickup_location'] ?? '') === 'pico' ? 'pico' : 'hollywood')]++;
            }
            if ($fm === 'pickup' && in_array($status, self::TABS['pickup']['statuses'], true)) {
                $tabCounts['pickup']++;
                if (self::hoursSince($o['createdAt'] ?? null) >= self::PICKUP_SLA_OVERDUE_HOURS) {
                    $tabCounts['pickup_overdue']++;
                }
            }
        }

        // Pickup orders with no known location. Not archive-filtered on
        // purpose (matches the website): they need their location fixed.
        $unknownLocationCount = 0;
        $preorderSummary = [];
        foreach ($allOrders as $o) {
            if ($paymentStatusFilter !== 'all' && ($o['payment_status'] ?? '') !== $paymentStatusFilter) continue;
            if (($o['fulfillment_method'] ?? null) === 'pickup' && !self::knownPickupLocation($o)) $unknownLocationCount++;
            if (!empty($o['archived'])) continue;
            // Total preorders per album (ship + pickup combined), for the
            // preorder tabs.
            foreach ($o['items'] ?? [] as $item) {
                $p = $item['product_id'] ?? null;
                if (!is_array($p) || empty($p['isPreorder'])) continue;
                $key = $p['_id'] ?? ($p['name'] ?? ($item['product_name'] ?? null));
                if (!$key) continue;
                if (!isset($preorderSummary[$key])) {
                    $preorderSummary[$key] = [
                        'name' => $p['name'] ?? ($item['product_name'] ?? 'Untitled'),
                        'media' => self::mediaTypeLabel($p['productType'] ?? null),
                        'format' => $p['format'] ?? null,
                        'sku' => $p['sku'] ?? null,
                        'price' => $p['price'] ?? ($item['price'] ?? null),
                        'street_date' => $p['preorderShipDate'] ?? null,
                        'erp_id' => $p['posProductId'] ?? null,
                        'quantity' => 0,
                    ];
                }
                $preorderSummary[$key]['quantity'] += (int) ($item['quantity'] ?? 0);
            }
        }
        $preorderSummary = array_values($preorderSummary);
        usort($preorderSummary, function ($a, $b) {
            $ta = $a['street_date'] ? strtotime($a['street_date']) : PHP_INT_MAX;
            $tb = $b['street_date'] ? strtotime($b['street_date']) : PHP_INT_MAX;
            return $ta === $tb ? strcasecmp($a['name'], $b['name']) : $ta <=> $tb;
        });

        // Store filter needs each item's pull spot (same as the Location column)
        $filterLocations = self::$erpCache;
        // Items waiting to be pulled at each spot (Store filter + Pick route)
        $pullCounts = ['hollywood' => 0, 'pico' => 0, 'warehouse' => 0];
        $needBy = ['hw' => [], 'pico' => [], 'warehouse' => [], 'hollywood' => []];
        foreach (self::pendingPulls($allOrders, $filterLocations) as $pr) {
            if (isset($pullCounts[$pr['store']])) $pullCounts[$pr['store']]++;
            // Need to Pull split by store: HW = Hollywood store + warehouse
            if ($paymentStatusFilter === 'all' || ($pr['order']['payment_status'] ?? '') === $paymentStatusFilter) {
                $k = $pr['store'] === 'pico' ? 'pico' : (in_array($pr['store'], ['hollywood', 'warehouse'], true) ? 'hw' : null);
                // Counted in items, not orders (Sarah, 2026-10-20: "says 3 but there are a lot more")
                if ($k) $needBy[$k][] = 1;
                // Need to Pull is split HW Warehouse / HW Store / Pico (Sarah, 2026-10-20)
                if (in_array($pr['store'], ['warehouse', 'hollywood'], true)) $needBy[$pr['store']][] = 1;
                // Shipments vs pickups rows (Sarah, 2026-10-20)
                if (($pr['order']['fulfillment_method'] ?? null) === 'pickup') {
                    if ($k) $tabCounts['pickup_' . $k] = ($tabCounts['pickup_' . $k] ?? 0) + 1;
                    // All three spots on every step (Sarah, 2026-10-21)
                    if (in_array($pr['store'], ['warehouse', 'hollywood'], true)) $tabCounts['pickup_' . $pr['store']] = ($tabCounts['pickup_' . $pr['store']] ?? 0) + 1;
                } elseif (isset($pullCounts[$pr['store']])) {
                    $tabCounts['to_ship_' . $pr['store']] = ($tabCounts['to_ship_' . $pr['store']] ?? 0) + 1;
                }
            }
        }
        // Ready to Ship and Recheck split by spot too: orders with an item there (Sarah, 2026-10-21)
        foreach ($allOrders as $so) {
            if ($paymentStatusFilter !== 'all' && ($so['payment_status'] ?? '') !== $paymentStatusFilter) continue;
            // Ready to Ship counts each order once, at the spot that packs it (Sarah, 2026-10-21: "1 order at pico, why 2")
            if (self::matchesTab($so, 'ready_ship')) $tabCounts['ready_ship_' . self::packSpot($so)] = ($tabCounts['ready_ship_' . self::packSpot($so)] ?? 0) + 1;
            foreach (['recheck_hw' => true] as $st => $cfOnly) {
                if (!self::matchesTab($so, $st)) continue;
                foreach (self::orderSpots($so, $cfOnly) as $spot) $tabCounts[$st . '_' . $spot] = ($tabCounts[$st . '_' . $spot] ?? 0) + 1;
            }
        }
        $tabCounts['needs_action_hw'] = count($needBy['hw']);
        $tabCounts['needs_action_pico'] = count($needBy['pico']);
        $tabCounts['needs_action_warehouse'] = count($needBy['warehouse']);
        $tabCounts['needs_action_hollywood'] = count($needBy['hollywood']);
        // Safety net (Sarah, 2026-10-21: "orders cannot disappear"): paid orders
        // that no tab shows land on Not on Any Tab, flagged at the top.
        $noTabIds = [];
        foreach ($allOrders as $nt) {
            if ($paymentStatusFilter !== 'all' && ($nt['payment_status'] ?? '') !== $paymentStatusFilter) continue;
            $onTab = false;
            foreach (array_merge(array_keys(self::TABS), ['archived']) as $t) {
                if (self::matchesTab($nt, $t) && self::showsOnNeedToPull($nt, $t)) { $onTab = true; break; }
            }
            if (!$onTab) $noTabIds[$nt['_id'] ?? ''] = true;
        }
        $tabCounts['unsorted'] = count($noTabIds);
        // Orders no tab fits go to the manager decision step, not a warning
        // banner (Sarah, 2026-10-21: "i dont like this")
        $tabCounts['cant_find'] = ($tabCounts['cant_find'] ?? 0) + count($noTabIds);
        // Shipped this week (Mon-Sun, LA time) with $, for the top progress bar (Sarah, 2026-10-21)
        $weekStart = (new \DateTime('monday this week', new \DateTimeZone('America/Los_Angeles')))->getTimestamp();
        $tabCounts['week_shipped'] = 0;
        $tabCounts['week_shipped_amt'] = 0.0;
        $tabCounts['week_open'] = 0;
        foreach ($allOrders as $wo) {
            if (($wo['payment_status'] ?? '') !== 'completed' || ($wo['fulfillment_method'] ?? null) !== 'shipping') continue;
            if (($wo['order_status'] ?? '') === 'shipped' && (strtotime($wo['shipped_at'] ?? '') ?: 0) >= $weekStart) {
                $tabCounts['week_shipped']++;
                $tabCounts['week_shipped_amt'] += (float) ($wo['total_amount'] ?? 0);
            } elseif (self::matchesTab($wo, 'to_ship') || self::matchesTab($wo, 'ready_ship')) {
                $tabCounts['week_open']++;
            }
        }
        // Refunded this week (Mon-Sun LA): orders, items, $ (Sarah 12/16/26). Fully
        // refunded orders aren't in the completed list, so read those too.
        $tabCounts['week_refund_orders'] = 0; $tabCounts['week_refund_items'] = 0; $tabCounts['week_refund_amt'] = 0.0;
        try {
            $rfPool = $allOrders;
            $rfResp = $this->cachedListGet('/erp/orders/console?limit=300&payment_status=refunded', 20);
            if (($rfResp['success'] ?? false) && is_array($rfResp['data'] ?? null)) $rfPool = array_merge($rfPool, $rfResp['data']);
            $rfSeen = [];
            foreach ($rfPool as $ro) {
                $rid = (string) ($ro['_id'] ?? '');
                if ($rid === '' || isset($rfSeen[$rid]) || !self::isRefunded($ro)) continue;
                $rfSeen[$rid] = true;
                [$rAmt, $rLast] = self::refundSummary($ro);
                $rAt = strtotime((string) ($rLast ?: ($ro['cancel_refund']['at'] ?? ($ro['updatedAt'] ?? '')))) ?: 0;
                if ($rAt < $weekStart) continue;
                $tabCounts['week_refund_orders']++;
                $tabCounts['week_refund_amt'] += (float) $rAmt;
                $full = ($ro['payment_status'] ?? '') === 'refunded';
                foreach (($ro['items'] ?? []) as $rit) if ($full || !empty($rit['cancelled'])) $tabCounts['week_refund_items'] += (int) ($rit['quantity'] ?? 1);
            }
        } catch (\Throwable $e) {}
        // Almost done: shipping orders with only 1 item left to pull (Sarah, 2026-10-21: "something positive")
        $tabCounts['almost_done'] = 0;
        foreach ($allOrders as $ao) {
            if ($paymentStatusFilter !== 'all' && ($ao['payment_status'] ?? '') !== $paymentStatusFilter) continue;
            if (!self::matchesTab($ao, 'to_ship')) continue;
            $pp = $ao['pick_progress'] ?? null;
            if ($pp && (int) ($pp['picked'] ?? 0) > 0 && (int) ($pp['total'] ?? 0) - (int) ($pp['picked'] ?? 0) === 1) $tabCounts['almost_done']++;
        }
        // Pulled vs left per spot, for the progress bars (Sarah, 2026-10-21)
        foreach ($allOrders as $po) {
            if ($paymentStatusFilter !== 'all' && ($po['payment_status'] ?? '') !== $paymentStatusFilter) continue;
            if (!self::matchesTab($po, 'to_ship') && !self::matchesTab($po, 'ready_ship')) continue;
            $pst = [];
            foreach (($po['pick_progress']['lines'] ?? []) as $pl) $pst[strtolower(trim((string) ($pl['name'] ?? '')))] = $pl['status'] ?? '';
            foreach (($po['items'] ?? []) as $it) {
                if (!empty($it['cancelled']) || !empty($it['is_gift_card']) || empty($it['product_id'])) continue;
                if (!in_array($pst[strtolower(trim((string) ($it['product_id']['name'] ?? ($it['product_name'] ?? ''))))] ?? '', ['Picked', 'Packed', 'Shipped', 'Dropshipped'], true)) continue;
                $sp = self::pullStore(self::pullParts($it, self::$erpCache[(int) ($it['product_id']['posProductId'] ?? 0)] ?? null)['place']);
                if ($sp !== '') $tabCounts['pulled_' . $sp] = ($tabCounts['pulled_' . $sp] ?? 0) + 1;
            }
        }
        $almostOnly = $request->query('almost') === '1';
        $orders = array_values(array_filter(array_merge($allOrders, $linkedExtra), function ($o) use ($almostOnly, $searchAll, $noTabIds, $linkOrder, $activeTab, $statusFilter, $paymentStatusFilter, $search, $dateFrom, $dateTo, $overdueOnly, $onlySource, $shippedSince, $cancelledSince, $overdueCutoff, $locationFilter, $filterLocations) {
            // An order link always shows that order, whatever tab or filter (Sarah, 2026-10-21)
            if ($linkOrder !== '') return ($o['_id'] ?? '') === $linkOrder;
            // Search ignores tabs and store filters: every match shows, labeled with its tab
            if ($searchAll) return self::searchMatches($o, $search);
            if ($activeTab === 'unsorted' && !isset($noTabIds[$o['_id'] ?? ''])) return false;
            if ($activeTab === 'cant_find' && isset($noTabIds[$o['_id'] ?? ''])) return true;
            // Almost done: 1 item left to pull, at least one already picked (Sarah, 2026-10-22)
            if ($almostOnly) {
                $pp = $o['pick_progress'] ?? null;
                if (!$pp || (int) ($pp['picked'] ?? 0) === 0 || (int) ($pp['total'] ?? 0) - (int) ($pp['picked'] ?? 0) !== 1) return false;
            }
            if ($onlySource === 'discogs') return false;
            if ($overdueOnly && (strtotime($o['createdAt'] ?? '') ?: PHP_INT_MAX) > $overdueCutoff) return false;
            if ($shippedSince && (strtotime($o['shipped_at'] ?? '') ?: 0) < $shippedSince) return false;
            if ($cancelledSince && (strtotime($o['cancelled_at'] ?? '') ?: 0) < $cancelledSince) return false;
            if ($activeTab !== 'unsorted' && !self::matchesTab($o, $activeTab)) return false;
            if (!self::showsOnNeedToPull($o, $activeTab)) return false;
            if ($paymentStatusFilter !== 'all' && ($o['payment_status'] ?? '') !== $paymentStatusFilter) return false;
            if ($statusFilter !== '' && ($o['order_status'] ?? '') !== $statusFilter) return false;
            if ($activeTab === 'ready_pickup' && in_array($locationFilter, ['hollywood', 'pico'], true)) {
                if ((($o['pickup_location'] ?? '') === 'pico' ? 'pico' : 'hollywood') !== $locationFilter) return false;
            } elseif ($activeTab === 'ready_ship' && in_array($locationFilter, ['warehouse', 'hollywood', 'pico'], true)) {
                if (self::packSpot($o) !== $locationFilter) return false;
            } elseif ($activeTab === 'ready_ship' && $locationFilter === 'hw') {
                // All picked: split by the store that ships it
                if ((self::shipStore($o) === 'pico' ? 'pico' : 'hw') !== $locationFilter) return false;
            } elseif (in_array($locationFilter, ['hollywood', 'pico', 'warehouse', 'hw'], true)) {
                // Any item to pull at that spot (Hollywood store, Pico, or the
                // warehouse), shipping or pickup. Sarah, 2026-10-16.
                $hit = false;
                // Ready to Ship: everything is picked, so match any item there
                $offQueue = $activeTab === 'ready_ship' ? [] : self::offQueueNames($o, in_array($activeTab, ['cant_find', 'recheck_hw'], true));
                foreach (($o['items'] ?? []) as $it) {
                    if ($hit) break;
                    if (!empty($it['is_gift_card']) || !empty($it['cancelled'])) continue;
                    if (isset($offQueue[strtolower(trim((string) ($it['product_id']['name'] ?? ($it['product_name'] ?? ''))))])) continue;
                    $hit = self::placeIsStore(self::pullParts($it, $filterLocations[(int) ($it['product_id']['posProductId'] ?? 0)] ?? null)['place'], $locationFilter);
                }
                if (!$hit) return false;
            }
            if ($search !== '' && !self::searchMatches($o, $search)) return false;
            $createdAt = strtotime($o['createdAt'] ?? '') ?: 0;
            if ($dateFrom !== '' && $createdAt < strtotime($dateFrom)) return false;
            if ($dateTo !== '' && $createdAt > strtotime($dateTo . ' 23:59:59')) return false;
            return true;
        }));

        foreach ($orders as &$nto) if (isset($noTabIds[$nto['_id'] ?? ''])) $nto['_noTab'] = true;
        unset($nto);
        // Search never hides an order in another tab: list the tabs it's in (Sarah, 2026-10-21)
        $searchElsewhere = [];
        if (false) {
            foreach ($allOrders as $so) {
                if (!self::searchMatches($so, $search)) continue;
                if ($paymentStatusFilter !== 'all' && ($so['payment_status'] ?? '') !== $paymentStatusFilter) continue;
                foreach (array_merge(array_keys(self::TABS), ['archived']) as $t) {
                    if ($t === $activeTab || !self::matchesTab($so, $t) || !self::showsOnNeedToPull($so, $t)) continue;
                    $searchElsewhere[$t] = ($searchElsewhere[$t] ?? 0) + 1;
                }
            }
        }

        // Default: newest orders at the top (Sarah, 2026-12-16; was oldest first)
        if (in_array($activeTab, ['to_ship', 'ready_ship'], true) && (string) $request->query('sort', '') === '') {
            usort($orders, fn($a, $b) => (strtotime($b['createdAt'] ?? '') ?: 0) <=> (strtotime($a['createdAt'] ?? '') ?: 0));
        }
        // Decision list: longest waiting at the top (bug #14)
        if ($activeTab === 'cant_find') {
            usort($orders, fn($a, $b) => (strtotime($a['createdAt'] ?? '') ?: 0) <=> (strtotime($b['createdAt'] ?? '') ?: 0));
        }
        if ($activeTab === 'pickup') {
            usort($orders, fn($a, $b) => strtotime($a['createdAt'] ?? '') <=> strtotime($b['createdAt'] ?? ''));
        }

        // Discogs orders waiting to ship sit on the To Ship tab too, so Nick
        // marks everything shipped in one place (Sarah, 2026-10-12).
        $discogsToShip = [];
        $discogsError = null;
        $discogsWaiting = null;
        $discogsWaitingError = null;
        // Discogs orders work like website orders (Sarah, 2026-10-21: Nick found
        // them overwhelming): Need to Pull lists only what's left to pull, fully
        // pulled ones move to Pack and ship, and both count in the steps.
        if ($onlySource !== 'website' && !$bridgeError) {
            $d = $this->cachedListGet('/erp/discogs/to-ship', 20);
            if (($d['success'] ?? false) === true) {
                $allDiscogs = $d['data'] ?? [];
                $dgErp = self::erpLocations(array_map(fn($x) => ['items' => array_map(fn($it) => ['product_id' => ['posProductId' => $it['erp_product_id'] ?? null]], $x['items'] ?? [])], $allDiscogs));
                foreach ($allDiscogs as &$dg) {
                    $st = [];
                    foreach (($dg['pick']['lines'] ?? []) as $pl) $st[strtolower(trim((string) ($pl['name'] ?? '')))] = $pl['status'] ?? 'Not Picked';
                    $left = [];
                    $spots = [];
                    foreach (($dg['items'] ?? []) as $it) {
                        $k = strtolower(trim((string) ($it['name'] ?? '')));
                        $pid = (int) ($it['erp_product_id'] ?? 0);
                        $spot = self::pullStore(self::pullParts(['discogs_code' => $it['location'] ?? null, 'location' => ['zone' => (string) ($it['zone'] ?? '')], 'product_id' => ['posProductId' => $pid]], $pid ? ($dgErp[$pid] ?? null) : null)['place']);
                        if ($spot !== '') $spots[$spot] = true;
                        if (!in_array($st[$k] ?? 'Not Picked', ['Picked', 'Packed', 'Shipped', 'Dropshipped'], true)) $left[$k] = $spot;
                        elseif ($spot !== '') $tabCounts['pulled_' . $spot] = ($tabCounts['pulled_' . $spot] ?? 0) + 1;
                    }
                    $dg['_left'] = $left;
                    $dg['_ready'] = !empty($dg['items']) && !$left;
                    $dg['_pack'] = isset($spots['pico']) && count($spots) === 1 ? 'pico' : ((isset($spots['warehouse']) && count($spots) === 1) ? 'warehouse' : 'hollywood');
                    if (!$dg['_ready'] && count($left) === 1 && count($dg['items'] ?? []) > 1) $tabCounts['almost_done'] = ($tabCounts['almost_done'] ?? 0) + 1;
                    if ($dg['_ready']) {
                        $tabCounts['ready_ship'] = ($tabCounts['ready_ship'] ?? 0) + 1;
                        $tabCounts['ready_ship_' . $dg['_pack']] = ($tabCounts['ready_ship_' . $dg['_pack']] ?? 0) + 1;
                    } else {
                        foreach ($left as $k => $spot) {
                            // Can't find lines wait on the buyer, not a pull
                            if (($st[$k] ?? '') === "Can't Find" || $spot === '') continue;
                            $tabCounts['to_ship_' . $spot] = ($tabCounts['to_ship_' . $spot] ?? 0) + 1;
                        }
                    }
                }
                unset($dg);
                if (in_array($activeTab, ['to_ship', 'ready_ship'], true)) {
                    $wantReady = $activeTab === 'ready_ship';
                    $discogsToShip = array_values(array_filter($allDiscogs, fn($x) => $x['_ready'] === $wantReady));
                    if ($request->query('almost') === '1') $discogsToShip = array_values(array_filter($discogsToShip, fn($x) => count($x['_left'] ?? []) === 1 && count($x['items'] ?? []) > 1));
                }
                if ($overdueOnly) {
                    $discogsToShip = array_values(array_filter($discogsToShip, function ($o) use ($overdueCutoff) {
                        return (strtotime($o['order_date'] ?? '') ?: PHP_INT_MAX) <= $overdueCutoff;
                    }));
                }
                // Slack links filter to one order with ?q=<discogs id>.
                if ($search !== '') {
                    $needle = strtolower($search);
                    $discogsToShip = array_values(array_filter($discogsToShip, function ($o) use ($needle) {
                        return strpos(strtolower(($o['id'] ?? '') . ' ' . ($o['buyer'] ?? '')), $needle) !== false;
                    }));
                }
            } elseif (in_array($activeTab, ['to_ship', 'ready_ship'], true)) {
                $discogsError = 'Could not load Discogs orders: ' . ($d['message'] ?? 'unknown error');
            }
        }
        // Old Discogs orders (past 30 days, still Payment Received): count for
        // the decision step, list on their own tab, never on Nick's list
        if ($onlySource !== 'website' && !$bridgeError) {
            $od = $this->cachedListGet('/erp/discogs/to-ship?old=1', 20);
            $oldDiscogs = ($od['success'] ?? false) ? ($od['data'] ?? []) : [];
            $tabCounts['discogs_old'] = count($oldDiscogs);
            if ($activeTab === 'discogs_old') {
                foreach ($oldDiscogs as &$odg) { $odg['_ready'] = false; $odg['_left'] = []; $odg['_pack'] = 'hollywood'; }
                unset($odg);
                $discogsToShip = $oldDiscogs;
            }
        }
        // Waiting on the buyer lives with the manager decision, not on Nick's list (Sarah, 2026-10-21)
        if ($onlySource !== 'website' && !$bridgeError) {
            // Paid Discogs orders we told the buyer we can't find, still
            // waiting on their answer (Sarah, 2026-10-14): not to ship, but
            // listed so they get a refund or substitute.
            $w = $this->cachedListGet('/erp/discogs/waiting-on-buyer', 30);
            if (($w['success'] ?? false) === true) {
                $discogsWaiting = $w['data'] ?? [];
                usort($discogsWaiting, fn($a, $b) => ($b['days_waiting'] ?? 0) <=> ($a['days_waiting'] ?? 0));
                $tabCounts['discogs_old'] = ($tabCounts['discogs_old'] ?? 0) + count($discogsWaiting);
                if ($activeTab !== 'discogs_old') $discogsWaiting = null;
            } else {
                if ($activeTab === 'discogs_old') $discogsWaitingError = 'Could not load Discogs orders waiting on the buyer: ' . ($w['message'] ?? 'unknown error');
            }
        }

        // Column sorting from the header links (?sort=listed&dir=asc), kept in
        // the URL. All rows are on one page, so sort here (Sarah, 2026-10-13).
        $sortKey = (string) $request->query('sort', '');
        $sortDir = $request->query('dir') === 'desc' ? 'desc' : 'asc';
        $erpLocations = self::erpLocations($orders);
        // Discogs rows show the same Location column (Sarah, 2026-10-21)
        $erpLocations += self::erpLocations(array_map(fn($d) => ['items' => array_map(fn($it) => ['product_id' => ['posProductId' => $it['erp_product_id'] ?? null]], $d['items'] ?? [])], $discogsToShip));
        // Store filter applies to Discogs orders too: only orders with an
        // unpicked item at that spot (Sarah, 2026-10-21: "Pico shows 0, why is it showing things")
        if (in_array($locationFilter, ['warehouse', 'hollywood', 'pico', 'hw'], true)) {
            $discogsToShip = array_values(array_filter($discogsToShip, function ($d) use ($locationFilter, $erpLocations, $activeTab) {
                if ($activeTab === 'ready_ship') return $locationFilter === 'hw' ? ($d['_pack'] ?? '') !== 'pico' : ($d['_pack'] ?? '') === $locationFilter;
                $done = [];
                foreach (($d['pick']['lines'] ?? []) as $pl) {
                    if (in_array($pl['status'] ?? '', ['Picked', 'Packed', 'Shipped', "Can't Find", 'Dropshipped'], true)) $done[strtolower(trim((string) ($pl['name'] ?? '')))] = true;
                }
                foreach (($d['items'] ?? []) as $it) {
                    if (isset($done[strtolower(trim((string) ($it['name'] ?? '')))])) continue;
                    $pid = (int) ($it['erp_product_id'] ?? 0);
                    $pp = self::pullParts(['discogs_code' => $it['location'] ?? null, 'location' => ['zone' => (string) ($it['zone'] ?? '')], 'product_id' => ['posProductId' => $pid]], $pid ? ($erpLocations[$pid] ?? null) : null);
                    if (self::placeIsStore($pp['place'], $locationFilter)) return true;
                }
                return false;
            }));
        }
        // Newest Discogs orders first (Sarah, 2026-10-21)
        usort($discogsToShip, fn($a, $b) => strtotime($b['order_date'] ?? '') <=> strtotime($a['order_date'] ?? ''));
        self::$sortGenres = $erpLocations;
        if ($sortKey !== '') {
            $orders = self::sortRows($orders, $sortKey, $sortDir, false);
            $discogsToShip = self::sortRows($discogsToShip, $sortKey, $sortDir, true);
        }

        return view('website-orders.index', [
            'erpLocations' => $erpLocations,
            'searchElsewhere' => $searchElsewhere,
            'searchAll' => $searchAll,
            'linkOrderMissing' => $linkOrder !== '' && !$bridgeError && empty($orders),
            'sortKey' => $sortKey,
            'sortDir' => $sortDir,
            'discogsToShip' => $discogsToShip,
            'discogsError' => $discogsError,
            'discogsWaiting' => $discogsWaiting,
            'discogsWaitingError' => $discogsWaitingError,
            'orders' => $orders,
            'bridgeError' => $bridgeError,
            'bridgeErrorMessage' => $bridgeErrorMessage,
            'staleAt' => $staleAt,
            'reasons' => self::REASONS,
            'statuses' => self::STATUSES,
            'tabs' => self::TABS,
            'tabCounts' => $tabCounts,
            'activeTab' => $activeTab,
            'statusFilter' => $statusFilter,
            'paymentStatusFilter' => $paymentStatusFilter,
            'search' => $search,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'locationFilter' => $locationFilter,
            'pullCounts' => $pullCounts,
            'unknownLocationCount' => $unknownLocationCount,
            'preorderSummary' => $preorderSummary,
            'deskNotes' => self::loadDeskNotes(),
            'summaryFilter' => $overdueOnly || $onlySource !== '' || $shippedSince || $cancelledSince,
            'pickupSlaOverdueHours' => self::PICKUP_SLA_OVERDUE_HOURS,
            'cancelIsAdmin' => self::cancelIsAdmin(),
            'cancelHelpers' => self::cancelHelpers(),
            'canManageOrders' => self::canManageOrders(),
        ]);
    }

    /**
     * Paid, not-yet-picked-up pickup orders, shaped for the Customer Pickups
     * page (Sarah, 2026-08-29 — regular website preorders/orders held for
     * in-store pickup weren't showing up anywhere staff actually look;
     * they only lived here on /website-orders). Same bridge data as
     * index(), just filtered/reshaped instead of duplicated.
     */
    public function pickupOrdersRows(): array
    {
        // Only ever wants completed-payment orders (see filter below) — pass
        // that to the bridge itself so the 300-order window isn't crowded
        // out by pending/failed-payment orders (same fix as index()).
        $resp = $this->websiteApi('GET', '/erp/orders/console?limit=300&payment_status=completed');
        if ($resp === null || ($resp['success'] ?? true) === false) {
            return [];
        }
        $allOrders = $resp['data'] ?? [];

        $rows = array_values(array_filter($allOrders, function ($o) {
            if (!empty($o['archived'])) return false;
            if (($o['fulfillment_method'] ?? null) !== 'pickup') return false;
            if (($o['payment_status'] ?? '') !== 'completed') return false;
            $status = $o['order_status'] ?? '';
            // Picked-up orders stay on the list for 30 days (shown green)
            // so staff still have the customer's name and items after
            // handing it over (Sarah, 2026-10-07).
            if ($status === 'picked_up') {
                $ts = strtotime($o['updatedAt'] ?? $o['createdAt'] ?? '');
                return $ts && $ts > strtotime('-30 days');
            }
            return in_array($status, ['processing', 'ready_for_pickup'], true);
        }));

        // Oldest first, picked-up orders at the bottom.
        usort($rows, fn($a, $b) => [($a['order_status'] ?? '') === 'picked_up', strtotime($a['createdAt'] ?? '')]
            <=> [($b['order_status'] ?? '') === 'picked_up', strtotime($b['createdAt'] ?? '')]);

        $erpLocations = self::erpLocations($rows);

        return array_map(function ($o) use ($erpLocations) {
            $shipDates = [];
            $items = array_map(function ($item) use (&$shipDates, $erpLocations) {
                $name = $item['product_name'] ?? (($item['is_gift_card'] ?? false) ? 'Gift Card' : 'Item');
                $qty = (int) ($item['quantity'] ?? 1);
                $product = $item['product_id'] ?? [];
                $isPreorder = !empty($product['isPreorder']);
                if ($isPreorder && !empty($product['preorderShipDate'])) {
                    $shipDates[] = $product['preorderShipDate'];
                }
                // Always show the quantity and the format (the CD and the
                // standard LP of a release often share one product name, so
                // staff couldn't tell what to pull). Sarah, 2026-10-06.
                $format = trim((string) ($product['subCategory'] ?? ''));
                $format = ['vinyl records' => 'Vinyl', 'cds' => 'CD', 'cassettes' => 'Cassette'][strtolower($format)] ?? $format;
                if ($format !== '' && stripos($name, $format) === false) {
                    $name .= " ({$format})";
                }
                return [
                    'label'      => "{$qty} x {$name}",
                    'qty'        => $qty,
                    'isPreorder' => $isPreorder,
                    'spot'       => ($item['is_gift_card'] ?? false) ? '' : self::pullSpot($item, $erpLocations[(int) ($product['posProductId'] ?? 0)] ?? null),
                ];
            }, $o['items'] ?? []);

            // Order-level preorder flag: true if ANY item is still a
            // preorder — that's what determines whether Nick can pull it
            // off the shelf right now or has to wait for the street date.
            $isPreorder = !empty(array_filter($items, fn($i) => $i['isPreorder']));
            sort($shipDates);
            $shipDate = $shipDates[0] ?? null;

            return [
                'id'          => $o['_id'] ?? '',
                'customer'    => $o['display_name'] ?? (($o['shippingAddress'][0]['name'] ?? null) ?: ($o['user_id']['name'] ?? 'Guest')),
                'email'       => $o['user_id']['email'] ?? '',
                'phone'       => $o['contactNumber'] ?? '',
                'items'       => array_map(fn($i) => $i['label'], $items),
                'spots'       => array_map(fn($i) => $i['spot'], $items),
                'unitCount'   => array_sum(array_map(fn($i) => $i['qty'], $items)),
                'total'       => (float) ($o['total_amount'] ?? 0),
                'location'    => $o['pickup_location'] ?? '',
                'placed'      => $o['createdAt'] ?? null,
                'status'      => $o['order_status'] ?? 'processing',
                'isPreorder'  => $isPreorder,
                'shipDate'    => $shipDate,
                // Paid column on /customer-pickups: every row here is a
                // completed payment, but cashiers want to see it (and how
                // it was paid) at a glance on event night.
                'paid'        => (($o['payment_status'] ?? '') === 'completed'),
                'paymentMethod' => (string) ($o['paymentMethod'] ?? ''),
                'storeCredit' => (float) ($o['used_store_credit'] ?? 0),
                'remindedAt'  => $o['pickup_reminded_at'] ?? null,
                'remindedVia' => $o['pickup_reminded_via'] ?? null,
            ];
        }, $rows);
    }

    /**
     * Mark a Discogs order shipped (status on Discogs + tracking number sent
     * to the buyer). The website only records it once Discogs accepts it.
     */
    /** Signature for a texted order link, so the preview URL can't be guessed. */
    public static function shareSig(string $id): string
    {
        return substr(hash_hmac('sha256', 'order-share:' . $id, (string) config('app.key')), 0, 16);
    }

    public static function shareUrl(string $id, $orderNumber = null): string
    {
        // Short link by order number when the order has one (Sarah, 2026-10-22)
        if (is_numeric($orderNumber) && (int) $orderNumber > 0) {
            $n = (int) $orderNumber;
            return url('/o/' . $n . '-' . substr(hash_hmac('sha256', 'order-share-num:' . $n, (string) config('app.key')), 0, 6));
        }
        return url('/o/' . $id . '/' . self::shareSig($id));
    }

    public function sharePreviewShort(string $code)
    {
        [$n, $sig] = explode('-', $code, 2);
        if (!hash_equals(substr(hash_hmac('sha256', 'order-share-num:' . (int) $n, (string) config('app.key')), 0, 6), $sig)) abort(404);
        $id = \Cache::remember('order-share-num:' . (int) $n, 86400, function () use ($n) {
            $r = $this->websiteApi('GET', '/erp/orders/console?q=' . (int) $n);
            foreach (($r['data'] ?? []) as $x) if ((string) ($x['orderNumber'] ?? '') === (string) (int) $n) return (string) $x['_id'];
            return null;
        });
        if (!$id) abort(404);
        return $this->sharePreview($id, self::shareSig($id));
    }

    /**
     * Texted order links show a preview (Sarah, 2026-10-22): no login, so the
     * phone can read the order number, items and first photo; opening it goes
     * on to the order on the Orders page (login as usual).
     */
    public function sharePreview(string $id, string $sig)
    {
        if (!preg_match('/^[a-f0-9]{24}$/i', $id) || !hash_equals(self::shareSig($id), $sig)) abort(404);
        $o = \Cache::remember('order-share:' . $id, 600, function () use ($id) {
            $one = $this->websiteApi('GET', '/erp/orders/console?order=' . $id);
            $hit = ($one['success'] ?? false) ? array_values(array_filter($one['data'] ?? [], fn($x) => ($x['_id'] ?? '') === $id)) : [];
            return $hit[0] ?? null;
        });
        $locs = $o ? self::erpLocations([$o]) : [];
        $items = collect($o['items'] ?? [])->map(fn($it) => [
            'price' => '$' . number_format((float) ($it['price'] ?? 0), 2),
            'where' => empty($it['product_id']) ? '' : self::pullSpot($it, $locs[(int) ($it['product_id']['posProductId'] ?? 0)] ?? null),
            'name' => $it['product_id']['name'] ?? ($it['product_name'] ?? 'Item'),
            'artist' => $it['product_id']['artist'] ?? null,
            'qty' => (int) ($it['quantity'] ?? 1),
            'img' => ($it['product_id']['image'] ?? null) ?: ($it['product_image'] ?? null),
        ])->values();
        $who = $o ? ($o['display_name'] ?? (($o['shippingAddress'][0]['name'] ?? null) ?: ($o['user_id']['name'] ?? 'Guest'))) : null;
        $count = $items->sum('qty');
        // Slack's link card can drop the description, so the title carries the
        // essentials: items, total and where the order is (Sarah, 2026-10-22).
        $title = $o ? 'Order #' . ($o['orderNumber'] ?? '') . ' - ' . $who . ' - ' . $count . ' item' . ($count === 1 ? '' : 's') . ', $' . number_format((float) ($o['total_amount'] ?? 0), 2) . ' - ' . self::tabFor($o)[1] : 'Website order';
        $desc = $o ? $count . ' item' . ($count === 1 ? '' : 's') . ': ' . $items->map(fn($i) => ($i['artist'] ? $i['artist'] . ' - ' : '') . $i['name'] . ' ' . $i['price'] . ($i['where'] !== '' ? ' (' . $i['where'] . ')' : ''))->implode('; ') : '';
        if (strlen($desc) > 400) $desc = substr($desc, 0, 397) . '...';
        $img = $items->pluck('img')->filter(fn($u) => is_string($u) && preg_match('#^https?://#', $u))->first();
        return response()->view('website-orders.share', [
            'title' => $title, 'desc' => $desc, 'img' => $img, 'items' => $items,
            'go' => url('/website-orders') . '?order=' . $id,
        ]);
    }

    public function shipDiscogs(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        // All Orders page has its own tracking box: send them back there (Sarah, 2026-12-08)
        $back = $request->input('back') === 'all' ? redirect()->back() : redirect()->route('website-orders.index', ['tab' => 'to_ship']);
        if (!preg_match('/^[0-9]+-[0-9]+$/', $id)) {
            return $back->with('error', 'That is not a Discogs order id.');
        }
        $tracking = trim((string) $request->input('tracking_number'));
        if ($tracking === '') {
            return $back->with('error', 'Enter a tracking number for Discogs order ' . $id . '.');
        }
        // Junk like "1" sent buyers "your order is on its way" for orders
        // that never shipped (11/16/2026): only real carrier numbers.
        $clean = preg_replace('/\s+/', '', $tracking);
        if (!preg_match('/^[A-Za-z0-9]{10,40}$/', $clean) || preg_match_all('/\d/', $clean) < 8) {
            return $back->with('error', '"' . $tracking . '" is not a tracking number for Discogs order ' . $id . '. Scan or paste the real one from the label. Nothing was sent to the buyer.');
        }
        $resp = $this->websiteApi('POST', "/erp/discogs/orders/{$id}/ship", [
            'trackingNumber' => $tracking,
            'changedBy' => trim(auth()->user()->first_name . ' ' . auth()->user()->last_name) ?: auth()->user()->username,
        ], 30);
        if (!empty($resp['timedOut'])) {
            return $back->with('error', 'Discogs took too long to answer for order ' . $id . '. Reload in a minute to check; pressing it again will not mark it twice.');
        }
        if (($resp['success'] ?? false) !== true) {
            return $back->with('error', 'Discogs order ' . $id . ' was not marked shipped: ' . ($resp['message'] ?? 'unknown error'));
        }
        return $back->with('status', 'Discogs order ' . $id . ' marked shipped. The buyer got the tracking number on Discogs.');
    }

    public function updateStatus(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        $status = (string) $request->input('status');
        $tracking = trim((string) $request->input('tracking_number'));
        // "Waiting on Stock" is ERP-only: flag it here and never call the
        // website, so the customer isn't notified. Any other status clears it.
        $business_id = (int) $request->session()->get('user.business_id');
        if ($status === 'waiting_stock') {
            \App\Services\WaitingStockOrders::set($business_id, $id, true);
            return redirect()->back()->with('status', 'Marked waiting on stock. Customer was not notified.');
        }
        if (!array_key_exists($status, self::STATUSES)) {
            return redirect()->back()->with('error', 'Pick a valid order status.');
        }
        // Pickup / Ready for Pickup orders have nothing to track (Sarah, 2026-11-28).
        $isPickup = $request->input('is_pickup') === '1';
        if ($status === 'shipped' && $tracking === '' && !$isPickup) {
            return redirect()->back()->with('error', 'Enter a tracking number for shipped orders.');
        }
        if ($status === 'cancelled') {
            return redirect()->back()->with('error', 'Use the Cancel order button so the customer gets the reason and their refund.');
        }

        $resp = $this->websiteApi('POST', "/erp/orders/{$id}/status", [
            'status' => $status,
            'trackingNumber' => $tracking !== '' ? $tracking : null,
            // input('notify_customer', true) would always fall back to the
            // true default, since an unchecked checkbox sends no field at
            // all — has() is what actually tells checked from unchecked.
            'notifyCustomer' => $request->has('notify_customer'),
            'changedBy' => trim(auth()->user()->first_name . ' ' . auth()->user()->last_name) ?: auth()->user()->username,
        ]);

        if ($resp === null || ($resp['success'] ?? false) !== true) {
            return redirect()->back()->with('error', ($resp['message'] ?? null) ?: 'Could not reach the website to update the order.');
        }
        \App\Services\WaitingStockOrders::set($business_id, $id, false);

        return redirect()->back()->with('status', 'Order status updated.');
    }

    /**
     * Mark a shipping order's lines picked / can't find / not picked, on the
     * same warehouse pick list the website's /admin/warehouse page uses, so
     * Nick's earlier picks there show here too (Sarah, 2026-10-15). $itemId
     * "all" marks every line. Answers JSON when asked (the page's buttons),
     * else redirects back.
     */
    public function pick(Request $request, string $orderId, string $itemId)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        $status = (string) $request->input('status');
        $ok = preg_match('/^[a-f0-9]{24}$/i', $orderId) && ($itemId === 'all' || preg_match('/^[a-f0-9]{24}$/i', $itemId))
            && in_array($status, ['Picked', 'Not Picked', "Can't Find", 'Pending Arrival', 'Dropshipped'], true);
        $resp = !$ok ? ['success' => false, 'message' => 'That pick could not be saved.']
            : $this->websiteApi('POST', $itemId === 'all' ? "/erp/picks/{$orderId}/all" : "/erp/picks/{$orderId}/items/{$itemId}", [
                'status' => $status,
                'notes' => $request->has('notes') ? (string) $request->input('notes') : null,
                'changedBy' => trim(auth()->user()->first_name . ' ' . auth()->user()->last_name) ?: auth()->user()->username,
            ]);
        $saved = $resp !== null && ($resp['success'] ?? false) === true;
        $message = $saved ? 'Saved.' : (($resp['message'] ?? null) ?: 'Could not reach the website to save the pick.');
        // Found it (or Undo) after "Not here": put the stock back (Sarah, 2026-12-03)
        if ($saved && $itemId !== 'all' && $status !== "Can't Find") {
            try { self::restoreNotHere($orderId, $itemId); } catch (\Throwable $e) { \Log::warning('Not here restore failed: ' . $e->getMessage()); }
        }
        if ($request->expectsJson()) {
            return response()->json(['success' => $saved, 'message' => $message], $saved ? 200 : 422);
        }
        return redirect()->back()->with($saved ? 'status' : 'error', $saved ? 'Pick saved.' : $message);
    }

    /** Re-send the ready-for-pickup email + text to a customer who hasn't come in (Sarah, 2026-10-08). */
    public function remind(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        $resp = $this->websiteApi('POST', "/erp/orders/{$id}/remind", []);
        if ($resp === null || ($resp['success'] ?? false) !== true) {
            return redirect()->back()->with('error', ($resp['message'] ?? null) ?: 'Could not reach the website to send the reminder.');
        }
        return redirect()->back()->with('status', $resp['message'] ?? 'Reminder sent.');
    }

    public function archive(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        $archived = filter_var($request->input('archived'), FILTER_VALIDATE_BOOLEAN);

        $resp = $this->websiteApi('POST', "/erp/orders/{$id}/archive", [
            'archived' => $archived,
            'changedBy' => trim(auth()->user()->first_name . ' ' . auth()->user()->last_name) ?: auth()->user()->username,
        ]);

        if ($resp === null || ($resp['success'] ?? false) !== true) {
            return redirect()->back()->with('error', ($resp['message'] ?? null) ?: 'Could not reach the website to update the order.');
        }

        return redirect()->back()->with('status', $archived ? 'Order archived.' : 'Order restored.');
    }

    /** Bin map vs. store: open order lines to fix + misfiled records (Sarah, 2026-10-16). */
    public function binCheck(Request $request)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        $o = $this->websiteApi('GET', '/erp/bin-store/orders', null, 60);
        $p = $this->websiteApi('GET', '/erp/bin-store/products', null, 90);
        // Bins that aren't on the bin map, website and ERP (Sarah, 2026-10-21)
        $u = $this->websiteApi('GET', '/erp/bin-store/unknown-bins', null, 120);
        $erpUnknown = ($u['success'] ?? false) ? $this->erpUnknownBins($u['codes'] ?? []) : [];
        return view('website-orders.bin-check', [
            'unknown' => ($u['success'] ?? false) ? ($u['data'] ?? []) : [],
            'unknownFix' => $u['fix'] ?? null,
            'unknownError' => ($u['success'] ?? false) ? null : (($u['message'] ?? null) ?: 'Could not reach the website.'),
            'erpUnknown' => $erpUnknown,
            'orderFixes' => ($o['success'] ?? false) ? ($o['data'] ?? []) : [],
            'orderError' => ($o['success'] ?? false) ? null : (($o['message'] ?? null) ?: 'Could not reach the website.'),
            'products' => ($p['success'] ?? false) ? ($p['data'] ?? []) : [],
            'productError' => ($p['success'] ?? false) ? null : (($p['message'] ?? null) ?: 'Could not reach the website.'),
            'canUndo' => \App\Http\Controllers\BinMoveController::canUndo(),
            'origins' => (function () { try { return \App\Http\Controllers\BinMoveController::lastMoveOrigins(); } catch (\Throwable $e) { \Log::warning('bin origins: ' . $e->getMessage()); return []; } })(),
        ]);
    }

    /** Same rules as the website: store markers and bin-shaped codes (FL364, pico123) aren't weird. */
    public static function looksLikeBin(string $c): bool
    {
        return (bool) preg_match('/^(fl|gl|pico|hwa|hw a|hw|hollywood a|hollywooda)\s*-?\s*\d+\s*[a-z]?(\.\d+)?$/i', trim($c));
    }

    /** In-stock ERP products whose bin_position / listing_location isn't a real bin. */
    protected function erpUnknownBins(array $codes): array
    {
        if (!$codes) return [];
        $known = array_flip($codes);
        $norm = fn($c) => strtolower(preg_replace('/\s+/', ' ', trim((string) $c)));
        $erpUnknown = [];
        try {
            $rows = \DB::table('products as p')
                ->join('variation_location_details as vld', 'vld.product_id', '=', 'p.id')
                ->where('p.business_id', (int) auth()->user()->business_id)
                ->where('vld.qty_available', '>', 0)
                ->where(function ($w) {
                    $w->where('p.bin_position', '!=', '')->orWhere('p.listing_location', '!=', '');
                })
                ->groupBy('p.id', 'p.name', 'p.artist', 'p.bin_position', 'p.listing_location')
                ->select('p.id', 'p.name', 'p.artist', 'p.bin_position', 'p.listing_location')
                ->get();
            foreach ($rows as $r) {
                foreach (['bin_position' => 'Bin position', 'listing_location' => 'Listing location'] as $col => $label) {
                    $v = trim((string) ($r->$col ?? ''));
                    if ($v === '' || isset($known[$norm($v)]) || preg_match('/^(discogs warehouse|hollywood|pico)$/i', $v) || self::looksLikeBin($v)) continue;
                    $erpUnknown[] = ['id' => (int) $r->id, 'name' => trim(($r->artist ? $r->artist . ' - ' : '') . $r->name), 'bin' => $v, 'field' => $label, 'col' => $col];
                }
            }
            usort($erpUnknown, fn($a, $b) => strnatcasecmp($a['bin'], $b['bin']));
        } catch (\Throwable $e) {
            \Log::warning('bin-check erp unknown bins: ' . $e->getMessage());
        }
        return $erpUnknown;
    }

    /** Replace a weird ERP bin note with the one bin written in it; backup saved first. */
    public function binUnknownErpFix(Request $request)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        $u = $this->websiteApi('GET', '/erp/bin-store/unknown-bins', null, 120);
        if (!($u['success'] ?? false)) {
            return redirect()->route('website-orders.binCheck')->with('error', ($u['message'] ?? null) ?: 'Could not reach the website.');
        }
        $rows = $this->erpUnknownBins($u['codes'] ?? []);
        if (!$rows) return redirect()->route('website-orders.binCheck')->with('status', 'No ERP products have a weird bin.');
        // Same rule as the website fix: a note with exactly one bin in it
        // ("hw a168(2)", "Hollywood A5 (under Metal)") gets that bin. Notes with
        // no bin or several stay for someone to check.
        $changes = [];
        foreach ($rows as $r) {
            preg_match_all('/\b(fl|gl|pico|hwa|hw a|hw|hollywood a)\s*-?\s*\d+\s*[a-z]?\b/i', $r['bin'], $m);
            $found = [];
            foreach ($m[0] as $tok) $found[strtolower(preg_replace('/\s+/', '', $tok))] = trim($tok);
            if (count($found) === 1) $changes[] = ['id' => $r['id'], 'col' => $r['col'], 'old' => $r['bin'], 'new' => array_values($found)[0]];
        }
        if (!$changes) return redirect()->route('website-orders.binCheck')->with('status', 'None of these notes has a single bin in it. Someone needs to find them.');
        $dir = storage_path('admin-snapshots');
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        file_put_contents($dir . '/bin-unknown-erp-' . date('Ymd-His') . '.json', json_encode(['by' => auth()->id(), 'at' => date('c'), 'changes' => $changes], JSON_PRETTY_PRINT));
        foreach ($changes as $c) {
            \DB::table('products')->where('id', $c['id'])->where($c['col'], $c['old'])->update([$c['col'] => $c['new']]);
        }
        $n = count($changes);
        return redirect()->route('website-orders.binCheck')->with('status', "Fixed {$n} ERP bin" . ($n === 1 ? '' : 's') . '. A backup of the old bins is saved.');
    }

    public function binCheckApply(Request $request)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        $resp = $this->websiteApi('POST', '/erp/bin-store/orders/apply', [], 120);
        if ($resp === null || ($resp['success'] ?? false) !== true) {
            return redirect()->route('website-orders.binCheck')->with('error', ($resp['message'] ?? null) ?: 'Could not reach the website to fix the orders.');
        }
        $n = (int) ($resp['changed'] ?? 0);
        return redirect()->route('website-orders.binCheck')->with('status', "Fixed {$n} order line" . ($n === 1 ? '' : 's') . '. The old store is saved on each line.');
    }

    /** Start the website's fix: take each unknown bin from its live Discogs listing (Sarah, 2026-10-21). */
    public function binUnknownFix(Request $request)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        $resp = $this->websiteApi('POST', '/erp/bin-store/unknown-bins/fix', [], 30);
        if ($resp === null || ($resp['success'] ?? false) !== true) {
            return redirect()->route('website-orders.binCheck')->with('error', ($resp['message'] ?? null) ?: 'Could not reach the website.');
        }
        return redirect()->route('website-orders.binCheck')->with('status', 'Started. It checks each record on Discogs about every 2 seconds, so reload this page to see progress.');
    }

    /** Move one shipping line to the store that really has it (Sarah, 2026-10-14). */
    /** Product search for the Substitute box: name, artist or SKU, with price and stock per store (Sarah, 2026-10-21). */
    public function substituteSearch(Request $request)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) abort(403, 'Unauthorized action.');
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) return response()->json(['success' => true, 'data' => []]);
        $bid = (int) auth()->user()->business_id;
        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $q) . '%';
        $rows = \DB::table('products as p')
            ->join('variations as v', 'v.product_id', '=', 'p.id')
            ->where('p.business_id', $bid)
            ->whereNull('v.deleted_at')
            ->where(function ($w) use ($like, $q) {
                $w->where('p.name', 'like', $like)->orWhere('p.artist', 'like', $like)->orWhere('p.sku', $q);
            })
            ->select('p.id', 'p.name', 'p.artist', 'p.sku', 'v.id as variation_id', 'v.sell_price_inc_tax as price')
            ->orderBy('v.id')
            ->limit(60)
            ->get()
            ->unique('id')
            ->values();
        $ids = $rows->pluck('id')->all();
        $stock = [];
        if ($ids) {
            foreach (\DB::table('variation_location_details as vld')->join('business_locations as bl', 'bl.id', '=', 'vld.location_id')
                ->whereIn('vld.product_id', $ids)->where('vld.qty_available', '>', 0)
                ->select('vld.product_id', 'bl.name', 'vld.qty_available')->get() as $r) {
                $stock[$r->product_id][] = trim($r->name) . ' ' . (float) $r->qty_available;
            }
        }
        $out = $rows->map(fn($r) => [
            'id' => (int) $r->id, 'name' => $r->name, 'artist' => $r->artist, 'sku' => $r->sku,
            'price' => $r->price !== null ? round((float) $r->price, 2) : null,
            'stock' => $stock[$r->id] ?? [],
        ])->sortByDesc(fn($r) => count($r['stock']) > 0)->values()->take(15);
        return response()->json(['success' => true, 'data' => $out]);
    }

    /**
     * Substitute (Sarah, 2026-10-21): after talking to the customer, swap an
     * item nobody could find for another record. The website order line points
     * at the new record and it goes back on the pick list; the ERP sale line is
     * switched to the new record and its stock comes off (the missing one stays off).
     */
    public function substitute(Request $request, string $id, string $itemId)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) abort(403, 'Unauthorized action.');
        if (!preg_match('/^[a-f0-9]{24}$/i', $id) || !preg_match('/^[a-f0-9]{24}$/i', $itemId)) return response()->json(['success' => false, 'message' => 'Bad order or item.'], 422);
        $newPid = (int) $request->input('product_id');
        $note = trim((string) $request->input('note', ''));
        if (!$newPid) return response()->json(['success' => false, 'message' => 'Pick the substitute record.'], 422);
        if ($note === '') return response()->json(['success' => false, 'message' => 'Say how the customer agreed (text, email, call).'], 422);
        $by = trim(auth()->user()->first_name . ' ' . auth()->user()->last_name) ?: auth()->user()->username;
        $newPrice = $request->filled('price') ? round((float) $request->input('price'), 2) : null;
        if ($newPrice !== null && $newPrice < 0) return response()->json(['success' => false, 'message' => 'Enter a valid price.'], 422);
        $resp = $this->websiteApi('POST', "/erp/orders/{$id}/items/{$itemId}/substitute", ['posProductId' => $newPid, 'note' => $note, 'changedBy' => $by, 'price' => $newPrice], 20);
        if (($resp['success'] ?? false) !== true) {
            return response()->json(['success' => false, 'message' => ($resp['message'] ?? null) ?: 'Could not reach the website. Nothing was changed.']);
        }
        // ERP sale line: same sale, now the substitute record
        $erpNote = '';
        try {
            $oldPid = (int) ($resp['oldPosProductId'] ?? 0);
            $qty = (float) ($resp['quantity'] ?? 1);
            // A web order can be one ERP sale or one sale per item (Apurva
            // #100221), so find the sale that holds the old record.
            $line = $oldPid ? \DB::table('transaction_sell_lines as tsl')
                ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
                ->where('t.type', 'sell')
                ->where(function ($w) use ($id) {
                    $w->where('t.additional_notes', 'Website order ' . $id)->orWhere('t.additional_notes', 'like', 'Website order ' . $id . '%');
                })
                ->where('tsl.product_id', $oldPid)
                ->orderByDesc('t.id')
                ->select('tsl.*')
                ->first() : null;
            $tx = $line ? \DB::table('transactions')->where('id', $line->transaction_id)->first() : null;
            $var = \DB::table('variations')->where('product_id', $newPid)->whereNull('deleted_at')->orderBy('id')->first();
            if ($line && $var) {
                // Take the substitute off where it's actually stocked. When the
                // order was booked one sale per item, move that sale to that
                // store too (Apurva #100221: Pico's Pink Floyd line became
                // Hollywood's Sgt. Pepper's, Sarah 2026-10-21).
                $locId = $tx->location_id;
                $hereQty = (float) \DB::table('variation_location_details')->where('variation_id', $var->id)->where('location_id', $locId)->value('qty_available');
                if ($hereQty < $qty) {
                    $other = \DB::table('variation_location_details')->where('variation_id', $var->id)->where('qty_available', '>=', $qty)->orderByDesc('qty_available')->value('location_id');
                    $onlyLine = \DB::table('transaction_sell_lines')->where('transaction_id', $tx->id)->count() === 1;
                    if ($other && $onlyLine) $locId = $other;
                }
                \DB::transaction(function () use ($line, $var, $newPid, $tx, $qty, $locId) {
                    \DB::table('transaction_sell_lines')->where('id', $line->id)->update(['product_id' => $newPid, 'variation_id' => $var->id, 'updated_at' => now()]);
                    if ((int) $locId !== (int) $tx->location_id) \DB::table('transactions')->where('id', $tx->id)->update(['location_id' => $locId, 'updated_at' => now()]);
                    \DB::table('variation_location_details')->where('variation_id', $var->id)->where('location_id', $locId)->decrement('qty_available', $qty);
                });
                if ($newPrice !== null) self::setErpLinePrice((int) $line->id, $newPrice);
                $erpNote = ' The ERP sale now shows the new record and its stock came off.';
            } else {
                $erpNote = ' The ERP sale for this order wasn\'t found, so take the new record off stock by hand.';
            }
        } catch (\Throwable $e) {
            \Log::warning('substitute ERP line update failed: ' . $e->getMessage());
            $erpNote = ' The ERP sale couldn\'t be updated, so take the new record off stock by hand.';
        }
        return response()->json(['success' => true, 'message' => 'Substituted. The new record is back on Need to Pull.' . $erpNote]);
    }

    /**
     * Re-price one line of a website order, e.g. a substitute that costs more
     * or less than what it replaced (Sarah, 2026-10-21). The website line and
     * its ERP sale line change; the order total doesn't (extra money goes
     * through Add extra payment).
     */
    public function itemPrice(Request $request, string $id, string $itemId)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) abort(403, 'Unauthorized action.');
        if (!preg_match('/^[a-f0-9]{24}$/i', $id) || !preg_match('/^[a-f0-9]{24}$/i', $itemId)) return response()->json(['success' => false, 'message' => 'Bad order or item.'], 422);
        $price = round((float) $request->input('price', -1), 2);
        if ($price < 0) return response()->json(['success' => false, 'message' => 'Enter a valid price.'], 422);
        $by = trim(auth()->user()->first_name . ' ' . auth()->user()->last_name) ?: auth()->user()->username;
        $resp = $this->websiteApi('POST', "/erp/orders/{$id}/items/{$itemId}/price", ['price' => $price, 'changedBy' => $by], 20);
        if (($resp['success'] ?? false) !== true) {
            return response()->json(['success' => false, 'message' => ($resp['message'] ?? null) ?: 'Could not reach the website. Nothing was changed.'], 422);
        }
        $erpNote = ' The ERP sale for this item wasn\'t found, so its price there is unchanged.';
        $pid = (int) ($resp['posProductId'] ?? 0);
        $line = $pid ? \DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->where('t.type', 'sell')
            ->where(function ($w) use ($id) {
                $w->where('t.additional_notes', 'Website order ' . $id)->orWhere('t.additional_notes', 'like', 'Website order ' . $id . '%');
            })
            ->where('tsl.product_id', $pid)
            ->orderByDesc('t.id')
            ->select('tsl.id')
            ->first() : null;
        if ($line) {
            self::setErpLinePrice((int) $line->id, $price);
            $erpNote = ' The ERP sale shows the new price too.';
        }
        return response()->json(['success' => true, 'message' => 'Price saved.' . $erpNote]);
    }

    /**
     * What the order should total for what was actually sent vs what the
     * customer paid (Sarah, 2026-10-21). Sent = lines not cancelled and, once
     * shipped, not Can't Find; substitutes at their new price. Tax uses the
     * rate checkout charged; shipping is what they paid for shipping.
     * Returns null when nothing about the order changed after checkout.
     *
     * @return array{should: float, paid: float, diff: float}|null
     */
    public static function orderMoney(array $o, string $status): ?array
    {
        $extras = 0.0;
        foreach (($o['extra_payments'] ?? []) as $xp) $extras += (float) ($xp['amount'] ?? 0);
        $done = in_array($status, ['shipped', 'delivered', 'email_sent', 'picked_up'], true);
        $pickStatus = [];
        foreach (($o['pick_progress']['lines'] ?? []) as $pl) $pickStatus[strtolower(trim((string) ($pl['name'] ?? '')))] = $pl['status'] ?? '';
        $orig = 0.0; $now = 0.0; $changed = $extras > 0;
        foreach (($o['items'] ?? []) as $it) {
            if (!empty($it['cancelled'])) continue;
            $q = max(1, (int) ($it['quantity'] ?? 1));
            $price = (float) ($it['price'] ?? 0);
            $was = isset($it['substituted_from']['price']) ? (float) $it['substituted_from']['price'] : $price;
            if (!empty($it['substituted_from']['name'])) $changed = true;
            $orig += $was * $q;
            $name = strtolower(trim((string) ($it['product_id']['name'] ?? ($it['product_name'] ?? ''))));
            if ($done && ($pickStatus[$name] ?? '') === "Can't Find") { $changed = true; continue; }
            $now += $price * $q;
        }
        if (!$changed || $orig <= 0) return null;
        $paid = (float) ($o['total_amount'] ?? 0);
        $disc = (float) ($o['total_discount'] ?? 0);
        $checkoutShip = (float) ($o['checkout_shipping'] ?? ($o['shipping_cost'] ?? 0));
        $base = max(0.01, $orig - $disc);
        $rate = max(0, ($paid - $extras - $checkoutShip - $base) / $base);
        $should = round(max(0, $now - $disc) * (1 + $rate) + (float) ($o['shipping_cost'] ?? 0), 2);
        return ['should' => $should, 'paid' => round($paid, 2), 'diff' => round($paid - $should, 2)];
    }

    /** Set an ERP sale line's price; a one-line sale's totals follow it. */
    private static function setErpLinePrice(int $lineId, float $price): void
    {
        $l = \DB::table('transaction_sell_lines')->where('id', $lineId)->first();
        if (!$l) return;
        \DB::transaction(function () use ($l, $price) {
            \DB::table('transaction_sell_lines')->where('id', $l->id)->update([
                'unit_price_before_discount' => $price, 'unit_price' => $price, 'unit_price_inc_tax' => $price + (float) $l->item_tax, 'updated_at' => now(),
            ]);
            if (\DB::table('transaction_sell_lines')->where('transaction_id', $l->transaction_id)->count() === 1) {
                $t = \DB::table('transactions')->where('id', $l->transaction_id)->first();
                $sub = round($price * (float) $l->quantity, 2);
                \DB::table('transactions')->where('id', $t->id)->update([
                    'total_before_tax' => $sub,
                    'final_total' => round($sub + (float) $t->tax_amount + (float) $t->shipping_charges - (float) ($t->discount_amount ?? 0), 2),
                    'updated_at' => now(),
                ]);
            }
        });
    }

    public function itemStore(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        $store = $request->input('store') === 'pico' ? 'pico' : 'hollywood';
        $resp = $this->websiteApi('POST', "/erp/orders/{$id}/item-store", [
            'productId' => (string) $request->input('product_id'),
            'store' => $store,
            'changedBy' => trim(auth()->user()->first_name . ' ' . auth()->user()->last_name) ?: auth()->user()->username,
        ]);

        if ($resp === null || ($resp['success'] ?? false) !== true) {
            return redirect()->back()->with('error', ($resp['message'] ?? null) ?: 'Could not reach the website to update the order.');
        }

        return redirect()->back()->with('status', 'Now pulled from ' . ($store === 'pico' ? 'Pico' : 'Hollywood') . '.');
    }

    /**
     * "Listed 3/14/2025 (7 months)" for an item, so staff know how long it's
     * been on the shelf and how hard to look (Sarah, 2026-10-13).
     */
    /**
     * Where to pull one order line (Sarah, 2026-10-16: "needs to be VERY
     * clear"): place, area, bin. A bin-map code is the real spot; Hollywood
     * zones are areas of the Hollywood warehouse, so pico115 in "Hollywood
     * Main Floor" is Warehouse / HW Main Floor / Bin pico115. Store stock
     * sits in the genre bins: Hollywood Store / Vinyl - Used / R&B, Soul & Funk.
     *
     * @return array{place:string, area:string, genre:string, bin:string}
     */
    /** Bin code (lowercase) -> ['store' => ..., 'zone' => ...] from Warehouse Locations; loaded once per request. */
    public static $binMap = null;

    /** Load the bin map from the website (cached 10 min). */
    protected function loadBinMap(): void
    {
        if (self::$binMap !== null) return;
        self::$binMap = \Cache::remember('website_orders_bin_map', 600, function () {
            $r = $this->websiteApi('GET', '/erp/bin-map', null, 10);
            return ($r['success'] ?? false) ? ($r['data'] ?? []) : [];
        }) ?: [];
    }

    /** Zone for a bin code from the bin map ("Hollywood Basement"), or ''. */
    protected static function binZone(string $code): string
    {
        $m = (self::$binMap ?? [])[strtolower(trim($code))] ?? null;
        if (!$m) return '';
        return trim((string) ($m['zone'] ?? '')) ?: (($m['store'] ?? '') === 'pico' ? 'Pico' : 'Hollywood');
    }

    public static function pullParts(array $item, ?array $erp): array
    {
        $product = $item['product_id'] ?? [];
        $loc = $item['location'] ?? ($product['location'] ?? null);
        $zone = is_array($loc) ? trim((string) ($loc['zone'] ?? '')) : '';
        $code = trim((string) ($item['discogs_code'] ?? ($product['discogsLocation'] ?? '')));
        // Only the bin code known: the bin map says which store and room (Sarah, 2026-10-22)
        if ($zone === '' && $code !== '') $zone = self::binZone($code);
        if ($code === '' && $erp && ($erp['bin'] ?? '') !== '' && self::binZone((string) $erp['bin']) !== '') {
            $code = (string) $erp['bin'];
            $zone = self::binZone($code);
        }
        // A stale Discogs bin can point at the other store (Boston LP 10/16: website
        // said bin pico66 = Hollywood, ERP has it only at Pico, Used Rock). When the
        // ERP stocks it only at the other store, the ERP wins.
        if ($code !== '' && $zone !== '' && $erp) {
            $codeStore = stripos($zone, 'pico') === 0 ? 'pico' : 'hollywood';
            $erpStores = [];
            foreach (array_keys($erp['stores'] ?: $erp['stocked'] ?: []) as $n) {
                if (stripos($n, 'pico') !== false) $erpStores['pico'] = true;
                elseif (stripos($n, 'hollywood') !== false || stripos($n, 'warehouse') !== false) $erpStores['hollywood'] = true;
            }
            if ($erpStores && !isset($erpStores[$codeStore])) $code = '';
        }
        if ($code !== '') {
            $place = $zone === '' ? '' : (stripos($zone, 'pico') === 0 ? 'Pico Store' : 'Warehouse');
            return ['place' => $place, 'area' => preg_replace('/^hollywood\b/i', 'HW', $zone), 'genre' => '', 'bin' => $code];
        }
        if (!$erp) return ['place' => '', 'area' => $zone, 'genre' => '', 'bin' => ''];
        $places = array_map(function ($n) {
            // One name for the warehouse everywhere (bin items say "Warehouse")
            if (stripos($n, 'discogs') !== false) return 'Discogs listing (spot not saved)';
            return stripos($n, 'warehouse') !== false ? 'Warehouse' : str_ireplace(' In Store', ' Store', $n);
        }, array_keys($erp['stores'] ?: $erp['stocked'] ?: []));
        $inStore = (bool) array_filter($places, fn($n) => stripos($n, ' Store') !== false);
        // New used arrivals sit on the Used New Arrivals rack before they're
        // binned: CDs / used vinyl 3 weeks at Pico, 45 days at Hollywood (Sarah, 2026-10-23).
        $places = array_map(fn($n) => self::newArrivalPlace($n, $erp), $places);
        // Store stock: the genre bin on two lines, "Vinyl - Used" then
        // "R&B, Soul & Funk" (ERP category / sub-category).
        // Same for warehouse stock with no bin (sealed stock sits by genre too).
        $genre = ($inStore || ($erp['bin'] ?? '') === '') ? explode(' / ', (string) ($erp['genre'] ?? ''), 2) : [];
        return [
            'place' => implode(' or ', $places),
            'area'  => trim($genre[0] ?? ''),
            'genre' => trim($genre[1] ?? ''),
            'bin'   => (string) ($erp['bin'] ?? ''),
        ];
    }

    /** "Pico Store" -> "Pico Bins or Used New Arrivals" while a CD / used vinyl item is still new there. */
    protected static function newArrivalPlace(string $place, array $erp): string
    {
        $store = stripos($place, 'pico') === 0 ? 'Pico' : (stripos($place, 'hollywood') === 0 ? 'Hollywood' : '');
        if ($store === '' || stripos($place, ' Store') === false) return $place;
        $cat = strtolower(explode(' / ', (string) ($erp['genre'] ?? ''), 2)[0]);
        $isCd = (bool) preg_match('/\bcds?\b/', $cat);
        $isUsedVinyl = strpos($cat, 'vinyl') !== false && strpos($cat, 'used') !== false;
        if (!$isCd && !$isUsedVinyl) return $place;
        $t = !empty($erp['added']) ? strtotime((string) $erp['added']) : false;
        if (!$t) return $place;
        $days = (time() - $t) / 86400;
        return $days < ($store === 'Pico' ? 21 : 45) ? $store . ' Bins or Used New Arrivals' : $place;
    }

    /** Pull spot per item name (lowercase), for the pick checklist. */
    public static function spotsByName(array $order, array $erpLocations): array
    {
        $out = [];
        foreach (($order['items'] ?? []) as $it) {
            if (!empty($it['is_gift_card'])) continue;
            $name = strtolower(trim((string) ($it['product_name'] ?? ($it['product_id']['name'] ?? ''))));
            if ($name === '') continue;
            $out[$name] = self::pullSpot($it, $erpLocations[(int) ($it['product_id']['posProductId'] ?? 0)] ?? null);
        }
        return $out;
    }

    /** Where a pullParts() place pulls from: "hollywood" (the store), "pico", "warehouse", or "". */
    public static function pullStore(string $place): string
    {
        if (stripos($place, 'pico') !== false) return 'pico';
        if (stripos($place, 'warehouse') !== false) return 'warehouse';
        if (stripos($place, 'hollywood') !== false) return 'hollywood';
        return '';
    }

    /** Where a fully picked shipping order gets packed: Pico when Pico ships it, HW Warehouse when every item came from the warehouse, else HW Store. */
    public static function packSpot(array $o): string
    {
        if (self::shipStore($o) === 'pico') return 'pico';
        $spots = self::orderSpots($o);
        return ($spots && !array_diff($spots, ['warehouse'])) ? 'warehouse' : 'hollywood';
    }

    /** One small tag like "SEALED CD" / "USED LP": both from the ERP category when it has them, else the website type (Sarah, 2026-10-21: Eminem CD showed LP). */
    public static function itemTag(?string $erpGenre, ?string $subCategory, ?string $productType): array
    {
        $cond = self::conditionOf($erpGenre, $subCategory);
        $cat = strtolower(explode(' / ', (string) $erpGenre)[0]);
        $media = null;
        foreach (['vinyl' => 'LP', 'cd' => 'CD', 'cassette' => 'Cassette', 'dvd' => 'DVD', 'blu' => 'Blu-ray', 'vhs' => 'VHS', '7"' => '7"', 'laser' => 'LaserDisc'] as $k => $lbl) {
            if ($cat !== '' && preg_match('/\b' . preg_quote($k, '/') . '/', $cat)) { $media = $lbl; break; }
        }
        if (!$media) $media = self::mediaTypeLabel($productType);
        $text = trim(strtoupper(($cond ?? '') . ' ' . ($media ?? '')));
        return [$text, $cond ?: 'plain'];
    }

    /** Just the due date (m/d/y) and whether it's late, for the Due column. */
    public static function dueShort(array $o, ?string $streetDate = null): ?array
    {
        $d = self::dueDate($o, $streetDate);
        if (!$d) return null;
        return [preg_replace('/^Due (\S+).*$/', '$1', $d[0]), $d[1] === 'over'];
    }

    /** Media + sleeve grade of an ERP product. Discogs imports only have them in the description ("Media: ...", "Sleeve: ..."). */
    public static function erpGrades($r): array
    {
        $out = ['media' => trim((string) ($r->condition ?? '')), 'sleeve' => trim((string) ($r->sleeve_condition ?? ''))];
        $desc = (string) ($r->product_description ?? '');
        foreach (['media' => 'Media', 'sleeve' => 'Sleeve'] as $k => $word) {
            if ($out[$k] === '' && preg_match('/(?:^|>)\s*' . $word . ':[ \t]*(\S[^\r\n<]*)/m', $desc, $m)) $out[$k] = trim($m[1]);
        }
        return $out;
    }

    /**
     * "Media VG+ · Sleeve VG" for an order line, so the packer can check the
     * copy against what the buyer saw (2026-12-22). The listing's own grades
     * come first, then the ERP product's. '' when neither has one.
     */
    public static function gradeLine($media, $sleeve, ?array $erp): string
    {
        // The website stores plain "Used" on ungraded POS items; that's not a grade
        if (strcasecmp(trim((string) $media), 'Used') === 0) $media = null;
        $m = ProductController::gradeShort($media) ?: ProductController::gradeShort($erp['media'] ?? null);
        $s = ProductController::gradeShort($sleeve) ?: ProductController::gradeShort($erp['sleeve'] ?? null);
        return implode(' · ', array_filter([$m !== '' ? 'Media ' . $m : '', $s !== '' ? 'Sleeve ' . $s : '']));
    }

    /** 'sealed' / 'used' from the ERP category ("Vinyl - Sealed", "CD - Used"), else the website sub-category; null when unknown. */
    public static function conditionOf(?string $erpGenre, ?string $subCategory): ?string
    {
        foreach ([(string) $erpGenre, (string) $subCategory] as $h) {
            $cat = strtolower(explode(' / ', $h)[0]);
            if (strpos($cat, 'sealed') !== false || preg_match('/\bnew\b/', $cat)) return 'sealed';
            if (strpos($cat, 'used') !== false) return 'used';
        }
        return null;
    }

    /** Spots (warehouse / hollywood / pico) that have a live item of this order; $cfOnly = just the Can't Find lines. */
    public static function orderSpots(array $o, bool $cfOnly = false): array
    {
                $cf = [];
        if ($cfOnly) foreach (($o['pick_progress']['lines'] ?? []) as $pl) if (($pl['status'] ?? '') === "Can't Find") $cf[strtolower(trim((string) ($pl['name'] ?? '')))] = true;
        $spots = [];
        foreach (($o['items'] ?? []) as $it) {
            if (!empty($it['is_gift_card']) || !empty($it['cancelled']) || empty($it['product_id'])) continue;
            if ($cfOnly && !isset($cf[strtolower(trim((string) ($it['product_id']['name'] ?? ($it['product_name'] ?? ''))))])) continue;
            $sp = self::pullStore(self::pullParts($it, self::$erpCache[(int) ($it['product_id']['posProductId'] ?? 0)] ?? null)['place']);
            if ($sp !== '') $spots[$sp] = $sp;
        }
        return array_values($spots);
    }

    /**
     * Item names (lowercase) that are off the pull queue: picked, or marked
     * Can't Find. On the Can't Find tab it's the reverse: everything except
     * the Can't Find lines is hidden.
     */
    public static function offQueueNames(array $o, bool $cantFindTab = false): array
    {
        $out = [];
        foreach (($o['pick_progress']['lines'] ?? []) as $pl) {
            if ($cantFindTab ? ($pl['status'] ?? '') !== "Can't Find" : in_array($pl['status'] ?? '', ['Picked', 'Packed', 'Shipped', "Can't Find", 'Dropshipped'], true)) {
                $out[strtolower(trim((string) ($pl['name'] ?? '')))] = true;
            }
        }
        return $out;
    }

    /** Genre heading for a store pick-route row: the genre bin, else the full ERP genre. */
    public static function routeGenre(array $r): string
    {
        $g = trim((string) ($r['parts']['genre'] ?? ''));
        if ($g === '' && ($r['genre_full'] ?? '') !== '') {
            $bits = explode(' / ', $r['genre_full'], 2);
            $g = trim($bits[1] ?? $bits[0]);
        }
        return $g !== '' ? ucwords($g) : 'No genre saved';
    }

    /** Whether a pullParts() place is at that pull spot (hollywood / pico / warehouse). */
    public static function placeIsStore(string $place, string $store): bool
    {
        // "hw" = Hollywood store + the Hollywood warehouse
        if ($store === 'hw') return in_array(self::pullStore($place), ['hollywood', 'warehouse'], true);
        return self::pullStore($place) === $store;
    }

    /**
     * Every item still to pull: open orders (the Needs Action rules, so no
     * preorders, nothing already ready for pickup), not cancelled, not yet
     * marked picked. Each row has the order, item, name and pull spot.
     */
    public static function pendingPulls(array $orders, array $erpLocations): array
    {
        $out = [];
        foreach ($orders as $o) {
            if (!self::matchesTab($o, 'needs_action')) continue;
            // Only paid orders are real pulls (unpaid checkouts showed up under "All Payment Status")
            if (($o['payment_status'] ?? '') !== 'completed') continue;
            $done = [];
            $lines = []; // pick-list line by item name, for the Picked / Can't find buttons
            foreach (($o['pick_progress']['lines'] ?? []) as $pl) {
                $k = strtolower(trim((string) ($pl['name'] ?? '')));
                $lines[$k] = $pl;
                // Picked, or marked Can't Find: off the queue (Sarah, 2026-10-16)
                if (in_array($pl['status'] ?? '', ['Picked', 'Packed', 'Shipped', "Can't Find", 'Dropshipped'], true)) $done[$k] = true;
            }
            foreach (($o['items'] ?? []) as $it) {
                if (!empty($it['is_gift_card']) || !empty($it['cancelled']) || (empty($it['product_id']) && !empty($it['gift_card_amount']))) continue;
                $name = (string) ($it['product_id']['name'] ?? ($it['product_name'] ?? 'Item'));
                if (isset($done[strtolower(trim($name))])) continue;
                $parts = self::pullParts($it, $erpLocations[(int) ($it['product_id']['posProductId'] ?? 0)] ?? null);
                $pl = $lines[strtolower(trim($name))] ?? null;
                $out[] = [
                    'order' => $o, 'item' => $it, 'name' => $name, 'parts' => $parts, 'store' => self::pullStore($parts['place']),
                    'pick_order' => (string) ($o['pick_progress']['order_id'] ?? ''),
                    'pick_item' => (string) ($pl['item_id'] ?? ''),
                    'pick_status' => (string) ($pl['status'] ?? 'Not Picked'),
                    // Full ERP genre ("Vinyl - Used / Rock") and format for the pick route
                    'genre_full' => (string) (($erpLocations[(int) ($it['product_id']['posProductId'] ?? 0)]['genre'] ?? '') ?: ($it['product_id']['genre'] ?? '')),
                    'format' => trim(implode(' ', array_filter([self::mediaTypeLabel($it['product_id']['productType'] ?? null), (string) ($it['product_id']['format'] ?? '')]))),
                ];
            }
        }
        return $out;
    }

    /**
     * Pick route (Sarah, 2026-10-16): everything still to pull at one spot,
     * in walking order so the picker does one pass: area, then bin (or
     * format, then genre, for store stock), then artist.
     */
    /**
     * All Orders (Sarah, 2026-10-22): every website or Discogs order ever, any
     * status, archived and duplicates included, newest first. No tabs, nothing
     * hidden, nothing to click that changes an order: the source of truth.
     */
    public function allOrders(Request $request)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        $source = $request->query('source') === 'discogs' ? 'discogs' : 'website';
        $page = max(1, (int) $request->query('page', 1));
        $q = trim((string) $request->query('q', ''));
        // Status + Rows dropdowns (Sarah, 2026-12-01)
        $status = trim((string) $request->query('status', ''));
        $per = in_array((int) $request->query('per'), [25, 50, 100, 200, 500], true) ? (int) $request->query('per') : 100;
        // "Payment received (contains Pico / Hollywood items)" (Sarah, 2026-12-01):
        // fetch every paid-not-shipped order, place each item the way the Pick
        // Route does, keep orders with an item at that store, page here.
        // Discogs too: "Payment Received" orders with an item at that store (Sarah, 2026-12-08)
        $storeSplit = in_array($status, ['payment_received_pico', 'payment_received_hollywood'], true)
            ? ($status === 'payment_received_pico' ? 'pico' : 'hollywood') : null;
        if ($storeSplit) {
            $all = [];
            $resp = null;
            for ($p = 1; $p <= 10; $p++) {
                $resp = $this->websiteApi('GET', '/erp/orders/all?' . http_build_query(['source' => $source, 'page' => $p, 'per' => 500, 'q' => $q, 'status' => $source === 'discogs' ? 'Payment Received' : 'payment_received']), null, 30);
                if (($resp['success'] ?? false) !== true) break;
                $all = array_merge($all, $resp['data'] ?? []);
                if (count($all) >= (int) ($resp['total'] ?? 0)) break;
            }
            $ok = ($resp['success'] ?? false) === true;
            if ($ok) {
                $this->loadBinMap();
                $erp = self::erpLocations(array_map(fn($o) => ['items' => array_map(fn($i) => ['product_id' => ['posProductId' => $i['pos_id'] ?? null]], $o['items'] ?? [])], $all));
                // Each item's store and spot, shown on the page so staff see why an order is in the list (Sarah, 2026-12-08)
                foreach ($all as &$o) {
                    foreach (($o['items'] ?? []) as $k => $i) {
                        if (!empty($i['cancelled']) || !empty($i['gift'])) continue;
                        $pid = (int) ($i['pos_id'] ?? 0);
                        $parts = self::pullParts(['discogs_code' => $i['discogs_code'] ?? null, 'location' => ['zone' => (string) ($i['zone'] ?? '')], 'product_id' => ['posProductId' => $pid]], $pid ? ($erp[$pid] ?? null) : null);
                        $st = self::pullStore($parts['place']) ?: strtolower((string) ($i['ship_from'] ?? ''));
                        // The warehouse is in the Hollywood building
                        if ($st === 'warehouse') $st = 'hollywood';
                        // A "pico 12" bin is a Hollywood warehouse bin, not the Pico store (Sarah, 2026-12-08)
                        foreach ([(string) ($i['discogs_code'] ?? ''), (string) ($parts['bin'] ?? ''), (string) ($pid ? ($erp[$pid]['bin'] ?? '') : '')] as $bc) {
                            if (preg_match('/^\s*pico\s*-?\s*#?\s*\d/i', $bc)) {
                                $st = 'hollywood';
                                if (stripos($parts['place'], 'pico') !== false) $parts = ['place' => 'Hollywood Warehouse', 'area' => '', 'genre' => '', 'bin' => $bc];
                                break;
                            }
                        }
                        // Stocked at both ("Hollywood Store or Pico Store"): counts for both stores
                        if ($st !== 'hollywood' && stripos($parts['place'], 'pico') !== false && preg_match('/hollywood|warehouse/i', $parts['place'])) $st = 'both';
                        $o['items'][$k]['_store'] = $st;
                        $o['items'][$k]['_spot'] = implode(' / ', array_filter([$parts['place'], $parts['area'], $parts['genre'], $parts['bin'] !== '' ? 'Bin ' . $parts['bin'] : ''], fn($x) => $x !== ''));
                    }
                }
                unset($o);
                $all = array_values(array_filter($all, function ($o) use ($storeSplit) {
                    foreach (($o['items'] ?? []) as $i) if (in_array($i['_store'] ?? '', [$storeSplit, 'both'], true)) return true;
                    return false;
                }));
                $resp = ['success' => true, 'total' => count($all), 'data' => array_slice($all, ($page - 1) * $per, $per), 'statuses' => $resp['statuses'] ?? []];
            }
        } else {
            $resp = $this->websiteApi('GET', '/erp/orders/all?' . http_build_query(['source' => $source, 'page' => $page, 'per' => $per, 'q' => $q, 'status' => $status]), null, 30);
        }
        $ok = ($resp['success'] ?? false) === true;
        return view('website-orders.all', [
            'source' => $source,
            'page' => $page,
            'q' => $q,
            'status' => $status,
            'statuses' => $ok ? ($resp['statuses'] ?? []) : [],
            'rows' => $ok ? ($resp['data'] ?? []) : [],
            'total' => $ok ? (int) ($resp['total'] ?? 0) : 0,
            'per' => $per,
            'error' => $ok ? null : (($resp['message'] ?? null) ?: 'Could not reach the website.'),
        ]);
    }

    public function pickRoute(Request $request)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        $this->loadBinMap();
        $store = in_array($request->query('store'), ['hollywood', 'pico', 'warehouse'], true) ? $request->query('store') : 'warehouse';
        $resp = $this->websiteApi('GET', '/erp/orders/console?limit=300&payment_status=completed');
        $error = $resp === null || ($resp['success'] ?? true) === false;
        $orders = $error ? [] : ($resp['data'] ?? []);
        $all = self::pendingPulls($orders, self::erpLocations($orders));
        // Discogs items go on the same route (Sarah, 2026-10-21: one walk, not two lists)
        $dg = $error ? null : $this->websiteApi('GET', '/erp/discogs/to-ship', null, 20);
        $dgOrders = ($dg['success'] ?? false) ? ($dg['data'] ?? []) : [];
        $dgErp = self::erpLocations(array_map(fn($x) => ['items' => array_map(fn($it) => ['product_id' => ['posProductId' => $it['erp_product_id'] ?? null]], $x['items'] ?? [])], $dgOrders));
        foreach ($dgOrders as $d) {
            $lines = [];
            foreach (($d['pick']['lines'] ?? []) as $pl) $lines[strtolower(trim((string) ($pl['name'] ?? '')))] = $pl;
            foreach (($d['items'] ?? []) as $it) {
                $k = strtolower(trim((string) ($it['name'] ?? '')));
                $pl = $lines[$k] ?? null;
                if (in_array($pl['status'] ?? '', ['Picked', 'Packed', 'Shipped', "Can't Find", 'Dropshipped'], true)) continue;
                $pid = (int) ($it['erp_product_id'] ?? 0);
                $parts = self::pullParts(['discogs_code' => $it['location'] ?? null, 'location' => ['zone' => (string) ($it['zone'] ?? '')], 'product_id' => ['posProductId' => $pid]], $pid ? ($dgErp[$pid] ?? null) : null);
                $all[] = [
                    'order' => ['display_name' => $d['buyer'] ?? '', 'createdAt' => $d['order_date'] ?? null, 'fulfillment_method' => 'shipping', 'order_status' => 'processing', '_discogs' => $d['id'] ?? ''],
                    'item' => ['product_id' => ['image' => $it['image'] ?? null, 'artist' => $it['artist'] ?? null, 'posProductId' => $pid, 'productType' => $it['product_type'] ?? null], 'quantity' => $it['quantity'] ?? 1, 'price' => $it['price'] ?? null],
                    'name' => (string) ($it['name'] ?? 'Item'), 'parts' => $parts, 'store' => self::pullStore($parts['place']),
                    'pick_order' => (string) ($d['pick']['order_id'] ?? ''), 'pick_item' => (string) ($pl['item_id'] ?? ''), 'pick_status' => (string) ($pl['status'] ?? 'Not Picked'),
                    'genre_full' => (string) ($pid ? ($dgErp[$pid]['genre'] ?? '') : ''), 'format' => '',
                ];
            }
        }
        $counts = ['hollywood' => 0, 'pico' => 0, 'warehouse' => 0];
        foreach ($all as $r) if (isset($counts[$r['store']])) $counts[$r['store']]++;
        // Late rows are marked; ?late=1 shows just those (Sarah, 2026-10-21: prioritize for Nick)
        foreach ($all as &$r) $r['due'] = self::dueShort($r['order']);
        unset($r);
        $lateOnly = $request->query('late') === '1';
        $rows = array_values(array_filter($all, fn($r) => $r['store'] === $store && (!$lateOnly || ($r['due'][1] ?? false))));
        $lateCount = count(array_filter($all, fn($r) => $r['store'] === $store && ($r['due'][1] ?? false)));
        // Store routes walk by genre (bins are laid out by genre), the warehouse
        // by area then bin; inside each, newest orders first (Sarah, 2026-10-16).
        usort($rows, function ($a, $b) use ($store) {
            // Within a genre/bin, newest orders first (Sarah, 2026-10-16)
            $newest = fn($r) => sprintf('%012d', 9999999999 - (strtotime($r['order']['createdAt'] ?? '') ?: 0));
            $key = fn($r) => $store === 'warehouse'
                ? [strtolower($r['parts']['area']), $r['parts']['bin'], $newest($r), strtolower((string) ($r['item']['product_id']['artist'] ?? ''))]
                : [strtolower(self::routeGenre($r)), $r['parts']['bin'], $newest($r), strtolower((string) ($r['item']['product_id']['artist'] ?? ''))];
            $ka = $key($a);
            $kb = $key($b);
            for ($i = 0; $i < 4; $i++) {
                $c = strnatcasecmp($ka[$i], $kb[$i]);
                if ($c !== 0) return $c;
            }
            return 0;
        });
        return view('website-orders.pick-route', [
            'store' => $store,
            'rows' => $rows,
            'counts' => $counts,
            'lateOnly' => $lateOnly,
            'lateCount' => $lateCount,
            'error' => $error ? (($resp['message'] ?? null) ?: 'Could not reach the website.') : null,
        ]);
    }

    /** pullParts() as one line: "Warehouse / HW Main Floor / Bin pico66". */
    /**
     * Reminder for an item nobody can find (packer Can't find + cancel box):
     * sealed vinyl/CD/cassette can be ordered from AMS or Alliance, used ones
     * can be dropshipped from eBay or Discogs. Other categories: none.
     * "new" only counts in the main category, so a "New Wave" genre isn't sealed.
     */
    public static function cantFindHint(?string $category, ?string $subcategory): string
    {
        $cat = strtolower((string) $category);
        $all = $cat . ' ' . strtolower((string) $subcategory);
        if (!preg_match('/vinyl|\blp\b|\bcds?\b|compact disc|cassette/', $all)) return '';
        if (strpos($all, 'seal') !== false || preg_match('/\bnew\b/', $cat)) return 'We can use AMS or Alliance if you do not find it.';
        if (strpos($all, 'used') !== false) return 'Reminder: we can dropship this on eBay or Discogs if you do not find it.';
        return '';
    }

    public static function pullSpot(array $item, ?array $erp): string
    {
        $p = self::pullParts($item, $erp);
        return implode(' / ', array_filter([$p['place'], $p['area'], $p['genre'], $p['bin'] !== '' ? 'Bin ' . $p['bin'] : ''], fn($x) => $x !== ''));
    }

    /** Value a row is sorted by for a column (website orders or Discogs rows). */
    /**
     * Where each ordered item physically is, from the ERP's own stock (the
     * website's item location is usually blank): stores with qty on hand
     * (Hollywood / Pico / Warehouse) plus the bin if we have one, keyed by
     * ERP product id (Sarah, 2026-10-14).
     */
    public static function erpLocations(array $orders): array
    {
        $ids = [];
        foreach ($orders as $o) {
            foreach (($o['items'] ?? []) as $it) {
                $pid = (int) ($it['product_id']['posProductId'] ?? 0);
                if ($pid > 0) $ids[$pid] = true;
            }
        }
        if (!$ids) return [];

        try {
            $rows = \DB::table('products as p')
                ->leftJoin('variation_location_details as vld', 'vld.product_id', '=', 'p.id')
                ->leftJoin('business_locations as bl', 'bl.id', '=', 'vld.location_id')
                ->leftJoin('categories as gc', 'gc.id', '=', 'p.category_id')
                ->leftJoin('categories as gs', 'gs.id', '=', 'p.sub_category_id')
                ->whereIn('p.id', array_keys($ids))
                ->select('p.id', 'p.created_at', 'p.bin_position', 'p.listing_location', 'p.condition', 'p.sleeve_condition', 'p.product_description', 'gc.name as genre', 'gs.name as sub_genre', 'bl.name as loc_name', 'vld.qty_available')
                ->get();
        } catch (\Throwable $e) {
            \Log::warning('website-orders erpLocations failed: ' . $e->getMessage());
            return [];
        }

        $map = [];
        foreach ($rows as $r) {
            $pid = (int) $r->id;
            if (!isset($map[$pid])) {
                $bin = trim((string) ($r->bin_position ?? ''));
                if ($bin === '') $bin = trim((string) ($r->listing_location ?? ''));
                // Store bins are laid out by genre (the ERP category), so this is
                // what the picker walks to (Sarah, 2026-10-15).
                $genre = implode(' / ', array_filter([trim((string) ($r->genre ?? '')), trim((string) ($r->sub_genre ?? ''))]));
                $map[$pid] = ['stores' => [], 'stocked' => [], 'bin' => $bin, 'genre' => $genre, 'cat' => (string) ($r->genre ?? ''), 'subcat' => (string) ($r->sub_genre ?? ''), 'added' => $r->created_at] + self::erpGrades($r);
            }
            if (empty($r->loc_name)) continue;
            $qty = (float) ($r->qty_available ?? 0);
            $name = (string) $r->loc_name;
            // "Discogs Warehouse" is where Discogs imports are filed in the ERP, not a real room
            if (stripos($name, 'discogs') !== false) $label = 'Discogs listing';
            elseif (stripos($name, 'warehouse') !== false) $label = 'Hollywood Warehouse';
            elseif (stripos($name, 'pico') !== false) $label = 'Pico In Store';
            elseif (stripos($name, 'hollywood') !== false) $label = 'Hollywood In Store';
            else $label = $name;
            // Where it has been stocked, even at 0 now: a website sale already
            // took the qty down, but that's still where the record sits.
            $map[$pid]['stocked'][$label] = true;
            if ($qty > 0) $map[$pid]['stores'][$label] = ($map[$pid]['stores'][$label] ?? 0) + $qty;
        }
        return $map;
    }

    /** ERP locations/genres by product id, so the Genre column can sort by what it shows. */
    protected static $sortGenres = [];

    public static function sortValue(array $o, string $key, bool $discogs)
    {
        $items = $o['items'] ?? [];
        switch ($key) {
            case 'buyer':
                return strtolower($discogs ? ($o['buyer'] ?? '') : ($o['display_name'] ?? (($o['shippingAddress'][0]['name'] ?? null) ?: ($o['user_id']['name'] ?? ''))));
            case 'product':
                $first = $items[0] ?? [];
                return strtolower($discogs ? ($first['name'] ?? '') : ($first['product_id']['name'] ?? ($first['product_name'] ?? '')));
            case 'listed':
                $dates = array_filter(array_map(function ($it) use ($discogs) {
                    $d = $discogs ? ($it['listed_at'] ?? null) : ($it['product_id']['posCreatedAt'] ?? ($it['product_id']['createdAt'] ?? null));
                    return $d ? strtotime($d) : null;
                }, $items));
                return $dates ? min($dates) : PHP_INT_MAX;
            case 'status':
                return strtolower($discogs ? ($o['status'] ?? '') : ($o['order_status'] ?? ''));
            case 'genre':
                // First item's genre (same ERP-then-website fallback the column shows); blanks last.
                if ($discogs) return '';
                $first = $items[0] ?? [];
                $pid = (int) ($first['product_id']['posProductId'] ?? 0);
                $g = ($pid && (self::$sortGenres[$pid]['genre'] ?? '') !== '') ? self::$sortGenres[$pid]['genre'] : ($first['product_id']['genre'] ?? '');
                return $g !== '' ? strtolower($g) : "\u{FFFF}";
            case 'fulfillment':
                return strtolower($o['fulfillment_method'] ?? '');
            case 'total':
                return (float) ($discogs ? ($o['total'] ?? 0) : ($o['total_amount'] ?? 0));
            case 'placed':
                return strtotime($discogs ? ($o['order_date'] ?? '') : ($o['createdAt'] ?? '')) ?: 0;
            case 'due':
                return strtotime($discogs ? ($o['order_date'] ?? '') : ($o['createdAt'] ?? '')) ?: 0;
            case 'location':
                // First item's pull spot: place, room, bin (Sarah, 2026-10-21: every column sorts)
                $first = $items[0] ?? [];
                if ($discogs) return strtolower(trim(($first['zone'] ?? '') . ' ' . ($first['location'] ?? '')));
                $pid = (int) ($first['product_id']['posProductId'] ?? 0);
                $pp = self::pullParts($first, self::$sortGenres[$pid] ?? null);
                return strtolower(trim($pp['place'] . ' ' . $pp['area'] . ' ' . $pp['bin']));
            case 'items':
                // Fewest items first, newest first among equals (Sarah, 2026-10-21)
                $n = 0;
                foreach ($items as $it) if (empty($it['cancelled']) && empty($it['is_gift_card'])) $n += (int) ($it['quantity'] ?? 1);
                return [$n, -(strtotime($discogs ? ($o['order_date'] ?? '') : ($o['createdAt'] ?? '')) ?: 0)];
        }
        return 0;
    }

    public static function sortRows(array $rows, string $key, string $dir, bool $discogs): array
    {
        usort($rows, function ($a, $b) use ($key, $dir, $discogs) {
            $c = self::sortValue($a, $key, $discogs) <=> self::sortValue($b, $key, $discogs);
            return $dir === 'desc' ? -$c : $c;
        });
        return $rows;
    }

    /** "10/10/2024 · 2 years" for the Listed column. */
    public static function listedShort($date): ?string
    {
        $label = self::listedLabel($date);
        if (!$label) return null;
        return preg_replace('/^Listed (\S+) \((.+)\)$/', '$1 · $2', $label);
    }

    public static function listedLabel($date): ?string
    {
        $t = $date ? strtotime((string) $date) : false;
        if (!$t) return null;
        $days = (int) floor((time() - $t) / 86400);
        if ($days < 0) $days = 0;
        if ($days < 60) {
            $age = $days . ' day' . ($days === 1 ? '' : 's');
        } elseif ($days < 730) {
            $m = (int) floor($days / 30.44);
            $age = $m . ' month' . ($m === 1 ? '' : 's');
        } else {
            $y = (int) floor($days / 365.25);
            $age = $y . ' year' . ($y === 1 ? '' : 's');
        }
        return 'Listed ' . date('n/j/Y', $t) . ' (' . $age . ')';
    }

    protected static function isGiftCardOrder(array $order): bool
    {
        $items = $order['items'] ?? [];
        if (empty($items)) return false;
        foreach ($items as $item) {
            $isGift = ($item['is_gift_card'] ?? false) === true
                || (empty($item['product_id']) && !empty($item['gift_card_amount']));
            if (!$isGift) return false;
        }
        return true;
    }

    // True if any line item is stock that hasn't arrived yet. Used to keep
    // the pickup SLA overdue count from flagging preorder orders — they
    // can't be pulled until the street date no matter how long they've sat.
    protected static function orderHasPreorderItem(array $order): bool
    {
        foreach ($order['items'] ?? [] as $item) {
            if (!empty($item['product_id']['isPreorder'])) return true;
        }
        return false;
    }

    // Need to Pull tabs drop orders with nothing left to pull (all picked / can't find).
    // A fully picked pickup stays: it still has to be marked Ready for Pickup.
    protected static function showsOnNeedToPull(array $o, string $tab): bool
    {
        if (!in_array($tab, ['to_ship', 'pickup', 'needs_action'], true)) return true;
        if (($o['fulfillment_method'] ?? null) === 'pickup' && self::allPicked($o)) return true;
        $off = self::offQueueNames($o);
        foreach (($o['items'] ?? []) as $it) {
            if (!empty($it['cancelled']) || !empty($it['is_gift_card']) || empty($it['product_id'])) continue;
            if (!isset($off[strtolower(trim((string) ($it['product_id']['name'] ?? ($it['product_name'] ?? ''))))])) return true;
        }
        return false;
    }

    // Order id, buyer, shipping name, product name and artist (Sarah, 2026-10-16)
    protected static function searchMatches(array $o, string $search): bool
    {
        $hay = strtolower(($o['_id'] ?? '') . ' ' . ($o['user_id']['name'] ?? '') . ' ' . ($o['user_id']['email'] ?? '') . ' ' . ($o['display_name'] ?? '') . ' ' . ($o['orderNumber'] ?? ''));
        $hay .= ' ' . strtolower((string) ($o['shippingAddress'][0]['name'] ?? ''));
        foreach (($o['items'] ?? []) as $it) {
            $hay .= ' ' . strtolower(($it['product_id']['name'] ?? ($it['product_name'] ?? '')) . ' ' . ($it['product_id']['artist'] ?? ($it['product_artist'] ?? '')));
        }
        return strpos($hay, strtolower($search)) !== false;
    }

    protected static function matchesTab(array $order, string $tab): bool
    {
        $isArchived = !empty($order['archived']);
        if ($tab === 'archived') return $isArchived;
        if ($isArchived) return false;

        if (self::isGiftCardOrder($order)) {
            return $tab === 'completed';
        }
        // Sent to the decision step by hand: only there until someone decides (Sarah, 2026-10-22)
        // A cancelled order is done even if it was sent to decide (bug #14): it lives on Completed
        if (!empty($order['erp_decision']) && ($order['order_status'] ?? '') !== 'cancelled') return $tab === 'cant_find';

        $def = self::TABS[$tab] ?? null;
        if (!$def) return true;
        $status = $order['order_status'] ?? '';
        $fm = $order['fulfillment_method'] ?? null;
        $statusOk = in_array($status, $def['statuses'], true);
        $fulfillmentOk = $def['fulfillment'] === null || $fm === $def['fulfillment'];

        // Same carve-out as the website: preorder orders only ever show up
        // in preorder_ship/preorder_pickup, never in the regular buckets.
        if ($tab === 'refunded') return self::isRefunded($order);
        if ($tab === 'recheck_hw') return $statusOk && self::hwRecheckNames($order) && !self::isRefunded(self::withoutPartialRefunds($order));
        // Already refunded ones move to the Refunded tab (a partial refund on
        // an order that's still open doesn't settle the missing item)
        if ($tab === 'cant_find') return $statusOk && self::hasCantFind($order) && !self::isRefunded(self::withoutPartialRefunds($order));
        $isPreorder = self::orderHasPreorderItem($order);
        if ($tab === 'preorder_ship' || $tab === 'preorder_pickup' || $tab === 'preorders') {
            return $isPreorder && $statusOk && $fulfillmentOk;
        }
        if ($isPreorder && in_array($tab, ['needs_action', 'to_ship', 'pickup', 'ready_pickup', 'ready_ship'], true)) {
            return false;
        }
        // To Ship holds orders still being pulled; fully picked ones are Ready to Ship
        if ($tab === 'to_ship' && self::allPicked($order)) return false;
        // Fully picked shipping orders live in Ready to Ship only
        if ($tab === 'needs_action' && $fm === 'shipping' && self::allPicked($order)) return false;
        if ($tab === 'ready_ship' && !self::allPicked($order)) return false;

        return $statusOk && $fulfillmentOk;
    }

    /** Store that ships the order: Pico when every live item ships from Pico, else Hollywood. */
    public static function shipStore(array $o): string
    {
        $from = [];
        foreach (($o['items'] ?? []) as $it) {
            if (!empty($it['cancelled']) || !empty($it['is_gift_card'])) continue;
            $sf = (string) ($it['ship_from'] ?? '');
            if ($sf === '' && !empty($it['product_id'])) {
                // Orders from before two store carts have no ship_from: go by
                // where the record is pulled (Thogdin #496 sat at Pico, 2026-10-20)
                $parts = self::pullParts($it, self::$erpCache[(int) ($it['product_id']['posProductId'] ?? 0)] ?? null);
                $sf = self::pullStore($parts['place']) === 'pico' ? 'pico' : 'hollywood';
            }
            $from[] = $sf === 'pico' ? 'pico' : 'hollywood';
        }
        return ($from && !array_diff($from, ['pico'])) ? 'pico' : 'hollywood';
    }

    /** [tab key, name] of the tab an order shows on (search results label each row with it). */
    public static function tabFor(array $o): array
    {
        $names = ['ready_ship' => 'Shipments: Ready to Ship', 'to_ship' => 'Shipments: Need to Pull', 'pickup' => 'Pickups: Need to Pull', 'ready_pickup' => 'Pickups: Ready for Pickup', 'recheck_hw' => 'Recheck in HW Bins', 'cant_find' => "Can't Find: Decide Refund", 'preorder_ship' => 'Preorders', 'preorder_pickup' => 'Preorders', 'refunded' => 'Refunded', 'completed' => 'Completed', 'archived' => 'Archived'];
        foreach ($names as $t => $name) {
            if (self::matchesTab($o, $t) && self::showsOnNeedToPull($o, $t)) {
                // Part of the order went out, part was refunded (Sarah, 2026-10-22: "shipped and partially refunded no?")
                if ($t === 'refunded' && self::isPartlyRefunded($o)) {
                    $st = (string) ($o['order_status'] ?? '');
                    $name = (in_array($st, ['shipped', 'delivered', 'email_sent'], true) ? 'Shipped, ' : ($st === 'picked_up' ? 'Picked up, ' : '')) . 'Partly refunded';
                }
                return [$t === 'preorder_ship' || $t === 'preorder_pickup' ? 'preorders' : $t, $name];
            }
        }
        return ['unsorted', 'Not on any tab'];
    }

    /** matchesTab() for other classes (the morning Slack post). */
    public static function inTab(array $order, string $tab): bool
    {
        return self::matchesTab($order, $tab);
    }

    /** ERP stock per product for the orders on screen (set once per request). */
    public static $erpCache = [];
    private static $hwChecks = null;
    const HW_CHECKS = 'website-orders/hw-rechecks.json';

    private static function hwChecks(): array
    {
        if (self::$hwChecks === null) {
            $f = storage_path('app/' . self::HW_CHECKS);
            self::$hwChecks = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
        }
        return self::$hwChecks;
    }

    /**
     * Lines Pico marked Can't Find that Hollywood hasn't checked yet:
     * [lowercase name => item]. Jon: Pico misses are often at Hollywood.
     */
    public static function hwRecheckNames(array $o): array
    {
        $lines = [];
        foreach (($o['pick_progress']['lines'] ?? []) as $pl) {
            if (($pl['status'] ?? '') === "Can't Find") $lines[strtolower(trim((string) ($pl['name'] ?? '')))] = true;
        }
        if (!$lines) return [];
        $checked = self::hwChecks()[(string) ($o['_id'] ?? '')] ?? [];
        $out = [];
        foreach (($o['items'] ?? []) as $it) {
            if (!empty($it['cancelled']) || !empty($it['is_gift_card']) || empty($it['product_id'])) continue;
            $k = strtolower(trim((string) ($it['product_id']['name'] ?? ($it['product_name'] ?? ''))));
            if (!isset($lines[$k]) || isset($checked[$k])) continue;
            $parts = self::pullParts($it, self::$erpCache[(int) ($it['product_id']['posProductId'] ?? 0)] ?? null);
            if (self::pullStore($parts['place']) === 'pico') $out[$k] = $it;
        }
        return $out;
    }

    /** Hollywood checked its bins and it isn't there either: on to Decide Refund. */
    public function hwCheck(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) abort(403, 'Unauthorized action.');
        if (!preg_match('/^[a-f0-9]{24}$/i', $id)) return response()->json(['success' => false, 'message' => 'Bad order id.'], 422);
        $name = strtolower(trim((string) $request->input('name', '')));
        if ($name === '') return response()->json(['success' => false, 'message' => 'Missing item.'], 422);
        $f = storage_path('app/' . self::HW_CHECKS);
        if (!is_dir(dirname($f))) @mkdir(dirname($f), 0775, true);
        $all = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
        $u = auth()->user();
        $all[$id][$name] = ['by' => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')), 'at' => date('c')];
        file_put_contents($f, json_encode($all));
        return response()->json(['success' => true]);
    }

    /**
     * "Not here" (Sarah, 2026-12-03): Nick marked Can't find, then Luis or
     * Hudson looked too and it isn't there, so the ERP stock goes to 0 right
     * away. Nothing is deleted: the old quantities are kept in
     * storage/app/website-orders/not-here.json and admin-snapshots, and
     * Found it / Undo on that line puts them back.
     */
    const NOT_HERE = 'website-orders/not-here.json';

    private static function notHereAll(): array
    {
        $f = storage_path('app/' . self::NOT_HERE);
        return is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
    }

    private static function notHereSave(array $all): void
    {
        $f = storage_path('app/' . self::NOT_HERE);
        if (!is_dir(dirname($f))) @mkdir(dirname($f), 0775, true);
        file_put_contents($f, json_encode($all), LOCK_EX);
    }

    /** The open (not put back) "Not here" record for an order line, or null. */
    public static function notHereFor(string $orderId, string $itemId): ?array
    {
        static $all = null;
        if ($all === null) $all = self::notHereAll();
        $r = $all[$orderId][$itemId] ?? null;
        return ($r && empty($r['restored_at'])) ? $r : null;
    }

    public function notHere(Request $request, string $orderId, string $itemId)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) abort(403, 'Unauthorized action.');
        if (!preg_match('/^[a-f0-9]{24}$/i', $orderId) || !preg_match('/^[a-f0-9]{24}$/i', $itemId)) {
            return response()->json(['success' => false, 'message' => 'Bad order or item.'], 422);
        }
        // A second person must check (Sarah, 2026-12-03): anyone except the
        // one who pressed Can't find. Jon and Fatteen always can.
        if (!self::canManageOrders()) {
            $line = $this->websiteApi('GET', "/erp/picks/{$orderId}/items/{$itemId}");
            if (($line['success'] ?? false) !== true) {
                return response()->json(['success' => false, 'message' => 'Could not check who marked this item. Nothing was changed. Try again.'], 422);
            }
            $markedBy = strtolower(trim((string) ($line['data']['by'] ?? '')));
            $me = auth()->user();
            $myNames = array_filter([strtolower(trim(($me->first_name ?? '') . ' ' . ($me->last_name ?? ''))), strtolower(trim((string) ($me->username ?? '')))]);
            if (($line['data']['status'] ?? '') !== "Can't Find") {
                return response()->json(['success' => false, 'message' => "This item is not marked Can't find. Nothing was changed."], 422);
            }
            if ($markedBy === '' || in_array($markedBy, $myNames, true)) {
                return response()->json(['success' => false, 'message' => "You marked this Can't find, so someone else has to check. Ask the other shipper, Jon or Fatteen."], 403);
            }
        }
        $pid = (int) $request->input('product_id');
        $u = auth()->user();
        $product = \App\Product::where('business_id', $u->business_id)->where('id', $pid)->first();
        if (!$product) return response()->json(['success' => false, 'message' => 'This record is not in the ERP.'], 422);
        if (self::notHereFor($orderId, $itemId)) return response()->json(['success' => true, 'message' => 'Already taken out of stock.']);

        [$before, $who] = self::takeOutOfStock($orderId, $itemId, $product, $u);
        return response()->json(['success' => true, 'message' => $before > 0 ? 'Taken out of stock.' : 'Stock was already 0.', 'by' => $who]);
    }

    /**
     * "Not here": zero the product's ERP stock (snapshot + activity log +
     * website push) and remember it on the order line. Used by the Not here
     * button and by Cancel & refund on Can't find items (Sarah, 2026-12-07).
     */
    private static function takeOutOfStock(string $orderId, string $itemId, $product, $u): array
    {
        $rows = \DB::table('variation_location_details as vld')
            ->join('variations as v', 'v.id', '=', 'vld.variation_id')
            ->where('v.product_id', $product->id)->where('vld.qty_available', '>', 0)
            ->select('vld.id', 'vld.qty_available')->get();
        $before = (float) $rows->sum('qty_available');
        $who = trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: $u->username;
        if ($rows->isNotEmpty()) {
            \DB::transaction(function () use ($rows) {
                \DB::table('variation_location_details')->whereIn('id', $rows->pluck('id')->all())
                    ->update(['qty_available' => 0, 'updated_at' => now()]);
            });
            \Storage::disk('local')->put(
                'admin-snapshots/zero-single-product-stock-' . now()->format('Y-m-d_His') . '-p' . $product->id . '.json',
                json_encode(['timestamp' => now()->toDateTimeString(), 'action' => 'zero-single-product-stock', 'business_id' => $product->business_id,
                    'product_id' => (int) $product->id, 'product_name' => $product->name, 'reason' => "Not here (order {$orderId}) by {$who}",
                    'rows' => $rows->map(fn($r) => ['id' => $r->id, 'qty_available' => $r->qty_available])->all()], JSON_PRETTY_PRINT)
            );
            try {
                activity()->performedOn($product)->causedBy($u)
                    ->withProperties(['update_note' => $product->name . " - Not here: {$before} -> 0 (website order {$orderId}, {$who})"])
                    ->log('stock_changed');
            } catch (\Throwable $e) { /* log only */ }
            try { (new \App\Services\NivessaStockNotifier())->push([(int) $product->id], true); } catch (\Throwable $e) { \Log::warning('Not here push failed: ' . $e->getMessage()); }
        }
        $all = self::notHereAll();
        $all[$orderId][$itemId] = ['product_id' => (int) $product->id, 'name' => $product->name, 'before' => $before,
            'rows' => $rows->map(fn($r) => ['id' => (int) $r->id, 'qty' => (float) $r->qty_available])->all(),
            'by' => $who, 'at' => date('c'), 'restored_at' => null];
        self::notHereSave($all);
        return [$before, $who];
    }

    /** Found it after "Not here": add the saved quantities back. The record is kept, marked put back. */
    public static function restoreNotHere(string $orderId, string $itemId): void
    {
        $all = self::notHereAll();
        $r = $all[$orderId][$itemId] ?? null;
        if (!$r || !empty($r['restored_at'])) return;
        foreach (($r['rows'] ?? []) as $row) {
            if (($row['qty'] ?? 0) > 0) {
                \DB::table('variation_location_details')->where('id', (int) $row['id'])
                    ->update(['qty_available' => \DB::raw('qty_available + ' . (float) $row['qty']), 'updated_at' => now()]);
            }
        }
        $u = auth()->user();
        $who = $u ? (trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: $u->username) : '';
        $all[$orderId][$itemId]['restored_at'] = date('c');
        $all[$orderId][$itemId]['restored_by'] = $who;
        self::notHereSave($all);
        $product = \App\Product::find((int) ($r['product_id'] ?? 0));
        if ($product) {
            try {
                activity()->performedOn($product)->withProperties(['update_note' => $product->name . ' - Found it after Not here: stock put back to ' . (float) ($r['before'] ?? 0) . " ({$who})"])->log('stock_changed');
            } catch (\Throwable $e) { /* log only */ }
            try { (new \App\Services\NivessaStockNotifier())->push([(int) $product->id], true); } catch (\Throwable $e) { \Log::warning('Found it push failed: ' . $e->getMessage()); }
        }
    }

    /** Money went back on this order: ERP cancel / item cancel refund, or a refund made in Stripe. */
    public static function isRefunded(array $o): bool
    {
        if (($o['payment_status'] ?? '') === 'refunded') return true;
        if (!empty($o['refund_log']) || !empty($o['external_refunds'])) return true;
        if (in_array($o['cancel_refund']['status'] ?? null, ['ok', 'manual'], true)) return true;
        foreach (($o['item_cancellations'] ?? []) as $c) if (in_array($c['refund_status'] ?? null, ['ok', 'manual'], true)) return true;
        return false;
    }

    /** The order without money sent through Partial refund (nothing was taken off the order). */
    public static function withoutPartialRefunds(array $o): array
    {
        $o['refund_log'] = array_values(array_filter($o['refund_log'] ?? [], function ($r) {
            return strpos((string) ($r['scope'] ?? ''), 'partial_') !== 0;
        }));
        return $o;
    }

    /** Some money went back but at least one item is still on the order. */
    public static function isPartlyRefunded(array $o): bool
    {
        if (($o['payment_status'] ?? '') === 'refunded' || !self::isRefunded($o)) return false;
        foreach (($o['items'] ?? []) as $it) if (empty($it['cancelled'])) return true;
        return false;
    }

    /** What was refunded: [total dollars, last date, reason]. */
    public static function refundSummary(array $o): array
    {
        $total = 0.0;
        $last = null;
        foreach (($o['refund_log'] ?? []) as $r) { $total += ((float) ($r['cents'] ?? 0)) / 100; $last = max($last, (string) ($r['at'] ?? '')); }
        foreach (($o['external_refunds'] ?? []) as $r) { $total += ((float) ($r['cents'] ?? 0)) / 100; $last = max($last, (string) ($r['created_at'] ?? '')); }
        if ($total <= 0 && !empty($o['cancel_refund']['amount'])) $total = (float) $o['cancel_refund']['amount'];
        $notes = $o['refund_notes'] ?? [];
        $reason = $notes ? (string) (end($notes)['text'] ?? '') : (string) ($o['cancel_reason'] ?? '');
        return [$total, $last ?: null, $reason];
    }

    /** [can't-find lines, live lines] for the "whole order or not" label. */
    public static function cantFindCount(array $o): array
    {
        $live = [];
        foreach (($o['items'] ?? []) as $it) {
            if (empty($it['cancelled']) && empty($it['is_gift_card'])) $live[strtolower(trim((string) ($it['product_id']['name'] ?? ($it['product_name'] ?? ''))))] = true;
        }
        $cf = 0;
        foreach (($o['pick_progress']['lines'] ?? []) as $pl) {
            if (($pl['status'] ?? '') === "Can't Find" && isset($live[strtolower(trim((string) ($pl['name'] ?? '')))])) $cf++;
        }
        return [$cf, count($live)];
    }

    /** Some item still on the order (not cancelled) is marked Can't Find. */
    public static function hasCantFind(array $o): bool
    {
        $live = [];
        foreach (($o['items'] ?? []) as $it) {
            if (empty($it['cancelled'])) $live[strtolower(trim((string) ($it['product_id']['name'] ?? ($it['product_name'] ?? ''))))] = true;
        }
        $recheck = self::hwRecheckNames($o);
        foreach (($o['pick_progress']['lines'] ?? []) as $pl) {
            $k = strtolower(trim((string) ($pl['name'] ?? '')));
            // Still being rechecked at Hollywood: not ready for a refund decision
            if (($pl['status'] ?? '') === "Can't Find" && isset($live[$k]) && !isset($recheck[$k])) return true;
        }
        return false;
    }

    /** Every pickable item on the order is marked Picked (or further along). */
    public static function allPicked(array $o): bool
    {
        $p = $o['pick_progress'] ?? null;
        return is_array($p) && (int) ($p['total'] ?? 0) > 0 && (int) ($p['picked'] ?? 0) >= (int) $p['total'];
    }

    public static function knownPickupLocation(array $o): bool
    {
        return in_array($o['pickup_location'] ?? '', ['hollywood', 'pico'], true);
    }

    // Paid shipping service on a website order ("UPS 2nd Day Air"), or null
    // for standard shipping. Website server: utils/priorityShipping.js.
    public static function shipSpeedLabel($o)
    {
        $speed = $o['ship_speed'] ?? null;
        $intl = (($o['shippingAddress'][0]['country'] ?? 'United States') ?: 'United States') !== 'United States';
        $labels = [
            'priority' => $intl ? 'USPS Priority Mail International' : 'USPS Priority Mail',
            'ground_advantage' => 'USPS Ground Advantage',
            'ups_ground' => 'UPS Ground',
            'ups_2day' => 'UPS 2nd Day Air',
            'ups_next_day' => 'UPS Next Day Air Saver',
        ];
        return $labels[$speed] ?? null;
    }

    public static function pickupLocationLabel(array $o): string
    {
        $map = ['hollywood' => 'Hollywood', 'pico' => 'Pico'];
        return $map[$o['pickup_location'] ?? ''] ?? 'No Location Set';
    }

    // productType is the real media type ("format" is a vinyl sub-tag that
    // reads the same for an LP and its CD), shortened to LP / CD / Cassette.
    public static function mediaTypeLabel(?string $productType): ?string
    {
        if (!$productType) return null;
        $map = ['Vinyl Records' => 'LP', 'CDs' => 'CD', 'Cassettes' => 'Cassette'];
        return $map[$productType] ?? $productType;
    }

    // Shared notes for the orders desk (the website admin kept these in one
    // browser only). Stored in the system table so everyone sees the same.
    protected static function loadDeskNotes(): array
    {
        $raw = \App\System::getProperty('website_orders_desk_notes');
        $d = $raw ? json_decode($raw, true) : null;
        return is_array($d) ? $d : ['text' => '', 'by' => null, 'at' => null];
    }

    /**
     * Ship or pick up, plus the shipping address (Sarah, 2026-10-16: switch a
     * pickup to free courtesy shipping and fill in the address the customer
     * texts back). Switching to shipping never charges the customer.
     */
    public function saveFulfillment(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        if (!preg_match('/^[a-f0-9]{24}$/i', $id)) {
            return redirect()->back()->with('error', 'Bad order id.');
        }
        $choice = (string) $request->input('method');
        $method = $choice === 'shipping' ? 'shipping' : 'pickup';
        $u = auth()->user();
        $resp = $this->websiteApi('POST', "/erp/orders/{$id}/fulfillment", [
            'method' => $method,
            'pickupLocation' => in_array($choice, ['hollywood', 'pico'], true) ? $choice : null,
            'address' => [
                'name' => (string) $request->input('name'),
                'fullAddress' => (string) $request->input('fullAddress'),
                'apartment' => (string) $request->input('apartment'),
                'city' => (string) $request->input('city'),
                'state' => (string) $request->input('state'),
                'zipCode' => (string) $request->input('zipCode'),
                'country' => (string) $request->input('country'),
            ],
            'changedBy' => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->username ?? null),
        ]);
        $ok = $resp !== null && ($resp['success'] ?? false) === true;
        return redirect()->back()->with($ok ? 'status' : 'error', $ok
            ? ($method === 'shipping' ? 'Saved. This order ships (no shipping charge).' : 'Saved. This order is a pickup.')
            : (($resp['message'] ?? null) ?: 'Could not reach the website to save.'));
    }

    /** Note on one website order (Sarah, 2026-10-16). JSON: { text }. */
    /** Send an order to the decision step with why, or take it off (Sarah, 2026-10-22). */
    public function sendToDecision(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) abort(403, 'Unauthorized action.');
        if (!preg_match('/^[a-f0-9]{24}$/i', $id)) return response()->json(['success' => false, 'message' => 'Bad order id.'], 422);
        $clear = $request->input('clear') === '1';
        $note = trim((string) $request->input('note', ''));
        if (!$clear && $note === '') return response()->json(['success' => false, 'message' => 'Say what needs deciding.'], 422);
        $by = trim(auth()->user()->first_name . ' ' . auth()->user()->last_name) ?: auth()->user()->username;
        $r = $this->websiteApi('POST', "/erp/orders/{$id}/decision", ['note' => $note, 'changedBy' => $by, 'clear' => $clear]);
        return response()->json(['success' => ($r['success'] ?? false) === true, 'message' => $r['message'] ?? null]);
    }

    public function saveOrderNote(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        if (!preg_match('/^[a-f0-9]{24}$/i', $id)) {
            return response()->json(['success' => false, 'message' => 'Bad order id.'], 422);
        }
        $u = auth()->user();
        $by = trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->username ?? null);
        $resp = $this->websiteApi('POST', "/erp/orders/{$id}/staff-note", [
            'text' => mb_substr((string) $request->input('text', ''), 0, 2000),
            'changedBy' => $by,
        ]);
        $ok = $resp !== null && ($resp['success'] ?? false) === true;
        return response()->json([
            'success' => $ok,
            'message' => $ok ? 'Saved.' : (($resp['message'] ?? null) ?: 'Could not reach the website to save the note.'),
            'by' => $ok ? ($by . ' ' . now()->setTimezone('America/Los_Angeles')->format('m/d/y g:ia')) : null,
        ], $ok ? 200 : 422);
    }

    /**
     * Money the customer paid outside checkout (PayPal, Zelle...), e.g. the
     * difference for a substitute or upgraded shipping (Sarah, 2026-10-21).
     * The website adds it to the order total and keeps who/how/why.
     */
    public function extraPayment(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        if (!preg_match('/^[a-f0-9]{24}$/i', $id)) {
            return response()->json(['success' => false, 'message' => 'Bad order id.'], 422);
        }
        $amount = round((float) $request->input('amount', 0), 2);
        $method = trim((string) $request->input('method', ''));
        if ($amount <= 0) return response()->json(['success' => false, 'message' => 'Enter the amount paid.'], 422);
        if ($method === '') return response()->json(['success' => false, 'message' => 'Say how they paid (PayPal, Zelle...).'], 422);
        $u = auth()->user();
        $by = trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->username ?? null);
        $resp = $this->websiteApi('POST', "/erp/orders/{$id}/extra-payment", [
            'amount' => $amount,
            'method' => mb_substr($method, 0, 40),
            'payer' => mb_substr(trim((string) $request->input('payer', '')), 0, 120),
            'note' => mb_substr(trim((string) $request->input('note', '')), 0, 2000),
            'priority' => (bool) $request->input('priority', false),
            'changedBy' => $by,
        ]);
        $ok = $resp !== null && ($resp['success'] ?? false) === true;
        return response()->json([
            'success' => $ok,
            'message' => $ok ? 'Saved. New total $' . number_format((float) ($resp['data']['total_amount'] ?? 0), 2) . '.' : (($resp['message'] ?? null) ?: 'Could not reach the website. Nothing was changed.'),
        ], $ok ? 200 : 422);
    }

    /**
     * Set what the customer paid for shipping when it was taken outside
     * checkout (Sarah, 2026-10-21). The order total is not changed.
     */
    public function shippingPaid(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        if (!preg_match('/^[a-f0-9]{24}$/i', $id)) {
            return response()->json(['success' => false, 'message' => 'Bad order id.'], 422);
        }
        $amount = round((float) $request->input('amount', -1), 2);
        if ($amount < 0) return response()->json(['success' => false, 'message' => 'Enter the shipping amount.'], 422);
        $u = auth()->user();
        $resp = $this->websiteApi('POST', "/erp/orders/{$id}/shipping-paid", [
            'amount' => $amount,
            'checkoutShipping' => $request->filled('checkout_shipping') ? round((float) $request->input('checkout_shipping'), 2) : null,
            'changedBy' => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->username ?? null),
        ]);
        $ok = $resp !== null && ($resp['success'] ?? false) === true;
        return response()->json([
            'success' => $ok,
            'message' => $ok ? 'Saved.' : (($resp['message'] ?? null) ?: 'Could not reach the website. Nothing was changed.'),
        ], $ok ? 200 : 422);
    }

    public function saveNotes(Request $request)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        $text = mb_substr((string) $request->input('notes', ''), 0, 10000);
        $u = auth()->user();
        \App\System::addProperty('website_orders_desk_notes', json_encode([
            'text' => $text,
            'by' => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->username ?? null),
            'at' => now()->toIso8601String(),
        ]));
        return redirect()->back()->with('status', 'Notes saved.');
    }

    /**
     * Due date for an open order (Sarah, 2026-10-19), from what the site
     * promises: shipping 1-2 business days (Priority 1), pickup ready in 48
     * hours, preorders on street date. Returns [label, state] or null.
     */
    public static function dueDate(array $o, ?string $streetDate = null): ?array
    {
        $status = $o['order_status'] ?? '';
        if (!empty($o['archived']) || in_array($status, ['shipped', 'picked_up', 'delivered', 'cancelled', 'email_sent'], true)) return null;
        if (empty($o['createdAt']) && !$streetDate) return null;
        $tz = new \DateTimeZone('America/Los_Angeles');
        $isPickup = ($o['fulfillment_method'] ?? null) === 'pickup';
        if ($streetDate) {
            $due = (new \DateTime($streetDate))->setTimezone($tz);
            while ((int) $due->format('N') >= 6) $due->modify('+1 day');
        } elseif ($isPickup) {
            $due = (new \DateTime($o['createdAt']))->setTimezone($tz)->modify('+2 days');
        } else {
            $due = (new \DateTime($o['createdAt']))->setTimezone($tz);
            $n = in_array($o['ship_speed'] ?? null, ['priority', 'ups_2day', 'ups_next_day'], true) ? 1 : 2;
            while ($n > 0) { $due->modify('+1 day'); if ((int) $due->format('N') < 6) $n--; }
        }
        $today = (new \DateTime('now', $tz))->format('Y-m-d');
        $d = $due->format('Y-m-d');
        $state = $d < $today ? 'over' : ($d === $today ? 'warn' : 'ok');
        return ['Due ' . $due->format('m/d/y') . ($state === 'over' ? ' · LATE' : ($state === 'warn' ? ' · today' : '')), $state];
    }

    public static function hoursSinceStatic(?string $dateLike): int
    {
        return self::hoursSince($dateLike);
    }

    protected static function hoursSince(?string $dateLike): int
    {
        if (!$dateLike) return 0;
        $t = strtotime($dateLike);
        if ($t === false) return 0;
        return max(0, (int) floor((time() - $t) / 3600));
    }

    public function cancel(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }

        if (!self::canManageOrders()) {
            return redirect()->route('website-orders.index', ['order' => $id])->with('error', 'Only Jon or Fatteen can cancel orders. Ask one of them. Nothing was cancelled.');
        }
        $reason = (string) $request->input('reason');
        $note = trim((string) $request->input('note'));
        if (!array_key_exists($reason, self::REASONS)) {
            return redirect()->route('website-orders.index', ['order' => $id])->with('error', 'Pick a valid cancellation reason.');
        }
        if ($reason === 'other' && $note === '') {
            return redirect()->route('website-orders.index', ['order' => $id])->with('error', "A note is required when reason is 'Other'.");
        }
        // Internal reason for Jon (never sent to the customer), required (Sarah, 2026-10-16)
        $internal = trim((string) $request->input('internal_note'));
        if (mb_strlen($internal) < 10) {
            return redirect()->route('website-orders.index', ['order' => $id])->with('error', 'Write the reason for Luis (what happened and why we refunded) before cancelling. Nothing was cancelled.');
        }

        // Staff (not admins) must say which team member they asked for help
        // before cancelling (Sarah, 2026-12-03).
        $isAdmin = self::cancelIsAdmin();
        $helperId = (int) $request->input('helper_id');
        $helpers = self::cancelHelpers();
        if (!$isAdmin && !isset($helpers[$helperId])) {
            return redirect()->route('website-orders.index', ['order' => $id])->with('error', 'Choose which team member you asked for help before cancelling. Nothing was cancelled.');
        }
        $helperName = $helpers[$helperId] ?? '';

        // Item-level cancel: the dialog sends the ticked lines. An empty
        // pick when there were items to pick is a mistake, not "everything".
        $itemIds = array_values(array_filter((array) $request->input('item_ids', []), 'is_string'));
        if ($request->input('item_select') === '1' && empty($itemIds)) {
            return redirect()->route('website-orders.index', ['order' => $id])->with('error', 'Tick at least one item to cancel.');
        }

        // Re-check against the live order, not the page.
        $one = $this->websiteApi('GET', '/erp/orders/console?order=' . $id);
        $hit = ($one['success'] ?? false) ? array_values(array_filter($one['data'] ?? [], fn($x) => ($x['_id'] ?? '') === $id)) : [];
        if (!$hit) {
            return redirect()->route('website-orders.index', ['order' => $id])->with('error', 'Could not check the items on this order, so nothing was cancelled. Try again.');
        }
        // Can't find items must get "Not here" first, so the ERP stock is
        // right before the order is cancelled. Everyone, admins too (Sarah, 2026-12-03).
        // Cancel & refund now does the "Not here" itself for those items, so
        // they can be ticked (Sarah, 2026-12-07: couldn't tick Can't find items).
        $needNH = self::needsNotHereIds($hit[0]);
        $nhTodo = $itemIds ? array_values(array_intersect($itemIds, $needNH)) : $needNH;
        if ($nhTodo) {
            // Same keys as the Not here button: the pick list's order + line ids,
            // matched to the ticked order items by name (as needsNotHereIds does).
            $me = auth()->user();
            $pickOrder = (string) ($hit[0]['pick_progress']['order_id'] ?? '');
            $pidByName = [];
            foreach (($hit[0]['items'] ?? []) as $it) {
                if (!in_array((string) ($it['_id'] ?? ''), $nhTodo, true)) continue;
                $nm = strtolower(trim((string) ($it['product_id']['name'] ?? ($it['product_name'] ?? ''))));
                $pid = (int) ($it['product_id']['posProductId'] ?? 0);
                if ($nm !== '' && $pid) $pidByName[$nm] = $pid;
            }
            foreach (($hit[0]['pick_progress']['lines'] ?? []) as $pl) {
                $nm = strtolower(trim((string) ($pl['name'] ?? '')));
                $lineId = (string) ($pl['item_id'] ?? '');
                if ($pickOrder === '' || $lineId === '' || ($pl['status'] ?? '') !== "Can't Find" || !isset($pidByName[$nm])) continue;
                if (self::notHereFor($pickOrder, $lineId)) continue;
                $product = \App\Product::where('business_id', $me->business_id)->where('id', $pidByName[$nm])->first();
                if ($product) self::takeOutOfStock($pickOrder, $lineId, $product, $me);
            }
        }
        // Picked items can't be cancelled by staff, only by an admin (Sarah, 2026-12-03).
        if (!$isAdmin) {
            $picked = self::pickedItemIds($hit[0]);
            $blocked = $itemIds ? array_intersect($itemIds, $picked) : $picked;
            if ($blocked) {
                return redirect()->route('website-orders.index', ['order' => $id])->with('error', 'That item is already marked picked, so it can\'t be cancelled. Ask Jon or Fatteen. Nothing was cancelled.');
            }
        }

        // The cancel runs the refund (up to 3 Stripe calls), the customer
        // email and the warehouse sync before answering, so 10s wasn't
        // enough: staff saw "could not reach" after the refund had gone
        // through. Retrying is safe (the website won't refund twice).
        $resp = $this->websiteApi('POST', "/erp/orders/{$id}/cancel", [
            'itemIds' => $itemIds,
            'reason' => $reason,
            'note' => $note !== '' ? $note : null,
            'cancelledBy' => trim(auth()->user()->first_name . ' ' . auth()->user()->last_name) ?: auth()->user()->username,
            'notifyCustomer' => true,
        ], 45);

        if ($resp === null) {
            return redirect()->route('website-orders.index', ['order' => $id])->with('error', 'Could not reach the website to cancel the order.');
        }
        if (!empty($resp['timedOut'])) {
            return redirect()->route('website-orders.index', ['order' => $id])->with('error', 'The website took too long to answer, so the cancel may have gone through. Reload the page and check the order. If it still shows, press Cancel order again; it will not refund twice.');
        }
        if (($resp['success'] ?? false) !== true) {
            return redirect()->route('website-orders.index', ['order' => $id])->with('error', $resp['message'] ?? 'Cancellation failed.');
        }

        // Save the internal reason on the order (shown on the order for Jon)
        $this->websiteApi('POST', "/erp/orders/{$id}/refund-note", [
            'text' => mb_substr(($helperName !== '' ? "Asked {$helperName} for help. " : '') . $internal, 0, 4000),
            'changedBy' => trim(auth()->user()->first_name . ' ' . auth()->user()->last_name) ?: auth()->user()->username,
            'items' => array_values(array_filter(array_map('trim', explode('||', (string) $request->input('item_names', ''))))),
        ]);

        // Show it on the ERP sale(s) for this order right away.
        try {
            if (is_array($resp['data'] ?? null)) \App\Services\WebOrderErpStatus::applyWebsiteOrder($resp['data']);
        } catch (\Throwable $e) {
            \Log::warning('web order ERP status after cancel failed: ' . $e->getMessage());
        }

        // Say what happened to the money, not just "cancelled".
        $refundLine = (string) ($resp['refundSummary'] ?? '');
        $refundReason = (string) ($resp['refund']['reason'] ?? '');
        $message = ($resp['message'] ?? 'Order cancelled.') . ($refundLine !== '' ? ' ' . $refundLine : '');
        if (empty($resp['alreadyCancelled'])) {
            $message .= ' The customer has been emailed.';
        }
        $needsAttention = $refundReason !== '' && !in_array($refundReason, ['ok', 'not_charged', 'free_order', 'already_refunded'], true);

        return redirect()->route('website-orders.index', ['order' => $id])->with($needsAttention ? 'error' : 'status', $message);
    }

    /** What can still be refunded on each line and on shipping (fills the Partial refund box). */
    public function partialRefundOptions(string $id)
    {
        if (!self::canManageOrders()) {
            return response()->json(['success' => false, 'message' => 'Only Jon or Fatteen can refund orders. Ask one of them.'], 403);
        }
        $resp = $this->websiteApi('GET', "/erp/orders/{$id}/partial-refund", null, 20);
        $ok = ($resp['success'] ?? false) === true;
        return response()->json([
            'success' => $ok,
            'data' => $ok ? $resp['data'] : null,
            'message' => $ok ? null : (($resp['message'] ?? null) ?: 'Could not reach the website. Try again.'),
        ], $ok ? 200 : 422);
    }

    /**
     * Refund part of a website order; the order stays open (Sarah,
     * 2026-12-31: like Discogs). Same people as Cancel & refund. The website
     * moves the money, saves the reason, emails the customer and posts to
     * #shipping. request_id makes a retry safe: it never pays twice.
     */
    public function partialRefund(Request $request, string $id)
    {
        if (!self::canManageOrders()) {
            return response()->json(['success' => false, 'message' => 'Only Jon or Fatteen can refund orders. Nothing was refunded.'], 403);
        }
        $internal = trim((string) $request->input('internal_note'));
        if (mb_strlen($internal) < 10) {
            return response()->json(['success' => false, 'message' => 'Write what happened and why (at least 10 letters). Nothing was refunded.'], 422);
        }
        $items = [];
        foreach ((array) $request->input('items', []) as $it) {
            if (!is_array($it)) continue;
            $items[] = ['id' => (string) ($it['id'] ?? ''), 'amount' => trim((string) ($it['amount'] ?? ''))];
        }
        $u = auth()->user();
        $resp = $this->websiteApi('POST', "/erp/orders/{$id}/partial-refund", [
            'requestId' => (string) $request->input('request_id'),
            'items' => $items,
            'shipping' => trim((string) $request->input('shipping', '')),
            'reason' => mb_substr(trim((string) $request->input('reason', '')), 0, 500),
            'internalNote' => mb_substr($internal, 0, 4000),
            'refundedBy' => trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: $u->username,
            'notifyCustomer' => filter_var($request->input('notify_customer'), FILTER_VALIDATE_BOOLEAN), // Laravel 5.8 has no $request->boolean()
        ], 45);
        if ($resp === null || !empty($resp['timedOut'])) {
            return response()->json(['success' => false, 'message' => 'The website did not answer in time, so the refund may have gone through. Press the button again without changing the amounts: it will not refund twice.'], 422);
        }
        $ok = ($resp['success'] ?? false) === true;
        return response()->json([
            'success' => $ok,
            'partial' => !empty($resp['partial']),
            'message' => ($resp['message'] ?? null) ?: ($ok ? 'Refunded.' : 'The refund failed.'),
        ], $ok ? 200 : 422);
    }

    /**
     * Full cancel/refund power: picked items too, no "who helped" pick.
     * Admins, Jon and Fatteen (Sarah, 2026-12-07). Not Luis.
     */
    public static function cancelIsAdmin(): bool
    {
        $u = auth()->user();
        if (!$u) return false;
        if ($u->can('superadmin') || $u->hasRole('Admin#' . $u->business_id)) return true;
        return self::isOrderManagerUser($u);
    }

    /**
     * Jon and Fatteen by name. Fatteen's account is first name
     * "Nerdy-Solutions", username "fatteen" (user id 10). Exact first name or
     * username only: matching emails also caught Insha (Sarah, 2026-12-07).
     */
    const ORDER_MANAGERS = ['jon', 'jonathan', 'fatteen', 'fateen', 'nerdy-solutions', 'nerdy solutions'];
    public static function isOrderManagerUser($u): bool
    {
        return in_array(strtolower(trim((string) $u->first_name)), self::ORDER_MANAGERS, true)
            || in_array(strtolower(trim((string) $u->username)), self::ORDER_MANAGERS, true);
    }

    /** Who can cancel/refund website orders and press "Not here": admins, Jon, Fatteen. */
    public static function canManageOrders(): bool
    {
        return self::cancelIsAdmin();
    }

    /** Active staff to pick from in "Which team member did you ask for help?" (not yourself). */
    public static function cancelHelpers(): array
    {
        $u = auth()->user();
        if (!$u) return [];
        return \App\User::where('business_id', $u->business_id)->user()
            ->where('is_cmmsn_agnt', 0)->where('status', 'active')->where('allow_login', 1)
            ->where('id', '!=', $u->id)
            ->orderBy('first_name')->get(['id', 'first_name', 'last_name'])
            ->mapWithKeys(fn($x) => [$x->id => trim($x->first_name . ' ' . $x->last_name)])
            ->filter()->all();
    }

    /** Order item ids marked Can't Find that are in the ERP but haven't had "Not here" pressed. */
    public static function needsNotHereIds(array $o): array
    {
        $pickOrder = (string) ($o['pick_progress']['order_id'] ?? '');
        if ($pickOrder === '') return [];
        $cf = [];
        foreach (($o['pick_progress']['lines'] ?? []) as $pl) {
            if (($pl['status'] ?? '') === "Can't Find" && !self::notHereFor($pickOrder, (string) ($pl['item_id'] ?? ''))) {
                $cf[strtolower(trim((string) ($pl['name'] ?? '')))] = true;
            }
        }
        if (!$cf) return [];
        $ids = [];
        foreach (($o['items'] ?? []) as $it) {
            if (!empty($it['cancelled']) || empty($it['product_id']['posProductId'])) continue;
            $name = strtolower(trim((string) ($it['product_id']['name'] ?? ($it['product_name'] ?? ''))));
            if ($name !== '' && isset($cf[$name])) $ids[] = (string) ($it['_id'] ?? '');
        }
        return array_values(array_filter($ids));
    }

    /** Order item ids whose pick-list line is marked picked (or further along). */
    public static function pickedItemIds(array $o): array
    {
        $done = [];
        foreach (($o['pick_progress']['lines'] ?? []) as $pl) {
            if (in_array($pl['status'] ?? '', ['Picked', 'Packed', 'Shipped', 'Dropshipped'], true)) {
                $done[strtolower(trim((string) ($pl['name'] ?? '')))] = true;
            }
        }
        $ids = [];
        foreach (($o['items'] ?? []) as $it) {
            if (!empty($it['cancelled']) || empty($it['product_id'])) continue;
            $name = strtolower(trim((string) ($it['product_id']['name'] ?? ($it['product_name'] ?? ''))));
            if ($name !== '' && isset($done[$name])) $ids[] = (string) ($it['_id'] ?? '');
        }
        return array_values(array_filter($ids));
    }

    /**
     * Read-only preview of the daily #shipping summary plus the check for
     * refunds made straight in Stripe (nothing is posted or saved).
     * ?pi=<Stripe payment intent> checks one payment, ?days= the window.
     */
    public function shippingSummaryPreview(Request $request)
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        $query = http_build_query(array_filter([
            'pi' => preg_replace('/[^A-Za-z0-9_]/', '', (string) $request->query('pi', '')),
            'days' => (int) $request->query('days', 0) ?: null,
            'redate' => $request->query('redate') === '1' ? '1' : null,
        ]));
        $resp = $this->websiteApi('GET', '/erp/shipping-summary/preview' . ($query !== '' ? "?{$query}" : ''), null, 45);
        if (($resp['success'] ?? false) !== true) {
            return response('Preview failed: ' . ($resp['message'] ?? 'unknown error'), 502)->header('Content-Type', 'text/plain; charset=utf-8');
        }
        $out = "WHAT WOULD BE POSTED TO #shipping (preview, nothing sent)\n\n" . ($resp['summary'] ?? '') . "\n\n";
        $out .= "REFUNDS IN STRIPE (preview, nothing recorded)\n";
        foreach (($resp['refunds'] ?? []) as $r) {
            $out .= sprintf("%s  $%0.2f  %s  order #%s  %s  -> %s\n",
                substr((string) ($r['created'] ?? ''), 0, 10), (float) ($r['amount'] ?? 0), $r['payment_intent'] ?? '',
                $r['order'] ?? '-', $r['customer'] ?? '', $r['result'] ?? '');
        }
        if (empty($resp['refunds'])) {
            $out .= "(none)\n";
        }
        $out .= "\nWHAT WOULD BE POSTED TO #pico (preview, nothing sent)\n\n";
        try {
            $out .= (\App\Services\PicoPullsNotifier::build('preview') ?? '(nothing to pull at Pico, no post)') . "\n";
        } catch (\Throwable $e) {
            $out .= 'Pico preview failed: ' . $e->getMessage() . "\n";
        }
        return response($out)->header('Content-Type', 'text/plain; charset=utf-8');
    }

    /** What the morning pull posts would say right now (nothing is sent). */
    public function morningPullsPreview()
    {
        if (!auth()->user()->can('product.create') && !auth()->user()->can('sell.create')) {
            abort(403, 'Unauthorized action.');
        }
        $out = '';
        foreach (['shipping' => '#shipping', 'hollywood' => '#hollywood', 'pico' => '#pico'] as $store => $ch) {
            $out .= "WOULD POST TO {$ch} (preview, nothing sent). Tags: " . \App\Services\MorningPullsNotifier::whoNow($store) . "\n\n";
            try {
                $out .= (\App\Services\MorningPullsNotifier::build($store) ?? '(nothing to pull, no post)') . "\n\n";
            } catch (\Throwable $e) {
                $out .= 'Preview failed: ' . $e->getMessage() . "\n\n";
            }
        }
        return response($out)->header('Content-Type', 'text/plain; charset=utf-8');
    }

    /** Same resolution as EventsController's — config, env, .env on disk, then the UI-set store file. */
    protected function erpApiKey(): string
    {
        $key = trim((string) config('constants.erp_api_key'));
        if ($key === '') {
            $key = trim((string) env('ERP_API_KEY', ''));
        }
        if ($key === '') {
            $key = $this->envFromDisk('ERP_API_KEY');
        }
        if ($key === '') {
            $key = $this->keyFromStore();
        }
        return $key;
    }

    protected function keyFromStore(): string
    {
        try {
            $path = storage_path('app/events-bridge.json');
            if (!is_file($path)) {
                return '';
            }
            $j = json_decode((string) file_get_contents($path), true);
            return is_array($j) ? trim((string) ($j['erpApiKey'] ?? '')) : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    protected function envFromDisk(string $name): string
    {
        try {
            $path = base_path('.env');
            if (!is_readable($path)) {
                return '';
            }
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if (strpos(ltrim($line), $name . '=') === 0) {
                    return trim(trim(substr(ltrim($line), strlen($name) + 1)), "\"'");
                }
            }
        } catch (\Throwable $e) {
            // fall through
        }
        return '';
    }

    protected function bridgeBaseUrl(): string
    {
        $base = trim((string) config('constants.nivessa_api'));
        if ($base === '') {
            $base = trim((string) env('NIVESSA_API', ''));
        }
        return rtrim($base !== '' ? $base : 'https://nivessa.com/api/v1', '/');
    }

    /**
     * POST/GET the website bridge with the shared key. Always returns an
     * array — on failure it's {success:false, message: <specific reason>}
     * rather than a bare null, so a broken bridge call is self-diagnosing
     * from the error banner instead of always reading "Could not reach the
     * website" regardless of what actually went wrong (bad key, network
     * failure, or the endpoint itself erroring with a non-JSON body).
     */
    /** Read-only bridge GET for other ERP pages (RSD eblast list). */
    public function bridgeGet(string $path, int $timeout = 20): ?array
    {
        return $this->websiteApi('GET', $path, null, $timeout);
    }

    /** Bridge POST for other ERP pages (web-order contact backfill). */
    public function bridgePost(string $path, array $body, int $timeout = 20): ?array
    {
        return $this->websiteApi('POST', $path, $body, $timeout);
    }

    /**
     * Newest paid orders incl. archived, for read-only reports (website stock
     * rule check, Shelf Count priority). Fully cancelled orders are marked
     * payment_status "refunded", so both are pulled (500 newest of each).
     */
    public function recentPaidOrders(): array
    {
        $out = [];
        foreach (['completed', 'refunded'] as $ps) {
            // No archived orders: with them each call took 74s and jammed the website every 10 min (12/16/26).
            $resp = $this->websiteApi('GET', '/erp/orders/console?limit=300&payment_status=' . $ps, null, 30);
            if ($resp === null || ($resp['success'] ?? true) === false) continue;
            foreach (($resp['data'] ?? []) as $o) $out[(string) ($o['_id'] ?? count($out))] = $o;
        }
        return array_values($out);
    }

    /**
     * Paid shipping orders not shipped yet (To Ship + Ready to Ship), split by
     * the store that ships them, for the Manager Dashboard. Null when the
     * website can't be reached.
     * ['pico' => ['orders' => n, 'items' => n, 'to_pull' => n], 'hollywood' => [...]]
     */
    public function unshippedByStore(): ?array
    {
        $resp = $this->websiteApi('GET', '/erp/orders/console?limit=300&payment_status=completed');
        if ($resp === null || ($resp['success'] ?? true) === false) {
            return null;
        }
        $orders = $resp['data'] ?? [];
        $this->loadBinMap();
        self::$erpCache = self::erpLocations($orders);
        $blank = ['orders' => 0, 'items' => 0, 'to_pull' => 0, 'amount' => 0.0];
        $out = ['pico' => $blank, 'hollywood' => $blank];
        foreach ($orders as $o) {
            if (($o['payment_status'] ?? '') !== 'completed' || ($o['fulfillment_method'] ?? null) !== 'shipping') continue;
            $toShip = self::matchesTab($o, 'to_ship');
            if (!$toShip && !self::matchesTab($o, 'ready_ship')) continue;
            $store = self::shipStore($o);
            $out[$store]['orders']++;
            $out[$store]['amount'] += (float) ($o['total_amount'] ?? 0);
            $items = 0;
            foreach (($o['items'] ?? []) as $it) {
                if (!empty($it['cancelled']) || !empty($it['is_gift_card'])) continue;
                $items += (int) ($it['quantity'] ?? 1);
            }
            $out[$store]['items'] += $items;
            if ($toShip) {
                $p = $o['pick_progress'] ?? null;
                $out[$store]['to_pull'] += is_array($p)
                    ? max(0, (int) ($p['total'] ?? 0) - (int) ($p['picked'] ?? 0))
                    : $items;
            }
        }
        return $out;
    }

    /**
     * Paid Discogs orders not shipped yet, for the Manager Dashboard, by where
     * they get packed (same rule as the To Ship tab: all at Pico = pico, all in
     * the warehouse = warehouse, else hollywood) plus 'all'. Includes the
     * 30+ day old ones (old_orders / old_amount). Null when the website can't
     * be reached.
     */
    public function unshippedDiscogsByStore(): ?array
    {
        $d = $this->websiteApi('GET', '/erp/discogs/to-ship', null, 20);
        if (($d['success'] ?? false) !== true) {
            return null;
        }
        $od = $this->websiteApi('GET', '/erp/discogs/to-ship?old=1', null, 20);
        $lists = [[$d['data'] ?? [], false], [($od['success'] ?? false) ? ($od['data'] ?? []) : [], true]];
        $this->loadBinMap();
        $blank = ['orders' => 0, 'amount' => 0.0, 'old_orders' => 0, 'old_amount' => 0.0];
        $out = ['pico' => $blank, 'hollywood' => $blank, 'warehouse' => $blank, 'all' => $blank];
        foreach ($lists as [$list, $isOld]) {
            $dgErp = self::erpLocations(array_map(fn($x) => ['items' => array_map(fn($it) => ['product_id' => ['posProductId' => $it['erp_product_id'] ?? null]], $x['items'] ?? [])], $list));
            foreach ($list as $o) {
                $spots = [];
                foreach (($o['items'] ?? []) as $it) {
                    $pid = (int) ($it['erp_product_id'] ?? 0);
                    $spot = self::pullStore(self::pullParts(['discogs_code' => $it['location'] ?? null, 'location' => ['zone' => (string) ($it['zone'] ?? '')], 'product_id' => ['posProductId' => $pid]], $pid ? ($dgErp[$pid] ?? null) : null)['place']);
                    if ($spot !== '') $spots[$spot] = true;
                }
                $pack = isset($spots['pico']) && count($spots) === 1 ? 'pico' : ((isset($spots['warehouse']) && count($spots) === 1) ? 'warehouse' : 'hollywood');
                $amt = (float) ($o['total'] ?? 0);
                foreach ([$pack, 'all'] as $k) {
                    $out[$k]['orders']++;
                    $out[$k]['amount'] += $amt;
                    if ($isOld) {
                        $out[$k]['old_orders']++;
                        $out[$k]['old_amount'] += $amt;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Web + Discogs orders shipped since $since (Y-m-d), per ERP user name, for
     * the Manager Dashboard. Null when the website can't be reached.
     * ['people' => [name => [web_orders, web_items, discogs_orders, discogs_items]], 'unnamed' => [...]]
     */
    public function shippedByEmployee(string $since, ?string $until = null): ?array
    {
        $resp = $this->websiteApi('GET', '/erp/shipped-by?since=' . urlencode($since) . ($until ? '&until=' . urlencode($until) : ''), null, 20);
        if ($resp === null || ($resp['success'] ?? false) !== true) {
            return null;
        }
        return ['people' => (array) ($resp['people'] ?? []), 'unnamed' => (array) ($resp['unnamed'] ?? [])];
    }

    /**
     * Orders page lists, instant (Sarah 12/16/26). Under 20s old: served as is.
     * 20s to 3 min old: served at once and refreshed after the page is sent, so
     * the next load is current. Older or missing: fetched live. Any write
     * through websiteApi (ship, label, cancel...) bumps a version so the next
     * load is always live and shows the change.
     */
    protected function cachedListGet(string $path, int $timeout): ?array
    {
        $ver = 0;
        try { $ver = (int) \Cache::get('wo_list_ver', 0); } catch (\Throwable $e) {}
        $ck = 'wo_list_' . md5($path) . '_' . $ver;
        $hit = null;
        try { $hit = \Cache::get($ck); } catch (\Throwable $e) {}
        $age = is_array($hit) ? time() - (int) ($hit['at'] ?? 0) : PHP_INT_MAX;
        $fetch = function () use ($path, $timeout, $ck) {
            $r = $this->websiteApi('GET', $path, null, $timeout);
            if (($r['success'] ?? false) && array_key_exists('data', $r)) {
                try { \Cache::put($ck, ['at' => time(), 'resp' => $r], 600); } catch (\Throwable $e) {}
            }
            return $r;
        };
        if ($age < 20) return $hit['resp'];
        if ($age < 180) {
            app()->terminating(function () use ($fetch) { try { $fetch(); } catch (\Throwable $e) {} });
            return $hit['resp'];
        }
        return $fetch();
    }

    protected function websiteApi(string $method, string $path, array $body = null, int $timeout = 10): ?array
    {
        if (strtoupper($method) !== 'GET') {
            try { \Cache::forever('wo_list_ver', (int) \Cache::get('wo_list_ver', 0) + 1); } catch (\Throwable $e) {}
        }
        $key = $this->erpApiKey();
        if ($key === '') {
            return ['success' => false, 'message' => 'No ERP bridge key configured (set one on the Events page).'];
        }
        try {
            // The website API restarts on every server deploy (a few seconds of
            // nginx 502). Reads retry through that window instead of showing
            // the error; writes never retry so nothing is sent twice.
            $attempts = strtoupper($method) === 'GET' ? 3 : 1;
            for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $ch = curl_init($this->bridgeBaseUrl() . $path);
            $headers = ['Accept: application/json', 'x-erp-key: ' . $key];
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_CUSTOMREQUEST  => $method,
            ]);
            if ($body !== null) {
                $headers[] = 'Content-Type: application/json';
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
            }
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            $raw = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            $curlErrNo = curl_errno($ch);
            curl_close($ch);
            $restarting = ($raw === false && $curlErrNo !== CURLE_OPERATION_TIMEDOUT)
                || in_array((int) $code, [502, 503, 504], true);
            if ($restarting && $attempt < $attempts) {
                sleep(2);
                continue;
            }
            break;
            }
            if ($raw === false && $curlErrNo === CURLE_OPERATION_TIMEDOUT) {
                return ['success' => false, 'timedOut' => true, 'message' => 'The website took too long to answer.'];
            }
            if ($raw === false) {
                return ['success' => false, 'message' => 'Could not reach the website' . ($curlErr !== '' ? " (curl: {$curlErr})" : '') . '.'];
            }
            $decoded = json_decode((string) $raw, true);
            if (!is_array($decoded)) {
                $snippet = substr(trim((string) $raw), 0, 200);
                return [
                    'success' => false,
                    'message' => "Website returned a non-JSON response (HTTP {$code})" . ($snippet !== '' ? ": {$snippet}" : ' (empty body).'),
                ];
            }
            // Surface non-2xx bodies too (e.g. validation errors) rather than
            // collapsing them to a generic failure — the caller checks
            // $resp['success'].
            return $decoded;
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Bridge error: ' . $e->getMessage()];
        }
    }
}
