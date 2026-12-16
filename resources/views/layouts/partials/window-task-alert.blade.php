{{-- Window display alert (Sarah 2026-12-16): the person who has this week's
     window task sees a bar on every ERP page until it's marked done.
     Never shown on the POS screen; any error here just hides the bar. --}}
@php
    $wtAlert = null;
    try {
        $wtUid = (int) auth()->id();
        $wtAlert = \Illuminate\Support\Facades\Cache::remember('window_task_alert:' . $wtUid . ':' . date('Ymd'), 300, function () use ($wtUid) {
            $t = \App\WeeklyTask::where('title', \App\Console\Commands\AssignWindowDisplayOpeners::TITLE)
                ->where('status', '!=', 'complete')
                ->whereDate('start_date', '<=', date('Y-m-d'))
                ->whereHas('assignees', function ($q) use ($wtUid) { $q->where('users.id', $wtUid); })
                ->orderBy('start_date')
                ->first(['id', 'store', 'start_date']);
            return $t ? ['id' => $t->id, 'store' => $t->store ?: 'hollywood', 'late' => $t->start_date->lt(\Carbon\Carbon::today())] : false;
        });
    } catch (\Throwable $e) {
        $wtAlert = null;
    }
@endphp
@if(!empty($wtAlert))
<div style="margin:8px 15px;padding:12px 16px;border-radius:10px;background:{{ $wtAlert['late'] ? '#b91c1c' : '#ea580c' }};color:#fff;font-size:15px;display:flex;flex-wrap:wrap;gap:10px;align-items:center;justify-content:space-between;">
    <span><strong>{{ $wtAlert['late'] ? 'Window display is overdue.' : 'You have the window display this week.' }}</strong>
        Change the {{ $wtAlert['store'] === 'pico' ? 'endcaps' : 'windows' }}, walls and CD displays, then mark the task done with a photo.</span>
    <span style="display:flex;gap:8px;">
        <a href="{{ url('/window-display?store=' . $wtAlert['store']) }}" style="background:#fff;color:#111827;padding:6px 12px;border-radius:6px;font-weight:600;text-decoration:none;">See the list</a>
        <a href="{{ action('TaskController@edit', $wtAlert['id']) }}" style="background:rgba(255,255,255,.18);color:#fff;padding:6px 12px;border-radius:6px;font-weight:600;text-decoration:none;border:1px solid #fff;">Mark done</a>
    </span>
</div>
@endif
