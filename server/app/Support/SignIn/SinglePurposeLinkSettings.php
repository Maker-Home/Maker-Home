<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Enums\SettingType;
use App\Enums\SignIn\SinglePurposeLinkKind;
use App\Support\Seams\SinglePurposeLinkKinds;
use App\Support\SettingDeclaration;
use App\Support\Settings\SettingChecks;

/**
 * The settings of single-purpose links (docs/design.md SEC-32, R33): how long each kind of link lives
 * from when it is made, and how long the token it is exchanged for lives and may sit idle. Lifetimes are
 * numbers of seconds.
 *
 * They start from SEC-32's table. A link to pay what is overdue lives while its case is open and works
 * until it is paid, which its case answers; its setting is the longest it may wait. A link to confirm a
 * mailing list sign-up lives some days. A link to manage an address's subscriptions lives while the
 * address is on a list. A link to stop a recurring donation lives while the donation recurs. Whether a
 * link works once is no setting: once means one completed act, never one opening, and follows from the
 * record, whose owner answers that it no longer stands once the act is done ({@see SinglePurposeLinkKinds}).
 * A link may so be opened any number of times, by a mail scanner first, until its act is done.
 */
final class SinglePurposeLinkSettings
{
    /** How long the token a link is exchanged for lasts, at most: never past the link's own end. */
    public const string TOKEN_SECONDS = 'singlePurposeLinkTokenSeconds';

    /** How long a link's token may sit idle before its session ends. */
    public const string IDLE_SECONDS = 'singlePurposeLinkIdleSeconds';

    /** The least a link of any kind may live, in seconds. */
    private const int LEAST_LIFETIME = 3_600;

    /**
     * The name of the setting that says how long a link of a kind lives from when it is made.
     *
     * @param  SinglePurposeLinkKind  $kind  The kind.
     */
    public static function lifetime(SinglePurposeLinkKind $kind): string
    {
        return $kind->value.'LinkSeconds';
    }

    /**
     * The settings this part declares.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        $declarations = [
            new SettingDeclaration(self::TOKEN_SECONDS, SettingType::Integer, 3_600),
            new SettingDeclaration(self::IDLE_SECONDS, SettingType::Integer, 1_800),
        ];
        foreach (SinglePurposeLinkKind::cases() as $kind) {
            $declarations[] = new SettingDeclaration(self::lifetime($kind), SettingType::Integer, self::defaultLifetime($kind));
        }

        return $declarations;
    }

    /**
     * What each number must be beyond its type, by name.
     *
     * @return array<string, \Closure(string|int|bool|array<array-key, mixed>): ?string>
     */
    public static function checks(): array
    {
        $checks = [
            self::TOKEN_SECONDS => SettingChecks::atLeast(300),
            self::IDLE_SECONDS => SettingChecks::atLeast(60),
        ];
        foreach (SinglePurposeLinkKind::cases() as $kind) {
            $checks[self::lifetime($kind)] = SettingChecks::atLeast(self::LEAST_LIFETIME);
        }

        return $checks;
    }

    /**
     * How long a link of a kind lives until a setting says otherwise, in seconds.
     *
     * @param  SinglePurposeLinkKind  $kind  The kind.
     */
    private static function defaultLifetime(SinglePurposeLinkKind $kind): int
    {
        return match ($kind) {
            SinglePurposeLinkKind::PayOverdue => 3_888_000,
            SinglePurposeLinkKind::ConfirmSubscription => 604_800,
            SinglePurposeLinkKind::ManageSubscriptions,
            SinglePurposeLinkKind::StopDonation => 31_536_000,
        };
    }
}
