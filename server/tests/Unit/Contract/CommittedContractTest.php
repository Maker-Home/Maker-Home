<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Support\Contract\ContractFrame;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * From the phase gate the committed contract is what the code generates, byte for byte (docs/design.md
 * API-1, D171): a stale entry, an operation whose route is gone or a word edited by hand fails it. Until
 * the gate `api/openapi.json` is the designed contract, so the check is in the phaseGate group.
 */
#[Group('phaseGate')]
final class CommittedContractTest extends TestCase
{
    public function test_the_committed_contract_is_what_the_code_generates(): void
    {
        $files = $this->app->make(ContractFiles::class);
        $generated = ContractFiles::encode($this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), new ContractFrame));

        $this->assertSame($generated, file_get_contents($files->contractPath()), 'mh api generate --write writes api/openapi.json and the client again.');
    }
}
