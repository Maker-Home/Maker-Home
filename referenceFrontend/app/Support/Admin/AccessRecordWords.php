<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * What the Access record page says of a check (docs/design.md ACC-13, ACC-4, ACC-9): why it was not
 * allowed (a holder's scan off that ended a session at a tool among them), the type of credential shown,
 * and whether it was a start or only an ask (ACC-14), or a door or a tool kept unlocked by itself, for an
 * event or by an admin (EVT-39, HW-16), and until when, each from one list of words by the value the API sends, and for a value the
 * list does not know, the value read as plain words. The types of credential change (D308), so nothing
 * here is written for one type beyond its word.
 */
final readonly class AccessRecordWords
{
    /** Why a check refused, in words, by the reason's value. */
    private const array REASONS = [
        'credentialUnknown' => 'Unknown credential',
        'badgeExpired' => 'Badge code expired',
        'badgeReplayed' => 'Badge code already used',
        'enrollmentRevoked' => 'Phone enrollment revoked',
        'suspended' => 'Suspended',
        'noMembership' => 'No membership',
        'membershipPending' => 'Membership pending',
        'membershipLapsed' => 'Membership lapsed',
        'planNotValidHere' => 'Not on the plan',
        'outsideHours' => 'Outside hours',
        'keyInDemonstration' => 'Hardware in demonstration mode',
        'outOfService' => 'Out of service',
        'inUse' => 'In use',
        'sessionEnded' => 'Session ended',
        'passNotValidNow' => 'Pass not valid now',
        'passNotValidHere' => 'Pass not valid here',
        'registrationCanceled' => 'Registration canceled',
        'addressNotConfirmed' => 'Email not confirmed',
        'instructorNotPresent' => 'Instructor not present',
        'agreementMissing' => 'Not signed yet',
        'ageLimit' => 'Age limit',
        'guardianRequired' => 'Guardian needed',
        'certificationMissing' => 'Certification missing',
        'certificationExpired' => 'Certification expired',
        'ruleDenied' => 'Refused by a rule',
        'ruleFailed' => 'Rule could not answer',
    ];

    /** The type of a credential, in words, by the type's value. */
    private const array CREDENTIAL_TYPES = [
        'badge' => 'Badge',
        'classPass' => 'Class pass',
        'accessCard' => 'Access card',
    ];

    /** What the caller of a check was doing, in words, by the action's value. */
    private const array ACTIONS = [
        'start' => 'Start',
        'ask' => 'Ask',
        'unlock' => 'Unlocked',
    ];

    /** How the moment a door is unlocked until is shown, in the organization's time zone. */
    private const string TIME = 'g:i A';

    /**
     * The moment a door is kept unlocked until: "9:15 PM".
     *
     * @param  \DateTimeInterface  $until  The moment, as the API gave it.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function until(\DateTimeInterface $until, \DateTimeZone $zone): string
    {
        return \DateTimeImmutable::createFromInterface($until)->setTimezone($zone)->format(self::TIME);
    }

    /**
     * What a piece of hardware whose door is kept unlocked now says: "Unlocked until 9:15 PM".
     *
     * @param  \DateTimeInterface  $until  The moment, as the API gave it.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function unlockedUntil(\DateTimeInterface $until, \DateTimeZone $zone): string
    {
        return 'Unlocked until '.self::until($until, $zone);
    }

    /**
     * The answer of an unlock entry, before and after what kept it unlocked: "For " and " until 9:15 PM"
     * before an event's title, "By " and " until 9:15 PM" before who unlocked it by hand (HW-16); where the
     * entry names neither, which the caller may not see, the whole of it: "Until 9:15 PM".
     *
     * @param  bool  $forEvent  Whether the entry names its event.
     * @param  bool  $byHand  Whether the entry names who unlocked it, a person or a key.
     * @param  ?\DateTimeInterface  $until  The moment, as the API gave it.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return array{0: string, 1: string} What stands before the name and after it.
     */
    public static function unlockAnswer(bool $forEvent, bool $byHand, ?\DateTimeInterface $until, \DateTimeZone $zone): array
    {
        $after = $until === null ? '' : ' until '.self::until($until, $zone);

        return match (true) {
            $forEvent => ['For ', $after],
            $byHand => ['By ', $after],
            default => [ucfirst(ltrim($after)), ''],
        };
    }

    /**
     * Why a check refused, in words; empty where it gave no reason.
     *
     * @param  \BackedEnum|string|null  $reason  The reason, as a case of one of the client's enums or as the text the API sent.
     */
    public static function reason(\BackedEnum|string|null $reason): string
    {
        return self::from(self::REASONS, $reason);
    }

    /**
     * The type of credential shown, in words; empty where the API gave none.
     *
     * @param  \BackedEnum|string|null  $type  The type, as a case of the client's enum or as the text the API sent.
     */
    public static function credentialType(\BackedEnum|string|null $type): string
    {
        return self::from(self::CREDENTIAL_TYPES, $type);
    }

    /**
     * What the caller of a check was doing, in words: a start acted on the answer, an ask acted on nothing.
     *
     * @param  \BackedEnum|string|null  $action  The action, as a case of the client's enum or as the text the API sent.
     */
    public static function action(\BackedEnum|string|null $action): string
    {
        return self::from(self::ACTIONS, $action);
    }

    /**
     * A value in the words of its list, or read as plain words where the list does not know it.
     *
     * @param  array<string, string>  $words  The list, by value.
     * @param  \BackedEnum|string|null  $value  The value.
     */
    private static function from(array $words, \BackedEnum|string|null $value): string
    {
        $text = $value instanceof \BackedEnum ? (string) $value->value : ($value ?? '');

        return $text === '' ? '' : ($words[$text] ?? Words::of($text));
    }
}
