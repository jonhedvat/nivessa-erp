<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

/**
 * Events / Listening Parties — ERP is the source of truth.
 *
 * All event detail (listening parties, concerts, etc.), the per-event
 * listening-party PREP CHECKLIST ("task list") and the prep details
 * (event host, playback link, giveaway-box tracking + location) live in a
 * JSON sidecar in storage/, NOT a DB column. Sarah doesn't run migrations
 * on the ERP box (they've broken prod before), so this mirrors the
 * consignment / cloverManualMatch JSON pattern.
 *
 * The public website (nivessa.com) READS this data via the no-auth
 * /events-feed.json endpoint (kept off the /api/ path because nginx
 * hijacks /api/*). Authoring/editing happens here in the ERP.
 *
 * JSON shape (storage/app/events-{business_id}.json):
 *   {
 *     "items": {
 *       "<id>": {
 *         "id": "...", "name": "...", "eventType": "listening_party",
 *         "genre": null, "artistSoundsLike": "", "date": "2026-07-01",
 *         "time": "19:00", "endTime": null, "description": "...",
 *         "image": "https://nivessa.com/imageNiv/...jpg",
 *         "location": ["hollywood"], "locationDetail": "stage",
 *         "preorderEnabled": false, "preorderTitle": "", "preorderPrice": null,
 *         "preorderPickupDate": null, "preorderNote": "",
 *         "prepChecklist": { "<itemId>": {done, note, updatedBy, updatedAt} },
 *         "prepDetails": { eventHost, eventLink, boxTracking, boxLocation, updatedBy, updatedAt },
 *         "createdBy": "...", "lastModifiedBy": "...",
 *         "createdAt": "...", "updatedAt": "...", "source": "erp|website"
 *       }
 *     }
 *   }
 */
class EventsController extends Controller
{
    /** Where to pull existing events from on a one-time / refresh import. */
    const WEBSITE_FEED = 'https://nivessa.com/api/v1/events/allEvents';

    /**
     * Event types — mirrors the nivessa.com Event model enum so the website
     * keeps rendering imported + ERP-authored events identically.
     */
    public static function eventTypes(): array
    {
        return [
            'listening_party'            => 'Listening Party',
            'general'                    => 'General',
            'concert'                    => 'Concert',
            'poetry'                     => 'Poetry',
            'karaoke'                    => 'Karaoke',
            'live_performance'           => 'Live Performance',
            'dj_set'                     => 'DJ Set',
            'album_release_event'        => 'Album Release Event',
            'open_decks_community_djs'   => 'Open Decks / Community DJs',
            'open_mic'                   => 'Open Mic',
            'showcase_multi_artist'      => 'Showcase (Multi-Artist)',
            'band_night'                 => 'Band Night',
            'acoustic_session'          => 'Acoustic Session',
            'producer_set_beat_showcase' => 'Producer Set / Beat Showcase',
            'live_show'                  => 'Live Show',
            'meetup'                     => 'Meetup',
            'other'                      => 'Other',
        ];
    }

    /** Genre enum — mirrors the website model (null = unset). */
    public static function genres(): array
    {
        return [
            'hip_hop_rap'                 => 'Hip-Hop / Rap',
            'rnb_soul'                    => 'R&B / Soul',
            'indie_alternative'           => 'Indie / Alternative',
            'rock_punk'                   => 'Rock / Punk',
            'electronic_house_techno'     => 'Electronic / House / Techno',
            'jazz_blues'                  => 'Jazz / Blues',
            'latin'                       => 'Latin',
            'world_music'                 => 'World Music',
            'funk_disco'                  => 'Funk / Disco',
            'pop'                         => 'Pop',
        ];
    }

    /**
     * Canonical listening-party prep checklist ("task list"). Kept in sync
     * with the website's lib/listeningPartyPrep.js — the `id` values are the
     * stable keys stored per event; NEVER rename an id once live or saved
     * progress orphans. dueOffsetDays = days BEFORE the event the item is due.
     */
    public static function prepItems(): array
    {
        return [
            ['id' => 'both_stores_approved',     'label' => 'Confirm both stores are approved to participate.',                              'due' => 14],
            ['id' => 'social_post_scheduled',    'label' => 'Post the event on social media when Carrie sends the assets.',                  'due' => 7],
            ['id' => 'box_tracked_confirmed',    'label' => 'Confirm giveaway box(es) have arrived.',                                        'due' => 5],
            ['id' => 'box_photo_received',       'label' => 'Request a photo of the giveaway box stored in the employee room.',              'due' => 4],
            ['id' => 'enough_staff',             'label' => 'Review RSVPs and confirm adequate staffing is scheduled.',                      'due' => 3],
            ['id' => 'rules_confirmed_with_host','label' => 'Review all event rules with the designated employee.',                          'due' => 2],
            ['id' => 'link_shared_with_host',    'label' => 'Share the playback link with the person hosting.',                             'due' => 1],
            ['id' => 'link_confirmed_working',   'label' => 'Host tests the playback link at least 1 hour before the event.',                'due' => 0],
            ['id' => 'host_stage_announcement',  'label' => 'Host announces on stage what we have available to order and pick up — all preorders are ready on street date at 10 AM, pickup only (no shipping).', 'due' => 0],
            ['id' => 'host_announce_used_sale',  'label' => 'Host announces 20% off all used products to drive more sales.',                  'due' => 0],
        ];
    }

    /**
     * Prep checklist scoped to one event. Events flagged "hide preorders"
     * (we're ringing sales at the door, not taking preorders) drop the
     * preorder-specific steps so the checklist never tells the host to
     * announce an order/pickup that doesn't exist.
     */
    public static function prepItemsForEvent(array $event): array
    {
        $items = self::prepItems();
        if (empty($event['hidePreorders'])) {
            return $items;
        }
        $preorderOnly = ['host_stage_announcement'];
        return array_values(array_filter(
            $items,
            fn ($it) => !in_array($it['id'], $preorderOnly, true)
        ));
    }

    // --------------------------------------------------------------------
    // JSON sidecar I/O (same pattern as ConsignmentController)
    // --------------------------------------------------------------------

    protected static function path(int $business_id): string
    {
        return storage_path('app/events-' . $business_id . '.json');
    }

    /** Full store; missing/corrupt file returns the empty shape. */
    public static function load(int $business_id): array
    {
        $path = self::path($business_id);
        if (!is_file($path)) {
            return ['items' => []];
        }
        try {
            $json = json_decode((string) file_get_contents($path), true);
            if (!is_array($json) || !isset($json['items']) || !is_array($json['items'])) {
                return ['items' => []];
            }
            return $json;
        } catch (\Throwable $e) {
            return ['items' => []];
        }
    }

    public static function save(int $business_id, array $data): void
    {
        $path = self::path($business_id);
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $tmp = $path . '.tmp';
        file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        @rename($tmp, $path);
    }

    /** Snapshot the current store before any mutating action (undo support). */
    protected static function snapshot(int $business_id, array $data, string $action): void
    {
        $snapDir = storage_path('app/admin-snapshots');
        if (!is_dir($snapDir)) {
            @mkdir($snapDir, 0775, true);
        }
        @file_put_contents(
            $snapDir . '/events-' . $business_id . '-' . date('Ymd-His') . '.json',
            json_encode(['action' => $action, 'timestamp' => date('Y-m-d H:i:s'),
                'user_id' => auth()->id(), 'business_id' => $business_id,
                'rows' => $data], // BEFORE state, restored verbatim on undo
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }

    protected function businessId(Request $request): int
    {
        return (int) $request->session()->get('user.business_id');
    }

    protected function actorName(): string
    {
        $u = auth()->user();
        return trim(($u->first_name ?? '') . ' ' . ($u->last_name ?? '')) ?: ($u->username ?? 'staff');
    }

    // --------------------------------------------------------------------
    // Screens
    // --------------------------------------------------------------------

    public function index(Request $request)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $this->businessId($request);
        $items = self::load($business_id)['items'];

        // Sort by date+time. Split into upcoming vs past relative to today.
        $today = date('Y-m-d');
        $rows = array_values($items);
        usort($rows, function ($a, $b) {
            return strcmp(($a['date'] ?? '') . ($a['time'] ?? ''), ($b['date'] ?? '') . ($b['time'] ?? ''));
        });

        // Default the list to listening parties (the common case); ?type=all
        // shows every event, and ?type=<other> filters to that type. The "What
        // to order" worklist below ignores this tab filter — it always covers
        // every orderable event type, so it doesn't go blank on a filtered tab.
        $eventTypes = self::eventTypes();
        $orderableUpcoming = array_values(array_filter($rows, fn($e) => ($e['date'] ?? '') >= $today));
        $filterType = $request->input('type', 'listening_party');
        if ($filterType === 'all') {
            $filterType = null;
        }
        if (!empty($filterType) && isset($eventTypes[$filterType])) {
            $rows = array_values(array_filter($rows, fn($e) => ($e['eventType'] ?? 'listening_party') === $filterType));
        } else {
            $filterType = null;
        }

        $upcoming = array_values(array_filter($rows, fn($e) => ($e['date'] ?? '') >= $today));
        $past = array_reverse(array_values(array_filter($rows, fn($e) => ($e['date'] ?? '') < $today)));

        // Per-event RSVP + vinyl-request (preorder) counts from the website
        // bridge, keyed by event name. Empty maps when the bridge is off or
        // unreachable — the list degrades to "—" in those columns.
        $counts = $this->bridgeCounts();

        // bridgeCounts() sums a bulk, name-matched stats endpoint that can lag
        // behind real RSVPs for a given event (seen live: an event's own RSVP
        // list had 12 people while stats still said 4 attending). For the
        // small "upcoming" set shown on this page, override with each event's
        // own eventId-matched live count instead — the same source the event's
        // own dashboard trusts. Past events keep the bulk stats numbers; they
        // aren't worth an extra API call per event just for a historical list.
        if ($this->erpApiKey() !== '') {
            foreach ($upcoming as $ev) {
                $k = self::normName($ev['name'] ?? '');
                if ($k === '') { continue; }
                $live = $this->liveEventCounts($ev['name'] ?? '', $ev['id'] ?? null);
                if ($live === null) { continue; }
                $counts['rsvps'][$k] = $live['attending'];
                $counts['vinyl'][$k] = $live['vinyl'];
                $counts['cd'][$k]    = $live['cd'];
                $counts['store'][$k] = $live['store'];
            }
        }

        return view('events.index', [
            'upcoming'       => $upcoming,
            'past'           => $past,
            'eventTypes'     => $eventTypes,
            'genres'         => self::genres(),
            'prepItems'      => self::prepItems(),
            'filterType'     => $filterType,
            'filterLabel'    => $filterType ? $eventTypes[$filterType] : null,
            'rsvpCounts'     => $counts['rsvps'],
            'vinylCounts'    => $counts['vinyl'],
            'cdCounts'       => $counts['cd'],
            'storeCounts'    => $counts['store'] ?? [],
            'toOrder'        => $this->toOrderList($orderableUpcoming, $counts['store'] ?? []),
            'publishedMap'   => $this->publishedMap(),
            'bridgeProbe'    => $this->bridgeProbe(),
            'bridgeKeySet'   => $this->erpApiKey() !== '',
        ]);
    }

    public function edit(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = $this->businessId($request);
        $items = self::load($business_id)['items'];
        if (!isset($items[$id])) {
            return redirect()->route('events.index')->with('error', 'Event not found.');
        }

        $event = $items[$id];

        // Per-store management scope for events that run at both stores. Each
        // store's event host works from their own link (?store=hollywood|pico)
        // so the RSVP list, check-in and the giveaway spin show ONLY their
        // store. Remembered per event in the session so it survives the reload
        // after each check-in / walk-in add (and each host has their own
        // session, so the two stores never step on each other).
        $eventLocs = array_values(array_filter((array) ($event['location'] ?? [])));
        $scopeKey = 'events.storeScope.' . $id;
        $storeScope = strtolower((string) $request->query('store', ''));
        if (in_array($storeScope, ['hollywood', 'pico', 'all'], true)) {
            session([$scopeKey => $storeScope]);
        } else {
            $storeScope = (string) session($scopeKey, 'all');
        }
        // Only honor a scope the event actually spans; otherwise show both.
        if ($storeScope !== 'all' && !in_array($storeScope, $eventLocs, true)) {
            $storeScope = 'all';
        }

        // Live RSVP + preorder data from the website bridge (source of those
        // records). Degrades gracefully: $bridge['ready'] is false when the
        // key isn't configured or the website is unreachable.
        $bridge = $this->bridgeData($event['name'] ?? '', $event['id'] ?? null);

        return view('events.edit', [
            'event'        => $event,
            'eventTypes'   => self::eventTypes(),
            'genres'       => self::genres(),
            'prepItems'    => self::prepItemsForEvent($event),
            'bridge'       => $bridge,
            'storeScope'   => $storeScope,
            'webPreByTitle' => $this->webOrderPreordersByVersion((array) ($event['preorderProducts'] ?? [])),
        ]);
    }

    /**
     * Units bought as nivessa.com shop orders for each of this event's
     * versions, keyed by version title. Signing/release events (e.g.
     * Imminence) sell their preorders as regular shop checkouts, not the
     * listening-party preorder form, so the bridge preorder list alone
     * showed 0 "Preordered" while 20 had been sold.
     *
     * Match: exact product name = version title; otherwise same title with
     * the "(...)" suffix dropped AND same price, when exactly one version
     * fits (the shop lists the 2LP and CD both as plain "Axis Mundi").
     * Cancelled / unpaid orders don't count. Empty when the bridge is down.
     */
    protected function webOrderPreordersByVersion(array $versions): array
    {
        $versions = array_values(array_filter($versions, fn($v) => trim((string) ($v['title'] ?? '')) !== ''));
        if (empty($versions)) {
            return [];
        }
        $resp = $this->websiteApi('GET', '/erp/orders/console?limit=500&includeArchived=1&payment_status=completed');
        $orders = $resp['data'] ?? null;
        if (!is_array($orders)) {
            return [];
        }

        $norm = fn($s) => strtolower(preg_replace('/\s+/', ' ', trim((string) $s)));
        $base = fn($s) => trim(preg_replace('/\s*\([^)]*\)\s*$/', '', $norm($s)));
        $byExact = [];
        foreach ($versions as $v) {
            $byExact[$norm($v['title'])] = trim((string) $v['title']);
        }

        // Collect matching line items first so a version whose exact title
        // is a real shop product isn't also offered to the price fallback.
        $items = [];
        foreach ($orders as $o) {
            if (strtolower((string) ($o['order_status'] ?? '')) === 'cancelled') {
                continue;
            }
            foreach ((array) ($o['items'] ?? []) as $it) {
                $name = $it['product_id']['name'] ?? ($it['name'] ?? '');
                if ($name === '') { continue; }
                $items[] = ['name' => $name, 'price' => (float) ($it['price'] ?? 0), 'qty' => max(1, (int) ($it['quantity'] ?? 1))];
            }
        }
        $exactHit = [];
        foreach ($items as $it) {
            if (isset($byExact[$norm($it['name'])])) { $exactHit[$norm($it['name'])] = true; }
        }

        $out = [];
        foreach ($items as $it) {
            $n = $norm($it['name']);
            $title = $byExact[$n] ?? null;
            if ($title === null) {
                $cands = array_values(array_filter($versions, function ($v) use ($norm, $base, $n, $it, $exactHit) {
                    return !isset($exactHit[$norm($v['title'])])
                        && $base($v['title']) === $base($n)
                        && abs((float) ($v['price'] ?? -1) - $it['price']) < 0.01;
                }));
                if (count($cands) !== 1) { continue; }
                $title = trim((string) $cands[0]['title']);
            }
            $out[$title] = ($out[$title] ?? 0) + $it['qty'];
        }
        return $out;
    }

    /**
     * Overview of ALL preorders — both listening-party reservations (which
     * live on nivessa.com, read via the bridge) and in-store special orders
     * (the ERP `preorders` table). One place to see who reserved what, where
     * they placed it, when, the pickup date, and whether they've paid; each
     * active row has a "Mark picked up" button. Defaults to active preorders
     * sorted by pickup date (soonest first); ?status=all includes picked-up
     * and canceled. Rows are normalized to one shape so both sources render
     * in a single table.
     */
    public function preordersOverview(Request $request)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $this->businessId($request);
        $showAll = $request->input('status') === 'all';
        [$rows, $keySet, $reachable] = $this->preordersRows($business_id, $showAll);

        return view('events.preorders', [
            'preorders' => $rows,
            'keySet'    => $keySet,
            'reachable' => $reachable,
            'showAll'   => $showAll,
        ]);
    }

