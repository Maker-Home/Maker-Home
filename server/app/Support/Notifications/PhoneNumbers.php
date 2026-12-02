<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Contracts\SettingsReader;

/**
 * A phone number in the one form texts keep it in (docs/design.md MSG-9): E.164, a plus and then the
 * country code and the number's digits, with nothing between (`+15550104477`). A number is kept on a
 * person as they wrote it (`555 010 4477`, `+1 (555) 010-4477`), and a text transport reports a reply
 * from it in its own form, so {@see toE164()} reads every one of them to this form before it is stored on
 * a consent, compared with a reply that said stop, or handed to a transport. It is the one reader of a
 * number: whatever confirms a number or carries a text reads it here.
 *
 * A number written with a leading plus carries its own country code. A number written with the
 * international prefix `00` is read as one written with a plus. Any other is a number of the
 * organization's own country: one leading 0, the trunk prefix most countries dial a number of their own
 * with, is dropped, and the country code the settings give is put before it. While that setting is
 * empty, a number written without its country code cannot be read, and no consent is given at it.
 */
final readonly class PhoneNumbers
{
    /** The fewest digits a number has, its country code included. */
    private const int FEWEST_DIGITS = 8;

    /** The most digits a number has, its country code included (E.164). */
    private const int MOST_DIGITS = 15;

    /**
     * @param  SettingsReader  $settings  The country code of a number written without one.
     */
    public function __construct(private SettingsReader $settings) {}

    /**
     * The number in E.164; null for text that is no phone number (one with a letter in it, a plus
     * anywhere but first, or too few or too many digits), and for a number written without its country
     * code while the settings give none.
     *
     * @param  string  $written  The number as written.
     */
    public function toE164(string $written): ?string
    {
        $written = trim($written);
        if ($written === '' || preg_match('/^\+?[0-9 ().\-]+$/', $written) !== 1) {
            return null;
        }
        $digits = (string) preg_replace('/[^0-9]/', '', $written);
        if (! str_starts_with($written, '+')) {
            if (str_starts_with($digits, '00')) {
                $digits = substr($digits, 2);
            } else {
                $countryCode = $this->settings->text(TextSettings::COUNTRY_CODE);
                if ($countryCode === '') {
                    return null;
                }
                $digits = $countryCode.(str_starts_with($digits, '0') ? substr($digits, 1) : $digits);
            }
        }
        if (str_starts_with($digits, '0') || strlen($digits) < self::FEWEST_DIGITS || strlen($digits) > self::MOST_DIGITS) {
            return null;
        }

        return '+'.$digits;
    }

    /**
     * The ways a number is written that a search finds it by, each digits alone: its country code and
     * digits, and, for a number of the organization's own country, its digits without the country code,
     * as a person of that country writes it. Empty for text that is no phone number.
     *
     * @param  string  $written  The number as written.
     * @return list<string>
     */
    public function searchedForms(string $written): array
    {
        $number = $this->toE164($written);
        if ($number === null) {
            return [];
        }
        $digits = substr($number, 1);
        $countryCode = $this->settings->text(TextSettings::COUNTRY_CODE);
        if ($countryCode === '' || ! str_starts_with($digits, $countryCode)) {
            return [$digits];
        }

        return [$digits, substr($digits, strlen($countryCode))];
    }
}
