<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\Reauthentication;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckReauthentication;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Services\Contract\BreakingChanges;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Support\Api\OperationDeclarations;
use App\Support\Contract\ContractFrame;
use App\Support\Permissions\PermissionFacts;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\Bad\ReturnsArray;
use Tests\Unit\Contract\Samples\People\ReadOmittedSketch;
use Tests\Unit\Contract\Samples\SampleSketches;
use Tests\Unit\Contract\Samples\SketchAnswer;

/**
 * `mh api generate` takes no option, writes the contract from the code and the client from the contract,
 * the same bytes each time, and writes nothing unless both were built and every file could be written; `mh api release` refuses without
 * its confirmation and a contract that is not committed, and otherwise releases the committed bytes, which is how a
 * protection made weaker is accepted.
 * Every command runs against a folder of its own that stands for the repository, with the samples as the
 * routes.
 */
final class ContractCommandsTest extends TestCase
{
    private ContractFiles $files;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $root = sys_get_temp_dir().'/contractRoot-'.bin2hex(random_bytes(6));
        mkdir($root.'/api', 0o777, true);
        mkdir($root.'/referenceFrontend/app', 0o777, true);
        mkdir($root.'/server/bootstrap', 0o777, true);
        mkdir($root.'/server/app/Enums/Catalogue', 0o777, true);
        $this->files = new ContractFiles($root);
        $this->app->instance(ContractFiles::class, $this->files);
        $this->app->instance(ContractFrame::class, SampleSketches::frame());
        // The samples are every route the command sees, so the facts of the permissions are theirs: none.
        $this->app->instance(PermissionFacts::class, new PermissionFacts([], [], [], [], [], [], [], [], [], [], [], []));
        $this->app->make(Router::class)->setRoutes(new RouteCollection);
        SampleSketches::register($this->app);
    }

    public function test_generate_writes_the_contract_and_then_its_client(): void
    {
        [$exitCode, $printed] = $this->runCommand('mh:api:generate');

        $this->assertSame(0, $exitCode, $printed);
        $this->assertStringContainsString('Wrote api/openapi.json and the client\'s', $printed);
        $this->assertSame($this->generated(), file_get_contents($this->files->contractPath()));
        $this->assertFileExists($this->files->clientFolder().'/ApiClient.php');
        $this->assertFileExists($this->files->clientFolder().'/SketchAnswer.php', 'The client of the contract just written.');
        $this->assertStringContainsString(var_export(SketchAnswer::class, true).' => null,', (string) file_get_contents($this->files->recordAnswersPath()), 'The map of the records the reads answer.');
    }

    public function test_generate_a_second_time_changes_nothing(): void
    {
        $this->runCommand('mh:api:generate');
        $first = $this->written();

        [$exitCode, $printed] = $this->runCommand('mh:api:generate');

        $this->assertSame(0, $exitCode, $printed);
        $this->assertSame($first, $this->written());
    }

    public function test_generate_writes_nothing_when_an_operation_declares_too_little(): void
    {
        file_put_contents($this->files->contractPath(), "{}\n");
        Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->get('/badArrays', ReturnsArray::class)->middleware([
            CheckPermission::public(),
            RateLimit::using(RateLimitClass::PublicReading),
            CheckReauthentication::using(Reauthentication::None),
            CheckScope::none(),
        ]);

        [$exitCode, $printed] = $this->runCommand('mh:api:generate');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('The contract cannot be written, and nothing was:', $printed);
        $this->assertStringContainsString('ReturnsArray::__invoke is array, which an operation cannot answer', $printed);
        $this->assertSame("{}\n", file_get_contents($this->files->contractPath()));
        $this->assertDirectoryDoesNotExist($this->files->clientFolder());
    }

    public function test_generate_declares_no_option_and_refuses_the_ones_it_once_had(): void
    {
        $command = $this->app->make(Kernel::class)->all()['mh:api:generate'];
        $application = $command->getApplication();
        $this->assertNotNull($application);

        $this->assertSame([], array_values(array_diff(array_keys($command->getDefinition()->getOptions()), array_keys($application->getDefinition()->getOptions()))));
        foreach (['--write', '--client', '--tag'] as $option) {
            [$exitCode, $printed] = $this->runCommand('mh:api:generate', [$option => true]);

            $this->assertSame(1, $exitCode, $option);
            $this->assertStringContainsString("The \"{$option}\" option does not exist.", $printed);
            $this->assertFileDoesNotExist($this->files->contractPath(), $option);
        }
    }

    public function test_generate_writes_nothing_when_the_client_cannot_be_built_from_the_contract(): void
    {
        file_put_contents($this->files->contractPath(), "{}\n");
        Route::prefix('api/v1')->middleware(OperationDeclarations::GROUP)->get('/omittedSketches', ReadOmittedSketch::class)->middleware([
            CheckPermission::public(),
            RateLimit::using(RateLimitClass::PublicReading),
            CheckReauthentication::using(Reauthentication::None),
            CheckScope::none(),
        ]);

        [$exitCode, $printed] = $this->runCommand('mh:api:generate');

        $this->assertSame(1, $exitCode, $printed);
        $this->assertStringContainsString('The client cannot be written from the contract, and nothing was:', $printed);
        $this->assertStringContainsString('Omitted', $printed);
        $this->assertSame("{}\n", file_get_contents($this->files->contractPath()));
        $this->assertDirectoryDoesNotExist($this->files->clientFolder());
    }

    public function test_generate_leaves_every_file_as_it_was_when_one_cannot_be_written(): void
    {
        $this->runCommand('mh:api:generate');
        $before = $this->written();
        file_put_contents($this->files->contractPath(), "{}\n");
        $before['api/openapi.json'] = "{}\n";
        chmod($this->files->clientFolder(), 0o555);
        try {
            [$exitCode, $printed] = $this->runCommand('mh:api:generate');
        } finally {
            chmod($this->files->clientFolder(), 0o775);
        }

        $this->assertSame(1, $exitCode, $printed);
        $this->assertStringContainsString('The files cannot be written, and nothing was:', $printed);
        $this->assertSame($before, $this->written());
        $this->assertSame([], [...glob(dirname($this->files->contractPath()).'/*.writing') ?: [], ...glob($this->files->clientFolder().'/*.writing') ?: []]);
    }

    public function test_generate_fails_and_says_which_files_are_in_place_when_one_cannot_be_put_in_place(): void
    {
        mkdir($this->files->clientFolder().'/SketchAnswer.php/held', 0o777, true);

        [$exitCode, $printed] = $this->runCommand('mh:api:generate');

        $this->assertSame(1, $exitCode, $printed);
        $this->assertStringContainsString('Not every file could be put in place:', $printed);
        $this->assertStringContainsString('In place: '.$this->files->contractPath(), $printed);
        $this->assertStringContainsString('Not in place: '.$this->files->clientFolder().'/SketchAnswer.php', $printed);
        $this->assertStringNotContainsString('Wrote api/openapi.json', $printed);
        $this->assertSame([], [...glob(dirname($this->files->contractPath()).'/*.writing') ?: [], ...glob($this->files->clientFolder().'/*.writing') ?: []]);
    }

    public function test_release_fails_when_the_released_file_cannot_be_written(): void
    {
        $this->runCommand('mh:api:generate');
        mkdir($this->files->releasedPath().'/held', 0o777, true);

        [$exitCode, $printed] = $this->runCommand('mh:api:release', ['--confirm' => true]);

        $this->assertSame(1, $exitCode, $printed);
        $this->assertStringContainsString('api/openapi.released.json cannot be written, and the contract was not released', $printed);
        $this->assertStringNotContainsString('Released the contract', $printed);
    }

    public function test_release_refuses_without_its_confirmation_and_a_contract_that_is_not_committed(): void
    {
        [$exitCode, $printed] = $this->runCommand('mh:api:release');
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('give --confirm', $printed);

        file_put_contents($this->files->contractPath(), "{}\n");
        [$exitCode, $printed] = $this->runCommand('mh:api:release', ['--confirm' => true]);
        $this->assertSame(1, $exitCode, 'The committed contract is not what the code generates.');
        $this->assertStringContainsString('is not what the code generates: write it with mh api generate', $printed);
        $this->assertFileDoesNotExist($this->files->releasedPath());
    }

    public function test_release_copies_the_committed_contract_once_it_is_what_the_code_generates(): void
    {
        $this->runCommand('mh:api:generate');

        [$exitCode, $printed] = $this->runCommand('mh:api:release', ['--confirm' => true]);

        $this->assertSame(0, $exitCode, $printed);
        $this->assertStringContainsString('This is the first release: set ContractFiles::RELEASED to true', $printed);
        $this->assertSame(file_get_contents($this->files->contractPath()), file_get_contents($this->files->releasedPath()));
        $this->assertSame($this->generated(), file_get_contents($this->files->releasedPath()));
    }

    public function test_release_refuses_a_contract_that_would_break_a_client_of_the_one_released_before(): void
    {
        $this->runCommand('mh:api:generate');
        $released = ContractFiles::decode($this->generated());
        $paths = $released['paths'];
        $this->assertIsArray($paths);
        $paths['/api/v1/retiredSketches'] = $paths['/api/v1/sketches'];
        $released['paths'] = $paths;
        file_put_contents($this->files->releasedPath(), ContractFiles::encode($released));

        [$exitCode, $printed] = $this->runCommand('mh:api:release', ['--confirm' => true]);

        $this->assertSame(1, $exitCode, $printed);
        $this->assertStringContainsString('would break a client of the one released before, and was not released', $printed);
        $this->assertStringContainsString('removed  listSketches (GET /api/v1/retiredSketches)  operation', $printed);
        $this->assertSame(ContractFiles::encode($released), file_get_contents($this->files->releasedPath()));
    }

    public function test_release_accepts_a_protection_made_weaker_and_the_check_then_finds_none(): void
    {
        $this->files = new ContractFiles(dirname($this->files->contractPath(), 2), released: true);
        $this->app->instance(ContractFiles::class, $this->files);
        $this->runCommand('mh:api:generate');
        $released = ContractFiles::decode($this->generated());
        $paths = $released['paths'];
        $this->assertIsArray($paths);
        $paths['/api/v1/sketches']['get']['x-reauthentication'] = 'recent';
        $released['paths'] = $paths;
        file_put_contents($this->files->releasedPath(), ContractFiles::encode($released));
        $check = $this->app->make(BreakingChanges::class);
        $this->assertCount(1, $check->loosened($released, ContractFiles::decode($this->generated())), 'The check fails the loosening before the release.');

        [$exitCode, $printed] = $this->runCommand('mh:api:release', ['--confirm' => true]);

        $this->assertSame(0, $exitCode, $printed);
        $this->assertStringContainsString('looser  listSketches (GET /api/v1/sketches)  x-reauthentication  released "recent"  generated "none"', $printed);
        $this->assertSame($this->generated(), file_get_contents($this->files->releasedPath()));
        $this->assertSame([], $check->loosened(ContractFiles::read($this->files->releasedPath()), ContractFiles::decode($this->generated())));
    }

    public function test_release_refuses_once_a_release_is_recorded_and_its_file_is_missing(): void
    {
        $this->files = new ContractFiles(dirname($this->files->contractPath(), 2), released: true);
        $this->app->instance(ContractFiles::class, $this->files);
        $this->runCommand('mh:api:generate');

        [$exitCode, $printed] = $this->runCommand('mh:api:release', ['--confirm' => true]);

        $this->assertSame(1, $exitCode, $printed);
        $this->assertStringContainsString('ContractFiles::RELEASED records a release, and api/openapi.released.json is missing', $printed);
        $this->assertFileDoesNotExist($this->files->releasedPath());
    }

    public function test_release_after_a_release_holds_no_reminder_and_keeps_what_it_was_held_to(): void
    {
        $this->files = new ContractFiles(dirname($this->files->contractPath(), 2), released: true);
        $this->app->instance(ContractFiles::class, $this->files);
        $this->runCommand('mh:api:generate');
        file_put_contents($this->files->releasedPath(), $this->generated());

        [$exitCode, $printed] = $this->runCommand('mh:api:release', ['--confirm' => true]);

        $this->assertSame(0, $exitCode, $printed);
        $this->assertStringNotContainsString('first release', $printed);
        $this->assertSame($this->generated(), file_get_contents($this->files->releasedPath()));
    }

    /**
     * The samples' contract as the generator writes it.
     */
    private function generated(): string
    {
        return ContractFiles::encode($this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), SampleSketches::frame()));
    }

    /**
     * Every file the command writes, by its path under the folder, with its bytes.
     *
     * @return array<string, string>
     */
    private function written(): array
    {
        $files = ['api/openapi.json' => (string) file_get_contents($this->files->contractPath()), 'server/bootstrap/recordAnswers.php' => (string) file_get_contents($this->files->recordAnswersPath())];
        foreach (glob($this->files->clientFolder().'/*.php') ?: [] as $path) {
            $files['client/'.basename($path)] = (string) file_get_contents($path);
        }
        ksort($files, SORT_STRING);

        return $files;
    }
}
