<?php

namespace App\Support;

use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Two\User as OAuth2User;

/**
 * Whether an OAuth sign-in actually granted access to the mailbox.
 *
 * Google lists each permission of an unverified app as its own checkbox, so a
 * user can approve the sign-in with mail access left unticked. The tokens then
 * work for the name and address only, and the first IMAP login fails with a
 * bare "AUTHENTICATIONFAILED Invalid credentials" long after the connect
 * screen is gone. Checking the granted scopes up front turns that into a clear
 * message on the spot.
 */
final class OAuthMailScope
{
    /**
     * The granted scopes as the provider reported them. Socialite splits them
     * on the provider's own separator; this splits again on spaces and commas,
     * so a list in either form is read the same.
     *
     * @param  array<mixed>|null  $approved
     * @return list<string>
     */
    public static function granted(?array $approved): array
    {
        $joined = implode(' ', array_map(fn (mixed $scope): string => is_string($scope) ? $scope : '', $approved ?? []));

        return array_values(array_filter(preg_split('/[\s,]+/', $joined) ?: []));
    }

    /**
     * allowsMail() for a signed-in Socialite user. Only an OAuth 2 user
     * carries the granted scopes; any other reports none.
     *
     * @param  list<string>  $required  any one of these is enough
     */
    public static function userAllowsMail(SocialiteUser $user, array $required): bool
    {
        return self::allowsMail($user instanceof OAuth2User ? $user->approvedScopes : null, $required);
    }

    /**
     * True unless the provider said what it granted and mail access is not
     * among it. A response that lists no scopes at all proves nothing either
     * way, so it is let through and the sync reports any real failure.
     *
     * Microsoft may return a scope bare (Mail.ReadWrite) or as a Graph URL
     * (https://graph.microsoft.com/Mail.ReadWrite), so only the last part is
     * compared, without case.
     *
     * @param  array<mixed>|null  $approved
     * @param  list<string>  $required  any one of these is enough
     */
    public static function allowsMail(?array $approved, array $required): bool
    {
        $granted = self::granted($approved);

        if ($granted === []) {
            return true;
        }

        $leaf = fn (string $scope): string => strtolower(str_starts_with($scope, 'https://graph.microsoft.com/')
            ? substr($scope, strlen('https://graph.microsoft.com/'))
            : $scope);

        $grantedLeaves = array_map($leaf, $granted);

        foreach ($required as $scope) {
            if (in_array($leaf($scope), $grantedLeaves, true)) {
                return true;
            }
        }

        return false;
    }
}
