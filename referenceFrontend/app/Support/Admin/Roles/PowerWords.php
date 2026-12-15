<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\GrantedWithin;
use App\Support\Admin\MembershipWords;
use App\Support\Admin\Permissions\PermissionGrid;

/**
 * What a role or a certification lets its holder do, in the words its page shows (docs/design.md PRM-3,
 * PRM-5, CERT-2): each area with something given and its count of the permissions a role can be given
 * there, "Members 15 of 70", or All permissions, and for a certification where they reach: "Permissions:
 * Members 3 of 70, within its program." or "Permissions: none." A list of single permissions is said by
 * the catalogue's meaning of each; where the catalogue gave no meaning, their count, since a page never
 * shows a permission's key. Every reach is the server's.
 */
final class PowerWords
{
    /**
     * The permissions in words, by area, as a role's or a certification's line says them: "All
     * permissions", or each area with something given and its count, "Members 15 of 70, Events 65 of 71";
     * empty where nothing is given.
     *
     * @param  PermissionGrid  $grid  The grid the counts are of.
     * @param  list<string>  $keys  The permissions given.
     */
    public static function of(PermissionGrid $grid, array $keys): string
    {
        if (RoleForm::hasAllPermissions($keys)) {
            return 'All permissions';
        }
        $shown = [];
        foreach ($grid->cards() as $card) {
            if ($grid->countOf($card, $keys) > 0) {
                $shown[] = $card->title.' '.$grid->countLine($card, $keys);
            }
        }

        return implode(', ', $shown);
    }

    /**
     * Where a certification's permissions reach, as the end of its sentence: "everywhere", "within its
     * area", "within its program"; for a reach the server no longer knows, that it gives nothing.
     *
     * @param  GrantedWithin|string|null  $within  The reach, as answered.
     */
    public static function within(GrantedWithin|string|null $within): string
    {
        $known = $within instanceof GrantedWithin ? $within : GrantedWithin::tryFrom($within ?? '');

        return match ($known) {
            GrantedWithin::Everywhere => 'everywhere',
            GrantedWithin::Area => 'within its area',
            GrantedWithin::Program => 'within its program',
            null => 'nowhere until a system admin sets where they reach',
        };
    }

    /**
     * A certification's line of what it carries: "Permissions: Members 3 of 70, within its program." or
     * "Permissions: none."
     *
     * @param  PermissionGrid  $grid  The grid the counts are of.
     * @param  list<string>  $keys  The permissions it carries.
     * @param  GrantedWithin|string|null  $within  Where they reach.
     */
    public static function certification(PermissionGrid $grid, array $keys, GrantedWithin|string|null $within): string
    {
        $powers = self::of($grid, $keys);

        return $powers === '' ? 'Permissions: none.' : 'Permissions: '.$powers.', '.self::within($within).'.';
    }

    /**
     * A list of permissions in words, each by the catalogue's meaning, as a preview or a warning names
     * them: "list people, see the roles"; the count where one has no meaning.
     *
     * @param  list<string>  $keys  The keys.
     * @param  array<string, string>  $meanings  The catalogue's meaning of each permission, by key.
     */
    public static function permissions(array $keys, array $meanings): string
    {
        return self::named($keys, $meanings, 'permission');
    }

    /**
     * Permissions by the catalogue's meaning, each as part of a sentence, in the order given; where one
     * has no meaning, their count with the noun given.
     *
     * @param  list<string>  $keys  The keys.
     * @param  array<string, string>  $meanings  The catalogue's meaning of each permission, by key.
     * @param  string  $noun  What one is called where they are counted.
     */
    private static function named(array $keys, array $meanings, string $noun): string
    {
        $words = [];
        foreach ($keys as $key) {
            if (! isset($meanings[$key])) {
                return count($keys) === 1 ? '1 '.$noun : count($keys).' '.$noun.'s';
            }
            $words[] = lcfirst(rtrim($meanings[$key], '.'));
        }

        return implode(', ', $words);
    }

    /**
     * A certification as a source of powers: "Orientation instructor (certification, counts until 4 Dec
     * 2030)" or "… (certification, does not expire)"; one whose name the caller may not see is "A
     * certification you may not see".
     *
     * @param  ?string  $name  Its name; null where the caller may not see the holding.
     * @param  ?string  $countsUntil  The last day the holding counts; null where it never expires.
     */
    public static function certificationSource(?string $name, ?string $countsUntil): string
    {
        return ($name ?? 'A certification you may not see').' (certification, '.($countsUntil === null ? 'does not expire' : 'counts until '.MembershipWords::day($countsUntil)).')';
    }

    /**
     * Where a certification gives a permission, as a holder's line adds it: nothing for everywhere,
     * "within its area" or "within its program".
     *
     * @param  GrantedWithin|string  $within  Where, as answered.
     */
    public static function givenWithin(GrantedWithin|string $within): string
    {
        $known = $within instanceof GrantedWithin ? $within : GrantedWithin::tryFrom($within);

        return $known === GrantedWithin::Everywhere ? '' : self::within($known);
    }
}
