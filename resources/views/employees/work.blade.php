@extends('layouts.app')
@section('title', 'LT jobs worked on')
@section('content')
<div class="bar"><h2>{{ $employee->name }}</h2><a class="btn" href="{{ route('employees.index') }}">Back</a></div>
@if ($lts->isEmpty())
    <p class="empty">No records.</p>
@else
    <div class="scroll"><table>
        <thead><tr><th>LT</th><th>Description</th><th class="num">Pieces</th><th>First date</th><th>Last date</th></tr></thead>
        @foreach ($lts as $l)
            <tr><td><a href="{{ route('lts.work', $l->id) }}">{{ $l->lt_number }}</a></td><td>{{ $l->description }}</td><td class="num">{{ Num::whole((int) $l->pieces) }}</td><td>{{ Dates::show($l->first_date) }}</td><td>{{ Dates::show($l->last_date) }}</td></tr>
        @endforeach
    </table></div>
@endif
@endsection
