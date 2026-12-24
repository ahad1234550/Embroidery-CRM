@extends('layouts.app')
@section('title', 'Manage Items')
@section('content')
<form method="GET" class="bar filters">
    <label>Search <input type="search" name="q" value="{{ $search }}" data-autosubmit placeholder="Item name"></label>
    <label class="check"><input type="checkbox" name="inactive" value="1" @checked($inactive) data-autosubmit> Show inactive</label>
    <noscript><button class="btn">Search</button></noscript>
    <a class="btn primary" href="{{ route('stock.items.create') }}">Add item</a>
    <a class="btn" href="{{ route('stock.index') }}">Back to stock</a>
</form>
@if ($items->isEmpty())
    <p class="empty">{{ $search === '' ? 'No items yet. Add the first one.' : 'No item matches this search.' }}</p>
@else
    <div class="scroll"><table class="stack">
        <thead><tr><th>Item</th><th>Status</th><th>Created</th><th></th></tr></thead>
        @foreach ($items as $i)
            <tr @class(['dim' => ! $i->is_active])><td><a href="{{ route('stock.items.edit', $i->id) }}">{{ $i->name }}</a></td><td><span @class(['tag', 'ok' => $i->is_active])>{{ $i->is_active ? 'Active' : 'Inactive' }}</span></td>
                <td>{{ $i->created_at }}</td><td class="acts"><a class="btn small" href="{{ route('stock.items.edit', $i->id) }}">Edit</a></td></tr>
        @endforeach
    </table></div>
    <x-pager :items="$items" />
@endif
@endsection
