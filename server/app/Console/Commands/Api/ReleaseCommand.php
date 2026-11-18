<?php

declare(strict_types=1);

namespace App\Console\Commands\Api;

use App\Services\Contract\BreakingChanges;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Routing\Router;

/**
 * `mh api release`: make the generated contract the released one, `api/openapi.released.json`, which the
 * breaking-change test holds every later contract to (docs/design.md API-2, D171). Run only when the
 * project lead asks, and so refused without `--confirm`. It releases only a contract that is committed:
 * `api/openapi.json` must be what the code generates. It is held to the check like any other change: a
 * contract that would break a client of the contract released before is refused, and so is any release
 * once {@see ContractFiles::RELEASED} records one and the released file is missing. The first release
 * says to set that constant, in the commit that adds the file. A protection of an operation made weaker
 * than the contract released before fails the check until a release accepts it: this command is that
 * one way, and it lists each one it accepts.
 *
 *     mh api release --confirm
 */
#[Signature('mh:api:release
    {--confirm : Release the contract; run only when the project lead asks}')]
#[Description('Make the generated API contract the released one')]
final class ReleaseCommand extends Command
{
    /**
     * Release the contract.
     *
     * @param  Router  $router  The application's routes.
     * @param  ContractGenerator  $generator  Writes the contract.
     * @param  ContractFiles  $files  Where the files are.
     * @param  ContractFrame  $frame  What is not an operation.
     * @param  BreakingChanges  $breaking  Holds the contract to the one released before.
     */
    public function handle(Router $router, ContractGenerator $generator, ContractFiles $files, ContractFrame $frame, BreakingChanges $breaking): int
    {
        if ($this->option('confirm') !== true) {
            $this->error('mh api release makes the contract the one every later change is held to: give --confirm, and only when the project lead asks.');

            return self::FAILURE;
        }
        try {
            $contract = ContractFiles::encode($generator->generate($router->getRoutes()->getRoutes(), $frame));
        } catch (ContractError $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
        $committed = is_file($files->contractPath()) ? file_get_contents($files->contractPath()) : false;
        if ($committed !== $contract) {
            $this->error('api/openapi.json is not what the code generates: write it with mh api generate, commit it, then release.');

            return self::FAILURE;
        }
        $loosened = [];
        if (is_file($files->releasedPath())) {
            $released = ContractFiles::read($files->releasedPath());
            $changes = $breaking->find($released, ContractFiles::decode($contract));
            if ($changes !== []) {
                $this->error('The contract would break a client of the one released before, and was not released. A breaking change is made only as a new version of the API:');
                foreach ($changes as $change) {
                    $this->line('  '.$change->line());
                }

                return self::FAILURE;
            }
            $loosened = $breaking->loosened($released, ContractFiles::decode($contract));
        } elseif ($files->released()) {
            $this->error('ContractFiles::RELEASED records a release, and api/openapi.released.json is missing: restore it from the repository before releasing.');

            return self::FAILURE;
        }
        if (@file_put_contents($files->releasedPath(), $contract) !== strlen($contract)) {
            $this->error('api/openapi.released.json cannot be written, and the contract was not released.');

            return self::FAILURE;
        }
        $this->info('Released the contract as api/openapi.released.json.');
        if ($loosened !== []) {
            $this->line('It accepts these protections made weaker than the contract released before:');
            foreach ($loosened as $change) {
                $this->line('  '.$change->line());
            }
        }
        if (! $files->released()) {
            $this->line('This is the first release: set ContractFiles::RELEASED to true in the commit that adds the file.');
        }

        return self::SUCCESS;
    }
}
