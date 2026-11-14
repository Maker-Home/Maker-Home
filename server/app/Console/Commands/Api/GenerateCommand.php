<?php

declare(strict_types=1);

namespace App\Console\Commands\Api;

use App\Services\Contract\ClientGenerator;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Routing\Router;

/**
 * `mh api generate`: write the API contract, `api/openapi.json`, from the code's routes, form requests and
 * resource classes, and then the reference frontend's client, `referenceFrontend/app/ApiClient`, from
 * that contract (docs/design.md API-1, R45). Both are committed, and neither is edited by hand: a change
 * is made in the code and the command is run again. The same code always writes the same bytes, so a
 * second run changes nothing.
 *
 * Nothing is written when the contract cannot be: each thing the code does not declare is printed, and
 * the command fails. The test that the committed files are what this command writes is the check that
 * writes nothing.
 *
 *     mh api generate
 */
#[Signature('mh:api:generate')]
#[Description('Write the API contract from the code, and the reference frontend\'s client from the contract')]
final class GenerateCommand extends Command
{
    /**
     * Generate the contract, then write it and the client.
     *
     * @param  Router  $router  The application's routes.
     * @param  ContractGenerator  $generator  Writes the contract.
     * @param  ClientGenerator  $client  Writes the reference frontend's client.
     * @param  ContractFiles  $files  Where the files are.
     * @param  ContractFrame  $frame  What is not an operation.
     */
    public function handle(Router $router, ContractGenerator $generator, ClientGenerator $client, ContractFiles $files, ContractFrame $frame): int
    {
        try {
            $contract = ContractFiles::encode($generator->generate($router->getRoutes()->getRoutes(), $frame));
        } catch (ContractError $error) {
            $this->error('The contract cannot be written, and nothing was:');
            foreach ($error->problems as $problem) {
                $this->line('  '.$problem);
            }

            return self::FAILURE;
        }
        file_put_contents($files->contractPath(), $contract);
        $written = $client->write(ContractFiles::decode($contract), $files->clientFolder());
        $this->info("Wrote api/openapi.json and the client's {$written} files under referenceFrontend/app/ApiClient.");

        return self::SUCCESS;
    }
}
