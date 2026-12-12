<?php

namespace App\Sso\Accounts;

use App\Models\User;

/** What tokens and user info say about a user. */
class UserClaims
{
    /** @return list<string> */
    public static function roles(User $user): array
    {
        return $user->roleNames();
    }

    public static function displayName(User $user): string
    {
        $name = trim(trim((string) $user->first_name).' '.trim((string) $user->last_name));

        return $name !== '' ? $name : (string) $user->username;
    }

    public static function userType(User $user): ?string
    {
        return $user->userType?->user_type_name;
    }

    public static function profile(User $user): array
    {
        $profile = [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'middle_name' => $user->middle_name,
            'middle_initial' => $user->middle_initial,
        ];
        if ($user->student_no !== null) {
            $profile['studentNo'] = $user->student_no;
        }
        if ($user->employee_no !== null) {
            $profile['employeeNo'] = $user->employee_no;
        }

        return $profile;
    }

    /**
     * The standard OpenID profile claims. Name parts that are empty are left out.
     *
     * @return array<string, mixed>
     */
    public static function standardProfile(User $user): array
    {
        $claims = [
            'name' => self::displayName($user),
            'preferred_username' => $user->username,
        ];
        foreach (['given_name' => 'first_name', 'family_name' => 'last_name', 'middle_name' => 'middle_name'] as $claim => $column) {
            $value = trim((string) $user->{$column});
            if ($value !== '') {
                $claims[$claim] = $value;
            }
        }
        $claims['updated_at'] = $user->updated_at?->getTimestamp() ?? $user->created_at?->getTimestamp() ?? time();

        return $claims;
    }

    /**
     * Claims for the userinfo endpoint.
     *
     * @param  list<string>  $scopes
     */
    public static function forUserInfo(User $user, array $scopes): array
    {
        $claims = [
            'sub' => (string) $user->getKey(),
            'user_id' => (int) $user->getKey(),
            'user_type' => self::userType($user),
            'roles' => self::roles($user),
        ];

        if (in_array('profile', $scopes, true)) {
            $claims += self::standardProfile($user);
            $claims['user_profile'] = self::profile($user);
        }
        if (in_array('email', $scopes, true)) {
            $claims['email'] = $user->email;
        }

        return $claims;
    }

    /**
     * Why the user may not be given tokens, or null when they may. A lock is not a reason: it limits typing the
     * password at the login form only, so a stranger's wrong guesses do not sign the person out of their apps.
     */
    public static function inactiveReason(User $user): ?string
    {
        return match (true) {
            ! $user->status_flag => 'This account is disabled.',
            (bool) $user->must_change_password => 'The user must change their password before signing in to apps.',
            default => null,
        };
    }
}
