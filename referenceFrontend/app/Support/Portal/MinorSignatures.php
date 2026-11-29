<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\AgreementSignature;
use App\ApiClient\AgreementSigner;
use App\ApiClient\PersonAgreement;

/**
 * The two parts of a person under 18's agreement, a parent or guardian's and their own (docs/design.md
 * AGR-8), as a page says them, read from the server's answer alone: the parts the agreement takes for its
 * person now (`signers`), those still to sign (`stillToSign`), and, for the guardian's name, the guardian's
 * signature that counts (`counts`). An agreement is a minor's where `signers` holds the guardian's part;
 * an adult's is said as it always was. Nothing here works out an age or which signature counts.
 */
final readonly class MinorSignatures
{
    /**
     * Whether the agreement is a minor's: it takes a parent or guardian's part for its person now.
     *
     * @param  PersonAgreement  $agreement  Where the person stands in it.
     */
    public static function isMinors(PersonAgreement $agreement): bool
    {
        return self::holds($agreement->signers, AgreementSigner::Guardian);
    }

    /**
     * Whether a person's agreements take a parent or guardian's part, as their `signers` say it: the parts
     * are the person's own, the same in each agreement, so a paper form for them draws two parts where any
     * holds the guardian's. False where none is given.
     *
     * @param  list<PersonAgreement>  $agreements  Where the person stands in each agreement, as read.
     */
    public static function takesGuardian(array $agreements): bool
    {
        return array_filter($agreements, self::isMinors(...)) !== [];
    }

    /**
     * Whether one part is still to sign.
     *
     * @param  PersonAgreement  $agreement  Where the person stands in it.
     * @param  AgreementSigner  $part  The part.
     */
    public static function stillToSign(PersonAgreement $agreement, AgreementSigner $part): bool
    {
        return self::holds($agreement->stillToSign, $part);
    }

    /**
     * Who has signed a minor's agreement, in one sentence: "Signed by Sample Child and by a parent or
     * guardian, Jane Sample.", "Signed by a parent or guardian, Jane Sample. Sample Child has not
     * signed." or "Signed by Sample Child. A parent or guardian has not signed." The guardian's name is
     * the name they signed with on the signature that counts, where the caller is given it. Null for an adult's agreement, and where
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
        $guardian = 'a parent or guardian'.($signed?->nameAsSigned === null ? '' : ', '.$signed->nameAsSigned);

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
     * Whether a parent or guardian has a part to sign now: theirs is still to sign, or the agreement takes
     * their part and the person is asked to sign a newer version by a day (`signAgainBy`), so they can sign
     * ahead of that day.
     *
     * @param  PersonAgreement  $agreement  Where the child stands in it.
     */
    public static function guardianToSign(PersonAgreement $agreement): bool
    {
        return self::stillToSign($agreement, AgreementSigner::Guardian) || (self::isMinors($agreement) && $agreement->signAgainBy !== null);
    }

    /**
     * The parent or guardian's signature that counts toward the person being current now; null where none
     * counts.
     *
     * @param  PersonAgreement  $agreement  Where the person stands in it.
     */
    private static function guardianSignature(PersonAgreement $agreement): ?AgreementSignature
    {
        foreach ($agreement->signatures as $signature) {
            if ($signature->counts && ($signature->signer === AgreementSigner::Guardian || $signature->signer === AgreementSigner::Guardian->value)) {
                return $signature;
            }
        }

        return null;
    }

    /**
     * Whether a list of parts, as the answer gives it, holds one part.
     *
     * @param  list<AgreementSigner|string>  $parts  The parts.
     * @param  AgreementSigner  $part  The part.
     */
    private static function holds(array $parts, AgreementSigner $part): bool
    {
        foreach ($parts as $signer) {
            if ($signer === $part || $signer === $part->value) {
                return true;
            }
        }

        return false;
    }
}
