@extends('layouts.base')
@section('title', 'Too many requests')
@section('body')
<body class="login"><main><div class="panel"><h1>Too many requests</h1><p>Please wait a minute and try again.</p><p><a class="btn primary" href="{{ url('/') }}">Go to the dashboard</a></p></div></main></body>
@endsection
