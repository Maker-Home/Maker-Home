<?php

declare(strict_types=1);

namespace Tests\Support\Seams;

use App\Contracts\Recovery\RecoveryCases;
use App\Contracts\Recovery\RecoveryOpening;
use App\Enums\Ledger\InvoiceLineKind;

/**
 * Cases of failed payments for a test: one case for each thing, opened once and kept, with what it was
 * opened for.
 */
final class FakeRecoveryCases implements RecoveryCases
{
    /** @var array<string, RecoveryOpening> What each case was opened for, by the case's id. */
    public array $opened = [];

    /**
     * Open a case, or answer the one open for the thing.
     *
     * @param  RecoveryOpening  $opening  What it is for.
     */
    #[\Override]
    public function open(RecoveryOpening $opening): string
    {
        $open = $this->openCaseOf($opening->kind, $opening->forId);
        if ($open !== null) {
            return $open;
        }
        $id = 'sampleCase'.(count($this->opened) + 1);
        $this->opened[$id] = $opening;

        return $id;
    }

    /**
     * The case opened for the thing.
     *
     * @param  InvoiceLineKind  $kind  The kind of the thing's lines.
     * @param  string  $forId  The thing.
     */
    #[\Override]
    public function openCaseOf(InvoiceLineKind $kind, string $forId): ?string
    {
        foreach ($this->opened as $id => $opening) {
            if ($opening->kind === $kind && $opening->forId === $forId) {
                return $id;
            }
        }

        return null;
    }
}
