<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Window Display (idea from Jai, 2026-12-15): tells staff exactly what goes
 * in each store's window and on the walls, picked from sales data so it's
 * not anyone's personal taste.
 *
 * Per store: the best-selling SEALED VINYL titles at that store over the
 * last 3 weeks that are in stock at that store right now. The top 12 go in
 * the window, the rest on the walls (counts per store: WINDOWS, WALL_COUNT). Plus a smaller row of top-selling
 * CDs (sealed + used) in stock for the CD displays.
 *
 * Walls (and Pico's endcaps) also take in-demand USED vinyl (Sarah 12/15:
 * both stores face out hot used stock on the walls): used titles that sold
 * USED_MIN_SOLD+ copies at that store in the last USED_DAYS days and are in
 * stock. Used copies are mostly one-offs, so they get a longer lookback and
 * every USED_EVERY-th spot rather than competing on 3-week units sold.
 * Hollywood's windows stay sealed only.
 *
 * Read-only. Staff see only their own store (same rule as Tasks:
 * OpeningChecklistController::storesForUser).
 */
class WindowDisplayController extends Controller
{
    const DAYS = 21;
    const WINDOW_COUNT = 12;
    const WALL_COUNT = 48; // Sarah 12/15: the walls hold a lot of records
    const CD_COUNT = 24;   // and so do the CD displays
    const COVER_CACHE_SECONDS = 86400; // Sarah 12/16: refresh once a day
    const DISCOGS_IMG = 'https://nivessa.com/api/v1/discogs-image?size=thumb&';
    const CACHE_SECONDS = 86400; // once a day (the cache key also changes at midnight)

    /** Window displays per store, 12 sealed vinyl each (Sarah 2026-12-15). Pico has none yet. */
    const WINDOWS = ['hollywood' => 2, 'pico' => 2];
    /** What each store calls its 12-record displays, and whether they're sealed only. Pico: 2 vinyl endcaps (Sarah 12/15). */
    const DISPLAY_NAME = ['hollywood' => 'Window', 'pico' => 'Endcap'];
    const DISPLAY_SEALED_ONLY = ['hollywood' => true, 'pico' => false];

    const CAT_VINYL_SEALED = [55];
    const CAT_VINYL_USED = [15];
    const USED_MIN_SOLD = 2; // one sale of a one-off used copy isn't demand
    const USED_DAYS = 90;
    const USED_EVERY = 3;    // every 3rd wall/endcap spot goes to a used title (when there is one)
    const CAT_CD = [11, 175]; // CD - Sealed, CD - Used

    public function index(Request $request)
    {
        $business_id = (int) $request->session()->get('user.business_id');
        $stores = OpeningChecklistController::storesForUser();
        $store = strtolower((string) $request->input('store', ''));
        if (!isset($stores[$store])) {
            $default = OpeningChecklistController::defaultStoreForUser();
            $store = isset($stores[$default]) ? $default : array_key_first($stores);
        }

        $data = self::build($business_id, $store);

        return view('window_display.index', [
            'stores' => $stores,
            'store' => $store,
            'storeLabel' => $stores[$store],
            'data' => $data,
            'days' => self::DAYS,
            'sections' => self::sections($store),
            'noWindowNote' => self::windowsFor($store) === 0 ? $stores[$store] . ' has no window display yet.' : null,
            'usedDays' => self::USED_DAYS,
        ]);
    }

    public static function windowsFor($store)
    {
        return (int) (self::WINDOWS[$store] ?? 0);
    }

