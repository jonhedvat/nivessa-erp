<?php

namespace App\Http\Controllers;

use App\BusinessLocation;
use App\Services\ReorderService;
use App\Services\ShelfCountPass;
use Illuminate\Http\Request;

/**
 * Shelf counts (Sarah 2026-10-14: "people steal a lot from us so we need to
 * count everything in the bins").
 *
 * The store is split into sections (format + genre, e.g. "CD - Sealed /
 * Hip-Hop"). Each section is due for a count every DUE_DAYS days; the page
 * lists what's due at each store. Counting a title saves through the Weekly
 * Reorder count (ReorderService: count + ERP stock + website push), so both
 * pages share one set of counts. A count lower than the ERP lands on the
 * Missing list (ReorderService::logMissing) with units and cost.
 */
class ShelfCountController extends Controller
{
    const DUE_DAYS = 28;
    /** A title counted in another bin this recently asks "same copy or another one?" when scanned again (Jon 11/8). */
    const RECOUNT_WARN_DAYS = 7;
    /** Titles saved per request when a sealed count is finished (each one also updates the website). */
    const FINISH_BATCH = 10;
    /** Deploy time of the fix that stopped bin Save from zeroing uncounted titles. */
    const SAVE_ONLY_COUNTED_FROM = '2026-10-16 12:14:00';
    /** Year-end sealed count (Sarah 11/10/26): counts saved after the 10/16 zero-save fix count toward the 12/31/26 inventory (sales after a count come off automatically). */
    const YEAR_END_FROM = self::SAVE_ONLY_COUNTED_FROM; // counts before the 10/16 fix may be bad zeros
    const YEAR_END_UNTIL = '2027-01-01 00:00:00';

    protected function location(Request $request): array
    {
        $business_id = (int) $request->session()->get('user.business_id');
        $locations = BusinessLocation::forDropdown($business_id, false)->toArray();
        $permitted = auth()->user()->permitted_locations();
        if ($permitted !== 'all') $locations = array_intersect_key($locations, array_flip($permitted));
        // Warehouse included since 11/10/26 (Sarah): its sealed stock has to be counted for the 12/31 inventory.
        $loc = (int) $request->input('location_id');
        if (!isset($locations[$loc])) {
            $loc = (int) (array_search(true, array_map(function ($n) { return stripos($n, 'hollywood') !== false; }, $locations)) ?: array_key_first($locations));
        }
        return [$business_id, $locations, $loc];
    }

    /**
     * Web priority (Sarah 10/20, after the age rule was dropped): products
     * ordered online in the last 90 days, and how many of those orders had
     * the item cancelled or marked Can't Find. See markPriority() for which
     * bins get flagged; the order on the page stays the same. Cached an hour (one website call).
     */
    protected function webDemand(): array
    {
        return \Cache::remember('shelf_count_web_demand_v2', 3600, function () {
            $cut = now()->subDays(90)->toDateTimeString();
            $out = [];
            foreach (app(\App\Http\Controllers\WebsiteOrdersController::class)->recentPaidOrders() as $o) {
                $at = date('Y-m-d H:i:s', strtotime($o['createdAt'] ?? 'now'));
                if ($at < $cut) continue;
                $cantFind = [];
                foreach (($o['pick_progress']['lines'] ?? []) as $pl) if (($pl['status'] ?? '') === "Can't Find") $cantFind[strtolower(trim((string) ($pl['name'] ?? '')))] = true;
                foreach (($o['items'] ?? []) as $it) {
                    $pid = (int) ($it['product_id']['posProductId'] ?? 0);
                    if (!$pid || !empty($it['is_gift_card'])) continue;
                    $name = strtolower(trim((string) ($it['product_id']['name'] ?? ($it['product_name'] ?? ''))));
                    $bad = !empty($it['cancelled']) || ($o['order_status'] ?? '') === 'cancelled' || isset($cantFind[$name]);
                    $out[$pid]['orders'] = ($out[$pid]['orders'] ?? 0) + 1;
                    $out[$pid]['bad'] = ($out[$pid]['bad'] ?? 0) + ($bad ? 1 : 0);
                    $out[$pid]['at'] = max($out[$pid]['at'] ?? '', $at);
                }
            }
            return $out;
        });
    }

    /**
     * High priority (Sarah 10/20): a cancel or can't find since the last
     * count, or 3+ online orders. One stray order isn't enough to flag.
     */
    protected static function markPriority(array $bins): array
    {
        foreach ($bins as &$b) $b['priority'] = ($b['web_bad'] ?? 0) >= 1 || ($b['web'] ?? 0) >= 3;
        return $bins;
    }

    const SORTS = ['priority' => 'High priority first', 'oldest' => 'Oldest count first', 'name' => 'A to Z'];

    /**
     * Shelf list order (Sarah 10/20 "sort by priority / have a sorting
     * option"). Priority: most cancels, then most online orders, then never
     * counted / oldest count. Oldest: never counted first, then oldest date.
     */
    protected static function sortBins(array $bins, string $sort): array
    {
        $oldest = function ($x) { return [isset($x['last']), $x['last'] ?? '']; };
        usort($bins, function ($a, $b) use ($sort, $oldest) {
            if ($sort === 'name') return strnatcasecmp($a['name'], $b['name']);
            $ka = array_merge($oldest($a), [$a['name']]);
            $kb = array_merge($oldest($b), [$b['name']]);
            if ($sort !== 'oldest') {
                $ka = array_merge([empty($a['priority']), -($a['web_bad'] ?? 0), -($a['web'] ?? 0)], $ka);
                $kb = array_merge([empty($b['priority']), -($b['web_bad'] ?? 0), -($b['web'] ?? 0)], $kb);
            }
            return $ka <=> $kb;
        });
        return $bins;
    }

    /** Add a product's online orders since its last count to its bin. */
    protected static function addWeb(array &$b, ?array $web, ?array $count): void
    {
        if (!$web || ($count && ($count['at'] ?? '') >= $web['at'])) return;
        $b['web'] = ($b['web'] ?? 0) + $web['orders'];
        $b['web_bad'] = ($b['web_bad'] ?? 0) + $web['bad'];
    }

    /** Last count time per product at this store. */
    protected function lastCounted(int $business_id, int $loc): array
    {
        $out = [];
        foreach (app(ReorderService::class)->loadState($business_id)['counts'] as $key => $c) {
            [$l, $pid] = array_map('intval', explode(':', $key));
            if ($l === $loc) $out[$pid] = $c;
        }
        return $out;
    }

    /**
     * Which of these are used items no store has ever counted (Sarah 12/23).
     * Used = the category name says so (Vinyl - Used, CD - Used...).
     * Returns [product id => true].
     */
    protected function neverCountedUsed(int $business_id, array $ids): array
    {
        if (!$ids) return [];
        $ever = [];
        foreach (app(ReorderService::class)->loadState($business_id)['counts'] as $key => $c) {
            $ever[(int) (explode(':', $key)[1] ?? 0)] = true;
        }
        $out = [];
        foreach (array_chunk($ids, 2000) as $ch) {
            foreach (\DB::table('products as p')->join('categories as c', 'c.id', '=', 'p.category_id')->whereIn('p.id', $ch)
                ->whereRaw('LOWER(c.name) LIKE ?', ['%used%'])->pluck('p.id') as $pid) {
                if (!isset($ever[(int) $pid])) $out[(int) $pid] = true;
            }
        }
        return $out;
    }

    /**
     * What can be counted: the 4 music kinds plus every other top-level
     * category (Books, VHS, DVD, Blu-ray, Video Games, Magazines, Audio Gear,
     * Pokemon, Sports Cards, T-shirts, Toys, Drinks, Posters...; Sarah 10/14).
     * Bins inside a category are its sub-categories; titles, stars, bands or
     * designs are the rows you tap inside a bin.
     */
    protected function kinds(int $business_id): array
    {
        $k = ['vinyl-new' => 'New vinyl', 'vinyl-used' => 'Used vinyl', 'cd-new' => 'New CDs', 'cd-used' => 'Used CDs'];
        foreach (\DB::table('categories')->where('business_id', $business_id)->where('parent_id', 0)->whereNull('deleted_at')
            ->where('category_type', 'product')->orderBy('name')->pluck('name', 'id') as $id => $name) {
            if (preg_match('/vinyl|\\bcds?\\b/i', $name)) continue;
            $k['cat-' . $id] = $name;
        }
        return $k;
    }

    protected function pickKind(Request $request, int $business_id): string
    {
        $kinds = $this->kinds($business_id);
        return isset($kinds[$request->input('kind')]) ? $request->input('kind') : 'vinyl-new';
    }

    protected function kindQuery($q, string $kind)
    {
        if (strpos($kind, 'cat-') === 0) { $q->where('p.category_id', (int) substr($kind, 4)); return; }
        [$fmt, $cond] = explode('-', $kind);
        $q->whereRaw('LOWER(c.name) LIKE ?', ['%' . ($fmt === 'cd' ? 'cd' : 'vinyl') . '%'])
          ->whereRaw('LOWER(c.name) LIKE ?', ['%' . ($cond === 'new' ? 'sealed' : 'used') . '%']);
    }

    /**
     * Pick a bin (Sarah 10/14: "she'll be running everywhere, it needs to be
     * efficient"). A bin = format + genre at one store, e.g. New vinyl /
     * Rock. Shows how many titles the ERP expects in each and when it was
     * last counted; the oldest are on top.
     */
    public function index(Request $request)
    {
        if (!auth()->user()->can('product.view')) abort(403);
        [$business_id, $locations, $loc] = $this->location($request);
        $kind = ($request->input('kind') && $request->input('kind') !== 'all') ? $this->pickKind($request, $business_id) : 'all';
        $counted = $this->lastCounted($business_id, $loc);
        $web = $this->webDemand();
        if ($kind === 'all') return $this->overview($request, $business_id, $locations, $loc, $counted);
        $cut = now()->subDays(self::DUE_DAYS)->toDateTimeString();
        $rows = \DB::table('products as p')
            ->join('variation_location_details as v', function ($j) use ($loc) { $j->on('v.product_id', '=', 'p.id')->where('v.location_id', '=', $loc); })
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
            ->where('p.business_id', $business_id)->where('p.is_inactive', 0)->where('v.qty_available', '>', 0)
            ->where(function ($q) use ($kind) { $this->kindQuery($q, $kind); })
            ->select('p.id', 'p.sub_category_id', 'sc.name as sub', 'v.qty_available as qty')->get();
        $bins = [];
        foreach ($rows as $r) {
            $k = (int) $r->sub_category_id;
            $b = &$bins[$k];
            $b['sub'] = $k; $b['name'] = $r->sub ?: 'No sub-category';
            $b['titles'] = ($b['titles'] ?? 0) + 1; $b['units'] = ($b['units'] ?? 0) + (float) $r->qty;
            $c = $counted[$r->id] ?? null;
            if ($c) $b['counted'] = ($b['counted'] ?? 0) + 1;
            if ($c && $c['at'] >= $cut) $b['recent'] = ($b['recent'] ?? 0) + 1;
            if ($c && (!isset($b['last']) || $c['at'] > $b['last'])) { $b['last'] = $c['at']; $b['last_by'] = self::firstName($c['by'] ?? ''); }
            self::addWeb($b, $web[$r->id] ?? null, $c);
            unset($b);
        }
        $bins = self::markPriority(array_values($bins));
        $bins = self::sortBins($bins, (string) $request->input('sort', 'priority'));
        // Whole-type progress at the top (Sarah 11/12 "wheres the full sealed progress"):
        // sealed types count toward year-end (since YEAR_END_FROM), others the last DUE_DAYS.
        $kindsAll = $this->kinds($business_id);
        $isSealed = in_array($kind, ['vinyl-new', 'cd-new'], true) || stripos($kindsAll[$kind] ?? '', 'sealed') !== false;
        $since = $isSealed ? self::YEAR_END_FROM : $cut;
        // Sealed counts started but not finished (Sarah 12/24).
        if ($isSealed) foreach ($bins as &$b) {
            $open = (new ShelfCountPass($business_id, $loc, $kind, (int) $b['sub']))->get();
            if ($open) { $b['scanning'] = count($open['items']); $b['scanning_by'] = self::firstName((string) ($open['by'] ?? '')); }
        }
        unset($b);
        $overall = ['name' => $kindsAll[$kind] ?? $kind, 'sealed' => $isSealed, 'titles' => $rows->count(),
            'counted' => $rows->filter(function ($r) use ($counted, $since) { $c = $counted[$r->id] ?? null; return $c && $c['at'] >= $since; })->count()];
        // Game bits (Sarah 11/12 "make it friendlier, gamify it"): who counted most this
        // week at this store, titles counted today, sections done, daily pace to 12/31.
        $weekAgo = now()->subDays(7)->startOfDay()->toDateTimeString();
        $today = now()->startOfDay()->toDateTimeString();
        $board = []; $todayN = 0;
        foreach ($counted as $c) {
            if (($c['at'] ?? '') >= $today) $todayN++;
            if (($c['at'] ?? '') < $weekAgo) continue;
            $who = trim((string) ($c['by'] ?? '')) ?: 'Someone';
            $board[$who] = ($board[$who] ?? 0) + 1;
        }
        arsort($board);
        $game = ['board' => array_slice($board, 0, 5, true), 'today' => $todayN,
            'done' => count(array_filter($bins, function ($b) use ($cut) { return !empty($b['last']) && $b['last'] >= $cut && ($b['recent'] ?? 0) >= 0.8 * $b['titles']; })),
            'sections' => count($bins), 'daysLeft' => max(1, (int) ceil(now()->diffInHours(\Carbon\Carbon::parse('2026-12-31 23:59:59'), false) / 24))];
        return view('report.shelf_count', ['game' => $game, 'overall' => $overall, 'locations' => $locations, 'loc' => $loc, 'kind' => $kind, 'kinds' => $this->kinds($business_id), 'bins' => $bins, 'total' => $rows->count(), 'sorts' => self::SORTS, 'sort' => (string) $request->input('sort', 'priority')]);
    }

