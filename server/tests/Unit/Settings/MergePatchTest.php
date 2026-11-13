<?php

declare(strict_types=1);

namespace Tests\Unit\Settings;

use App\Support\Settings\MergePatch;
use App\Support\Settings\SettingValues;
use PHPUnit\Framework\TestCase;

/**
 * A structured setting is changed in place as JSON Merge Patch has it (RFC 7396), on JSON as sent, with
 * objects kept apart from lists.
 */
final class MergePatchTest extends TestCase
{
    public function test_a_named_part_is_replaced_a_null_part_removed_and_the_rest_kept(): void
    {
        $this->assertSame('{"name":"new","keep":true,"added":[1,2]}', $this->merge('{"name":"old","keep":true,"drop":1}', '{"name":"new","drop":null,"added":[1,2]}'));
    }

    public function test_an_object_in_both_is_changed_the_same_way_inside(): void
    {
        $this->assertSame('{"outer":{"a":1,"b":3,"c":4},"other":"x"}', $this->merge('{"outer":{"a":1,"b":2},"other":"x"}', '{"outer":{"b":3,"c":4}}'));
    }

    public function test_an_object_replaces_a_part_that_was_not_one_and_a_list_is_replaced_whole(): void
    {
        $this->assertSame('{"part":{"a":1}}', $this->merge('{"part":"text"}', '{"part":{"a":1,"b":null}}'));
        $this->assertSame('{"a":1}', $this->merge('[1,2,3]', '{"a":1}'));
        $this->assertSame('{"list":[9]}', $this->merge('{"list":[1,2]}', '{"list":[9]}'));
    }

    public function test_an_empty_patch_changes_nothing(): void
    {
        $this->assertSame('{"a":1}', $this->merge('{"a":1}', '{}'));
    }

    public function test_an_object_keyed_by_numbers_is_changed_inside_as_the_object_it_is(): void
    {
        $this->assertSame('{"0":6,"1":7}', $this->merge('{"0":5,"1":7}', '{"0":6}'));
        $this->assertSame('{"bands":{"0":{"below":13,"name":"young"},"1":{"below":18}}}', $this->merge('{"bands":{"0":{"below":12,"name":"young"},"1":{"below":18}}}', '{"bands":{"0":{"below":13}}}'));
    }

    public function test_an_empty_nested_object_changes_nothing_inside_and_makes_an_object_where_there_was_none(): void
    {
        $this->assertSame('{"outer":{"a":1}}', $this->merge('{"outer":{"a":1}}', '{"outer":{}}'));
        $this->assertSame('{"outer":{}}', $this->merge('{"outer":[1,2]}', '{"outer":{}}'));
    }

    /**
     * A value with a patch applied, both given and answered as JSON text.
     *
     * @param  string  $value  The value now.
     * @param  string  $patch  The patch.
     */
    private function merge(string $value, string $patch): string
    {
        $changes = SettingValues::tree($patch);
        $this->assertInstanceOf(\stdClass::class, $changes);

        return SettingValues::encodeTree(MergePatch::apply(SettingValues::tree($value), $changes));
    }
}
