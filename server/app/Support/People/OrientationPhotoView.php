<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Models\People\Person;
use App\Support\PublicId;

/**
 * What a person's record says of their orientation photo (docs/design.md MEM-13, MEM-22): when the picture
 * on record now was set, and who set it.
 */
final readonly class OrientationPhotoView
{
    /**
     * @param  \DateTimeImmutable  $takenAt  When the picture on record now was set.
     * @param  ?Person  $takenBy  Who set it; null where nobody is recorded, or an integration key set it.
     * @param  ?PublicId  $takenByIntegrationKeyId  The integration key that set it; null where none did.
     */
    public function __construct(
        public \DateTimeImmutable $takenAt,
        public ?Person $takenBy,
        public ?PublicId $takenByIntegrationKeyId = null,
    ) {}
}
