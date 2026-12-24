@extends('layouts.app')
@section('title', 'Give Stock')
@section('content')
@if ($items->isEmpty())
    <p class="empty">There is no pending stock to give.</p>
    <a class="btn primary" href="{{ route('stock.add') }}">Add stock</a>
@else
<x-form class="panel" :action="route('stock.give.store')">
    <div class="bar filters"><label><strong>Date</strong> <input type="date" name="date" value="{{ old('date', $date) }}" min="2000-01-01" max="{{ Dates::today() }}" required></label></div>
    <x-stock-lines :items="$items" />
    <p class="note">The price is taken automatically: stock added first is given first.</p>
    <div class="bar"><button class="btn primary">Save stock given</button><a class="btn" href="{{ route('stock.index') }}">Back to stock</a></div>
</x-form>
@endif
@endsection
