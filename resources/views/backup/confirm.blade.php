@extends('layouts.app')
@section('title', 'Confirm restore')
@section('content')
<x-form class="panel form wide-form" :action="route('backup.restore')">
    <div class="msg bad"><p><strong>Restore will REPLACE ALL CURRENT DATA</strong> (employees, LT jobs, rates, daily work, bonuses, payments, embroidery stock and history) with the data in this backup.</p></div>
    <dl>
        <dt>File</dt><dd>{{ $name }}</dd>
        <dt>Backup created</dt><dd>{{ $info['createdAt'] }}</dd>
        <dt>Employees</dt><dd>{{ Num::whole($info['employees']) }}</dd>
        <dt>Finalized employee-days</dt><dd>{{ Num::whole($info['finalizedDays']) }}</dd>
        <dt>Stock items</dt><dd>{{ isset($info['stockItems']) ? Num::whole($info['stockItems']) : 'none in this file' }}</dd>
    </dl>
    @if (! isset($info['stockItems'])) <div class="msg warn"><p>This backup has no embroidery stock (it comes from the Windows program or from before the stock system). After restoring, the stock will be EMPTY.</p></div> @endif
    <p>Anything entered after this backup was made will no longer be in the live database. A safety backup of the current data is made first and kept on the server. User accounts and passwords are not affected.</p>
    <x-field name="word" label="Type RESTORE to confirm *" required autofocus />
    <x-field name="password" type="password" label="Your password *" required autocomplete="current-password" />
    <div class="bar"><button class="btn danger">Replace the live data now</button><a class="btn" href="{{ route('backup') }}">Cancel</a></div>
</x-form>
@endsection
