<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Http\Resources\System\PluginInterface;
use App\Services\System\PluginInterfaces;
use App\Support\Integrations\PluginManifest;
use PHPUnit\Framework\Attributes\Group;

/**
 * The published plugin interfaces hold every interface of the code, each with the part that calls it and a summary,
 * every method and every field of every object with a summary, and the manifest's fields as its reader reads them
 * (INT-19).
 *
 * It holds a rule over the whole code, so it is in the group rules, which `mh test rules` runs for a change that adds
 * an operation, a kit component or a permission, and the nightly runs.
 */
#[Group('rules')]
final class PluginInterfacesRuleTest extends SystemTestCase
{
    public function test_every_interface_is_listed_with_its_part_and_a_summary(): void
    {
        $list = $this->app->make(PluginInterfaces::class)->read();
        $expected = array_keys(PluginInterfaces::BESIDE);
        foreach (glob(app_path('Contracts/Capabilities/*Interface.php')) ?: [] as $file) {
            $expected[] = 'App\\Contracts\\Capabilities\\'.basename($file, '.php');
        }
        $listed = array_map(static fn (PluginInterface $item): string => $item->className, $list->interfaces);

        $this->assertSame([], array_values(array_diff($expected, $listed)), 'Every interface is listed.');
        foreach ($list->interfaces as $item) {
            $this->assertArrayHasKey($item->className, PluginInterfaces::PARTS, $item->name.' has its part of the server in the one map.');
            $this->assertNotSame('', $item->summary, $item->name.' has a summary.');
            foreach ($item->methods as $method) {
                $this->assertNotSame('', $method->summary, $item->name.'::'.$method->name.' has a summary.');
            }
        }
    }

    public function test_every_object_a_method_names_is_listed_and_every_field_has_a_summary(): void
    {
        $list = $this->app->make(PluginInterfaces::class)->read();
        $objects = [];
        foreach ($list->objects as $object) {
            $objects[$object->name] = true;
            $this->assertNotSame('', $object->summary, $object->name.' has a summary.');
            foreach ($object->fields as $field) {
                $this->assertNotSame('', $field->summary, $object->name.'::$'.$field->name.' has a summary.');
            }
        }
        $this->assertCount(count($list->objects), $objects, 'Each object is listed once.');
        foreach ($list->interfaces as $item) {
            foreach ($item->methods as $method) {
                foreach ([...$method->takes, ...$method->answers] as $name) {
                    $this->assertArrayHasKey($name, $objects, $item->name.'::'.$method->name.' names '.$name.', which is listed.');
                }
            }
        }
    }

    public function test_the_manifests_fields_are_those_its_reader_reads(): void
    {
        $source = (string) file_get_contents(app_path('Support/Integrations/PluginManifest.php'));
        preg_match_all('/\$data\[\'(\w+)\'\]|\$data, \'(\w+)\'/', $source, $matches);
        $read = array_unique(array_filter([...$matches[1], ...$matches[2]]));

        $this->assertSame([], array_values(array_diff($read, array_keys(PluginManifest::FIELDS))), 'Every field the reader reads is published.');
        foreach (array_keys(PluginManifest::FIELDS) as $field) {
            $this->assertStringContainsString("'".$field."'", $source, $field.' is a field the reader reads.');
        }
    }
}
