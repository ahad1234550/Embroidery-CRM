@extends('layouts.app')
@section('title', $slab ? 'Edit bonus slab' : 'Add bonus slab')
@section('content')
<x-form class="panel form" :action="$slab ? route('slabs.update', $slab->id) : route('slabs.store')" :method="$slab ? 'PUT' : 'POST'">
    <x-field name="min_points" label="From points (included) *" :value="$slab ? Num::plain($slab->minX100) : ''" required autofocus inputmode="decimal" />
    <x-field name="max_points" label="Up to points (NOT included)" :value="$slab?->maxX100 !== null ? Num::plain($slab->maxX100) : ''" inputmode="decimal" hint="Leave empty for “and above”. From 100.00 up to 200.00 covers 100.00 – 199.99." />
    <x-field name="bonus" label="Bonus amount (Rs.) *" :value="$slab ? Num::plain($slab->bonusPaisa) : ''" required inputmode="decimal" />
    <x-field name="effective_from" type="date" label="Effective from *" :value="$slab?->effectiveFrom ?? Dates::today()" required />
    <x-field name="effective_to" type="date" label="Effective to" :value="$slab?->effectiveTo" hint="Last day of this slab. Leave empty while it stays open." />
    <x-field name="is_active" type="checkbox" label="Active" :value="$slab?->isActive ?? true" />
    <x-field name="notes" type="textarea" label="Notes" :value="$slab?->notes" maxlength="5000" />
    <div class="bar"><button class="btn primary">Save</button><a class="btn" href="{{ route('slabs.index') }}">Cancel</a></div>
</x-form>
@endsection
