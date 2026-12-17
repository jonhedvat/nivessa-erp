<?php

namespace App\Http\Controllers;

use App\User;
use App\WeeklyTask;
use App\TaskNote;
use App\Utils\BusinessUtil;
use Illuminate\Http\Request;

class TaskController extends Controller
{
    // Same store keys/labels as StoreTaskController (employee_tasks board).
    const STORE_LABELS = [
        'pico'      => 'Pico',
        'hollywood' => 'Hollywood',
    ];

    const PRIORITY_LABELS = [
        'high'   => 'High',
        'medium' => 'Medium',
        'low'    => 'Low',
    ];

    const PHOTO_REQUIRED_MSG = 'This task requires a photo — confirm it was posted to #taskphotos in Slack from the task\'s edit page before marking it complete.';

    protected $businessUtil;

    public function __construct(BusinessUtil $businessUtil)
    {
        $this->businessUtil = $businessUtil;
    }

    /** end_date for a task of $taskType, starting $startDate. */
    private static function computeEndDate(string $taskType, string $startDate)
    {
        $start = \Carbon\Carbon::parse($startDate);
        return $taskType === 'daily' ? $start->toDateString() : $start->addDays(7)->toDateString();
    }

    /**
     * A "This week" task can be given its own due date (Sarah 11/10/26:
     * Zak's Pico count is due 11/30, not a week out). Blank or before the
     * start date falls back to start + 7 days.
     */
    private static function pickEndDate(string $taskType, string $startDate, $endDate)
    {
        if ($taskType !== 'daily' && !empty($endDate) && $endDate >= \Carbon\Carbon::parse($startDate)->toDateString()) {
            return \Carbon\Carbon::parse($endDate)->toDateString();
        }
        return self::computeEndDate($taskType, $startDate);
    }

    /** Keep due_time only once its column exists (it ships in a migration run after deploy). */
    private static function withDueTime(array $data)
    {
        if (!\Schema::hasColumn('weekly_tasks', 'due_time')) {
            unset($data['due_time']);
        } else {
            $data['due_time'] = !empty($data['due_time']) ? $data['due_time'] : null;
        }
        return $data;
    }

    /** Keep project_id only once its column exists, and only for a project in this business. */
    private static function withProject(array $data, $business_id)
    {
        if (!\Schema::hasColumn('weekly_tasks', 'project_id')) {
            unset($data['project_id']);
            return $data;
        }
        $data['project_id'] = (!empty($data['project_id']) && \App\Project::where('business_id', $business_id)->where('id', $data['project_id'])->exists())
            ? (int) $data['project_id']
            : null;
        return $data;
    }

    /** Keep no_due_date only once its column exists. */
    private static function withNoDueDate(array $data)
    {
        if (!\Schema::hasColumn('weekly_tasks', 'no_due_date')) {
            unset($data['no_due_date']);
        } else {
            $data['no_due_date'] = !empty($data['no_due_date']);
        }
        return $data;
    }

    /** Open projects for the task form's Project picker: id => title. */
    private function projectOptions($business_id)
    {
        return \App\Project::where('business_id', $business_id)
            ->where('status', '!=', 'complete')
            ->orderBy('title')
            ->pluck('title', 'id')
            ->all();
    }

    /** Admin Tasks board: back-office work that isn't tied to a store. Admins and owners only. */
    const ADMIN_BOARD = 'admin';

    public static function canSeeAdminBoard()
    {
        $u = auth()->user();
        if (!$u) {
            return false;
        }
        return $u->hasRole('Admin#' . $u->business_id)
            || in_array(strtolower(trim((string) $u->email)), TeamProgressController::OWNER_EMAILS, true);
    }

    /** Allowed values for a task's store field, including the admin board when permitted. */
    private function storeRule()
    {
        $keys = array_keys($this->availableStores());
        if (self::canSeeAdminBoard()) {
            $keys[] = self::ADMIN_BOARD;
        }
        return 'nullable|in:' . implode(',', $keys);
    }

    private function isAdmin()
    {
        return $this->businessUtil->is_admin(auth()->user());
    }

    /**
     * Stores the current user is allowed to see/manage. Admins get both, so
     * they can toggle between them; everyone else is locked to whichever
     * store(s) their location permissions cover (see
     * OpeningChecklistController::storesForUser), same convention as the
     * employee_tasks board.
     */
    private function availableStores()
    {
        if ($this->isAdmin()) {
            return self::STORE_LABELS;
        }
        return OpeningChecklistController::storesForUser();
    }

    /**
     * The store to filter the list by. Admins can pick via ?store= (or see
     * both, unfiltered); everyone else is pinned to their own store
     * regardless of the query string, so a Hollywood login only ever sees
     * Hollywood tasks and a Pico login only ever sees Pico tasks.
     */
    private function resolveStore(Request $request, array $availableStores)
    {
        $requested = $request->input('store');

        if ($this->isAdmin()) {
            return (!empty($requested) && isset(self::STORE_LABELS[$requested])) ? $requested : null;
        }

        if (!empty($requested) && isset($availableStores[$requested])) {
            return $requested;
        }

        return array_key_first($availableStores) ?: OpeningChecklistController::defaultStoreForUser();
    }

    /** Active, login-enabled employees for the assignee picker: id => full name. */
    private function assignableUsers($business_id)
    {
        return User::where('business_id', $business_id)
            ->user()
            ->where('is_cmmsn_agnt', 0)
            ->where('status', 'active')
            ->where('allow_login', 1)
            ->orderBy('first_name')
            ->get()
            ->mapWithKeys(function ($u) {
                return [$u->id => trim($u->first_name . ' ' . $u->last_name)];
            })
            ->all();
    }

    /** Sync $task's assignees to the ids in $requestedIds, dropping anything not in $assignableUsers. */
    private function syncAssignees(WeeklyTask $task, array $requestedIds, array $assignableUsers)
    {
        $validIds = array_values(array_intersect(array_map('intval', $requestedIds), array_keys($assignableUsers)));
        $task->assignees()->sync($validIds);
    }

    /** Whether the collaborators table exists yet (migration may not have run). */
    public static function hasCollaborators()
    {
        static $has = null;
        if ($has === null) {
            try {
                $has = \Schema::hasTable('task_collaborators');
            } catch (\Throwable $e) {
                $has = false;
            }
        }
        return $has;
    }

    /** Sync collaborators (assignees are left out: an owner isn't also a follower). */
    private function syncCollaborators(WeeklyTask $task, array $requestedIds, array $assignableUsers)
    {
        if (!self::hasCollaborators()) {
            return;
        }
        $owners = $task->assignees()->pluck('users.id')->map(function ($id) { return (int) $id; })->all();
        $validIds = array_values(array_diff(array_intersect(array_map('intval', $requestedIds), array_keys($assignableUsers)), $owners));
        $task->collaborators()->sync($validIds);
    }

