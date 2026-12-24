@extends('layouts.app')
@section('title', 'Bonus Rules')
@section('content')
<p class="note">Each daily points total gets the bonus of exactly <strong>one</strong> slab: “from” points are included, “up to” points are <strong>not</strong> (e.g. 100.00 to under 200.00). Slabs are never added together. A total outside every slab cannot be finalized.<br>
To change a bonus from a date, end-date the old slab and add a new one. Finalized days keep their saved bonus.</p>
<div class="bar">
    @can('admin') <a class="btn primary" href="{{ route('slabs.create') }}">Add slab</a> @endcan
    <a class="btn" href="{{ route('reports', ['report' => 'rules']) }}">Change history</a>
</div>
@if ($gaps) <div class="msg bad"><p>Gaps today: {{ implode('  ', $gaps) }}</p></div> @endif
@if ($slabs)
    <div class="scroll"><table class="stack">
        <thead><tr><th>Daily points</th><th class="num">Bonus</th><th>Effective dates</th><th>Status</th><th>Notes</th><th></th></tr></thead>
        @foreach ($slabs as $s)
            <tr @class(['dim' => ! $s->isActive])><td>{{ $s->describeRange() }}</td><td class="num">{{ Num::rupees($s->bonusPaisa) }}</td>
                <td>{{ Dates::show($s->effectiveFrom) }} → {{ $s->effectiveTo ? Dates::show($s->effectiveTo) : '(open)' }}</td>
                <td><span @class(['tag', 'ok' => $s->isActive])>{{ $s->isActive ? 'Active' : 'Inactive' }}</span></td><td class="wrap">{{ $s->notes }}</td>
                <td class="acts">@can('admin')<a class="btn small" href="{{ route('slabs.edit', $s->id) }}">Edit</a>@endcan</td></tr>
        @endforeach
    </table></div>
@endif
@endsection
