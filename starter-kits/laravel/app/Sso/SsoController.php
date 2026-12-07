<?php

namespace App\Sso;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sign-in, sign-out and single logout through the BulSU SSO server. After sign-in the user is logged in with
 * Laravel's normal session guard, so auth middleware, policies and Sanctum SPA authentication work unchanged.
 */
class SsoController extends Controller
{
    public function __construct(private SsoClient $sso)
    {
    }

    /** GET /sso/login: send the browser to the SSO login page. ?return_to=/path comes back to that page. */
    public function redirect(Request $request)
    {
        $login = [
            'state' => Str::random(40),
            'nonce' => Str::random(40),
            'verifier' => Str::random(64),
            'return_to' => self::localPath($request->query('return_to')),
        ];
        $request->session()->put('sso.login', $login);

        return redirect()->away($this->sso->authorizationUrl($login['state'], $login['nonce'], $login['verifier']));
    }

    /** GET /sso/callback: the SSO server sends the browser back here with a one-time code. */
    public function callback(Request $request)
    {
        $login = $request->session()->pull('sso.login');
        if (! $login || ! hash_equals($login['state'], (string) $request->query('state'))) {
            return redirect()->route('sso.login'); // expired or replayed: start again
        }
        if ($request->has('error')) {
            abort(403, 'Sign-in was cancelled or refused.');
        }

        $tokens = $this->sso->exchangeCode((string) $request->query('code'), $login['verifier']);
        $claims = $this->sso->verifyIdToken($tokens['id_token'], $login['nonce']);

        $user = $this->findUser($claims);
        if (! $user) {
            abort(403, 'Your BulSU account has no access to this app.');
        }

        Auth::login($user);
        $request->session()->regenerate(); // new session id after sign-in
        $request->session()->put('sso.sid', $claims['sid'] ?? null);
        $request->session()->put('sso.id_token', $tokens['id_token']);

        return redirect()->to($login['return_to'] ?? config('sso.home'));
    }

    /**
     * GET /sso/logout: end this app's session and the SSO session. A plain link so SPAs can use
     * window.location; the worst a third-party site can do with it is sign the user out.
     */
    public function logout(Request $request)
    {
        $idToken = $request->session()->get('sso.id_token');
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return $idToken
            ? redirect()->away($this->sso->endSessionUrl($idToken))
            : redirect()->to(config('sso.post_logout_redirect_uri'));
    }

    /**
     * POST /sso/backchannel-logout: the SSO server says this user signed out (from this or another app).
     * Remembers the SSO session id; EndSignedOutSsoSession ends the matching session on its next request.
     */
    public function backchannelLogout(Request $request)
    {
        try {
            $claims = $this->sso->verifyLogoutToken((string) $request->input('logout_token'));
        } catch (Throwable $e) {
            return response()->json(['error' => 'invalid_request'], 400)->header('Cache-Control', 'no-store');
        }
        Cache::put('sso:signed-out:'.$claims['sid'], true, now()->addDay());

        return response('', 200)->header('Cache-Control', 'no-store');
    }

    /**
     * Finds the local user for an SSO sign-in. Adjust to your users table.
     * Claims: sub (stable SSO user id), preferred_username, name, email, roles, user_type.
     */
    protected function findUser(array $claims): ?User
    {
        $user = User::where('sso_sub', $claims['sub'])->first();

        // First SSO sign-in of an existing account: link it by email.
        if (! $user && ! empty($claims['email'])) {
            $user = User::where('email', $claims['email'])->whereNull('sso_sub')->first();
            $user?->forceFill(['sso_sub' => $claims['sub']])->save();
        }

        if (! $user && config('sso.create_users')) {
            $user = new User();
            $user->forceFill([
                'name' => $claims['name'] ?? $claims['preferred_username'],
                'email' => $claims['email'] ?? $claims['preferred_username'].'@sso.local',
                'password' => Hash::make(Str::random(64)), // never used: sign-in goes through the SSO
                'sso_sub' => $claims['sub'],
            ])->save();
        }

        return $user;
    }

    /** Only same-site paths, so ?return_to= can't send users to another site after sign-in. */
    private static function localPath(mixed $value): ?string
    {
        return is_string($value) && str_starts_with($value, '/') && ! str_starts_with($value, '//')
            && ! str_starts_with($value, '/\\') ? $value : null;
    }
}
