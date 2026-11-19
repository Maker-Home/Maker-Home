<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Enums\Catalogue\Permission;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * The void of a payment to an instructor recorded by mistake, as the API gives it (docs/design.md INS-6,
 * P7): why, when and by whom. The payment is still given, as voided, and its lines are owed again.
 */
final readonly class InstructorPaymentVoid
{
    /**
     * @param  string  $reason  Why, in the words of who voided it.
     * @param  \DateTimeInterface  $voidedAt  When.
     * @param  ?PersonSummary  $voidedBy  The person who voided it; null where the caller may not see their name, and where a key did.
     * @param  ?PublicId  $voidedByIntegrationKeyId  The integration key that voided it, where a key did; null where a person did. Given only to a caller who may see integration keys.
     */
    public function __construct(
        public string $reason,
        public \DateTimeInterface $voidedAt,
        public ?PersonSummary $voidedBy,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $voidedByIntegrationKeyId,
    ) {}
}
