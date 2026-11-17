<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Services\Notifications\NoticeValues;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;

/**
 * The certifications part's notices (docs/design.md CERT-4, CERT-9, NTF-1, NTF-3): the holder is told when
 * a certification is granted to them, renewed or not, and when one is revoked, by email or a chat direct
 * message. Each is about their own certifications, so neither may be switched off. The certification's
 * name is an admin's, and the person's name is typed, so an address nobody confirmed is greeted with a
 * neutral word.
 */
final class CertificationNotices
{
    /** The holder is told a certification was granted to them. */
    public const string GRANTED = 'certifications.granted';

    /** The holder is told a certification of theirs was revoked. */
    public const string REVOKED = 'certifications.revoked';

    /** The made-up values a preview and a test send are filled with. */
    public const array SAMPLES = [...NoticeValues::SAMPLES, HolderOfCertificationHook::CERTIFICATION => 'Sample certification', HolderOfCertificationHook::VALID_UNTIL => 'It is valid until the day it runs out.'];

    /**
     * Every notice of the part.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::entry(self::GRANTED, HookName::CertificationGranted, 'You are certified on {certification}',
                'Hello {name}. You hold the certification {certification} at {organization} from {when}. {validUntil}'),
            self::entry(self::REVOKED, HookName::CertificationRevoked, 'Your certification {certification} was revoked',
                'Hello {name}. Your certification {certification} at {organization} was revoked at {when}, and it no longer lets you use what it gave you. If this is wrong, tell an admin.'),
        ];
    }

    /**
     * One notice to the holder a hook names.
     *
     * @param  string  $key  Its key.
     * @param  HookName  $hook  The hook that causes it.
     * @param  string  $subject  Its subject by email.
     * @param  string  $body  Its body on both channels.
     */
    private static function entry(string $key, HookName $hook, string $subject, string $body): NotificationEntry
    {
        return new NotificationEntry(
            key: $key,
            hook: $hook,
            receivers: HolderOfCertificationHook::class,
            audience: Audience::Person,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long($subject, $body), Wording::short($body)],
            samples: self::SAMPLES,
            typedParameters: NoticeValues::TYPED,
        );
    }
}