    /** Sections in page order: Window/Endcap 1..N (12 each), Walls, CDs. */
    public static function sections($store)
    {
        $n = self::windowsFor($store);
        $name = self::DISPLAY_NAME[$store] ?? 'Window';
        $sealedOnly = self::DISPLAY_SEALED_ONLY[$store] ?? true;
        $where = strtolower($name);
        $usedHint = ' Used titles (marked USED) sold ' . self::USED_MIN_SOLD . '+ copies here in the last ' . self::USED_DAYS . ' days; face out a copy we have.';
        $out = [];
        for ($w = 1; $w <= $n; $w++) {
            $label = $n > 1 ? $name . ' ' . $w : $name;
            $out[] = ['key' => 'window' . $w, 'title' => $label . ($sealedOnly ? ': sealed vinyl' : ': sealed + used vinyl'),
                'hint' => 'Put these in ' . ($n > 1 ? $where . ' ' . $w : 'the ' . $where) . ', the first one in the most visible spot. If a title is already there, leave it.' . ($sealedOnly ? '' : $usedHint),
                'small' => false, 'offset' => ($w - 1) * self::WINDOW_COUNT];
        }
        $out[] = ['key' => 'walls', 'title' => 'Walls: sealed + used vinyl', 'hint' => 'Face these out on the walls, in this order.' . $usedHint, 'small' => true, 'offset' => $n * self::WINDOW_COUNT];
        $out[] = ['key' => 'cds', 'title' => 'CD displays', 'hint' => 'Best-selling CDs (sealed and used) in stock. Put these in the CD displays.', 'small' => true, 'offset' => 0];
        return $out;
    }

    /** Location id for 'pico' / 'hollywood' (name match, like StoreSections). */
    public static function locationId($business_id, $store)
    {
        foreach (DB::table('business_locations')->where('business_id', $business_id)->get(['id', 'name']) as $l) {
            if (stripos($l->name, $store) !== false) {
                return (int) $l->id;
            }
        }
        return null;
    }

    /**
     * ['window1' => [...], 'window2' => [...] (one per window), 'walls' => [...], 'cds' => [...], 'built_at' => ...]
     * Each row: name, artist, sold, qty, section, bin, image, sku, format.
     */
    const NOT_HERE_PREFIX = 'Window display: not here - ';

