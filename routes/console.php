<?php

use App\Core\BusinessRuleException;
use App\Core\Dates;
use App\Models\User;
use App\Services\BackupService;
use App\Services\DemoData;
use App\Support\DatabaseGuards;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

Artisan::command('embroidery:admin {email?}', function () {
    $email = strtolower(trim($this->argument('email') ?? $this->ask('Email address')));
    $user = User::where('email', $email)->first();
    $name = $user?->name ?? $this->ask('Full name');
    $password = $this->secret('Password (at least 8 characters, with letters and numbers)');
    $v = Validator::make(compact('email', 'name', 'password'), ['email' => 'required|email', 'name' => 'required|max:255', 'password' => ['required', Password::defaults()]]);
    if ($v->fails()) {
        $this->error(implode("\n", $v->errors()->all()));

        return 1;
    }
    if ($password !== $this->secret('Type the password again')) {
        $this->error('The passwords are not the same.');

        return 1;
    }
    $user ??= new User;
    $user->forceFill(['name' => $name, 'email' => $email, 'password' => $password, 'role' => User::ADMIN, 'is_active' => true, 'must_change_password' => false])->save();
    $this->info("Administrator $email is ready to sign in.");
})->purpose('Create an administrator, or reset the password of an existing user and make them administrator');

Artisan::command('embroidery:backup {--auto : Scheduled backup; old automatic backups are pruned}', function (BackupService $backups) {
    try {
        $path = $backups->create($this->option('auto') ? 'AUTO' : '');
    } catch (BusinessRuleException $e) {
        $this->error($e->getMessage());

        return 1;
    }
    $backups->pruneUploads();
    $this->info("Backup saved and verified: $path");
    if ($this->option('auto')) {
        $backups->pruneAutomatic(config('embroidery.auto_backup.keep'));
    }
})->purpose('Create a verified backup file');

Artisan::command('embroidery:demo', function (DemoData $demo) {
    $database = config('database.connections.mysql.database');
    if (! $this->confirm("The database \"$database\" will be permanently marked as DEMO and filled with invented data. Continue?")) {
        return 1;
    }
    try {
        $demo->populate(Dates::today());
    } catch (BusinessRuleException $e) {
        $this->error($e->getMessage());

        return 1;
    }
    $this->info('Demo data created. This database is now marked DEMO.');
})->purpose('Fill an EMPTY database with clearly marked demo data');

Artisan::command('embroidery:guards', function () {
    DatabaseGuards::install();
    $this->info('Database guards installed: '.implode(' of ', DatabaseGuards::status()).'.');
})->purpose('Install or repair the database guard triggers');

if (config('embroidery.auto_backup.enabled')) {
    Schedule::command('embroidery:backup --auto')->dailyAt(config('embroidery.auto_backup.time'))->withoutOverlapping();
}
