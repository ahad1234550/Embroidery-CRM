@extends('layouts.base')
@section('title', 'Sign in')
@section('body')
<body class="login">
<main>
    <div class="brand">Embroidery Bonus<small>Management System</small></div>
    <div class="panel">
        <h1>Sign in</h1>
        <x-messages />
        @if ($noUsers)
            <div class="msg warn"><p>No user account exists yet. On the server run <code>php artisan embroidery:admin</code> to create the first administrator.</p></div>
        @endif
        <x-form :action="route('login')" :once="false">
            <x-field name="email" label="Email address" type="email" autocomplete="username" required autofocus maxlength="255" />
            <x-field name="password" label="Password" type="password" autocomplete="current-password" required maxlength="255" />
            <button class="btn primary wide">Sign in</button>
        </x-form>
    </div>
</main>
</body>
@endsection
