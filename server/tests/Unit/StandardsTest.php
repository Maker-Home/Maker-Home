<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\Standards\Finding;
use Tests\Support\Standards\StandardsChecker;

/**
 * The repository keeps the parse rules of the coding standards ({@see
 * \Tests\Support\Standards\StandardsChecker}), with no baseline: a finding is fixed.
 *
 * `mh lint standards` runs this test alone.
 */
final class StandardsTest extends TestCase
{
    public function test_the_repository_keeps_every_parse_rule(): void
    {
        $findings = (new StandardsChecker(dirname(__DIR__, 3)))->check();

        $this->assertSame([], array_map(static fn (Finding $finding): string => $finding->line(), $findings));
    }
}
