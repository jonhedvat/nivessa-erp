<?php

namespace App\Utils;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Store sections (Sarah 2026-12-07): managers split the store into sections
 * ("Used rock", "New wave vinyl", "DVDs", "Magazines"...) on the Manager
 * Dashboard and assign people to them. A section is a set of categories
 * (a whole format, e.g. "DVD") and/or category > genre pairs (e.g.
 * "Vinyl - Used > Rock"). At a check-in the manager sees how that person's
 * sections are selling and what each one needs.
 *
 * Also the store-wide "items added to the ERP" numbers for check-ins.
 *
 * No migration: storage/app/store_sections.json.
 */
class StoreSections
{
    const PATH = 'store_sections.json';
    const CACHE_SECONDS = 600;
    const TARGET_WEEKS = 8;   // under this many weeks of stock = running low
    const STALE_DAYS = 180;   // in stock this long with no sale here = sitting
    const NEW_DAYS = 14;      // "New arrivals" = barcoded at the store this recently

    /** Normalize any store key ('hw', 'hollywood', 'pico') to 'hollywood' / 'pico'. */
    public static function storeKey($store)
    {
        $s = strtolower(trim((string) $store));
        return ($s === 'hw' || $s === 'hollywood') ? 'hollywood' : 'pico';
    }

    public static function locationId($businessId, $store)
    {
        $needle = self::storeKey($store);
        foreach (DB::table('business_locations')->where('business_id', $businessId)->get(['id', 'name']) as $l) {
            if (stripos($l->name, $needle) !== false) {
                return (int) $l->id;
            }
        }
        return null;
    }

    public static function all()
    {
        if (!Storage::exists(self::PATH)) {
            return [];
        }
        $d = json_decode(Storage::get(self::PATH), true);
        return is_array($d) ? $d : [];
    }

    private static function saveAll(array $items)
    {
        Storage::put(self::PATH, json_encode(array_values($items), JSON_PRETTY_PRINT));
    }

    /** Sections for one store, in the order they were made. */
    public static function forStore($businessId, $store)
    {
        $store = self::storeKey($store);
        return array_values(array_filter(self::all(), function ($s) use ($businessId, $store) {
            return (int) ($s['business_id'] ?? 0) === (int) $businessId && ($s['store'] ?? '') === $store;
        }));
    }

    /** Sections (any store) this person is assigned to. */
    public static function forEmployee($businessId, $userId)
    {
        return array_values(array_filter(self::all(), function ($s) use ($businessId, $userId) {
            return (int) ($s['business_id'] ?? 0) === (int) $businessId
                && in_array((int) $userId, array_map('intval', (array) ($s['employee_ids'] ?? [])), true);
        }));
    }

    /** Add or update one section. Returns the saved row. */
    public static function upsert($businessId, $store, $id, $name, array $rules, array $employeeIds, $by)
    {
        $items = self::all();
        $row = null;
        foreach ($items as $i => $s) {
            if ($id !== '' && ($s['id'] ?? '') === $id && (int) ($s['business_id'] ?? 0) === (int) $businessId) {
                $row = $i;
            }
        }
        $data = [
            'id' => $row === null ? uniqid('sec_') : $items[$row]['id'],
            'business_id' => (int) $businessId,
            'store' => self::storeKey($store),
            'name' => $name,
            'rules' => array_values(array_unique($rules)),
            'employee_ids' => array_values(array_unique(array_map('intval', $employeeIds))),
            'created_at' => $row === null ? date('Y-m-d H:i:s') : ($items[$row]['created_at'] ?? date('Y-m-d H:i:s')),
            'updated_at' => date('Y-m-d H:i:s'),
            'updated_by' => $by,
        ];
        if ($row !== null && isset($items[$row]['requirements'])) {
            $data['requirements'] = $items[$row]['requirements'];
        }
        if ($row === null) {
            $items[] = $data;
        } else {
            $items[$row] = $data;
        }
        self::saveAll($items);
        return $data;
    }

    /** What a good section looks like, shown on Spot Checks to the manager and the people on it. */
    public static function setRequirements($businessId, $id, $text)
    {
        $items = self::all();
        foreach ($items as $i => $s) {
            if (($s['id'] ?? '') === $id && (int) ($s['business_id'] ?? 0) === (int) $businessId) {
                $items[$i]['requirements'] = $text;
            }
        }
        self::saveAll($items);
    }

    public static function delete($businessId, $id)
    {
        self::saveAll(array_filter(self::all(), function ($s) use ($businessId, $id) {
            return !(($s['id'] ?? '') === $id && (int) ($s['business_id'] ?? 0) === (int) $businessId);
        }));
    }

