<?php

declare(strict_types=1);

namespace App\Enums\People;

use App\Enums\Catalogue\VisibilityClass;

/**
 * The orders a list of people can be asked for in (docs/design.md API-5): by name or by when the record
 * was made, a leading minus from last to first. Each is a field of a person, and a list is sorted only on
 * a field the caller may see.
 */
enum PersonSort: string
{
    /** By name, first to last. */
    case Name = 'name';

    /** By name, last to first. */
    case NameDescending = '-name';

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
            self::Name, self::NameDescending => 'name',
            self::CreatedAt, self::CreatedAtDescending => 'created_at',
        };
    }

    /**
     * Whether it runs from last to first.
     */
    public function isDescending(): bool
    {
        return $this === self::NameDescending || $this === self::CreatedAtDescending;
    }

    /**
     * The visibility class of the field it sorts on.
     */
    public function visibility(): VisibilityClass
    {
        return match ($this) {
            self::Name, self::NameDescending => VisibilityClass::Name,
            self::CreatedAt, self::CreatedAtDescending => VisibilityClass::Admin,
        };
    }
}
