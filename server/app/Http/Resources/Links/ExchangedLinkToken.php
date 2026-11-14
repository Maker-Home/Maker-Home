<?php

declare(strict_types=1);

namespace App\Http\Resources\Links;

use App\Enums\SignIn\SinglePurposeLinkKind;
use App\Support\PublicId;
use App\Support\SignIn\ExchangedLink;

/**
 * The token a single-purpose link was exchanged for (docs/design.md API-19, SEC-32): shown this once and
 * never again, good only for the operations of its kind's scope and only for the record it is for and
 * what is under it.
 */
final readonly class ExchangedLinkToken
{
    /**
     * @param  string  $token  The signed token, sent as a bearer token. Kept by the client, apart from any
     *                         person's own sign-in.
     * @param  \DateTimeInterface  $expiresAt  When it stops working, at the latest; it stops sooner when it
     *                                         sits idle.
     * @param  SinglePurposeLinkKind  $kind  What the link does, which gives the token its scope.
     * @param  PublicId  $recordId  The record the link is for, of the kind's subject.
     */
    public function __construct(
        #[\SensitiveParameter] public string $token,
        public \DateTimeInterface $expiresAt,
        public SinglePurposeLinkKind $kind,
        public PublicId $recordId,
    ) {}

    /**
     * The answer for a link just exchanged.
     *
     * @param  ExchangedLink  $exchanged  The exchange.
     *
     * @throws \LogicException When the record's id is not a public id, which only a broken row can be.
     */
    public static function of(ExchangedLink $exchanged): self
    {
        $recordId = PublicId::fromText($exchanged->recordId);
        if (! $recordId instanceof PublicId) {
            throw new \LogicException('A link names its record by its public id.');
        }

        return new self($exchanged->token, $exchanged->expiresAt, $exchanged->kind, $recordId);
    }
}
