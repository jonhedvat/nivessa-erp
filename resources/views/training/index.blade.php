@extends('layouts.app')
@section('title', 'Training')

@section('content')
@include('training._styles')
<div class="tr">
    <div class="tr-hero" style="background-image: url('{{ asset('img/training/hero.webp') }}')">
        <div>
            <div class="tr-in">
                <img src="{{ asset('img/nivessa-logo.png') }}" alt="Nivessa">
                <h1>Learn how we do things at Nivessa</h1>
                <p>Short lessons with questions, from saying hello to closing the store. The whole training takes about {{ $hours }}. Stop any time and pick up where you left off.</p>
                <div class="tr-hero-btns">
                    @if($next)
                        <a class="tr-btn" href="{{ route('training.show', $next['slug']) }}">{{ $done ? 'Next' : 'Start' }}: {{ $next['title'] }}</a>
                    @endif
                    @if($canTeam)
                        <a class="tr-btn plain" href="{{ route('training.team') }}">See team progress</a>
                    @endif
                </div>
            </div>
        </div>
    </div>
    <div class="tr-strip">
        <div class="tr-in">
            <span>{{ $done === $total ? 'You finished every module' : $done . ' of ' . $total . ' modules done' }}</span>
            <div class="tr-bar"><i style="width: {{ $total ? round(100 * $done / $total) : 0 }}%"></i></div>
        </div>
    </div>

    @foreach($tracks as $key => $track)
        <section class="tr-track">
            <div class="tr-in">
                <div class="tr-side">
                    <img class="tr-photo" src="{{ asset('img/training/' . $key . '.webp') . '?v=2' }}" alt="" loading="lazy">
                    <h2><span class="tr-mark">{{ $track['title'] }}</span></h2>
                    <p>{{ $track['note'] }}</p>
                    <span class="tr-count">{{ $track['done'] }} of {{ count($track['modules']) }} done</span>
                </div>
                <div class="tr-list">
                    @php $part = null; @endphp
                    @foreach($track['modules'] as $m)
                        @if($m['part'] && $m['part'] !== $part)
                            <h3 class="tr-part">{{ $m['part'] }} <span>{{ $track['parts'][$m['part']] }} minutes</span></h3>
                            @php $part = $m['part']; @endphp
                        @endif
                        <a class="tr-mod {{ $m['result'] ? 'is-done' : '' }}" href="{{ route('training.show', $m['slug']) }}">
                            <strong>{{ $m['title'] }}</strong>
                            <span>{{ $m['summary'] }}</span>
                            @if($m['result'])
                                <em>✓ Done {{ $m['finished'] }}<br>Grade: {{ round(100 * $m['result']['score'] / max(1, $m['result']['total'])) }}%</em>
                            @else
                                <em>{{ $m['minutes'] }} minutes</em>
                            @endif
                        </a>
                    @endforeach
                </div>
            </div>
        </section>
    @endforeach

    <div class="tr-guides"><div class="tr-in">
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
    </div></div>
</div>
@endsection
