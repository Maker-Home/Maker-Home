<?php

declare(strict_types=1);

namespace Tests\Support\Imports;

use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Enums\Integrations\ImportKind;
use App\Support\Refusal;
use Illuminate\Support\Carbon;

/**
 * The real import sources a test builds over a recorded account, by the name of the plugin folder that
 * stands for each, so the engine reaches a real plugin through the registry and its guard. A source can
 * be made slow: each read of invoices or payments in full then moves the test's clock on, as a read that
 * asks for each document by id takes time over it.
 */
final class RecordedSources
{
    /** @var array<string, ImportSourceInterface> The sources, by plugin name. */
    private array $sources = [];

    /** @var array<string, int> The seconds the clock moves at each read in full, by plugin name. */
    private array $slow = [];

    /**
     * Stand a source behind a plugin's name.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  ImportSourceInterface  $source  The real source.
     * @param  int  $slowSeconds  How far the clock moves at each read of invoices or payments in full; 0 for not at all.
     */
    public function hold(string $plugin, ImportSourceInterface $source, int $slowSeconds = 0): void
    {
        $this->sources[$plugin] = $source;
        $this->slow[$plugin] = $slowSeconds;
    }

    /**
     * Read a page from the source behind a plugin's name.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  ImportRequest  $request  What to read.
     *
     * @throws \LogicException When no source stands behind the name.
     */
    public function read(string $plugin, ImportRequest $request): ImportPage|Refusal
    {
        if (($this->slow[$plugin] ?? 0) > 0 && ! $request->outline && in_array($request->kind, [ImportKind::Invoices, ImportKind::Payments], true)) {
            Carbon::setTestNow(Carbon::now()->addSeconds($this->slow[$plugin]));
        }

        return $this->sourceOf($plugin)->read($request);
    }

    /**
     * The self test of the source behind a plugin's name.
     *
     * @param  string  $plugin  The plugin's name.
     *
     * @throws \LogicException When no source stands behind the name.
     */
    public function selfTest(string $plugin): SelfTestOutcome|Refusal
    {
        return $this->sourceOf($plugin)->selfTest();
    }

    /**
     * The source behind a plugin's name.
     *
     * @param  string  $plugin  The plugin's name.
     *
     * @throws \LogicException When no source stands behind the name.
     */
    private function sourceOf(string $plugin): ImportSourceInterface
    {
        return $this->sources[$plugin] ?? throw new \LogicException("No recorded source stands behind {$plugin}.");
    }
}
