<?php

declare(strict_types=1);

namespace Tests\Support\Seams;

use App\Contracts\Recovery\RecoveryCases;
use App\Contracts\Recovery\RecoveryOpening;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Ledger\InvoiceLineKind;
use App\Support\Refusal;

/**
 * Cases of failed payments for a test: one open case for each thing, opened once and kept with what it
 * was opened for, its cause among it, until the test closes it; or every opening refused, as the
 * contract allows.
 */
final class FakeRecoveryCases implements RecoveryCases
{
    /** @var array<string, RecoveryOpening> What each case was opened for, by the case's id. */
    public array $opened = [];

    /** @var array<string, true> The cases closed, by their id. */
    private array $closed = [];

    /** Whether every opening is refused. */
    private bool $refusing = false;

    /**
     * Refuse every opening from now on, with `unavailable`.
     */
    public function refuse(): void
    {
        $this->refusing = true;
    }

    /**
     * Close a case, as an admin or a payment does: the thing's next opening opens a new one.
     *
     * @param  string  $caseId  The case.
     *
     * @throws \InvalidArgumentException When no such case was opened.
     */
    public function close(string $caseId): void
    {
        if (! isset($this->opened[$caseId])) {
            throw new \InvalidArgumentException("No case {$caseId} was opened.");
        }
        $this->closed[$caseId] = true;
    }

    /**
     * Open a case, or answer the one open for the thing.
     *
     * @param  RecoveryOpening  $opening  What it is for.
     */
    #[\Override]
    public function open(RecoveryOpening $opening): string|Refusal
    {
        if ($this->refusing) {
            return new Refusal(RefusalCode::Unavailable, 'The case cannot be opened now.', 'The fake cases of failed payments refuse.');
        }
        $open = $this->openCaseOf($opening->kind, $opening->forId);
        if ($open !== null) {
            return $open;
        }
        $id = 'sampleCase'.(count($this->opened) + 1);
        $this->opened[$id] = $opening;

        return $id;
    }

    /**
     * The case open for the thing.
     *
     * @param  InvoiceLineKind  $kind  The kind of the thing's lines.
     * @param  string  $forId  The thing.
     */
    #[\Override]
    public function openCaseOf(InvoiceLineKind $kind, string $forId): ?string
    {
        foreach ($this->opened as $id => $opening) {
            if (! isset($this->closed[$id]) && $opening->kind === $kind && $opening->forId === $forId) {
                return $id;
            }
        }

        return null;
    }
}
