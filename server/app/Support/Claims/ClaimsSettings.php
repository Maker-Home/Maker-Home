<?php

declare(strict_types=1);

namespace App\Support\Claims;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;
use App\Support\Settings\SettingChecks;

/**
 * The settings the claims part reads (docs/design.md MIG-4, W-72), each a whole number: how many days a
 * person may go unseen before no invitation to claim goes to them, since their address may be someone
 * else's by then, and the most invitations one run may send.
 */
final class ClaimsSettings
{
    /**
     * How many days after a person was last seen an invitation to claim still goes to them. A person is
     * seen while a membership covers them in good standing, grace, a pause or pending, and was last
     * seen on the last day a membership that covered them was paid for or ran.
     */
    public const string NOT_SEEN_DAYS = 'claimNotSeenDays';

    /** The most invitations one run may send. */
    public const string RUN_MOST = 'claimInvitationRunMost';

    /** Each setting's default and its least value. */
    private const array VALUES = [
        self::NOT_SEEN_DAYS => [730, 1],
        self::RUN_MOST => [500, 1],
    ];

    /**
     * The settings the claims part declares.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        $declarations = [];
        foreach (self::VALUES as $name => [$default]) {
            $declarations[] = new SettingDeclaration($name, SettingType::Integer, $default);
        }

        return $declarations;
    }

    /**
     * What each setting must be beyond its type, by name.
     *
     * @return array<string, \Closure(string|int|bool|array<array-key, mixed>): ?string>
     */
    public static function checks(): array
    {
        $checks = [];
        foreach (self::VALUES as $name => [, $least]) {
            $checks[$name] = SettingChecks::atLeast($least);
        }

        return $checks;
    }
}
