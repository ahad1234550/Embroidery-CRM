@extends('layouts.app')
@section('title', $lt ? 'Edit LT '.$lt->lt_number : 'Add LT')
@section('content')
@php $worked = $lt && $lt->completed > 0; @endphp
<x-form class="panel form" :action="$lt ? route('lts.update', $lt->id) : route('lts.store')" :method="$lt ? 'PUT' : 'POST'">
    <x-field name="lt_number" label="LT number *" :value="$lt?->lt_number" required autofocus maxlength="100" />
    <x-field name="description" label="Description" :value="$lt?->description" maxlength="255" />
    <x-field name="total_pieces" label="Total assigned pieces *" :value="$lt?->total_pieces" required inputmode="numeric" />
    <x-field name="stitches_per_piece" label="Stitches per piece *" :value="$lt?->stitches_per_piece" required inputmode="numeric" :readonly="$worked" />
    @if ($lt)
        <x-field name="is_active" type="checkbox" label="Active (open for work)" :value="$lt->active"
            :data-confirm-change="$lt->active ? 'Close LT '.$lt->lt_number.'? Closed LTs cannot receive new work until reopened.' : 'Reopen LT '.$lt->lt_number.' for new work?'" />
    @else
        <x-field name="is_active" type="checkbox" label="Active (open for work)" :value="true" />
    @endif
    <x-field name="notes" type="textarea" label="Notes" :value="$lt?->notes" maxlength="5000" />
    @if ($worked) <p class="note">{{ Num::whole($lt->completed) }} pieces already completed. Total pieces cannot go below this, and stitches per piece can no longer be changed.</p> @endif
    <div class="bar"><button class="btn primary">Save</button><a class="btn" href="{{ route('lts.index') }}">Cancel</a></div>
</x-form>
@endsection
