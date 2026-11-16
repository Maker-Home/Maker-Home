<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\SettingsReader;
use App\Enums\RateLimits\SecurityEventKind;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\RateLimits\IpAddress;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The rule by network (docs/design.md SEC-60, D258), straight after the caller's address: a hardware's
 * key works only on a connection straight from the building's own network. It is the one place the rule
 * is made, and it takes away and never gives (D104).
 *
 * It acts only on a call that came with a key made for hardware. Such a call passes where it did not
 * come on the connector's listener, nothing vouched for a stated address, and the connection's own
 * address is inside a range of the setting `buildingNetworkRanges`. Every other such call is refused as
 * `addressNotAllowed`, and counted as a security event against the key and the caller's address, so the
 * alert says why the hardware does not work. An empty list refuses every hardware's key. The key is
 * kept, and its call was stamped already, so the hardware still reads as online. Any other key, a
 * person's token and a call with no credential are not held, and nor is handing in a set-up code, which
 * takes no key.
 */
final readonly class CheckKeyNetwork
{
    /**
     * @param  IntegrationKeyService  $keys  Whether the key in use was made for hardware.
     * @param  SettingsReader  $settings  The building's network.
     * @param  SecurityEvents  $events  Counts a refusal.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private SettingsReader $settings,
        private SecurityEvents $events,
    ) {}

    /**
     * Pass a call, or refuse a hardware's key from outside the building's network.
     *
     * @param  Request  $request  The request, its caller and its address resolved.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $keyId = Caller::of($request)->integrationKeyId;
        $key = $keyId === null ? null : $this->keys->find($keyId->value);
        if ($key === null || $key->hardware_id === null) {
            return $next($request);
        }
        $facts = AddressFacts::of($request);
        if (! $facts->throughConnector && $facts->statedAddress === null && $this->inside($facts->connectionAddress)) {
            return $next($request);
        }
        $this->events->countRefusal(SecurityEventKind::KeyOutsideBuilding, $key->public_id.' '.$facts->callerAddress());

        return new RefusalResponse(StandardRefusals::addressNotAllowed());
    }

    /**
     * Whether an address is inside a range of the building's network.
     *
     * @param  string  $text  The connection's address, canonical, or the word for one that is not a network address.
     */
    private function inside(string $text): bool
    {
        $address = IpAddress::parse($text);
        if ($address === null) {
            return false;
        }
        foreach (IntegrationKeySettings::buildingNetwork($this->settings->structured(IntegrationKeySettings::BUILDING_NETWORK_RANGES)) as $range) {
            if ($range->contains($address)) {
                return true;
            }
        }

        return false;
    }
}
