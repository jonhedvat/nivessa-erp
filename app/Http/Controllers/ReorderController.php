<?php

namespace App\Http\Controllers;

use App\BusinessLocation;
use App\Services\ReorderService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Weekly Reorder page: one store + one format -> this week's AMS/RedEye
 * order, sorted by genre, with bin counts entered right on the page.
 * See ReorderService for the rules. Open to all staff (operational
 * reorder data, same as the Inventory Check Assistant).
 */
class ReorderController extends Controller
{
    protected $svc;

    public function __construct(ReorderService $svc)
    {
        $this->svc = $svc;
    }

    protected function params(Request $request): array
    {
        $business_id = $request->session()->get('user.business_id');
        $locations = BusinessLocation::forDropdown($business_id, false)->toArray();
        $permitted = auth()->user()->permitted_locations();
        if ($permitted !== 'all') {
            $locations = array_intersect_key($locations, array_flip($permitted));
        }
        $locationId = (int) $request->input('location_id');
        if (!isset($locations[$locationId])) {
            $locationId = (int) (array_search(true, array_map(function ($n) {
                return stripos($n, 'hollywood') !== false;
            }, $locations)) ?: array_key_first($locations));
        }
        $format = in_array($request->input('format'), ['cd', 'cassette', 'other', 'comics'], true) ? $request->input('format') : 'vinyl';
        $since = $request->input('since');
        $since = $since && preg_match('/^\d{4}-\d{2}-\d{2}$/', $since) ? $since : null;
        return [$business_id, $locations, $locationId, $format, $since];
    }