    /**
     * Daily repeats reset in place (see resetRepeatingDailyTasks); weekly
     * repeats still get a fresh row once 7+ days have passed since the last
     * one (a week apart reads fine as separate rows — daily ones sitting a
     * day apart is what read as duplicates to Jon/Zak/the team). Lazy: runs
     * on whoever hits /tasks or closes a register first, rather than a
     * cron. Idempotent — safe to call from multiple places/requests.
     */
    private static function rolloverRepeatingTasks($business_id)
    {
        self::resetRepeatingDailyTasks($business_id);
        self::rolloverRepeats($business_id);
    }

    /**
     * A repeat_daily root never grows new rows. Once a day has passed since
     * its last reset, whatever it was left at (in_progress/complete) gets
     * logged to task_completion_logs — a quiet history trail, not shown on
     * the list — and the same row resets to not_started, dated today, ready
     * to be worked again. No new row, so the list can never show "the same
     * task twice."
     */
    private static function resetRepeatingDailyTasks($business_id)
    {
        $today = \Carbon\Carbon::today();

        $roots = WeeklyTask::where('business_id', $business_id)
            ->where('task_type', 'daily')
            ->where('repeat_daily', true)
            ->whereNull('repeat_of')
            ->whereDate('start_date', '<=', $today->toDateString())
            ->get();

        foreach ($roots as $task) {
            $lastReset = $task->last_reset_date ? \Carbon\Carbon::parse($task->last_reset_date) : null;
            if ($lastReset && $lastReset->isSameDay($today)) {
                continue;
            }

            if ($task->status !== 'not_started') {
                \DB::table('task_completion_logs')->insert([
                    'weekly_task_id' => $task->id,
                    'business_id' => $business_id,
                    'title' => $task->title,
                    'store' => $task->store,
                    'priority' => $task->priority,
                    'log_date' => ($lastReset ?: $task->start_date)->toDateString(),
                    'status' => $task->status,
                    'started_by' => $task->started_by,
                    'completed_by' => $task->completed_by,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $task->status = 'not_started';
            $task->started_by = null;
            $task->started_at = null;
            $task->completed_by = null;
            $task->completed_at = null;
            // Yesterday's photo confirmation doesn't satisfy today's
            // requirement — this row resets in place rather than spawning a
            // fresh instance, so it has to be cleared explicitly here.
            $task->photo_confirmed_by = null;
            $task->photo_confirmed_at = null;
            $task->start_date = $today->toDateString();
            $task->end_date = $today->toDateString();
            $task->last_reset_date = $today->toDateString();
            $task->save();
        }
    }

    /**
     * Weekly-cadence repeats still generate a fresh row once 7+ days have
     * passed since the last one — regardless of whether the root itself is
     * a "Today" (single-day window) or "This Week" (7-day window) task.
     * A "Today" task can repeat weekly (manager decision 2026-09-14): it
     * gets a brand-new 1-day instance every 7 days rather than resetting
     * in place daily. The new instance always keeps the root's own
     * task_type, so a "Today" root keeps spawning 1-day instances.
     */
    private static function rolloverRepeats($business_id)
    {
        $today = \Carbon\Carbon::today();

        $roots = WeeklyTask::with('assignees')
            ->where('business_id', $business_id)
            ->where('repeat_weekly', true)
            ->whereNull('repeat_of')
            ->whereDate('start_date', '<=', $today->toDateString())
            ->get();

        foreach ($roots as $root) {
            $lastStart = WeeklyTask::where('business_id', $business_id)
                ->where(function ($q) use ($root) {
                    $q->where('id', $root->id)->orWhere('repeat_of', $root->id);
                })
                ->max('start_date');
            $lastStart = \Carbon\Carbon::parse($lastStart);

            if ($lastStart->copy()->addDays(7)->gt($today)) {
                continue;
            }
            $newStart = $today->toDateString();

            try {
                $instance = WeeklyTask::create([
                    'business_id' => $business_id,
                    'title' => $root->title,
                    'description' => $root->description,
                    'start_date' => $newStart,
                    'end_date' => self::computeEndDate($root->task_type, $newStart),
                    'task_type' => $root->task_type,
                    'store' => $root->store,
                    'priority' => $root->priority,
                    'requires_photo' => $root->requires_photo,
                ] + (array_key_exists('due_time', $root->getAttributes()) ? ['due_time' => $root->due_time] : [])
                  + (array_key_exists('project_id', $root->getAttributes()) ? ['project_id' => $root->project_id] : [])
                  + (array_key_exists('no_due_date', $root->getAttributes()) ? ['no_due_date' => $root->no_due_date] : []) + [
                    'status' => 'not_started',
                    'created_by' => $root->created_by,
                    'repeat_daily' => false,
                    'repeat_weekly' => true,
                    'repeat_of' => $root->id,
                ]);
            } catch (\Illuminate\Database\QueryException $e) {
                // Unique (repeat_of, start_date) constraint — an overlapping
                // request already created this instance a moment ago.
                if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                    continue;
                }
                throw $e;
            }
            $instance->assignees()->sync($root->assignees->pluck('id')->all());
            if (self::hasCollaborators()) {
                $instance->collaborators()->sync($root->collaborators()->pluck('users.id')->all());
            }
        }
    }

    /**
     * Daily tasks due today (not yet complete) for a store, same scoping as
     * the store filter on the list page: that store's tasks plus any
     * company-wide (store = null) task. Used to drive the "Tasks due today"
     * bubble shown right after a cashier closes out their register — the
     * moment they're most likely to actually look at it before leaving.
     *
     * When $userId is given, also scoped to that person: unassigned tasks
     * (everyone's problem) plus tasks specifically assigned to them —
     * never someone else's assigned task. Without $userId, every open
     * daily task for the store is returned (used by the /tasks list page,
     * which has its own "Assigned to" column instead of a person filter).
     */
    public static function dueTodayForStore($business_id, $store, $userId = null)
    {
        self::rolloverRepeatingTasks($business_id);

        $query = WeeklyTask::where('business_id', $business_id)
            ->where('task_type', 'daily')
            ->whereDate('start_date', \Carbon\Carbon::today())
            ->where('status', '!=', 'complete');

        if (!empty($store)) {
            $query->where(function ($q) use ($store) {
                $q->where('store', $store)->orWhereNull('store');
            });
        }

        if (!empty($userId)) {
            $query->where(function ($q) use ($userId) {
                $q->whereDoesntHave('assignees')
                    ->orWhereHas('assignees', function ($aq) use ($userId) {
                        $aq->where('users.id', $userId);
                    });
            });
        }

        return $query->orderByRaw("FIELD(priority, 'high', 'medium', 'low')")->get();
    }

    /**
     * Not-yet-complete tasks (daily or weekly) specifically assigned to
     * $userId — unassigned tasks don't count here, this is "yours", not
     * "everyone's". Powers the close-register modal's "all your assigned
     * tasks" list — the cashier's own accountability list, front and
     * center while they're already accounting for their drawer.
     *
     * $store scopes to that store's tasks plus any company-wide (store =
     * null) task, same convention as dueTodayForStore/the list page. A
     * Hollywood register close should never surface a Pico-tagged task
     * just because it happens to be assigned to that person — confirmed
     * live (Luis, Hollywood, seeing Zak's Pico tasks) that omitting this
     * was a real bug, not a hypothetical one.
     */
    public static function myOpenAssignedTasks($business_id, $userId, $store = null)
    {
        self::rolloverRepeatingTasks($business_id);

        $query = WeeklyTask::where('business_id', $business_id)
            ->where('status', '!=', 'complete')
            ->whereHas('assignees', function ($q) use ($userId) {
                $q->where('users.id', $userId);
            });

        if (!empty($store)) {
            $query->where(function ($q) use ($store) {
                $q->where('store', $store)->orWhereNull('store');
            });
        }

        return $query->orderByRaw("FIELD(priority, 'high', 'medium', 'low')")
            ->orderBy('start_date')
            ->get();
    }

    public function index(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        self::rolloverRepeatingTasks($business_id);

        // Daily and weekly tasks share one list now (no more separate
        // tabs) — 'type' is just an optional filter, not the thing that
        // decides what's on screen.
        $type = $request->input('type');
        if (!in_array($type, ['daily', 'weekly'], true)) {
            $type = null;
        }
        // Used to default to hiding completed tasks (avoided a repeating
        // task's finished-yesterday row sitting next to its not-started-
        // today row, which read as a duplicate). Daily repeats now reset in
        // place instead of generating a new row, so that pairing can't
        // happen anymore — and hiding completed work was actively unwanted
        // ("keeping it up would be better, that way we can all see what we
        // did today"). Back to showing everything by default.
        // Asana-style default: open tasks only. ?status=all shows everything.
        $status = $request->input('status', 'incomplete');
        if ($status === 'all') {
            $status = null;
        }
        $priority = $request->input('priority');
        $assignedToMe = !empty($request->input('assigned_to_me'));
        $storeLabels = $this->availableStores();
        $store = $this->resolveStore($request, $storeLabels);
        if ($request->input('store') === self::ADMIN_BOARD && self::canSeeAdminBoard()) {
            $store = self::ADMIN_BOARD;
        }
        $search = trim((string) $request->input('q', ''));

        $query = WeeklyTask::with(['creator', 'startedBy', 'completedBy', 'assignees', 'notes.author'])
            ->where('business_id', $business_id);

        if ($search !== '') {
            // Matches task name, description, notes, or an assignee's name.
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
            $query->where(function ($q) use ($like) {
                $q->where('title', 'like', $like)
                    ->orWhere('description', 'like', $like)
                    ->orWhereHas('notes', function ($n) use ($like) {
                        $n->where('note', 'like', $like);
                    })
                    ->orWhereHas('assignees', function ($a) use ($like) {
                        $a->whereRaw("CONCAT_WS(' ', users.first_name, users.last_name) LIKE ?", [$like]);
                    });
            });
        }

        if (!empty($type)) {
            $query->where('task_type', $type);
        }
        if ($status === 'incomplete') {
            $query->where('status', '!=', 'complete');
        } elseif (!empty($status)) {
            $query->where('status', $status);
        }
        if (!empty($priority)) {
            $query->where('priority', $priority);
        }
        if ($assignedToMe) {
            $userId = auth()->id();
            $query->whereHas('assignees', function ($q) use ($userId) {
                $q->where('users.id', $userId);
            });
        }
        if ($store === self::ADMIN_BOARD) {
            $query->where('store', self::ADMIN_BOARD);
        } elseif (!empty($store)) {
            // A store-specific view includes that store's tasks plus any
            // company-wide (store = null) task, but not the other store's.
            $query->where(function ($q) use ($store) {
                $q->where('store', $store)->orWhereNull('store');
            });
        } else {
            // All Tasks is the store work; admin tasks live on their own board.
            $query->where(function ($q) {
                $q->whereNull('store')->orWhere('store', '!=', self::ADMIN_BOARD);
            });
        }

        // Column sort (?sort=&dir=). Default keeps the old priority-first order.
        $sort = $request->input('sort');
        $dir = $request->input('dir') === 'asc' ? 'asc' : 'desc';
        switch ($sort) {
            case 'title':
                $query->orderBy('title', $dir);
                break;
            case 'status':
                $query->orderByRaw("FIELD(status, 'not_started', 'in_progress', 'complete') " . $dir);
                break;
            case 'due':
                $query->orderByRaw('no_due_date asc')->orderBy('end_date', $dir)->orderBy('due_time', $dir);
                break;
            case 'created':
                $query->orderBy('created_at', $dir);
                break;
            case 'priority':
                $query->orderByRaw("FIELD(priority, 'low', 'medium', 'high') " . $dir);
                break;
            case 'store':
                $query->orderBy('store', $dir);
                break;
            default:
                $sort = null;
        }
        if ($sort === null) {
            $query->orderByRaw("FIELD(priority, 'high', 'medium', 'low')")->orderByDesc('start_date');
        } else {
            $query->orderByDesc('id');
        }

        $tasks = $query->paginate(50)->appends($request->except('page'));
        $priorityLabels = self::PRIORITY_LABELS;
        $canToggleStore = $this->isAdmin();

        $sections = collect();
        if (\Illuminate\Support\Facades\Schema::hasTable('task_sections')) {
            if (\Illuminate\Support\Facades\Schema::hasColumn('task_sections', 'system_key')) {
                foreach (['high' => ['High priority', -10], 'daily' => ['Today', 0], 'weekly' => ['This week', 1]] as $sysKey => $sysDef) {
                    \App\TaskSection::firstOrCreate(
                        ['business_id' => $business_id, 'system_key' => $sysKey],
                        ['name' => $sysDef[0], 'store' => null, 'sort_order' => $sysDef[1]]
                    );
                }
            }
            $sections = \App\TaskSection::where('business_id', $business_id)
                ->when(!empty($store), function ($q) use ($store) {
                    $q->where(function ($w) use ($store) {
                        $w->whereNull('store')->orWhere('store', $store);
                    });
                })
                ->orderBy('sort_order')->orderBy('id')->get();
        }

        return view('tasks.index', compact('tasks', 'search', 'type', 'status', 'priority', 'assignedToMe', 'store', 'storeLabels', 'priorityLabels', 'canToggleStore', 'sort', 'dir', 'sections'));
    }

    /**
     * Standalone "End Shift" page: the same due-today status check the
     * register-close bubble shows, but for anyone — not just employees who
     * close a cash register (warehouse/stock-only staff never see the POS
     * screen at all, so they'd otherwise never get prompted).
     */
    public function endShift(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $storeLabels = $this->availableStores();
        $store = $this->resolveStore($request, $storeLabels);

        $dueTasks = self::dueTodayForStore($business_id, $store, auth()->id())
            ->map(function ($t) {
                return [
                    'id' => $t->id,
                    'title' => $t->title,
                    'priority' => $t->priority,
                    'status' => $t->status,
                ];
            })->values()->all();

        return view('tasks.end_shift', compact('dueTasks', 'storeLabels', 'store'));
    }

    /**
     * Interstitial page shown right after a cashier opens their register —
     * their daily tasks, front and center, before they get lost in ringing
     * sales. CashRegisterController@store routes here (instead of straight
     * to the POS) whenever there's something due; skips straight to the POS
     * when there's nothing to show, so an empty list never adds a click for
     * nobody's benefit.
     */
    public function startShift(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $storeLabels = $this->availableStores();
        $store = $this->resolveStore($request, $storeLabels);

        $dueTasks = self::shiftTasks($business_id, auth()->id(), $store)
            ->map(function ($t) {
                return [
                    'id' => $t->id,
                    'title' => $t->title,
                    'priority' => $t->priority,
                    'status' => $t->status,
                    'description' => $t->description,
                ];
            })->values()->all();

        $continueUrl = action('SellPosController@create', array_filter(['sub_type' => $request->input('sub_type')]));
        // Non-admin staff (cashiers / floor) must tick "I understand" on
        // every task before they can get to the POS (2026-11-15).
        $requireAck = !$this->isAdmin();

        return view('tasks.start_shift', compact('dueTasks', 'storeLabels', 'store', 'continueUrl', 'requireAck'));
    }

    /**
     * Saves the start-of-shift "I understand" ticks, then sends them on to
     * the POS. Only tasks that are actually on this person's shift list are
     * recorded, and every one of them must be ticked.
     */
    public function postStartShiftAck(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $userId = auth()->id();
        $storeLabels = $this->availableStores();
        $store = $this->resolveStore($request, $storeLabels);
        $continueUrl = action('SellPosController@create', array_filter(['sub_type' => $request->input('sub_type')]));

        $tasks = self::shiftTasks($business_id, $userId, $store);
        $acked = array_map('intval', (array) $request->input('ack', []));
        $missing = $tasks->filter(function ($t) use ($acked) {
            return !in_array((int) $t->id, $acked, true);
        });
        if ($missing->isNotEmpty() && !$this->isAdmin()) {
            return redirect()->back()->with('status', ['success' => false, 'msg' => 'Tick "I understand" on every task before continuing.']);
        }

        $registerId = self::openRegisterId($userId);
        foreach ($tasks as $t) {
            if (!in_array((int) $t->id, $acked, true)) {
                continue;
            }
            \App\TaskShiftCheckin::create([
                'business_id' => $business_id,
                'user_id' => $userId,
                'weekly_task_id' => $t->id,
                'cash_register_id' => $registerId,
                'phase' => 'start',
                'response' => 'understood',
                'task_title' => mb_substr((string) $t->title, 0, 200),
            ]);
        }

        return redirect($continueUrl);
    }

    /**
     * Everything on a person's plate this shift: today's daily tasks for
     * their store (unassigned or theirs) plus every open task assigned to
     * them. One list so the start-of-shift "I understand" and the close
     * "did it / didn't" cover the same tasks.
     */
    public static function shiftTasks($business_id, $userId, $store = null)
    {
        $due = self::dueTodayForStore($business_id, $store, $userId);
        $mine = self::myOpenAssignedTasks($business_id, $userId, $store);
        return $due->concat($mine)->unique('id')
            ->sortBy(function ($t) {
                return ['high' => 0, 'medium' => 1, 'low' => 2][$t->priority] ?? 3;
            })->values();
    }

    /** id of the user's currently open cash register, or null. */
    public static function openRegisterId($userId)
    {
        try {
            return \App\CashRegister::where('user_id', $userId)->where('status', 'open')->latest('id')->value('id');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Tasks to ask "did you do it?" about at register close: this shift's
     * list plus anything they ticked "I understand" on at open for this
     * register (even if it got completed or reassigned since).
     */
    public static function endOfShiftTasks($business_id, $userId, $store, $registerId)
    {
        $tasks = self::shiftTasks($business_id, $userId, $store);
        if (!empty($registerId)) {
            $ackedIds = \App\TaskShiftCheckin::where('cash_register_id', $registerId)
                ->where('user_id', $userId)->where('phase', 'start')
                ->pluck('weekly_task_id')->all();
            $extra = WeeklyTask::where('business_id', $business_id)
                ->whereIn('id', $ackedIds)
                ->whereNotIn('id', $tasks->pluck('id')->all())->get();
            $tasks = $tasks->concat($extra);
        }
        return $tasks->values();
    }

    /**
     * Saves the close-register "I did it / I didn't do it" answers.
     * "Did it" also completes the task (unless it needs a photo confirm,
     * which only the edit page can do). Never throws — the register close
     * must never break because of this.
     */
    public static function recordEndOfShift($business_id, $userId, $registerId, $responses, $reasons = [])
    {
        if (!is_array($responses) || empty($responses)) {
            return;
        }
        try {
            $tasks = WeeklyTask::where('business_id', $business_id)
                ->whereIn('id', array_map('intval', array_keys($responses)))->get();
            foreach ($tasks as $task) {
                $resp = $responses[$task->id] ?? null;
                if (!in_array($resp, ['done', 'not_done'], true)) {
                    continue;
                }
                $reason = null;
                if ($resp === 'not_done') {
                    $reason = trim((string) (is_array($reasons) ? ($reasons[$task->id] ?? '') : ''));
                    $reason = $reason === '' ? '(no reason given)' : mb_substr($reason, 0, 2000);
                }
                \App\TaskShiftCheckin::create([
                    'business_id' => $business_id,
                    'user_id' => $userId,
                    'weekly_task_id' => $task->id,
                    'cash_register_id' => $registerId,
                    'phase' => 'end',
                    'response' => $resp,
                    'reason' => $reason,
                    'task_title' => mb_substr((string) $task->title, 0, 200),
                ]);
                // The why also goes on the task itself so whoever picks it
                // up next sees it in the task's notes.
                if ($resp === 'not_done') {
                    $task->notes()->create([
                        'user_id' => $userId,
                        'note' => "Didn't do it (end of shift): " . $reason,
                    ]);
                }
                if ($resp === 'done' && $task->status !== 'complete'
                    && (!$task->requires_photo || $task->photo_confirmed_at)) {
                    $task->status = 'complete';
                    $task->completed_by = $userId;
                    $task->completed_at = now();
                    $task->save();
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('recordEndOfShift failed: ' . $e->getMessage());
        }
    }

    /** Admin view: who acknowledged / did / didn't do what, by shift. */
    public function shiftCheckins(Request $request)
    {
        if (!$this->isAdmin()) {
            abort(403, 'Unauthorized action.');
        }
        $business_id = $request->session()->get('user.business_id');
        $days = max(1, min(60, (int) $request->input('days', 7)));
        $rows = \App\TaskShiftCheckin::with('user')
            ->where('business_id', $business_id)
            ->where('created_at', '>=', now()->subDays($days)->startOfDay())
            ->orderByDesc('created_at')->get();

        // One line per person + task + shift (register, or day when none).
        $lines = [];
        foreach ($rows as $r) {
            $key = $r->user_id . '|' . $r->weekly_task_id . '|' . ($r->cash_register_id ?: $r->created_at->toDateString());
            if (!isset($lines[$key])) {
                $lines[$key] = [
                    'date' => $r->created_at,
                    'user' => $r->user ? trim($r->user->first_name . ' ' . $r->user->last_name) : ('#' . $r->user_id),
                    'task' => $r->task_title,
                    'task_id' => $r->weekly_task_id,
                    'understood_at' => null,
                    'end' => null,
                    'end_at' => null,
                    'reason' => null,
                ];
            }
            if ($r->phase === 'start' && !$lines[$key]['understood_at']) {
                $lines[$key]['understood_at'] = $r->created_at;
            }
            if ($r->phase === 'end' && !$lines[$key]['end']) {
                $lines[$key]['end'] = $r->response;
                $lines[$key]['end_at'] = $r->created_at;
                $lines[$key]['reason'] = $r->reason;
            }
            if ($r->created_at->lt($lines[$key]['date'])) {
                $lines[$key]['date'] = $r->created_at;
            }
        }
        $lines = collect(array_values($lines))->sortByDesc('date')->values();

        return view('tasks.shift_checkins', compact('lines', 'days'));
    }

    public function create(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $storeLabels = $this->availableStores();
        $priorityLabels = self::PRIORITY_LABELS;
        $assignableUsers = $this->assignableUsers($business_id);
        $type = $request->input('type', 'weekly');
        if (!in_array($type, ['daily', 'weekly'])) {
            $type = 'weekly';
        }
        $projectOptions = $this->projectOptions($business_id);
        $projectId = (int) $request->input('project_id') ?: null;
        // "Make a task" links (e.g. from Manager Check-ins) pass ?prefill=1 with
        // title/description/store/assignees; seed them as old input (this request only) so the
        // form's old() calls pick them up. Real old input (a failed submit) wins.
        if ($request->input('prefill') && !$request->session()->hasOldInput()) {
            $request->session()->now('_old_input', $request->only(['title', 'description', 'store', 'assignees']));
        }
        return view('tasks.create', compact('storeLabels', 'priorityLabels', 'assignableUsers', 'type', 'projectOptions', 'projectId'));
    }

    public function store(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');

        $data = $request->validate([
            'title' => 'required|string|max:200',
            'description' => 'nullable|string',
            'start_date' => 'required|date',
            'task_type' => 'required|in:daily,weekly',
            'repeat_daily' => 'nullable|boolean',
            'repeat_weekly' => 'nullable|boolean',
            'store' => $this->storeRule(),
            'priority' => 'required|in:' . implode(',', array_keys(self::PRIORITY_LABELS)),
            'requires_photo' => 'nullable|boolean',
            'due_time' => 'nullable|date_format:H:i',
            'project_id' => 'nullable|integer',
            'no_due_date' => 'nullable|boolean',
            'end_date' => 'nullable|date',
            'assignees' => 'nullable|array',
            'assignees.*' => 'integer',
            'collaborators' => 'nullable|array',
            'collaborators.*' => 'integer',
        ]);
        $data['requires_photo'] = !empty($data['requires_photo']);
        $data = self::withDueTime($data);
        $data = self::withProject($data, $business_id);
        $data = self::withNoDueDate($data);
        // Every task needs an owner (manager decision 2026-09-25): no owner
        // picked means it's yours. Shared/unassigned tasks don't get done.
        $assignees = array_filter($data['assignees'] ?? []) ?: [auth()->id()];
        $collaborators = array_filter($data['collaborators'] ?? []);
        unset($data['assignees'], $data['collaborators']);

        // Repeat cadence is a real choice for a "Today" (daily-window)
        // task — it can repeat Daily (resets in place) or Weekly (a fresh
        // 1-day instance every 7 days). A "This Week" (weekly-window) task
        // stays locked to weekly-only: a week-long window resetting daily
        // doesn't make sense. Manager decision 2026-09-14.
        if ($data['task_type'] === 'daily') {
            $data['repeat_daily'] = !empty($data['repeat_daily']);
            $data['repeat_weekly'] = !empty($data['repeat_weekly']);
            // The UI presents these as one frequency choice, but they're
            // still two independent booleans on the wire — never let both
            // mechanisms run on the same row (reset-in-place AND spawn a
            // weekly child would conflict). Daily wins if somehow both
            // arrive true.
            if ($data['repeat_daily'] && $data['repeat_weekly']) {
                $data['repeat_weekly'] = false;
            }
        } else {
            $data['repeat_daily'] = false;
            $data['repeat_weekly'] = !empty($data['repeat_weekly']);
        }

        $data['business_id'] = $business_id;
        $data['created_by'] = auth()->id();
        $data['status'] = 'not_started';
        $data['end_date'] = self::pickEndDate($data['task_type'], $data['start_date'], $data['end_date'] ?? null);
        // A fresh repeat_daily task shouldn't reset itself the moment
        // someone next loads /tasks — it's already at its starting state.
        $data['last_reset_date'] = $data['repeat_daily'] ? $data['start_date'] : null;

        $task = WeeklyTask::create($data);
        $this->syncAssignees($task, $assignees, $this->assignableUsers($business_id));
        $this->syncCollaborators($task, $collaborators, $this->assignableUsers($business_id));
        $this->textAssignees($task);

        if ($request->input('return_to') === 'project' && !empty($task->project_id)) {
            return redirect(action('ProjectController@edit', $task->project_id))
                ->with('status', ['success' => true, 'msg' => 'Task added.']);
        }

        return redirect(action('TaskController@index'))
            ->with('status', ['success' => true, 'msg' => 'Task added.']);
    }

    /**
     * Text every assignee that a new task was just created for them.
     * Fire-and-forget over OpenPhoneService (same "never throws" SMS
     * sender AmsArrivalNotifier uses for customer pickup alerts) — a
     * failed/unconfigured send never blocks the task from being created.
     * Only fires on create, not on later edits that add an assignee.
     */
    /**
     * Queue a text for every assignee rather than sending immediately —
     * Console\Commands\SendPendingAssignmentTexts fires each one a few
     * minutes before that assignee's next Sling shift starts (falling back
     * to a plain send if no shift shows up in time). See that command for
     * the actual send logic/timing.
     */
    private function textAssignees(WeeklyTask $task, array $onlyUserIds = null): void
    {
        $taskUrl = action('TaskController@edit', $task->id);
        $when = $task->task_type === 'daily'
            ? $task->start_date->format('M j')
            : $task->start_date->format('M j') . '–' . $task->end_date->format('M j');
        $message = !empty($task->no_due_date)
            ? "New task assigned to you: \"{$task->title}\". {$taskUrl}"
            : "New task assigned to you: \"{$task->title}\" (due {$when}). {$taskUrl}";

        foreach ($task->assignees as $assignee) {
            // On edit, only the people who were just added get a text.
            if ($onlyUserIds !== null && !in_array((int) $assignee->id, $onlyUserIds, true)) {
                continue;
            }
            \App\PendingAssignmentText::create([
                'weekly_task_id' => $task->id,
                'user_id' => $assignee->id,
                'message' => $message,
            ]);
        }
    }

    public function edit($id, Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $task = WeeklyTask::with(['assignees', 'notes.author'])->where('business_id', $business_id)->findOrFail($id);
        $storeLabels = $this->availableStores();
        $priorityLabels = self::PRIORITY_LABELS;
        $assignableUsers = $this->assignableUsers($business_id);
        $projectOptions = $this->projectOptions($business_id);
        if ($task->project_id && $task->project && !isset($projectOptions[$task->project_id])) {
            $projectOptions[$task->project_id] = $task->project->title;
        }
        return view('tasks.edit', compact('task', 'storeLabels', 'priorityLabels', 'assignableUsers', 'projectOptions'));
    }

    public function update($id, Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $task = WeeklyTask::where('business_id', $business_id)->findOrFail($id);

        $data = $request->validate([
            'title' => 'required|string|max:200',
            'description' => 'nullable|string',
            'start_date' => 'required|date',
            'task_type' => 'required|in:daily,weekly',
            'repeat_daily' => 'nullable|boolean',
            'repeat_weekly' => 'nullable|boolean',
            'status' => 'required|in:not_started,in_progress,complete',
            'store' => $this->storeRule(),
            'priority' => 'required|in:' . implode(',', array_keys(self::PRIORITY_LABELS)),
            'requires_photo' => 'nullable|boolean',
            'photo_confirmed' => 'nullable|boolean',
            'due_time' => 'nullable|date_format:H:i',
            'project_id' => 'nullable|integer',
            'no_due_date' => 'nullable|boolean',
            'end_date' => 'nullable|date',
            'assignees' => 'nullable|array',
            'assignees.*' => 'integer',
            'collaborators' => 'nullable|array',
            'collaborators.*' => 'integer',
        ]);
        $data['requires_photo'] = !empty($data['requires_photo']);
        $data = self::withDueTime($data);
        $data = self::withProject($data, $business_id);
        $data = self::withNoDueDate($data);
        $photoConfirmed = !empty($data['photo_confirmed']);
        unset($data['photo_confirmed']);
        // Every task needs an owner (manager decision 2026-09-25): no owner
        // picked means it's yours. Shared/unassigned tasks don't get done.
        $assignees = array_filter($data['assignees'] ?? []) ?: [auth()->id()];
        $collaborators = array_filter($data['collaborators'] ?? []);
        unset($data['assignees'], $data['collaborators']);

        // A task flagged "requires a photo of the work done" can't be
        // marked complete without an explicit acknowledgement that the
        // photo was posted to #taskphotos in Slack — the photo itself
        // lives in Slack, not this app (manager decision 2026-09-16),
        // so there's nothing to upload/verify here, just a gate.
        if (!$this->photoCheckPasses($task, $data['status'], $photoConfirmed)) {
            return redirect()->back()->withInput()->withErrors([
                'photo_confirmed' => self::PHOTO_REQUIRED_MSG,
            ]);
        }

        // Whether a task repeats is only editable on the root task — a
        // generated instance (repeat_of set) keeps whatever the root says,
        // so one day's/week's row can't quietly break the rest of the series.
        if ($task->repeat_of !== null) {
            unset($data['repeat_daily'], $data['repeat_weekly']);
        } else {
            $wasRepeatDaily = (bool) $task->repeat_daily;
            if ($data['task_type'] === 'daily') {
                $data['repeat_daily'] = !empty($data['repeat_daily']);
                $data['repeat_weekly'] = !empty($data['repeat_weekly']);
                // Same guard as store() — never let both cadences apply.
                if ($data['repeat_daily'] && $data['repeat_weekly']) {
                    $data['repeat_weekly'] = false;
                }
            } else {
                $data['repeat_daily'] = false;
                $data['repeat_weekly'] = !empty($data['repeat_weekly']);
            }
            if ($data['repeat_daily'] && !$wasRepeatDaily) {
                // Just turned on — don't reset it the moment someone next
                // loads /tasks; it's already at its starting state.
                $data['last_reset_date'] = $data['start_date'];
            }
        }

        $data['end_date'] = self::pickEndDate($data['task_type'], $data['start_date'], $data['end_date'] ?? null);

        $this->applyStatusTransition($task, $data['status'], $photoConfirmed);
        unset($data['status']);
        $task->fill($data)->save();
        $assigneesBefore = $task->assignees()->pluck('users.id')->map(function ($id) { return (int) $id; })->all();
        $this->syncAssignees($task, $assignees, $this->assignableUsers($business_id));
        $this->syncCollaborators($task, $collaborators, $this->assignableUsers($business_id));
        $task->load('assignees');
        $newlyAdded = array_values(array_diff($task->assignees->pluck('id')->map(function ($id) { return (int) $id; })->all(), $assigneesBefore));
        if ($newlyAdded && $task->status !== 'complete') {
            $this->textAssignees($task, $newlyAdded);
        }

        return redirect(action('TaskController@index'))
            ->with('status', ['success' => true, 'msg' => 'Task updated.']);
    }

    /** Quick status change from the dropdown on the list page. */
    public function updateStatus($id, Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $task = WeeklyTask::where('business_id', $business_id)->findOrFail($id);

        $validated = $request->validate([
            'status' => 'required|in:not_started,in_progress,complete',
            'photo_confirmed' => 'nullable|boolean',
        ]);
        $newStatus = $validated['status'];
        $photoConfirmed = !empty($validated['photo_confirmed']);

        // Same photo-required gate as the full edit form (see update()) —
        // this quick dropdown is a second path to "complete" and can't be
        // allowed to skip it. The dropdown itself has nowhere to put a
        // confirm checkbox, so this always sends people to the edit page.
        if (!$this->photoCheckPasses($task, $newStatus, $photoConfirmed)) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json(['success' => false, 'msg' => self::PHOTO_REQUIRED_MSG], 422);
            }
            return redirect(action('TaskController@index'))->with('status', ['success' => false, 'msg' => self::PHOTO_REQUIRED_MSG]);
        }

        $this->applyStatusTransition($task, $newStatus, $photoConfirmed);
        $task->save();

        // The "Tasks due today" bubble (shown on the POS screen right after
        // register close) updates status inline via AJAX so a cashier isn't
        // bounced off the POS to /tasks mid-shift. The plain form on the
        // /tasks list page still gets the normal redirect.
        if ($request->ajax() || $request->wantsJson()) {
            return response()->json(['success' => true, 'status' => $task->status]);
        }

        return redirect(action('TaskController@index'))
            ->with('status', ['success' => true, 'msg' => 'Status updated.']);
    }

    /**
     * Append a progress note to a task — postable at any point while
     * working it, by anyone who can see the task (not just the assignee),
     * and visible to everyone viewing it afterward (managers included).
     * Kept as its own tiny endpoint rather than folded into the big edit
     * form, so leaving a note never requires touching/resubmitting the
     * rest of the task's fields.
     */
    const CHANGE_RUN_OUT_NOTE = 'Took $100 from the drawer to the bank.';
    const CHANGE_RUN_IN_NOTE = 'Put $100 in change back in the drawer.';
    const CHANGE_RUN_FOLLOWUP_TITLE = 'Put the change in the drawer';

    /**
     * Change-run task buttons (Sarah 2026-10-11). "out" logs $100 cash
     * leaving the store's open register, "in" logs the $100 of change going
     * back in and completes the task. Both write cash_register_transactions
     * rows, so the register recon's expected cash moves with them and a
     * close in between doesn't read as a drawer coming in $100 under.
     */
    public function changeRun($id, $step, Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $task = WeeklyTask::with('notes')->where('business_id', $business_id)->findOrFail($id);
        if (stripos($task->title, 'Change run') !== 0 || !in_array($step, ['out', 'in'], true)) {
            abort(404);
        }
        $back = redirect()->back();

        $done = $task->notes->pluck('note')->all();
        $outDone = in_array(self::CHANGE_RUN_OUT_NOTE, $done, true);
        $inDone = in_array(self::CHANGE_RUN_IN_NOTE, $done, true);
        if (($step === 'out' && $outDone) || ($step === 'in' && ($inDone || !$outDone))) {
            return $back;
        }

        // Log it on the tapping person's own open register when they have
        // one at this store, else the store's most recently opened register.
        $locationIds = \App\BusinessLocation::where('business_id', $business_id)
            ->where('name', 'like', '%' . ($task->store === 'pico' ? 'pico' : 'holly') . '%')
            ->pluck('id');
        $openAtStore = \App\CashRegister::where('business_id', $business_id)
            ->whereIn('location_id', $locationIds)
            ->where('status', 'open');
        $register = (clone $openAtStore)->where('user_id', auth()->id())->latest('id')->first()
            ?: $openAtStore->latest('id')->first();
        if (!$register) {
            return $back->with('status', ['success' => false, 'msg' => 'No register is open at this store. Open a register first, then try again.']);
        }

        $logged = \DB::transaction(function () use ($task, $register, $step) {
            // Re-check under a row lock so a double tap can't log twice.
            \App\WeeklyTask::where('id', $task->id)->lockForUpdate()->first();
            $already = \DB::table('cash_register_transactions')
                ->where('transaction_type', 'change_run')
                ->where('transaction_id', $task->id)
                ->where('type', $step === 'out' ? 'debit' : 'credit')
                ->exists();
            if ($already) {
                return false;
            }
            \DB::table('cash_register_transactions')->insert([
                'cash_register_id' => $register->id,
                'amount' => 100,
                'pay_method' => 'cash',
                'type' => $step === 'out' ? 'debit' : 'credit',
                'transaction_type' => 'change_run',
                'transaction_id' => $task->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $task->notes()->create([
                'user_id' => auth()->id(),
                'note' => $step === 'out' ? self::CHANGE_RUN_OUT_NOTE : self::CHANGE_RUN_IN_NOTE,
            ]);
            if ($step === 'out') {
                // Follow-up task for whoever took the cash, so "put the change
                // in the drawer" sits in their open tasks (and the close-register
                // reminder) until it's done (Sarah 2026-10-11).
                $followUp = WeeklyTask::create([
                    'business_id' => $task->business_id,
                    'title' => self::CHANGE_RUN_FOLLOWUP_TITLE,
                    'description' => "Change run in progress. Once the change is in the drawer, tap \"2. Put change in drawer\" on the POS screen: menu button (top right) > Change run. Change run page: " . url('/change-run'),
                    'start_date' => now()->toDateString(),
                    'end_date' => now()->toDateString(),
                    'task_type' => 'daily',
                    'repeat_daily' => false,
                    'repeat_weekly' => false,
                    'store' => $task->store,
                    'priority' => 'high',
                    'requires_photo' => false,
                    'status' => 'not_started',
                    'created_by' => auth()->id(),
                ]);
                $followUp->assignees()->sync([auth()->id()]);
            }
            if ($step === 'in') {
                $this->applyStatusTransition($task, 'complete', false);
                $task->save();
                $open = WeeklyTask::where('business_id', $task->business_id)
                    ->where('store', $task->store)
                    ->where('title', self::CHANGE_RUN_FOLLOWUP_TITLE)
                    ->where('status', '!=', 'complete')
                    ->get();
                foreach ($open as $f) {
                    $this->applyStatusTransition($f, 'complete', false);
                    $f->save();
                }
            }
            return true;
        });
        if (!$logged) {
            return $back;
        }

        return $back->with('status', ['success' => true, 'msg' => $step === 'out'
            ? 'Logged $100 out of the drawer. Tap "Put change in drawer" when you are back.'
            : 'Logged the change back in the drawer. Task complete.']);
    }

    /** POS menu > Change run: the store's open change run with its two buttons, or a request button. */
    public function changeRunPage(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $register = \App\CashRegister::where('user_id', auth()->id())->where('status', 'open')->latest('id')->first();
        $storeKey = $register ? \App\Utils\ChangeRunUtil::storeKey($register->location_id) : null;
        $task = $storeKey ? \App\Utils\ChangeRunUtil::openTask($business_id, $storeKey) : null;
        if ($task) {
            $task->load('notes');
        }
        $notes = $task ? $task->notes->pluck('note')->all() : [];
        return view('tasks.change_run', [
            'register' => $register,
            'storeKey' => $storeKey,
            'task' => $task,
            'outDone' => in_array(self::CHANGE_RUN_OUT_NOTE, $notes, true),
            'ranThisWeek' => $storeKey ? \App\Utils\ChangeRunUtil::ranThisWeek($business_id, $storeKey) : false,
            'bankList' => \App\Utils\ChangeRunUtil::BANK_LIST,
        ]);
    }

    /** "Request change run" on the POS page: same task as the automatic one, max one a week. */
    public function changeRunRequest(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $register = \App\CashRegister::where('user_id', auth()->id())->where('status', 'open')->latest('id')->first();
        $storeKey = $register ? \App\Utils\ChangeRunUtil::storeKey($register->location_id) : null;
        if (!$storeKey) {
            return redirect()->back()->with('status', ['success' => false, 'msg' => 'Open your register first.']);
        }
        if (\App\Utils\ChangeRunUtil::ranThisWeek($business_id, $storeKey)) {
            return redirect()->back()->with('status', ['success' => false, 'msg' => 'This store already had a change run this week.']);
        }
        $name = trim(auth()->user()->first_name . ' ' . auth()->user()->last_name);
        \App\Utils\ChangeRunUtil::createTask($business_id, $storeKey, "Requested by {$name} from the POS.", auth()->id());
        return redirect()->back()->with('status', ['success' => true, 'msg' => 'Change run requested.']);
    }

    public function addNote($id, Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $task = WeeklyTask::where('business_id', $business_id)->findOrFail($id);

        $note = $request->validate([
            'note' => 'required|string|max:2000',
        ])['note'];

        $created = $task->notes()->create([
            'user_id' => auth()->id(),
            'note' => $note,
        ]);

        if ($request->ajax() || $request->wantsJson()) {
            $created->load('author');
            return response()->json(['success' => true, 'note' => [
                'note' => $created->note,
                'author' => $created->author->first_name . ' ' . $created->author->last_name,
                'created_at' => $created->created_at->format('M j, Y g:i A'),
            ]]);
        }

        // back() instead of a hardcoded edit-page redirect — notes can now
        // be posted from either the task's edit page or the inline form on
        // the /tasks list, and each should return the user to where they
        // actually were (list filters/page intact) rather than always
        // bouncing them to edit.
        return redirect()->back()
            ->with('status', ['success' => true, 'msg' => 'Note added.']);
    }

    public function destroy($id, Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $task = WeeklyTask::where('business_id', $business_id)->findOrFail($id);
        if (!TeamProgressController::canDelete($task)) {
            return redirect()->back()->with('status', ['success' => false, 'msg' => 'Only the person who created this task (or an admin) can delete it.']);
        }

        // Delete only ever removes the one row clicked — it never takes
        // other days/instances with it. If this is a repeating root with
        // generated instances still pointing at it (repeat_of is a
        // restrict-on-delete FK, so the root can't go while they do),
        // detach them first: they survive as independent, standalone tasks
        // with their own history/status intact, no longer auto-generating
        // further copies since the root that was generating them is gone.
        WeeklyTask::where('repeat_of', $task->id)->update([
            'repeat_of' => null,
            'repeat_daily' => false,
            'repeat_weekly' => false,
        ]);

        $task->delete();

        // back() instead of a bare index redirect — keeps whatever
        // type/store/status/page filter you were looking at, so the list
        // you land on actually reflects what you just deleted instead of
        // resetting to an unfiltered page 1.
        return redirect()->back()
            ->with('status', ['success' => true, 'msg' => 'Task deleted.']);
    }

    /**
     * A photo-required task can't be marked complete without an explicit
     * acknowledgement — the photo itself lives in Slack (#taskphotos), not
     * this app, so there's nothing to upload/verify here, just a gate.
     * Already-confirmed-this-cycle (photo_confirmed_at set) always passes,
     * so re-saving an already-complete task doesn't re-prompt.
     */
    private function photoCheckPasses(WeeklyTask $task, string $newStatus, bool $photoConfirmed): bool
    {
        if ($newStatus !== 'complete' || !$task->requires_photo) {
            return true;
        }
        return $task->photo_confirmed_at !== null || $photoConfirmed;
    }

    /**
     * Sets status plus who-started/who-completed attribution based on the
     * transition being made. Moving into a state stamps the acting user;
     * moving back out of "complete" or "in_progress" clears that stamp so
     * the board never shows stale attribution for a state the task isn't in.
     * Caller must have already checked photoCheckPasses() before calling
     * this — $photoConfirmed here only decides whether to stamp who
     * confirmed the photo, not whether the transition is allowed.
     */
    private function applyStatusTransition(WeeklyTask $task, string $newStatus, bool $photoConfirmed = false)
    {
        $oldStatus = $task->status;

        if ($newStatus === 'in_progress' && $oldStatus !== 'in_progress') {
            $task->started_by = auth()->id();
            $task->started_at = now();
        }
        if ($newStatus === 'complete' && $oldStatus !== 'complete') {
            $task->completed_by = auth()->id();
            $task->completed_at = now();
            if ($task->requires_photo && $photoConfirmed && !$task->photo_confirmed_at) {
                $task->photo_confirmed_by = auth()->id();
                $task->photo_confirmed_at = now();
            }
        }
        if ($newStatus !== 'complete' && $oldStatus === 'complete') {
            $task->completed_by = null;
            $task->completed_at = null;
            $task->photo_confirmed_by = null;
            $task->photo_confirmed_at = null;
        }
        if ($newStatus === 'not_started' && $oldStatus !== 'not_started') {
            $task->started_by = null;
            $task->started_at = null;
        }

        $task->status = $newStatus;
    }
}
