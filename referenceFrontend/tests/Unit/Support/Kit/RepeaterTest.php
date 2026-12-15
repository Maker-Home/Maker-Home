<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Kit;

use App\Support\Kit\Repeater;
use PHPUnit\Framework\TestCase;

/**
 * The kit's list of like rows with script off (App\Support\Kit\Repeater): a press of Add or Remove read
 * from the field it sends, a list inside a row of another (a group's items) by its
 * dotted name.
 */
final class RepeaterTest extends TestCase
{
    public function test_add_then_add_inside_the_new_row_names_the_inner_row_by_both_places(): void
    {
        $sent = ['groups' => [0 => ['name' => 'First', 'items' => [0 => ['itemId' => 'a']]]]];

        $withGroup = Repeater::changed($sent, 'add groups');
        $this->assertIsArray($withGroup);
        $withItem = Repeater::changed($withGroup, 'add groups.1.items');
        $withAnother = Repeater::changed(is_array($withItem) ? $withItem : [], 'add groups.1.items');

        $this->assertSame([0 => [], 1 => []], $withAnother['groups'][1]['items'] ?? null, 'The new group\'s first item is groups[1][items][0], its second groups[1][items][1].');
        $this->assertSame([0 => ['itemId' => 'a']], $withAnother['groups'][0]['items'] ?? null, 'The first group\'s items are kept.');
    }

    public function test_remove_inside_a_row_takes_that_row_alone(): void
    {
        $sent = ['groups' => [0 => ['items' => [0 => ['itemId' => 'a'], 1 => ['itemId' => 'b']]]]];

        $this->assertSame(['groups' => [0 => ['items' => [0 => ['itemId' => 'a']]]]], Repeater::changed($sent, 'remove groups.0.items 1'));
        $this->assertNull(Repeater::changed($sent, 'add groups.x.items'), 'A name that is no list is no press.');
    }
}
