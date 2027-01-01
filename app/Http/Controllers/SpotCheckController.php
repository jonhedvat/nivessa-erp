<?php

namespace App\Http\Controllers;

use App\Utils\SpotChecks;
use App\Utils\StoreSections;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Section Standards, first called Spot Checks (Sarah 2026-12-31). Store managers grade their own store's
 * sections, admins and owners either store. Everyone else only ever sees the
 * results for sections they are on.
 */
class SpotCheckController extends Controller
{
    private function businessId(Request $request)
    {
        return (int) $request->session()->get('user.business_id');
    }

    /** The store being looked at: a manager's own, or the one an admin picked. */
    private function storeKey(Request $request)
    {
        if (!StoreManagerDashboardController::canView()) {
            abort(403, 'Only store managers can grade sections.');
        }
        $store = StoreManagerDashboardController::managerStore() ?: (string) $request->input('store', 'hollywood');
        return isset(StoreManagerDashboardController::STORES[$store]) ? $store : 'hollywood';
    }

    /** One section of that store, as saved on the Manager Dashboard. */
    private function section(Request $request, $store)
    {
        foreach (StoreSections::forStore($this->businessId($request), $store) as $s) {
            if ($s['id'] === (string) $request->input('section')) {
                return $s;
            }
        }
        abort(404, 'That section no longer exists.');
    }

    /** Old /spot-checks links go to the same page at the new address. */
    public function moved(Request $request, $page = '')
    {
        $query = $request->getQueryString();
        return redirect('/section-standards' . ($page !== '' ? '/' . $page : '') . ($query ? '?' . $query : ''));
    }

    /** Managers: what is due, by person and by section, and recent checks. */
    public function index(Request $request)
    {
        if (!StoreManagerDashboardController::canView()) {
            return $this->mine($request);
        }
        $biz = $this->businessId($request);
        $store = $this->storeKey($request);
        $sections = SpotChecks::sections($biz, $store);

        $ids = [];
        foreach ($sections as $s) {
            $ids = array_merge($ids, $s['people']);
        }
        $names = SpotChecks::names($biz, array_values(array_unique($ids)));
        $people = [];
        foreach ($names as $uid => $name) {
            $theirs = array_values(array_filter($sections, function ($s) use ($uid) {
                return in_array($uid, $s['people'], true);
            }));
            $scores = [];
            foreach ($theirs as $s) {
                if ($s['last']) {
                    $scores[] = $s['last']->avg;
                }
            }
            $people[] = [
                'id' => $uid, 'name' => $name, 'sections' => $theirs,
                'due' => count(array_filter($theirs, function ($s) { return $s['due']; })),
                'avg' => $scores ? round(array_sum($scores) / count($scores), 1) : null,
            ];
        }
        $recent = SpotChecks::load(DB::table('spot_checks')->where('business_id', $biz)->where('store', $store)
            ->whereNull('deleted_at')->orderByDesc('id')->limit(40)->pluck('id')->all());

        return view('spot_checks.index', [
            'store' => $store,
            'stores' => StoreManagerDashboardController::STORES,
            'canSwitch' => StoreManagerDashboardController::managerStore() === null,
            'canSchedule' => StoreManagerDashboardController::isOwnerOrAdmin(),
            'weeks' => SpotChecks::weeks(),
            'sections' => $sections, 'people' => $people, 'names' => $names, 'recent' => $recent,
        ]);
    }

    /** The grading form: one section, or every section a person is on. */
    public function grade(Request $request)
    {
        $biz = $this->businessId($request);
        $store = $this->storeKey($request);
        $all = SpotChecks::sections($biz, $store);
        $person = (int) $request->query('person');
        $sectionId = (string) $request->query('section', '');
        $sections = array_values(array_filter($all, function ($s) use ($person, $sectionId) {
            return $person ? in_array($person, $s['people'], true) : $s['id'] === $sectionId;
        }));
        if (!$sections) {
            return redirect('/section-standards?store=' . $store)->with('status', ['success' => 0, 'msg' => 'There are no sections to check there.']);
        }
        // Due ones first, so the manager starts where it matters.
        usort($sections, function ($a, $b) { return $b['due'] <=> $a['due'] ?: strcasecmp($a['name'], $b['name']); });
        $ids = [];
        foreach ($sections as $s) {
            $ids = array_merge($ids, $s['people']);
        }
        $names = SpotChecks::names($biz, array_values(array_unique($ids)));
        return view('spot_checks.grade', [
            'store' => $store,
            'storeLabel' => StoreManagerDashboardController::STORES[$store],
            'title' => $person ? ($names[$person] ?? 'Sections') : $sections[0]['name'],
            'byPerson' => (bool) $person,
            'sections' => $sections, 'names' => $names,
            'options' => StoreSections::categoryOptions($biz),
        ]);
    }

