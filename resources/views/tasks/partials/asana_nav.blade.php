<div class="as-nav">
    @php($asOnIndex = request()->segment(1) === 'tasks' && request()->segment(2) === null)
    <a href="{{ route('tasks.my') }}" class="as-main {{ request()->segment(2) === 'my' ? 'on' : '' }}"><i class="fa fa-check-circle-o"></i> My Tasks</a>
    <a href="{{ route('tasks.index', ['store' => 'hollywood']) }}" class="as-main {{ $asOnIndex && request()->input('store') === 'hollywood' ? 'on' : '' }}"><i class="fa fa-map-marker"></i> Hollywood Tasks</a>
    <a href="{{ route('tasks.index', ['store' => 'pico']) }}" class="as-main {{ $asOnIndex && request()->input('store') === 'pico' ? 'on' : '' }}"><i class="fa fa-map-marker"></i> Pico Tasks</a>
    <a href="{{ route('tasks.index') }}" class="as-main {{ $asOnIndex && !request()->filled('store') ? 'on' : '' }}"><i class="fa fa-list"></i> All Tasks</a>
    @if(\App\Http\Controllers\TaskController::canSeeAdminBoard())
        <a href="{{ route('tasks.index', ['store' => 'admin']) }}" class="as-main {{ $asOnIndex && request()->input('store') === 'admin' ? 'on' : '' }}"><i class="fa fa-briefcase"></i> Admin Tasks</a>
    @endif
    <span class="as-nav-sep"></span>
    <a href="{{ route('projects.index') }}" class="{{ request()->segment(2) === 'projects' ? 'on' : '' }}">Projects</a>
    @if(\App\Http\Controllers\TeamProgressController::canView())
        <a href="{{ route('tasks.team-progress') }}" class="{{ in_array(request()->segment(2), ['team-progress', 'staff-phones'], true) ? 'on' : '' }}">Team Progress</a>
    @endif
</div>
