<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Enums\Catalogue\Permission;
use App\Http\Resources\Roles\PersonSummary;
use App\Models\People\Person;
use App\Models\People\Suspension as SuspensionRecord;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * The suspension of a person that holds now, as the API gives it (docs/design.md MEM-10).
 */
final readonly class Suspension
{
    /**
     * @param  string  $reason  Why, as the admin wrote it.
     * @param  \DateTimeInterface  $suspendedAt  When it took effect.
     * @param  ?PersonSummary  $suspendedBy  Who suspended the person; null where the caller may not see their name, where an integration key did, or there is none.
     * @param  ?PublicId  $suspendedByIntegrationKeyId  The integration key that suspended the person, where a key did; null where a person did. Given only to a caller who may see integration keys.
     */
    public function __construct(
        public string $reason,
        public \DateTimeInterface $suspendedAt,
        public ?PersonSummary $suspendedBy,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $suspendedByIntegrationKeyId,
    ) {}

    /**
     * The answer for a suspension, or null for none.
     *
     * @param  ?SuspensionRecord  $suspension  The suspension.
     * @param  ?Person  $by  Who made it; null where there is none, or an integration key made it.
     * @param  ?PublicId  $byKey  The integration key that made it; null where a person did.
     */
    public static function of(?SuspensionRecord $suspension, ?Person $by, ?PublicId $byKey = null): ?self
    {
        return $suspension === null ? null : new self($suspension->reason, $suspension->starts_at, $by === null ? null : PersonSummary::of($by), $byKey);
    }
}
