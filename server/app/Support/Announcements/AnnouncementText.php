<?php

declare(strict_types=1);

namespace App\Support\Announcements;

use App\Support\Broadcasts\BroadcastWriting;

/**
 * How an announcement's title and body are written (docs/design.md MSG-12, CNT-1): a title of one line and a
 * body with the documents' marks, but no file or picture, since an announcement has no files. The body goes
 * as written in an email, and with the title before it in a text and a post.
 */
final class AnnouncementText
{
    /**
     * The marks of a body, written as the body's description in the contract: how each is written, and what
     * a client must do with everything else.
     */
    public const string MARKS = 'The announcement\'s text: plain text with a fixed set of marks, which a client draws as markup of its own. A line that begins with one to three # and a space is a heading. A line that begins with "- " is an item of a list. *text* is emphasis. [text](address) is a link. A client shows everything else exactly as it was typed, markup included, and never as markup of its own; it makes a link only of an address that begins http:, https: or mailto:. No control character is taken but a tab and the end of a line, which is kept as a line feed; nor are the two line separators or the characters that override, embed or isolate the direction of text, though the two marks that set its direction are. An email carries it as written; a text and a post carry the title, a blank line and it.';

    /** The most characters a title has. */
    public const int TITLE_MAX = 200;

    /** The most characters a body has. */
    public const int BODY_MAX = 20000;

    /** What a person is told of a title and a body too long together for a text or a post. */
    public const string SHORT_TOO_LONG = 'A text or a post carries the title and the body together, at most '.BroadcastWriting::SHORT_MAX.' characters. Shorten it, or send it by email alone.';

    /**
     * What a text and a post carry: the title, a blank line, and the body.
     *
     * @param  string  $title  The title.
     * @param  string  $body  The body.
     */
    public static function short(string $title, string $body): string
    {
        return $title."\n\n".$body;
    }
}
