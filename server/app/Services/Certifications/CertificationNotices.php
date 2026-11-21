<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use App\Contracts\Notifications\NotificationReceivers;
use App\Enums\Catalogue\HookName;
use App\Enums\Notifications\Audience;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\Timing;
use App\Services\Notifications\NoticeValues;
use App\Support\Notifications\NotificationEntry;
use App\Support\Notifications\Wording;

/**
 * The certifications part's notices (docs/design.md CERT-4, CERT-8, CERT-9, NTF-1, NTF-3): the holder is
 * told when a certification is granted to them, renewed or not, when one is revoked, when one can be
 * renewed or ends soon, and when one has expired, by email or a chat direct message; the last two name
 * the refresher course and its next class, and the grant names the documents the certification carries that they
 * read, with a link to each. Each is about their own certifications, so none may be
 * switched off. The certification's name is an admin's, and the person's name is typed, so an address
 * nobody confirmed is greeted with a neutral word. Every system admin is told when what a certification
 * carries, or how one that carries permissions lasts or is earned, changes (PRM-7); that may not be
 * switched off either.
 */
final class CertificationNotices
{
    /** The holder is told a certification was granted to them. */
    public const string GRANTED = 'certifications.granted';

    /** The holder is told a certification of theirs was revoked. */
    public const string REVOKED = 'certifications.revoked';

    /** The holder is told a certification of theirs can be renewed now, or ends soon. */
    public const string EXPIRING = 'certifications.expiring';

    /** The holder is told a certification of theirs has expired and can still be renewed. */
    public const string EXPIRED = 'certifications.expired';

    /** Every system admin is told what a certification carries, or how one that carries permissions lasts or is earned, changed. */
    public const string PERMISSIONS_CHANGED = 'certifications.permissionsChanged';

    /** The made-up values a preview and a test send are filled with. */
    public const array SAMPLES = [
        ...NoticeValues::SAMPLES,
        HolderOfCertificationHook::CERTIFICATION => 'Sample certification',
        HolderOfCertificationHook::VALID_UNTIL => 'It is valid until the day it runs out.',
        HolderOfCertificationHook::DOCUMENTS => 'Sample procedure: https://members.example.org/portal/documents/h4Tq9ZsLw2RxK7nVb5McJp',
        HolderOfCertificationMoment::EXPIRES_ON => 'the last day it is valid',
        HolderOfCertificationMoment::RENEW_BY => 'the last day it can be renewed',
        HolderOfCertificationMoment::CARRIES => 'When it runs out you also lose: events.event.manage.',
        HolderOfCertificationMoment::ROLES => 'Your role Sample role stops working when it runs out.',
        HolderOfCertificationMoment::REFRESHER => 'To renew it, take the refresher course Sample refresher. Its next class starts on the day and at the time it is scheduled: https://members.example.org/events/h4Tq9ZsLw2RxK7nVb5McJp',
    ];

    /**
     * Every notice of the part.
     *
     * @return list<NotificationEntry>
     */
    public static function entries(): array
    {
        return [
            self::entry(self::GRANTED, HookName::CertificationGranted, 'You are certified on {certification}',
                "Hello {name}. You hold the certification {certification} at {organization} from {when}. {validUntil}\n\n{documents}"),
            self::entry(self::REVOKED, HookName::CertificationRevoked, 'Your certification {certification} was revoked',
                'Hello {name}. Your certification {certification} at {organization} was revoked at {when}, and it no longer lets you use what it gave you. If this is wrong, tell an admin.'),
            self::entry(self::EXPIRING, HookName::CertificationExpiring, 'Your certification {certification} expires on {expiresOn}',
                'Hello {name}. Your certification {certification} at {organization} is valid until {expiresOn}, and you can renew it now. Renewing early loses nothing: the new period starts when this one ends. {refresher} {carries} {roles}',
                HolderOfCertificationMoment::class),
            self::entry(self::EXPIRED, HookName::CertificationExpired, 'Your certification {certification} has expired',
                'Hello {name}. Your certification {certification} at {organization} expired after {expiresOn}, and it no longer lets you use what it gave you. You can renew it until {renewBy}. After that you have to earn it again from the start. {refresher} {carries} {roles}',
                HolderOfCertificationMoment::class),
            self::permissionsChanged(),
        ];
    }

    /**
     * The notice that tells every system admin a certification that carries permissions changed.
     */
    private static function permissionsChanged(): NotificationEntry
    {
        $body = 'Hello {name}. {by} changed {certification}, which carries permissions. {holders} people hold it now.';

        return new NotificationEntry(
            key: self::PERMISSIONS_CHANGED,
            hook: HookName::CertificationPermissionsChanged,
            receivers: PermissionsChangedToSystemAdmins::class,
            audience: Audience::Role,
            channels: [Channel::Email, Channel::ChatDirectMessage],
            canBeTurnedOff: false,
            everywhere: false,
            timing: Timing::AtOnce,
            defaults: [Wording::long('A certification that carries permissions changed', $body), Wording::short($body)],
            samples: [
                ...NoticeValues::SAMPLES,
                PermissionsChangedToSystemAdmins::BY => 'Another Person',
                PermissionsChangedToSystemAdmins::CERTIFICATION => 'Sample certification',
                PermissionsChangedToSystemAdmins::HOLDERS => '12',
            ],
            typedParameters: [...NoticeValues::TYPED, PermissionsChangedToSystemAdmins::BY => 'Someone'],
        );
    }

    /**
     * One notice to the holder a hook names.
     *
     * @param  string  $key  Its key.
     * @param  HookName  $hook  The hook that causes it.
     * @param  string  $subject  Its subject by email.
     * @param  string  $body  Its body on both channels.
     * @param  class-string<NotificationReceivers>  $receivers  Who it tells, with the values it is filled with.
     */
    private static function entry(string $key, HookName $hook, string $subject, string $body, string $receivers = HolderOfCertificationHook::class): NotificationEntry
    {
        return new NotificationEntry(
            key: $key,
            hook: $hook,
            receivers: $receivers,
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
