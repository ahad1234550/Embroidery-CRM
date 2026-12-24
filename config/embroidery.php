<?php

return [
    'version' => '1.0.0',

    // Only when the site is behind a proxy such as Cloudflare: its address(es), comma separated. Empty = trust nobody.
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))))),

    // Folder for backup files; never inside public/.
    'backup_path' => env('BACKUP_PATH', storage_path('app/private/backups')),
    'max_restore_mb' => (int) env('MAX_RESTORE_MB', 100),

    'auto_backup' => [
        'enabled' => (bool) env('AUTO_BACKUP_ENABLED', true),
        'time' => env('AUTO_BACKUP_TIME', '23:30'),
        'keep' => (int) env('AUTO_BACKUP_KEEP', 30),   // only automatic backups are ever pruned
    ],
];
