@extends('layouts.app')
@section('title', 'Finalization history')
@section('content')
<div class="bar"><h2>{{ $rec->employee_name }} — {{ Dates::show($rec->work_date) }}</h2><a class="btn" href="{{ route('daily', ['date' => $rec->work_date, 'employee' => $rec->employee_id]) }}">Back</a></div>
@if ($versions->isEmpty())
    <p class="empty">No records.</p>
@else
    <div class="scroll"><table>
        <thead><tr><th class="num">Version</th><th>Finalized at</th><th>Kind</th><th class="num">Points</th><th class="num">Bonus</th><th>State</th></tr></thead>
        @foreach ($versions as $v)
            <tr><td class="num">{{ $v->version }}</td><td>{{ $v->finalized_at }}</td><td>{{ $v->is_correction ? 'Correction' : 'Original' }}</td><td class="num">{{ Num::points((int) $v->total_points_x100) }}</td><td class="num">{{ Num::points((int) $v->bonus_paisa) }}</td><td>{{ $v->superseded ? 'Superseded '.$v->superseded_at : 'Current' }}</td></tr>
        @endforeach
    </table></div>
@endif
@endsection
