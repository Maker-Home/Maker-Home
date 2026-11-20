<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Signing;

/**
 * What a browser keeps to read and sign one signature request at one place it is signed (docs/design.md
 * AGR-6, SEC-32): the person's own phone, which keeps a code's secret or a link's token
 * ({@see SigningCredentials}), or a check-in tablet, which keeps the code it made for the one person at
 * it (App\Support\Hardware\TabletSigning). The page and its Sign read the request through it alone.
 */
interface SigningKeeper
{
    /**
     * The credential kept for a request.
     *
     * @param  string  $signatureRequestId  The request's id.
     * @return ?SigningCredential Null where this browser keeps none for it here.
     */
    public function for(string $signatureRequestId): ?SigningCredential;

    /**
     * Forget every credential kept for a request: once it is signed, or once the server refuses it.
     *
     * @param  string  $signatureRequestId  The request's id.
     */
    public function forget(string $signatureRequestId): void;
}
