@extends('layouts.app')
@section('title', $item ? 'Edit item '.$item->name : 'Add item')
@section('content')
<x-form class="panel form" :action="$item ? route('stock.items.update', $item->id) : route('stock.items.store')" :method="$item ? 'PUT' : 'POST'">
    <x-field name="name" label="Item name *" :value="$item?->name" required autofocus maxlength="100" />
    <x-field name="is_active" type="checkbox" label="Active (can be added and given)" :value="$item ? (bool) $item->is_active : true" />
    <div class="bar"><button class="btn primary">Save</button><a class="btn" href="{{ route('stock.items') }}">Cancel</a></div>
</x-form>
@endsection
