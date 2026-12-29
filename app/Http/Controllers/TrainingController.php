<?php

namespace App\Http\Controllers;

use App\Help\Catalog;
use App\Training\Modules;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Training: every training guide in one place, as short interactive modules
 * (lessons + questions, content in App\Training\Modules), with the written
 * guides listed underneath. Open to all signed-in staff.
 *
 * No migration: each person's results are one JSON file,
 * storage training-progress/{business}-{user}.json, so two people finishing at
 * the same time can't overwrite each other.
 */
class TrainingController extends Controller
{
    private static function path($userId)
    {
        return 'training-progress/' . (int) session('user.business_id') . '-' . (int) $userId . '.json';
    }

    public static function progressFor($userId)
    {
        try {
            $path = self::path($userId);
            $data = Storage::exists($path) ? json_decode(Storage::get($path), true) : [];

            return is_array($data) ? $data : [];
        } catch (\Throwable $e) {
            \Log::warning('training progress read failed: ' . $e->getMessage());

            return [];
        }
    }

    /** Owners, store managers and Fatteen see how the team is doing. */
    public static function canSeeTeam()
    {
        $u = auth()->user();

        return $u && ($u->hasRole('Admin#' . session('business.id'))
            || ManagerChecklistController::currentManagerKey()
            || EmployeeChecklistController::isFatteen());
    }

    /**
     * Who does the shipping training (Sarah 2026-12-28): Nick, Hudson and Luis,
     * plus anyone switched on from the team page. {user id: true/false}.
     */
    private static function shippingChoices()
    {
        $path = 'training-progress/' . (int) session('user.business_id') . '-shipping.json';
        $data = Storage::exists($path) ? json_decode(Storage::get($path), true) : [];

        return is_array($data) ? $data : [];
    }

    public static function doesShipping($user, $choices = null)
    {
        $choices = $choices === null ? self::shippingChoices() : $choices;
        if (isset($choices[$user->id])) {
            return (bool) $choices[$user->id];
        }

        return in_array(strtolower(trim((string) $user->first_name)), ['nick', 'hudson', 'luis'], true);
    }

    /**
     * Who gets modules marked 'managers' (Sarah 2026-12-28): Admins, the two
     * store managers, and Manolo, who is assistant when Luis is out.
     */
    public static function isManager($user)
    {
        return self::isAdmin($user)
            || in_array(strtolower(trim((string) $user->first_name)), ['luis', 'zak', 'zakary', 'manolo'], true);
    }

    private static function isAdmin($user)
    {
        static $admins = null;
        if ($admins === null) {
            $admins = DB::table('model_has_roles')
                ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('roles.name', 'Admin#' . (int) session('user.business_id'))
                ->pluck('model_has_roles.model_id')->map(function ($id) { return (int) $id; })->all();
        }

        return in_array((int) $user->id, $admins, true);
    }

    /** Is this module part of their job? Modules without 'for' are for everyone. */
    private static function hasJob($user, array $module)
    {
        return empty($module['for'])
            || in_array(strtolower(trim((string) $user->first_name)), $module['for'], true)
            || self::isAdmin($user);
    }

    /** Stop anyone else from opening or finishing a managers-only or private module. */
    private static function guardManagers(array $module)
    {
        abort_if(!empty($module['managers']) && !self::isManager(auth()->user()), 403, 'This training is for managers.');
        abort_if(!empty($module['private']) && !self::hasJob(auth()->user(), $module), 403, 'This training is for the office.');
    }

    /** The modules this person has to do. */
    private static function modulesFor($user, $choices = null)
    {
        $ships = self::doesShipping($user, $choices);

        $manages = self::isManager($user);

        return array_values(array_filter(Modules::all(), function ($m) use ($user, $ships, $manages) {
            return self::hasJob($user, $m) && ($ships || $m['track'] !== 'shipping') && ($manages || empty($m['managers']));
        }));
    }

    /** Team page: switch the shipping training on or off for one person. */
    public function setShipping(Request $request, $id)
    {
        abort_unless(self::canSeeTeam(), 403, 'Unauthorized action.');
        $exists = DB::table('users')->where('business_id', session('user.business_id'))->where('id', (int) $id)->exists();
        abort_unless($exists, 404);

        $choices = self::shippingChoices();
        $choices[(int) $id] = (bool) $request->input('on');
        Storage::put('training-progress/' . (int) session('user.business_id') . '-shipping.json', json_encode($choices));

        return response()->json(['ok' => true]);
    }

    private static function shortDate($value)
    {
        return $value ? Carbon::parse($value)->format('m/d/y') : '';
    }

    /** All the modules together, to the nearest half hour. */
    private static function howLong(array $modules)
    {
        $halves = max(1, (int) round(array_sum(array_column($modules, 'minutes')) / 30));

        return $halves === 1 ? '30 minutes' : ($halves === 2 ? '1 hour' : ($halves / 2) . ' hours');
    }

