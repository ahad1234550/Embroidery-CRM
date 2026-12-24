@extends('layouts.app')
@section('title', 'My account')
@section('content')
<x-form class="panel form" :action="route('account.update')" method="PUT">
    <p><strong>{{ $user->name }}</strong> — {{ $user->isAdmin() ? 'Administrator' : 'Staff' }}<br><span class="note">Your name appears in the audit log, so only an administrator can change it (Users).</span></p>
    <x-field name="email" type="email" label="Email address *" :value="$user->email" required maxlength="255" autocomplete="username" />
    <x-field name="password" type="password" :label="'New password'.($user->must_change_password ? ' *' : '')" :required="$user->must_change_password" autocomplete="new-password" hint="At least 8 characters with letters and numbers.{{ $user->must_change_password ? '' : ' Leave empty to keep the current password.' }}" />
    <x-field name="password_confirmation" type="password" label="Type the new password again" :required="$user->must_change_password" autocomplete="new-password" />
    <x-field name="current_password" type="password" label="Current password *" required autocomplete="current-password" hint="Needed for every change on this page. Changing the password signs you out everywhere else." />
    <div class="bar"><button class="btn primary">Save</button></div>
</x-form>
@endsection
