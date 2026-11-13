<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportSource;
use App\Enums\Integrations\ImportKind;
use App\Enums\Integrations\ImportSourceAbility;
use Tests\Support\Integrations\Conformance\ImportSourceConformance;
use Tests\Support\Integrations\FakeImportSource;

/**
 * The fake import source passes its contract's conformance suite (docs/design.md INT-5).
 */
final class FakeImportSourceTest extends ImportSourceConformance
{
    /** How many records of each kind the fake holds: more than one page of two. */
    private const int HELD = 5;

    /**
     * A fake source holding several pages of each kind.
     */
    #[\Override]
    protected function source(): ImportSource
    {
        $source = new FakeImportSource;
        foreach (ImportKind::cases() as $kind) {
            for ($n = 1; $n <= self::HELD; $n++) {
                $source->hold(new ImportedRecord($kind, $kind->value.'-'.$n, ['name' => 'Record '.$n]));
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
     * How many records of a kind the fake holds.
     *
     * @param  ImportKind  $kind  The kind.
     */
    #[\Override]
    protected function heldOf(ImportKind $kind): int
    {
        return self::HELD;
    }
}
