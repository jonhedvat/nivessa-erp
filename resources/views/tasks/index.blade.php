@extends('layouts.app')
@section('title', 'Tasks')

@section('content')
@include('tasks.partials.asana_styles')
<style>
.as-all .as-cols, .as-all .as-row { grid-template-columns: minmax(0, 1fr) 132px 150px 96px 96px 104px 120px 64px; }
.as-all .as-row { cursor: default; }
.as-sort { color: #6d6e6f !important; text-decoration: none !important; white-space: nowrap; }
.as-sort .fa { margin-left: 3px; opacity: .5; }
.as-sort:hover, .as-sort.on { color: #1e1f21 !important; }
.as-sort.on .fa { opacity: 1; }
.as-sec-acts { margin-left: 6px; opacity: 0; transition: opacity .1s; }
.as-section-h:hover .as-sec-acts { opacity: 1; }
.as-sec-name[contenteditable=true] { outline: 1px solid #4573d2; border-radius: 4px; padding: 0 4px; cursor: text; }
.as-add-section { padding: 14px 16px 18px; }
.as-add-section button { border: 0; background: none; color: #6d6e6f; font-size: 15px; font-weight: 600; padding: 4px 0; cursor: pointer; }
.as-add-section button:hover { color: #1e1f21; }
.as-add-section input { border: 1px solid #4573d2; border-radius: 6px; padding: 6px 10px; font-size: 15px; font-weight: 600; width: 320px; max-width: 100%; }
.as-row.as-dragging { opacity: .4; }
.as-section.as-drop-over .as-rows { outline: 2px dashed #4573d2; outline-offset: -2px; background: #f1f5fd; }
.as-move-sec { border: 1px solid #edeae9; border-radius: 6px; padding: 2px 6px; font-size: 12px; margin-left: 4px; }
.as-tname { display: flex; flex-direction: column; min-width: 0; }
.as-tname .as-line { display: flex; align-items: center; gap: 8px; min-width: 0; }
.as-tname .as-desc { color: #6d6e6f; font-size: 12px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.as-note-btn { border: 0; background: none; color: #9ca6af; font-size: 12px; padding: 0 4px; cursor: pointer; white-space: nowrap; }
.as-note-btn:hover { color: #1e1f21; }
.as-detail { display: none; border-top: 1px solid #edeae9; background: #fafafa; padding: 12px 16px 14px 46px; font-size: 13px; }
.as-detail.open { display: block; }
.as-detail .as-who { color: #6d6e6f; font-size: 12px; margin-bottom: 8px; }
.as-detail .as-n { margin-bottom: 6px; display: flex; gap: 8px; align-items: flex-start; }
.as-detail .as-n .as-avatar { margin-top: 1px; }
.as-detail form { display: flex; gap: 6px; margin-top: 8px; max-width: 520px; }
.as-detail input[type=text] { flex: 1; border: 1px solid #edeae9; border-radius: 6px; padding: 5px 10px; font-size: 13px; }
.as-detail button[type=submit] { border: 0; background: #4573d2; color: #fff; border-radius: 6px; padding: 5px 12px; font-size: 13px; }
.as-search { width: 200px !important; padding: 0 10px !important; }
.as-check-lbl { display: inline-flex; align-items: center; gap: 6px; font-size: 13px; color: #1e1f21; margin: 0; font-weight: 400; cursor: pointer; }
@media (max-width: 767px) { .as-search { width: 100% !important; } .as-all .as-row { grid-template-columns: minmax(0, 1fr) auto; } .as-detail { padding-left: 16px; } }
</style>

<section class="content">
<div class="as-wrap">

    <div class="as-head">
        <div>
            <h1 class="as-title">{{ $store ? ($storeLabels[$store] ?? ucfirst($store)) . ' Tasks' : 'All Tasks' }}</h1>
            <div class="as-sub">Everything on the team's list today and this week.</div>
        </div>
    </div>

    @include('tasks.partials.asana_nav')

    @if(session('status'))
        <div class="alert alert-{{ session('status.success') ? 'success' : 'danger' }}">{{ session('status.msg') }}</div>
    @endif

    @php
        $vq = request()->except(['status', 'page']);
        $viewUrls = [
            'incomplete' => action('TaskController@index') . '?' . http_build_query(array_merge($vq, ['status' => 'incomplete'])),
            'completed' => action('TaskController@index') . '?' . http_build_query(array_merge($vq, ['status' => 'complete'])),
            'all' => action('TaskController@index') . '?' . http_build_query(array_merge($vq, ['status' => 'all'])),
        ];
        $viewCurrent = $status === 'incomplete' ? 'incomplete' : ($status === 'complete' ? 'completed' : 'all');
    @endphp
    <div class="as-toolbar">
        <div class="as-tools">
            <a href="{{ action('TaskController@create') }}{{ $store === 'admin' ? '?store=admin' : '' }}" class="as-btn"><i class="fa fa-plus"></i> Add task</a>
            @include('tasks.partials.asana_view_toggle')
        </div>
        <form method="GET" action="{{ action('TaskController@index') }}" class="as-tools">
            <input type="hidden" name="status" value="{{ $status ?: 'all' }}">
            <input type="search" name="q" value="{{ $search }}" class="as-filter as-search" placeholder="Search tasks" aria-label="Search tasks">
            @if($canToggleStore)
                <select name="store" class="as-filter" onchange="this.form.submit()">
                    <option value="" @if(!$store) selected @endif>All stores</option>
                    @foreach($storeLabels as $key => $label)
                        <option value="{{ $key }}" @if($store === $key) selected @endif>{{ $label }}</option>
                    @endforeach
                    @if(\App\Http\Controllers\TaskController::canSeeAdminBoard())
                        <option value="admin" @if($store === 'admin') selected @endif>Admin</option>
                    @endif
                </select>
            @elseif($store)
                <input type="hidden" name="store" value="{{ $store }}">
                <span class="as-chip">{{ $storeLabels[$store] ?? ucfirst($store) }}</span>
            @endif
            <select name="type" class="as-filter" onchange="this.form.submit()">
                <option value="" @if(!$type) selected @endif>Today + this week</option>
                <option value="daily" @if($type === 'daily') selected @endif>Today</option>
                <option value="weekly" @if($type === 'weekly') selected @endif>This week</option>
            </select>
            <select name="priority" class="as-filter" onchange="this.form.submit()">
                <option value="" @if(!$priority) selected @endif>Any priority</option>
                @foreach($priorityLabels as $key => $label)
                    <option value="{{ $key }}" @if($priority === $key) selected @endif>{{ $label }} priority</option>
                @endforeach
            </select>
            <label class="as-chip {{ $assignedToMe ? 'on' : '' }}">
                <input type="checkbox" name="assigned_to_me" value="1" onchange="this.form.submit()" @if($assignedToMe) checked @endif style="display:none;">
                <i class="fa fa-user"></i> Just mine
            </label>
            @if($canToggleStore)
                <a href="{{ url('/admin/task-store-assignments') }}" class="as-icon-btn" title="Store assignments"><i class="fa fa-cog"></i></a>
            @endif
        </form>
    </div>

    @php
        $groups = [
            'daily' => 'Today',
            'weekly' => 'This week',
        ];
        $sectionIds = $sections->pluck('id')->all();
        $inSection = function ($t) use ($sectionIds) { return !empty($t->task_section_id) && in_array($t->task_section_id, $sectionIds); };
        $byType = $tasks->getCollection()->reject($inSection)->groupBy('task_type');
        $bySection = $tasks->getCollection()->filter($inSection)->groupBy('task_section_id');
        $allGroups = [];
        foreach ($groups as $gk => $gt) {
            if (!$type || $type === $gk) {
                $allGroups[] = ['title' => $gt, 'rows' => $byType->get($gk, collect()), 'section' => null];
            }
        }
        foreach ($sections as $sec) {
            $allGroups[] = ['title' => $sec->name, 'rows' => $bySection->get($sec->id, collect()), 'section' => $sec];
        }
    @endphp

    <div class="as-table as-all">
        <div class="as-cols">
            @php
                $sq = request()->except(['sort', 'dir', 'page']);
                $sortCols = ['title' => 'Task name', 'status' => 'Status', 'due' => 'Due date', 'created' => 'Date created', 'priority' => 'Priority', 'store' => 'Store'];
            @endphp
            @foreach($sortCols as $sk => $sl)
                @php
                    $nextDir = ($sort === $sk && $dir === 'desc') ? 'asc' : 'desc';
                @endphp
                <div><a class="as-sort {{ $sort === $sk ? 'on' : '' }}" href="{{ action('TaskController@index') }}?{{ http_build_query(array_merge($sq, ['sort' => $sk, 'dir' => $nextDir])) }}">{{ $sl }} <i class="fa {{ $sort === $sk ? ($dir === 'asc' ? 'fa-caret-up' : 'fa-caret-down') : 'fa-sort' }}"></i></a></div>
            @endforeach
            <div>Assignees</div><div></div>
        </div>

        @foreach($allGroups as $g)
            @php
                $rows = $g['rows'];
                $title = $g['title'];
                $sec = $g['section'];
            @endphp
            <div class="as-section" data-section="{{ $sec ? $sec->id : '' }}">
                <div class="as-section-h"><span class="as-caret"><i class="fa fa-caret-down"></i></span> <span class="as-sec-name">{{ $title }}</span> <span class="as-count">{{ $rows->where('status', '!=', 'complete')->count() }} open{{ $rows->where('status', 'complete')->count() ? ', ' . $rows->where('status', 'complete')->count() . ' done' : '' }}</span>
                    @if($sec)
                        <span class="as-sec-acts">
                            <button type="button" class="as-icon-btn" data-sec-rename="{{ $sec->id }}" title="Rename section"><i class="fa fa-pencil"></i></button>
                            <button type="button" class="as-icon-btn del" data-sec-delete="{{ $sec->id }}" title="Delete section"><i class="fa fa-trash"></i></button>
                        </span>
                    @endif
                </div>
                <div class="as-rows">
                    @forelse($rows as $t)
                        @php
                            $due = \App\Http\Controllers\TeamProgressController::dueAt($t);
                            $isDone = $t->status === 'complete';
                        @endphp
                        <div class="as-row {{ $isDone ? 'done' : '' }}" draggable="true" data-task="{{ $t->id }}">
                            <div>
                                @if($isDone)
                                    <span class="as-check done" title="Completed{{ $t->completedBy ? ' by ' . $t->completedBy->user_full_name : '' }}">{!! \App\Http\Controllers\TeamProgressController::CHECK_SVG !!}</span>
                                @else
                                    <button type="button" class="as-check" title="Mark complete" data-url="{{ action('TaskController@updateStatus', $t->id) }}" data-edit="{{ action('TaskController@edit', $t->id) }}">{!! \App\Http\Controllers\TeamProgressController::CHECK_SVG !!}</button>
                                @endif
                                <div class="as-tname">
                                    <div class="as-line">
                                        <a class="as-name" href="{{ action('TaskController@edit', $t->id) }}">{{ $t->title }}</a>
                                        @if($t->repeat_daily || $t->repeat_weekly || $t->repeat_of)
                                            <span class="as-meta" title="Repeats"><i class="fa fa-repeat"></i></span>
                                        @endif
                                        @if($t->requires_photo)
                                            <span class="as-meta" title="{{ $t->photo_confirmed_at ? 'Photo confirmed' : 'Needs a photo in #taskphotos' }}"><i class="fa fa-camera" style="color:{{ $t->photo_confirmed_at ? '#58a182' : '#c92f54' }}"></i></span>
                                        @endif
                                        @if($t->project_id && $t->project)
                                            <a href="{{ action('ProjectController@edit', $t->project_id) }}" class="as-pill as-tag as-hide-sm" style="text-decoration:none;" title="Project"><i class="fa fa-list-ul"></i> {{ \Illuminate\Support\Str::limit($t->project->title, 24) }}</a>
                                        @endif
                                        @if(stripos($t->title, 'Change run') === 0 || $t->title === \App\Http\Controllers\TaskController::CHANGE_RUN_FOLLOWUP_TITLE)
                                            <a href="{{ url('/change-run') }}" class="as-pill as-tag" style="text-decoration:none;"><i class="fa fa-external-link"></i> Open change run</a>
                                        @endif
                                        <button type="button" class="as-note-btn" data-toggle-detail="d{{ $t->id }}" title="Notes and details"><i class="fa fa-comment-o"></i>@if($t->notes->count()) {{ $t->notes->count() }}@endif</button>
                                    </div>
                                    @if($t->description)
                                        <div class="as-desc" title="{{ $t->description }}">{{ $t->description }}</div>
                                    @endif
                                </div>
                            </div>
                            <div>
                                <form action="{{ action('TaskController@updateStatus', $t->id) }}" method="POST" style="margin:0;">
                                    @csrf
                                    <select name="status" class="as-status as-st-{{ $t->status }}" onchange="this.form.submit()">
                                        <option value="not_started" @if($t->status === 'not_started') selected @endif>Not started</option>
                                        <option value="in_progress" @if($t->status === 'in_progress') selected @endif>In progress</option>
                                        <option value="complete" @if($t->status === 'complete') selected @endif>Complete</option>
                                    </select>
                                </form>
                            </div>
                            <div class="as-hide-sm">
                                @if($t->no_due_date)
                                    <span class="as-meta">No due date</span>
                                @endif
                                @if($due)
                                    <span class="{{ !$isDone && $due->lt(now()) ? 'as-due-late' : ($due->isToday() ? 'as-due-today' : '') }}">
                                        @if($t->task_type === 'weekly')
                                            {{ $t->start_date->format('M j') }} - {{ $t->end_date->format('M j') }}
                                        @else
                                            {{ $due->isToday() ? 'Today' : ($due->isYesterday() ? 'Yesterday' : ($due->isTomorrow() ? 'Tomorrow' : $due->format('M j'))) }}
                                        @endif
                                        @if($t->due_time)
                                            {{ $due->format('g:i A') }}
                                        @endif
                                    </span>
                                @endif
                            </div>
                            <div class="as-hide-sm" title="{{ $t->created_at ? $t->created_at->format('m/d/y g:i A') : '' }}">{{ $t->created_at ? $t->created_at->format('m/d/y') : '' }}</div>
                            <div class="as-hide-sm"><span class="as-pill as-p-{{ $t->priority }}">{{ $priorityLabels[$t->priority] ?? ucfirst($t->priority) }}</span></div>
                            <div class="as-hide-sm"><span class="as-pill as-tag">{{ $t->store ? ($storeLabels[$t->store] ?? ucfirst($t->store)) : 'Both' }}</span></div>
                            <div class="as-hide-sm">
                                @if($t->assignees->count())
                                    <span class="as-avatars">
                                        @foreach($t->assignees->take(3) as $a)
                                            {!! \App\Http\Controllers\TeamProgressController::avatar($a->id, trim($a->first_name . ' ' . $a->last_name), 'sm') !!}
                                        @endforeach
                                    </span>
                                    @if($t->assignees->count() > 3)
                                        <span class="as-meta" style="margin-left:4px;">+{{ $t->assignees->count() - 3 }}</span>
                                    @endif
                                @else
                                    <span class="as-meta">Unassigned</span>
                                @endif
                            </div>
                            <div class="as-acts">
                                <a href="{{ action('TaskController@edit', $t->id) }}" class="as-icon-btn" title="Edit"><i class="fa fa-pencil"></i></a>
                                @if(\App\Http\Controllers\TeamProgressController::canDelete($t))
                                <form action="{{ action('TaskController@destroy', $t->id) }}" method="POST" style="display:inline;margin:0;" onsubmit="return confirm('Delete this task?');">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="as-icon-btn del" title="Delete"><i class="fa fa-trash"></i></button>
                                </form>
                                @endif
                            </div>
                        </div>
                        <div class="as-detail" id="d{{ $t->id }}">
                            <div class="as-who">
                                Created by {{ $t->creator->user_full_name ?? 'someone' }}
                                @if($t->startedBy)
                                    &middot; Started by {{ $t->startedBy->user_full_name }}{{ $t->started_at ? ', ' . $t->started_at->format('M j g:i A') : '' }}
                                @endif
                                @if($t->completedBy)
                                    &middot; Completed by {{ $t->completedBy->user_full_name }}{{ $t->completed_at ? ', ' . $t->completed_at->format('M j g:i A') : '' }}
                                @endif
                            </div>
                            @if($sections->count())
                                <div class="as-who">
                                    Section:
                                    <select class="as-move-sec" data-task="{{ $t->id }}">
                                        <option value="">{{ $t->task_type === 'weekly' ? 'This week' : 'Today' }}</option>
                                        @foreach($sections as $so)
                                            <option value="{{ $so->id }}" @if($t->task_section_id == $so->id) selected @endif>{{ $so->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @endif
                            @foreach($t->notes as $note)
                                <div class="as-n">
                                    {!! \App\Http\Controllers\TeamProgressController::avatar($note->user_id, $note->author ? trim($note->author->first_name . ' ' . $note->author->last_name) : 'Someone', 'sm') !!}
                                    <div>
                                        <strong>{{ $note->author ? trim($note->author->first_name . ' ' . $note->author->last_name) : 'Someone' }}</strong>
                                        <span class="as-meta">{{ $note->created_at->diffForHumans() }}</span>
                                        <div>{{ $note->note }}</div>
                                    </div>
                                </div>
                            @endforeach
                            <form action="{{ action('TaskController@addNote', $t->id) }}" method="POST">
                                @csrf
                                <input type="text" name="note" placeholder="Add a note..." maxlength="2000" required>
                                <button type="submit">Add</button>
                            </form>
                        </div>
                    @empty
                        <div class="as-empty">{{ $sec ? 'Drag tasks here.' : 'No tasks here. Click "Add task" to create one.' }}</div>
                    @endforelse
                </div>
            </div>
        @endforeach
        <div class="as-add-section">
            <button type="button" id="asAddSecBtn"><i class="fa fa-plus"></i> Add section</button>
            <input type="text" id="asAddSecInput" maxlength="120" placeholder="Section name, then Enter" style="display:none;">
        </div>
    </div>

    <div class="text-center">{{ $tasks->links() }}</div>

</div>
</section>

@include('tasks.partials.asana_script')
<script>
(function () {
    var token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    var base = @json(url('/tasks'));
    var curStore = @json($store);
    function send(method, url, data) {
        var body = new FormData();
        Object.keys(data || {}).forEach(function (k) { body.append(k, data[k] == null ? '' : data[k]); });
        if (method !== 'POST') { body.append('_method', method); }
        return fetch(url, { method: 'POST', headers: { 'X-CSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }, body: body, credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.json(); });
    }
    function fail() { alert('Could not save that. Try again.'); }

    var addBtn = document.getElementById('asAddSecBtn'), addIn = document.getElementById('asAddSecInput');
    if (addBtn) {
        addBtn.addEventListener('click', function () { addBtn.style.display = 'none'; addIn.style.display = 'inline-block'; addIn.focus(); });
        addIn.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { addIn.value = ''; addIn.style.display = 'none'; addBtn.style.display = ''; }
            if (e.key !== 'Enter' || !addIn.value.trim()) { return; }
            e.preventDefault();
            addIn.disabled = true;
            send('POST', base + '/sections', { name: addIn.value.trim(), store: curStore || '' })
                .then(function () { location.reload(); }, function () { addIn.disabled = false; fail(); });
        });
        addIn.addEventListener('blur', function () { if (!addIn.value.trim()) { addIn.style.display = 'none'; addBtn.style.display = ''; } });
    }

    document.querySelectorAll('[data-sec-rename]').forEach(function (b) {
        b.addEventListener('click', function (e) {
            e.stopPropagation();
            var name = b.closest('.as-section-h').querySelector('.as-sec-name');
            var old = name.textContent;
            name.contentEditable = 'true';
            name.focus();
            document.getSelection().selectAllChildren(name);
            function done(save) {
                name.contentEditable = 'false';
                name.onkeydown = name.onblur = null;
                var v = name.textContent.trim();
                if (!save || !v || v === old) { name.textContent = old; return; }
                send('PUT', base + '/sections/' + b.dataset.secRename, { name: v }).catch(function () { name.textContent = old; fail(); });
            }
            name.onclick = function (ev) { ev.stopPropagation(); };
            name.onkeydown = function (ev) {
                if (ev.key === 'Enter') { ev.preventDefault(); done(true); }
                if (ev.key === 'Escape') { done(false); }
            };
            name.onblur = function () { done(true); };
        });
    });
    document.querySelectorAll('[data-sec-delete]').forEach(function (b) {
        b.addEventListener('click', function (e) {
            e.stopPropagation();
            if (!confirm('Delete this section? Its tasks move back to Today / This week.')) { return; }
            send('DELETE', base + '/sections/' + b.dataset.secDelete).then(function () { location.reload(); }, fail);
        });
    });

    document.querySelectorAll('.as-move-sec').forEach(function (sel) {
        sel.addEventListener('change', function () {
            send('POST', base + '/' + sel.dataset.task + '/section', { section_id: sel.value }).then(function () { location.reload(); }, fail);
        });
    });

    var dragged = null;
    document.querySelectorAll('.as-row[draggable]').forEach(function (row) {
        row.addEventListener('dragstart', function (e) {
            dragged = row;
            row.classList.add('as-dragging');
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', row.dataset.task);
        });
        row.addEventListener('dragend', function () {
            row.classList.remove('as-dragging');
            document.querySelectorAll('.as-drop-over').forEach(function (s) { s.classList.remove('as-drop-over'); });
        });
    });
    document.querySelectorAll('.as-section').forEach(function (sec) {
        sec.addEventListener('dragover', function (e) { if (dragged) { e.preventDefault(); sec.classList.add('as-drop-over'); } });
        sec.addEventListener('dragleave', function (e) { if (!sec.contains(e.relatedTarget)) { sec.classList.remove('as-drop-over'); } });
        sec.addEventListener('drop', function (e) {
            e.preventDefault();
            sec.classList.remove('as-drop-over');
            var from = dragged ? dragged.closest('.as-section') : null;
            if (!dragged || from === sec || (!from.dataset.section && !sec.dataset.section)) { return; }
            var row = dragged, detail = document.getElementById('d' + row.dataset.task);
            var rows = sec.querySelector('.as-rows');
            var empty = rows.querySelector('.as-empty');
            if (empty) { empty.remove(); }
            rows.appendChild(row);
            if (detail) { rows.appendChild(detail); }
            send('POST', base + '/' + row.dataset.task + '/section', { section_id: sec.dataset.section || '' }).catch(function () { fail(); location.reload(); });
        });
    });
})();
document.querySelectorAll('[data-toggle-detail]').forEach(function (b) {
    b.addEventListener('click', function () {
        var d = document.getElementById(b.getAttribute('data-toggle-detail'));
        if (d) { d.classList.toggle('open'); }
    });
});
</script>
@stop