    public function index(Request $request)
    {
        if ($request->input('format') === 'rsd') {
            $locs = BusinessLocation::forDropdown($request->session()->get('user.business_id'), false)->toArray();
            $name = (string) ($locs[(int) $request->input('location_id')] ?? '');
            return redirect()->action('RsdOrderController@index', ['store' => stripos($name, 'pico') !== false ? 'pico' : 'hollywood']);
        }
        [$business_id, $locations, $locationId, $format, $since] = $this->params($request);
        if ($format === 'comics') {
            return view('report.reorder_comics', [
                'data' => $locationId ? $this->svc->comicsAndMagazines($business_id, $locationId) : ['comics' => [], 'magazines' => []],
                'coverWeeks' => (float) $this->svc->loadState($business_id)['settings']['cover_weeks_comics'],
                'lastSubmit' => collect($this->svc->loadState($business_id)['family_submits'][$locationId] ?? [])->last(),
                'locations' => $locations,
                'locationId' => $locationId,
                'storeName' => $locations[$locationId] ?? '',
            ]);
        }
        if ($format === 'other') {
            $other = $locationId ? $this->svc->otherAreas($business_id, $locationId) : [];
            return view('report.reorder_other', [
                'areas' => $other['areas'] ?? [],
                'popular' => $other['popular'] ?? [],
                'usedGenres' => $other['used_genres'] ?? [],
                'locations' => $locations,
                'locationId' => $locationId,
                'storeName' => $locations[$locationId] ?? '',
            ]);
        }
        $section = trim((string) $request->input('section', ''));
        if ($section !== '') $this->svc->countSection = mb_substr($section, 0, 60);
        $data = $locationId ? $this->svc->build($business_id, $locationId, $format, $since) : ['rows' => []];
        $data['section'] = $section !== '' ? $section : null;
        // Genre choices = sub-categories of this format's sealed category.
        $sealedIds = array_keys($this->svc->categoryIds($business_id, 'sealed', $format));
        $data['genreOptions'] = \App\Category::where('business_id', $business_id)->whereIn('parent_id', $sealedIds ?: [0])
            ->orderBy('name')->pluck('name', 'id')->all();

        // This store's "new stock" slice of the weekly purchasing budget
        // (same numbers as the Inventory Check banner).
        $budget = null;
        try {
            $pb = app(\App\Services\InventoryCheckService::class)
                ->currentPurchaseBudget($business_id, auth()->user()->permitted_locations());
            foreach ($pb['per_store'] ?? [] as $st) {
                if (stripos($locations[$locationId] ?? '', $st['label']) !== false) {
                    $budget = ['store' => $st['label'], 'new' => $st['new'], 'week_no' => $pb['week_no'] ?? null,
                        'start' => $pb['start'] ?? null, 'end' => $pb['end'] ?? null];
                }
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Reorder budget failed', ['err' => $e->getMessage()]);
        }

        return view('report.reorder', array_merge($data, [
            'budget' => $budget,
            'locations' => $locations,
            'locationId' => $locationId,
            'format' => $format,
            'sinceParam' => $since,
            'storeName' => $locations[$locationId] ?? '',
        ]));
    }

    public function csv(Request $request)
    {
        [$business_id, $locations, $locationId, $format, $since] = $this->params($request);
        $data = $this->svc->build($business_id, $locationId, $format, $since);
        $store = preg_replace('/[^a-z]+/', '-', strtolower($locations[$locationId] ?? 'store'));
        $name = 'reorder-' . trim($store, '-') . '-' . $format . '-' . now()->format('Y-m-d') . '.csv';
        $whyLabels = $this->whyLabels();

        return response()->streamDownload(function () use ($data, $whyLabels) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Genre', 'Artist', 'Title', 'UPC', 'Grade', 'Why', 'Sold since last order', 'Sold 10 days',
                'Sold this year', 'Avg days to sell', 'Last sold', 'ERP stock', 'Bin count', 'On order', 'Suggested stock',
                'Order qty', 'Best price', 'Best supplier', 'AMS price', 'Note']);
            foreach ($data['rows'] as $r) {
                fputcsv($out, [
                    $r['genre'], $r['artist'], $r['title'], $r['supplier_upc'], $r['grade'],
                    implode(', ', array_map(function ($w) use ($whyLabels) { return $whyLabels[$w] ?? $w; }, $r['why'])),
                    $r['sold_since'], $r['sold_10d'], $r['sold_ytd'], $r['avg_days_to_sell'], $r['last_sold'],
                    $r['erp_stock'], $r['count'], $r['on_order'], $r['suggested'], $r['order_qty'],
                    $r['best_cost'], $r['best_supplier'], $r['ams_cost'],
                    trim(($r['cant_order'] ? "Can't order: " . $r['cant_order'] . '. ' : '') . ($r['used_note'] ?? '')),
                ]);
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv']);
    }

    /**
     * Backtest against a real past order: run the page as of the day before
     * it and compare titles/copies with that purchase's lines.
     * /reports/reorder/backtest?location_id=&format=&as_of=Y-m-d&since=Y-m-d&purchase_ids=1,2
     */
    public function backtest(Request $request)
    {
        [$business_id, , $locationId, $format, $since] = $this->params($request);
        $asOf = (string) $request->input('as_of');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $asOf)) return response()->json(['error' => 'as_of=Y-m-d required'], 422);
        if (in_array($request->input('blank'), ['sold', 'erp', 'zero'], true)) $this->svc->blankOverride = $request->input('blank');
        if ($request->filled('auto')) $this->svc->autoExtra = array_intersect(explode(',', $request->input('auto')), ['lastyear', 'otherstore', 'core', 'other', 'once']);
        $data = $this->svc->build($business_id, $locationId, $format, $since, $asOf);
        $ids = array_filter(array_map('intval', explode(',', (string) $request->input('purchase_ids'))));
        $actual = \Illuminate\Support\Facades\DB::table('purchase_lines as pl')
            ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
            ->join('variations as v', 'v.id', '=', 'pl.variation_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->where('t.business_id', $business_id)->whereIn('t.id', $ids ?: [0])
            ->groupBy('p.id')
            ->select('p.id', 'p.name', 'c.name as cat', \Illuminate\Support\Facades\DB::raw('SUM(pl.quantity) as qty'))
            ->get();
        $byPid = [];
        $byKey = [];
        foreach ($data['rows'] as $r) {
            foreach ($r['product_ids'] ?? [] as $pid) $byPid[$pid] = $r;
            $byKey[$this->svc->albumKey($r['artist'], $r['title'])] = $r;
        }
        $sug = array_filter($data['rows'], function ($r) { return $r['order_qty'] > 0; });
        $hit = 0; $hitCopies = 0; $missed = []; $matchedRows = [];
        foreach ($actual as $a) {
            $r = $byPid[(int) $a->id] ?? ($byKey[$this->svc->albumKey(null, $a->name)] ?? null);
            if ($r && $r['order_qty'] > 0) {
                $hit++; $hitCopies += min((int) $a->qty, $r['order_qty']);
                $matchedRows[$r['product_id']] = true;
            } else {
                $missed[] = ['name' => $a->name, 'cat' => $a->cat, 'qty' => (float) $a->qty,
                    'page' => $r ? ['why' => $r['why'], 'sold_ytd' => $r['sold_ytd'], 'sold_since' => $r['sold_since']] : 'not on page'];
            }
        }
        $extra = [];
        foreach ($sug as $r) {
            if (empty($matchedRows[$r['product_id']])) $extra[] = ['title' => trim($r['artist'] . ' / ' . $r['title']), 'qty' => $r['order_qty'], 'why' => $r['why']];
        }
        // Which rules agree with Jon: per reason, how many suggested titles he also ordered.
        $byWhy = [];
        foreach ($sug as $r) {
            $hitRow = !empty($matchedRows[$r['product_id']]);
            foreach ($r['why'] as $w) {
                $byWhy[$w] = $byWhy[$w] ?? ['suggested' => 0, 'jon_also' => 0];
                $byWhy[$w]['suggested']++;
                if ($hitRow) $byWhy[$w]['jon_also']++;
            }
        }
        $missWhy = [];
        foreach ($missed as $m) {
            $k = is_array($m['page']) ? implode(',', $m['page']['why']) . (($m['page']['sold_ytd'] ?? 0) <= 2 ? ' (1-2 sold)' : ' (3+ sold)') : 'never sold here this year';
            $missWhy[$k] = ($missWhy[$k] ?? 0) + 1;
        }
        // What else could explain Jon's picks the page missed?
        $missIds = [];
        foreach ($actual as $a) {
            $r = $byPid[(int) $a->id] ?? ($byKey[$this->svc->albumKey(null, $a->name)] ?? null);
            if (!($r && $r['order_qty'] > 0)) $missIds[(int) $a->id] = $a;
        }
        $explain = ['new_in_erp_last_45d' => 0, 'sold_at_other_store_this_year' => 0, 'sold_here_before_this_year' => 0,
            'sold_used_here_last_180d' => 0, 'none_of_these' => 0, 'total_missed' => count($missIds)];
        if ($missIds) {
            $ids = array_keys($missIds);
            $asOfStart = \Carbon\Carbon::parse($asOf);
            $created = \Illuminate\Support\Facades\DB::table('products')->whereIn('id', $ids)->pluck('created_at', 'id');
            $soldWhere = function ($q) use ($business_id) {
                return $q->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
                    ->join('variations as v', 'v.id', '=', 'tsl.variation_id')
                    ->where('t.business_id', $business_id)->where('t.type', 'sell')->where('t.status', 'final');
            };
            $other = $soldWhere(\Illuminate\Support\Facades\DB::table('transaction_sell_lines as tsl'))
                ->whereIn('v.product_id', $ids)->where('t.location_id', '!=', $locationId)
                ->where('t.transaction_date', '>=', $asOfStart->copy()->startOfYear())->where('t.transaction_date', '<=', $asOfStart)
                ->distinct()->pluck('v.product_id')->flip();
            $before = $soldWhere(\Illuminate\Support\Facades\DB::table('transaction_sell_lines as tsl'))
                ->whereIn('v.product_id', $ids)->where('t.location_id', $locationId)
                ->where('t.transaction_date', '<', $asOfStart->copy()->startOfYear())
                ->distinct()->pluck('v.product_id')->flip();
            $usedCats = array_keys($this->svc->categoryIds($business_id, 'used', $format));
            $usedKeys = [];
            foreach ($soldWhere(\Illuminate\Support\Facades\DB::table('transaction_sell_lines as tsl'))
                ->join('products as p', 'p.id', '=', 'v.product_id')
                ->whereIn('p.category_id', $usedCats ?: [0])->where('t.location_id', $locationId)
                ->where('t.transaction_date', '>=', $asOfStart->copy()->subDays(180))->where('t.transaction_date', '<=', $asOfStart)
                ->select('p.name', 'p.product_custom_field1 as artist')->get() as $u) {
                $usedKeys[$this->svc->albumKey($u->artist, $u->name)] = true;
                $usedKeys[$this->svc->albumKey(null, $u->name)] = true;
            }
            foreach ($missIds as $pid => $a) {
                $any = false;
                if (!empty($created[$pid]) && \Carbon\Carbon::parse($created[$pid])->gte($asOfStart->copy()->subDays(45))) { $explain['new_in_erp_last_45d']++; $any = true; }
                if (isset($other[$pid])) { $explain['sold_at_other_store_this_year']++; $any = true; }
                if (isset($before[$pid])) { $explain['sold_here_before_this_year']++; $any = true; }
                if (isset($usedKeys[$this->svc->albumKey(null, $a->name)])) { $explain['sold_used_here_last_180d']++; $any = true; }
                if (!$any) $explain['none_of_these']++;
            }
        }

        return response()->json([
            'explain_missed' => $explain,
            'by_why' => $byWhy,
            'missed_why' => $missWhy,
            'as_of' => $asOf,
            'since' => $data['since']->toDateTimeString(),
            'actual_titles' => count($actual), 'actual_copies' => (float) $actual->sum('qty'),
            'page_titles' => count($sug), 'page_copies' => array_sum(array_column($sug, 'order_qty')),
            'both_titles' => $hit, 'both_copies' => $hitCopies,
            'missed' => array_slice($missed, 0, 80),
            'page_only' => array_slice($extra, 0, 80),
        ]);
    }

