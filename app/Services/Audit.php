<?php

namespace App\Services;

use App\Core\Dates;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Append-only audit log: who did what, when and why. Call inside the same transaction as the change. */
final class Audit
{
    public static function log(string $action, string $entityType, ?int $entityId, ?string $details, ?string $reason = null): void
    {
        DB::table('audit_log')->insert([
            'occurred_at' => Dates::now(), 'action' => $action, 'entity_type' => $entityType, 'entity_id' => $entityId,
            'details' => $details, 'reason' => $reason, 'user_id' => Auth::id(), 'user_name' => self::userName(),
        ]);
    }

    public static function userName(): ?string
    {
        return Auth::user()?->name;
    }
}
