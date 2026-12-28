@extends('layouts.app')
@section('title', 'Team training')

@section('content')
@include('training._styles')
<div class="tr">
  <div class="tr-top"><div class="tr-in" style="max-width: 1120px">
    <a class="tr-back tr-link" href="{{ route('training.index') }}">Back to Training</a>
    <h1>Team training</h1>
    <span>Who has finished what. Tap a count to see each grade and what is left. "First-try grade" is their score the first time they took it.</span>
  </div></div>
  <div class="tr-in" style="padding-top: 26px">

    <div class="tr-scroll">
        <table class="tr-table">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Finished</th>
                    @foreach(\App\Training\Modules::TRACKS as $label)
                        <th>{{ $label[0] }}</th>
                    @endforeach
                    <th>First-try grade</th>
                    <th>Last active</th>
                </tr>
            </thead>
            <tbody>
                @foreach($rows as $r)
                    <tr>
                        <td><strong>{{ $r['name'] }}</strong></td>
                        <td>{{ $r['done'] }} of {{ $total }}</td>
                        @foreach($r['tracks'] as $t)
                            @if(empty($t['left']))
                                <td class="full"><details><summary>✓ Done</summary>
                                    @foreach($t['grades'] as $g)
                                        <div>{{ $g }}</div>
                                    @endforeach
                                </details></td>
                            @else
                                <td>
                                    <details>
                                        <summary>{{ $t['done'] }} of {{ $t['total'] }}</summary>
                                        @foreach($t['grades'] as $g)
                                            <div>{{ $g }}</div>
                                        @endforeach
                                        @foreach($t['left'] as $title)
                                            <div>{{ $title }}: not done</div>
                                        @endforeach
                                    </details>
                                </td>
                            @endif
                        @endforeach
                        <td>{{ $r['right'] ?: 'None yet' }}</td>
                        <td>{{ $r['last'] ?: 'Not started' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
  </div>
</div>
@endsection
