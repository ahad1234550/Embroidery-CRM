@extends('layouts.app')
@section('title', 'Add Stock')
@section('content')
@if ($items->isEmpty())
    <p class="empty">Add the items first.</p>
    <a class="btn primary" href="{{ route('stock.items.create') }}">Add item</a>
@else
<x-form class="panel" :action="route('stock.add.store')">
    <div class="bar filters">
        <label><strong>Date</strong> <input type="date" name="date" value="{{ old('date', $date) }}" min="2000-01-01" max="{{ Dates::today() }}" required data-reload-day></label>
        <a class="btn" href="{{ route('stock.items.create') }}">New item</a>
    </div>
    <x-stock-lines :items="$items" price :saved="$saved->sum('total')" />
    <div class="bar"><button class="btn primary">Save stock</button><a class="btn" href="{{ route('stock.index', ['date' => $date]) }}">Back to stock</a></div>
</x-form>
@endif
@if ($saved->isNotEmpty())
<section class="panel">
    <h2>Stock added on {{ Dates::show($date) }}</h2>
    <x-stock-added :rows="$saved" />
</section>
@endif
@endsection
