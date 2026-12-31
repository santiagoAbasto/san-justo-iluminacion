<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SecurityAudit
{
    public static function record(string $event, ?Request $request = null, array $context = []): void
    {
        $entry = [
            'event' => preg_match('/^[a-z][a-z0-9_.-]{0,79}$/D', $event) ? $event : 'audit.invalid_event',
            'occurred_at_utc' => now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'admin_id' => Auth::guard('admin')->id(),
            'ip' => $request && filter_var($request->ip(), FILTER_VALIDATE_IP) ? $request->ip() : null,
        ];

        foreach (['target_type', 'outcome', 'reason'] as $field) {
            if (isset($context[$field]) && is_string($context[$field])
                && preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $context[$field])) {
                $entry[$field] = $context[$field];
            }
        }
        if (isset($context['target_id']) && (is_int($context['target_id'])
            || (is_string($context['target_id']) && ctype_digit($context['target_id'])))) {
            $entry['target_id'] = (string) $context['target_id'];
        }
        if (isset($context['changed_fields']) && is_array($context['changed_fields'])) {
            $entry['changed_fields'] = array_values(array_unique(array_filter(
                array_slice($context['changed_fields'], 0, 50),
                static fn ($field) => is_string($field) && preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $field),
            )));
        }

        try {
            Log::build([
                'driver' => 'daily',
                'name' => 'security',
                'path' => storage_path('logs/security.log'),
                'level' => 'notice',
                'days' => 30,
                'permission' => 0600,
                'locking' => true,
            ])->notice('security.audit', $entry);
        } catch (Throwable) {
            // Keep completed changes usable, but leave an operator-visible signal.
            error_log('SECURITY_AUDIT_WRITE_FAILED: private security log unavailable.');
        }
    }
}
