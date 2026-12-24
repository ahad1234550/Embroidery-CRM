@extends('layouts.base')
@section('title', 'Something went wrong')
@section('body')
<body class="login"><main><div class="panel"><h1>Something went wrong</h1><p>Your saved data is safe; the last action may not have been saved. Please try again.</p><p><a class="btn primary" href="{{ url('/') }}">Go to the dashboard</a></p></div></main></body>
@endsection
