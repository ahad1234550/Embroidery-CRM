@extends('layouts.app')
@section('title', $rate ? 'Edit stitch rate range' : 'Add stitch rate range')
@section('content')
<x-form class="panel form" :action="$rate ? route('rates.update', $rate->id) : route('rates.store')" :method="$rate ? 'PUT' : 'POST'">
    <x-field name="name" label="Name *" :value="$rate?->name" required autofocus maxlength="255" />
    <x-field name="min_stitches" label="From stitches (included) *" :value="$rate?->minStitches" required inputmode="numeric" />
    <x-field name="max_stitches" label="To stitches (included)" :value="$rate?->maxStitches" inputmode="numeric" hint="Leave empty for “and above”." />
    <x-field name="points" label="Points per piece *" :value="$rate ? Num::plain($rate->pointsX100) : ''" required inputmode="decimal" hint="At most two decimals, for example 2.50." />
    <x-field name="effective_from" type="date" label="Effective from *" :value="$rate?->effectiveFrom ?? Dates::today()" required />
    <x-field name="effective_to" type="date" label="Effective to" :value="$rate?->effectiveTo" hint="Last day of this rate. Leave empty while it stays open." />
    <x-field name="is_active" type="checkbox" label="Active" :value="$rate?->isActive ?? true" />
    <p class="note">Overlapping active ranges are not allowed.</p>
    <div class="bar"><button class="btn primary">Save</button><a class="btn" href="{{ route('rates.index') }}">Cancel</a></div>
</x-form>
@endsection
