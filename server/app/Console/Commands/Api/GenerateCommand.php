<?php

declare(strict_types=1);

namespace App\Console\Commands\Api;

use App\Services\Contract\ClientGenerator;
use App\Services\Contract\ContractComparison;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Services\Contract\OperationDescriber;
use App\Support\Api\OperationDeclarations;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/**
 * `mh api generate`: write the API contract from the code's routes, form requests and resource classes
 * (docs/design.md API-1, R45), and compare each operation with its entry in the designed contract.
 *
 * Until the phase gate `api/openapi.json` is the designed contract and is not written: the generated one
 * goes to `--output`, or to a new file in the temporary directory, and the comparison is printed, one
 * difference a line as operation, where, designed and built. `--tag` and `--operation` narrow the
 * run to one's own operations: only theirs are generated and compared, and what keeps another
 * operation out of the contract is printed as a note that does not fail the run. It exits with a
 * failure when anything compared differs, or what it generates cannot be written. At the gate the lead gives `--write`, which writes `api/openapi.json` and then the reference
 * frontend's client from it. `--client` writes only the client, from `api/openapi.json` as it stands,
 * which until the gate is the designed contract.
 *
 *     mh api generate --tag=rateLimits
 *     mh api generate --operation=blockAddress --output=/tmp/blockAddress.json
 */
#[Signature('mh:api:generate
    {--output= : Write the generated contract here; a new file in the temporary directory when not given}
    {--tag=* : Compare only the operations of this tag}
    {--operation=* : Compare only this operation}
    {--write : At the phase gate: write api/openapi.json and the reference frontend\'s client}
    {--client : Write the reference frontend\'s client from api/openapi.json as it is, and nothing else}')]
#[Description('Generate the API contract from the code and compare it with the designed one')]
final class GenerateCommand extends Command
{
    /**
     * Generate, then write or compare.
     *
     * @param  Router  $router  The application's routes.
     * @param  ContractGenerator  $generator  Writes the contract.
     * @param  ContractComparison  $comparison  Compares it with the designed one.
     * @param  ClientGenerator  $client  Writes the reference frontend's client.
     * @param  ContractFiles  $files  Where the files are.
     * @param  OperationDeclarations  $declarations  Names each route's operation.
     * @param  OperationDescriber  $describer  Names each operation's tag.
     * @param  ContractFrame  $frame  What is not an operation.
     */
    public function handle(Router $router, ContractGenerator $generator, ContractComparison $comparison, ClientGenerator $client, ContractFiles $files, OperationDeclarations $declarations, OperationDescriber $describer, ContractFrame $frame): int
    {
        if ($this->option('client') === true) {
            $written = $client->write(ContractFiles::read($files->contractPath()), $files->clientFolder());
            $this->info("Wrote the client's {$written} files under referenceFrontend/app/ApiClient from api/openapi.json.");

            return self::SUCCESS;
        }
        /** @var list<string> $tags */
        $tags = array_values((array) $this->option('tag'));
        /** @var list<string> $operations */
        $operations = array_values((array) $this->option('operation'));
        $filtered = $tags !== [] || $operations !== [];
        if ($filtered && $this->option('write') === true) {
            $this->error('--write writes the whole contract, and takes no --tag or --operation.');

            return self::FAILURE;
        }
        $routes = $router->getRoutes()->getRoutes();
        $chosen = $routes;
        if ($filtered) {
            $chosen = [];
            $others = [];
            foreach ($routes as $route) {
                $controller = $route->getControllerClass();
                $mine = $controller !== null && $declarations->isOperation($route)
                    && (in_array($describer->tagOf($controller), $tags, true) || in_array($declarations->operationId($route), $operations, true));
                if ($mine) {
                    $chosen[] = $route;
                } else {
                    $others[] = $route;
                }
            }
            $this->noteOthers($generator, $others, $frame);
        }
        try {
            $contract = ContractFiles::encode($generator->generate($chosen, $frame));
        } catch (ContractError $error) {
            $this->error('The contract cannot be written:');
            foreach ($error->problems as $problem) {
                $this->line('  '.$problem);
            }

            return self::FAILURE;
        }

        if ($this->option('write') === true) {
            file_put_contents($files->contractPath(), $contract);
            $written = $client->write(ContractFiles::decode($contract), $files->clientFolder());
            $this->info("Wrote api/openapi.json and the client's {$written} files under referenceFrontend/app/ApiClient.");

            return self::SUCCESS;
        }

        $output = $this->outputPath($files);
        if ($output === null) {
            return self::FAILURE;
        }
        file_put_contents($output, $contract);
        $this->line("Wrote the generated contract to {$output}.");

        $result = $comparison->compare(ContractFiles::read($files->contractPath()), ContractFiles::decode($contract), $tags, $operations);
        foreach ($result['differences'] as $difference) {
            $this->line($difference->line());
        }
        $count = count($result['differences']);
        $this->line("Compared {$result['compared']} operations with the designed contract: {$count} ".($count === 1 ? 'difference' : 'differences').'.');

        return $count === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Print, as a note, what keeps the operations outside the filter out of the contract.
     *
     * @param  ContractGenerator  $generator  Writes the contract.
     * @param  list<Route>  $others  The routes outside the filter.
     * @param  ContractFrame  $frame  What is not an operation.
     */
    private function noteOthers(ContractGenerator $generator, array $others, ContractFrame $frame): void
    {
        try {
            $generator->generate($others, $frame);
        } catch (ContractError $error) {
            $this->line('Note: other operations cannot be written yet, which this run does not judge:');
            foreach ($error->problems as $problem) {
                $this->line('  '.$problem);
            }
        }
    }

    /**
     * Where the generated contract goes: never over the designed or the released contract.
     *
     * @param  ContractFiles  $files  Where the contract files are.
     * @return ?string Null when the path given is refused.
     */
    private function outputPath(ContractFiles $files): ?string
    {
        $given = $this->option('output');
        if (! is_string($given) || $given === '') {
            $made = tempnam(sys_get_temp_dir(), 'openapi-');

            return $made === false ? null : $made;
        }
        $target = realpath(dirname($given)).'/'.basename($given);
        foreach ([$files->contractPath(), $files->releasedPath()] as $protected) {
            if ($target === (realpath(dirname($protected)).'/'.basename($protected))) {
                $this->error('The generated contract is not written over '.basename($protected).' here: at the phase gate, --write writes api/openapi.json.');

                return null;
            }
        }

        return $given;
    }
}
