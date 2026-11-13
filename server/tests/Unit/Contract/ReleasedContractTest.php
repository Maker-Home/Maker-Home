<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\BreakingChanges;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Support\Contract\BreakingChange;
use App\Support\Contract\ContractFrame;
use Illuminate\Routing\Router;
use Tests\TestCase;

/**
 * The code breaks no client built on the released contract (docs/design.md API-2, D171): the contract it
 * generates is held to `api/openapi.released.json`. Until `mh api release` first writes that file there
 * is nothing to hold it to.
 */
final class ReleasedContractTest extends TestCase
{
    public function test_the_code_breaks_no_client_of_the_released_contract(): void
    {
        $files = $this->app->make(ContractFiles::class);
        if (! is_file($files->releasedPath())) {
            $this->assertFileDoesNotExist($files->releasedPath(), 'Until the first release there is nothing to compare with.');

            return;
        }
        $generated = $this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), new ContractFrame);

        $changes = $this->app->make(BreakingChanges::class)->find(ContractFiles::read($files->releasedPath()), ContractFiles::decode(ContractFiles::encode($generated)));

        $this->assertSame([], array_map(static fn (BreakingChange $change): string => $change->line(), $changes), 'A breaking change is made only as a new version of the API.');
    }
}
