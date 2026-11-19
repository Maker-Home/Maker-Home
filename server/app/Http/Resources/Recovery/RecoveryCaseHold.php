<?php

declare(strict_types=1);

namespace App\Http\Resources\Recovery;

use App\Enums\Catalogue\Permission;
use App\Enums\Contract\StringFormat;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryHold;
use App\Support\Contract\Format;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * An admin's hold of a case's messages and retries in force, as the API gives it (docs/design.md PAY-26):
 * why, when and by whom, and the day the payer promised to pay by, after which the case's messages start
 * again.
 */
final readonly class RecoveryCaseHold
{
    /**
     * @param  string  $reason  Why, as the admin wrote it.
     * @param  \DateTimeInterface  $heldAt  When.
     * @param  ?PersonSummary  $heldBy  The admin who holds it; null where the caller may not see their name, and where a key holds it.
     * @param  ?PublicId  $heldByIntegrationKeyId  The integration key that holds it, where a key does; null where a person does. Given only to a caller who may see integration keys.
     * @param  ?string  $expectedPaymentOn  The day the payer promised to pay by, in the organization's time zone; null for a hold with no day.
     */
    public function __construct(
        public string $reason,
        public \DateTimeInterface $heldAt,
        public ?PersonSummary $heldBy,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $heldByIntegrationKeyId,
        #[Format(StringFormat::Date)] public ?string $expectedPaymentOn,
    ) {}

    /**
     * The answer for a hold.
     *
     * @param  RecoveryHold  $hold  The hold, in force.
     * @param  ?Person  $heldBy  The admin who holds it; null where the caller may not see their name.
     * @param  ?PublicId  $heldByKeyId  The integration key that holds it; null where a person does.
     */
    public static function of(RecoveryHold $hold, ?Person $heldBy, ?PublicId $heldByKeyId): self
    {
        return new self($hold->reason, $hold->held_at, $heldBy === null ? null : PersonSummary::of($heldBy), $heldByKeyId, $hold->expected_payment_on);
    }
}
