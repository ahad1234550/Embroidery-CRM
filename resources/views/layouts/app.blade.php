@extends('layouts.base')
@php
    $nav = [
        ['dashboard', 'Dashboard', 'dashboard'],
        ['employees.index', 'Employees', 'employees.*'],
        ['lts.index', 'LT Number System', 'lts.*'],
        ['rates.index', 'Stitch Rate System', 'rates.*'],
        ['slabs.index', 'Bonus Rules', 'slabs.*'],
        ['daily', 'Daily Bonus & Attendance', 'daily*'],
        ['weekly', 'Weekly Bonus Payments', 'weekly*'],
        ['stock.index', 'Embroidery Stock', 'stock.*', false],   // no Alt + number: the ten numbers stay as in the Windows program
        ['reports', 'Reports', 'reports*'],
        ['backup', 'Backup & Restore', 'backup*'],
        ['settings', 'Settings / About', 'settings*'],
    ];
    $user = auth()->user();
    $signOut = "Sign out?\n\nReminder: make a backup after the day's work.".($draftsToday ? "\n\n$draftsToday employee day(s) for today are still Draft (not finalized)." : '');
@endphp
@section('body')
<body>
<a class="skip" href="#main">Skip to content</a>
<input type="checkbox" id="menu" class="menu-state" aria-label="Show or hide the menu">
<aside class="side">
    <div class="brand">Embroidery Bonus<small>Management System</small></div>
    <nav aria-label="Main">
        @php $number = 0; @endphp
        @foreach ($nav as $item)
            @php [$route, $label, $match] = $item; $key = ($item[3] ?? true) ? ++$number % 10 : null; @endphp
            @if ($route !== 'backup' || $user->isAdmin())
                <a href="{{ route($route) }}" @if ($key !== null) data-key="{{ $key }}" @endif @if (request()->routeIs($match)) class="on" aria-current="page" @endif><span>{{ $key ?? '·' }}</span>{{ $label }}</a>
            @endif
        @endforeach
        @can('admin')
            <a href="{{ route('users.index') }}" @if (request()->routeIs('users.*')) class="on" aria-current="page" @endif><span>·</span>Users</a>
        @endcan
        <a href="{{ route('account') }}" class="phone"><span>·</span>My account ({{ $user->name }})</a>
    </nav>
    <p class="hint">Alt + number opens a section.</p>
</aside>
<div class="page">
    <header class="top">
        <label for="menu" class="burger" aria-hidden="true">☰</label>
        <h1>@yield('title')</h1>
        <div class="who">
            <a href="{{ route('account') }}">{{ $user->name }}<small>{{ $user->isAdmin() ? 'Administrator' : 'Staff' }}</small></a>
            <x-form :action="route('logout')" :once="false" :data-confirm="$signOut">
                <button class="btn ghost">Sign out</button>
            </x-form>
        </div>
    </header>
    @if ($isDemo)
        <div class="demo">DEMO DATA — not real business data</div>
    @endif
    <main id="main">
        <x-messages />
        @yield('content')
    </main>
</div>
<dialog id="ask"><form method="dialog"><p></p><div class="bar end"><button value="yes" class="btn primary">Yes</button><button value="no" class="btn" autofocus>No</button></div></form></dialog>
</body>
@endsection
