<?php

declare(strict_types=1);

namespace Tests\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Support\Refusal;
use Tests\Support\Integrations\FakeImportSource;

/**
 * What each test's import source holds, by the provider's name: bound once in the container, so the
 * provider the registry makes afresh for each hand-out reads the same records. A source can be told to
 * refuse every read, as an outside system that cannot answer does, to refuse from one read on, as one
 * that stops answering part way, or to throw, as one that breaks.
 */
final class HeldRecords
{
    /** @var array<string, FakeImportSource> The records, by provider name. */
    private array $sources = [];

    /** @var array<string, Refusal> What a source answers every read with, by provider name. */
    private array $refusals = [];

    /** @var array<string, array{0: int, 1: Refusal}> From which read on a source refuses, and with what, by provider name. */
    private array $laterRefusals = [];

    /** @var array<string, true> The sources that throw at every read, by provider name. */
    private array $throwing = [];

    /** @var array<string, int> How many reads each source has been asked, by provider name. */
    private array $reads = [];

    /**
     * Hold records for a provider.
     *
     * @param  string  $provider  The provider's name.
     * @param  ImportedRecord  ...$records  The records, in the source's order.
     */
    public function hold(string $provider, ImportedRecord ...$records): void
    {
        $this->sources[$provider] ??= new FakeImportSource;
        foreach ($records as $record) {
            $this->sources[$provider]->hold($record);
        }
    }

    /**
     * Let go of every record a provider holds, as a source whose records are gone.
     *
     * @param  string  $provider  The provider's name.
     */
    public function clear(string $provider): void
    {
        $this->sources[$provider] = new FakeImportSource;
    }

    /**
     * Make a provider refuse every read.
     *
     * @param  string  $provider  The provider's name.
     * @param  Refusal  $refusal  The refusal.
     */
    public function refuse(string $provider, Refusal $refusal): void
    {
        $this->refusals[$provider] = $refusal;
    }

    /**
     * Make a provider refuse from one read on, counting from the next.
     *
     * @param  string  $provider  The provider's name.
     * @param  int  $read  The read that is refused first, from 1.
     * @param  Refusal  $refusal  The refusal.
     */
    public function refuseFrom(string $provider, int $read, Refusal $refusal): void
    {
        $this->reads[$provider] = 0;
        $this->laterRefusals[$provider] = [$read, $refusal];
    }

    /**
     * Make a provider throw at every read.
     *
     * @param  string  $provider  The provider's name.
     */
    public function breakSource(string $provider): void
    {
        $this->throwing[$provider] = true;
    }

    /**
     * Count one read of a provider, and give what it answers instead of its records, if anything.
     *
     * @param  string  $provider  The provider's name.
     *
     * @throws \RuntimeException When the provider is told to throw.
     */
    public function answerInstead(string $provider): ?Refusal
    {
        $this->reads[$provider] = ($this->reads[$provider] ?? 0) + 1;
        if (isset($this->throwing[$provider])) {
            throw new \RuntimeException('The held source broke.');
        }
        $later = $this->laterRefusals[$provider] ?? null;
        if ($later !== null && $this->reads[$provider] >= $later[0]) {
            return $later[1];
        }

        return $this->refusals[$provider] ?? null;
    }

    /**
     * The fake source of a provider.
     *
     * @param  string  $provider  The provider's name.
     */
    public function sourceOf(string $provider): FakeImportSource
    {
        return $this->sources[$provider] ??= new FakeImportSource;
    }
}
