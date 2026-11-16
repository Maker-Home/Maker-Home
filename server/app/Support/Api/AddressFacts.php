<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\CallerAddress;
use App\Enums\AddressVoucher;
use App\Support\PublicId;
use Illuminate\Http\Request;

/**
 * Where a request came from, as four facts (docs/design.md SEC-54, SEC-60, AUD-1): the address of the
 * connection itself, the address stated for the caller when something vouched for one, what vouched: the
 * front, on the connector's own listener, or a frontend's key, and whether the request came on the
 * connector's listener, through the tunnel, at all.
 *
 * Only {@see CallerAddress} makes these; everything else reads them here.
 */
final readonly class AddressFacts
{
    /** The request attribute they are kept under. */
    private const string ATTRIBUTE = 'mh.addressFacts';

    /**
     * @param  string  $connectionAddress  The address of the connection itself.
     * @param  ?string  $statedAddress  The address believed for the caller, when one was vouched for.
     * @param  AddressVoucher  $vouchedBy  What vouched for it.
     * @param  ?PublicId  $vouchingIntegrationKeyId  The frontend's key that vouched, when one did.
     * @param  bool  $throughConnector  Whether the request came on the connector's own listener, whether
     *                                  or not the front stated an address there.
     *
     * @throws \InvalidArgumentException When the facts do not fit together.
     */
    public function __construct(
        public string $connectionAddress,
        public ?string $statedAddress = null,
        public AddressVoucher $vouchedBy = AddressVoucher::None,
        public ?PublicId $vouchingIntegrationKeyId = null,
        public bool $throughConnector = false,
    ) {
        if ($connectionAddress === '') {
            throw new \InvalidArgumentException('A connection has an address.');
        }
        if (($statedAddress !== null) === ($vouchedBy === AddressVoucher::None)) {
            throw new \InvalidArgumentException('A stated address is believed only with what vouched for it, and only then.');
        }
        if (($vouchedBy === AddressVoucher::FrontendKey) !== ($vouchingIntegrationKeyId !== null)) {
            throw new \InvalidArgumentException("A frontend's key that vouched is named, and only then.");
        }
    }

    /**
     * The facts the API layer kept on a request.
     *
     * @param  Request  $request  A request that has passed the connection step.
     *
     * @throws \LogicException When that step has not run.
     */
    public static function of(Request $request): self
    {
        $facts = $request->attributes->get(self::ATTRIBUTE);
        if (! $facts instanceof self) {
            throw new \LogicException('The address is asked for before the API layer read the connection.');
        }

        return $facts;
    }

    /**
     * Keep these facts on a request, for the steps after.
     *
     * @param  Request  $request  The request.
     */
    public function keepOn(Request $request): void
    {
        $request->attributes->set(self::ATTRIBUTE, $this);
    }

    /**
     * The caller's address: the stated one where it was believed, otherwise the connection's.
     */
    public function callerAddress(): string
    {
        return $this->statedAddress ?? $this->connectionAddress;
    }
}
