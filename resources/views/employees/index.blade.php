@extends('layouts.app')
@section('title', 'Employees')
@section('content')
<form method="GET" class="bar filters">
    <label>Search <input type="search" name="q" value="{{ $search }}" data-autosubmit placeholder="Name or code"></label>
    <label class="check"><input type="checkbox" name="inactive" value="1" @checked($inactive) data-autosubmit> Show inactive</label>
    <noscript><button class="btn">Search</button></noscript>
    <a class="btn primary" href="{{ route('employees.create') }}">Add employee</a>
</form>
@if ($employees->isEmpty())
    <p class="empty">{{ $search === '' ? 'No employees yet. Add the first one.' : 'No employee matches this search.' }}</p>
@else
    <div class="scroll"><table class="stack">
        <thead><tr><th>Name</th><th>Code</th><th>Status</th><th>Notes</th><th>Created</th><th>Updated</th><th></th></tr></thead>
        @foreach ($employees as $e)
            <tr @class(['dim' => ! $e->is_active])>
                <td><a href="{{ route('employees.edit', $e->id) }}">{{ $e->name }}</a></td><td>{{ $e->code }}</td>
                <td><span @class(['tag', 'ok' => $e->is_active])>{{ $e->is_active ? 'Active' : 'Inactive' }}</span></td>
                <td class="wrap">{{ $e->notes }}</td><td>{{ $e->created_at }}</td><td>{{ $e->updated_at }}</td>
                <td class="acts"><a class="btn small" href="{{ route('employees.edit', $e->id) }}">Edit</a> <a class="btn small" href="{{ route('employees.work', $e->id) }}">LT work</a></td>
            </tr>
        @endforeach
    </table></div>
    <x-pager :items="$employees" />
@endif
@endsection