    /** Save one section (the form saves section by section, so nothing is lost walking the floor). */
    public function store(Request $request)
    {
        $biz = $this->businessId($request);
        $store = $this->storeKey($request);
        $section = $this->section($request, $store);

        $data = [];
        $missing = [];
        foreach (SpotChecks::SCORES as $k => $info) {
            $v = (string) $request->input($k);
            if (!ctype_digit($v) || (int) $v < 1 || (int) $v > 10) {
                $missing[] = $info[0];
            }
            $data[$k] = (int) $v;
        }
        $barcoded = (string) $request->input('barcoded');
        if (!in_array($barcoded, ['0', '1'], true)) {
            $missing[] = 'Barcoded';
        }
        $data['barcoded'] = (int) $barcoded;
        $data['fullness'] = (string) $request->input('fullness');
        if (!isset(SpotChecks::FULLNESS[$data['fullness']])) {
            $missing[] = 'Too full or lack of product';
        }
        if ($missing) {
            return response()->json(['success' => false, 'msg' => 'Still to grade: ' . implode(', ', $missing) . '.'], 422);
        }
        $notes = [];
        foreach (array_merge(array_keys(SpotChecks::SCORES), ['barcoded', 'fullness']) as $k) {
            $t = mb_substr(trim((string) $request->input('note_' . $k)), 0, 500);
            if ($t !== '') {
                $notes[$k] = $t;
            }
        }
        $data['notes'] = $notes ? json_encode($notes) : null;
        $comment = mb_substr(trim((string) $request->input('comment')), 0, 2000);
        $data['comment'] = $comment !== '' ? $comment : null;

        $id = (int) $request->input('id') ?: null;
        if ($id && !DB::table('spot_checks')->where('id', $id)->where('business_id', $biz)->where('store', $store)
            ->where('section_id', $section['id'])->whereNull('deleted_at')->exists()) {
            return response()->json(['success' => false, 'msg' => 'That check was removed. Reload the page to start again.'], 422);
        }
        $id = SpotChecks::save($biz, $store, $section, $data, auth()->id(), $id);
        $told = SpotChecks::names($biz, array_map('intval', (array) ($section['employee_ids'] ?? [])));
        return response()->json(['success' => true, 'id' => $id, 'told' => array_values($told)]);
    }

    /** What a good section looks like. */
    public function requirements(Request $request)
    {
        $store = $this->storeKey($request);
        $section = $this->section($request, $store);
        $text = mb_substr(trim((string) $request->input('requirements')), 0, 2000);
        StoreSections::setRequirements($this->businessId($request), $section['id'], $text);
        return response()->json(['success' => true, 'requirements' => $text]);
    }

    /** How often sections are checked. */
    public function schedule(Request $request)
    {
        if (!StoreManagerDashboardController::isOwnerOrAdmin()) {
            abort(403);
        }
        $weeks = (int) $request->input('weeks');
        if (in_array($weeks, SpotChecks::WEEK_CHOICES, true)) {
            SpotChecks::setWeeks($weeks);
        }
        return redirect('/section-standards?store=' . $this->storeKey($request))
            ->with('status', ['success' => 1, 'msg' => 'Sections are now due every ' . ($weeks === 1 ? 'week.' : SpotChecks::weeks() . ' weeks.')]);
    }

    /** Remove a check made by mistake. The row is kept, hidden. */
    public function destroy(Request $request, $id)
    {
        $store = $this->storeKey($request);
        $n = DB::table('spot_checks')->where('id', (int) $id)->where('business_id', $this->businessId($request))
            ->where('store', $store)->whereNull('deleted_at')->update(['deleted_at' => Carbon::now()->toDateTimeString()]);
        return redirect('/section-standards?store=' . $store)
            ->with('status', ['success' => $n ? 1 : 0, 'msg' => $n ? 'Check removed.' : 'That check was already removed.']);
    }

    /** The signed-in person's own results. Opening the page clears their alert. */
    public function mine(Request $request)
    {
        $biz = $this->businessId($request);
        $uid = (int) auth()->id();
        $rows = DB::table('spot_check_people as p')->join('spot_checks as s', 's.id', '=', 'p.spot_check_id')
            ->where('s.business_id', $biz)->whereNull('s.deleted_at')->where('p.user_id', $uid)
            ->orderByDesc('s.id')->limit(100)->get(['s.id', 'p.seen_at']);
        $new = $rows->whereStrict('seen_at', null)->pluck('id')->all();
        $checks = SpotChecks::load($rows->pluck('id')->all());
        if ($new) {
            DB::table('spot_check_people')->where('user_id', $uid)->whereIn('spot_check_id', $new)
                ->whereNull('seen_at')->update(['seen_at' => Carbon::now()->toDateTimeString()]);
        }
        $bySection = [];
        foreach ($checks as $c) {
            $bySection[$c->section_id][] = $c;
        }
        return view('spot_checks.mine', [
            'sections' => StoreSections::forEmployee($biz, $uid),
            'bySection' => $bySection,
            'new' => $new,
            'canGrade' => StoreManagerDashboardController::canView(),
        ]);
    }
}
