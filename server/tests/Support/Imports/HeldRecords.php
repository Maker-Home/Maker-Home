<?php

declare(strict_types=1);

namespace Tests\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Support\Refusal;
use Tests\Support\Integrations\FakeImportSource;

/**
 * What each test's import source holds, by the provider's name: bound once in the container, so the
 * provider the registry makes afresh for each hand-out reads the same records. A source can be told to
 * refuse every read, as an outside system that cannot answer does.
 */
final class HeldRecords
{
    /** @var array<string, FakeImportSource> The records, by provider name. */
    private array $sources = [];

    /** @var array<string, Refusal> What a source answers every read with, by provider name. */
    private array $refusals = [];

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
     * The fake source of a provider.
     *
     * @param  string  $provider  The provider's name.
     */
    public function sourceOf(string $provider): FakeImportSource
    {
        return $this->sources[$provider] ??= new FakeImportSource;
    }

    /**
     * What a provider refuses every read with, if it does.
     *
     * @param  string  $provider  The provider's name.
     */
    public function refusalOf(string $provider): ?Refusal
    {
        return $this->refusals[$provider] ?? null;
    }
}
