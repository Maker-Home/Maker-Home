<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Kit;

use App\Support\Kit\Repeater;
use PHPUnit\Framework\TestCase;

/**
 * The kit's list of like rows with script off (App\Support\Kit\Repeater): a press of Add or Remove read
 * from the field it sends, a list inside a row of another (a meeting's areas, docs/design.md EVT-25) by its
 * dotted name.
 */
final class RepeaterTest extends TestCase
{
    public function test_add_then_add_inside_the_new_row_names_the_inner_row_by_both_places(): void
    {
        $sent = ['meetings' => [0 => ['startsAt' => '2030-05-04T18:00', 'areas' => [0 => ['areaId' => 'a']]]]];

        $withMeeting = Repeater::changed($sent, 'add meetings');
        $this->assertIsArray($withMeeting);
        $withArea = Repeater::changed($withMeeting, 'add meetings.1.areas');
        $withAnother = Repeater::changed(is_array($withArea) ? $withArea : [], 'add meetings.1.areas');

        $this->assertSame([0 => [], 1 => []], $withAnother['meetings'][1]['areas'] ?? null, 'The new meeting\'s first area is meetings[1][areas][0], its second meetings[1][areas][1].');
        $this->assertSame([0 => ['areaId' => 'a']], $withAnother['meetings'][0]['areas'] ?? null, 'The first meeting\'s areas are kept.');
    }

    public function test_remove_inside_a_row_takes_that_row_alone(): void
    {
        $sent = ['meetings' => [0 => ['areas' => [0 => ['areaId' => 'a'], 1 => ['areaId' => 'b']]]]];

        $this->assertSame(['meetings' => [0 => ['areas' => [0 => ['areaId' => 'a']]]]], Repeater::changed($sent, 'remove meetings.0.areas 1'));
        $this->assertNull(Repeater::changed($sent, 'add meetings.x.areas'), 'A name that is no list is no press.');
    }
}
