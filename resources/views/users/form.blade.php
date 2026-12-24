@extends('layouts.app')
@section('title', $user->exists ? 'Edit user' : 'Add user')
@section('content')
@php $role = old('role', $user->exists ? $user->role : 'staff'); @endphp
<x-form class="panel form" :action="$user->exists ? route('users.update', $user) : route('users.store')" :method="$user->exists ? 'PUT' : 'POST'">
    <x-field name="name" label="Name *" :value="$user->name" required autofocus maxlength="255" />
    <x-field name="email" type="email" label="Email address *" :value="$user->email" required maxlength="255" />
    <div class="field"><label for="f-role">Role</label><select id="f-role" name="role"><option value="staff" @selected($role === 'staff')>Staff</option><option value="admin" @selected($role === 'admin')>Administrator</option></select></div>
    <x-field name="password" type="password" :label="$user->exists ? 'New password' : 'Password *'" :required="! $user->exists" autocomplete="new-password" hint="{{ $user->exists ? 'Leave empty to keep the current password. ' : '' }}At least 8 characters with letters and numbers. The user must replace it at the next sign-in." />
    <x-field name="password_confirmation" type="password" label="Type the password again" :required="! $user->exists" autocomplete="new-password" />
    @if ($user->exists) <x-field name="is_active" type="checkbox" label="Active (may sign in)" :value="$user->is_active" /> @endif
    <div class="bar"><button class="btn primary">Save</button><a class="btn" href="{{ route('users.index') }}">Cancel</a></div>
</x-form>
@endsection
