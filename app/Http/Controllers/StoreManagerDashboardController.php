<?php

namespace App\Http\Controllers;

use App\Utils\StoreSections;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Manager Dashboard (Jon 2026-11-15): one read-only page for the two store
 * managers. Zakary sees Pico, Luis sees Hollywood, never the other store.
 * Admins and owners can open it too and switch stores.
 *
 * "Priced" = items put into stock at this store (purchase / opening-stock
 * lines, the same definition as the Employee Listing Report), credited to
 * whoever entered them and timed by when the line was saved.
 *
 * Every section is built on its own and failure-isolated: a section that
 * throws shows "couldn't load" instead of taking the page down.
 */
class StoreManagerDashboardController extends Controller
{
    const STORES = ['pico' => 'Pico', 'hollywood' => 'Hollywood'];
    const DAY_CHOICES = [7, 14, 30, 90];
    /** Window pills: key => label. Numbers are "last N days" ending today. */
    const RANGE_CHOICES = [
        'today' => 'Today', 'yesterday' => 'Yesterday', 'week' => 'This week', '7' => 'Last 7 days',
        '14' => 'Last 2 weeks', '21' => 'Last 3 weeks', '30' => 'Last 30 days', '60' => 'Last 2 months',
        '90' => 'Last 3 months', '180' => 'Last 6 months', '365' => 'Last year',
    ];
    const PF_TARGET_WEEKS = 8;    // "price these first": keep this many weeks of a fast seller on the shelf
    const GRID_MIN_ITEMS = 25;    // a person needs this many items in a format for a sell-through grid cell
    const MAX_RANGE_DAYS = 400;
    const LATE_MIN = 10;          // opened the ERP more than this many minutes after shift start
    const LOW_WEEKS = 8;          // under this many weeks of stock = low
    const LOW_MIN_SOLD = 13;      // needs ~1 sale a week over 90 days to be flagged
    const CACHE_SECONDS = 600;
    const DISCOGS_SHIPPER = 'nick'; // first name credited with Discogs orders shipped outside the ERP

    /** Admins and the owners (they may switch stores). */
    public static function isOwnerOrAdmin()
    {
        $u = auth()->user();
        if (!$u) {
            return false;
        }
        return $u->hasRole('Admin#' . $u->business_id)
            || in_array(strtolower(trim((string) $u->email)), TeamProgressController::OWNER_EMAILS, true);
    }

    /** Store key the logged-in manager is locked to, or null if they aren't a store manager. */
    public static function managerStore()
    {
        $key = ManagerChecklistController::currentManagerKey();
        if (!$key) {
            return null;
        }
        $store = strtolower(ManagerChecklistController::MANAGER_KEYS[$key]['store'] ?? '');
        return isset(self::STORES[$store]) ? $store : null;
    }

    public static function canView()
    {
        return self::managerStore() !== null || self::isOwnerOrAdmin();
    }

    public function index(Request $request)
    {
        if (!self::canView()) {
            abort(403, 'The Manager Dashboard is for store managers only.');
        }
        $business_id = (int) $request->session()->get('user.business_id');

        // A store manager only ever gets their own store, whatever the URL says.
        $locked = self::managerStore();
        $store = $locked ?: (string) $request->query('store', 'pico');
        if (!isset(self::STORES[$store])) {
            $store = 'pico';
        }
        $canSwitch = $locked === null;

        // Window: a preset (?range=today|yesterday|7|14|21|30|90) or a custom
        // ?from=YYYY-MM-DD&to=YYYY-MM-DD. Old ?days=N links still work.
        $today = Carbon::today();
        $range = (string) $request->query('range', '');
        if ($range === '' && $request->query('days')) {
            $range = (string) (int) $request->query('days');
        }
        $parse = function ($v) {
            $v = (string) $v;
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                return null;
            }
            try {
                return Carbon::createFromFormat('Y-m-d', $v)->startOfDay();
            } catch (\Throwable $e) {
                return null;
            }
        };
        $cFrom = $parse($request->query('from'));
        $cTo = $parse($request->query('to'));
        if (($range === 'custom' || $range === '') && ($cFrom || $cTo)) {
            $range = 'custom';
            $to = $cTo ?: $today->copy();
            $from = $cFrom ?: $to->copy();
            if ($to->gt($today)) {
                $to = $today->copy();
            }
            if ($from->gt($to)) {
                list($from, $to) = [$to->copy(), $from->copy()];
            }
            if ($from->diffInDays($to) >= self::MAX_RANGE_DAYS) {
                $from = $to->copy()->subDays(self::MAX_RANGE_DAYS - 1);
            }
        } else {
            if (!isset(self::RANGE_CHOICES[$range])) {
                $range = '14';
            }
            if ($range === 'today') {
                $from = $today->copy();
                $to = $today->copy();
            } elseif ($range === 'yesterday') {
                $from = $today->copy()->subDay();
                $to = $from->copy();
            } elseif ($range === 'week') {
                $from = $today->copy()->startOfWeek(Carbon::MONDAY);
                $to = $today->copy();
            } else {
                $to = $today->copy();
                $from = $today->copy()->subDays((int) $range - 1);
            }
        }
        $days = $from->diffInDays($to) + 1;
        $fromStr = $from->format('Y-m-d') . ' 00:00:00';
        // Exclusive end: midnight after the last day.
        $toStr = $to->copy()->addDay()->format('Y-m-d') . ' 00:00:00';
        if ($range === 'custom') {
            $rangeLabel = $from->eq($to) ? $from->format('M j, Y')
                : $from->format('M j') . ($from->year !== $to->year ? ', ' . $from->year : '') . ' to ' . $to->format('M j, Y');
        } else {
            $rangeLabel = strtolower(self::RANGE_CHOICES[$range]);
        }

        $location = null;
        foreach (DB::table('business_locations')->where('business_id', $business_id)->get() as $l) {
            if (stripos($l->name, $store) !== false) {
                $location = $l;
                break;
            }
        }
        if (!$location) {
            abort(404, 'Store location not found.');
        }
        $loc = (int) $location->id;

        $errors = [];
        $safe = function ($name, $fn, $default = null) use (&$errors) {
            try {
                return $fn();
            } catch (\Throwable $e) {
                \Log::warning('Manager dashboard section failed: ' . $name . ' - ' . $e->getMessage());
                $errors[$name] = true;
                return $default;
            }
        };

        $lookback = max(60, $from->diffInDays($today) + 1);
        $roster = $safe('roster', function () use ($business_id, $store, $loc, $lookback) {
            return $this->roster($business_id, $store, $loc, $lookback);
        }, []);
        $ids = array_keys($roster);

        $employeeId = (int) $request->query('employee', 0);
        if (!isset($roster[$employeeId])) {
            $employeeId = 0;
        }

        $ck = "mgr_dash:{$business_id}:{$loc}:";
        $ttl = self::CACHE_SECONDS;

        // 1. Priced all time, by person and format.
        $priced = $safe('priced', function () use ($ck, $ttl, $business_id, $loc, $roster) {
            return Cache::remember($ck . 'priced2:' . md5(implode(',', array_keys($roster))), $ttl, function () use ($business_id, $loc, $roster) {
                return $this->pricedAllTime($business_id, $loc, $roster);
            });
        }, ['people' => [], 'formats' => [], 'total' => 0]);

        // 1a. Median price per item, by person and category: all time + the window.
        $medians = $safe('medians', function () use ($ck, $ttl, $business_id, $loc, $roster) {
            return Cache::remember($ck . 'medians:' . md5(implode(',', array_keys($roster))), $ttl, function () use ($business_id, $loc, $roster) {
                return $this->medianPrices($business_id, $loc, $roster, null);
            });
        }, ['people' => [], 'team' => []]);

        // 1b. Sold % and days to sell, by genre.
        $genres = $safe('genres', function () use ($ck, $ttl, $business_id, $loc, $employeeId) {
            return Cache::remember($ck . 'genres:' . $employeeId, $ttl, function () use ($business_id, $loc, $employeeId) {
                return $this->genreConversion($business_id, $loc, $employeeId);
            });
        }, []);

        // 2. Customer signups all time.
        $signups = $safe('signups', function () use ($ck, $ttl, $business_id, $ids) {
            return Cache::remember($ck . 'signups:' . md5(implode(',', $ids)), $ttl, function () use ($business_id, $ids) {
                return $this->signupsAllTime($business_id, $ids);
            });
        }, []);

        // 2 + 3. Shifts: length, priced and signups in each.
        $shiftData = $safe('shifts', function () use ($business_id, $loc, $roster, $fromStr, $toStr) {
            return $this->shifts($business_id, $loc, $roster, $fromStr, $toStr);
        }, ['rows' => [], 'by_user' => []]);

        // 4. Tasks done / in progress.
        $tasks = $safe('tasks', function () use ($business_id, $store, $roster, $from, $to) {
            return $this->tasks($business_id, $store, $roster, $from, $to);
        }, ['by_user' => [], 'done' => 0, 'in_progress' => 0, 'not_started' => 0, 'in_progress_list' => []]);

        // 4b. The store manager's own tasks + projects (Sarah 2026-12-06):
        // what Jon assigned Zak / Luis, at the top of their dashboard.
        $mine = $safe('mine', function () use ($business_id, $store, $locked) {
            return $this->managerWork($business_id, $store, $locked !== null);
        }, null);

        // 5. Opened the ERP late.
        $late = $safe('late', function () use ($store, $roster, $from, $toStr) {
            return $this->lateOpens($store, $roster, $from, $toStr);
        }, ['by_user' => [], 'rows' => []]);

        // 6. "I did it" vs "I didn't do it" at register close.
        $checkins = $safe('checkins', function () use ($business_id, $loc, $ids, $fromStr, $toStr) {
            return $this->checkins($business_id, $loc, $ids, $fromStr, $toStr);
        }, ['by_user' => [], 'not_done' => []]);

        // 7. Website orders not shipped.
        $webAll = $safe('web', function () {
            $all = Cache::remember('mgr_dash:web_unshipped2', 300, function () {
                return app(WebsiteOrdersController::class)->unshippedByStore();
            });
            if ($all === null) {
                Cache::forget('mgr_dash:web_unshipped2');
            }
            return $all;
        });
        $web = $webAll[$store] ?? null;

        // 7b. Paid Discogs orders not shipped (whole business + packed at this store).
        $discogs = $safe('discogs', function () {
            $all = Cache::remember('mgr_dash:discogs_unshipped', 300, function () {
                return app(WebsiteOrdersController::class)->unshippedDiscogsByStore();
            });
            if ($all === null) {
                Cache::forget('mgr_dash:discogs_unshipped');
            }
            return $all;
        });

