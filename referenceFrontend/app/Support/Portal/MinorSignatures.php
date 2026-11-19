<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\AgreementSignature;
use App\ApiClient\AgreementSigner;
use App\ApiClient\Person;
use App\ApiClient\PersonAgreement;
use App\ApiClient\StatedAge;

/**
 * The two parts of a person under 18's agreement, a parent or guardian's and their own (docs/design.md
 * AGR-8), as a page says them, read from where the person stands in it (`stillToSign`) and from who
 * signed each signature (`signer`). An agreement is read as a minor's where a parent or guardian's part
 * is still to sign or a parent or guardian has signed it, since the answer says nothing else of the
 * person's age; an adult's is said as it always was.
 */
final readonly class MinorSignatures
{
    /**
     * Whether the agreement is a minor's: a parent or guardian's part is still to sign, or one that counts
     * was signed.
     *
     * @param  PersonAgreement  $agreement  Where the person stands in it.
     */
    public static function isMinors(PersonAgreement $agreement): bool
    {
        return self::stillToSign($agreement, AgreementSigner::Guardian) || self::guardianSignature($agreement) !== null;
    }

    /**
     * Whether one part is still to sign.
     *
     * @param  PersonAgreement  $agreement  Where the person stands in it.
     * @param  AgreementSigner  $part  The part.
     */
    public static function stillToSign(PersonAgreement $agreement, AgreementSigner $part): bool
    {
        foreach ($agreement->stillToSign as $signer) {
            if ($signer === $part || $signer === $part->value) {
                return true;
            }
        }

        return false;
    }

    /**
     * Who has signed a minor's agreement, in one sentence: "Signed by Sample Child and by a parent or
     * guardian, Jane Sample.", "Signed by a parent or guardian, Jane Sample. Sample Child has not
     * signed." or "Signed by Sample Child. A parent or guardian has not signed." The guardian's name is
     * the name they signed with, where the answer gives one. Null for an adult's agreement, and where
     * neither part is signed.
     *
     * @param  PersonAgreement  $agreement  Where the person stands in it.
     * @param  string  $name  The person's display name.
     */
    public static function sentence(PersonAgreement $agreement, string $name): ?string
    {
        if (! self::isMinors($agreement)) {
            return null;
        }
        $personSigned = ! self::stillToSign($agreement, AgreementSigner::Person);
        $guardianSigned = ! self::stillToSign($agreement, AgreementSigner::Guardian);
        $signed = self::guardianSignature($agreement);
        $guardian = 'a parent or guardian'.($signed === null ? '' : ', '.$signed->nameAsSigned);

        return match (true) {
            $personSigned && $guardianSigned => 'Signed by '.$name.' and by '.$guardian.'.',
            $guardianSigned => 'Signed by '.$guardian.'. '.$name.' has not signed.',
            $personSigned => 'Signed by '.$name.'. A parent or guardian has not signed.',
            default => null,
        };
    }

    /**
     * What is still to sign, as a parent or guardian reads it on their child's page: "Signed.", or
     * "Still to sign: Sample Child.", "Still to sign: a parent or guardian." or "Still to sign: Sample
     * Child and a parent or guardian."
     *
     * @param  PersonAgreement  $agreement  Where the child stands in it.
     * @param  string  $name  The child's display name.
     */
    public static function stillToSignLine(PersonAgreement $agreement, string $name): string
    {
        $parts = array_values(array_filter([
            self::stillToSign($agreement, AgreementSigner::Person) ? $name : null,
            self::stillToSign($agreement, AgreementSigner::Guardian) ? 'a parent or guardian' : null,
        ]));

        return $parts === [] ? 'Signed.' : 'Still to sign: '.implode(' and ', $parts).'.';
    }

    /**
     * Whether a person is under 18 as their record says it, for a form that asks a minor's two parts
     * where no agreement's answer says it (a paper form): by a parent or guardian on record, whom the
     * record names only while the person is under 18; else by the date of birth, today in the
     * organization's time zone, where one is given; else by the age saved.
     *
     * @param  Person  $person  The person, as read.
     * @param  \DateTimeImmutable  $now  The moment now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function isUnder18(Person $person, \DateTimeImmutable $now, \DateTimeZone $zone): bool
    {
        if (($person->guardians ?? []) !== []) {
            return true;
        }
        if ($person->dateOfBirth !== null) {
            $born = \DateTimeImmutable::createFromFormat('!Y-m-d', $person->dateOfBirth, $zone);

            return $born !== false && $born->modify('+18 years') > $now->setTimezone($zone);
        }
        $stated = $person->statedAge instanceof StatedAge ? $person->statedAge : StatedAge::tryFrom((string) $person->statedAge);

        return $stated === StatedAge::Under18;
    }

    /**
     * Whether a parent or guardian has a part to sign now: theirs is still to sign, or the child is
     * asked to sign a newer version by a day and the newest guardian's signature is of an earlier one, so
     * they can sign ahead of that day.
     *
     * @param  PersonAgreement  $agreement  Where the child stands in it.
     */
    public static function guardianToSign(PersonAgreement $agreement): bool
    {
        if (self::stillToSign($agreement, AgreementSigner::Guardian)) {
            return true;
        }
        $signed = self::guardianSignature($agreement);

        return $agreement->signAgainBy !== null && $signed !== null && $signed->versionNumber < $agreement->currentVersionNumber;
    }

    /**
     * The newest signature a parent or guardian gave that is not voided; null where there is none.
     *
     * @param  PersonAgreement  $agreement  Where the person stands in it.
     */
    private static function guardianSignature(PersonAgreement $agreement): ?AgreementSignature
    {
        foreach ($agreement->signatures as $signature) {
            if (! $signature->voided && ($signature->signer === AgreementSigner::Guardian || $signature->signer === AgreementSigner::Guardian->value)) {
                return $signature;
            }
        }

        return null;
    }
}
