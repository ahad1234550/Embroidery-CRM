<?php

// Helper for ConcurrencyTest: a separate PHP process that waits for a common start time and performs one action.
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (config('database.connections.mysql.database') !== 'embroidery_bonus_test') {
    exit('WRONG DATABASE');
}
[, $action, $at, $a, $b] = $argv;
Illuminate\Support\Facades\DB::connection()->getPdo();
usleep(max(0, (int) (((float) $at - microtime(true)) * 1e6)));
try {
    match ($action) {
        'entry' => app(App\Services\DailyService::class)->addEntry((int) $a, (int) $b, 60, false),
        'pay' => app(App\Services\PaymentService::class)->recordPayment((int) $a, $b, 40000, $b),
        'present' => app(App\Services\DailyService::class)->setAttendance((int) $a, $b, 'Present'),
        'finalize' => app(App\Services\DailyService::class)->finalize((int) $a),
        'restore' => app(App\Services\BackupService::class)->restore($a, 'race'),
        'stream' => (function () use ($a, $b) {   // saves employees one after another, as a busy office would
            request()->merge(['_version' => $b]);
            for ($i = 0; $i < 5000; $i++) {
                app(App\Services\EmployeeService::class)->save(null, "$a-$i", null, true, null);
                echo "$a-$i\n";
            }
        })(),
        'rate' => app(App\Services\RulesService::class)->saveStitchRate(new App\Core\StitchRate(null, 'R'.getmypid(), 1, 100, 100, '2026-01-01')),
    };
    echo 'OK';
} catch (App\Core\BusinessRuleException $e) {
    echo 'REFUSED';
} catch (Throwable $e) {
    echo 'ERROR '.$e->getMessage();
}
