<?php

declare(strict_types=1);

namespace App\Support\Documents;

use App\Support\Contract\DeclaresSchema;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * The characters a document's title, description or body may hold (docs/design.md CNT-1, CNT-7, SEC-17): no control character,
 * neither of the two line separators (U+2028, U+2029), and none of the characters that override, embed
 * or isolate the direction of text (U+202A to U+202E, U+2066 to U+2069), any of which could make the text
 * a reader sees differ from the text that was written. A body takes a tab and the end of a line, which is
 * kept as a line feed; a title is one line and takes neither, and so is a description. The two marks that set the direction of
 * text (U+200E, U+200F) are taken, since writing from right to left needs them.
 *
 * The server checks each character as Unicode, and the end of the text as its very end, so a title that
 * ends in a line feed is refused; the contract states the same as its pattern.
 */
final readonly class PlainDocumentText implements DeclaresSchema, ValidationRule
{
    /** What a title holds, as the server checks it. */
    public const string TITLE_PATTERN = '/^[^\x{00}-\x{1F}\x{7F}-\x{9F}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]*$/uD';

    /** What a body holds, as the server checks it: a tab, a line feed and a carriage return besides. */
    public const string BODY_PATTERN = '/^[^\x{00}-\x{08}\x{0B}\x{0C}\x{0E}-\x{1F}\x{7F}-\x{9F}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]*$/uD';

    /** What a title holds, as the contract writes it. */
    private const string TITLE_SCHEMA_PATTERN = '^[^\u0000-\u001F\u007F-\u009F\u2028\u2029\u202A-\u202E\u2066-\u2069]*$';

    /** What a body holds, as the contract writes it. */
    private const string BODY_SCHEMA_PATTERN = '^[^\u0000-\u0008\u000B\u000C\u000E-\u001F\u007F-\u009F\u2028\u2029\u202A-\u202E\u2066-\u2069]*$';

    /**
     * @param  bool  $lines  Whether the text is a body, which takes a tab and the end of a line; a title is one line.
     */
    public function __construct(private bool $lines) {}

    /**
     * A title's rule.
     */
    public static function title(): self
    {
        return new self(false);
    }

    /**
     * A body's rule.
     */
    public static function body(): self
    {
        return new self(true);
    }

    /**
     * Whether a text holds only what the rule takes.
     *
     * @param  string  $text  The text.
     */
    public function takes(string $text): bool
    {
        return preg_match($this->lines ? self::BODY_PATTERN : self::TITLE_PATTERN, $text) === 1;
    }

    /**
     * Fail a text that holds a character the rule does not take.
     *
     * @param  string  $attribute  The field.
     * @param  string|int|float|bool|array<array-key, mixed>|null  $value  Its value as sent; the field's `string` rule refuses anything but text.
     * @param  \Closure(string, ?string=): PotentiallyTranslatedString  $fail  Fails the field with a message.
     */
    #[\Override]
    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        if (is_string($value) && ! $this->takes($value)) {
            $fail($this->lines
                ? 'The text holds a control character or a character that changes the direction of text. Only a tab and the end of a line are taken.'
                : 'The text holds a control character or a character that changes the direction of text. It is one line.');
        }
    }

    /**
     * Text, held to the pattern the server checks.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function contractSchema(): array
    {
        return ['type' => 'string', 'pattern' => $this->lines ? self::BODY_SCHEMA_PATTERN : self::TITLE_SCHEMA_PATTERN];
    }
}
