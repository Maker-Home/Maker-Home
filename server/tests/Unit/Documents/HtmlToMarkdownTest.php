<?php

declare(strict_types=1);

namespace Tests\Unit\Documents;

use App\Support\Documents\HtmlToMarkdown;
use App\Support\Documents\PlainDocumentText;
use PHPUnit\Framework\TestCase;

/**
 * HTML as Markdown of a document's subset (docs/design.md CNT-7, MIG-6): a heading, a paragraph with bold
 * and a line break, a nested list and a link with an http address stand as the subset writes them; a link
 * with a relative address keeps its words; a picture and a script are dropped; typed marks are escaped so
 * they are never drawn; and the result passes a document body's rule.
 */
final class HtmlToMarkdownTest extends TestCase
{
    public function test_html_becomes_the_subsets_markdown_and_typed_marks_are_escaped(): void
    {
        $html = '<h1>Lamp  night</h1>'
            ."<p>Bring\n wire &amp; a <b>plug</b>.<br>Wear <em>closed</em> shoes.</p>"
            .'<ul><li>Tools<ul><li>Pliers</li><li>Solder</li></ul></li><li>Parts</li></ul>'
            .'<p>See <a href="https://example.org/lamp">the plan</a> and <a href="/local">this page</a>.<img src="https://example.org/x.png" alt="x"></p>'
            .'<script>alert(1)</script>'
            .'<p># 5 * 2 = 10, not [a link]</p>';

        $markdown = HtmlToMarkdown::of($html);

        $this->assertSame(
            "# Lamp night\n\n"
            ."Bring wire & a **plug**.\\\nWear *closed* shoes.\n\n"
            ."- Tools\n  - Pliers\n  - Solder\n- Parts\n\n"
            ."See [the plan](https://example.org/lamp) and this page.\n\n"
            .'\\# 5 \\* 2 = 10, not \\[a link\\]',
            $markdown,
        );
        $this->assertTrue(PlainDocumentText::body()->takes($markdown), 'It passes a body\'s rule.');
    }
}
