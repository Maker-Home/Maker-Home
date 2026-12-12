<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Enums\AddressVoucher;

/**
 * Where a request to the frontend came from (docs/design.md SEC-54): the connection's own address, the
 * front's address for the person when the front's header was believed, and what vouched for it. The
 * caller's address is the stated one when there is one and the connection's otherwise. It is what the
 * frontend states to the API for the person, when it is a network address: on the connector's own
 * listener the connection is a unix socket, whose word (`unix:`) is not one.
 */
final readonly class AddressDetails
{
    /**
     * @param  string  $connectionAddress  The connection's address, canonical where it is a network address.
     * @param  ?string  $statedAddress  The front's address for the person, canonical; null when none was believed.
     * @param  AddressVoucher  $vouchedBy  What vouched for the stated address.
     */
    public function __construct(
        public string $connectionAddress,
        public ?string $statedAddress = null,
        public AddressVoucher $vouchedBy = AddressVoucher::None,
    ) {}

    /**
     * The person's address: the stated one, or the connection's.
     */
    public function callerAddress(): string
    {
        return $this->statedAddress ?? $this->connectionAddress;
    }

    /**
     * The address the frontend states to the API in `MH-Caller-Address`.
     *
     * @return ?string Null when the person's address is not a network address, so nothing is stated.
     */
    public function addressToState(): ?string
    {
        return IpAddress::parse($this->callerAddress())?->text();
    }
}
