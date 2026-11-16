<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\SignIn\SignInSession;
use Carbon\CarbonImmutable;

/**
 * A single-purpose link just exchanged (docs/design.md API-19, SEC-32): the token, shown this once and
 * kept by nobody here, with when it ends, the link's type and the public id of the record it is for.
 */
final readonly class ExchangedLink
{
    /**
     * @param  string  $token  The signed token, of the type's scope alone.
     * @param  CarbonImmutable  $expiresAt  When it stops working: its session's end.
     * @param  SinglePurposeLinkType  $type  The link's type.
     * @param  string  $recordId  The public id of the record the link is for.
     * @param  SignInSession  $session  The session the token names.
     */
    public function __construct(
        #[\SensitiveParameter] public string $token,
        public CarbonImmutable $expiresAt,
        public SinglePurposeLinkType $type,
        public string $recordId,
        public SignInSession $session,
    ) {}
}