    /**
     * Every shelf at the store on one page (Sarah 10/14: "which shelves we
     * didn't count yet and the last date we counted it"). Never counted on
     * top, then oldest first.
     */
    protected function overview(Request $request, int $business_id, array $locations, int $loc, array $counted)
    {
        $web = $this->webDemand();
        $kinds = $this->kinds($business_id);
        $cut = now()->subDays(self::DUE_DAYS)->toDateTimeString();
        $rows = \DB::table('products as p')
            ->join('variation_location_details as v', function ($j) use ($loc) { $j->on('v.product_id', '=', 'p.id')->where('v.location_id', '=', $loc); })
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
            ->where('p.business_id', $business_id)->where('p.is_inactive', 0)->where('v.qty_available', '>', 0)
            ->select('p.id', 'p.category_id', 'p.sub_category_id', 'c.name as cat', 'sc.name as sub')->get();
        $bins = [];
        foreach ($rows as $r) {
            $cat = (string) $r->cat;
            $isV = preg_match('/vinyl/i', $cat); $isC = preg_match('/\\bcds?\\b/i', $cat);
            $new = stripos($cat, 'sealed') !== false; $used = stripos($cat, 'used') !== false;
            if (($isV || $isC) && ($new || $used)) { $kind = ($isV ? 'vinyl' : 'cd') . '-' . ($new ? 'new' : 'used'); }
            elseif (isset($kinds['cat-' . (int) $r->category_id])) { $kind = 'cat-' . (int) $r->category_id; }
            else continue;
            $k = $kind . '|' . (int) $r->sub_category_id;
            $b = &$bins[$k];
            $b['kind'] = $kind; $b['sub'] = (int) $r->sub_category_id;
            $b['name'] = ($kinds[$kind] ?? $cat) . ' / ' . ($r->sub ?: 'No sub-category');
            $b['titles'] = ($b['titles'] ?? 0) + 1;
            $c = $counted[$r->id] ?? null;
            if ($c) { $b['counted'] = ($b['counted'] ?? 0) + 1; if (!isset($b['last']) || $c['at'] > $b['last']) { $b['last'] = $c['at']; $b['last_by'] = self::firstName($c['by'] ?? ''); } }
            if ($c && $c['at'] >= $cut) $b['recent'] = ($b['recent'] ?? 0) + 1;
            if ($c && $c['at'] >= self::YEAR_END_FROM) $b['ye'] = ($b['ye'] ?? 0) + 1;
            self::addWeb($b, $web[$r->id] ?? null, $c);
            unset($b);
        }
        $bins = self::markPriority(array_values($bins));
        usort($bins, function ($a, $b) { return [isset($a['last']), $a['last'] ?? '', $a['name']] <=> [isset($b['last']), $b['last'] ?? '', $b['name']]; });
        if ($request->input('kind') === 'all') {
            $bins = self::sortBins($bins, (string) $request->input('sort', 'priority'));
            return view('report.shelf_count', ['locations' => $locations, 'loc' => $loc, 'kind' => 'all', 'kinds' => ['all' => 'All shelves'] + $kinds,
                'bins' => $bins, 'total' => $rows->count(), 'overview' => true, 'sorts' => self::SORTS, 'sort' => (string) $request->input('sort', 'priority')]);
        }
        // Home (Sarah 10/14 "count shelves is overwhelming"): one tile per
        // type of stock with how many of its shelves were counted this month.
        $cut = now()->subDays(self::DUE_DAYS)->toDateTimeString();
        $tiles = [];
        foreach ($bins as $b) {
            $t = &$tiles[$b['kind']];
            $t['kind'] = $b['kind']; $t['name'] = $kinds[$b['kind']] ?? $b['kind'];
            $t['shelves'] = ($t['shelves'] ?? 0) + 1; $t['titles'] = ($t['titles'] ?? 0) + $b['titles'];
            if (!empty($b['last']) && $b['last'] >= $cut) $t['done'] = ($t['done'] ?? 0) + 1;
            if (!empty($b['priority'])) $t['priority'] = ($t['priority'] ?? 0) + 1;
            if (!empty($b['last']) && (!isset($t['last']) || $b['last'] > $t['last'])) { $t['last'] = $b['last']; $t['last_by'] = $b['last_by'] ?? ''; }
            unset($t);
        }
        // Comics and magazines are counted by series on their own page, so
        // their tiles here would always say "never". One tile with the
        // series counts instead (Sarah 10/14: "comics and mags were counted today").
        foreach ($tiles as $k => $t) { if (preg_match('/comic|magazine/i', $t['name'])) unset($tiles[$k]); }
        $fam = app(ReorderService::class)->loadState($business_id)['family_counts'][$loc] ?? [];
        $famLast = null; $famRecent = 0;
        foreach ($fam as $c) {
            if (!empty($c['at']) && $c['at'] >= $cut) $famRecent++;
            if (!empty($c['at']) && (!$famLast || $c['at'] > $famLast)) $famLast = $c['at'];
        }
        $order = array_keys($kinds);
        uasort($tiles, function ($a, $b) use ($order) { return array_search($a['kind'], $order) <=> array_search($b['kind'], $order); });
        $allDone = array_sum(array_map(function ($t) { return $t['done'] ?? 0; }, $tiles));
        // Year-end box (Sarah 11/10/26): sealed stock is what the 12/31 tax
        // inventory value depends on, so it goes first, with titles counted
        // since YEAR_END_FROM per sealed type.
        $yearEnd = [];
        if (now()->lt(self::YEAR_END_UNTIL)) {
            foreach ($bins as $b) {
                $nm = $kinds[$b['kind']] ?? '';
                if (!in_array($b['kind'], ['vinyl-new', 'cd-new'], true) && stripos($nm, 'sealed') === false) continue;
                $y = &$yearEnd[$b['kind']];
                $y['kind'] = $b['kind']; $y['name'] = $nm;
                $y['titles'] = ($y['titles'] ?? 0) + $b['titles']; $y['counted'] = ($y['counted'] ?? 0) + ($b['ye'] ?? 0);
                unset($y);
            }
            $yo = ['vinyl-new' => 0, 'cd-new' => 1];
            uasort($yearEnd, function ($a, $b) use ($yo) { return ($yo[$a['kind']] ?? 2) <=> ($yo[$b['kind']] ?? 2); });
        }
        // Who is counting (Sarah 12/1 "show in future who does all the counting"):
        // titles each person counted at this store in the last DUE_DAYS, with their last count date.
        $who = [];
        $addWho = function ($c) use (&$who, $cut) {
            if (empty($c['at']) || $c['at'] < $cut) return;
            $n = self::firstName($c['by'] ?? '') ?: 'Someone';
            $w = &$who[$n]; $w['n'] = ($w['n'] ?? 0) + 1;
            if (!isset($w['last']) || $c['at'] > $w['last']) $w['last'] = $c['at'];
            unset($w);
        };
        foreach ($counted as $c) $addWho($c);
        foreach ($fam as $c) $addWho($c);
        uasort($who, function ($a, $b) { return $b['n'] <=> $a['n']; });
        return view('report.shelf_count_home', ['locations' => $locations, 'loc' => $loc, 'tiles' => array_values($tiles),
            'shelves' => count($bins), 'done' => $allDone, 'dueDays' => self::DUE_DAYS, 'yearEnd' => array_values($yearEnd), 'who' => $who,
            'comics' => ['series' => count(\App\Services\ReorderService::COMIC_FAMILIES) + count(\App\Services\ReorderService::MAGAZINE_FAMILIES), 'recent' => $famRecent, 'last' => $famLast]]);
    }

    /**
     * The last saved count of a title at this store, for the bin page: when,
     * how many, by whom, and which bin (counts saved from 11/8 on). 'recent' =
     * within RECOUNT_WARN_DAYS, so scanning it in a different bin asks first.
     */
    /**
     * Nivessa SKU (the shelf-sticker number, variations.sub_sku) and selling price per product,
     * shown on every shelf-count row so staff can tell copies apart (Jon 11/9).
     */
    protected static function skuPrice(array $ids): array
    {
        if (!$ids) return [];
        $out = [];
        foreach (array_chunk($ids, 2000) as $ch) {
            foreach (\DB::table('variations')->whereIn('product_id', $ch)->whereNull('deleted_at')
                ->orderBy('id')->get(['product_id', 'sub_sku', 'sell_price_inc_tax']) as $v) {
                $pid = (int) $v->product_id;
                if (isset($out[$pid])) continue;
                $out[$pid] = ['nsku' => (string) ($v->sub_sku ?? ''), 'price' => $v->sell_price_inc_tax !== null ? round((float) $v->sell_price_inc_tax, 2) : null];
            }
        }
        return $out;
    }

    /** "Clarissa Smith" -> "Clarissa"; automated counts keep their label. */
    protected static function firstName(string $by): string
    {
        $by = trim($by);
        if ($by === '' || stripos($by, 'auto') === 0) return $by;
        return explode(' ', $by)[0];
    }

    protected static function prevCount(?array $c): ?array
    {
        if (!$c || empty($c['at'])) return null;
        return ['at' => (string) $c['at'], 'qty' => (int) ($c['qty'] ?? 0), 'by' => (string) ($c['by'] ?? ''),
            'bin' => (string) ($c['bin'] ?? ''), 'bin_key' => (string) ($c['bin_key'] ?? ''),
            'recent' => $c['at'] >= now()->subDays(self::RECOUNT_WARN_DAYS)->toDateTimeString(),
            // Last confirmed on the shelf: stored since 12/10, else this count if it found copies.
            'here' => $c['last_here'] ?? ((int) ($c['qty'] ?? 0) > 0 ? ['at' => (string) $c['at'], 'by' => (string) ($c['by'] ?? ''), 'bin' => (string) ($c['bin'] ?? '')] : null)];
    }

    /** Titles the ERP has in stock at this store in one section (format + genre). */
    protected function binItems(int $business_id, int $loc, string $kind, int $sub)
    {
        return \DB::table('products as p')
            ->join('variation_location_details as v', function ($j) use ($loc) { $j->on('v.product_id', '=', 'p.id')->where('v.location_id', '=', $loc); })
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('p.business_id', $business_id)->where('p.is_inactive', 0)->where('v.qty_available', '>', 0)
            ->where(function ($q) use ($kind) { $this->kindQuery($q, $kind); })
            ->where(function ($q) use ($sub) { $sub ? $q->where('p.sub_category_id', $sub) : $q->whereNull('p.sub_category_id')->orWhere('p.sub_category_id', 0); })
            ->select('p.id', 'p.name', 'p.artist', 'p.sku', 'p.bin_position', 'p.listing_location', 'p.discogs_listing_id', 'p.category_id', \DB::raw('SUM(v.qty_available) as qty'), \DB::raw('MIN(COALESCE(p.listed_at, p.created_at)) as listed_at'))
            ->groupBy('p.id', 'p.name', 'p.artist', 'p.sku', 'p.bin_position', 'p.listing_location', 'p.discogs_listing_id', 'p.category_id')
            ->orderByRaw("LOWER(COALESCE(NULLIF(p.artist, ''), p.name))")->get();
    }

    protected static function isSealed(string $kind, string $label): bool
    {
        return in_array($kind, ['vinyl-new', 'cd-new'], true) || stripos($label, 'sealed') !== false;
    }

    /** The sealed section a scan or a Finished tap is for: [business, store, kind, sub, label], or null when it isn't one. */
    protected function passBin(Request $request): ?array
    {
        [$business_id, , $loc] = $this->location($request);
        $kinds = $this->kinds($business_id);
        $kind = (string) $request->input('kind');
        // location() falls back to Hollywood; never write to a store the page didn't ask for.
        if ($loc !== (int) $request->input('location_id') || !isset($kinds[$kind]) || !self::isSealed($kind, $kinds[$kind])) return null;
        $sub = (int) $request->input('sub');
        $name = $sub ? (string) \DB::table('categories')->where('id', $sub)->value('name') : 'No sub-category';
        return [$business_id, $loc, $kind, $sub, $kinds[$kind] . ' / ' . $name];
    }

    /** Save one scan as it happens (sealed sections). Stock changes later, in finish(). */
    public function progress(Request $request)
    {
        if (!auth()->user()->can('product.view')) abort(403);
        $bin = $this->passBin($request);
        $pid = (int) $request->input('product_id');
        if (!$bin || !\DB::table('products')->where('business_id', $bin[0])->where('id', $pid)->exists()) return response()->json(['ok' => false, 'msg' => 'Bad request.'], 422);
        [$business_id, $loc, $kind, $sub] = $bin;
        $raw = $request->input('qty');
        $erp = $request->input('erp');
        $qty = (new ShelfCountPass($business_id, $loc, $kind, $sub))->put($pid, $raw === null || $raw === '' ? null : max(0, (int) $raw), (int) $request->input('base'),
            is_numeric($erp) ? (float) $erp : null, ShelfCountPass::stock($loc, [$pid])[$pid] ?? 0.0, mb_substr((string) $request->input('client'), 0, 40), (string) (auth()->user()->first_name ?? ''));
        return response()->json(['ok' => true, 'qty' => $qty]);
    }

    /**
     * Titles in a sealed section nobody scanned in this count, so not on the
     * shelf. Left alone: counted by a person since the count started or in the
     * last week, arrived since the count started, or already in Discogs Warehouse.
     */
    protected function unscanned(int $business_id, int $loc, string $kind, int $sub, array $pass): array
    {
        $items = $this->binItems($business_id, $loc, $kind, $sub);
        $dgLoc = (int) \DB::table('business_locations')->where('business_id', $business_id)->where('name', 'like', '%Discogs%')->orderBy('id')->value('id');
        $dg = $dgLoc && $dgLoc !== $loc ? $this->discogsFlags($business_id, $dgLoc, $items) : [];
        $counted = $this->lastCounted($business_id, $loc);
        $cut = min((string) $pass['started'], now()->subDays(self::RECOUNT_WARN_DAYS)->toDateTimeString());
        $left = []; $recent = 0;
        foreach ($items as $i) {
            $id = (int) $i->id;
            if (isset($pass['items'][$id]) || ($dg[$id]['wh'] ?? 0) > 0) continue;
            $c = $counted[$id] ?? null;
            if ($c && ($c['at'] ?? '') >= $cut && stripos((string) ($c['by'] ?? ''), 'auto') !== 0) { $recent++; continue; }
            $left[$id] = $i;
        }
        $new = [];
        foreach (array_chunk(array_keys($left), 2000) as $ch) {
            foreach (\DB::table('products')->whereIn('id', $ch)->where('created_at', '>=', $pass['started'])->pluck('id') as $id) $new[(int) $id] = true;
            foreach (\DB::table('purchase_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')->whereIn('l.product_id', $ch)->where('t.location_id', $loc)
                ->where(function ($q) use ($pass) { $q->where('t.created_at', '>=', $pass['started'])->orWhere('t.updated_at', '>=', $pass['started']); })->pluck('l.product_id') as $id) $new[(int) $id] = true;
        }
        return ['rest' => array_values(array_diff_key($left, $new)), 'recent' => $recent, 'arrived' => count($new)];
    }

    /**
     * Sealed section, two buttons (Sarah 12/24):
     *  - "Save, finish later" (rest=0): titles found in full, or marked None, go to the ERP now. Titles still short wait.
     *  - "Finished" (rest=1): every scan goes to the ERP and every title nobody scanned comes out of stock.
     * preview=1 only says what Finished would take out. Works in small batches: the page calls again while 'more' is true.
     */
    public function finish(Request $request)
    {
        if (!auth()->user()->can('product.update')) return response()->json(['ok' => false, 'msg' => 'You do not have permission to change stock. Your scans are saved.'], 403);
        $bin = $this->passBin($request);
        if (!$bin) return response()->json(['ok' => false, 'msg' => 'Bad request.'], 422);
        [$business_id, $loc, $kind, $sub, $label] = $bin;
        $store = new ShelfCountPass($business_id, $loc, $kind, $sub);
        $pass = $store->get();
        $rest = (string) $request->input('rest') === '1';
        if (!$pass) return response()->json(['ok' => false, 'msg' => 'Nothing scanned in this section yet.'], 422);
        $found = count(array_filter($pass['items'], function ($i) { return $i['qty'] > 0; }));
        if ($rest && !$found) return response()->json(['ok' => false, 'msg' => 'Nothing scanned in this section yet, so nothing was taken out.'], 422);
        $now = ShelfCountPass::stock($loc, array_keys($pass['items']));

        if ($request->input('preview')) {
            $u = $this->unscanned($business_id, $loc, $kind, $sub, $pass);
            $sp = self::skuPrice(array_map(function ($i) { return (int) $i->id; }, $u['rest']));
            $short = [];
            foreach ($pass['items'] as $pid => $i) {
                if (!empty($i['saved'])) continue;
                $gone = ($now[$pid] ?? 0) - ShelfCountPass::target((int) $i['qty'], (float) $i['erp'], $now[$pid] ?? 0.0);
                if ($gone > 0) $short[] = $gone;
            }
            return response()->json(['ok' => true, 'scanned' => $found, 'recent' => $u['recent'], 'arrived' => $u['arrived'], 'short_titles' => count($short), 'short_copies' => array_sum($short),
                'rest' => array_map(function ($i) use ($sp) { return ['id' => (int) $i->id, 'name' => $i->name, 'artist' => $i->artist, 'sku' => $i->sku, 'nsku' => $sp[(int) $i->id]['nsku'] ?? '', 'price' => $sp[(int) $i->id]['price'] ?? null, 'erp' => (float) $i->qty]; }, $u['rest'])]);
        }

        $svc = app(ReorderService::class);
        $by = (string) (auth()->user()->first_name ?? '');
        $where = ['bin_key' => $kind . '|' . $sub, 'bin' => mb_substr($label, 0, 80)];
        $room = self::FINISH_BATCH; $problems = [];
        $apply = function (int $pid, int $qty, string $name) use ($svc, $business_id, $loc, $by, $where, &$problems) {
            $svc->saveCount($business_id, $loc, $pid, $qty, $by, [], $where);
            $r = $svc->applyCountToErp($business_id, $loc, $pid, $qty);
            if (!$r['updated'] && $r['note'] !== 'already matches') $problems[] = trim($name . ': ' . $r['note'], ': ');
        };
        foreach ($pass['items'] as $pid => $i) {
            if (!empty($i['saved'])) continue;
            $live = $now[$pid] ?? 0.0;
            $target = ShelfCountPass::target((int) $i['qty'], (float) $i['erp'], $live);
            if (!$rest && $target > 0 && $target < $live) continue;
            if ($room-- <= 0) return response()->json(['ok' => true, 'more' => true, 'problems' => $problems]);
            $apply((int) $pid, $target, (string) \DB::table('products')->where('id', $pid)->value('name'));
            $store->markSaved((int) $pid, (int) $i['qty'], $target, ShelfCountPass::stock($loc, [$pid])[$pid] ?? 0.0);
        }
        if (!$rest) return response()->json(['ok' => true, 'more' => false, 'problems' => $problems]);

        // Read again: someone may have scanned one of these since the page asked.
        $pass = $store->get() ?: $pass;
        $list = $this->unscanned($business_id, $loc, $kind, $sub, $pass)['rest'];
        // Never take out more titles than the person saw and said yes to.
        if (count($list) > (int) $request->input('expect')) return response()->json(['ok' => false, 'changed' => true, 'msg' => 'The list changed while you were looking. Check it again.'], 409);
        $n = 0;
        foreach ($list as $i) {
            if ($room-- <= 0) return response()->json(['ok' => true, 'more' => true, 'took' => $n, 'problems' => $problems]);
            $apply((int) $i->id, 0, (string) $i->name);
            $n++;
        }
        $store->close();
        return response()->json(['ok' => true, 'more' => false, 'took' => $n, 'problems' => $problems]);
    }

