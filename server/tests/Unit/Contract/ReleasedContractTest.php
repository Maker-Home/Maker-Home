<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\BreakingChanges;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Support\Contract\BreakingChange;
use App\Support\Contract\ContractFrame;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The code breaks no client built on the released contract (docs/design.md API-2, D171): the contract it
 * generates is held to `api/openapi.released.json`, and so is every protection of an operation, which is
 * not made weaker until a release accepts it. Until the first release there is nothing to hold it
 * to; that a release was made is read from `ContractFiles::RELEASED`, so a released file deleted fails
 * here and never reads as never released.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class ReleasedContractTest extends TestCase
{
    public function test_the_code_breaks_no_client_of_the_released_contract(): void
    {
        $files = $this->app->make(ContractFiles::class);
        if (! $files->released()) {
            $this->assertFileDoesNotExist($files->releasedPath(), 'A contract was released: set ContractFiles::RELEASED to true.');

            return;
        }
        $this->assertFileExists($files->releasedPath(), 'A contract was released, and its file is gone.');
        $generated = $this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), new ContractFrame);

        $released = ContractFiles::read($files->releasedPath());
        $contract = ContractFiles::decode(ContractFiles::encode($generated));
        $check = $this->app->make(BreakingChanges::class);
        $line = static fn (BreakingChange $change): string => $change->line();

        $this->assertSame([], array_map($line, $check->find($released, $contract)), 'A breaking change is made only as a new version of the API.');
        $this->assertSame([], array_map($line, $check->loosened($released, $contract)), 'A protection made weaker is accepted only by releasing the contract that makes it, with mh api release.');
    }
}
