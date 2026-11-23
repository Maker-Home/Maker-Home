<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\CredentialAccepts;
use App\ApiClient\Requirement;
use App\ApiClient\RequirementType;

/**
 * What a certification requires before it is granted, in the words the admin screens show (docs/design.md
 * CERT-15): a requirement's type, which credential meets one, and a requirement as one short line of the
 * certification's page; and what an area's requirements ask, and where (ACC-30). A value a newer server
 * sends that this frontend's client does not know reads as its own words ({@see Words}).
 */
final class RequirementWords
{
    /** What an area's requirements ask, and where, said under them on its page and its form (docs/design.md ACC-30). */
    public const string AREA_RULE = 'Every door and tool here, and in every area inside, asks each agreement of everyone. The ID check is asked before a certification marked as required here, or in an area inside, is granted, and never at a door or a tool.';

    /**
     * A requirement's type in words: `Agreement signed`, `ID check`, `Card or badge`.
     *
     * @param  RequirementType|string  $type  The type, as the API gives it.
     */
    public static function type(RequirementType|string $type): string
    {
        $type = is_string($type) ? (RequirementType::tryFrom($type) ?? $type) : $type;

        return match ($type) {
            RequirementType::Agreement => 'Agreement signed',
            RequirementType::IdentityCheck => 'ID check',
            RequirementType::Credential => 'Card or badge',
            default => Words::of($type),
        };
    }

    /**
     * Which credential meets a requirement, in words: `Access card`, `QR badge`, `Either`.
     *
     * @param  CredentialAccepts|string  $accepts  The credential, as the API gives it.
     */
    public static function accepts(CredentialAccepts|string $accepts): string
    {
        $accepts = is_string($accepts) ? (CredentialAccepts::tryFrom($accepts) ?? $accepts) : $accepts;

        return match ($accepts) {
            CredentialAccepts::AccessCard => 'Access card',
            CredentialAccepts::Badge => 'QR badge',
            CredentialAccepts::Either => 'Either',
            default => Words::of($accepts),
        };
    }

    /**
     * One requirement as the certification's page lists it: `Agreement signed: Shop rules`, `ID check`,
     * `Card or badge: Either`.
     *
     * @param  Requirement  $requirement  The requirement, as the certification's answer gives it.
     */
    public static function line(Requirement $requirement): string
    {
        $type = self::type($requirement->type);
        if ($requirement->document !== null) {
            return $type.': '.$requirement->document->title;
        }
        if ($requirement->accepts !== null) {
            return $type.': '.self::accepts($requirement->accepts);
        }

        return $type;
    }
}