    /** Scan one bin: what the ERP expects there, then scan or search each record. */
    public function bin(Request $request)
    {
        if (!auth()->user()->can('product.view')) abort(403);
        [$business_id, $locations, $loc] = $this->location($request);
        $kind = $this->pickKind($request, $business_id);
        $sub = (int) $request->input('sub');
        // Sealed sections keep every scan on the server (Sarah 12/24): bring the count up to date before reading stock.
        $sealed = self::isSealed($kind, $this->kinds($business_id)[$kind] ?? '');
        $pass = $sealed ? (new ShelfCountPass($business_id, $loc, $kind, $sub))->open($loc) : null;
        $items = $this->binItems($business_id, $loc, $kind, $sub);
        // Records given a Discogs kallax or listed on Discogs but still in this store's stock (Jon 12/15):
        // tag them so the counter can move the copy to Discogs Warehouse instead of hunting the bin.
        $dgLoc = (int) \DB::table('business_locations')->where('business_id', $business_id)->where('name', 'like', '%Discogs%')->orderBy('id')->value('id');
        $dg = $dgLoc && $dgLoc !== (int) $loc ? $this->discogsFlags($business_id, $dgLoc, $items) : [];
        $name = $sub ? (string) \DB::table('categories')->where('id', $sub)->value('name') : 'No sub-category';
        $labels = $this->kinds($business_id);
        $counted = $this->lastCounted($business_id, $loc);
        // Genres each title can be moved to: the ones under its own format (Sarah 10/21).
        $genres = [];
        if (auth()->user()->can('product.update')) {
            foreach (\DB::table('categories')->where('business_id', $business_id)->whereNull('deleted_at')
                ->whereIn('parent_id', $items->pluck('category_id')->filter()->unique()->all())->orderBy('name')->get(['id', 'name', 'parent_id']) as $g) {
                $genres[(int) $g->parent_id][] = ['id' => (int) $g->id, 'name' => $g->name];
            }
        }
        $sp = self::skuPrice($items->pluck('id')->map(function ($x) { return (int) $x; })->all());
        // Used + sealed vinyl: Wrong photo asks for the Discogs release id and imports its cover (Jon 12/9).
        $vinylCats = \DB::table('categories')->where('business_id', $business_id)->whereNull('deleted_at')->where('parent_id', 0)
            ->whereIn('name', ['Vinyl - Used', 'Vinyl - Sealed', 'Used Vinyl', 'Sealed Vinyl'])->pluck('id')->map(function ($x) { return (int) $x; })->values()->all();
        $neverSold = $this->neverSoldArtists($business_id, $loc, $items->pluck('artist')->all());
        $never = $this->neverCountedUsed($business_id, $items->pluck('id')->map(function ($x) { return (int) $x; })->all());
        return view('report.shelf_count_bin', ['locations' => $locations, 'loc' => $loc, 'kind' => $kind, 'kindLabel' => $labels[$kind],
            'name' => $name, 'sub' => $sub, 'genres' => (object) $genres, 'vinylCats' => $vinylCats,
            // Wrong photo on posters searches posterswholesale.com (Jon 12/10).
            'posterCats' => \DB::table('categories')->where('business_id', $business_id)->whereNull('deleted_at')->where('parent_id', 0)
                ->where('name', 'like', '%poster%')->pluck('id')->map(function ($x) { return (int) $x; })->values()->all(),
            'items' => $items->map(function ($i) use ($counted, $sp, $neverSold, $dg, $never) { return ['id' => (int) $i->id, 'name' => $i->name, 'artist' => $i->artist, 'sku' => $i->sku, 'nsku' => $sp[(int) $i->id]['nsku'] ?? '', 'price' => $sp[(int) $i->id]['price'] ?? null, 'bin' => (string) ($i->bin_position ?? ''), 'erp' => (float) $i->qty, 'cat' => (int) $i->category_id, 'cnt' => self::prevCount($counted[(int) $i->id] ?? null),
                // Artist has never sold at this store (Jon 12/8).
                'nosold' => isset($neverSold[mb_strtolower(trim((string) $i->artist))]),
                'dg' => $dg[(int) $i->id] ?? null,
                'never' => isset($never[(int) $i->id]),
                // Days in store (Jon 11/16): same listed date the Markdowns page ages from.
                'days' => $i->listed_at ? (int) \Carbon::parse($i->listed_at)->diffInDays(now()) : null]; })->values(),
            'sealed' => $sealed, 'pass' => $pass ? $this->passForPage($business_id, $loc, $pass) : null,
            'binKey' => $kind . '|' . $sub, 'binLabel' => $labels[$kind] . ' / ' . $name, 'dueDays' => self::DUE_DAYS,
            'dgLocName' => $dgLoc && $dgLoc !== (int) $loc ? (string) \DB::table('business_locations')->where('id', $dgLoc)->value('name') : '']);
    }

    /** The open count as the bin page needs it: saved numbers plus details of titles that may not be on the ERP list. */
    protected function passForPage(int $business_id, int $loc, array $pass): array
    {
        $ids = array_map('intval', array_keys($pass['items']));
        $sp = self::skuPrice($ids);
        $stock = ShelfCountPass::stock($loc, $ids);
        $rows = [];
        foreach (array_chunk($ids, 2000) as $ch) {
            foreach (\DB::table('products')->where('business_id', $business_id)->whereIn('id', $ch)->get(['id', 'name', 'artist', 'sku', 'category_id']) as $p) {
                $id = (int) $p->id;
                $rows[] = ['id' => $id, 'name' => $p->name, 'artist' => $p->artist, 'sku' => $p->sku, 'cat' => (int) $p->category_id, 'nsku' => $sp[$id]['nsku'] ?? '', 'price' => $sp[$id]['price'] ?? null,
                    'erp' => $stock[$id] ?? 0.0, 'scanned' => (int) $pass['items'][$id]['qty']];
            }
        }
        return ['items' => $rows, 'by' => self::firstName((string) ($pass['by'] ?? '')), 'at' => (string) ($pass['last'] ?? '')];
    }

