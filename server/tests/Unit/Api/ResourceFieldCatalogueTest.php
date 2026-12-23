<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Enums\EnvironmentName;
use App\Http\Resources\Reference;
use App\Support\Api\Page;
use App\Support\Api\ResourceFieldCatalogue;
use App\Support\Database\RuntimeEnvironment;
use Tests\TestCase;
use Tests\TestRun;

/**
 * The built catalogue of resource fields is what the code computes, read in production and ignored in
 * development.
 */
final class ResourceFieldCatalogueTest extends TestCase
{
    private string $file = '';

    private string $handMade = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->file = ResourceFieldCatalogue::fileOf($this->app);
        $this->handMade = (string) tempnam(sys_get_temp_dir(), 'catalogues');
    }

    #[\Override]
    protected function tearDown(): void
    {
        @unlink($this->file);
        @unlink($this->handMade);
        parent::tearDown();
    }

    public function test_the_built_file_is_what_the_code_computes(): void
    {
        $this->swap(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Production, 'production'));

        [$exit] = $this->runCommand('mh:catalogues:cache');

        $this->assertSame(0, $exit);
        $this->assertStringStartsWith(TestRun::current()->temporaryDirectory.'/', $this->file, 'Built in the run\'s own cache folder.');
        $this->assertSame([ResourceFieldCatalogue::KEY => (new ResourceFieldCatalogue)->compute(ResourceFieldCatalogue::resourceClasses())], require $this->file);
    }

    public function test_clear_removes_the_file(): void
    {
        file_put_contents($this->file, "<?php\n\nreturn [];\n");

        [$exit] = $this->runCommand('mh:catalogues:clear');

        $this->assertSame(0, $exit);
        $this->assertFileDoesNotExist($this->file);
    }

    public function test_the_command_writes_nothing_in_development(): void
    {
        [$exit, $printed] = $this->runCommand('mh:catalogues:cache');

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('read from the code here', $printed);
        $this->assertFileDoesNotExist($this->file);
    }

    public function test_production_reads_the_file(): void
    {
        [$field, $changed] = $this->writeChangedPlan();

        $plan = ResourceFieldCatalogue::load(new RuntimeEnvironment(EnvironmentName::Production, 'production'), $this->handMade)->of(Reference::class)[$field];

        $this->assertSame($changed, $plan->readAlone, 'The plan changed by hand is the one answered.');
    }

    public function test_the_plans_are_read_from_the_code_where_the_file_is_absent_or_does_not_hold_the_class(): void
    {
        $this->writeChangedPlan();
        $production = new RuntimeEnvironment(EnvironmentName::Production, 'production');
        $fromCode = new ResourceFieldCatalogue;

        $this->assertEquals($fromCode->of(Reference::class), ResourceFieldCatalogue::load($production, $this->handMade.'.absent')->of(Reference::class));
        $this->assertEquals($fromCode->of(Page::class), ResourceFieldCatalogue::load($production, $this->handMade)->of(Page::class));
    }

    public function test_a_file_present_in_development_is_ignored(): void
    {
        [$field] = $this->writeChangedPlan();

        foreach ([EnvironmentName::Local, EnvironmentName::Testing] as $environment) {
            $plan = ResourceFieldCatalogue::load(new RuntimeEnvironment($environment), $this->handMade)->of(Reference::class)[$field];

            $this->assertEquals((new ResourceFieldCatalogue)->of(Reference::class)[$field], $plan, "{$environment->value}: read from the code.");
        }
    }

    /**
     * Write, by hand, a compiled file that holds one class, a mention, with its first field's mark turned
     * over.
     *
     * @return array{0: string, 1: bool} The field, and the mark the file gives it.
     */
    private function writeChangedPlan(): array
    {
        $plans = (new ResourceFieldCatalogue)->compute([Reference::class]);
        $field = (string) array_key_first($plans[Reference::class]);
        $changed = ! $plans[Reference::class][$field]['readAlone'];
        $plans[Reference::class][$field]['readAlone'] = $changed;
        file_put_contents($this->handMade, "<?php\n\nreturn ".var_export([ResourceFieldCatalogue::KEY => $plans], true).";\n");

        return [$field, $changed];
    }
}
