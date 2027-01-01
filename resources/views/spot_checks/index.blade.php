@extends('layouts.app')
@section('title', 'Section Standards')

@section('content')
@include('spot_checks.style')
@php
    $due = count(array_filter($sections, function ($s) { return $s['due']; }));
    $every = $weeks === 1 ? 'every week' : 'every ' . $weeks . ' weeks';
    $open = array_values(array_filter($sections, function ($s) { return !$s['people']; }));
    $assignUrl = function ($id = null) use ($store) {
        return url('/manager-dashboard') . '?' . http_build_query(array_filter(['store' => $store, 'section' => $id])) . '#md-sections';
    };
    $gradeUrl = function ($key, $val) use ($store) {
        return url('/section-standards/grade') . '?' . http_build_query(['store' => $store, $key => $val]);
    };
@endphp
<div class="sc">
    <h1>Section Standards: {{ $stores[$store] }}</h1>
    <p class="lead">Each section is graded {{ $every }}. {{ $due }} of {{ count($sections) }} {{ count($sections) === 1 ? 'section is' : 'sections are' }} due now.</p>

    <div class="bar">
        @if($canSwitch)
            @foreach($stores as $k => $label)
                <a class="btn2 {{ $k === $store ? 'on' : '' }}" href="{{ url('/section-standards') }}?store={{ $k }}">{{ $label }}</a>
            @endforeach
        @endif
        <a class="btn2" href="{{ $assignUrl() }}">Assign people to sections</a>
        <a class="btn2" href="{{ url('/section-standards/mine') }}">My own results</a>
        @if($canSchedule)
            <form method="POST" action="{{ url('/section-standards/schedule') }}" style="margin-left:auto;">
                {{ csrf_field() }}
                <input type="hidden" name="store" value="{{ $store }}">
                <label class="dim" style="font-weight:400;margin:0;">How often, both stores:
                    <select name="weeks" onchange="this.form.submit()" style="min-height:40px;border:1px solid #CDBF9C;border-radius:8px;padding:0 8px;background:#fff;color:#1F1B16;">
                        @foreach(\App\Utils\SpotChecks::WEEK_CHOICES as $w)
                            <option value="{{ $w }}" {{ $w === $weeks ? 'selected' : '' }}>{{ $w === 1 ? 'Every week' : 'Every ' . $w . ' weeks' }}</option>
                        @endforeach
                    </select>
                </label>
            </form>
        @endif
    </div>

    @if($open)
        <div class="card" id="sc-open" style="background:#FFF9DB;border-color:#E8CF68;">
            <strong>{{ count($open) === 1 ? '1 section has' : count($open) . ' sections have' }} nobody assigned.</strong> Pick one to put someone on it:
            <div class="bar" style="margin:10px 0 0;">
                @foreach($open as $s)
                    <a class="btn2" href="{{ $assignUrl($s['id']) }}">{{ $s['name'] }}</a>
                @endforeach
            </div>
        </div>
    @endif

    @if(!$sections)
        <div class="card">There are no sections for {{ $stores[$store] }} yet. <a href="{{ url('/manager-dashboard') }}?store={{ $store }}#md-sections">Add sections and put people on them</a>, then come back here to grade them.</div>
    @else
        <div class="card">
            <h2>By person</h2>
            <div class="dim" style="margin-bottom:10px;">Grade every section someone is on, one after another.</div>
            @forelse($people as $p)
                <div class="line">
                    <div><strong>{{ $p['name'] }}</strong>
                        @if($p['due'])<span class="tag due">{{ $p['due'] }} due</span>@else<span class="tag ok">Up to date</span>@endif
                        <div class="dim">{{ implode(', ', array_column($p['sections'], 'name')) }}@if($p['avg'] !== null) &middot; average {{ $p['avg'] }}/10 @endif</div>
                    </div>
                    <a class="btn2 {{ $p['due'] ? 'go' : '' }}" href="{{ $gradeUrl('person', $p['id']) }}">Check {{ count($p['sections']) === 1 ? '1 section' : 'all ' . count($p['sections']) . ' sections' }}</a>
                </div>
            @empty
                <div class="line"><div>Nobody is on a section yet. <a href="{{ url('/manager-dashboard') }}?store={{ $store }}#md-sections">Put people on sections</a></div></div>
            @endforelse
        </div>

        <div class="card">
            <h2>By section</h2>
            <div class="dim" style="margin-bottom:10px;"><a href="{{ url('/manager-dashboard') }}?store={{ $store }}#md-sections">Add sections or change who is on them</a></div>
            @foreach($sections as $s)
                <div class="line">
                    <div><strong>{{ $s['name'] }}</strong>
                        @if($s['due'])<span class="tag due">Due</span>@else<span class="tag ok">Next {{ $s['next']->format('M j') }}</span>@endif
                        @if($s['requirements'] === '')<span class="tag">No requirements yet</span>@endif
                        <div class="dim">{{ $s['people'] ? implode(', ', array_intersect_key($names, array_flip($s['people']))) : 'Nobody is on this section' }}
                            &middot; {{ $s['last'] ? 'last checked ' . \Carbon\Carbon::parse($s['last']->created_at)->format('M j') . ', ' . $s['last']->avg . '/10' : 'never checked' }}</div>
                    </div>
                    <a class="btn2 {{ $s['due'] ? 'go' : '' }}" href="{{ $gradeUrl('section', $s['id']) }}">Check section</a>
                </div>
            @endforeach
        </div>
    @endif

    @if($recent)
        <div class="card">
            <h2>Finished checks</h2>
            @foreach($recent as $c)
                <details style="border-top:1px solid #F0E9DA;padding:6px 0;">
                    <summary>{{ $c->section_name }}: {{ $c->avg }}/10 <span class="dim" style="font-weight:400;">{{ \Carbon\Carbon::parse($c->created_at)->format('M j, Y') }} by {{ $c->by }}</span></summary>
                    @include('spot_checks.result')
                    <div class="dim" style="margin-top:10px;">
                        @forelse($c->told as $t)
                            <div>{{ trim($t->first_name . ' ' . $t->last_name) }}: {{ $t->seen_at ? 'saw it ' . \Carbon\Carbon::parse($t->seen_at)->format('M j, g:i A') : 'not opened yet' }}</div>
                        @empty
                            <div>Nobody was on this section, so nobody was alerted.</div>
                        @endforelse
                    </div>
                    <form method="POST" action="{{ url('/section-standards/' . $c->id . '/delete') }}" onsubmit="return confirm('Remove this check? The people on the section will no longer see it.');">
                        {{ csrf_field() }}
                        <input type="hidden" name="store" value="{{ $store }}">
                        <button type="submit" class="linkbtn">Remove this check</button>
                    </form>
                </details>
            @endforeach
        </div>
    @endif
</div>
@endsection
