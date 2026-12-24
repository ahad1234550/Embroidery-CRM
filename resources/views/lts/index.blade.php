@extends('layouts.app')
@section('title', 'LT Number System')
@section('content')
<form method="GET" class="bar filters">
    <label>Search <input type="search" name="q" value="{{ $search }}" data-autosubmit placeholder="LT number or description"></label>
    <label class="check"><input type="checkbox" name="closed" value="1" @checked($closed) data-autosubmit> Show closed</label>
    <noscript><button class="btn">Search</button></noscript>
    <a class="btn primary" href="{{ route('lts.create') }}">Add LT</a>
</form>
@if ($lts->isEmpty())
    <p class="empty">{{ $search === '' ? 'No open LT jobs. Add one, or tick “Show closed”.' : 'No LT matches this search.' }}</p>
@else
    <div class="scroll"><table class="stack">
        <thead><tr><th>LT number</th><th>Description</th><th class="num">Stitches per piece</th><th class="num">Total assigned</th><th class="num">Completed</th><th class="num">Remaining</th><th>Progress</th><th>Status</th><th></th></tr></thead>
        @foreach ($lts as $l)
            <tr @class(['dim' => ! $l->active])>
                <td><a href="{{ route('lts.edit', $l->id) }}">{{ $l->lt_number }}</a></td><td class="wrap">{{ $l->description }}</td>
                <td class="num">{{ Num::whole($l->stitches_per_piece) }}</td><td class="num">{{ Num::whole($l->total_pieces) }}</td>
                <td class="num">{{ Num::whole($l->completed) }}</td><td class="num">{{ Num::whole($l->remaining) }}</td>
                <td class="prog"><progress max="{{ $l->total_pieces }}" value="{{ $l->completed }}"></progress> {{ Num::points($l->progress_x100) }}%</td>
                <td><span @class(['tag', 'ok' => $l->active])>{{ $l->status }}</span></td>
                <td class="acts"><a class="btn small" href="{{ route('lts.edit', $l->id) }}">Edit / close</a> <a class="btn small" href="{{ route('lts.work', $l->id) }}">Employees</a></td>
            </tr>
        @endforeach
    </table></div>
    <x-pager :items="$lts" />
@endif
@endsection
