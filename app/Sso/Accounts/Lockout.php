<?php

namespace App\Sso\Accounts;

use App\Models\User;
use App\Sso\Activity;

class Lockout
{
    public static function isLocked(User $user): bool
    {
        return $user->account_locked
            && ($user->locked_until === null || $user->locked_until->isFuture());
    }

    public static function recordFailure(User $user): void
    {
        $user->increment('failed_attempts');
        $user->refresh();

        $locks = $user->failed_attempts >= config('sso.lockout.max_attempts');
        if ($locks) {
            $user->account_locked = true;
            $user->locked_until = now()->addMinutes(config('sso.lockout.minutes'));
        }

        $user->save();
        // Called only while the account is not locked, so this is the start of a lock.
        if ($locks) {
            Activity::log($user, 'Account locked after '.config('sso.lockout.max_attempts').' failed sign-ins', Activity::AUTH);
        }
    }

    public static function clear(User $user): void
    {
        $user->failed_attempts = 0;
        $user->account_locked = false;
        $user->locked_until = null;
        $user->save();
    }
}
