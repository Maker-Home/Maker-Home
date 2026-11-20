<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Agreements;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * A signature the server refuses because the document it names no longer asks to be signed, or was
 * deleted while the person had the page open (docs/design.md AGR-1, CNT-7, signAgreement): `unknownReference`
 * naming `documentId`. That is no fault of the form the person can mend: the press sends them on, to where
 * the page would have come back to, with the server's words drawn as a refusal that asks nothing of them,
 * and never to an error page or back to a form that would be refused again. The portal's page, the
 * child's page, the join's step signed in and the phone's page each use it.
 */
final readonly class NoLongerAsked
{
    /** The field the refusal names. */
    private const string FIELD = 'documentId';

    /**
     * @param  RefusalsForPeople  $refusals  Makes the refusal fit to show.
     */
    public function __construct(private RefusalsForPeople $refusals) {}

    /**
     * The refusal to draw where it says the document no longer asks to be signed, in the server's words and
     * naming no field, since no field is at fault; null for any other refusal.
     *
     * @param  Refusal  $refusal  The refusal of the signature.
     * @param  string  $operation  The operation that refused.
     */
    public function refusal(Refusal $refusal, string $operation): ?ShownRefusal
    {
        $shown = $this->refusals->forPerson($refusal, $operation);

        return $shown->knownCode() === RefusalCode::UnknownReference && $shown->concerns(self::FIELD) ? new ShownRefusal($shown->code, $shown->message) : null;
    }
}