    /** SKUs with an open "not here" task at this store, as [sku => true]. */
    public static function notHereSkus($business_id, $store)
    {
        try {
            $out = [];
            $rows = \App\WeeklyTask::where('business_id', $business_id)
                ->where('title', 'like', self::NOT_HERE_PREFIX . '%')
                ->where('store', $store)
                ->where('status', '!=', 'complete')
                ->where('created_at', '>=', now()->subDays(30))
                ->pluck('description');
            foreach ($rows as $d) {
                if (preg_match('/^SKU: (.+)$/m', (string) $d, $m)) {
                    $out[trim($m[1])] = true;
                }
            }
            ksort($out);
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * "Not here" on a card (Sarah 12/16): the title can't be found at the
     * store, so it drops off the list (next one moves up) and Clarissa gets
     * a task to find it or fix the count. One open task per title per store.
     */
    public function notHere(Request $request)
    {
        $business_id = (int) $request->session()->get('user.business_id');
        $stores = OpeningChecklistController::storesForUser();
        $data = $request->validate([
            'store' => 'required|string', 'sku' => 'required|string|max:100',
            'artist' => 'nullable|string|max:200', 'name' => 'required|string|max:300',
            'section' => 'nullable|string|max:200', 'qty' => 'nullable|numeric',
        ]);
        $store = strtolower($data['store']);
        if (!isset($stores[$store])) {
            abort(403);
        }
        $back = redirect()->route('window-display', ['store' => $store]);
        if (isset(self::notHereSkus($business_id, $store)[trim($data['sku'])])) {
            return $back->with('status', ['success' => 1, 'msg' => 'Already sent to Clarissa. The next title moved up.']);
        }
        $label = trim(($data['artist'] ?? '') !== '' ? $data['artist'] . ' - ' . $data['name'] : $data['name']);
        $storeLabel = $stores[$store];
        $who = trim((string) auth()->user()->first_name);
        $today = \Carbon\Carbon::today()->toDateString();
        $clarissa = (int) \App\User::where('business_id', $business_id)->where('first_name', 'Clarissa')
            ->where('status', 'active')->orderBy('id')->value('id');

        $task = \App\WeeklyTask::create([
            'business_id' => $business_id,
            'title' => mb_substr(self::NOT_HERE_PREFIX . $label, 0, 200),
            'description' => "{$who} couldn't find this at {$storeLabel} while changing the window display.\n\n"
                . "SKU: " . trim($data['sku']) . "\n"
                . 'Section: ' . (($data['section'] ?? '') !== '' ? $data['section'] : 'not set') . "\n"
                . 'ERP says we have: ' . (isset($data['qty']) ? (0 + $data['qty']) : '?') . "\n\n"
                . "Find it and put it in its section, or fix the count if it's gone. Mark this done when it's sorted; the title goes back on the window list if it's still in stock.",
            'start_date' => $today,
            'end_date' => $today,
            'task_type' => 'daily',
            'store' => $store,
            'priority' => 'medium',
            'requires_photo' => 0,
            'status' => 'not_started',
            'created_by' => auth()->id(),
            'repeat_daily' => false,
            'repeat_weekly' => false,
        ]);
        if ($clarissa) {
            $task->assignees()->sync([$clarissa]);
            \App\PendingAssignmentText::create([
                'weekly_task_id' => $task->id,
                'user_id' => $clarissa,
                'message' => "New task assigned to you: \"{$task->title}\". " . action('TaskController@edit', $task->id),
            ]);
        }
        return $back->with('status', ['success' => 1, 'msg' => 'Sent to Clarissa to find. The next title moved up.']);
    }

    public static function build($business_id, $store)
    {
        $out = self::rawBuild($business_id, $store);
        if (!isset($out['cds'])) {
            return ['walls' => [], 'cds' => [], 'built_at' => now()->format('M j, g:ia')];
        }
        // Covers are checked against BOTH stores' cards, so a website image
        // shared by two different titles is caught even across stores.
        foreach (array_keys(self::WINDOWS) as $other) {
            if ($other === $store) {
                continue;
            }
            foreach (self::rawBuild($business_id, $other) as $k => $rows) {
                if (is_array($rows)) {
                    $out['x_' . $other . '_' . $k] = $rows;
                }
            }
        }
        $out = self::attachCovers($out);
        foreach (array_keys($out) as $k) {
            if (strpos($k, 'x_') === 0) {
                unset($out[$k]);
            }
        }
        return $out;
    }

    /** One store's ranked rows (no covers yet), cached. [] if the store has no location. */
    private static function rawBuild($business_id, $store)
    {
        $loc = self::locationId($business_id, $store);
        $n = self::windowsFor($store);
        $sealedOnly = self::DISPLAY_SEALED_ONLY[$store] ?? true;
        if (!$loc) {
            return [];
        }
        // Titles someone marked "Not here" stay off the list while Clarissa's
        // task to find them is open; the next title moves up.
        $skip = self::notHereSkus($business_id, $store);
        $extra = count($skip);
        $keep = function (array $rows) use ($skip) {
            return $skip ? array_values(array_filter($rows, function ($r) use ($skip) {
                return !isset($skip[(string) $r['sku']]);
            })) : $rows;
        };
        return Cache::remember('window_display:v7:' . $business_id . ':' . $loc . ':' . $n . ':' . ($sealedOnly ? 's' : 'm') . ':' . date('Ymd') . ':' . md5(implode(',', array_keys($skip))), self::CACHE_SECONDS, function () use ($business_id, $loc, $n, $sealedOnly, $extra, $keep) {
            $sealed = $keep(self::topInStock($business_id, $loc, self::CAT_VINYL_SEALED, $n * self::WINDOW_COUNT + self::WALL_COUNT + $extra));
            $used = array_values(array_filter($keep(self::topInStock($business_id, $loc, self::CAT_VINYL_USED, $n * self::WINDOW_COUNT + self::WALL_COUNT + $extra, self::USED_DAYS)), function ($r) {
                return $r['sold'] >= self::USED_MIN_SOLD;
            }));
            foreach ($sealed as $i => $r) {
                $sealed[$i]['used'] = false;
            }
            foreach ($used as $i => $r) {
                $used[$i]['used'] = true;
            }
            $out = [];
            if ($sealedOnly) {
                for ($w = 1; $w <= $n; $w++) {
                    $out['window' . $w] = array_splice($sealed, 0, self::WINDOW_COUNT);
                }
                $mixed = self::interleave($sealed, $used, self::WALL_COUNT);
            } else {
                $mixed = self::interleave($sealed, $used, $n * self::WINDOW_COUNT + self::WALL_COUNT);
                for ($w = 1; $w <= $n; $w++) {
                    $out['window' . $w] = array_splice($mixed, 0, self::WINDOW_COUNT);
                }
            }
            $out['walls'] = array_slice($mixed, 0, self::WALL_COUNT);
            $out['cds'] = array_slice($keep(self::topInStock($business_id, $loc, self::CAT_CD, self::CD_COUNT + $extra)), 0, self::CD_COUNT);
            $out['built_at'] = now()->format('M j, g:ia');
            return $out;
        });
    }

    /**
     * Sealed titles in sales order with a used title in every USED_EVERY-th
     * spot (while used titles last). A used title that's also in the sealed
     * list stays: the sealed and used copies are different stock.
     */
    private static function interleave(array $sealed, array $used, $limit)
    {
        $out = [];
        while (count($out) < $limit && ($sealed || $used)) {
            if ($used && (!$sealed || (count($out) + 1) % self::USED_EVERY === 0)) {
                $out[] = array_shift($used);
            } else {
                $out[] = array_shift($sealed);
            }
        }
        return $out;
    }

    /**
     * Every card gets a cover (Sarah 12/15). The ERP has images for ~5% of
     * sealed vinyl; nivessa.com has most (Discogs covers get pushed there).
     * Order: website image (one batch call to the ERP bridge
     * /erp/product-images, cached 6h, same call Shelf Count uses) -> ERP
     * image -> Discogs cover by release id (ERP's, then the website's) via
     * nivessa.com/api/v1/discogs-image -> that endpoint by UPC (sku) ->
     * grey placeholder. 'cover' says which one was used.
     */
    public static function attachCovers(array $out)
    {
        $ids = [];
        foreach ($out as $k => $rows) {
            if (is_array($rows)) {
                foreach ($rows as $r) {
                    $ids = array_merge($ids, $r['ids'] ?? []);
                }
            }
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);
        $web = [];
        if ($ids) {
            $ck = 'window_display:covers:' . md5(implode(',', $ids));
            $web = Cache::get($ck);
            if (!is_array($web)) {
                $web = [];
                try {
                    $resp = app(WebsiteOrdersController::class)->bridgePost('/erp/product-images', ['ids' => array_slice($ids, 0, 3000)], 20);
                    if (is_array($resp) && ($resp['success'] ?? false) === true) {
                        foreach (($resp['data'] ?? []) as $pid => $w) {
                            $web[(int) $pid] = ['image' => $w['image'] ?? null, 'release' => $w['releaseId'] ?? null, 'rejected' => !empty($w['rejected'])];
                        }
                        Cache::put($ck, $web, self::COVER_CACHE_SECONDS);
                    }
                } catch (\Throwable $e) {
                    \Log::info('WindowDisplay covers: ' . $e->getMessage());
                }
            }
        }
        // Pass 1: each title's website cover + release ids.
        $cards = [];
        foreach ($out as $k => $rows) {
            if (!is_array($rows)) {
                continue;
            }
            foreach ($rows as $i => $r) {
                if (!isset($r['ids'])) {
                    continue;
                }
                $webImg = '';
                $webRelease = '';
                $rejected = false;
                foreach ($r['ids'] as $id) {
                    $w = $web[(int) $id] ?? null;
                    if (!$w) {
                        continue;
                    }
                    $rejected = $rejected || $w['rejected'];
                    if ($webImg === '' && !empty($w['image'])) {
                        $webImg = (string) $w['image'];
                    }
                    if ($webRelease === '' && !empty($w['release'])) {
                        $webRelease = (string) $w['release'];
                    }
                }
                $cards[] = ['k' => $k, 'i' => $i, 'web' => $webImg, 'wrel' => $webRelease, 'rejected' => $rejected,
                    'title' => strtolower(preg_replace('/[^a-z0-9]+/i', '', $r['artist'] . '|' . $r['name']))];
            }
        }

        // A website cover used by 2+ different titles is an artist-level /
        // compilation image, not this album's (Sarah 12/15: Bad and Thriller
        // both showed the same MJ compilation). Same for a Discogs image of
        // an artist/label rather than a release, or of a different release
        // than the one we have on file.
        $titlesByUrl = [];
        foreach ($cards as $c) {
            if ($c['web'] !== '') {
                $titlesByUrl[self::urlKey($c['web'])][$c['title']] = true;
            }
        }

        // "WHAT'S GOING ON / MARVIN GAYE" (title first, no artist on file):
        // a side that is an artist we stock decides which side is the artist.
        $pieces = [];
        foreach ($cards as $c) {
            $r = $out[$c['k']][$c['i']];
            if (trim((string) $r['artist']) === '' && strpos($r['name'], ' / ') !== false) {
                foreach (explode(' / ', $r['name'], 2) as $piece) {
                    $pieces[] = mb_strtolower(trim($piece));
                }
            }
        }
        $known = [];
        if ($pieces) {
            try {
                foreach (DB::table('products')->whereIn(DB::raw('LOWER(artist)'), array_values(array_unique($pieces)))->distinct()->pluck('artist') as $a) {
                    $known[mb_strtolower(trim($a))] = true;
                }
            } catch (\Throwable $e) {
                $known = [];
            }
        }
        foreach ($cards as $c) {
            $r = $out[$c['k']][$c['i']];
            if (trim((string) $r['artist']) === '' && strpos($r['name'], ' / ') !== false) {
                list($a1, $a2) = array_map('trim', explode(' / ', $r['name'], 2));
                if (isset($known[mb_strtolower($a2)]) && !isset($known[mb_strtolower($a1)])) {
                    $r['name'] = $a2 . ' / ' . $a1;
                }
            }
            $erpRelease = $r['release'];
            $img = '';
            $src = 'none';
            $webOk = $c['web'] !== '' && count($titlesByUrl[self::urlKey($c['web'])] ?? []) < 2
                && self::discogsImageFits($c['web'], array_filter([$erpRelease, $c['wrel']]));
            if ($c['web'] !== '' && !$webOk) {
                $r['cover_replaced'] = true;
            }
            if ($webOk) {
                $img = $c['web'];
                $src = 'website';
            }
            // Fallbacks. The website's release id came with the same lookup
            // as a bad website cover, so it's only trusted when the cover was.
            $release = $erpRelease !== '' && !$c['rejected'] ? $erpRelease : ($webOk || $c['web'] === '' ? $c['wrel'] : '');
            if ($img === '' && $release !== '') {
                $img = self::DISCOGS_IMG . 'release_id=' . rawurlencode($release);
                $src = 'discogs';
            }
            $upc = preg_replace('/\D+/', '', (string) $r['sku']);
            if ($img === '' && !$c['rejected'] && strlen($upc) >= 11 && strlen($upc) <= 14 && $upc === trim((string) $r['sku'])) {
                $img = self::DISCOGS_IMG . 'upc=' . rawurlencode($upc);
                $src = 'upc';
            }
            if ($img === '' && $r['erp_image'] !== '' && count($titlesByUrl[self::urlKey($r['erp_image'])] ?? []) < 2) {
                $img = $r['erp_image'];
                $src = 'erp';
            }
            $r['image'] = $img;
            $r['cover'] = $src;
            list($r['artist'], $r['name']) = self::cleanTitle((string) $r['artist'], (string) $r['name']);
            unset($r['ids'], $r['erp_image']);
            $out[$c['k']][$c['i']] = $r;
        }
        return $out;
    }

    /** Excludes RSD titles (no structured flag in the ERP, matched by name like ZeroStockRulesController), gift cards, bag fees, placeholders. */
    private static function excludeJunk($q)
    {
        return $q->where('p.is_inactive', 0)->where('p.not_for_selling', 0)
            ->where('p.name', 'NOT LIKE', '%RSD%')
            ->where('p.name', 'NOT LIKE', '%Record Store Day%')
            ->where('p.name', 'NOT LIKE', '%gift card%')
            ->where('p.name', 'NOT LIKE', '%giftcard%')
            ->where('p.name', 'NOT LIKE', '%bag fee%')
            ->where('p.name', 'NOT LIKE', '%placeholder%')
            ->where('p.name', 'NOT LIKE', '%clearance%') // "Hip Hop Clearance $3" bulk bins
            ->where('p.name', 'NOT LIKE', '%dollar bin%')
            ->where('p.name', 'NOT LIKE', '%bargain bin%')
            ->where('p.name', 'NOT LIKE', '%Discogs Sale%')
            ->where('p.name', 'NOT LIKE', '%Website Sale%')
            ->where(function ($w) {
                $w->whereNull('p.sku')->orWhere('p.sku', 'NOT LIKE', 'NIV-%');
            });
    }

    public static function topInStock($business_id, $loc, array $categoryIds, $limit, $days = self::DAYS)
    {
        $since = Carbon::now()->subDays($days)->toDateTimeString();
        $net = 'tsl.quantity - COALESCE(tsl.quantity_returned, 0)';

        $sales = self::excludeJunk(DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->join('products as p', 'p.id', '=', 'tsl.product_id')
            ->where('t.business_id', $business_id)->where('t.type', 'sell')->where('t.status', 'final')
            ->where('t.location_id', $loc)->where('t.transaction_date', '>=', $since)
            ->whereIn('p.category_id', $categoryIds))
            ->groupBy('p.id')
            ->select('p.id', DB::raw("SUM($net) as sold"), DB::raw("SUM(($net) * COALESCE(tsl.unit_price_inc_tax, 0)) as amt"))
            ->havingRaw("SUM($net) > 0")
            ->get();
        if ($sales->isEmpty()) {
            return [];
        }
        $soldById = [];
        foreach ($sales as $s) {
            $soldById[(int) $s->id] = ['sold' => (float) $s->sold, 'amt' => (float) $s->amt];
        }

        $products = DB::table('products as p')
            ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->whereIn('p.id', array_keys($soldById))
            ->get(['p.id', 'p.name', 'p.artist', 'p.image', 'p.sku', 'p.bin_position', 'p.discogs_release_id', 'sc.name as genre', 'c.name as format']);

        // Group copies of the same title (twins / one row per condition)
        // so a title's sales across its product rows count together.
        $groups = [];
        foreach ($products as $p) {
            $artist = is_string($p->artist) ? trim($p->artist) : '';
            $key = strtolower(preg_replace('/[^a-z0-9]+/i', '', $artist . '|' . $p->name));
            if (!isset($groups[$key])) {
                $groups[$key] = ['name' => $p->name, 'artist' => $artist, 'sold' => 0.0, 'amt' => 0.0, 'qty' => 0.0, 'ids' => [],
                    'section' => $p->genre ?: '', 'bin' => '', 'image' => '', 'erp_image' => '', 'release' => '', 'cover' => 'none', 'sku' => $p->sku, 'format' => $p->format ?: ''];
            }
            $g = &$groups[$key];
            $g['sold'] += $soldById[(int) $p->id]['sold'];
            $g['amt'] += $soldById[(int) $p->id]['amt'];
            $g['ids'][] = (int) $p->id;
            if ($g['erp_image'] === '' && !empty($p->image)) {
                $g['erp_image'] = preg_match('#^https?://#i', $p->image) ? $p->image : asset('/uploads/img/' . rawurlencode($p->image));
            }
            if ($g['release'] === '' && (int) $p->discogs_release_id > 0) {
                $g['release'] = (string) (int) $p->discogs_release_id;
            }
            if ($g['section'] === '' && $p->genre) {
                $g['section'] = $p->genre;
            }
            if ($g['bin'] === '' && !empty($p->bin_position)) {
                $g['bin'] = (string) $p->bin_position;
            }
            unset($g);
        }

        // On hand at this store, summed over the title's product rows.
        $allIds = [];
        foreach ($groups as $g) {
            $allIds = array_merge($allIds, $g['ids']);
        }
        $qtyById = DB::table('variation_location_details')
            ->where('location_id', $loc)->whereIn('product_id', $allIds)
            ->groupBy('product_id')
            ->select('product_id', DB::raw('SUM(qty_available) as q'))
            ->pluck('q', 'product_id')->all();
        foreach ($groups as $k => $g) {
            $q = 0.0;
            foreach ($g['ids'] as $id) {
                $q += (float) ($qtyById[$id] ?? 0);
            }
            $groups[$k]['qty'] = $q;
        }

        $rows = array_values(array_filter($groups, function ($g) {
            return $g['qty'] > 0;
        }));
        usort($rows, function ($a, $b) {
            return [$b['sold'], $b['amt'], $b['qty']] <=> [$a['sold'], $a['amt'], $a['qty']];
        });

        return array_map(function ($g) {
            $g['sold'] = (int) round($g['sold']);
            $g['qty'] = (int) round($g['qty']);
            unset($g['amt']);
            return $g;
        }, array_slice($rows, 0, $limit));
    }

    /** Image URL without query string / size params, for duplicate checks. */
    private static function urlKey($url)
    {
        return strtolower(preg_replace('/[?#].*$/', '', (string) $url));
    }

    /**
     * False when a Discogs image URL decodes to an artist/label image rather
     * than a release. Non-Discogs URLs pass.
     */
    public static function discogsImageFits($url, array $releaseIds)
    {
        if (stripos((string) $url, 'discogs') === false) {
            return true;
        }
        $path = rawurldecode((string) $url);
        if (!preg_match('#discogs-(?:database-)?images/([ALRM])-(\d+)#i', $path, $m)) {
            // i.discogs.com/<sig>/rs:fit/g:sm/q:90/h:600/w:600/<base64 of
            // s3://discogs-database-images/R-123-...jpeg split over segments>
            $segs = explode('/', parse_url($path, PHP_URL_PATH) ?: '');
            $b64 = '';
            foreach ($segs as $seg) {
                if ($seg === '' || strpos($seg, ':') !== false) {
                    $b64 = '';
                    continue;
                }
                $b64 .= $seg;
            }
            $b64 = preg_replace('/\.(jpe?g|png|webp|gif)$/i', '', $b64);
            $dec = $b64 !== '' ? base64_decode(strtr($b64, '-_', '+/'), false) : '';
            if (!$dec || !preg_match('#discogs-(?:database-)?images/([ALRM])-(\d+)#i', $dec, $m)) {
                $m = null;
            }
        }
        if (empty($m)) {
            return true;
        }
        if (strtoupper($m[1]) !== 'R') {
            return false;
        }
        // A different release id is usually another pressing of the same
        // album (same artwork), so only artist/label images are rejected.
        return true;
    }

    /**
     * Display artist + album title (Sarah 12/15): "JACKSON,MICHAEL / BAD"
     * -> ["Michael Jackson", "Bad"]; "Frank Ocean - Channel Orange" ->
     * ["Frank Ocean", "Channel Orange"]. All-caps text gets title-cased.
     */
    public static function cleanTitle($artist, $name)
    {
        $artist = trim($artist);
        $name = trim($name);
        $norm = function ($x) {
            return strtolower(preg_replace('/[^a-z0-9]+/i', '', (string) $x));
        };
        $flip = function ($x) {
            // "JACKSON,MICHAEL" -> "MICHAEL JACKSON"
            if (preg_match('/^([^,]+),\s*([^,]+)$/', trim($x), $m)) {
                // "MARLEY,BOB & THE WAILERS" -> "BOB MARLEY & THE WAILERS"
                $parts = explode(' & ', trim($m[2]), 2);
                return trim($parts[0]) . ' ' . trim($m[1]) . (isset($parts[1]) ? ' & ' . trim($parts[1]) : '');
            }
            return trim($x);
        };
        foreach ([' / ', ' - '] as $sep) {
            $pos = strpos($name, $sep);
            if ($pos === false) {
                continue;
            }
            $pre = trim(substr($name, 0, $pos));
            $rest = trim(substr($name, $pos + strlen($sep)));
            if ($rest === '') {
                continue;
            }
            $lastFirst = (bool) preg_match('/^[^,]+,\s*[^,]+$/', $pre);
            $same = $artist !== '' && in_array($norm($artist), [$norm($pre), $norm($flip($pre))], true);
            // "ARTIST / TITLE" (distributor style) is always artist first.
            if ($lastFirst || $same || ($sep === ' / ' && $artist === '')) {
                if (!$same) {
                    $artist = $flip($pre);
                }
                $name = $rest;
                // "Frank Ocean - Frank Ocean - Channel Orange"
                if ($artist !== '' && stripos($name, $artist . ' - ') === 0) {
                    $name = trim(substr($name, strlen($artist) + 3));
                }
                break;
            }
        }
        // Artist field itself as "Jackson, Michael" (one comma, short names, no &).
        if (preg_match('/^([^,&]{2,30}),\s*([^,&]{2,30})$/', $artist, $m) && str_word_count($m[1]) <= 2 && str_word_count($m[2]) <= 2) {
            $artist = trim($m[2]) . ' ' . trim($m[1]);
        }
        // "Off the Wall (140G/GATEFOLD) / Michael Jackson": drop the trailing artist.
        if ($artist !== '' && preg_match('#\s+/\s+(.+)$#', $name, $m) && in_array($norm($artist), [$norm($m[1]), $norm($flip($m[1]))], true)) {
            $name = trim(substr($name, 0, -strlen($m[0])));
        }
        return [self::titleCase($artist), self::titleCase($name)];
    }

    private static function titleCase($s)
    {
        if ($s === '' || preg_match('/[a-z]/', $s)) {
            return $s; // has lowercase already: leave it as entered
        }
        $small = ['a', 'an', 'and', 'as', 'at', 'by', 'for', 'in', 'of', 'on', 'or', 'the', 'to', 'vs', 'with'];
        $words = preg_split('/(\s+)/', $s, -1, PREG_SPLIT_DELIM_CAPTURE);
        $out = '';
        $first = true;
        foreach ($words as $w) {
            if (trim($w) === '') {
                $out .= $w;
                continue;
            }
            $lower = mb_strtolower($w);
            if (preg_match('/\d/', $w) || preg_match('/^\(?(LP|EP|CD|2LP|3LP|OST|DJ|MTV|USA|UK|LCD|SWV|TLC|NWA|KISS)\)?[,.]?$/', $w)) {
                $out .= $w;
            } elseif (!$first && in_array(trim($lower, '(),.'), $small, true)) {
                $out .= $lower;
            } else {
                $out .= preg_replace_callback('/(^|[(\-"\/.])([a-z])/u', function ($m) { return $m[1] . mb_strtoupper($m[2]); }, $lower);
            }
            $first = false;
        }
        return $out;
    }
}
