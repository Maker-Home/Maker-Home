<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\ImportKind;

/**
 * One record as another system holds it (docs/design.md MIG-2): its id there and its fields as plain
 * values, by the other system's own names.
 */
final readonly class ImportedRecord
{
    /**
     * @param  ImportKind  $kind  The kind of record.
     * @param  string  $outsideId  Its id in the other system.
     * @param  array<string, string|int|float|bool|null>  $fields  Its fields.
     * @param  ?\DateTimeImmutable  $changedAt  When the other system says it last changed, where it says.
     *
     * @throws ProviderNonsense When the id is empty.
     */
    public function __construct(
        public ImportKind $kind,
        public string $outsideId,
        public array $fields,
        public ?\DateTimeImmutable $changedAt = null,
    ) {
        if (trim($outsideId) === '') {
            throw new ProviderNonsense('An imported record has its id in the other system.');
        }
    }
}
