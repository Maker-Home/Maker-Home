<?php

declare(strict_types=1);

namespace App\Models\People;

/**
 * How the people part's records hand a moment to the database: with its microseconds and its offset,
 * so the session's time zone cannot shift it and the columns' precision is kept.
 */
trait WritesMoments
{
    /**
     * The format the model writes its moments in.
     */
    #[\Override]
    public function getDateFormat(): string
    {
        return 'Y-m-d H:i:s.uP';
    }
}
