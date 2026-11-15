<?php

declare(strict_types=1);

namespace App\Http\Resources\Calendar;

/**
 * An agreement an event asks that the signed-in caller has still to sign (docs/design.md R574, AGR-5): its
 * key and the number of its current version, the one signed, so a screen offers it to be signed, then or
 * later, without reading any words. It holds no registration back, and it is named until they sign it.
 */
final readonly class CalendarToSign
{
    /**
     * @param  string  $agreementKey  The agreement's key.
     * @param  int  $agreementVersionNumber  The number of its current version, the one signed.
     */
    public function __construct(
        public string $agreementKey,
        public int $agreementVersionNumber,
    ) {}
}
