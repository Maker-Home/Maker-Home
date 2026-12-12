<?php

declare(strict_types=1);

namespace App\Contracts;

use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * The caller's address, from one function (docs/design.md SEC-54, AUD-1): nothing else reads an address
 * from a request, a forwarded-address header or a stated address.
 *
 * Two steps of the API layer ask it. Before routing, {@see getConnectionAddress()} reads the listener and the
 * connection's own address, believes the front's header only on the connector's listener, and refuses a
 * blocked address. Once the caller is known, {@see getCallerAddress()} believes an address stated in
 * `MH-Caller-Address` only from a key that holds `system.callerAddress.state`. The facts it gives are
 * what the rate limits, the audit trail and the log use.
 */
interface CallerAddress
{
    /**
     * The connection's facts, before the caller is known.
     *
     * @param  Request  $request  The request, as it arrived.
     * @return AddressDetails|Refusal A refusal when the address is blocked.
     */
    public function getConnectionAddress(Request $request): AddressDetails|Refusal;

    /**
     * The facts once the caller is known, with a stated address added where one is believed.
     *
     * @param  Request  $request  The request, as it arrived.
     * @param  AddressDetails  $connection  What {@see getConnectionAddress()} gave.
     * @param  Caller  $caller  Who is calling.
     * @return AddressDetails|Refusal A refusal when the address the caller now has is blocked.
     */
    public function getCallerAddress(Request $request, AddressDetails $connection, Caller $caller): AddressDetails|Refusal;
}
