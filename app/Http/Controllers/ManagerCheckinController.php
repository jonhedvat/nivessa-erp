<?php

namespace App\Http\Controllers;

use App\Utils\BusinessUtil;
use App\Utils\StoreSections;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/**
 * Manager Check-ins — a short form the store managers (Luis at Hollywood,
 * Zakary at Pico) fill out after each weekly 1:1 with an employee, so Jon gets
 * a report back on every person: overall rating, highlight, lowlight, ERP
 * updates they asked for, and good ideas worth implementing.
 *
 * Access:
 *   - Managers (matched by first name, same rule as ManagerChecklistController)
 *     can submit and see their own past check-ins.
 *   - Admins (Jon, Sarah) can submit too and see everyone's, filterable by
 *     employee or manager.
 *
 * No migration: storage/app/manager_checkins.json, newest first.
 */
class ManagerCheckinController extends Controller
{
    const STORE_PATH = 'manager_checkins.json';

    // Jon's running notes for his own weekly check-in with each manager
    // (Sarah 2026-11-12): fixes from the check-ins, things to follow up on.
    // One text per store, keyed "<business_id>:<store>". Admins edit, the
    // store's manager reads it at the top of this page.
    const NOTES_PATH = 'manager_jon_notes.json';

    // Updates for one employee that the manager should pass on at that
    // person's next check-in (Sarah 2026-11-12). Admins add them; the manager
    // ticks each one off in the check-in form, which records when and in
    // which check-in it was shared.
    const UPDATES_PATH = 'manager_checkin_updates.json';

    // Jon's own weekly 1:1 with each manager (Sarah 2026-11-12): Zak Mondays
    // 11am, Luis Mondays 12pm. Jon's notes above are the agenda; each 1:1 he
    // logs here (date + what was talked about / decided), newest first.
    const ONE_ON_ONES_PATH = 'manager_one_on_ones.json';
    const ONE_ON_ONE_TIME = ['pico' => 'Mondays 11am', 'hw' => 'Mondays 12pm'];

    const STORES = ['hw' => 'Hollywood', 'pico' => 'Pico'];

    // Not floor staff, never in the employee dropdown (Sarah 2026-09-25): gone
    // (Abby, Clark), freelancers/contractors (Chris, Fahrul, Insha, Viper,
    // "Freelancer"), HR (Fatteen = "Nerdy Solutions"), owners (Sarah, Jon).
    // Matched against lowercase first name or any word of the full name.
    const EXCLUDE = ['abby', 'chris', 'clark', 'fahrul', 'fatteen', 'insha', 'nerdy', 'viper', 'freelancer', 'sarah', 'jon', 'jonathan'];

    // Managers only ever show under their own store, even if Sling has them
    // covering a shift at the other one.
    const HOME_STORE = ['luis' => 'hw', 'zakary' => 'pico'];

    // About their week, not a grade on the person. Key 'needs_work' kept so
    // older entries still read.
    const RATINGS = ['great' => 'Great', 'good' => 'Good', 'needs_work' => 'Rough week'];

    // Text questions, in form order. Key => [label, hint]. Framed around what
    // the employee is contributing and what they need, not a performance review.
    const QUESTIONS = [
        'projects'  => ['Important projects they are working on', 'What they are working on and a quick summary of progress'],
        'highlight' => ['Highlights', 'Wins from their week, big or small'],
        'ideas'     => ['Good ideas we should implement', 'Anything they would change or try in the store'],
        'erp'       => ['ERP updates they asked for', 'What would make their job easier in the ERP or POS'],
        'lowlight'  => ['Lowlights or blockers', 'Anything getting in their way or frustrating them'],
        'manager_notes' => ['Comments from manager to Jon', 'Your own take for Jon, optional'],
    ];

    private function isAdmin()
    {
        $u = auth()->user();
        return $u && app(BusinessUtil::class)->is_admin($u);
    }

    private function guard()
    {
        if (!$this->isAdmin() && !ManagerChecklistController::currentManagerKey()) {
            abort(403, 'Manager check-ins are for managers and admins only.');
        }
    }

    private static function load()
    {
        if (!Storage::exists(self::STORE_PATH)) {
            return [];
        }
        $data = json_decode(Storage::get(self::STORE_PATH), true);
        return is_array($data) ? $data : [];
    }

    private static function save(array $items)
    {
        Storage::put(self::STORE_PATH, json_encode(array_values($items), JSON_PRETTY_PRINT));
    }

    private static function loadNotes()
    {
        if (!Storage::exists(self::NOTES_PATH)) {
            return [];
        }
        $data = json_decode(Storage::get(self::NOTES_PATH), true);
        return is_array($data) ? $data : [];
    }

    private static function loadUpdates()
    {
        if (!Storage::exists(self::UPDATES_PATH)) {
            return [];
        }
        $data = json_decode(Storage::get(self::UPDATES_PATH), true);
        return is_array($data) ? $data : [];
    }

    private static function saveUpdates(array $items)
    {
        Storage::put(self::UPDATES_PATH, json_encode(array_values($items), JSON_PRETTY_PRINT));
    }

    /** Admins add an update for one employee. */
    public function addUpdate(Request $request)
    {
        if (!$this->isAdmin()) {
            abort(403, 'Only Jon and Sarah can add updates.');
        }
        $businessId = $request->session()->get('user.business_id') ?: auth()->user()->business_id;
        $store      = $this->currentStore($request);
        $employeeId = (int) $request->input('employee_id');
        $employee   = $this->employees($businessId, $store)->first(function ($u) use ($employeeId) {
            return (int) $u->id === $employeeId;
        });
        $text = mb_substr(trim((string) $request->input('text')), 0, 1000);
        if (!$employee || $text === '') {
            return redirect()->action('ManagerCheckinController@index', ['store' => $store])
                ->with('status', ['success' => 0, 'msg' => 'Pick the employee and type the update.']);
        }
        $me    = auth()->user();
        $items = self::loadUpdates();
        $items[] = [
            'id'            => uniqid('up_'),
            'business_id'   => (int) $businessId,
            'store'         => $store,
            'employee_id'   => $employeeId,
            'employee_name' => trim($employee->first_name . ' ' . $employee->last_name),
            'text'          => $text,
            'created_at'    => date('Y-m-d H:i:s'),
            'created_by'    => trim($me->first_name . ' ' . $me->last_name),
            'shared_at'     => null,
            'shared_by'     => null,
            'checkin_id'    => null,
        ];
        self::saveUpdates($items);

        return redirect()->to(url('/manager-checkins') . '?store=' . $store . '#ci-updates')
            ->with('status', ['success' => 1, 'msg' => 'Added an update for ' . trim($employee->first_name . ' ' . $employee->last_name) . '.']);
    }

