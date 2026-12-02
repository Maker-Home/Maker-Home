<?php

declare(strict_types=1);

namespace Plugins\Slack;

/**
 * A message's `text` as Slack sends it, made plain (docs/design.md MSG-1, EVT-46): Slack writes a mention, a
 * channel, a special mention and a link inside angle brackets, and escapes `&`, `<` and `>` as `&amp;`, `&lt;`
 * and `&gt;`, as its page on formatting text documents (https://docs.slack.dev/messaging/formatting-message-text).
 * The core takes plain text, so a mention of an account is `@` and its label or id, a channel `#` and its name or
 * id, a special mention `@here`, `@channel` or `@everyone`, a link its address, or its label then the address in
 * brackets where they differ, and the escapes are undone last, so nothing the person typed is read as markup.
 */
final class SlackText
{
    /** One of Slack's bracketed parts: what it points at, and its label after a bar where it has one. */
    private const string BRACKETED = '/<([^<>|]+)(?:\|([^<>]*))?>/';

    /**
     * The plain text of a message's `text`.
     *
     * @param  string  $text  The text as Slack sent it.
     */
    public static function plain(#[\SensitiveParameter] string $text): string
    {
        $plain = preg_replace_callback(self::BRACKETED, static function (array $part): string {
            $target = $part[1];
            $label = isset($part[2]) && $part[2] !== '' ? $part[2] : null;

            return match (true) {
                str_starts_with($target, '@') => '@'.($label ?? substr($target, 1)),
                str_starts_with($target, '#') => '#'.($label ?? substr($target, 1)),
                str_starts_with($target, '!') => '@'.($label ?? explode('^', substr($target, 1))[0]),
                $label === null || $label === $target => $target,
                default => $label.' ('.$target.')',
            };
        }, $text) ?? $text;

        return str_replace(['&lt;', '&gt;', '&amp;'], ['<', '>', '&'], $plain);
    }
}
