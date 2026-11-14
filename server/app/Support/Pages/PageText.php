<?php

declare(strict_types=1);

namespace App\Support\Pages;

/**
 * How a page's title and body are kept (docs/design.md CNT-1, SEC-19; decision 50 of the plan). A body is
 * plain text with a few marks, which only the frontend turns into markup of its own; the server keeps it
 * as the admin wrote it, markup included, and answers it as a JSON string and never as a page. The one
 * thing done to it is that every line ends in a line feed, whatever the admin's machine sent: a carriage
 * return and line feed, or a carriage return alone, becomes a line feed. A control character other than a
 * tab or a line's end is refused by the form request before it gets here.
 */
final class PageText
{
    /** A text with no control character but a tab, a line feed or a carriage return, as a rule writes it. */
    public const string BODY_PATTERN = 'regex:/^[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]*$/';

    /** A title: one line, with no control character at all. */
    public const string TITLE_PATTERN = 'regex:/^[^\x00-\x1F\x7F]*$/';

    /** The most characters a title has. */
    public const int TITLE_MAX = 200;

    /** The most characters a body has. */
    public const int BODY_MAX = 200000;

    /**
     * A body with every line ended by a line feed.
     *
     * @param  string  $body  The body as sent.
     */
    public static function body(string $body): string
    {
        return str_replace(["\r\n", "\r"], "\n", $body);
    }
}
