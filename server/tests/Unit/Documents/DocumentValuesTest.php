<?php

declare(strict_types=1);

namespace Tests\Unit\Documents;

use App\Enums\PeopleSets\PeopleSetKey;
use App\Services\Contract\SchemaValidator;
use App\Support\Documents\DocumentChange;
use App\Support\Documents\DocumentFileName;
use App\Support\Documents\DocumentText;
use App\Support\Documents\DocumentWriting;
use App\Support\Documents\PlainDocumentText;
use App\Support\PeopleSets\PeopleSetChoice;
use PHPUnit\Framework\TestCase;

/**
 * The documents part's values (docs/design.md CNT-1, CNT-4): a body is kept as written with its lines ended
 * by a line feed; a control character is refused by the body's rule but a tab and a line's end, and by a
 * title's rule wherever it stands; neither takes a line separator or a control of the direction of text,
 * and both keep the two marks of direction, as the contract states them too; a file's name is one plain
 * segment; and a change applies what it sends and nothing else, a change to the same words being the
 * same document.
 */
final class DocumentValuesTest extends TestCase
{
    public function test_a_body_is_kept_as_written_with_every_line_ended_by_a_line_feed(): void
    {
        $this->assertSame("one\ntwo\nthree\n<b>four</b>", DocumentText::body("one\r\ntwo\rthree\n<b>four</b>"));
        $this->assertSame('', DocumentText::body(''));
    }

    public function test_the_body_rule_takes_a_tab_and_a_lines_end_and_refuses_any_other_control_character(): void
    {
        $body = PlainDocumentText::body();

        $this->assertTrue($body->takes("a\tb\r\nc\n<script>é</script>"));
        $this->assertTrue($body->takes(''));
        foreach (["\x00", "\x07", "\x1B[31m", "\x7F", "\x0B", "\u{85}", "\u{9B}"] as $control) {
            $this->assertFalse($body->takes("text {$control} text"), bin2hex($control));
        }
    }

    public function test_a_title_is_one_line_with_no_control_character_even_at_its_end(): void
    {
        $title = PlainDocumentText::title();

        $this->assertTrue($title->takes('Workshop rules'));
        foreach (["two\nlines", "Title\n", "Title\r", "Tab\there", "Next \u{85} line", "Bell \u{9F}"] as $refused) {
            $this->assertFalse($title->takes($refused), bin2hex($refused));
        }
    }

    public function test_a_title_and_a_body_refuse_the_line_separators_and_the_controls_of_direction_and_keep_its_two_marks(): void
    {
        foreach ([PlainDocumentText::title(), PlainDocumentText::body()] as $rule) {
            foreach (["\u{2028}", "\u{2029}", "\u{202A}", "\u{202B}", "\u{202C}", "\u{202D}", "\u{202E}", "\u{2066}", "\u{2067}", "\u{2068}", "\u{2069}"] as $refused) {
                $this->assertFalse($rule->takes("pay \u{202E}{$refused}cod.exe"), bin2hex($refused));
                $this->assertFalse($rule->takes("words {$refused} words"), bin2hex($refused));
            }
            $this->assertTrue($rule->takes("שלום \u{200F}(1)\u{200E} abc"), 'The two marks of direction are kept.');
        }
    }

    public function test_the_contract_states_the_same_characters_as_the_server_checks(): void
    {
        $validator = new SchemaValidator;
        $samples = ['Plain words é', "two\nlines", "Title\n", "Tab\there", "Next \u{85} line", "flip \u{202E} here", "mark \u{200F} kept", "sep \u{2028} here", "a\tb\r\nc"];
        foreach ([PlainDocumentText::title(), PlainDocumentText::body()] as $rule) {
            foreach ($samples as $sample) {
                $this->assertSame($rule->takes($sample), $validator->problems($sample, $rule->contractSchema(), []) === [], bin2hex($sample));
            }
        }
    }

    public function test_a_files_name_is_one_plain_segment_and_its_stem_drops_its_last_extension(): void
    {
        foreach (['plan.png', 'a', 'Floor_plan-2.v1.pdf'] as $name) {
            $this->assertTrue(DocumentFileName::isName($name), $name);
        }
        foreach (['', '.hidden', '..', 'a/b', 'a b', "name\n", str_repeat('a', 121), 'émoji.png'] as $name) {
            $this->assertFalse(DocumentFileName::isName($name), $name);
        }
        $this->assertSame('Floor_plan-2.v1', (new DocumentFileName('Floor_plan-2.v1.pdf'))->stem());
        $this->assertSame('notes', (new DocumentFileName('notes'))->stem());
        $this->expectException(\InvalidArgumentException::class);
        new DocumentFileName('../up');
    }

    public function test_a_change_applies_what_it_sends_and_nothing_else(): void
    {
        $members = new PeopleSetChoice(PeopleSetKey::GoodStanding);
        $now = new DocumentWriting('Title', 'Body', $members);

        $this->assertTrue((new DocumentChange)->applyTo($now)->sameAs($now));
        $this->assertTrue((new DocumentChange(body: 'Body'))->applyTo($now)->sameAs($now), 'The same words are the same page.');
        $everyone = (new DocumentChange(setsAudience: true))->applyTo($now);
        $this->assertNull($everyone->audience);
        $this->assertSame(['Title', 'Body'], [$everyone->title, $everyone->body]);
        $this->assertFalse($everyone->sameAs($now));
        $plan = (new DocumentChange(title: 'New', setsAudience: true, audience: new PeopleSetChoice(PeopleSetKey::OnPlan, 'a1b2c3d4e5f6g7h8i9j0k1')))->applyTo($now);
        $this->assertSame(['New', 'Body', PeopleSetKey::OnPlan, 'a1b2c3d4e5f6g7h8i9j0k1'], [$plan->title, $plan->body, $plan->audience?->key, $plan->audience?->recordId]);
        $this->assertFalse($plan->sameAs(new DocumentWriting('New', 'Body', new PeopleSetChoice(PeopleSetKey::OnPlan, 'z1b2c3d4e5f6g7h8i9j0k1'))), 'Another plan is another audience.');
    }
}
