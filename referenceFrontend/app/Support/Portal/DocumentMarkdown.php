<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\Enums\DocumentNodeType;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\Node\Block\BlockQuote;
use League\CommonMark\Extension\CommonMark\Node\Block\Heading;
use League\CommonMark\Extension\CommonMark\Node\Block\ListBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\ListItem;
use League\CommonMark\Extension\CommonMark\Node\Block\ThematicBreak;
use League\CommonMark\Extension\CommonMark\Node\Inline\Emphasis;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\CommonMark\Node\Inline\Strong;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Block\Paragraph;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\StringContainerInterface;
use League\CommonMark\Parser\MarkdownParser;

/**
 * A document's text of the format `markdown` read into nodes of the frontend's own (docs/design.md CNT-7,
 * SEC-19): CommonMark, read by the library with only the parsers {@see DocumentMarkdownExtension} registers,
 * and its tree walked into {@see DocumentNode}s, which a template draws with every value escaped. The
 * library's HTML renderer is never used. The walk names each node it draws; any other node, whatever made
 * it, is drawn as its text, exactly as typed. A link is made only of an address that begins http:,
 * https: or mailto:, in any case, as the parser gives it back with its escapes and entities read; a picture,
 * or a link to a file, only of `file:<id>` with the id among the document's own files. Any other link or
 * picture is drawn as the text it was typed as. A heading below level 3 is a paragraph, its # marks typed.
 * A line end inside a paragraph is a space. Nesting deeper than 100 and more than 1,000 marks of emphasis
 * on a line are read as text, the library's figures for text from anyone.
 */
final class DocumentMarkdown
{
    /** The beginnings of an address a link is made of. */
    private const string LINKABLE = '/^(https?|mailto):/i';

    /** A link to a file of the document, its id after the scheme. */
    private const string FILE = '/^file:(.+)$/is';

    /** The deepest a block may be nested before what is deeper is read as text. */
    private const int MOST_NESTING = 100;

    /** The most marks of emphasis read on one line. */
    private const int MOST_DELIMITERS = 1000;

    /** The deepest heading drawn as one. */
    private const int DEEPEST_HEADING = 3;

    /**
     * The text in nodes.
     *
     * @param  string  $body  The document's text.
     * @param  list<string>  $fileIds  The ids of the document's own files.
     * @return list<DocumentNode>
     */
    public static function nodes(string $body, array $fileIds): array
    {
        $environment = new Environment([
            'max_nesting_level' => self::MOST_NESTING,
            'max_delimiters_per_line' => self::MOST_DELIMITERS,
        ]);
        $environment->addExtension(new DocumentMarkdownExtension);

        // Bytes that are not UTF-8, which only a form's Preview can be sent, are replaced: the parser refuses them.

        return self::children((new MarkdownParser($environment))->parse(mb_scrub($body, 'UTF-8')), $fileIds);
    }

    /**
     * The nodes a node of the library's tree holds, walked in order, one run of text joined into one.
     *
     * @param  Node  $parent  The node, the document itself at the top.
     * @param  list<string>  $fileIds  The ids of the document's own files.
     * @return list<DocumentNode>
     */
    public static function children(Node $parent, array $fileIds): array
    {
        $nodes = [];
        foreach ($parent->children() as $child) {
            array_push($nodes, ...self::walk($child, $fileIds));
        }

        return self::joined($nodes);
    }

    /**
     * What one node of the library's tree is drawn as: one node of the frontend's, or several where a link
     * or a picture refused is drawn as the text it was typed as.
     *
     * @param  Node  $node  The node.
     * @param  list<string>  $fileIds  The ids of the document's own files.
     * @return list<DocumentNode>
     */
    private static function walk(Node $node, array $fileIds): array
    {
        return match (true) {
            $node instanceof Paragraph => [new DocumentNode(DocumentNodeType::Paragraph, self::children($node, $fileIds))],
            $node instanceof Heading => [self::heading($node, $fileIds)],
            $node instanceof ListBlock => [self::itemList($node, $fileIds)],
            $node instanceof ListItem => [new DocumentNode(DocumentNodeType::Item, self::children($node, $fileIds))],
            $node instanceof BlockQuote => [new DocumentNode(DocumentNodeType::BlockQuote, self::children($node, $fileIds))],
            $node instanceof ThematicBreak => [new DocumentNode(DocumentNodeType::Rule)],
            $node instanceof Text => [self::text($node->getLiteral())],
            $node instanceof Newline => [$node->getType() === Newline::SOFTBREAK ? self::text(' ') : new DocumentNode(DocumentNodeType::LineBreak)],
            $node instanceof Emphasis => [new DocumentNode(DocumentNodeType::Emphasis, self::children($node, $fileIds))],
            $node instanceof Strong => [new DocumentNode(DocumentNodeType::Strong, self::children($node, $fileIds))],
            $node instanceof Image => self::picture($node, $fileIds),
            $node instanceof Link => self::link($node, $fileIds),
            default => self::typed($node),
        };
    }

    /**
     * A heading: of level 1 to 3 a heading, and deeper a paragraph that begins with its # marks as typed.
     *
     * @param  Heading  $heading  The heading.
     * @param  list<string>  $fileIds  The ids of the document's own files.
     */
    private static function heading(Heading $heading, array $fileIds): DocumentNode
    {
        $children = self::children($heading, $fileIds);
        if ($heading->getLevel() <= self::DEEPEST_HEADING) {
            return new DocumentNode(DocumentNodeType::Heading, $children, level: $heading->getLevel());
        }
        $marks = str_repeat('#', $heading->getLevel());

        return new DocumentNode(DocumentNodeType::Paragraph, self::joined([self::text($children === [] ? $marks : $marks.' '), ...$children]));
    }

