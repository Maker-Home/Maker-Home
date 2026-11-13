<?php

declare(strict_types=1);

namespace App\Enums\Catalogue;

/**
 * The scopes of token (docs/design.md API-24): the catalogue `x-catalogues.scopes`. An operation
 * declares the scopes that include it; a public operation, and a call made with a key alone, consult none.
 */
enum TokenScope: string
{
    /** Everything the person may do. What a registered client's tokens carry (API-14, API-24). */
    case Everything = 'everything';

    /**
     * A personal token. It reads its member's own records and acts for the member, with none of the
     * member's roles (API-18).
     */
    case PersonalToken = 'personalToken';

    /**
     * Whether a token of this scope carries its person's roles.
     */
    public function carriesRoles(): bool
    {
        return match ($this) {
            self::Everything => true,
            self::PersonalToken => false,
        };
    }

    /**
     * Whether a token of this scope reaches another person's records through a relationship (payer,
     * another adult of the household, guardian): a personal token reaches its member's own alone (API-18).
     */
    public function reachesOthers(): bool
    {
        return match ($this) {
            self::Everything => true,
            self::PersonalToken => false,
        };
    }

    /**
     * Whether a token of this scope can come with a fresh proof.
     */
    public function canGiveFreshProof(): bool
    {
        return match ($this) {
            self::Everything => true,
            self::PersonalToken => false,
        };
    }
}