    /**
     * Shared row-builder behind preordersOverview — also used by
     * CustomerPickupController so listening-party + in-store preorders show
     * on the Customer Pickups page instead of a second, separate page.
     * Returns [rows, keySet, reachable].
     */
    public function preordersRows($business_id, bool $showAll): array
    {
        $events = self::load($business_id)['items'];

        // eventId => [name, streetDate] for linking each preorder back to its
        // event edit page and filling a pickup date when the snapshot is empty.
        $eventById = [];
        foreach ($events as $eid => $ev) {
            $eventById[(string) $eid] = [
                'name'       => $ev['name'] ?? '',
                'streetDate' => $ev['streetDate'] ?? null,
                'location'   => array_values(array_filter((array) ($ev['location'] ?? []))),
            ];
        }

        $keySet  = $this->erpApiKey() !== '';
        $rows = [];
        $reachable = false;

        // ---- Listening-party preorders (website bridge) ----
        if ($keySet) {
            $resp = $this->websiteApi('GET', '/erp/preorders?limit=500');
            if ($resp !== null) {
                $reachable = true;
                foreach ((array) ($resp['data'] ?? $resp['preorders'] ?? []) as $p) {
                    $status = $p['status'] ?? 'pending';
                    $active = in_array($status, ['pending', 'ready'], true);
                    // Picked-up preorders stay in the default view (shown
                    // green) so the name isn't lost; only canceled hides.
                    if (!$showAll && !$active && !($status === 'picked_up'
                        && strtotime($p['updatedAt'] ?? $p['createdAt'] ?? '') > strtotime('-30 days'))) { continue; }
                    $eid = (string) ($p['eventId'] ?? '');
                    $pickup = $p['preorderPickupDate'] ?? null;
                    if (!$pickup && isset($eventById[$eid])) {
                        $pickup = $eventById[$eid]['streetDate'];
                    }
                    $rows[] = [
                        'type'        => 'event',
                        'id'          => (string) ($p['_id'] ?? $p['id'] ?? ''),
                        'eventId'     => isset($eventById[$eid]) ? $eid : null,
                        'name'        => trim(($p['firstName'] ?? '') . ' ' . ($p['lastName'] ?? '')) ?: '—',
                        'email'       => (strpos((string) ($p['email'] ?? ''), '@noemail.nivessa.com') !== false) ? '' : (string) ($p['email'] ?? ''),
                        'phone'       => (string) ($p['phone'] ?? ''),
                        'item'        => $p['preorderTitle'] ?? '—',
                        'price'       => isset($p['preorderPrice']) && $p['preorderPrice'] !== null ? (float) $p['preorderPrice'] : null,
                        'eventName'   => $p['eventName'] ?? 'Listening party',
                        // Stored source (empty = placed at the event). When set,
                        // it's what the overview shows instead of the party name.
                        'source'      => trim((string) ($p['source'] ?? '')),
                        'sourceTag'   => 'Listening party',
                        'placed'      => $p['createdAt'] ?? null,
                        'pickup'      => $pickup,
                        'streetDate'  => $eventById[$eid]['streetDate'] ?? null,
                        // Store: the preorder's own key if the bridge sends one,
                        // else the event's store when it's at just one.
                        'location'    => (function () use ($p, $eventById, $eid) {
                            $k = strtolower((string) ($p['eventLocationKey'] ?? $p['location'] ?? ''));
                            if ($k === 'hollywood' || $k === 'pico') { return $k; }
                            $locs = array_map('strtolower', $eventById[$eid]['location'] ?? []);
                            return count($locs) === 1 ? $locs[0] : '';
                        })(),
                        'paid'        => !empty($p['paid']),
                        'paidKnown'   => true,
                        'status'      => $status,
                        'statusLabel' => str_replace('_', ' ', $status),
                        'notifiedAt'  => $p['notifiedAt'] ?? null,
                        'remindedAt'  => $p['remindedAt'] ?? null,
                        'remindedVia' => $p['remindedVia'] ?? null,
                        'giveaway'    => !empty($p['giveaway']),
                        'active'      => $active,
                    ];
                }
            }
        }

        // ---- In-store special orders (ERP `preorders` table) ----
        // Guarded: the table may not exist on a box where the migration never
        // ran, so check first rather than risk a 500 on the whole page.
        if (auth()->user()->can('preorder.view') && \Schema::hasTable('preorders')) {
            $special = \App\Preorder::where('preorders.business_id', $business_id)
                ->leftJoin('contacts', 'preorders.contact_id', '=', 'contacts.id')
                ->leftJoin('products', 'preorders.product_id', '=', 'products.id')
                ->leftJoin('variations', 'preorders.variation_id', '=', 'variations.id')
                ->select(
                    'preorders.*',
                    'contacts.name as customer_name',
                    'contacts.mobile as customer_mobile',
                    'products.name as product_name',
                    'variations.sub_sku'
                )
                ->orderByRaw('COALESCE(preorders.expected_date, preorders.order_date) asc')
                ->get();
            foreach ($special as $s) {
                $active = $s->status === 'pending';
                if (!$showAll && !$active && !($s->status === 'fulfilled'
                    && strtotime((string) $s->updated_at) > strtotime('-30 days'))) { continue; }
                // Map the special-order vocabulary onto the shared one.
                $label = $s->status === 'fulfilled' ? 'picked up'
                       : ($s->status === 'cancelled' ? 'canceled' : 'pending');
                $item = $s->product_name ?: '—';
                if ($s->sub_sku) { $item .= ' (' . $s->sub_sku . ')'; }
                if ((float) $s->quantity > 1) { $item .= ' ×' . rtrim(rtrim(number_format((float) $s->quantity, 2), '0'), '.'); }
                $rows[] = [
                    'type'        => 'special',
                    'id'          => (string) $s->id,
                    'eventId'     => null,
                    'name'        => $s->customer_name ?: '—',
                    'email'       => '',
                    'phone'       => (string) ($s->customer_mobile ?? ''),
                    'item'        => $item,
                    'price'       => null,
                    'eventName'   => null,
                    'source'      => '',
                    'sourceTag'   => 'Special order',
                    'placed'      => $s->order_date,
                    'pickup'      => $s->expected_date,
                    'paid'        => null,
                    'paidKnown'   => false,
                    'status'      => $s->status,
                    'statusLabel' => $label,
                    'active'      => $active,
                ];
            }
        }

        // Soonest pickup first; undated pickups sink to the bottom.
        usort($rows, function ($a, $b) {
            // Picked-up rows sink below everything still waiting.
            if ($a['active'] !== $b['active']) { return $a['active'] ? -1 : 1; }
            $pa = $a['pickup'] ?: '9999-12-31';
            $pb = $b['pickup'] ?: '9999-12-31';
            if ($pa !== $pb) { return strcmp($pa, $pb); }
            return strcmp((string) ($b['placed'] ?? ''), (string) ($a['placed'] ?? ''));
        });

        return [$rows, $keySet, $reachable];
    }

    /** Return to the overview keeping the Active/All filter the form carried. */
    protected function overviewRedirect(Request $request, string $key, string $msg)
    {
        // Preorders now live on the Customer Pickups page — send actions
        // taken from there back there, keeping the Active/All toggle.
        $params = $request->input('filter') === 'all' ? ['preorder_status' => 'all'] : [];
        return redirect()->action('CustomerPickupController@index', $params)->with($key, $msg);
    }

