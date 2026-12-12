<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * An answer that is a text document of one media type, and not JSON (docs/design.md API-1): a calendar
 * file, which a calendar program reads as it is. The class names its media type once, so the contract says
 * what the operation answers and the answer is sent as that type, in UTF-8. The text is never empty.
 */
interface TextResource
{
    /**
     * The media type of every answer of the class, such as `text/calendar`, with no parameters.
     */
    public static function mediaType(): string;

    /**
     * The whole document, in UTF-8.
     */
    public function text(): string;
}
