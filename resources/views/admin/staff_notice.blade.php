@extends('layouts.app')
@section('title', 'Pay Change Signatures')

@section('content')
<section class="content-header">
    <h1>Pay Change Signatures</h1>
    <p class="text-muted">{{ $people->filter(function ($p) { return $p->acknowledged_at; })->count() }} of {{ $people->count() }} people have signed.</p>
</section>
<section class="content">
    <div class="box"><div class="box-body table-responsive">
        <table class="table">
            <thead><tr><th>Login</th><th>E-signature</th><th>Signed</th><th></th></tr></thead>
            <tbody>
                @foreach($people as $p)
                    <tr>
                        <td>{{ trim($p->first_name . ' ' . $p->last_name) }}</td>
                        <td>{{ $p->signature }}</td>
                        <td>{{ $p->acknowledged_at ? \Carbon::parse($p->acknowledged_at)->format('M j, Y g:i A') : 'Not yet' }}</td>
                        <td>
                            @if($p->acknowledged_at)
                                <form method="POST" action="{{ url('/admin/staff-notice/' . $p->id . '/clear') }}" onsubmit="return confirm('Clear this signature? The message will show again on this login.');">
                                    {{ csrf_field() }}
                                    <button type="submit" class="btn btn-default btn-xs">Clear</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div></div>
</section>
@endsection
