<?php

declare(strict_types=1);

namespace App\Services\Api;

use App\Enums\AddressVoucher;
use App\Support\Api\AddressDetails;
use App\Support\Api\IpAddress;
use App\Support\Api\MalformedAddress;
use Illuminate\Http\Request;

/**
 * The frontend's one function for the address of the person a request comes from, which it states to
 * the API on every call (docs/design.md SEC-54, API-17). No other code of the frontend reads an
 * address from a request.
 *
 * The connection speaks for itself. The front's header, whose name is a setting, is believed only on
 * the connector's own listener, which the web server names in `MH_LISTENER` and no caller can set; on
 * any other listener, or with no header named, it is ignored. A believed header that is not one
 * address is refused, because what vouched for it is broken. Every address is in its canonical text.
 * It passes the cases of `api/callerAddressCases.json` whose caller is nobody, which are the ones a
 * frontend meets: it has no key of its own to judge.
 */
final readonly class CallerAddress
{
    /** What the web server sets `MH_LISTENER` to on the connector's own listener. */
    public const string CONNECTOR_LISTENER = 'connector';

    /** What stands for a connection that gave no address. */
    private const string UNKNOWN_CONNECTION = 'unknown';

    /**
     * @param  string  $frontAddressHeader  The header the front puts the person's address in; empty when
     *                                      no header is believed.
     */
    public function __construct(private string $frontAddressHeader) {}

    /**
     * Where a request came from.
     *
     * @param  Request  $request  The request, as it arrived.
     * @return AddressDetails|MalformedAddress Malformed when the front's header is believed and does not
     *                                         hold one address.
     */
    public function of(Request $request): AddressDetails|MalformedAddress
    {
        $connection = $this->connectionAddress($request);
        if ($request->server->get('MH_LISTENER') !== self::CONNECTOR_LISTENER || $this->frontAddressHeader === '') {
            return new AddressDetails($connection);
        }
        $sent = $request->headers->get($this->frontAddressHeader);
        if ($sent === null || $sent === '') {
            return new AddressDetails($connection);
        }
        $stated = IpAddress::parse($sent);
        if ($stated === null) {
            return new MalformedAddress($this->frontAddressHeader);
        }

        return new AddressDetails($connection, $stated->text(), AddressVoucher::Front);
    }

    /**
     * The connection's own address, canonical where it is a network address: on a unix socket it is
     * the socket's word, such as `unix:`.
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
