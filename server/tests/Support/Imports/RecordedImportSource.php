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
use App\Enums\Integrations\PluginOwnAbility;
use App\Support\Refusal;

/**
 * An import source a test places as a plugin folder of its own (INT-2) that hands every
 * call to the real source the test stood behind its name in {@see RecordedSources}, so the engine reads a
 * real plugin over a recorded account through the registry and its guard, and a write of the roll and the
 * address of a record reach it the same way.
 */
final readonly class RecordedImportSource implements ImportRecordLinks, ImportSourceInterface, MembershipRollWriter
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
     * The abilities of a manifest this stand-in may declare: all but those of a plugin's own that ask of its
     * class an interface this one does not implement, which the registry refuses.
     *
     * @param  array<array-key, mixed>  $abilities  The real plugin's abilities.
     * @return list<string>
     */
    public static function abilitiesOf(array $abilities): array
    {
        return array_values(array_filter($abilities, static fn (mixed $ability): bool => is_string($ability) && (($own = PluginOwnAbility::tryFrom($ability)) === null || is_a(self::class, $own->interface(), true))));
    }

    /**
     * The real source's self test.
     */
    #[\Override]
    public function selfTest(): SelfTestResult|Refusal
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

    /**
     * The address of a record in the account's admin screens, as the real source gives it.
     *
     * @param  string  $type  The line's type.
     * @param  string  $externalId  The source's id for the record.
     */
    #[\Override]
    public function recordUrl(string $type, string $externalId): ?string
    {
        return $this->sources->recordUrl($this->context->name, $type, $externalId);
    }
}
