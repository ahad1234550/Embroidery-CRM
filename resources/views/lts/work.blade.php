@extends('layouts.app')
@section('title', 'Employees on LT '.$lt->lt_number)
@section('content')
<div class="bar"><h2>LT {{ $lt->lt_number }} — completed {{ Num::whole($lt->completed) }}, remaining {{ Num::whole($lt->remaining) }}</h2><a class="btn" href="{{ route('lts.index') }}">Back</a></div>
@if ($work->isEmpty())
    <p class="empty">No records.</p>
@else
    <div class="split">
        <section class="panel"><h2>By date</h2><div class="scroll"><table>
            <thead><tr><th>Employee</th><th>Date</th><th class="num">Pieces</th><th>Puffy</th><th>Status</th></tr></thead>
            @foreach ($work as $w)
                <tr><td>{{ $w->name }}</td><td><a href="{{ route('daily', ['date' => $w->work_date, 'employee' => $w->employee_id]) }}">{{ Dates::show($w->work_date) }}</a></td><td class="num">{{ Num::whole((int) $w->pieces) }}</td><td>{{ $w->puffy ? 'Yes' : '' }}</td><td>{{ $w->status }}</td></tr>
            @endforeach
        </table></div></section>
        <section class="panel"><h2>By employee</h2><div class="scroll"><table>
            <thead><tr><th>Employee</th><th class="num">Days</th><th class="num">Pieces</th></tr></thead>
            @foreach ($work->groupBy('employee_id') as $rows)
                <tr><td>{{ $rows[0]->name }}</td><td class="num">{{ $rows->count() }}</td><td class="num">{{ Num::whole((int) $rows->sum('pieces')) }}</td></tr>
            @endforeach
        </table></div></section>
    </div>
@endif
@endsection
