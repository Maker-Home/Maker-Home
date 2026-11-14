<?php

declare(strict_types=1);

namespace Tests\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportPage;
use App\Support\Refusal;
use Tests\Support\Integrations\FakeImportSourcePlugin;

/**
 * What each test's import source holds, by the plugin's name: bound once in the container, so the
 * plugin the registry makes afresh for each hand-out reads the same records. A source can be told to
 * refuse every read, as an outside system that cannot answer does, to refuse from one read on, as one
 * that stops answering part way, to throw, as one that breaks, or to give one page for ever, as one
 * whose pages never end.
 */
final class HeldRecords
{
    /** @var array<string, FakeImportSourcePlugin> The records, by plugin name. */
    private array $sources = [];

    /** @var array<string, Refusal> What a source answers every read with, by plugin name. */
    private array $refusals = [];

    /** @var array<string, array{0: int, 1: Refusal}> From which read on a source refuses, and with what, by plugin name. */
    private array $laterRefusals = [];

    /** @var array<string, true> The sources that throw at every read, by plugin name. */
    private array $throwing = [];

    /** @var array<string, ImportPage> The one page a source answers every read with, by plugin name. */
    private array $endless = [];

    /** @var array<string, int> How many reads each source has been asked, by plugin name. */
    private array $reads = [];

    /**
     * Hold records for a plugin.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  ImportedRecord  ...$records  The records, in the source's order.
     */
    public function hold(string $plugin, ImportedRecord ...$records): void
    {
        $this->sources[$plugin] ??= new FakeImportSourcePlugin;
        foreach ($records as $record) {
            $this->sources[$plugin]->hold($record);
        }
    }

    /**
     * Let go of every record a plugin holds, as a source whose records are gone.
     *
     * @param  string  $plugin  The plugin's name.
     */
    public function clear(string $plugin): void
    {
        $this->sources[$plugin] = new FakeImportSourcePlugin;
    }

    /**
     * Make a plugin refuse every read.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  Refusal  $refusal  The refusal.
     */
    public function refuse(string $plugin, Refusal $refusal): void
    {
        $this->refusals[$plugin] = $refusal;
    }

    /**
     * Make a plugin refuse from one read on, counting from the next.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  int  $read  The read that is refused first, from 1.
     * @param  Refusal  $refusal  The refusal.
     */
    public function refuseFrom(string $plugin, int $read, Refusal $refusal): void
    {
        $this->reads[$plugin] = 0;
        $this->laterRefusals[$plugin] = [$read, $refusal];
    }

    /**
     * Make a plugin answer every read with one page, whose cursor leads back to itself.
     *
     * @param  string  $plugin  The plugin's name.
     */
    public function endless(string $plugin): void
    {
        $this->endless[$plugin] = new ImportPage([], 'the-same-page');
    }

    /**
     * Make a plugin throw at every read.
     *
     * @param  string  $plugin  The plugin's name.
     */
    public function breakSource(string $plugin): void
    {
        $this->throwing[$plugin] = true;
    }

    /**
     * Count one read of a plugin, and give what it answers instead of its records, if anything.
     *
     * @param  string  $plugin  The plugin's name.
     *
     * @throws \RuntimeException When the plugin is told to throw.
     */
    public function answerInstead(string $plugin): ImportPage|Refusal|null
    {
        if (isset($this->endless[$plugin])) {
            $this->reads[$plugin] = ($this->reads[$plugin] ?? 0) + 1;

            return $this->endless[$plugin];
        }
        $this->reads[$plugin] = ($this->reads[$plugin] ?? 0) + 1;
        if (isset($this->throwing[$plugin])) {
            throw new \RuntimeException('The held source broke.');
        }
        $later = $this->laterRefusals[$plugin] ?? null;
        if ($later !== null && $this->reads[$plugin] >= $later[0]) {
            return $later[1];
        }

        return $this->refusals[$plugin] ?? null;
    }

    /**
     * The fake source of a plugin.
     *
     * @param  string  $plugin  The plugin's name.
     */
    public function sourceOf(string $plugin): FakeImportSourcePlugin
    {
        return $this->sources[$plugin] ??= new FakeImportSourcePlugin;
    }
}
