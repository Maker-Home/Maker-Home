<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Signing;

use App\ApiClient\SinglePurposeLinkType;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use Psr\Clock\ClockInterface;

/**
 * What this browser keeps to read and sign one signature request (docs/design.md AGR-6, SEC-32): the
 * code's secret ({@see SigningCodes}), or the token the emailed link was exchanged for ({@see LinkTokens}).
 * A code's calls carry its secret and no token at all; a link's calls carry its token alone. Neither ever
 * carries the token of a person signed in through this browser ({@see LinkApi}). Where both are kept for
 * one request, the code's is used.
 */
final readonly class SigningCredentials implements SigningKeeper
{
    /**
     * @param  SigningCodes  $codes  The codes kept.
     * @param  LinkTokens  $tokens  The links' tokens kept.
     * @param  LinkApi  $links  The API with a link's token, or with none.
     * @param  ClockInterface  $clock  Now, against when a link's token ends.
     */
    public function __construct(
        private SigningCodes $codes,
        private LinkTokens $tokens,
        private LinkApi $links,
        private ClockInterface $clock,
    ) {}

    /**
     * The credential kept for a request.
     *
     * @param  string  $signatureRequestId  The request's id.
     * @return ?SigningCredential Null where this browser keeps none for it.
     */
    #[\Override]
    public function for(string $signatureRequestId): ?SigningCredential
    {
        $secret = $this->codes->secretFor($signatureRequestId);
        if ($secret !== null) {
            return new SigningCredential($this->links->client(null), $secret);
        }
        $token = $this->tokens->tokenFor($signatureRequestId, SinglePurposeLinkType::SignatureRequest->value, $this->clock->now()->getTimestamp());

        return $token === null ? null : new SigningCredential($this->links->client($token), null);
    }

    /**
     * Forget every credential kept for a request: once it is signed, or once the server refuses it.
     *
     * @param  string  $signatureRequestId  The request's id.
     */
    #[\Override]
    public function forget(string $signatureRequestId): void
    {
        $this->codes->forget($signatureRequestId);
        $this->tokens->forget($signatureRequestId, SinglePurposeLinkType::SignatureRequest->value);
    }
}
