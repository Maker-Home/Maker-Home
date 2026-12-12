<?php

declare(strict_types=1);

namespace Tests\Support\Imports;

use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\MembershipRollWriter;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\RollWrite;
use App\Contracts\Capabilities\RollWritten;
use App\Contracts\Capabilities\SelfTestOutcome;
use App\Support\Refusal;

/**
 * An import source a test places as a plugin folder of its own (docs/design.md INT-2) that hands every
 * call to the real source the test stood behind its name in {@see RecordedSources}, so the engine reads a
 * real plugin over a recorded account through the registry and its guard, and a write of the roll reaches
 * it the same way.
 */
final readonly class RecordedImportSource implements ImportSourceInterface, MembershipRollWriter
{
    /**
     * @param  PluginContext  $context  Its name.
     * @param  RecordedSources  $sources  The real sources, by name.
     */
    public function __construct(
        private PluginContext $context,
        private RecordedSources $sources,
    ) {}

    /**
     * The real source's self test.
     */
    #[\Override]
    public function selfTest(): SelfTestOutcome|Refusal
    {
        return $this->sources->selfTest($this->context->name);
    }

    /**
     * A page fetched by the real source.
     *
     * @param  ImportRequest  $request  What to read.
     */
    #[\Override]
    public function fetch(ImportRequest $request): ImportPage|Refusal
    {
        return $this->sources->fetch($this->context->name, $request);
    }

    /**
     * A write of the roll made by the real source.
     *
     * @param  RollWrite  $write  The write.
     */
    #[\Override]
    public function writeMembership(RollWrite $write): RollWritten|Refusal
    {
        return $this->sources->writeMembership($this->context->name, $write);
    }

    /**
     * Find the record a write would be made to, as the source behind the name finds it.
     *
     * @param  RollWrite  $write  The write.
     */
    #[\Override]
    public function findMembership(RollWrite $write): string|Refusal|null
    {
        return $this->sources->findMembership($this->context->name, $write);
    }
}
