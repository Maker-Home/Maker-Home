<?php

declare(strict_types=1);

namespace Tests\Support\SecondFactor;

/**
 * Whether a secret or a code was written into stored text: rows of tables, log lines and pages, as the
 * second factor's tests read them back to prove a code is kept nowhere (docs/design.md SEC-2, LOG-3).
 *
 * A long secret, such as an app's secret or a recovery code, is found anywhere it stands. A value of
 * digits alone, such as a six-digit code from an app, is short enough to stand by chance inside other
 * stored digits: the fraction of a second of a moment written with its microseconds, a random id, a
 * fingerprint in hexadecimal. So such a value counts as written only as a value of its own, with no letter
 * or digit on either side of it, and never as the fraction of a second of a moment. An escape that JSON
 * writes in place of a line break or another control character is read as the space it stands for, so a
 * code at the start of a line is still found.
 */
final readonly class StoredValueSearch
{
    /** A moment as the database and the audit trail write it, its fraction of a second included. */
    private const string MOMENT = '/[0-9]{4}-[0-9]{2}-[0-9]{2}[ T][0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]+)?/';

    /** JSON's escape of a control character, however many times the text was encoded. */
    private const string CONTROL_ESCAPE = '/\\\\+(?:[nrtbf]|u[0-9a-fA-F]{4})/';

    /**
     * Whether the text holds the value as it would be written if it had been stored.
     *
     * @param  string  $text  The stored text: rows as JSON, log lines as JSON, or a page.
     * @param  string  $value  The secret or the code looked for; not empty.
     *
     * @throws \LogicException For an empty value, which every text holds.
     */
    public static function holds(string $text, #[\SensitiveParameter] string $value): bool
    {
        if ($value === '') {
            throw new \LogicException('An empty value is no secret to look for.');
        }
        if (preg_match('/^[0-9]+$/', $value) !== 1) {
            return str_contains($text, $value);
        }
        $read = (string) preg_replace([self::MOMENT, self::CONTROL_ESCAPE], ' ', $text);

        return preg_match('/(?<![0-9A-Za-z])'.$value.'(?![0-9A-Za-z])/', $read) === 1;
    }
}
