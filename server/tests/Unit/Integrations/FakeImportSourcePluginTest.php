<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Enums\Integrations\ImportSourceAbility;
use App\Enums\Integrations\ImportType;
use Tests\Support\Integrations\Conformance\ImportSourceInterfaceConformance;
use Tests\Support\Integrations\FakeImportSourcePlugin;

/**
 * The fake import source passes its contract's conformance suite (docs/design.md INT-5).
 */
final class FakeImportSourcePluginTest extends ImportSourceInterfaceConformance
{
    /** How many records of each type the fake holds: more than one page of two. */
    private const int HELD = 5;

    /**
     * A fake source holding several pages of each type.
     */
    #[\Override]
    protected function source(): ImportSourceInterface
    {
        $source = new FakeImportSourcePlugin;
        foreach (ImportType::cases() as $type) {
            for ($n = 1; $n <= self::HELD; $n++) {
                $source->hold(new ImportedRecord($type, $type->value.'-'.$n, ['name' => 'Record '.$n, 'lines.0.words' => 'Line '.$n, 'pays.0' => 'invoices-'.$n], new \DateTimeImmutable('-1 day')));
            }
        }

        return $source;
    }

    /**
     * The abilities the fake declares: all of them.
     *
     * @return list<ImportSourceAbility>
     */
    #[\Override]
    protected function abilities(): array
    {
        return ImportSourceAbility::cases();
    }

    /**
     * How many records of a type the fake holds.
     *
     * @param  ImportType  $type  The type.
     */
    #[\Override]
    protected function heldOf(ImportType $type): int
    {
        return self::HELD;
    }
}
