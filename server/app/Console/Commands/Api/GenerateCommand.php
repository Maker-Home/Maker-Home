<?php

declare(strict_types=1);

namespace App\Console\Commands\Api;

use App\Services\Contract\ClientGenerator;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Services\Contract\DeclaredTypes;
use App\Services\Contract\PermissionCatalogue;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\RecordTag;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Routing\Router;

/**
 * `mh api generate`: write the API contract, `api/openapi.json`, from the code's routes, form requests and
 * resource classes, and then the reference frontend's client, `referenceFrontend/app/ApiClient`, from
 * that contract (docs/design.md API-1, R45), and the map of the records the reads answer,
 * `server/bootstrap/recordResources.php`, which the version tags read so that no request reads the routes
 * ({@see RecordTag}), and the two enums of the permissions the operations declare,
 * `server/app/Enums/Catalogue/Permission.php` and `PermissionResource.php` ({@see PermissionCatalogue}),
 * written from the list the generator works out and never from the enum the process loaded. All are committed, and none is edited by hand: a change is made in the code and the
 * command is run again. The same code always writes the same bytes, so a
 * second run changes nothing.
 *
 * Nothing is written unless both the contract and the client were built: each thing the code does not
 * declare, or that the client cannot carry, is printed, and the command fails. Each file is written
 * under a name of its own beside its place, and only once every one is written are they renamed into
 * place, so a file that cannot be written leaves every file as it was. A rename that fails after others
 * succeeded is said, with each file in place and each not, and the command fails. It takes no option:
 * the test that the committed files are what this command writes is the check that writes nothing.
 *
 *     mh api generate
 */
#[Signature('mh:api:generate')]
#[Description('Write the API contract from the code, and the reference frontend\'s client from the contract')]
final class GenerateCommand extends Command
{
    /**
     * Generate the contract and its client, then write both.
     *
     * @param  Router  $router  The application's routes.
     * @param  ContractGenerator  $generator  Writes the contract.
     * @param  ClientGenerator  $client  Writes the reference frontend's client.
     * @param  ContractFiles  $files  Where the files are.
     * @param  ContractFrame  $frame  What is not an operation.
     * @param  OperationDeclarations  $declarations  Says which route is an operation, for the map of the records the reads answer.
     * @param  DeclaredTypes  $types  Reads the item of a page a list's controller declares, for that map.
     * @param  PermissionCatalogue  $permissions  Writes the two enums of the permissions.
     */
    public function handle(Router $router, ContractGenerator $generator, ClientGenerator $client, ContractFiles $files, ContractFrame $frame, OperationDeclarations $declarations, DeclaredTypes $types, PermissionCatalogue $permissions): int
    {
        try {
            $contract = ContractFiles::encode($generator->generate($router->getRoutes()->getRoutes(), $frame));
            $operations = $generator->operationsOf($router->getRoutes()->getRoutes());
            $enums = [
                $files->enumsFolder().'/Permission.php' => $permissions->permissionText($operations),
                $files->enumsFolder().'/PermissionResource.php' => $permissions->resourceText($operations),
            ];
        } catch (ContractError $error) {
            return $this->nothingWritten('The contract cannot be written, and nothing was:', $error->problems);
        }
        try {
            $clientFiles = $client->files(ContractFiles::decode($contract));
        } catch (\LogicException $error) {
            return $this->nothingWritten('The client cannot be written from the contract, and nothing was:', [$error->getMessage()]);
        }
        $folder = $files->clientFolder();
        if (! is_dir($folder) && ! mkdir($folder, 0o775, true) && ! is_dir($folder)) {
            return $this->nothingWritten('The client cannot be written, and nothing was:', ["The folder {$folder} cannot be created."]);
        }
        $writes = [$files->contractPath() => $contract, $files->recordResourcesPath() => RecordTag::encodeResources(RecordTag::getResources($router->getRoutes()->getRoutes(), $declarations, $types))];
        foreach ($clientFiles as $name => $text) {
            $writes[$folder.'/'.$name] = $text;
        }
        $writes = [...$writes, ...$enums];
        $staged = $this->stage($writes);
        if (is_string($staged)) {
            return $this->nothingWritten('The files cannot be written, and nothing was:', [$staged]);
        }
        $unplaced = $this->place($staged);
        if ($unplaced !== []) {
            $this->error('Not every file could be put in place:');
            foreach ($staged as $path) {
                $this->line(in_array($path, $unplaced, true) ? "  Not in place: {$path}" : "  In place: {$path}");
            }
            $this->line('  Run mh api generate again once the files that are not in place can be written.');

            return self::FAILURE;
        }
        foreach (glob($folder.'/*.php') ?: [] as $existing) {
            if (! isset($clientFiles[basename($existing)])) {
                unlink($existing);
            }
        }
        $written = count($clientFiles);
        $this->info("Wrote api/openapi.json and the client's {$written} files under referenceFrontend/app/ApiClient, server/bootstrap/recordResources.php and the two enums of the permissions.");

        return self::SUCCESS;
    }

    /**
     * Rename each written file into its place, and take away the temporary file of each that cannot be.
     *
     * @param  array<string, string>  $staged  Each temporary path to the path it becomes.
     * @return list<string> The paths not put in place; none when every one was.
     */
    private function place(array $staged): array
    {
        $unplaced = [];
        foreach ($staged as $temporary => $path) {
            if (! @rename($temporary, $path)) {
                $unplaced[] = $path;
                @unlink($temporary);
            }
        }

        return $unplaced;
    }

    /**
     * Write each file under a temporary name beside its place; on a failure, take back every one written.
     *
     * @param  array<string, string>  $writes  Each file's bytes, by its path.
     * @return array<string, string>|string Each temporary path to the path it becomes; or what failed.
     */
    private function stage(array $writes): array|string
    {
        $staged = [];
        $suffix = '.'.bin2hex(random_bytes(6)).'.writing';
        foreach ($writes as $path => $bytes) {
            $temporary = $path.$suffix;
            if (@file_put_contents($temporary, $bytes) !== strlen($bytes)) {
                foreach (array_keys($staged) as $written) {
                    unlink($written);
                }
                if (is_file($temporary)) {
                    unlink($temporary);
                }

                return "{$path} cannot be written.";
            }
            $staged[$temporary] = $path;
        }

        return $staged;
    }

    /**
     * Print why nothing was written, and fail.
     *
     * @param  string  $heading  What could not be written.
     * @param  list<string>  $problems  Each reason.
     */
    private function nothingWritten(string $heading, array $problems): int
    {
        $this->error($heading);
        foreach ($problems as $problem) {
            $this->line('  '.$problem);
        }

        return self::FAILURE;
    }
}
