<?php

declare(strict_types=1);

namespace App\Support\Contract;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * The largest page of a list, as the contract writes a `limit` (API-5, SEC-48): an integer from 1 to the
 * largest. A larger limit is not refused: the form request brings it down to the largest, as the guide the
 * API follows says (AIP-158), so this rule refuses nothing, and the field's `integer` and `min:1` refuse the rest.
 */
final readonly class LargestLimit implements DeclaresSchema, ValidationRule
{
    /**
     * @param  positive-int  $largest  The most items one page of the list holds.
     */
    public function __construct(private int $largest) {}

    /**
     * Refuse nothing: a limit over the largest is brought down to it after validation.
     *
     * @param  string  $attribute  The field.
     * @param  string|int|float|bool|array<mixed>|null  $value  Its value: text from a query, or a number.
     * @param  \Closure(string, ?string=): PotentiallyTranslatedString  $fail  Fails the field with a message; never called.
     */
    #[\Override]
    public function validate(string $attribute, mixed $value, \Closure $fail): void {}

    /**
     * An integer from 1 to the largest.
     *
     * @return array<string, mixed>
     */
    #[\Override]
    public function contractSchema(): array
    {
        return ['type' => 'integer', 'minimum' => 1, 'maximum' => $this->largest];
    }
}
