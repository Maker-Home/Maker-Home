<?php

declare(strict_types=1);

namespace Tests\Unit\Pages;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Support\Pages\PageChange;
use App\Support\Pages\PageFileName;
use App\Support\Pages\PageText;
use App\Support\Pages\PageWriting;
use App\Support\PeopleSets\PeopleSetChoice;
use PHPUnit\Framework\TestCase;

/**
 * The pages part's values (docs/design.md CNT-1, CNT-4): a body is kept as written with its lines ended
 * by a line feed; a control character is refused by the body's rule but a tab and a line's end; a file's
 * name is one plain segment; and a change applies what it sends and nothing else, a change to the same
 * words being the same page.
 */
final class PageValuesTest extends TestCase
{
    public function test_a_body_is_kept_as_written_with_every_line_ended_by_a_line_feed(): void
    {
        $this->assertSame("one\ntwo\nthree\n<b>four</b>", PageText::body("one\r\ntwo\rthree\n<b>four</b>"));
        $this->assertSame('', PageText::body(''));
    }

    public function test_the_body_rule_takes_a_tab_and_a_lines_end_and_refuses_any_other_control_character(): void
    {
        $pattern = substr(PageText::BODY_PATTERN, strlen('regex:'));

        $this->assertSame(1, preg_match($pattern, "a\tb\r\nc\n<script>é</script>"));
        foreach (["\x00", "\x07", "\x1B[31m", "\x7F", "\x0B"] as $control) {
            $this->assertSame(0, preg_match($pattern, "text {$control} text"), bin2hex($control));
        }
        $this->assertSame(0, preg_match(substr(PageText::TITLE_PATTERN, strlen('regex:')), "two\nlines"));
    }

    public function test_a_files_name_is_one_plain_segment_and_its_stem_drops_its_last_extension(): void
    {
        foreach (['plan.png', 'a', 'Floor_plan-2.v1.pdf'] as $name) {
            $this->assertTrue(PageFileName::isName($name), $name);
        }
        foreach (['', '.hidden', '..', 'a/b', 'a b', "name\n", str_repeat('a', 121), 'émoji.png'] as $name) {
            $this->assertFalse(PageFileName::isName($name), $name);
        }
        $this->assertSame('Floor_plan-2.v1', (new PageFileName('Floor_plan-2.v1.pdf'))->stem());
        $this->assertSame('notes', (new PageFileName('notes'))->stem());
        $this->expectException(\InvalidArgumentException::class);
        new PageFileName('../up');
    }

    public function test_a_change_applies_what_it_sends_and_nothing_else(): void
    {
        $members = new PeopleSetChoice(PeopleSetKey::GoodStanding);
        $now = new PageWriting('Title', 'Body', $members);

        $this->assertTrue((new PageChange)->applyTo($now)->sameAs($now));
        $this->assertTrue((new PageChange(body: 'Body'))->applyTo($now)->sameAs($now), 'The same words are the same page.');
        $everyone = (new PageChange(setsAudience: true))->applyTo($now);
        $this->assertNull($everyone->audience);
        $this->assertSame(['Title', 'Body'], [$everyone->title, $everyone->body]);
        $this->assertFalse($everyone->sameAs($now));
        $plan = (new PageChange(title: 'New', setsAudience: true, audience: new PeopleSetChoice(PeopleSetKey::OnPlan, 'a1b2c3d4e5f6g7h8i9j0k1')))->applyTo($now);
        $this->assertSame(['New', 'Body', PeopleSetKey::OnPlan, 'a1b2c3d4e5f6g7h8i9j0k1'], [$plan->title, $plan->body, $plan->audience?->key, $plan->audience?->recordId]);
        $this->assertFalse($plan->sameAs(new PageWriting('New', 'Body', new PeopleSetChoice(PeopleSetKey::OnPlan, 'z1b2c3d4e5f6g7h8i9j0k1'))), 'Another plan is another audience.');
    }
}
