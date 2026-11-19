<?php

declare(strict_types=1);

namespace App\Http\Resources\PaymentReports;

use App\Enums\Catalogue\Permission;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A note an admin wrote of a dispute, as the API gives it (docs/design.md PAY-11).
 */
final readonly class PaymentReportsDisputeNote
{
    /**
     * @param  PublicId  $id  The note's id.
     * @param  string  $words  The note.
     * @param  \DateTimeInterface  $writtenAt  When it was written.
     * @param  ?PublicId  $writtenByPersonId  The admin who wrote it; null where an integration key did.
     * @param  ?PublicId  $writtenByIntegrationKeyId  The integration key that wrote it, where a key did; null where a person did. Given only to a caller who may see integration keys.
     */
    public function __construct(
        public PublicId $id,
        public string $words,
        public \DateTimeInterface $writtenAt,
        public ?PublicId $writtenByPersonId,
        #[ShownWith(Permission::SystemIntegrationKeyView)] public ?PublicId $writtenByIntegrationKeyId,
    ) {}
}