    /**
     * Per product: Discogs kallax (listing location), whether a Discogs listing
     * backs it, and copies already in Discogs Warehouse. Only products with a
     * kallax or a listing get a flag.
     */
    protected function discogsFlags(int $business_id, int $dgLoc, $items): array
    {
        $ids = $items->pluck('id')->map(function ($x) { return (int) $x; })->all();
        if (!$ids) return [];
        try {
            $listed = [];
            foreach ($items as $i) if (preg_match('/^\d+$/', (string) $i->discogs_listing_id)) $listed[(int) $i->id] = true;
            foreach (array_chunk($ids, 2000) as $ch) {
                foreach (\DB::table('variations')->whereIn('product_id', $ch)->whereNull('deleted_at')->where('sub_sku', 'like', 'DG-%')->pluck('product_id') as $pid) $listed[(int) $pid] = true;
                if (\Schema::hasTable('discogs_erp_listings')) {
                    foreach (\DB::table('discogs_erp_listings')->whereIn('product_id', $ch)->where('status', 'live')->pluck('product_id') as $pid) $listed[(int) $pid] = true;
                }
            }
            $wh = [];
            foreach (array_chunk($ids, 2000) as $ch) {
                foreach (\DB::table('variation_location_details')->where('location_id', $dgLoc)->whereIn('product_id', $ch)->where('qty_available', '>', 0)
                    ->groupBy('product_id')->select('product_id', \DB::raw('SUM(qty_available) as q'))->get() as $r) $wh[(int) $r->product_id] = (float) $r->q;
            }
            $out = [];
            foreach ($items as $i) {
                $id = (int) $i->id;
                $kx = self::legacyKallax(self::kallaxKey((string) $i->listing_location));
                if ($kx === '' && empty($listed[$id])) continue;
                $out[$id] = ['kallax' => $kx, 'listed' => !empty($listed[$id]), 'wh' => $wh[$id] ?? 0];
            }
            return $out;
        } catch (\Throwable $e) {
            \Log::warning('Shelf count Discogs flags failed: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Shelf count "Move to Discogs Warehouse" (Jon 12/15): the record went to a
     * Discogs kallax but its copy was never moved out of the store, so it keeps
     * showing on the in-store count. Moves copies with a normal stock transfer.
     */
    public function toDiscogs(Request $request)
    {
        if (!auth()->user()->can('product.update')) return response()->json(['ok' => false, 'msg' => 'No permission to change stock.'], 403);
        $business_id = (int) $request->session()->get('user.business_id');
        $pid = (int) $request->input('product_id');
        $loc = (int) $request->input('location_id');
        $qty = max(1, (int) $request->input('qty', 1));
        $dgLoc = \DB::table('business_locations')->where('business_id', $business_id)->where('name', 'like', '%Discogs%')->orderBy('id')->first(['id', 'name']);
        if (!$dgLoc) return response()->json(['ok' => false, 'msg' => 'No Discogs Warehouse location in the ERP.'], 422);
        if (!$pid || !$loc || $loc === (int) $dgLoc->id) return response()->json(['ok' => false, 'msg' => 'Bad request.'], 422);
        if (!\DB::table('business_locations')->where('id', $loc)->where('business_id', $business_id)->exists()) return response()->json(['ok' => false, 'msg' => 'Unknown store.'], 422);
        $p = \DB::table('products')->where('id', $pid)->where('business_id', $business_id)->first(['id', 'name', 'listing_location', 'bin_position']);
        if (!$p) return response()->json(['ok' => false, 'msg' => 'Product not found.'], 404);
        $v = \DB::table('variations')->where('product_id', $pid)->whereNull('deleted_at')->orderBy('id')->first(['id', 'default_purchase_price']);
        $have = $v ? (float) \DB::table('variation_location_details')->where('variation_id', $v->id)->where('location_id', $loc)->value('qty_available') : 0;
        if (!$v || $have < $qty) return response()->json(['ok' => false, 'msg' => 'Not moved: the ERP only has ' . (float) $have . ' here now.'], 422);
        $kx = trim((string) ($p->listing_location ?: $p->bin_position));
        $user = auth()->user();
        try {
            \DB::transaction(function () use ($business_id, $loc, $dgLoc, $pid, $v, $qty, $kx, $user) {
                app(BinMoveController::class)->transfer($business_id, $loc, (int) $dgLoc->id,
                    [['product_id' => $pid, 'variation_id' => (int) $v->id, 'qty' => $qty, 'price' => (float) ($v->default_purchase_price ?? 0)]],
                    'Shelf count: on Discogs' . ($kx !== '' ? ' — location: ' . $kx : '') . ' — by ' . trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')),
                    (int) $user->id);
            });
        } catch (\Throwable $e) {
            \Log::error('Shelf count move to Discogs failed for product ' . $pid . ': ' . $e->getMessage());
            return response()->json(['ok' => false, 'msg' => 'Not moved: the stock transfer failed. Try again or do it by hand.'], 500);
        }
        return response()->json(['ok' => true, 'left' => $have - $qty, 'moved' => $qty, 'to' => $dgLoc->name]);
    }

    /**
     * Artists (lowercased) with no final sale ever at this store (Jon 12/8:
     * red "Artist never sold" on the count). Blank and Various are skipped.
     */
    protected function neverSoldArtists(int $business_id, int $loc, array $artists): array
    {
        $want = []; $orig = [];
        foreach ($artists as $a) {
            $k = mb_strtolower(trim((string) $a));
            if ($k === '' || preg_match('/^various( artists)?$/', $k)) continue;
            $want[$k] = true;
            $orig[trim((string) $a)] = true;
        }
        if (!$want) return [];
        try {
            $sold = [];
            foreach (array_chunk(array_keys($orig), 300) as $ch) {
                $pids = \DB::table('products')->where('business_id', $business_id)->whereIn('artist', $ch)->pluck('artist', 'id')->all();
                foreach (array_chunk(array_keys($pids), 2000) as $pc) {
                    $hit = \DB::table('transaction_sell_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
                        ->where('t.business_id', $business_id)->where('t.location_id', $loc)->where('t.type', 'sell')->where('t.status', 'final')
                        ->whereIn('l.product_id', $pc)->distinct()->pluck('l.product_id')->all();
                    foreach ($hit as $pid) $sold[mb_strtolower(trim((string) ($pids[(int) $pid] ?? '')))] = true;
                }
            }
            return array_diff_key($want, $sold);
        } catch (\Throwable $e) {
            \Log::warning('Shelf count never-sold lookup failed: ' . $e->getMessage());
            return [];
        }
    }

    /** Kallaxes filed by the artist's last name (Jon 12/10: JAZZ). */
    const LAST_NAME_KALLAXES = ['JAZZ'];

    /**
     * Sort key by last name: "Miles Davis" -> "davis miles", "The Oscar Peterson Trio" -> "peterson oscar",
     * "Eddie "Lockjaw" Davis Quintet With Shirley Scott" -> "davis eddie lockjaw". Bands ("The Four Seasons",
     * "Earth, Wind & Fire") and one-word names sort by name without "The".
     */
    protected static function lastNameKey(?string $artist, string $name): string
    {
        $a = trim((string) $artist);
        if ($a === '') { $p = strpos($name, ' - '); $a = $p !== false ? substr($name, 0, $p) : $name; }
        $a = trim(preg_replace('/\s*\(\d+\)/', '', $a)); // Discogs "(2)" anywhere
        if (preg_match('/^various\b/i', $a)) return '~various | ' . mb_strtolower($name); // Various at the end
        $lead = preg_split('/\s+(?:&|and|with|featuring|feat\.?|ft\.?|introducing|presents|plays|\+|\/)\s+|\s*,\s*/i', $a)[0];
        $lead = preg_replace('/^the\s+/i', '', $lead, 1, $hadThe);
        $lead = preg_replace('/^(?:miss|mr\.?|mrs\.?|ms\.?|dr\.?)\s+/i', '', $lead);
        $hadSuffix = 0;
        do {
            $lead = preg_replace('/\s+(?:big band|band|orchestra|trio|quartet|quartette|quintet|quintette|sextet|sextette|septet|octet|octette|nonet|ensemble|group|combo|unit|all[- ]stars?|jazz|fusion|singers|experience|symphony|his men)$/i', '', $lead, 1, $n);
            $hadSuffix += $n;
        } while ($n);
        $words = preg_split('/\s+/', trim(str_replace(['"', "\u{201C}", "\u{201D}"], '', $lead)));
        while (count($words) > 1 && in_array(strtolower(rtrim(end($words), '.,')), ['jr', 'sr', 'ii', 'iii', 'iv'], true)) array_pop($words);
        $person = count($words) >= 2 && count($words) <= 4 && (!$hadThe || $hadSuffix) && !preg_grep('/\d/', $words);
        $k = $person ? end($words) . ' ' . implode(' ', array_slice($words, 0, -1)) : preg_replace('/^the\s+/i', '', $a);
        return mb_strtolower($k) . ' | ' . mb_strtolower($name);
    }

    /**
     * "FL 88" / "fl88" -> "FL88": one key per kallax cube. A slot number after
     * a dot or dash is the same cube (Jon 12/10: "PICO8.158" -> PICO8, not PICO8158/PICO81).
     */
    protected static function kallaxKey(?string $code): string
    {
        $c = strtoupper(trim((string) $code));
        // "LOS ANGELES, CA" is a city, not a shelf (Jon 12/10): treat as no location.
        if (strpos($c, 'LOS ANGELES') !== false) return '';
        // Anything saying JAZZ is one kallax, same for NEW ARRIVAL(S) with any date or genre (Jon 12/10).
        if (strpos($c, 'JAZZ') !== false) return 'JAZZ';
        if (preg_match('/NEW\s*ARRIVAL/', $c)) return 'NEWARRIVALS';
        if (strpos($c, 'ROCK') !== false) return 'ROCK';
        if (strpos($c, 'LATIN') !== false) return 'LATIN';
        // Same cube, different spelling (Jon 12/10): drop notes like "(2)", "(FORMERLY 182)",
        // "(UNDER METAL)", "IN KALLAX"; "HOLLYWOOD A43" / "HOLLY A11" / "A1 HOLLYWOOD" -> HWA43 / HWA11 / HWA1.
        $c = trim(preg_replace('/\s*\([^)]*\)\s*|\s+IN KALLAX$/', ' ', $c));
        $c = preg_replace('/^HOLLY[A-Z]*\s*A\s*(\d+[A-Z]?)$/', 'HWA$1', $c);
        $c = preg_replace('/^A\s*(\d+[A-Z]?)\s+HOLLY[A-Z]*$/', 'HWA$1', $c);
        // Also "C5-12" / "C5- 5" -> C5 (Jon 12/10), same for D5-, G3-. "K-1" (no number before the dash) stays.
        $c = preg_replace('/^([A-Z]+\s*\d+)\s*[.-]\s*\d+$/', '$1', $c);
        return preg_replace('/[^A-Z0-9]/', '', $c);
    }

    /**
     * Old warehouse box names -> today's kallax (Jon 12/12, "Warehouse Organization
     * Project" sheet: AV1 -> FL98, AC5/AC6 -> FL131...). Used for Discogs sold and
     * cancelled history, which still carries the old names. Where one old box went
     * to two kallaxes, the first one in the sheet wins.
     */
    protected static function legacyKallax(string $key): string
    {
        static $map = null;
        if ($map === null) {
            $f = base_path('resources/data/kallax_legacy_map.json');
            $map = is_file($f) ? (array) json_decode((string) file_get_contents($f), true) : [];
        }
        return $map[$key] ?? $key;
    }

    /** Kallax walk order (Sarah 12/10): FL, GL, HWA, PICO, HW, then the rest; numbers in order inside each. */
    protected static function kallaxSort(array $keys): array
    {
        $rank = ['FL' => 0, 'GL' => 1, 'HWA' => 2, 'PICO' => 3, 'HW' => 4, 'NOLOC' => 10];
        usort($keys, function ($a, $b) use ($rank) {
            $pa = strpos($a, 'NOLOC') === 0 ? 'NOLOC' : (preg_match('/^[A-Z]+/', $a, $m) ? $m[0] : '');
            $pb = strpos($b, 'NOLOC') === 0 ? 'NOLOC' : (preg_match('/^[A-Z]+/', $b, $n) ? $n[0] : '');
            return [$rank[$pa] ?? 9, $pa, 0] <=> [$rank[$pb] ?? 9, $pb, 0] ?: strnatcasecmp($a, $b);
        });
        return $keys;
    }

    /**
     * Discogs warehouse count one kallax at a time (Jon 12/10): every cube
     * code (listing location like FL214, GL125, HWA67, PICO30) with how many
     * records the ERP has in it; open one to see each record's photo and tap
     * Here / Not here. Saves through the same count as the bins (ERP stock,
     * website push, Missing list).
     */
    public function kallax(Request $request)
    {
        if (!auth()->user()->can('product.view')) abort(403);
        [$business_id, $locations, $loc] = $this->location($request);
        $rows = \DB::table('products as p')
            ->join('variation_location_details as v', function ($j) use ($loc) { $j->on('v.product_id', '=', 'p.id')->where('v.location_id', '=', $loc); })
            ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
            ->where('p.business_id', $business_id)->where('p.is_inactive', 0)->where('v.qty_available', '>', 0)
            ->groupBy('p.id', 'p.listing_location', 'p.bin_position', 'sc.name')
            ->select('p.id', 'p.listing_location', 'p.bin_position', 'sc.name as genre', \DB::raw('SUM(v.qty_available) as qty'))->get();
        $counted = $this->lastCounted($business_id, $loc);
        $cut = now()->subDays(self::DUE_DAYS)->toDateTimeString();
        $cubes = []; $raw = []; $noLocName = [];
        $pidKey = [];
        // No location (Jon 12/10): one group per ERP genre, e.g. "No location · Rock".
        $keyOf = function (string $code, string $genre) use (&$noLocName) {
            // Old warehouse box names show under today's kallax (Jon 12/12: AV1 -> FL98).
            $k = self::legacyKallax(self::kallaxKey($code));
            if ($k !== '') return $k;
            $gn = trim($genre);
            $k = 'NOLOC' . substr(preg_replace('/[^A-Z0-9]/', '', strtoupper($gn !== '' ? $gn : 'NOGENRE')), 0, 30);
            $noLocName[$k] = $gn !== '' ? $gn : 'no genre';
            return $k;
        };
        foreach ($rows as $r) {
            $code = trim((string) ($r->listing_location ?: $r->bin_position));
            $k = $keyOf($code, (string) $r->genre);
            $pidKey[(int) $r->id] = $k;
            $c = &$cubes[$k];
            $c['key'] = $k; $c['ids'][] = (int) $r->id; $c['units'] = ($c['units'] ?? 0) + (float) $r->qty;
            $raw[$k][$code] = ($raw[$k][$code] ?? 0) + 1;
            $cnt = $counted[(int) $r->id] ?? null;
            if ($cnt && $cnt['at'] >= $cut) $c['checked'] = ($c['checked'] ?? 0) + 1;
            if ($cnt && (!isset($c['last']) || $cnt['at'] > $c['last'])) { $c['last'] = $cnt['at']; $c['last_by'] = self::firstName($cnt['by'] ?? ''); }
            unset($c);
        }
        // Per kallax (Jon 12/10): median + total shelf value of what's here, and units sold
        // on Discogs in the last 12 months from that kallax.
        $sp = self::skuPrice(array_map(function ($r) { return (int) $r->id; }, $rows->all()));
        foreach ($rows as $r) {
            $k = $pidKey[(int) $r->id] ?? null;
            $pr = $sp[(int) $r->id]['price'] ?? null;
            if ($k === null || $pr === null) continue;
            $cubes[$k]['prices'][] = (float) $pr;
            $cubes[$k]['value'] = ($cubes[$k]['value'] ?? 0) + (float) $pr * (float) $r->qty;
        }
        // The ERP books Discogs sales on one placeholder product, so sold counts come from the
        // website's Discogs orders, which keep the location each item was pulled from.
        // 12 months and all time (Jon 12/10). 'since' = oldest order on file with a location.
        $fetchSold = function (int $days) {
            $ck = 'kallax_sold_by_loc_v4_' . $days;
            $v = \Cache::remember($ck, 1800, function () use ($days) {
                $resp = app(WebsiteOrdersController::class)->bridgePost('/erp/kallax-sold', ['days' => $days], 30);
                return ($resp['success'] ?? false) === true ? ['data' => (array) ($resp['data'] ?? []), 'cancelled' => (array) ($resp['cancelled'] ?? []), 'since' => $resp['since'] ?? null, 'cancelled_since' => $resp['cancelled_since'] ?? null] : null;
            });
            if ($v === null) \Cache::forget($ck);
            return $v;
        };
        $soldYr = $fetchSold(365); $soldAll = $fetchSold(0);
        $soldBy = $soldYr ? $soldYr['data'] : null;
        $soldSince = $soldAll['since'] ?? null;
        foreach (['sold' => $soldYr, 'sold_all' => $soldAll] as $field => $src) {
            foreach ((array) ($src['data'] ?? []) as $code => $n) {
                $k = self::legacyKallax(self::kallaxKey((string) $code));
                if ($k !== '' && isset($cubes[$k])) $cubes[$k][$field] = ($cubes[$k][$field] ?? 0) + max(0, (float) $n);
            }
        }
        // Cancelled Discogs orders pulled from each kallax, all time (Jon 12/11, shown in red).
        foreach ((array) ($soldAll['cancelled'] ?? []) as $code => $n) {
            $k = self::legacyKallax(self::kallaxKey((string) $code));
            if ($k !== '' && isset($cubes[$k])) $cubes[$k]['cancelled'] = ($cubes[$k]['cancelled'] ?? 0) + max(0, (float) $n);
        }
        foreach ($cubes as $k => &$c) {
            $pp = $c['prices'] ?? []; sort($pp); $n = count($pp);
            $c['median'] = $n ? ($n % 2 ? $pp[intdiv($n, 2)] : ($pp[$n / 2 - 1] + $pp[$n / 2]) / 2) : null;
            $c['value'] = round((float) ($c['value'] ?? 0), 2);
            // No-location groups can't be matched to a Discogs location: no sold count.
            $c['sold'] = $soldBy === null || strpos($k, 'NOLOC') === 0 ? null : (int) round($c['sold'] ?? 0);
            $c['sold_all'] = $soldAll === null || strpos($k, 'NOLOC') === 0 ? null : (int) round($c['sold_all'] ?? 0);
            $c['cancelled'] = $soldAll === null || strpos($k, 'NOLOC') === 0 ? null : (int) round($c['cancelled'] ?? 0);
            unset($c['prices']);
        }
        unset($c);
        foreach ($cubes as $k => &$c) { arsort($raw[$k]); $c['label'] = $k === '' ? 'No kallax code' : (isset($noLocName[$k]) ? 'No location · ' . $noLocName[$k] : ($k === 'ROCK' || $k === 'LATIN' ? $k : ($k === 'NEWARRIVALS' ? 'NEW ARRIVALS' : ($k === 'JAZZ' ? 'JAZZ' : (preg_match('/^[A-Z]+\d+[A-Z]?$/', $k) || count($raw[$k]) > 3 ? $k : (string) array_key_first($raw[$k])))))); $c['titles'] = count($c['ids']); }
        unset($c);
        $order = self::kallaxSort(array_values(array_filter(array_keys($cubes), function ($k) { return $k !== ''; })));
        if (isset($cubes[''])) $order[] = '';
        $locName = $locations[$loc] ?? '';

        if (!$request->has('code')) {
            $list = array_map(function ($k) use ($cubes) { $c = $cubes[$k]; unset($c['ids']); return $c; }, $order);
            // Sort (Jon 12/11): most/least cancelled, most/least active (sold last 12 months).
            // Kallaxes with no Discogs numbers (no-location groups) go last either way.
            $sorts = ['cancel_most' => ['cancelled', -1], 'cancel_least' => ['cancelled', 1], 'active_most' => ['sold', -1], 'active_least' => ['sold', 1]];
            $sort = (string) $request->input('sort', '');
            if (isset($sorts[$sort])) {
                [$f, $dir] = $sorts[$sort];
                usort($list, function ($a, $b) use ($f, $dir) {
                    $va = $a[$f] ?? null; $vb = $b[$f] ?? null;
                    if ($va === null || $vb === null) return ($va === null) <=> ($vb === null);
                    return $dir * ($va <=> $vb) ?: strnatcasecmp($a['key'], $b['key']);
                });
            } else {
                $sort = '';
            }
            return view('report.shelf_count_kallax_list', ['locations' => $locations, 'loc' => $loc, 'locName' => $locName, 'cubes' => $list, 'dueDays' => self::DUE_DAYS, 'sort' => $sort, 'since' => $soldSince ? \Carbon\Carbon::parse($soldSince)->format('n/Y') : null, 'cancelledSince' => !empty($soldAll['cancelled_since']) ? \Carbon\Carbon::parse($soldAll['cancelled_since'])->format('n/Y') : null]);
        }

        $codeIn = strtoupper(trim((string) $request->input('code')));
        $key = strpos($codeIn, 'NOLOC') === 0 ? preg_replace('/[^A-Z0-9]/', '', $codeIn) : self::legacyKallax(self::kallaxKey($codeIn));
        $cube = $cubes[$key] ?? ['key' => $key, 'label' => (string) $request->input('code'), 'ids' => [], 'titles' => 0];
        $pos = array_search($key, $order, true);
        $next = $pos !== false && isset($order[$pos + 1]) ? $cubes[$order[$pos + 1]] : null;
        $prev = $pos !== false && $pos > 0 ? $cubes[$order[$pos - 1]] : null;
        $items = collect();
        foreach (array_chunk($cube['ids'], 2000) as $ch) {
            $items = $items->merge(\DB::table('products as p')
                ->join('variation_location_details as v', function ($j) use ($loc) { $j->on('v.product_id', '=', 'p.id')->where('v.location_id', '=', $loc); })
                ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
                ->whereIn('p.id', $ch)
                ->groupBy('p.id', 'p.name', 'p.artist', 'p.sku', 'p.listing_location', 'p.condition', 'p.sleeve_condition', 'c.name')
                ->select('p.id', 'p.name', 'p.artist', 'p.sku', 'p.listing_location', 'p.condition', 'p.sleeve_condition', 'c.name as cat', \DB::raw('SUM(v.qty_available) as qty'))->get());
        }
        $byLast = in_array($key, self::LAST_NAME_KALLAXES, true);
        $items = $items->sortBy(function ($i) use ($byLast) {
            return $byLast ? self::lastNameKey($i->artist, (string) $i->name) : mb_strtolower((string) ($i->artist ?: $i->name));
        })->values();
        $sp = self::skuPrice($items->pluck('id')->map(function ($x) { return (int) $x; })->all());
        $binKey = 'kallax|' . $key;
        $out = $items->map(function ($i) use ($sp, $counted, $cut, $binKey) {
            $c = $counted[(int) $i->id] ?? null;
            // Already checked in this kallax this month: show it as answered.
            $state = ($c && $c['at'] >= $cut && ($c['bin_key'] ?? '') === $binKey) ? ((int) $c['qty'] > 0 ? 'here' : 'gone') : null;
            return ['id' => (int) $i->id, 'name' => $i->name, 'artist' => $i->artist, 'sku' => $i->sku, 'cat' => (string) $i->cat,
                'nsku' => $sp[(int) $i->id]['nsku'] ?? '', 'price' => $sp[(int) $i->id]['price'] ?? null, 'erp' => (float) $i->qty,
                'state' => $state, 'cnt' => self::prevCount($c),
                // Media + cover grade (Sarah 12/18).
                'media' => ProductController::gradeShort($i->condition ?? null), 'cover' => ProductController::gradeShort($i->sleeve_condition ?? null)];
        })->values();
        // Discogs vs ERP for this kallax (Jon 12/14): listings Discogs had here at the last full
        // nightly pass, next to what the ERP lists, so staff can see the sync is working.
        $discogsCheck = null;
        if (stripos($locName, 'discogs') !== false && ($lc = \App\Services\DiscogsInventorySyncService::lastCounts())) {
            $n = 0;
            foreach ((array) ($lc['counts'] ?? []) as $raw => $c) if (self::legacyKallax(self::kallaxKey((string) $raw)) === $key) $n += (int) $c;
            $discogsCheck = ['discogs' => $n, 'at' => \Carbon\Carbon::parse($lc['at'])->format('n/j g:ia')];
        }
        $lastSync = \Cache::get('discogs_inventory_sync_last');
        $nearMissing = $this->nearMissing($business_id, $loc, $key, $counted);
        return view('report.shelf_count_kallax', ['locations' => $locations, 'loc' => $loc, 'locName' => $locName, 'nearMissing' => $nearMissing,
            'discogsCheck' => $discogsCheck, 'isDiscogsLoc' => stripos($locName, 'discogs') !== false,
            'lastSync' => $lastSync ? \Carbon\Carbon::parse($lastSync['at'])->format('n/j g:ia') : null,
            'label' => $cube['label'], 'key' => $key, 'byLast' => $byLast, 'binKey' => $binKey, 'items' => $out,
            'next' => $next ? ['key' => $next['key'], 'label' => $next['label'], 'titles' => $next['titles']] : null,
            'prev' => $prev ? ['key' => $prev['key'], 'label' => $prev['label']] : null,
            'pos' => $pos === false ? null : $pos + 1, 'total' => count($order),
            'stats' => ['median' => $cube['median'] ?? null, 'value' => $cube['value'] ?? 0, 'sold' => $cube['sold'] ?? null, 'sold_all' => $cube['sold_all'] ?? null,
                'since' => $soldSince ? \Carbon\Carbon::parse($soldSince)->format('n/Y') : null]]);
    }

    /** How far back "Missing from nearby kallaxes" looks (Jon 12/14). */
    const NEAR_MISSING_DAYS = 90;
    /** Kallaxes on each side that count as nearby (FL85 -> FL82..FL88). */
    const NEAR_MISSING_SPAN = 3;

    /**
     * Records saved as "Not here" in this kallax or the ones next to it in the last
     * NEAR_MISSING_DAYS days, still at 0 in the ERP (Jon 12/14: when a row of records
     * shifted into the next cube, find them all at once instead of searching one by one).
     */
    protected function nearMissing(int $business_id, int $loc, string $key, array $counted): array
    {
        $isNear = function (string $k) use ($key) {
            if ($k === $key) return 0;
            if (!preg_match('/^([A-Z]+)(\d+)$/', $key, $a) || !preg_match('/^([A-Z]+)(\d+)$/', $k, $b) || $a[1] !== $b[1]) return null;
            $d = abs((int) $a[2] - (int) $b[2]);
            return $d <= self::NEAR_MISSING_SPAN ? $d : null;
        };
        $cut = now()->subDays(self::NEAR_MISSING_DAYS)->toDateTimeString();
        $cand = [];
        foreach ($counted as $pid => $c) {
            $bk = (string) ($c['bin_key'] ?? '');
            if ((int) ($c['qty'] ?? 1) !== 0 || strpos($bk, 'kallax|') !== 0 || (string) ($c['at'] ?? '') < $cut) continue;
            $from = substr($bk, 7);
            $d = $isNear($from);
            if ($d === null) continue;
            $cand[(int) $pid] = ['from' => $from, 'dist' => $d, 'at' => (string) $c['at'], 'by' => self::firstName((string) ($c['by'] ?? ''))];
        }
        if (!$cand) return [];
        // Still missing: nothing in stock here (a copy found since is not listed).
        $stock = \DB::table('variation_location_details')->where('location_id', $loc)->whereIn('product_id', array_keys($cand))
            ->groupBy('product_id')->select('product_id', \DB::raw('SUM(qty_available) as q'))->pluck('q', 'product_id');
        $ids = array_values(array_filter(array_keys($cand), function ($id) use ($stock) { return (float) ($stock[$id] ?? 0) <= 0; }));
        if (!$ids) return [];
        $rows = \DB::table('products')->where('business_id', $business_id)->where('is_inactive', 0)->whereIn('id', $ids)->get(['id', 'name', 'artist', 'sku']);
        $sp = self::skuPrice($rows->pluck('id')->map(function ($x) { return (int) $x; })->all());
        $out = [];
        foreach ($rows as $r) {
            $c = $cand[(int) $r->id];
            $out[] = ['id' => (int) $r->id, 'name' => $r->name, 'artist' => $r->artist, 'sku' => $r->sku,
                'nsku' => $sp[(int) $r->id]['nsku'] ?? '', 'price' => $sp[(int) $r->id]['price'] ?? null,
                'from' => $c['from'], 'dist' => $c['dist'], 'at' => $c['at'], 'by' => $c['by']];
        }
        usort($out, function ($a, $b) { return [$a['dist'], $a['from'], mb_strtolower((string) ($a['artist'] ?: $a['name']))] <=> [$b['dist'], $b['from'], mb_strtolower((string) ($b['artist'] ?: $b['name']))]; });
        return array_slice($out, 0, 200);
    }

    /** The photo nivessa.com shows for each title (Jon 12/8), loaded after the bin page. */
    public function photos(Request $request)
    {
        // Also used by "Do we have it?", which cashiers can open.
        if (!auth()->user()->can('product.view') && !auth()->user()->can('sell.create')) abort(403);
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', (string) $request->input('ids'))))));
        if (!$ids) return response()->json(['ok' => true, 'data' => (object) []]);
        $resp = app(WebsiteOrdersController::class)->bridgePost('/erp/product-images', ['ids' => array_slice($ids, 0, 3000)], 30);
        if ($resp === null || ($resp['success'] ?? false) !== true) return response()->json(['ok' => false, 'msg' => 'Could not reach the website.']);
        $base = 'https://nivessa.com/api/v1/discogs-image?size=thumb&release_id=';
        $out = [];
        foreach (($resp['data'] ?? []) as $pid => $r) {
            $img = $r['image'] ?? null;
            if (!$img && !empty($r['releaseId'])) $img = $base . rawurlencode((string) $r['releaseId']);
            $out[(int) $pid] = ['img' => $img, 'rejected' => !empty($r['rejected'])];
        }
        return response()->json(['ok' => true, 'data' => (object) $out]);
    }

    /**
     * "Wrong photo" on shelf count (Jon 12/8): removes the cover from
     * nivessa.com right away and from the ERP product, so syncs don't bring
     * it back. Old values kept in an admin snapshot.
     */
    public function wrongPhoto(Request $request)
    {
        if (!auth()->user()->can('product.update')) abort(403);
        $business_id = (int) $request->session()->get('user.business_id');
        $id = (int) $request->input('product_id');
        $p = \DB::table('products')->where('business_id', $business_id)->where('id', $id)->first(['id', 'name', 'artist', 'image']);
        if (!$p) return response()->json(['ok' => false, 'msg' => 'Product not found.'], 404);
        $resp = app(WebsiteOrdersController::class)->bridgePost('/erp/product-image-wrong', ['pos_product_id' => $id], 20);
        if ($resp === null || ($resp['success'] ?? false) !== true) {
            return response()->json(['ok' => false, 'msg' => $resp['message'] ?? 'Could not reach the website. Try again.'], 502);
        }
        try {
            if ($p->image) \DB::table('products')->where('id', $p->id)->update(['image' => null, 'updated_at' => now()]);
            \Storage::disk('local')->put('admin-snapshots/shelfcount-wrong-photo-' . now()->format('Y-m-d_His_u') . '.json', json_encode([
                'user_id' => auth()->id(), 'product_id' => (int) $p->id, 'name' => ($p->artist ? $p->artist . ' - ' : '') . $p->name,
                'old_erp_image' => $p->image, 'old_website_image' => $resp['old'] ?? null,
            ], JSON_PRETTY_PRINT));
        } catch (\Throwable $e) {
            \Log::warning('Shelf count wrong photo ERP clear failed: ' . $e->getMessage());
        }
        return response()->json(['ok' => true]);
    }

    /**
     * Wrong photo on a poster (Jon 12/10): search posterswholesale.com by title and
     * return its product photos to pick from. Read-only scrape of their search page.
     */
    public function posterSearch(Request $request)
    {
        if (!auth()->user()->can('product.update')) abort(403);
        $q = trim(preg_replace('/\s+/', ' ', (string) $request->input('q')));
        if (mb_strlen($q) < 2) return response()->json(['ok' => true, 'items' => []]);
        try {
            $ch = curl_init('https://www.posterswholesale.com/store/Search.aspx?SearchTerms=' . rawurlencode(mb_substr($q, 0, 80)));
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 20,
                CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (NivessaPlaylist shelf count)', 'Accept: text/html']]);
            $html = (string) curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        } catch (\Throwable $e) { $html = ''; $code = 0; }
        if ($code !== 200 || $html === '') return response()->json(['ok' => false, 'msg' => 'Could not reach posterswholesale.com.']);
        $items = [];
        if (preg_match_all("~<img[^>]*class='CategoryProductThumbnail'[^>]*src='([^']+)'[^>]*alt='([^']*)'~i", $html, $m, PREG_SET_ORDER)) {
            foreach ($m as $x) {
                $thumb = html_entity_decode($x[1]);
                $full = preg_replace('~^/resize~i', '', preg_replace('~\?.*$~', '', $thumb));
                $base = 'https://www.posterswholesale.com';
                $key = strtolower($full);
                if (isset($items[$key])) continue;
                $items[$key] = ['thumb' => $base . $thumb, 'img' => $base . $full, 'title' => trim(html_entity_decode($x[2]))];
                if (count($items) >= 24) break;
            }
        }
        return response()->json(['ok' => true, 'items' => array_values($items)]);
    }

    /**
     * Set a product's photo from a picked or pasted link (Jon 12/10: posters from
     * posterswholesale.com, toys from Temu). A page link is tried for its og:image.
     * Saves on the ERP product and pushes the new photo to nivessa.com.
     */
    public function setPhoto(Request $request)
    {
        if (!auth()->user()->can('product.update')) abort(403);
        $business_id = (int) $request->session()->get('user.business_id');
        $id = (int) $request->input('product_id');
        $url = trim((string) $request->input('image_url'));
        $p = \App\Product::where('business_id', $business_id)->where('id', $id)->first();
        if (!$p) return response()->json(['ok' => false, 'msg' => 'Product not found.'], 404);
        if (!self::publicHttpUrl($url)) return response()->json(['ok' => false, 'msg' => 'That is not a web link (it should start with https://).'], 422);
        $pc = app(\App\Http\Controllers\ProductController::class);
        $file = $pc->downloadRemoteProductImage($url);
        $src = $url;
        if (!$file) {
            // A product page instead of an image: use the photo it shares (og:image).
            try {
                $ch = curl_init($url);
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_CONNECTTIMEOUT => 6, CURLOPT_TIMEOUT => 15,
                    CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131 Safari/537.36', 'Accept: text/html']]);
                $html = (string) curl_exec($ch);
                curl_close($ch);
                if (preg_match('~<meta[^>]+property=["\']og:image["\'][^>]+content=["\']([^"\']+)~i', $html, $m)
                    || preg_match('~<meta[^>]+content=["\']([^"\']+)["\'][^>]+property=["\']og:image["\']~i', $html, $m)) {
                    $og = html_entity_decode($m[1]);
                    if (self::publicHttpUrl($og)) { $file = $pc->downloadRemoteProductImage($og); $src = $og; }
                }
            } catch (\Throwable $e) {}
        }
        if (!$file) return response()->json(['ok' => false, 'msg' => 'Could not get a photo from that link. On your phone, press and hold the photo and pick "Copy image address", then paste that.'], 422);
        $old = $p->image;
        $p->image = $file;
        $p->product_custom_field1 = $src;
        $p->save();
        try {
            \Storage::disk('local')->put('admin-snapshots/shelfcount-set-photo-' . now()->format('Y-m-d_His_u') . '.json', json_encode([
                'user_id' => auth()->id(), 'product_id' => (int) $p->id, 'name' => ($p->artist ? $p->artist . ' - ' : '') . $p->name, 'old_erp_image' => $old, 'new_erp_image' => $file, 'source' => $src,
            ], JSON_PRETTY_PRINT));
        } catch (\Throwable $e) {}
        $pc->notifyWebsiteProductImageRefresh($p->id);
        return response()->json(['ok' => true, 'img' => $src]);
    }

    /** https link to a public host (no localhost / private network). */
    protected static function publicHttpUrl(string $url): bool
    {
        if (!preg_match('~^https?://~i', $url) || !filter_var($url, FILTER_VALIDATE_URL)) return false;
        $host = (string) parse_url($url, PHP_URL_HOST);
        if ($host === '' || preg_match('~^(localhost|.*\.local|.*\.internal)$~i', $host)) return false;
        $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);
        return (bool) filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    /**
     * Wrong genre spotted while counting (Sarah 10/21): move one title to
     * another genre of its format. Same writer as Genre fix, so it's undoable
     * from Admin action history and the website updates.
     */
    public function setGenre(Request $request)
    {
        if (!auth()->user()->can('product.update')) abort(403);
        $business_id = (int) $request->session()->get('user.business_id');
        $id = (int) $request->input('product_id');
        $sub = (int) $request->input('sub_id');
        $p = \DB::table('products')->where('business_id', $business_id)->where('id', $id)->first(['name', 'category_id']);
        $g = \DB::table('categories')->where('business_id', $business_id)->where('id', $sub)->whereNull('deleted_at')->first(['name', 'parent_id']);
        if (!$p || !$g || (int) $g->parent_id !== (int) $p->category_id) return response()->json(['ok' => false, 'msg' => 'That genre is not under this format.'], 422);
        $n = app(GenreFixController::class)->write($business_id, [$id => $sub], 'shelf count: ' . $p->name . ' -> ' . $g->name);
        if ($n === null) return response()->json(['ok' => false, 'msg' => 'Could not save. Try again.'], 500);
        return response()->json(['ok' => true, 'genre' => $g->name]);
    }

    /**
     * Misspelled title or artist spotted while counting (Clarissa 11/12,
     * "AVRIL LAGIGNE"): fix it right from the bin. Saved as a
     * product-quote-cleanup snapshot so Admin action history can undo it,
     * and pushed to nivessa.com (artist included).
     */
    public function setName(Request $request)
    {
        if (!auth()->user()->can('product.update')) abort(403);
        $business_id = (int) $request->session()->get('user.business_id');
        $id = (int) $request->input('product_id');
        $name = trim(preg_replace('/\s+/u', ' ', (string) $request->input('name')));
        $artist = trim(preg_replace('/\s+/u', ' ', (string) $request->input('artist')));
        if ($name === '') return response()->json(['ok' => false, 'msg' => 'The title can\'t be blank.'], 422);
        if (mb_strlen($name) > 255 || mb_strlen($artist) > 255) return response()->json(['ok' => false, 'msg' => 'That is too long.'], 422);
        $p = \DB::table('products')->where('business_id', $business_id)->where('id', $id)->first(['id', 'name', 'artist']);
        if (!$p) return response()->json(['ok' => false, 'msg' => 'Product not found.'], 404);
        $newArtist = $artist === '' ? null : $artist;
        if ($p->name === $name && (string) $p->artist === (string) $newArtist) return response()->json(['ok' => true, 'name' => $name, 'artist' => $newArtist]);
        $row = ['id' => (int) $p->id, 'old_name' => $p->name, 'new_name' => $name, 'old_artist' => $p->artist, 'new_artist' => $newArtist];
        $ts = now()->format('Y-m-d_His_u');
        $file = "admin-snapshots/product-quote-cleanup-shelfcount-{$ts}.json";
        try {
            \DB::table('products')->where('id', $p->id)->update(['name' => $name, 'artist' => $newArtist, 'updated_at' => now()]);
            \Storage::disk('local')->put($file, json_encode([
                'timestamp' => $ts, 'action' => 'product-quote-cleanup', 'user_id' => auth()->id(), 'business_id' => $business_id,
                'source_name' => 'Shelf count name fix: ' . ($p->artist ? $p->artist . ' - ' : '') . $p->name,
                'target_name' => ($newArtist ? $newArtist . ' - ' : '') . $name,
                'rows' => [$row + ['old' => $p->name, 'new' => $name]],
            ], JSON_PRETTY_PRINT));
        } catch (\Throwable $e) {
            \Log::error('Shelf count name fix failed: ' . $e->getMessage());
            return response()->json(['ok' => false, 'msg' => 'Could not save. Try again.'], 500);
        }
        $pid = (int) $p->id;
        app()->terminating(function () use ($pid) {
            try { (new \App\Services\NivessaStockNotifier())->pushProductChanged([$pid], ['artist']); } catch (\Throwable $e) { \Log::warning('Shelf count name fix website push failed: ' . $e->getMessage()); }
        });
        return response()->json(['ok' => true, 'name' => $name, 'artist' => $newArtist]);
    }

    /** Barcode (or words) -> product, for the scan box. */
    /**
     * Not in the ERP? Add it from the count (Jon 11/6: "add it to our system and
     * make a purchase with the least work possible"). Step 1: look the scanned
     * barcode up on Discogs (same format as this bin) and suggest name, artist,
     * cover and a price. Nothing is saved here.
     */
    public function barcodeInfo(Request $request)
    {
        if (!auth()->user()->can('product.create')) abort(403);
        $business_id = (int) $request->session()->get('user.business_id');
        $code = preg_replace('/[\s-]+/', '', (string) $request->input('code'));
        $kind = $this->pickKind($request, $business_id);
        $isNew = substr($kind, -4) === '-new';
        $out = ['found' => false, 'name' => '', 'artist' => '', 'image_url' => null, 'discogs_release_id' => null, 'price' => null, 'price_note' => null];
        if (!preg_match('/^\d{8,14}$/', $code)) return response()->json($out);
        try {
            $svc = new \App\Services\DiscogsService($business_id);
            if (!$svc->isConfigured()) return response()->json($out);
            // Try the barcode as scanned, then with leading zeros dropped / one or two added
            // (Jon 11/6): a UPC often reads as a 13-digit EAN with a leading 0 and Discogs stores either.
            $tries = array_values(array_unique(array_filter([$code, ltrim($code, '0'), '0' . $code, '00' . $code],
                function ($c) { return preg_match('/^\d{8,14}$/', $c); })));
            $res = null;
            foreach ($tries as $n => $c) {
                if ($n > 0) usleep(300000);
                $res = $svc->searchByBarcode($c);
                if (!empty($res['data']->results)) break;
            }
            $want = strpos($kind, 'vinyl-') === 0 ? 'vinyl' : (strpos($kind, 'cd-') === 0 ? 'cd' : null);
            $hits = [];
            foreach ((array) ($res['data']->results ?? []) as $x) {
                $fmts = mb_strtolower(implode(' ', (array) ($x->format ?? [])));
                if ($want === 'vinyl' && strpos($fmts, 'vinyl') === false) continue;
                if ($want === 'cd' && !preg_match('/\bcd\b/', $fmts)) continue;
                $hits[] = $x;
            }
            if (!$hits) $hits = (array) ($res['data']->results ?? []);
            if (!$hits) return response()->json($out);
            // The pressing most people own.
            usort($hits, function ($a, $b) { return ((int) ($b->community->have ?? 0)) <=> ((int) ($a->community->have ?? 0)); });
            $rid = (int) $hits[0]->id;
            $rel = $svc->getReleaseById($rid);
            if (!empty($rel['data']) && is_object($rel['data'])) {
                $m = (new \App\Services\DiscogsReleaseImportMapper())->mapFromApiPayload($business_id, $rel['data'], $rid);
                $out['name'] = (string) ($m['name'] ?? '');
                $out['artist'] = (string) ($m['artist'] ?? '');
                $out['image_url'] = $m['image_url'] ?? null;
            } else {
                $parts = explode(' - ', (string) ($hits[0]->title ?? ''), 2);
                $out['artist'] = trim(preg_replace('/\s*\(\d+\)$/', '', $parts[0]));
                $out['name'] = trim($parts[1] ?? $parts[0]);
                $out['image_url'] = $hits[0]->cover_image ?? null;
            }
            $out['found'] = true;
            $out['discogs_release_id'] = $rid;
            // Price hint: Discogs suggestion for Mint (sealed) or VG+ (used), rounded to whole dollars.
            $ps = $svc->getPriceSuggesions($rid);
            $grade = $isNew ? 'Mint (M)' : 'Very Good Plus (VG+)';
            $v = null;
            foreach ((array) ($ps['data'] ?? []) as $cond => $p) { if ($cond === $grade) $v = (float) ($p->value ?? 0); }
            if ($v && $v > 0) { $out['price'] = max(1, round($v)); $out['price_note'] = 'Discogs ' . ($isNew ? 'Mint' : 'VG+') . ' suggests $' . number_format($v, 2); }
        } catch (\Throwable $e) {
            \Log::warning('shelf-count barcodeInfo ' . $code . ': ' . $e->getMessage());
        }
        return response()->json($out);
    }

    /**
     * Step 2: create it the same way Mass Add does (duplicate guard, sealed =
     * barcode SKU, Discogs cover, opening stock = the purchase) with 1 copy at
     * this store, in this bin's format and genre. Returns the product so the
     * page counts it right away. If it already exists, that product is returned.
     */
    public function quickAdd(Request $request)
    {
        if (!auth()->user()->can('product.create')) abort(403);
        [$business_id, $locations, $loc] = $this->location($request);
        $kind = $this->pickKind($request, $business_id);
        $sub = (int) $request->input('sub');
        $name = trim((string) $request->input('name'));
        $artist = trim((string) $request->input('artist'));
        $price = (float) $request->input('price');
        $qty = max(1, (int) $request->input('qty', 1));
        $code = preg_replace('/[\s-]+/', '', (string) $request->input('code'));
        if ($name === '') return response()->json(['ok' => false, 'msg' => 'Type the title.'], 422);
        if ($price <= 0) return response()->json(['ok' => false, 'msg' => 'Type the selling price.'], 422);

        // Format = this bin's: the genre's parent, else the kind's category.
        $catId = $sub ? (int) \DB::table('categories')->where('business_id', $business_id)->where('id', $sub)->value('parent_id') : 0;
        if (!$catId && strpos($kind, 'cat-') === 0) $catId = (int) substr($kind, 4);
        if (!$catId) {
            $q = \DB::table('categories as c')->where('c.business_id', $business_id)->where('c.parent_id', 0)->whereNull('c.deleted_at');
            $this->kindQuery($q, $kind);
            $catId = (int) $q->orderBy('c.id')->value('c.id');
        }
        if (!$catId) return response()->json(['ok' => false, 'msg' => 'Could not tell which category this bin is.'], 422);
        $catName = strtolower((string) \DB::table('categories')->where('id', $catId)->value('name'));
        $sealed = strpos($catName, 'sealed') !== false || substr($kind, -4) === '-new';
        // The scanned barcode is the SKU, sealed or used (Jon 11/6: no labels), so the next scan finds it.
        // Not a barcode (typed text): the ERP makes a SKU.
        $sku = preg_match('/^\d{8,14}$/', $code) ? $code : '';

        $row = [
            'name' => $name, 'artist' => $artist, 'sku' => $sku,
            'category_id' => $catId, 'sub_category_id' => $sub ?: null,
            'single_dsp_inc_tax' => $price, 'single_dpp_inc_tax' => 0,
            'business_locations' => [$loc],
            'stock_locations' => [$loc => ['stock' => $qty]],
            'image_url' => $request->input('image_url') ?: null,
            'discogs_release_id' => (int) $request->input('discogs_release_id') ?: null,
        ];
        $sub_req = Request::create('/product/mass-store', 'POST', ['products' => [$row]]);
        $sub_req->setLaravelSession($request->session());
        $sub_req->setUserResolver($request->getUserResolver());
        $sub_req->headers->set('X-Requested-With', 'XMLHttpRequest');
        $sub_req->headers->set('Accept', 'application/json');
        $resp = app(\App\Http\Controllers\ProductController::class)->massStore($sub_req);
        $j = json_decode($resp->getContent(), true) ?: [];
        if (empty($j['success'])) {
            $err = $j['errors'] ?? null;
            $msg = $err ? implode(' ', array_map(function ($e) { return is_array($e) ? implode(' ', $e) : $e; }, $err)) : ($j['error'] ?? ($j['msg'] ?? 'Could not add it.'));
            return response()->json(['ok' => false, 'msg' => $msg], 422);
        }
        $existing = false;
        $pid = (int) ($j['product_ids'][0] ?? 0);
        if (!$pid && !empty($j['duplicates_skipped'][0]['existing_product_id'])) { $pid = (int) $j['duplicates_skipped'][0]['existing_product_id']; $existing = true; }
        $p = \DB::table('products')->where('business_id', $business_id)->where('id', $pid)->first(['id', 'name', 'artist', 'sku']);
        if (!$p) return response()->json(['ok' => false, 'msg' => 'Could not add it.'], 422);
        return response()->json(['ok' => true, 'existing' => $existing,
            'item' => ['id' => (int) $p->id, 'name' => $p->name, 'artist' => $p->artist, 'sku' => $p->sku] + (self::skuPrice([(int) $p->id])[(int) $p->id] ?? []),
            'edit_url' => action('ProductController@edit', [(int) $p->id])]);
    }

    /**
     * Kallax page "Sync from Discogs" (Jon 12/14): pull the newest Discogs listings (where
     * anything missing always is) and add whatever the ERP doesn't have, then say how
     * many landed in this kallax. One at a time across the store.
     */
    public function kallaxSync(Request $request)
    {
        if (!auth()->user()->can('product.view')) abort(403);
        @set_time_limit(150);
        $business_id = (int) $request->session()->get('user.business_id');
        $key = self::legacyKallax(self::kallaxKey((string) $request->input('code', '')));
        // Laravel 5.8's file cache has no locks: add() only succeeds when the key isn't there.
        if (!\Cache::add('discogs-kallax-sync-running', 1, now()->addSeconds(150))) return response()->json(['ok' => false, 'msg' => 'A sync is already running. Try again in a minute.'], 429);
        try {
            $res = \App\Services\DiscogsInventorySyncService::run($business_id, (int) auth()->id(), [
                'commit' => true, 'max_pages' => 5, 'retries' => 3, 'retry_sleep' => 8, 'page_sleep_us' => 600000,
            ]);
        } finally {
            \Cache::forget('discogs-kallax-sync-running');
        }
        $here = 0;
        foreach ($res['created_locations'] as $raw => $c) if ($key !== '' && self::legacyKallax(self::kallaxKey((string) $raw)) === $key) $here += $c;
        if ($res['error'] && !$res['seen']) return response()->json(['ok' => false, 'msg' => 'Discogs is busy right now (shared with the website syncs). Try again in a minute.'], 503);
        return response()->json(['ok' => true, 'created' => $res['created'], 'created_here' => $here, 'checked' => $res['seen'],
            'msg' => 'Checked the newest ' . number_format($res['seen']) . ' Discogs listings. '
                . ($res['created'] ? 'Added ' . $res['created'] . ' missing record' . ($res['created'] == 1 ? '' : 's') . ($key !== '' ? ', ' . $here . ' in ' . $key : '') . '.' : 'Nothing was missing.')]);
    }

    /** Most "Keep it here" moves one person can make per day (Jon 12/13). */
    const KALLAX_MOVE_DAILY_CAP = 200;

    /**
     * Kallax count "Keep it here" (Jon 12/13): a record found in this kallax that the ERP
     * has in another one stays where it is. Its location becomes this kallax in the ERP
     * and on its Discogs listing(s) (location only, everything else sent back as it was),
     * so the next order sends the picker here. Logged in kallax_moves for undo.
     */
    public function kallaxMove(Request $request)
    {
        if (!auth()->user()->can('product.update')) return response()->json(['ok' => false, 'msg' => 'No permission to change products.'], 403);
        if (!ReorderController::canKallaxRemove()) return response()->json(['ok' => false, 'msg' => 'Only admin, Fateen, Clarissa and Nick can move records between kallaxes. Put it back for now and tell one of them.'], 403);
        $business_id = (int) $request->session()->get('user.business_id');
        $pid = (int) $request->input('product_id');
        // Any kallax the person picks (Jon 12/13), spelled however: "fl 85" / old box "AV1" -> FL85 / FL98.
        $to = self::legacyKallax(self::kallaxKey((string) $request->input('to')));
        if (!$pid || !preg_match('/^[A-Z0-9]{1,40}$/', $to) || strpos($to, 'NOLOC') === 0) return response()->json(['ok' => false, 'msg' => 'Bad request.'], 422);
        $p = \DB::table('products')->where('id', $pid)->where('business_id', $business_id)->first(['id', 'name', 'listing_location', 'bin_position', 'discogs_listing_id']);
        if (!$p) return response()->json(['ok' => false, 'msg' => 'Product not found.'], 404);
        $from = trim((string) ($p->listing_location ?: $p->bin_position));
        if ($from !== '' && self::legacyKallax(self::kallaxKey($from)) === $to) return response()->json(['ok' => true, 'msg' => 'Already in ' . $to . '.', 'discogs' => []]);
        $capKey = 'kallax_move:' . auth()->id() . ':' . now()->format('Y-m-d');
        if ((int) \Cache::get($capKey, 0) >= self::KALLAX_MOVE_DAILY_CAP) return response()->json(['ok' => false, 'msg' => 'Not saved: ' . self::KALLAX_MOVE_DAILY_CAP . ' moves today is the limit. Ask Jon or Sarah.'], 429);

        // Discogs listings backing this product: DG-{id} SKU, the saved listing id, ERP-button listings.
        $lids = [];
        foreach (\DB::table('variations')->where('product_id', $pid)->whereNull('deleted_at')->pluck('sub_sku') as $s) {
            if (preg_match('/^DG-(\d+)$/', (string) $s, $m)) $lids[] = $m[1];
        }
        if (preg_match('/^\d+$/', (string) $p->discogs_listing_id)) $lids[] = (string) $p->discogs_listing_id;
        if (\Schema::hasTable('discogs_erp_listings')) {
            foreach (\DB::table('discogs_erp_listings')->where('product_id', $pid)->where('status', 'live')->pluck('listing_id') as $l) $lids[] = (string) $l;
        }
        $lids = array_values(array_unique($lids));
        $discogs = [];
        if ($lids) {
            $svc = new \App\Services\DiscogsService($business_id);
            if (!$svc->isConfigured()) return response()->json(['ok' => false, 'msg' => 'Not moved: Discogs is not connected, so the listing would still point to ' . $from . '.'], 503);
            foreach ($lids as $lid) {
                // Discogs answers 429 when the shared account is busy (other syncs): wait and retry.
                for ($try = 0; $try < 4; $try++) { [$code, $listing] = $svc->getListing($lid); if ($code !== 429) break; sleep(3); }
                if ($code === 404) { $discogs[] = ['id' => $lid, 'result' => 'gone']; continue; }
                if ($code !== 200 || !is_array($listing)) return response()->json(['ok' => false, 'msg' => 'Not moved: Discogs did not answer for listing ' . $lid . ' (' . ($code === 429 ? 'busy' : $code) . '). Try again in a minute.'], 502);
                if (!in_array((string) ($listing['status'] ?? ''), ['For Sale', 'Draft', 'Expired'], true)) { $discogs[] = ['id' => $lid, 'result' => 'skipped ' . ($listing['status'] ?? '')]; continue; }
                for ($try = 0; $try < 4; $try++) { [$ok, $c2, $body] = $svc->setListingLocation($lid, $listing, $to); if ($c2 !== 429) break; sleep(3); }
                if (!$ok) {
                    \Log::warning('Kallax move: Discogs edit failed', ['product_id' => $pid, 'listing_id' => $lid, 'code' => $c2, 'body' => $body]);
                    return response()->json(['ok' => false, 'msg' => 'Not moved: Discogs refused the change for listing ' . $lid . ' (' . $c2 . ').' . (count($discogs) ? ' Other listings were already changed.' : '')], 502);
                }
                $discogs[] = ['id' => $lid, 'result' => 'moved'];
            }
        }
        \DB::table('products')->where('id', $pid)->update(['listing_location' => $to]);
        \Cache::put($capKey, (int) \Cache::get($capKey, 0) + 1, now()->endOfDay());
        try {
            if (!\Schema::hasTable('kallax_moves')) {
                \Schema::create('kallax_moves', function ($t) {
                    $t->bigIncrements('id');
                    $t->unsignedInteger('business_id');
                    $t->unsignedInteger('product_id');
                    $t->string('from_location', 255)->nullable();
                    $t->string('to_location', 64);
                    $t->text('discogs')->nullable();
                    $t->unsignedInteger('user_id')->nullable();
                    $t->timestamp('created_at')->nullable();
                    $t->index('product_id');
                });
            }
            \DB::table('kallax_moves')->insert(['business_id' => $business_id, 'product_id' => $pid, 'from_location' => $from !== '' ? $from : null,
                'to_location' => $to, 'discogs' => json_encode($discogs), 'user_id' => auth()->id(), 'created_at' => now()]);
        } catch (\Throwable $e) {
            \Log::warning('Kallax move log failed: ' . $e->getMessage(), ['product_id' => $pid, 'from' => $from, 'to' => $to]);
        }
        $moved = count(array_filter($discogs, function ($d) { return $d['result'] === 'moved'; }));
        return response()->json(['ok' => true, 'from' => $from, 'to' => $to, 'discogs' => $discogs,
            'msg' => 'Moved to ' . $to . ' in the ERP' . ($moved ? ' and on Discogs' : ($lids ? ' (Discogs listing not for sale, left alone)' : ' (not on Discogs)')) . '.']);
    }

    /** Most camera reads one person can make per day (Jon 12/14). */
    const KALLAX_PHOTO_DAILY_CAP = 600;

    /**
     * Kallax count camera (Jon 12/14): staff snap a record's cover, Claude reads the
     * artist / title / label / catalog number, and we return ERP matches in the same
     * shape as the typed lookup, this kallax first, then other kallaxes. The page shows
     * a popup with what to do (Here / put it back / keep it here).
     */
    public function kallaxPhoto(Request $request)
    {
        if (!auth()->user()->can('product.view')) abort(403);
        $business_id = (int) $request->session()->get('user.business_id');
        $img = (string) $request->input('image', '');
        $comma = strpos($img, ',');
        $m = [];
        if ($comma !== false && preg_match('#^data:image/(jpeg|png|webp);base64$#', substr($img, 0, $comma), $mm)) $m = [null, $mm[1], substr($img, $comma + 1)];
        if (!$m || $m[2] === '' || strlen($m[2]) > 6000000) {
            return response()->json(['ok' => false, 'msg' => 'No photo came through. Try again.'], 422);
        }
        $capKey = 'kallax_photo:' . auth()->id() . ':' . now()->format('Y-m-d');
        if ((int) \Cache::get($capKey, 0) >= self::KALLAX_PHOTO_DAILY_CAP) return response()->json(['ok' => false, 'msg' => self::KALLAX_PHOTO_DAILY_CAP . ' camera reads today is the limit. Type it instead.'], 429);
        \Cache::put($capKey, (int) \Cache::get($capKey, 0) + 1, now()->endOfDay());

        $cfg = HelpAssistantSettingsController::readConfig();
        $apiKey = ($cfg['api_key'] ?? null) ?: config('services.anthropic.api_key') ?: env('ANTHROPIC_API_KEY');
        if (empty($apiKey)) return response()->json(['ok' => false, 'msg' => 'The AI key is not set up. A manager can add it at /admin/help-assistant.'], 503);

        $schema = ['type' => 'object', 'additionalProperties' => false,
            'required' => ['readable', 'artist', 'title', 'label', 'catno', 'format'],
            'properties' => [
                'readable' => ['type' => 'boolean', 'description' => 'false if no record or no readable text is in the photo'],
                'artist' => ['type' => 'string'], 'title' => ['type' => 'string'],
                'label' => ['type' => 'string'], 'catno' => ['type' => 'string', 'description' => 'catalog number as printed, or empty'],
                'format' => ['type' => 'string', 'description' => 'LP, 12", 7", CD, cassette, or empty'],
            ]];
        try {
            $client = new \GuzzleHttp\Client(['timeout' => 45]);
            $resp = $client->post('https://api.anthropic.com/v1/messages', [
                'headers' => ['x-api-key' => $apiKey, 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json',
                    'anthropic-beta' => 'server-side-fallback-2026-07-01'],
                'json' => [
                    'model' => 'claude-opus-5-5',
                    'max_tokens' => 4000,
                    'fallbacks' => 'default',
                    'output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
                    'system' => 'You identify vinyl records, CDs and cassettes from a phone photo of the cover, back or label, taken in a record store warehouse. '
                        . 'Return the artist and title as printed (for a various-artists compilation, artist is "Various"). Copy the label and catalog number exactly if visible. '
                        . 'Leave a field empty rather than guess. Set readable to false if you cannot read the record.',
                    'messages' => [['role' => 'user', 'content' => [
                        ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/' . $m[1], 'data' => $m[2]]],
                        ['type' => 'text', 'text' => 'Which record is this?'],
                    ]]],
                ],
                'http_errors' => false,
            ]);
            $data = json_decode((string) $resp->getBody(), true) ?: [];
        } catch (\Throwable $e) {
            \Log::warning('Kallax photo: AI call failed: ' . $e->getMessage());
            return response()->json(['ok' => false, 'msg' => 'Could not reach the AI. Type it instead.'], 502);
        }
        if ($resp->getStatusCode() !== 200) {
            \Log::warning('Kallax photo: AI error', ['status' => $resp->getStatusCode(), 'body' => mb_substr(json_encode($data), 0, 500)]);
            return response()->json(['ok' => false, 'msg' => 'The AI could not read it (' . $resp->getStatusCode() . '). Try again or type it.'], 502);
        }
        if (($data['stop_reason'] ?? '') === 'refusal') return response()->json(['ok' => false, 'msg' => 'The AI would not read this photo. Type it instead.'], 422);
        $text = '';
        foreach ((array) ($data['content'] ?? []) as $b) if (($b['type'] ?? '') === 'text') $text .= $b['text'];
        $read = json_decode($text, true);
        \Log::info('Kallax photo read', ['user_id' => auth()->id(), 'usage' => $data['usage'] ?? null, 'read' => $read]);
        if (!is_array($read) || empty($read['readable']) || (trim((string) ($read['title'] ?? '')) === '' && trim((string) ($read['artist'] ?? '')) === '')) {
            return response()->json(['ok' => true, 'read' => $read, 'items' => [], 'msg' => 'Could not read the record. Try the front cover or the label, or type it.']);
        }

        // Match: every title word (2+ letters) in name/artist, artist words optional but ranked.
        $norm = function ($t) { return array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $t)), function ($w) { return mb_strlen($w) >= 2 && !in_array($w, ['the', 'and', 'of', 'lp', 'vol'], true); })); };
        $tw = array_slice($norm($read['title'] ?? ''), 0, 6);
        $artistRead = mb_strtolower(trim((string) ($read['artist'] ?? '')));
        // "Various" / "No Artist" isn't a name to match on.
        $aw = preg_match('/^(various|no artist|unknown)/', $artistRead) ? [] : array_slice($norm($artistRead), 0, 4);
        $find = function (array $must) use ($business_id) {
            if (!$must) return collect();
            $x = \DB::table('products as p')->where('p.business_id', $business_id)->where('p.is_inactive', 0);
            foreach ($must as $w) $x->where(function ($y) use ($w) { $y->whereRaw('LOWER(p.name) LIKE ?', ['%' . $w . '%'])->orWhereRaw('LOWER(p.artist) LIKE ?', ['%' . $w . '%']); });
            return $x->select('p.id', 'p.name', 'p.artist', 'p.sku')->limit(60)->get();
        };
        // Candidates: artist + title, title alone, artist alone (Jon 12/14: "French Record" by the
        // McGarrigles isn't in the ERP; title-only used to pick a French language course instead).
        $rows = $find(array_merge($tw, $aw))->merge($find($tw))->merge($find($aw))->unique('id')->values();
        $catno = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) ($read['catno'] ?? '')));
        if ($catno !== '' && strlen($catno) >= 4) {
            $rows = $rows->merge(\DB::table('products as p')->where('p.business_id', $business_id)->where('p.is_inactive', 0)
                ->whereRaw("UPPER(REPLACE(REPLACE(p.sku,' ',''),'-','')) = ?", [$catno])->select('p.id', 'p.name', 'p.artist', 'p.sku')->limit(10)->get())->unique('id');
        }
        // Catalog number from the label (Jon 12/14): Discogs releases with that catalog number,
        // then our products saved with one of those release ids = the exact pressing,
        // even in a generic sleeve or when the listing photo is wrong.
        $exactIds = [];
        $catRaw = trim((string) ($read['catno'] ?? ''));
        $catKey = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $catRaw));
        if (strlen($catKey) >= 3 && \Schema::hasColumn('products', 'discogs_release_id')) {
            $artist = trim((string) ($read['artist'] ?? ''));
            $releaseIds = \Cache::remember('kx_catno_rel:' . md5($catKey . '|' . mb_strtolower($artist)), 86400, function () use ($business_id, $catRaw, $catKey, $artist) {
                $svc = new \App\Services\DiscogsService($business_id);
                if (!$svc->isConfigured()) return null;
                $ids = [];
                foreach ([$artist !== '' && stripos($artist, 'various') === false ? $artist : null, null] as $a) {
                    $res = $svc->searchByCatno($catRaw, $a);
                    if (!empty($res['error'])) return null; // busy / down: don't cache, fall back to title words
                    foreach ((array) ($res['data']->results ?? []) as $r) {
                        // Discogs catno search is loose: keep only the same catalog number.
                        foreach (preg_split('/\s*,\s*/', (string) ($r->catno ?? '')) as $c) {
                            if (strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $c)) === $catKey) { $ids[] = (int) $r->id; break; }
                        }
                    }
                    if ($ids) break;
                }
                return array_values(array_unique($ids));
            });
            if ($releaseIds === null) \Cache::forget('kx_catno_rel:' . md5($catKey . '|' . mb_strtolower($artist)));
            if ($releaseIds) {
                $ex = \DB::table('products as p')->where('p.business_id', $business_id)->where('p.is_inactive', 0)
                    ->whereIn('p.discogs_release_id', array_slice($releaseIds, 0, 100))
                    ->select('p.id', 'p.name', 'p.artist', 'p.sku')->limit(40)->get();
                $exactIds = $ex->pluck('id')->map(function ($x) { return (int) $x; })->all();
                $rows = $ex->merge($rows)->unique('id');
            }
        }
        $rows = $this->enrichLookupRows($request, $business_id, $rows->values());
        $rows = $rows->map(function ($r) use ($exactIds) { $r->exact = in_array((int) $r->id, $exactIds, true); return $r; });
        $here = self::legacyKallax(self::kallaxKey((string) $request->input('code', '')));
        $share = function ($r, array $words, $empty) { if (!$words) return $empty; $h = mb_strtolower(($r->artist ?? '') . ' ' . ($r->name ?? '')); $n = 0; foreach ($words as $w) if (mb_strpos($h, $w) !== false) $n++; return $n / count($words); };
        // Strong = the same record: exact pressing, or the artist AND the title both match.
        $rows = $rows->map(function ($r) use ($share, $aw, $tw) {
            $r->a_share = round($share($r, $aw, 1.0), 2); $r->t_share = round($share($r, $tw, 0.5), 2);
            $r->strong = !empty($r->exact) || ($r->a_share >= 0.6 && $r->t_share >= 0.6);
            return $r;
        });
        // Several copies: the nearest kallax first (same letters, closest number: FL85 before FL352 when counting FL84).
        $hp = preg_match('/^([A-Z]+)(\d+)/', $here, $hm) ? [$hm[1], (int) $hm[2]] : null;
        $near = function (string $k) use ($hp) {
            if (!$hp || !preg_match('/^([A-Z]+)(\d+)/', $k, $km) || $km[1] !== $hp[0]) return 0;
            return max(0, 400 - 4 * abs((int) $km[2] - $hp[1]));
        };
        // What it is beats where it is: exact pressing, then artist + title, then kallax (this one, then nearest).
        $rows = $rows->sortByDesc(function ($r) use ($here, $near) {
            $k = (string) ($r->kallax_key ?? '');
            return (!empty($r->exact) ? 5000 : 0) + 3000 * $r->a_share + 2000 * $r->t_share + ($r->strong ? 1000 : 0)
                + ($k !== '' && $k === $here ? 800 : ($k !== '' ? 300 + $near($k) : 0)) + ((float) ($r->erp ?? 0) > 0 ? 100 : 0);
        })->take(12)->values();
        return response()->json(['ok' => true, 'read' => $read, 'items' => $rows, 'exact' => count($exactIds), 'matched' => $rows->contains(function ($r) { return $r->strong; })]);
    }

    /**
     * SKU, price, ERP stock here, last count and ERP kallax for lookup matches
     * (shared by the typed lookup and the camera lookup, Jon 12/14).
     */
    protected function enrichLookupRows(Request $request, int $business_id, $rows)
    {
        if ($rows->count()) {
            $sp = self::skuPrice($rows->pluck('id')->map(function ($x) { return (int) $x; })->all());
            $rows = $rows->map(function ($r) use ($sp) { $r->nsku = $sp[(int) $r->id]['nsku'] ?? ''; $r->price = $sp[(int) $r->id]['price'] ?? null; return $r; });
        }
        // ERP stock at this store + last count, so the bin page can ask "are you sure?"
        // when a scan goes over the ERP or the title was just counted in another bin (Jon 11/8).
        if ($rows->count() && $request->filled('location_id')) {
            [, , $loc] = $this->location($request);
            $qty = \DB::table('variation_location_details')->where('location_id', $loc)->whereIn('product_id', $rows->pluck('id')->all())
                ->groupBy('product_id')->select('product_id', \DB::raw('SUM(qty_available) as q'))->pluck('q', 'product_id');
            $counted = $this->lastCounted($business_id, $loc);
            $never = $this->neverCountedUsed($business_id, $rows->pluck('id')->map(function ($x) { return (int) $x; })->all());
            $rows = $rows->map(function ($r) use ($qty, $counted, $never) {
                $r->never = isset($never[(int) $r->id]);
                $r->erp = (float) ($qty[$r->id] ?? 0);
                $r->cnt = self::prevCount($counted[(int) $r->id] ?? null);
                // Saved as Not here in a kallax and not found since (Jon 12/14): the page says
                // where and when, and finding it puts it back in stock and on Discogs.
                $c = $counted[(int) $r->id] ?? null;
                $r->gone = $c && $r->erp <= 0 && (int) ($c['qty'] ?? 1) === 0 && strpos((string) ($c['bin_key'] ?? ''), 'kallax|') === 0
                    ? ['from' => substr((string) $c['bin_key'], 7), 'at' => (string) $c['at'], 'by' => self::firstName((string) ($c['by'] ?? ''))] : null;
                return $r;
            });
        }
        // Which kallax the ERP has each match in (Jon 12/13): the kallax page offers
        // "Put it back in X" or "Keep it here".
        if ($rows->count()) {
            $codes = \DB::table('products')->whereIn('id', $rows->pluck('id')->all())->get(['id', 'listing_location', 'bin_position'])->keyBy('id');
            $rows = $rows->map(function ($r) use ($codes) {
                $c = $codes[$r->id] ?? null;
                $raw = $c ? trim((string) ($c->listing_location ?: $c->bin_position)) : '';
                $r->kallax = $raw;
                $r->kallax_key = $raw === '' ? '' : self::legacyKallax(self::kallaxKey($raw));
                return $r;
            });
        }
        return $rows;
    }

    public function lookup(Request $request)
    {
        if (!auth()->user()->can('product.view')) abort(403);
        $business_id = (int) $request->session()->get('user.business_id');
        $q = trim((string) $request->input('q'));
        $digits = preg_replace('/\D+/', '', $q);
        // Barcodes: UPC/EAN (8+ digits) and ERP shelf-label SKUs, which are short (e.g. 151403). Fixed 11/6:
        // anything under 8 digits used to fall through to the title search and came back 'not found'.
        if (strlen($digits) >= 4 && strlen($digits) === strlen(preg_replace('/[\s-]+/', '', $q))) {
            $key = ltrim($digits, '0');
            $rows = \DB::table('products as p')->join('variations as va', 'va.product_id', '=', 'p.id')
                ->where('p.business_id', $business_id)->where('p.is_inactive', 0)->whereNull('va.deleted_at')
                ->where(function ($x) use ($key) {
                    $x->whereRaw("TRIM(LEADING '0' FROM REPLACE(REPLACE(p.sku,' ',''),'-','')) = ?", [$key])
                      ->orWhereRaw("TRIM(LEADING '0' FROM REPLACE(REPLACE(va.sub_sku,' ',''),'-','')) = ?", [$key]);
                })->select('p.id', 'p.name', 'p.artist', 'p.sku')->distinct()->limit(5)->get();
        } elseif (preg_match('/\d/', $q) && mb_strlen($q) <= 30 && preg_match('/^[A-Za-z0-9 .\/_#-]+$/', $q)
            && ($code = strtoupper(preg_replace('/[\s-]+/', '', ltrim($q, '#')))) !== ''
            && ($rows = \DB::table('products as p')->join('variations as va', 'va.product_id', '=', 'p.id')
                ->where('p.business_id', $business_id)->where('p.is_inactive', 0)->whereNull('va.deleted_at')
                ->where(function ($x) use ($code) {
                    // Nivessa SKU stickers with letters (EKS-75022, BSK 3558, Jon 12/8) used to fall to the title search.
                    $x->whereRaw("UPPER(REPLACE(REPLACE(va.sub_sku,' ',''),'-','')) = ?", [$code])
                      ->orWhereRaw("UPPER(REPLACE(REPLACE(p.sku,' ',''),'-','')) = ?", [$code]);
                })->select('p.id', 'p.name', 'p.artist', 'p.sku')->distinct()->limit(5)->get())->count()) {
            // matched by SKU
        } else {
            $words = array_filter(preg_split('/\s+/', mb_strtolower($q)), function ($w) { return mb_strlen($w) >= 2; });
            if (!$words) return response()->json(['items' => []]);
            $x = \DB::table('products as p')->where('p.business_id', $business_id)->where('p.is_inactive', 0);
            foreach ($words as $w) $x->where(function ($y) use ($w) { $y->whereRaw('LOWER(p.name) LIKE ?', ['%' . $w . '%'])->orWhereRaw('LOWER(p.artist) LIKE ?', ['%' . $w . '%']); });
            $rows = $x->select('p.id', 'p.name', 'p.artist', 'p.sku')->limit(10)->get();
        }
        $rows = $this->enrichLookupRows($request, $business_id, $rows);
        return response()->json(['items' => $rows->values()]);
    }

    /**
     * Search by title, artist or SKU from the Shelf Count home (Jon 12/8):
     * which shelf each match is filed on at this store, linked to that bin.
     */
    public function find(Request $request)
    {
        if (!auth()->user()->can('product.view')) abort(403);
        [$business_id, , $loc] = $this->location($request);
        $q = trim((string) $request->input('q'));
        if (mb_strlen($q) < 2) return response()->json(['items' => []]);
        $base = function () use ($business_id, $loc) {
            return \DB::table('products as p')
                ->join('variation_location_details as v', function ($j) use ($loc) { $j->on('v.product_id', '=', 'p.id')->where('v.location_id', '=', $loc); })
                ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
                ->leftJoin('categories as s', 's.id', '=', 'p.sub_category_id')
                ->where('p.business_id', $business_id)->where('p.is_inactive', 0)->where('v.qty_available', '>', 0)
                ->select('p.id', 'p.name', 'p.artist', 'p.category_id', 'p.sub_category_id', 'p.bin_position', 'c.name as cat', 's.name as sub', \DB::raw('SUM(v.qty_available) as qty'))
                ->groupBy('p.id', 'p.name', 'p.artist', 'p.category_id', 'p.sub_category_id', 'p.bin_position', 'c.name', 's.name');
        };
        $rows = collect();
        $code = strtoupper(preg_replace('/[\s-]+/', '', ltrim($q, '#')));
        if (preg_match('/\d/', $q) && mb_strlen($q) <= 30 && preg_match('/^[A-Za-z0-9 .\/_#-]+$/', $q)) {
            $rows = $base()->whereExists(function ($e) use ($code) {
                $e->select(\DB::raw(1))->from('variations as va')->whereColumn('va.product_id', 'p.id')->whereNull('va.deleted_at')
                  ->whereRaw("UPPER(REPLACE(REPLACE(va.sub_sku,' ',''),'-','')) = ?", [$code]);
            })->orWhereRaw("UPPER(REPLACE(REPLACE(p.sku,' ',''),'-','')) = ? AND p.business_id = ? AND p.is_inactive = 0 AND v.qty_available > 0", [$code, $business_id])->limit(10)->get();
        }
        if (!$rows->count()) {
            $words = array_filter(preg_split('/\s+/', mb_strtolower($q)), function ($w) { return mb_strlen($w) >= 2; });
            if (!$words) return response()->json(['items' => []]);
            $x = $base();
            foreach ($words as $w) $x->where(function ($y) use ($w) { $y->whereRaw('LOWER(p.name) LIKE ?', ['%' . $w . '%'])->orWhereRaw('LOWER(p.artist) LIKE ?', ['%' . $w . '%']); });
            $rows = $x->orderByRaw("LOWER(COALESCE(NULLIF(p.artist, ''), p.name))")->limit(40)->get();
        }
        $kinds = $this->kinds($business_id);
        $counted = $this->lastCounted($business_id, $loc);
        $sp = self::skuPrice($rows->pluck('id')->map(function ($x) { return (int) $x; })->all());
        $items = $rows->map(function ($r) use ($kinds, $counted, $sp) {
            $cn = mb_strtolower((string) $r->cat);
            if (preg_match('/vinyl/', $cn) || preg_match('/\bcds?\b/', $cn)) {
                $kind = (strpos($cn, 'vinyl') !== false ? 'vinyl' : 'cd') . '-' . (strpos($cn, 'sealed') !== false ? 'new' : 'used');
            } else {
                $kind = 'cat-' . (int) $r->category_id;
            }
            $c = self::prevCount($counted[(int) $r->id] ?? null);
            return ['id' => (int) $r->id, 'name' => $r->name, 'artist' => $r->artist, 'qty' => (float) $r->qty,
                'nsku' => $sp[(int) $r->id]['nsku'] ?? '', 'price' => $sp[(int) $r->id]['price'] ?? null, 'spot' => (string) ($r->bin_position ?? ''),
                'shelf' => ($kinds[$kind] ?? ($r->cat ?: 'No category')) . ' / ' . ($r->sub ?: 'No sub-category'),
                'kind' => isset($kinds[$kind]) ? $kind : null, 'sub' => (int) $r->sub_category_id,
                'counted' => $c ? $c['at'] : null, 'counted_by' => $c ? self::firstName($c['by']) : null];
        })->values();
        return response()->json(['items' => $items]);
    }

    public function missing(Request $request)
    {
        if (!auth()->user()->can('product.view')) abort(403);
        [$business_id, $locations, $loc] = $this->location($request);
        $days = max(1, (int) $request->input('days', 90));
        $cut = now()->subDays($days)->toDateTimeString();
        $rows = array_values(array_filter(app(ReorderService::class)->loadMissing($business_id), function ($r) use ($loc, $cut) {
            return (int) $r['location_id'] === $loc && $r['at'] >= $cut;
        }));
        $locName = (string) \DB::table('business_locations')->where('id', $loc)->value('name');
        $rows = $this->netMissing($business_id, $loc, $locName, $rows);
        $rows = $this->reasons($business_id, $loc, $locName, $rows);
        usort($rows, function ($a, $b) { return strcmp($b['at'], $a['at']); });
        $byArtist = [];
        foreach ($rows as $r) {
            if ($r['units'] <= 0) continue;
            $a = trim((string) ($r['artist'] ?: '')) ?: '(no artist)';
            $x = &$byArtist[mb_strtolower($a)];
            $x['artist'] = $x['artist'] ?? $a;
            $x['units'] = ($x['units'] ?? 0) + $r['units'];
            $x['cost'] = ($x['cost'] ?? 0) + $r['units'] * $r['unit_cost'];
            $x['times'] = ($x['times'] ?? 0) + 1;
            unset($x);
        }
        usort($byArtist, function ($a, $b) { return $b['cost'] <=> $a['cost']; });
        return view('report.shelf_count_missing', ['locations' => $locations, 'loc' => $loc, 'rows' => $rows, 'byArtist' => $byArtist, 'days' => $days]);
    }

    /**
     * Take out copies that weren't really missing (Sarah 10/16: "doesnt check
     * out. what about manual orders?"):
     *  - found on a later count of the same title (Axis Mundi: 9 short on
     *    10/15, 12 found 10/16), most recent shortfall first;
     *  - sold at this store as a manual register item in the 60 days before
     *    the count, so the ERP never took that copy off.
     * Also fills the artist from the title ("AVICII / TRUE") when the
     * product has none.
     */
    protected function netMissing(int $business_id, int $loc, string $locName, array $rows): array
    {
        if (!$rows) return $rows;
        $svc = app(ReorderService::class);
        foreach ($rows as &$r) {
            $r['found'] = 0; $r['manual'] = 0; $r['unsure'] = 0; $r['short'] = $r['units'];
            $k = $svc->albumKey($r['artist'] ?? null, $r['name'] ?? '');
            $r['key'] = $k;
            if (trim((string) ($r['artist'] ?? '')) === '' && strpos($k, '|') > 0) {
                foreach ([' / ', ' - ', ' – '] as $sep) {
                    $p = mb_strpos((string) $r['name'], $sep);
                    if ($p !== false) { $r['artist'] = trim(mb_substr($r['name'], 0, $p)); break; }
                }
            }
        }
        unset($r);

        // Later counts that went up, per product at this store.
        $pids = array_values(array_unique(array_map(function ($r) { return (int) $r['product_id']; }, $rows)));
        $ups = []; $zeros = [];
        $acts = \DB::table('activity_log')->where('subject_type', 'App\\Product')->whereIn('subject_id', $pids)
            ->where('description', 'stock_changed')->where('properties', 'like', '%bin count%')
            ->where('created_at', '>=', min(array_column($rows, 'at')))->orderBy('created_at')->get(['subject_id', 'properties', 'created_at']);
        foreach ($acts as $a) {
            $note = (string) (json_decode($a->properties, true)['update_note'] ?? '');
            if (!preg_match('/bin count: (.*): ([\d.]+) -> (\d+)\s*$/', $note, $m)) continue;
            if ($locName !== '' && strcasecmp(trim($m[1]), $locName) !== 0) continue;
            if ((float) $m[3] > (float) $m[2]) $ups[(int) $a->subject_id][] = ['at' => (string) $a->created_at, 'n' => (float) $m[3] - (float) $m[2]];
            if ((int) $m[3] === 0) $zeros[(int) $a->subject_id][] = strtotime((string) $a->created_at);
        }
        // Before the 10/16 fix, saving a bin saved every title nobody had
        // scanned as 0. Those zeros can't be told apart from a real "none
        // here", so they go on a recount list instead of the totals.
        foreach ($rows as &$r) {
            if ($r['at'] >= self::SAVE_ONLY_COUNTED_FROM) continue;
            $t = strtotime($r['at']);
            foreach ($zeros[(int) $r['product_id']] ?? [] as $z) {
                if (abs($z - $t) <= 5) { $r['unsure'] = $r['units']; $r['units'] = 0; break; }
            }
        }
        unset($r);
        $idx = [];
        foreach ($rows as $i => $r) $idx[(int) $r['product_id']][] = $i;
        foreach ($ups as $pid => $list) {
            foreach ($list as $u) {
                $left = $u['n'];
                $before = array_filter($idx[$pid] ?? [], function ($i) use ($rows, $u) { return $rows[$i]['at'] <= $u['at']; });
                usort($before, function ($x, $y) use ($rows) { return strcmp($rows[$y]['at'], $rows[$x]['at']); });
                foreach ($before as $i) {
                    if ($left <= 0) break;
                    $take = min($left, $rows[$i]['units']);
                    $rows[$i]['units'] -= $take; $rows[$i]['found'] += $take; $left -= $take;
                }
            }
        }

        // Manual register items for the same album at this store.
        $first = \Carbon\Carbon::parse(min(array_column($rows, 'at')))->subDays(60)->toDateTimeString();
        $manual = \DB::table('transaction_sell_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->where('t.business_id', $business_id)->where('t.type', 'sell')->where('t.status', 'final')->where('t.location_id', $loc)
            ->where('t.transaction_date', '>=', $first)
            ->where(function ($w) { $w->whereNull('l.product_id')->orWhere('l.product_id', 0); })->whereNotNull('l.product_name')
            ->select('l.product_name', 'l.product_artist', 't.transaction_date', \DB::raw('l.quantity - l.quantity_returned as q'))->get();
        $sold = [];
        foreach ($manual as $m) {
            $k = $svc->albumKey($m->product_artist, $m->product_name);
            if (strpos($k, '|') > 0 && (float) $m->q > 0) $sold[$k][] = ['at' => (string) $m->transaction_date, 'q' => (float) $m->q];
        }
        $order = array_keys($rows);
        usort($order, function ($x, $y) use ($rows) { return strcmp($rows[$x]['at'], $rows[$y]['at']); });
        foreach ($order as $i) {
            $k = $rows[$i]['key'];
            if ($rows[$i]['units'] <= 0 || empty($sold[$k])) continue;
            $from = \Carbon\Carbon::parse($rows[$i]['at'])->subDays(60)->toDateTimeString();
            foreach ($sold[$k] as &$s) {
                if ($rows[$i]['units'] <= 0) break;
                if ($s['q'] <= 0 || $s['at'] < $from || $s['at'] > $rows[$i]['at']) continue;
                $take = min($s['q'], $rows[$i]['units']);
                $rows[$i]['units'] -= $take; $rows[$i]['manual'] += $take; $s['q'] -= $take;
            }
            unset($s);
        }
        return $rows;
    }

    /**
     * A likely reason next to each row so it can be looked into (Sarah 10/16:
     * "put reason next to it pls so we can investigate"). Compares what the
     * ERP had with what really came in and went out at this store before the
     * count, plus hand stock edits, a fresh delivery, and other ERP entries
     * for the same album.
     */
    protected function reasons(int $business_id, int $loc, string $locName, array $rows): array
    {
        if (!$rows) return $rows;
        $svc = app(ReorderService::class);
        $pids = array_values(array_unique(array_map(function ($r) { return (int) $r['product_id']; }, $rows)));
        $ev = [];
        $add = function ($list, $kind) use (&$ev) {
            foreach ($list as $x) $ev[(int) $x->product_id][] = ['at' => (string) $x->d, 'kind' => $kind, 'q' => (float) $x->q];
        };
        $add(\DB::table('purchase_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->whereIn('l.product_id', $pids)->where('t.location_id', $loc)
            ->whereIn('t.type', ['purchase', 'opening_stock', 'purchase_transfer'])->whereNotIn('t.status', ['ordered', 'pending', 'draft'])
            ->select('l.product_id', 't.transaction_date as d', \DB::raw('l.quantity - COALESCE(l.quantity_returned, 0) as q'))->get(), 'in');
        $add(\DB::table('transaction_sell_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->whereIn('l.product_id', $pids)->where('t.location_id', $loc)->where('t.type', 'sell')->where('t.status', 'final')
            ->select('l.product_id', 't.transaction_date as d', \DB::raw('l.quantity - l.quantity_returned as q'))->get(), 'sold');
        $add(\DB::table('transaction_sell_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->whereIn('l.product_id', $pids)->where('t.location_id', $loc)->where('t.type', 'sell_transfer')
            ->select('l.product_id', 't.transaction_date as d', 'l.quantity as q')->get(), 'out');
        $add(\DB::table('stock_adjustment_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
            ->whereIn('l.product_id', $pids)->where('t.location_id', $loc)->where('t.type', 'stock_adjustment')
            ->select('l.product_id', 't.transaction_date as d', 'l.quantity as q')->get(), 'out');

        // Stock changes in the activity log: bin counts (for what the ERP had)
        // and hand edits (Set Current Stock, imports) at this store.
        $counts = []; $edits = [];
        $otherLocs = \DB::table('business_locations')->where('business_id', $business_id)->where('id', '!=', $loc)->pluck('name')->all();
        $acts = \DB::table('activity_log as a')->leftJoin('users as u', 'u.id', '=', 'a.causer_id')
            ->where('a.subject_type', 'App\\Product')->whereIn('a.subject_id', $pids)->where('a.description', 'stock_changed')
            ->orderBy('a.created_at')->get(['a.subject_id', 'a.properties', 'a.created_at', 'u.first_name']);
        foreach ($acts as $a) {
            $note = (string) (json_decode($a->properties, true)['update_note'] ?? '');
            if (preg_match('/bin count: (.*): ([\d.]+) -> (\d+)\s*$/', $note, $m)) {
                if ($locName === '' || strcasecmp(trim($m[1]), $locName) === 0) $counts[(int) $a->subject_id][] = ['t' => strtotime((string) $a->created_at), 'before' => (float) $m[2]];
                continue;
            }
            $elsewhere = false;
            foreach ($otherLocs as $n) { if ($n !== '' && stripos($note, $n) !== false && stripos($note, $locName) === false) $elsewhere = true; }
            if ($elsewhere) continue;
            $edits[(int) $a->subject_id][] = ['at' => (string) $a->created_at, 'who' => (string) $a->first_name, 'note' => trim(preg_replace('/^.*? - /', '', $note, 1))];
        }

        // Other ERP entries for the same album and format with stock here.
        $mine = \DB::table('products')->whereIn('id', $pids)->get(['id', 'category_id'])->keyBy('id');
        $cats = array_values(array_unique(array_filter($mine->pluck('category_id')->all())));
        $sibs = [];
        if ($cats) {
            foreach (\DB::table('products as p')->join('variation_location_details as v', function ($j) use ($loc) { $j->on('v.product_id', '=', 'p.id')->where('v.location_id', '=', $loc); })
                ->where('p.business_id', $business_id)->where('p.is_inactive', 0)->whereIn('p.category_id', $cats)->where('v.qty_available', '>', 0)
                ->groupBy('p.id', 'p.name', 'p.artist', 'p.category_id')->select('p.id', 'p.name', 'p.artist', 'p.category_id', \DB::raw('SUM(v.qty_available) as q'))->get() as $p) {
                $k = $svc->albumKey($p->artist, $p->name);
                if (strpos($k, '|') !== false) $sibs[$p->category_id . '#' . $k][] = ['id' => (int) $p->id, 'q' => (float) $p->q];
            }
        }

        $d8 = function ($t) { return \Carbon\Carbon::parse($t)->format('m/d/y'); };
        foreach ($rows as &$r) {
            $pid = (int) $r['product_id'];
            $t = strtotime($r['at']);
            $before = null;
            foreach ($counts[$pid] ?? [] as $c) { if (abs($c['t'] - $t) <= 5) { $before = $c['before']; break; } }
            $in = $sold = $out = 0; $lastIn = null; $lastSold = null;
            foreach ($ev[$pid] ?? [] as $e) {
                if ($e['at'] > $r['at']) continue;
                if ($e['kind'] === 'in') { $in += $e['q']; if (!$lastIn || $e['at'] > $lastIn['at']) $lastIn = $e; }
                elseif ($e['kind'] === 'sold') { $sold += $e['q']; if (!$lastSold || $e['at'] > $lastSold) $lastSold = $e['at']; }
                else $out += $e['q'];
            }
            $expected = $in - $sold - $out;
            $why = [];
            if ($before !== null && $before > $expected + 0.5) {
                $why[] = 'ERP had ' . $before . ' but only ' . $in . ' came in and ' . ($sold + $out) . ' went out, so about ' . min($before - max(0, $expected), $before) . ' were never really here (bad data, not theft)';
            }
            $edit = null;
            foreach ($edits[$pid] ?? [] as $e) { if ($e['at'] <= $r['at']) $edit = $e; }
            if ($edit) $why[] = 'Stock was set by hand on ' . $d8($edit['at']) . ($edit['who'] ? ' by ' . $edit['who'] : '') . ': ' . mb_substr($edit['note'], 0, 80);
            if ($lastIn && $t - strtotime($lastIn['at']) <= 14 * 86400) $why[] = 'Received ' . $lastIn['q'] . ' on ' . $d8($lastIn['at']) . ', may not be on the shelf yet';
            $cat = $mine[$pid]->category_id ?? null;
            $other = array_values(array_filter($sibs[$cat . '#' . ($r['key'] ?? '')] ?? [], function ($x) use ($pid) { return $x['id'] !== $pid; }));
            if ($other) $why[] = 'Same album has another ERP entry with ' . array_sum(array_column($other, 'q')) . ' here (#' . implode(', #', array_column($other, 'id')) . '), copies may have been scanned under it';
            if (!$why) $why[] = 'Nothing explains it: ' . $in . ' came in, ' . $sold . ' sold' . ($lastSold ? ' (last ' . $d8($lastSold) . ')' : '') . '. Possible theft';
            $r['reason'] = implode('. ', $why) . '.';
        }
        unset($r);
        return $rows;
    }
}
