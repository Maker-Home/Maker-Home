<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\Notifications\WordingVersion;

/**
 * Fills one version of a notification's wording in (docs/design.md NTF-1, D201, SEC-19).
 *
 * The subject and the text are plain text, every character as it was written, in both versions: the
 * core knows no product's markup, and a chat transport escapes what its own product reads as markup or
 * as a mention (MSG-1, R82). The long version, which email carries, is the one the core makes another
 * form of besides: its HTML form is the text
 * with every character that means something in HTML escaped, the wording an admin wrote as well as
 * each parameter's value, and line breaks kept. A subject is one line: line breaks in it are spaces. A
 * parameter the wording names and the values do not hold is left as written, which changing the
 * wording refuses first. A text never ends in white space, so a parameter that is empty at the end of a
 * wording, such as a link not given, leaves nothing behind.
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
        $text = rtrim($this->fill($wording->body, $values));

        return match ($wording->version) {
            WordingVersion::Long => new RenderedMessage($subject, $text, nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8'), false)),
            WordingVersion::Short => new RenderedMessage($subject, $text, null),
        };
    }

    /**
     * Put each value in place of its name.
     *
     * @param  string  $template  The wording.
     * @param  array<string, string>  $values  The values.
     */
    private function fill(string $template, #[\SensitiveParameter] array $values): string
    {
        $parts = preg_split(Wording::PARAMETER_PATTERN, $template, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $template;
        }
        $filled = '';
        foreach ($parts as $index => $part) {
            $filled .= $index % 2 === 0 ? $part : ($values[$part] ?? '{'.$part.'}');
        }

        return $filled;
    }
}