    public function index()
    {
        $progress = self::progressFor(auth()->id());
        $mine = self::modulesFor(auth()->user());
        $mySlugs = array_column($mine, 'slug');
        $tracks = [];
        $done = 0;
        $total = 0;
        $next = null;
        $days = []; // day => minutes
        foreach (Modules::TRACKS as $key => $label) {
            $tracks[$key] = ['title' => $label[0], 'note' => $label[1], 'modules' => [], 'done' => 0];
        }
        $canTeam = self::canSeeTeam();
        foreach (Modules::all() as $m) {
            $isMine = in_array($m['slug'], $mySlugs, true);
            if (!$isMine && !$canTeam) {
                continue; // managers still see it, so they can read it
            }
            $p = $progress[$m['slug']] ?? null;
            $total += $isMine ? 1 : 0;
            if ($p) {
                $done += $isMine ? 1 : 0;
                $tracks[$m['track']]['done']++;
            } elseif (!$next && $isMine) {
                $next = $m;
            }
            $day = Modules::DAYS[$m['slug']] ?? null;
            if ($day) {
                $days[$day] = ($days[$day] ?? 0) + $m['minutes'];
            }
            $tracks[$m['track']]['modules'][] = $m + ['day' => $day, 'result' => $p, 'finished' => self::shortDate($p['completed_at'] ?? null)];
        }

        return view('training.index', [
            'tracks'  => array_filter($tracks, function ($t) { return count($t['modules']) > 0; }),
            'done'    => $done,
            'total'   => $total,
            'next'    => $next,
            'hours'   => self::howLong($mine),
            'days'    => $days,
            'guides'  => Catalog::bySection(),
            'canTeam' => $canTeam,
        ]);
    }

    public function show($slug)
    {
        $module = Modules::find($slug);
        abort_if(!$module, 404);
        self::guardManagers($module);

        $guides = [];
        foreach ($module['guides'] as $g) {
            $a = Catalog::find($g);
            if ($a) {
                $guides[] = [html_entity_decode($a['title'], ENT_QUOTES), route('help.show', $g)];
            }
        }
        foreach ($module['extra'] ?? [] as $x) {
            $guides[] = [$x[0], url($x[1])];
        }

        $progress = self::progressFor(auth()->id());
        $next = null;
        foreach (self::modulesFor(auth()->user()) as $m) {
            if ($m['slug'] !== $slug && !isset($progress[$m['slug']])) {
                $next = $m;
                break;
            }
        }

        return view('training.show', [
            'module' => $module,
            'guides' => $guides,
            'next'   => $next,
            'result' => $progress[$slug] ?? null,
        ]);
    }

    /** Save a finished module. Scored here from the first answer to each question. */
    public function complete(Request $request, $slug)
    {
        $module = Modules::find($slug);
        abort_if(!$module, 404);
        self::guardManagers($module);

        $answers = $request->input('answers');
        $questions = Modules::questions($module);
        if (!is_array($answers) || array_diff_key($questions, $answers)) {
            return response()->json(['ok' => false, 'msg' => 'Please answer every question first.'], 422);
        }

        $score = 0;
        $missed = [];
        foreach ($questions as $i => $step) {
            if (Modules::isCorrect($step, $answers[$i])) {
                $score++;
            } else {
                $missed[] = $i;
            }
        }

        $userId = auth()->id();
        $progress = self::progressFor($userId);
        $old = $progress[$slug] ?? [];
        $now = now()->toDateTimeString();
        $progress[$slug] = [
            'first_score'  => $old['first_score'] ?? $score,
            'score'        => $score,
            'total'        => count($questions),
            'missed'       => $missed,
            'times'        => ($old['times'] ?? 0) + 1,
            'completed_at' => $old['completed_at'] ?? $now,
            'last_at'      => $now,
        ];
        Storage::put(self::path($userId), json_encode($progress, JSON_PRETTY_PRINT));

        return response()->json(['ok' => true, 'score' => $score, 'total' => count($questions)]);
    }

    public function team()
    {
        abort_unless(self::canSeeTeam(), 403, 'Unauthorized action.');

        $choices = self::shippingChoices();
        $users = DB::table('users')
            ->where('business_id', session('user.business_id'))
            ->where('allow_login', 1)
            ->whereNull('deleted_at')
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', 'active');
            })
            ->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name']);

        $rows = [];
        foreach ($users as $u) {
            $p = self::progressFor($u->id);
            $byTrack = [];
            $last = null;
            $first = 0;
            $asked = 0;
            foreach (Modules::TRACKS as $key => $label) {
                $byTrack[$key] = ['done' => 0, 'total' => 0, 'left' => [], 'grades' => []];
            }
            $modules = self::modulesFor($u, $choices);
            foreach ($modules as $m) {
                $byTrack[$m['track']]['total']++;
                if (isset($p[$m['slug']])) {
                    $r = $p[$m['slug']];
                    $byTrack[$m['track']]['done']++;
                    $firstPct = round(100 * $r['first_score'] / max(1, $r['total']));
                    $lastPct = round(100 * $r['score'] / max(1, $r['total']));
                    $byTrack[$m['track']]['grades'][] = $m['title'] . ': ' . $firstPct . '%' . ($r['times'] > 1 ? ', retake ' . $lastPct . '%' : '');
                    $first += $r['first_score'];
                    $asked += $r['total'];
                    $last = max($last, $r['last_at']);
                } else {
                    $byTrack[$m['track']]['left'][] = $m['title'];
                }
            }
            $rows[] = [
                'id'     => $u->id,
                'ships'  => self::doesShipping($u, $choices),
                'total'  => count($modules),
                'name'   => trim($u->first_name . ' ' . $u->last_name),
                'tracks' => $byTrack,
                'done'   => array_sum(array_column($byTrack, 'done')),
                'right'  => $asked ? round(100 * $first / $asked) . '%' : '',
                'last'   => self::shortDate($last),
            ];
        }

        return view('training.team', ['rows' => $rows]);
    }
}
