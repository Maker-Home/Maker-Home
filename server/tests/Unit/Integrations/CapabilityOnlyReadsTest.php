<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations;

use App\Contracts\Capabilities\ImportSourceInterface;
use App\Enums\Integrations\Capability;
use PHPUnit\Framework\TestCase;

/**
 * Which capabilities only read (docs/design.md D289): the import source alone, whose contract is its read
 * of a page and its own test. A plugin may say its dev mode only reads on the strength of this, so a call
 * added to that contract must be looked at again before the claim stands.
 */
final class CapabilityOnlyReadsTest extends TestCase
{
    public function test_the_import_source_is_the_one_capability_that_only_reads(): void
    {
        $reading = array_values(array_filter(Capability::cases(), static fn (Capability $capability): bool => $capability->onlyReads()));

        $this->assertSame([Capability::ImportSourceInterface], $reading);
    }

    public function test_the_import_sources_contract_is_its_fetch_and_its_own_test_and_nothing_else(): void
    {
        $methods = array_map(static fn (\ReflectionMethod $method): string => $method->getName(), (new \ReflectionClass(ImportSourceInterface::class))->getMethods());
        sort($methods);

        $this->assertSame(['fetch', 'selfTest'], $methods, 'A new call here may write: decide whether the import source still only reads.');
    }
}
