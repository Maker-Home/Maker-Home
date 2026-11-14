<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Support\Notifications\Wording;
use App\Support\Notifications\WordingRenderer;
use PHPUnit\Framework\TestCase;

/**
 * Filling wording in (docs/design.md NTF-1, SEC-19, D201): every value in its place, text a person wrote
 * never markup in the HTML form of the long version, which email carries, the short version handed as
 * plain text for a chat transport to escape (R82), and a subject on one line.
 */
final class WordingRendererTest extends TestCase
{
    public function test_the_long_version_fills_each_parameter_and_escapes_the_html_form_whole(): void
    {
        $rendered = (new WordingRenderer)->render(Wording::long('For {name}', "Hello {name} & <you>.\nOpen {link}."), ['name' => 'A "B" <c>', 'link' => 'https://example.org/?a=1&b=2']);

        $this->assertSame('For A "B" <c>', $rendered->subject);
        $this->assertSame("Hello A \"B\" <c> & <you>.\nOpen https://example.org/?a=1&b=2.", $rendered->text);
        $this->assertSame("Hello A &quot;B&quot; &lt;c&gt; &amp; &lt;you&gt;.<br>\nOpen https://example.org/?a=1&amp;b=2.", $rendered->html);
    }

    public function test_the_short_version_is_handed_plain_text_as_written_for_its_transport_to_escape_and_has_no_html(): void
    {
        $rendered = (new WordingRenderer)->render(Wording::short('Hi <{name}> & *bye*'), ['name' => '<!channel> & co']);

        $this->assertNull($rendered->subject);
        $this->assertSame('Hi <<!channel> & co> & *bye*', $rendered->text);
        $this->assertNull($rendered->html);
    }

    public function test_a_subject_is_one_line_and_an_unknown_parameter_is_left_as_written(): void
    {
        $rendered = (new WordingRenderer)->render(Wording::long("Line one\r\n  {name}\nend", 'Body {missing}'), ['name' => "two\nthree"]);

        $this->assertSame('Line one two three end', $rendered->subject);
        $this->assertSame('Body {missing}', $rendered->text);
    }

    public function test_a_wording_names_its_parameters_once_in_the_order_used(): void
    {
        $this->assertSame(['name', 'when', 'link'], Wording::long('{name} {when}', '{name} {link} {Bad} {1x}')->parameters());
    }
}