        // Previous period to compare against: the same days last week for "This
        // week", else the same number of days right before the window.
        if ($range === 'week') {
            $pFrom = $from->copy()->subWeek();
            $pTo = $to->copy()->subWeek();
        } else {
            $pTo = $from->copy()->subDay();
            $pFrom = $pTo->copy()->subDays($days - 1);
        }
        $pFromStr = $pFrom->format('Y-m-d') . ' 00:00:00';
        $pToStr = $pTo->copy()->addDay()->format('Y-m-d') . ' 00:00:00';
        $prevLabel = $pFrom->eq($pTo) ? $pFrom->format('D M j') : $pFrom->format('M j') . ' to ' . $pTo->format('M j');

        // 7c. Listed vs sold at this store in the window, by format + genre and by week.
        $flow = $safe('flow', function () use ($ck, $ttl, $business_id, $loc, $from, $to, $fromStr, $toStr) {
            return Cache::remember($ck . 'flow:' . $from->format('Ymd') . ':' . $to->format('Ymd'), $ttl, function () use ($business_id, $loc, $from, $to, $fromStr, $toStr) {
                return $this->listedVsSold($business_id, $loc, $from, $to, $fromStr, $toStr);
            });
        }, null);
        $flowPrev = $safe('flow_prev', function () use ($ck, $ttl, $business_id, $loc, $pFrom, $pTo, $pFromStr, $pToStr) {
            return Cache::remember($ck . 'flow:' . $pFrom->format('Ymd') . ':' . $pTo->format('Ymd'), $ttl, function () use ($business_id, $loc, $pFrom, $pTo, $pFromStr, $pToStr) {
                return $this->listedVsSold($business_id, $loc, $pFrom, $pTo, $pFromStr, $pToStr);
            });
        }, null);

        // 7d. Sold within 30 days of pricing, per pricer: everyone judged on the
        // same footing (items priced in the 90 days that ended 30 days ago, so
        // every item has had its full 30 days), vs the 90 days before that.
        $stEnd = $today->copy()->subDays(30);
        $stStart = $stEnd->copy()->subDays(90);
        $stPrevStart = $stStart->copy()->subDays(90);
        $sellThrough = $safe('sell_through', function () use ($ck, $ttl, $business_id, $loc, $stStart, $stEnd) {
            return Cache::remember($ck . 'st:' . $stStart->format('Ymd'), $ttl, function () use ($business_id, $loc, $stStart, $stEnd) {
                return $this->sellThrough($business_id, $loc, $stStart, $stEnd);
            });
        }, null);
        $sellThroughPrev = $safe('sell_through_prev', function () use ($ck, $ttl, $business_id, $loc, $stPrevStart, $stStart) {
            return Cache::remember($ck . 'st:' . $stPrevStart->format('Ymd'), $ttl, function () use ($business_id, $loc, $stPrevStart, $stStart) {
                return $this->sellThrough($business_id, $loc, $stPrevStart, $stStart);
            });
        }, null);

        // 7e. What to price first / hold off on, and buys waiting to be priced.
        $priceFirst = $safe('price_first', function () use ($ck, $ttl, $business_id, $loc) {
            return Cache::remember($ck . 'price_first2', $ttl, function () use ($business_id, $loc) {
                return $this->priceFirst($business_id, $loc);
            });
        }, null);

        // 8. Items priced at the store each day.
        $daily = $safe('daily', function () use ($business_id, $loc, $roster, $from, $to) {
            return $this->dailyPriced($business_id, $loc, $roster, $from, $to);
        }, []);

        // The "priced today" card is always today, whatever window is picked.
        $pricedToday = isset($daily[$today->format('Y-m-d')]) ? (int) $daily[$today->format('Y-m-d')]['total']
            : (int) ($safe('daily_today', function () use ($business_id, $loc, $roster, $today) {
                return $this->dailyPriced($business_id, $loc, $roster, $today, $today);
            }, [])[$today->format('Y-m-d')]['total'] ?? 0);

        // 9. Categories running low.
        $low = $safe('low', function () use ($ck, $ttl, $business_id, $loc) {
            return Cache::remember($ck . 'low', $ttl, function () use ($business_id, $loc) {
                return $this->lowStock($business_id, $loc);
            });
        }, []);

        // 9b. Value listed (sale price x qty) in the window, per person.
        $valueListed = $safe('value', function () use ($business_id, $loc, $roster, $fromStr, $toStr) {
            return $this->valueListed($business_id, $loc, $roster, $fromStr, $toStr);
        }, []);

        $valueListedPrev = $safe('value_prev', function () use ($business_id, $loc, $roster, $pFromStr, $pToStr) {
            return $this->valueListed($business_id, $loc, $roster, $pFromStr, $pToStr);
        }, []);

        $mediansWindow = $safe('medians_window', function () use ($business_id, $loc, $roster, $fromStr, $toStr) {
            return $this->medianPrices($business_id, $loc, $roster, $fromStr, $toStr);
        }, ['people' => [], 'team' => []]);

        // 9c. What the items they priced in the window have sold for so far.
        $revenue = $safe('revenue', function () use ($business_id, $loc, $roster, $fromStr, $toStr) {
            return $this->revenueFromPriced($business_id, $loc, $roster, $fromStr, $toStr);
        }, null);

        // 9d. Store sections and who is assigned (Sarah 2026-12-07).
        $sectionOptions = $safe('section_options', function () use ($business_id) {
            return StoreSections::categoryOptions($business_id);
        }, []);
        $sections = $safe('sections', function () use ($business_id, $store) {
            $out = [];
            foreach (StoreSections::forStore($business_id, $store) as $sec) {
                try {
                    $sec['stats'] = StoreSections::stats($business_id, $sec);
                } catch (\Throwable $e) {
                    \Log::warning('Store section stats failed: ' . $e->getMessage());
                    $sec['stats'] = null;
                }
                $out[] = $sec;
            }
            return $out;
        }, []);

        // Everyone who can be put on a section: this store's roster plus
        // anyone already assigned (they may not have clocked in lately).
        $sectionPeople = $roster;
        $assigned = [];
        foreach ($sections as $sec) {
            $assigned = array_merge($assigned, array_map('intval', (array) ($sec['employee_ids'] ?? [])));
        }
        $missing = array_diff(array_unique($assigned), array_keys($sectionPeople));
        if ($missing) {
            foreach (DB::table('users')->where('business_id', $business_id)->whereIn('id', $missing)->get(['id', 'first_name', 'last_name']) as $u) {
                $sectionPeople[(int) $u->id] = trim($u->first_name . ' ' . $u->last_name);
            }
        }
        asort($sectionPeople);

        // 10. Items whose stock a shelf count changed, per person.
        $shelf = $safe('shelf', function () use ($business_id, $location, $roster, $fromStr, $toStr) {
            return $this->shelfCountChanges($business_id, $location, $roster, $fromStr, $toStr);
        }, []);

        // 11. Website + Discogs items shipped, per person.
        $shipped = $safe('shipped', function () use ($roster, $from, $to) {
            $sk = 'mgr_dash:shipped_by:' . $from->format('Y-m-d') . ':' . $to->format('Y-m-d');
            $all = Cache::remember($sk, 300, function () use ($from, $to) {
                return app(WebsiteOrdersController::class)->shippedByEmployee($from->format('Y-m-d'), $to->format('Y-m-d'));
            });
            if ($all === null) {
                Cache::forget($sk);
                return null;
            }
            $byName = [];
            foreach ($all['people'] as $name => $row) {
                $byName[mb_strtolower(trim((string) $name))] = $row;
            }
            $out = [];
            foreach ($roster as $uid => $name) {
                $row = $byName[mb_strtolower(trim($name))] ?? null;
                if ($row) {
                    $out[$uid] = ['web' => (int) ($row['web_items'] ?? 0), 'discogs' => (int) ($row['discogs_items'] ?? 0)];
                }
            }
            // Discogs orders marked shipped on Discogs.com carry no name: they're Nick's (Jon 11/16).
            $unnamed = (int) ($all['unnamed']['discogs_items'] ?? 0);
            if ($unnamed > 0) {
                foreach ($roster as $uid => $name) {
                    if (mb_strtolower(strtok(trim($name), ' ')) === self::DISCOGS_SHIPPER) {
                        $out[$uid] = ($out[$uid] ?? ['web' => 0, 'discogs' => 0]);
                        $out[$uid]['discogs'] += $unnamed;
                        break;
                    }
                }
            }
            return $out;
        });

        // One row per employee for the top table.
        $people = [];
        foreach ($roster as $uid => $name) {
            $sh = $shiftData['by_user'][$uid] ?? null;
            $people[$uid] = [
                'name' => $name,
                'priced_all' => (int) ($priced['people'][$uid]['total'] ?? 0),
                'signups_all' => (int) ($signups[$uid] ?? 0),
                'shifts' => $sh ? $sh['shifts'] : 0,
                'hours' => $sh ? $sh['hours'] : 0,
                'priced' => (int) ($valueListed[$uid]['qty'] ?? 0),
                'priced_prev' => (int) ($valueListedPrev[$uid]['qty'] ?? 0),
                'value_prev' => (float) ($valueListedPrev[$uid]['value'] ?? 0),
                'signups' => $sh ? $sh['signups'] : 0,
                'tasks_done' => (int) ($tasks['by_user'][$uid]['done'] ?? 0),
                'tasks_in_progress' => (int) ($tasks['by_user'][$uid]['in_progress'] ?? 0),
                'late' => (int) ($late['by_user'][$uid]['late'] ?? 0),
                'scheduled' => (int) ($late['by_user'][$uid]['scheduled'] ?? 0),
                'said_done' => (int) ($checkins['by_user'][$uid]['done'] ?? 0),
                'said_not_done' => (int) ($checkins['by_user'][$uid]['not_done'] ?? 0),
                'value_all' => (float) ($priced['people'][$uid]['value'] ?? 0),
                'value' => (float) ($valueListed[$uid]['value'] ?? 0),
                'revenue' => $revenue === null ? null : (float) ($revenue[$uid]['revenue'] ?? 0),
                'sold' => $revenue === null ? null : (int) ($revenue[$uid]['sold'] ?? 0),
                'shelf_changed' => (int) ($shelf[$uid] ?? 0),
                'shipped_web' => $shipped === null ? null : (int) ($shipped[$uid]['web'] ?? 0),
                'shipped_discogs' => $shipped === null ? null : (int) ($shipped[$uid]['discogs'] ?? 0),
            ];
        }
        uasort($people, function ($a, $b) {
            return [$b['shifts'] > 0, $b['priced'], $a['name']] <=> [$a['shifts'] > 0, $a['priced'], $b['name']];
        });

