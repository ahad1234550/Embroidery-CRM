@extends('layouts.base')
@section('title', 'Not found')
@section('body')
<body class="login"><main><div class="panel"><h1>Not found</h1><p>This page or record does not exist.</p><p><a class="btn primary" href="{{ url('/') }}">Go to the dashboard</a></p></div></main></body>
@endsection
