<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * A value of one of the contract's lists as a page shows it: `chatDirectMessage` reads "Chat direct
 * message", `guardianMissing` "Guardian missing". A value a newer server sends that this frontend's
 * client does not know reads the same way, from its text.
 */
final class Words
{
    /**
     * The value in words, its first letter capital.
     *
     * @param  \BackedEnum|string  $value  The value, as a case of the client's enum or as the text the API sent.
     */
    public static function of(\BackedEnum|string $value): string
    {
        $text = $value instanceof \BackedEnum ? (string) $value->value : $value;
        $spaced = strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', ltrim($text, '-')));

        return ucfirst($spaced);
    }

    /**
     * A moment as a page shows it, in UTC as the API gives it.
     *
     * @param  ?\DateTimeImmutable  $moment  The moment; null for none.
     * @return string The day and the minute, or a dash for none.
     */
    public static function moment(?\DateTimeImmutable $moment): string
    {
        return $moment === null ? '—' : $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i').' UTC';
    }

    /**
     * An amount of money as a page shows it: the count of minor units the API gives, with its currency,
     * since how many minor units make one whole differs by currency.
     *
     * @param  int  $amount  The count of minor units.
     * @param  string  $currency  Its ISO 4217 code.
     */
    public static function money(int $amount, string $currency): string
    {
        return $amount.' '.$currency;
    }
}