    /**
     * Record a distributor order found outside the ERP (the nightly Claude
     * task reads RedEye confirmation emails from orders@ and posts here).
     * Admins only; deduped by key, split by format like the AMS sync.
     */
    public function autoOrder(Request $request)
    {
        abort_unless(auth()->user()->can('business_settings.access'), 403);
        $business_id = $request->session()->get('user.business_id');
        $key = mb_substr((string) $request->input('key'), 0, 60);
        $supplier = mb_substr((string) $request->input('supplier', 'Redeye'), 0, 30);
        $at = (string) $request->input('at');
        $store = $request->input('store') === 'pico' ? 'pico' : 'hollywood';
        if (!preg_match('/^[a-z]+:\w+$/', $key) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $at)) {
            return response()->json(['ok' => false, 'msg' => 'need key like redeye:123 and at Y-m-d H:i'], 422);
        }
        $loc = \App\BusinessLocation::where('business_id', $business_id)->where('name', 'like', '%' . $store . '%')->value('id');
        $lines = [];
        foreach ((array) $request->input('lines', []) as $l) {
            $lines[] = ['upc' => (string) ($l['upc'] ?? ''), 'qty' => (int) ($l['qty'] ?? 0), 'title' => (string) ($l['title'] ?? '')];
        }
        $n = $this->svc->recordAutoOrder($business_id, (int) $loc, $key, $at, $supplier . ' order #' . explode(':', $key)[1], $lines, $supplier);
        return response()->json(['ok' => true, 'recorded' => $n]);
    }

    /** Change a title's genre (sub-category) right from the reorder table. */
    public function saveGenre(Request $request)
    {
        abort_unless(auth()->user()->can('product.update'), 403);
        $business_id = $request->session()->get('user.business_id');
        $sub = (int) $request->input('sub_category_id');
        $cat = \App\Category::where('business_id', $business_id)->where('id', $sub)->first();
        if (!$cat || !$cat->parent_id) return response()->json(['ok' => false, 'msg' => 'Unknown genre'], 422);
        $ids = array_filter(array_map('intval', explode(',', (string) $request->input('product_ids'))));
        $n = 0;
        // Same-named genre under each product's own category, so a used copy
        // ("Vinyl - Used") gets that category's "Rock", not sealed's.
        $siblings = [];
        foreach (\App\Product::where('business_id', $business_id)->whereIn('id', $ids ?: [0])->get() as $p) {
            if (!$p->category_id) continue;
            if ($p->category_id == $cat->parent_id) {
                $target = $cat->id;
            } else {
                if (!array_key_exists($p->category_id, $siblings)) {
                    $siblings[$p->category_id] = \App\Category::where('business_id', $business_id)->where('parent_id', $p->category_id)
                        ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($cat->name))])->value('id');
                }
                $target = $siblings[$p->category_id];
                if (!$target) continue;
            }
            $old = optional(\App\Category::find($p->sub_category_id))->name;
            $p->sub_category_id = $target;
            $p->save();
            $n++;
            try {
                activity()->performedOn($p)->causedBy(auth()->user())
                    ->withProperties(['update_note' => $p->name . ' - genre ' . ($old ?: 'none') . ' -> ' . $cat->name . ' (Weekly Reorder)'])
                    ->log('edited');
            } catch (\Throwable $e) {}
        }
        return response()->json(['ok' => $n > 0, 'updated' => $n]);
    }

    public function submitFamilyCount(Request $request)
    {
        [$business_id, , $locationId] = $this->params($request);
        $rec = $this->svc->submitFamilyCount($business_id, $locationId, auth()->user()->first_name ?? '', (int) $request->input('counted'));
        return response()->json(['ok' => true, 'at' => $rec['at']]);
    }

    public function saveFamilyCount(Request $request)
    {
        [$business_id, , $locationId] = $this->params($request);
        $key = mb_substr((string) $request->input('key'), 0, 80);
        $raw = trim((string) $request->input('qty'));
        if (!preg_match('/^(comics|magazines):/', $key)) return response()->json(['ok' => false], 422);
        $this->svc->saveFamilyCount($business_id, $locationId, $key, $raw === '' ? null : (int) $raw, auth()->user()->first_name ?? '');
        return response()->json(['ok' => true]);
    }

    /**
     * "We order every N weeks" box at the top of the comics and sealed pages
     * (Sarah 10/15). Sealed music keeps it as months of cover, as before.
     */
    public function saveOrderEvery(Request $request)
    {
        [$business_id, , $locationId, $format] = $this->params($request);
        if ($format === 'other') abort(422);
        $weeks = max(0.5, min(52, (float) $request->input('weeks')));
        $key = $format === 'comics' ? 'cover_weeks_comics' : 'cover_months_' . $format;
        $this->svc->saveSettings($business_id, [$key => $format === 'comics' ? $weeks : round($weeks / 4.345, 3)]);
        return redirect()->action('ReorderController@index', array_filter(['location_id' => $locationId, 'format' => $format, 'since' => $request->input('since')]));
    }

    /** Per-row "Last ordered" date; blank clears it. */
    public function saveLastOrder(Request $request)
    {
        [$business_id, , $locationId] = $this->params($request);
        $key = mb_substr((string) $request->input('key'), 0, 120);
        $date = trim((string) $request->input('date'));
        if (!preg_match('/^(vinyl|cd|cassette):p\d+$|^comics:(comics|magazines):/', $key)) return response()->json(['ok' => false], 422);
        if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) return response()->json(['ok' => false], 422);
        $this->svc->saveLastOrder($business_id, $locationId, $key, $date === '' ? null : $date, auth()->user()->first_name ?? '');
        return response()->json(['ok' => true]);
    }

    /** Most kallax "Not here" (stock to 0, Discogs listing expired) one person can save per day. */
    const KALLAX_ZERO_DAILY_CAP = 150;
    /**
     * Who can save kallax "Not here" (Jon 12/10, "for now"): admin (Jon, user 1),
     * Fateen (10, fatteen), Nick (56, nick1), Clarissa (82). Others see no Not here button.
     */
    const KALLAX_REMOVERS = [1, 10, 56, 82];

    public static function canKallaxRemove($user = null): bool
    {
        $user = $user ?: auth()->user();
        return $user && in_array((int) $user->id, self::KALLAX_REMOVERS, true);
    }

    public function saveCount(Request $request)
    {
        [$business_id, , $locationId] = $this->params($request);
        $pid = (int) $request->input('product_id');
        $raw = trim((string) $request->input('qty'));
        if (!$pid) return response()->json(['ok' => false], 422);
        $members = array_map('intval', array_filter(explode(',', (string) $request->input('product_ids', ''))));
        // Shelf count sends which bin it was counted in (Jon 11/8: warn when the same record is scanned again in another bin).
        $where = [];
        $bk = (string) $request->input('bin_key', '');
        if (preg_match('/^[a-z0-9-]+\|\d+$/', $bk) || preg_match('/^kallax\|[A-Z0-9]{1,40}$/', $bk)) $where = ['bin_key' => $bk, 'bin' => mb_substr(trim((string) $request->input('bin', '')), 0, 80)];
        // Kallax count "Not here" (Jon 12/10): zeroing takes the record off Discogs, so it needs the
        // page's reviewed confirmation, and one person can zero at most KALLAX_ZERO_DAILY_CAP a day.
        if (strpos($bk, 'kallax|') === 0 && $raw !== '' && (int) $raw === 0) {
            if (!self::canKallaxRemove()) return response()->json(['ok' => false, 'msg' => 'Not saved: only admin, Fateen, Clarissa and Nick can mark Not here.'], 403);
            if ((string) $request->input('confirm_zero') !== '1') return response()->json(['ok' => false, 'msg' => 'Not saved: Not here has to be confirmed with Save not here.'], 422);
            $capKey = 'kallax_zero:' . auth()->id() . ':' . now()->format('Y-m-d');
            $n = (int) \Cache::get($capKey, 0);
            if ($n >= self::KALLAX_ZERO_DAILY_CAP) {
                \Log::warning('Kallax not-here cap hit', ['user_id' => auth()->id(), 'product_id' => $pid]);
                return response()->json(['ok' => false, 'msg' => 'Not saved: ' . self::KALLAX_ZERO_DAILY_CAP . ' records marked Not here today is the limit. Ask Jon or Sarah.'], 429);
            }
            \Cache::put($capKey, $n + 1, now()->endOfDay());
        }
        $prevCount = $this->svc->loadState($business_id)['counts'][$locationId . ':' . $pid] ?? null;
        $this->svc->saveCount($business_id, $locationId, $pid, $raw === '' ? null : (int) $raw, auth()->user()->first_name ?? '', $members, $where);

        // Also make the ERP stock match the count (single-entry rows only).
        $erp = ['updated' => false, 'note' => ''];
        // Stock went down after the count page was opened (Jon 12/15: MC Breed was listed on
        // Discogs and moved out at 13:34, then a count opened earlier saved "0 -> 1" at 13:35).
        // Copies sold or moved out since then are not added back: count minus what left.
        if ($raw !== '' && is_numeric($request->input('erp_seen'))) {
            $seen = (float) $request->input('erp_seen');
            $nowQty = (float) \DB::table('variation_location_details')->where('product_id', $pid)->where('location_id', $locationId)->sum('qty_available');
            if ($nowQty < $seen - 0.01) {
                $left = (int) round($seen - $nowQty);
                $adj = max(0, (int) $raw - $left);
                \Log::info('Shelf count adjusted for stock that left after the page opened', ['product_id' => $pid, 'location_id' => $locationId, 'counted' => (int) $raw, 'seen' => $seen, 'now' => $nowQty, 'applied' => $adj]);
                $raw = (string) $adj;
                $erp['left_since_open'] = $left;
            }
        }
        if ($raw !== '') {
            if (!auth()->user()->can('product.update')) {
                $erp['note'] = 'no permission to change ERP stock';
            } elseif (count(array_unique(array_merge([$pid], $members))) > 1) {
                // Album entered several times: the count goes to the listing
                // that was counted only; the other copies are left alone
                // (Sarah 10/14: "her count should just go to her listing").
                $erp = $this->svc->applyCountToErp($business_id, $locationId, $pid, (int) $raw);
            } elseif (!auth()->user()->can('product.update')) {
                $erp['note'] = 'no permission to change ERP stock';
            } else {
                $erp = $this->svc->applyCountToErp($business_id, $locationId, $pid, (int) $raw);
            }
        }
        // Kallax Not here / found again -> Discogs listing off sale / back on sale (Jon 12/14).
        if (strpos($bk, 'kallax|') === 0 && $raw !== '') {
            try {
                $want = null;
                if ((int) $raw === 0) $want = 'Draft';
                elseif ((is_array($prevCount) && (int) ($prevCount['qty'] ?? 1) === 0 && strpos((string) ($prevCount['bin_key'] ?? ''), 'kallax|') === 0) || \App\Services\KallaxDiscogsStatus::wasDrafted($pid)) $want = 'For Sale';
                if ($want) {
                    \App\Services\KallaxDiscogsStatus::enqueue($business_id, $pid, $want);
                    \App\Services\KallaxDiscogsStatus::process($business_id, 6, $pid);
                    $erp['discogs'] = $want === 'Draft' ? 'off sale on Discogs' : 'back on sale on Discogs';
                }
            } catch (\Throwable $e) {
                \Log::warning('Kallax Discogs status: ' . $e->getMessage(), ['product_id' => $pid]);
            }
        }
        return response()->json(['ok' => true, 'erp' => $erp]);
    }

    /**
     * Counts saved before 10/14 on combined album rows never reached ERP
     * stock. Re-apply them: counted copy = count minus what sold at that
     * store since, same-album copies (same category) = 0. GET previews,
     * POST applies. Owner-only.
     */
    public function backfillCombinedCounts(Request $request)
    {
        $u = auth()->user();
        if (!$u || strtolower(trim((string) $u->first_name)) !== 'jonathan' || strtolower(trim((string) $u->last_name)) !== 'hedvat') abort(403);
        $business_id = (int) $request->session()->get('user.business_id');
        $since = preg_replace('/[^0-9-]/', '', (string) $request->input('since', '2026-10-09'));
        $state = $this->svc->loadState($business_id);
        $plan = [];
        foreach ($state['counts'] as $key => $c) {
            if (substr((string) ($c['at'] ?? ''), 0, 10) < $since) continue;
            [$loc, $pid] = array_map('intval', explode(':', $key));
            $p = \DB::table('products')->where('business_id', $business_id)->where('id', $pid)->select('id', 'name', 'artist', 'category_id')->first();
            if (!$p) continue;
            $k = $this->svc->albumKey($p->artist, $p->name);
            if ($k === '') continue;
            $words = array_filter(explode(' ', preg_replace('/[^a-z0-9]+/', ' ', strtolower(substr($k, strpos($k, '|') + 1)))), function ($w) { return strlen($w) >= 3; });
            if (!$words) continue;
            usort($words, function ($a, $b) { return strlen($b) - strlen($a); });
            $others = [];
            foreach (\DB::table('products')->where('business_id', $business_id)->where('is_inactive', 0)->where('category_id', $p->category_id)
                ->where('id', '!=', $pid)->whereRaw('LOWER(name) LIKE ?', ['%' . $words[0] . '%'])->select('id', 'name', 'artist')->limit(300)->get() as $o) {
                $ok = $this->svc->albumKey($o->artist, $o->name);
                // Exact album key only (no title-only joins: "Muse" by Jimin
                // is not the Muse CD), and the same (...) edition text
                // ("Born To Die (Paradise)" is a different release).
                $paren = function ($n) { preg_match_all('/[\(\[]([^\)\]]*)[\)\]]/', strtolower((string) $n), $m); $x = array_map('trim', $m[1]); sort($x); return $x; };
                if ($ok === $k && strpos($k, '|') > 0 && $paren($o->name) === $paren($p->name)) $others[] = $o;
            }
            $sold = (float) \DB::table('transaction_sell_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
                ->where('t.type', 'sell')->where('t.status', 'final')->where('t.location_id', $loc)
                ->whereIn('l.product_id', array_merge([$pid], array_map(function ($o) { return (int) $o->id; }, $others)))
                ->where('t.transaction_date', '>=', $c['at'])->sum('l.quantity');
            $want = max(0, (int) $c['qty'] - (int) round($sold));
            $now = (float) \DB::table('variation_location_details')->where('product_id', $pid)->where('location_id', $loc)->sum('qty_available');
            $otherStock = [];
            foreach ($others as $o) {
                $q = (float) \DB::table('variation_location_details')->where('product_id', $o->id)->where('location_id', $loc)->sum('qty_available');
                if ($q != 0) $otherStock[] = ['id' => (int) $o->id, 'name' => $o->name, 'qty' => $q];
            }
            if (abs($now - $want) < 0.01) continue;
            $plan[] = ['loc' => $loc, 'pid' => $pid, 'name' => $p->name, 'counted' => (int) $c['qty'], 'counted_at' => $c['at'], 'sold_since' => $sold, 'erp_now' => $now, 'set_to' => $want, 'zero' => $otherStock];
        }
        if ($request->isMethod('post')) {
            $n = 0;
            $only = array_map('intval', (array) $request->input('only', []));
            foreach ($plan as $x) {
                if ($only && !in_array((int) $x['pid'], $only, true)) continue;
                $this->svc->applyCountToErp($business_id, $x['loc'], $x['pid'], $x['set_to']);
                $n++;
            }
            return response()->json(['success' => true, 'applied' => $n]);
        }
        return response()->json(['since' => $since, 'to_fix' => count($plan), 'plan' => $plan]);
    }

    /**
     * Jon's imported 10/5 CD count never reached ERP stock (importCounts only
     * stores counts). Apply it to every listing whose LATEST count is still
     * that import; anything Clarissa counted later already replaced it and
     * is left alone (Sarah 10/14). Stock = count minus what that store sold
     * since. GET previews, POST applies. Owner-only.
     */
    public function applyImportedCount(Request $request)
    {
        $u = auth()->user();
        if (!$u || strtolower(trim((string) $u->first_name)) !== 'jonathan' || strtolower(trim((string) $u->last_name)) !== 'hedvat') abort(403);
        $business_id = (int) $request->session()->get('user.business_id');
        $at = preg_replace('/[^0-9: -]/', '', (string) $request->input('at', '2026-10-05 23:59:00'));
        $state = $this->svc->loadState($business_id);
        $plan = []; $sum = ['entries' => 0, 'already_right' => 0, 'erp_too_high' => 0, 'erp_too_low' => 0, 'copies_removed' => 0, 'copies_added' => 0];
        foreach ($state['counts'] as $key => $c) {
            if (($c['at'] ?? '') !== $at) continue;
            [$loc, $pid] = array_map('intval', explode(':', $key));
            $sum['entries']++;
            $sold = (float) \DB::table('transaction_sell_lines as l')->join('transactions as t', 't.id', '=', 'l.transaction_id')
                ->where('t.type', 'sell')->where('t.status', 'final')->where('t.location_id', $loc)->where('l.product_id', $pid)
                ->where('t.transaction_date', '>=', $at)->sum('l.quantity');
            $want = max(0, (int) $c['qty'] - (int) round($sold));
            $now = (float) \DB::table('variation_location_details')->where('product_id', $pid)->where('location_id', $loc)->sum('qty_available');
            if (abs($now - $want) < 0.01) { $sum['already_right']++; continue; }
            if ($now > $want) { $sum['erp_too_high']++; $sum['copies_removed'] += $now - $want; } else { $sum['erp_too_low']++; $sum['copies_added'] += $want - $now; }
            $plan[] = ['loc' => $loc, 'pid' => $pid, 'name' => (string) \DB::table('products')->where('id', $pid)->value('name'), 'counted' => (int) $c['qty'], 'sold_since' => $sold, 'erp_now' => $now, 'set_to' => $want];
        }
        if ($request->isMethod('post')) {
            $n = 0;
            foreach ($plan as $x) { $r = $this->svc->applyCountToErp($business_id, $x['loc'], $x['pid'], $x['set_to']); if (!empty($r['updated'])) $n++; }
            return response()->json(['success' => true, 'updated' => $n, 'of' => count($plan)]);
        }
        usort($plan, function ($a, $b) { return abs($b['erp_now'] - $b['set_to']) <=> abs($a['erp_now'] - $a['set_to']); });
        return response()->json(['count_from' => $at, 'summary' => $sum, 'biggest' => array_slice($plan, 0, 30)]);
    }

    public function importCounts(Request $request)
    {
        [$business_id, , $locationId, $format] = $this->params($request);
        $request->validate(['file' => 'required|file']);
        $countedAt = $request->input('counted_on') && preg_match('/^\d{4}-\d{2}-\d{2}$/', $request->input('counted_on'))
            ? $request->input('counted_on') . ' 23:59:00' : now()->toDateTimeString();

        $fh = fopen($request->file('file')->getRealPath(), 'r');
        $header = array_map(function ($h) { return strtolower(trim((string) $h)); }, fgetcsv($fh) ?: []);
        $upcCol = array_search('upc', $header);
        $qtyCol = false;
        foreach (['qty', 'count', 'quantity', 'qty in stock', 'in stock', 'bin count'] as $c) {
            if (($qtyCol = array_search($c, $header)) !== false) break;
        }
        if ($upcCol === false || $qtyCol === false) {
            return back()->with('status', ['success' => 0, 'msg' => 'The file needs a "upc" column and a "qty" column.']);
        }
        $pairs = [];
        while (($row = fgetcsv($fh)) !== false) {
            if (!isset($row[$upcCol]) || trim((string) ($row[$qtyCol] ?? '')) === '') continue;
            $pairs[] = ['upc' => $row[$upcCol], 'qty' => (int) $row[$qtyCol]];
        }
        fclose($fh);
        [$matched, $unmatched] = $this->svc->importCounts($business_id, $locationId, $pairs, $countedAt, auth()->user()->first_name ?? '');

        return redirect()->action('ReorderController@index', ['location_id' => $locationId, 'format' => $format])
            ->with('status', ['success' => 1, 'msg' => "Loaded {$matched} bin counts. " . count($unmatched) . ' barcodes had no match in the ERP.']);
    }

    public function markOrdered(Request $request)
    {
        [$business_id, , $locationId, $format] = $this->params($request);
        $lines = [];
        foreach ((array) $request->input('lines', []) as $l) {
            $qty = (int) ($l['qty'] ?? 0);
            if ($qty < 1) continue;
            $lines[] = [
                'product_id' => (int) ($l['product_id'] ?? 0) ?: null,
                'upc' => (string) ($l['upc'] ?? ''),
                'title' => mb_substr((string) ($l['title'] ?? ''), 0, 200),
                'supplier' => mb_substr((string) ($l['supplier'] ?? ''), 0, 60),
                'qty' => $qty,
            ];
        }
        if (empty($lines)) {
            return response()->json(['ok' => false, 'msg' => 'Nothing to order.'], 422);
        }
        // Backdate when the order went in earlier than the click (admins only).
        $at = null;
        if ($request->filled('at') && auth()->user()->can('business_settings.access')
            && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/', $request->input('at'))) {
            $at = $request->input('at');
        }
        $order = $this->svc->markOrdered($business_id, $locationId, $format, $lines, auth()->user()->first_name ?? '',
            mb_substr((string) $request->input('note', ''), 0, 200), $at);
        return response()->json(['ok' => true, 'id' => $order['id']]);
    }

    /** They copied a distributor's list to build the cart: goes in their shift note as ready for Jon. */
    public function listCopied(Request $request)
    {
        [$business_id, , $locationId, $format] = $this->params($request);
        $supplier = mb_substr(trim((string) $request->input('supplier')), 0, 60);
        $titles = max(0, min(9999, (int) $request->input('titles')));
        if ($supplier === '' || !$titles) return response()->json(['ok' => false], 422);
        \App\Services\InventoryShiftNote::log('list', (int) $business_id, (int) auth()->id(),
            ['supplier' => $supplier, 'titles' => $titles, 'format' => $format, 'location_id' => $locationId]);
        return response()->json(['ok' => true]);
    }

    public function deleteOrder(Request $request, string $id)
    {
        [$business_id, , $locationId, $format] = $this->params($request);
        $this->svc->deleteOrder($business_id, $id);
        return redirect()->action('ReorderController@index', ['location_id' => $locationId, 'format' => $format])
            ->with('status', ['success' => 1, 'msg' => 'Order removed from the log.']);
    }

    public function saveSettings(Request $request)
    {
        [$business_id, , $locationId, $format] = $this->params($request);
        $num = function ($k, $def, $min, $max) use ($request) {
            $v = (float) $request->input($k, $def);
            return max($min, min($max, $v));
        };
        $d = ReorderService::DEFAULT_SETTINGS;
        $this->svc->saveSettings($business_id, [
            'cover_months_vinyl' => $num('cover_months_vinyl', $d['cover_months_vinyl'], 0.1, 6),
            'cover_months_cd'    => $num('cover_months_cd', $d['cover_months_cd'], 0.1, 6),
            'cover_months_cassette' => $num('cover_months_cassette', $d['cover_months_cassette'], 0.1, 12),
            'abc_factor' => ['A' => $num('abc_A', 1.25, 0, 3), 'B' => $num('abc_B', 1, 0, 3), 'C' => $num('abc_C', 0.75, 0, 3)],
            'xyz_factor' => ['X' => $num('xyz_X', 1, 0, 3), 'Y' => $num('xyz_Y', 0.9, 0, 3), 'Z' => $num('xyz_Z', 0.75, 0, 3)],
            'bought_once_days' => (int) $num('bought_once_days', 90, 1, 365),
            'used_fast_days'   => (int) $num('used_fast_days', 45, 1, 365),
            'used_min_price'   => $num('used_min_price', 15, 0, 1000),
            'max_line_qty'     => (int) $num('max_line_qty', 10, 1, 100),
            'core_min_qty'     => (int) $num('core_min_qty', $d['core_min_qty'], 1, 20),
            'count_fresh_days' => (int) $num('count_fresh_days', 21, 1, 120),
            'blank_count' => in_array($request->input('blank_count'), ['sold', 'erp', 'zero'], true) ? $request->input('blank_count') : 'sold',
        ]);
        return redirect()->action('ReorderController@index', ['location_id' => $locationId, 'format' => $format])
            ->with('status', ['success' => 1, 'msg' => 'Settings saved.']);
    }

    public function whyLabels(): array
    {
        return [
            'sold' => 'Sold since last order',
            'core' => 'Always stock: check the bin',
            'overdue' => "Hasn't sold lately: missing?",
            'once' => 'Bought once, sold fast',
            'used' => 'Sells used: buy new',
            'lastyear' => 'Sold here last year',
            'otherstore' => 'Sells at the other store',
            'other' => 'Sold this year',
        ];
    }
}
