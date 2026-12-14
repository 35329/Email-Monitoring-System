<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Support\Access;
use App\Support\Fmt;
use App\Support\Listing;
use Illuminate\Http\Request;

/**
 * Who changed what. Super admins only: entries span every organization and include sign-ins.
 * Secrets never reach the log (Audit::log drops them), so nothing here needs masking.
 */
class AuditLogController
{
    public function index(Request $request): array
    {
        Access::of($request->user())->requireSuper();
        $query = AuditLog::query()->with('user:id,full_name,email');
        if (($action = (string) $request->query('action')) !== '') {
            // "user" matches user.invited, user.updated ...; "auth.login" matches exactly.
            str_contains($action, '.') ? $query->where('action', $action) : $query->where('action', 'like', addcslashes($action, '%_\\').'.%');
        }
        if (($userId = $request->query('user_id')) !== null && $userId !== '') {
            $query->where('user_id', (int) $userId);
        }
        if (($subject = (string) $request->query('subject_type')) !== '') {
            $query->where('subject_type', $subject);
        }
        if (($search = trim((string) $request->query('q'))) !== '') {
            $query->where(fn ($q) => $q->where('action', 'like', Listing::like($search))
                ->orWhere('ip_address', 'like', Listing::like($search))
                ->orWhereHas('user', fn ($u) => $u->where('email', 'like', Listing::like($search))->orWhere('full_name', 'like', Listing::like($search))));
        }
        foreach (['from' => '>=', 'to' => '<='] as $param => $op) {
            if (($date = $request->query($param)) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date)) {
                $query->where('created_at', $op, $param === 'from' ? "{$date} 00:00:00" : "{$date} 23:59:59");
            }
        }

        return Listing::page($request, $query, ['created_at' => 'created_at', 'action' => 'action'], '-created_at', fn (AuditLog $a) => [
            'id' => $a->id,
            'action' => $a->action,
            'user_id' => $a->user_id,
            'user_name' => $a->user?->full_name,
            'user_email' => $a->user?->email,
            'subject_type' => $a->subject_type,
            'subject_id' => $a->subject_id,
            'metadata' => $a->metadata ?? (object) [],
            'ip_address' => $a->ip_address,
            'created_at' => Fmt::iso($a->created_at),
        ]);
    }
}
