<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\Area;
use App\ApiClient\GivenWithin;
use App\ApiClient\RoleLevels;
use App\Support\Admin\MembershipWords;

/**
 * What a role or a certification lets its holder do, in the words its page shows (docs/design.md PRM-3,
 * PRM-5, CERT-2): each area with a level above none, as "Members: Edit", then the extra permissions by the
 * catalogue's meaning, and for a certification where they reach. A certification's card reads
 * "Permissions: Members: View, Events: Edit; also record an ID check, within its course." or
 * "Permissions: none." Where the catalogue gave no meaning for an extra permission, the count of them is
 * said in its place, since a page never shows a permission's key. Every level and reach is the server's.
 */
final class PowerWords
{
    /**
     * The levels by area, as a role or a certification answers them.
     *
     * @param  RoleLevels  $levels  The levels.
     * @return array<string, string> Each area's level, by the area's key.
     */
    public static function levelsOf(RoleLevels $levels): array
    {
        $by = [];
        foreach (Area::cases() as $area) {
            $by[$area->value] = RoleForm::levelIn($levels, $area);
        }

        return $by;
    }

    /**
     * The powers in words, with no reach: "Members: Edit, Events: View; also reset another person's second
     * factor"; empty where there are none.
     *
     * @param  array<string, string>  $levels  Each area's level, by the area's key.
     * @param  list<string>  $apart  The keys of the extra permissions.
     * @param  array<string, string>  $meanings  The catalogue's meaning of each permission, by key; empty where it could not be read.
     */
    public static function of(array $levels, array $apart, array $meanings): string
    {
        $shown = [];
        foreach ($levels as $area => $level) {
            if ($level !== 'none' && $level !== '') {
                $shown[] = ucfirst($area).': '.ucfirst($level);
            }
        }
        $extra = self::apart($apart, $meanings);
        if ($shown === []) {
            return $extra;
        }

        return implode(', ', $shown).($extra === '' ? '' : '; also '.$extra);
    }

    /**
     * The extra permissions in words, each by the catalogue's meaning, in the order given; where one has
     * no meaning, their count: "2 extra permissions". Empty for none.
     *
     * @param  list<string>  $apart  The keys.
     * @param  array<string, string>  $meanings  The catalogue's meaning of each permission, by key.
     */
    public static function apart(array $apart, array $meanings): string
    {
        return self::named($apart, $meanings, 'extra permission');
    }

    /**
     * Where a certification's permissions reach, as the end of its sentence: "everywhere", "within its
     * area", "within its course"; for a reach the server no longer knows, that it gives nothing.
     *
     * @param  GivenWithin|string|null  $within  The reach, as answered.
     */
    public static function within(GivenWithin|string|null $within): string
    {
        $known = $within instanceof GivenWithin ? $within : GivenWithin::tryFrom($within ?? '');

        return match ($known) {
            GivenWithin::Everywhere => 'everywhere',
            GivenWithin::Area => 'within its area',
            GivenWithin::Course => 'within its course',
            null => 'nowhere until a system admin sets where they reach',
        };
    }

    /**
     * A certification's line of what it carries: "Permissions: Members: View; also record an ID check,
     * within its course." or "Permissions: none."
     *
     * @param  array<string, string>  $levels  Each area's level, by the area's key.
     * @param  list<string>  $apart  The keys of the extra permissions.
     * @param  GivenWithin|string|null  $within  Where they reach.
     * @param  array<string, string>  $meanings  The catalogue's meaning of each permission, by key.
     */
    public static function certification(array $levels, array $apart, GivenWithin|string|null $within, array $meanings): string
    {
        $powers = self::of($levels, $apart, $meanings);

        return $powers === '' ? 'Permissions: none.' : 'Permissions: '.$powers.', '.self::within($within).'.';
    }

    /**
     * Whether a certification carries anything: a level above none in some area, or an extra permission.
     *
     * @param  array<string, string>  $levels  Each area's level, by the area's key.
     * @param  list<string>  $apart  The keys of the extra permissions.
     */
    public static function carries(array $levels, array $apart): bool
    {
        return self::of($levels, $apart, []) !== '';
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
     * "within its area" or "within its course".
     *
     * @param  GivenWithin|string  $within  Where, as answered.
     */
    public static function givenWithin(GivenWithin|string $within): string
    {
        $known = $within instanceof GivenWithin ? $within : GivenWithin::tryFrom($within);

        return $known === GivenWithin::Everywhere ? '' : self::within($known);
    }
}
