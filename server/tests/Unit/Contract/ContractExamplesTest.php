<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use App\Services\Contract\ContractFiles;
use App\Services\Contract\ContractGenerator;
use App\Services\Contract\SchemaValidator;
use App\Support\Contract\ContractFrame;
use Illuminate\Routing\Router;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\Unit\Contract\Samples\SampleSketches;

/**
 * The samples the contract shows are bodies its schemas take (docs/design.md API-9, API-1): every
 * example the code declares, on a form request, a resource class or the frame, passes the schema it is
 * written on, and holds placeholder values only.
 *
 * It holds a rule over the whole contract or the whole code, so it is in the group rules, which `mh test rules`
 * runs before every change is landed.
 */
#[Group('rules')]
final class ContractExamplesTest extends TestCase
{
    public function test_every_example_is_a_body_its_schema_takes_and_holds_placeholders_only(): void
    {
        $contract = ContractFiles::decode(ContractFiles::encode($this->app->make(ContractGenerator::class)->generate($this->app->make(Router::class)->getRoutes()->getRoutes(), new ContractFrame)));
        /** @var array<string, array<string, mixed>> $schemas */
        $schemas = $contract['components']['schemas'];
        $validator = $this->app->make(SchemaValidator::class);
        $checked = 0;
        foreach ($schemas as $name => $schema) {
            foreach (is_array($schema['examples'] ?? null) ? $schema['examples'] : [] as $example) {
                $json = json_encode($example, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                /** @var \stdClass|array<mixed>|scalar|null $sent */
                $sent = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
                $this->assertSame([], $validator->problems($sent, ['$ref' => '#/components/schemas/'.$name], $schemas), "The example of {$name}.");
                preg_match_all('#(?:https?://|@)([A-Za-z0-9.-]+)#', $json, $hosts);
                foreach ($hosts[1] as $host) {
                    $this->assertMatchesRegularExpression('/(^|\.)example\.org$/', $host, "The example of {$name} names a host that is a placeholder.");
                }
                $checked++;
            }
        }

        $this->assertGreaterThanOrEqual(14, $checked);
    }

    public function test_a_resource_class_and_a_form_request_write_the_example_they_declare(): void
    {
        $contract = ContractFiles::decode(ContractFiles::encode($this->app->make(ContractGenerator::class)->generate(SampleSketches::register($this->app), SampleSketches::frame(), everyWebhook: false)));

        $this->assertSame([['id' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'etag' => '"rbb450e632a14c731541148d414705f0d"', 'name' => 'Example Person']], $contract['components']['schemas']['sketchOwner']['examples'] ?? null);
        $this->assertSame([['title' => 'A sketch', 'type' => 'draft', 'shared' => true]], $contract['components']['schemas']['makeSketchRequest']['examples'] ?? null);
    }
}
