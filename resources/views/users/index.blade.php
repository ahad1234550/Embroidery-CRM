@extends('layouts.app')
@section('title', 'Users')
@section('content')
<div class="bar"><a class="btn primary" href="{{ route('users.create') }}">Add user</a></div>
<p class="note"><strong>Administrator</strong>: everything. <strong>Staff</strong>: employees, LT jobs, daily entry, finalizing and reports; cannot change rates, bonus rules or Puffy points, reopen finalized days, record payments, restore data or manage users.</p>
<div class="scroll"><table class="stack">
    <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Last sign-in</th><th></th></tr></thead>
    @foreach ($users as $u)
        <tr @class(['dim' => ! $u->is_active])><td>{{ $u->name }}</td><td class="full">{{ $u->email }}</td><td>{{ $u->isAdmin() ? 'Administrator' : 'Staff' }}</td><td><span @class(['tag', 'ok' => $u->is_active])>{{ $u->is_active ? 'Active' : 'Inactive' }}</span></td><td>{{ $u->last_login_at ?? 'never' }}</td><td class="acts"><a class="btn small" href="{{ route('users.edit', $u) }}">Edit</a></td></tr>
    @endforeach
</table></div>
@endsection
