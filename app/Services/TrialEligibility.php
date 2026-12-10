<?php

namespace App\Services;

class TrialEligibility
{
    public static function identities($user): array
    {
        $values = [
            'email' => strtolower(trim($user->email ?? '')),
            'phone' => preg_replace('/\D+/', '', $user->phone ?? ''),
            'device' => trim($user->trial_device_id ?? ''),
        ];
        $identities = [];
        foreach ($values as $kind => $value) {
            if ($value !== '' && !($kind === 'email' && strpos($value, '@email.tmp') !== false)) {
                $identities[$kind] = hash('sha256', $value);
            }
        }
        return $identities;
    }
}
