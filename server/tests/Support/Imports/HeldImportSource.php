<?php

declare(strict_types=1);

namespace Tests\Support\Imports;

use App\Contracts\Capabilities\ImportPage;
use App\Contracts\Capabilities\ImportRecordLinks;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\Capabilities\MembershipRollWriter;
use App\Contracts\Capabilities\PluginContext;
use App\Contracts\Capabilities\RollWrite;
use App\Contracts\Capabilities\RollWritten;
use App\Contracts\Capabilities\SelfTestResult;
use App\Support\Refusal;

/**
 * An import source a test places as a plugin folder of its own (INT-2), so the import
 * reaches it through the registry and its guard as it reaches a real one: it reads what the test holds
 * for it by its name in {@see HeldRecords}, writes its roll there, and gives the address of a record by the
 * pattern the test sets there, where its manifest declares each.
 */
final readonly class HeldImportSource implements ImportRecordLinks, ImportSourceInterface, MembershipRollWriter
{
    /**
     * @param  PluginContext  $context  Its name.
     * @param  HeldRecords  $held  What each test's source holds.
     */
    public function __construct(
        private PluginContext $context,
        private HeldRecords $held,
    ) {}

    /**
     * It always passes.
     */
    #[\Override]
    public function selfTest(): SelfTestResult
    {
        return new SelfTestResult(true, 'The held source is ready.');
    }

    /**
     * Fetch a page of what the test holds, or refuse or throw as the test said.
     *
     * @param  ImportRequest  $request  What to read.
     */
    #[\Override]
    public function fetch(ImportRequest $request): ImportPage|Refusal
    {
        return $this->held->answerInstead($this->context->name, $request) ?? $this->held->sourceOf($this->context->name)->fetch($request);
    }

    /**
     * Write the roll on what the test holds.
     *
     * @param  RollWrite  $write  The write.
     */
    #[\Override]
    public function writeMembership(RollWrite $write): RollWritten|Refusal
    {
        return $this->held->sourceOf($this->context->name)->writeMembership($write);
    }

    /**
     * Find the record a write would be made to, as the source behind the name finds it.
     *
     * @param  RollWrite  $write  The write.
     */
    #[\Override]
    public function findMembership(RollWrite $write): string|Refusal|null
    {
        return $this->held->sourceOf($this->context->name)->findMembership($write);
    }

    /**
     * The address the test's pattern gives a record.
     *
     * @param  string  $type  The line's type.
     * @param  string  $externalId  The source's id for it.
     */
    #[\Override]
    public function recordUrl(string $type, string $externalId): ?string
    {
        return $this->held->recordUrlOf($this->context->name, $type, $externalId);
    }
}