    /**
     * Picker options: every format ("Vinyl - Used") and every format > genre
     * ("Vinyl - Used > Rock"). Value = "catId" or "catId|subId".
     */
    public static function categoryOptions($businessId)
    {
        $rows = DB::table('categories')->where('business_id', $businessId)
            ->where('category_type', 'product')->whereNull('deleted_at')
            ->orderBy('name')->get(['id', 'name', 'parent_id']);
        $parents = [];
        $kids = [];
        foreach ($rows as $r) {
            if ((int) $r->parent_id === 0) {
                $parents[(int) $r->id] = $r->name;
            } else {
                $kids[(int) $r->parent_id][] = $r;
            }
        }
        // New arrivals (Sarah 2026-12-14): a whole format, only items
        // barcoded at the section's store in the last NEW_DAYS days, so
        // someone can own the "New arrivals - Vinyl" / "- CD" bins.
        $out = [];
        foreach ($parents as $pid => $pname) {
            $out['new:' . $pid] = 'New arrivals: ' . $pname;
        }
        foreach ($parents as $pid => $pname) {
            $out[(string) $pid] = $pname . ' (all)';
            foreach ($kids[$pid] ?? [] as $k) {
                $out[$pid . '|' . (int) $k->id] = $pname . ' > ' . $k->name;
            }
        }
        return $out;
    }

    /** Human label for a section's rules, e.g. "Vinyl - Used > Rock, DVD (all)". */
    public static function rulesLabel(array $rules, array $options)
    {
        return implode(', ', array_map(function ($r) use ($options) {
            return $options[$r] ?? ('#' . $r);
        }, $rules));
    }

    /**
     * Limit a products query (alias p) to the section's categories / genres.
     * "new:<catId>" = that format, only products barcoded (purchase / opening
     * stock line) at $loc in the last NEW_DAYS days.
     */
    private static function scope($q, array $rules, $loc = null)
    {
        $since = Carbon::now()->subDays(self::NEW_DAYS)->toDateTimeString();
        return $q->where(function ($w) use ($rules, $loc, $since) {
            foreach ($rules as $r) {
                if (strpos((string) $r, 'new:') === 0) {
                    $cat = (int) substr((string) $r, 4);
                    if (!$cat) {
                        continue;
                    }
                    $w->orWhere(function ($x) use ($cat, $loc, $since) {
                        $x->where('p.category_id', $cat)->whereRaw(
                            'EXISTS (SELECT 1 FROM purchase_lines npl JOIN transactions nt ON nt.id = npl.transaction_id'
                            . " WHERE npl.product_id = p.id AND nt.type IN ('purchase','opening_stock')"
                            . ($loc ? ' AND nt.location_id = ' . (int) $loc : '')
                            . ' AND COALESCE(npl.created_at, nt.created_at) >= ?)', [$since]);
                    });
                    continue;
                }
                $parts = explode('|', (string) $r);
                $cat = (int) $parts[0];
                $sub = isset($parts[1]) ? (int) $parts[1] : 0;
                if (!$cat) {
                    continue;
                }
                $w->orWhere(function ($x) use ($cat, $sub) {
                    $x->where('p.category_id', $cat);
                    if ($sub) {
                        $x->where('p.sub_category_id', $sub);
                    }
                });
            }
        });
    }

    /**
     * How one section is doing at its store and what it needs. Cached 10 min.
     *
     * sold / sold_prev: final sales at the store (returns off), last 28 days
     * and the 28 before. added: items put into stock at the store (purchase /
     * opening stock lines, same as the dashboard's "Items listed"), last 28
     * days. on_hand: units in stock at the store now. weeks_left: on_hand /
     * average weekly sales over 90 days. sold_out: titles that sold here in
     * 90 days with none left here. stale: units in stock here, in the ERP
     * 6+ months, no sale of that product here in 6 months.
     */
    public static function stats($businessId, array $section)
    {
        $rules = (array) ($section['rules'] ?? []);
        $loc = self::locationId($businessId, $section['store'] ?? 'pico');
        if (!$rules || !$loc) {
            return null;
        }
        $key = 'store_sections:' . $businessId . ':' . $loc . ':' . md5(json_encode($rules));
        return Cache::remember($key, self::CACHE_SECONDS, function () use ($businessId, $loc, $rules) {
            return self::compute($businessId, $loc, $rules);
        });
    }

