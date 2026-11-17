<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How the last grant of a holding was made, with the API's values: for completing a class, by hand by an
 * admin, or by the import of member records. A certification's card (<x-certification>) says it in
 * words of its own.
 */
enum CertificationGrantMethod: string
{
    /** Completing a class of the course that grants it. */
    case ClassCompleted = 'class';

    /** An admin granted it by hand, with a note. */
    case Hand = 'hand';

    /** The import of member records brought it. */
    case Import = 'import';

    /**
     * The words the card shows before the day of the grant.
     */
    public function words(): string
    {
        return match ($this) {
            self::ClassCompleted => 'Granted for a class',
            self::Hand => 'Granted by hand',
            self::Import => 'Imported',
        };
    }
}
