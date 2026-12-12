<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Enums\Integrations\ImportType;
use App\Support\Imports\ImportFields;

/**
 * One record as another system holds it (docs/design.md MIG-2): its id there and its fields as plain
 * values, by the other system's own names. The fields can hold a secret, an access card's number, so they
 * are hidden from a stack trace, and a dump shows those fields as hidden.
 */
final readonly class ImportedRecord
{
    /**
     * @param  ImportType  $type  The type of record.
     * @param  string  $externalId  Its id in the other system.
     * @param  array<string, string|int|float|bool|null>  $fields  Its fields.
     * @param  ?\DateTimeImmutable  $changedAt  When the other system says it last changed, where it says.
     *
     * @throws PluginNonsense When the id is empty.
     */
    public function __construct(
        public ImportType $type,
        public string $externalId,
        #[\SensitiveParameter] public array $fields,
        public ?\DateTimeImmutable $changedAt = null,
    ) {
        if (trim($externalId) === '') {
            throw new PluginNonsense('An imported record has its id in the other system.');
        }
    }

    /**
     * Never show an access card's number in a dump.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $fields = $this->fields;
        foreach (ImportFields::ACCESS_CARDS as $card) {
            if (array_key_exists($card, $fields)) {
                $fields[$card] = '(hidden)';
            }
        }

        return ['type' => $this->type, 'externalId' => $this->externalId, 'fields' => $fields, 'changedAt' => $this->changedAt];
    }
}
