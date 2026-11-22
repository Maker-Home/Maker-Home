<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\CallerIdentifier;
use App\Contracts\IntegrationKeyVerifier;
use App\Enums\CredentialType;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * The caller identifier until the sign-in part binds its own: it knows integration keys, through the
 * key verifier, and no person's token, so every bearer token is refused as unknown, and so is a key a
 * frontend carries for a browser, which only the sign-in part's identifier reads.
 */
final readonly class KeyOnlyCallerIdentifier implements CallerIdentifier
{
    /** The header an integration key travels in (API-22). */
    public const string KEY_HEADER = 'MH-Integration-Key';

    /** The header a frontend carries another key in, beside its own key, for a browser such as a check-in tablet (HW-13). */
    public const string CALLER_KEY_HEADER = 'MH-Caller-Key';

    /**
     * @param  IntegrationKeyVerifier  $keys  Checks a presented key.
     */
    public function __construct(private IntegrationKeyVerifier $keys) {}

    /**
     * A key alone, or nobody; any token, and any key carried for a browser, is refused. A plugin's outside system calling in is nobody,
     * whatever headers it sends ({@see OpaqueBodyOperation}).
     *
     * @param  Request  $request  The request.
     * @return Caller|Refusal A refusal with code `noCredential` for any token, any key carried for a
     *                        browser, and a key that is not live.
     */
    #[\Override]
    public function identify(Request $request): Caller|Refusal
    {
        if (OpaqueBodyOperation::is($request)) {
            return Caller::nobody();
        }
        if ($request->headers->has('Authorization') || $request->headers->has(self::CALLER_KEY_HEADER)) {
            return StandardRefusals::noCredential();
        }
        if (! $request->headers->has(self::KEY_HEADER)) {
            return Caller::nobody();
        }
        $key = $this->keys->verify((string) $request->headers->get(self::KEY_HEADER), AddressFacts::of($request)->callerAddress(), $request->headers->get('User-Agent'));
        if ($key === null) {
            return StandardRefusals::noCredential();
        }

        return new Caller(CredentialType::IntegrationKey, integrationKeyId: $key->id);
    }
}