    private static function compute($businessId, $loc, array $rules)
    {
        $now = Carbon::now();
        $d28 = $now->copy()->subDays(28)->toDateTimeString();
        $d56 = $now->copy()->subDays(56)->toDateTimeString();
        $d90 = $now->copy()->subDays(90)->toDateTimeString();
        $dStale = $now->copy()->subDays(self::STALE_DAYS)->toDateTimeString();
        $net = 'tsl.quantity - COALESCE(tsl.quantity_returned, 0)';
        $q28 = DB::getPdo()->quote($d28);
        $q56 = DB::getPdo()->quote($d56);

        // Sales here, by genre, over 90 days (28 / prior 28 split out).
        $sales = self::scope(DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->join('products as p', 'p.id', '=', 'tsl.product_id')
            ->where('t.business_id', $businessId)->where('t.type', 'sell')->where('t.status', 'final')
            ->where('t.location_id', $loc)->where('t.transaction_date', '>=', $d90), $rules, $loc)
            ->groupBy('p.category_id', 'p.sub_category_id')
            ->select('p.category_id', 'p.sub_category_id',
                DB::raw("SUM($net) as q90"),
                DB::raw("SUM(CASE WHEN t.transaction_date >= $q28 THEN $net ELSE 0 END) as q28"),
                DB::raw("SUM(CASE WHEN t.transaction_date >= $q28 THEN ($net) * COALESCE(tsl.unit_price_inc_tax, 0) ELSE 0 END) as a28"),
                DB::raw("SUM(CASE WHEN t.transaction_date >= $q56 AND t.transaction_date < $q28 THEN $net ELSE 0 END) as qp"),
                DB::raw("SUM(CASE WHEN t.transaction_date >= $q56 AND t.transaction_date < $q28 THEN ($net) * COALESCE(tsl.unit_price_inc_tax, 0) ELSE 0 END) as ap"))
            ->get();

        $stock = self::scope(DB::table('variation_location_details as vld')
            ->join('products as p', 'p.id', '=', 'vld.product_id')
            ->join('variations as v', 'v.id', '=', 'vld.variation_id')
            ->where('p.business_id', $businessId)->where('vld.location_id', $loc)
            ->where('vld.qty_available', '>', 0)->where('p.not_for_selling', 0), $rules, $loc)
            ->groupBy('p.category_id', 'p.sub_category_id')
            ->select('p.category_id', 'p.sub_category_id', DB::raw('SUM(vld.qty_available) as q'),
                DB::raw('SUM(vld.qty_available * COALESCE(v.sell_price_inc_tax, 0)) as val'))
            ->get();

        $at = 'COALESCE(pl.created_at, t.created_at)';
        $added = self::scope(DB::table('purchase_lines as pl')
            ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
            ->join('products as p', 'p.id', '=', 'pl.product_id')
            ->where('t.business_id', $businessId)->whereIn('t.type', ['purchase', 'opening_stock'])
            ->where('t.location_id', $loc)->whereRaw("$at >= ?", [$d28]), $rules, $loc)
            ->select(DB::raw('SUM(pl.quantity) as q'))
            ->value('q');

        $names = DB::table('categories')->where('business_id', $businessId)->pluck('name', 'id')->all();
        $g = [];
        $tot = ['sold' => 0.0, 'sold_amt' => 0.0, 'sold_prev' => 0.0, 'sold_prev_amt' => 0.0, 'sold90' => 0.0, 'on_hand' => 0.0, 'on_hand_value' => 0.0];
        $row = function ($r) use (&$g, $names) {
            $k = (int) $r->category_id . '|' . (int) $r->sub_category_id;
            if (!isset($g[$k])) {
                $label = $r->sub_category_id ? ($names[(int) $r->sub_category_id] ?? 'No genre') : 'No genre';
                $g[$k] = ['label' => $label, 'format' => $names[(int) $r->category_id] ?? 'Uncategorized', 'sold90' => 0.0, 'sold28' => 0.0, 'on_hand' => 0.0];
            }
            return $k;
        };
        foreach ($sales as $r) {
            $k = $row($r);
            $g[$k]['sold90'] += (float) $r->q90;
            $g[$k]['sold28'] += (float) $r->q28;
            $tot['sold'] += (float) $r->q28;
            $tot['sold_amt'] += (float) $r->a28;
            $tot['sold_prev'] += (float) $r->qp;
            $tot['sold_prev_amt'] += (float) $r->ap;
            $tot['sold90'] += (float) $r->q90;
        }
        foreach ($stock as $r) {
            $k = $row($r);
            $g[$k]['on_hand'] += (float) $r->q;
            $tot['on_hand'] += (float) $r->q;
            $tot['on_hand_value'] += (float) $r->val;
        }
        $weekly = $tot['sold90'] / 13;

        // Titles that sell here and are gone from this store.
        $soldOut = self::scope(DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->join('products as p', 'p.id', '=', 'tsl.product_id')
            ->where('t.business_id', $businessId)->where('t.type', 'sell')->where('t.status', 'final')
            ->where('t.location_id', $loc)->where('t.transaction_date', '>=', $d90), $rules, $loc)
            ->whereRaw('NOT EXISTS (SELECT 1 FROM variation_location_details x WHERE x.product_id = p.id AND x.location_id = ? AND x.qty_available > 0)', [$loc])
            ->groupBy('p.id', 'p.name')
            ->havingRaw("SUM($net) >= 2")
            ->orderByRaw("SUM($net) desc")
            ->limit(6)
            ->select('p.name', DB::raw("SUM($net) as q"))
            ->get();

        // Stock sitting: in the ERP 6+ months, no sale of it here in 6 months.
        $stale = self::scope(DB::table('variation_location_details as vld')
            ->join('products as p', 'p.id', '=', 'vld.product_id')
            ->where('p.business_id', $businessId)->where('vld.location_id', $loc)
            ->where('vld.qty_available', '>', 0)->where('p.not_for_selling', 0)
            ->where('p.created_at', '<', $dStale), $rules, $loc)
            ->whereRaw('NOT EXISTS (SELECT 1 FROM transaction_sell_lines s JOIN transactions st ON st.id = s.transaction_id'
                . " WHERE s.product_id = p.id AND st.location_id = ? AND st.type = 'sell' AND st.status = 'final' AND st.transaction_date >= ?)", [$loc, $dStale])
            ->sum('vld.qty_available');

        $out = [
            'sold' => (int) round($tot['sold']),
            'sold_amt' => round($tot['sold_amt'], 2),
            'sold_prev' => (int) round($tot['sold_prev']),
            'sold_prev_amt' => round($tot['sold_prev_amt'], 2),
            'added' => (int) round((float) $added),
            'on_hand' => (int) round($tot['on_hand']),
            'on_hand_value' => round($tot['on_hand_value'], 2),
            'weekly' => round($weekly, 1),
            'weeks_left' => $weekly > 0 ? round($tot['on_hand'] / $weekly, 1) : null,
            'stale' => (int) round((float) $stale),
            'sold_out' => $soldOut->map(function ($r) { return ['name' => $r->name, 'sold' => (int) round((float) $r->q)]; })->all(),
            'genres' => [],
            'needs' => [],
        ];

        // Genres inside the section, best sellers first.
        $multiFormat = count(array_unique(array_column($g, 'format'))) > 1;
        $low = [];
        $heavy = [];
        foreach ($g as $x) {
            $wk = $x['sold90'] / 13;
            $label = $multiFormat ? $x['format'] . ' > ' . $x['label'] : $x['label'];
            $weeks = $wk > 0 ? $x['on_hand'] / $wk : null;
            $out['genres'][] = ['label' => $label, 'sold' => (int) round($x['sold28']), 'on_hand' => (int) round($x['on_hand']),
                'weeks_left' => $weeks === null ? null : round($weeks, 1)];
            if ($wk >= 0.5 && $weeks !== null && $weeks < self::TARGET_WEEKS) {
                $low[] = ['label' => $label, 'need' => (int) ceil($wk * self::TARGET_WEEKS - $x['on_hand']), 'on_hand' => (int) round($x['on_hand'])];
            }
            if ($x['on_hand'] >= 40 && ($weeks === null || $weeks > 52)) {
                $heavy[] = ['label' => $label, 'on_hand' => (int) round($x['on_hand']), 'sold' => (int) round($x['sold90'])];
            }
        }
        usort($out['genres'], function ($a, $b) { return [$b['sold'], $b['on_hand']] <=> [$a['sold'], $a['on_hand']]; });
        $out['genres'] = array_slice($out['genres'], 0, 12);
        usort($low, function ($a, $b) { return $b['need'] <=> $a['need']; });
        usort($heavy, function ($a, $b) { return $b['on_hand'] <=> $a['on_hand']; });

        // Plain-language "what it needs", most urgent first.
        $n = &$out['needs'];
        if ($out['weeks_left'] !== null && $out['weeks_left'] < self::TARGET_WEEKS && $weekly >= 1) {
            $n[] = 'Running low: about ' . number_format($out['weeks_left'], 1) . ' weeks of stock left at the pace it sells. Price and put out about '
                . number_format((int) ceil($weekly * self::TARGET_WEEKS - $tot['on_hand'])) . ' more.';
        }
        foreach (array_slice($low, 0, 3) as $l) {
            if ($l['need'] >= 2) {
                $n[] = $l['label'] . ' is short: ' . $l['on_hand'] . ' on hand, needs about ' . $l['need'] . ' more.';
            }
        }
        if ($out['sold_out']) {
            $n[] = 'Sold out here, find more copies: ' . implode(', ', array_map(function ($s) { return $s['name']; }, array_slice($out['sold_out'], 0, 4))) . '.';
        }
        if ($out['sold_prev'] >= 5 && $out['sold'] < $out['sold_prev'] * 0.8) {
            $n[] = 'Sales are down vs the 4 weeks before (' . $out['sold'] . ' vs ' . $out['sold_prev'] . '). Face out the best stuff, check it is easy to find.';
        }
        if ($out['added'] >= 15 && $out['sold'] * 2 < $out['added'] && ($out['weeks_left'] === null || $out['weeks_left'] > 26)) {
            $n[] = 'Adding faster than it sells (' . $out['added'] . ' added, ' . $out['sold'] . ' sold in 4 weeks). Slow down on this one and price what sells.';
        }
        if ($out['on_hand'] > 0 && $out['stale'] >= 20 && $out['stale'] >= $out['on_hand'] * 0.25) {
            $n[] = number_format($out['stale']) . ' items here have not sold in 6+ months. Clean up: mark down, move to the bargain bin, or send to the other store.';
        }
        foreach (array_slice($heavy, 0, 2) as $h) {
            $n[] = $h['label'] . ' has a lot sitting (' . number_format($h['on_hand']) . ' on hand, ' . number_format($h['sold']) . ' sold in 90 days).';
        }
        if (!$n) {
            $n[] = $out['sold'] > 0 ? 'Looks healthy. Keep it full, neat and faced out.' : 'No sales here in the last 4 weeks.';
        }
        unset($n);
        return $out;
    }

