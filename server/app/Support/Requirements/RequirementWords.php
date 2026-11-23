<?php

declare(strict_types=1);

namespace App\Support\Requirements;

use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;

/**
 * A requirement in the words a person reads (docs/design.md CERT-15): what a person must have, said as a thing
 * they have, so a list of them reads after "until this person has:". The refusal of a grant and the report of
 * certifications say them so.
 */
final class RequirementWords
{
    /**
     * One requirement in words.
     *
     * @param  RequirementType  $type  What it asks.
     * @param  ?string  $title  The agreement's title at the version it stands at; null for any other type.
     * @param  ?CredentialAccepts  $accepts  Which credential meets it; null for any other type.
     *
     * @throws \LogicException When a credential does not say which it accepts, which a list written here never lacks.
     */
    public static function of(RequirementType $type, ?string $title, ?CredentialAccepts $accepts): string
    {
        return match ($type) {
            RequirementType::Agreement => ($title ?? 'An agreement').' signed',
            RequirementType::IdentityCheck => 'an ID check',
            RequirementType::Credential => match ($accepts) {
                CredentialAccepts::AccessCard => 'an access card',
                CredentialAccepts::Badge => 'a QR badge scanned once',
                CredentialAccepts::Either => 'an access card or a scanned QR badge',
                null => throw new \LogicException('A credential says which it accepts.'),
            },
        };
    }

    /**
     * Some requirements, as a refusal's `unmetRequirements` gives them, in words joined with commas.
     *
     * @param  list<array{type: string, document: ?array{id: string, title: string, mustBeSigned: bool}, accepts: ?string}>  $requirements  The requirements.
     */
    public static function listed(array $requirements): string
    {
        return implode(', ', array_map(
            static fn (array $requirement): string => self::of(
                RequirementType::from($requirement['type']),
                $requirement['document']['title'] ?? null,
                $requirement['accepts'] === null ? null : CredentialAccepts::from($requirement['accepts']),
            ),
            $requirements,
        ));
    }
}
