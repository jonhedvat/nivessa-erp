@extends('layouts.app')
@section('title', 'Training')

@section('content')
@include('training._styles')
<div class="tr">
    <div class="tr-top">
        <div>
            <h1>Training</h1>
            <p>Everything you need to know to work at Nivessa, in short lessons with questions.</p>
        </div>
        @if($canTeam)
            <a class="tr-btn plain" href="{{ route('training.team') }}">See team progress</a>
        @endif
    </div>

    <div class="tr-status">
        <div>
            <b>{{ $done === $total ? 'You finished every module' : 'You have finished ' . $done . ' of ' . $total . ' modules' }}</b>
            <div class="tr-bar"><i style="width: {{ $total ? round(100 * $done / $total) : 0 }}%"></i></div>
        </div>
        @if($next)
            <a class="tr-btn" href="{{ route('training.show', $next['slug']) }}">{{ $done ? 'Next' : 'Start' }}: {{ $next['title'] }}</a>
        @endif
    </div>

    @foreach($tracks as $track)
        <div class="tr-track">
            <div class="tr-track-head">
                <div>
                    <h2>{{ $track['title'] }}</h2>
                    <p>{{ $track['note'] }}</p>
                </div>
                <span class="tr-count">{{ $track['done'] }} of {{ count($track['modules']) }} done</span>
            </div>
            <div class="tr-grid">
                @foreach($track['modules'] as $m)
                    <a class="tr-mod {{ $m['result'] ? 'is-done' : '' }}" href="{{ route('training.show', $m['slug']) }}">
                        <strong>{{ $m['title'] }}</strong>
                        <span>{{ $m['summary'] }}</span>
                        @if($m['result'])
                            <em>✓ Done {{ $m['finished'] }}, {{ $m['result']['score'] }} of {{ $m['result']['total'] }} right</em>
                        @else
                            <em>About {{ $m['minutes'] }} minutes</em>
                        @endif
                    </a>
                @endforeach
            </div>
        </div>
    @endforeach

    <div class="tr-guides">
        <h2>All written guides</h2>
        <p>Look something up any time. You can also <a class="tr-link" href="{{ route('help.index') }}">search the handbook</a>.</p>
        <div class="tr-guides-cols">
            <section>
                <h3>Phones</h3>
                <a href="{{ url('/phone-playbook') }}">Phone Playbook</a>
            </section>
            @foreach($guides as $section => $items)
                <section>
                    <h3>{{ html_entity_decode($section, ENT_QUOTES) }}</h3>
                    @foreach($items as $g)
                        <a href="{{ route('help.show', $g['slug']) }}">{{ html_entity_decode($g['title'], ENT_QUOTES) }}</a>
                    @endforeach
                </section>
            @endforeach
        </div>
    </div>
</div>
@endsection
