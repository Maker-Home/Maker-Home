<?php

declare(strict_types=1);

namespace Plugins\Twilio;

/**
 * What a call Twilio posts to the plugin's address says, read without proving it, as Twilio's pages on
 * its calls document them: a form, `application/x-www-form-urlencoded`, whose fields Twilio adds to
 * without notice. One address takes two types of call: a message's delivery state, which carries
 * `MessageStatus`, and an incoming message, which does not and carries `From` and `Body`.
 *
 * The body is parsed here, byte for byte as it arrived, and never by PHP's own form reader, which
 * rewrites some names: so every field is kept as sent, a space at either end of a value included, and
 * every field is in the string the signature covers. A name sent twice is kept twice for the signature,
 * and is read as no value, since which one Twilio meant cannot be told.
 *
 * What a message says is the `OptOutType` Twilio sends with it where Advanced Opt-Out is on (STOP,
 * START or HELP); otherwise its body, trimmed and read without regard to case, where it is one of
 * Twilio's standard words alone: a word of stopping, START or UNSTOP, or HELP. A longer message is none
 * of them.
 */
final readonly class TwilioCall
{
    /** A delivery state. */
    public const string STATE = 'state';

    /** An incoming message. */
    public const string MESSAGE = 'message';

    /** A call that is neither. */
    public const string OTHER = 'other';

    /** A reply that says stop. */
    public const string STOP = 'stop';

    /** A reply that asks for help. */
    public const string HELP = 'help';

    /** A reply that says start again. */
    public const string START = 'start';

    /** The standard words that stop texts to a number. */
    public const array STOP_WORDS = ['STOP', 'UNSUBSCRIBE', 'END', 'QUIT', 'STOPALL', 'REVOKE', 'OPTOUT', 'CANCEL'];

    /** The standard words that start them again. */
    public const array START_WORDS = ['START', 'UNSTOP'];

    /** The standard word that asks for help. */
    public const string HELP_WORD = 'HELP';

    /**
     * @param  list<array{0: string, 1: string}>  $fields  Every field, as name and value, in the order sent.
     */
    private function __construct(public array $fields) {}

    /**
     * Read a call's body.
     *
     * @param  string  $body  The body as it arrived.
     */
    public static function read(#[\SensitiveParameter] string $body): self
    {
        $fields = [];
        foreach (explode('&', $body) as $pair) {
            if ($pair === '') {
                continue;
            }
            $at = strpos($pair, '=');
            $fields[] = $at === false ? [urldecode($pair), ''] : [urldecode(substr($pair, 0, $at)), urldecode(substr($pair, $at + 1))];
        }

        return new self($fields);
    }

    /**
     * A field's value; null when it was not sent, or was sent more than once.
     *
     * @param  string  $name  The field's name, as Twilio writes it.
     */
    public function field(string $name): ?string
    {
        $found = array_values(array_filter($this->fields, static fn (array $field): bool => $field[0] === $name));

        return count($found) === 1 ? $found[0][1] : null;
    }

    /**
     * Which type of call it is: {@see STATE}, {@see MESSAGE} or {@see OTHER}.
     */
    public function type(): string
    {
        if ($this->field('MessageStatus') !== null) {
            return self::STATE;
        }

        return $this->field('MessageSid') !== null ? self::MESSAGE : self::OTHER;
    }

    /**
     * What a message says: {@see STOP}, {@see HELP}, {@see START}, or null for anything else.
     */
    public function reply(): ?string
    {
        $optOut = $this->field('OptOutType');
        if ($optOut !== null) {
            return match (strtoupper(trim($optOut))) {
                'STOP' => self::STOP,
                'HELP' => self::HELP,
                'START' => self::START,
                default => null,
            };
        }
        $word = strtoupper(trim((string) $this->field('Body')));

        return match (true) {
            in_array($word, self::STOP_WORDS, true) => self::STOP,
            in_array($word, self::START_WORDS, true) => self::START,
            $word === self::HELP_WORD => self::HELP,
            default => null,
        };
    }

    /**
     * The message's id, where it is of a form an id can be read as: letters, digits, `_` and `-`.
     */
    public function messageId(): ?string
    {
        $id = $this->field('MessageSid');

        return $id !== null && preg_match('/^[A-Za-z0-9_-]{1,100}$/', $id) === 1 ? $id : null;
    }

    /**
     * A delivery state's status, where it is a word of lower-case letters.
     */
    public function status(): ?string
    {
        $status = $this->field('MessageStatus');

        return $status !== null && preg_match('/^[a-z_]{1,40}$/', $status) === 1 ? $status : null;
    }

    /**
     * A delivery state's error code, where it carries one of digits.
     */
    public function errorCode(): ?string
    {
        $code = $this->field('ErrorCode');

        return $code !== null && preg_match('/^\d{1,10}$/', $code) === 1 ? $code : null;
    }

    /**
     * What a dump shows: how many fields, never a name's value.
     *
     * @return array{fields: int}
     */
    public function __debugInfo(): array
    {
        return ['fields' => count($this->fields)];
    }
}