    private static function loadOneOnOnes()
    {
        if (!Storage::exists(self::ONE_ON_ONES_PATH)) {
            return [];
        }
        $data = json_decode(Storage::get(self::ONE_ON_ONES_PATH), true);
        return is_array($data) ? $data : [];
    }

    /** Admins log one of Jon's 1:1s with a store's manager. */
    public function saveOneOnOne(Request $request)
    {
        if (!$this->isAdmin()) {
            abort(403, 'Only Jon and Sarah can log 1:1s.');
        }
        $businessId = $request->session()->get('user.business_id') ?: auth()->user()->business_id;
        $store      = $this->currentStore($request);
        $date       = (string) $request->input('date');
        $text       = mb_substr(trim((string) $request->input('text')), 0, 5000);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $text === '') {
            return redirect()->to(url('/manager-checkins') . '?store=' . $store . '#ci-1on1')
                ->with('status', ['success' => 0, 'msg' => 'Pick the date and write what you talked about.']);
        }
        $me    = auth()->user();
        $items = self::loadOneOnOnes();
        array_unshift($items, [
            'id'          => uniqid('oo_'),
            'business_id' => (int) $businessId,
            'store'       => $store,
            'date'        => $date,
            'text'        => $text,
            'created_by'  => trim($me->first_name . ' ' . $me->last_name),
            'created_at'  => date('Y-m-d H:i:s'),
        ]);
        Storage::put(self::ONE_ON_ONES_PATH, json_encode(array_values($items), JSON_PRETTY_PRINT));

