<?php

declare(strict_types=1);

namespace App\Support\Api;

use Illuminate\Http\Request;

/**
 * One caller's use of one `Idempotency-Key` on one operation (docs/design.md API-4), with the
 * fingerprint of the request it came with: a repeat must be the same request to be answered with the
 * first answer. Kept on the request while the operation runs, so its transaction keeps the answer.
 */
final readonly class IdempotencyClaim
{
    /** The request attribute it is kept under. */
    private const string ATTRIBUTE = 'mh.idempotencyClaim';

    /**
     * @param  string  $caller  Who is calling, as {@see Caller::logName()} names them.
     * @param  string  $operationId  The operation.
     * @param  string  $key  The key, as sent.
     * @param  string  $requestFingerprint  SHA-256 of the method, path, query and body.
     */
    public function __construct(
        public string $caller,
        public string $operationId,
        public string $key,
        public string $requestFingerprint,
    ) {}

    /**
     * The claim kept on a request, if one is.
     *
     * @param  Request  $request  The request.
     */
    public static function on(Request $request): ?self
    {
        $claim = $request->attributes->get(self::ATTRIBUTE);

        return $claim instanceof self ? $claim : null;
    }

    /**
     * Keep this claim on a request.
     *
     * @param  Request  $request  The request.
     */
    public function keepOn(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, $this);
    }

    /**
     * The name of the lock that makes two uses of the key wait for each other.
     */
    public function lockName(): string
    {
        return 'idempotencyKey.'.hash('sha256', $this->caller."\n".$this->operationId."\n".$this->key);
    }
}