    /** Mark a listening-party preorder picked up (from the overview page). */
    public function overviewMarkEventPickedUp(Request $request, string $preorderId)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $resp = $this->websiteApi('PATCH', '/erp/preorders/' . rawurlencode($preorderId) . '/status', ['status' => 'picked_up']);
        return $resp === null
            ? $this->overviewRedirect($request, 'error', 'Could not reach the website to update the preorder.')
            : $this->overviewRedirect($request, 'status', 'Preorder marked picked up.');
    }

    /**
     * Mark a listening-party preorder ready (it's in the bin). The website
     * holds the customer's text/email until the pickup date and sends it
     * that morning, so staff can mark it early (Sarah, 2026-10-08).
     */
    public function overviewMarkEventReady(Request $request, string $preorderId)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $notifyOn = (string) $request->input('notify_on', '');
        $resp = $this->websiteApi('PATCH', '/erp/preorders/' . rawurlencode($preorderId) . '/status', [
            'status' => 'ready',
            'notifyOn' => preg_match('/^\d{4}-\d{2}-\d{2}/', $notifyOn) ? substr($notifyOn, 0, 10) : null,
            'storeLocation' => (string) $request->input('store', ''),
        ]);
        return $resp === null
            ? $this->overviewRedirect($request, 'error', 'Could not reach the website to update the preorder.')
            : $this->overviewRedirect($request, 'status', $resp['message'] ?? 'Preorder marked ready.');
    }

    /** Re-send the ready text + email to a listening-party preorder customer who hasn't come in. */
    public function overviewRemindEvent(Request $request, string $preorderId)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $resp = $this->websiteApi('POST', '/erp/preorders/' . rawurlencode($preorderId) . '/remind', []);
        if ($resp === null || ($resp['success'] ?? false) !== true) {
            return $this->overviewRedirect($request, 'error', ($resp['message'] ?? null) ?: 'Could not reach the website to send the reminder.');
        }
        return $this->overviewRedirect($request, 'status', $resp['message'] ?? 'Reminder sent.');
    }

    /** Mark a listening-party preorder as a free giveaway (label-supplied prize, not our stock). */
    public function overviewEventGiveaway(Request $request, string $preorderId)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $resp = $this->websiteApi('PATCH', '/erp/preorders/' . rawurlencode($preorderId) . '/giveaway', ['giveaway' => true]);
        if ($resp === null || ($resp['success'] ?? false) !== true) {
            return $this->overviewRedirect($request, 'error', ($resp['message'] ?? null) ?: 'Could not reach the website to update the preorder.');
        }
        return $this->overviewRedirect($request, 'status', $resp['message'] ?? 'Marked as a free giveaway.');
    }

    /** Mark an in-store special-order preorder picked up (fulfilled). */
    public function overviewMarkSpecialPickedUp(Request $request, int $id)
    {
        if (!auth()->user()->can('preorder.update')) {
            abort(403, 'Unauthorized action.');
        }
        if (\Schema::hasTable('preorders')) {
            $business_id = $this->businessId($request);
            $preorder = \App\Preorder::where('business_id', $business_id)->find($id);
            if ($preorder && $preorder->status === 'pending') {
                $preorder->status = 'fulfilled';
                $preorder->save();
            }
        }
        return $this->overviewRedirect($request, 'status', 'Special order marked picked up.');
    }

    /** Mark a listening-party preorder paid (e.g. card run on Clover). */
    public function overviewMarkEventPaid(Request $request, string $preorderId)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $resp = $this->websiteApi('PATCH', '/erp/preorders/' . rawurlencode($preorderId) . '/paid', ['paid' => true]);
        return $resp === null
            ? $this->overviewRedirect($request, 'error', 'Could not reach the website to mark it paid.')
            : $this->overviewRedirect($request, 'status', 'Preorder marked paid.');
    }

    /** Set/correct where a listening-party preorder came in (empty = at event). */
    public function overviewSetEventSource(Request $request, string $preorderId)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $source = trim((string) $request->input('source', ''));
        $resp = $this->websiteApi('PATCH', '/erp/preorders/' . rawurlencode($preorderId) . '/source', ['source' => $source]);
        return $resp === null
            ? $this->overviewRedirect($request, 'error', 'Could not reach the website to set the source.')
            : $this->overviewRedirect($request, 'status', 'Source updated.');
    }

    /**
     * Per-event RSVP count plus vinyl/CD request counts for the index list,
     * keyed by exact event name. One stats call total (not per-event). The
     * vinyl/CD numbers come from the listening-party RSVP "buying vinyl or
     * CD?" question — "both" counts toward each, mirroring the per-event
     * estimate on the edit page. Empty maps when the bridge is off/unreachable.
     */
    /**
     * RSVP buy-interest is a comma-joined multi-select ("vinyl,cassette",
     * "cd,not_sure"); legacy rows hold one value, and legacy "both" means
     * vinyl + CD. Returns [wantsVinyl, wantsCd]. Exact-match checks used to
     * skip anyone who picked more than one format.
     */
    public static function interestWants($v): array
    {
        $toks = array_map('trim', explode(',', strtolower((string) $v)));
        $both = in_array('both', $toks, true);
        return [$both || in_array('vinyl', $toks, true), $both || in_array('cd', $toks, true)];
    }

    protected function bridgeCounts(): array
    {
        $out = ['rsvps' => [], 'vinyl' => [], 'cd' => [], 'store' => []];
        if ($this->erpApiKey() === '') {
            return $out;
        }

        $statsResp = $this->websiteApi('GET', '/erp/rsvps/stats');
        $statsRows = $statsResp['data'] ?? $statsResp['stats'] ?? [];
        if (is_array($statsRows)) {
            // Key by a normalized (trim + lowercase) event name and SUM, so
            // RSVPs collected under casing variants of the same party
            // ("Madonna Listening Party" + "MADONNA listening party") count
            // together — matching what the event detail page shows.
            foreach ($statsRows as $row) {
                $name = $row['eventName'] ?? null;
                if ($name === null || $name === '') { continue; }
                $k = self::normName($name);
                // People attending (yes + their guests), summed across casing
                // variants of the same party.
                $out['rsvps'][$k] = ($out['rsvps'][$k] ?? 0) + (int) ($row['attendingCount'] ?? $row['totalAttendees'] ?? $row['totalRSVPs'] ?? 0);
                $out['vinyl'][$k] = ($out['vinyl'][$k] ?? 0) + (int) ($row['vinylRequests'] ?? 0);
                $out['cd'][$k]    = ($out['cd'][$k] ?? 0) + (int) ($row['cdRequests'] ?? 0);
                if (!isset($out['store'][$k])) {
                    $out['store'][$k] = ['hollywood' => ['vinyl' => 0, 'cd' => 0, 'attending' => 0], 'pico' => ['vinyl' => 0, 'cd' => 0, 'attending' => 0]];
                }
                $out['store'][$k]['hollywood']['vinyl'] += (int) ($row['hwVinyl'] ?? 0);
                $out['store'][$k]['hollywood']['cd']    += (int) ($row['hwCd'] ?? 0);
                $out['store'][$k]['hollywood']['attending'] += (int) ($row['hwAttending'] ?? 0);
                $out['store'][$k]['pico']['vinyl']      += (int) ($row['picoVinyl'] ?? 0);
                $out['store'][$k]['pico']['cd']         += (int) ($row['picoCd'] ?? 0);
                $out['store'][$k]['pico']['attending']  += (int) ($row['picoAttending'] ?? 0);
            }
        }

        return $out;
    }

    /**
     * Live attending/vinyl/cd/store counts for ONE event, computed from its
     * own eventId-matched RSVP list (via bridgeData(), the same call the
     * event's dashboard page uses) rather than the bulk name-matched stats
     * endpoint that bridgeCounts() above relies on. That stats endpoint can
     * lag behind real RSVPs for a given event; the per-event RSVP list is the
     * one fetched by the stable eventId, so it's the one that's always right.
     * Returns null when the bridge is unreachable (caller should keep
     * whatever it already had rather than zero it out).
     *
     * Public: ListingCommissionController's party-bonus estimate uses the
     * per-store 'attending' count to size the RSVP-scaled sales window
     * (Sarah 2026-09-25).
     */
    // Raw RSVP rows (with checkedIn / email / phone / +1s) for one event, or
    // null if the website bridge is unreachable. Used by party pay.
    public function partyBridgeRsvps(string $eventName, ?string $eventId): ?array
    {
        $bridge = $this->bridgeData($eventName, $eventId);
        if (!($bridge['ready'] ?? false)) {
            return null;
        }
        return (array) ($bridge['rsvps'] ?? []);
    }

    public function liveEventCounts(string $eventName, ?string $eventId): ?array
    {
        $bridge = $this->bridgeData($eventName, $eventId);
        if (!($bridge['ready'] ?? false)) {
            return null;
        }
        $out = [
            'attending' => 0,
            'vinyl' => 0,
            'cd' => 0,
            'store' => ['hollywood' => ['vinyl' => 0, 'cd' => 0, 'attending' => 0], 'pico' => ['vinyl' => 0, 'cd' => 0, 'attending' => 0]],
        ];
        foreach ($bridge['rsvps'] ?? [] as $r) {
            if (($r['attendance'] ?? 'yes') === 'no') { continue; }
            $guests = (int) ($r['guests'] ?? 0);
            $out['attending'] += 1 + $guests;
            $interest = $r['interestedInPurchase'] ?? null;
            [$wantsVinyl, $wantsCd] = self::interestWants($interest);
            if ($wantsVinyl) { $out['vinyl']++; }
            if ($wantsCd) { $out['cd']++; }
            $sk = $r['eventLocationKey'] ?? '';
            if ($sk === 'hollywood' || $sk === 'pico') {
                $out['store'][$sk]['attending'] += 1 + $guests;
                if ($wantsVinyl) { $out['store'][$sk]['vinyl']++; }
                if ($wantsCd) { $out['store'][$sk]['cd']++; }
            }
        }
        return $out;
    }

    /**
     * ACTUAL placed preorders per event (distinct from RSVP purchase interest,
     * which is just what guests said they'd buy). Reads the website preorder
     * records in one call and counts non-canceled ones, keyed by both event id
     * ("id:<id>") and normalized name ("nm:<name>") so callers can prefer the
     * stable id. Also splits vinyl/cd by the preorder's format when present.
     * Empty when the bridge key is off / website unreachable.
     */
    protected function placedPreorderCounts(): array
    {
        $out = [];
        if ($this->erpApiKey() === '') {
            return $out;
        }
        $resp = $this->websiteApi('GET', '/erp/preorders?limit=10000');
        $rows = $resp['data'] ?? $resp['preorders'] ?? [];
        if (!is_array($rows)) {
            return $out;
        }
        $bump = function (&$out, $key, $fmt) {
            if (!isset($out[$key])) { $out[$key] = ['count' => 0, 'vinyl' => 0, 'cd' => 0]; }
            $out[$key]['count']++;
            if (strpos($fmt, 'vinyl') !== false) { $out[$key]['vinyl']++; }
            if (strpos($fmt, 'cd') !== false) { $out[$key]['cd']++; }
        };
        foreach ($rows as $p) {
            $status = strtolower((string) ($p['status'] ?? 'pending'));
            if ($status === 'canceled' || $status === 'cancelled') { continue; }
            $fmt = strtolower((string) ($p['format'] ?? $p['preorderFormat'] ?? ''));
            $eid = (string) ($p['eventId'] ?? '');
            $enm = self::normName($p['eventName'] ?? '');
            if ($eid !== '') { $bump($out, 'id:' . $eid, $fmt); }
            if ($enm !== '') { $bump($out, 'nm:' . $enm, $fmt); }
        }
        return $out;
    }

    /**
     * Build the "what to order" shortfall list across upcoming events: per
     * store, demand (RSVP buy-interest) minus what's ordered. Non-hosting
     * stores get a baseline (stock a couple standard vinyl). Only returns
     * lines that need action.
     */
    protected function toOrderList(array $upcoming, array $storeDemand): array
    {
        $storeLabels = ['hollywood' => 'Hollywood', 'pico' => 'Pico'];
        // One entry per event (grouped), each carrying a per-store line: the
        // shortfall to order plus the typable order-note (what was ordered +
        // tracking) saved against that store on the event.
        $events = [];
        $orderableTypes = ['listening_party', 'album_release_event'];
        foreach ($upcoming as $ev) {
            if (!in_array($ev['eventType'] ?? 'listening_party', $orderableTypes, true)) { continue; }
            $k = self::normName($ev['name'] ?? '');
            $dem = $storeDemand[$k] ?? [];
            $ord = (array) ($ev['ordered'] ?? []);
            $locs = (array) ($ev['location'] ?? []);
            $notes = (array) ($ev['orderNotes'] ?? []);
            $stores = [];
            $anyActionable = false;
            foreach ($storeLabels as $sk => $slabel) {
                $hosting = in_array($sk, $locs, true);

                // A store that isn't hosting carries none of the title — show it
                // as not eligible (no fields) so it's clear it was considered.
                if (!$hosting) {
                    $stores[] = ['key' => $sk, 'label' => $slabel, 'eligible' => false];
                    continue;
                }

                $row = (array) ($ord[$sk] ?? []);
                $ordV = (int) ($row['indieVinyl'] ?? 0) + (int) ($row['stdVinyl'] ?? 0) + (int) ($row['deluxeVinyl'] ?? 0);
                $ordC = (int) ($row['stdCd'] ?? 0) + (int) ($row['deluxeCd'] ?? 0);
                $wantV = (int) ($dem[$sk]['vinyl'] ?? 0);
                $wantC = (int) ($dem[$sk]['cd'] ?? 0);

                $needs = [];
                if ($wantV > $ordV) { $needs[] = ($wantV - $ordV) . ' vinyl'; }
                if ($wantC > $ordC) { $needs[] = ($wantC - $ordC) . ' CD'; }

                // Note is stored per store as ['ordered' => ..., 'tracking' => ...].
                // Tolerate the old single-string shape (treat it as "ordered").
                $noteRaw = $notes[$sk] ?? '';
                if (is_array($noteRaw)) {
                    $ordered  = trim((string) ($noteRaw['ordered'] ?? ''));
                    $tracking = trim((string) ($noteRaw['tracking'] ?? ''));
                } else {
                    $ordered  = trim((string) $noteRaw);
                    $tracking = '';
                }
                if ($needs || $ordered !== '' || $tracking !== '') { $anyActionable = true; }

                $stores[] = [
                    'key'      => $sk,
                    'label'    => $slabel,
                    'eligible' => true,
                    'need'     => $needs ? implode(', ', $needs) : '',
                    'ordered'  => $ordered,
                    'tracking' => $tracking,
                ];
            }
            // Only list an event when a hosting store actually has something to
            // order (or an existing note) — otherwise it's not on the worklist.
            if ($anyActionable) {
                $events[] = [
                    'id'         => $ev['id'] ?? '',
                    'event'      => $ev['name'] ?? '(untitled)',
                    'date'       => $ev['date'] ?? '',
                    'streetDate' => $ev['streetDate'] ?? '',
                    'stores'     => $stores,
                ];
            }
        }
        return $events;
    }

    /** Normalize an event name for case-insensitive count matching. */
    public static function normName(?string $s): string
    {
        // Lowercase, then collapse non-breaking spaces and any run of
        // whitespace down to a single space before trimming. Event names
        // imported into the ERP pick up nbsp / double spaces, which left
        // RSVPs grouped under a name that only DIFFERED by whitespace, so the
        // per-event counts (attending, vinyl/CD) missed them even though the
        // whitespace-tolerant RSVP list showed them. Mirror that tolerance
        // here so counts and list agree.
        $s = str_replace(["\xC2\xA0", "\xE2\x80\xAF"], ' ', (string) $s); // nbsp, narrow nbsp
        $s = preg_replace('/\s+/u', ' ', $s);
        return mb_strtolower(trim((string) $s));
    }

    /**
     * Clean an event title for STORAGE (case preserved, unlike normName which
     * lowercases for matching). Turns non-breaking spaces, narrow non-breaking
     * spaces and tabs into ordinary spaces, collapses any run of whitespace to
     * one, and trims. Titles pasted or imported into the ERP carry these hidden
     * characters (e.g. "Tyla\xC2\xA0Listening Party"), which then broke
     * name-based RSVP/preorder lookups, counts and search. Applied on every
     * create/update so no event is ever stored with invisible whitespace again.
     */
    public static function cleanEventName(?string $s): string
    {
        $s = str_replace(["\xC2\xA0", "\xE2\x80\xAF", "\t"], ' ', (string) $s);
        $s = preg_replace('/\s+/u', ' ', (string) $s);
        return trim((string) $s);
    }

    /**
     * Map of event id => is-published (live on the website). The published
     * flag lives in the website's Mongo; its public /events/allEvents?all=1
     * feed returns every event (incl. unpublished) with a `published` bool.
     * Empty map on failure (column then shows "—").
     */
    protected function publishedMap(): array
    {
        $map = [];
        $raw = $this->httpGet($this->bridgeBaseUrl() . '/events/allEvents?all=1');
        if ($raw === null) {
            return $map;
        }
        try {
            $j = json_decode($raw, true);
            $list = $j['data'] ?? $j['events'] ?? (is_array($j) ? $j : []);
            if (is_array($list)) {
                foreach ($list as $e) {
                    $id = (string) ($e['id'] ?? $e['_id'] ?? '');
                    if ($id === '') { continue; }
                    $map[$id] = ($e['published'] ?? true) !== false;
                }
            }
        } catch (\Throwable $e) {
            // leave empty
        }
        return $map;
    }

    /**
     * Resolve the shared bridge key. Tries the cached config first, then the
     * live env, then reads .env from disk directly. The last step is what makes
     * this robust to a STALE CONFIG CACHE on the box: if someone added
     * ERP_API_KEY to .env but a `config:cache` build is still in place, both
     * config() and env() return empty — reading the file defeats that without
     * needing any shell command on the server. Cached for the request.
     */
    protected function erpApiKey(): string
    {
        $key = trim((string) config('constants.erp_api_key'));
        if ($key === '') {
            $key = trim((string) env('ERP_API_KEY', ''));
        }
        if ($key === '') {
            $key = $this->envFromDisk('ERP_API_KEY');
        }
        // Last resort: a key set from the ERP admin UI (events page). Lets the
        // bridge be turned on without server access, since the box .env is
        // hand-managed and we never sync it from secrets.
        if ($key === '') {
            $key = $this->bridgeKeyFromStore();
        }
        return $key;
    }

    protected function bridgeKeyStorePath(): string
    {
        return storage_path('app/events-bridge.json');
    }

    /** Read the UI-set bridge key from storage (empty if unset/corrupt). */
    protected function bridgeKeyFromStore(): string
    {
        $path = $this->bridgeKeyStorePath();
        if (!is_file($path)) {
            return '';
        }
        try {
            $j = json_decode((string) file_get_contents($path), true);
            return is_array($j) ? trim((string) ($j['erpApiKey'] ?? '')) : '';
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Probe the website bridge with the resolved key. Returns the HTTP code and
     * a coarse state so the UI can say exactly what's wrong:
     *   no_key | connected | rejected (bad/mismatched key) | unreachable.
     */
    protected function bridgeProbe(): array
    {
        $key = $this->erpApiKey();
        if ($key === '') {
            return ['state' => 'no_key', 'code' => null];
        }
        try {
            $ch = curl_init($this->bridgeBaseUrl() . '/erp/rsvps/stats');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_HTTPHEADER     => ['Accept: application/json', 'x-erp-key: ' . $key],
            ]);
            curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($code >= 200 && $code < 300) {
                return ['state' => 'connected', 'code' => $code];
            }
            if ($code === 401 || $code === 403) {
                return ['state' => 'rejected', 'code' => $code];
            }
            return ['state' => 'unreachable', 'code' => $code ?: null];
        } catch (\Throwable $e) {
            return ['state' => 'unreachable', 'code' => null];
        }
    }

    /** Resolve the website API base URL the same robust way as the key. */
    protected function bridgeBaseUrl(): string
    {
        $base = trim((string) config('constants.nivessa_api'));
        if ($base === '') {
            $base = trim((string) env('NIVESSA_API', ''));
        }
        if ($base === '') {
            $base = $this->envFromDisk('NIVESSA_API');
        }
        return rtrim($base !== '' ? $base : 'https://nivessa.com/api/v1', '/');
    }

    /** Read a single var straight out of the .env file (cache-proof fallback). */
    protected function envFromDisk(string $name): string
    {
        try {
            $path = base_path('.env');
            if (!is_readable($path)) {
                return '';
            }
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                if (strpos(ltrim($line), $name . '=') === 0) {
                    $val = trim(substr(ltrim($line), strlen($name) + 1));
                    return trim($val, "\"'");
                }
            }
        } catch (\Throwable $e) {
            // fall through
        }
        return '';
    }

    /** Fetch RSVPs (+stats) and preorders for one event from the website. */
    protected function bridgeData(string $eventName, ?string $eventId = null): array
    {
        $out = ['ready' => false, 'error' => null, 'rsvps' => [], 'stats' => null, 'preorders' => []];
        if ($eventName === '' && (string) $eventId === '') {
            return $out;
        }
        if ($this->erpApiKey() === '') {
            $out['error'] = 'not_configured';
            return $out;
        }

        // Look RSVPs/preorders up by the stable event id when we have one, so a
        // hidden non-breaking space or rename in the event title (e.g. "Tyla
        // Listening Party") can't make the name match miss records that are in
        // fact attached to this event. Name stays as the fallback for events
        // that predate ids. Stats is fetched whole and matched by name below.
        // Always send BOTH the id and the name. The website prefers the stable
        // eventId when it supports it (immune to a non-breaking space / rename
        // in the title); a website that doesn't yet know the eventId param
        // falls back to the name filter. Sending id alone would make an older
        // website ignore the (unknown) param and return EVERY RSVP - filter
        // by name too so it can never dump the whole collection.
        // Limit sits above the largest real event (biggest listening party to
        // date is under 600 RSVPs) so the list never truncates - a partial
        // list makes the "X of Y" total, per-store split and "hidden" counts
        // all read wrong.
        $params = ['limit' => 10000];
        if ($eventName !== '')            { $params['eventName'] = $eventName; }
        if ((string) $eventId !== '')     { $params['eventId'] = (string) $eventId; }
        $q = '?' . http_build_query($params);
        $rsvpResp  = $this->websiteApi('GET', '/erp/rsvps' . $q);
        $statsResp = $this->websiteApi('GET', '/erp/rsvps/stats');
        $preResp   = $this->websiteApi('GET', '/erp/preorders' . $q);

        if ($rsvpResp === null && $preResp === null) {
            $out['error'] = 'unreachable';
            return $out;
        }

        $out['ready'] = true;
        $out['rsvps'] = $rsvpResp['data'] ?? $rsvpResp['rsvps'] ?? [];
        $out['preorders'] = $preResp['data'] ?? $preResp['preorders'] ?? [];

        // Stats endpoint returns per-event rows keyed by the exact stored
        // event name. Match on the whitespace/nbsp-tolerant normalized name and
        // SUM every matching row, so RSVPs collected under casing/whitespace
        // variants of the same party count toward this event's totals (matching
        // the tolerant RSVP list above and the index cards).
        $statsRows = $statsResp['data'] ?? $statsResp['stats'] ?? [];
        if (is_array($statsRows)) {
            $target = self::normName($eventName);
            $sumKeys = [
                'totalRSVPs', 'totalGuests', 'totalAttendees', 'yesCount',
                'maybeCount', 'yesGuests', 'attendingCount', 'vinylRequests',
                'cdRequests', 'cassetteRequests', 'hwVinyl', 'hwCd', 'picoVinyl',
                'picoCd', 'hwAttending', 'picoAttending',
            ];
            $agg = null;
            foreach ($statsRows as $row) {
                if (self::normName($row['eventName'] ?? null) !== $target) {
                    continue;
                }
                if ($agg === null) {
                    $agg = $row;
                    continue;
                }
                foreach ($sumKeys as $sk) {
                    $agg[$sk] = (int) ($agg[$sk] ?? 0) + (int) ($row[$sk] ?? 0);
                }
            }
            $out['stats'] = $agg;
        }
        return $out;
    }

    /** Add a walk-in RSVP at the event (someone who didn't RSVP in advance). */
    public function rsvpAdd(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = $this->businessId($request);
        $items = self::load($business_id)['items'];
        if (!isset($items[$id])) {
            return redirect()->route('events.index')->with('error', 'Event not found.');
        }
        $event = $items[$id];

        $request->validate([
            'firstName' => 'required|string|max:100',
            'lastName'  => 'required|string|max:100',
            'email'     => 'required|email|max:191',
            'phone'     => 'nullable|string|max:40',
            'guests'    => 'nullable|integer|min:0|max:50',
            'interestedInPurchase' => 'nullable|in:vinyl,cd,both,not_sure,no',
        ], [
            'firstName.required' => 'First name is required.',
            'lastName.required'  => 'Last name is required.',
            'email.required'     => 'Email is required.',
        ]);

        $locations = array_values(array_filter((array) ($event['location'] ?? [])));
        // Tag the walk-in to the store the host is working from (their scoped
        // view sends `store`), so it shows up in that store's list — not the
        // other store's. Falls back to the event's first/only location.
        $store = strtolower((string) $request->input('store', ''));
        $eventLocationKey = (in_array($store, ['hollywood', 'pico'], true)
            && in_array($store, array_map('strval', $locations), true))
            ? $store
            : ($locations[0] ?? null);
        $payload = [
            'firstName' => trim($request->input('firstName')),
            'lastName'  => trim($request->input('lastName')),
            'email'     => trim($request->input('email')),
            'phone'     => $request->input('phone') ?: null,
            'guests'    => (int) $request->input('guests', 0),
            'attendance' => 'yes',
            'interestedInPurchase' => $request->input('interestedInPurchase') ?: null,
            'eventId'   => $event['id'] ?? null,
            'eventName' => $event['name'] ?? null,
            'eventType' => $event['eventType'] ?? null,
            'eventDate' => $event['date'] ?? null,
            'eventTime' => $event['time'] ?? null,
            'eventLocationKey' => $eventLocationKey,
            // The form sends this explicitly (hidden 0 + checkbox 1), default on.
            'checkedIn' => filter_var($request->input('checkedIn'), FILTER_VALIDATE_BOOLEAN),
        ];

        $resp = $this->websiteApi('POST', '/erp/rsvps', $payload);
        if ($resp === null) {
            return redirect()->route('events.edit', ['id' => $id])
                ->with('error', 'Could not reach the website to add the RSVP.');
        }
        return redirect()->route('events.edit', ['id' => $id])
            ->with('status', 'RSVP added for ' . $payload['firstName'] . ' ' . $payload['lastName'] . '.');
    }

    /** Toggle an RSVP's check-in state via the website bridge. */
    /** Dry run of the start-of-event check-in texts for this event. Sends nothing. */
    public function checkinTextsPreview(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        \Artisan::call('events:send-checkin-texts', ['--dry' => true, '--force' => true, '--event' => $id]);
        return response(\Artisan::output(), 200)->header('Content-Type', 'text/plain; charset=utf-8');
    }

    /**
     * Live giveaway pool (JSON) for the ERP event page's giveaway screen.
     * Everyone checked in — including walk-ins who scanned the QR and
     * self-checked-in on nivessa.com/check-in — so a giveaway can be run on
     * the spot without checking anyone in by hand (Andy, 2026-10-07).
     * Polled every few seconds while the giveaway screen is open.
     */
    public function giveawayPool(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $items = self::load($this->businessId($request))['items'];
        if (!isset($items[$id])) {
            return response()->json(['ok' => false, 'pool' => []], 404);
        }
        $event = $items[$id];
        $bridge = $this->bridgeData($event['name'] ?? '', $event['id'] ?? null);
        if (!($bridge['ready'] ?? false)) {
            return response()->json(['ok' => false, 'pool' => []]);
        }
        // Same store scope as the page. Self check-ins carry no store, so
        // they stay in whichever store's draw is running.
        $scope = (string) session('events.storeScope.' . $id, 'all');
        $pool = [];
        foreach ((array) $bridge['rsvps'] as $r) {
            $loc = (string) ($r['eventLocationKey'] ?? '');
            if ($scope !== 'all' && $loc !== '' && $loc !== $scope) { continue; }
            $em = strtolower(trim($r['email'] ?? ''));
            $nm = trim(($r['firstName'] ?? '') . ' ' . ($r['lastName'] ?? '')) ?: ($r['name'] ?? $em);
            $pkey = $em ?: $nm;
            if ($nm !== '' && !empty($r['checkedIn'])) {
                $pool[$pkey] = ['name' => $nm, 'checkedIn' => true, 'at' => $r['updatedAt'] ?? $r['createdAt'] ?? ''];
            }
            foreach (array_values(array_filter((array) ($r['additionalGuests'] ?? []))) as $gi => $g) {
                $gn = trim(($g['firstName'] ?? '') . ' ' . ($g['lastName'] ?? ''));
                if ($gn === '' || empty($g['checkedIn'])) { continue; }
                $gkey = strtolower(trim($g['email'] ?? '')) ?: ('g:' . $pkey . ':' . $gi . ':' . strtolower($gn));
                $pool[$gkey] = ['name' => $gn, 'checkedIn' => true, 'at' => $r['updatedAt'] ?? ''];
            }
        }
        $pool = array_values($pool);
        // Newest entries first so the screen can show who just joined.
        usort($pool, function ($a, $b) { return strcmp((string) $b['at'], (string) $a['at']); });
        return response()->json(['ok' => true, 'pool' => $pool]);
    }

    public function rsvpCheckIn(Request $request, string $id, string $rsvpId)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $checkedIn = filter_var($request->input('checkedIn'), FILTER_VALIDATE_BOOLEAN);
        $resp = $this->websiteApi('PATCH', '/erp/rsvps/' . rawurlencode($rsvpId) . '/check-in', ['checkedIn' => $checkedIn]);
        $msg = $resp === null ? 'Could not reach the website to update check-in.'
            : ('Check-in ' . ($checkedIn ? 'marked' : 'cleared') . '.');
        return redirect()->route('events.edit', ['id' => $id])
            ->with($resp === null ? 'error' : 'status', $msg);
    }

    /** Toggle a single additional guest's check-in (guests count + can win). */
    public function rsvpGuestCheckIn(Request $request, string $id, string $rsvpId, string $guestIndex)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $checkedIn = filter_var($request->input('checkedIn'), FILTER_VALIDATE_BOOLEAN);
        $resp = $this->websiteApi(
            'PATCH',
            '/erp/rsvps/' . rawurlencode($rsvpId) . '/guests/' . rawurlencode($guestIndex) . '/check-in',
            ['checkedIn' => $checkedIn]
        );
        $msg = $resp === null ? 'Could not reach the website to update check-in.'
            : ('Guest check-in ' . ($checkedIn ? 'marked' : 'cleared') . '.');
        return redirect()->route('events.edit', ['id' => $id])
            ->with($resp === null ? 'error' : 'status', $msg);
    }

    /**
     * Add a preorder at the event for a customer who's ordering in person.
     * Posts to the website's PUBLIC create endpoint (the same one the customer
     * form uses) so the record, the internal notify, and the POS draft-sale
     * sync all fire identically — no website-side changes needed.
     */
    public function preorderAdd(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = $this->businessId($request);
        $items = self::load($business_id)['items'];
        if (!isset($items[$id])) {
            return redirect()->route('events.index')->with('error', 'Event not found.');
        }
        $event = $items[$id];

        // No preorderEnabled gate here on purpose: staff add preorders
        // after-the-fact (someone DMs once the party's over, or for an event
        // that never had public preorders turned on). The key-gated bridge
        // create endpoint accepts a free-typed item title + price for those.

        $request->validate([
            'firstName'    => 'required|string|max:100',
            'lastName'     => 'required|string|max:100',
            'email'        => 'nullable|email|max:191',
            'phone'        => 'required|string|max:40',
            'productTitle' => 'nullable|string|max:191',
            'price'        => 'nullable|numeric|min:0',
            'source'       => 'nullable|string|max:100',
            'notes'        => 'nullable|string|max:1000',
        ], [
            'firstName.required' => 'First name is required.',
            'lastName.required'  => 'Last name is required.',
            'phone.required'     => 'Phone is required.',
        ]);

        // If the release has more than one configured version, a version must
        // be chosen so the preorder lands against the right line in "Versions
        // ordered". Events without configured versions take a free-typed item.
        $versions = array_values((array) ($event['preorderProducts'] ?? []));
        $productTitle = trim((string) $request->input('productTitle', ''));
        if (count($versions) > 1 && $productTitle === '') {
            return redirect()->route('events.edit', ['id' => $id])
                ->with('error', 'Choose which version this preorder is for.');
        }
        if (empty($versions) && $productTitle === '') {
            return redirect()->route('events.edit', ['id' => $id])
                ->with('error', 'Enter what the customer is preordering.');
        }

        // Email is optional for in-person preorders. The website's create
        // endpoint requires one, so synthesize an obvious placeholder when the
        // customer doesn't give an email — keyed on their phone so it's stable
        // and easy to spot/filter later (@noemail.nivessa.com).
        $phone = trim($request->input('phone'));
        $email = trim((string) $request->input('email', ''));
        if ($email === '') {
            $digits = preg_replace('/\D/', '', $phone);
            $email = 'walkin.' . ($digits !== '' ? $digits : 'nophone') . '@noemail.nivessa.com';
        }

        $priceRaw = $request->input('price');
        $payload = [
            'eventId'      => $event['id'] ?? null,
            'firstName'    => trim($request->input('firstName')),
            'lastName'     => trim($request->input('lastName')),
            'email'        => $email,
            'phone'        => $phone,
            'notes'        => $request->input('notes') ?: null,
            'productTitle' => $productTitle !== '' ? $productTitle : null,
            // Manual price for after-the-fact / no-configured-version events.
            // Ignored when the chosen version already carries a price.
            'price'        => ($priceRaw === null || $priceRaw === '') ? null : (float) $priceRaw,
            // Where it came in (empty = at the event). Set for DM/phone adds.
            'source'       => trim((string) $request->input('source', '')) ?: null,
            // Store the preorder is for (Sarah, 2026-11-19). Blank = the
            // website works it out from the event / the customer's RSVP.
            'store'        => in_array($request->input('store'), ['hollywood', 'pico'], true) ? $request->input('store') : null,
        ];

        // Key-gated ERP bridge create (/api/v1/erp/preorders) — staff-only, so
        // it skips the preorderEnabled gate the public form enforces and lets
        // us pass a typed item title + price for after-the-fact preorders.
        $resp = $this->websiteApi('POST', '/erp/preorders', $payload);
        if ($resp === null || empty($resp['success'])) {
            $why = is_array($resp) ? ($resp['message'] ?? '') : '';
            return redirect()->route('events.edit', ['id' => $id])
                ->with('error', 'Could not add the preorder' . ($why !== '' ? ': ' . $why : '.') . '');
        }

        // Mark paid only when the card was actually run (walk-ins paid at the
        // event). After-the-fact preorders — e.g. an Instagram DM once the
        // party's over — stay unpaid; they pay at pickup. Best-effort: a
        // failure here doesn't undo the preorder, which already saved.
        $markPaid = filter_var($request->input('markPaid'), FILTER_VALIDATE_BOOLEAN);
        $newId = $resp['data']['_id'] ?? $resp['data']['id'] ?? null;
        if ($markPaid && $newId) {
            $this->websiteApi('PATCH', '/erp/preorders/' . rawurlencode($newId) . '/paid', ['paid' => true]);
        }

        return redirect()->route('events.edit', ['id' => $id])
            ->with('status', 'Preorder added for ' . $payload['firstName'] . ' ' . $payload['lastName']
                . ($markPaid ? ' (paid at event).' : ' (unpaid — pays at pickup).'));
    }

    /** Change a preorder's status via the website bridge (fires pickup email/SMS). */
    public function preorderStatus(Request $request, string $id, string $preorderId)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $status = (string) $request->input('status');
        if (!in_array($status, ['pending', 'ready', 'picked_up', 'canceled'], true)) {
            return redirect()->route('events.edit', ['id' => $id])->with('error', 'Invalid preorder status.');
        }
        $body = ['status' => $status];
        if ($status === 'ready') {
            // Same street-date hold as the Preorders overview: pass the event's
            // street date so the website waits until that morning to text and
            // email the customer (Sarah, 2026-10-14; this page used to notify
            // right away, before the record could be picked up).
            $event = self::load($this->businessId($request))['items'][$id] ?? null;
            $street = substr((string) ($event['streetDate'] ?? ''), 0, 10);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $street)) {
                $body['notifyOn'] = $street;
            }
        }
        $resp = $this->websiteApi('PATCH', '/erp/preorders/' . rawurlencode($preorderId) . '/status', $body);
        $msg = $resp === null ? 'Could not reach the website to update the preorder.'
            : ($resp['message'] ?? ('Preorder marked ' . str_replace('_', ' ', $status) . '.'));
        return redirect()->route('events.edit', ['id' => $id])
            ->with($resp === null ? 'error' : 'status', $msg);
    }

    /**
     * RSD Requests — what customers asked us to order for a Record Store Day
     * drop, submitted on the website's RSD landing page (/rsd-black-friday).
     * Read over the website bridge (/api/v1/erp/rsd-requests); one row per
     * title with Hollywood / Pico / total counts, plus the raw request list.
     */
    public function rsdRequests(Request $request)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $event = preg_replace('/[^a-z0-9-]/', '', strtolower((string) $request->query('event', 'rsd-bf-2026'))) ?: 'rsd-bf-2026';
        $resp = $this->websiteApi('GET', '/erp/rsd-requests?event=' . rawurlencode($event));
        $data = is_array($resp['data'] ?? null) ? $resp['data'] : [];

        return view('events.rsd_requests', [
            'event'     => $event,
            'reachable' => $resp !== null,
            'keySet'    => $this->erpApiKey() !== '',
            'count'     => (int) ($data['count'] ?? 0),
            'titles'    => $data['titles'] ?? [],
            'requests'  => $data['requests'] ?? [],
        ]);
    }

    /**
     * Call the website bridge (/api/v1/erp/*) with the shared key. Returns the
     * decoded JSON array on success, or null on failure (unreachable / non-2xx).
     */
    /**
     * Event details live in the ERP feed, but nivessa.com caches /events for
     * up to 10 minutes. Ask the website to drop its caches so a save shows up
     * right away (thumbnail, description, date). Best-effort, never blocks.
     */
    protected function refreshWebsiteEvents(): void
    {
        $this->websiteApi('POST', '/erp/events/refresh', []);
    }

    protected function websiteApi(string $method, string $path, array $body = null): ?array
    {
        $base = $this->bridgeBaseUrl();
        $key  = $this->erpApiKey();
        if ($key === '') {
            return null;
        }
        try {
            $ch = curl_init($base . $path);
            $headers = ['Accept: application/json', 'x-erp-key: ' . $key];
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_CUSTOMREQUEST  => $method,
            ]);
            if ($body !== null) {
                $headers[] = 'Content-Type: application/json';
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
            }
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            $raw  = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($raw === false || $code < 200 || $code >= 300) {
                return null;
            }
            $decoded = json_decode((string) $raw, true);
            return is_array($decoded) ? $decoded : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    // --------------------------------------------------------------------
    // Mutations
    // --------------------------------------------------------------------

    /** Stores we can order to, and the SKU lines tracked per store. */
    public static function orderStores(): array
    {
        return ['hollywood' => 'Hollywood', 'pico' => 'Pico'];
    }
    public static function orderSkus(): array
    {
        return [
            'indieVinyl'  => 'Indie vinyl',
            'stdVinyl'    => 'Standard vinyl',
            'deluxeVinyl' => 'Deluxe vinyl',
            'cassette'    => 'Cassette',
            'stdCd'       => 'Standard CD',
            'deluxeCd'    => 'Deluxe CD',
        ];
    }

    /** Normalize the per-store ordered matrix from request/stored input. */
    public static function cleanOrdered(array $in): array
    {
        $out = [];
        foreach (array_keys(self::orderStores()) as $store) {
            $row = (array) ($in[$store] ?? []);
            $clean = [];
            foreach (array_keys(self::orderSkus()) as $sku) {
                $v = $row[$sku] ?? null;
                $clean[$sku] = ($v === '' || $v === null) ? null : max(0, (int) $v);
            }
            $out[$store] = $clean;
        }
        return $out;
    }

    /** True when an ordered matrix holds no quantities (all blank/null/zero). */
    public static function orderedIsEmpty(array $ordered): bool
    {
        foreach ($ordered as $row) {
            foreach ((array) $row as $v) {
                if ($v !== null && $v !== '' && (int) $v > 0) {
                    return false;
                }
            }
        }
        return true;
    }

    protected function validatedFields(Request $request): array
    {
        $request->validate([
            'name'        => 'required|string|max:191',
            'date'        => 'required|date',
            'time'        => 'required|string|max:20',
            'eventType'   => 'required|string|max:60',
            'description' => 'nullable|string|max:8000',
            'endTime'     => 'nullable|string|max:20',
            'genre'       => 'nullable|string|max:60',
            'image'       => 'nullable|string|max:1000',
            'artistSoundsLike' => 'nullable|string|max:191',
            'locationDetail'   => 'nullable|string|max:20',
            'streetDate'       => 'nullable|date',
        ], [
            'name.required' => 'Event name is required.',
            'date.required' => 'Pick an event date.',
            'time.required' => 'Pick a start time.',
        ]);

        $location = (array) $request->input('location', []);
        $location = array_values(array_intersect($location, ['hollywood', 'pico']));

        $genre = $request->input('genre');
        $genre = ($genre === '' || $genre === null) ? null : $genre;

        $locationDetail = $request->input('locationDetail');
        $locationDetail = ($locationDetail === '' || $locationDetail === null) ? null : $locationDetail;

        $endTime = trim((string) $request->input('endTime', ''));

        $preorderEnabled = filter_var($request->input('preorderEnabled'), FILTER_VALIDATE_BOOLEAN);

        // Per-store "what we ordered": { hollywood|pico => { indieVinyl, stdVinyl,
        // deluxeVinyl, stdCd, deluxeCd } }. Blank -> null so empty stays empty.
        $ordered = self::cleanOrdered((array) $request->input('ordered', []));

        // Preorder products: a list of { title, price } the customer chooses
        // from. preorderTitle/preorderPrice are kept = the first product for
        // back-compat with the single-product customer flow.
        $preorderProducts = [];
        $validFormats = array_keys(self::orderSkus());
        foreach ((array) $request->input('preorderProducts', []) as $row) {
            $title = trim((string) ($row['title'] ?? ''));
            if ($title === '') { continue; }
            $price = (isset($row['price']) && $row['price'] !== '') ? round((float) $row['price'], 2) : null;
            $fmt = (string) ($row['format'] ?? '');
            $fmt = in_array($fmt, $validFormats, true) ? $fmt : null;
            $preorderProducts[] = ['title' => $title, 'price' => $price, 'format' => $fmt];
        }

        return [
            'name'             => self::cleanEventName($request->input('name')),
            'eventType'        => $request->input('eventType'),
            'genre'            => $genre,
            'artistSoundsLike' => trim((string) $request->input('artistSoundsLike', '')),
            'date'             => $request->input('date'),
            'time'             => trim($request->input('time')),
            'endTime'          => $endTime !== '' ? $endTime : null,
            'streetDate'       => $request->input('streetDate') ?: null,
            'ordered'          => $ordered,
            'description'      => trim((string) $request->input('description', '')),
            'image'            => trim((string) $request->input('image', '')) ?: null,
            'location'         => $location,
            'locationDetail'   => $locationDetail,
            'preorderEnabled'  => $preorderEnabled,
            'preorderProducts' => $preorderEnabled ? $preorderProducts : [],
            'preorderTitle'    => $preorderEnabled ? (string) ($preorderProducts[0]['title'] ?? '') : '',
            'preorderPrice'    => $preorderEnabled ? ($preorderProducts[0]['price'] ?? null) : null,
            // Pickup date is always the event's street date.
            'preorderPickupDate' => $preorderEnabled ? ($request->input('streetDate') ?: null) : null,
            'preorderNote'     => $preorderEnabled ? trim((string) $request->input('preorderNote', '')) : '',
            // Hide the preorder column + add buttons on this event's RSVP page
            // (for events where we ring sales at the door, not preorders).
            'hidePreorders'    => filter_var($request->input('hidePreorders'), FILTER_VALIDATE_BOOLEAN),
        ];
    }

    public function store(Request $request)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = $this->businessId($request);
        $fields = $this->validatedFields($request);

        $data = self::load($business_id);
        $id = 'evt_' . date('YmdHis') . '_' . substr(md5(uniqid('', true)), 0, 6);

        $data['items'][$id] = array_merge($fields, [
            'id'            => $id,
            'prepChecklist' => new \stdClass(),
            'prepDetails'   => new \stdClass(),
            'createdBy'     => $this->actorName(),
            'lastModifiedBy' => $this->actorName(),
            'createdAt'     => date('c'),
            'updatedAt'     => date('c'),
            'source'        => 'erp',
        ]);

        self::save($business_id, $data);
        $this->refreshWebsiteEvents();

        return redirect()->route('events.edit', ['id' => $id])
            ->with('status', 'Event "' . $fields['name'] . '" created.');
    }

    public function update(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = $this->businessId($request);
        $data = self::load($business_id);
        if (!isset($data['items'][$id])) {
            return redirect()->route('events.index')->with('error', 'Event not found.');
        }

        $fields = $this->validatedFields($request);
        self::snapshot($business_id, $data, 'events-update');

        $data['items'][$id] = array_merge($data['items'][$id], $fields, [
            'id'             => $id,
            'lastModifiedBy' => $this->actorName(),
            'updatedAt'      => date('c'),
        ]);

        self::save($business_id, $data);
        $this->refreshWebsiteEvents();

        return redirect()->route('events.edit', ['id' => $id])
            ->with('status', 'Saved.');
    }

    /**
     * Save (or clear) the bridge key from the events admin UI, then probe the
     * website so the user gets an immediate connected/rejected verdict. Stored
     * in storage/app (writable, survives deploys) since the box .env is
     * hand-managed and we never sync it from secrets.
     */
    public function bridgeKeySave(Request $request)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $request->validate(['erp_api_key' => 'nullable|string|max:255']);
        $key = trim((string) $request->input('erp_api_key', ''));
        // Tolerate pasting the whole .env line ("ERP_API_KEY=...") or surrounding
        // quotes — store just the value so it matches the website's key.
        if (stripos($key, 'ERP_API_KEY=') === 0) {
            $key = substr($key, strlen('ERP_API_KEY='));
        }
        $key = trim($key, " \t\"'");
        $path = $this->bridgeKeyStorePath();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        if ($key === '') {
            @unlink($path);
            return redirect()->back()->with('status', 'Bridge key cleared.');
        }

        $tmp = $path . '.tmp';
        file_put_contents($tmp, json_encode(
            ['erpApiKey' => $key, 'updatedBy' => $this->actorName(), 'updatedAt' => date('c')],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        ));
        @rename($tmp, $path);

        $probe = $this->bridgeProbe();
        if ($probe['state'] === 'connected') {
            return redirect()->back()
                ->with('status', 'Bridge connected — RSVPs and preorders now load inside the ERP.');
        }
        if ($probe['state'] === 'rejected') {
            return redirect()->back()
                ->with('error', 'Key saved, but the website rejected it (HTTP ' . ($probe['code'] ?? '?') . '). It must match the website\'s ERP_API_KEY exactly.');
        }
        return redirect()->back()
            ->with('error', 'Key saved, but the website was unreachable' . ($probe['code'] ? ' (HTTP ' . $probe['code'] . ')' : '') . '. Check the NIVESSA_API URL.');
    }

    /**
     * One-time load of what we ordered, parsed from the 6/23 Hollywood + Pico
     * distributor sheets, into each event's per-store ordered matrix. Matches
     * events by name keyword. Snapshotted + undoable. Idempotent (re-running
     * sets the same values).
     */
    /** What we ordered from the 6/23 sheets: keyword => [ store => [ sku => qty ] ]. */
    public static function orderSeedMap(): array
    {
        return [
            'madonna'    => ['hollywood' => ['indieVinyl' => 20, 'deluxeVinyl' => 8, 'stdVinyl' => 2, 'deluxeCd' => 2, 'stdCd' => 4], 'pico' => ['indieVinyl' => 2, 'deluxeVinyl' => 1, 'stdCd' => 2]],
            'gracie'     => ['hollywood' => ['indieVinyl' => 20, 'stdVinyl' => 5, 'stdCd' => 5], 'pico' => ['indieVinyl' => 10, 'stdVinyl' => 2, 'stdCd' => 3]],
            'heated'     => ['hollywood' => ['stdVinyl' => 11, 'stdCd' => 5], 'pico' => ['stdVinyl' => 11, 'stdCd' => 6]],
            'jack white' => ['hollywood' => ['indieVinyl' => 8, 'stdVinyl' => 2, 'cassette' => 1, 'stdCd' => 1], 'pico' => ['indieVinyl' => 4, 'stdVinyl' => 2, 'cassette' => 1, 'stdCd' => 1]],
        ];
    }

    /** Street dates per event (from the distributor sheets), keyword => Y-m-d. */
    public static function streetDateSeedMap(): array
    {
        return [
            'madonna'    => '2026-07-03',
            'heated'     => '2026-07-10',
            'jack white' => '2026-07-10',
            'gracie'     => '2026-07-17',
        ];
    }

    /**
     * Preorder products per event = the versions we ordered (name + format).
     * Prices left null on purpose — those are retail and get set by hand, not
     * guessed from the distributor cost sheet.
     */
    public static function preorderProductsSeed(): array
    {
        return [
            'madonna' => [
                ['title' => 'Confessions II — White Vinyl / Alt Cover (Indie)', 'format' => 'indieVinyl', 'price' => 30],
                ['title' => 'Confessions II — Translucent Pink 2LP (Deluxe)', 'format' => 'deluxeVinyl', 'price' => 45],
                ['title' => 'Confessions II — Translucent Red 2LP', 'format' => 'stdVinyl', 'price' => 30],
                ['title' => 'Confessions II — CD', 'format' => 'stdCd', 'price' => 15],
                ['title' => 'Confessions II — Premium 2CD / Photobook', 'format' => 'deluxeCd', 'price' => 35],
            ],
            'heated' => [
                ['title' => 'Heated Rivalry (OST) — 2LP', 'format' => 'stdVinyl', 'price' => 57],
                ['title' => 'Heated Rivalry (OST) — 2CD', 'format' => 'stdCd', 'price' => 27],
            ],
            'jack white' => [
                ['title' => 'Frozen Charlotte — Solid Blue Vinyl (Indie)', 'format' => 'indieVinyl', 'price' => 27],
                ['title' => 'Frozen Charlotte — Standard LP', 'format' => 'stdVinyl', 'price' => 26],
                ['title' => 'Frozen Charlotte — Cassette', 'format' => 'cassette', 'price' => 13],
                ['title' => 'Frozen Charlotte — CD', 'format' => 'stdCd', 'price' => 15],
            ],
            'gracie' => [
                ['title' => 'Daughter From Hell — Cobalt 2LP (Indie)', 'format' => 'indieVinyl', 'price' => 49],
                ['title' => 'Daughter From Hell — Standard 2LP', 'format' => 'stdVinyl', 'price' => 49],
                ['title' => 'Daughter From Hell — CD', 'format' => 'stdCd', 'price' => 19],
            ],
        ];
    }

    /** Apply the order + street-date seed to one business's store; returns events updated. */
    public static function applyOrderSeed(int $business_id): int
    {
        $data = self::load($business_id);
        $seed = self::orderSeedMap();
        $streets = self::streetDateSeedMap();
        $preorderSeed = self::preorderProductsSeed();
        $matched = 0;
        $snapshotted = false;
        foreach ($data['items'] as $id => $ev) {
            $name = mb_strtolower((string) ($ev['name'] ?? ''));
            foreach ($seed as $kw => $stores) {
                if (mb_strpos($name, $kw) === false) {
                    continue;
                }
                // Everything below seeds ONLY when the event doesn't already
                // have that value. This runs on every deploy, so it must never
                // overwrite an edit Sarah made in the ERP (e.g. changing what we
                // ordered). Snapshot + count only when we actually change data.
                $changed = false;

                // Ordered matrix: seed only if the event has no quantities yet.
                if (self::orderedIsEmpty((array) ($ev['ordered'] ?? []))) {
                    $data['items'][$id]['ordered'] = self::cleanOrdered($stores);
                    $changed = true;
                }
                // Street date: seed only if unset.
                if (!empty($streets[$kw]) && empty($ev['streetDate'])) {
                    $data['items'][$id]['streetDate'] = $streets[$kw];
                    $changed = true;
                }
                // Version list: seed only when none exists yet. Never touch
                // preorderEnabled or overwrite an existing products list.
                if (isset($preorderSeed[$kw]) && empty((array) ($ev['preorderProducts'] ?? []))) {
                    $data['items'][$id]['preorderProducts'] = $preorderSeed[$kw];
                    $changed = true;
                }

                if ($changed) {
                    if (!$snapshotted) {
                        self::snapshot($business_id, $data, 'events-seed-orders');
                        $snapshotted = true;
                    }
                    $data['items'][$id]['updatedAt'] = date('c');
                    $matched++;
                }
                break;
            }
        }
        if ($matched) {
            self::save($business_id, $data);
        }
        return $matched;
    }

    public function seedOrders(Request $request)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $matched = self::applyOrderSeed($this->businessId($request));
        return redirect()->route('events.index')
            ->with('status', "Loaded distributor orders into {$matched} event(s). Undo from Admin Action History.");
    }

    public function destroy(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = $this->businessId($request);
        $data = self::load($business_id);
        if (!isset($data['items'][$id])) {
            return redirect()->route('events.index')->with('error', 'Event not found.');
        }
        $name = $data['items'][$id]['name'] ?? 'event';
        self::snapshot($business_id, $data, 'events-delete');
        unset($data['items'][$id]);
        self::save($business_id, $data);
        $this->refreshWebsiteEvents();

        return redirect()->route('events.index')->with('status', 'Deleted "' . $name . '".');
    }

    /**
     * One-time tidy: drop the sub-location detail (e.g. "Stage") from every
     * listening-party event so they read just "Hollywood" / "Pico". Snapshots
     * first so it's undoable from Admin Action History.
     */
    public function tidyLocations(Request $request)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = $this->businessId($request);
        $data = self::load($business_id);

        $targets = [];
        foreach ($data['items'] as $id => $ev) {
            if (($ev['eventType'] ?? '') === 'listening_party' && !empty($ev['locationDetail'])) {
                $targets[] = $id;
            }
        }
        if (empty($targets)) {
            return redirect()->route('events.index')->with('status', 'No listening parties had a sub-location to clear.');
        }

        self::snapshot($business_id, $data, 'events-tidy-locations');
        $now = date('c');
        foreach ($targets as $id) {
            $data['items'][$id]['locationDetail'] = null;
            $data['items'][$id]['updatedAt'] = $now;
        }
        self::save($business_id, $data);

        $n = count($targets);
        return redirect()->route('events.index')
            ->with('status', "Cleared the sub-location on {$n} listening part" . ($n === 1 ? 'y' : 'ies') . '. Undo from Admin Action History.');
    }

    /**
     * Update the prep checklist item state and/or prep details for one event.
     * Merges so a partial update never clobbers other items. Used both by the
     * inline checklist toggles and the host/link/box detail form.
     */
    public function updatePrep(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = $this->businessId($request);
        $data = self::load($business_id);
        if (!isset($data['items'][$id])) {
            return redirect()->route('events.index')->with('error', 'Event not found.');
        }

        $ev = $data['items'][$id];
        $checklist = (array) ($ev['prepChecklist'] ?? []);
        $details   = (array) ($ev['prepDetails'] ?? []);

        $now = date('c');
        $actor = $this->actorName();

        // Checklist: only known item ids; merge per-item.
        $validIds = array_column(self::prepItems(), 'id');
        $incoming = (array) $request->input('checklist', []);
        foreach ($incoming as $itemId => $val) {
            if (!in_array($itemId, $validIds, true)) {
                continue;
            }
            $prev = (array) ($checklist[$itemId] ?? []);
            $checklist[$itemId] = [
                'done'      => filter_var($val['done'] ?? ($prev['done'] ?? false), FILTER_VALIDATE_BOOLEAN),
                'note'      => mb_substr(trim((string) ($val['note'] ?? ($prev['note'] ?? ''))), 0, 2000),
                'updatedBy' => $actor,
                'updatedAt' => $now,
            ];
        }

        // Details: only the known keys. eventHostHollywood/eventHostPico hold
        // the per-store event lead when a party runs at both stores.
        $incomingDetails = (array) $request->input('details', []);
        foreach (['eventHost', 'eventHostHollywood', 'eventHostPico', 'eventLink', 'boxTracking', 'boxLocation', 'staffInstructions'] as $k) {
            if (array_key_exists($k, $incomingDetails)) {
                // Staff instructions are a full run-of-show, so they get more room.
                $max = $k === 'staffInstructions' ? 6000 : 2000;
                $details[$k] = mb_substr(trim((string) $incomingDetails[$k]), 0, $max);
            }
        }
        if (!empty($incomingDetails)) {
            $details['updatedBy'] = $actor;
            $details['updatedAt'] = $now;
        }

        $data['items'][$id]['prepChecklist'] = $checklist ?: new \stdClass();
        $data['items'][$id]['prepDetails']   = $details ?: new \stdClass();
        $data['items'][$id]['updatedAt']     = $now;

        self::save($business_id, $data);

        return redirect()->route('events.edit', ['id' => $id])->with('status', 'Prep updated.');
    }

    /**
     * Save the per-store order notes on the "What to order" list — a free-text
     * jot of what was ordered for each store and the tracking number. Stored on
     * the event JSON as orderNotes => ['hollywood' => '...', 'pico' => '...'].
     */
    public function orderNotesSave(Request $request, string $id)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = $this->businessId($request);
        $data = self::load($business_id);
        if (!isset($data['items'][$id])) {
            return redirect()->route('events.index')->with('error', 'Event not found.');
        }

        $notes = (array) ($data['items'][$id]['orderNotes'] ?? []);
        $incoming = (array) $request->input('note', []);
        foreach (['hollywood', 'pico'] as $sk) {
            if (!array_key_exists($sk, $incoming)) {
                continue;
            }
            $row = (array) $incoming[$sk];
            $ordered  = mb_substr(trim((string) ($row['ordered'] ?? '')), 0, 2000);
            $tracking = mb_substr(trim((string) ($row['tracking'] ?? '')), 0, 500);
            // Drop the entry entirely when both fields are blank.
            if ($ordered === '' && $tracking === '') {
                unset($notes[$sk]);
            } else {
                $notes[$sk] = ['ordered' => $ordered, 'tracking' => $tracking];
            }
        }

        $data['items'][$id]['orderNotes'] = $notes ?: new \stdClass();
        $data['items'][$id]['updatedAt']  = date('c');

        self::save($business_id, $data);

        return redirect()->route('events.index')->with('status', 'Order notes saved.');
    }

    /**
     * One-time / refresh import: pull every event from the live nivessa.com
     * feed into the ERP store so the ERP starts fully populated. Event detail
     * fields are taken from the website; existing local PREP edits are
     * preserved (we never clobber prep progress entered in the ERP).
     */
    public function import(Request $request)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = $this->businessId($request);

        $raw = $this->httpGet(self::WEBSITE_FEED);
        if ($raw === null) {
            return redirect()->route('events.index')->with('error', 'Could not reach nivessa.com to import events.');
        }
        $decoded = json_decode($raw, true);
        // Feed may be {events:[...]} or a bare array.
        $list = $decoded['events'] ?? $decoded['data'] ?? (is_array($decoded) ? $decoded : []);
        if (!is_array($list) || empty($list)) {
            return redirect()->route('events.index')->with('error', 'No events found in the website feed.');
        }

        $data = self::load($business_id);
        self::snapshot($business_id, $data, 'events-import');

        $imported = 0;
        foreach ($list as $e) {
            if (!is_array($e)) {
                continue;
            }
            $id = (string) ($e['_id'] ?? $e['id'] ?? '');
            if ($id === '') {
                continue;
            }

            $existing = $data['items'][$id] ?? [];

            // Prefer website prep if the local copy has none; otherwise keep
            // local edits (ERP becomes the place people work the checklist).
            $prepChecklist = $existing['prepChecklist'] ?? null;
            if (empty((array) $prepChecklist)) {
                $prepChecklist = $e['prepChecklist'] ?? null;
            }
            $prepDetails = $existing['prepDetails'] ?? null;
            if (empty((array) $prepDetails)) {
                $prepDetails = $e['prepDetails'] ?? null;
            }

            $data['items'][$id] = [
                'id'               => $id,
                'name'             => (string) ($e['name'] ?? ''),
                'eventType'        => (string) ($e['eventType'] ?? 'listening_party'),
                'genre'            => $e['genre'] ?? null,
                'artistSoundsLike' => (string) ($e['artistSoundsLike'] ?? ''),
                'date'             => (string) ($e['date'] ?? ''),
                'time'             => (string) ($e['time'] ?? ''),
                'endTime'          => $e['endTime'] ?? null,
                // ERP-only fields; the website feed doesn't carry them, so keep
                // anything entered here rather than wiping it on import.
                'streetDate'       => $existing['streetDate'] ?? ($e['streetDate'] ?? null),
                'ordered'          => self::cleanOrdered((array) ($existing['ordered'] ?? $e['ordered'] ?? [])),
                'description'      => (string) ($e['description'] ?? ''),
                'image'            => $e['image'] ?? null,
                'location'         => array_values(array_intersect((array) ($e['location'] ?? []), ['hollywood', 'pico'])),
                'locationDetail'   => $e['locationDetail'] ?? null,
                // Preorder settings are ERP-owned now (ERP is the source of
                // truth). For an event that already exists here, KEEP the local
                // values so a re-import never reverts a preorder Sarah enabled.
                'preorderEnabled'  => array_key_exists('preorderEnabled', $existing)
                    ? filter_var($existing['preorderEnabled'], FILTER_VALIDATE_BOOLEAN)
                    : filter_var($e['preorderEnabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'preorderProducts' => array_values((array) ($existing['preorderProducts'] ?? $e['preorderProducts'] ?? [])),
                'preorderTitle'    => array_key_exists('preorderTitle', $existing) ? (string) $existing['preorderTitle'] : (string) ($e['preorderTitle'] ?? ''),
                'preorderPrice'    => array_key_exists('preorderPrice', $existing)
                    ? ($existing['preorderPrice'] !== null ? round((float) $existing['preorderPrice'], 2) : null)
                    : (isset($e['preorderPrice']) && $e['preorderPrice'] !== null ? round((float) $e['preorderPrice'], 2) : null),
                'preorderPickupDate' => array_key_exists('preorderPickupDate', $existing) ? $existing['preorderPickupDate'] : ($e['preorderPickupDate'] ?? null),
                'preorderNote'     => array_key_exists('preorderNote', $existing) ? (string) $existing['preorderNote'] : (string) ($e['preorderNote'] ?? ''),
                // ERP-owned: keep the local "hide preorders" choice on re-import.
                'hidePreorders'    => array_key_exists('hidePreorders', $existing)
                    ? filter_var($existing['hidePreorders'], FILTER_VALIDATE_BOOLEAN)
                    : filter_var($e['hidePreorders'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'prepChecklist'    => $prepChecklist ?: new \stdClass(),
                'prepDetails'      => $prepDetails ?: new \stdClass(),
                'createdBy'        => $existing['createdBy'] ?? ($e['createdBy'] ?? 'website'),
                'lastModifiedBy'   => $existing['lastModifiedBy'] ?? ($e['lastModifiedBy'] ?? 'website'),
                'createdAt'        => $existing['createdAt'] ?? ($e['createdAt'] ?? date('c')),
                'updatedAt'        => date('c'),
                'source'           => $existing['source'] ?? 'website',
            ];
            $imported++;
        }

        self::save($business_id, $data);
        $this->refreshWebsiteEvents();

        return redirect()->route('events.index')
            ->with('status', "Imported {$imported} event" . ($imported === 1 ? '' : 's') . ' from nivessa.com.');
    }

    /**
     * PUBLIC read endpoint for the website (no auth). Lives OFF the /api/
     * path because nginx hijacks /api/*. Returns all events across the single
     * tenant's sidecar file(s) as a flat array.
     */
    public function publicFeed(Request $request)
    {
        $items = [];
        foreach (glob(storage_path('app/events-*.json')) ?: [] as $file) {
            try {
                $json = json_decode((string) file_get_contents($file), true);
                if (is_array($json) && isset($json['items']) && is_array($json['items'])) {
                    foreach ($json['items'] as $it) {
                        // Private basement rental: staff see it, the website doesn't.
                        if (!empty($it['private'])) { continue; }
                        // Public feed: drop internal staff-only fields (11/15/26 audit).
                        unset($it['createdBy'], $it['lastModifiedBy'], $it['posSaleId']);
                        if (isset($it['prepDetails']) && is_array($it['prepDetails'])) {
                            unset($it['prepDetails']['staffInstructions']);
                        }
                        $items[] = $it;
                    }
                }
            } catch (\Throwable $e) {
                // skip unreadable file
            }
        }

        // Newest event date first, mirroring the website's ordering.
        usort($items, fn($a, $b) => strcmp(($b['date'] ?? '') . ($b['time'] ?? ''), ($a['date'] ?? '') . ($a['time'] ?? '')));

        return response()->json(['events' => $items], 200, [
            'Access-Control-Allow-Origin' => '*',
            'Cache-Control' => 'public, max-age=30',
        ], JSON_UNESCAPED_SLASHES);
    }

    /** Tiny curl GET (older Laravel — no Http facade). */
    protected function httpGet(string $url): ?string
    {
        try {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 20,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            ]);
            $body = curl_exec($ch);
            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($body === false || $code >= 400) {
                return null;
            }
            return (string) $body;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * eventId => featured POS product id, read from the website's public
     * allEvents feed (the ERP event JSON stores preorder titles only, not the
     * POS product id the customer picker resolved on nivessa.com). Same feed +
     * pattern as publishedMap(); empty on failure so the report degrades to
     * "no featured record" rather than breaking. product ids here are
     * UltimatePOS ids that line up with transaction_sell_lines.product_id.
     */
    protected function featuredProductMap(): array
    {
        $map = [];
        $raw = $this->httpGet($this->bridgeBaseUrl() . '/events/allEvents?all=1');
        if ($raw === null) {
            return $map;
        }
        try {
            $j = json_decode($raw, true);
            $list = $j['data'] ?? $j['events'] ?? (is_array($j) ? $j : []);
            if (is_array($list)) {
                foreach ($list as $e) {
                    $id = (string) ($e['id'] ?? $e['_id'] ?? '');
                    if ($id === '') { continue; }
                    $pid = (int) ($e['preorderPosProductId'] ?? 0);
                    if ($pid > 0) { $map[$id] = $pid; }
                }
            }
        } catch (\Throwable $e) {
            // leave empty
        }
        return $map;
    }

    /**
     * Line-level POS sales for the given LA dates, so the report can split each
     * party's own hours from the rest of the store's day. Returns
     * lookup[date] = [ ['tm'(seconds since midnight),'loc'(name lower),'product_id',
     * 'name','units','revenue'], ... ]. Mirrors the recent-sales-feed pool
     * (SellPosController@recentSalesFeed): final 'sell', no xlsx import_source,
     * Whatnot excluded, top-level sell lines only. transaction_date is LA-local,
     * so DATE()/TIME() give the LA day/clock-time. Graceful-empty on any error.
     */
    protected function salesLinesByDate(int $business_id, array $dates): array
    {
        $lookup = [];
        $dates = array_values(array_unique(array_filter(array_map('strval', $dates))));
        if (empty($dates)) {
            return $lookup;
        }
        try {
            $rows = \DB::table('transactions as t')
                ->join('transaction_sell_lines as tsl', function ($j) {
                    $j->on('tsl.transaction_id', '=', 't.id')
                      ->whereNull('tsl.parent_sell_line_id');
                })
                ->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')
                ->leftJoin('products as p', 'p.id', '=', 'tsl.product_id')
                ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
                ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
                ->where('t.business_id', $business_id)
                ->where('t.type', 'sell')
                ->where('t.status', 'final')
                ->whereNull('t.import_source')
                ->where(function ($q) {
                    $q->where('t.is_whatnot', 0)->orWhereNull('t.is_whatnot');
                })
                // Keep manual lines (product_id NULL) - cashiers ring some
                // records (e.g. books like Heated Rivalry) as manual sales, and
                // those are exactly the party-driven sales we want to catch.
                ->whereIn(\DB::raw('DATE(t.transaction_date)'), $dates)
                ->limit(50000)
                ->select(
                    \DB::raw('DATE(t.transaction_date) as d'),
                    \DB::raw('TIME_TO_SEC(TIME(t.transaction_date)) as tm'),
                    'bl.name as location_name',
                    'tsl.product_id',
                    \DB::raw("COALESCE(NULLIF(tsl.product_name, ''), p.name) as pname"),
                    \DB::raw("TRIM(CONCAT(COALESCE(c.name, ''), ' ', COALESCE(sc.name, ''))) as cat"),
                    'tsl.quantity as qty',
                    \DB::raw('(tsl.quantity * COALESCE(NULLIF(tsl.unit_price_inc_tax, 0), tsl.unit_price)) as revenue')
                )
                ->get();
            foreach ($rows as $r) {
                $d = (string) $r->d;
                $lookup[$d][] = [
                    'tm'         => (int) $r->tm,
                    'loc'        => mb_strtolower(trim((string) ($r->location_name ?? ''))),
                    'product_id' => (int) $r->product_id,
                    'name'       => trim((string) ($r->pname ?? '')) ?: ('Product #' . (int) $r->product_id),
                    'cat'        => (string) ($r->cat ?? ''),
                    'units'      => (float) $r->qty,
                    'revenue'    => round((float) $r->revenue, 2),
                ];
            }
        } catch (\Throwable $e) {
            // graceful-empty
        }
        return $lookup;
    }

    /**
     * Purchase-order lines in a date range, so we can estimate what was ordered
     * for a party from real purchasing data (used only when an event has no
     * hand-entered order matrix). Returns a flat list: ['d','loc','name','cat',
     * 'qty']. type = purchase_order (what we ordered, any status). Graceful-empty.
     */
    protected function purchaseLinesByRange(int $business_id, string $from, string $to): array
    {
        $out = [];
        if ($from === '' || $to === '') {
            return $out;
        }
        try {
            $rows = \DB::table('transactions as t')
                ->join('purchase_lines as pl', 'pl.transaction_id', '=', 't.id')
                ->leftJoin('business_locations as bl', 'bl.id', '=', 't.location_id')
                ->leftJoin('products as p', 'p.id', '=', 'pl.product_id')
                ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
                ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
                ->where('t.business_id', $business_id)
                ->where('t.type', 'purchase_order')
                ->whereNotNull('pl.product_id')
                ->whereDate('t.transaction_date', '>=', $from)
                ->whereDate('t.transaction_date', '<=', $to)
                ->limit(50000)
                ->select(
                    \DB::raw('DATE(t.transaction_date) as d'),
                    'bl.name as location_name',
                    \DB::raw("COALESCE(p.name, '') as pname"),
                    \DB::raw("TRIM(CONCAT(COALESCE(c.name, ''), ' ', COALESCE(sc.name, ''))) as cat"),
                    'pl.quantity as qty'
                )
                ->get();
            foreach ($rows as $r) {
                $out[] = [
                    'd'    => (string) $r->d,
                    'loc'  => mb_strtolower(trim((string) ($r->location_name ?? ''))),
                    'name' => (string) ($r->pname ?? ''),
                    'cat'  => (string) ($r->cat ?? ''),
                    'qty'  => (float) $r->qty,
                ];
            }
        } catch (\Throwable $e) {
            // graceful-empty
        }
        return $out;
    }

    /** Bucket a product into a format from its category (falls back to name). */
    protected static function formatOf(string $category, string $name): string
    {
        $s = mb_strtolower($category . ' ' . $name);
        if (strpos($s, 'vinyl') !== false || preg_match('/\blps?\b/', $s) || strpos($s, '7"') !== false || strpos($s, '45 rpm') !== false) {
            return 'Vinyl';
        }
        if (preg_match('/\bcds?\b/', $s) || strpos($s, 'compact disc') !== false) {
            return 'CD';
        }
        if (strpos($s, 'cassette') !== false || preg_match('/\btapes?\b/', $s)) {
            return 'Cassette';
        }
        return 'Other';
    }

    /** "18:00" / "6:00 pm" -> seconds since midnight, or null. */
    protected static function hmsToSeconds(?string $s): ?int
    {
        $s = trim((string) $s);
        if ($s === '') {
            return null;
        }
        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?\s*([ap]m)?$/i', $s, $m)) {
            $h = (int) $m[1];
            $min = (int) $m[2];
            $sec = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : 0;
            $ap = strtolower($m[4] ?? '');
            if ($ap === 'pm' && $h < 12) { $h += 12; }
            if ($ap === 'am' && $h === 12) { $h = 0; }
            return $h * 3600 + $min * 60 + $sec;
        }
        return null;
    }

    /**
     * Artist word-tokens from a party name, so we can find that artist's records
     * in the day's sales (the album), not just the top-selling toy. Drops the
     * "listening party" / event-format words and common stopwords.
     * "Shania Twain Listening Party" -> ['shania','twain'].
     */
    protected static function artistTokens(string $name): array
    {
        $s = mb_strtolower($name);
        $s = preg_replace('/\b(the\s+)?listening\s*party\b/u', ' ', $s);
        $s = preg_replace('/\b(in[\s-]?store|record\s*release|release\s*party|album\s*release|event|dj\s*set|acoustic|session|showcase|open\s*mic)\b/u', ' ', $s);
        $parts = preg_split('/[^a-z0-9]+/u', (string) $s, -1, PREG_SPLIT_NO_EMPTY);
        $stop = ['the', 'a', 'an', 'and', 'of', 'with', 'feat', 'featuring', 'vs', 'party', 'listening', 'live', 'set', 'night'];
        $tokens = [];
        foreach ($parts as $p) {
            if (mb_strlen($p) < 2 || in_array($p, $stop, true)) { continue; }
            $tokens[] = $p;
        }
        return array_values(array_unique($tokens));
    }

    /** True if a product name contains every artist token (order-independent). */
    protected static function productMatchesArtist(string $productName, array $tokens): bool
    {
        if (empty($tokens)) { return false; }
        $hay = mb_strtolower($productName);
        foreach ($tokens as $t) {
            if (mb_strpos($hay, $t) === false) { return false; }
        }
        return true;
    }

    /** Fee / non-record manual lines to keep out of the "records sold" counts. */
    protected static function isFeeLine(string $name): bool
    {
        return (bool) preg_match(
            '/\b(bag fee|store credit|gift\s?card|gratuity|tip|donation|rounding|deposit|layaway|shipping|postage|restocking)\b/i',
            $name
        );
    }

    /**
     * Assemble the per-party report rows: attendees + preorders placed (website
     * bridge), and what sold on the POS at the party's store(s) - split into the
     * party's own hours vs the whole store day, plus the single record that sold
     * the most during the party (the album). No pre-linked featured record
     * needed, so previous parties show real sales. Shared by view + export.
     */
    protected function buildSalesRows(Request $request): array
    {
        $business_id = $this->businessId($request);
        // Optional per-store scope (?store=hollywood|pico); '' = both stores.
        $store = strtolower(trim((string) $request->query('store', '')));
        if (!in_array($store, ['hollywood', 'pico'], true)) { $store = ''; }

        // Listening parties only. Active view = last 3 months + upcoming;
        // Archive view (?archive=1) = parties older than 3 months. When a store
        // is picked, only parties that ran there (or have no store set) show.
        $archive = filter_var($request->query('archive'), FILTER_VALIDATE_BOOLEAN);
        $today = \Carbon\Carbon::now('America/Los_Angeles')->format('Y-m-d');
        $cutoff = \Carbon\Carbon::now('America/Los_Angeles')->subMonths(3)->format('Y-m-d');
        $events = array_values(array_filter(
            self::load($business_id)['items'],
            function ($ev) use ($store, $archive, $cutoff) {
                if (($ev['eventType'] ?? 'listening_party') !== 'listening_party') { return false; }
                $d = (string) ($ev['date'] ?? '');
                if ($d === '') { return false; }
                // Split active vs archive at the 3-month cutoff.
                if ($archive ? ($d >= $cutoff) : ($d < $cutoff)) { return false; }
                if ($store !== '') {
                    $locs = array_values(array_filter(array_map(
                        fn($l) => mb_strtolower((string) $l),
                        (array) ($ev['location'] ?? [])
                    )));
                    if (!empty($locs) && !in_array($store, $locs, true)) { return false; }
                }
                return true;
            }
        ));
        $counts = $this->bridgeCounts();
        $placed = $this->placedPreorderCounts();

        $dates = [];
        // Fetch sales for each party date PLUS the next 14 days (up to today), so
        // we can show 7-day and 14-day album sell-through, not just day-of.
        $saleDates = [];
        foreach ($events as $ev) {
            $d = (string) ($ev['date'] ?? '');
            if ($d === '') { continue; }
            $dates[] = $d;
            for ($off = 0; $off <= 14; $off++) {
                $dd = date('Y-m-d', strtotime($d . " +$off days"));
                if ($dd > $today) { break; }
                $saleDates[$dd] = true;
            }
        }
        $lines = $this->salesLinesByDate($business_id, array_keys($saleDates));

        // Purchase-order lines spanning 30 days before the earliest party up to
        // the latest, so we can estimate "ordered" for parties with no manual
        // matrix. One query for the whole range; filtered per party below.
        $purchaseLines = [];
        if (!empty($dates)) {
            $poFrom = date('Y-m-d', strtotime(min($dates) . ' -30 days'));
            $poTo = max($dates);
            $purchaseLines = $this->purchaseLinesByRange($business_id, $poFrom, $poTo);
        }

        // Grace after the party end for people buying on their way out.
        $graceAfterEnd = 3600;      // 1 hour
        $defaultDuration = 3 * 3600; // when no end time is set

        $storeLabels = ['hollywood' => 'Hollywood', 'pico' => 'Pico'];
        $rows = [];
        foreach ($events as $ev) {
            $name = (string) ($ev['name'] ?? '(untitled)');
            $k = self::normName($name);
            $date = (string) ($ev['date'] ?? '');
            $locs = array_values(array_filter((array) ($ev['location'] ?? [])));
            // Match the new release by BOTH the party artist (from the name) and
            // the release title Sarah entered (preorderTitle) - some records are
            // cataloged under the album title, not the artist, so artist-only
            // matching missed them (e.g. a Menzingers release named by its title).
            $artistTokens = self::artistTokens($name);
            $titleTokens = self::artistTokens((string) ($ev['preorderTitle'] ?? ''));

            // Party window in seconds-since-midnight. Null start = no time set,
            // so the "party window" falls back to the whole day.
            $startSec = self::hmsToSeconds($ev['time'] ?? null);
            $endSec = self::hmsToSeconds($ev['endTime'] ?? null);
            if ($startSec !== null) {
                if ($endSec === null || $endSec <= $startSec) { $endSec = $startSec + $defaultDuration; }
                $endSec = min(86399, $endSec + $graceAfterEnd);
            }

            $storeMatch = function ($locName) use ($locs, $store) {
                // Scoped to one store: count only that store's sales.
                if ($store !== '') {
                    return $locName === $store || strpos($locName, $store) !== false || strpos($store, $locName) !== false;
                }
                if (empty($locs)) { return true; }
                foreach ($locs as $lk) {
                    $lkk = mb_strtolower((string) $lk);
                    if ($lkk !== '' && ($locName === $lkk || strpos($locName, $lkk) !== false || strpos($lkk, $locName) !== false)) {
                        return true;
                    }
                }
                return false;
            };

            // Match the new release by artist OR release title.
            $isAlbumFn = function ($nm) use ($artistTokens, $titleTokens) {
                return self::productMatchesArtist($nm, $artistTokens)
                    || (!empty($titleTokens) && self::productMatchesArtist($nm, $titleTokens));
            };

            $storeKeyOf = function ($loc) {
                return strpos($loc, 'hollywood') !== false ? 'hollywood'
                    : (strpos($loc, 'pico') !== false ? 'pico' : null);
            };

            // Day-of: whole store day + party-window records/formats (+ per store).
            $dayByProduct = [];      // whole store day
            $partyByProduct = [];    // during the party hours only
            $partyFormats = ['Vinyl' => 0.0, 'CD' => 0.0, 'Cassette' => 0.0, 'Other' => 0.0];
            $partyByStore = [
                'hollywood' => ['records' => 0.0, 'revenue' => 0.0],
                'pico'      => ['records' => 0.0, 'revenue' => 0.0],
            ];
            $dayByStore = [ // whole store day, not just party hours
                'hollywood' => ['records' => 0.0, 'revenue' => 0.0],
                'pico'      => ['records' => 0.0, 'revenue' => 0.0],
            ];
            if ($date !== '' && isset($lines[$date])) {
                foreach ($lines[$date] as $ln) {
                    if (!$storeMatch($ln['loc'])) { continue; }
                    if (self::isFeeLine($ln['name'])) { continue; }
                    $key = ((int) $ln['product_id']) > 0
                        ? 'p:' . (int) $ln['product_id']
                        : 'm:' . mb_strtolower(trim((string) $ln['name']));
                    if ($key === 'm:') { continue; } // unnamed manual line

                    if (!isset($dayByProduct[$key])) {
                        $dayByProduct[$key] = ['name' => $ln['name'], 'units' => 0.0, 'revenue' => 0.0];
                    }
                    $dayByProduct[$key]['units']   += $ln['units'];
                    $dayByProduct[$key]['revenue'] += $ln['revenue'];
                    $dsk = $storeKeyOf($ln['loc']);
                    if ($dsk) {
                        $dayByStore[$dsk]['records'] += $ln['units'];
                        $dayByStore[$dsk]['revenue'] += $ln['revenue'];
                    }

                    $inWindow = $startSec === null || ($ln['tm'] >= $startSec && $ln['tm'] <= $endSec);
                    if ($inWindow) {
                        if (!isset($partyByProduct[$key])) {
                            $partyByProduct[$key] = ['name' => $ln['name'], 'units' => 0.0, 'revenue' => 0.0];
                        }
                        $partyByProduct[$key]['units']   += $ln['units'];
                        $partyByProduct[$key]['revenue'] += $ln['revenue'];
                        $partyFormats[self::formatOf($ln['cat'] ?? '', $ln['name'])] += $ln['units'];
                        $sk = $storeKeyOf($ln['loc']);
                        if ($sk) {
                            $partyByStore[$sk]['records'] += $ln['units'];
                            $partyByStore[$sk]['revenue'] += $ln['revenue'];
                        }
                    }
                }
            }

            // The new release across a window: day-of records/formats, plus
            // cumulative sell-through at 7 and 14 days (did all the Madonna sell?).
            $albumByProduct = [];
            $albumFormats = ['Vinyl' => 0.0, 'CD' => 0.0, 'Cassette' => 0.0, 'Other' => 0.0];
            $album7 = 0.0;
            $album14 = 0.0;
            $albumByStore = ['hollywood' => 0.0, 'pico' => 0.0];   // day-of, per store
            $album14ByStore = ['hollywood' => 0.0, 'pico' => 0.0]; // +14 days, per store
            if ($date !== '') {
                for ($off = 0; $off <= 14; $off++) {
                    $dd = date('Y-m-d', strtotime($date . " +$off days"));
                    if ($dd > $today) { break; }
                    if (!isset($lines[$dd])) { continue; }
                    foreach ($lines[$dd] as $ln) {
                        if (!$storeMatch($ln['loc'])) { continue; }
                        if (self::isFeeLine($ln['name'])) { continue; }
                        if (!$isAlbumFn($ln['name'])) { continue; }
                        $key = ((int) $ln['product_id']) > 0
                            ? 'p:' . (int) $ln['product_id']
                            : 'm:' . mb_strtolower(trim((string) $ln['name']));
                        if ($key === 'm:') { continue; }
                        $u = (float) $ln['units'];
                        $sk = strpos($ln['loc'], 'hollywood') !== false ? 'hollywood'
                            : (strpos($ln['loc'], 'pico') !== false ? 'pico' : null);
                        $album14 += $u;
                        if ($sk) { $album14ByStore[$sk] += $u; }
                        if ($off <= 7) { $album7 += $u; }
                        if ($off === 0) {
                            if (!isset($albumByProduct[$key])) {
                                $albumByProduct[$key] = ['name' => $ln['name'], 'units' => 0.0, 'revenue' => 0.0];
                            }
                            $albumByProduct[$key]['units']   += $u;
                            $albumByProduct[$key]['revenue'] += $ln['revenue'];
                            $albumFormats[self::formatOf($ln['cat'] ?? '', $ln['name'])] += $u;
                            if ($sk) { $albumByStore[$sk] += $u; }
                        }
                    }
                }
            }
            $bySold = function ($a, $b) {
                return ($b['units'] <=> $a['units']) ?: ($b['revenue'] <=> $a['revenue']);
            };
            usort($dayByProduct, $bySold);
            usort($partyByProduct, $bySold);
            usort($albumByProduct, $bySold);

            $albumUnits = array_sum(array_column($albumByProduct, 'units'));
            $albumRevenue = array_sum(array_column($albumByProduct, 'revenue'));
            // Whether the 7/14-day windows have fully elapsed yet.
            $window7Complete = date('Y-m-d', strtotime($date . ' +7 days')) <= $today;
            $window14Complete = date('Y-m-d', strtotime($date . ' +14 days')) <= $today;

            // Attendees + RSVP purchase interest: per-store when scoped.
            if ($store !== '') {
                $st = $counts['store'][$k][$store] ?? ['attending' => 0, 'vinyl' => 0, 'cd' => 0];
                $attendees = (int) ($st['attending'] ?? 0);
                $vinyl = (int) ($st['vinyl'] ?? 0);
                $cd = (int) ($st['cd'] ?? 0);
            } else {
                $attendees = (int) ($counts['rsvps'][$k] ?? 0);
                $vinyl = (int) ($counts['vinyl'][$k] ?? 0);
                $cd = (int) ($counts['cd'][$k] ?? 0);
            }
            $interest = $vinyl + $cd; // guests who SAID they'd buy (RSVP)

            // ACTUAL placed preorders (real records), preferring the event id.
            $eid = (string) ($ev['id'] ?? '');
            $pk = ($eid !== '' && isset($placed['id:' . $eid])) ? ('id:' . $eid) : ('nm:' . $k);
            $preordersPlaced = (int) ($placed[$pk]['count'] ?? 0);

            // Advance-release party: the album wasn't out yet, so it moved via
            // preorders, not day-of sales. Flagged by preorderEnabled, or when
            // the record's street date falls after the party.
            $isAdvance = !empty($ev['preorderEnabled']);
            $streetDate = (string) ($ev['streetDate'] ?? '');
            if (!$isAdvance && $streetDate !== '' && $date !== '' && $streetDate > $date) {
                $isAdvance = true;
            }
            // New-release party: the record was already out on the party date, so
            // we sold it at the party rather than taking preorders (e.g. Ariana
            // Grande). Signalled by a street date on or before the party.
            $isNewRelease = !$isAdvance && $streetDate !== '' && $date !== '' && $streetDate <= $date;

            // What we ordered for this party (per-store matrix), scoped to the
            // selected store. Same format buckets as "formats sold".
            $orderedByFmt = ['Vinyl' => 0, 'CD' => 0, 'Cassette' => 0];
            $ordered = (array) ($ev['ordered'] ?? []);
            $orderStores = $store !== '' ? [$store] : ['hollywood', 'pico'];
            foreach ($orderStores as $sk) {
                $orow = (array) ($ordered[$sk] ?? []);
                $orderedByFmt['Vinyl']    += (int) ($orow['indieVinyl'] ?? 0) + (int) ($orow['stdVinyl'] ?? 0) + (int) ($orow['deluxeVinyl'] ?? 0);
                $orderedByFmt['CD']       += (int) ($orow['stdCd'] ?? 0) + (int) ($orow['deluxeCd'] ?? 0);
                $orderedByFmt['Cassette'] += (int) ($orow['cassette'] ?? 0);
            }
            $orderedTotal = array_sum($orderedByFmt);

            // Fallback: estimate ordered from purchase orders of the artist's
            // records in the 30 days before the party, only when nothing was
            // hand-entered. Store-scoped and format-bucketed like the sales.
            $orderedEstimated = false;
            if ($orderedTotal === 0 && $date !== '' && !empty($artistTokens)) {
                $winStart = date('Y-m-d', strtotime($date . ' -30 days'));
                $est = ['Vinyl' => 0.0, 'CD' => 0.0, 'Cassette' => 0.0, 'Other' => 0.0];
                foreach ($purchaseLines as $pl) {
                    if ($pl['d'] < $winStart || $pl['d'] > $date) { continue; }
                    if (!$storeMatch($pl['loc'])) { continue; }
                    if (!self::productMatchesArtist($pl['name'], $artistTokens)) { continue; }
                    $est[self::formatOf($pl['cat'], $pl['name'])] += $pl['qty'];
                }
                $estTotal = array_sum($est);
                if ($estTotal > 0) {
                    $orderedByFmt = array_filter($est, fn($u) => $u > 0);
                    $orderedTotal = $estTotal;
                    $orderedEstimated = true;
                }
            }

            // Per-store breakdown ("how Hollywood did vs Pico"). Show the stores
            // the party ran at (or the selected store).
            $showStores = $store !== '' ? [$store] : ['hollywood', 'pico'];
            if (!empty($locs)) {
                $ran = array_values(array_filter($showStores, fn($sk) => in_array($sk, $locs, true)));
                if (!empty($ran)) { $showStores = $ran; }
            }
            $storeBreakdown = [];
            foreach ($showStores as $sk) {
                $orow = (array) ($ordered[$sk] ?? []);
                $ordSk = (int) ($orow['indieVinyl'] ?? 0) + (int) ($orow['stdVinyl'] ?? 0) + (int) ($orow['deluxeVinyl'] ?? 0)
                    + (int) ($orow['stdCd'] ?? 0) + (int) ($orow['deluxeCd'] ?? 0) + (int) ($orow['cassette'] ?? 0);
                $stAtt = $counts['store'][$k][$sk] ?? ['attending' => 0];
                $storeBreakdown[] = [
                    'label'     => $storeLabels[$sk] ?? ucfirst($sk),
                    'attendees' => (int) ($stAtt['attending'] ?? 0),
                    'album'     => $albumByStore[$sk] ?? 0,
                    'album14'   => $album14ByStore[$sk] ?? 0,
                    'records'   => $partyByStore[$sk]['records'] ?? 0,
                    'revenue'   => $partyByStore[$sk]['revenue'] ?? 0,
                    'dayRevenue' => $dayByStore[$sk]['revenue'] ?? 0,
                    'ordered'   => $ordSk,
                ];
            }

            $rows[] = [
                'name'          => $name,
                'date'          => $date,
                'eventType'     => (string) ($ev['eventType'] ?? 'listening_party'),
                'stores'        => array_map(fn($l) => $storeLabels[$l] ?? ucfirst((string) $l), $locs),
                'storeBreakdown' => $storeBreakdown,
                'hasWindow'     => $startSec !== null,
                'isAdvance'     => $isAdvance,
                'isNewRelease'  => $isNewRelease,
                'attendees'     => $attendees,
                'vinyl'         => $vinyl,
                'cd'            => $cd,
                'interest'      => $interest,
                'preordersPlaced' => $preordersPlaced,
                'orderedTotal'  => $orderedTotal,
                'orderedByFmt'  => array_filter($orderedByFmt, fn($u) => $u > 0),
                'orderedEstimated' => $orderedEstimated,
                'albumName'     => $albumByProduct[0]['name'] ?? '',
                'albumUnits'    => $albumUnits,
                'albumRevenue'  => $albumRevenue,
                'albumTitleCount' => count($albumByProduct),
                'albumFormats'  => array_filter($albumFormats, fn($u) => $u > 0),
                'album7'        => $album7,
                'album14'       => $album14,
                'albumByStore'  => array_filter($albumByStore, fn($u) => $u > 0),
                'album14ByStore' => array_filter($album14ByStore, fn($u) => $u > 0),
                'window7Complete'  => $window7Complete,
                'window14Complete' => $window14Complete,
                'partyUnits'    => array_sum(array_column($partyByProduct, 'units')),
                'partyRevenue'  => array_sum(array_column($partyByProduct, 'revenue')),
                'dayUnits'      => array_sum(array_column($dayByProduct, 'units')),
                'dayRevenue'    => array_sum(array_column($dayByProduct, 'revenue')),
                'formats'       => array_filter($partyFormats, fn($u) => $u > 0),
                'isUpcoming'    => $date >= $today,
                'productCount'  => count($partyByProduct),
                'topSellers'    => array_slice($partyByProduct, 0, 6),
            ];
        }
        // Hide upcoming parties that aren't live yet - no RSVPs, no preorders,
        // no purchase interest. Past parties are always kept.
        $rows = array_values(array_filter($rows, function ($r) {
            if (empty($r['isUpcoming'])) { return true; }
            return $r['attendees'] > 0 || $r['preordersPlaced'] > 0 || $r['interest'] > 0;
        }));

        // Upcoming first (soonest at top), then past (most recent at top).
        usort($rows, function ($a, $b) use ($today) {
            $ua = $a['date'] >= $today;
            $ub = $b['date'] >= $today;
            if ($ua !== $ub) { return $ua ? -1 : 1; }
            return $ua
                ? strcmp((string) $a['date'], (string) $b['date'])
                : strcmp((string) $b['date'], (string) $a['date']);
        });
        return $rows;
    }

    /**
     * GET /events-sales-report — per-event sales summary for the accountant:
     * attendees, preorder interest, and day-of on-the-spot POS sales of the
     * featured record (units + revenue), with a CSV export. All data is native
     * to the ERP (POS sales) or read over the existing website bridge; no new
     * token needed.
     */
    public function salesReport(Request $request)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $store = strtolower(trim((string) $request->query('store', '')));
        if (!in_array($store, ['hollywood', 'pico'], true)) { $store = ''; }
        $archive = filter_var($request->query('archive'), FILTER_VALIDATE_BOOLEAN);
        $rows = $this->buildSalesRows($request);
        $totals = [
            'attendees'    => array_sum(array_column($rows, 'attendees')),
            'preorders'    => array_sum(array_column($rows, 'preordersPlaced')),
            'interest'     => array_sum(array_column($rows, 'interest')),
            'ordered'      => array_sum(array_column($rows, 'orderedTotal')),
            'albumUnits'   => array_sum(array_column($rows, 'albumUnits')),
            'album7'       => array_sum(array_column($rows, 'album7')),
            'album14'      => array_sum(array_column($rows, 'album14')),
            'partyUnits'   => array_sum(array_column($rows, 'partyUnits')),
            'partyRevenue' => array_sum(array_column($rows, 'partyRevenue')),
            'dayUnits'     => array_sum(array_column($rows, 'dayUnits')),
            'dayRevenue'   => array_sum(array_column($rows, 'dayRevenue')),
        ];
        return view('events.sales_report', [
            'rows'       => $rows,
            'totals'     => $totals,
            'store'      => $store,
            'archive'    => $archive,
            'eventTypes' => self::eventTypes(),
            'bridgeKeySet' => $this->erpApiKey() !== '',
        ]);
    }

    /**
     * GET /events-sales-report/export — the same rows as a CSV download.
     */
    public function salesReportExport(Request $request)
    {
        if (!auth()->user()->can('product.create')) {
            abort(403, 'Unauthorized action.');
        }
        $rows = $this->buildSalesRows($request);
        $filename = 'nivessa-event-sales-report.csv';

        $qty = fn($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');

        return response()->streamDownload(function () use ($rows, $qty) {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'Party', 'Date', 'Upcoming', 'Advance', 'Stores', 'Attendees',
                'Preorders placed', 'RSVP purchase interest',
                'Ordered (total)', 'Ordered by format', 'Ordered source',
                'Album (artist record)', 'Album qty sold', 'Album revenue', 'Album formats',
                'Album by store (day-of)', 'Album sold +7 days', 'Album sold +14 days',
                'Album +14 by store',
                'Records sold during party', 'Total revenue during party',
                'Formats sold during party',
                'Records sold that day (store)', 'Revenue that day (store)',
                'What sold during party (top records)',
            ]);
            foreach ($rows as $r) {
                $top = array_map(
                    fn($p) => $p['name'] . ' x' . $qty($p['units']),
                    $r['topSellers']
                );
                $fmts = [];
                foreach ($r['formats'] as $f => $u) { $fmts[] = $f . ' ' . $qty($u); }
                $ordFmts = [];
                foreach ($r['orderedByFmt'] as $f => $u) { $ordFmts[] = $f . ' ' . $u; }
                $stLbl = ['hollywood' => 'HW', 'pico' => 'Pico'];
                $splitStr = function ($map) use ($qty, $stLbl) {
                    $p = [];
                    foreach ($map as $k => $v) { $p[] = ($stLbl[$k] ?? $k) . ' ' . $qty($v); }
                    return implode('; ', $p);
                };
                fputcsv($out, [
                    $r['name'],
                    $r['date'],
                    $r['isUpcoming'] ? 'Yes' : '',
                    $r['isAdvance'] ? 'Yes' : '',
                    implode(' + ', $r['stores']),
                    $r['attendees'],
                    ($r['preordersPlaced'] === 0 && $r['isNewRelease']) ? 'No preorders taken for new release listening parties' : $r['preordersPlaced'],
                    $r['interest'],
                    $r['orderedTotal'],
                    implode('; ', $ordFmts),
                    $r['orderedTotal'] > 0 ? ($r['orderedEstimated'] ? 'est. from POs' : 'manual') : '',
                    $r['albumName'],
                    $r['albumUnits'] ? $qty($r['albumUnits']) : '',
                    $r['albumUnits'] ? number_format($r['albumRevenue'], 2, '.', '') : '',
                    implode('; ', array_map(fn($f, $u) => $f . ' ' . $qty($u), array_keys($r['albumFormats']), array_values($r['albumFormats']))),
                    $splitStr($r['albumByStore']),
                    $r['album7'] > 0 ? $qty($r['album7']) . ($r['window7Complete'] ? '' : ' (so far)') : '',
                    $r['album14'] > 0 ? $qty($r['album14']) . ($r['window14Complete'] ? '' : ' (so far)') : '',
                    $splitStr($r['album14ByStore']),
                    $qty($r['partyUnits']),
                    number_format($r['partyRevenue'], 2, '.', ''),
                    implode('; ', $fmts),
                    $qty($r['dayUnits']),
                    number_format($r['dayRevenue'], 2, '.', ''),
                    implode('; ', $top),
                ]);
            }
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv',
        ]);
    }
}
