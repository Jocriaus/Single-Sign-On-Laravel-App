<?php

namespace App\Sso\Api;

use stdClass;

/**
 * Removes secrets and personal details from request and response bodies before they reach the API audit trail.
 * JSON values under a sensitive or personal key are replaced at any depth (an object or list whole); bodies that
 * are not JSON are not stored. Ids, roles, account types and states, app details and timestamps stay readable.
 */
class SensitiveDataMasker
{
    public const REDACTED = '***';
    public const NON_JSON_OMITTED = '[non-JSON body omitted]';
    public const MAX_LENGTH = 10000;

    /** Secrets. Compared ignoring case, "_" and "-", so refresh_token equals refreshToken. */
    private const SENSITIVE = [
        'password', 'newpassword', 'currentpassword', 'oldpassword', 'confirmpassword',
        'token', 'accesstoken', 'refreshtoken', 'idtoken',
        'clientsecret', 'secret', 'authorization', 'temporarypassword',
    ];

    /**
     * Who a person is: names, email, sign-in name and ID numbers, where they connect from. Compared the same way.
     * "name" is a person's name wherever it appears (an app's display name is clientName). "activity" is an
     * activity-log text listed by the admin API, which names accounts ("Created account 2026-000123"); the
     * activity log itself keeps it.
     */
    private const PERSONAL = [
        'email', 'username', 'preferredusername',
        'name', 'firstname', 'middlename', 'middleinitial', 'lastname', 'suffix', 'givenname', 'familyname',
        'studentnumber', 'studentno', 'employeenumber', 'employeeno', 'userprofile',
        'ipaddress', 'useragent', 'activity',
    ];

    public function mask(?string $body): ?string
    {
        if ($body === null || trim($body) === '') {
            return $body;
        }

        $root = json_decode($body);
        if (! is_array($root) && ! $root instanceof stdClass) {
            return self::NON_JSON_OMITTED;
        }

        $json = json_encode($this->maskValue($root), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return mb_substr((string) $json, 0, self::MAX_LENGTH);
    }

    private function maskValue(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            foreach (get_object_vars($value) as $key => $inner) {
                $value->{$key} = $this->isSensitive((string) $key) ? self::REDACTED : $this->maskValue($inner);
            }
        } elseif (is_array($value)) {
            return array_map(fn ($inner) => $this->maskValue($inner), $value);
        }

        return $value;
    }

    private function isSensitive(string $key): bool
    {
        $normalised = str_replace(['_', '-'], '', mb_strtolower($key));

        return in_array($normalised, self::SENSITIVE, true) || in_array($normalised, self::PERSONAL, true);
    }
}
