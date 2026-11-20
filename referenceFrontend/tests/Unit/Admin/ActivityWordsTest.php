<?php

declare(strict_types=1);

namespace Tests\Unit\Admin;

use App\ApiClient\PersonActivityLine;
use App\Support\Admin\ActivityWords;
use PHPUnit\Framework\TestCase;

/**
 * A type of activity a newer server gives, which the contract this frontend was made from does not hold,
 * so no scripted answer can carry it: it is named "Other", in its link and in its line. A scan whose line
 * names no tool and no area says "a reader", and never the area's id the line carries as its place.
 */
final class ActivityWordsTest extends TestCase
{
    public function test_a_type_the_frontend_has_no_word_for_is_named_other(): void
    {
        $line = new PersonActivityLine('"rcd57ecd4dd2f552bb51dfda1d1034fb7"', 'session', 'started', new \DateTimeImmutable, 'RecordRecordRecordRec1', [], null, null);

        $this->assertSame('Other', ActivityWords::type('session'));
        $this->assertSame('Other: something this page cannot describe yet.', ActivityWords::sentence($line, new \DateTimeZone('UTC')));
    }

    public function test_a_scan_naming_no_tool_or_area_never_shows_its_place(): void
    {
        $line = new PersonActivityLine('"r737122abf589a6eb0b378bb68b2b0ab9"', 'scan', 'allowed', new \DateTimeImmutable, 'RecordRecordRecordRec1', [], 'AreaAreaAreaAreaArea01', null);

        $this->assertSame('Let in at a reader.', ActivityWords::sentence($line, new \DateTimeZone('UTC')));
    }
}
