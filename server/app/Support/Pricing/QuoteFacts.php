<?php

declare(strict_types=1);

namespace App\Support\Pricing;

use App\Models\Pricing\DiscountCode;

/**
 * What a caller that prices many requests at once, as a page of purchases does, lets the quote read once for them
 * all (API-5): the discount codes by their row keys and by their text, the discounts that apply by themselves on a
 * day, and the taxes in force on a type of line on a day. Each is read by the part that owns it the first time it is
 * asked and kept only as long as this holder lives, which is one page; the rules and their order stay the quote's,
 * and what one request is priced at is what it is priced at alone. A request priced alone carries none.
 */
final class QuoteFacts
{
    /** @var array<int, ?DiscountCode> By the code's row key; null where none is on record. */
    private array $codesByKey = [];

    /** @var array<string, ?DiscountCode> By the code's text, normalized; null where none is on record. */
    private array $codesByText = [];

    /** @var array<string, list<DiscountCode>> By the day, `Y-m-d`. */
    private array $byThemselves = [];

    /** @var array<string, array{classKey: ?string, taxes: list<array{name: string, rateMillionths: int}>}|null> By what names a line's class, and the day. */
    private array $taxes = [];

    /**
     * A code by its row key, read by `$read` the first time it is asked.
     *
     * @param  int  $key  The code's row key.
     * @param  \Closure(): ?DiscountCode  $read  Reads it.
     */
    public function codeByKey(int $key, \Closure $read): ?DiscountCode
    {
        if (! array_key_exists($key, $this->codesByKey)) {
            $code = $read();
            $this->codesByKey[$key] = $code;
            // The same row stands for its text, which is kept as a payer's typing of it is normalized.
            if ($code !== null) {
                $this->codesByText[$code->code] ??= $code;
            }
        }

        return $this->codesByKey[$key];
    }

    /**
     * A code by its text, normalized, read by `$read` the first time it is asked.
     *
     * @param  string  $text  The code's text, normalized.
     * @param  \Closure(): ?DiscountCode  $read  Reads it.
     */
    public function codeByText(string $text, \Closure $read): ?DiscountCode
    {
        if (! array_key_exists($text, $this->codesByText)) {
            $code = $read();
            $this->codesByText[$text] = $code;
            if ($code !== null) {
                $this->codesByKey[$code->id] ??= $code;
            }
        }

        return $this->codesByText[$text];
    }

    /**
     * The discounts that apply by themselves on a day, read by `$read` the first time the day is asked.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  \Closure(): list<DiscountCode>  $read  Reads them.
     * @return list<DiscountCode>
     */
    public function applyingByThemselves(string $day, \Closure $read): array
    {
        return $this->byThemselves[$day] ??= $read();
    }

    /**
     * The class a line is priced in and the taxes in force on it on a day, read by `$read` the first time what
     * names its class is asked for the day.
     *
     * @param  string  $key  What names the line's class, and the day.
     * @param  \Closure(): (array{classKey: ?string, taxes: list<array{name: string, rateMillionths: int}>}|null)  $read  Reads them.
     * @return array{classKey: ?string, taxes: list<array{name: string, rateMillionths: int}>}|null
     */
    public function taxesOn(string $key, \Closure $read): ?array
    {
        if (! array_key_exists($key, $this->taxes)) {
            $this->taxes[$key] = $read();
        }

        return $this->taxes[$key];
    }
}
