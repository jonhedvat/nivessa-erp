<?php

namespace App\Console\Commands;

use App\Http\Controllers\TaskController;
use App\PendingAssignmentText;
use App\SlingShift;
use App\WeeklyTask;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Monday morning: the weekly "change the window display" task at each store
 * goes to whoever opens that store today (Sarah 2026-12-16: "Manolo or
 * whoever is in the AM"). Manolo gets it whenever he has a morning shift
 * there; otherwise the person whose Sling shift starts first. The person
 * is texted only when the task changes hands (their start-of-shift text
 * already counts it). Pico's task is made the first time, from Hollywood's.
 */
class AssignWindowDisplayOpeners extends Command
{
    protected $signature = 'window-display:assign-openers {--dry : Print who would get it, change nothing}';
    protected $description = 'Give the weekly window display task to the person opening each store today';

    const TITLE = 'Change the window display + walls from the Window Display page';
    const MANOLO = 22;
    const MORNING_ENDS = '12:00';

    public function handle()
    {
        $dry = (bool) $this->option('dry');
        $today = Carbon::today();

        $hw = WeeklyTask::where('title', self::TITLE)->where('store', 'hollywood')->whereNull('repeat_of')->where('repeat_weekly', true)->orderBy('id')->first();
        if (!$hw) {
            $this->line('No Hollywood window task found; nothing to do.');
            return 0;
        }

        foreach (['hollywood', 'pico'] as $store) {
            $task = $store === 'hollywood' ? $hw
                : WeeklyTask::where('title', self::TITLE)->where('store', 'pico')->whereNull('repeat_of')->where('repeat_weekly', true)->orderBy('id')->first();

            $shifts = SlingShift::with('user')
                ->where('event_type', SlingShift::TYPE_SHIFT)
                ->where('published', true)
                ->whereNotNull('erp_user_id')
                ->whereDate('dtstart', $today->toDateString())
                ->where('location_name', 'like', '%' . $store . '%')
                ->orderBy('dtstart')
                ->get()
                ->filter(function ($s) {
                    return $s->user && $s->user->status === 'active';
                });
            if ($shifts->isEmpty()) {
                $this->line(strtoupper($store) . ': nobody on the schedule today, left as is.');
                continue;
            }
            $noon = $today->copy()->setTimeFromTimeString(self::MORNING_ENDS);
            $manolo = $shifts->first(function ($s) use ($noon) {
                return (int) $s->erp_user_id === self::MANOLO && $s->dtstart->lt($noon);
            });
            $pick = $manolo ?: $shifts->first();
            $userId = (int) $pick->erp_user_id;
            $who = trim($pick->user->first_name . ' ' . $pick->user->last_name) . " (#{$userId}, " . $pick->dtstart->format('g:ia') . ')';

            if ($dry) {
                $this->line(strtoupper($store) . ': ' . ($task ? "task #{$task->id}" : 'new task') . " -> {$who}");
                continue;
            }

            if (!$task) {
                $task = $hw->replicate();
                $task->store = 'pico';
                $task->requires_photo = 0; // Sarah 12/16: no photo needed
                $task->description = "Every Monday at Pico. The list is picked from sales data (best sellers in stock at Pico over the last 3 weeks), so it is the same no matter who does it.\n\n"
                    . "1. Open the Window Display page: https://playlist.nivessa.com/window-display?store=pico\n"
                    . "2. Endcaps: put the titles under each Endcap on the two vinyl endcaps, #1 in the most visible spot. Leave titles that are already there; take out anything not on the list and put it back in its section.\n"
                    . "3. Walls: face out the titles under Walls on the walls, in the order shown.\n"
                    . "4. CDs: put the CDs under CD displays in the CD displays.\n"
                    . "5. Each card shows the section to pull it from and how many we have. If a title is not where it should be, tap Not here on its card: Clarissa gets a task to find it and the next title moves up.\n"
                    . "\nDone when: endcaps and walls match this week's list.";
                $task->save();
            }

            // The root carries the assignee into future weeks; this week's
            // copy (made by the Tasks rollover) gets it too. Rolling over
            // here first means this week's copy exists and starts today.
            $task->assignees()->sync([$userId]);
            try {
                TaskController::myOpenAssignedTasks($task->business_id, $userId);
            } catch (\Throwable $e) {
                Log::info('AssignWindowDisplayOpeners rollover: ' . $e->getMessage());
            }
            $week = WeeklyTask::where(function ($q) use ($task) {
                    $q->where('id', $task->id)->orWhere('repeat_of', $task->id);
                })
                ->where('status', '!=', 'complete')
                ->whereDate('start_date', '<=', $today->toDateString())
                ->orderByDesc('start_date')->first();
            if (!$week) {
                $this->line(strtoupper($store) . ": task #{$task->id} -> {$who} (no copy for this week yet)");
                continue;
            }
            $current = $week->assignees()->pluck('users.id')->map(function ($id) { return (int) $id; })->all();
            if ($current === [$userId]) {
                $this->line(strtoupper($store) . ": task #{$week->id} already with {$who}");
                continue;
            }
            $week->assignees()->sync([$userId]);
            $task = $week;
            PendingAssignmentText::create([
                'weekly_task_id' => $task->id,
                'user_id' => $userId,
                'message' => "You're on the window display this week: \"" . self::TITLE . "\". " . action('TaskController@edit', $task->id),
            ]);
            Log::info("AssignWindowDisplayOpeners: {$store} task #{$task->id} -> {$who}");
            $this->line(strtoupper($store) . ": task #{$task->id} -> {$who}");
        }
        return 0;
    }
}
