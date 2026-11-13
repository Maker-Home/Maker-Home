<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Support\Contract\ContractFrame;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\Router;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\SampleSketches;

/**
 * `mh api generate` writes the generated contract beside the designed one and prints the comparison, and
 * at the gate writes the contract and the client; `mh api release` refuses without its confirmation and
 * a contract that is not committed, and otherwise releases the committed bytes. Every command runs
 * against a copy of the repository's contract in a folder of its own, with the samples as the routes.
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
        copy(dirname(base_path()).'/api/openapi.json', $root.'/api/openapi.json');
        $this->files = new ContractFiles($root);
        $this->app->instance(ContractFiles::class, $this->files);
        $this->app->instance(ContractFrame::class, SampleSketches::frame());
        $this->app->make(Router::class)->setRoutes(new RouteCollection);
        SampleSketches::register($this->app);
    }

    public function test_generate_writes_the_contract_where_it_is_told_and_compares_what_is_asked(): void
    {
        $output = sys_get_temp_dir().'/openapi-'.bin2hex(random_bytes(6)).'.json';

        [$exitCode, $printed] = $this->runCommand('mh:api:generate', ['--output' => $output, '--tag' => ['noSuchTag']]);

        $this->assertSame(0, $exitCode, $printed);
        $this->assertStringContainsString('Compared 0 operations with the designed contract: 0 differences.', $printed);
        $this->assertSame('3.1.0', ContractFiles::read($output)['openapi']);
        $this->assertStringContainsString('"paths": {}', (string) file_get_contents($output), 'Only the operations of the tag asked for are generated.');
    }

    public function test_generate_compares_only_the_operations_asked_for(): void
    {
        $output = sys_get_temp_dir().'/openapi-'.bin2hex(random_bytes(6)).'.json';

        [$exitCode, $printed] = $this->runCommand('mh:api:generate', ['--output' => $output, '--operation' => ['readSketch']]);

        $this->assertSame(1, $exitCode, 'The designed contract has no sketches.');
        $this->assertStringContainsString('readSketch (GET /api/v1/sketches/{sketchId})  operation  designed (none)', $printed);
        $this->assertStringContainsString('Compared 1 operations with the designed contract: 1 difference.', $printed);
        $this->assertSame(['/api/v1/sketches/{sketchId}'], array_keys(ContractFiles::read($output)['paths']));
    }

    public function test_generate_never_writes_over_the_designed_contract(): void
    {
        $before = (string) file_get_contents($this->files->contractPath());

        [$exitCode, $printed] = $this->runCommand('mh:api:generate', ['--output' => $this->files->contractPath()]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('is not written over openapi.json', $printed);
        $this->assertSame($before, file_get_contents($this->files->contractPath()));
    }

    public function test_write_writes_the_contract_and_its_client(): void
    {
        [$exitCode, $printed] = $this->runCommand('mh:api:generate', ['--write' => true]);

        $this->assertSame(0, $exitCode, $printed);
        $this->assertSame($this->generated(), file_get_contents($this->files->contractPath()));
        $this->assertFileExists($this->files->clientFolder().'/ApiClient.php');
        $this->assertFileExists($this->files->clientFolder().'/SketchAnswer.php', 'The client of the contract just written.');
    }

    public function test_client_writes_the_client_alone_from_the_contract_as_it_stands(): void
    {
        $before = (string) file_get_contents($this->files->contractPath());

        [$exitCode, $printed] = $this->runCommand('mh:api:generate', ['--client' => true]);

        $this->assertSame(0, $exitCode, $printed);
        $this->assertSame($before, file_get_contents($this->files->contractPath()));
        $this->assertFileExists($this->files->clientFolder().'/ApiClient.php');
        $this->assertFileDoesNotExist($this->files->clientFolder().'/SketchAnswer.php', 'From the contract as it stands, not from the code.');
    }

    public function test_release_refuses_without_its_confirmation_and_a_contract_that_is_not_committed(): void
    {
        [$exitCode, $printed] = $this->runCommand('mh:api:release');
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('give --confirm', $printed);

        [$exitCode, $printed] = $this->runCommand('mh:api:release', ['--confirm' => true]);
        $this->assertSame(1, $exitCode, 'The contract is the designed one, not what the code generates.');
        $this->assertStringContainsString('is not what the code generates', $printed);
        $this->assertFileDoesNotExist($this->files->releasedPath());
    }

    public function test_release_copies_the_committed_contract_once_it_is_what_the_code_generates(): void
    {
        $this->runCommand('mh:api:generate', ['--write' => true]);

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
}