    /**
     * Store-wide items added to the ERP (purchase / opening stock lines at
     * the store, same as the dashboard's "Items listed by the whole team").
     * Last 7 days, the 7 days before, and the last 8 weeks (Mon-Sun).
     */
    public static function storeAdded($businessId, $store)
    {
        $loc = self::locationId($businessId, $store);
        if (!$loc) {
            return null;
        }
        return Cache::remember('store_sections:added:' . $businessId . ':' . $loc . ':' . date('YmdH'), self::CACHE_SECONDS, function () use ($businessId, $loc) {
            $at = 'COALESCE(pl.created_at, t.created_at)';
            $today = Carbon::today();
            $wkStart = $today->copy()->startOfWeek(Carbon::MONDAY)->subWeeks(7);
            $base = function () use ($businessId, $loc) {
                return DB::table('purchase_lines as pl')
                    ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
                    ->where('t.business_id', $businessId)->whereIn('t.type', ['purchase', 'opening_stock'])
                    ->where('t.location_id', $loc);
            };
            $rows = $base()->whereRaw("$at >= ?", [$wkStart->toDateTimeString()])
                ->groupBy(DB::raw("DATE_SUB(DATE($at), INTERVAL WEEKDAY($at) DAY)"))
                ->select(DB::raw("DATE_SUB(DATE($at), INTERVAL WEEKDAY($at) DAY) as wk"), DB::raw('SUM(pl.quantity) as q'))
                ->pluck('q', 'wk')->all();
            $weeks = [];
            for ($w = $wkStart->copy(); $w->lte($today); $w->addWeek()) {
                $weeks[] = ['week' => $w->format('M j'), 'items' => (int) round((float) ($rows[$w->format('Y-m-d')] ?? 0)),
                    'current' => $w->eq($today->copy()->startOfWeek(Carbon::MONDAY))];
            }
            $count = function ($from, $to) use ($base, $at) {
                return (int) round((float) $base()->whereRaw("$at >= ? AND $at < ?", [$from, $to])->sum('pl.quantity'));
            };
            $tomorrow = $today->copy()->addDay();
            return [
                'last7' => $count($today->copy()->subDays(6)->toDateTimeString(), $tomorrow->toDateTimeString()),
                'prev7' => $count($today->copy()->subDays(13)->toDateTimeString(), $today->copy()->subDays(6)->toDateTimeString()),
                'weeks' => $weeks,
            ];
        });
    }

