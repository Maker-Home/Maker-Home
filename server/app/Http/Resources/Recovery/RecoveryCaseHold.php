<?php

declare(strict_types=1);

namespace App\Http\Resources\Recovery;

use App\Enums\Contract\StringFormat;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryHold;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;

/**
 * An admin's hold of a case's messages and retries in force, as the API gives it (PAY-26):
 * why, when and by whom, and the day the payer promised to pay by, after which the case's messages start
 * again.
 */
#[Example(['reason' => 'Payer called: new card on Friday.', 'heldAt' => '2030-05-04T18:30:00Z', 'expectedPaymentOn' => '2030-05-10'])]
final readonly class RecoveryCaseHold
{
    /**
     * @param  string  $reason  Why, as the admin wrote it.
     * @param  \DateTimeInterface  $heldAt  When.
     * @param  ?Reference  $heldBy  The admin who holds it; null to a caller not signed in, and where a key holds it.
     * @param  ?Reference  $heldByIntegrationKey  The integration key that holds it, where a key does; null where a person does.
     * @param  ?string  $expectedPaymentOn  The day the payer promised to pay by, in the organization's time zone; null for a hold with no day.
     */
    public function __construct(
        public string $reason,
        public \DateTimeInterface $heldAt,
        #[References('person')] public ?Reference $heldBy,
        #[References('integrationKey')] public ?Reference $heldByIntegrationKey,
        #[Format(StringFormat::Date)] public ?string $expectedPaymentOn,
    ) {}

    /**
     * The answer for a hold.
     *
     * @param  RecoveryHold  $hold  The hold, in force.
     * @param  ?Person  $heldBy  The admin who holds it; null to a caller not signed in.
     * @param  ?Reference  $heldByKey  The integration key that holds it; null where a person does.
     */
    public static function of(RecoveryHold $hold, ?Person $heldBy, ?Reference $heldByKey): self
    {
        return new self($hold->reason, $hold->held_at, $heldBy === null ? null : Reference::of($heldBy), $heldByKey, $hold->expected_payment_on);
    }
}
