<?php

declare(strict_types=1);

namespace Tests\Support\Imports;

use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRecordLinks;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\MembershipRollWriter;
use App\Contracts\Capabilities\RollWrite;
use App\Contracts\Capabilities\RollWritten;
use App\Contracts\Capabilities\SelfTestResult;
use App\Enums\Integrations\ImportType;
use App\Support\Refusal;
use Illuminate\Support\Carbon;

/**
 * The real import sources a test builds over a recorded account, by the name of the plugin folder that
 * stands for each, so the engine reaches a real plugin through the registry and its guard. A source can
 * be made slow: each read of invoices, payments or sessions in full then moves the test's clock on, as a read that
 * asks for each document by id takes time over it. A write of the roll goes to the source behind the name
 * too, where it writes one.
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
     * @param  int  $slowSeconds  How far the clock moves at each read of invoices, payments or sessions in full; 0 for not at all.
     */
    public function hold(string $plugin, ImportSourceInterface $source, int $slowSeconds = 0): void
    {
        $this->sources[$plugin] = $source;
        $this->slow[$plugin] = $slowSeconds;
    }

    /**
     * Fetch a page from the source behind a plugin's name.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  ImportRequest  $request  What to read.
     *
     * @throws \LogicException When no source stands behind the name.
     */
    public function fetch(string $plugin, ImportRequest $request): ImportPage|Refusal
    {
        if (($this->slow[$plugin] ?? 0) > 0 && ! $request->outline && in_array($request->type, [ImportType::Invoices, ImportType::Payments, ImportType::Events], true)) {
            Carbon::setTestNow(Carbon::now()->addSeconds($this->slow[$plugin]));
        }

        return $this->sourceOf($plugin)->fetch($request);
    }

    /**
     * The self test of the source behind a plugin's name.
     *
     * @param  string  $plugin  The plugin's name.
     *
     * @throws \LogicException When no source stands behind the name.
     */
    public function selfTest(string $plugin): SelfTestResult|Refusal
    {
        return $this->sourceOf($plugin)->selfTest();
    }

    /**
     * A write of the roll by the source behind a plugin's name.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  RollWrite  $write  The write.
     *
     * @throws \LogicException When no source that writes the roll stands behind the name.
     */
    public function writeMembership(string $plugin, RollWrite $write): RollWritten|Refusal
    {
        $source = $this->sourceOf($plugin);
        if (! $source instanceof MembershipRollWriter) {
            throw new \LogicException("The recorded source behind {$plugin} does not write the roll.");
        }

        return $source->writeMembership($write);
    }

    /**
     * The finding of a write's record by the source behind a plugin's name.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  RollWrite  $write  The write.
     *
     * @throws \LogicException When no source that writes the roll stands behind the name.
     */
    public function findMembership(string $plugin, RollWrite $write): string|Refusal|null
    {
        $source = $this->sourceOf($plugin);
        if (! $source instanceof MembershipRollWriter) {
            throw new \LogicException("The recorded source behind {$plugin} does not write the roll.");
        }

        return $source->findMembership($write);
    }

    /**
     * The address of a record in the outside system's own admin screens, as the source behind the name gives
     * it; null where that source gives none.
     *
     * @param  string  $plugin  The name the test stood the source behind.
     * @param  string  $type  The line's type.
     * @param  string  $externalId  The source's id for the record.
     */
    public function recordUrl(string $plugin, string $type, string $externalId): ?string
    {
        $source = $this->sourceOf($plugin);

        return $source instanceof ImportRecordLinks ? $source->recordUrl($type, $externalId) : null;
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
