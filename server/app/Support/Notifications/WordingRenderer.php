<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\Notifications\Channel;

/**
 * Fills a notification's wording in for one channel (docs/design.md NTF-1, SEC-19).
 *
 * Text a person wrote is never markup: on email the HTML form is the text with every character that
 * means something in HTML escaped, the wording an admin wrote as well as each parameter's value, and
 * line breaks kept; on chat the three characters a chat transport reads as markup or a mention (`&`, `<`,
 * `>`) are escaped the same way. A subject is one line: line breaks in it are spaces. A parameter the
 * wording names and the values do not hold is left as written, which changing the wording refuses first.
 */
final readonly class WordingRenderer
{
    /**
     * Fill the wording in.
     *
     * @param  Wording  $wording  The wording.
     * @param  array<string, string>  $values  The parameters, by name.
     */
    public function render(Wording $wording, #[\SensitiveParameter] array $values): RenderedMessage
    {
        $subject = $wording->subject === null ? null : trim((string) preg_replace('/\s*[\r\n]+\s*/', ' ', $this->fill($wording->subject, $values)));
        $text = $this->fill($wording->body, $values);

        return match ($wording->channel) {
            Channel::Email => new RenderedMessage($subject, $text, nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8'), false)),
            Channel::ChatDirectMessage, Channel::ChatChannel => new RenderedMessage($subject, $this->fill($wording->body, $values, true), null),
        };
    }

    /**
     * Put each value in place of its name.
     *
     * @param  string  $template  The wording.
     * @param  array<string, string>  $values  The values.
     * @param  bool  $forChat  Whether to escape what a chat transport reads as markup, in the wording and the values.
     */
    private function fill(string $template, #[\SensitiveParameter] array $values, bool $forChat = false): string
    {
        $escape = static fn (string $text): string => $forChat ? str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text) : $text;
        $parts = preg_split(Wording::PARAMETER_PATTERN, $template, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $escape($template);
        }
        $filled = '';
        foreach ($parts as $index => $part) {
            $filled .= $index % 2 === 0 ? $escape($part) : $escape($values[$part] ?? '{'.$part.'}');
        }

        return $filled;
    }
}
