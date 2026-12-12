<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\CallerAddress;
use Illuminate\Http\Request;

/**
 * The caller-address function until the rate limits part binds its own: the address is always the
 * connection's, no header and no stated address is believed, and nothing is blocked.
 */
final readonly class ConnectionOnlyCallerAddress implements CallerAddress
{
    /**
     * The connection's own address.
     *
     * @param  Request  $request  The request.
     */
    #[\Override]
    public function getConnectionAddress(Request $request): AddressDetails
    {
        $address = $request->server->get('REMOTE_ADDR');

        return new AddressDetails(is_string($address) && $address !== '' ? $address : 'unknown');
    }

    /**
     * The connection's facts, unchanged.
     *
     * @param  Request  $request  The request.
     * @param  AddressDetails  $connection  The connection's facts.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function getCallerAddress(Request $request, AddressDetails $connection, Caller $caller): AddressDetails
    {
        return $connection;
    }
}
