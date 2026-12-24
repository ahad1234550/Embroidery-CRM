@extends('layouts.app')
@section('title', 'Stitch Rate System')
@section('content')
<p class="note">Matching method: <strong>range match</strong>. The LT's stitches per piece must fall inside exactly one active range (both ends included) effective on the work date. The matched rate is <strong>points per piece</strong>.<br>
To change a rate from a date, set an end date on the old range and add a new range starting the next day. Finalized days are never recalculated.</p>
<div class="bar">
    @can('admin') <a class="btn primary" href="{{ route('rates.create') }}">Add range</a> @endcan
    <a class="btn" href="{{ route('reports', ['report' => 'rules']) }}">Change history</a>
</div>
@if ($gaps) <div class="msg bad"><p>Gaps today: {{ implode('  ', $gaps) }}</p></div> @endif
@if ($rates)
    <div class="scroll"><table class="stack">
        <thead><tr><th>Name</th><th>Stitch range (per piece)</th><th class="num">Points per piece</th><th>Effective dates</th><th>Status</th><th></th></tr></thead>
        @foreach ($rates as $r)
            <tr @class(['dim' => ! $r->isActive])><td>{{ $r->name }}</td><td>{{ $r->describeRange() }}</td><td class="num">{{ Num::points($r->pointsX100) }}</td>
                <td>{{ Dates::show($r->effectiveFrom) }} → {{ $r->effectiveTo ? Dates::show($r->effectiveTo) : '(open)' }}</td>
                <td><span @class(['tag', 'ok' => $r->isActive])>{{ $r->isActive ? 'Active' : 'Inactive' }}</span></td>
                <td class="acts">@can('admin')<a class="btn small" href="{{ route('rates.edit', $r->id) }}">Edit</a>@endcan</td></tr>
        @endforeach
    </table></div>
@endif
@endsection
