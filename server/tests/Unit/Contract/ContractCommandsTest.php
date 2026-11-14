<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\RateLimitClass;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\RateLimit;
use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Support\Api\OperationDeclarations;
use App\Support\Contract\ContractFrame;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\Bad\ReturnsArray;
use Tests\Unit\Contract\Samples\SampleSketches;

/**
 * `mh api generate` writes the contract from the code and the client from the contract, the same bytes
 * each time, and writes nothing when the code does not declare enough; `mh api release` refuses without
 * its confirmation and a contract that is not committed, and otherwise releases the committed bytes.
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
        $this->files = new ContractFiles($root);
        $this->app->instance(ContractFiles::class, $this->files);
        $this->app->instance(ContractFrame::class, SampleSketches::frame());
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
            CheckFreshProof::using(FreshProof::None),
            CheckScope::none(),
        ]);

        [$exitCode, $printed] = $this->runCommand('mh:api:generate');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('The contract cannot be written, and nothing was:', $printed);
        $this->assertStringContainsString('ReturnsArray::__invoke is array, which an operation cannot answer', $printed);
        $this->assertSame("{}\n", file_get_contents($this->files->contractPath()));
        $this->assertDirectoryDoesNotExist($this->files->clientFolder());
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
        $this->assertSame(file_get_contents($this->files->contractPath()), file_get_contents($this->files->releasedPath()));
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
        $files = ['api/openapi.json' => (string) file_get_contents($this->files->contractPath())];
        foreach (glob($this->files->clientFolder().'/*.php') ?: [] as $path) {
            $files['client/'.basename($path)] = (string) file_get_contents($path);
        }
        ksort($files, SORT_STRING);

        return $files;
    }
}
