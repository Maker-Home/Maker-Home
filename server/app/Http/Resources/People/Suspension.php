<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Models\People\Suspension as SuspensionRecord;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * The suspension of a person that holds now, as the API gives it (MEM-10).
 */
#[Example(['reason' => 'Left the shop doors open overnight twice.', 'suspendedAt' => '2030-05-04T18:30:00Z'])]
final readonly class Suspension
{
    /**
     * @param  string  $reason  Why, as the admin wrote it.
     * @param  \DateTimeInterface  $suspendedAt  When it took effect.
     * @param  ?Reference  $suspendedBy  Who suspended the person; null to a caller not signed in, where an integration key did, or there is none.
     * @param  ?Reference  $suspendedByIntegrationKey  The integration key that suspended the person, where a key did; null where a person did.
     */
    public function __construct(
        public string $reason,
        public \DateTimeInterface $suspendedAt,
        #[References('person')] public ?Reference $suspendedBy,
        #[References('integrationKey')] public ?Reference $suspendedByIntegrationKey,
    ) {}

    /**
     * The answer for a suspension, or null for none.
     *
     * @param  ?SuspensionRecord  $suspension  The suspension.
     * @param  ?Person  $by  Who made it; null where there is none, or an integration key made it.
     * @param  ?Reference  $byKey  The integration key that made it; null where a person did.
     */
    public static function of(?SuspensionRecord $suspension, ?Person $by, ?Reference $byKey = null): ?self
    {
        return $suspension === null ? null : new self($suspension->reason, $suspension->starts_at, $by === null ? null : Reference::of($by), $byKey);
    }
}
