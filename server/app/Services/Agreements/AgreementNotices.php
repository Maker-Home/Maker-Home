<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Services\Notifications\NoticeValues;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;

/**
 * The agreements part's notices (docs/design.md AGR-3, AGR-8, NTF-1, NTF-3): a person who signed an
 * earlier version of an agreement is told, when a new version asks everyone to sign again by a day and
 * again 7 days before it, by email or a chat direct message, with a link to sign the current version. A
 * person under 18 is told with words of their own, that they and a parent or guardian sign it, while
 * their own part is still to sign; and each guardian on record of theirs is told, with a link to sign it
 * for them, while the guardian's part is. Each is about a person's own waiver, so none can be turned
 * off. The agreement's name is an admin's, and the people's names are typed, so an address nobody
 * confirmed is greeted with a neutral word.
 */
final class AgreementNotices
{
    /** A person is asked to sign the new version of an agreement by a day. */
    public const string SIGN_AGAIN_DUE = 'agreements.signAgainDue';

    /** A guardian on record is asked to sign the new version of an agreement for a person under 18 by a day. */
    public const string SIGN_AGAIN_DUE_GUARDIAN = 'agreements.signAgainDueGuardian';

    /** A person under 18 is asked to sign the new version of an agreement, with a parent or guardian, by a day. */
    public const string SIGN_AGAIN_DUE_MINOR = 'agreements.signAgainDueMinor';

    /** The made-up values a preview and a test send are filled with. */
    public const array SAMPLES = [
        ...NoticeValues::SAMPLES,
        SignerOfSignAgainDue::AGREEMENT => 'Sample agreement',
        SignerOfSignAgainDue::SIGN_AGAIN_BY => 'the day to sign it by',
        SignerOfSignAgainDue::SIGN_LINK => 'https://members.example.org/portal/agreements/3vQ8mW2pK7rT1xY5zB9nC4/versions/2',
    ];

    /**
     * Every notice of the part.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $body = 'Hello {name}. There is a new version of {agreement} at {organization}, and everyone who signed an earlier one is asked to sign it by {signAgainBy}. Your signature counts until then. Sign it here: {signLink}';
        $under18 = 'Hello {name}. There is a new version of {agreement}. You and a parent or guardian are asked to sign it by {signAgainBy}.{noGuardian} Sign it here: {signLink}';
        $guardian = 'Hello {name}. There is a new version of {agreement}. You and {child} are asked to sign it by {signAgainBy}. Sign for {child} here: {signLink}';

        return [
            new NotificationEntry(
                key: self::SIGN_AGAIN_DUE,
                hook: HookName::AgreementSignAgainDue,
                receivers: SignerOfSignAgainDue::class,
                audience: Audience::Person,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: false,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::long('Please sign the new version of {agreement} by {signAgainBy}', $body), Wording::short($body)],
                samples: self::SAMPLES,
                typedParameters: NoticeValues::TYPED,
            ),
            new NotificationEntry(
                key: self::SIGN_AGAIN_DUE_GUARDIAN,
                hook: HookName::AgreementSignAgainDue,
                receivers: GuardiansOfSignAgainDue::class,
                audience: Audience::Person,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: false,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::long('Please sign the new version of {agreement} for {child} by {signAgainBy}', $guardian), Wording::short($guardian)],
                samples: [...self::SAMPLES, GuardiansOfSignAgainDue::CHILD => 'Sample Child', SignerOfSignAgainDue::SIGN_LINK => 'https://members.example.org/portal/profile/children/sampleChild/agreements/3vQ8mW2pK7rT1xY5zB9nC4/versions/2'],
                typedParameters: [...NoticeValues::TYPED, GuardiansOfSignAgainDue::CHILD => 'the person you are on record for'],
            ),
            new NotificationEntry(
                key: self::SIGN_AGAIN_DUE_MINOR,
                hook: HookName::AgreementSignAgainDue,
                receivers: PersonUnder18OfSignAgainDue::class,
                audience: Audience::Person,
                channels: [Channel::Email, Channel::ChatDirectMessage],
                canBeTurnedOff: false,
                everywhere: false,
                timing: Timing::AtOnce,
                defaults: [Wording::long('Please sign the new version of {agreement} by {signAgainBy}', $under18), Wording::short($under18)],
                samples: [...self::SAMPLES, PersonUnder18OfSignAgainDue::NO_GUARDIAN => PersonUnder18OfSignAgainDue::NO_GUARDIAN_WORDS],
                typedParameters: NoticeValues::TYPED,
            ),
        ];
    }
}
