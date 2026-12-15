<?php

namespace App\Support;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

final class Audit
{
    /** $actor: who did it, when that is not the signed-in user (e.g. a password set from an emailed link). */
    public static function log(Request $request, string $action, ?Model $subject = null, array $metadata = [], ?Model $actor = null): void
    {
        AuditLog::create([
            'user_id' => $actor?->getKey() ?? $request->user()?->id,
            'action' => $action,
            'subject_type' => $subject ? class_basename($subject) : null,
            'subject_id' => $subject?->getKey(),
            'metadata' => self::clean($metadata) ?: null,
            'ip_address' => $request->ip(),
        ]);
    }

    /** Drops anything that looks like a secret, at any depth. */
    private static function clean(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match('/pass|secret|token|_enc$/i', $key)) {
                continue;
            }
            $out[$key] = is_array($value) ? self::clean($value) : $value;
        }

        return $out;
    }
}
