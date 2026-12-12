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
 * connector's listener, through the tunnel, at all. Beside them, the first-party frontend the request came
 * through: the frontend's key, whether or not it stated an address, and the origin it stated for itself,
 * kept only once checked against that key's client (API-13).
 *
 * Only {@see CallerAddress} makes these; everything else reads them here.
 */
final readonly class AddressDetails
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
     * @param  ?PublicId  $frontendKeyId  The frontend's key the request came through: one that may state
     *                                    the caller's address, whether or not it stated one.
     * @param  ?string  $frontendOrigin  The origin the frontend stated for itself, once checked against
     *                                   the client its live marked key names.
     *
     * @throws \InvalidArgumentException When the facts do not fit together.
     */
    public function __construct(
        public string $connectionAddress,
        public ?string $statedAddress = null,
        public AddressVoucher $vouchedBy = AddressVoucher::None,
        public ?PublicId $vouchingIntegrationKeyId = null,
        public bool $throughConnector = false,
        public ?PublicId $frontendKeyId = null,
        public ?string $frontendOrigin = null,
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
        if ($frontendOrigin !== null && $frontendKeyId === null) {
            throw new \InvalidArgumentException("A frontend's origin is kept only with the key it came through.");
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
        $details = $request->attributes->get(self::ATTRIBUTE);
        if (! $details instanceof self) {
            throw new \LogicException('The address is asked for before the API layer read the connection.');
        }

        return $details;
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
     * The same facts, with the frontend's key the request came through.
     *
     * @param  PublicId  $keyId  The frontend's key.
     */
    public function throughFrontend(PublicId $keyId): self
    {
        return new self($this->connectionAddress, $this->statedAddress, $this->vouchedBy, $this->vouchingIntegrationKeyId, $this->throughConnector, $keyId);
    }

    /**
     * The same facts, with the origin the frontend stated for itself, once checked.
     *
     * @param  ?string  $origin  The checked origin; null where none passed.
     */
    public function withFrontendOrigin(?string $origin): self
    {
        return new self($this->connectionAddress, $this->statedAddress, $this->vouchedBy, $this->vouchingIntegrationKeyId, $this->throughConnector, $this->frontendKeyId, $origin);
    }

    /**
     * The caller's address: the stated one where it was believed, otherwise the connection's.
     */
    public function callerAddress(): string
    {
        return $this->statedAddress ?? $this->connectionAddress;
    }
}