    /**
     * The store's week for check-ins (Sarah 2026-12-14): sales last 7 days vs
     * the 7 days before, units + $ by format, and for each section (and each
     * format) how many items were barcoded (added) this week and how many of
     * those already sold. Sales = final sells at the store, net of returns,
     * line price inc tax. "Barcoded this week" = purchase / opening stock
     * lines at the store in the last 7 days, same as "Items added".
     */
    public static function storeWeek($businessId, $store)
    {
        $loc = self::locationId($businessId, $store);
        if (!$loc) {
            return null;
        }
        return Cache::remember('store_sections:week3:' . $businessId . ':' . $loc . ':' . date('YmdH'), self::CACHE_SECONDS, function () use ($businessId, $loc, $store) {
            $today = Carbon::today();
            $d7 = $today->copy()->subDays(6)->toDateTimeString();
            $d14 = $today->copy()->subDays(13)->toDateTimeString();
            $end = $today->copy()->addDay()->toDateTimeString();
            $net = 'tsl.quantity - COALESCE(tsl.quantity_returned, 0)';
            $amt = "($net) * COALESCE(tsl.unit_price_inc_tax, 0)";
            $q7 = DB::getPdo()->quote($d7);
            $at = 'COALESCE(pl.created_at, t.created_at)';

            $sales = function () use ($businessId, $loc, $d14, $end) {
                return DB::table('transaction_sell_lines as tsl')
                    ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
                    ->join('products as p', 'p.id', '=', 'tsl.product_id')
                    ->where('t.business_id', $businessId)->where('t.type', 'sell')->where('t.status', 'final')
                    ->where('t.location_id', $loc)->where('t.transaction_date', '>=', $d14)->where('t.transaction_date', '<', $end);
            };
            $cols = [
                DB::raw("SUM(CASE WHEN t.transaction_date >= $q7 THEN $net ELSE 0 END) as u7"),
                DB::raw("SUM(CASE WHEN t.transaction_date >= $q7 THEN $amt ELSE 0 END) as a7"),
                DB::raw("SUM(CASE WHEN t.transaction_date < $q7 THEN $net ELSE 0 END) as up"),
                DB::raw("SUM(CASE WHEN t.transaction_date < $q7 THEN $amt ELSE 0 END) as ap"),
                DB::raw("COUNT(DISTINCT CASE WHEN t.transaction_date >= $q7 THEN t.id END) as n7"),
                DB::raw("COUNT(DISTINCT CASE WHEN t.transaction_date < $q7 THEN t.id END) as np"),
            ];
            // Sold this week, and the product was barcoded at this store this week.
            $freshSql = 'EXISTS (SELECT 1 FROM purchase_lines fpl JOIN transactions ft ON ft.id = fpl.transaction_id'
                . " WHERE fpl.product_id = p.id AND ft.location_id = ? AND ft.type IN ('purchase','opening_stock')"
                . ' AND COALESCE(fpl.created_at, ft.created_at) >= ?)';
            $fresh = function ($q) use ($freshSql, $loc, $d7, $net) {
                return $q->where('t.transaction_date', '>=', $d7)->whereRaw($freshSql, [$loc, $d7]);
            };
            $added = function () use ($businessId, $loc, $d7, $at) {
                return DB::table('purchase_lines as pl')
                    ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
                    ->join('products as p', 'p.id', '=', 'pl.product_id')
                    ->where('t.business_id', $businessId)->whereIn('t.type', ['purchase', 'opening_stock'])
                    ->where('t.location_id', $loc)->whereRaw("$at >= ?", [$d7]);
            };

            $tot = $sales()->select($cols)->first();
            $names = DB::table('categories')->where('business_id', $businessId)->pluck('name', 'id')->all();

            // By format (top-level category), each with its genres (sub
            // categories). Conversion (Sarah 2026-12-14): of the items
            // barcoded this week, the share that already sold.
            $blank = ['sold' => 0, 'amt' => 0.0, 'sold_prev' => 0, 'amt_prev' => 0.0, 'added' => 0, 'added_sold' => 0];
            $cells = [];
            $cell = function ($r) use (&$cells, $blank) {
                $k = (int) $r->category_id . '|' . (int) $r->sub_category_id;
                if (!isset($cells[$k])) {
                    $cells[$k] = $blank + ['cat' => (int) $r->category_id, 'sub' => (int) $r->sub_category_id];
                }
                return $k;
            };
            foreach ($sales()->groupBy('p.category_id', 'p.sub_category_id')->select(array_merge(['p.category_id', 'p.sub_category_id'], $cols))->get() as $r) {
                $k = $cell($r);
                $cells[$k]['sold'] = (int) round($r->u7);
                $cells[$k]['amt'] = round((float) $r->a7, 2);
                $cells[$k]['sold_prev'] = (int) round($r->up);
                $cells[$k]['amt_prev'] = round((float) $r->ap, 2);
            }
            foreach ($added()->groupBy('p.category_id', 'p.sub_category_id')->select('p.category_id', 'p.sub_category_id', DB::raw('SUM(pl.quantity) as q'))->get() as $r) {
                $cells[$cell($r)]['added'] = (int) round((float) $r->q);
            }
            foreach ($fresh($sales())->groupBy('p.category_id', 'p.sub_category_id')->select('p.category_id', 'p.sub_category_id', DB::raw("SUM($net) as q"))->get() as $r) {
                $cells[$cell($r)]['added_sold'] = (int) round((float) $r->q);
            }
            $conv = function (array $x) {
                return $x['added'] > 0 ? (int) round(min($x['added_sold'], $x['added']) / $x['added'] * 100) : null;
            };
            $sortRows = function (array &$rows) {
                usort($rows, function ($a, $b) { return [$b['amt'], $b['added']] <=> [$a['amt'], $a['added']]; });
            };
            $fmt = [];
            foreach ($cells as $c) {
                if (!$c['sold'] && !$c['sold_prev'] && !$c['added']) {
                    continue;
                }
                $k = $c['cat'];
                if (!isset($fmt[$k])) {
                    $fmt[$k] = ['label' => $k ? ($names[$k] ?? 'Uncategorized') : 'Uncategorized'] + $blank + ['subs' => []];
                }
                foreach (array_keys($blank) as $f) {
                    $fmt[$k][$f] += $c[$f];
                }
                $fmt[$k]['subs'][] = ['label' => $c['sub'] ? ($names[$c['sub']] ?? 'No genre') : 'No genre'] + array_intersect_key($c, $blank)
                    + ['conv' => $conv($c)];
            }
            $formats = [];
            foreach ($fmt as $f) {
                $f['conv'] = $conv($f);
                $sortRows($f['subs']);
                $formats[] = $f;
            }
            usort($formats, function ($a, $b) { return [$b['amt'], $b['added']] <=> [$a['amt'], $a['added']]; });

            // By section.
            $sections = [];
            foreach (self::forStore($businessId, $store) as $sec) {
                $rules = (array) ($sec['rules'] ?? []);
                if (!$rules) {
                    continue;
                }
                $s = self::scope($sales(), $rules, $loc)->select($cols)->first();
                $sections[] = [
                    'name' => $sec['name'],
                    'sold' => (int) round((float) ($s->u7 ?? 0)),
                    'amt' => round((float) ($s->a7 ?? 0), 2),
                    'sold_prev' => (int) round((float) ($s->up ?? 0)),
                    'added' => (int) round((float) self::scope($added(), $rules, $loc)->sum('pl.quantity')),
                    'added_sold' => (int) round((float) $fresh(self::scope($sales(), $rules, $loc))->sum(DB::raw($net))),
                ];
                $sections[count($sections) - 1]['conv'] = $conv($sections[count($sections) - 1]);
            }
            usort($sections, function ($a, $b) { return [$b['amt'], $b['added']] <=> [$a['amt'], $a['added']]; });

            // What is selling (Sarah 2026-12-14): top titles this week at this
            // store, with how many are left here.
            $top = $sales()->where('t.transaction_date', '>=', $d7)
                ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
                ->groupBy('p.id', 'p.name', 'p.artist', 'c.name')
                ->havingRaw("SUM($net) > 0")
                ->orderByRaw("SUM($net) desc")->orderByRaw("SUM($amt) desc")
                ->limit(25)
                ->select('p.id', 'p.name', 'p.artist', 'c.name as format', DB::raw("SUM($net) as q"), DB::raw("SUM($amt) as a"),
                    DB::raw('(SELECT COALESCE(SUM(x.qty_available), 0) FROM variation_location_details x WHERE x.product_id = p.id AND x.location_id = ' . (int) $loc . ') as left_here'))
                ->get();
            $topSellers = [];
            foreach ($top as $r) {
                $name = trim((string) $r->name);
                $artist = trim((string) $r->artist);
                if ($artist !== '' && stripos($name, $artist) === false) {
                    $name = $artist . ' - ' . $name;
                }
                $topSellers[] = ['name' => $name, 'format' => (string) $r->format, 'sold' => (int) round((float) $r->q),
                    'amt' => round((float) $r->a, 2), 'left' => (int) round((float) $r->left_here)];
            }

            return [
                'from' => $today->copy()->subDays(6)->format('D m/d'),
                'to' => $today->format('D m/d'),
                'amt' => round((float) ($tot->a7 ?? 0), 2),
                'amt_prev' => round((float) ($tot->ap ?? 0), 2),
                'units' => (int) round((float) ($tot->u7 ?? 0)),
                'units_prev' => (int) round((float) ($tot->up ?? 0)),
                'sales' => (int) ($tot->n7 ?? 0),
                'sales_prev' => (int) ($tot->np ?? 0),
                'added' => (int) round((float) $added()->sum('pl.quantity')),
                'added_sold' => (int) round((float) $fresh($sales())->sum(DB::raw($net))),
                'formats' => $formats,
                'top' => $topSellers,
                'sections' => $sections,
            ];
        });
    }