    /**
     * A list, bulleted or numbered, with whether it is tight and a numbered list's first number.
     *
     * @param  ListBlock  $list  The list.
     * @param  list<string>  $fileIds  The ids of the document's own files.
     */
    private static function itemList(ListBlock $list, array $fileIds): DocumentNode
    {
        $data = $list->getListData();
        $numbered = $data->type === ListBlock::TYPE_ORDERED;

        return new DocumentNode(
            $numbered ? DocumentNodeType::NumberedList : DocumentNodeType::BulletList,
            self::children($list, $fileIds),
            start: $numbered ? ($data->start ?? 1) : 1,
            tight: $list->isTight(),
        );
    }

    /**
     * A link: to an address of the three schemes a link, to one of the document's files a file, and
     * anything else the text it was typed as.
     *
     * @param  Link  $link  The link.
     * @param  list<string>  $fileIds  The ids of the document's own files.
     * @return list<DocumentNode>
     */
    private static function link(Link $link, array $fileIds): array
    {
        $address = $link->getUrl();
        $children = self::children($link, $fileIds);
        $fileId = self::fileId($address, $fileIds);
        if ($fileId !== null) {
            return [new DocumentNode(DocumentNodeType::File, $children, title: $link->getTitle(), fileId: $fileId)];
        }
        if (preg_match(self::LINKABLE, $address) === 1) {
            return [new DocumentNode(DocumentNodeType::Link, $children, address: $address, title: $link->getTitle())];
        }
        $shown = self::plain($link);
        if ($shown === $address || 'mailto:'.$shown === $address) {
            return [self::text('<'.$shown.'>')];
        }

        return self::joined([self::text('['), ...$children, self::text(']('.self::destination($address, $link->getTitle()).')')]);
    }

    /**
     * A picture: of one of the document's files a picture, and of anything else the text it was typed as,
     * with no picture fetched.
     *
     * @param  Image  $image  The picture.
     * @param  list<string>  $fileIds  The ids of the document's own files.
     * @return list<DocumentNode>
     */
    private static function picture(Image $image, array $fileIds): array
    {
        $description = self::plain($image);
        $fileId = self::fileId($image->getUrl(), $fileIds);
        if ($fileId !== null) {
            return [new DocumentNode(DocumentNodeType::Picture, text: $description, title: $image->getTitle(), fileId: $fileId)];
        }

        return [self::text('!['.$description.']('.self::destination($image->getUrl(), $image->getTitle()).')')];
    }

    /**
     * Any node the walk does not name, drawn as its text exactly as typed: a block as a paragraph of it,
     * and anything inside a line as text. This is what keeps a construct the reader was never meant to
     * draw, whatever made it, from being drawn as anything but text.
     *
     * @param  Node  $node  The node.
     * @return list<DocumentNode>
     */
    private static function typed(Node $node): array
    {
        $text = self::text(self::plain($node));
        if (! $node instanceof AbstractBlock) {
            return [$text];
        }

        return $text->text === '' ? [] : [new DocumentNode(DocumentNodeType::Paragraph, [$text])];
    }

    /**
     * The id of a file of the document an address names, `file:<id>`, its scheme in any case; null where
     * it names none of the document's own.
     *
     * @param  string  $address  The address, as the parser gives it back.
     * @param  list<string>  $fileIds  The ids of the document's own files.
     */
    private static function fileId(string $address, array $fileIds): ?string
    {
        if (preg_match(self::FILE, $address, $match) !== 1) {
            return null;
        }

        return in_array($match[1], $fileIds, true) ? $match[1] : null;
    }

    /**
     * The text of a node and of all it holds, as typed, a line end read as a space: a picture's
     * description, or the whole of a node drawn as text.
     *
     * @param  Node  $node  The node.
     */
    private static function plain(Node $node): string
    {
        if ($node instanceof StringContainerInterface) {
            return $node->getLiteral();
        }
        if ($node instanceof Newline) {
            return ' ';
        }
        $text = '';
        foreach ($node->children() as $child) {
            $text .= self::plain($child);
        }

        return $text;
    }

    /**
     * The address and title of a link or a picture drawn as text, as they are written between the brackets.
     *
     * @param  string  $address  The address.
     * @param  ?string  $title  The title, where one was given.
     */
    private static function destination(string $address, ?string $title): string
    {
        return $title === null || $title === '' ? $address : $address.' "'.$title.'"';
    }

    /**
     * Nodes with each run of text joined into one, and empty text left out.
     *
     * @param  list<DocumentNode>  $nodes  The nodes.
     * @return list<DocumentNode>
     */
    private static function joined(array $nodes): array
    {
        $joined = [];
        foreach ($nodes as $node) {
            if ($node->type === DocumentNodeType::Text && $node->text === '') {
                continue;
            }
            $last = $joined === [] ? null : $joined[array_key_last($joined)];
            if ($node->type === DocumentNodeType::Text && $last?->type === DocumentNodeType::Text) {
                $joined[array_key_last($joined)] = self::text($last->text.$node->text);

                continue;
            }
            $joined[] = $node;
        }

        return $joined;
    }

    /**
     * Text, exactly as typed.
     *
     * @param  string  $text  The text.
     */
    private static function text(string $text): DocumentNode
    {
        return new DocumentNode(DocumentNodeType::Text, text: $text);
    }
}
