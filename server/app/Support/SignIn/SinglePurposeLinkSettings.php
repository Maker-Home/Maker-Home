<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Enums\SettingType;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Support\SessionReviews\SessionReviewSettings;
use App\Support\SettingDeclaration;
use App\Support\Settings\SettingChecks;
use App\Support\Stubs\SinglePurposeLinkTypes;

/**
 * The settings of single-purpose links (docs/design.md SEC-32, R33): how long each type of link lives
 * from when it is made, and how long the token it is exchanged for lives and may sit idle. Lifetimes are
 * numbers of seconds.
 *
 * They start from SEC-32's table. A link to pay what is overdue lives while its case is open and works
 * until it is paid, which its case answers; its setting is the longest it may wait. A link to confirm a
 * mailing list sign-up lives some days. A link to manage an address's subscriptions lives while the
 * address is on a list. Whether a
 * link works once is no setting: once means one completed act, never one opening, and follows from the
 * record, whose owner answers that it no longer stands once the act is done ({@see SinglePurposeLinkTypes}).
 * A link may so be opened any number of times, by a mail scanner first, until its act is done.
 */
final class SinglePurposeLinkSettings
{
    /** How long the token a link is exchanged for lasts, at most: never past the link's own end. */
    public const string TOKEN_SECONDS = 'singlePurposeLinkTokenSeconds';

    /** How long a link's token may sit idle before its session ends. */
    public const string IDLE_SECONDS = 'singlePurposeLinkIdleSeconds';

    /** The least a link of any type may live, in seconds. */
    private const int LEAST_LIFETIME = 3_600;

    /**
     * The name of the setting that says how long a link of a type lives from when it is made.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     */
    public static function lifetime(SinglePurposeLinkType $type): string
    {
        return $type->value.'LinkSeconds';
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
        foreach (SinglePurposeLinkType::cases() as $type) {
            $declarations[] = new SettingDeclaration(self::lifetime($type), SettingType::Integer, self::defaultLifetime($type));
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
        foreach (SinglePurposeLinkType::cases() as $type) {
            $checks[self::lifetime($type)] = SettingChecks::atLeast(self::LEAST_LIFETIME);
        }

        return $checks;
    }

    /**
     * How long a link of a type lives until a setting says otherwise, in seconds.
     *
     * @param  SinglePurposeLinkType  $type  The type.
     */
    private static function defaultLifetime(SinglePurposeLinkType $type): int
    {
        return match ($type) {
            SinglePurposeLinkType::PayOverdue => 3_888_000,
            SinglePurposeLinkType::ConfirmSubscription => 604_800,
            SinglePurposeLinkType::ManageSubscriptions,
            // A registration's links stop when its session ends, which their owner answers; this is the most.
            SinglePurposeLinkType::ManageRegistration,
            SinglePurposeLinkType::ConfirmRegistrationAddress,
            // A waitlist's link stops once its place has ended, which its owner answers; this is the most.
            SinglePurposeLinkType::WaitlistEntry => 31_536_000,
            // An invitation's link stops once it is answered, canceled or run out, which its owner answers; this is the most.
            SinglePurposeLinkType::MembershipInvitation => 2_592_000,
            // A signature request's link stops once the request is signed or ended, which its owner answers; this is the most.
            SinglePurposeLinkType::SignatureRequest => 86_400,
            // A no-show's link stops once it is appealed, once appeals of it close or once it no longer
            // counts, which its owner answers; this is the most, as long as the longest time to appeal.
            SinglePurposeLinkType::NoShowAppeal => 7_776_000,
            // A review's link stops once it is answered or closes, which its owner answers; this is the
            // most, as long as the longest a review stays open.
            SinglePurposeLinkType::SessionReview => SessionReviewSettings::MOST_OPEN_DAYS * 86_400,
        };
    }
}
