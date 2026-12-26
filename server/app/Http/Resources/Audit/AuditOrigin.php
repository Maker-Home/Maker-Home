<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Enums\AddressVoucher;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * Where the request behind an audit entry came from (AUD-1, SEC-54): three facts.
 */
#[Example(['statedAddress' => '192.0.2.44', 'connectionAddress' => '192.0.2.10', 'vouchedBy' => 'frontendKey', 'vouchingIntegrationKeyId' => 'Fy7nG3wR'])]
final readonly class AuditOrigin
{
    /**
     * @param  ?string  $statedAddress  The address stated for the caller.
     * @param  ?string  $connectionAddress  The address of the connection itself.
     * @param  AddressVoucher  $vouchedBy  What vouched for the stated address.
     * @param  ?PublicId  $vouchingIntegrationKeyId  Which frontend's key vouched, where one did.
     */
    public function __construct(
        public ?string $statedAddress,
        public ?string $connectionAddress,
        public AddressVoucher $vouchedBy,
        public ?PublicId $vouchingIntegrationKeyId,
    ) {}
}
