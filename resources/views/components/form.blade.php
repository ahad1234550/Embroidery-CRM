@props(['action', 'method' => 'POST', 'once' => true])
<form method="POST" action="{{ $action }}" {{ $attributes }}>
    @csrf
    @if ($method !== 'POST') @method($method) @endif
    @isset ($dataVersion) <input type="hidden" name="_version" value="{{ $dataVersion }}"> @endisset
    @if ($once) <input type="hidden" name="_once" value="{{ Str::random(32) }}"> @endif
    {{ $slot }}
</form>
