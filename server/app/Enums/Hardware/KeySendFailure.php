<?php

declare(strict_types=1);

namespace App\Enums\Hardware;

/**
 * Why a piece of hardware did not take the key the server sent it (docs/design.md HW-4), each with the
 * words a person reads, which say what to do.
 */
enum KeySendFailure: string
{
    /** It answered 403: it is past the first hour after it was switched on. */
    case PastFirstHour = 'pastFirstHour';

    /** It answered 422: it could not check the key with the server it was told to call. */
    case KeyNotChecked = 'keyNotChecked';

    /** Nothing answered at the address in time. */
    case NoAnswer = 'noAnswer';

    /** It answered with any other status. */
    case Refused = 'refused';

    /**
     * The failure a piece's answer stands for; null where it took the key.
     *
     * @param  ?int  $status  The status it answered; null for no answer.
     */
    public static function of(?int $status): ?self
    {
        return match (true) {
            $status === 204 => null,
            $status === null => self::NoAnswer,
            $status === 403 => self::PastFirstHour,
            $status === 422 => self::KeyNotChecked,
            default => self::Refused,
        };
    }

    /**
     * What a person reads: what happened and what to do.
     */
    public function words(): string
    {
        return match ($this) {
            self::PastFirstHour => 'The reader is past its first hour. Switch it off and on, then send again.',
            self::KeyNotChecked => 'The reader could not check the key with this server. Check the server\'s address for legacy hardware.',
            self::NoAnswer => 'No reader answered at that address. Check the address and that it is switched on.',
            self::Refused => 'The reader did not take the key. Switch it off and on, then send again.',
        };
    }
}
