<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\Notifications\Channel;
use App\Enums\Notifications\WordingVersion;

/**
 * One version of a notification's wording (docs/design.md NTF-1, D201): the long version, a subject and a
 * body, or the short version, a body alone. Never a channel's: each channel carries one of the two
 * ({@see Channel::carries()}). Each names the notification's parameters in
 * braces, `{name}`, and is filled in when the message is made ({@see WordingRenderer}).
 *
 * Whether the subject is right for the version, there and not blank on the long one and absent on the
 * short one, is the notification's check ({@see NotificationEntry::subjectProblem()}), so a wording an
 * admin sent is answered with what is wrong with it.
 */
final readonly class Wording
{
    /** A parameter as wording names it. */
    public const string PARAMETER_PATTERN = '/\{([a-z][A-Za-z0-9]*)\}/';

    /**
     * @param  WordingVersion  $version  The version it is.
     * @param  ?string  $subject  Its subject line; null for a version with none.
     * @param  string  $body  Its body.
     *
     * @throws \InvalidArgumentException When the body is empty.
     */
    public function __construct(
        public WordingVersion $version,
        public ?string $subject,
        public string $body,
    ) {
        if ($body === '') {
            throw new \InvalidArgumentException('A notification\'s wording has a body.');
        }
    }

    /**
     * A long version.
     *
     * @param  string  $subject  Its subject line.
     * @param  string  $body  Its body.
     */
    public static function long(string $subject, string $body): self
    {
        return new self(WordingVersion::Long, $subject, $body);
    }

    /**
     * A short version.
     *
     * @param  string  $body  Its body.
     */
    public static function short(string $body): self
    {
        return new self(WordingVersion::Short, null, $body);
    }

    /**
     * The names of the parameters it uses, each once, in the order first used.
     *
     * @return list<string>
     */
    public function parameters(): array
    {
        return self::parametersIn(($this->subject ?? '')."\n".$this->body);
    }

    /**
     * The names of the parameters a text uses, each once, in the order first used: a subject or a body
     * on its own, so a fault is laid at the field that names it.
     *
     * @param  ?string  $text  The text; null for a subject a version does not have.
     * @return list<string>
     */
    public static function parametersIn(?string $text): array
    {
        preg_match_all(self::PARAMETER_PATTERN, $text ?? '', $matches);

        return array_values(array_unique($matches[1]));
    }
}
