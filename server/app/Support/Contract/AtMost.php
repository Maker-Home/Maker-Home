<?php

declare(strict_types=1);

namespace App\Support\Contract;

/**
 * The most items a list field of a resource class holds, from the rule that keeps it short (API-5): a
 * constant, a catalogue's count, or both added up. Each part is a whole number, a list of the code whose
 * items are counted, or an enum whose cases are: `#[AtMost(RegistrationSearch::MOST)]`,
 * `#[AtMost(InvoiceLineType::class)]`, `#[AtMost(1, Capability::class, PluginInterfaces::BESIDE)]`.
 *
 * The contract writes the sum as the field's `maxItems`, so the check of a declared answer refuses an answer
 * that holds more. A list field of a read's answer states its cap so, or is a list of its own.
 */
#[\Attribute(\Attribute::TARGET_PROPERTY)]
final readonly class AtMost
{
    /**
     * The bound of any list kept in a record where no rule of the product gives a smaller one, which the write
     * that adds to the list enforces (AIP-144).
     */
    public const int MOST_IN_RECORD = 100;

    /** @var list<int|array<array-key, mixed>|string> The parts added up: a number, a list, or an enum by its class. */
    public array $parts;

    /**
     * @param  int|array<array-key, mixed>|string  ...$parts  The parts added up: a number, a list, or an enum by its class.
     */
    public function __construct(int|array|string ...$parts)
    {
        $this->parts = array_values($parts);
    }

    /**
     * The sum of the parts.
     *
     * @throws \InvalidArgumentException When a part is text that names no enum, or a number below zero.
     */
    public function count(): int
    {
        $sum = 0;
        foreach ($this->parts as $part) {
            if (is_int($part)) {
                if ($part < 0) {
                    throw new \InvalidArgumentException("A cap of a list is no number below zero: {$part}.");
                }
                $sum += $part;
            } elseif (is_array($part)) {
                $sum += count($part);
            } elseif (enum_exists($part)) {
                $sum += count($part::cases());
            } else {
                throw new \InvalidArgumentException("A cap of a list counts the cases of an enum, and {$part} is none.");
            }
        }

        return $sum;
    }
}