    /**
     * One section's week (Sarah 2026-12-14, for each employee's home): sales
     * last 7 days vs the 7 before, barcoded this week and how many of those
     * sold (conversion), by genre, and its top sellers with how many are left
     * at the store. Same rules as storeWeek. Cached 10 min.
     */
    public static function sectionWeek($businessId, array $section)
    {
        $rules = (array) ($section['rules'] ?? []);
        $loc = self::locationId($businessId, $section['store'] ?? 'pico');
        if (!$rules || !$loc) {
            return null;
        }
        $key = 'store_sections:secweek:' . $businessId . ':' . $loc . ':' . md5(json_encode($rules)) . ':' . date('YmdH');
        return Cache::remember($key, self::CACHE_SECONDS, function () use ($businessId, $loc, $rules) {
            $today = Carbon::today();
            $d7 = $today->copy()->subDays(6)->toDateTimeString();
            $d14 = $today->copy()->subDays(13)->toDateTimeString();
            $end = $today->copy()->addDay()->toDateTimeString();
            $net = 'tsl.quantity - COALESCE(tsl.quantity_returned, 0)';
            $amt = "($net) * COALESCE(tsl.unit_price_inc_tax, 0)";
            $q7 = DB::getPdo()->quote($d7);
            $at = 'COALESCE(pl.created_at, t.created_at)';
            $sales = function () use ($businessId, $loc, $d14, $end, $rules) {
                return self::scope(DB::table('transaction_sell_lines as tsl')
                    ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
                    ->join('products as p', 'p.id', '=', 'tsl.product_id')
                    ->where('t.business_id', $businessId)->where('t.type', 'sell')->where('t.status', 'final')
                    ->where('t.location_id', $loc)->where('t.transaction_date', '>=', $d14)->where('t.transaction_date', '<', $end), $rules, $loc);
            };
            $added = function () use ($businessId, $loc, $d7, $at, $rules) {
                return self::scope(DB::table('purchase_lines as pl')
                    ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
                    ->join('products as p', 'p.id', '=', 'pl.product_id')
                    ->where('t.business_id', $businessId)->whereIn('t.type', ['purchase', 'opening_stock'])
                    ->where('t.location_id', $loc)->whereRaw("$at >= ?", [$d7]), $rules, $loc);
            };
            $freshSql = 'EXISTS (SELECT 1 FROM purchase_lines fpl JOIN transactions ft ON ft.id = fpl.transaction_id'
                . " WHERE fpl.product_id = p.id AND ft.location_id = ? AND ft.type IN ('purchase','opening_stock')"
                . ' AND COALESCE(fpl.created_at, ft.created_at) >= ?)';
            $cols = [
                DB::raw("SUM(CASE WHEN t.transaction_date >= $q7 THEN $net ELSE 0 END) as u7"),
                DB::raw("SUM(CASE WHEN t.transaction_date >= $q7 THEN $amt ELSE 0 END) as a7"),
                DB::raw("SUM(CASE WHEN t.transaction_date < $q7 THEN $net ELSE 0 END) as up"),
                DB::raw("SUM(CASE WHEN t.transaction_date < $q7 THEN $amt ELSE 0 END) as ap"),
            ];
            $names = DB::table('categories')->where('business_id', $businessId)->pluck('name', 'id')->all();
            $blank = ['sold' => 0, 'amt' => 0.0, 'sold_prev' => 0, 'amt_prev' => 0.0, 'added' => 0, 'added_sold' => 0];
            $g = [];
            $key = function ($r) use (&$g, $blank, $names) {
                $k = (int) $r->category_id . '|' . (int) $r->sub_category_id;
                if (!isset($g[$k])) {
                    $g[$k] = ['label' => $r->sub_category_id ? ($names[(int) $r->sub_category_id] ?? 'No genre') : 'No genre',
                        'format' => $names[(int) $r->category_id] ?? 'Uncategorized'] + $blank;
                }
                return $k;
            };
            foreach ($sales()->groupBy('p.category_id', 'p.sub_category_id')->select(array_merge(['p.category_id', 'p.sub_category_id'], $cols))->get() as $r) {
                $k = $key($r);
                $g[$k]['sold'] = (int) round($r->u7);
                $g[$k]['amt'] = round((float) $r->a7, 2);
                $g[$k]['sold_prev'] = (int) round($r->up);
                $g[$k]['amt_prev'] = round((float) $r->ap, 2);
            }
            foreach ($added()->groupBy('p.category_id', 'p.sub_category_id')->select('p.category_id', 'p.sub_category_id', DB::raw('SUM(pl.quantity) as q'))->get() as $r) {
                $g[$key($r)]['added'] = (int) round((float) $r->q);
            }
            foreach ($sales()->where('t.transaction_date', '>=', $d7)->whereRaw($freshSql, [$loc, $d7])
                ->groupBy('p.category_id', 'p.sub_category_id')->select('p.category_id', 'p.sub_category_id', DB::raw("SUM($net) as q"))->get() as $r) {
                $g[$key($r)]['added_sold'] = (int) round((float) $r->q);
            }
            $conv = function (array $x) {
                return $x['added'] > 0 ? (int) round(min($x['added_sold'], $x['added']) / $x['added'] * 100) : null;
            };
            $tot = $blank;
            $multiFormat = count(array_unique(array_column($g, 'format'))) > 1;
            $genres = [];
            foreach ($g as $x) {
                foreach (array_keys($blank) as $f) {
                    $tot[$f] += $x[$f];
                }
                if ($x['sold'] || $x['sold_prev'] || $x['added']) {
                    $x['label'] = $multiFormat ? $x['format'] . ' > ' . $x['label'] : $x['label'];
                    $x['conv'] = $conv($x);
                    $genres[] = $x;
                }
            }
            usort($genres, function ($a, $b) { return [$b['amt'], $b['added']] <=> [$a['amt'], $a['added']]; });

            $top = [];
            foreach ($sales()->where('t.transaction_date', '>=', $d7)
                ->groupBy('p.id', 'p.name', 'p.artist')->havingRaw("SUM($net) > 0")
                ->orderByRaw("SUM($net) desc")->orderByRaw("SUM($amt) desc")->limit(8)
                ->select('p.name', 'p.artist', DB::raw("SUM($net) as q"), DB::raw("SUM($amt) as a"),
                    DB::raw('(SELECT COALESCE(SUM(x.qty_available), 0) FROM variation_location_details x WHERE x.product_id = p.id AND x.location_id = ' . (int) $loc . ') as left_here'))
                ->get() as $r) {
                $name = trim((string) $r->name);
                $artist = trim((string) $r->artist);
                if ($artist !== '' && stripos($name, $artist) === false) {
                    $name = $artist . ' - ' . $name;
                }
                $top[] = ['name' => $name, 'sold' => (int) round((float) $r->q), 'amt' => round((float) $r->a, 2), 'left' => (int) round((float) $r->left_here)];
            }
            return $tot + ['conv' => $conv($tot), 'genres' => array_slice($genres, 0, 12), 'top' => $top];
        });
    }

    /** Items added at the store in the 7 days ending on $date (inclusive). */
    public static function addedWeekEnding($businessId, $store, $date)
    {
        $loc = self::locationId($businessId, $store);
        if (!$loc || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date)) {
            return null;
        }
        $end = Carbon::createFromFormat('Y-m-d', $date)->startOfDay()->addDay();
        $start = $end->copy()->subDays(7);
        $at = 'COALESCE(pl.created_at, t.created_at)';
        return (int) round((float) DB::table('purchase_lines as pl')
            ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
            ->where('t.business_id', $businessId)->whereIn('t.type', ['purchase', 'opening_stock'])
            ->where('t.location_id', $loc)
            ->whereRaw("$at >= ? AND $at < ?", [$start->toDateTimeString(), $end->toDateTimeString()])
            ->sum('pl.quantity'));
    }
}
