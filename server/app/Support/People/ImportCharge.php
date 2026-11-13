<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Refusal;

/**
 * The one answer to a change of a person's details while the import source is in charge of them
 * (docs/design.md MIG-25).
 */
final class ImportCharge
{
    /**
     * The refusal, with code `inChargeElsewhere`.
     */
    public static function refusal(): Refusal
    {
        return new Refusal(
            RefusalCode::InChargeElsewhere,
            'The system being left is still in charge of this person\'s details, so they are read-only here.',
            'While the import source keeps a person\'s details they are written only by the import (MIG-25).',
        );
    }
}
