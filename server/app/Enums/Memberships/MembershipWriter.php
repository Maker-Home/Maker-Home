<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * What is writing a membership's dates: a paid span, a pause, a resumption. The memberships part
 * checks the writer against who bills the membership before any such write (docs/design.md MIG-14,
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

    /** A pause, or its end, asked for here. */
    case Pause = 'pause';

    /**
     * An admin settling a record the import source no longer gives (MIG-3, R117): it corrects the spans
     * of a membership the source bills, as the import would, in the admin's own name, and announces
     * nothing. The biller guard allows it only where the source bills the membership.
     */
    case Settlement = 'settlement';

    /**
     * The source a paid span written by this writer records.
     *
     * @throws \LogicException For a writer that records no paid span.
     */
    public function periodSource(): PeriodSource
    {
        return match ($this) {
            self::Import, self::Settlement => PeriodSource::Import,
            self::Assignment => PeriodSource::Assignment,
            self::Payment => PeriodSource::Payment,
            self::Pause => throw new \LogicException('A pause records no paid span.'),
        };
    }
}
