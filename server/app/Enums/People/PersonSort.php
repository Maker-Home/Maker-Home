<?php

declare(strict_types=1);

namespace App\Enums\People;

use App\Enums\Catalogue\VisibilityClass;

/**
 * The orders a list of people can be asked for in (docs/design.md API-5, MEM-13): by display name, by
 * legal name or by when the record was made, a leading minus from last to first. Each is a field of a
 * person, and a list is sorted only on a field the caller may see.
 */
enum PersonSort: string
{
    /** By display name, first to last. */
    case DisplayName = 'displayName';

    /** By display name, last to first. */
    case DisplayNameDescending = '-displayName';

    /** By legal name, first to last. */
    case LegalName = 'legalName';

    /** By legal name, last to first. */
    case LegalNameDescending = '-legalName';

    /** By when the record was made, first to last. */
    case CreatedAt = 'createdAt';

    /** By when the record was made, last to first. */
    case CreatedAtDescending = '-createdAt';

    /**
     * The column the list is ordered by.
     */
    public function column(): string
    {
        return match ($this) {
            self::DisplayName, self::DisplayNameDescending => 'display_name',
            self::LegalName, self::LegalNameDescending => 'legal_name',
            self::CreatedAt, self::CreatedAtDescending => 'created_at',
        };
    }

    /**
     * Whether it runs from last to first.
     */
    public function isDescending(): bool
    {
        return in_array($this, [self::DisplayNameDescending, self::LegalNameDescending, self::CreatedAtDescending], true);
    }

    /**
     * The visibility class of the private field it sorts on; null for the display name, which is no private field.
     */
    public function visibility(): ?VisibilityClass
    {
        return match ($this) {
            self::DisplayName, self::DisplayNameDescending => null,
            self::LegalName, self::LegalNameDescending => VisibilityClass::Profile,
            self::CreatedAt, self::CreatedAtDescending => VisibilityClass::Admin,
        };
    }
}
