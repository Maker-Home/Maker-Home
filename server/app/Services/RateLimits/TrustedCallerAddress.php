<?php

declare(strict_types=1);

namespace App\Services\RateLimits;

use App\Contracts\Authorizer;
use App\Contracts\CallerAddress;
use App\Contracts\SettingsReader;
use App\Enums\AddressVoucher;
use App\Enums\Catalogue\Permission;
use App\Enums\CredentialType;
use App\Enums\RateLimits\SecurityEventType;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Api\VerifiedIntegrationKey;
use App\Support\PublicId;
use App\Support\RateLimits\IpAddress;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * The one function that decides the address a request is counted and logged under (docs/design.md
 * SEC-54, SEC-7, AUD-1).
 *
 * The connection speaks for itself: its address is the connection's own. The front's header (its name a
 * setting) is believed only on the connector's own listener, which the web server names in
 * `MH_LISTENER` and no caller can set; anywhere else it is ignored. Once the caller is known, an address
 * stated in `MH-Caller-Address` is believed only from an integration key that holds
 * `system.callerAddress.state`, which is a frontend's key (API-17), and is ignored from anyone else. Where
 * a frontend carries another key for a browser (HW-13), the caller is the carried key and the
 * frontend's key is kept beside it only to vouch: that key is asked, never the caller's. A key that may
 * state an address is kept as the frontend the request came through whether or not it stated one. A
 * believed address that is not an address is refused as invalidArgument: what vouched for it is broken. Every
 * address is in its canonical text. A request whose caller's address, or whose connection's, is in a
 * block that holds is refused as `addressBlocked`, and the refusal is counted. The test cases are
 * `api/callerAddressCases.json`, which the reference frontend's own function passes too.
 */
final readonly class TrustedCallerAddress implements CallerAddress
{
    /** What the web server sets `MH_LISTENER` to on the connector's own listener. */
    public const string CONNECTOR_LISTENER = 'connector';

    /** The header a frontend's key states the caller's address in. */
    public const string STATED_ADDRESS_HEADER = 'MH-Caller-Address';

    /** What stands for a connection that gave no address. */
    private const string UNKNOWN_CONNECTION = 'unknown';

    /**
     * @param  SettingsReader  $settings  The front's header name.
     * @param  Authorizer  $permissions  Whether a key may state an address.
     * @param  BlockedAddresses  $blocks  The blocks that hold.
     * @param  SecurityEvents  $events  Counts a blocked request.
     */
    public function __construct(
        private SettingsReader $settings,
        private Authorizer $permissions,
        private BlockedAddresses $blocks,
        private SecurityEvents $events,
    ) {}

    /**
     * The connection's details: its own address, and on the connector's listener that it came there and the
     * front's address.
     *
     * @param  Request  $request  The request, as it arrived.
     * @return AddressDetails|Refusal A refusal with code `invalidArgument` when the front's header is not an
     *                                address, or `addressBlocked` when the address is blocked.
     */
    #[\Override]
    public function getConnectionAddress(Request $request): AddressDetails|Refusal
    {
        $connection = $this->connectionAddress($request);
        if ($request->server->get('MH_LISTENER') !== self::CONNECTOR_LISTENER) {
            return $this->unlessBlocked(new AddressDetails($connection));
        }
        $header = $this->settings->text(RateLimitSettings::FRONT_ADDRESS_HEADER);
        $sent = $header === '' ? null : $request->headers->get($header);
        if ($sent === null || $sent === '') {
            return $this->unlessBlocked(new AddressDetails($connection, throughConnector: true));
        }
        $stated = IpAddress::parse($sent);
        if ($stated === null) {
            return StandardRefusals::invalidArgument([$header => 'This is not a network address.'], "The front's address header does not hold a network address.");
        }

        return $this->unlessBlocked(new AddressDetails($connection, $stated->text(), AddressVoucher::Front, throughConnector: true));
    }

    /**
     * The facts once the caller is known: a stated address is believed from a key that may state one,
     * the caller's or, for a key carried for a browser, the frontend's that carries it.
     *
     * @param  Request  $request  The request, as it arrived.
     * @param  AddressDetails  $connection  What {@see getConnectionAddress()} gave.
     * @param  Caller  $caller  Who is calling.
     * @return AddressDetails|Refusal A refusal with code `invalidArgument` when a key that may state an address
     *                                states something else, or `addressBlocked` when the address is blocked.
     */
    #[\Override]
    public function getCallerAddress(Request $request, AddressDetails $connection, Caller $caller): AddressDetails|Refusal
    {
        $sent = $request->headers->get(self::STATED_ADDRESS_HEADER);
        $vouching = VerifiedIntegrationKey::vouchingForCallerKey($request)->id ?? $caller->integrationKeyId;
        if ($vouching === null || ! $this->keyMayState($vouching)) {
            return $connection;
        }
        if ($sent === null) {
            return $connection->throughFrontend($vouching);
        }
        $stated = IpAddress::parse($sent);
        if ($stated === null) {
            return StandardRefusals::invalidArgument([self::STATED_ADDRESS_HEADER => 'This is not a network address.'], 'The stated address is not a network address.');
        }

        return $this->unlessBlocked(new AddressDetails($connection->connectionAddress, $stated->text(), AddressVoucher::FrontendKey, $vouching, $connection->throughConnector, $vouching));
    }

    /**
     * Whether a key holds the permission to state an address. The key is asked alone: the permission is
     * the key's, never the person's it calls for, nor the carried key's.
     *
     * @param  PublicId  $keyId  The key that would vouch: the caller's, or the frontend's that carries another key.
     */
    private function keyMayState(PublicId $keyId): bool
    {
        $key = new Caller(CredentialType::IntegrationKey, integrationKeyId: $keyId);

        return $this->permissions->checkOperation($key, Permission::SystemCallerAddressState) === true;
    }

    /**
     * The facts, or the refusal of a blocked address, counted against the address the block holds: the
     * caller's, or the connection's when only that one is blocked.
     *
     * @param  AddressDetails  $facts  The facts.
     */
    private function unlessBlocked(AddressDetails $facts): AddressDetails|Refusal
    {
        $addresses = [];
        foreach (array_unique([$facts->callerAddress(), $facts->connectionAddress]) as $text) {
            $address = IpAddress::parse($text);
            if ($address !== null) {
                $addresses[] = $address;
            }
        }
        $blocked = $this->blocks->blocked($addresses);
        if ($blocked === null) {
            return $facts;
        }
        $this->events->countRefusal(SecurityEventType::AddressBlocked, $blocked->countedAs());

        return StandardRefusals::addressBlocked();
    }

    /**
     * The connection's own address, canonical where it is a network address: on a unix socket it is the
     * socket's word, such as `unix:`.
     *
     * @param  Request  $request  The request.
     */
    private function connectionAddress(Request $request): string
    {
        $address = $request->server->get('REMOTE_ADDR');
        if (! is_string($address) || $address === '') {
            return self::UNKNOWN_CONNECTION;
        }

        return IpAddress::parse($address)?->text() ?? $address;
    }
}
