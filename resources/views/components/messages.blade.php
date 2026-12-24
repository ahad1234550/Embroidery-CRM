@php $warning = (array) session('warning', []); @endphp
@if ($errors->any())
    <div class="msg bad" role="alert">@foreach ($errors->all() as $m)<p>{{ $m }}</p>@endforeach</div>
@endif
@if ($warning)
    <div class="msg warn" role="alert">@foreach ($warning as $m)<p>{{ $m }}</p>@endforeach</div>
@endif
@if (session('success'))
    <div class="msg good" role="status"><p>{{ session('success') }}</p></div>
@endif
