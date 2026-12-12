<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\SettingsReader;
use App\Enums\CredentialType;
use App\Enums\RateLimits\SecurityEventType;
use App\Services\Hardware\LegacyHardware;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\PlainHttp;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Api\VerifiedIntegrationKey;
use App\Support\Hardware\HardwareSettings;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\PublicId;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The second rule for plain HTTP from legacy hardware (docs/design.md SEC-68, SEC-60, SEC-28), for an
 * operation held to it ({@see PlainHttp::holds()}), straight after the rule by network and before the rate
 * limit, the permission and the input. This is not secure, it is known not to be, and it is kept only until
 * the legacy hardware is removed.
 *
 * The call is taken only where all of this holds: the setting `legacyHardwarePlainHttpEnabled` is on; the
 * caller is a key alone, with no token and carried by no frontend; the key is tied to hardware whose type
 * states plain HTTP; and the connection's own address is inside the building's network, whatever networks
 * the key was given, and that list is not empty. The setting and the calling key are asked together at
 * each call, so no call rests on the stored setting alone. Any other is refused, `httpsRequired`: a call
 * with no credential and a person's token among them.
 *
 * Where a verified key is on the call, alone or beside a token, the refusal is counted against that key and
 * the connection's address as `plainHttpRefused`, which alerts at the first, since the key crossed the
 * network in the clear; where a frontend's key carries another, against each. The key is kept. A call with
 * no credential, and a person's token alone, count nothing: there is no key to count by.
 */
final readonly class CheckPlainHttpCaller
{
    /**
     * @param  SettingsReader  $settings  The setting, and the building's network.
     * @param  LegacyHardware  $legacy  Whether the key's hardware states plain HTTP.
     * @param  SecurityEvents  $events  Counts a key refused.
     */
    public function __construct(
        private SettingsReader $settings,
        private LegacyHardware $legacy,
        private SecurityEvents $events,
    ) {}

    /**
     * Pass a call not held to the rule, or one from legacy hardware's key as the rule asks; refuse any other.
     *
     * @param  Request  $request  The request, its caller and its address resolved.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! PlainHttp::holds($request)) {
            return $next($request);
        }
        $caller = Caller::of($request);
        $vouching = VerifiedIntegrationKey::vouchingForCallerKey($request);
        $connection = AddressDetails::of($request)->connectionAddress;
        $keyId = $caller->integrationKeyId;
        if ($keyId !== null && $this->takes($caller->credential, $keyId, $vouching, $connection)) {
            return $next($request);
        }
        foreach ([$vouching?->id, $keyId] as $counted) {
            if ($counted instanceof PublicId) {
                $this->events->countRefusal(SecurityEventType::PlainHttpRefused, $counted->value.' '.$connection);
            }
        }

        return new RefusalResponse(StandardRefusals::httpsRequired());
    }

    /**
     * Whether a call with a key is taken over plain HTTP.
     *
     * @param  CredentialType  $credential  What came: a key alone, or a token beside it.
     * @param  PublicId  $keyId  The key.
     * @param  ?VerifiedIntegrationKey  $vouching  A frontend's key that carries it, if one does.
     * @param  string  $connection  The connection's own address.
     */
    private function takes(CredentialType $credential, PublicId $keyId, ?VerifiedIntegrationKey $vouching, string $connection): bool
    {
        return $this->settings->boolean(HardwareSettings::PLAIN_HTTP_ENABLED)
            && $credential === CredentialType::IntegrationKey
            && $vouching === null
            && IntegrationKeySettings::insideBuilding($this->settings->structured(IntegrationKeySettings::BUILDING_NETWORK_RANGES), $connection)
            && $this->legacy->keyStatesPlainHttp($keyId);
    }
}
