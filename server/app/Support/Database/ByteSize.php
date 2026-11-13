<?php

declare(strict_types=1);

namespace App\Support\Database;

/**
 * Reads and writes amounts of disk: a deferred step's `needsFreeBytes`, and figures shown to a person.
 *
 * A figure is a whole number of bytes, or text: a number, optionally with `_` or `,` between its digits
 * and a decimal part, then optionally a unit, `B K KB M MB G GB T TB` in any case. A bare number is
 * bytes. Units are powers of 1024. Anything else is refused, never guessed: a typo must not turn a large
 * rebuild into an unguarded one.
 */
final class ByteSize
{
    /** Bytes in each unit. */
    private const array UNITS = [
        '' => 1,
        'B' => 1,
        'K' => 1024,
        'KB' => 1024,
        'M' => 1048576,
        'MB' => 1048576,
        'G' => 1073741824,
        'GB' => 1073741824,
        'T' => 1099511627776,
        'TB' => 1099511627776,
    ];

    /**
     * A figure in bytes.
     *
     * @param  string|int  $declared  The figure as declared.
     * @return int Bytes, zero or more.
     *
     * @throws \InvalidArgumentException When the figure cannot be read, or is negative.
     */
    public static function parse(string|int $declared): int
    {
        if (is_int($declared)) {
            if ($declared < 0) {
                throw new \InvalidArgumentException("A free disk figure is not negative: {$declared}.");
            }

            return $declared;
        }
        if (preg_match('/^\s*([0-9][0-9_,]*(?:\.[0-9]+)?)\s*([A-Za-z]*)\s*$/', $declared, $parts) !== 1
            || ! array_key_exists(strtoupper($parts[2]), self::UNITS)) {
            throw new \InvalidArgumentException("The free disk figure '{$declared}' cannot be read: write it as 3GB, 512MB or a number of bytes.");
        }
        $bytes = (float) str_replace(['_', ','], '', $parts[1]) * self::UNITS[strtoupper($parts[2])];
        if ($bytes >= PHP_INT_MAX) {
            throw new \InvalidArgumentException("The free disk figure '{$declared}' is too large to be real.");
        }

        return (int) ceil($bytes);
    }

    /**
     * Bytes as a person reads them: `2.81 GB`, `-1.2 GB`, `512 B`; `unknown` for none.
     *
     * @param  ?int  $bytes  Bytes, which may be negative (a disk past its margin).
     */
    public static function format(?int $bytes): string
    {
        if ($bytes === null) {
            return 'unknown';
        }
        $sign = $bytes < 0 ? '-' : '';
        $size = abs($bytes);
        foreach (['TB' => 1099511627776, 'GB' => 1073741824, 'MB' => 1048576, 'KB' => 1024] as $unit => $scale) {
            if ($size >= $scale) {
                return $sign.round($size / $scale, 2).' '.$unit;
            }
        }

        return $sign.$size.' B';
    }
}
