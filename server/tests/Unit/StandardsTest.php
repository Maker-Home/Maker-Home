<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Tests\Support\Standards\Finding;
use Tests\Support\Standards\StandardsChecker;

/**
 * The repository keeps the parse rules of the coding standards (Tests\Support\Standards\StandardsChecker
 * names them). `mh lint standards` runs this test alone. There is no baseline: a finding is fixed.
 *
 * Among them, a contract method's name is a verb phrase (`contractMethodName`), since the interfaces are
 * what a contributor reads first and must read as Laravel's, Flysystem's and Omnipay's do. The contracts
 * are renamed a part at a time, so the parts still to be renamed are listed (ContractMethodNames) and leave
 * the list as they are renamed: the rule holds for what is renamed and fails new drift.
 */
final class StandardsTest extends TestCase
{
    public function test_the_repository_keeps_every_parse_rule(): void
    {
        $findings = (new StandardsChecker(dirname(__DIR__, 3)))->check();

        $this->assertSame([], array_map(static fn (Finding $finding): string => $finding->line(), $findings));
    }
}
