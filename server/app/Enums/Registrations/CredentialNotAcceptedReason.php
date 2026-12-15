<?php

declare(strict_types=1);

namespace App\Enums\Registrations;

use App\Enums\Access\AccessReason;

/**
 * Why a code scanned at a session's check-in was not taken as anyone's (docs/design.md POR-12, EVT-9,
 * ACC-5): the refusal `credentialNotAccepted` carries one. Each is a reason the scan of a credential gives
 * by itself, and none says whose the code is.
 */
enum CredentialNotAcceptedReason: string
{
    /** No code was found in what was scanned, or the code belongs to nobody: never made, replaced, or of a person no longer on record. */
    case CredentialUnknown = 'credentialUnknown';

    /** The badge's code was made too long before the scan, or too far after it (ACC-5). */
    case BadgeExpired = 'badgeExpired';

    /** The badge's code, or a later one of the same phone, was taken already (ACC-5). */
    case BadgeReplayed = 'badgeReplayed';

    /** The badge's code is signed by a phone that is no longer enrolled (ACC-28). */
    case EnrollmentRevoked = 'enrollmentRevoked';

    /**
     * The reason of a credential refused by itself, as the scan answered it.
     *
     * @param  AccessReason  $reason  A reason of a credential ({@see AccessReason::isOfCredential()}).
     *
     * @throws \InvalidArgumentException For a reason that is not one of a credential.
     */
    public static function of(AccessReason $reason): self
    {
        return match ($reason) {
            AccessReason::BadgeExpired => self::BadgeExpired,
            AccessReason::BadgeReplayed => self::BadgeReplayed,
            AccessReason::EnrollmentRevoked => self::EnrollmentRevoked,
            default => throw new \InvalidArgumentException('Only a reason of a credential refuses a scanned code.'),
        };
    }

    /**
     * What the person at the teacher card is told.
     */
    public function words(): string
    {
        return match ($this) {
            self::CredentialUnknown => 'This code is not known. Ask the person to show their badge or their pass again.',
            self::BadgeExpired => 'This badge code has run out. Ask the person to open their badge again and show the new code.',
            self::BadgeReplayed => 'This badge code was used already. Ask the person to show the new code on their badge.',
            self::EnrollmentRevoked => 'This badge is from a phone that is no longer set up. Tap their name to check them in instead.',
        };
    }
}
