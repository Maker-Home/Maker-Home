<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Enums\Notifications\Channel;

/**
 * A notification's wording on one channel (docs/design.md NTF-1): a subject, on a channel that has one,
 * and a body. Each names the notification's parameters in braces, `{name}`, and is filled in when the
 * message is made ({@see WordingRenderer}).
 */
final readonly class Wording
{
    /** A parameter as wording names it. */
    public const string PARAMETER_PATTERN = '/\{([a-z][A-Za-z0-9]*)\}/';

    /**
     * @param  Channel  $channel  The channel it is for.
     * @param  ?string  $subject  Its subject line; null on a channel with none.
     * @param  string  $body  Its body.
     *
     * @throws \InvalidArgumentException When the body is empty.
     */
    public function __construct(
        public Channel $channel,
        public ?string $subject,
        public string $body,
    ) {
        if ($body === '') {
            throw new \InvalidArgumentException('A notification\'s wording has a body.');
        }
    }

    /**
     * The names of the parameters it uses, each once, in the order first used.
     *
     * @return list<string>
     */
    public function parameters(): array
    {
        preg_match_all(self::PARAMETER_PATTERN, ($this->subject ?? '')."\n".$this->body, $matches);

        return array_values(array_unique($matches[1]));
    }
}
