<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Http\Resources\Reference;
use App\Models\Memberships\GraceExtension;
use App\Models\People\Person;

/**
 * An admin's extension of a membership's grace in force, with what its answer names (docs/design.md
 * PAY-26): the row, the admin who made it and the public id of the integration key that made it.
 */
final readonly class GraceExtensionView
{
    /**
     * @param  GraceExtension  $extension  The extension in force.
     * @param  ?Person  $extendedBy  The admin who made it; null where an integration key did.
     * @param  ?Reference  $extendedByIntegrationKey  The integration key that made it; null where a person did.
     */
    public function __construct(
        public GraceExtension $extension,
        public ?Person $extendedBy,
        public ?Reference $extendedByIntegrationKey,
    ) {}
}
