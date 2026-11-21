<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\SettingsReader;
use App\Enums\AddressVoucher;
use App\Enums\RateLimits\SecurityEventType;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Api\VerifiedIntegrationKey;
use App\Support\IntegrationKeys\IntegrationKeySettings;
use App\Support\PublicId;
use App\Support\RateLimits\IpAddress;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The rule by network (docs/design.md API-22, SEC-60), straight after the caller's address: a key whose
 * allowed networks are set works only from them. It is the one place the rule is made, it never asks what
 * type a key is, and it takes away and never gives (D104). A key with none set, a person's token and a
 * call with no credential are not held, and nor is handing in a set-up code, which takes no key.
 *
 * A call passes a key where either of its networks holds. Its own ranges: the address the key is held to
 * is inside one. The building's network: the key names it, the call did not come on the connector's
 * listener, and the connection's own address is inside a range of the setting `buildingNetworkRanges`,
 * since the building is reached straight. A key that names an empty building's network, and no range that
 * holds, is refused. The address a key is held to is the caller's as it was settled (SEC-54): through the
 * tunnel, the front's; and for a frontend's key that states an address for the person it calls for, its
 * own connection's, not the person's.
 *
 * Every key on a call is held. Where a frontend calls for hardware that is a browser (HW-13), the
 * frontend's own key is held against its connection, and the key it carries for the browser against the
 * address the frontend stated for it: the call passes that key where an address was stated and it is
 * inside one of its networks, the building's included, and is refused where none was stated.
 *
 * A call refused is answered `addressNotAllowed`, and counted as a security event against the key and the
 * address it was held to, so the alert says why the key does not work. The key is kept, and its call was
 * stamped already, so hardware refused still reads as online.
 */
final readonly class CheckKeyNetwork
{
    /**
     * @param  IntegrationKeyService  $keys  The keys on a call, with their allowed networks.
     * @param  SettingsReader  $settings  The building's network.
     * @param  SecurityEvents  $events  Counts a refusal.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private SettingsReader $settings,
        private SecurityEvents $events,
    ) {}

    /**
     * Pass a call, or refuse a key used from outside its allowed networks.
     *
     * @param  Request  $request  The request, its caller and its address resolved.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $keyId = Caller::of($request)->integrationKeyId;
        if ($keyId === null) {
            return $next($request);
        }
        $facts = AddressFacts::of($request);
        $vouching = VerifiedIntegrationKey::vouchingForHardware($request);
        $refusal = $vouching === null
            ? $this->refusal($keyId, $facts, false)
            : $this->refusal($vouching->id, $facts, false) ?? $this->refusal($keyId, $facts, true);

        return $refusal ?? $next($request);
    }

    /**
     * The refusal of one key on the call, counted; null where it passes.
     *
     * @param  PublicId  $keyId  The key.
     * @param  AddressFacts  $facts  Where the call came from.
     * @param  bool  $carried  Whether it is a key a frontend carries for a browser, held to the address
     *                         the frontend stated; otherwise it is held to its own call's address.
     */
    private function refusal(PublicId $keyId, AddressFacts $facts, bool $carried): ?RefusalResponse
    {
        $networks = $this->keys->find($keyId->value)?->allowedNetworks();
        if ($networks === null) {
            return null;
        }
        if ($carried) {
            $held = $facts->vouchedBy === AddressVoucher::FrontendKey ? $facts->statedAddress : null;
            $straight = $held;
            $counted = $facts->callerAddress();
        } else {
            $held = $facts->vouchedBy === AddressVoucher::FrontendKey ? $facts->connectionAddress : $facts->callerAddress();
            $straight = $facts->throughConnector ? null : $facts->connectionAddress;
            $counted = $held;
        }
        if ($held !== null && $networks->rangesHold($held)) {
            return null;
        }
        if ($networks->buildingNetwork && $straight !== null && $this->insideBuilding($straight)) {
            return null;
        }
        $this->events->countRefusal(SecurityEventType::KeyAddressNotAllowed, $keyId->value.' '.$counted);

        return new RefusalResponse(StandardRefusals::addressNotAllowed());
    }

    /**
     * Whether an address is inside a range of the building's network.
     *
     * @param  string  $text  The address held, canonical, or the word for a connection's that is not a network address.
     */
    private function insideBuilding(string $text): bool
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
