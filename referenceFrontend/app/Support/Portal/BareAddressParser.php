<?php

declare(strict_types=1);

namespace App\Support\Portal;

use League\CommonMark\Extension\Autolink\UrlAutolinkParser;
use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

/**
 * A bare web address in a document's text of the format `markdown`, one that begins http:// or https://,
 * read as a link (docs/design.md CNT-7), as the document editor links one. The library's own parser does
 * the reading, its trailing full stop and unmatched bracket left out; this one only keeps it to the two
 * schemes, since the library's also links an address that begins www. with no scheme, which a document
 * holds as text.
 */
final readonly class BareAddressParser implements InlineParserInterface
{
    /** The library's parser of a bare address, of the two schemes. */
    private UrlAutolinkParser $addresses;

    /**
     * The parser.
     */
    public function __construct()
    {
        $this->addresses = new UrlAutolinkParser(['http', 'https']);
    }

    /**
     * Where an address may begin: http:// or https://, in any case, and nowhere else.
     */
    #[\Override]
    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::oneOf('http://', 'https://');
    }

    /**
     * Reads the address at the cursor into a link, as the library's parser does.
     *
     * @param  InlineParserContext  $inlineContext  The line being read, at the address.
     * @return bool Whether a link was read.
     */
    #[\Override]
    public function parse(InlineParserContext $inlineContext): bool
    {
        return $this->addresses->parse($inlineContext);
    }
}
