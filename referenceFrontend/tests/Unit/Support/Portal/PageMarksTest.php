<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Portal;

use App\Enums\PageBlockType;
use App\Enums\PagePieceType;
use App\Support\Portal\PageBlock;
use App\Support\Portal\PageMarks;
use App\Support\Portal\PagePiece;
use PHPUnit\Framework\TestCase;

final class PageMarksTest extends TestCase
{
    /**
     * The types and texts of a line's pieces.
     *
     * @param  list<PagePiece>  $pieces  The pieces.
     * @return list<array{0: string, 1: string}>
     */
    private static function shapes(array $pieces): array
    {
        return array_map(static fn (PagePiece $piece): array => [$piece->type->value, $piece->text], $pieces);
    }

    public function test_headings_lists_and_paragraphs_are_read_by_their_lines(): void
    {
        $blocks = PageMarks::blocks("# Title\n## Part\n### Small\n#### Four is text\nOne line\nnext line\n\n- first\n- second\nAfter\n", []);

        $this->assertSame(
            [['heading', 1], ['heading', 2], ['heading', 3], ['paragraph', 0], ['list', 0], ['paragraph', 0]],
            array_map(static fn (PageBlock $block): array => [$block->type->value, $block->level], $blocks),
        );
        $this->assertSame([['text', '#### Four is text']], self::shapes($blocks[3]->lines[0]), 'Four # are no heading, and show as typed.');
        $this->assertCount(3, $blocks[3]->lines, 'A paragraph keeps its lines apart.');
        $this->assertCount(2, $blocks[4]->lines, 'A list holds an item a line.');
        $this->assertSame([['text', 'second']], self::shapes($blocks[4]->lines[1]));
    }

    public function test_a_blank_line_ends_a_paragraph_and_an_empty_body_has_no_block(): void
    {
        $this->assertCount(2, PageMarks::blocks("one\n\n\ntwo\n", []));
        $this->assertSame([], PageMarks::blocks('', []));
        $this->assertSame(PageBlockType::Paragraph, PageMarks::blocks("plain\n", [])[0]->type);
    }

    public function test_emphasis_and_a_link_to_an_address_of_the_three_sorts_are_marks(): void
    {
        $pieces = PageMarks::pieces('See *this* at [the site](https://example.org/a) or [mail](mailto:someone@example.org).', []);

        $this->assertSame([['text', 'See '], ['emphasis', 'this'], ['text', ' at '], ['link', 'the site'], ['text', ' or '], ['link', 'mail'], ['text', '.']], self::shapes($pieces));
        $this->assertSame('https://example.org/a', $pieces[3]->address);
    }

    public function test_a_link_to_any_other_address_is_text_as_typed(): void
    {
        $this->assertSame([['text', 'Go [there](javascript:alert(1)) now']], self::shapes(PageMarks::pieces('Go [there](javascript:alert(1)) now', [])));
        $this->assertSame([['text', '[data](data:text/html,x)']], self::shapes(PageMarks::pieces('[data](data:text/html,x)', [])));
    }

    public function test_a_file_or_a_picture_is_drawn_only_for_an_id_among_the_pages_files(): void
    {
        $pieces = PageMarks::pieces('[rules](file:aaa) ![map](file:bbb) [gone](file:ccc)', ['aaa', 'bbb']);

        $this->assertSame([['file', 'rules'], ['text', ' '], ['picture', 'map'], ['text', ' [gone](file:ccc)']], self::shapes($pieces));
        $this->assertSame('aaa', $pieces[0]->fileId);
        $this->assertSame('bbb', $pieces[2]->fileId);
    }

    public function test_markup_typed_into_a_page_is_text(): void
    {
        $pieces = PageMarks::pieces('<script>alert(1)</script><b>bold</b>', []);

        $this->assertSame([['text', '<script>alert(1)</script><b>bold</b>']], self::shapes($pieces));
        $this->assertSame(PagePieceType::Text, $pieces[0]->type);
    }
}
