@extends('layouts.app')
@section('title', 'My Section Standards')

@section('content')
@include('spot_checks.style')
@php
    // Sections they are on now first, then any they were graded on before.
    $blocks = [];
    foreach ($sections as $s) {
        $blocks[$s['id']] = ['name' => $s['name'], 'requirements' => (string) ($s['requirements'] ?? ''), 'current' => true];
    }
    foreach ($bySection as $sid => $list) {
        if (!isset($blocks[$sid])) {
            $blocks[$sid] = ['name' => $list[0]->section_name, 'requirements' => '', 'current' => false];
        }
    }
    uksort($blocks, function ($a, $b) use ($bySection, $new) {
        $n = function ($id) use ($bySection, $new) { return isset($bySection[$id]) && in_array($bySection[$id][0]->id, $new) ? 1 : 0; };
        return $n($b) <=> $n($a);
    });
@endphp
<div class="sc">
    @if($canGrade)<div style="margin-top:12px;"><a href="{{ url('/section-standards') }}">Back to Section Standards</a></div>@endif
    <h1>My Section Standards</h1>
    <p class="lead">Your manager's grades for the sections you look after.</p>

    @forelse($blocks as $sid => $b)
        @php
            $list = $bySection[$sid] ?? [];
            $c = $list[0] ?? null;
            $prev = $list[1] ?? null;
            $isNew = $c && in_array($c->id, $new);
        @endphp
        <div class="card {{ $isNew ? 'is-new' : '' }}">
            <h2>{{ $b['name'] }} @if($isNew)<span class="tag new">New</span>@endif @if(!$b['current'])<span class="tag">No longer your section</span>@endif</h2>
            @if($c)
                <div><strong style="font-size:20px;">{{ $c->avg }}/10</strong> average
                    @if($prev)<span class="dim">(last time {{ $prev->avg }}/10)</span>@endif
                    <div class="dim">Checked {{ \Carbon\Carbon::parse($c->created_at)->format('M j, Y') }} by {{ $c->by }}</div></div>
                @include('spot_checks.result')
            @else
                <div class="dim">Not checked yet.</div>
            @endif
            @if($b['requirements'] !== '')
                <div class="need"><strong>Requirements</strong>
{{ $b['requirements'] }}</div>
            @endif
            @if(count($list) > 1)
                <details>
                    <summary>Earlier checks ({{ count($list) - 1 }})</summary>
                    @foreach(array_slice($list, 1) as $c)
                        <div style="border-top:1px solid #F0E9DA;padding:10px 0;">
                            <strong>{{ \Carbon\Carbon::parse($c->created_at)->format('M j, Y') }}: {{ $c->avg }}/10</strong> <span class="dim">by {{ $c->by }}</span>
                            @if(in_array($c->id, $new))<span class="tag new">New</span>@endif
                            @include('spot_checks.result')
                        </div>
                    @endforeach
                </details>
            @endif
        </div>
    @empty
        <div class="card">You aren't on a section yet. When your manager puts you on one, its requirements and grades show here.</div>
    @endforelse
</div>
<script>
// Everything new is on this page now, so the red number can go.
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.js-spot-new').forEach(function (el) { el.remove(); });
});
</script>
@endsection
