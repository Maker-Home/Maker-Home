<?php

declare(strict_types=1);

namespace App\Support\Portal;

use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Extension\CommonMark\Delimiter\Processor\EmphasisDelimiterProcessor;
use League\CommonMark\Extension\CommonMark\Parser\Block\BlockQuoteStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Block\HeadingStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Block\ListBlockStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Block\ThematicBreakStartParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\AutolinkParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\BangParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\CloseBracketParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\EntityParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\EscapableParser;
use League\CommonMark\Extension\CommonMark\Parser\Inline\OpenBracketParser;
use League\CommonMark\Extension\ConfigurableExtensionInterface;
use League\CommonMark\Parser\Inline\NewlineParser;
use League\Config\ConfigurationBuilderInterface;
use Nette\Schema\Expect;

/**
 * The constructs of Markdown a document's text of the format `markdown` holds (docs/design.md CNT-7,
 * SEC-19), each parser of the library registered one at a time: paragraphs and line breaks, headings, bullet
 * and numbered lists, block quotes, rules, emphasis and strong emphasis, links with their references, an
 * address in angle brackets and a bare http or https address, pictures, backslash escapes and entities.
 * The parsers of code, inline, fenced or indented, and of HTML, block or inline, are never registered, so
 * what a writer types of them stays text. No renderer is registered: the library never writes markup here,
 * and {@see DocumentMarkdown} walks what it reads into nodes of the frontend's own.
 */
final readonly class DocumentMarkdownExtension implements ConfigurableExtensionInterface
{
    /**
     * Declares the `commonmark` settings the list and emphasis parsers read, as the library's core
     * extension declares them, which is not registered here.
     *
     * @param  ConfigurationBuilderInterface  $builder  The environment's settings.
     */
    #[\Override]
    public function configureSchema(ConfigurationBuilderInterface $builder): void
    {
        $builder->addSchema('commonmark', Expect::structure([
            'use_asterisk' => Expect::bool(true),
            'use_underscore' => Expect::bool(true),
            'enable_strong' => Expect::bool(true),
            'enable_em' => Expect::bool(true),
            'unordered_list_markers' => Expect::listOf('string')->min(1)->default(['*', '+', '-'])->mergeDefaults(false),
        ]));
    }

    /**
     * Registers the parsers, at the priorities the library's own extensions give them.
     *
     * @param  EnvironmentBuilderInterface  $environment  The environment the document is read in.
     */
    #[\Override]
    public function register(EnvironmentBuilderInterface $environment): void
    {
        $environment
            ->addBlockStartParser(new BlockQuoteStartParser, 70)
            ->addBlockStartParser(new HeadingStartParser, 60)
            ->addBlockStartParser(new ThematicBreakStartParser, 20)
            ->addBlockStartParser(new ListBlockStartParser, 10)
            ->addInlineParser(new NewlineParser, 200)
            ->addInlineParser(new EscapableParser, 80)
            ->addInlineParser(new EntityParser, 70)
            ->addInlineParser(new AutolinkParser, 50)
            ->addInlineParser(new CloseBracketParser, 30)
            ->addInlineParser(new OpenBracketParser, 20)
            ->addInlineParser(new BangParser, 10)
            ->addInlineParser(new BareAddressParser, 0)
            ->addDelimiterProcessor(new EmphasisDelimiterProcessor('*'))
            ->addDelimiterProcessor(new EmphasisDelimiterProcessor('_'));
    }
}
