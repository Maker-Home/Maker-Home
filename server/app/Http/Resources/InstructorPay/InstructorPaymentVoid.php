<?php

declare(strict_types=1);

namespace App\Http\Resources\InstructorPay;

use App\Http\Resources\Reference;
use App\Support\Contract\References;

/**
 * The void of a payment to an instructor recorded by mistake, as the API gives it (docs/design.md INS-6,
 * P7): why, when and by whom. The payment is still given, as voided, and its lines are owed again.
 */
final readonly class InstructorPaymentVoid
{
    /**
     * @param  string  $reason  Why, in the words of who voided it.
     * @param  \DateTimeInterface  $voidedAt  When.
     * @param  ?Reference  $voidedBy  The person who voided it; null to a caller not signed in, and where a key did.
     * @param  ?Reference  $voidedByIntegrationKey  The integration key that voided it, where a key did; null where a person did.
     */
    public function __construct(
        public string $reason,
        public \DateTimeInterface $voidedAt,
        #[References('person')] public ?Reference $voidedBy,
        #[References('integrationKey')] public ?Reference $voidedByIntegrationKey,
    ) {}
}
