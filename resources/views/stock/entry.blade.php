@extends('layouts.app')
@section('title', $kind === 'purchase' ? 'Correct stock added' : 'Correct stock given')
@section('content')
@php $route = "stock.{$kind}s"; @endphp
<section class="panel">
    <h2>{{ $entry->item }}</h2>
    <x-form class="form" :action="route($route.'.update', $entry->id)" method="PUT">
        <x-field name="date" type="date" label="Date *" :value="$entry->date" :max="Dates::today()" required />
        <x-field name="quantity" label="Quantity *" :value="str_replace(',', '', Num::quantity((int) $entry->quantity_x100))" required inputmode="decimal" />
        @if ($kind === 'purchase')
            <x-field name="price" label="Price of one (Rs.) *" :value="Num::plain((int) $entry->price_paisa)" required inputmode="decimal" />
        @endif
        <p class="note">To change the item, delete this entry and enter it again.</p>
        <div class="bar"><button class="btn primary">Save</button><a class="btn" href="{{ route('stock.index', ['date' => $entry->date]) }}">Cancel</a></div>
    </x-form>
    <x-form :action="route($route.'.destroy', $entry->id)" method="DELETE" data-confirm="Delete this entry?&#10;&#10;The deletion is kept in the audit log.">
        <button class="btn danger">Delete entry</button>
    </x-form>
</section>
@endsection
