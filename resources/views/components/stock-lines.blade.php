@props(['items', 'price' => false, 'saved' => 0])
{{-- One row per item. app.js adds rows and shows the totals while typing; the server calculates them again when saving. --}}
@php
    $value = fn (string $name) => old($name, is_string(request()->query($name)) ? request()->query($name) : '');
    $rows = 5;
    for ($i = 6; $i <= App\Http\Controllers\StockController::MAX_LINES; $i++) {
        if ($value("item_$i") !== '' && $value("item_$i") !== null || $value("quantity_$i") || $value("price_$i")) $rows = $i;
    }
@endphp
<div class="scroll">
<table class="lines stack" data-lines="{{ App\Http\Controllers\StockController::MAX_LINES }}" data-saved="{{ $saved }}">
    <thead><tr><th class="num">#</th><th>Item</th><th class="num">Quantity</th>@if ($price)<th class="num">Price of one (Rs.)</th><th class="num">Total price (Rs.)</th>@endif</tr></thead>
    <tbody>
    @for ($i = 1; $i <= $rows; $i++)
        <tr>
            <td class="num">{{ $i }}</td>
            <td><select name="item_{{ $i }}" aria-label="Item"><option value="">Choose…</option>
                @foreach ($items as $item)<option value="{{ $item->id }}" @selected((string) $value("item_$i") === (string) $item->id)>{{ $item->name }}{{ $price ? '' : ' — '.Num::quantity($item->pending).' pending' }}</option>@endforeach
            </select></td>
            <td class="num"><input name="quantity_{{ $i }}" value="{{ $value("quantity_$i") }}" class="narrow num" inputmode="decimal" autocomplete="off" aria-label="Quantity"></td>
            @if ($price)
                <td class="num"><input name="price_{{ $i }}" value="{{ $value("price_$i") }}" class="narrow num" inputmode="decimal" autocomplete="off" aria-label="Price of one"></td>
                <td class="num" data-line-total></td>
            @endif
        </tr>
    @endfor
    </tbody>
    @if ($price)
        <tfoot>
            @if ($saved)
                <tr><td></td><td colspan="3">New items above</td><td class="num" data-new-total></td></tr>
                <tr><td></td><td colspan="3">Already added on this date</td><td class="num">{{ Num::points($saved) }}</td></tr>
            @endif
            <tr class="total"><td></td><td colspan="3">GRAND TOTAL OF THE DAY</td><td class="num" data-grand-total>{{ Num::points($saved) }}</td></tr>
        </tfoot>
    @endif
</table>
</div>
<div class="bar"><button type="button" class="btn" data-add-line hidden>Add another item</button></div>
