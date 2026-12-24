@extends('layouts.base')
@section('title', 'Not allowed')
@section('body')
<body class="login"><main><div class="panel"><h1>Not allowed</h1><p>Your account is not allowed to open this page. Ask an administrator.</p><p><a class="btn primary" href="{{ url('/') }}">Go to the dashboard</a></p></div></main></body>
@endsection
