<?php

namespace App\Http\Controllers;

use App\Core\BusinessRuleException;
use App\Services\BackupService;
use App\Services\ReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Backup & Restore (spec §14), administrators only. */
class BackupController extends Controller
{
    public function __construct(private readonly BackupService $backups) {}

    public function index(ReportService $reports)
    {
        $this->backups->pruneUploads();

        return view('backup.index', ['files' => $this->backups->files(), 'history' => $reports->backupHistory(50)]);
    }

    public function create()
    {
        $name = basename($this->backups->create());

        return redirect()->route('backup')->with('success', "Backup saved and verified: $name. Download it and keep a copy on your USB drive.")->with('download', $name);
    }

    public function download(string $name)
    {
        return response()->download($this->backups->path($name) ?? abort(404), $name, ['Content-Type' => 'application/octet-stream']);
    }

    /** Step 1: check the file (uploaded, or already on the server) and show what it contains. Nothing is changed. */
    public function inspect(Request $request)
    {
        set_time_limit(0);
        if ($request->filled('name')) {
            $name = (string) $request->input('name');
            $path = $this->backups->path($name) ?? throw new BusinessRuleException('The backup file was not found.');
            $info = $this->backups->inspect($path);
            $request->session()->put('restore', ['path' => $path, 'name' => $name, 'uploaded' => false]);
        } else {
            $request->validate(['file' => 'required|file|max:'.config('embroidery.max_restore_mb') * 1024],
                ['file.required' => 'Choose a backup file first.', 'file.uploaded' => 'The file could not be uploaded. It may be larger than the server allows.']);
            $this->discardUpload($request);
            $name = Str::limit(basename($request->file('file')->getClientOriginalName()), 150, '');
            $path = $request->file('file')->storeAs('restore-uploads', Str::random(40).'.upload', 'local');
            $path = storage_path('app/private/'.$path);
            try {
                $info = $this->backups->inspect($path);
            } catch (BusinessRuleException $e) {
                unlink($path);
                throw $e;
            }
            $request->session()->put('restore', ['path' => $path, 'name' => $name, 'uploaded' => true]);
        }

        $request->session()->put('restore.info', $info);

        return redirect()->route('backup.confirm');
    }

    /** The question itself: what the checked file contains. */
    public function confirm(Request $request)
    {
        $pending = $request->session()->get('restore');

        return $pending === null ? redirect()->route('backup') : view('backup.confirm', ['name' => $pending['name'], 'info' => $pending['info']]);
    }

    /** Step 2: replace the live data, after the typed word and the administrator's password. */
    public function restore(Request $request)
    {
        set_time_limit(0);
        $pending = $request->session()->get('restore');
        if ($pending === null || ! is_file($pending['path'])) {
            return redirect()->route('backup')->withErrors('Choose the backup file again.');
        }
        $problems = [];
        if ($request->input('word') !== 'RESTORE') {
            $problems[] = 'Type the word RESTORE in capital letters to confirm.';
        }
        if (! Hash::check((string) $request->input('password'), $request->user()->password)) {
            $problems[] = 'Your password is not correct.';
        }
        if ($problems !== []) {
            return redirect()->route('backup')->withErrors(array_merge($problems, ['Nothing was changed. Choose the backup file again.']));
        }
        try {
            $safety = $this->backups->restore($pending['path'], $pending['name']);
        } catch (BusinessRuleException $e) {
            return redirect()->route('backup')->withErrors($e->messages);
        } finally {
            $this->discardUpload($request);
        }

        return redirect()->route('backup')->with('success', "Restore completed and verified. The data now matches the backup. The data that was replaced is kept in $safety.");
    }

    private function discardUpload(Request $request): void
    {
        $pending = $request->session()->pull('restore');
        if ($pending !== null && $pending['uploaded'] && is_file($pending['path'])) {
            unlink($pending['path']);
        }
    }
}
