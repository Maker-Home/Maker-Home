<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\NotificationGroup;
use App\Enums\Notifications\TextNotice;
use App\Enums\Notifications\Timing;

/**
 * The text that carries the code which confirms a phone number (docs/design.md SEC-14, MSG-9, NTF-7): by
 * text alone, in the short version, at once and at any hour, since its owner asked for it, to the number
 * being confirmed and no other. It cannot be switched off. Being asked for, it goes to a number on the
 * do-not-send list as well, which a right answer takes off. The code is a secret parameter, so it is put
 * in the text and kept in no record of it, no log line and no audit entry; the record keeps the
 * organization's name and the minutes the code works for.
 */
final readonly class PhoneConfirmationNotice
{
    /** The notice's key. */
    public const string KEY = TextNotice::PhoneConfirmationCode->value;

    /** Its default wording. */
    public const string DEFAULT_WORDING = '{code} is your code to confirm this number for texts from {organization}. It works for {minutes} minutes. If you did not ask for it, ignore this text.';

    /**
     * The notice.
     */
    public static function entry(): NotificationEntry
    {
        return new NotificationEntry(
            key: self::KEY,
            hook: null,
            receivers: null,
            audience: Audience::Person,
            group: NotificationGroup::Security,
            channels: [Channel::Text],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::short(self::DEFAULT_WORDING)],
            samples: ['code' => '123456', 'organization' => 'Organization name', 'minutes' => '10'],
            secretParameters: ['code'],
            askedFor: true,
            alwaysEnabled: true,
        );
    }
}
