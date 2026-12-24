@props(['name', 'label', 'value' => '', 'type' => 'text', 'hint' => null])
@php $id = 'f-'.$name; $current = $type === 'password' ? '' : old($name, $value); @endphp
@if ($type === 'checkbox')
    <label class="check"><input type="checkbox" name="{{ $name }}" value="1" id="{{ $id }}" @checked($errors->any() || session('similar') ? old($name) : $value) {{ $attributes }}> {{ $label }}</label>
@else
    <div class="field">
        <label for="{{ $id }}">{{ $label }}</label>
        @if ($type === 'textarea')
            <textarea id="{{ $id }}" name="{{ $name }}" rows="3" {{ $attributes }}>{{ $current }}</textarea>
        @else
            <input id="{{ $id }}" type="{{ $type }}" name="{{ $name }}" value="{{ $current }}" {{ $attributes->merge(['autocomplete' => 'off']) }}>
        @endif
        @if ($hint) <small>{{ $hint }}</small> @endif
    </div>
@endif
