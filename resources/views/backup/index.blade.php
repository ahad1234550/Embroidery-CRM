@extends('layouts.app')
@section('title', 'Backup & Restore')
@section('content')
<div class="split">
    <section class="panel">
        <h2>Backup</h2>
        <ul class="note">
            <li>Make a backup after each day's work, download it and keep a copy on a USB drive.</li>
            <li>Each backup gets a new file name with the date and time; earlier backups are never overwritten.</li>
            <li>Every backup is checked (integrity, record counts and money totals) before success is reported.</li>
            <li>The file also opens in the Windows program: <em>Restore from USB backup…</em></li>
        </ul>
        <div class="bar">
            <x-form :action="route('backup.create')"><button class="btn primary">Backup database now</button></x-form>
            @if (session('download')) <a class="btn" href="{{ route('backup.download', session('download')) }}">Download {{ session('download') }}</a> @endif
        </div>
    </section>
    <section class="panel">
        <h2>Restore, or bring in data from the Windows program</h2>
        <p class="note">Choose an <code>EmbroideryBackup_….db</code> file made here or by the Windows program. The file is checked and its contents are shown first; nothing changes until you confirm.</p>
        <x-form :action="route('backup.inspect')" :once="false" enctype="multipart/form-data" class="bar">
            <input type="file" name="file" accept=".db" required aria-label="Backup file">
            <button class="btn">Check this file…</button>
        </x-form>
    </section>
</div>
<section class="panel">
    <h2>Backups kept on the server</h2>
    @if (! $files)
        <p class="empty">None yet.</p>
    @else
        <div class="scroll short"><table class="stack">
            <thead><tr><th>File</th><th>Created</th><th class="num">Size</th><th></th></tr></thead>
            @foreach ($files as $f)
                <tr><td>{{ $f['name'] }}</td><td>{{ date('Y-m-d H:i:s', $f['time']) }}</td><td class="num">{{ Num::whole(intdiv($f['size'] + 1023, 1024)) }} KB</td>
                    <td class="acts"><a class="btn small" href="{{ route('backup.download', $f['name']) }}">Download</a>
                        <x-form :action="route('backup.inspect')" :once="false"><input type="hidden" name="name" value="{{ $f['name'] }}"><button class="btn small">Restore…</button></x-form></td></tr>
            @endforeach
        </table></div>
    @endif
</section>
<section class="panel"><h2>Backup and restore history</h2><x-report-table :report="$history" class="short" /></section>
@endsection