        // Store's week card, same as Manager Check-ins (Sarah 2026-12-14).
        $storeWeek = null;
        try {
            $storeWeek = \App\Utils\StoreSections::storeWeek($business_id, $store);
        } catch (\Throwable $e) {
            \Log::warning('Dashboard store week failed: ' . $e->getMessage());
        }
        $orderMisses = ManagerCheckinController::orderMisses($store);

        return view('manager_dashboard.index', [
            'storeWeek' => $storeWeek,
            'orderMisses' => $orderMisses,
            'store' => $store,
            'storeLabel' => self::STORES[$store],
            'stores' => self::STORES,
            'canSwitch' => $canSwitch,
            'days' => $days,
            'range' => $range,
            'rangeChoices' => self::RANGE_CHOICES,
            'rangeLabel' => $rangeLabel,
            'from' => $from,
            'to' => $to,
            'today' => $today,
            'roster' => $roster,
            'employeeId' => $employeeId,
            'people' => $people,
            'priced' => $priced,
            'medians' => $medians,
            'mediansWindow' => $mediansWindow,
            'genres' => $genres,
            'shiftRows' => $shiftData['rows'],
            'tasks' => $tasks,
            'mine' => $mine,
            'late' => $late,
            'checkins' => $checkins,
            'web' => $web,
            'webAll' => $webAll,
            'discogs' => $discogs,
            'flow' => $flow,
            'flowPrev' => $flowPrev,
            'priceFirst' => $priceFirst,
            'location_id' => $loc,
            'pfWeeks' => self::PF_TARGET_WEEKS,
            'prevLabel' => $prevLabel,
            'sellThrough' => $sellThrough,
            'sellThroughPrev' => $sellThroughPrev,
            'stStart' => $stStart,
            'stEnd' => $stEnd,
            'daily' => $daily,
            'pricedToday' => $pricedToday,
            'low' => $low,
            'shippedOk' => $shipped !== null,
            'errors' => $errors,
            'lateMin' => self::LATE_MIN,
            'lowWeeks' => self::LOW_WEEKS,
            'sections' => $sections,
            'sectionPeople' => $sectionPeople,
            'sectionOptions' => $sectionOptions,
        ]);
    }

    /** Store a manager may edit sections for: their own, or any for admins. */
    private function sectionStore(Request $request)
    {
        if (!self::canView()) {
            abort(403);
        }
        $locked = self::managerStore();
        $store = $locked ?: (string) $request->input('store', 'pico');
        return isset(self::STORES[$store]) ? $store : 'pico';
    }

    /** Add or edit a store section: name, categories / genres, who is on it. */
    public function saveSection(Request $request)
    {
        $store = $this->sectionStore($request);
        $business_id = (int) $request->session()->get('user.business_id');
        $name = mb_substr(trim((string) $request->input('name')), 0, 80);
        $options = StoreSections::categoryOptions($business_id);
        $rules = array_values(array_filter(array_map('strval', (array) $request->input('rules', [])), function ($r) use ($options) {
            return isset($options[$r]);
        }));
        $people = array_map('intval', (array) $request->input('employee_ids', []));
        $back = url('/manager-dashboard') . '?store=' . $store . '#md-sections';
        if ($name === '' || !$rules) {
            return redirect()->to($back)->with('status', ['success' => 0, 'msg' => 'Give the section a name and pick at least one category or genre.']);
        }
        $valid = DB::table('users')->where('business_id', $business_id)->whereIn('id', $people ?: [0])->pluck('id')->map(function ($v) { return (int) $v; })->all();
        $me = auth()->user();
        StoreSections::upsert($business_id, $store, (string) $request->input('id', ''), $name, $rules, $valid, trim($me->first_name . ' ' . $me->last_name));
        return redirect()->to($back)->with('status', ['success' => 1, 'msg' => 'Saved section "' . $name . '".']);
    }

    public function deleteSection(Request $request)
    {
        $store = $this->sectionStore($request);
        $business_id = (int) $request->session()->get('user.business_id');
        $id = (string) $request->input('id');
        foreach (StoreSections::forStore($business_id, $store) as $sec) {
            if ($sec['id'] === $id) {
                StoreSections::delete($business_id, $id);
            }
        }
        return redirect()->to(url('/manager-dashboard') . '?store=' . $store . '#md-sections')
            ->with('status', ['success' => 1, 'msg' => 'Removed the section.']);
    }

    /**
     * The store manager's own open tasks and projects (assigned to them, or
     * joined as a contributor for projects), plus anything finished in the
     * last 14 days. Repeating daily/weekly chores are left out. When an admin
     * views a store, it shows that store's manager.
     */
    private function managerWork($business_id, $store, $isManager)
    {
        $user = null;
        if ($isManager) {
            $user = auth()->user();
        } else {
            foreach (ManagerChecklistController::MANAGER_KEYS as $key => $info) {
                if (strtolower($info['store'] ?? '') === $store) {
                    $user = \App\User::where('business_id', $business_id)
                        ->whereRaw('LOWER(TRIM(first_name)) = ?', [$key])
                        ->where('status', 'active')
                        ->orderByDesc('id')
                        ->first();
                    break;
                }
            }
        }
        if (!$user) {
            return null;
        }
        $uid = (int) $user->id;
        $since = Carbon::now()->subDays(14);
        $out = ['name' => trim($user->first_name), 'tasks' => [], 'projects' => [], 'done' => []];
        $prio = ['high' => 0, 'medium' => 1, 'low' => 2];

        if (Schema::hasTable('weekly_tasks') && Schema::hasTable('task_assignees')) {
            $q = DB::table('weekly_tasks as t')
                ->join('task_assignees as a', 'a.task_id', '=', 't.id')
                ->where('t.business_id', $business_id)
                ->where('a.user_id', $uid)
                ->where(function ($q) use ($since) {
                    $q->where('t.status', '!=', 'complete')->orWhere('t.completed_at', '>=', $since);
                });
            foreach (['repeat_daily', 'repeat_weekly'] as $col) {
                if (Schema::hasColumn('weekly_tasks', $col)) {
                    $q->where('t.' . $col, 0);
                }
            }
            if (Schema::hasColumn('weekly_tasks', 'repeat_of')) {
                $q->whereNull('t.repeat_of');
            }
            $hasNoDue = Schema::hasColumn('weekly_tasks', 'no_due_date');
            $rows = $q->select('t.id', 't.title', 't.status', 't.end_date', 't.completed_at',
                    Schema::hasColumn('weekly_tasks', 'priority') ? 't.priority' : DB::raw("'medium' as priority"),
                    $hasNoDue ? 't.no_due_date' : DB::raw('0 as no_due_date'))
                ->distinct()
                ->get();
            foreach ($rows as $r) {
                $due = (!$r->no_due_date && $r->end_date) ? Carbon::parse($r->end_date) : null;
                $item = [
                    'title' => $r->title,
                    'status' => $r->status,
                    'priority' => $r->priority ?: 'medium',
                    'due' => $due,
                    'overdue' => $due && $r->status !== 'complete' && $due->lt(Carbon::today()),
                    'completed_at' => $r->completed_at ? Carbon::parse($r->completed_at) : null,
                    'url' => url('/tasks/' . $r->id . '/edit'),
                    'project' => false,
                ];
                if ($r->status === 'complete') {
                    $out['done'][] = $item;
                } else {
                    $out['tasks'][] = $item;
                }
            }
        }

        if (Schema::hasTable('projects')) {
            $seen = [];
            foreach (['project_assignees', 'project_contributors'] as $pivot) {
                if (!Schema::hasTable($pivot)) {
                    continue;
                }
                $rows = DB::table('projects as p')
                    ->join($pivot . ' as a', 'a.project_id', '=', 'p.id')
                    ->where('p.business_id', $business_id)
                    ->where('a.user_id', $uid)
                    ->where(function ($q) use ($since) {
                        $q->where('p.status', '!=', 'complete')->orWhere('p.completed_at', '>=', $since);
                    })
                    ->select('p.id', 'p.title', 'p.status', 'p.completed_at',
                        Schema::hasColumn('projects', 'priority') ? 'p.priority' : DB::raw("'medium' as priority"))
                    ->get();
                foreach ($rows as $r) {
                    if (isset($seen[$r->id])) {
                        continue;
                    }
                    $seen[$r->id] = true;
                    $item = [
                        'title' => $r->title,
                        'status' => $r->status,
                        'priority' => $r->priority ?: 'medium',
                        'due' => null,
                        'overdue' => false,
                        'completed_at' => $r->completed_at ? Carbon::parse($r->completed_at) : null,
                        'url' => url('/tasks/projects/' . $r->id . '/edit'),
                        'project' => true,
                    ];
                    if ($r->status === 'complete') {
                        $out['done'][] = $item;
                    } else {
                        $out['projects'][] = $item;
                    }
                }
            }
        }

        $byPrio = function ($a, $b) use ($prio) {
            return [$prio[$a['priority']] ?? 1, $a['due'] ? $a['due']->timestamp : PHP_INT_MAX, $a['title']]
                <=> [$prio[$b['priority']] ?? 1, $b['due'] ? $b['due']->timestamp : PHP_INT_MAX, $b['title']];
        };
        usort($out['tasks'], $byPrio);
        usort($out['projects'], $byPrio);
        usort($out['done'], function ($a, $b) {
            return ($b['completed_at'] ? $b['completed_at']->timestamp : 0) <=> ($a['completed_at'] ? $a['completed_at']->timestamp : 0);
        });
        return $out;
    }

    /**
     * [user_id => dollars]: what the items each person priced at this store
     * since $fromStr sell for (current sale price inc. tax x quantity).
     */
    private function valueListed($business_id, $loc, array $roster, $fromStr, $toStr)
    {
        if (!$roster) {
            return [];
        }
        $out = [];
        $rows = $this->pricedBase($business_id, $loc)
            ->leftJoin('variations as va', 'va.id', '=', 'pl.variation_id')
            ->whereIn('t.created_by', array_keys($roster))
            ->whereRaw('COALESCE(pl.created_at, t.created_at) >= ? AND COALESCE(pl.created_at, t.created_at) < ?', [$fromStr, $toStr])
            ->groupBy('t.created_by')
            ->select('t.created_by', DB::raw('SUM(pl.quantity * COALESCE(va.sell_price_inc_tax, 0)) as value'), DB::raw('SUM(pl.quantity) as qty'))
            ->get();
        foreach ($rows as $r) {
            $out[(int) $r->created_by] = ['value' => (float) $r->value, 'qty' => (int) round((float) $r->qty)];
        }
        return $out;
    }

    /**
     * [user_id => ['revenue' => dollars, 'sold' => items]]: what the items each
     * person priced at this store since $fromStr have actually sold for
     * (final sales, any store, returns taken off, price paid inc. tax).
     */
    private function revenueFromPriced($business_id, $loc, array $roster, $fromStr, $toStr)
    {
        if (!$roster) {
            return [];
        }
        $out = [];
        $rows = DB::table('transaction_sell_lines_purchase_lines as tslp')
            ->join('purchase_lines as pl', 'pl.id', '=', 'tslp.purchase_line_id')
            ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
            ->join('transaction_sell_lines as tsl', 'tsl.id', '=', 'tslp.sell_line_id')
            ->join('transactions as sale', 'sale.id', '=', 'tsl.transaction_id')
            ->where('t.business_id', $business_id)
            ->whereIn('t.type', ['purchase', 'opening_stock'])
            ->where('t.location_id', $loc)
            ->whereIn('t.created_by', array_keys($roster))
            ->whereRaw('COALESCE(pl.created_at, t.created_at) >= ? AND COALESCE(pl.created_at, t.created_at) < ?', [$fromStr, $toStr])
            ->where('sale.type', 'sell')
            ->where('sale.status', 'final')
            ->groupBy('t.created_by')
            ->select('t.created_by',
                DB::raw('SUM(GREATEST(tslp.quantity - COALESCE(tslp.qty_returned, 0), 0)) as sold'),
                DB::raw('SUM(GREATEST(tslp.quantity - COALESCE(tslp.qty_returned, 0), 0) * COALESCE(tsl.unit_price_inc_tax, 0)) as revenue'))
            ->get();
        foreach ($rows as $r) {
            $out[(int) $r->created_by] = ['revenue' => (float) $r->revenue, 'sold' => (int) round((float) $r->sold)];
        }
        return $out;
    }

    /* ---------- 7e. price these first ---------- */

    /**
     * Per format + genre at this store: how fast it sells (last 90 days), how
     * much is on the shelf, listed vs sold the last 4 weeks, how much of what
     * was priced 120-30 days ago sold within 30 days, and how many bought
     * copies are still waiting to be priced (Price New Buys, $0 not-for-sale).
     * 'first' = fast sellers running short (ranked by copies needed to get
     * back to PF_TARGET_WEEKS of stock); 'hold' = piling up and slow.
     */
    private function priceFirst($business_id, $loc)
    {
        $now = Carbon::now();
        $d90 = $now->copy()->subDays(90)->toDateTimeString();
        $d28 = $now->copy()->subDays(28)->toDateTimeString();
        $stFrom = Carbon::today()->subDays(120)->format('Y-m-d') . ' 00:00:00';
        $stTo = Carbon::today()->subDays(30)->format('Y-m-d') . ' 00:00:00';
        $g = [];
        $put = function ($cat, $sub, $field, $n) use (&$g) {
            $k = (int) $cat . '|' . (int) $sub;
            if (!isset($g[$k])) {
                $g[$k] = ['sold90' => 0.0, 'on_hand' => 0.0, 'listed28' => 0.0, 'sold28' => 0.0, 'st_added' => 0.0, 'st_sold' => 0.0, 'waiting' => 0.0];
            }
            $g[$k][$field] += (float) $n;
        };

        $sales = DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->join('products as p', 'p.id', '=', 'tsl.product_id')
            ->where('t.business_id', $business_id)->where('t.type', 'sell')->where('t.status', 'final')
            ->where('t.location_id', $loc)->where('t.transaction_date', '>=', $d90)
            ->groupBy('p.category_id', 'p.sub_category_id')
            ->select('p.category_id', 'p.sub_category_id',
                DB::raw('SUM(tsl.quantity - COALESCE(tsl.quantity_returned, 0)) as q'),
                DB::raw('SUM(CASE WHEN t.transaction_date >= ' . DB::getPdo()->quote($d28) . ' THEN tsl.quantity - COALESCE(tsl.quantity_returned, 0) ELSE 0 END) as q28'))
            ->get();
        foreach ($sales as $r) {
            $put($r->category_id, $r->sub_category_id, 'sold90', $r->q);
            $put($r->category_id, $r->sub_category_id, 'sold28', $r->q28);
        }
        $stock = DB::table('variation_location_details as vld')
            ->join('products as p', 'p.id', '=', 'vld.product_id')
            ->where('p.business_id', $business_id)->where('vld.location_id', $loc)
            ->where('vld.qty_available', '>', 0)->where('p.not_for_selling', 0)
            ->groupBy('p.category_id', 'p.sub_category_id')
            ->select('p.category_id', 'p.sub_category_id', DB::raw('SUM(vld.qty_available) as q'))
            ->get();
        foreach ($stock as $r) {
            $put($r->category_id, $r->sub_category_id, 'on_hand', $r->q);
        }
        $at = 'COALESCE(pl.created_at, t.created_at)';
        $listed = $this->pricedBase($business_id, $loc)
            ->whereRaw("$at >= ?", [$d28])
            ->groupBy('p.category_id', 'p.sub_category_id')
            ->select('p.category_id', 'p.sub_category_id', DB::raw('SUM(pl.quantity) as q'))
            ->get();
        foreach ($listed as $r) {
            $put($r->category_id, $r->sub_category_id, 'listed28', $r->q);
        }
        $stAdded = $this->pricedBase($business_id, $loc)
            ->whereRaw("$at >= ? AND $at < ?", [$stFrom, $stTo])
            ->groupBy('p.category_id', 'p.sub_category_id')
            ->select('p.category_id', 'p.sub_category_id', DB::raw('SUM(pl.quantity) as q'))
            ->get();
        foreach ($stAdded as $r) {
            $put($r->category_id, $r->sub_category_id, 'st_added', $r->q);
        }
        $stSold = DB::table('transaction_sell_lines_purchase_lines as tslp')
            ->join('purchase_lines as pl', 'pl.id', '=', 'tslp.purchase_line_id')
            ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
            ->join('products as p', 'p.id', '=', 'pl.product_id')
            ->join('transaction_sell_lines as tsl', 'tsl.id', '=', 'tslp.sell_line_id')
            ->join('transactions as sale', 'sale.id', '=', 'tsl.transaction_id')
            ->where('t.business_id', $business_id)->whereIn('t.type', ['purchase', 'opening_stock'])->where('t.location_id', $loc)
            ->whereRaw("$at >= ? AND $at < ?", [$stFrom, $stTo])
            ->where('sale.type', 'sell')->where('sale.status', 'final')
            ->whereRaw("sale.transaction_date < DATE_ADD($at, INTERVAL 30 DAY)")
            ->groupBy('p.category_id', 'p.sub_category_id')
            ->select('p.category_id', 'p.sub_category_id', DB::raw('SUM(GREATEST(tslp.quantity - COALESCE(tslp.qty_returned, 0), 0)) as q'))
            ->get();
        foreach ($stSold as $r) {
            $put($r->category_id, $r->sub_category_id, 'st_sold', $r->q);
        }

        // Bought from customers here, still $0 / not for sale = waiting on
        // Price New Buys. Same rows that page lists (store via product_locations;
        // they carry no stock or category until priced).
        $buyQ = DB::table('products as p')
            ->join('product_locations as plc', 'plc.product_id', '=', 'p.id')
            ->where('p.business_id', $business_id)->where('p.is_inactive', 0)->where('p.not_for_selling', 1)
            ->where('plc.location_id', $loc);
        if (\Schema::hasColumn('products', 'added_via')) {
            $buyQ->where(function ($w) {
                $w->where('p.added_via', 'buy_from_customer')->orWhere('p.product_description', 'like', 'Bought from customer%');
            });
        } else {
            $buyQ->where('p.product_description', 'like', 'Bought from customer%');
        }
        $waiting = ['items' => 0, 'oldest_days' => null, 'over_week' => 0, 'types' => []];
        foreach ($buyQ->select('p.id', 'p.created_at', 'p.product_description')->distinct()->get() as $r) {
            $waiting['items']++;
            $days = $r->created_at ? Carbon::parse($r->created_at)->diffInDays($now) : 0;
            $waiting['oldest_days'] = max((int) $waiting['oldest_days'], $days);
            if ($days >= 7) {
                $waiting['over_week']++;
            }
            $type = preg_match('/type:\s*([^|]+)/i', (string) $r->product_description, $m) ? ucfirst(trim(str_replace('_', ' ', $m[1]))) : 'Other';
            $waiting['types'][$type] = ($waiting['types'][$type] ?? 0) + 1;
        }
        arsort($waiting['types']);
        $waiting['types'] = array_slice($waiting['types'], 0, 6, true);

        // Buys accepted here that nobody has marked finished processing.
        $openBuys = null;
        if (\Schema::hasColumn('buy_customer_offers', 'processing_status')) {
            $ob = DB::table('buy_customer_offers')
                ->where('business_id', $business_id)->where('location_id', $loc)->where('status', 'accepted')
                ->where(function ($w) { $w->whereNull('processing_status')->orWhere('processing_status', '!=', 'complete'); })
                ->where(DB::raw('COALESCE(accepted_at, created_at)'), '>=', $now->copy()->subDays(180)->toDateTimeString())
                ->select(DB::raw('COUNT(*) as n'), DB::raw("SUM(processing_status = 'in_progress') as started"), DB::raw('MIN(COALESCE(accepted_at, created_at)) as oldest'))
                ->first();
            $openBuys = [
                'count' => (int) ($ob->n ?? 0),
                'started' => (int) ($ob->started ?? 0),
                'oldest_days' => !empty($ob->oldest) ? Carbon::parse($ob->oldest)->diffInDays($now) : null,
            ];
        }

        $names = DB::table('categories')->where('business_id', $business_id)->pluck('name', 'id')->all();
        $first = [];
        $hold = [];
        foreach ($g as $k => $x) {
            list($cat, $sub) = array_map('intval', explode('|', $k));
            $weekly = $x['sold90'] / 13;
            $row = [
                'format' => $cat ? ($names[$cat] ?? 'Uncategorized') : 'Uncategorized',
                'genre' => $sub ? ($names[$sub] ?? null) : null,
                'weekly' => $weekly,
                'on_hand' => (int) round($x['on_hand']),
                'weeks' => $weekly > 0 ? $x['on_hand'] / $weekly : null,
                'listed28' => (int) round($x['listed28']),
                'sold28' => (int) round($x['sold28']),
                'st_pct' => $x['st_added'] >= 10 ? 100 * $x['st_sold'] / $x['st_added'] : null,
                'waiting' => (int) round($x['waiting']),
            ];
            if (!$cat || $row['format'] === 'Uncategorized') {
                continue;
            }
            $need = (int) ceil($weekly * self::PF_TARGET_WEEKS - $x['on_hand']);
            if ($weekly >= 1 && $need >= 3) {
                $row['need'] = $need;
                $first[] = $row;
            } elseif ($row['listed28'] >= 15 && ($row['weeks'] === null || $row['weeks'] > 26)
                && $row['sold28'] * 3 < $row['listed28'] && ($row['st_pct'] === null || $row['st_pct'] < 15)) {
                $hold[] = $row;
            }
        }
        usort($first, function ($a, $b) {
            return [$b['need'] * (1 + ($b['st_pct'] ?? 0) / 100), $b['weekly']] <=> [$a['need'] * (1 + ($a['st_pct'] ?? 0) / 100), $a['weekly']];
        });
        usort($hold, function ($a, $b) { return $b['listed28'] - $b['sold28'] <=> $a['listed28'] - $a['sold28']; });
        return [
            'first' => array_slice($first, 0, 20),
            'hold' => array_slice($hold, 0, 10),
            'waiting' => $waiting,
            'open_buys' => $openBuys,
        ];
    }

    /* ---------- 7c. listed vs sold ---------- */

    /**
     * Items put into stock at this store (listed, by anyone) vs items sold at
     * this store (final sales, returns taken off) in the window, by format +
     * genre and by week (weeks start Monday).
     */
    private function listedVsSold($business_id, $loc, Carbon $from, Carbon $to, $fromStr, $toStr)
    {
        $wk = function ($col) {
            return "DATE_SUB(DATE($col), INTERVAL WEEKDAY($col) DAY)";
        };
        $listedAt = 'COALESCE(pl.created_at, t.created_at)';
        $listed = $this->pricedBase($business_id, $loc)
            ->leftJoin('variations as va', 'va.id', '=', 'pl.variation_id')
            ->whereRaw("$listedAt >= ? AND $listedAt < ?", [$fromStr, $toStr])
            ->groupBy('p.category_id', 'p.sub_category_id', DB::raw($wk($listedAt)))
            ->select('p.category_id', 'p.sub_category_id', DB::raw($wk($listedAt) . ' as wk'),
                DB::raw('SUM(pl.quantity) as qty'),
                DB::raw('SUM(pl.quantity * COALESCE(va.sell_price_inc_tax, 0)) as amt'))
            ->get();
        $sold = DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->join('products as p', 'p.id', '=', 'tsl.product_id')
            ->where('t.business_id', $business_id)->where('t.type', 'sell')->where('t.status', 'final')
            ->where('t.location_id', $loc)
            ->where('t.transaction_date', '>=', $fromStr)->where('t.transaction_date', '<', $toStr)
            ->groupBy('p.category_id', 'p.sub_category_id', DB::raw($wk('t.transaction_date')))
            ->select('p.category_id', 'p.sub_category_id', DB::raw($wk('t.transaction_date') . ' as wk'),
                DB::raw('SUM(tsl.quantity - COALESCE(tsl.quantity_returned, 0)) as qty'),
                DB::raw('SUM((tsl.quantity - COALESCE(tsl.quantity_returned, 0)) * COALESCE(tsl.unit_price_inc_tax, 0)) as amt'))
            ->get();
        $names = DB::table('categories')->where('business_id', $business_id)->pluck('name', 'id')->all();

        $weeks = [];
        for ($w = $from->copy()->startOfWeek(Carbon::MONDAY); $w->lte($to); $w->addWeek()) {
            $weeks[$w->format('Y-m-d')] = ['listed' => 0, 'listed_amt' => 0.0, 'sold' => 0, 'sold_amt' => 0.0];
        }
        $blank = ['listed' => 0, 'listed_amt' => 0.0, 'sold' => 0, 'sold_amt' => 0.0, 'weeks' => []];
        $formats = [];
        $genres = [];
        $total = ['listed' => 0, 'listed_amt' => 0.0, 'sold' => 0, 'sold_amt' => 0.0];
        foreach ([['listed', $listed], ['sold', $sold]] as [$kind, $rows]) {
            foreach ($rows as $r) {
                $qty = (int) round((float) $r->qty);
                $amt = (float) $r->amt;
                if ($qty === 0 && $amt == 0) {
                    continue;
                }
                $fmt = $r->category_id ? ($names[(int) $r->category_id] ?? 'Uncategorized') : 'Uncategorized';
                $gen = $r->sub_category_id ? ($names[(int) $r->sub_category_id] ?? '(no genre)') : '(no genre)';
                $wkKey = (string) $r->wk;
                $add = function (array &$bucket, $key) use ($blank, $kind, $qty, $amt, $wkKey) {
                    if (!isset($bucket[$key])) {
                        $bucket[$key] = $blank;
                    }
                    $bucket[$key][$kind] += $qty;
                    $bucket[$key][$kind . '_amt'] += $amt;
                    if (!isset($bucket[$key]['weeks'][$wkKey])) {
                        $bucket[$key]['weeks'][$wkKey] = ['listed' => 0, 'sold' => 0];
                    }
                    $bucket[$key]['weeks'][$wkKey][$kind] += $qty;
                };
                $add($formats, $fmt);
                $add($genres, $fmt . '|' . $gen);
                if (isset($weeks[$wkKey])) {
                    $weeks[$wkKey][$kind] += $qty;
                    $weeks[$wkKey][$kind . '_amt'] += $amt;
                }
                $total[$kind] += $qty;
                $total[$kind . '_amt'] += $amt;
            }
        }
        $order = function ($a, $b) {
            return ($b['listed'] + $b['sold']) <=> ($a['listed'] + $a['sold']);
        };
        uasort($formats, $order);
        uasort($genres, $order);
        $genreRows = [];
        foreach (array_slice($genres, 0, 100, true) as $k => $g) {
            list($fmt, $gen) = explode('|', $k, 2);
            $genreRows[] = $g + ['format' => $fmt, 'genre' => $gen];
        }
        return [
            'total' => $total,
            'weeks' => array_reverse($weeks, true),
            'formats' => $formats,
            'genres' => $genreRows,
            'genre_count' => count($genres),
        ];
    }

    /**
     * Per pricer: items they put into stock at this store between $start and
     * $end, how many sold (any store, final, returns off) within 30 days of
     * being priced, and what those sales brought in. Sorted by sold %.
     */
    private function sellThrough($business_id, $loc, Carbon $start, Carbon $end)
    {
        $at = 'COALESCE(pl.created_at, t.created_at)';
        $range = [$start->format('Y-m-d') . ' 00:00:00', $end->format('Y-m-d') . ' 00:00:00'];
        $added = $this->pricedBase($business_id, $loc)
            ->whereRaw("$at >= ? AND $at < ?", $range)
            ->groupBy('t.created_by', 'p.category_id')
            ->select('t.created_by', 'p.category_id', DB::raw('SUM(pl.quantity) as qty'))
            ->get();
        $sold = DB::table('transaction_sell_lines_purchase_lines as tslp')
            ->join('purchase_lines as pl', 'pl.id', '=', 'tslp.purchase_line_id')
            ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
            ->join('products as p', 'p.id', '=', 'pl.product_id')
            ->join('transaction_sell_lines as tsl', 'tsl.id', '=', 'tslp.sell_line_id')
            ->join('transactions as sale', 'sale.id', '=', 'tsl.transaction_id')
            ->where('t.business_id', $business_id)
            ->whereIn('t.type', ['purchase', 'opening_stock'])
            ->where('t.location_id', $loc)
            ->whereRaw("$at >= ? AND $at < ?", $range)
            ->where('sale.type', 'sell')->where('sale.status', 'final')
            ->whereRaw("sale.transaction_date < DATE_ADD($at, INTERVAL 30 DAY)")
            ->groupBy('t.created_by', 'p.category_id')
            ->select('t.created_by', 'p.category_id',
                DB::raw('SUM(GREATEST(tslp.quantity - COALESCE(tslp.qty_returned, 0), 0)) as sold'),
                DB::raw('SUM(GREATEST(tslp.quantity - COALESCE(tslp.qty_returned, 0), 0) * COALESCE(tsl.unit_price_inc_tax, 0)) as revenue'))
            ->get();
        $catNames = DB::table('categories')->where('business_id', $business_id)->pluck('name', 'id')->all();
        $fmtName = function ($cid) use ($catNames) {
            return $cid ? ($catNames[(int) $cid] ?? 'Uncategorized') : 'Uncategorized';
        };

        $blank = ['added' => 0, 'sold' => 0, 'revenue' => 0.0];
        $people = [];
        $cells = [];
        $formats = [];
        $team = $blank;
        foreach ($added as $r) {
            $uid = (int) $r->created_by;
            $f = $fmtName($r->category_id);
            $q = (int) round((float) $r->qty);
            $people[$uid] = $people[$uid] ?? $blank;
            $people[$uid]['added'] += $q;
            $cells[$uid][$f] = $cells[$uid][$f] ?? $blank;
            $cells[$uid][$f]['added'] += $q;
            $formats[$f] = $formats[$f] ?? $blank;
            $formats[$f]['added'] += $q;
            $team['added'] += $q;
        }
        foreach ($sold as $r) {
            $uid = (int) $r->created_by;
            if (!isset($people[$uid])) {
                continue;
            }
            $f = $fmtName($r->category_id);
            $q = (int) round((float) $r->sold);
            $rev = (float) $r->revenue;
            $formats[$f] = $formats[$f] ?? $blank;
            $people[$uid]['sold'] += $q;
            $people[$uid]['revenue'] += $rev;
            $formats[$f]['sold'] += $q;
            $formats[$f]['revenue'] += $rev;
            $team['sold'] += $q;
            $team['revenue'] += $rev;
            $cells[$uid][$f] = $cells[$uid][$f] ?? $blank;
            $cells[$uid][$f]['sold'] += $q;
            $cells[$uid][$f]['revenue'] += $rev;
        }
        $pct = function (array $x) {
            return $x['added'] > 0 ? 100 * $x['sold'] / $x['added'] : null;
        };

        $ids = array_keys($people);
        $names = $ids ? DB::table('users')->whereIn('id', $ids)
            ->select('id', DB::raw("TRIM(CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, ''))) as n"))
            ->pluck('n', 'id')->all() : [];
        foreach ($people as $uid => &$pp) {
            $pp['uid'] = $uid;
            $pp['name'] = ($names[$uid] ?? '') ?: 'Unknown';
            $pp['pct'] = $pct($pp);
        }
        unset($pp);
        $people = array_filter($people, function ($pp) { return $pp['added'] >= 20; });
        uasort($people, function ($a, $b) {
            return [$b['added'] >= 20, $b['pct']] <=> [$a['added'] >= 20, $a['pct']];
        });
        $team['pct'] = $pct($team);

        // Grid columns: the biggest formats, each needs a real sample.
        uasort($formats, function ($a, $b) { return $b['added'] <=> $a['added']; });
        $cols = [];
        foreach ($formats as $f => $fx) {
            if ($fx['added'] >= 50 && $f !== 'Uncategorized' && count($cols) < 12) {
                $cols[$f] = ['avg' => $pct($fx), 'added' => $fx['added']];
            }
        }
        $grid = [];
        $rank = [];
        foreach ($people as $uid => $pp) {
            foreach ($cols as $f => $c) {
                $x = $cells[$uid][$f] ?? null;
                if (!$x || $x['added'] < self::GRID_MIN_ITEMS) {
                    continue;
                }
                $grid[$uid][$f] = ['added' => $x['added'], 'sold' => $x['sold'], 'pct' => $pct($x)];
                $rank[$f][] = ['uid' => $uid, 'name' => $pp['name'], 'pct' => $pct($x), 'added' => $x['added']];
            }
        }
        $best = [];
        foreach ($rank as $f => $list) {
            usort($list, function ($a, $b) { return $b['pct'] <=> $a['pct']; });
            $avg = $cols[$f]['avg'];
            $best[$f] = [
                'best' => $list[0] ?? null,
                'runner' => count($list) > 1 ? $list[1] : null,
                'worst' => count($list) > 2 && $list[count($list) - 1]['pct'] < $avg ? $list[count($list) - 1] : null,
                'avg' => $avg,
            ];
        }
        return ['people' => $people, 'team' => $team, 'cols' => $cols, 'grid' => $grid, 'best' => $best];
    }

    /* ---------- 10. shelf counts ---------- */

    /**
     * [user_id => items]: distinct products whose ERP stock at this store was
     * changed by a shelf / reorder count (ReorderService::applyCountToErp logs
     * "stock_changed" with "bin count: <store>: before -> after").
     */
    private function shelfCountChanges($business_id, $location, $roster, $fromStr, $toStr)
    {
        if (!$roster) {
            return [];
        }
        $out = [];
        $rows = DB::table('activity_log')
            ->where('business_id', $business_id)
            ->where('description', 'stock_changed')
            ->where('created_at', '>=', $fromStr)->where('created_at', '<', $toStr)
            ->whereIn('causer_id', array_keys($roster))
            ->where('properties', 'like', '%bin count: ' . str_replace(['%', '_'], ['\\%', '\\_'], $location->name) . ':%')
            ->groupBy('causer_id')
            ->select('causer_id', DB::raw('COUNT(DISTINCT subject_id) as n'))
            ->get();
        foreach ($rows as $r) {
            $out[(int) $r->causer_id] = (int) $r->n;
        }
        return $out;
    }

    /* ---------- who works at this store ---------- */

    /** [user_id => name]: active staff whose home store is this one, or who clocked in here lately. */
    private function roster($business_id, $store, $loc, $lookbackDays)
    {
        $ids = [];
        if (Schema::hasColumn('users', 'home_store')) {
            $ids = DB::table('users')->where('business_id', $business_id)
                ->where('home_store', $store)->pluck('id')->all();
        }
        if (Schema::hasTable('time_clock_punches')) {
            $ids = array_merge($ids, DB::table('time_clock_punches')
                ->where('business_id', $business_id)->where('location_id', $loc)
                ->whereNull('voided_at')
                ->where('clock_in_at', '>=', Carbon::today()->subDays($lookbackDays)->format('Y-m-d H:i:s'))
                ->distinct()->pluck('user_id')->all());
        }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (!$ids) {
            return [];
        }
        $out = [];
        $users = DB::table('users')->where('business_id', $business_id)->whereIn('id', $ids)
            ->where('status', 'active')->whereNull('deleted_at')
            ->select('id', 'first_name', 'last_name')->orderBy('first_name')->get();
        foreach ($users as $u) {
            $out[(int) $u->id] = trim($u->first_name . ' ' . $u->last_name) ?: ('User #' . $u->id);
        }
        return $out;
    }

    /* ---------- 1. priced ---------- */

    /** Purchase / opening-stock lines put into stock at this store. */
    private function pricedBase($business_id, $loc)
    {
        return DB::table('purchase_lines as pl')
            ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
            ->join('products as p', 'p.id', '=', 'pl.product_id')
            ->where('t.business_id', $business_id)
            ->whereIn('t.type', ['purchase', 'opening_stock'])
            ->where('t.location_id', $loc);
    }

    private function pricedAllTime($business_id, $loc, array $roster)
    {
        $out = ['people' => [], 'formats' => [], 'total' => 0];
        if (!$roster) {
            return $out;
        }
        $rows = $this->pricedBase($business_id, $loc)
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->whereIn('t.created_by', array_keys($roster))
            ->groupBy('t.created_by', 'c.name')
            ->leftJoin('variations as va', 'va.id', '=', 'pl.variation_id')
            ->select('t.created_by', DB::raw("COALESCE(NULLIF(c.name, ''), 'Uncategorized') as format"), DB::raw('SUM(pl.quantity) as qty'),
                DB::raw('SUM(pl.quantity * COALESCE(va.sell_price_inc_tax, 0)) as value'))
            ->get();
        foreach ($rows as $r) {
            $uid = (int) $r->created_by;
            $qty = (int) round((float) $r->qty);
            if ($qty <= 0) {
                continue;
            }
            if (!isset($out['people'][$uid])) {
                $out['people'][$uid] = ['total' => 0, 'value' => 0.0, 'formats' => []];
            }
            $out['people'][$uid]['total'] += $qty;
            $out['people'][$uid]['value'] += (float) $r->value;
            $out['people'][$uid]['formats'][$r->format] = ($out['people'][$uid]['formats'][$r->format] ?? 0) + $qty;
            $out['formats'][$r->format] = ($out['formats'][$r->format] ?? 0) + $qty;
            $out['total'] += $qty;
        }
        arsort($out['formats']);
        foreach ($out['people'] as &$p) {
            arsort($p['formats']);
        }
        unset($p);
        uasort($out['people'], function ($a, $b) { return $b['total'] <=> $a['total']; });
        return $out;
    }

    /**
     * Median sale price per item (inc. tax), by person and category, for what
     * was priced at this store (all time, or since $fromStr). Each unit counts
     * once, so a 10-copy line weighs 10. $0 items are left out.
     * ['people' => [uid => [category => median]], 'team' => [category => median]]
     */
    private function medianPrices($business_id, $loc, array $roster, $fromStr, $toStr = null)
    {
        $out = ['people' => [], 'team' => []];
        if (!$roster) {
            return $out;
        }
        $q = $this->pricedBase($business_id, $loc)
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->join('variations as va', 'va.id', '=', 'pl.variation_id')
            ->whereIn('t.created_by', array_keys($roster))
            ->where('va.sell_price_inc_tax', '>', 0)
            ->where('pl.quantity', '>', 0);
        if ($fromStr !== null) {
            $q->whereRaw('COALESCE(pl.created_at, t.created_at) >= ? AND COALESCE(pl.created_at, t.created_at) < ?', [$fromStr, $toStr]);
        }
        $rows = $q->groupBy('t.created_by', 'c.name', 'va.sell_price_inc_tax')
            ->select('t.created_by', DB::raw("COALESCE(NULLIF(c.name, ''), 'Uncategorized') as format"),
                DB::raw('ROUND(va.sell_price_inc_tax, 2) as price'), DB::raw('SUM(pl.quantity) as qty'))
            ->get();

        $byPerson = [];
        $byTeam = [];
        foreach ($rows as $r) {
            $qty = (float) $r->qty;
            $price = (string) $r->price;
            $uid = (int) $r->created_by;
            $byPerson[$uid][$r->format][$price] = ($byPerson[$uid][$r->format][$price] ?? 0) + $qty;
            $byTeam[$r->format][$price] = ($byTeam[$r->format][$price] ?? 0) + $qty;
        }
        foreach ($byPerson as $uid => $cats) {
            foreach ($cats as $cat => $dist) {
                $out['people'][$uid][$cat] = self::weightedMedian($dist);
            }
        }
        foreach ($byTeam as $cat => $dist) {
            $out['team'][$cat] = self::weightedMedian($dist);
        }
        return $out;
    }

    /** Median of a [price => count] distribution. */
    private static function weightedMedian(array $dist)
    {
        ksort($dist, SORT_NUMERIC);
        $total = array_sum($dist);
        if ($total <= 0) {
            return null;
        }
        $half = $total / 2;
        $run = 0;
        $prices = array_keys($dist);
        foreach ($prices as $i => $price) {
            $run += $dist[$price];
            if ($run > $half) {
                return (float) $price;
            }
            if ($run == $half) {
                // Even split right between two prices: average them.
                $next = $prices[$i + 1] ?? $price;
                return ((float) $price + (float) $next) / 2;
            }
        }
        return (float) end($prices);
    }

    /** Per format + genre: priced, sold, % sold, average days to sell. */
    private function genreConversion($business_id, $loc, $employeeId)
    {
        $q = $this->pricedBase($business_id, $loc)
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id');
        if ($employeeId) {
            $q->where('t.created_by', $employeeId);
        }
        $rows = $q->groupBy('c.name', 'sc.name')
            ->select(
                DB::raw("COALESCE(NULLIF(c.name, ''), 'Uncategorized') as format"),
                DB::raw("COALESCE(NULLIF(sc.name, ''), '(no genre)') as genre"),
                DB::raw('SUM(pl.quantity) as priced'),
                DB::raw('SUM(LEAST(pl.quantity_sold, pl.quantity)) as sold')
            )
            ->havingRaw('SUM(pl.quantity) >= ?', [$employeeId ? 5 : 20])
            ->orderByRaw('SUM(pl.quantity) DESC')
            ->limit(80)
            ->get();

        $dq = DB::table('transaction_sell_lines_purchase_lines as tslp')
            ->join('purchase_lines as pl', 'pl.id', '=', 'tslp.purchase_line_id')
            ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
            ->join('transaction_sell_lines as tsl', 'tsl.id', '=', 'tslp.sell_line_id')
            ->join('transactions as sale', 'sale.id', '=', 'tsl.transaction_id')
            ->join('products as p', 'p.id', '=', 'pl.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
            ->where('t.business_id', $business_id)
            ->whereIn('t.type', ['purchase', 'opening_stock'])
            ->where('t.location_id', $loc)
            ->where('sale.type', 'sell')
            ->where('sale.status', 'final')
            ->whereRaw('DATEDIFF(sale.transaction_date, t.transaction_date) >= 0');
        if ($employeeId) {
            $dq->where('t.created_by', $employeeId);
        }
        $dayRows = $dq->groupBy('c.name', 'sc.name')
            ->select(
                DB::raw("COALESCE(NULLIF(c.name, ''), 'Uncategorized') as format"),
                DB::raw("COALESCE(NULLIF(sc.name, ''), '(no genre)') as genre"),
                DB::raw('SUM(DATEDIFF(sale.transaction_date, t.transaction_date) * tslp.quantity) / NULLIF(SUM(tslp.quantity), 0) as avg_days')
            )
            ->get();
        $daysMap = [];
        foreach ($dayRows as $d) {
            $daysMap[$d->format . '|' . $d->genre] = $d->avg_days === null ? null : (float) $d->avg_days;
        }

        $out = [];
        foreach ($rows as $r) {
            $priced = (float) $r->priced;
            $sold = (float) $r->sold;
            $out[] = [
                'format' => $r->format,
                'genre' => $r->genre,
                'priced' => (int) round($priced),
                'sold' => (int) round($sold),
                'pct' => $priced > 0 ? round(100 * $sold / $priced) : 0,
                'days' => $daysMap[$r->format . '|' . $r->genre] ?? null,
            ];
        }
        return $out;
    }

    /* ---------- 2. signups ---------- */

    private function signupBase($business_id)
    {
        $q = DB::table('contacts')->where('business_id', $business_id)
            ->whereIn('type', ['customer', 'both']);
        if (Schema::hasColumn('contacts', 'import_source')) {
            $q->whereNull('import_source');
        }
        return $q;
    }

    private function signupsAllTime($business_id, array $ids)
    {
        if (!$ids) {
            return [];
        }
        return $this->signupBase($business_id)->whereIn('created_by', $ids)
            ->groupBy('created_by')
            ->select('created_by', DB::raw('COUNT(*) as n'))
            ->pluck('n', 'created_by')->all();
    }

    /* ---------- 2 + 3. shifts ---------- */

    /** Each clock-in at this store in the window, with what was priced and signed up during it. */
    private function shifts($business_id, $loc, array $roster, $fromStr, $toStr)
    {
        $out = ['rows' => [], 'by_user' => []];
        if (!$roster || !Schema::hasTable('time_clock_punches')) {
            return $out;
        }
        $ids = array_keys($roster);
        $punches = DB::table('time_clock_punches')
            ->where('business_id', $business_id)->where('location_id', $loc)
            ->whereNull('voided_at')->whereIn('user_id', $ids)
            ->where('clock_in_at', '>=', $fromStr)->where('clock_in_at', '<', $toStr)
            ->orderBy('clock_in_at', 'desc')
            ->select('id', 'user_id', 'clock_in_at', 'clock_out_at')
            ->get();
        if ($punches->isEmpty()) {
            return $out;
        }

        // Everything these people priced / signed up since the window began, bucketed in PHP.
        $pricedByUser = [];
        $pl = DB::table('purchase_lines as pl')
            ->join('transactions as t', 't.id', '=', 'pl.transaction_id')
            ->where('t.business_id', $business_id)
            ->whereIn('t.type', ['purchase', 'opening_stock'])
            ->whereIn('t.created_by', $ids)
            ->whereRaw('COALESCE(pl.created_at, t.created_at) >= ? AND COALESCE(pl.created_at, t.created_at) < ?', [$fromStr, $toStr])
            ->select('t.created_by', DB::raw('COALESCE(pl.created_at, t.created_at) as at'), 'pl.quantity')
            ->get();
        foreach ($pl as $r) {
            $pricedByUser[(int) $r->created_by][] = [strtotime($r->at), (float) $r->quantity];
        }
        $signupsByUser = [];
        $sg = $this->signupBase($business_id)->whereIn('created_by', $ids)
            ->where('created_at', '>=', $fromStr)->select('created_by', 'created_at')->get();
        foreach ($sg as $r) {
            $signupsByUser[(int) $r->created_by][] = strtotime($r->created_at);
        }

        $now = time();
        foreach ($punches as $p) {
            $uid = (int) $p->user_id;
            $in = strtotime($p->clock_in_at);
            $open = empty($p->clock_out_at);
            $end = $open ? $now : strtotime($p->clock_out_at);
            // A punch left open for most of a day is a missed clock-out: no length.
            $missed = $open && ($now - $in) > 18 * 3600;
            $hours = $missed ? null : max(0, ($end - $in) / 3600);
            $upTo = $missed ? $in + 12 * 3600 : $end;

            $priced = 0.0;
            foreach ($pricedByUser[$uid] ?? [] as $x) {
                if ($x[0] >= $in && $x[0] <= $upTo) {
                    $priced += $x[1];
                }
            }
            $signups = 0;
            foreach ($signupsByUser[$uid] ?? [] as $ts) {
                if ($ts >= $in && $ts <= $upTo) {
                    $signups++;
                }
            }
            $priced = (int) round($priced);
            $out['rows'][] = [
                'user_id' => $uid,
                'name' => $roster[$uid] ?? ('User #' . $uid),
                'in' => $in,
                'out' => $open ? null : $end,
                'open' => $open && !$missed,
                'missed' => $missed,
                'hours' => $hours,
                'priced' => $priced,
                'per_hour' => ($hours !== null && $hours >= 0.5) ? $priced / $hours : null,
                'signups' => $signups,
            ];
            if (!isset($out['by_user'][$uid])) {
                $out['by_user'][$uid] = ['shifts' => 0, 'hours' => 0.0, 'priced' => 0, 'signups' => 0];
            }
            $out['by_user'][$uid]['shifts']++;
            $out['by_user'][$uid]['hours'] += (float) $hours;
            $out['by_user'][$uid]['priced'] += $priced;
            $out['by_user'][$uid]['signups'] += $signups;
        }
        return $out;
    }

    /* ---------- 4. tasks ---------- */

    private function tasks($business_id, $store, array $roster, Carbon $from, Carbon $to)
    {
        $out = ['by_user' => [], 'done' => 0, 'in_progress' => 0, 'not_started' => 0, 'in_progress_list' => []];
        if (!Schema::hasTable('weekly_tasks')) {
            return $out;
        }
        $bump = function ($uid, $field) use (&$out, $roster) {
            $uid = (int) $uid;
            if (!isset($roster[$uid])) {
                return;
            }
            if (!isset($out['by_user'][$uid])) {
                $out['by_user'][$uid] = ['done' => 0, 'in_progress' => 0];
            }
            $out['by_user'][$uid][$field]++;
        };
        $scope = function ($q) use ($store) {
            $q->where('store', $store)->orWhereNull('store');
        };

        $tasks = DB::table('weekly_tasks')->where('business_id', $business_id)->where($scope)
            ->select('id', 'title', 'store', 'status', 'completed_by', 'completed_at', 'started_by')->get();
        $assignees = [];
        if (Schema::hasTable('task_assignees') && $tasks->isNotEmpty()) {
            foreach (DB::table('task_assignees')->whereIn('task_id', $tasks->pluck('id')->all())->get() as $a) {
                $assignees[(int) $a->task_id][] = (int) $a->user_id;
            }
        }
        $fromStr = $from->format('Y-m-d') . ' 00:00:00';
        $toStr = $to->copy()->addDay()->format('Y-m-d') . ' 00:00:00';
        foreach ($tasks as $t) {
            $who = $assignees[(int) $t->id] ?? [];
            // Company-wide tasks only count here when someone on this store's team is on them.
            $storeTask = $t->store === $store;
            $teamOn = (bool) array_filter($who, function ($u) use ($roster) { return isset($roster[$u]); });
            if ($t->status === 'complete') {
                if ($t->completed_at && $t->completed_at >= $fromStr && $t->completed_at < $toStr) {
                    if ($storeTask || isset($roster[(int) $t->completed_by])) {
                        $out['done']++;
                    }
                    $bump($t->completed_by, 'done');
                }
            } elseif ($t->status === 'in_progress') {
                $owners = $who ?: ($t->started_by ? [(int) $t->started_by] : []);
                $onTeam = array_values(array_filter($owners, function ($u) use ($roster) { return isset($roster[$u]); }));
                if ($storeTask || $onTeam) {
                    $out['in_progress']++;
                    $out['in_progress_list'][] = [
                        'title' => $t->title,
                        'who' => implode(', ', array_map(function ($u) use ($roster) { return $roster[$u]; }, $onTeam)),
                    ];
                }
                foreach ($owners as $u) {
                    $bump($u, 'in_progress');
                }
            } elseif ($storeTask || $teamOn) {
                $out['not_started']++;
            }
        }

        // Past days of daily repeats.
        if (Schema::hasTable('task_completion_logs')) {
            $logs = DB::table('task_completion_logs')->where('business_id', $business_id)->where($scope)
                ->where('status', 'complete')->whereDate('log_date', '>=', $from->format('Y-m-d'))->whereDate('log_date', '<=', $to->format('Y-m-d'))
                ->select('store', 'completed_by')->get();
            foreach ($logs as $l) {
                if ($l->store === $store || isset($roster[(int) $l->completed_by])) {
                    $out['done']++;
                }
                $bump($l->completed_by, 'done');
            }
        }
        return $out;
    }

    /* ---------- 5. opened the ERP late ---------- */

    /**
     * For every day someone was on the Sling schedule at this store: the first
     * time they touched the ERP that day (login or clock-in) against their
     * shift start. More than LATE_MIN minutes after = late. Days with no ERP
     * record at all are left out rather than guessed.
     */
    private function lateOpens($store, array $roster, Carbon $from, $toStr)
    {
        $out = ['by_user' => [], 'rows' => []];
        if (!$roster || !Schema::hasTable('sling_shifts')) {
            return $out;
        }
        $ids = array_keys($roster);
        $fromStr = $from->format('Y-m-d') . ' 00:00:00';
        $nowStr = min(Carbon::now()->format('Y-m-d H:i:s'), $toStr);

        $shifts = DB::table('sling_shifts')
            ->where('event_type', 'shift')->where('published', 1)
            ->whereIn('erp_user_id', $ids)
            ->where('location_name', 'like', '%' . $store . '%')
            ->where('dtstart', '>=', $fromStr)->where('dtstart', '<', $nowStr)
            ->select('erp_user_id', 'dtstart')->get();
        $starts = []; // uid|date => first shift start
        foreach ($shifts as $s) {
            $ts = strtotime($s->dtstart);
            $k = (int) $s->erp_user_id . '|' . date('Y-m-d', $ts);
            if (!isset($starts[$k]) || $ts < $starts[$k]) {
                $starts[$k] = $ts;
            }
        }
        if (!$starts) {
            return $out;
        }

        $first = []; // uid|date => first ERP touch
        $note = function ($uid, $at) use (&$first) {
            if (!$at) {
                return;
            }
            $ts = strtotime($at);
            $k = (int) $uid . '|' . date('Y-m-d', $ts);
            if (!isset($first[$k]) || $ts < $first[$k]) {
                $first[$k] = $ts;
            }
        };
        if (Schema::hasTable('login_activities')) {
            $logins = DB::table('login_activities')->whereIn('user_id', $ids)
                ->where('successful', 1)->where('created_at', '>=', $fromStr)
                ->groupBy('user_id', DB::raw('DATE(created_at)'))
                ->select('user_id', DB::raw('MIN(created_at) as at'))->get();
            foreach ($logins as $r) {
                $note($r->user_id, $r->at);
            }
        }
        if (Schema::hasTable('time_clock_punches')) {
            $punches = DB::table('time_clock_punches')->whereIn('user_id', $ids)
                ->whereNull('voided_at')->where('clock_in_at', '>=', $fromStr)
                ->groupBy('user_id', DB::raw('DATE(clock_in_at)'))
                ->select('user_id', DB::raw('MIN(clock_in_at) as at'))->get();
            foreach ($punches as $r) {
                $note($r->user_id, $r->at);
            }
        }

        // Anything they did in the ERP (sales, duty pick, edits) also counts as
        // having it open, so staying logged in overnight isn't read as late.
        if (Schema::hasTable('activity_log')) {
            $acts = DB::table('activity_log')->whereIn('causer_id', $ids)
                ->where('created_at', '>=', $fromStr)
                ->groupBy('causer_id', DB::raw('DATE(created_at)'))
                ->select('causer_id', DB::raw('MIN(created_at) as at'))->get();
            foreach ($acts as $r) {
                $note($r->causer_id, $r->at);
            }
        }

        foreach ($starts as $k => $start) {
            list($uid, $date) = explode('|', $k);
            $uid = (int) $uid;
            if (!isset($out['by_user'][$uid])) {
                $out['by_user'][$uid] = ['scheduled' => 0, 'late' => 0, 'no_record' => 0];
            }
            $out['by_user'][$uid]['scheduled']++;
            if (!isset($first[$k])) {
                // Today's shift that hasn't been opened yet counts once it's past the cutoff.
                $out['by_user'][$uid]['no_record']++;
                continue;
            }
            $min = (int) floor(($first[$k] - $start) / 60);
            if ($min > self::LATE_MIN) {
                $out['by_user'][$uid]['late']++;
                $out['rows'][] = [
                    'name' => $roster[$uid] ?? ('User #' . $uid),
                    'start' => $start,
                    'opened' => $first[$k],
                    'min' => $min,
                ];
            }
        }
        usort($out['rows'], function ($a, $b) { return $b['start'] <=> $a['start']; });
        return $out;
    }

    /* ---------- 6. register-close answers ---------- */

    private function checkins($business_id, $loc, array $ids, $fromStr, $toStr)
    {
        $out = ['by_user' => [], 'not_done' => []];
        if (!$ids || !Schema::hasTable('task_shift_checkins')) {
            return $out;
        }
        $hasReason = Schema::hasColumn('task_shift_checkins', 'reason');
        $rows = DB::table('task_shift_checkins as k')
            ->leftJoin('cash_registers as cr', 'cr.id', '=', 'k.cash_register_id')
            ->leftJoin('users as u', 'u.id', '=', 'k.user_id')
            ->where('k.business_id', $business_id)
            ->where('k.phase', 'end')
            ->whereIn('k.user_id', $ids)
            ->where('k.created_at', '>=', $fromStr)->where('k.created_at', '<', $toStr)
            ->where(function ($q) use ($loc) {
                $q->where('cr.location_id', $loc)->orWhereNull('k.cash_register_id');
            })
            ->orderBy('k.created_at', 'desc')
            ->select('k.user_id', 'k.response', 'k.task_title', 'k.created_at', 'u.first_name', 'u.last_name',
                DB::raw(($hasReason ? 'k.reason' : 'NULL') . ' as reason'))
            ->get();
        foreach ($rows as $r) {
            $uid = (int) $r->user_id;
            if (!isset($out['by_user'][$uid])) {
                $out['by_user'][$uid] = ['done' => 0, 'not_done' => 0];
            }
            if ($r->response === 'done') {
                $out['by_user'][$uid]['done']++;
            } elseif ($r->response === 'not_done') {
                $out['by_user'][$uid]['not_done']++;
                $out['not_done'][] = [
                    'name' => trim($r->first_name . ' ' . $r->last_name),
                    'task' => $r->task_title,
                    'reason' => $r->reason,
                    'at' => strtotime($r->created_at),
                ];
            }
        }
        return $out;
    }

    /* ---------- 8. priced per day ---------- */

    private function dailyPriced($business_id, $loc, array $roster, Carbon $from, Carbon $to)
    {
        $rows = $this->pricedBase($business_id, $loc)
            ->whereRaw('COALESCE(pl.created_at, t.created_at) >= ? AND COALESCE(pl.created_at, t.created_at) < ?',
                [$from->format('Y-m-d') . ' 00:00:00', $to->copy()->addDay()->format('Y-m-d') . ' 00:00:00'])
            ->groupBy(DB::raw('DATE(COALESCE(pl.created_at, t.created_at))'), 't.created_by')
            ->select(DB::raw('DATE(COALESCE(pl.created_at, t.created_at)) as d'), 't.created_by', DB::raw('SUM(pl.quantity) as qty'))
            ->get();
        $out = [];
        for ($d = $to->copy(); $d->gte($from); $d->subDay()) {
            $out[$d->format('Y-m-d')] = ['total' => 0, 'who' => []];
        }
        foreach ($rows as $r) {
            if (!isset($out[$r->d])) {
                continue;
            }
            $qty = (int) round((float) $r->qty);
            $out[$r->d]['total'] += $qty;
            $uid = (int) $r->created_by;
            $name = $roster[$uid] ?? 'Others';
            $out[$r->d]['who'][$name] = ($out[$r->d]['who'][$name] ?? 0) + $qty;
        }
        foreach ($out as &$o) {
            arsort($o['who']);
        }
        unset($o);
        return $out;
    }

    /* ---------- 9. low stock ---------- */

    /**
     * Format + genre groups selling about once a week or more (last 90 days at
     * this store) with under LOW_WEEKS weeks of stock on hand.
     */
    private function lowStock($business_id, $loc)
    {
        $start = Carbon::now()->subDays(90)->toDateTimeString();
        $sales = DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->join('products as p', 'p.id', '=', 'tsl.product_id')
            ->where('t.business_id', $business_id)->where('t.type', 'sell')->where('t.status', 'final')
            ->where('t.location_id', $loc)
            ->where('t.transaction_date', '>=', $start)
            ->whereNotNull('p.category_id')
            ->groupBy('p.category_id', 'p.sub_category_id')
            ->select('p.category_id', 'p.sub_category_id', DB::raw('SUM(tsl.quantity - tsl.quantity_returned) as qty'))
            ->get();
        $stock = DB::table('variation_location_details as vld')
            ->join('products as p', 'p.id', '=', 'vld.product_id')
            ->where('p.business_id', $business_id)
            ->where('vld.location_id', $loc)
            ->where('vld.qty_available', '>', 0)
            ->groupBy('p.category_id', 'p.sub_category_id')
            ->select('p.category_id', 'p.sub_category_id', DB::raw('SUM(vld.qty_available) as q'))
            ->get();
        $names = DB::table('categories')->where('business_id', $business_id)->pluck('name', 'id')->all();

        $groups = []; // "cat|sub" and "cat|*" => [sold, on_hand]
        $add = function ($cat, $sub, $field, $n) use (&$groups) {
            foreach ([$cat . '|' . (int) $sub, $cat . '|*'] as $k) {
                if (!isset($groups[$k])) {
                    $groups[$k] = ['sold' => 0.0, 'on_hand' => 0.0];
                }
                $groups[$k][$field] += (float) $n;
            }
        };
        foreach ($sales as $s) {
            $add((int) $s->category_id, $s->sub_category_id, 'sold', $s->qty);
        }
        foreach ($stock as $s) {
            if ($s->category_id) {
                $add((int) $s->category_id, $s->sub_category_id, 'on_hand', $s->q);
            }
        }

        $out = [];
        foreach ($groups as $k => $g) {
            if ($g['sold'] < self::LOW_MIN_SOLD) {
                continue;
            }
            $weekly = $g['sold'] / 13;
            $weeks = $g['on_hand'] / $weekly;
            if ($weeks >= self::LOW_WEEKS) {
                continue;
            }
            list($cat, $sub) = explode('|', $k);
            $whole = $sub === '*';
            if (!$whole && (int) $sub === 0) {
                continue; // no genre set: already covered by the whole-format row
            }
            $out[] = [
                'format' => $names[(int) $cat] ?? 'Uncategorized',
                'genre' => $whole ? null : ($names[(int) $sub] ?? '(no genre)'),
                'whole' => $whole,
                'sold' => (int) round($g['sold']),
                'weekly' => $weekly,
                'on_hand' => (int) round($g['on_hand']),
                'weeks' => $weeks,
            ];
        }
        usort($out, function ($a, $b) {
            return [$b['whole'], $a['weeks'], $b['sold']] <=> [$a['whole'], $b['weeks'], $a['sold']];
        });
        return array_slice($out, 0, 60);
    }
}
