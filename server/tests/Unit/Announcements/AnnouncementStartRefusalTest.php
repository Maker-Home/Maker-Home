<?php

declare(strict_types=1);

namespace Tests\Unit\Announcements;

use App\Services\Announcements\AnnouncementBook;
use App\Support\Api\StandardRefusals;
use PHPUnit\Framework\TestCase;

/**
 * A refusal of the broadcasts part that names the broadcast's send time is answered as naming the announcement's
 * start, the field its caller sent (docs/design.md MSG-12); any other refusal is answered as it is.
 */
final class AnnouncementStartRefusalTest extends TestCase
{
    public function test_a_send_time_refused_is_answered_as_the_start(): void
    {
        $named = AnnouncementBook::startNamed(StandardRefusals::malformed(['sendAt' => 'This time has passed.', 'lists' => 'A broadcast goes to at least one mailing list.']));

        $this->assertSame(['lists' => 'A broadcast goes to at least one mailing list.', 'startsAt' => 'This time has passed.'], $named->fields);
        $other = StandardRefusals::malformed(['channels' => 'A broadcast goes by at least one channel.']);
        $this->assertSame($other, AnnouncementBook::startNamed($other));
    }
}
