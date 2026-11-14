<?php

declare(strict_types=1);

namespace App\Support\Notifications;

/**
 * A phone number as texts compare it (docs/design.md MSG-9): its digits, with the leading plus it was
 * written with, and nothing else. A number is kept on a person as they wrote it (`+1 555 010 4477`), and
 * a text transport reports a reply from it in its own form (`+15550104477`), so both are read to this
 * form before they are compared, and a text is handed to the transport in it.
 */
final readonly class PhoneNumbers
{
    /** The fewest digits a number has. */
    private const int FEWEST_DIGITS = 7;

    /** The most digits a number has (E.164). */
    private const int MOST_DIGITS = 15;

    /**
     * The number's digits, with its leading plus; null for text that is no phone number: one with a letter
     * in it, or too few or too many digits.
     *
     * @param  string  $written  The number as written.
     */
    public static function normalized(string $written): ?string
    {
        $written = trim($written);
        if ($written === '' || preg_match('/^\+?[0-9 ().\-]+$/', $written) !== 1) {
            return null;
        }
        $digits = (string) preg_replace('/[^0-9]/', '', $written);
        if (strlen($digits) < self::FEWEST_DIGITS || strlen($digits) > self::MOST_DIGITS) {
            return null;
        }

        return (str_starts_with($written, '+') ? '+' : '').$digits;
    }
}