        return redirect()->to(url('/manager-checkins') . '?store=' . $store . '#ci-1on1')
            ->with('status', ['success' => 1, 'msg' => 'Saved the 1:1 from ' . date('m/d/y', strtotime($date)) . '.']);
    }

    /** Admins delete a check-in (a test or a mistake); its shared updates go back to "To share". */
    public function deleteCheckin(Request $request)
    {
        if (!$this->isAdmin()) {
            abort(403);
        }
        $store = $this->currentStore($request);
        $id    = (string) $request->input('id');
        self::save(array_filter(self::load(), function ($r) use ($id) {
            return ($r['id'] ?? '') !== $id;
        }));
        $updates = self::loadUpdates();
        foreach ($updates as &$u) {
            if (($u['checkin_id'] ?? '') === $id) {
                $u['shared_at'] = null;
                $u['shared_by'] = null;
                $u['checkin_id'] = null;
            }
        }
        unset($u);
        self::saveUpdates($updates);

        return redirect()->to(url('/manager-checkins') . '?store=' . $store)
            ->with('status', ['success' => 1, 'msg' => 'Deleted the check-in.']);
    }

    /** Admins remove an update (added by mistake or no longer needed). */
    public function deleteUpdate(Request $request)
    {
        if (!$this->isAdmin()) {
            abort(403);
        }
        $store = $this->currentStore($request);
        $id    = (string) $request->input('id');
        $items = array_filter(self::loadUpdates(), function ($u) use ($id) {
            return ($u['id'] ?? '') !== $id;
        });
        self::saveUpdates($items);

        return redirect()->to(url('/manager-checkins') . '?store=' . $store . '#ci-updates')
            ->with('status', ['success' => 1, 'msg' => 'Removed the update.']);
    }

    /** Manager's home store (hw / pico) or null for admins and everyone else. */
    private static function managerHomeStore()
    {
        $key = ManagerChecklistController::currentManagerKey();
        return $key ? (self::HOME_STORE[$key] ?? null) : null;
    }

    /** Admins save Jon's notes for one store's manager. */
    public function saveNotes(Request $request)
    {
        if (!$this->isAdmin()) {
            abort(403, 'Only Jon and Sarah can edit these notes.');
        }
        $businessId = $request->session()->get('user.business_id') ?: auth()->user()->business_id;
        $store      = $this->currentStore($request);
        $me         = auth()->user();

        $notes = self::loadNotes();
        $notes[$businessId . ':' . $store] = [
            'text'       => mb_substr(trim((string) $request->input('notes')), 0, 20000),
            'updated_at' => date('Y-m-d H:i:s'),
            'updated_by' => trim($me->first_name . ' ' . $me->last_name),
        ];
        Storage::put(self::NOTES_PATH, json_encode($notes, JSON_PRETTY_PRINT));

        return redirect()->action('ManagerCheckinController@index', ['store' => $store])
            ->with('status', ['success' => 1, 'msg' => 'Saved notes for ' . self::STORES[$store] . '.']);
    }

    /** Store picked by the toggle; defaults to the manager's own store (Zakary = Pico, everyone else = Hollywood). */
    private function currentStore(Request $request)
    {
        $store = (string) $request->input('store');
        if (isset(self::STORES[$store])) {
            return $store;
        }
        return ManagerChecklistController::currentManagerKey() === 'zakary' ? 'pico' : 'hw';
    }

    /**
     * Active staff logins for the employee dropdown, limited to people with a
     * Sling shift at that store in the last 30 days or the synced weeks ahead
     * (sling_shifts.location_name). Falls back to everyone if Sling isn't synced.
     */
    private function employees($businessId, $store = null)
    {
        $ids = null;
        if ($store && Schema::hasTable('sling_shifts')) {
            $ids = DB::table('sling_shifts')
                ->where('event_type', 'shift')
                ->whereNotNull('erp_user_id')
                ->where('location_name', 'like', $store === 'pico' ? '%pico%' : '%hollywood%')
                ->whereDate('dtstart', '>=', date('Y-m-d', strtotime('-30 days')))
                ->distinct()
                ->pluck('erp_user_id')
                ->all();
            if (empty($ids)) {
                $ids = null;
            }
        }

        return DB::table('users')
            ->when($ids !== null, function ($q) use ($ids) {
                return $q->whereIn('id', $ids);
            })
            ->where('business_id', $businessId)
            ->where('status', 'active')
            ->where('allow_login', 1)
            ->where(function ($q) {
                $q->whereNull('user_type')->orWhere('user_type', 'user');
            })
            ->orderBy('first_name')
            ->select('id', 'first_name', 'last_name')
            ->get()
            ->filter(function ($u) use ($store) {
                $home = self::HOME_STORE[strtolower(trim((string) $u->first_name))] ?? null;
                if ($store && $home && $home !== $store) {
                    return false;
                }
                $words = preg_split('/[^a-z]+/', strtolower(trim($u->first_name . ' ' . $u->last_name)));
                return !array_intersect($words, self::EXCLUDE);
            })
            ->values();
    }

    /**
     * Open one-off tasks, projects, and things finished in the last 14 days
     * for each employee, keyed by user id, so the form can show them when the
     * manager picks someone. Repeating chores (daily/weekly repeats) are left
     * out: this is about their projects, not routine duties.
     */
    private function workFor($businessId, array $userIds)
    {
        $out = [];
        foreach ($userIds as $id) {
            $out[$id] = ['tasks' => [], 'projects' => [], 'done' => []];
        }
        if (empty($userIds)) {
            return $out;
        }
        $since = date('Y-m-d H:i:s', strtotime('-14 days'));

        if (Schema::hasTable('weekly_tasks') && Schema::hasTable('task_assignees')) {
            $rows = DB::table('weekly_tasks as t')
                ->join('task_assignees as a', 'a.task_id', '=', 't.id')
                ->where('t.business_id', $businessId)
                ->whereIn('a.user_id', $userIds)
                ->where('t.repeat_daily', 0)
                ->where('t.repeat_weekly', 0)
                ->whereNull('t.repeat_of')
                ->where(function ($q) use ($since) {
                    $q->where('t.status', '!=', 'complete')->orWhere('t.completed_at', '>=', $since);
                })
                ->orderBy('t.created_at', 'desc')
                ->select('a.user_id', 't.id', 't.title', 't.status')
                ->get();
            foreach ($rows as $r) {
                $item = ['title' => $r->title, 'status' => $r->status, 'url' => url('/tasks/' . $r->id . '/edit')];
                $out[$r->user_id][$r->status === 'complete' ? 'done' : 'tasks'][] = $item;
            }
        }

        if (Schema::hasTable('projects')) {
            foreach (['project_assignees', 'project_contributors'] as $pivot) {
                if (!Schema::hasTable($pivot)) {
                    continue;
                }
                $rows = DB::table('projects as p')
                    ->join($pivot . ' as a', 'a.project_id', '=', 'p.id')
                    ->where('p.business_id', $businessId)
                    ->whereIn('a.user_id', $userIds)
                    ->where(function ($q) use ($since) {
                        $q->where('p.status', '!=', 'complete')->orWhere('p.completed_at', '>=', $since);
                    })
                    ->select('a.user_id', 'p.id', 'p.title', 'p.status')
                    ->get();
                foreach ($rows as $r) {
                    $item = ['title' => $r->title, 'status' => $r->status, 'url' => url('/tasks/projects/' . $r->id . '/edit'), 'project' => true];
                    $bucket = $r->status === 'complete' ? 'done' : 'projects';
                    if (!in_array($item, $out[$r->user_id][$bucket], true)) {
                        $out[$r->user_id][$bucket][] = $item;
                    }
                }
            }
        }
        return $out;
    }

    /** ERP asks go to Sarah (she builds all ERP fixes); falls back to the employee. */
    private function erpOwnerId($businessId)
    {
        return DB::table('users')
            ->where('business_id', $businessId)
            ->whereRaw('LOWER(TRIM(first_name)) = ?', ['sarah'])
            ->where('status', 'active')
            ->value('id');
    }

    /**
     * Numbers for the person picked in the check-in form (Sarah 2026-12-06):
     * shifts this past week, items priced + their value, how many of the items
     * they ever priced have sold, items priced per shift, and the tasks they
     * finished in the last 2 weeks. Loaded by the form when an employee is picked.
     *
     * Shifts: time-clock punches (actual clock-ins) since the time clock went
     * live; before that the only record is Sling, so older shifts are the
     * scheduled Sling shifts. Items priced = products they created
     * (products.created_by, same as the shift goal "Products added & priced"),
     * value = sticker price (variations.sell_price_inc_tax).
     */
    public function stats(Request $request)
    {
        $this->guard();
        $businessId = $request->session()->get('user.business_id') ?: auth()->user()->business_id;
        $uid  = (int) $request->input('employee_id');
        $user = DB::table('users')->where('business_id', $businessId)->where('id', $uid)->first(['id', 'first_name', 'created_at']);
        if (!$user) {
            return response()->json(['error' => 'Unknown employee'], 404);
        }
        $now     = date('Y-m-d H:i:s');
        $weekAgo = date('Y-m-d H:i:s', strtotime('-7 days'));
        $twoWkAgo = date('Y-m-d H:i:s', strtotime('-14 days'));

        // ---- Shifts: punches (actual) + Sling (scheduled, used before the time clock)
        $locNames = DB::table('business_locations')->where('business_id', $businessId)->pluck('name', 'id')->all();
        $punches = Schema::hasTable('time_clock_punches') ? DB::table('time_clock_punches')
            ->where('business_id', $businessId)->where('user_id', $uid)->whereNull('voided_at')
            ->orderBy('clock_in_at')->get(['clock_in_at', 'clock_out_at', 'location_id']) : collect();
        $sling = Schema::hasTable('sling_shifts') ? DB::table('sling_shifts')
            ->where('event_type', 'shift')->where('erp_user_id', $uid)->where('dtstart', '<=', $now)
            ->orderBy('dtstart')->get(['dtstart', 'dtend', 'location_name']) : collect();
        $clockStart = $punches->count() ? substr($punches->first()->clock_in_at, 0, 10) : null;

        $shifts = [];
        foreach ($sling as $s) {
            if ($clockStart && substr($s->dtstart, 0, 10) >= $clockStart) {
                continue; // time clock covers these days
            }
            $shifts[] = ['start' => $s->dtstart, 'end' => $s->dtend ?: date('Y-m-d H:i:s', strtotime($s->dtstart) + 8 * 3600),
                'where' => (string) $s->location_name, 'source' => 'scheduled'];
        }
        foreach ($punches as $p) {
            $end = $p->clock_out_at ?: min($now, date('Y-m-d H:i:s', strtotime($p->clock_in_at) + 12 * 3600));
            $shifts[] = ['start' => $p->clock_in_at, 'end' => $end,
                'where' => $locNames[$p->location_id] ?? '', 'loc' => (int) $p->location_id, 'source' => 'clocked', 'open' => !$p->clock_out_at];
        }
        usort($shifts, function ($a, $b) { return strcmp($a['start'], $b['start']); });

        // ---- Items they priced (all time), bucketed into shifts
        // "Last 2 weeks" leaves out stock that is just scanned in, not priced
        // by hand (Sarah 2026-12-06): sealed vinyl / CD / cassettes (any
        // category or subcategory named "sealed") and Rockoff shirts/posters
        // (bought from the "Rock off" supplier, or "rock off" in the name).
        $rockoff = "EXISTS (SELECT 1 FROM purchase_lines xpl JOIN transactions xt ON xt.id = xpl.transaction_id"
            . " JOIN contacts xc ON xc.id = xt.contact_id WHERE xpl.product_id = p.id"
            . " AND (xc.name LIKE 'rock off%' OR xc.name LIKE 'rockoff%' OR xc.supplier_business_name LIKE 'rock off%' OR xc.supplier_business_name LIKE 'rockoff%'))";
        $excludedSql = "CASE WHEN COALESCE(c.name, '') LIKE '%sealed%' OR COALESCE(sc.name, '') LIKE '%sealed%'"
            . " OR p.name LIKE '%rock off%' OR p.name LIKE '%rockoff%' OR $rockoff THEN 1 ELSE 0 END";
        $items = DB::table('products as p')
            ->leftJoin('variations as v', function ($j) {
                $j->on('v.product_id', '=', 'p.id')->whereNull('v.deleted_at');
            })
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
            ->where('p.business_id', $businessId)->where('p.created_by', $uid)
            ->groupBy('p.id', 'p.created_at', 'p.name', 'c.name', 'sc.name')
            ->orderBy('p.created_at')
            ->select('p.id', 'p.created_at', DB::raw('COALESCE(SUM(v.sell_price_inc_tax), 0) as price'),
                DB::raw("CASE WHEN p.created_at >= " . DB::getPdo()->quote($twoWkAgo) . " THEN $excludedSql ELSE 0 END as excluded"))
            ->get();

        // Units + $ sold per product they priced (final sales, net of returns).
        $soldBy = DB::table('transaction_sell_lines as tsl')
            ->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->join('products as p', 'p.id', '=', 'tsl.product_id')
            ->where('p.business_id', $businessId)->where('p.created_by', $uid)
            ->where('t.type', 'sell')->where('t.status', 'final')
            ->whereRaw('tsl.quantity - COALESCE(tsl.quantity_returned, 0) > 0')
            ->groupBy('tsl.product_id')
            ->selectRaw('tsl.product_id, SUM(tsl.quantity - COALESCE(tsl.quantity_returned, 0)) as units,
                SUM((tsl.quantity - COALESCE(tsl.quantity_returned, 0)) * tsl.unit_price_inc_tax) as revenue')
            ->get()->keyBy('product_id');

        foreach ($shifts as &$s) {
            $s['items'] = 0;
            $s['value'] = 0.0;
            $s['items_x'] = 0; // without sealed / Rockoff
            $s['value_x'] = 0.0;
        }
        unset($s);
        $offShift = ['items' => 0, 'value' => 0.0];
        $week = ['items' => 0, 'value' => 0.0];
        $total = ['items' => 0, 'value' => 0.0];
        $two = ['items' => 0, 'value' => 0.0, 'excluded' => 0, 'sold_items' => 0, 'sold_units' => 0, 'sold_value' => 0.0];
        $sold = ['items' => 0, 'units' => 0, 'revenue' => 0.0];
        $i = 0;
        $n = count($shifts);
        foreach ($items as $it) {
            $t = (string) $it->created_at;
            $price = (float) $it->price;
            $total['items']++;
            $total['value'] += $price;
            if ($t >= $weekAgo) {
                $week['items']++;
                $week['value'] += $price;
            }
            $sl = $soldBy[$it->id] ?? null;
            if ($sl) {
                $sold['items']++;
                $sold['units'] += (int) $sl->units;
                $sold['revenue'] += (float) $sl->revenue;
            }
            if ($t >= $twoWkAgo) {
                if ($it->excluded) {
                    $two['excluded']++;
                } else {
                    $two['items']++;
                    $two['value'] += $price;
                    if ($sl) {
                        $two['sold_items']++;
                        $two['sold_units'] += (int) $sl->units;
                        $two['sold_value'] += (float) $sl->revenue;
                    }
                }
            }
            // Shifts and items are both sorted by time: walk forward.
            while ($i < $n && $shifts[$i]['end'] < $t) {
                $i++;
            }
            // 30 min grace either side for clocking late / pricing after clock-out.
            $hit = null;
            for ($k = max(0, $i - 1); $k < min($n, $i + 2); $k++) {
                $a = date('Y-m-d H:i:s', strtotime($shifts[$k]['start']) - 1800);
                $b = date('Y-m-d H:i:s', strtotime($shifts[$k]['end']) + 1800);
                if ($t >= $a && $t <= $b) {
                    $hit = $k;
                    break;
                }
            }
            if ($hit === null) {
                $offShift['items']++;
                $offShift['value'] += $price;
            } else {
                $shifts[$hit]['items']++;
                $shifts[$hit]['value'] += $price;
                if (!$it->excluded) {
                    $shifts[$hit]['items_x']++;
                    $shifts[$hit]['value_x'] += $price;
                }
            }
        }

        // ---- Tasks they finished in the last 2 weeks (chores included)
        $tasks = collect();
        if (Schema::hasTable('weekly_tasks')) {
            $tasks = DB::table('weekly_tasks')
                ->where('business_id', $businessId)->where('completed_by', $uid)
                ->where('status', 'complete')
                ->where('completed_at', '>=', date('Y-m-d H:i:s', strtotime('-14 days')))
                ->orderBy('completed_at', 'desc')
                ->get(['id', 'title', 'completed_at', 'repeat_of']);
        }
        $taskGroups = [];
        foreach ($tasks as $tk) {
            $key = mb_strtolower(trim($tk->title));
            if (!isset($taskGroups[$key])) {
                $taskGroups[$key] = ['title' => $tk->title, 'times' => 0, 'last' => $tk->completed_at,
                    'url' => url('/tasks/' . ($tk->repeat_of ?: $tk->id) . '/edit')];
            }
            $taskGroups[$key]['times']++;
        }

        $twoShifts = array_values(array_filter($shifts, function ($s) use ($twoWkAgo) { return $s['start'] >= $twoWkAgo; }));
        $twoInShifts = array_sum(array_column($twoShifts, 'items_x'));
        $weekShifts = array_values(array_filter($shifts, function ($s) use ($weekAgo) { return $s['start'] >= $weekAgo; }));
        $scheduledWeek = $sling->filter(function ($s) use ($weekAgo) { return $s->dtstart >= $weekAgo; })->count();
        $totalShifts = count($shifts);
        $firstDay = $shifts ? substr($shifts[0]['start'], 0, 10) : ($items->count() ? substr($items->first()->created_at, 0, 10) : null);

        $fmtShift = function ($s) use ($twoWkAgo, $weekAgo) {
            return ['date' => date('D m/d/y', strtotime($s['start'])),
                'hours' => round((strtotime($s['end']) - strtotime($s['start'])) / 3600, 1),
                'where' => preg_replace('/^nivessa\s*/i', '', $s['where']),
                'source' => $s['source'], 'open' => !empty($s['open']),
                'items' => $s['items'], 'value' => round($s['value'], 2),
                'items_x' => $s['items_x'], 'value_x' => round($s['value_x'], 2), 'recent' => $s['start'] >= $twoWkAgo, 'week' => $s['start'] >= $weekAgo];
        };

        $compare = null;
        try {
            $compare = $this->weekVsLast($businessId, $uid, $shifts);
        } catch (\Throwable $e) {
            \Log::warning('Check-in week vs last failed: ' . $e->getMessage());
        }

        return response()->json([
            'name'       => $user->first_name,
            'compare'    => $compare,
            'first_day'  => $firstDay ? date('m/d/y', strtotime($firstDay)) : null,
            'clock_start' => $clockStart ? date('m/d/y', strtotime($clockStart)) : null,
            'week' => [
                'clocked'   => count(array_filter($weekShifts, function ($s) { return $s['source'] === 'clocked'; })),
                'scheduled' => $scheduledWeek,
                'shifts'    => count($weekShifts),
                'items'     => $week['items'],
                'value'     => round($week['value'], 2),
            ],
            'two_weeks' => [
                'clocked'    => count(array_filter($twoShifts, function ($s) { return $s['source'] === 'clocked'; })),
                'scheduled'  => $sling->filter(function ($s) use ($twoWkAgo) { return $s->dtstart >= $twoWkAgo; })->count(),
                'shifts'     => count($twoShifts),
                'items'      => $two['items'],
                'value'      => round($two['value'], 2),
                'excluded'   => $two['excluded'],
                'sold_items' => $two['sold_items'],
                'sold_units' => $two['sold_units'],
                'sold_value' => round($two['sold_value'], 2),
                'per_shift'  => count($twoShifts) ? round($twoInShifts / count($twoShifts), 1) : null,
            ],
            'all' => [
                'shifts'     => $totalShifts,
                'clocked'    => count(array_filter($shifts, function ($s) { return $s['source'] === 'clocked'; })),
                'items'      => $total['items'],
                'value'      => round($total['value'], 2),
                'sold_items' => $sold['items'],
                'sold_units' => $sold['units'],
                'sold_value' => round($sold['revenue'], 2),
                'per_shift'  => $totalShifts ? round(($total['items'] - $offShift['items']) / $totalShifts, 1) : null,
                'off_shift'  => $offShift['items'],
            ],
            'shifts' => array_map($fmtShift, array_reverse($shifts)),
            'tasks'  => ['count' => $tasks->count(), 'list' => array_values($taskGroups)],
            'sections' => self::sectionsFor($businessId, $uid),
        ]);
    }

    /**
     * One person's last 7 days next to the 7 days before (Sarah 2026-12-23):
     * the same numbers as their end-of-shift summary, items priced per
     * section, each shift, and the notes they wrote when they ended a shift.
     *
     * Sales = register sales they rang up (tax included, no Whatnot, no
     * imported sales). "Store sold" = everything rung up at that store while
     * they were clocked in. Priced = products they created; put out = labels
     * they printed.
     */
    private function weekVsLast($businessId, $uid, array $shifts)
    {
        $now = date('Y-m-d H:i:s');
        $d7  = date('Y-m-d H:i:s', strtotime('-7 days'));
        $d14 = date('Y-m-d H:i:s', strtotime('-14 days'));
        $blank = ['shifts' => 0, 'hours' => 0.0, 'sales' => 0.0, 'sales_count' => 0, 'store_sales' => 0.0,
            'items' => 0, 'value' => 0.0, 'put_out' => 0, 'put_out_value' => 0.0, 'sold_theirs' => 0, 'sold_theirs_amt' => 0.0,
            'buys' => 0, 'buys_paid' => 0.0, 'customers' => 0, 'tasks' => 0];
        $w = ['now' => $blank, 'prev' => $blank];
        $wk = function ($t) use ($d7) {
            return (string) $t >= $d7 ? 'now' : 'prev';
        };

        // Register sales, theirs and the whole store's.
        $register = function () use ($businessId) {
            return DB::table('transactions')->where('business_id', $businessId)
                ->where('type', 'sell')->where('status', 'final')->whereNull('import_source')
                ->where(function ($q) {
                    $q->where('is_whatnot', 0)->orWhereNull('is_whatnot');
                });
        };
        $mine = $register()->where('created_by', $uid)->whereBetween('transaction_date', [$d14, $now])
            ->get(['transaction_date', 'final_total']);
        foreach ($mine as $t) {
            $k = $wk($t->transaction_date);
            $w[$k]['sales'] += (float) $t->final_total;
            $w[$k]['sales_count']++;
        }

        $rows = [];
        foreach ($shifts as $s) {
            $hours = max(0, (strtotime($s['end']) - strtotime($s['start'])) / 3600);
            // Under 6 minutes with nothing priced = a clock-in by mistake.
            if ($s['start'] < $d14 || ($hours < 0.1 && empty($s['open']) && !$s['items'])) {
                continue;
            }
            $k = $wk($s['start']);
            $rang = 0.0;
            foreach ($mine as $t) {
                if ($t->transaction_date >= $s['start'] && $t->transaction_date <= $s['end']) {
                    $rang += (float) $t->final_total;
                }
            }
            $store = empty($s['loc']) ? null : (float) $register()->where('location_id', $s['loc'])
                ->whereBetween('transaction_date', [$s['start'], $s['end']])->sum('final_total');
            $w[$k]['shifts']++;
            $w[$k]['hours'] += $hours;
            $w[$k]['store_sales'] += (float) $store;
            $rows[] = ['week' => $k, 'date' => date('D m/d/y', strtotime($s['start'])), 'hours' => round($hours, 1),
                'where' => preg_replace('/^nivessa\s*/i', '', $s['where']), 'open' => !empty($s['open']), 'source' => $s['source'],
                'sales' => round($rang, 2), 'store_sales' => $store === null ? null : round($store, 2),
                'items' => $s['items'], 'value' => round($s['value'], 2)];
        }

        // Items priced, by section (format > genre).
        $sections = [];
        $priced = DB::table('products as p')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('categories as sc', 'sc.id', '=', 'p.sub_category_id')
            ->where('p.business_id', $businessId)->where('p.created_by', $uid)->whereBetween('p.created_at', [$d14, $now])
            ->select('p.id', 'p.created_at', 'c.name as cat', 'sc.name as sub',
                DB::raw('(SELECT COALESCE(SUM(v.sell_price_inc_tax), 0) FROM variations v WHERE v.product_id = p.id AND v.deleted_at IS NULL) as price'))
            ->get();
        foreach ($priced as $p) {
            $k = $wk($p->created_at);
            $w[$k]['items']++;
            $w[$k]['value'] += (float) $p->price;
            $name = trim((string) $p->cat) === '' ? 'No category' : trim($p->cat) . (trim((string) $p->sub) === '' ? '' : ' > ' . trim($p->sub));
            if (!isset($sections[$name])) {
                $sections[$name] = ['name' => $name, 'now' => 0, 'prev' => 0, 'value' => 0.0, 'value_prev' => 0.0];
            }
            $sections[$name][$k]++;
            $sections[$name][$k === 'now' ? 'value' : 'value_prev'] += (float) $p->price;
        }
        $sections = array_values($sections);
        usort($sections, function ($a, $b) {
            return [$b['now'], $b['prev']] <=> [$a['now'], $a['prev']];
        });

        // Labels printed = put out. Same bad-price guard as the shift summary.
        foreach (DB::table('activity_log')->where('description', 'labels_printed')->where('business_id', $businessId)
            ->where('causer_id', $uid)->whereBetween('created_at', [$d14, $now])->get(['created_at', 'properties']) as $r) {
            $d = json_decode($r->properties, true) ?: [];
            $qty = (int) ($d['qty'] ?? 0);
            $val = (float) ($d['value'] ?? 0);
            $k = $wk($r->created_at);
            $w[$k]['put_out'] += $qty;
            $w[$k]['put_out_value'] += $val > 100000 * max(1, $qty) ? 0 : $val;
        }

        // Items they priced (any time) that sold in each week, returns off.
        $net = '(tsl.quantity - COALESCE(tsl.quantity_returned, 0))';
        foreach (DB::table('transaction_sell_lines as tsl')->join('transactions as t', 't.id', '=', 'tsl.transaction_id')
            ->join('products as p', 'p.id', '=', 'tsl.product_id')
            ->where('t.business_id', $businessId)->where('t.type', 'sell')->where('t.status', 'final')
            ->whereBetween('t.transaction_date', [$d14, $now])->where('p.created_by', $uid)
            ->selectRaw("CASE WHEN t.transaction_date >= ? THEN 'now' ELSE 'prev' END as wk, SUM($net) as units, SUM($net * tsl.unit_price_inc_tax) as amt", [$d7])
            ->groupBy('wk')->get() as $r) {
            $w[$r->wk]['sold_theirs'] = (int) round((float) $r->units);
            $w[$r->wk]['sold_theirs_amt'] = (float) $r->amt;
        }

        if (Schema::hasTable('buy_customer_offers')) {
            foreach (DB::table('buy_customer_offers')->where('business_id', $businessId)->where('created_by', $uid)
                ->where('status', 'accepted')->whereBetween('accepted_at', [$d14, $now])
                ->get(['accepted_at', 'payout_type', 'final_offer_cash', 'final_offer_credit']) as $r) {
                $k = $wk($r->accepted_at);
                $w[$k]['buys']++;
                $w[$k]['buys_paid'] += (float) ($r->payout_type === 'store_credit' ? $r->final_offer_credit : $r->final_offer_cash);
            }
        }
        foreach (DB::table('contacts')->where('business_id', $businessId)->where('created_by', $uid)
            ->whereIn('type', ['customer', 'both'])->whereBetween('created_at', [$d14, $now])->pluck('created_at') as $t) {
            $w[$wk($t)]['customers']++;
        }
        if (Schema::hasTable('weekly_tasks')) {
            foreach (DB::table('weekly_tasks')->where('business_id', $businessId)->where('completed_by', $uid)
                ->where('status', 'complete')->whereBetween('completed_at', [$d14, $now])->pluck('completed_at') as $t) {
                $w[$wk($t)]['tasks']++;
            }
        }
        foreach ($w as &$x) {
            foreach ($x as &$v) {
                $v = is_float($v) ? round($v, 2) : $v;
            }
            unset($v);
        }
        unset($x);

        return $w + ['sections' => $sections, 'shifts' => array_reverse($rows), 'notes' => $this->shiftNotesFor($businessId, $uid, $d14, $d7),
            'from' => date('m/d/y', strtotime($d7)), 'prev_from' => date('m/d/y', strtotime($d14))];
    }

    /**
     * What they wrote at the end of their shifts (the #shift-notes posts),
     * newest first. Read from the saved copies in storage/app/shift-notes:
     * register-<register id>-*.json (close register) and endshift-<user
     * id>-*.json (End Shift).
     */
    private function shiftNotesFor($businessId, $uid, $from, $weekFrom)
    {
        $files = [];
        $registerIds = [];
        for ($i = 0; $i <= 14; $i++) {
            foreach (glob(storage_path('app/shift-notes/' . date('Y-m-d', strtotime('-' . $i . ' days'))) . '/*.json') ?: [] as $f) {
                if (preg_match('/^(register|endshift)-(\d+)-/', basename($f), $m)) {
                    $files[] = [$f, $m[1], (int) $m[2]];
                    if ($m[1] === 'register') {
                        $registerIds[] = (int) $m[2];
                    }
                }
            }
        }
        $theirs = $registerIds ? DB::table('cash_registers')->where('business_id', $businessId)->where('user_id', $uid)
            ->whereIn('id', $registerIds)->pluck('id')->map(function ($id) { return (int) $id; })->all() : [];
        $out = [];
        foreach ($files as $f) {
            if ($f[1] === 'register' ? !in_array($f[2], $theirs, true) : $f[2] !== (int) $uid) {
                continue;
            }
            $d = json_decode((string) @file_get_contents($f[0]), true);
            $note = trim((string) ($d['note'] ?? ''));
            $at = (string) ($d['shift_end'] ?? '');
            if ($note === '' || $at < $from) {
                continue;
            }
            $out[$at . '|' . $note] = ['at' => $at, 'date' => date('D m/d/y', strtotime($at)), 'week' => $at >= $weekFrom ? 'now' : 'prev', 'text' => mb_substr($note, 0, 1500)];
        }
        krsort($out);
        return array_values($out);
    }

    /**
     * What this person typed in #hollywood, #pico and #shipping in the last
     * 14 days, through the website's Slack bot. Loaded after the numbers so a
     * slow Slack never holds the form up.
     */
    public function slackPosts(Request $request)
    {
        $this->guard();
        $businessId = $request->session()->get('user.business_id') ?: auth()->user()->business_id;
        $uid = (int) $request->input('employee_id');
        if (!DB::table('users')->where('business_id', $businessId)->where('id', $uid)->exists()) {
            return response()->json(['error' => 'Unknown employee'], 404);
        }
        $slackId = \App\Services\TimeClockService::slackIds((int) $businessId)[$uid] ?? '';
        if ($slackId === '') {
            return response()->json(['status' => 'no_id', 'posts' => []]);
        }
        $resp = app(WebsiteOrdersController::class)->bridgeGet('/erp/slack-user-posts?user=' . urlencode($slackId), 20);
        if (($resp['success'] ?? false) !== true) {
            \Log::warning('Check-in Slack posts failed: ' . ($resp['error'] ?? $resp['message'] ?? 'no answer'));
            return response()->json(['status' => 'failed', 'posts' => []]);
        }
        $posts = array_map(function ($p) {
            $t = strtotime((string) ($p['at'] ?? ''));
            return ['date' => date('D m/d/y', $t), 'week' => $t >= strtotime('-7 days') ? 'now' : 'prev', 'channel' => (string) ($p['channel'] ?? ''),
                'text' => (string) ($p['text'] ?? ''), 'files' => (int) ($p['files'] ?? 0), 'url' => (string) ($p['url'] ?? '')];
        }, (array) ($resp['data'] ?? []));
        return response()->json(['status' => 'ok', 'posts' => $posts]);
    }

    /** The store sections this person is on, with how each is doing and what it needs. */
    public static function sectionsFor($businessId, $uid)
    {
        $out = [];
        $options = null;
        foreach (StoreSections::forEmployee($businessId, $uid) as $sec) {
            if ($options === null) {
                $options = StoreSections::categoryOptions($businessId);
            }
            try {
                $stats = StoreSections::stats($businessId, $sec);
            } catch (\Throwable $e) {
                \Log::warning('Check-in section stats failed: ' . $e->getMessage());
                $stats = null;
            }
            try {
                $week = StoreSections::sectionWeek($businessId, $sec);
            } catch (\Throwable $e) {
                \Log::warning('Section week failed: ' . $e->getMessage());
                $week = null;
            }
            $out[] = [
                'name'  => $sec['name'],
                'week'  => $week,
                'store' => StoreSections::storeKey($sec['store'] ?? '') === 'pico' ? 'Pico' : 'Hollywood',
                'what'  => StoreSections::rulesLabel((array) $sec['rules'], $options),
                'stats' => $stats,
            ];
        }
        return $out;
    }

    /**
     * Discogs orders cancelled + website orders with a Can't Find line, last 7
     * days vs the 7 before, for one store ('pico' / 'hw' / 'hollywood'), from
     * the website's /erp/order-misses. Cached 15 min; a failed call 2 min.
     */
    public static function orderMisses($store)
    {
        try {
            $all = \Cache::get('checkin_order_misses');
            if ($all === null) {
                $resp = app(WebsiteOrdersController::class)->bridgePost('/erp/order-misses', [], 8);
                $ok = ($resp['success'] ?? false) === true;
                $all = $ok ? (array) ($resp['data'] ?? []) : false;
                \Cache::put('checkin_order_misses', $all, $ok ? 900 : 120);
            }
            if (!is_array($all)) {
                return null;
            }
            $out = ($all[StoreSections::storeKey($store)] ?? []) + [
                'discogs_cancelled' => 0, 'discogs_cancelled_prev' => 0, 'cant_find' => 0, 'cant_find_prev' => 0,
                'discogs_reasons' => [], 'discogs_list' => [], 'cant_find_list' => []];
            $out['other'] = $all['other'] ?? null;
            return $out;
        } catch (\Throwable $e) {
            \Log::warning('Order misses failed: ' . $e->getMessage());
            return null;
        }
    }

    public function index(Request $request)
    {
        $this->guard();

        $businessId = $request->session()->get('user.business_id') ?: auth()->user()->business_id;
        $isAdmin    = $this->isAdmin();

        $rows = array_filter(self::load(), function ($r) use ($businessId, $isAdmin) {
            if ((int) ($r['business_id'] ?? 0) !== (int) $businessId) {
                return false;
            }
            return $isAdmin || (int) ($r['manager_id'] ?? 0) === (int) auth()->id();
        });

        $store = $this->currentStore($request);
        $rows  = array_filter($rows, function ($r) use ($store) {
            return ($r['store'] ?? $store) === $store;
        });

        $filterEmployee = (int) $request->input('employee_id');
        if ($filterEmployee) {
            $rows = array_filter($rows, function ($r) use ($filterEmployee) {
                return (int) ($r['employee_id'] ?? 0) === $filterEmployee;
            });
        }

        $employees = $this->employees($businessId, $store);

        // Per-employee updates for this store: open ones by employee id (shown
        // in the form when that person is picked) and the full list for the card.
        $updates = array_values(array_filter(self::loadUpdates(), function ($u) use ($businessId, $store) {
            return (int) ($u['business_id'] ?? 0) === (int) $businessId && ($u['store'] ?? '') === $store;
        }));
        $openUpdates = [];
        foreach ($updates as $u) {
            if (empty($u['shared_at'])) {
                $openUpdates[$u['employee_id']][] = ['id' => $u['id'], 'text' => $u['text']];
            }
        }
        $sharedByCheckin = [];
        foreach ($updates as $u) {
            if (!empty($u['checkin_id'])) {
                $sharedByCheckin[$u['checkin_id']][] = $u['text'];
            }
        }

        // A manager only sees the notes for his own store.
        $showNotes = $isAdmin || self::managerHomeStore() === $store;
        $jonNotes  = $showNotes ? (self::loadNotes()[$businessId . ':' . $store] ?? null) : null;
        $oneOnOnes = $showNotes ? array_values(array_filter(self::loadOneOnOnes(), function ($o) use ($businessId, $store) {
            return (int) ($o['business_id'] ?? 0) === (int) $businessId && ($o['store'] ?? '') === $store;
        })) : [];
        usort($oneOnOnes, function ($a, $b) { return strcmp($b['date'], $a['date']); });

        // Items the whole store added to the ERP (Sarah 2026-12-07): last 7
        // days vs the 7 days before the last check-in day, plus 8 weeks.
        $storeAdded = null;
        try {
            $storeAdded = StoreSections::storeAdded($businessId, $store);
            $lastDay = null;
            foreach (self::load() as $r) {
                if ((int) ($r['business_id'] ?? 0) === (int) $businessId && ($r['store'] ?? '') === $store
                    && ($r['date'] ?? '') < date('Y-m-d') && ($r['date'] ?? '') > (string) $lastDay) {
                    $lastDay = $r['date'];
                }
            }
            if ($storeAdded && $lastDay) {
                $storeAdded['last_checkin'] = [
                    'date'  => $lastDay,
                    'items' => StoreSections::addedWeekEnding($businessId, $store, $lastDay),
                ];
            }
        } catch (\Throwable $e) {
            \Log::warning('Check-in store added failed: ' . $e->getMessage());
        }

        // Store sales this week vs last, by format, and per-section barcoded
        // vs sold (Sarah 2026-12-14).
        $storeWeek = null;
        try {
            $storeWeek = StoreSections::storeWeek($businessId, $store);
        } catch (\Throwable $e) {
            \Log::warning('Check-in store week failed: ' . $e->getMessage());
        }

        $orderMisses = self::orderMisses($store);

        return view('manager_checkin.index', [
            'employees'      => $employees,
            'work'           => $this->workFor($businessId, $employees->pluck('id')->all()),
            'erpOwnerId'     => $this->erpOwnerId($businessId),
            'rows'           => array_values($rows),
            'isAdmin'        => $isAdmin,
            'store'          => $store,
            'stores'         => self::STORES,
            'filterEmployee' => $filterEmployee,
            'ratings'        => self::RATINGS,
            'questions'      => self::QUESTIONS,
            'showNotes'      => $showNotes,
            'jonNotes'       => $jonNotes,
            'notesManager'   => $store === 'pico' ? 'Zak' : 'Luis',
            'updates'        => $updates,
            'oneOnOnes'      => $oneOnOnes,
            'oneOnOneTime'   => self::ONE_ON_ONE_TIME[$store] ?? '',
            'openUpdates'    => $openUpdates,
            'sharedByCheckin' => $sharedByCheckin,
            'storeAdded'     => $storeAdded,
            'storeWeek'      => $storeWeek,
            'orderMisses'    => $orderMisses,
        ]);
    }

    public function store(Request $request)
    {
        $this->guard();

        $businessId = $request->session()->get('user.business_id') ?: auth()->user()->business_id;
        $store      = $this->currentStore($request);
        $employeeId = (int) $request->input('employee_id');
        $employee   = $this->employees($businessId, $store)->first(function ($u) use ($employeeId) {
            return (int) $u->id === $employeeId;
        });
        $rating     = (string) $request->input('rating');
        $date       = (string) $request->input('date');

        if (!$employee || !isset(self::RATINGS[$rating]) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return redirect()->action('ManagerCheckinController@index', ['store' => $store])
                ->withInput()
                ->with('status', ['success' => 0, 'msg' => 'Pick the employee, date and how they are doing.']);
        }

        $me    = auth()->user();
        $entry = [
            'id'            => uniqid('ci_'),
            'business_id'   => (int) $businessId,
            'store'         => $store,
            'date'          => $date,
            'employee_id'   => $employeeId,
            'employee_name' => trim($employee->first_name . ' ' . $employee->last_name),
            'manager_id'    => (int) $me->id,
            'manager_name'  => trim($me->first_name . ' ' . $me->last_name),
            'rating'        => $rating,
            'created_at'    => date('Y-m-d H:i:s'),
        ];
        foreach (array_keys(self::QUESTIONS) as $key) {
            $entry[$key] = mb_substr(trim((string) $request->input($key)), 0, 2000);
        }
        // Snapshot: items the whole store added in the 7 days up to this check-in.
        try {
            $entry['store_added_7d'] = StoreSections::addedWeekEnding($businessId, $store, $date);
        } catch (\Throwable $e) {
            $entry['store_added_7d'] = null;
        }

        $items = self::load();
        array_unshift($items, $entry);
        self::save($items);

        // Updates the manager ticked as shared with this person.
        $told = array_map('strval', (array) $request->input('told', []));
        if ($told) {
            $updates = self::loadUpdates();
            foreach ($updates as &$u) {
                if (in_array($u['id'] ?? '', $told, true) && (int) ($u['employee_id'] ?? 0) === $employeeId && empty($u['shared_at'])) {
                    $u['shared_at']  = date('Y-m-d H:i:s');
                    $u['shared_by']  = $entry['manager_name'];
                    $u['checkin_id'] = $entry['id'];
                }
            }
            unset($u);
            self::saveUpdates($updates);
        }

        return redirect()->action('ManagerCheckinController@index', ['store' => $store])
            ->with('status', ['success' => 1, 'msg' => 'Saved check-in for ' . $entry['employee_name'] . '.']);
    }
}
