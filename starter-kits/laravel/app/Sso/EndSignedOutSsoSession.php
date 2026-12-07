<?php

namespace App\Sso;

use Illuminate\Auth\Events\Authenticated;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Single logout. Laravel fires Authenticated when it loads the signed-in user from the session, before `auth`,
 * policies or Sanctum use that user. If the SSO said this user's SSO session ended
 * (see SsoController::backchannelLogout), log them out here, so the request continues as a guest.
 */
class EndSignedOutSsoSession
{
    public function handle(Authenticated $event): void
    {
        $request = request();
        if ($event->guard !== 'web' || ! $request->hasSession()) {
            return;
        }
        $sid = $request->session()->get('sso.sid');
        if ($sid && Cache::has('sso:signed-out:'.$sid)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}
