<?php

declare(strict_types=1);

namespace App\Enums\Audit;

/**
 * What a line of the type `change` in a person's activity says happened to their record (docs/design.md
 * ADM-2, AUD-1, MEM-14).
 */
enum ChangeActivity: string
{
    /** The person's record was made. */
    case Created = 'created';

    /** Some fields of the person's record were changed. */
    case Changed = 'changed';

    /** A record was merged into this person's, and stands no longer. */
    case Merged = 'merged';
}
