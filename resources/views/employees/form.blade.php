@extends('layouts.app')
@section('title', $employee ? 'Edit employee' : 'Add employee')
@section('content')
<x-form class="panel form" :action="$employee ? route('employees.update', $employee->id) : route('employees.store')" :method="$employee ? 'PUT' : 'POST'">
    @if (session('similar'))
        <div class="msg warn" role="alert">
            <p><strong>Similar employee name(s) already exist:</strong></p>
            @foreach (session('similar') as $s) <p>{{ $s }}</p> @endforeach
            <p>Not saved yet. Check the list, or press “Save anyway”.</p>
        </div>
        <input type="hidden" name="confirmed_name" value="{{ old('name') }}">
    @endif
    <x-field name="name" label="Name *" :value="$employee?->name" required autofocus maxlength="255" />
    <x-field name="code" label="Employee code" :value="$employee?->code" maxlength="100" />
    <x-field name="is_active" type="checkbox" label="Active" :value="$employee ? (bool) $employee->is_active : true" />
    <x-field name="notes" type="textarea" label="Notes" :value="$employee?->notes" maxlength="5000" />
    @if ($employee) <p class="note">Employees are never deleted. Untick Active to hide them from new daily entries; their history stays available.</p> @endif
    <div class="bar"><button class="btn primary">{{ session('similar') ? 'Save anyway' : 'Save' }}</button><a class="btn" href="{{ route('employees.index') }}">Cancel</a></div>
</x-form>
@endsection
