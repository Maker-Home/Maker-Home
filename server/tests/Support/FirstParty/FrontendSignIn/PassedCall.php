<?php

declare(strict_types=1);

namespace Tests\Support\FirstParty\FrontendSignIn;

/**
 * What a sample first-party operation saw of its call, for a test to read back.
 */
final readonly class PassedCall
{
    /**
     * @param  string  $actorType  Who the audit path names as acting.
     * @param  string  $actorCredential  The credential the audit path names.
     * @param  ?string  $actorCause  What caused it, for the system.
     * @param  ?string  $actorKeyId  The key acting, for a key.
     * @param  ?string  $vouchingKeyId  The key that vouched for the stated address.
     * @param  ?string  $statedAddress  The address stated.
     * @param  int  $openTransactions  How many transactions were open while it ran.
     * @param  ?string  $pressedAs  The fingerprint of a handle that was replaced.
     * @param  ?string  $device  What the browser said it is.
     * @param  string  $origin  The frontend's address, as text.
     * @param  bool  $cookieSeen  Whether a cookie reached the operation.
     */
    public function __construct(
        public string $actorType,
        public string $actorCredential,
        public ?string $actorCause,
        public ?string $actorKeyId,
        public ?string $vouchingKeyId,
        public ?string $statedAddress,
        public int $openTransactions,
        public ?string $pressedAs,
        public ?string $device,
        public string $origin,
        public bool $cookieSeen,
    ) {}
}
