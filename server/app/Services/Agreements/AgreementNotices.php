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
 * The agreements part's notices (docs/design.md AGR-3, NTF-1, NTF-3): a person who signed an earlier
 * version of an agreement is told, when a new version asks everyone to sign again by a day and again 7
 * days before it, by email or a chat direct message, with a link to sign the current version. It is
 * about their own waiver, so it cannot be turned off. The agreement's name is an admin's, and the
 * person's name is typed, so an address nobody confirmed is greeted with a neutral word.
 */
final class AgreementNotices
{
    /** A person is asked to sign the new version of an agreement by a day. */
    public const string SIGN_AGAIN_DUE = 'agreements.signAgainDue';

    /** The made-up values a preview and a test send are filled with. */
    public const array SAMPLES = [
        ...NoticeValues::SAMPLES,
        SignerOfSignAgainDue::AGREEMENT => 'Sample agreement',
        SignerOfSignAgainDue::SIGN_AGAIN_BY => 'the day to sign it by',
        SignerOfSignAgainDue::SIGN_LINK => 'https://members.example.org/portal/agreements/sampleAgreement/versions/2',
    ];

    /**
     * Every notice of the part.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        $body = 'Hello {name}. There is a new version of {agreement} at {organization}, and everyone who signed an earlier one is asked to sign it by {signAgainBy}. Your signature counts until then. Sign it here: {signLink}';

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
        ];
    }
}
