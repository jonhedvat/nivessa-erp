@extends('layouts.app')
@section('title', 'Team training')

@section('content')
@include('training._styles')
<div class="tr">
  <div class="tr-top"><div class="tr-in" style="max-width: 1120px">
    <a class="tr-back tr-link" href="{{ route('training.index') }}">Back to Training</a>
    <h1>Team training</h1>
    <span>Who has finished what. Tap a count to see each grade and what is left. "First-try grade" is their score the first time they took it. Hire someone new for shipping? Check "Ships orders" next to their name to give them the shipping module.</span>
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
                        <td>{{ $r['done'] }} of {{ $r['total'] }}</td>
                        @foreach($r['tracks'] as $key => $t)
                            @if($key === 'shipping')
                                <td>
                                    <label class="tr-ships"><input type="checkbox" data-ships="{{ $r['id'] }}" @if($r['ships']) checked @endif> Ships orders</label>
                                    @if($r['ships'])
                                        <div>{{ $t['done'] ? implode(', ', $t['grades']) : 'Not done yet' }}</div>
                                    @endif
                                </td>
                                @continue
                            @endif
                            @if(!$t['total'])
                                <td>Not part of this job</td>
                                @continue
                            @endif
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
<script>
document.querySelectorAll('[data-ships]').forEach(function (box) {
    box.addEventListener('change', function () {
        box.disabled = true;
        fetch({!! json_encode(url('/training/team/shipping')) !!} + '/' + box.getAttribute('data-ships'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').getAttribute('content')
            },
            body: JSON.stringify({ on: box.checked })
        }).then(function (r) { if (!r.ok) { throw new Error(); } location.reload(); })
          .catch(function () { box.disabled = false; box.checked = !box.checked; alert('That did not save. Please try again.'); });
    });
});
</script>
@endsection
