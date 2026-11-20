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
 * key verifier, and no person's token, so every bearer token is refused as unknown, and so is a hardware's
 * key a frontend sends for hardware that is a browser, which only the sign-in part's identifier reads.
 */
final readonly class KeyOnlyCallerIdentifier implements CallerIdentifier
{
    /** The header an integration key travels in (API-22). */
    public const string KEY_HEADER = 'MH-Integration-Key';

    /** The header a frontend sends a hardware's key in, beside its own key, for hardware that is a browser (HW-13). */
    public const string HARDWARE_KEY_HEADER = 'MH-Hardware-Key';

    /**
     * @param  IntegrationKeyVerifier  $keys  Checks a presented key.
     */
    public function __construct(private IntegrationKeyVerifier $keys) {}

    /**
     * A key alone, or nobody; any token, and any hardware's key sent for a browser, is refused. A plugin's outside system calling in is nobody,
     * whatever headers it sends ({@see OpaqueBodyOperation}).
     *
     * @param  Request  $request  The request.
     * @return Caller|Refusal A refusal with code `noCredential` for any token, any hardware's key sent for a
     *                        browser, and a key that is not live.
     */
    #[\Override]
    public function identify(Request $request): Caller|Refusal
    {
        if (OpaqueBodyOperation::is($request)) {
            return Caller::nobody();
        }
        if ($request->headers->has('Authorization') || $request->headers->has(self::HARDWARE_KEY_HEADER)) {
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
