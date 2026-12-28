<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * What is writing a membership's paid spans.
 *
 * The memberships part checks the writer against who bills the membership before any such write (MIG-14,
 * MIG-25), and refuses every other.
 */
enum MembershipWriter: string
{
    /** The import, run as an import (its actor's origin is the import). */
    case Import = 'import';

    /** An admin's assignment without charge. */
    case Assignment = 'assignment';

    /** A payment taken here. */
    case Payment = 'payment';

    /** The start of a first term whose days waited for a program, when its holder completed it (MEM-24). */
    case ProgramCompleted = 'programCompleted';

    /** The start of a first term whose days waited for a program, when the limit on its start ran out (MEM-24). */
    case LimitReached = 'limitReached';

    /**
     * The source a paid span written by this writer records.
     */
    public function periodSource(): PeriodSource
    {
        return match ($this) {
            self::Import => PeriodSource::Import,
            self::Assignment => PeriodSource::Assignment,
            self::Payment => PeriodSource::Payment,
            self::ProgramCompleted => PeriodSource::ProgramCompleted,
            self::LimitReached => PeriodSource::LimitReached,
        };
    }
}
