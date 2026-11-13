<?php

declare(strict_types=1);

namespace App\Http\Resources\Audit;

use App\Enums\AddressVoucher;
use App\Support\PublicId;

/**
 * Where the request behind an audit entry came from (docs/design.md AUD-1, SEC-54): three facts.
 */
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
