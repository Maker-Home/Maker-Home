<?php

declare(strict_types=1);

namespace Tests\Support\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Enums\Integrations\ImportType;
use App\Support\Refusal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\Integrations\FakeImportSourcePlugin;

/**
 * What each test's import source holds, by the plugin's name: bound once in the container, so the
 * plugin the registry makes afresh for each hand-out reads the same records. A source can be told to
 * refuse every read, as an outside system that cannot answer does, to refuse from one read on, as one
 * that stops answering part way, to refuse some reads alone, as one busy for a moment, to throw, as one
 * that breaks, to give one page for ever, as one whose pages never end, to take time over each read
 * of invoices, payments or sessions in full, as one whose documents are each asked for by id, or to take time over
 * every read, as one on a slow connection, and can be given the pattern of the addresses of its records. Every request a
 * source is asked is kept, with whether a transaction was open on the test's connection when it was.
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

    /** @var array<string, array{0: list<int>, 1: Refusal}> Which reads alone a source refuses, counted from the next, and with what, by plugin name. */
    private array $someRefusals = [];

    /** @var array<string, int> The seconds the clock moves at each read of invoices, payments or sessions in full, by plugin name. */
    private array $slow = [];

    /** @var array<string, int> The seconds the clock moves at every read, by plugin name. */
    private array $slowEvery = [];

    /** @var array<string, list<array{0: ImportRequest, 1: int}>> Every request each source was asked, with the transaction level then, by plugin name. */
    private array $requests = [];

    /** @var array<string, string> The pattern of the address of each source's records, `{type}` and `{id}` filled in, by plugin name. */
    private array $recordUrls = [];

    /**
     * Give a plugin the pattern of the addresses of its records.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  string  $pattern  The address, with `{type}` and `{id}` where the line's type and the record's id go.
     */
    public function linkRecords(string $plugin, string $pattern): void
    {
        $this->recordUrls[$plugin] = $pattern;
    }

    /**
     * The address a plugin's pattern gives a record; null where it has none.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  string  $type  The line's type.
     * @param  string  $externalId  The record's id.
     */
    public function recordUrlOf(string $plugin, string $type, string $externalId): ?string
    {
        $pattern = $this->recordUrls[$plugin] ?? null;

        return $pattern === null ? null : str_replace(['{type}', '{id}'], [rawurlencode($type), rawurlencode($externalId)], $pattern);
    }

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
     * Make a plugin refuse some reads alone, counting from the next, and answer the others.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  list<int>  $reads  The reads refused, from 1.
     * @param  Refusal  $refusal  The refusal.
     */
    public function refuseReads(string $plugin, array $reads, Refusal $refusal): void
    {
        $this->reads[$plugin] = 0;
        $this->someRefusals[$plugin] = [$reads, $refusal];
    }

    /**
     * Make each read of invoices, payments or sessions in full move the test's clock on, as a source that asks for
     * each document by id takes time over it.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  int  $seconds  How far the clock moves at each such read.
     */
    public function slowFullReads(string $plugin, int $seconds): void
    {
        $this->slow[$plugin] = $seconds;
    }

    /**
     * Make a plugin take time over every read, as one on a slow connection.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  int  $seconds  How far the clock moves at each read.
     */
    public function slowReads(string $plugin, int $seconds): void
    {
        $this->slowEvery[$plugin] = $seconds;
    }

    /**
     * Every request a plugin was asked, in order, with the transaction level open on the test's connection
     * when it was.
     *
     * @param  string  $plugin  The plugin's name.
     * @return list<array{0: ImportRequest, 1: int}>
     */
    public function requestsOf(string $plugin): array
    {
        return $this->requests[$plugin] ?? [];
    }

    /**
     * Forget the requests a plugin was asked.
     *
     * @param  string  $plugin  The plugin's name.
     */
    public function forgetRequests(string $plugin): void
    {
        $this->requests[$plugin] = [];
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
     * Count and keep one read of a plugin, and give what it answers instead of its records, if anything.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  ImportRequest  $request  What it was asked.
     *
     * @throws \RuntimeException When the plugin is told to throw.
     */
    public function answerInstead(string $plugin, ImportRequest $request): ImportPage|Refusal|null
    {
        $this->requests[$plugin][] = [$request, DB::transactionLevel()];
        if (isset($this->slowEvery[$plugin])) {
            Carbon::setTestNow(Carbon::now()->addSeconds($this->slowEvery[$plugin]));
        }
        if (isset($this->slow[$plugin]) && ! $request->outline && in_array($request->type, [ImportType::Invoices, ImportType::Payments, ImportType::Events], true)) {
            Carbon::setTestNow(Carbon::now()->addSeconds($this->slow[$plugin]));
        }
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
        $some = $this->someRefusals[$plugin] ?? null;
        if ($some !== null && in_array($this->reads[$plugin], $some[0], true)) {
            return $some[1];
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
